<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\DeliveryBills;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\TestDb;

/**
 * One red test per High of the two Codex rounds of the plan (cw_work/cw1197_estimated_delivery/PLAN.md 7.1; docs/decisions.md DE1-): each
 * asserts the parcel's status AND the SUM delivery_cost + delivery_other + delivery_est of the days, with NO job run between the writes and
 * the reads (nothing about the estimate is stored: DE1). SYNTHETIC bills and labels only (DpdCsv, RmBill, RmFixtures).
 */
final class DeliveryEstimatesHighsTest extends EstTestCase
{
    /** r1 High 1: a DPD bill undone, a Royal Mail re-plan that ends a label's price: estimated again in the very next read. */
    public function test_r1h1_undo_replace_replan_no_job(): void
    {
        // DPD: parcel B billed on bill 1 (the rate 376), parcel A waits
        self::dpdOrder($this->vpg, '1001', '1400001', '2026-11-23', '6500000001');
        self::dpdOrder($this->vpg, '1002', '1400002', '2026-11-23', '6500000002');
        $this->dpdBill([self::dpdLine('2026-11-23', '6500000002', 376)], '62000001');
        $ev = self::ev();
        self::assertSame(['estimated', 'real'], [self::st($ev, $this->vpg, '1001'), self::st($ev, $this->vpg, '1002')]);
        self::assertSame(376, self::parcel($ev, $this->vpg, '1001')['rate']);
        $before = self::sum('2026-11-23', '2026-11-23', $this->vpg);
        self::assertSame(['cost' => 376, 'other' => 0, 'est' => 376, 'sum' => 752], $before);
        // A's bill: real at 400 (the newest bill's price is then 400: no parcel waits)
        $bill2 = $this->dpdBill([self::dpdLine('2026-11-24', '6500000001', 400)], '62000002');
        self::assertSame('real', self::st(self::ev(), $this->vpg, '1001'));
        self::assertSame(['cost' => 776, 'other' => 0, 'est' => 0, 'sum' => 776], self::sum('2026-11-23', '2026-11-23', $this->vpg), 'moved by real - rate (400 - 376)');
        // undone: estimated again at once (its bill was undone: never ended by the bills), at the newest live bill's price
        (new DeliveryBills(self::$db, $this->clock()))->undo(self::system(), $bill2);
        $ev = self::ev();
        self::assertSame('estimated_replaced', self::st($ev, $this->vpg, '1001'));
        self::assertSame(['cost' => 376, 'other' => 0, 'est' => 376, 'sum' => 752], self::sum('2026-11-23', '2026-11-23', $this->vpg));

        // Royal Mail: C and D on 23 Nov, E on 20 Nov, all charged (Tracked 48 at 2.54); the 23 Nov report taken away and the days planned again:
        // the 23 Nov rows wait (in no profit), C and D are estimated at once at the 20 Nov price
        self::rmOrder($this->vpg, '2001', '1500001', '2026-11-23', 'JV100000001GB');
        self::rmOrder($this->vpg, '2002', '1500002', '2026-11-23', 'JV100000002GB');
        self::rmOrder($this->vpg, '2003', '1500003', '2026-11-20', 'JV100000003GB');
        $this->labels([RmFixtures::label('JV100000001GB', 'TPL48HV', '2026-11-23', '1500001'), RmFixtures::label('JV100000002GB', 'TPL48HV', '2026-11-23', '1500002'),
            RmFixtures::label('JV100000003GB', 'TPL48HV', '2026-11-20', '1500003')]);
        $this->rmBill([RmBill::line('2026-11-23', 'TPL', 2, 508, '901'), RmBill::line('2026-11-20', 'TPL', 1, 254, '902')], '9070000001', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame(['real', 'real', 'real'], [self::st($ev, $this->vpg, '2001'), self::st($ev, $this->vpg, '2002'), self::st($ev, $this->vpg, '2003')]);
        $rmBefore = self::sum('2026-11-23', '2026-11-23', $this->vpg);
        self::assertSame(508, $rmBefore['cost'] - $before['cost']);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-23');
        (new RoyalMailBills(self::$db, $this->clock()))->replan(self::system(), $this->rmAcct);
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM carrier_allocation WHERE ended_at IS NULL AND kind = 'label' AND day = '2026-11-23'"),
            'the re-plan ended the 23 Nov labels\' prices (the day waits)');
        $ev = self::ev();
        self::assertSame(['estimated', 'estimated'], [self::st($ev, $this->vpg, '2001'), self::st($ev, $this->vpg, '2002')]);
        self::assertTrue(self::parcel($ev, $this->vpg, '2001')['waiting_report'], 'bill in, waiting for the report');
        self::assertSame(254, self::parcel($ev, $this->vpg, '2001')['rate']);
        $rmAfter = self::sum('2026-11-23', '2026-11-23', $this->vpg);
        self::assertSame($rmBefore['sum'], $rmAfter['sum'], 'moved only by real - rate (254 - 254) x 2');
        self::assertSame($rmBefore['cost'] - 508, $rmAfter['cost']);
    }

