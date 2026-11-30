<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\DeliveryBills;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\DpdCsv;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\TestDb;

/**
 * The Codex review of round 1 (d10a2030; cw_work/cw1197_estimated_delivery/codex_r1_build.txt): one test per High of the code, each shown
 * failing on d10a2030 on an ASSERTION first (kits/estdelivery_cw1197/logs/r2_red.log), then green. Every test asserts the status and the SUM.
 * SYNTHETIC data only.
 */
final class DeliveryEstimatesFixR1Test extends EstTestCase
{
    /**
     * High 1: Parcel2Go coverage per parcel share and in the matcher's own window. A two-parcel Parcel2Go label: parcel 1's share booked to its
     * CW order, parcel 2's still held: parcel 2's CW parcel keeps its estimate. A Parcel2Go price paid 9 Nov booked to the shop's line, its
     * tracking number a CW parcel labelled 22 Nov (inside Parcel2Go's window of 14 days): covered, though the read scope starts 13 Nov.
     */
    public function test_h1_p2g_share_and_window(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]); // DPD alone decides the scope here
        self::dpdOrder($this->vpg, '1', '4000001', '2026-11-19', '6800000001');
        $this->dpdBill([self::dpdLine('2026-11-19', '6800000001', 376)], '62600001');
        self::dpdOrder($this->vpg, '10', '4000010', '2026-11-24', '6800000010');
        self::dpdOrder($this->vpg, '11', '4000011', '2026-11-24', '6800000011');
        self::dpdOrder($this->vpg, '12', '4000012', '2026-11-22', '6800000012');
        $acct = $this->p2gAccount();
        // the two-parcel label: one price row of 6.00, its two shares: 3.00 on order 10's parcel, 3.00 held (no CW parcel fitted yet)
        $inv = $this->p2gBill($acct, 'TX-10', '2026-11-24', 600, 150000010, ['6800000010', '6800000011']);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, order_ref, parcel_ref, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'label', NULL, 'order', ?, '10', 'odl:10', '2026-11-24', 300, UTC_TIMESTAMP(6))", [$inv, $this->vpg]);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, held_reason, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'no_tracking', NULL, 'held', 'no_tracking', '2026-11-24', 300, UTC_TIMESTAMP(6))", [$inv]);
        self::$db->exec("UPDATE p2g_parcel SET cw_channel_id = ?, cw_order_ref = '10', cw_parcel_ref = 'odl:10', pinned_at = UTC_TIMESTAMP(6) WHERE account_id = ? "
            . 'AND order_line_id = 150000010 AND parcel_no = 1', [$this->vpg, $acct]);
        ProfitDays::bump(self::$db, $this->vpg, '2026-11-24', ['delivery_cost' => 300]);
        // the label paid 9 Nov, booked to the shop's line
        $inv2 = $this->p2gBill($acct, 'TX-12', '2026-11-09', 289, 150000012, ['6800000012']);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'two_parcels', NULL, 'shop', ?, '2026-11-09', 289, UTC_TIMESTAMP(6))", [$inv2, $this->vpg]);
        ProfitDays::bump(self::$db, $this->vpg, '2026-11-09', ['delivery_other' => 289]);
        $ev = self::ev();
        self::assertSame('2026-11-13', $ev['scope']['dpd|' . $this->vpg]);
        self::assertSame(['real', 'estimated', 'covered_p2g'], [self::st($ev, $this->vpg, '10'), self::st($ev, $this->vpg, '11'), self::st($ev, $this->vpg, '12')],
            'the held share covers nothing; the booked 9 Nov price covers the 22 Nov parcel');
        self::assertSame(376, self::sum('2026-11-24', '2026-11-24', $this->vpg)['est']);
        self::assertSame(0, self::sum('2026-11-22', '2026-11-22', $this->vpg)['est']);
    }

    /**
     * High 2: a re-opened parcel brings its own live evidence. A DPD parcel labelled 14 Nov matched on the 21 Nov week's bill, the bill replaced
     * by a file whose line of it is ambiguous (a second CW parcel of the number came meanwhile), the 28 Nov bill live (the scope starts 22 Nov):
     * the replacement's postage is in "charges not on an order": covered, no estimate beside it.
     */
    public function test_h2_reopened_parcel_reads_its_live_evidence(): void
    {
        self::dpdOrder($this->vpg, '20', '4000020', '2026-11-14', '6810000020');
        self::dpdOrder($this->vpg, '21', '4000021', '2026-11-28', '6810000021');
        $w1 = [self::dpdLine('2026-11-14', '6810000020', 380), self::dpdLine('2026-11-21', '6819999999', 376)];
        $bill1 = $this->dpdBill($w1, '62610001');
        $this->dpdBill([self::dpdLine('2026-11-28', '6810000021', 376)], '62610002');
        self::assertSame('not read', self::st(self::ev(), $this->vpg, '20'), 'billed, before the read scope');
        self::dpdOrder($this->vpg, '22', '4000022', '2026-11-14', '6810000020', 'DPD', '2026-11-14 11:00:00');
        (new DeliveryBills(self::$db, $this->clock()))->replace(self::system(), $bill1, DpdCsv::file([self::dpdLine('2026-11-14', '6810000020', 381), $w1[1]],
            ['invoice' => '62610001']));
        self::assertSame('ambiguous', (string) self::$db->value("SELECT l.match_state FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' "
            . "WHERE l.consignment = '6810000020'"));
        $ev = self::ev();
        self::assertSame('2026-11-22', $ev['scope']['dpd|' . $this->vpg]);
        self::assertSame('covered_dpd', self::st($ev, $this->vpg, '20'));
        $s = self::sum('2026-11-14', '2026-11-14', $this->vpg);
        self::assertSame(['cost' => 0, 'other' => 381, 'est' => 0, 'sum' => 381], $s, 'the postage once, in "not on an order"');
    }

    /**
     * High 3: a Royal Mail upload that failed (never stored: system:not_stored) re-opens nothing; a re-opened parcel still ends at the age cap.
     */
    public function test_h3_failed_upload_reopens_nothing_and_the_age_cap_applies(): void
    {
        // a parcel labelled 10 Nov in the report, its day never charged; bills to 26 Nov: the bills are 16 days past it (ended, out of the read)
        self::rmOrder($this->vpg, '30', '4000030', '2026-11-10', 'JV800000030GB');
        self::rmOrder($this->vpg, '31', '4000031', '2026-11-19', 'JV800000031GB');
        self::rmOrder($this->vpg, '32', '4000032', '2026-11-26', 'JV800000032GB');
        $this->labels([RmFixtures::label('JV800000030GB', 'TPL48HV', '2026-11-10', '4000030'), RmFixtures::label('JV800000031GB', 'TPL48HV', '2026-11-19', '4000031'),
            RmFixtures::label('JV800000032GB', 'TPL48HV', '2026-11-26', '4000032')]);
        $this->rmBill([RmBill::line('2026-11-19', 'TPL', 1, 254, '901')], '9070000300', 'Nov 23, 2026');
        $this->rmBill([RmBill::line('2026-11-26', 'TPL', 1, 254, '902')], '9070000301', 'Nov 30, 2026');
        self::assertContains(self::st(self::ev(), $this->vpg, '30'), ['ended:never_charged', 'not read']);
        // a bill charging 10 Nov that cannot be stored (the order's snapshot guard held elsewhere): kept as not stored
        $other = TestDb::connect();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [OrderSnapshots::lockName($this->vpg, '30')]));
        try {
            $this->rmBill([RmBill::line('2026-11-10', 'TPL', 1, 254, '903')], '9070000302', 'Nov 30, 2026');
            self::fail('busy');
        } catch (\CW\CwException $e) {
            self::assertSame('busy', $e->errorCode);
        } finally {
            $other->value('SELECT RELEASE_ALL_LOCKS()');
        }
        self::assertSame(RoyalMailBills::NOT_STORED, (string) self::$db->value("SELECT ended_actor FROM carrier_invoice WHERE invoice_no = '9070000302'"));
        $ev = self::ev();
        self::assertContains(self::st($ev, $this->vpg, '30'), ['ended:never_charged', 'not read'], 'a bill never stored re-opens nothing');
        self::assertSame(0, self::sum('2026-11-10', '2026-11-10', $this->vpg)['est']);
        // the age cap: a DPD parcel labelled 1 Nov billed on a bill later undone, today 20 Dec (the cap 5 Nov): ended, not re-opened for ever
        $this->at = '2026-12-20 12:00:00';
        self::dpdOrder($this->vpg, '33', '4000033', '2026-11-01', '6820000033');
        self::dpdOrder($this->vpg, '34', '4000034', '2026-12-10', '6820000034');
        $old = $this->dpdBill([self::dpdLine('2026-11-08', '6820000033', 376)], '62620001');
        $this->dpdBill([self::dpdLine('2026-12-10', '6820000034', 376)], '62620002');
        (new DeliveryBills(self::$db, $this->clock()))->undo(self::system(), $old);
        self::assertSame('ended:age_cap', self::st(self::ev(), $this->vpg, '33'));
        self::assertSame(0, self::sum('2026-11-01', '2026-11-01', $this->vpg)['est']);
    }

    /**
     * High 4: Special Delivery rows by the planner's band and manifest rules, waiting rows left out. A manifest of 10 labels: 6 units charged, 4
     * units on a row of a day with no report (waiting, in no profit) and a surcharge row carrying the manifest's reference: 6 units charged, Part B
     * = 4 units, the manifest is not fully charged (no rate from it).
     */
    public function test_h4_special_delivery_rows_by_band_rules_waiting_excluded(): void
    {
        $labels = [];
        for ($i = 0; $i < 10; $i++) {
            self::rmOrder($this->vpg, (string) (40 + $i), (string) (4000040 + $i), '2026-11-24', sprintf('AS9000%05dGB', $i), 'SD1');
            $labels[] = RmFixtures::label(sprintf('AS9000%05dGB', $i), 'SD1', '2026-11-24', (string) (4000040 + $i), ['manifest_no' => 4001, 'sales_order' => '5150040010']);
        }
        $this->labels($labels);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-27');
        $this->rmBill([RmBill::line('2026-11-24', 'SD1', 6, 6438, 'CLICK AND DROP M4001', '5150040010'), RmBill::line('2026-11-27', 'SD1', 4, 4292, 'CLICK AND DROP M4001', '5150040010'),
            RmBill::line('2026-11-24', 'RW4', 1, 420, 'CLICK AND DROP M4001')], '9070000400', 'Nov 30, 2026');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM carrier_allocation WHERE ended_at IS NULL AND how = 'waiting'"), 'the 27 Nov row waits');
        $ev = self::ev();
        $band = array_values(array_filter($ev['part_b'], static fn (array $g): bool => $g['kind'] === 'band'));
        self::assertCount(1, $band, 'the four units still to come');
        self::assertSame([10, 6, 1073], [$band[0]['labels'], $band[0]['units'], $band[0]['price']]);
        self::assertArrayNotHasKey('royal_mail|' . $this->rmAcct . '|SD1', $ev['rates'], 'a manifest not fully charged sets no rate');
        self::assertSame(4 * 1073, self::sum('2026-11-24', '2026-11-24', $this->vpg)['est'] - 0);
    }

    /**
     * High 5: a report import before the re-plan never ends an estimate while its day's bill row still waits. The bills 16 days past a parcel with
     * no label, its day's row waiting (no report), then the report's cover committed (the re-plan not run yet): still estimated.
     */
    public function test_h5_report_cover_before_replan_keeps_the_estimate(): void
    {
        self::rmOrder($this->vpg, '50', '4000050', '2026-11-10', 'JV810000050GB');
        self::rmOrder($this->vpg, '51', '4000051', '2026-11-19', 'JV810000051GB');
        self::rmOrder($this->vpg, '52', '4000052', '2026-11-26', 'JV810000052GB');
        $this->labels([RmFixtures::label('JV810000051GB', 'TPL48HV', '2026-11-19', '4000051'), RmFixtures::label('JV810000052GB', 'TPL48HV', '2026-11-26', '4000052')]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-10');
        $this->rmBill([RmBill::line('2026-11-10', 'TPL', 1, 254, '901'), RmBill::line('2026-11-19', 'TPL', 1, 254, '902')], '9070000500', 'Nov 23, 2026');
        $this->rmBill([RmBill::line('2026-11-26', 'TPL', 1, 254, '903')], '9070000501', 'Nov 30, 2026');
        self::assertSame('estimated', self::st(self::ev(), $this->vpg, '50'));
        RmFixtures::covered(self::$db, $this->rmAcct, '2026-11-10', '2026-11-10'); // the report's cover, committed before its re-plan
        $ev = self::ev();
        self::assertSame('estimated', self::st($ev, $this->vpg, '50'), 'the 10 Nov row still waits: its money is in no profit');
        self::assertSame(254, self::sum('2026-11-10', '2026-11-10', $this->vpg)['est']);
    }

    /**
     * High 6: the booked excess is reconciled with the earlier parcels that can take it. Bills to 27 Nov (the scope starts 14 Nov); two Tracked 48
     * parcels with no label, labelled 13 and 14 Nov; 14 Nov billed one unit above its labels: the 13 Nov parcel (first by label time) takes it,
     * the 14 Nov one keeps its estimate.
     */
    public function test_h6_excess_reconciled_with_earlier_overlapping_parcels(): void
    {
        self::rmOrder($this->vpg, '60', '4000060', '2026-11-13', 'JV820000060GB');
        self::rmOrder($this->vpg, '61', '4000061', '2026-11-14', 'JV820000061GB');
        self::rmOrder($this->vpg, '62', '4000062', '2026-11-14', 'JV820000062GB');
        self::rmOrder($this->vpg, '63', '4000063', '2026-11-27', 'JV820000063GB');
        $this->labels([RmFixtures::label('JV820000062GB', 'TPL48HV', '2026-11-14', '4000062'), RmFixtures::label('JV820000063GB', 'TPL48HV', '2026-11-27', '4000063')]);
        $this->rmBill([RmBill::line('2026-11-14', 'TPL', 2, 508, '901'), RmBill::line('2026-11-27', 'TPL', 1, 254, '902')], '9070000600', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-14', $ev['scope']['royal_mail|' . $this->vpg]);
        self::assertSame('estimated', self::st($ev, $this->vpg, '61'), 'the unit is the 13 Nov parcel\'s by the reconciliation\'s order');
        self::assertSame(254, self::sum('2026-11-14', '2026-11-14', $this->vpg)['est']);
    }

    /**
     * High 7: a DPD child row with no money settles a parcel only while its consignment's charged header row is live. A corrected file keeps the
     * child row and leaves out the header: the parcel's postage left the profit: estimated (its bill was replaced).
     */
    public function test_h7_dpd_child_row_needs_a_live_charged_header(): void
    {
        self::dpdOrder($this->vpg, '70', '4000070', '2026-11-25', '6830000070');
        self::dpdOrder($this->vpg, '71', '4000071', '2026-11-26', '6830000071');
        $header = self::dpdLine('2026-11-25', '6830000070', 400);
        $child = DpdCsv::line('25/11/2026', '6830000070/0', 0, ['money' => [], 'blank_money' => true, 'Header' => '15976830000070', 'Parcel No' => '15976830000079']);
        $bill = $this->dpdBill([$header, $child, self::dpdLine('2026-11-25', '6839999999', 376)], '62630001');
        $this->dpdBill([self::dpdLine('2026-11-26', '6830000071', 376)], '62630002');
        self::assertSame('real', self::st(self::ev(), $this->vpg, '70'));
        (new DeliveryBills(self::$db, $this->clock()))->replace(self::system(), $bill, DpdCsv::file([$child, self::dpdLine('2026-11-25', '6839999999', 376)], ['invoice' => '62630001']));
        $ev = self::ev();
        self::assertSame('estimated_replaced', self::st($ev, $this->vpg, '70'), 'the child row alone is no charge');
        self::assertSame(['cost' => 0, 'est' => 376], array_intersect_key(self::sum('2026-11-25', '2026-11-25', $this->vpg), ['cost' => 1, 'est' => 1]));
    }

    private function p2gAccount(): int
    {
        return self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('parcel2go', 'p2g-vapeandgo', 'Parcel2Go (Vape and Go)', 'p2g_api', 'p2g_api', 'p2g_vapeandgo', ?, 'active')", [$this->rmFix['vpg_party']]);
    }

    /** A Parcel2Go bill of one price row of a label of these tracking numbers (its parcels in order); no allocation yet. @param list<string> $tracking */
    private function p2gBill(int $acct, string $no, string $day, int $pence, int $line, array $tracking): int
    {
        $inv = self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, gross_pence, "
            . "line_count, file_sha256, status, uploaded_actor, uploaded_at) VALUES ('parcel2go', 'p2g-vapeandgo', ?, ?, ?, ?, ?, ?, 0, ?, 1, ?, 'live', 'system:est_test', UTC_TIMESTAMP(6))",
            [$no, $day, $day, $day, $this->vpg, $pence, $pence, hash('sha256', $no)]);
        self::$db->exec("INSERT INTO carrier_bill_row (invoice_id, row_no, service_date, product_code, qty, net_pence, gross_pence, vat_code, ref_kind) VALUES (?, 1, ?, 'P2G', 1, ?, ?, 'S', 'none')",
            [$inv, $day, $pence, $pence]);
        self::$db->exec("INSERT INTO p2g_line (account_id, order_line_id, source, kind, parcels, paid_at, paid_day, price_state, invoice_id, first_at, updated_at) "
            . "VALUES (?, ?, 'api', 'parcel', ?, ?, ?, 'priced', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$acct, $line, count($tracking), $day . ' 09:00:00', $day, $inv]);
        foreach ($tracking as $i => $t) {
            self::$db->exec("INSERT INTO p2g_parcel (account_id, order_line_id, parcel_no, tracking_no, tracking_source) VALUES (?, ?, ?, ?, 'tracking_api')", [$acct, $line, $i + 1, $t]);
        }
        self::$db->exec("INSERT INTO p2g_charge (invoice_id, row_no, account_id, order_line_id, kind) VALUES (?, 1, ?, ?, 'price')", [$inv, $acct, $line]);
        return $inv;
    }
}
