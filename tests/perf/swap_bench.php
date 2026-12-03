<?php

declare(strict_types=1);

/**
 * The swap release (docs/decisions.md SW23): full-size timing of what it adds (lessons 12, 13 and 26: measure at the real size). A dev tool for the
 * CW TEST box only: it runs in a slot copy as the admin login against the slot's own test schema ONLY (cw_test_<CW_SLOT>, refused otherwise),
 * which it drops, re-creates and migrates first (as a PHPUnit run does), fills with made-up rows the size of CW live (3 Dec 2026: --items 15,295
 * items with a balance at MAIN, --ledger ~3.5 million ledger rows, --orders 30,000 orders of a month with ~2.5 lines each, --negative 814 open
 * negative_on_hand marks of another source, --marks 1,000 open not_on_shelf marks, --closed 20,000 closed review rows), then measures:
 *
 *  1. POST /v1/stock/peek's read (Availability::peek) of 200 variants: statements, EXPLAIN, median and slowest of --reps;
 *  2. Count today's reads (CountToday::marks, belowZero, openCount): statements, EXPLAIN, median and slowest;
 *  3. the snapshot path (OrderSnapshots::store: the API's accept + the money work at once): --pairs swap pairs (original then sub order, and
 *     the other way round) against plain orders of the same shape: the time and statements per order, and what the swap adds;
 *  4. bin/swap_rework.php's work (SaleSwaps::reworkAll) for --pairs * 4 links (400 swaps a month = 800 orders): the rule off, then on.
 *
 *   CW_REMOTE_HOST=root@134.122.101.155 scripts/remote.sh swapperf 'timeout 1800 php -d memory_limit=1G tests/perf/swap_bench.php'
 *
 * Made-up rows only; nothing outside the test schema is read or written. Prints one JSON object.
 */

use CW\Availability;
use CW\Counts\CountToday;
use CW\Db;
use CW\Profit\OrderSnapshots;
use CW\Profit\SaleSwaps;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$opt = ['items' => 15295, 'ledger' => 3500000, 'orders' => 30000, 'negative' => 814, 'marks' => 1000, 'closed' => 20000, 'reps' => 15, 'pairs' => 100];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(items|ledger|orders|negative|marks|closed|reps|pairs)=([0-9]{1,8})$/', $a, $m) === 1) {
        $opt[$m[1]] = (int) $m[2];
    } else {
        fwrite(STDERR, "usage: php tests/perf/swap_bench.php [--items=N] [--ledger=N] [--orders=N] [--negative=N] [--marks=N] [--closed=N] [--reps=N] [--pairs=N]\n");
        exit(2);
    }
}
if (!str_starts_with(TestDb::name(), 'cw_test_')) {
    fwrite(STDERR, "refused: not a test schema\n");
    exit(3);
}
$t0 = microtime(true);
putenv('CW_DB_NAME=' . TestDb::name());
TestDb::reset();
$db = TestDb::db();
$out = ['schema_reset_s' => round(microtime(true) - $t0, 1), 'opts' => $opt];
$pdo = $db->pdo();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

