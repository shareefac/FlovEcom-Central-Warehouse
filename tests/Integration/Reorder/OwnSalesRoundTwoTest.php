<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Caller;
use CW\Reorder\DemandBuilder;
use CW\Reorder\DemandMath;
use CW\Reorder\ReorderJobs;
use CW\Reorder\SalesFold;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1211 round 2 (the lead's decisions G1-G11 of 11 Dec 2026; docs/decisions.md PG32-PG36), each a test that fails on the round-1 tip:
 *   G1  a ledger row of a day whose id lies outside the day's id window is read, never skipped (the record and the stock days)
 *   G2  a day on which a named store's record holds no sale at all is no data, also after the store comes back
 *   G3  no build from incomplete folds (a rule-1 day, a stock day missing), nothing recorded when refused; a stopped fold still builds to its day
 *   G4  sold out per store: a pack listing with less than its pack, a second warehouse with no balance
 *   G6  the spike cap of a pack listing in its own units: ten five-packs over 28 days count 25 warehouse units, as before
 *   G7  a build publishes its coverage with the demand (the job row written in the build's own transaction)
 *   G8  with no store named the stock fold is not needed: no stock day due, no wait, the import-only build runs
 *   G10 one read of the stock rows a chunk for stores sharing a warehouse, one of the stock dates a build
 *   G11 the item page takes the stores' days of the last good build (no connect moments, no record totals read)
 */
final class OwnSalesRoundTwoTest extends ReorderTestCase
{
    private const CLOCK = '2026-10-14 05:00:00'; // 06:00 UK (summer time): yesterday is 13 Oct

    private static function at(string $utc): \Closure
    {
        return static fn (): \DateTimeImmutable => new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    private function store(string $code, string $kind = 'site'): Caller
    {
        $site = $this->site($code, $kind === 'site' ? 'live' : 'shadow');
        if ($kind === 'orders_only') {
            self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        }
        return $site;
    }

    private function order(Caller $site, string $ref, string $variant, int $units, string $utc): void
    {
        $ids = [];
        for ($i = 1; $i <= $units; $i++) {
            $ids[] = "{$ref}-u{$i}";
        }
        $ordersOnly = self::$db->value('SELECT kind FROM channel WHERE id = ?', [$site->channelId]) === 'orders_only';
        $this->ok($this->commit($site, $ref, [self::line($variant, ...$ids)], $ordersOnly ? 'unreserved' : 'reserved'));
        self::$db->exec('UPDATE stock_ledger SET created_at = ? WHERE channel_id = ? AND order_ref = ?', [$utc, $site->channelId, $ref]);
        self::$db->exec('UPDATE reservation SET created_at = ? WHERE channel_id = ? AND order_ref = ?', [$utc, $site->channelId, $ref]);
    }

    /** A store's everyday sales of another item (so no day of its record is empty, G2): 1 unit of $variant on each day of [$from, $to] (October). */
    private function everyDay(Caller $site, string $variant, int $from, int $to, string $prefix = 'f'): void
    {
        for ($d = $from; $d <= $to; $d++) {
            $this->order($site, "{$prefix}{$d}", $variant, 1, sprintf('2026-10-%02d 09:00:00', $d));
        }
    }

    private function t0(Caller $site, string $utc): void
    {
        self::$db->exec('INSERT INTO channel_opening (channel_id, t0_at, t0_last_order_id) VALUES (?, ?, 1)', [$site->channelId, $utc]);
    }

    /** @return array<string, mixed> */
    private function lineOf(int $sku, string $store): array
    {
        return array_column($this->demandOf($sku)['detail']['listings'], null, 'channel')[$store];
    }

    /**
     * G1: an order of 5 Oct whose stock rows come after 1,100 rows of 7 Oct in id order (a long statement's rows): the day's id window misses
     * it; the index-only check of the day's times reads it. The record of the 5th holds it, and the stock of the 4th ended with its 3 units
     * (not sold out).
     */
    public function testG1ARowOutsideTheDaysIdWindowIsReadNeverSkipped(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $x = $this->item('legacy', 3, 'Late id item');
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-09-26 00:00:00' WHERE sku_id = ?", [$x]);
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        self::$db->exec('SET SESSION cte_max_recursion_depth = 5000');
        self::$db->exec("INSERT INTO sku (name) WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i + 1 FROM n WHERE i < 1100) SELECT CONCAT('Bulk G1 ', i) FROM n");
        self::$db->exec("UPDATE sku SET code = CONCAT('CW-', LPAD(id, 6, '0')) WHERE code IS NULL");
        $bulk = array_map('intval', self::$db->column("SELECT id FROM sku WHERE name LIKE 'Bulk G1 %' ORDER BY id"));
        $first = (int) (self::$db->value('SELECT MAX(id) FROM stock_ledger') ?? 0);
        $this->ok($this->moves->record(self::staff(), ['type' => 'goods_in', 'warehouse' => 'MAIN', 'doc_ref' => 'DOC-G1',
            'lines' => array_map(static fn (int $id): array => ['sku_id' => $id, 'qty' => 1], $bulk)], $this->key('bulk')));
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-10-07 10:00:00' WHERE id > ? AND sku_id <> ?", [$first, $x]);
        $this->order($vpg, 'b1', '901', 3, '2026-10-05 20:00:00'); // its rows' ids come after the 1,100 of the 7th
        self::assertGreaterThan(SalesFold::ID_SLACK, (int) self::$db->value("SELECT MIN(id) FROM stock_ledger WHERE order_ref = 'b1'")
            - (int) self::$db->value("SELECT MIN(id) FROM stock_ledger WHERE created_at >= '2026-10-06 00:00:00'"), 'the fixture: outside the window');
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        self::assertSame(3, (int) self::$db->value("SELECT units FROM reorder_sales_day WHERE external_variant_id = '901' AND sale_date = '2026-10-05'"),
            'the 5th\'s order is in the record');
        $oos = array_map('strval', self::$db->column('SELECT stock_date FROM reorder_stock_day WHERE sku_id = ? AND oos = 1 ORDER BY stock_date', [$x]));
        self::assertSame(DemandMath::date(DemandMath::day('2026-10-05')), $oos[0] ?? null, 'sold out from the end of the 5th, not before: the 4th ended with 3');
        self::assertNotContains('2026-10-04', $oos);
    }

    /**
     * G2: Electrofag sells every day 2-5 Oct, then nothing reaches CW 6-17 Oct (its link was down), then one order on the 18th. The 6th-17th
     * held no sale at all in its record: they stay no data after it comes back (5 units in 5 days, at least 7: 0.7143), never 12 days of 0.
     */
    public function testG2ADayWithNoSaleAtAllIsNoDataAlsoAfterTheStoreComesBack(): void
    {
        $x = $this->item('legacy', 1000, 'Outage item');
        $vpg = $this->store('vapeandgo');
        $ef = $this->store('electrofag');
        $this->listing($vpg, '901', $x);
        $this->listing($ef, 'EF9', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 18; $d++) {
            $this->order($vpg, "v{$d}", '901', 1, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->order($ef, 'e1', 'EF9', 1, '2026-10-01 10:00:00'); // the connect moment
        for ($d = 2; $d <= 5; $d++) {
            $this->order($ef, "e{$d}", 'EF9', 1, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->order($ef, 'e18', 'EF9', 1, '2026-10-18 12:00:00');
        $this->setting('reorder.own_sales_stores', '"vapeandgo,electrofag"');
        $clock = '2026-10-19 05:00:00';
        (new SalesFold(self::$db, null, self::at($clock)))->run();
        (new DemandBuilder(self::$db, null, self::at($clock)))->rebuild();
        $l = $this->lineOf($x, 'electrofag');
        self::assertSame(['0.7143', 5, '2026-10-18'], [$l['rate'], (int) $l['valid_long'], $l['window_end']], 'the 2nd-5th and the 18th');
        self::assertSame(74 + 12, (int) $l['excluded']['nodata'], '20 Jul - 1 Oct before it connected, and the 12 days of no sale at all');
        $c = array_column((new DemandBuilder(self::$db, null, self::at($clock)))->channels(), null, 'code')['electrofag'];
        self::assertSame([false, false], [DemandBuilder::covered($c, DemandMath::day('2026-10-06')), DemandBuilder::covered($c, DemandMath::day('2026-10-17'))]);
        self::assertSame([true, true], [DemandBuilder::covered($c, DemandMath::day('2026-10-05')), DemandBuilder::covered($c, DemandMath::day('2026-10-18'))]);
    }

    /**
     * G3: a build waits for complete folds. A day still of rule 1 (the rollout's refold) or a stock day not worked out yet: every path refuses
     * (fold_behind) and writes nothing; the schedule says "waiting for the fold". A fold that stopped but is complete to its newest day builds
     * to that day. The build says which fold days it used.
     */
    public function testG3NoBuildFromIncompleteFoldsAndNothingRecordedWhenRefused(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $x = $this->item('legacy', 1000, 'Gate item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 13; $d++) {
            $this->order($vpg, "v{$d}", '901', 2, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $b = ReorderJobs::record(self::$db, 'demand', self::at(self::CLOCK), static fn (): array => (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild());
        self::assertSame(['sales_to' => '2026-10-13', 'stock_to' => '2026-10-13', 'rule' => SalesFold::RULE], $b['folds'], 'the fold days the build used');
        $job = static fn (): array => (array) self::$db->one("SELECT started_at, finished_at, ok_at, runs, error FROM reorder_job WHERE job = 'demand'");
        $before = $job();
        // a day of rule 1 (folded by an older code: the rollout, or the rollback build)
        self::$db->exec("UPDATE reorder_fold_day SET fold_rule = 1 WHERE fold_date = '2026-10-09'");
        self::assertSame('sales', (new SalesFold(self::$db, null, self::at(self::CLOCK)))->incomplete());
        self::refused(409, 'fold_behind', static fn () => (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild());
        self::refused(409, 'fold_behind', static fn () => ReorderJobs::record(self::$db, 'demand', self::at('2026-10-14 06:00:00'),
            static fn (): array => (new DemandBuilder(self::$db, null, self::at('2026-10-14 06:00:00')))->rebuild()));
        self::assertSame($before, $job(), 'a refused build writes nothing (the scheduled build is not held back)');
        self::$db->exec("UPDATE reorder_fold_day SET fold_rule = 2 WHERE fold_date = '2026-10-09'");
        // a stock day not worked out
        self::$db->exec("DELETE FROM reorder_stock_fold WHERE stock_date = '2026-10-11'");
        self::assertSame('stock', (new SalesFold(self::$db, null, self::at(self::CLOCK)))->incomplete());
        self::refused(409, 'fold_behind', static fn () => (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild());
        $jobs = new ReorderJobs(self::$db, $this->pos, null, self::at('2026-10-14 06:00:00'));
        $r = $jobs->scheduled(true);
        self::assertTrue(is_array($r['fold']), 'the fold works the missing stock day out first');
        self::assertTrue(is_array($r['demand']), 'then the build runs');
        // the fold stops (no day after the 13th) but is complete to it: a build ten days later still works out to the 13th
        $late = ReorderJobs::record(self::$db, 'demand', self::at('2026-10-23 05:00:00'), static fn (): array => (new DemandBuilder(self::$db, null,
            self::at('2026-10-23 05:00:00')))->rebuild());
        self::assertSame(['from' => '2026-10-02', 'to' => '2026-10-13'], $late['channels']['vapeandgo']);
    }

    /**
     * G4: sold out per store, from the figure of the warehouse it sells from (a store has exactly one: uq_channel_one_sellable), against the
     * smallest pack of its listings. (a) A pack of 5 with 2 left at the day's end cannot sell a pack: sold out. (b) The same item sold by
     * Vape Big from a second building, MAIN2 (at 0), and by Electrofag from MAIN (plenty): sold out at Vape Big only.
     */
    public function testG4SoldOutPerStoreAPackBelowItsSizeAndTheStoresOwnWarehouse(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $p = $this->item('legacy', 12, 'Five pack item');
        $s = $this->item('legacy', 1000, 'Two stores item');
        $f = $this->item('legacy', 1000, 'Filler item');
        $vb = $this->store('vapebig');
        $ef = $this->store('electrofag');
        self::$db->exec("INSERT INTO warehouse (code, name, is_sellable) VALUES ('MAIN2', 'Second building', 1)");
        $verify = self::warehouseId('MAIN2');
        self::$db->exec('UPDATE channel_warehouse SET warehouse_id = ? WHERE channel_id = ?', [$verify, $vb->channelId]); // Vape Big sells from MAIN2
        $this->book('goods_in', $s, 3, 'MAIN2');
        $this->book('goods_in', $p, 12, 'MAIN2');
        $this->book('goods_in', $f, 1000, 'MAIN2');
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-09-26 00:00:00' WHERE sku_id IN (?, ?, ?)", [$p, $s, $f]);
        $this->listing($vb, 'P5', $p, 5);
        $this->listing($vb, 'S1', $s);
        $this->listing($vb, 'F1', $f);
        $this->listing($ef, 'SE', $s);
        $this->listing($ef, 'FE', $f);
        $this->order($vb, 'c1', 'F1', 1, '2026-10-01 09:00:00'); // the connect moments
        $this->order($ef, 'd1', 'FE', 1, '2026-10-01 09:30:00');
        $this->everyDay($vb, 'F1', 2, 13);
        $this->everyDay($ef, 'FE', 2, 13, 'g');
        $this->order($vb, 'p2', 'P5', 2, '2026-10-02 12:00:00'); // 10 of MAIN2's 12: 2 left from the 2nd
        $this->order($vb, 's2', 'S1', 3, '2026-10-02 12:00:00'); // 3 of MAIN2's 3: 0 left from the 2nd
        $this->order($ef, 's3', 'SE', 3, '2026-10-02 13:00:00'); // MAIN keeps 997
        $this->setting('reorder.own_sales_stores', '"vapebig,electrofag"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        self::assertSame(2, (int) self::$db->value("SELECT available FROM reorder_stock_day WHERE sku_id = ? AND warehouse_id = ? AND stock_date = '2026-10-05'",
            [$p, $verify]), 'the pack item kept while below its pack (5)');
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        self::assertSame(11, (int) $this->lineOf($p, 'vapebig')['excluded']['oos'], 'the pack: the 3rd-13th sold out (2 left, a pack is 5)');
        self::assertSame(11, (int) $this->lineOf($s, 'vapebig')['excluded']['oos'], 'Vape Big\'s warehouse at 0');
        self::assertSame(0, (int) $this->lineOf($s, 'electrofag')['excluded']['oos'], 'Electrofag sells from MAIN, which has plenty');
    }

    /**
     * G6: Vape Big sells ten five-packs on one day of 28 (every day sells something else). The spike cap is the listing's, in its own units as
     * before: max(5, ceil(4 x 10 / 28)) = 5 packs = 25 warehouse units; the rate is 25 / 28 (not a cap of 8 warehouse units).
     */
    public function testG6TheSpikeCapOfAPackListingIsInItsOwnUnits(): void
    {
        $x = $this->item('legacy', 1000, 'Ten packs item');
        $f = $this->item('legacy', 1000, 'Filler item');
        $vb = $this->store('vapebig');
        $this->listing($vb, 'P5', $x, 5);
        $this->listing($vb, 'F1', $f);
        $this->order($vb, 'c0', 'F1', 1, '2026-09-15 09:00:00'); // the connect moment: its record from the 16th
        for ($d = 16; $d <= 30; $d++) {
            $this->order($vb, "s{$d}", 'F1', 1, sprintf('2026-09-%02d 09:00:00', $d));
        }
        $this->everyDay($vb, 'F1', 1, 13);
        $this->order($vb, 'big', 'P5', 10, '2026-09-16 12:00:00');
        $this->setting('reorder.own_sales_stores', '"vapebig"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $l = $this->lineOf($x, 'vapebig');
        self::assertSame([50, 28, 1], [(int) $l['units_365'], (int) $l['valid_long'], (int) $l['capped']], '16 Sep - 13 Oct: 28 days; the one day capped');
        $r = DemandMath::halfUpDiv(25 * 10_000, 28);
        self::assertSame(DemandMath::e4($r), $l['rate'], '25 warehouse units in 28 days (both windows), as before');
    }

    /** G7: a build writes the demand job's success and its coverage itself, in its own transaction (no recording wrapper needed). */
    public function testG7ABuildPublishesItsCoverageWithTheDemand(): void
    {
        $x = $this->item('legacy', 1000, 'Publish item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 13; $d++) {
            $this->order($vpg, "v{$d}", '901', 1, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        self::$db->exec("DELETE FROM reorder_job WHERE job = 'demand'");
        $b = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $row = (array) self::$db->one("SELECT ok_at, error, CAST(result AS CHAR) AS r FROM reorder_job WHERE job = 'demand'");
        self::assertSame([$b['computed_at'], null], [$row['ok_at'], $row['error']]);
        self::assertEquals($b['coverage'], json_decode((string) $row['r'], true)['coverage'], 'the same coverage (MySQL keeps a JSON object\'s keys in its own order)');
        self::assertSame($b['computed_at'], (string) self::$db->value('SELECT MAX(computed_at) FROM reorder_demand'), 'the figures and the coverage of the same build');
    }

    /**
     * G8: with no store named (the undo), no stock day is due and nothing waits for the record: the forced refresh builds the import-only
     * demand, the stock days are never worked out. Named again: the stock days are due and the build waits for them.
     */
    public function testG8WithNoStoreNamedTheStockFoldIsNotNeeded(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $x = $this->item('legacy', 1000, 'Undo item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->history($vpg->channelId, '2026-07-01', '2026-09-30', self::daily('901', '2026-07-01', '2026-09-30', 4));
        $this->t0($vpg, '2026-10-01 09:00:00');
        $this->order($vpg, 'v2', '901', 2, '2026-10-02 12:00:00');
        $this->setting('reorder.own_sales_stores', '""');
        $fold = new SalesFold(self::$db, null, self::at(self::CLOCK));
        self::assertSame([[], null], [$fold->stockDue(3), $fold->incomplete()]);
        $r = (new ReorderJobs(self::$db, $this->pos, null, self::at(self::CLOCK)))->scheduled(true);
        self::assertTrue(is_array($r['demand']));
        self::assertSame(['vapeandgo' => ['from' => '2026-07-01', 'to' => '2026-09-30']], $r['demand']['channels'], 'the import alone');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM reorder_stock_fold'), 'no stock day worked out');
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $named = new SalesFold(self::$db, null, self::at(self::CLOCK));
        self::assertCount(13, $named->stockDue(3));
        self::assertSame('stock', $named->incomplete());
    }

    /**
     * H1 (the tester's round-2 landing check, its test H): reorder.own_stock_from is the off-switch and the start of CW's own sold-out days in
     * the demand. Vape and Go sells 5 a day 1-20 Oct of an item with 100 (sold out from the end of the 20th, nothing sold 21-27 Oct) and
     * something else every day. From 1 Oct: the week left out, 5.0000 a day. From 25 Oct: only the 25th-27th left out, 100 units in 24 days.
     * Empty (switched off, the days already worked out left in place): no sold-out day, 100 units in 27 days = 3.7037.
     */
    public function testH1OwnStockFromSwitchesAndLimitsCwsSoldOutDays(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $x = $this->item('legacy', 100, 'Sold out for a week');
        $y = $this->item('legacy', 1000, 'Keeps selling');
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-09-01 00:00:00' WHERE sku_id IN (?, ?)", [$x, $y]);
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->listing($vpg, '902', $y);
        $this->t0($vpg, '2026-09-30 09:00:00');
        for ($d = 1; $d <= 20; $d++) {
            $this->order($vpg, "h{$d}", '901', 5, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->everyDay($vpg, '902', 1, 27, 'y');
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $clock = self::at('2026-10-28 06:00:00');
        (new SalesFold(self::$db, null, $clock))->run();
        $rate = function () use ($clock, $x): array {
            (new DemandBuilder(self::$db, null, $clock))->rebuild();
            $l = $this->lineOf($x, 'vapeandgo');
            return [$l['rate'], (int) $l['excluded']['oos']];
        };
        self::assertSame(['5.0000', 7], $rate(), 'from 1 Oct: the sold-out week (21st-27th) left out');
        $this->setting('reorder.own_stock_from', '"2026-10-25"');
        self::assertSame([DemandMath::e4(DemandMath::halfUpDiv(100 * 10_000, 24)), 3], $rate(), 'from 25 Oct: only the 25th-27th left out');
        $this->setting('reorder.own_stock_from', '""');
        self::assertSame(['3.7037', 0], $rate(), 'switched off: no sold-out day, the worked-out days left in place unused');
        self::assertSame(27, (int) self::$db->value('SELECT COUNT(*) FROM reorder_stock_fold'), 'the stock days stay (nothing deleted)');
    }

    /**
     * G10, G11: three stores on MAIN: a build reads the stock dates once and each chunk's stock rows once; the item page then reads no connect
     * moment, no reservation and no record totals (the stores' days of the last good build).
     */
    public function testG10G11OneStockReadForStoresSharingAWarehouseAndTheItemPageReusesTheBuild(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $x = $this->item('legacy', 1000, 'Shared item');
        $vpg = $this->store('vapeandgo');
        $ef = $this->store('electrofag');
        $vb = $this->store('vapebig');
        $this->listing($vpg, '901', $x);
        $this->listing($ef, 'EF9', $x);
        $this->listing($vb, 'VB9', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        $this->order($ef, 'e1', 'EF9', 1, '2026-10-01 10:00:00');
        $this->order($vb, 'b1', 'VB9', 1, '2026-10-01 11:00:00');
        foreach ([[$vpg, '901', 'v'], [$ef, 'EF9', 'e'], [$vb, 'VB9', 'b']] as [$site, $v, $prefix]) {
            for ($d = 2; $d <= 13; $d++) {
                $this->order($site, "{$prefix}{$d}", $v, 1, sprintf('2026-10-%02d 12:00:00', $d));
            }
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo,electrofag,vapebig"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        RecordingStatement::$sql = [];
        (new DemandBuilder($rec, null, self::at(self::CLOCK)))->rebuild();
        $sql = RecordingStatement::$sql;
        self::assertCount(1, array_filter($sql, static fn (string $s): bool => str_contains($s, 'FROM reorder_stock_day')), 'the stock rows once (one chunk, one warehouse)');
        self::assertCount(1, array_filter($sql, static fn (string $s): bool => str_contains($s, 'SELECT stock_date FROM reorder_stock_fold')), 'the stock dates once');
        RecordingStatement::$sql = [];
        $item = (new DemandBuilder($rec, null, self::at(self::CLOCK)))->item($x);
        $sql = RecordingStatement::$sql;
        self::assertSame($this->demandOf($x)['rate'], DemandMath::e4($item['rate_e4']), 'the item page = the build');
        foreach (['channel_opening', 'MIN(created_at) FROM reservation', 'HAVING SUM(units)', 'MAX(sale_date)', 'reorder_fold_day'] as $t) {
            self::assertSame([], array_values(array_filter($sql, static fn (string $s): bool => str_contains($s, $t))), "the item page reads no {$t}");
        }
    }
}
