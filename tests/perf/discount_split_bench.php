<?php

declare(strict_types=1);

/**
 * CW-1204 (0090, docs/decisions.md PC5-PC7): full-size timing of the points and coupons on a November-size month (lessons 12 and 26: measure at
 * the real size). A dev tool for the CW TEST box only: it runs in a slot copy as the admin login against the slot's own test schema ONLY
 * (cw_test_<CW_SLOT>, refused otherwise), which it drops, re-creates and migrates first (as a PHPUnit run does), then:
 *
 *  1. the Dashboard's three reads (SaleDiscounts::read) on a month of synthetic rows the size of Vape and Go's November 2026: --orders headers
 *     (default 43,000: every order back-filled), --with orders with points or coupons (18,000; ~14,300 with points, ~4,800 with a coupon of
 *     --codes distinct made-up codes), over 30 days, plus two other shops at a tenth of it: the reads for one shop and for all shops, each
 *     --reps times (median and the slowest), with EXPLAIN;
 *  2. the snapshot's money work with and without a list (OrderSnapshots::store, the bulk path = accept + apply): --apply orders each, the
 *     difference per order is what the list adds to the back-fill's work on CW (the rest of a re-sent snapshot's work is CW's existing apply).
 *
 *   CW_REMOTE_HOST=root@134.122.101.155 scripts/remote.sh disc 'timeout 900 php -d memory_limit=1G tests/perf/discount_split_bench.php'
 *
 * Made-up rows only; nothing outside the test schema is read or written. Prints one JSON object.
 */

use CW\Db;
use CW\Profit\OrderSnapshots;
use CW\Profit\SaleDiscounts;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$opt = ['orders' => 43000, 'with' => 18000, 'codes' => 1566, 'reps' => 7, 'apply' => 1000, 'days' => 30];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(orders|with|codes|reps|apply|days)=([0-9]{1,7})$/', $a, $m) === 1) {
        $opt[$m[1]] = (int) $m[2];
    } else {
        fwrite(STDERR, "usage: php tests/perf/discount_split_bench.php [--orders=N] [--with=N] [--codes=N] [--reps=N] [--apply=N] [--days=N (30 a month's orders, scaled)]\n");
        exit(2);
    }
}
if (!str_starts_with(TestDb::name(), 'cw_test_')) {
    fwrite(STDERR, "refused: not a test schema\n");
    exit(3);
}
$t0 = microtime(true);
TestDb::reset();
$db = TestDb::db();
// --days: the orders of that many days ending 30 Nov, a month's size per 30 days (--days=93: the longest period the card reads)
$span = max(1, $opt['days']);
$first = (new \DateTimeImmutable('2026-11-30'))->modify('-' . ($span - 1) . ' days')->format('Y-m-d');
$opt['orders'] = intdiv($opt['orders'] * $span, 30);
$opt['with'] = intdiv($opt['with'] * $span, 30);
$out = ['schema_reset_s' => round(microtime(true) - $t0, 1), 'opts' => $opt, 'from' => $first];

