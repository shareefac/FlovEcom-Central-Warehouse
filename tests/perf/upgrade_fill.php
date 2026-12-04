<?php

declare(strict_types=1);

/**
 * Builder A, swap release, the heavy once-only UPGRADE PATH, step 1 (the lead, 4 Dec 2026). Runs in a slot copy of the LIVE release 1ebf6492
 * (a dev tool of the swap branch's tests/perf/, copied into that copy by the caller; never run by a release) as the admin login against cw_test_swapup ONLY: drops, re-creates and migrates it
 * with 1ebf6492's own migrator (0001 -> 0091), fills it with made-up rows the size of CW live (the swap bench's set: 15,295 items with a balance
 * at MAIN, ~2.05 million on_hand ledger rows with their value seqs and clocks, the balances = their ledger sums, 30,000 orders / ~75,000 lines of
 * November, 814 old open negative_on_hand count marks, 20,000 closed review rows), consistent with CW's invariants, then USES it through
 * 1ebf6492's own code: order snapshots (OrderSnapshots::store) and reservations (commit, cancels without a reason: the release before's
 * idempotency rows). The day summaries and the Dashboard facts are rebuilt afterwards by 1ebf6492's bin/rebuild_profit_days.php (the caller).
 * Made-up rows only. Prints one JSON object.
 */

use CW\Caller;
use CW\Db;
use CW\Profit\OrderSnapshots;
use CW\Reservations;
use CW\Stock;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$opt = ['items' => 15295, 'ledger' => 2050000, 'orders' => 30000, 'negative' => 814, 'closed' => 20000, 'below' => 306, 'snapshots' => 300, 'commits' => 60];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(items|ledger|orders|negative|closed|below|snapshots|commits)=([0-9]{1,8})$/', $a, $m) === 1) {
        $opt[$m[1]] = (int) $m[2];
    } else {
        fwrite(STDERR, "usage: upgrade_fill.php [--items=N] [--ledger=N] [--orders=N] [--negative=N] [--closed=N] [--below=N] [--snapshots=N] [--commits=N]\n");
        exit(2);
    }
}
if (TestDb::name() !== 'cw_test_swapup') {
    fwrite(STDERR, "refused: only cw_test_swapup\n");
    exit(3);
}
$t0 = microtime(true);
TestDb::reset();
$db = TestDb::db();
$out = ['schema' => TestDb::name(), 'migrated_to' => (string) $db->value('SELECT MAX(version) FROM schema_migrations'), 'schema_reset_s' => round(microtime(true) - $t0, 1),
    'opts' => $opt];
$pdo = $db->pdo();