    /**
     * r1 High 1, not closed in round 2: the 21 Nov week's DPD bill REPLACED by a corrected file that keeps a line dated 21 Nov but leaves out two
     * parcels labelled 21 Nov, with the 28 Nov bill live: both are estimated (their bill was replaced) though the bills are 7 days past them and
     * their label day is before the normal read scope; the SUM moved only by rate - real.
     */
    public function test_r1h1_corrected_file_omits_parcels(): void
    {
        foreach (['3001' => '6510000001', '3002' => '6510000002', '3003' => '6510000003'] as $ref => $t) {
            self::dpdOrder($this->vpg, (string) $ref, '16' . $ref . '00', '2026-11-21', $t);
        }
        self::dpdOrder($this->vpg, '3004', '1630040', '2026-11-28', '6510000004');
        $w1 = [self::dpdLine('2026-11-15', '6519999999', 500), self::dpdLine('2026-11-21', '6510000001', 380), self::dpdLine('2026-11-21', '6510000002', 380),
            self::dpdLine('2026-11-21', '6510000003', 390)];
        $bill1 = $this->dpdBill($w1, '62100001');
        $this->dpdBill([self::dpdLine('2026-11-28', '6510000004', 376)], '62100002');
        $ev = self::ev();
        self::assertSame(['not read', 'not read', 'not read', 'real'], array_map(fn (string $r): string => self::st($ev, $this->vpg, $r), ['3001', '3002', '3003', '3004']),
            'the 21 Nov parcels are before the read scope (billed: nothing to read)');
        self::assertSame('2026-11-28', $ev['accounts'][$this->dpdAcct]['through']);
        self::assertSame('2026-11-22', $ev['scope']['dpd|' . $this->vpg], 'the normal scope starts after the 21 Nov parcels');
        $before = self::sum('2026-11-21', '2026-11-21', $this->vpg);
        self::assertSame(['cost' => 1150, 'other' => 0, 'est' => 0, 'sum' => 1150], $before);
        // the corrected file: the 15 Nov line and parcel 3003's line of 21 Nov kept, parcels 3001 and 3002 left out
        (new DeliveryBills(self::$db, $this->clock()))->replace(self::system(), $bill1, \CW\Tests\Support\DpdCsv::file([$w1[0], $w1[3]], ['invoice' => '62100001']));
        $ev = self::ev();
        self::assertSame(['estimated_replaced', 'estimated_replaced', 'not read'], array_map(fn (string $r): string => self::st($ev, $this->vpg, $r), ['3001', '3002', '3003']),
            'the two left out are read by the re-opened bills\' read; 3003 is billed on the corrected file (before the scope)');
        self::assertSame(376, self::parcel($ev, $this->vpg, '3001')['rate'], 'the newest live bill\'s price');
        $after = self::sum('2026-11-21', '2026-11-21', $this->vpg);
        self::assertSame(['cost' => 390, 'other' => 0, 'est' => 752, 'sum' => 1142], $after);
        self::assertSame($before['sum'] + 2 * (376 - 380), $after['sum'], 'moved only by rate - real');
    }

