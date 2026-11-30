<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Expenses\ExpenseViews;
use CW\Profit\DeliveryBills;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Settings;
use CW\Tests\Support\DpdCsv;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * The delivery estimate's targeted tests (CW-1197, PLAN 7.1 "Integration", docs/decisions.md DE1-DE12): base charges and what is no base
 * charge, Parcel2Go held / booked, the parcel's own facts read live, a skipped bill week, the limits and their reasons, the unread account (Q3),
 * re-sends / partial shipments / manual labels / unpaid orders, the paid day, once per page snapshot, the modes, the nightly note's panel and
 * the health alerts, the profit days untouched, the settings' rules. Every step that moves money asserts the SUM. SYNTHETIC data only.
 */
final class DeliveryEstimatesTest extends EstTestCase
{
    /** 1 + 3: a DPD parcel waits (estimate on its order's paid day), its bill comes (real), a late parcel re-matched (real); what is no base charge. */
    public function testDpdBaseChargesAndWhatIsNoBaseCharge(): void
    {
        // the rate basis: two parcels billed at 3.76 on bill 1
        self::dpdOrder($this->vpg, '1', '3000001', '2026-11-24', '6600000001');
        self::dpdOrder($this->vpg, '2', '3000002', '2026-11-24', '6600000002');
        // the waiting one: paid 24 Nov, labelled 25 Nov
        self::dpdOrder($this->vpg, '3', '3000003', '2026-11-24', '6600000003', 'DPD', '2026-11-25 10:00:00');
        // a relabel-only line and a collection-only line on outbound parcels; the later parcel of a consignment (no money); a return label
        self::dpdOrder($this->vpg, '4', '3000004', '2026-11-24', '6600000004');
        self::dpdOrder($this->vpg, '5', '3000005', '2026-11-24', '6600000005');
        self::dpdOrder($this->vpg, '6', '3000006', '2026-11-24', '6600000006');
        self::order($this->vpg, '7', '3000007', '2026-11-24', [['orl:7', '6600000007', 'dpd', '2026-11-24 10:00:00']]);
        $this->dpdBill([self::dpdLine('2026-11-24', '6600000001', 376), self::dpdLine('2026-11-24', '6600000002', 376),
            self::dpdLine('2026-11-24', '6600000004', 150, ['money' => ['Relabel Charge' => 150]]),
            self::dpdLine('2026-11-24', '6600000005', 1300, ['money' => ['Third Party Collection' => 1300]]),
            DpdCsv::line('24/11/2026', '6600000006/0', 0, ['money' => [], 'blank_money' => true, 'Header' => '15976600000001', 'Parcel No' => '15976600000006'])], '62400001');
        $ev = self::ev();
        self::assertSame('estimated', self::st($ev, $this->vpg, '3'));
        self::assertSame('2026-11-24', self::parcel($ev, $this->vpg, '3')['day'], 'on the order\'s paid day, not the label day');
        self::assertSame(['estimated', 'estimated', 'estimated', 'not read'], [self::st($ev, $this->vpg, '4'), self::st($ev, $this->vpg, '5'), self::st($ev, $this->vpg, '6'),
            self::st($ev, $this->vpg, '7', 'orl:7')], 'relabel-only and collection-only lines are no base charge; a no-money later parcel whose consignment has no '
            . 'live charged header row neither (the Codex review of d10a2030, H7); a return never');
        $s = self::sum('2026-11-24', '2026-11-24', $this->vpg);
        self::assertSame(4 * 376, $s['est']);
        // the bill of the waiting one: real, the SUM moves by real - rate
        $this->dpdBill([self::dpdLine('2026-11-25', '6600000003', 390)], '62400002');
        $s2 = self::sum('2026-11-24', '2026-11-24', $this->vpg);
        self::assertSame('real', self::st(self::ev(), $this->vpg, '3'));
        self::assertSame($s['sum'] + (390 - 376) - 3 * 376 + 3 * 390, $s2['sum'], 'its own real - rate, and the newest bill\'s price (3.90) for the three still waiting');
        // a parcel whose bill line came first (not matched, in "charges not on an order"), then the nightly re-match: real
        $this->dpdBill([self::dpdLine('2026-11-26', '6600000008', 376, ['Senders Ref' => '3000008'])], '62400003');
        self::dpdOrder($this->vpg, '8', '3000008', '2026-11-26', '6600000008');
        self::assertSame('covered_dpd', self::st(self::ev(), $this->vpg, '8'));
        $before = self::sum('2026-11-26', '2026-11-26', $this->vpg);
        (new DeliveryBills(self::$db, $this->clock()))->rematch(self::system());
        self::assertSame('real', self::st(self::ev(), $this->vpg, '8'));
        self::assertSame($before['sum'], self::sum('2026-11-26', '2026-11-26', $this->vpg)['sum'], 'moved from "not on an order" to its order: no estimate either side');
    }

