<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Caller;
use CW\Reorder\DemandBuilder;
use CW\Reorder\DemandMath;
use CW\Reorder\SalesFold;

/**
 * CW-1211 (docs/decisions.md PG18-PG23; the owner, CW chat 11 Dec 2026: "So Reorder should read CW's own records for all 5 every night, with no
 * file to load and no waiting on any shop"): Reorder takes every named store's days from CW's own record, from the first whole UK day after the
 * store connected, and the imported days before. A store connects at its T0 (channel_opening.t0_at, Vape and Go) or, with none, at its first
 * order in CW (its first reservation: Electrofag, Vape Big and the two orders_only shops never sent opening orders). A store with no import is
 * covered from its record alone; the list's header and Home judge the age of the days Reorder uses (the record's newest day); a store not
 * named keeps the imported history only, exactly as before.
 *
 * The orders are real commits through the reservation service (sites by their variant, the orders_only shops by the item's CW code), moved to
 * their UK days in the ledger, and folded by SalesFold::run(); each store's first order is put at its connect moment.
 */
final class OwnSalesAllStoresTest extends ReorderTestCase
{
    private const ALL = 'vapeandgo,electrofag,vapebig,hayativapes,eluxsalt';
    private const CLOCK = '2026-10-14 05:00:00'; // 06:00 in the UK (summer time): yesterday is 13 Oct (StockTestCase::NOW is the services' clock)