    /**
     * r1 High 2: a credit is never netted away and one product never hides another's shortage. 24 Nov: 10 Tracked 48 labels all charged and a
     * GBP 25 credit: Part B 0, the credit stays in the day line. 25 Nov: Tracked 48 labels 20 charged 12 beside Tracked 24 labels 4 charged 5:
     * Part B = 8 x 2.54 split as the planner splits (Vape and Go, Electrofag, Hayati, held) and equal to an independent count from the bill rows
     * and the labels; the excess gives 0.
     */
    public function test_r1h2_credit_and_product_netting(): void
    {
        $labels = [];
        for ($i = 0; $i < 10; $i++) {
            self::rmOrder($this->vpg, (string) (4000 + $i), (string) (1700000 + $i), '2026-11-24', sprintf('JV2000%05dGB', $i));
            $labels[] = RmFixtures::label(sprintf('JV2000%05dGB', $i), 'TPL48HV', '2026-11-24', (string) (1700000 + $i));
        }
        // 25 Nov Tracked 48: 12 Vape and Go, 4 Electrofag, 3 Hayati (# references, no CW parcel), 1 held (the manual channel: shop not known)
        for ($i = 0; $i < 12; $i++) {
            self::rmOrder($this->vpg, (string) (4100 + $i), (string) (1710000 + $i), '2026-11-25', sprintf('JV2100%05dGB', $i));
            $labels[] = RmFixtures::label(sprintf('JV2100%05dGB', $i), 'TPL48HV', '2026-11-25', (string) (1710000 + $i));
        }
        for ($i = 0; $i < 4; $i++) {
            self::rmOrder($this->ef, (string) (4200 + $i), (string) (6000 + $i), '2026-11-25', sprintf('JV2200%05dGB', $i));
            $labels[] = RmFixtures::label(sprintf('JV2200%05dGB', $i), 'TPL48HV', '2026-11-25', (string) (6000 + $i));
        }
        for ($i = 0; $i < 3; $i++) {
            $labels[] = RmFixtures::label(sprintf('JV2300%05dGB', $i), 'TPL48HV', '2026-11-25', '#' . (900 + $i), ['channel_code' => 'woocommerce']);
        }
        $labels[] = RmFixtures::label('JV240000000GB', 'TPL48HV', '2026-11-25', null, ['channel_code' => 'manual']);
        for ($i = 0; $i < 4; $i++) {
            self::rmOrder($this->vpg, (string) (4300 + $i), (string) (1730000 + $i), '2026-11-25', sprintf('OX2300%05dGB', $i), 'TPM24HV');
            $labels[] = RmFixtures::label(sprintf('OX2300%05dGB', $i), 'TPM24HV', '2026-11-25', (string) (1730000 + $i));
        }
        $this->labels($labels);
        $this->rmBill([RmBill::line('2026-11-24', 'TPL', 10, 2540, '901'), RmBill::line('2026-11-24', 'TPL', 1, -2500, '902'),
            RmBill::line('2026-11-25', 'TPL', 12, 3048, '903'), RmBill::line('2026-11-25', 'TPM', 5, 1690, '904')], '9070000010', 'Nov 30, 2026');
        $ev = self::ev();
        $b = [];
        foreach ($ev['part_b'] as $g) {
            $b[$g['day'] . '|' . $g['product']] = $g;
        }
        self::assertArrayNotHasKey('2026-11-24|TPL', $b, 'all charged and a credit: nothing outstanding');
        self::assertArrayNotHasKey('2026-11-25|TPM', $b, 'billed more units than labels: nothing outstanding');
        // the independent count: labels priced and units charged straight from carrier_label and carrier_bill_row, the split recomputed
        $n = (int) self::$db->value("SELECT COUNT(*) FROM carrier_label WHERE manifest_day = '2026-11-25' AND service_code = 'TPL48HV'");
        $q = (int) self::$db->value("SELECT SUM(qty) FROM carrier_bill_row WHERE service_date = '2026-11-25' AND product_code = 'TPL' AND qty > 0 AND net_pence > 0");
        $out = ($n - $q) * 254;
        self::assertSame([20, 12, 2032], [$n, $q, $out]);
        $ef = intdiv($out * 4, 20);
        $hayati = intdiv($out * 3, 20);
        $held = intdiv($out * 1, 20);
        $vpg = $out - $ef - $hayati - $held;
        self::assertSame([406, 304, 101, 1221], [$ef, $hayati, $held, $vpg]);
        self::assertSame([$this->vpg => $vpg, $this->ef => $ef], $b['2026-11-25|TPL']['shops'], 'only the shops\' shares are estimated');
        // the credit is still in the 24 Nov day line; the 25 Nov day line and Part B cancel for each shop
        $s24 = self::sum('2026-11-24', '2026-11-24', $this->vpg);
        self::assertSame(['cost' => 2540, 'other' => -2500, 'est' => 0, 'sum' => 40], $s24);
        $s25 = self::sum('2026-11-25', '2026-11-25', $this->vpg);
        self::assertSame(12 * 254 + 4 * 338, $s25['cost']);
        self::assertSame(-$vpg + (1690 - 4 * 338), $s25['other'], 'the Tracked 48 day line less the Tracked 24 billed-more line');
        self::assertSame($vpg, $s25['est']);
        self::assertSame(['cost' => 4 * 254, 'other' => -$ef, 'est' => $ef, 'sum' => 4 * 254], self::sum('2026-11-25', '2026-11-25', $this->ef));
    }

