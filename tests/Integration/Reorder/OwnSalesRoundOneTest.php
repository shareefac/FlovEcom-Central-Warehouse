<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Caller;
use CW\Reorder\DemandBuilder;
use CW\Reorder\DemandMath;
use CW\Reorder\ReorderJobs;
use CW\Reorder\ReorderList;
use CW\Reorder\SalesFold;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1211 round 1 (the lead's decisions D1-D14 of 11 Dec 2026; docs/decisions.md PG24-PG30), each a test that fails on the round-0 tip:
 *   D1  CW's own out-of-stock days (the end-of-day available at or below 0 in the store's warehouse) are left out for a named store
 *   D2  a silent named store: its days after its last sale are "no data", and the header names it
 *   D4  the record's boundary goes by the ORDER's day (placed, else paid, else first seen), never the commit's
 *   D5  a named store's window and warning end on its last own day, whatever a later import says
 *   D6  imported promotions and sold-out days stop at the day before the record
 *   D7  old days keep the pack size they were sold in (warehouse units as sold)
 *   D8  a store's listings of one item are one line (summed day by day before the rate)
 *   D9  the header reads the last GOOD build and says when the latest failed
 *   D12 the header reads its coverage once (no record, no reservations) once a build ran; D13 no import read for a store with none
 *   D14 an item's 12 months follow its own stores (a store named elsewhere never moves them)
 */
