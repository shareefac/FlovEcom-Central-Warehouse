<?php

declare(strict_types=1);

/**
 * CW-1301 (docs/decisions.md SP3): full-size timing of the supplier's price in force on the Reorder list. A dev tool for the CW TEST box only: it
 * runs in a slot copy against the slot's own test schema ONLY (cw_test_<CW_SLOT>, refused otherwise), which it drops, re-creates and migrates
 * first, fills with made-up rows (--items on the list, each at a main supplier; --lines lines of final deliveries, of which --billed are billed by
 * final supplier invoices), then measures
 *
 *  1. ReorderRefresh::all() twice (every line written; no line changed) and SupplierPrices::of() for the same items in the same chunks: the time
 *     the prices add to the refresh, and the statements it takes per chunk of 500 (counted, not estimated);
 *  2. the page's "stock on the website" view, worked out at each view for the whole list: ReorderList::lines() and SupplierPrices::of() for all of it;
 *  3. one order line's default (one product).
 *
 * Made-up rows only; nothing outside the test schema is read or written. Prints one JSON object.
 */

use CW\Clock;
use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Reorder\ReorderList;
use CW\Reorder\ReorderRefresh;
use CW\Reorder\ReorderSettings;
use CW\Settings;
use CW\Suppliers\SupplierPrices;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
date_default_timezone_set('UTC');

$opt = ['items' => 12000, 'lines' => 8000, 'billed' => 3000, 'suppliers' => 60];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--(items|lines|billed|suppliers)=([0-9]{1,6})$/', $a, $m) !== 1) {
        fwrite(STDERR, "usage: php tests/perf/supplier_prices_bench.php [--items=N] [--lines=N] [--billed=N] [--suppliers=N]\n");
        exit(2);
    }
    $opt[$m[1]] = (int) $m[2];
}
if (!str_starts_with(TestDb::name(), 'cw_test_')) {
    fwrite(STDERR, "refused: not a test schema\n");
    exit(3);
}
putenv('CW_DB_NAME=' . TestDb::name());
TestDb::reset();
$db = TestDb::db();
$out = ['opts' => $opt];
$batch = static function (Db $db, string $head, array $rows): void {
    foreach (array_chunk($rows, 1000) as $chunk) {
        $db->exec($head . ' VALUES ' . implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($chunk[0]), '?')) . ')')), array_merge(...$chunk));
    }
};
$now = Clock::now();
$day = static fn (int $ago): string => $now->modify("-{$ago} days")->format('Y-m-d');
$at = static fn (int $ago): string => $day($ago) . ' 10:00:00';
$db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
mt_srand(1301);

// ---- the list: items, their main supplier's item (4 of 5 with a price on file), a demand each, the website's stock ----------------------------
$sup = $sku = $si = $demand = $bal = [];
for ($s = 1; $s <= $opt['suppliers']; $s++) {
    $sup[] = [$s, sprintf('SUP-%06d', $s), "Bench supplier {$s}", 'active', $at(60), 'bench', 'bench'];
}
for ($i = 1; $i <= $opt['items']; $i++) {
    $sku[] = [$i, sprintf('Bench item %05d', $i), sprintf('CW-%06d', $i)];
    $upp = [1, 5, 10, 12][$i % 4];
    $price = $i % 5 === 0 ? null : sprintf('%.4f', mt_rand(100, 4000) / 100);
    $si[] = [$i, 1 + $i % $opt['suppliers'], $i, 'pack', $upp, 1, $price, $price === null ? null : $day(90), $price === null ? null : 'import', 'bench', 'bench'];
    $demand[] = [$i, $at(0), sprintf('%.4f', mt_rand(0, 30000) / 10000), '1.0000', 30, 90, 0, 0, 0, 0, 0, 200, '{}', '{}'];
    $bal[] = [$i, mt_rand(0, 60)];
}
$batch($db, 'INSERT INTO supplier (id, code, name, status, approved_at, created_actor, updated_actor)', $sup);
$batch($db, 'INSERT INTO sku (id, name, code)', $sku);
$batch($db, 'INSERT INTO supplier_item (id, supplier_id, sku_id, purchase_unit, units_per_pack, is_preferred, last_pack_price, last_price_on, last_price_source, created_actor, '
    . 'updated_actor)', $si);
$batch($db, 'INSERT INTO reorder_demand (sku_id, computed_at, rate, rate_raw_30, valid_days_short, valid_days_long, excluded_anomaly, excluded_promo, excluded_oos, excluded_other, '
    . 'capped_days, units_365, monthly, detail)', $demand);
$main = (int) $db->value("SELECT id FROM warehouse WHERE code = 'MAIN'");
$batch($db, 'INSERT INTO stock_balance (warehouse_id, sku_id, on_hand)', array_map(static fn (array $b): array => [$main, $b[0], $b[1]], $bal));