// ---- the rows (made straight into the tables, consistent with the invariants) ---------------------------------------------------------
$t1 = microtime(true);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$main = (int) $db->value("SELECT id FROM warehouse WHERE code = 'MAIN'");
$verify = (int) $db->value("SELECT id FROM warehouse WHERE code = 'VERIFY'");
$shops = [];
foreach (['vapeandgo' => 'Vape and Go', 'vapebig' => 'Vape Big', 'electrofag' => 'Electrofag'] as $code => $name) {
    $id = $db->insert("INSERT INTO channel (code, name, mode) VALUES (?, ?, 'live')", [$code, $name]);
    $db->exec('INSERT INTO channel_warehouse (channel_id, warehouse_id, is_sellable) VALUES (?, ?, 1)', [$id, $main]);
    $shops[$code] = $id;
}
$vpg = $shops['vapeandgo'];
mt_srand(20261204);
$batch = static function (Db $db, string $head, array $rows, int $per = 1000): void {
    foreach (array_chunk($rows, $per) as $chunk) {
        $marks = implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($chunk[0]), '?')) . ')'));
        $db->exec($head . ' VALUES ' . $marks, array_merge(...$chunk));
    }
};
$rows = [];
for ($i = 1; $i <= $opt['items']; $i++) {
    $rows[] = [$i, sprintf('Bench item %05d', $i), sprintf('CW-%06d', $i)];
}
$batch($db, 'INSERT INTO sku (id, name, code)', $rows);
$lst = [];
$bal = [];
$ic = [];
$ie = [];
for ($i = 1; $i <= $opt['items']; $i++) {
    $lst[] = [$vpg, (string) (40000 + $i), $i, $i % 20 === 0 ? 6 : 1, 'mapped'];
    if ($i <= 3000) {
        $lst[] = [$shops['vapebig'], (string) (40000 + $i), $i, 1, 'mapped'];
        $lst[] = [$shops['electrofag'], (string) (40000 + $i), $i, 1, 'mapped'];
    }
    $bal[] = [$main, $i, 0, 0, 0, 0];
    if ($i % 10 === 0) {
        $bal[] = [$verify, $i, 0, 0, 0, 0];
    }
    $ic[] = [$i, 20000 + $i % 500 * 100, 'erp_bin', '2026-11-16 00:00:00', '2026-11-16 00:00:00'];
    $ie[] = [$i, '2026-11-16 00:00:00', '2026-11-16 00:00:00', 'start', 'start:' . $i, 20000 + $i % 500 * 100];
}
$batch($db, 'INSERT INTO channel_listing (channel_id, external_variant_id, sku_id, units_per_item, status)', $lst);
$batch($db, 'INSERT INTO stock_balance (warehouse_id, sku_id, on_hand, incoming, allocated, held)', $bal);
$batch($db, 'INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at)', $ic);
$batch($db, 'INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4)', $ie);
$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
unset($rows, $lst, $bal, $ic, $ie);
// the ledger at MAIN: a seed of openings (+) and shipments (-1, a unit each), doubled to the live size; every row of bucket on_hand
$seed = [];
for ($i = 0; $i < 1000; $i++) {
    $sku = mt_rand(1, $opt['items']);
    $seed[] = $i % 3 === 0 ? [$main, $sku, 'on_hand', mt_rand(5, 60), 0, 'opening', null, null, null, 'system:import', '2026-10-01 00:00:00']
        : [$main, $sku, 'on_hand', -1, 0, 'ship', $vpg, (string) (1400000 + $i), (string) (8700000 + $i), 'channel:vapeandgo', '2026-11-02 00:00:00'];
}
$batch($db, 'INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, unit_id, actor, created_at)', $seed);
while ((int) $db->value('SELECT COUNT(*) FROM stock_ledger') * 2 <= $opt['ledger']) {
    $db->exec('INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, unit_id, actor, created_at) '
        . 'SELECT warehouse_id, 1 + (sku_id * 31 + id) % ' . $opt['items'] . ", bucket, qty_delta, 0, movement_type, channel_id, order_ref, IF(unit_id IS NULL, NULL, CONCAT('u', id)), "
        . 'actor, created_at FROM stock_ledger');
}
// some items below zero (as live: Count today's "below zero now"): one more shipment each, past its sum
$sums = [];
foreach ($db->all('SELECT sku_id, SUM(qty_delta) AS s FROM stock_ledger WHERE warehouse_id = ? GROUP BY sku_id', [$main]) as $r) {
    $sums[(int) $r['sku_id']] = (int) $r['s'];
}
$neg = [];
for ($k = 0; $k < $opt['below']; $k++) {
    $sku = 1 + ($k * 47) % $opt['items'];
    $neg[] = [$main, $sku, 'on_hand', -(max(0, $sums[$sku] ?? 0) + mt_rand(1, 5)), 0, 'ship', $vpg, (string) (1450000 + $k), (string) (8750000 + $k), 'channel:vapeandgo',
        '2026-11-20 00:00:00'];
}
$batch($db, 'INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, unit_id, actor, created_at)', $neg);
unset($seed, $neg, $sums);
$db->exec("UPDATE stock_balance b JOIN (SELECT warehouse_id, sku_id, SUM(qty_delta) AS s FROM stock_ledger WHERE bucket = 'on_hand' GROUP BY warehouse_id, sku_id) x "
    . 'ON x.warehouse_id = b.warehouse_id AND x.sku_id = b.sku_id SET b.on_hand = x.s');
$db->exec("UPDATE stock_ledger l JOIN (SELECT MAX(id) AS mid FROM stock_ledger WHERE bucket = 'on_hand' GROUP BY warehouse_id, sku_id) m ON m.mid = l.id "
    . 'JOIN stock_balance b ON b.warehouse_id = l.warehouse_id AND b.sku_id = l.sku_id SET l.balance_after = b.on_hand');
$db->exec("INSERT INTO stock_value_seq (sku_id, seq, stock_ledger_id, created_at) SELECT sku_id, ROW_NUMBER() OVER (PARTITION BY sku_id ORDER BY id), id, created_at "
    . "FROM stock_ledger WHERE bucket = 'on_hand'");
$db->exec('INSERT INTO stock_value_clock (sku_id, last_seq) SELECT sku_id, MAX(seq) FROM stock_value_seq GROUP BY sku_id');
// count_review: the old open negative_on_hand marks (left alone by this release) and closed rows of other sources
$cr = [];
for ($i = 0; $i < $opt['negative']; $i++) {
    $cr[] = [$main, mt_rand(1, $opt['items']), 'negative_on_hand', null, '{"on_hand": -1}', null, 'open', null];
}
for ($i = 0; $i < $opt['closed']; $i++) {
    $cr[] = [$main, mt_rand(1, $opt['items']), ['verify_recount', 'count_after_movements', 'negative_on_hand'][$i % 3], null, null, null, 'resolved', '2026-11-01 00:00:00'];
}
$batch($db, 'INSERT IGNORE INTO count_review (warehouse_id, sku_id, source, ref, detail, dedupe_key, status, resolved_at)', $cr);
unset($cr);
// November's orders (sale_order + sale_line)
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
$out['fill_s'] = round(microtime(true) - $t1, 1);