    /**
     * r1 High 3: a charge already in a shop's profit though not on its order gives no estimate, each alone: a DPD postage line not matched with
     * the parcel's consignment; a Royal Mail label priced on another order; one on the shop's line; a Parcel2Go price booked to the shop.
     */
    public function test_r1h3_charge_in_a_shop_line(): void
    {
        // DPD: the bill came before the parcel reached CW: its line is not matched (in "not on an order") until the nightly re-match
        $this->dpdBill([self::dpdLine('2026-11-26', '6520000001', 380), self::dpdLine('2026-11-26', '6520000099', 376)], '62200001');
        self::dpdOrder($this->vpg, '5001', '1800001', '2026-11-26', '6520000001');
        // Royal Mail: a label priced on its order, then a second CW parcel of the same number; a label on the shop's line (no CW parcel then),
        // then its CW parcel
        self::rmOrder($this->vpg, '5002', '1800002', '2026-11-26', 'JV300000001GB');
        $this->labels([RmFixtures::label('JV300000001GB', 'TPL48HV', '2026-11-26', '1800002'), RmFixtures::label('JV300000002GB', 'TPL48HV', '2026-11-26', '1800004')]);
        $this->rmBill([RmBill::line('2026-11-26', 'TPL', 2, 508, '901')], '9070000020', 'Nov 30, 2026');
        self::rmOrder($this->vpg, '5003', '1800003', '2026-11-26', 'JV300000001GB');
        self::rmOrder($this->vpg, '5004', '1800004', '2026-11-26', 'JV300000002GB');
        // Parcel2Go: a label priced and booked to the shop's "not on an order"; a CW Royal Mail parcel with its number
        self::rmOrder($this->vpg, '5005', '1800005', '2026-11-26', 'JV300000005GB');
        $this->p2gPriceToShop('JV300000005GB', '2026-11-26', 289);
        $ev = self::ev();
        self::assertSame('covered_dpd', self::st($ev, $this->vpg, '5001'));
        self::assertSame('real', self::st($ev, $this->vpg, '5002'));
        self::assertSame('covered_elsewhere', self::st($ev, $this->vpg, '5003'), 'priced on another order');
        self::assertSame('covered_elsewhere', self::st($ev, $this->vpg, '5004'), 'priced on the shop\'s line');
        self::assertSame('covered_p2g', self::st($ev, $this->vpg, '5005'));
        $s = self::sum('2026-11-26', '2026-11-26', $this->vpg);
        self::assertSame(0, $s['est'], 'no estimate stands beside a charge already counted');
        self::assertSame(['cost' => 254, 'other' => 380 + 376 + 254 + 289], ['cost' => $s['cost'], 'other' => $s['other']]);
        self::assertSame($s['cost'] + $s['other'], $s['sum']);
    }

