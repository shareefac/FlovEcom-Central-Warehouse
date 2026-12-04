<?php

declare(strict_types=1);

/**
 * CW-1224 (docs/decisions.md HS7): full-size timing of POST /v1/items/stock (lessons 12, 13 and 26: measure at the real size). A dev tool for
 * the CW TEST box only: it runs in a slot copy as the admin login against the slot's own test schema ONLY (cw_test_<CW_SLOT>, refused
 * otherwise), which it drops, re-creates and migrates first (as a PHPUnit run does), fills with made-up rows the size of CW live (as
 * tests/perf/swap_bench.php: --items 15,295 items with a balance at MAIN, ~2 million ledger rows from --ledger 3,500,000 doubled, the three
 * websites' listings; plus the Hayati shop (orders_only) on MAIN with 49 listings, --merged merged items, --own another shop's own items,
 * --cards item cards of which --blocked block selling, --feed feed rows), then measures through the REAL kernel (key, allowlist, route, kind
 * gate, the strict body, the read, the answer):
 *
 *  1. --reps calls of 200 codes each (a different 200 each call: mostly items, some blocked, merged, own, unknown; every `why` must be
 *     answered or the bench fails): median and slowest, every statement the server received for one call (Questions), the
 *     statements per call (all of them, the key check included), the EXPLAIN of the read's statements;
 *  2. the read alone (Availability::itemStock) for the same calls;
 *  3. one connector run's worth: --writer codes (892 on 4 Dec) in calls of 200: the total.
 *
 *   CW_REMOTE_HOST=root@134.122.101.155 scripts/remote.sh hsperf 'timeout 1800 php -d memory_limit=1G tests/perf/item_stock_bench.php'
 *
 * Made-up rows only; nothing outside the test schema is read or written. Prints one JSON object.
 */