    private static function at(string $utc): \Closure
    {
        return static fn (): \DateTimeImmutable => new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    /** A store: a website (site) or a shop whose paid orders only take stock in CW (orders_only, Hayati Vapes and Elux Salt). */
    private function store(string $code, string $kind = 'site'): Caller
    {
        $site = $this->site($code, $kind === 'site' ? 'live' : 'shadow');
        if ($kind === 'orders_only') {
            self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        }
        return $site;
    }

    /**
     * One paid order of $units units of one variant (a website's variant id, or the item's CW code on an orders_only shop), its stock rows and
     * its reservation put at the UTC moment $utc (the reservation's created_at is the store's first order when it is the first).
     */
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

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    /**
     * The five stores of 11 Dec 2026 in small: an item X sold on all five, an item Y sold only on Vape Big.
     *   vapeandgo   website, T0 5 Oct 09:00 UTC          -> its record from 6 Oct; imported 1 Jun - 7 Oct (10 a day): 1 Jun - 5 Oct used
     *   electrofag  website, first order 3 Oct 05:48 UTC -> from 4 Oct; nothing imported
     *   vapebig     website, first order 3 Oct 23:30 UTC (00:30 on the 4th in the UK) -> from 5 Oct; imported 1 Jul - 1 Oct (3 a day of a pack
     *               of 2), so 2 to 4 Oct no source has; Y sells there too (6 on the 8th, 1 on the 12th)
     *   hayativapes orders_only, first order 6 Oct 23:17 UTC (00:17 on the 7th in the UK, 3 units: the orders of before the connect, sent at
     *               once, as on 2 Dec) -> from 8 Oct
     *   eluxsalt    orders_only, first order 9 Oct 10:00 UTC -> from 10 Oct
     *
     * @return array{x: int, y: int, vpg: Caller, ef: Caller, vb: Caller, hy: Caller, el: Caller}
     */
    private function fiveStores(): array
    {
        $x = $this->item('legacy', 1000, 'Elux Legend Blue Razz');
        $y = $this->item('legacy', 1000, 'Vape Big only item');
        self::$db->exec("UPDATE sku SET brand = 'Elux' WHERE id IN (?, ?)", [$x, $y]);
        $vpg = $this->store('vapeandgo');
        $ef = $this->store('electrofag');
        $vb = $this->store('vapebig');
        $hy = $this->store('hayativapes', 'orders_only');
        $el = $this->store('eluxsalt', 'orders_only');
        $this->listing($vpg, '901', $x);
        $this->listing($ef, 'EF9', $x);
        $this->listing($vb, 'VB9', $x, 2);
        $this->listing($vb, 'VBY', $y);
        $this->history($vpg->channelId, '2026-06-01', '2026-10-07', self::daily('901', '2026-06-01', '2026-10-07', 10));
        $this->history($vb->channelId, '2026-07-01', '2026-10-01', [...self::daily('VB9', '2026-07-01', '2026-10-01', 3), ...self::daily('VBY', '2026-07-01', '2026-10-01', 4)]);
        self::$db->exec("INSERT INTO channel_opening (channel_id, t0_at, t0_last_order_id) VALUES (?, '2026-10-05 09:00:00', 1)", [$vpg->channelId]);
        $cx = self::code($x);
        // Vape and Go: the connect day (5 Oct) is the import's; its record from the 6th (the import's 6 and 7 Oct are not used).
        $this->order($vpg, 'v1', '901', 2, '2026-10-05 12:00:00');
        $this->order($vpg, 'v2', '901', 3, '2026-10-06 10:00:00');
        $this->order($vpg, 'v3', '901', 4, '2026-10-09 10:00:00');
        $this->order($vpg, 'v4', '901', 1, '2026-10-13 22:30:00'); // 23:30 in the UK: still the 13th
        // Electrofag: its first order is its connect moment (the 3rd, not used); 2 on the 4th, 5 on the 12th.
        $this->order($ef, 'e1', 'EF9', 1, '2026-10-03 05:48:00');
        $this->order($ef, 'e2', 'EF9', 2, '2026-10-04 12:00:00');
        $this->order($ef, 'e3', 'EF9', 5, '2026-10-12 12:00:00');
        // Vape Big: first order 00:30 on the 4th in the UK (not used), 2 packs on the 6th; item Y sells 6 on the 8th.
        $this->order($vb, 'b1', 'VB9', 1, '2026-10-03 23:30:00');
        $this->order($vb, 'b2', 'VB9', 2, '2026-10-06 12:00:00');
        $this->order($vb, 'b3', 'VBY', 6, '2026-10-08 12:00:00');
        $this->order($vb, 'b4', 'VBY', 1, '2026-10-12 12:00:00'); // Vape Big sold the day before yesterday: not silent (round 1, D2)
        // Hayati: the connect day's 3 units are the orders of before (not used); 2 on the 8th, 1 on the 11th.
        $this->order($hy, 'W1.1', $cx, 3, '2026-10-06 23:17:00');
        $this->order($hy, 'W2.1', $cx, 2, '2026-10-08 12:00:00');
        $this->order($hy, 'W3.1', $cx, 1, '2026-10-11 12:00:00');
        // Elux Salt: first order on the 9th (not used); 4 on the 10th, 1 on the 13th.
        $this->order($el, 'X1.1', $cx, 2, '2026-10-09 10:00:00');
        $this->order($el, 'X2.1', $cx, 4, '2026-10-10 12:00:00');
        $this->order($el, 'X3.1', $cx, 1, '2026-10-13 12:00:00');
        // Round 2 (G2): every store sells something every day of its record (item Z), as every real store does: no day is "no sale at all".
        $z = $this->item('legacy', 1000, 'Everyday item');
        $cz = self::code($z);
        $this->listing($vpg, 'Z1', $z);
        $this->listing($ef, 'ZE', $z);
        $this->listing($vb, 'ZB', $z);
        foreach ([[$vpg, 'Z1', 6], [$ef, 'ZE', 4], [$vb, 'ZB', 5], [$hy, $cz, 8], [$el, $cz, 10]] as $i => [$site, $v, $from]) {
            for ($d = $from; $d <= 13; $d++) {
                $this->order($site, ($site === $hy || $site === $el ? 'W' : '') . "z{$i}d{$d}" . ($site === $hy || $site === $el ? '.1' : ''), $v, 1, sprintf('2026-10-%02d 08:00:00', $d));
            }
        }
        return ['x' => $x, 'y' => $y, 'vpg' => $vpg, 'ef' => $ef, 'vb' => $vb, 'hy' => $hy, 'el' => $el];
    }

    public function testEachStoreConnectsAtItsT0OrElseItsFirstOrderInCw(): void
    {
        $s = $this->fiveStores();
        $this->setting('reorder.own_sales_stores', '"' . self::ALL . '"');
        $fold = new SalesFold(self::$db, null, self::at(self::CLOCK));
        $connects = $fold->connects();
        self::assertSame([
            $s['vpg']->channelId => ['at' => '2026-10-05 09:00:00.000000', 'how' => 't0'],
            $s['ef']->channelId => ['at' => '2026-10-03 05:48:00.000000', 'how' => 'first_order'],
            $s['vb']->channelId => ['at' => '2026-10-03 23:30:00.000000', 'how' => 'first_order'],
            $s['hy']->channelId => ['at' => '2026-10-06 23:17:00.000000', 'how' => 'first_order'],
            $s['el']->channelId => ['at' => '2026-10-09 10:00:00.000000', 'how' => 'first_order'],
        ], $connects, 'the T0 when the store recorded one (Vape and Go\'s first order, 5 Oct 12:00, comes after it), else its first order in CW');
        $from = array_map(static fn (array $st): array => [$st['code'], DemandMath::date($st['from'])], $fold->starts());
        self::assertSame([$s['vpg']->channelId => ['vapeandgo', '2026-10-06'], $s['ef']->channelId => ['electrofag', '2026-10-04'],
            $s['vb']->channelId => ['vapebig', '2026-10-05'], $s['hy']->channelId => ['hayativapes', '2026-10-08'], $s['el']->channelId => ['eluxsalt', '2026-10-10']], $from,
            'the first whole UK day after each connect moment (Vape Big\'s 23:30 UTC is 00:30 on the 4th in the UK)');
        self::assertSame('2026-10-03', DemandMath::date((int) $fold->firstDay()), 'the record starts at the earliest connect moment, a store without T0 too');
        // Not named: not in starts(), whatever its record (the record itself is kept for every store). A Settings instance reads its rows once.
        $this->setting('reorder.own_sales_stores', '"vapeandgo,eluxsalt"');
        self::assertSame(['vapeandgo', 'eluxsalt'], array_values(array_column((new SalesFold(self::$db, null, self::at(self::CLOCK)))->starts(), 'code')));
        // A store with no order and no T0 has not connected.
        $this->store('newshop');
        $this->setting('reorder.own_sales_stores', '"newshop"');
        $fresh = new SalesFold(self::$db, null, self::at(self::CLOCK));
        self::assertSame([], $fresh->starts());
        self::assertArrayNotHasKey((int) self::$db->value("SELECT id FROM channel WHERE code = 'newshop'"), $fresh->connects());
    }

    /**
     * The owner's case: item X sells on all five. Its demand is the sum of the five stores' records after each connected and the imported days
     * before: per store the days of its record from its first whole day (the connect day's orders are not counted: Hayati's catch-up), the
     * imported days before that, and no source for Vape Big's 2-4 Oct.
     */
    public function testTheDemandOfAnItemSoldOnAllFiveIsTheirRecordsAfterConnectPlusTheImportBefore(): void
    {
        $s = $this->fiveStores();
        $this->setting('reorder.own_sales_stores', '"' . self::ALL . '"');
        $fold = new SalesFold(self::$db, null, self::at(self::CLOCK));
        $r = $fold->run();
        self::assertSame(['2026-10-03', '2026-10-13', false], [$r['first'], $r['last'], $r['more']], 'every UK day from the earliest connect to yesterday, in one run');
        // The record holds every store's days after its connect day.
        $rec = [];
        $zCode = (string) self::$db->value("SELECT code FROM sku WHERE name = 'Everyday item'");
        foreach (self::$db->all('SELECT c.code, d.external_variant_id AS v, d.sale_date, d.units FROM reorder_sales_day d JOIN channel c ON c.id = d.channel_id '
            . "WHERE d.units <> 0 AND d.external_variant_id NOT IN ('Z1', 'ZE', 'ZB', ?) ORDER BY c.code, d.sale_date, d.external_variant_id", [$zCode]) as $row) {
            $rec[] = "{$row['code']} {$row['sale_date']} {$row['units']}" . ($row['v'] === 'VBY' ? ' Y' : '');
        }
        // CW-1211 round 1 (D4): an order of before a store's record (its connect day's, Hayati's catch-up) is not in the record at all.
        self::assertSame(['electrofag 2026-10-04 2', 'electrofag 2026-10-12 5', 'eluxsalt 2026-10-10 4', 'eluxsalt 2026-10-13 1', 'hayativapes 2026-10-08 2',
            'hayativapes 2026-10-11 1', 'vapeandgo 2026-10-06 3', 'vapeandgo 2026-10-09 4', 'vapeandgo 2026-10-13 1', 'vapebig 2026-10-06 2', 'vapebig 2026-10-08 6 Y', 'vapebig 2026-10-12 1 Y'], $rec);

        $builder = new DemandBuilder(self::$db, null, self::at(self::CLOCK));
        $b = $builder->rebuild();
        self::assertSame(['electrofag' => ['from' => '2026-10-04', 'to' => '2026-10-13'], 'eluxsalt' => ['from' => '2026-10-10', 'to' => '2026-10-13'],
            'hayativapes' => ['from' => '2026-10-08', 'to' => '2026-10-13'], 'vapeandgo' => ['from' => '2026-06-01', 'to' => '2026-10-13'],
            'vapebig' => ['from' => '2026-07-01', 'to' => '2026-10-13']], $b['channels'], 'all five covered to yesterday; the three with no import from their record alone');
        $d = $this->demandOf($s['x']);
        $listings = array_column($d['detail']['listings'], null, 'channel');
        ksort($listings);
        self::assertSame(['electrofag', 'eluxsalt', 'hayativapes', 'vapeandgo', 'vapebig'], array_keys($listings), 'one listing on each store');
        // Units of the 365 days, per store: the record after its connect day, the import before.
        self::assertSame(['electrofag' => 2 + 5, 'eluxsalt' => 4 + 1, 'hayativapes' => 2 + 1, 'vapeandgo' => 127 * 10 + 3 + 4 + 1, 'vapebig' => 2 * (93 * 3 + 2)],
            array_map(static fn (array $l): int => (int) $l['units_365'], $listings), 'Vape and Go: 1 Jun - 5 Oct imported (127 days), then 3 + 4 + 1; '
            . 'a named store\'s line is in warehouse units (round 1, D7): Vape Big\'s packs of 2 as 2 units');
        self::assertSame(7 + 5 + 3 + 1278 + 2 * 281, (int) $d['units_365'], 'the item: the five summed');
        self::assertSame(58 + 7 + 2 * 5 + 3 + 5, (int) $d['monthly']['2026-10'], 'October: Vape and Go 50 imported + 8 recorded, Vape Big 3 imported + 2 recorded (x2)');
        // The three stores with no import, by hand (DemandMath, defaults 28 / 91 days, 7 / 21 days, half and half, min 7 days):
        self::assertSame(['0.7000', 'short', 10], [$listings['electrofag']['rate'], $listings['electrofag']['method'], $listings['electrofag']['valid_long']],
            'Electrofag: 4-13 Oct, 7 units in 10 days');
        self::assertSame(['0.4286', 'min7', 6], [$listings['hayativapes']['rate'], $listings['hayativapes']['method'], $listings['hayativapes']['valid_long']],
            'Hayati: 8-13 Oct, 3 units in 6 days (at least 7): the connect day\'s 3 left out');
        self::assertSame(['0.7143', 'min7', 4], [$listings['eluxsalt']['rate'], $listings['eluxsalt']['method'], $listings['eluxsalt']['valid_long']],
            'Elux Salt: 10-13 Oct, 5 units in 4 days (at least 7)');
        // Vape and Go and Vape Big through DemandMath on the days each source gives (the gap of Vape Big: 2-4 Oct, no source).
        $math = new DemandMath();
        $end = DemandMath::day('2026-10-13');
        $qVpg = [];
        foreach (self::daily('901', '2026-06-01', '2026-10-05', 10) as $row) {
            $qVpg[DemandMath::day($row[1])] = 10;
        }
        $qVpg += [DemandMath::day('2026-10-06') => 3, DemandMath::day('2026-10-09') => 4, DemandMath::day('2026-10-13') => 1];
        $qVb = []; // warehouse units: packs of 2
        foreach (self::daily('VB9', '2026-07-01', '2026-10-01', 3) as $row) {
            $qVb[DemandMath::day($row[1])] = 6;
        }
        $qVb[DemandMath::day('2026-10-06')] = 4;
        $gapVb = [DemandMath::day('2026-10-02') => true, DemandMath::day('2026-10-03') => true, DemandMath::day('2026-10-04') => true];
        $rVpg = $math->listing($end, DemandMath::day('2026-06-01'), $qVpg);
        $rVb = $math->listing($end, DemandMath::day('2026-07-01'), $qVb, [], [], [], [], false, $gapVb);
        self::assertSame([DemandMath::e4($rVpg['rate_e4']), DemandMath::e4($rVb['rate_e4'])], [$listings['vapeandgo']['rate'], $listings['vapebig']['rate']]);
        self::assertSame([0, 3], [(int) $listings['vapeandgo']['excluded']['nodata'], (int) $listings['vapebig']['excluded']['nodata']],
            'Vape Big: 2-4 Oct no source has (its long window starts after 1 Jul); Vape And Go none (its import runs into its record)');
        self::assertSame(DemandMath::e4(7000 + 4286 + 7143 + $rVpg['rate_e4'] + $rVb['rate_e4']), $d['rate'], 'the item\'s rate: the five lines summed (warehouse units)');
        // Item Y (Vape Big only): its import, then its record (6 on the 8th).
        $y = $this->demandOf($s['y']);
        self::assertSame(93 * 4 + 6 + 1, (int) $y['units_365']);
        // The item page works the same out, day by day: Hayati's connect day is before its record ("no data"), the 8th is counted.
        $item = $builder->item($s['x']);
        self::assertSame($d['rate'], DemandMath::e4($item['rate_e4']));
        $hy = array_column(array_column($item['listings'], null, 'channel')['hayativapes']['days'], null, 'date');
        self::assertSame([[0, 'nodata'], [2, null], [0, null]], [[$hy['2026-10-07']['q'], $hy['2026-10-07']['reason']], [$hy['2026-10-08']['q'], $hy['2026-10-08']['reason']],
            [$hy['2026-10-09']['q'], $hy['2026-10-09']['reason']]]);
    }

    /**
     * A CW whose only store has no import and no T0 (an orders_only shop): the record starts at its first order, the demand covers the item
     * from it, and the list's header names the store with the day Reorder uses, never "no sales data".
     */
    public function testAStoreWithNoImportAndNoT0IsCoveredFromItsOwnRecord(): void
    {
        $x = $this->item('legacy', 100, 'Hayati only item');
        $hy = $this->store('hayativapes', 'orders_only');
        $this->setting('reorder.own_sales_stores', '"hayativapes"');
        $none = new SalesFold(self::$db, null, self::at(self::CLOCK));
        self::assertSame([null, []], [$none->firstDay(), $none->due(3)], 'no store connected (no T0, no order): nothing to fold');
        $this->order($hy, 'W1.1', self::code($x), 1, '2026-10-06 23:17:00');
        $this->order($hy, 'W2.1', self::code($x), 4, '2026-10-09 12:00:00');
        $this->order($hy, 'W3.1', self::code($x), 1, '2026-10-12 12:00:00'); // a sale the day before yesterday: not silent (round 1, D2)
        $fold = new SalesFold(self::$db, null, self::at(self::CLOCK));
        self::assertSame('2026-10-07', DemandMath::date((int) $fold->firstDay()), 'no T0 anywhere: the first order starts the record');
        $fold->run();
        $b = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        self::assertSame(['hayativapes' => ['from' => '2026-10-08', 'to' => '2026-10-13']], $b['channels']);
        $d = $this->demandOf($x);
        self::assertSame(['0.7143', 5], [$d['rate'], (int) $d['units_365']], '5 units: 9-13 Oct (the 8th is before its first sale), at least 7 days');
        $h = (new \CW\Reorder\ReorderList(self::$db, $this->pos, null, self::at(self::CLOCK)))->header();
        self::assertSame([['code' => 'hayativapes', 'from' => '2026-10-08', 'to' => '2026-10-13', 'stale' => false, 'days_ago' => 1, 'own' => true, 'silent' => false,
            'silent_since' => null]], $h['channels'],
            'the header names the store from its record: the list never says "no sales data" for it');
    }

    /**
     * The warning judges the days Reorder uses: a named store's record (its newest day folded), not its old import; a store not named, its
     * import's end as before.
     */
    public function testTheWarningJudgesTheNewestDayOfTheDataReorderUses(): void
    {
        $s = $this->fiveStores();
        $this->setting('reorder.own_sales_stores', '"vapeandgo,electrofag"');
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $h = (new \CW\Reorder\ReorderList(self::$db, $this->pos, null, self::at(self::CLOCK)))->header();
        self::assertSame([
            ['code' => 'electrofag', 'from' => '2026-10-04', 'to' => '2026-10-13', 'stale' => false, 'days_ago' => 1, 'own' => true, 'silent' => false, 'silent_since' => null],
            ['code' => 'vapeandgo', 'from' => '2026-06-01', 'to' => '2026-10-13', 'stale' => false, 'days_ago' => 1, 'own' => true, 'silent' => false, 'silent_since' => null],
            ['code' => 'vapebig', 'from' => '2026-07-01', 'to' => '2026-10-01', 'stale' => true, 'days_ago' => 13, 'own' => false, 'silent' => false, 'silent_since' => null],
        ], $h['channels'], 'Vape and Go\'s import ends on 7 Oct, but Reorder uses its record to the 13th; Vape Big is not named: its import, 13 days old');
        self::assertSame(3, $h['stale_days']);
        // The fold stops: five days later nothing new is folded; the named stores' days are 6 days old.
        $later = (new \CW\Reorder\ReorderList(self::$db, $this->pos, null, self::at('2026-10-19 05:00:00')))->header();
        self::assertSame([['electrofag', '2026-10-13', true, 6, true], ['vapeandgo', '2026-10-13', true, 6, true], ['vapebig', '2026-10-01', true, 18, false]],
            array_map(static fn (array $c): array => [$c['code'], $c['to'], $c['stale'], $c['days_ago'], $c['own']], $later['channels']));
        self::assertSame([['code' => 'electrofag', 'from' => '2026-10-04', 'to' => '2026-10-13'], ['code' => 'vapeandgo', 'from' => '2026-10-06', 'to' => '2026-10-13']],
            array_values($later['own']), 'the record\'s lines (PG9), from the coverage (round 1, D12: by store code)');
    }

    /**
     * No change for the items of stores that are not switched on: item Y sells only on Vape Big (imported) and its demand is the same, byte for
     * byte, whether nothing is named or Vape and Go and Electrofag are; X changes only by the named stores' days.
     */
    public function testNoChangeForItemsWhoseStoresAreNotSwitchedOn(): void
    {
        $s = $this->fiveStores();
        (new SalesFold(self::$db, null, self::at(self::CLOCK)))->run();
        $row = static fn (int $sku): array => (array) self::$db->one('SELECT rate, rate_short, rate_long, rate_raw_30, valid_days_short, valid_days_long, excluded_anomaly, '
            . 'excluded_promo, excluded_oos, excluded_other, capped_days, units_365, first_sale_date, last_sale_date, CAST(monthly AS CHAR) AS m, CAST(detail AS CHAR) AS d '
            . 'FROM reorder_demand WHERE sku_id = ?', [$sku]);
        $this->setting('reorder.own_sales_stores', '""');
        $b0 = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        self::assertSame(['vapeandgo' => ['from' => '2026-06-01', 'to' => '2026-10-07'], 'vapebig' => ['from' => '2026-07-01', 'to' => '2026-10-01']], $b0['channels'],
            'nothing named: the imported history only, as before');
        $y0 = $row($s['y']);
        $x0 = $row($s['x']);
        self::assertSame(127 * 10 + 2 * 10 + 2 * 93 * 3, (int) $x0['units_365'], 'X: Vape and Go\'s import to 7 Oct, Vape Big\'s to 1 Oct (x2); the three others nothing');
        $this->setting('reorder.own_sales_stores', '"vapeandgo,electrofag"');
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        self::assertSame($y0, $row($s['y']), 'Y (Vape Big only, not named): the same, byte for byte');
        self::assertSame(1278 + 7 + 2 * 93 * 3, (int) $row($s['x'])['units_365'], 'X: Vape and Go\'s and Electrofag\'s records; Vape Big still its import only');
    }
}
