<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Db;
use CW\Profit\OwnerDashboard;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Tests\Support\IntegrationTestCase;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1198 (the lead, 1 Dec 2026, after the year-size benchmark: the Dashboard's two product lists took 1.2-2.0 s each at 93 days): ONE read for
 * both lists, the totals by item first (ids only), the names after for the rows shown; and the lists are exactly what they were (Profit by
 * product's own rows: breakdown() by profit and by profit_low), for the best and the worst, ties, refunds, a shop's own goods, gifts and the
 * shop filter, by product, brand and supplier.
 */
final class TopAndBottomTest extends IntegrationTestCase
{
    /** Today's lists (the read before the rewrite): Profit by product's rows by profit and by the lowest profit, cut as the Dashboard cuts them. @return array<string, mixed> */
    private static function before(ProfitViews $v, string $from, string $to, ?int $store, string $by): array
    {
        $top = array_values(array_filter($v->breakdown($from, $to, $store, $by, 'profit')['rows'], static fn (array $r): bool => $r['f']['profit'] > 0));
        $low = array_values(array_filter($v->breakdown($from, $to, $store, $by, 'profit_low')['rows'], static fn (array $r): bool => $r['f']['profit'] < 0));
        $gift = static fn (array $r): bool => $r['f']['units'] > 0 && $r['f']['goods'] < OwnerDashboard::GIFT_PENCE * $r['f']['units'];
        // "Needs a look": the PRODUCTS that lost money, whatever the list (the final reviews of f2b4b0c3, Codex 10, Fable M1 and L1)
        $products = array_values(array_filter($v->breakdown($from, $to, $store, 'product', 'profit_low')['rows'], static fn (array $r): bool => $r['f']['profit'] < 0));
        return ['top' => array_slice($top, 0, 10), 'losses' => array_slice($low, 0, 10),
            'losses_no_gifts' => array_slice(array_values(array_filter($low, static fn (array $r): bool => !$gift($r))), 0, 10),
            'lost' => array_sum(array_map(static fn (array $r): int => $r['f']['profit'], $products)), 'lost_count' => count($products)];
    }

    public function testOneReadForBothListsAndTheSameListsAsBefore(): void
    {
        $a = (int) self::$db->insert("INSERT INTO channel (code, name, mode) VALUES ('tb_a', 'TB A', 'off')");
        $b = (int) self::$db->insert("INSERT INTO channel (code, name, mode) VALUES ('tb_b', 'TB B', 'off')");
        $skus = [];
        for ($i = 0; $i < 40; $i++) {
            $skus[$i] = self::makeSku(sprintf('TB item %02d', $i));
            // brands: four and none
            self::$db->exec('UPDATE sku SET brand = ? WHERE id = ?', [['Alpha', 'Beta', 'Gamma', 'Delta', ''][$i % 5], $skus[$i]]);
        }
        $row = static fn (int $ch, string $d, int $sku, int $units, int $sale, int $cost, int $ownSale = 0, int $ownCost = 0): bool => self::$db->exec(
            'INSERT INTO profit_item_day (channel_id, day, sku_id, units, sale_ex, cost, own_units, own_sale_ex, own_cost) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$ch, $d, $sku, $units, $sale, $cost, $ownSale > 0 ? 1 : 0, $ownSale, $ownCost]) >= 0;
        foreach ($skus as $i => $sku) {
            // the best and the worst: profits from +3,900 to -3,900; every fifth item the same profit as the one before (ties)
            $p = ($i % 5 === 4 ? 19 - ($i - 1) : 19 - $i) * 200;
            $row($a, '2026-11-02', $sku, 2, 5000 + max(0, $p), 5000 - min(0, $p));
            // a refund day (a negative sale) for some, and the other shop's sales of others
            if ($i % 7 === 0) {
                $row($a, '2026-11-20', $sku, -1, -1500, -400);
            }
            if ($i % 3 === 0) {
                $row($b, '2026-11-05', $sku, 1, 900, 1200);
            }
        }
        // gifts: sold under 5p a unit at a loss; a shop's own goods (taken off ours)
        $row($a, '2026-11-03', $skus[0], 100, 100, 900);
        $row($a, '2026-11-03', $skus[1], 10, 300, 200, 300, 200);
        $v = new ProfitViews(self::$db);
        foreach ([['2026-11-01', '2026-11-30', $a], ['2026-11-01', '2026-11-30', null], ['2026-11-02', '2026-11-04', $a], ['2026-11-05', '2026-11-05', $b]] as [$from, $to, $store]) {
            foreach (['product', 'brand', 'supplier'] as $by) {
                $now = ProfitDays::snapshot(self::$db, static fn (): array => $v->topAndBottom($from, $to, $store, $by));
                self::assertSame(self::before($v, $from, $to, $store, $by), $now, "{$by} {$from}..{$to} store " . var_export($store, true));
            }
        }
        // ONE read of the item days for both lists; the names after it, of the rows shown only
        $db = Db::connect(TestDb::config()->dbApp()->withDatabase(TestDb::name()));
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        RecordingStatement::$sql = [];
        ProfitDays::snapshot($db, static fn (): array => (new ProfitViews($db))->topAndBottom('2026-11-01', '2026-11-30', $a, 'product'));
        $reads = array_values(array_filter(RecordingStatement::$sql, static fn (string $s): bool => str_contains($s, 'profit_item_day')));
        self::assertCount(1, $reads, "one read of the item days for both lists:\n" . implode("\n", RecordingStatement::$sql));
        $names = array_values(array_filter(RecordingStatement::$sql, static fn (string $s): bool => str_contains($s, 'FROM sku') && !str_contains($s, 'profit_item_day')));
        self::assertCount(1, $names, 'the names in one read after it');
        self::assertStringContainsString('IN (', $names[0], 'of the rows shown only');
    }

    /**
     * The final reviews of f2b4b0c3 (Codex 10, Fable M1 and L1): more than 300 products lost money, the 305 worst of them gifts. "Needs a look"
     * counts and sums ALL the products that lost money (by brand too: products, never brands), and the list without gifts still shows the
     * products that are not gifts (gifts ranked apart before the cut).
     */
    public function testMoreThan300LosingProductsAndGiftsRankedApartBeforeTheCut(): void
    {
        $ch = (int) self::$db->insert("INSERT INTO channel (code, name, mode) VALUES ('tb_m', 'TB M', 'off')");
        $lost = 0;
        $rows = [];
        for ($i = 0; $i < 308; $i++) {
            $sku = self::makeSku(sprintf('TB loss %03d', $i));
            // 305 gifts (100 units at 1p each, a loss of £90 to £93) and 3 ordinary products losing £1 to £3
            [$units, $sale, $cost] = $i < 305 ? [100, 100, 9100 + $i] : [1, 1000, 1100 + 100 * ($i - 305)];
            $rows[] = sprintf('(%d, \'2026-11-02\', %d, %d, %d, %d)', $ch, $sku, $units, $sale, $cost);
            $lost += $sale - $cost;
        }
        self::$db->exec('INSERT INTO profit_item_day (channel_id, day, sku_id, units, sale_ex, cost) VALUES ' . implode(', ', $rows));
        $v = new ProfitViews(self::$db);
        foreach (['product', 'brand', 'supplier'] as $by) {
            $now = ProfitDays::snapshot(self::$db, static fn (): array => $v->topAndBottom('2026-11-01', '2026-11-30', $ch, $by));
            self::assertSame(308, $now['lost_count'], "{$by}: every product that lost money, beyond the 300 rows of a page");
            self::assertSame($lost, $now['lost'], "{$by}: their losses in all");
        }
        $p = ProfitDays::snapshot(self::$db, static fn (): array => $v->topAndBottom('2026-11-01', '2026-11-30', $ch, 'product'));
        self::assertSame(['TB loss 307', 'TB loss 306', 'TB loss 305'], array_column($p['losses_no_gifts'], 'label'), 'the products that are not gifts, though 305 gifts lose more');
        self::assertCount(10, $p['losses'], 'with the gifts: the 10 worst');
    }
}