use CW\Api\ApiKey;
use CW\Api\Kernel;
use CW\Api\Request;
use CW\Availability;
use CW\Db;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$opt = ['items' => 15295, 'ledger' => 3500000, 'merged' => 500, 'own' => 81, 'cards' => 4000, 'blocked' => 60, 'feed' => 200000, 'reps' => 20, 'writer' => 892];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(items|ledger|merged|own|cards|blocked|feed|reps|writer)=([0-9]{1,8})$/', $a, $m) === 1) {
        $opt[$m[1]] = (int) $m[2];
    } else {
        fwrite(STDERR, "usage: php tests/perf/item_stock_bench.php [--items=N] [--ledger=N] [--merged=N] [--own=N] [--cards=N] [--blocked=N] [--feed=N] [--reps=N] [--writer=N]\n");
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
foreach (['vapeandgo' => 'Vape and Go', 'vapebig' => 'Vape Big', 'electrofag' => 'Electrofag', 'hayativapes' => 'Hayati Vapes'] as $code => $name) {
    $id = $db->insert("INSERT INTO channel (code, name, mode) VALUES (?, ?, ?)", [$code, $name, $code === 'hayativapes' ? 'shadow' : 'live']);
    $db->exec('INSERT INTO channel_warehouse (channel_id, warehouse_id, is_sellable) VALUES (?, ?, 1)', [$id, $main]);
    $shops[$code] = $id;
}
$hy = $shops['hayativapes'];
$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$hy]);
$key = ApiKey::generate();
$ip = '198.51.100.7';
$db->exec('UPDATE channel SET api_key_hash = ?, allowed_ips = ? WHERE id = ?', [ApiKey::hash($key), json_encode([$ip]), $hy]);
// the other shops have keys too (the key check reads every channel with one)
foreach (['vapeandgo', 'vapebig', 'electrofag'] as $c) {
    $db->exec('UPDATE channel SET api_key_hash = ?, allowed_ips = ? WHERE id = ?', [ApiKey::hash(ApiKey::generate()), json_encode(['198.51.100.8']), $shops[$c]]);
}
mt_srand(20261204);
$batch = static function (Db $db, string $head, array $rows, int $per = 1000): void {
    foreach (array_chunk($rows, $per) as $chunk) {
        $marks = implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($chunk[0]), '?')) . ')'));
        $db->exec($head . ' VALUES ' . $marks, array_merge(...$chunk));
    }
};
$policies = ['strict', 'strict', 'strict', 'legacy', 'backorder', 'stopped'];
$skuRows = [];
for ($i = 1; $i <= $opt['items']; $i++) {
    $skuRows[] = [$i, sprintf('Bench item %05d', $i), sprintf('CW-%06d', $i), $policies[$i % count($policies)]];
}
$batch($db, 'INSERT INTO sku (id, name, code, sell_policy)', $skuRows);
unset($skuRows);
// merged items: the last --merged items are folded into earlier ones (a tenth of them through a second hop)
$mergedIds = [];
for ($j = 0; $j < $opt['merged']; $j++) {
    $id = $opt['items'] - $j;
    $into = $j % 10 === 9 ? $id + 1 : 1 + ($id * 7) % ($opt['items'] - $opt['merged']);
    $db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$into, $id]);
    $mergedIds[] = $id;
}
$lst = [];
$bal = [];
for ($i = 1; $i <= $opt['items']; $i++) {
    $lst[] = [$shops['vapeandgo'], (string) (40000 + $i), $i, $i % 20 === 0 ? 6 : 1, 'mapped'];
    if ($i <= 3000) {
        $lst[] = [$shops['vapebig'], (string) (40000 + $i), $i, 1, 'mapped'];
        $lst[] = [$shops['electrofag'], (string) (40000 + $i), $i, 1, 'mapped'];
    }
    if ($i <= 49) {
        $lst[] = [$hy, sprintf('CW-%06d', $i), $i, 1, 'mapped'];
    }
    $onHand = mt_rand(1, 100) <= 2 ? -mt_rand(1, 5) : mt_rand(0, 200);
    $bal[] = [$main, $i, $onHand, mt_rand(1, 100) <= 5 ? mt_rand(1, 50) : 0, mt_rand(1, 100) <= 10 ? mt_rand(1, 3) : 0, mt_rand(1, 100) <= 3 ? 1 : 0];
    if ($i % 10 === 0) {
        $bal[] = [$verify, $i, mt_rand(0, 3), 0, 0, 0];
    }
}
$batch($db, 'INSERT INTO channel_listing (channel_id, external_variant_id, sku_id, units_per_item, status)', $lst);
$batch($db, 'INSERT INTO stock_balance (warehouse_id, sku_id, on_hand, incoming, allocated, held)', $bal);
unset($lst, $bal);
// another shop's own items (Vape Big's partners' stock)
$own = [];
for ($j = 0; $j < $opt['own']; $j++) {
    $own[] = [100 + $j * 13, $shops['vapebig'], '2026-11-01 00:00:00', 'bench own', 'bench', '2026-11-01 00:00:00'];
}
$batch($db, 'INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at)', $own);
// item cards: --cards cards, the first --blocked of them confirmed while they break a rule (20 ml of nicotine liquid): blocked for selling
$cards = [];
for ($j = 0; $j < $opt['cards']; $j++) {
    $sku = 1 + ($j * 3) % $opt['items'];
    $blocked = $j < $opt['blocked'];
    $confirmed = $blocked || $j % 2 === 0;
    $cards[] = [$sku, $blocked ? '20.0' : '10.0', '6.00', 'e_liquid', 1, $confirmed ? '2026-11-20 10:00:00' : null, $confirmed ? 'bench' : null,
        $confirmed ? '2026-11-20 10:00:00' : null, 'bench'];
}
$batch($db, 'INSERT INTO item_card (sku_id, liquid_ml, nicotine_mg, product_type, duty_liable, confirmed_at, confirmed_actor, first_confirmed_at, updated_actor)', $cards);
$blockedIds = array_keys((new \CW\Catalogue\ItemCompliance($db))->selling(array_map(static fn (int $j): int => 1 + ($j * 3) % $opt['items'], range(0, max(0, $opt['blocked'] - 1)))));
if (count($blockedIds) !== $opt['blocked']) {
    fwrite(STDERR, 'the fill made ' . count($blockedIds) . ' blocked items, not ' . $opt['blocked'] . "\n");
    exit(1);
}
unset($cards, $own);
// the ledger: ~--ledger rows doubled from a seed (the route never reads it; its size is the live one)
$seed = [];
for ($i = 0; $i < 1000; $i++) {
    $seed[] = [$main, mt_rand(1, $opt['items']), 'on_hand', -1, 10, 'ship', $shops['vapeandgo'], (string) (1400000 + $i), (string) (8700000 + $i), 'channel:vapeandgo'];
}
$batch($db, 'INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, unit_id, actor)', $seed);
while ((int) $db->value('SELECT COUNT(*) FROM stock_ledger') * 2 <= $opt['ledger']) {
    $db->exec('INSERT INTO stock_ledger (warehouse_id, sku_id, bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, unit_id, actor) '
        . 'SELECT warehouse_id, 1 + (sku_id * 31 + id) % ' . $opt['items'] . ', bucket, qty_delta, balance_after, movement_type, channel_id, order_ref, CONCAT(\'u\', id), actor FROM stock_ledger');
}
// the feed: --feed item rows (the head read is MAX(seq))
$fr = [];
for ($i = 0; $i < $opt['feed']; $i++) {
    $fr[] = [1 + $i % $opt['items'], 'stock'];
}
$batch($db, 'INSERT INTO stock_change (sku_id, reason)', $fr, 2000);
unset($fr, $seed);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
foreach (['sku', 'stock_ledger', 'stock_balance', 'channel_listing', 'item_card', 'item_owner', 'stock_change', 'channel_warehouse'] as $t) {
    $db->all("ANALYZE TABLE {$t}");
    $out['rows'][$t] = (int) $db->value("SELECT COUNT(*) FROM {$t}");
}
$out['rows']['merged'] = (int) $db->value('SELECT COUNT(*) FROM sku WHERE merged_into_sku_id IS NOT NULL');
$out['fill_s'] = round(microtime(true) - $t1, 1);

