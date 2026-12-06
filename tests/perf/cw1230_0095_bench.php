<?php

declare(strict_types=1);

/**
 * CW-1230 round 2 (the lead: "give the kit a timing at that size on the box"; docs/decisions.md MC10, MC19): how long 0095's ALTER of
 * carrier_allocation takes at the live table's size (6 Dec 2026: 38,292 rows, ~18 MB). A dev tool for the CW TEST box only: it runs in a slot copy
 * as the admin login against the slot's own test schema ONLY (cw_test_<CW_SLOT>, refused otherwise), which it drops, re-creates and migrates
 * first (as a PHPUnit run does), puts 0078's check back in place of 0095's (the schema as live has it before the release), fills --rows made-up
 * allocations of ~470 bytes each (foreign key checks off for the fill only: the rows name no real bill, label or order), then runs 0095's own
 * statements as the migrator would and times them, and runs them again (nothing to do: the time of a run again).
 *
 *   CW_REMOTE_HOST=root@134.122.101.155 scripts/remote.sh cw1230p 'timeout 900 php -d memory_limit=512M tests/perf/cw1230_0095_bench.php'
 *
 * Made-up rows only; nothing outside the test schema is read or written. Prints one JSON object.
 */

use CW\Schema\SqlSplitter;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$rows = 38292;
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--rows=([0-9]{1,8})$/', $a, $m) === 1) {
        $rows = (int) $m[1];
    } else {
        fwrite(STDERR, "usage: php tests/perf/cw1230_0095_bench.php [--rows=N]\n");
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
$pdo = $db->pdo();
$out = ['schema_reset_s' => round(microtime(true) - $t0, 1), 'rows' => $rows];
// the schema as live has it before the release: 0078's check, 0095 not recorded
$pdo->exec("ALTER TABLE carrier_allocation DROP CHECK ck_carrier_allocation_dest_ref, ADD CONSTRAINT ck_carrier_allocation_dest CHECK ("
    . "(dest = 'order' AND channel_id IS NOT NULL AND order_ref IS NOT NULL AND parcel_ref IS NOT NULL AND party_id IS NULL AND held_reason IS NULL) "
    . "OR (dest IN ('shop', 'before_start') AND channel_id IS NOT NULL AND order_ref IS NULL AND parcel_ref IS NULL AND party_id IS NULL AND held_reason IS NULL) "
    . "OR (dest = 'party' AND channel_id IS NULL AND order_ref IS NULL AND parcel_ref IS NULL AND party_id IS NOT NULL AND held_reason IS NULL) "
    . "OR (dest = 'held' AND channel_id IS NULL AND order_ref IS NULL AND parcel_ref IS NULL AND party_id IS NULL AND REGEXP_LIKE(held_reason, '^[a-z_]{2,16}$', 'c')))");
$pdo->exec("DELETE FROM schema_migrations WHERE version = '0095_order_allocation_by_reference.sql'");

// the fill: made-up allocations, most on an order's parcel (as live), the rest a shop's, a party's, held; a third of them ended (replans keep them)
$t1 = microtime(true);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
mt_srand(20261206);
$dests = ['order', 'order', 'order', 'order', 'shop', 'party', 'held', 'before_start'];
for ($i = 0; $i < $rows; $i += 1000) {
    $vals = [];
    $params = [];
    for ($j = $i; $j < min($rows, $i + 1000); $j++) {
        $dest = $dests[$j % count($dests)];
        $vals[] = '(' . implode(', ', array_fill(0, 15, '?')) . ')';
        array_push($params, 1 + intdiv($j, 400), 1 + $j % 400, 'label', 'flat', 100000 + $j, $dest,
            in_array($dest, ['order', 'shop', 'before_start'], true) ? 1 + $j % 3 : null,
            $dest === 'order' ? (string) (1500000 + $j) : null,
            $dest === 'order' ? 'odl:' . (9000000 + $j) : null,
            $dest === 'party' ? 3 : null,
            $dest === 'held' ? 'shop_unknown' : null,
            sprintf('2026-%02d-%02d', 11 + intdiv($j % 60, 31), 1 + $j % 28), 254 + $j % 50, '2026-12-01 03:00:00.000000');
        $params[] = $j % 3 === 0 ? '2026-12-02 03:00:00.000000' : null;
    }
    $pdo->prepare('INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, order_ref, parcel_ref, party_id, held_reason, day, pence, made_at, ended_at) VALUES '
        . implode(', ', $vals))->execute($params);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$out['fill_s'] = round(microtime(true) - $t1, 1);
$pdo->query('ANALYZE TABLE carrier_allocation')->fetchAll();
$out['table_mb'] = (float) $db->value("SELECT ROUND((data_length + index_length) / 1048576, 1) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'carrier_allocation'");
$out['count'] = (int) $db->value('SELECT COUNT(*) FROM carrier_allocation');

$statements = SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0095_order_allocation_by_reference.sql'));
foreach (['first' => 'alter_s', 'again' => 'again_s'] as $run => $key) {
    $t = microtime(true);
    foreach ($statements as $st) {
        $pdo->exec($st);
    }
    $out[$key] = round(microtime(true) - $t, 3);
}
$out['check_now'] = (string) $db->value("SELECT GROUP_CONCAT(constraint_name) FROM information_schema.table_constraints WHERE table_schema = DATABASE() "
    . "AND table_name = 'carrier_allocation' AND constraint_type = 'CHECK' AND constraint_name LIKE 'ck_carrier_allocation_dest%'");
$out['count_after'] = (int) $db->value('SELECT COUNT(*) FROM carrier_allocation');
echo json_encode($out, JSON_UNESCAPED_SLASHES), "\n";
exit($out['count_after'] === $out['count'] && $out['check_now'] === 'ck_carrier_allocation_dest_ref' ? 0 : 1);