// ---- the rows ---------------------------------------------------------------------------------------------------------------------
$t1 = microtime(true);
$main = (int) $db->value("SELECT id FROM warehouse WHERE code = 'MAIN'");
$verify = (int) $db->value("SELECT id FROM warehouse WHERE code = 'VERIFY'");
$shops = [];
foreach (['vapeandgo' => 'Vape and Go', 'vapebig' => 'Vape Big', 'electrofag' => 'Electrofag'] as $code => $name) {
    $id = $db->insert("INSERT INTO channel (code, name, mode) VALUES (?, ?, 'live')", [$code, $name]);
    $db->exec('INSERT INTO channel_warehouse (channel_id, warehouse_id, is_sellable) VALUES (?, ?, 1)', [$id, $main]);
    $shops[$code] = $id;
}
$vpg = $shops['vapeandgo'];
mt_srand(20261203);
$batch = static function (Db $db, string $head, array $rows, int $per = 1000): void {
    foreach (array_chunk($rows, $per) as $chunk) {
        $marks = implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($chunk[0]), '?')) . ')'));
        $db->exec($head . ' VALUES ' . $marks, array_merge(...$chunk));
    }
};
$skuRows = [];
for ($i = 1; $i <= $opt['items']; $i++) {
    $skuRows[] = [$i, sprintf('Bench item %05d', $i), sprintf('CW-%06d', $i)];
}
$batch($db, 'INSERT INTO sku (id, name, code)', $skuRows);
unset($skuRows);
$lst = [];
$bal = [];
for ($i = 1; $i <= $opt['items']; $i++) {
    $lst[] = [$vpg, (string) (40000 + $i), $i, $i % 20 === 0 ? 6 : 1, 'mapped'];
    if ($i <= 3000) {
        $lst[] = [$shops['vapebig'], (string) (40000 + $i), $i, 1, 'mapped'];
        $lst[] = [$shops['electrofag'], (string) (40000 + $i), $i, 1, 'mapped'];
    }
    $onHand = mt_rand(1, 100) <= 2 ? -mt_rand(1, 5) : mt_rand(0, 200);
    $bal[] = [$main, $i, $onHand, mt_rand(1, 100) <= 5 ? mt_rand(1, 50) : 0, 0];
    if ($i % 10 === 0) {
        $bal[] = [$verify, $i, mt_rand(0, 3), 0, 0];
    }
}
$batch($db, 'INSERT INTO channel_listing (channel_id, external_variant_id, sku_id, units_per_item, status)', $lst);
// every item has a buying price (the snapshot path fixes a cost at the sale, as on live)
$ic = [];
$ie = [];
for ($i = 1; $i <= $opt['items']; $i++) {
    $ic[] = [$i, 20000 + $i % 500 * 100, 'erp_bin', '2026-11-16 00:00:00', '2026-11-16 00:00:00'];
    $ie[] = [$i, '2026-11-16 00:00:00', '2026-11-16 00:00:00', 'start', 'start:' . $i, 20000 + $i % 500 * 100];
}
$batch($db, 'INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at)', $ic);
$batch($db, 'INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4)', $ie);
$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
unset($ic, $ie);
$batch($db, 'INSERT INTO stock_balance (warehouse_id, sku_id, on_hand, incoming, allocated)', $bal);
unset($lst, $bal);
// count_review: the old negative_on_hand marks (left alone), the open not_on_shelf marks, and closed rows of other sources
$cr = [];
for ($i = 0; $i < $opt['negative']; $i++) {
    $cr[] = [$main, mt_rand(1, $opt['items']), 'negative_on_hand', null, '{"on_hand": -1}', null, 'open', null];
}
for ($i = 1; $i <= $opt['marks']; $i++) {
    $sku = $i * 7 % $opt['items'] + 1;
    $rep = ['at' => '2026-12-0' . mt_rand(1, 3) . ' 10:00:00.000000', 'channel_id' => $vpg, 'order_ref' => (string) (1500000 + $i), 'unit_id' => (string) (8800000 + $i),
        'on_hand' => 3, 'incoming' => 0];
    $cr[] = [$main, $sku, 'not_on_shelf', "{$vpg}:" . (1500000 + $i) . ':' . (8800000 + $i), json_encode(['times' => mt_rand(1, 3), 'first' => $rep, 'last' => $rep]),
        "not_on_shelf:{$main}:{$sku}", 'open', null];
}
for ($i = 0; $i < $opt['closed']; $i++) {
    $cr[] = [$main, mt_rand(1, $opt['items']), ['verify_recount', 'count_after_movements', 'negative_on_hand'][$i % 3], null, null, null, 'resolved', '2026-11-01 00:00:00'];
}
$batch($db, 'INSERT IGNORE INTO count_review (warehouse_id, sku_id, source, ref, detail, dedupe_key, status, resolved_at)', $cr);
unset($cr);
// the ledger: ~--ledger rows, doubled from a seed (the reads measured here never scan it; its size is the live one)
$seed = [];
for ($i = 0; $i < 1000; $i++) {
    $seed[] = [$main, mt_rand(1, $opt['items']), 'on_hand', -1, 10, 'ship', $vpg, (string) (1400000 + $i), (string) (8700000 + $i), 'channel:vapeandgo'];
}
$batch($db, 'INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, unit_id, actor)', $seed);
while ((int) $db->value('SELECT COUNT(*) FROM stock_ledger') * 2 <= $opt['ledger']) {
    $db->exec('INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, unit_id, actor) '
        . 'SELECT warehouse_id, 1 + (sku_id * 31 + id) % ' . $opt['items'] . ', bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, CONCAT(\'u\', id), actor FROM stock_ledger');
}
// a month of orders (sale_order + sale_line), made straight into the tables
$orders = [];
$lines = [];
$lid = 9000000;
for ($i = 1; $i <= $opt['orders']; $i++) {
    $day = sprintf('2026-11-%02d', 1 + $i % 30);
    $paid = $day . ' 12:00:00.000000';
    $n = mt_rand(1, 4);
    $orders[] = [$vpg, (string) (1000000 + $i), (string) (1000000 + $i), 'completed', $paid, $paid, $day, 'globalpay', 2000, 1, $n, 1000 * $n, 833 * $n, 250 * $n, $paid, $paid];
    for ($j = 0; $j < $n; $j++) {
        $sku = mt_rand(1, $opt['items']);
        $lines[] = [$vpg, (string) (++$lid), (string) (1000000 + $i), (string) (40000 + $sku), $sku, 1, 1, 1000, 1000, 833, 25000, 250, 'cw_cost', 'sale', $paid, $day, $paid];
    }
}
$batch($db, 'INSERT INTO sale_order (channel_id, order_ref, order_no, status, placed_at, paid_at, day, gateway, vat_bp, snapshot_version, units, sale_inc, sale_ex, cost, first_at, updated_at)',
    $orders, 500);