// ---- the calls ---------------------------------------------------------------------------------------------------------------------
/** @return list<string> 200 distinct codes for call $n: 5 blocked items, 10 merged codes, 5 own items, 5 unknown codes, the rest items; shuffled */
$codesFor = static function (int $n) use ($opt, $mergedIds, $blockedIds): array {
    $c = [];
    for ($k = 0; $k < 5; $k++) {
        $c[sprintf('CW-%06d', $blockedIds[($n * 5 + $k) % count($blockedIds)])] = true;
        $c[sprintf('CW-%06d', 100 + (($n * 5 + $k) % $opt['own']) * 13)] = true;
        $c[sprintf('CW-%06d', 900000 + $n * 5 + $k)] = true;
    }
    for ($k = 0; $k < 10; $k++) {
        $c[sprintf('CW-%06d', $mergedIds[($n * 10 + $k) % count($mergedIds)])] = true;
    }
    for ($k = 0; count($c) < 200; $k++) {
        $c[sprintf('CW-%06d', 1 + ($n * 997 + $k * 61) % ($opt['items'] - $opt['merged']))] = true;
    }
    $c = array_map('strval', array_keys($c));
    mt_srand(1000 + $n);
    shuffle($c);
    return $c;
};
$rec = TestDb::connect();
$rec->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
$logged = [];
$kernel = new Kernel(static fn (): Db => $rec, static function (string $m) use (&$logged): void {
    $logged[] = $m;
});
$call = static function (array $codes) use ($kernel, $key, $ip): array {
    RecordingStatement::$sql = [];
    $t = hrtime(true);
    $r = $kernel->handle(Request::create('POST', '/v1/items/stock', ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json'],
        (string) json_encode(['codes' => $codes]), $ip));
    $ms = (hrtime(true) - $t) / 1e6;
    if ($r->status !== 200) {
        fwrite(STDERR, 'a call failed: ' . $r->status . ' ' . substr($r->json(), 0, 300) . "\n");
        exit(1);
    }
    $sql = RecordingStatement::$sql;
    RecordingStatement::$sql = [];
    return [$ms, $sql, json_decode($r->json(), true)['data']];
};
$call($codesFor(999)); // warm the connection once (not counted)
$ms = [];
$st = [];
$why = [];
$lastSql = [];
for ($n = 0; $n < $opt['reps']; $n++) {
    [$t, $sql, $data] = $call($codesFor($n));
    $ms[] = $t;
    $st[] = count($sql);
    $lastSql = $sql;
    foreach ($data['items'] as $e) {
        $why[$e['why']] = ($why[$e['why']] ?? 0) + 1;
    }
    if (count($data['items']) !== count($codesFor($n))) {
        fwrite(STDERR, "not one entry per code\n");
        exit(1);
    }
}
foreach (['ok', 'blocked', 'stopped', 'unknown_item', 'own_item'] as $w) {
    if (($why[$w] ?? 0) === 0) {
        fwrite(STDERR, "no answer {$w} in the calls: the sample does not cover it\n");
        exit(1);
    }
}
// every statement the server received for one call, the snapshot's start and end included (PDO::exec is not seen by RecordingStatement):
// the session's Questions counter before and after (the second SHOW counts itself once)
$questions = static fn (): int => (int) $rec->pdo()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
$q0 = $questions();
$call($codesFor(0));
$sentPerCall = $questions() - $q0 - 1;
sort($ms);
$out['kernel_200'] = ['calls' => $opt['reps'], 'statements_sent_per_call' => $sentPerCall, 'median_ms' => round($ms[intdiv(count($ms), 2)], 2), 'max_ms' => round(end($ms), 2), 'min_ms' => round($ms[0], 2),
    'statements_per_call' => array_values(array_unique($st)), 'answers_by_why' => $why, 'statements' => $lastSql];