// ---- 1. a November-size month of rows ------------------------------------------------------------------------------------------
$shops = [];
foreach (['vapeandgo' => 'Vape and Go', 'electrofag' => 'Electrofag', 'vapebig' => 'Vape Big'] as $code => $name) {
    $shops[$code] = $db->insert("INSERT INTO channel (code, name, mode) VALUES (?, ?, 'off')", [$code, $name]);
}
$db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0'); // the headers' orders are not made (the reads never join them)
$t1 = microtime(true);
$fill = static function (Db $db, int $ch, int $orders, int $with, int $codes, int $seed) use ($span, $first): array {
    mt_srand($seed);
    $heads = [];
    $entries = [];
    $flush = static function () use ($db, &$heads, &$entries): void {
        if ($heads !== []) {
            $db->exec('INSERT INTO sale_discount (channel_id, order_ref, day, points, points_inc, points_n, coupons_inc, coupons_n, refunded_inc, order_discount_inc, differs, '
                . 'snapshot_version, updated_at) VALUES ' . implode(', ', array_fill(0, count($heads), '(?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 1, NOW(6))')), array_merge(...$heads));
        }
        if ($entries !== []) {
            $db->exec('INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc, refunded, day) VALUES '
                . implode(', ', array_fill(0, count($entries), '(?, ?, ?, ?, ?, ?, ?, 0, ?)')), array_merge(...$entries));
        }
        $heads = [];
        $entries = [];
    };
    $n = ['entries' => 0];
    for ($i = 1; $i <= $orders; $i++) {
        $ref = (string) (1500000 + $i);
        $day = (new \DateTimeImmutable($first))->modify('+' . intdiv(($i - 1) * $span, $orders) . ' days')->format('Y-m-d');
        $points = 0;
        $pInc = 0;
        $pN = 0;
        $cInc = 0;
        $cN = 0;
        $pos = 0;
        if (intdiv($i * $with, $orders) !== intdiv(($i - 1) * $with, $orders)) { // the orders with points / coupons spread over every day
            if (mt_rand(1, 100) <= 79) { // ~14,300 of 18,000 with points
                $points = 100 * mt_rand(1, 40);
                $pInc = $points;
                $pN = 1;
                $entries[] = [$ch, $ref, $pos++, 'points', null, $points, $pInc, $day];
            }
            if ($pN === 0 || mt_rand(1, 100) <= 7) { // the rest, and a few with both: ~4,800 with a coupon
                $cInc = mt_rand(50, 1500);
                $cN = 1;
                $entries[] = [$ch, $ref, $pos++, 'coupon', sprintf('ZZ%05d', mt_rand(1, $codes)), null, $cInc, $day];
            }
        }
        $n['entries'] += $pos;
        $heads[] = [$ch, $ref, $day, $points, $pInc, $pN, $cInc, $cN, $pInc + $cInc, 0];
        if (count($heads) >= 500) {
            $flush();
        }
    }
    $flush();
    return $n;
};
$sizes = ['vapeandgo' => $fill($db, $shops['vapeandgo'], $opt['orders'], $opt['with'], $opt['codes'], 1)];
$sizes['electrofag'] = $fill($db, $shops['electrofag'], intdiv($opt['orders'], 10), intdiv($opt['with'], 10), intdiv($opt['codes'], 10), 2);
$sizes['vapebig'] = $fill($db, $shops['vapebig'], intdiv($opt['orders'], 10), intdiv($opt['with'], 10), intdiv($opt['codes'], 10), 3);
$db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
$db->all('ANALYZE TABLE sale_discount, sale_discount_entry'); // a result set: read whole
$out['fill_s'] = round(microtime(true) - $t1, 1);
$out['rows'] = ['sale_discount' => (int) $db->value('SELECT COUNT(*) FROM sale_discount'), 'sale_discount_entry' => (int) $db->value('SELECT COUNT(*) FROM sale_discount_entry'),
    'with_points' => (int) $db->value('SELECT COUNT(*) FROM sale_discount WHERE points_n > 0 AND channel_id = ?', [$shops['vapeandgo']]),
    'with_coupon' => (int) $db->value('SELECT COUNT(*) FROM sale_discount WHERE coupons_n > 0 AND channel_id = ?', [$shops['vapeandgo']]),
    'codes' => (int) $db->value("SELECT COUNT(DISTINCT code) FROM sale_discount_entry WHERE kind = 'coupon' AND channel_id = ?", [$shops['vapeandgo']])];