$batch($db, 'INSERT INTO sale_line (channel_id, line_id, order_ref, variant_id, sku_id, qty, units, price_inc, sale_inc, sale_ex, unit_cost_e4, cost, cost_source, costed_by, cost_at, day, updated_at)',
    $lines, 500);
unset($orders, $lines);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
foreach (['stock_ledger', 'sale_order', 'sale_line', 'count_review', 'stock_balance', 'channel_listing'] as $t) {
    $db->all("ANALYZE TABLE {$t}");
    $out['rows'][$t] = (int) $db->value("SELECT COUNT(*) FROM {$t}");
}
$out['fill_s'] = round(microtime(true) - $t1, 1);

// ---- measuring ------------------------------------------------------------------------------------------------------------------
$rec = TestDb::connect();
$rec->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
$time = static function (callable $fn, int $reps): array {
    $ms = [];
    for ($i = 0; $i < $reps; $i++) {
        RecordingStatement::$sql = [];
        $t = hrtime(true);
        $fn();
        $ms[] = (hrtime(true) - $t) / 1e6;
    }
    sort($ms);
    return ['median_ms' => round($ms[intdiv(count($ms), 2)], 2), 'max_ms' => round(end($ms), 2), 'statements' => count(RecordingStatement::$sql)];
};
$explain = static function (Db $db, string $sql, array $params = []): array {
    return array_map(static fn (array $r): string => ($r['table'] ?? '-') . ':' . ($r['type'] ?? '-') . ':' . ($r['key'] ?? '-') . ':rows=' . ($r['rows'] ?? '?'),
        $db->all('EXPLAIN ' . $sql, $params));
};