// the read alone
$svc = new Availability($rec);
$ms2 = [];
for ($n = 0; $n < $opt['reps']; $n++) {
    $codes = $codesFor($n);
    RecordingStatement::$sql = [];
    $t = hrtime(true);
    $svc->itemStock($hy, $codes);
    $ms2[] = (hrtime(true) - $t) / 1e6;
}
sort($ms2);
$out['read_200'] = ['median_ms' => round($ms2[intdiv(count($ms2), 2)], 2), 'max_ms' => round(end($ms2), 2), 'statements' => count(RecordingStatement::$sql)];

// EXPLAIN of the read's statements (one call's)
$codes = $codesFor(0);
$marks = implode(', ', array_fill(0, count($codes), '?'));
$explain = static function (string $sql, array $params) use ($db): array {
    return array_map(static fn (array $r): string => ($r['table'] ?? '-') . ':' . ($r['type'] ?? '-') . ':' . ($r['key'] ?? '-') . ':rows=' . ($r['rows'] ?? '?'),
        $db->all('EXPLAIN ' . $sql, $params));
};
$ids = array_map('intval', $db->column("SELECT id FROM sku WHERE code IN ({$marks})", $codes));
$im = implode(', ', array_fill(0, count($ids), '?'));
$out['explain'] = [
    'codes' => $explain("SELECT id, code, merged_into_sku_id FROM sku WHERE code IN ({$marks})", $codes),
    'merge_level' => $explain("SELECT id, code, merged_into_sku_id FROM sku WHERE id IN ({$im})", $ids),
    'owners' => $explain("SELECT sku_id, channel_id FROM item_owner WHERE to_at IS NULL AND sku_id IN ({$im})", $ids),
    'figure' => $explain('SELECT s.id, s.sell_policy, ' . Availability::availableSql('s.id', '?') . " AS avail FROM sku s WHERE s.id IN ({$im})", [$hy, ...$ids]),
    'cards' => $explain("SELECT sku_id FROM item_card WHERE sku_id IN ({$im}) ORDER BY sku_id", $ids),
];

// one connector run's worth: --writer distinct codes in calls of 200
$all = [];
for ($k = 0; count($all) < $opt['writer']; $k++) {
    $all[sprintf('CW-%06d', 1 + ($k * 17) % $opt['items'])] = true;
}
$t = hrtime(true);
$calls = 0;
foreach (array_chunk(array_keys($all), 200) as $chunk) {
    $call($chunk);
    $calls++;
}
$out['writer_run'] = ['codes' => count($all), 'calls' => $calls, 'total_ms' => round((hrtime(true) - $t) / 1e6, 2)];
$out['kernel_log'] = $logged;
$out['total_s'] = round(microtime(true) - $t0, 1);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