// ---- the deliveries: 20 lines each, of one supplier; the first --billed lines on a final invoice each delivery ------------------------------
$doc = $dl = $gr = $gl = $inv = $sl = [];
$id = 1000;
$hash = str_repeat('a', 64);
for ($n = 0; $n < $opt['lines']; $n += 20) {
    $supplier = 1 + intdiv($n, 20) % $opt['suppliers'];
    $ago = 1 + mt_rand(0, 80);
    $grn = $id++;
    $billed = $n < $opt['billed'];
    $doc[] = [$grn, 'GRN', "GRN-{$grn}", 'posted', $day($ago), 'bench', $at($ago), 'bench', $hash, 'approved'];
    $gr[] = [$grn, $supplier, $at($ago)];
    if ($billed) {
        $sinv = $id++;
        $doc[] = [$sinv, 'SINV', "SINV-{$sinv}", 'posted', $day($ago), 'bench', $at($ago), 'bench', $hash, 'approved'];
        $inv[] = [$sinv, 'invoice', $supplier];
    }
    for ($k = 1; $k <= 20 && $n + $k <= $opt['lines']; $k++) {
        // an item of this supplier (its number ends the items' own way: 1 + item % suppliers)
        $item = $supplier - 1 + $opt['suppliers'] * mt_rand(1, intdiv($opt['items'], $opt['suppliers']) - 1);
        $item = max(1, $item);
        $upp = [1, 5, 10, 12][$item % 4];
        $price = sprintf('%.4f', mt_rand(100, 4000) / 100);
        $dl[] = [$grn, $k, $item, 10 * $upp, $main];
        $gl[] = [$grn, $k, $item, $upp, 10, $price, 'In-Stock', 'last', 10 * $upp, 0, 0, 0, 0];
        if ($billed) {
            $dl[] = [$sinv, $k, $item, 10 * $upp, null];
            $sl[] = [$sinv, $k, 'goods', $upp, 10, $price, $grn, $k];
        }
    }
}
$batch($db, 'INSERT INTO document (id, doc_type, number, status, doc_date, created_actor, posted_at, posted_actor, posted_hash, review_state)', $doc);
$batch($db, 'INSERT INTO document_line (document_id, line_no, sku_id, qty, warehouse_id)', $dl);
$batch($db, 'INSERT INTO goods_receipt (document_id, supplier_id, received_at)', $gr);
$batch($db, 'INSERT INTO grn_line (document_id, line_no, supplier_item_id, units_per_pack, packs, pack_price, selling_mode, mode_source, accepted_units, verify_units, quarantine_units, '
    . 'refused_units, stamp_required)', $gl);
if ($inv !== []) {
    $batch($db, 'INSERT INTO supplier_invoice (document_id, kind, supplier_id)', $inv);
    $batch($db, 'INSERT INTO sinv_line (document_id, line_no, kind, units_per_pack, packs, pack_price, grn_document_id, grn_line_no)', $sl);
}
$db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
foreach (['sku', 'supplier_item', 'reorder_demand', 'stock_balance', 'document', 'document_line', 'goods_receipt', 'grn_line', 'supplier_invoice', 'sinv_line'] as $t) {
    $db->all("ANALYZE TABLE {$t}");
    $out['rows'][$t] = (int) $db->value("SELECT COUNT(*) FROM {$t}");
}

// ---- the measures ----------------------------------------------------------------------------------------------------------------------------
$ms = static function (callable $f): array {
    $t = hrtime(true);
    $r = $f();
    return [round((hrtime(true) - $t) / 1e6, 1), $r];
};
$rec = TestDb::connect();
$rec->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
$settings = new Settings($rec);
$pos = new PurchaseOrders($rec, new Documents($rec, DocumentHandlers::all($rec)));
$refresh = new ReorderRefresh($rec, $pos, $settings);
$list = new ReorderList($rec, $pos, $settings);
$prices = new SupplierPrices($rec);
$chunk = ReorderSettings::engine($settings)['chunk'];
$rows = $rec->all('SELECT supplier_id, sku_id, units_per_pack FROM supplier_item WHERE is_preferred = 1 AND is_active = 1 ORDER BY sku_id');

[$out['refresh']['first_ms'], $r] = $ms(static fn (): array => $refresh->all());
$out['refresh']['items'] = $r['items'];
$out['refresh']['chunk'] = $chunk;
[$out['refresh']['unchanged_ms'], $r] = $ms(static fn (): array => $refresh->all());
$out['refresh']['unchanged_rewritten'] = $r['changed'];
RecordingStatement::$sql = [];
[$out['refresh']['prices_ms'], $n] = $ms(static function () use ($rows, $prices, $chunk): int {
    $n = 0;
    foreach (array_chunk($rows, $chunk) as $c) {
        $n += count(array_filter($prices->of($c)));
    }
    return $n;
});
$out['refresh']['prices_statements'] = count(RecordingStatement::$sql);
$out['refresh']['with_a_price'] = $n;
$out['refresh']['from_a_delivery_or_invoice'] = count(array_filter($prices->of($rows), static fn (?array $p): bool => in_array($p['source'] ?? '', ['delivery', 'invoice'], true)));
RecordingStatement::$sql = [];
$prices->of(array_slice($rows, 0, 500));
$out['statements_per_500'] = count(RecordingStatement::$sql);
[$out['site_view']['lines_ms'], $l] = $ms(static fn (): array => $list->lines(ReorderList::filters(['stock' => 'site', 'show' => 'all'])));
$out['site_view']['lines'] = count($l);
[$out['site_view']['prices_ms']] = $ms(static fn (): array => $prices->of($rows));
RecordingStatement::$sql = [];
[$out['one_line_ms']] = $ms(static fn (): ?array => $prices->one((int) $rows[7]['supplier_id'], (int) $rows[7]['sku_id'], 1));
$out['peak_mb'] = round(memory_get_peak_usage(true) / 1048576);
$out['limit_ms'] = 3000;
$out['ok'] = $out['refresh']['prices_ms'] < 3000 && $out['site_view']['prices_ms'] < 3000;
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
exit($out['ok'] ? 0 : 1);