    /** 3 + 2: a wrong-weight share alone on a Special Delivery parcel keeps its estimate; a re-plan that moves a label to held: estimated (held) at once. */
    public function testWrongWeightIsNoBaseChargeAndAHeldLabelIsEstimated(): void
    {
        // a fully charged Special Delivery manifest of two labels (the rate 10.73), and a manifest whose only row so far is a wrong-weight charge
        $labels = [];
        foreach ([[0, 3101, '5150031010'], [1, 3101, '5150031010'], [2, 3102, '5150031020']] as [$i, $m, $so]) {
            self::rmOrder($this->vpg, (string) (20 + $i), (string) (3100020 + $i), '2026-11-24', sprintf('AS6100%05dGB', $i), 'SD1');
            $labels[] = RmFixtures::label(sprintf('AS6100%05dGB', $i), 'SD1', '2026-11-24', (string) (3100020 + $i), ['manifest_no' => $m, 'sales_order' => $so]);
        }
        $this->labels($labels);
        $this->rmBill([RmBill::line('2026-11-24', 'SD1', 2, 2146, 'CLICK AND DROP M3101', '5150031010'), RmBill::line('2026-11-24', 'RX1', 1, 275, 'ADJ5150031020RCN Surcharge')],
            '9070000101', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame(['real', 'real', 'estimated'], [self::st($ev, $this->vpg, '20'), self::st($ev, $this->vpg, '21'), self::st($ev, $this->vpg, '22')]);
        self::assertSame(1073, self::parcel($ev, $this->vpg, '22')['rate']);
        self::assertSame(['cost' => 2146 + 275, 'other' => 0, 'est' => 1073, 'sum' => 2146 + 275 + 1073], self::sum('2026-11-24', '2026-11-24', $this->vpg),
            'the wrong-weight share is on its order and never ends its estimate');
    }

    /** 4: Parcel2Go: the tracking number known while the price row's money is held: still estimated; once booked to the shop: covered. */
    public function testParcel2GoHeldIsNotEnoughBookedCovers(): void
    {
        self::rmOrder($this->vpg, '30', '3200030', '2026-11-26', 'JV620000030GB');
        self::rmOrder($this->vpg, '31', '3200031', '2026-11-20', 'JV620000031GB');
        $this->labels([RmFixtures::label('JV620000031GB', 'TPL48HV', '2026-11-20', '3200031')]);
        $this->rmBill([RmBill::line('2026-11-20', 'TPL', 1, 254, '901')], '9070000102', 'Nov 23, 2026');
        [$inv, $alloc] = $this->p2g('JV620000030GB', '2026-11-26', 289);
        self::assertSame('estimated', self::st(self::ev(), $this->vpg, '30'), 'held money is in no profit: the estimate stays');
        // placed again (Parcel2Go's replan): the held price ended, booked to the shop's "not on an order"
        self::$db->exec("UPDATE carrier_allocation SET ended_at = UTC_TIMESTAMP(6) WHERE id = ?", [$alloc]);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, day, pence, made_at) VALUES (?, 1, 'row', 'no_parcel', NULL, 'shop', ?, "
            . "'2026-11-26', 289, UTC_TIMESTAMP(6))", [$inv, $this->vpg]);
        ProfitDays::bump(self::$db, $this->vpg, '2026-11-26', ['delivery_other' => 289]);
        self::assertSame('covered_p2g', self::st(self::ev(), $this->vpg, '30'));
    }