    /**
     * r1 High 3, not closed in round 2: the 25 Nov report leaves out a CW parcel; that day is billed one unit above its labels; the reports of
     * 26-28 Nov are not loaded: the parcel is covered by the billed-more unit at once. The reverse: 10 labels priced, 6 units charged and one odd
     * label: E = 0, the odd label's parcel IS estimated; the tail makes 11 units: covered, and the SUM does not move.
     */
    public function test_r1h3_billed_more_with_reports_missing(): void
    {
        $labels = [];
        for ($i = 0; $i < 3; $i++) {
            self::rmOrder($this->vpg, (string) (6000 + $i), (string) (1900000 + $i), '2026-11-25', sprintf('JV4000%05dGB', $i));
            $labels[] = RmFixtures::label(sprintf('JV4000%05dGB', $i), 'TPL48HV', '2026-11-25', (string) (1900000 + $i));
        }
        self::rmOrder($this->vpg, '6009', '1900009', '2026-11-25', 'JV400000009GB'); // not in the 25 Nov report
        // 24 Nov: 10 labels and one odd label (no service: never priced)
        for ($i = 0; $i < 10; $i++) {
            self::rmOrder($this->vpg, (string) (6100 + $i), (string) (1910000 + $i), '2026-11-24', sprintf('JV4100%05dGB', $i));
            $labels[] = RmFixtures::label(sprintf('JV4100%05dGB', $i), 'TPL48HV', '2026-11-24', (string) (1910000 + $i));
        }
        self::rmOrder($this->vpg, '6199', '1910099', '2026-11-24', 'JV410000099GB');
        $labels[] = RmFixtures::label('JV410000099GB', 'TPL48HV', '2026-11-24', '1910099', ['service_code' => null]);
        // 20 Nov: one label fully charged (the Tracked 48 price)
        self::rmOrder($this->vpg, '6200', '1920000', '2026-11-20', 'JV420000000GB');
        $labels[] = RmFixtures::label('JV420000000GB', 'TPL48HV', '2026-11-20', '1920000');
        $this->labels($labels);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-26', '2026-11-27', '2026-11-28');
        $this->rmBill([RmBill::line('2026-11-25', 'TPL', 4, 1016, '901'), RmBill::line('2026-11-24', 'TPL', 6, 1524, '902'), RmBill::line('2026-11-20', 'TPL', 1, 254, '903')],
            '9070000030', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('covered_excess', self::st($ev, $this->vpg, '6009'), 'its 2.54 is in the billed-more line: no estimate');
        self::assertSame('estimated', self::st($ev, $this->vpg, '6199'), 'E = 0: the odd label stays estimated');
        self::assertSame(254, self::parcel($ev, $this->vpg, '6199')['rate']);
        $s25 = self::sum('2026-11-25', '2026-11-25', $this->vpg);
        self::assertSame(['cost' => 3 * 254, 'other' => 254, 'est' => 0, 'sum' => 4 * 254], $s25);
        $before = self::sum('2026-11-24', '2026-11-24', $this->vpg);
        self::assertSame(['cost' => 2540, 'other' => 1524 - 2540, 'est' => (10 - 6) * 254 + 254, 'sum' => 2540 + 254], $before);
        // the tail: 5 more units of 24 Nov make 11 for 10 labels: the odd label's parcel is covered, the SUM stays
        $this->rmBill([RmBill::line('2026-11-24', 'TPL', 5, 1270, '904')], '9070000031', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('covered_excess', self::st($ev, $this->vpg, '6199'));
        $after = self::sum('2026-11-24', '2026-11-24', $this->vpg);
        self::assertSame(['cost' => 2540, 'other' => 1524 + 1270 - 2540, 'est' => 0, 'sum' => 2540 + 254], $after);
        self::assertSame($before['sum'], $after['sum']);
    }

    /**
     * r1 High 4: no half-published state. Two reads in two snapshots around a bill store give two whole results; inside ONE snapshot a bill
     * committed while the evaluation reads is seen by none of its reads (statuses, rates and Part B from one moment); the nightly note killed
     * mid-write leaves no row, and a second note the same night is refused.
     */
    public function test_r1h4_no_half_published_state(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-26', '6530000002');
        self::dpdOrder($this->vpg, '7004', '2000004', '2026-11-26', '6530000004');
        $this->dpdBill([self::dpdLine('2026-11-26', '6530000002', 376)], '62300001');
        $n0 = DeliveryEstimates::$evaluations;
        $first = self::ev();
        // a bill stored while ONE snapshot is open, between two of the evaluation's reads (after the first ones, before the DPD lines): the
        // evaluation on its own connection, the bill through the writer on the test's (nothing kept: the evaluation in that snapshot, DE3)
        $conn = TestDb::connect();
        $conn->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\CW\Tests\Support\HookedStatement::class, []]);
        $hit = false;
        \CW\Tests\Support\HookedStatement::$before = ['SELECT l.match_state, l.channel_id, l.order_ref, l.parcel_ref, l.consignment' => function () use (&$hit): void {
            $hit = true;
            $this->dpdBill([self::dpdLine('2026-11-27', '6530000001', 450)], '62300002');
        }];
        $inside = ProfitDays::snapshot($conn, static fn (): array => DeliveryEstimates::evaluate($conn));
        \CW\Tests\Support\HookedStatement::$before = [];
        self::assertTrue($hit, 'the bill was stored in the middle of the evaluation');
        self::assertSame('62300002', (string) self::$db->value("SELECT invoice_no FROM carrier_invoice WHERE invoice_no = '62300002' AND status = 'live'"), 'and committed');
        self::assertSame('estimated', self::st($inside, $this->vpg, '7001'), 'the snapshot never sees it');
        self::assertSame($first['rates'], $inside['rates'], 'nor its price');
        self::assertSame($first['days'], $inside['days']);
        $second = self::ev();
        self::assertSame('real', self::st($second, $this->vpg, '7001'), 'the next snapshot sees it whole');
        self::assertSame(3, DeliveryEstimates::$evaluations - $n0, 'each snapshot evaluates once');
        self::assertNotSame($first['serial'], $inside['serial']);
        // kept (DE16, DE18): a page that finds no row works it out under the lock in a snapshot of its own; a bill stored in the middle of THAT
        // evaluation: the row names the stamp of its snapshot (before the bill), and the page, which runs again after it, is never served that row
        \CW\Profit\DeliveryEstimateCache::$enabled = true;
        $hit = false;
        \CW\Tests\Support\HookedStatement::$before = ['SELECT l.match_state, l.channel_id, l.order_ref, l.parcel_ref, l.consignment' => function () use (&$hit): void {
            $hit = true;
            $this->dpdBill([self::dpdLine('2026-11-27', '6530000004', 450)], '62300003');
        }];
        $n1 = DeliveryEstimates::$evaluations;
        $page = ProfitDays::snapshot($conn, static fn (): array => DeliveryEstimates::evaluate($conn));
        \CW\Tests\Support\HookedStatement::$before = [];
        self::assertTrue($hit, 'the bill was stored in the middle of the kept evaluation');
        self::assertSame('real', self::st($page, $this->vpg, '7004'), 'the page is served what the bills say after it');
        self::assertSame(2, DeliveryEstimates::$evaluations - $n1, 'the row of the snapshot before the bill never served: worked out again');
        self::assertSame($page['stamp'], (string) self::$db->value('SELECT stamp FROM delivery_est_cache WHERE id = 1'), 'the row names its own snapshot\'s stamp');
        \CW\Profit\DeliveryEstimateCache::$enabled = false;

        // the nightly note: killed mid-write, nothing; whole, once a night
        // (an order just written is the order flow's: a kept evaluation serves it up to 15 minutes late, DE17; the note's own test reads it fresh)
        \CW\Profit\DeliveryEstimateCache::$enabled = false;
        self::dpdOrder($this->vpg, '7003', '2000003', '2026-11-28', '6530000003');
        try {
            DeliveryEstimates::note(self::$db, static fn (): never => throw new \RuntimeException('killed'));
            self::fail('killed');
        } catch (\RuntimeException $e) {
            self::assertSame('killed', $e->getMessage());
        }
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_snapshot'), 'no row of a note killed mid-write');
        $r = DeliveryEstimates::note(self::$db);
        self::assertGreaterThan(0, $r['rows']);
        self::assertSame(1, (int) self::$db->value("SELECT est_parcels FROM delivery_est_snapshot WHERE channel_id = ? AND day = '2026-11-28' AND carrier = 'dpd'", [$this->vpg]));
        $count = (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_snapshot');
        $refused = false;
        try {
            DeliveryEstimates::note(self::$db);
        } catch (\Throwable) {
            $refused = true;
        }
        self::assertTrue($refused, 'a second note the same night is refused');
        self::assertSame($count, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_snapshot'));
    }

    /**
     * r2 High 1: a Special Delivery manifest of 10 labels: 6 units on a row dated before the read scope, 4 inside it: the balance is 0 (every
     * row of the manifest is read), not 6 units still to come.
     */
    public function test_r2h1_manifest_split_across_the_scope(): void
    {
        $labels = [];
        for ($i = 0; $i < 10; $i++) {
            self::rmOrder($this->vpg, (string) (8000 + $i), (string) (2100000 + $i), '2026-11-24', sprintf('AS5000%05dGB', $i), 'SD1');
            $labels[] = RmFixtures::label(sprintf('AS5000%05dGB', $i), 'SD1', '2026-11-24', (string) (2100000 + $i), ['manifest_no' => 3001, 'sales_order' => '5150003001']);
        }
        self::rmOrder($this->vpg, '8100', '2110000', '2026-11-24', 'JV510000000GB');
        $labels[] = RmFixtures::label('JV510000000GB', 'TPL48HV', '2026-11-24', '2110000');
        $this->labels($labels);
        $this->rmBill([RmBill::line('2026-11-08', 'SD1', 6, 6438, 'CLICK AND DROP M3001', '5150003001'), RmBill::line('2026-11-24', 'TPL', 1, 254, '901')],
            '9070000040', 'Nov 25, 2026');
        $this->rmBill([RmBill::line('2026-11-25', 'SD1', 4, 4292, 'CLICK AND DROP M3001', '5150003001')], '9070000041', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-25', $ev['accounts'][$this->rmAcct]['through']);
        self::assertGreaterThan('2026-11-08', $ev['scope']['royal_mail|' . $this->vpg], 'the 6-unit row is dated before the read scope');
        self::assertSame([], array_values(array_filter($ev['part_b'], static fn (array $g): bool => $g['kind'] === 'band')), 'balance 0: 10 units for 10 labels');
        self::assertSame('real', self::st($ev, $this->vpg, '8000'));
        $s = self::sum('2026-11-24', '2026-11-24', $this->vpg);
        self::assertSame(['cost' => 6438 + 4292 + 254, 'other' => 0, 'est' => 0, 'sum' => 6438 + 4292 + 254], $s);
    }

    /**
     * r2 High 2: the bills give a read scope from 13 Nov; the report of 12 Nov is missing; a Royal Mail parcel labelled 12 Nov is still read and
     * estimated (bill in, waiting for the report) and not ended by the bills; with the report loaded and no unit for it, it ends only when the
     * bills are 14 days past it (the last bill undone: estimated again; a later bill: ended).
     */
    public function test_r2h2_scope_never_drops_a_waiting_parcel(): void
    {
        self::rmOrder($this->vpg, '9012', '2200012', '2026-11-12', 'JV600000012GB');
        self::rmOrder($this->vpg, '9019', '2200019', '2026-11-19', 'JV600000019GB');
        self::rmOrder($this->vpg, '9026', '2200026', '2026-11-26', 'JV600000026GB');
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-12');
        $this->labels([RmFixtures::label('JV600000019GB', 'TPL48HV', '2026-11-19', '2200019'), RmFixtures::label('JV600000026GB', 'TPL48HV', '2026-11-26', '2200026')]);
        $this->rmBill([RmBill::line('2026-11-12', 'TPL', 2, 508, '901'), RmBill::line('2026-11-19', 'TPL', 1, 254, '902')], '9070000050', 'Nov 23, 2026');
        $last = $this->rmBill([RmBill::line('2026-11-26', 'TPL', 1, 254, '903')], '9070000051', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-26', $ev['accounts'][$this->rmAcct]['through']);
        self::assertLessThanOrEqual('2026-11-12', $ev['scope']['royal_mail|' . $this->vpg], 'a report missing widens the scope');
        self::assertSame('estimated', self::st($ev, $this->vpg, '9012'), 'not ended: its possible days are not all covered');
        self::assertTrue(self::parcel($ev, $this->vpg, '9012')['waiting_report']);
        self::assertSame(254, self::sum('2026-11-12', '2026-11-12', $this->vpg)['est']);
        // the 12 Nov report loaded (two labels of other orders, none for 9012) and the day planned: 2 labels for 2 units, no unit for it; the bills
        // are 14 days past it: ended
        RmFixtures::report(new RoyalMailBills(self::$db, $this->clock()), self::system(), $this->rmAcct, [RmFixtures::label('JV600000901GB', 'TPL48HV', '2026-11-12', null, ['channel_code' => 'manual']),
            RmFixtures::label('JV600000902GB', 'TPL48HV', '2026-11-12', null, ['channel_code' => 'manual'])], '2026-11-12', '2026-11-12');
        (new RoyalMailBills(self::$db, $this->clock()))->replan(self::system(), $this->rmAcct);
        // ended (when the read reaches it) or left out of the read (the scope starts where an estimate can still be: the bills are past it)
        self::assertContains(self::st(self::ev(), $this->vpg, '9012'), ['ended:no_label', 'not read']);
        self::assertSame(0, self::sum('2026-11-12', '2026-11-12', $this->vpg)['est']);
        // the last bill undone: the bills are back at 19 Nov (7 days past it): estimated again
        (new RoyalMailBills(self::$db, $this->clock()))->undo(self::system(), $last);
        $ev = self::ev();
        self::assertSame('2026-11-19', $ev['accounts'][$this->rmAcct]['through']);
        self::assertSame('estimated', self::st($ev, $this->vpg, '9012'));
        // a later bill to 26 Nov: 14 days past it: ended again
        $this->rmBill([RmBill::line('2026-11-26', 'TPL', 1, 254, '905')], '9070000052', 'Nov 30, 2026');
        self::assertContains(self::st(self::ev(), $this->vpg, '9012'), ['ended:no_label', 'not read']);
        self::assertSame(0, self::sum('2026-11-12', '2026-11-12', $this->vpg)['est']);
    }

    /**
     * r2 High 3: the last fully charged Tracked 48 day is 8 Nov; a bill to 26 Nov is live but its postage waits for the reports of 24-26 Nov,
     * and the bills move the read scope to 13 Nov: a newer Tracked 48 parcel is still priced at 8 Nov's price (the rate's own lookback), never
     * "no price yet".
     */
    public function test_r2h3_waiting_bill_keeps_the_rate(): void
    {
        self::rmOrder($this->vpg, '9108', '2300008', '2026-11-08', 'JV700000008GB');
        self::rmOrder($this->vpg, '9115', '2300015', '2026-11-15', 'OX700000015GB', 'TPM24HV');
        self::rmOrder($this->vpg, '9122', '2300022', '2026-11-22', 'OX700000022GB', 'TPM24HV');
        self::rmOrder($this->vpg, '9120', '2300020', '2026-11-20', 'JV700000020GB');
        $this->labels([RmFixtures::label('JV700000008GB', 'TPL48HV', '2026-11-08', '2300008'), RmFixtures::label('OX700000015GB', 'TPM24HV', '2026-11-15', '2300015'),
            RmFixtures::label('OX700000022GB', 'TPM24HV', '2026-11-22', '2300022')]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-24', '2026-11-25', '2026-11-26');
        $this->rmBill([RmBill::line('2026-11-08', 'TPL', 1, 254, '901')], '9070000060', 'Nov 9, 2026');
        $this->rmBill([RmBill::line('2026-11-15', 'TPM', 1, 338, '902')], '9070000061', 'Nov 16, 2026');
        $this->rmBill([RmBill::line('2026-11-22', 'TPM', 1, 338, '903')], '9070000062', 'Nov 23, 2026');
        $this->rmBill([RmBill::line('2026-11-26', 'TPL', 3, 762, '904')], '9070000063', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-26', $ev['accounts'][$this->rmAcct]['through']);
        self::assertSame('2026-11-13', $ev['scope']['royal_mail|' . $this->vpg]);
        self::assertSame('estimated', self::st($ev, $this->vpg, '9120'));
        self::assertSame(254, self::parcel($ev, $this->vpg, '9120')['rate'], 'priced at the 8 Nov price');
        self::assertSame('2026-11-08', $ev['rates']['royal_mail|' . $this->rmAcct . '|TPL']['day']);
        self::assertSame(254, self::sum('2026-11-20', '2026-11-20', $this->vpg)['est']);
    }

    /** A Parcel2Go label priced and booked to Vape and Go's "not on an order" (its tracking number known): the rows as Parcel2Go::store leaves them. */
    private function p2gPriceToShop(string $tracking, string $day, int $pence): void
    {
        $acct = self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('parcel2go', 'p2g-vapeandgo', 'Parcel2Go (Vape and Go)', 'p2g_api', 'p2g_api', 'p2g_vapeandgo', ?, 'active')", [$this->rmFix['vpg_party']]);
        $inv = self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, gross_pence, "
            . "line_count, file_sha256, status, uploaded_actor, uploaded_at) VALUES ('parcel2go', 'p2g-vapeandgo', 'TX-1', ?, ?, ?, ?, ?, 0, ?, 1, ?, 'live', 'system:est_test', UTC_TIMESTAMP(6))",
            [$day, $day, $day, $this->vpg, $pence, $pence, str_repeat('a', 64)]);
        self::$db->exec("INSERT INTO carrier_bill_row (invoice_id, row_no, service_date, product_code, qty, net_pence, gross_pence, vat_code, ref_kind) VALUES (?, 1, ?, 'P2G', 1, ?, ?, 'S', 'none')",
            [$inv, $day, $pence, $pence]);
        self::$db->exec("INSERT INTO p2g_line (account_id, order_line_id, source, kind, parcels, paid_at, paid_day, price_state, invoice_id, first_at, updated_at) "
            . "VALUES (?, 150000001, 'api', 'parcel', 1, ?, ?, 'priced', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$acct, $day . ' 09:00:00', $day, $inv]);
        self::$db->exec("INSERT INTO p2g_parcel (account_id, order_line_id, parcel_no, tracking_no, tracking_source) VALUES (?, 150000001, 1, ?, 'tracking_api')", [$acct, $tracking]);
        self::$db->exec("INSERT INTO p2g_charge (invoice_id, row_no, account_id, order_line_id, kind) VALUES (?, 1, ?, 150000001, 'price')", [$inv, $acct]);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, day, pence, made_at) VALUES (?, 1, 'row', 'two_parcels', NULL, 'shop', ?, ?, ?, UTC_TIMESTAMP(6))",
            [$inv, $this->vpg, $day, $pence]);
        ProfitDays::bump(self::$db, $this->vpg, $day, ['delivery_other' => $pence]);
    }
}
