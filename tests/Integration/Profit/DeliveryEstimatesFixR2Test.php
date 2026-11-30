<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\DeliveryBills;
use CW\Profit\ProfitDays;
use CW\Tests\Support\DpdCsv;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * The narrow Codex check of f84bc386 (cw_work/cw1197_estimated_delivery/codex_r2_build.txt): the Highs of the code not closed, each shown failing
 * on f84bc386 on an ASSERTION first (kits/estdelivery_cw1197/logs/r3_red.log), then green; and its Mediums of the evaluation. SYNTHETIC data only.
 */
final class DeliveryEstimatesFixR2Test extends EstTestCase
{
    /**
     * H1: a Parcel2Go price row whose posted shares no longer fit its parcels (a third parcel came before Parcel2Go's replan): only the share pinned
     * to its CW parcel is placed; the held share's parcel keeps its estimate (no whole-row fallback).
     */
    public function test_h1_p2g_shares_that_no_longer_fit_cover_only_exact_keys(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '1', '4100001', '2026-11-19', '6900000001');
        $this->dpdBill([self::dpdLine('2026-11-19', '6900000001', 376)], '62800001');
        self::dpdOrder($this->vpg, '10', '4100010', '2026-11-24', '6900000010');
        self::dpdOrder($this->vpg, '11', '4100011', '2026-11-24', '6900000011');
        $acct = $this->p2gAccount();
        $inv = $this->p2gBill($acct, 'TX-20', '2026-11-24', 600, 150000020, ['6900000010', '6900000011']);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, order_ref, parcel_ref, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'label', NULL, 'order', ?, '10', 'odl:10', '2026-11-24', 300, UTC_TIMESTAMP(6))", [$inv, $this->vpg]);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, held_reason, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'no_tracking', NULL, 'held', 'no_tracking', '2026-11-24', 300, UTC_TIMESTAMP(6))", [$inv]);
        self::$db->exec("UPDATE p2g_parcel SET cw_channel_id = ?, cw_order_ref = '10', cw_parcel_ref = 'odl:10', pinned_at = UTC_TIMESTAMP(6) WHERE account_id = ? "
            . 'AND order_line_id = 150000020 AND parcel_no = 1', [$this->vpg, $acct]);
        ProfitDays::bump(self::$db, $this->vpg, '2026-11-24', ['delivery_cost' => 300]);
        // a third parcel slot before the replan: 6.00 over three is 2.00 a share, the posted 3.00 + 3.00 no longer fit
        self::$db->exec('UPDATE p2g_line SET parcels = 3 WHERE account_id = ? AND order_line_id = 150000020', [$acct]);
        self::$db->exec('INSERT INTO p2g_parcel (account_id, order_line_id, parcel_no) VALUES (?, 150000020, 3)', [$acct]);
        $ev = self::ev();
        self::assertSame(['real', 'estimated'], [self::st($ev, $this->vpg, '10'), self::st($ev, $this->vpg, '11')], 'the held share covers nothing');
        self::assertSame(376, self::sum('2026-11-24', '2026-11-24', $this->vpg)['est']);
    }

    /**
     * H4: a row the planner booked no_batch (its sales order is on the labels of two manifests, one of them older than the estimate's label read)
     * is none of either manifest's units: manifest A has 6 of its 10 units charged, Part B = 4 units, no rate from it.
     */
    public function test_h4_a_no_batch_row_is_no_unit_of_a_manifest(): void
    {
        $labels = [];
        for ($i = 0; $i < 10; $i++) {
            self::rmOrder($this->vpg, (string) (40 + $i), (string) (4100040 + $i), '2026-11-24', sprintf('AS9100%05dGB', $i), 'SD1');
            $labels[] = RmFixtures::label(sprintf('AS9100%05dGB', $i), 'SD1', '2026-11-24', (string) (4100040 + $i), ['manifest_no' => 4201, 'sales_order' => '5150042010']);
        }
        // manifest B (1 Oct) shares the sales order: the planner cannot put a row of that sales order on one manifest
        $labels[] = RmFixtures::label('AS910000099GB', 'SD1', '2026-10-01', null, ['manifest_no' => 4100, 'sales_order' => '5150042010', 'channel_code' => 'manual',
            'created_on' => '2026-10-01 10:00:00.000000', 'manifested_at' => '2026-10-01 18:00:00.000000']);
        $this->labels($labels);
        $this->rmBill([RmBill::line('2026-11-24', 'SD1', 6, 6438, 'CLICK AND DROP M4201', '5150042010'), RmBill::line('2026-11-24', 'SD1', 4, 4292, '', '5150042010')],
            '9070000700', 'Nov 30, 2026');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM carrier_allocation WHERE ended_at IS NULL AND how = 'no_batch'"), 'the row of two manifests is booked no_batch');
        $ev = self::ev();
        $band = array_values(array_filter($ev['part_b'], static fn (array $g): bool => $g['kind'] === 'band'));
        self::assertCount(1, $band);
        self::assertSame([10, 6], [$band[0]['labels'], $band[0]['units']]);
        self::assertArrayNotHasKey('royal_mail|' . $this->rmAcct . '|SD1', $ev['rates']);
    }

    /**
     * H5: the waiting index holds band rows too, by account, product and day. A Special Delivery parcel with no label, past the bills, its day's SD1
     * row waiting, then the report's cover committed before the re-plan: still estimated. A waiting row of ANOTHER account never keeps it open.
     */
    public function test_h5_a_waiting_special_delivery_row_keeps_the_estimate(): void
    {
        self::rmOrder($this->vpg, '50', '4100050', '2026-11-10', 'AS920000050GB', 'SD1');
        self::rmOrder($this->vpg, '51', '4100051', '2026-11-19', 'AS920000051GB', 'SD1');
        self::rmOrder($this->vpg, '52', '4100052', '2026-11-26', 'JV920000052GB');
        $this->labels([RmFixtures::label('AS920000051GB', 'SD1', '2026-11-19', '4100051', ['manifest_no' => 5002, 'sales_order' => '5150050020']),
            RmFixtures::label('JV920000052GB', 'TPL48HV', '2026-11-26', '4100052')]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-10');
        $this->rmBill([RmBill::line('2026-11-10', 'SD1', 1, 1073, 'CLICK AND DROP M5001', '5150050010'), RmBill::line('2026-11-19', 'SD1', 1, 1073, 'CLICK AND DROP M5002', '5150050020')],
            '9070000800', 'Nov 23, 2026');
        $this->rmBill([RmBill::line('2026-11-26', 'TPL', 1, 254, '901')], '9070000801', 'Nov 30, 2026');
        self::assertSame('estimated', self::st(self::ev(), $this->vpg, '50'));
        RmFixtures::covered(self::$db, $this->rmAcct, '2026-11-10', '2026-11-10');
        $ev = self::ev();
        self::assertSame('estimated', self::st($ev, $this->vpg, '50'), 'the SD1 row of 10 Nov still waits');
        self::assertSame(1073, self::sum('2026-11-10', '2026-11-10', $this->vpg)['est']);
    }

    /** Medium: a waiting row of another account never keeps a parcel of this account open. */
    public function test_a_waiting_row_of_another_account_does_not_keep_it_open(): void
    {
        self::rmOrder($this->vpg, '55', '4100055', '2026-11-10', 'JV930000055GB');
        self::rmOrder($this->vpg, '56', '4100056', '2026-11-19', 'JV930000056GB');
        self::rmOrder($this->vpg, '57', '4100057', '2026-11-26', 'JV930000057GB');
        $this->labels([RmFixtures::label('JV930000056GB', 'TPL48HV', '2026-11-19', '4100056'), RmFixtures::label('JV930000057GB', 'TPL48HV', '2026-11-26', '4100057')]);
        $this->rmBill([RmBill::line('2026-11-19', 'TPL', 1, 254, '901')], '9070000810', 'Nov 23, 2026');
        $this->rmBill([RmBill::line('2026-11-26', 'TPL', 1, 254, '902')], '9070000811', 'Nov 30, 2026');
        // account B (no shop of ours) with a 10 Nov Tracked 48 row waiting: its report missing
        $b = RmFixtures::account(self::$db, $this->vpg, null, 'active', '0706709999', false);
        self::$db->exec('DELETE FROM carrier_account_party WHERE account_id = ?', [$b['account']]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2020-01-01')", [$b['account'], $b['hayati']]);
        (new \CW\Profit\RoyalMailBills(self::$db, $this->clock()))->upload(self::system(), $b['account'], RmBill::page([RmBill::line('2026-11-10', 'TPL', 1, 254, '903')],
            ['invoice' => '9070000812', 'date' => 'Nov 23, 2026', 'account' => '0706709999']));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM carrier_allocation WHERE ended_at IS NULL AND how = 'waiting'"));
        self::assertContains(self::st(self::ev(), $this->vpg, '55'), ['ended:no_label', 'not read'], 'account B\'s waiting row is not this parcel\'s');
    }

    /**
     * H6: the booked excess reached back as far as it matters. Bills to 27 Nov (the scope starts 14 Nov); Tracked 48 parcels with no label of 7, 8,
     * 11 and 14 Nov; one unit billed above the labels on each of 8, 11 and 14 Nov: the 7, 8 and 11 Nov parcels take them; the 14 Nov one keeps its
     * estimate.
     */
    public function test_h6_the_excess_is_reached_back_until_nothing_earlier_changes_it(): void
    {
        $labels = [];
        foreach (['7' => '2026-11-07', '8' => '2026-11-08', '11' => '2026-11-11', '14' => '2026-11-14'] as $ref => $day) {
            self::rmOrder($this->vpg, (string) $ref, '42000' . str_pad((string) $ref, 2, '0', STR_PAD_LEFT), $day, sprintf('JV94%07dGB', (int) $ref));
        }
        foreach (['2026-11-08', '2026-11-11', '2026-11-14', '2026-11-27'] as $i => $day) {
            $labels[] = RmFixtures::label(sprintf('JV95%07dGB', $i), 'TPL48HV', $day, null, ['channel_code' => 'manual']);
        }
        $this->labels($labels);
        $this->rmBill([RmBill::line('2026-11-08', 'TPL', 2, 508, '901'), RmBill::line('2026-11-11', 'TPL', 2, 508, '902'), RmBill::line('2026-11-14', 'TPL', 2, 508, '903'),
            RmBill::line('2026-11-27', 'TPL', 1, 254, '904')], '9070000900', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-14', $ev['scope']['royal_mail|' . $this->vpg]);
        self::assertSame('estimated', self::st($ev, $this->vpg, '14'), 'the units of 8, 11 and 14 Nov are the 7, 8 and 11 Nov parcels\'');
        self::assertSame(254, self::sum('2026-11-14', '2026-11-14', $this->vpg)['est']);
    }

    /**
     * H7: a DPD child row counts only with the charged header row of the SAME shipment that counts in the profit: a header matched to another
     * parcel (of an order not paid) leaves the child's parcel estimated.
     */
    public function test_h7_a_child_row_needs_its_own_shipments_counted_header(): void
    {
        self::dpdOrder($this->vpg, '70', '4100070', '2026-11-25', '6930000070');
        self::order($this->vpg, '71', '4100071', null, [['odl:71', '6930000070', 'dpd', '2026-11-05 10:00:00', '12', 'DPD']]);
        self::dpdOrder($this->vpg, '72', '4100072', '2026-11-26', '6930000072');
        $this->dpdBill([self::dpdLine('2026-11-08', '6930000070', 400),
            DpdCsv::line('25/11/2026', '6930000070/0', 0, ['money' => [], 'blank_money' => true, 'Header' => '15976930000070', 'Parcel No' => '15976930000079'])], '62900001');
        $this->dpdBill([self::dpdLine('2026-11-26', '6930000072', 376)], '62900002');
        self::assertSame(['71', '70'], array_map('strval', self::$db->column("SELECT l.order_ref FROM carrier_invoice_line l WHERE l.consignment = '6930000070' ORDER BY l.line_no")),
            'the header row is on the unpaid order\'s parcel, the child on the paid one\'s');
        $ev = self::ev();
        self::assertSame('estimated', self::st($ev, $this->vpg, '70'), 'its header is another shipment\'s and counts nowhere');
        self::assertSame(376, self::sum('2026-11-25', '2026-11-25', $this->vpg)['est']);
    }

    /** Medium: the 60-day ended list never repeats a parcel the evaluation classified (a re-opened DPD parcel before the scope). */
    public function test_the_ended_list_skips_what_the_evaluation_classified(): void
    {
        self::dpdOrder($this->vpg, '80', '4100080', '2026-11-14', '6940000080');
        self::dpdOrder($this->vpg, '81', '4100081', '2026-11-28', '6940000081');
        $old = $this->dpdBill([self::dpdLine('2026-11-14', '6940000080', 380), self::dpdLine('2026-11-21', '6949999999', 376)], '62910001');
        $this->dpdBill([self::dpdLine('2026-11-28', '6940000081', 376)], '62910002');
        (new DeliveryBills(self::$db, $this->clock()))->undo(self::system(), $old);
        $this->dpdBill([self::dpdLine('2026-11-21', '6949999998', 376)], '62910003');
        $ev = self::ev();
        self::assertSame('estimated_replaced', self::st($ev, $this->vpg, '80'));
        $exits = ProfitDays::snapshot(self::$db, static fn (): array => \CW\Profit\DeliveryEstimates::exits(self::$db, \CW\Profit\DeliveryEstimates::evaluate(self::$db), null));
        self::assertNotContains('80', array_column($exits, 'order_ref'));
    }

    private function p2gAccount(): int
    {
        return self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('parcel2go', 'p2g-vapeandgo', 'Parcel2Go (Vape and Go)', 'p2g_api', 'p2g_api', 'p2g_vapeandgo', ?, 'active')", [$this->rmFix['vpg_party']]);
    }

    /** @param list<string> $tracking */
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