$time = static function (callable $f, int $reps): array {
    $ms = [];
    for ($r = 0; $r < $reps; $r++) {
        $a = microtime(true);
        $f();
        $ms[] = (microtime(true) - $a) * 1000;
    }
    sort($ms);
    return ['median_ms' => round($ms[intdiv(count($ms), 2)], 1), 'slowest_ms' => round(end($ms), 1)];
};
$one = [$shops['vapeandgo']];
$all = array_values($shops);
$r = SaleDiscounts::read($db, $first, '2026-11-30', $one);
$out['read_one_shop'] = $time(static fn () => SaleDiscounts::read($db, $first, '2026-11-30', $one), $opt['reps'])
    + ['days' => count($r['days']), 'codes_shown' => count($r['codes']), 'codes_rest' => $r['rest']['codes']];
$out['read_all_shops'] = $time(static fn () => SaleDiscounts::read($db, $first, '2026-11-30', $all), $opt['reps']);
$out['read_one_shop_7_days'] = $time(static fn () => SaleDiscounts::read($db, '2026-11-24', '2026-11-30', $one), $opt['reps']);
$out['read_one_shop_30_days'] = $time(static fn () => SaleDiscounts::read($db, '2026-11-01', '2026-11-30', $one), $opt['reps']); // with --days=93: a month among three
$out['read_all_shops_30_days'] = $time(static fn () => SaleDiscounts::read($db, '2026-11-01', '2026-11-30', $all), $opt['reps']);
$explain = static fn (string $sql, array $p): array => array_map(static fn (array $x): string => (string) ($x['EXPLAIN'] ?? json_encode($x)),
    $db->all('EXPLAIN FORMAT=TREE ' . $sql, $p));
$out['explain_differs'] = $explain('SELECT COUNT(*) FROM sale_discount WHERE channel_id IN (?, ?, ?) AND differs = 1 AND day BETWEEN ? AND ?', [...$all, $first, '2026-11-30']);
$out['explain_codes'] = $explain("SELECT code, COUNT(DISTINCT channel_id, order_ref), SUM(amount_inc) FROM sale_discount_entry WHERE channel_id IN (?, ?, ?) AND day BETWEEN ? AND ? "
    . "AND kind = 'coupon' GROUP BY code", [...$all, $first, '2026-11-30']);

// each statement alone (where the time goes): a round trip, the day read and the codes read as SaleDiscounts runs them, and forced on their index
$in3 = '?, ?, ?';
$q = static fn (string $sql, array $p): callable => static fn () => $db->all($sql, $p);
$daySql = 'SELECT day, kind, SUM(amount_inc) AS inc, COUNT(DISTINCT channel_id, order_ref) AS orders FROM sale_discount_entry %s '
    . "WHERE channel_id IN (%s) AND kind IN ('coupon', 'points') AND day BETWEEN ? AND ? GROUP BY day, kind ORDER BY day";
$difSql = 'SELECT COUNT(*) FROM sale_discount %s WHERE channel_id IN (%s) AND differs = 1 AND day BETWEEN ? AND ?';
$codeSql = 'SELECT code, COUNT(DISTINCT channel_id, order_ref) AS orders, SUM(amount_inc) AS inc FROM sale_discount_entry %s WHERE channel_id IN (%s) '
    . "AND day BETWEEN ? AND ? AND kind = 'coupon' GROUP BY code";