final class OwnSalesRoundOneTest extends ReorderTestCase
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

    /** One paid order; its stock rows at $utc, its reservation (first seen) at $seen ?? $utc. */
    private function order(Caller $site, string $ref, string $variant, int $units, string $utc, ?string $seen = null): void
    {
        $ids = [];
        for ($i = 1; $i <= $units; $i++) {
            $ids[] = "{$ref}-u{$i}";
        }
        $ordersOnly = self::$db->value('SELECT kind FROM channel WHERE id = ?', [$site->channelId]) === 'orders_only';
        $this->ok($this->commit($site, $ref, [self::line($variant, ...$ids)], $ordersOnly ? 'unreserved' : 'reserved'));
        self::$db->exec('UPDATE stock_ledger SET created_at = ? WHERE channel_id = ? AND order_ref = ?', [$utc, $site->channelId, $ref]);
        self::$db->exec('UPDATE reservation SET created_at = ? WHERE channel_id = ? AND order_ref = ?', [$seen ?? $utc, $site->channelId, $ref]);
    }

    private function t0(Caller $site, string $utc): void
    {
        self::$db->exec('INSERT INTO channel_opening (channel_id, t0_at, t0_last_order_id) VALUES (?, ?, 1)', [$site->channelId, $utc]);
    }

    /** @return array<string, mixed> the item's listing line of a store in the stored demand */
    private function lineOf(int $sku, string $store): array
    {
        return array_column($this->demandOf($sku)['detail']['listings'], null, 'channel')[$store];
    }

    private static function header(string $utc): array
    {
        $pos = new \CW\PurchaseOrders\PurchaseOrders(self::$db, new \CW\Documents\Documents(self::$db, \CW\Documents\DocumentHandlers::all(self::$db)));
        return (new ReorderList(self::$db, $pos, null, self::at($utc)))->header();
    }

    /** A demand build recorded as the nightly's (reorder_job `demand`), as every build path does since D9. @return array<string, mixed> */
    private static function recordedBuild(string $utc): array
    {
        return ReorderJobs::record(self::$db, 'demand', self::at($utc), static fn (): array => (new DemandBuilder(self::$db, null, self::at($utc)))->rebuild());
    }

    /**
     * D1: Vape and Go (T0 1 Oct) sells 4 a day 2-6 Oct of an item with 20 in stock; from the end of the 6th CW has none (the 20 are all sold)
     * until a delivery of 50 on the 11th; 2 sell on the 12th. CW's own stock says the 6th-10th ended at 0: the 7th-10th (no sale) are left out
     * as sold out, exactly as the imported sold-out days are: 22 units in 8 days, not in 12. A day worked out again with a different end
     * (the delivery booked earlier) sets its row to not sold out; nothing is deleted.
     */
    public function testD1CwsOwnOutOfStockDaysAreLeftOut(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $x = $this->item('legacy', 20, 'Sold out item');
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-09-26 00:00:00' WHERE sku_id = ?", [$x]); // the 20 came in on 26 Sep (the row's own time is now)
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 6; $d++) {
            $this->order($vpg, "v{$d}", '901', 4, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $z = $this->item('legacy', 1000, 'Everyday item'); // round 2 (G2): the store sells something every day
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-09-26 00:00:00' WHERE sku_id = ?", [$z]);
        $this->listing($vpg, 'Z1', $z);
        for ($d = 2; $d <= 13; $d++) {
            $this->order($vpg, "z{$d}", 'Z1', 1, sprintf('2026-10-%02d 08:00:00', $d));
        }
        $this->book('goods_in', $x, 50);
        $gi = (int) self::$db->value("SELECT MAX(id) FROM stock_ledger WHERE sku_id = ? AND movement_type = 'goods_in'", [$x]);
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-10-11 08:00:00' WHERE id = ?", [$gi]);
        $this->order($vpg, 'v12', '901', 2, '2026-10-12 12:00:00');
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $fold = new SalesFold(self::$db, null, self::at(self::CLOCK));
        $r = $fold->run();
        self::assertSame(13, count($r['stock']['days']), 'every UK day from the later of the record\'s first day and reorder.own_stock_from (1 Oct) to yesterday');
        $oos = static fn (): array => array_map(static fn (array $row): string => "{$row['stock_date']} {$row['oos']} {$row['available']}",
            self::$db->all('SELECT stock_date, oos, available FROM reorder_stock_day WHERE sku_id = ? ORDER BY stock_date', [$x]));
        self::assertSame(['2026-10-06 1 0', '2026-10-07 1 0', '2026-10-08 1 0', '2026-10-09 1 0', '2026-10-10 1 0'], $oos(), 'the days that ended at 0');
        self::assertSame(13, (int) self::$db->value('SELECT COUNT(*) FROM reorder_stock_fold'));
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $l = $this->lineOf($x, 'vapeandgo');
        self::assertSame([4, 8, '2.7500', 'short'], [(int) $l['excluded']['oos'], (int) $l['valid_long'], $l['rate'], $l['method']],
            'the 7th-10th left out as sold out (the 6th sold, so it counts): 22 units in 8 days');
        $math = new DemandMath();
        self::assertSame('1.8333', DemandMath::e4($math->listing(DemandMath::day('2026-10-13'), DemandMath::day('2026-10-02'), [DemandMath::day('2026-10-02') => 4,
            DemandMath::day('2026-10-03') => 4, DemandMath::day('2026-10-04') => 4, DemandMath::day('2026-10-05') => 4, DemandMath::day('2026-10-06') => 4,
            DemandMath::day('2026-10-12') => 2])['rate_e4']), 'without them: 22 in 12 days, a third less (what round 0 suggested)');
        // The delivery was really booked on the 9th: the 9th and 10th worked out again end above 0; their rows stay, oos 0.
        self::$db->exec("UPDATE stock_ledger SET created_at = '2026-10-09 08:00:00' WHERE id = ?", [$gi]);
        $fold->foldStock([DemandMath::day('2026-10-09'), DemandMath::day('2026-10-10')]);
        self::assertSame(['2026-10-06 1 0', '2026-10-07 1 0', '2026-10-08 1 0', '2026-10-09 0 0', '2026-10-10 0 0'], $oos());
        self::assertSame(2, (int) self::$db->value("SELECT times FROM reorder_stock_fold WHERE stock_date = '2026-10-09'"));
    }

    /**
     * D2 (the tester's test A): Electrofag sells 3 a day 3-7 Oct, then sends nothing 8-13 Oct while Vape and Go keeps the fold going. More than
     * reorder.own_store_silent_days (2) without a sale: its days after the 7th are no data (15 units in 5 days, at least 7: 2.1429 a day; not
     * 15 over 11 days), and the header names it silent since the 7th.
     */
    public function testD2ASilentStoresDaysAfterItsLastSaleAreNoDataAndItIsNamed(): void
    {
        $x = $this->item('legacy', 1000, 'Connector stop item');
        $vpg = $this->store('vapeandgo');
        $ef = $this->store('electrofag');
        $this->listing($vpg, '901', $x);
        $this->listing($ef, 'EF9', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 13; $d++) {
            $this->order($vpg, "v{$d}", '901', 1, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->order($ef, 'e2', 'EF9', 1, '2026-10-02 10:00:00'); // its first order: the connect moment
        for ($d = 3; $d <= 7; $d++) {
            $this->order($ef, "e{$d}", 'EF9', 3, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo,electrofag"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $b = self::recordedBuild(self::CLOCK);
        self::assertSame(['from' => '2026-10-03', 'to' => '2026-10-07', 'own' => true, 'own_from' => '2026-10-03', 'silent' => true, 'silent_since' => '2026-10-07'],
            $b['coverage']['electrofag']);
        $l = $this->lineOf($x, 'electrofag');
        self::assertSame(['2.1429', 'min7', 5, 86, '2026-10-07'], [$l['rate'], $l['method'], (int) $l['valid_long'], (int) $l['excluded']['nodata'], $l['window_end']],
            'its window ends on its last sale (3-7 Oct used); 9 Jul - 2 Oct, before it connected, are "before the history"; 8-13 Oct are not in it');
        $h = array_column(self::header(self::CLOCK)['channels'], null, 'code');
        self::assertSame([true, true, '2026-10-07', '2026-10-07'], [$h['electrofag']['stale'], $h['electrofag']['silent'], $h['electrofag']['silent_since'], $h['electrofag']['to']]);
        self::assertSame([false, false], [$h['vapeandgo']['stale'], $h['vapeandgo']['silent']], 'Vape and Go sold yesterday');
        // Two quiet days are not silent (the setting): 3-11 Oct sold, 12-13 Oct nothing.
        for ($d = 8; $d <= 11; $d++) {
            $this->order($ef, "f{$d}", 'EF9', 3, sprintf('2026-10-%02d 12:00:00', $d));
        }
        foreach (['2026-10-08', '2026-10-09', '2026-10-10', '2026-10-11'] as $d) {
            (new SalesFold(self::$db, null, self::at(self::CLOCK)))->foldDay($d);
        }
        $c = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->channels();
        $efc = array_column($c, null, 'code')['electrofag'];
        self::assertSame([false, null, DemandMath::day('2026-10-13')], [$efc['silent'], $efc['silent_since'], $efc['end']], 'not silent: its window runs to the 13th '
            . '(the 12th and 13th held no sale at all: no data, round 2 G2)');
    }

    /**
     * D4: the record's boundary goes by the order's day. Vape and Go's import runs to its connect day (5 Oct); its record starts on the 6th.
     *   (a) an order first seen on the 5th at 22:50 UK, committed at 00:10 on the 6th: the import has it, the record does not;
     *   (b) an order placed on the 5th (its snapshot), paid and committed on the 7th: the record does not count it either;
     *   (c) an order of the 6th: the record's.
     */
    public function testD4TheBoundaryGoesByTheOrdersDayNotTheCommit(): void
    {
        $x = $this->item('legacy', 1000, 'Boundary item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->history($vpg->channelId, '2026-09-01', '2026-10-05', self::daily('901', '2026-09-01', '2026-10-05', 10));
        $this->t0($vpg, '2026-10-05 09:00:00');
        $this->order($vpg, 'a1', '901', 4, '2026-10-05 23:10:00', '2026-10-05 21:50:00');
        $this->order($vpg, 'b1', '901', 5, '2026-10-07 10:00:00');
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, placed_at, paid_at, day, vat_bp, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'b1', 'b1', '2026-10-05 19:00:00', '2026-10-07 09:55:00', '2026-10-07', 2000, 1, NOW(6), NOW(6))", [$vpg->channelId]);
        $this->order($vpg, 'c1', '901', 3, '2026-10-06 10:00:00');
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        self::assertSame(['2026-10-06 3 3'], array_map(static fn (array $r): string => "{$r['sale_date']} {$r['units']} {$r['central']}",
            self::$db->all('SELECT sale_date, units, central FROM reorder_sales_day WHERE units <> 0 OR central <> 0 ORDER BY sale_date')),
            'only (c): (a) and (b) were ordered before the record began');
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        self::assertSame(35 * 10 + 3, (int) $this->demandOf($x)['units_365'], 'the import to the 5th once, then the record');
    }

    /**
     * D5 (the tester's test B): Vape and Go's record was folded to 13 Oct, then the fold stopped; on 23 Oct a fresh import to 22 Oct is loaded.
     * The demand never uses imported days after the connect day: its window ends on the 13th, and the header still says the record stopped.
     */
    public function testD5ANewerImportNeverHidesThatTheRecordStopped(): void
    {
        $x = $this->item('legacy', 1000, 'Import hides item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->history($vpg->channelId, '2026-06-01', '2026-09-30', self::daily('901', '2026-06-01', '2026-09-30', 10));
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 13; $d++) {
            $this->order($vpg, "v{$d}", '901', 2, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $this->history($vpg->channelId, '2026-10-01', '2026-10-22', self::daily('901', '2026-10-01', '2026-10-22', 2));
        $later = '2026-10-23 05:00:00';
        $b = self::recordedBuild($later);
        self::assertSame(['from' => '2026-06-01', 'to' => '2026-10-13'], $b['channels']['vapeandgo'], 'its last own day, not the import\'s 22nd');
        self::assertSame('2026-10-13', $this->lineOf($x, 'vapeandgo')['window_end']);
        $h = array_column(self::header($later)['channels'], null, 'code')['vapeandgo'];
        self::assertSame(['2026-10-13', true, true, 10], [$h['to'], $h['stale'], $h['own'], $h['days_ago']]);
    }

    /**
     * D6: Vape and Go's import (1 Jun - 7 Oct, Elux) has a promotion on 6-7 Oct (80 a day at £1.50 against 30 at £1.95) and a stock snapshot of
     * 7 Oct with the variant unsellable; its record starts on the 6th (5 a day... none on the 7th). Neither the imported promotion nor the
     * imported sold-out day touches the record's days: the 7th counts as a day without a sale.
     */
    public function testD6ImportedPromotionsAndSoldOutDaysStopAtTheRecord(): void
    {
        $x = $this->item('legacy', 1000, 'Promo item');
        self::$db->exec("UPDATE sku SET brand = 'Elux' WHERE id = ?", [$x]);
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $rows = [...self::daily('901', '2026-06-01', '2026-10-05', 30), ...self::daily('901', '2026-10-06', '2026-10-07', 80, 150)];
        $this->history($vpg->channelId, '2026-06-01', '2026-10-07', $rows, ['2026-10-07'], [['901', '2026-10-07']]);
        $this->t0($vpg, '2026-10-05 09:00:00');
        $this->order($vpg, 'v6', '901', 5, '2026-10-06 12:00:00');
        $z = $this->item('legacy', 1000, 'Everyday item'); // round 2 (G2): the store sells something every day, the 7th too
        $this->listing($vpg, 'Z1', $z);
        for ($d = 6; $d <= 13; $d++) {
            $this->order($vpg, "z{$d}", 'Z1', 1, sprintf('2026-10-%02d 08:00:00', $d));
        }
        for ($d = 8; $d <= 13; $d++) {
            $this->order($vpg, "v{$d}", '901', 30, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '""');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $import = (new DemandBuilder(self::$db, null, self::at('2026-10-08 05:00:00')))->promotions(
            (new DemandBuilder(self::$db, null, self::at('2026-10-08 05:00:00')))->channels(), [], \CW\Reorder\ReorderSettings::params(new \CW\Settings(self::$db)));
        self::assertSame([DemandMath::day('2026-10-06'), DemandMath::day('2026-10-07')], array_keys($import[$vpg->channelId]['elux'] ?? []),
            'the import alone flags the 6th and 7th as a promotion (the fixture holds)');
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $l = $this->lineOf($x, 'vapeandgo');
        self::assertSame([0, 0], [(int) $l['excluded']['promo'], (int) $l['excluded']['oos']], 'no imported promotion or sold-out day on the record\'s days');
        $item = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->item($x);
        $days = array_column($item['listings'][0]['days'], null, 'date');
        self::assertSame([[5, null], [0, null]], [[$days['2026-10-06']['q'], $days['2026-10-06']['reason']], [$days['2026-10-07']['q'], $days['2026-10-07']['reason']]]);
    }

    /**
     * D7: Vape Big sells a pack of 5 (2 packs on the 4th, 1 on the 5th: 15 warehouse units); the listing is later changed to singles. The old
     * days keep their pack size: 15 units, not 3.
     */
    public function testD7OldDaysKeepThePackSizeTheyWereSoldIn(): void
    {
        $x = $this->item('legacy', 1000, 'Pack item');
        $vb = $this->store('vapebig');
        $lid = $this->listing($vb, 'VB5', $x, 5);
        $this->order($vb, 'b1', 'VB5', 1, '2026-10-03 09:00:00'); // its first order: the connect moment
        $this->order($vb, 'b2', 'VB5', 2, '2026-10-04 12:00:00');
        $this->order($vb, 'b3', 'VB5', 1, '2026-10-05 12:00:00');
        $this->setting('reorder.own_sales_stores', '"vapebig"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        self::assertSame([['2026-10-04', 2, 10], ['2026-10-05', 1, 5]], array_map(static fn (array $r): array => [$r['sale_date'], (int) $r['units'], (int) $r['central']],
            self::$db->all("SELECT sale_date, units, central FROM reorder_sales_day WHERE sale_date >= '2026-10-04' ORDER BY sale_date")));
        self::$db->exec('UPDATE channel_listing SET units_per_item = 1 WHERE id = ?', [$lid]);
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $d = $this->demandOf($x);
        self::assertSame([15, 15, 1], [(int) $d['units_365'], (int) $d['monthly']['2026-10'], (int) $this->lineOf($x, 'vapebig')['u']], 'warehouse units as sold');
    }

    /**
     * D8: Electrofag sells item K under two variants, one after the other (E1 1 a day 2-8 Oct, then E2 1 a day 9-13 Oct). One line for the
     * item: 12 units in 12 days = 1.0000 a day (two lines would make 0.5833 + 0.7143).
     */
    public function testD8AStoresListingsOfOneItemAreOneLine(): void
    {
        $k = $this->item('legacy', 1000, 'Alias item');
        $ef = $this->store('electrofag');
        $this->listing($ef, 'E1', $k);
        $this->listing($ef, 'E2', $k);
        $this->order($ef, 'e1', 'E1', 1, '2026-10-01 09:00:00'); // the connect moment
        for ($d = 2; $d <= 13; $d++) {
            $this->order($ef, "o{$d}", $d <= 8 ? 'E1' : 'E2', 1, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '"electrofag"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $d = $this->demandOf($k);
        self::assertCount(1, $d['detail']['listings']);
        self::assertSame(['E1,E2', ['E1', 'E2'], 1, '1.0000', 12], [$d['detail']['listings'][0]['variant'], $d['detail']['listings'][0]['variants'], (int) $d['detail']['listings'][0]['u'],
            $d['rate'], (int) $d['units_365']]);
    }

    /**
     * D9: Home and What to buy judge the coverage of the last GOOD build. Vape and Go's record to 13 Oct is built (good); on the 16th the
     * fold has two more days but the build fails: the header still says the 13th (what the stored demand uses) and that the build failed.
     */
    public function testD9TheHeaderReadsTheLastGoodBuildAndSaysWhenOneFailed(): void
    {
        $x = $this->item('legacy', 1000, 'Build item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 15; $d++) {
            $this->order($vpg, "v{$d}", '901', 2, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        self::recordedBuild(self::CLOCK);
        (new SalesFold(self::$db, null, self::at('2026-10-16 05:00:00')))->run();
        $this->setting('reorder.short_weight', '"7"'); // out of range: the build refuses
        self::refused(500, 'bad_setting', static fn () => self::recordedBuild('2026-10-16 05:00:00'));
        $this->setting('reorder.short_weight', '"0.50"');
        $h = self::header('2026-10-16 06:00:00');
        self::assertSame(['2026-10-13', 3, false], [$h['channels'][0]['to'], $h['channels'][0]['days_ago'], $h['channels'][0]['stale']], 'the last good build\'s days');
        self::assertSame('2026-10-16', $h['failed']);
        // Before any good build: what the next build would cover (DemandBuilder::channels()).
        self::$db->exec("DELETE FROM reorder_job WHERE job = 'demand'");
        self::assertSame('2026-10-15', self::header('2026-10-16 06:00:00')['channels'][0]['to']);
        self::assertNull(self::header('2026-10-16 06:00:00')['failed']);
    }

    /** D11: five named, nothing covered yet: the header says so (own_waiting), so What to buy never asks for a load. */
    public function testD11BeforeTheFirstCoveredDayTheHeaderSaysTheRecordIsAwaited(): void
    {
        $this->setting('reorder.own_sales_stores', '"vapeandgo,electrofag,vapebig,hayativapes,eluxsalt"');
        self::assertSame([[], true], [self::header(self::CLOCK)['channels'], self::header(self::CLOCK)['own_waiting']]);
        $this->setting('reorder.own_sales_stores', '""');
        self::assertFalse(self::header(self::CLOCK)['own_waiting'], 'nothing named: the old "no sales data, ask for a load"');
    }

    /**
     * D12, D13: once a build ran, the header reads the job row and the demand's age only (no record, no reservations, no connect moments); a
     * build of stores with no import reads no imported table.
     */
    public function testD12D13TheHeaderReadsItsCoverageOnceAndNoImportIsReadForAStoreWithNone(): void
    {
        $x = $this->item('legacy', 1000, 'Reads item');
        $ef = $this->store('electrofag');
        $hy = $this->store('hayativapes', 'orders_only');
        $this->listing($ef, 'EF9', $x);
        $this->order($ef, 'e1', 'EF9', 1, '2026-10-02 09:00:00');
        $this->order($ef, 'e2', 'EF9', 2, '2026-10-05 12:00:00');
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$x]);
        $this->order($hy, 'W1.1', $code, 1, '2026-10-03 09:00:00');
        $this->order($hy, 'W2.1', $code, 1, '2026-10-12 12:00:00');
        $this->order($ef, 'e3', 'EF9', 1, '2026-10-13 12:00:00');
        $this->setting('reorder.own_sales_stores', '"electrofag,hayativapes"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        RecordingStatement::$sql = [];
        ReorderJobs::record($rec, 'demand', self::at(self::CLOCK), static fn (): array => (new DemandBuilder($rec, null, self::at(self::CLOCK)))->rebuild());
        $build = RecordingStatement::$sql;
        foreach (['sales_history_day', 'listing_stock_day', 'channel_snapshot_day'] as $t) {
            self::assertSame([], array_values(array_filter($build, static fn (string $s): bool => str_contains($s, $t))), "no {$t} read: neither store has an import");
        }
        RecordingStatement::$sql = [];
        $h = (new ReorderList($rec, $this->pos, null, self::at(self::CLOCK)))->header();
        $sql = RecordingStatement::$sql;
        self::assertSame(['electrofag', 'hayativapes'], array_column($h['channels'], 'code'));
        foreach (['reservation', 'channel_opening', 'reorder_sales_day', 'reorder_fold_day'] as $t) {
            self::assertSame([], array_values(array_filter($sql, static fn (string $s): bool => preg_match('/\b' . $t . '\b/', $s) === 1)), "the header reads no {$t}");
        }
        self::assertLessThanOrEqual(5, count($sql), implode("\n", $sql));
    }

    /**
     * D14 (the tester's test C): item Y sells only on Vape Big (imported to 30 Sep, not named). Naming Vape and Go (its record to 13 Oct) leaves
     * Y's stored demand byte for byte the same, its 12 months included (they follow Y's own store, not the newest store).
     */
    public function testD14AnItemsMonthsFollowItsOwnStores(): void
    {
        $x = $this->item('legacy', 1000, 'Named store item');
        $y = $this->item('legacy', 1000, 'Vape Big only item');
        $vpg = $this->store('vapeandgo');
        $vb = $this->store('vapebig');
        $this->listing($vpg, '901', $x);
        $this->listing($vb, 'VBY', $y);
        $this->history($vpg->channelId, '2026-06-01', '2026-09-30', self::daily('901', '2026-06-01', '2026-09-30', 10));
        $this->history($vb->channelId, '2026-07-01', '2026-09-30', self::daily('VBY', '2026-07-01', '2026-09-30', 4));
        $this->t0($vpg, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 13; $d++) {
            $this->order($vpg, "v{$d}", '901', 2, sprintf('2026-10-%02d 12:00:00', $d));
        }
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $row = static fn (int $sku): array => (array) self::$db->one('SELECT rate, rate_short, rate_long, rate_raw_30, valid_days_short, valid_days_long, excluded_anomaly, '
            . 'excluded_promo, excluded_oos, excluded_other, capped_days, units_365, first_sale_date, last_sale_date, CAST(monthly AS CHAR) AS m, CAST(detail AS CHAR) AS d '
            . 'FROM reorder_demand WHERE sku_id = ?', [$sku]);
        $this->setting('reorder.own_sales_stores', '""');
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $y0 = $row($y);
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        self::assertSame($y0, $row($y), 'Y (Vape Big only, not named): byte for byte the same across the month end');
        self::assertArrayHasKey('2026-10', $this->demandOf($x)['monthly'], 'X\'s months run to its record\'s October');
        self::assertArrayNotHasKey('2026-10', $this->demandOf($y)['monthly'], 'Y\'s to its own September');
    }
}