// 1. peek
$ids = array_map(static fn (int $i): string => (string) (40000 + $i * 61 % $opt['items'] + 1), range(1, 200));
$out['peek'] = $time(static fn () => (new Availability($rec))->peek($vpg, $ids), $opt['reps']);
$out['peek']['explain'] = $explain($db, "SELECT cl.external_variant_id AS v, cl.units_per_item AS u, IF(cl.status IN ('mapped', 'quarantined') AND cl.sku_id IS NOT NULL, 1, 0) AS linked, "
    . 'COALESCE(SUM(b.on_hand), 0) AS shelf, COALESCE(SUM(b.incoming), 0) AS on_way FROM channel_listing cl LEFT JOIN channel_warehouse cw ON cw.channel_id = cl.channel_id '
    . "AND cw.is_sellable = 1 LEFT JOIN stock_balance b ON b.warehouse_id = cw.warehouse_id AND b.sku_id = cl.sku_id AND cl.status IN ('mapped', 'quarantined') "
    . 'WHERE cl.channel_id = ? AND cl.external_variant_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') GROUP BY cl.id, cl.external_variant_id, cl.units_per_item, cl.status, cl.sku_id',
    [$vpg, ...$ids]);

// 2. Count today
$out['count_today'] = $time(static function () use ($rec): void {
    $c = new CountToday($rec);
    $c->marks();
    $c->belowZero();
    $c->openCount();
}, $opt['reps']);
$out['count_today']['marks_listed'] = count((new CountToday($db))->marks()['rows']);
$out['count_today']['below_total'] = (new CountToday($db))->belowZero()['total'];
$out['count_today']['explain_marks'] = $explain($db, 'SELECT r.id FROM count_review r FORCE INDEX (ix_count_review_open) JOIN sku s ON s.id = r.sku_id JOIN warehouse w ON w.id = r.warehouse_id '
    . "LEFT JOIN stock_balance b ON b.warehouse_id = r.warehouse_id AND b.sku_id = r.sku_id WHERE r.status = 'open' AND r.source = 'not_on_shelf' ORDER BY r.id DESC LIMIT 201");
$out['count_today']['explain_below'] = $explain($db, 'SELECT b.sku_id FROM stock_balance b JOIN warehouse w ON w.id = b.warehouse_id AND w.is_sellable = 1 JOIN sku s ON s.id = b.sku_id '
    . 'WHERE b.on_hand < 0 ORDER BY b.on_hand, b.warehouse_id, b.sku_id LIMIT 200');