    /** 5 + 8: the parcel's own facts read live: removed and restored, a late label time, no label time, the account off, the order's day moved, unpaid, manual. */
    public function testTheParcelsOwnFactsAreReadLive(): void
    {
        // a parcel's row changed as its one writer changes it (OrderSnapshots: updated_at with every write; the cache's stamp reads it, DE16)
        self::dpdOrder($this->vpg, '40', '3300040', '2026-11-25', '6600000040');
        self::dpdOrder($this->vpg, '41', '3300041', '2026-11-25', '6600000041');
        $this->dpdBill([self::dpdLine('2026-11-25', '6600000041', 376)], '62400010');
        self::assertSame('estimated', self::st(self::ev(), $this->vpg, '40'));
        self::$db->exec("UPDATE sale_parcel SET removed_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6) WHERE order_ref = '40'");
        self::assertSame('not read', self::st(self::ev(), $this->vpg, '40'), 'removed: gone at once');
        self::$db->exec("UPDATE sale_parcel SET removed_at = NULL, updated_at = UTC_TIMESTAMP(6) WHERE order_ref = '40'");
        self::assertSame('estimated', self::st(self::ev(), $this->vpg, '40'), 'restored: back at once');
        self::$db->exec("UPDATE sale_order SET day = '2026-11-27', paid_at = '2026-11-27 09:00:00' WHERE order_ref = '40'");
        self::assertSame('2026-11-27', self::parcel(self::ev(), $this->vpg, '40')['day'], 'the order\'s day moved: at once');
        self::$db->exec("UPDATE sale_order SET day = NULL, paid_at = NULL WHERE order_ref = '40'");
        self::assertSame('not read', self::st(self::ev(), $this->vpg, '40'), 'not paid: never');
        self::$db->exec("UPDATE sale_order SET day = '2026-11-25', paid_at = '2026-11-25 09:00:00' WHERE order_ref = '40'");
        self::$db->exec("UPDATE sale_parcel SET label_at = NULL, updated_at = UTC_TIMESTAMP(6) WHERE order_ref = '40'");
        self::assertSame('not read', self::st(self::ev(), $this->vpg, '40'), 'no label time: never');
        self::$db->exec("UPDATE sale_parcel SET label_at = '2026-11-25 10:00:00', updated_at = UTC_TIMESTAMP(6) WHERE order_ref = '40'");
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->dpdAcct]);
        self::assertSame('not read', self::st(self::ev(), $this->vpg, '40'), 'the account off: never');
        self::$db->exec("UPDATE carrier_account SET state = 'active' WHERE id = ?", [$this->dpdAcct]);
        self::$db->exec("UPDATE carrier_account_party SET from_day = '2026-11-26' WHERE account_id = ?", [$this->dpdAcct]);
        self::assertSame('not read', self::st(self::ev(), $this->vpg, '40'), 'the shop not served on the label\'s day: never');
        self::$db->exec("UPDATE carrier_account_party SET from_day = '2020-01-01' WHERE account_id = ?", [$this->dpdAcct]);
        // a re-send on its own paid day; a partial shipment (two parcels, each its own); a manual label with a Royal Mail number: never, counted
        self::order($this->vpg, '42', '3300042', '2026-11-26', [['odl:42a', '6600000042', 'dpd', '2026-11-26 10:00:00'], ['odl:42b', '6600000043', 'dpd', '2026-11-26 11:00:00']]);
        self::order($this->vpg, '43', '3300043', '2026-11-27', [['odl:43', '6600000044', 'dpd', '2026-11-27 10:00:00']], '40');
        self::order($this->vpg, '44', '3300044', '2026-11-27', [['odl:44', 'JV630000044GB', 'manual', '2026-11-27 10:00:00']]);
        $ev = self::ev();
        self::assertSame(['estimated', 'estimated'], [self::st($ev, $this->vpg, '42', 'odl:42a'), self::st($ev, $this->vpg, '42', 'odl:42b')]);
        self::assertSame('2026-11-27', self::parcel($ev, $this->vpg, '43')['day'], 'a re-send on its own paid day');
        self::assertSame('not read', self::st($ev, $this->vpg, '44'));
        self::assertSame(1, $ev['buckets'][$this->vpg]['manual'] ?? 0, 'made by hand with a Royal Mail number: counted, never estimated');
        self::assertSame(2 * 376, self::sum('2026-11-26', '2026-11-26', $this->vpg)['est']);
    }

    /** 6 + 7: a skipped bill week stops the chain (estimates stay, the alert names it); each limit with its reason; the unread account (Q3). */
    public function testTheLimitsTheChainAndTheUnreadAccount(): void
    {
        // DPD bills to 7 Nov and 21 Nov (the 14 Nov week missing): billed through 7 Nov; a parcel of 10 Nov stays estimated
        self::dpdOrder($this->vpg, '50', '3400050', '2026-11-07', '6600000050');
        self::dpdOrder($this->vpg, '51', '3400051', '2026-11-21', '6600000051');
        self::dpdOrder($this->vpg, '52', '3400052', '2026-11-10', '6600000052');
        self::dpdOrder($this->vpg, '53', '3400053', '2026-10-01', '6600000053');
        $this->dpdBill([self::dpdLine('2026-11-07', '6600000050', 376)], '62400020');
        $this->dpdBill([self::dpdLine('2026-11-21', '6600000051', 376)], '62400021');
        $ev = self::ev();
        self::assertSame(['through' => '2026-11-07', 'gap_after' => '2026-11-07', 'gap_next' => '2026-11-21'], array_intersect_key($ev['accounts'][$this->dpdAcct],
            ['through' => 1, 'gap_after' => 1, 'gap_next' => 1]));
        self::assertSame('estimated', self::st($ev, $this->vpg, '52'), 'its week\'s bill is missing: the estimate stays');
        self::setting('delivery.est_mode', 'on');
        $alerts = array_column(DeliveryEstimates::health(self::$db, new \DateTimeImmutable($this->at, new \DateTimeZone('UTC'))), null, 'kind');
        self::assertArrayHasKey('est_bill_missing', $alerts);
        self::assertStringContainsString('2026-11-07', $alerts['est_bill_missing']['detail']);
        // the missing week loaded: through 21 Nov: the bills are 7 days past 10 Nov: its estimate ended (the read starts after it: DE6); a parcel
        // labelled before the age cap (1 Oct) is never read either
        $this->dpdBill([self::dpdLine('2026-11-14', '6600009999', 376)], '62400022');
        $ev = self::ev();
        self::assertSame('2026-11-21', $ev['accounts'][$this->dpdAcct]['through']);
        self::assertSame('2026-11-15', $ev['scope']['dpd|' . $this->vpg]);
        self::assertSame(['not read', 'not read'], [self::st($ev, $this->vpg, '52'), self::st($ev, $this->vpg, '53')]);
        self::assertSame(0, self::sum('2026-11-10', '2026-11-10', $this->vpg)['est']);
        self::setting('delivery.est_close_days_dpd', 12);
        $ev = self::ev();
        self::assertSame('2026-11-10', $ev['scope']['dpd|' . $this->vpg], 'the scope follows the setting');
        self::assertSame('estimated', self::st($ev, $this->vpg, '52'), 'the bills 11 days past it, 12 needed: estimated again');
        // the unread account (Q3): Vape Big's Royal Mail parcels at Vape and Go's account's prices from its first day, its own age cap
        $vb = (int) $this->site('vapebig', 'live')->channelId;
        $vbParty = self::$db->insert("INSERT INTO delivery_party (code, name, channel_id) VALUES ('vapebig', 'Vape Big', ?)", [$vb]);
        $off = self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, main_party_id, state) VALUES ('royal_mail', 'vapebig-pending', "
            . "'Royal Mail OBA (Vape Big)', 'rm_oba_page', 'click_and_drop', ?, 'off')", [$vbParty]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2020-01-01')", [$off, $vbParty]);
        self::rmOrder($this->vpg, '54', '3400054', '2026-11-20', 'JV640000054GB');
        $this->labels([RmFixtures::label('JV640000054GB', 'TPL48HV', '2026-11-20', '3400054')]);
        $this->rmBill([RmBill::line('2026-11-20', 'TPL', 1, 254, '901')], '9070000110', 'Nov 23, 2026');
        self::rmOrder($vb, '55', '35055', '2026-11-27', 'JV640000055GB');
        self::rmOrder($vb, '56', '35056', '2026-11-25', 'JV640000056GB');
        self::assertSame('not read', self::st(self::ev(), $vb, '55'), 'not set: no estimate for an account with no bills');
        self::setting('delivery.est_unread', 'royal_mail:vapebig:0706703000:2026-11-26');
        $ev = self::ev();
        self::assertSame('estimated', self::st($ev, $vb, '55'));
        self::assertSame(254, self::parcel($ev, $vb, '55')['rate'], 'at the named account\'s price');
        self::assertSame('not read', self::st($ev, $vb, '56'), 'before its first day');
        $this->at = '2027-03-30 12:00:00';
        self::assertContains(self::st(self::ev(), $vb, '55'), ['ended:age_cap', 'not read'], 'its own age cap (120 days)');
    }

    /** 9 + 10 + 11: a page of 12 Nov shows the estimate of an order paid 12 Nov labelled 13 Nov; once per page snapshot; the modes. */
    public function testThePaidDayOncePerSnapshotAndTheModes(): void
    {
        self::rmOrder($this->vpg, '60', '3500060', '2026-11-12', 'JV650000060GB', 'TPL48HV', '2026-11-13 10:00:00');
        self::rmOrder($this->vpg, '61', '3500061', '2026-11-20', 'JV650000061GB');
        $this->labels([RmFixtures::label('JV650000061GB', 'TPL48HV', '2026-11-20', '3500061')]);
        $this->rmBill([RmBill::line('2026-11-20', 'TPL', 1, 254, '901')], '9070000120', 'Nov 23, 2026');
        $views = new ProfitViews(self::$db);
        self::assertSame(254, $views->totals('2026-11-12', '2026-11-12', null)['delivery_est'], 'no date shortcut: the 12 Nov page shows it');
        self::assertSame(254, $views->totals('2026-11-12', '2026-11-12', $this->vpg)['delivery_est']);
        // the Summary (six totals), by day, by shop, Real profit: ONE evaluation each
        foreach (['summary' => static fn (): mixed => $views->summary('2026-11-30', null), 'periods' => static fn (): mixed => ProfitDays::snapshot(self::$db,
            static fn (): array => [$views->periods('2026-11-01', '2026-11-30', null, 'day'), $views->totals('2026-11-01', '2026-11-30', null)]),
            'by shop' => static fn (): mixed => $views->breakdown('2026-11-01', '2026-11-30', null, 'shop', 'profit'),
            'real' => static fn (): mixed => (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', null, false)] as $what => $fn) {
            $n = DeliveryEstimates::$evaluations;
            $fn();
            self::assertSame(1, DeliveryEstimates::$evaluations - $n, "{$what}: one evaluation");
        }
        // the day rows add up to the total (a day with an estimate and no summary row is a row: 12 Nov has none)
        $vpg = $this->vpg;
        [$days, $total] = ProfitDays::snapshot(self::$db, static fn (): array => [$views->periods('2026-11-01', '2026-11-30', $vpg, 'day'), $views->totals('2026-11-01', '2026-11-30', $vpg)]);
        self::assertSame($total['delivery_est'], array_sum(array_map(static fn (array $d): int => $d['f']['delivery_est'], $days)));
        self::assertContains('2026-11-12', array_column($days, 'from'));
        $weeks = ProfitDays::snapshot(self::$db, static fn (): array => $views->periods('2026-11-01', '2026-11-30', $vpg, 'week'));
        self::assertSame($total['delivery_est'], array_sum(array_map(static fn (array $d): int => $d['f']['delivery_est'], $weeks)), 'H2: the days, the weeks and the total agree');
        $real = (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', $this->vpg, false)[0];
        self::assertSame($total['delivery_est'], $real['delivery_est'], 'H2: Real profit\'s line = the sum of the days');
        // outside a snapshot: refused; a second snapshot evaluates again
        try {
            DeliveryEstimates::evaluate(self::$db);
            self::fail('outside a snapshot');
        } catch (\LogicException) {
        }
        $n = DeliveryEstimates::$evaluations;
        self::ev();
        self::ev();
        self::assertSame(2, DeliveryEstimates::$evaluations - $n);
        // off and preview: the figures of before (no estimate, delivery after its cost as before); the mode passed in wins (the kit's gate G2)
        foreach (['off', 'preview'] as $mode) {
            self::setting('delivery.est_mode', $mode);
            $f = (new ProfitViews(self::$db))->totals('2026-11-01', '2026-11-30', $this->vpg);
            self::assertSame([0, false, $f['delivery'] - $f['delivery_cost'] - $f['delivery_other']], [$f['delivery_est'], $f['est_on'], $f['delivery_result']], $mode);
            self::assertSame(0, (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', $this->vpg, false)[0]['delivery_est']);
            self::assertSame(254, (new ProfitViews(self::$db, 'on'))->totals('2026-11-01', '2026-11-30', $this->vpg)['delivery_est'], "{$mode}: on passed in");
        }
        // the profit days themselves are untouched in every mode (H4): a rebuild finds nothing to change
        foreach (['2026-11-12', '2026-11-20'] as $d) {
            self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, $this->vpg, $d), static fn (string $l): bool => !str_contains($l, 'row of zeros'))));
        }
    }

    /** 12: the nightly note's panel (how close it was) and the health alerts (no note for 26 hours, too many listed parcels). */
    public function testTheNightlyNotePanelAndHealth(): void
    {
        self::dpdOrder($this->vpg, '70', '3600070', '2026-11-17', '6600000070');
        self::dpdOrder($this->vpg, '71', '3600071', '2026-11-17', '6600000071');
        $this->dpdBill([self::dpdLine('2026-11-17', '6600000071', 376)], '62400030');
        $this->at = '2026-11-24 03:50:00';
        DeliveryEstimates::note(self::$db);
        self::assertSame(['est' => 376, 'real' => 376], ['est' => (int) self::$db->value("SELECT est_pence FROM delivery_est_snapshot WHERE channel_id = ? AND day = '2026-11-17' "
            . "AND carrier = 'dpd'", [$this->vpg]), 'real' => (int) self::$db->value("SELECT real_on_orders FROM delivery_est_snapshot WHERE channel_id = ? AND day = '2026-11-17' "
            . "AND carrier = 'dpd'", [$this->vpg])]);
        // the week's bill comes: 3.80 real; the panel compares the night's 7.52 expected with the 7.56 billed
        $this->dpdBill([self::dpdLine('2026-11-18', '6600000070', 380)], '62400031');
        $this->at = '2026-11-30 12:00:00';
        $ev = self::ev();
        self::assertSame([['shop' => $this->vpg, 'carrier' => 'dpd', 'week' => '2026-11-16', 'night' => '2026-11-24', 'expected' => 752, 'billed' => 756]],
            DeliveryEstimates::panel(self::$db, $ev, null));
        // health: quiet while off; on: the note is older than 26 hours
        self::setting('delivery.est_mode', 'off');
        self::assertSame([], DeliveryEstimates::health(self::$db, new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('UTC'))));
        self::setting('delivery.est_mode', 'on');
        self::assertContains('est_note_missing', array_column(DeliveryEstimates::health(self::$db, new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('UTC'))), 'kind'));
        self::assertNotContains('est_note_missing', array_column(DeliveryEstimates::health(self::$db, new \DateTimeImmutable('2026-11-24 12:00:00', new \DateTimeZone('UTC'))), 'kind'));
    }

    /** 14: the settings' rules (the mode's three words; 0, 1, true refused; the limits), each with its baseline. */
    public function testTheSettingsRules(): void
    {
        $s = new Settings(self::$db);
        foreach (['off', 'preview', 'on'] as $ok) {
            $s->checkRule('delivery.est_mode', $ok);
        }
        foreach (['0', '1', 'true', 'ON', ''] as $bad) {
            try {
                $s->checkRule('delivery.est_mode', $bad);
                self::fail("{$bad} refused");
            } catch (\CW\CwException $e) {
                self::assertSame('bad_value', $e->errorCode);
            }
        }
        foreach ([['delivery.est_close_days_dpd', 0], ['delivery.est_close_days_dpd', 31], ['delivery.est_max_days', 6], ['delivery.est_max_days', 121],
            ['delivery.est_bill_gap_days', 22], ['delivery.est_rate_lookback_days', 91], ['delivery.est_unread', 'royal_mail:vapebig'], ['delivery.est_rate_min_parcels', 0]] as [$k, $v]) {
            try {
                $s->checkRule($k, $v);
                self::fail("{$k} {$v} refused");
            } catch (\CW\CwException $e) {
                self::assertSame('bad_value', $e->errorCode);
            }
        }
        $s->checkRule('delivery.est_unread', 'royal_mail:vapebig:0706703000:2026-12-01');
        $s->checkRule('delivery.est_unread', '');
        self::assertSame(10, (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key LIKE 'delivery.est\\_%' AND action = 'baseline'"));
        self::assertSame('"off"', json_decode((string) self::$db->value("SELECT CAST(state AS CHAR) FROM config_change WHERE subject_type = 'setting' "
            . "AND subject_key = 'delivery.est_mode' AND action = 'baseline'"), true)['value'], 'seeded off, with its baseline');
    }

    /** The Mediums of the Codex review of d10a2030: the order page's base-charge test (M3), the 60-day ended list (M8), the alert summed over shops (M9). */
    public function testTheBaseChargeTestTheEndedListAndTheAlertOverShops(): void
    {
        self::dpdOrder($this->vpg, '80', '3800080', '2026-11-20', '6600000080');
        self::dpdOrder($this->vpg, '81', '3800081', '2026-11-27', '6600000081');
        self::dpdOrder($this->vpg, '82', '3800082', '2026-11-27', '6600000082');
        $this->dpdBill([self::dpdLine('2026-11-27', '6600000081', 376), self::dpdLine('2026-11-28', '6600000082', 150, ['money' => ['Relabel Charge' => 150]])], '62700001');
        self::assertTrue(DeliveryEstimates::hasBase(self::$db, $this->vpg, '81', 'odl:81', 'dpd'));
        self::assertFalse(DeliveryEstimates::hasBase(self::$db, $this->vpg, '82', 'odl:82', 'dpd'), 'a relabel-only line is no base charge');
        $order = (new ProfitViews(self::$db))->order($this->vpg, '82');
        self::assertSame('estimated', $order['parcels'][0]['estimate']['status'] ?? null, 'the order page shows the estimate beside the relabel charge');
        // the bills to 28 Nov: the scope starts 22 Nov; the parcel of 20 Nov with no bill line is listed as ended (the bills past it), never summed
        $ev = self::ev();
        self::assertSame('2026-11-22', $ev['scope']['dpd|' . $this->vpg]);
        $exits = ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::exits(self::$db, DeliveryEstimates::evaluate(self::$db), null));
        self::assertSame([['80', 'ended', 'bills_past']], array_map(static fn (array $x): array => [$x['order_ref'], $x['status'], $x['reason']], $exits));
        self::assertSame(0, self::sum('2026-11-20', '2026-11-20', $this->vpg)['est']);
        // the listed parcels' alert: 15 at Vape and Go and 15 at Electrofag are 30 above a limit of 25
        foreach ([$this->vpg, $this->ef] as $ch) {
            self::$db->exec("INSERT INTO delivery_est_snapshot (taken_day, channel_id, day, carrier, buckets, taken_at) VALUES ('2026-11-30', ?, '2026-11-29', 'dpd', ?, '2026-11-30 03:50:00')",
                [$ch, json_encode(['covered_dpd' => 15])]);
        }
        self::assertContains('est_listed', array_column(DeliveryEstimates::health(self::$db, new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('UTC'))), 'kind'));
    }

    /** A Parcel2Go label priced (its tracking number known), its money held (no tracking number when it was placed); @return array{0: int, 1: int} the bill, the allocation */
    private function p2g(string $tracking, string $day, int $pence): array
    {
        $n = 1;
        $acct = (int) (self::$db->value("SELECT id FROM carrier_account WHERE account_no = 'p2g-vapeandgo'") ?? self::$db->insert("INSERT INTO carrier_account (carrier, account_no, "
            . "name, bill_format, label_source, key_name, main_party_id, state) VALUES ('parcel2go', 'p2g-vapeandgo', 'Parcel2Go (Vape and Go)', 'p2g_api', 'p2g_api', "
            . "'p2g_vapeandgo', ?, 'active')", [$this->rmFix['vpg_party']]));
        $inv = self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, gross_pence, "
            . "line_count, file_sha256, status, uploaded_actor, uploaded_at) VALUES ('parcel2go', 'p2g-vapeandgo', ?, ?, ?, ?, ?, ?, 0, ?, 1, ?, 'live', 'system:est_test', UTC_TIMESTAMP(6))",
            ['TX-' . $n, $day, $day, $day, $this->vpg, $pence, $pence, str_repeat((string) $n, 64)]);
        self::$db->exec("INSERT INTO carrier_bill_row (invoice_id, row_no, service_date, product_code, qty, net_pence, gross_pence, vat_code, ref_kind) VALUES (?, 1, ?, 'P2G', 1, ?, ?, 'S', 'none')",
            [$inv, $day, $pence, $pence]);
        if ((int) self::$db->value('SELECT COUNT(*) FROM p2g_line WHERE account_id = ? AND order_line_id = 150000002', [$acct]) === 0) {
            self::$db->exec("INSERT INTO p2g_line (account_id, order_line_id, source, kind, parcels, paid_at, paid_day, price_state, invoice_id, first_at, updated_at) "
                . "VALUES (?, 150000002, 'api', 'parcel', 1, ?, ?, 'priced', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$acct, $day . ' 09:00:00', $day, $inv]);
            self::$db->exec("INSERT INTO p2g_parcel (account_id, order_line_id, parcel_no, tracking_no, tracking_source) VALUES (?, 150000002, 1, ?, 'tracking_api')", [$acct, $tracking]);
        }
        self::$db->exec("INSERT INTO p2g_charge (invoice_id, row_no, account_id, order_line_id, kind) VALUES (?, 1, ?, 150000002, 'price')", [$inv, $acct]);
        return [$inv, self::$db->insert('INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, held_reason, day, pence, made_at) '
            . "VALUES (?, 1, 'row', 'no_tracking', NULL, 'held', NULL, 'no_tracking', ?, ?, UTC_TIMESTAMP(6))", [$inv, $day, $pence])];
    }
}