// ---- used through the release before's own code -----------------------------------------------------------------------------------
$t2 = microtime(true);
$clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', new \DateTimeZone('UTC'));
$svc = new OrderSnapshots($db, $clock);
$body = static function (string $ref, array $lines, array $over = []): array {
    return $over + ['v' => 1, 'version' => 1000, 'order_no' => $ref, 'status' => 'completed', 'placed_at' => '2026-12-01T09:59:00Z', 'paid_at' => '2026-12-01T10:00:00Z',
        'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
        'delivery' => ['method_id' => '12', 'method' => null, 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1399, 'parcels' => []];
};
$line = static fn (string $id, int $variant, int $price, array $over = []): array => $over + ['line_id' => $id, 'variant_id' => (string) $variant, 'qty' => 1,
    'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false];
$n = 0;
for ($i = 0; $i < $opt['snapshots']; $i++) {
    $ref = (string) (1700000 + $i);
    $day = '2026-12-0' . (1 + $i % 3);
    $lines = [$line("5{$ref}", 40001 + $i * 13 % 3000, 1200), $line("6{$ref}", 40001 + $i * 17 % 3000, 800, ['cancelled' => $i % 5 === 0])];
    $over = ['paid_at' => "{$day}T10:00:00Z", 'placed_at' => "{$day}T09:59:00Z"];
    if ($i % 10 === 9) { // a re-send of the order before it (the release before's re-sends; sub orders without links)
        $over += ['parent_ref' => (string) (1700000 + $i - 1), 'gateway' => 'office', 'grand_inc' => 0, 'delivery' => null];
    } elseif ($i % 10 === 8) {
        $over += ['sub_of' => (string) (1700000 + $i - 1), 'gateway' => 'office', 'grand_inc' => 0, 'delivery' => null];
    }
    $svc->store($vpg, $ref, $body($ref, $lines, $over), 'api');
    $n++;
}
$out['used']['snapshots_stored'] = $n;
$stock = new Stock($db);
$res = new Reservations($db, $stock, $clock);
$site = Caller::channel($vpg, 'vapeandgo');
$k = 0;
$key = static function (string $p) use (&$k): string {
    return 'base-' . $p . '-' . (++$k);
};
$skus = array_map('intval', $db->column('SELECT sku_id FROM stock_balance WHERE warehouse_id = ? AND on_hand > 5 AND sku_id <= 3000 ORDER BY sku_id LIMIT ' . $opt['commits'], [$main]));
$codes = ['commit' => 0, 'cancel' => 0];
foreach ($skus as $j => $sku) {
    $p = $stock->setPolicy(Caller::staff(1), $sku, 'strict', $key('policy'));
    if (!$p->ok()) {
        throw new \RuntimeException('policy: ' . json_encode($p->body));
    }
    $ref = (string) (1800000 + $j);
    $c = $res->commit($site, $ref, [['variant_id' => (string) (40000 + $sku), 'qty' => 1, 'unit_ids' => ["b{$ref}"]]], 'reserved', $key('commit'));
    if (!$c->ok()) {
        throw new \RuntimeException('commit: ' . json_encode($c->body));
    }
    $codes['commit']++;
    if ($j % 3 !== 2) { // two in three cancelled by the release before (no reason): half restockable
        $x = $res->cancel($site, $ref, ["b{$ref}"], $j % 2 === 0, $key('cancel'));
        if (!$x->ok()) {
            throw new \RuntimeException('cancel: ' . json_encode($x->body));
        }
        $codes['cancel']++;
    }
}
$out['used']['reservations'] = $codes;
$out['used_s'] = round(microtime(true) - $t2, 1);
foreach (['stock_ledger', 'stock_value_seq', 'sale_order', 'sale_line', 'count_review', 'stock_balance', 'channel_listing', 'reservation_unit', 'idempotency', 'order_snapshot'] as $t) {
    $db->all("ANALYZE TABLE {$t}");
    $out['rows'][$t] = (int) $db->value("SELECT COUNT(*) FROM {$t}");
}
$out['below_zero_balances'] = (int) $db->value('SELECT COUNT(*) FROM stock_balance WHERE on_hand < 0');
$out['total_s'] = round(microtime(true) - $t0, 1);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