// 3. the snapshot path
$clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', new \DateTimeZone('UTC'));
$svc = new OrderSnapshots($rec, $clock);
$body = static function (string $ref, array $lines, array $over = []): array {
    return $over + ['v' => 1, 'version' => 1000, 'order_no' => $ref, 'status' => 'completed', 'placed_at' => '2026-12-02T09:59:00Z', 'paid_at' => '2026-12-02T10:00:00Z',
        'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
        'delivery' => ['method_id' => '12', 'method' => null, 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1399, 'parcels' => []];
};
$line = static fn (string $id, int $variant, int $price, array $over = []): array => $over + ['line_id' => $id, 'variant_id' => (string) $variant, 'qty' => 1,
    'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false];
$per = static function (array $samples): array {
    sort($samples);
    return ['median_ms' => round($samples[intdiv(count($samples), 2)], 2), 'max_ms' => round(end($samples), 2)];
};
$run = static function (callable $store) use ($rec): array {
    RecordingStatement::$sql = [];
    $t = hrtime(true);
    $store();
    return [(hrtime(true) - $t) / 1e6, count(RecordingStatement::$sql)];
};
$plain = ['ms' => [], 'st' => []];
$swapO = ['ms' => [], 'st' => []];
$swapS = ['ms' => [], 'st' => []];
$pairs = $opt['pairs'];
for ($i = 0; $i < $pairs; $i++) {
    $o = (string) (2000000 + 3 * $i);
    $s = (string) (2000000 + 3 * $i + 1);
    $p = (string) (2000000 + 3 * $i + 2);
    $va = 40001 + $i;
    $vb = 41001 + $i;
    // a plain order of the same shape (two lines, one cancelled), and a plain sub order: today's work
    [$ms, $st] = $run(static fn () => $svc->store($vpg, $p, $body($p, [$line("3{$p}", $va, 1000, ['cancelled' => true]), $line("4{$p}", $vb, 1200)]), 'api'));
    $plain['ms'][] = $ms;
    $plain['st'][] = $st;
    // the swap: half the pairs original first, half the sub order first
    $origBody = $body($o, [$line("1{$o}", $va, 1000, ['cancelled' => true]), $line("2{$o}", $vb, 1200)]);
    $subBody = $body($s, [$line("1{$s}", $vb, 0, ['free' => true, 'replaces' => ["1{$o}"], 'reason' => 'not_on_shelf'])],
        ['sub_of' => $o, 'gateway' => 'office', 'grand_inc' => 0, 'paid_at' => '2026-12-02T15:00:00Z', 'delivery' => null]);
    foreach ($i % 2 === 0 ? [[$o, $origBody, 'o'], [$s, $subBody, 's']] : [[$s, $subBody, 's'], [$o, $origBody, 'o']] as [$ref, $b, $kind]) {
        [$ms, $st] = $run(static fn () => $svc->store($vpg, $ref, $b, 'api'));
        if ($kind === 'o') {
            $swapO['ms'][] = $ms;
            $swapO['st'][] = $st;
        } else {
            $swapS['ms'][] = $ms;
            $swapS['st'][] = $st;
        }
    }
}
$out['snapshot'] = ['plain_order' => $per($plain['ms']) + ['statements_median' => $per($plain['st'])['median_ms']],
    'swap_original' => $per($swapO['ms']) + ['statements_median' => $per($swapO['st'])['median_ms']],
    'swap_sub_order' => $per($swapS['ms']) + ['statements_median' => $per($swapS['st'])['median_ms']],
    'resolved_links' => (int) $db->value('SELECT COUNT(*) FROM sale_swap WHERE resolved = 1')];

// 4. the re-work of every swapped order (400 swaps a month = 800 orders at --pairs=100: more pairs to that size)
for ($i = $pairs; $i < 4 * $pairs; $i++) {
    $o = (string) (2000000 + 3 * $i);
    $s = (string) (2000000 + 3 * $i + 1);
    $svc->store($vpg, $o, $body($o, [$line("1{$o}", 40001 + $i % 1000, 1000, ['cancelled' => true])]), 'api');
    $svc->store($vpg, $s, $body($s, [$line("1{$s}", 41001 + $i % 1000, 0, ['free' => true, 'replaces' => ["1{$o}"], 'reason' => 'not_on_shelf'])],
        ['sub_of' => $o, 'gateway' => 'office', 'grand_inc' => 0, 'paid_at' => '2026-12-02T15:00:00Z', 'delivery' => null]), 'api');
}
$out['rework']['links'] = (int) $db->value('SELECT COUNT(*) FROM sale_swap');
foreach (['off', 'on'] as $rule) {
    $db->exec("UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = 'profit.swap_rule'", [$rule]);
    $t = microtime(true);
    $after = null;
    $n = 0;
    do {
        $r = SaleSwaps::reworkAll($db, new OrderSnapshots($db, $clock), $after, SaleSwaps::REWORK_MAX, true);
        $n += $r['reworked'];
        $after = $r['next'];
    } while ($after !== null);
    $out['rework'][$rule] = ['orders' => $n, 'seconds' => round(microtime(true) - $t, 1),
        'resolved_after' => (int) $db->value('SELECT COUNT(*) FROM sale_swap WHERE resolved = 1')];
}
$out['total_s'] = round(microtime(true) - $t0, 1);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