$out['each_statement'] = [
    'select_1' => $time($q('SELECT 1', []), $opt['reps']),
    'days_one' => $time($q(sprintf($daySql, '', '?'), [$shops['vapeandgo'], $first, '2026-11-30']), $opt['reps']),
    'days_one_forced' => $time($q(sprintf($daySql, 'FORCE INDEX (ix_sale_discount_entry_day)', '?'), [$shops['vapeandgo'], $first, '2026-11-30']), $opt['reps']),
    'differs_one' => $time($q(sprintf($difSql, '', '?'), [$shops['vapeandgo'], $first, '2026-11-30']), $opt['reps']),
    'codes_one' => $time($q(sprintf($codeSql, '', '?'), [$shops['vapeandgo'], $first, '2026-11-30']), $opt['reps']),
    'codes_one_forced' => $time($q(sprintf($codeSql, 'FORCE INDEX (ix_sale_discount_entry_day)', '?'), [$shops['vapeandgo'], $first, '2026-11-30']), $opt['reps']),
    'days_all_forced' => $time($q(sprintf($daySql, 'FORCE INDEX (ix_sale_discount_entry_day)', $in3), [...$all, $first, '2026-11-30']), $opt['reps']),
    'codes_all_forced' => $time($q(sprintf($codeSql, 'FORCE INDEX (ix_sale_discount_entry_day)', $in3), [...$all, $first, '2026-11-30']), $opt['reps']),
];
$out['explain_days_one'] = $explain(sprintf($daySql, 'FORCE INDEX (ix_sale_discount_entry_day)', '?'), [$shops['vapeandgo'], $first, '2026-11-30']);
$out['explain_codes_one'] = $explain(sprintf($codeSql, 'FORCE INDEX (ix_sale_discount_entry_day)', '?'), [$shops['vapeandgo'], $first, '2026-11-30']);
if ($opt['apply'] === 0) {
    $out['seconds'] = round(microtime(true) - $t0, 1);
    echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

// ---- 2. the money work of a snapshot with and without a list ------------------------------------------------------------------
$db->exec('DELETE FROM sale_discount_entry');
$db->exec('DELETE FROM sale_discount');
$site = $db->insert("INSERT INTO channel (code, name, mode) VALUES ('benchshop', 'Bench', 'live')", []);
$s = new OrderSnapshots($db);
$body = static function (int $ref, ?array $list): array {
    $paid = '2026-11-18T10:00:00Z';
    $b = ['v' => 1, 'version' => 1, 'order_no' => (string) $ref, 'status' => 'completed', 'placed_at' => $paid, 'paid_at' => $paid, 'gateway' => 'globalpay', 'currency' => 'GBP',
        'parent_ref' => null, 'lines' => [], 'delivery' => null, 'order_refund_inc' => 0, 'grand_inc' => 0, 'parcels' => []];
    for ($l = 1; $l <= 5; $l++) { // a typical order: 5 lines
        $b['lines'][] = ['line_id' => (string) ($ref * 10 + $l), 'variant_id' => (string) (100 + $l), 'qty' => 1, 'price_inc' => 1299, 'discount_inc' => $l === 1 ? 1570 : 0,
            'cancelled' => false, 'refund_inc' => 0, 'free' => false];
    }
    if ($list !== null) {
        $b['discounts'] = $list;
    }
    return $b;
};
$list = [['kind' => 'coupon', 'code' => 'ZZTEST20', 'amount_inc' => 320, 'refunded' => false], ['kind' => 'points', 'points' => 1250, 'amount_inc' => 1250, 'refunded' => false]];
$run = static function (int $from, ?array $l) use ($s, $site, $body, $opt): float {
    $a = microtime(true);
    for ($i = 0; $i < $opt['apply']; $i++) {
        $s->store($site, (string) ($from + $i), $body($from + $i, $l), 'bulk');
    }
    return (microtime(true) - $a) * 1000 / $opt['apply'];
};
$run(9000000, $list); // warm up (100 orders would do; the same count keeps it simple)
$without = $run(7000000, null);
$with = $run(8000000, $list);
$resendWith = $run(7000000, $list); // the back-fill: CW held the order without a list; the same order again WITH it
$out['apply_ms_per_order'] = ['without_list' => round($without, 2), 'with_list' => round($with, 2), 'resend_adding_list' => round($resendWith, 2),
    'list_adds' => round($with - $without, 2)];
$out['backfill_cw_estimate'] = ['orders' => $opt['orders'], 'money_work_min' => round($opt['orders'] * $resendWith / 60000, 1),
    'note' => 'what re-sending every snapshot would cost; the back-fill does not: it posts lists only (POST /v1/order-discounts, 1-200 orders a call, one call at a time per shop) and CW writes no money work (PC12)'];
$out['seconds'] = round(microtime(true) - $t0, 1);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
