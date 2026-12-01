<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Clock;
use CW\Expenses\ExpenseViews;
use CW\Profit\DeliveryEstimateCache;
use CW\Profit\DeliveryEstimateRevision;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\TestDb;

/**
 * The final reviews of 7bbd8bd1 (Codex astra; Fable), each concrete case of a finding as a test: shown failing on 7bbd8bd1 on an ASSERTION
 * first (logs/r9_red.log), then green. SYNTHETIC data only.
 */
final class DeliveryEstimatesFinalReviewTest extends EstTestCase
{
    protected function tearDown(): void
    {
        DeliveryEstimates::$log = null;
        DeliveryEstimateCache::$memory = null;
        parent::tearDown();
    }

    private function p2gAccount(): int
    {
        return self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('parcel2go', 'p2g-vapeandgo', 'Parcel2Go (Vape and Go)', 'p2g_api', 'p2g_api', 'p2g_vapeandgo', ?, 'active')", [$this->rmFix['vpg_party']]);
    }

    /** A Parcel2Go bill of one row ($kind: price or surcharge) of a label of these tracking numbers; no allocation yet. @param list<string> $tracking */
    private function p2gBill(int $acct, string $no, string $day, int $pence, int $line, array $tracking, string $kind = 'price'): int
    {
        $inv = self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, gross_pence, "
            . "line_count, file_sha256, status, uploaded_actor, uploaded_at) VALUES ('parcel2go', 'p2g-vapeandgo', ?, ?, ?, ?, ?, ?, 0, ?, 1, ?, 'live', 'system:est_test', UTC_TIMESTAMP(6))",
            [$no, $day, $day, $day, $this->vpg, $pence, $pence, hash('sha256', $no)]);
        self::$db->exec("INSERT INTO carrier_bill_row (invoice_id, row_no, service_date, product_code, qty, net_pence, gross_pence, vat_code, ref_kind) VALUES (?, 1, ?, 'P2G', 1, ?, ?, 'S', 'none')",
            [$inv, $day, $pence, $pence]);
        if ((int) self::$db->value('SELECT COUNT(*) FROM p2g_line WHERE account_id = ? AND order_line_id = ?', [$acct, $line]) === 0) {
            // a surcharge alone prices no label: its line still waits for its price (as Parcel2Go keeps it: DB14)
            self::$db->exec("INSERT INTO p2g_line (account_id, order_line_id, source, kind, parcels, paid_at, paid_day, price_state, invoice_id, first_at, updated_at) "
                . 'VALUES (?, ?, \'api\', \'parcel\', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$acct, $line, count($tracking), $day . ' 09:00:00', $day,
                    $kind === 'price' ? 'priced' : 'due', $kind === 'price' ? $inv : null]);
            foreach ($tracking as $i => $t) {
                self::$db->exec("INSERT INTO p2g_parcel (account_id, order_line_id, parcel_no, tracking_no, tracking_source) VALUES (?, ?, ?, ?, 'tracking_api')", [$acct, $line, $i + 1, $t]);
            }
        }
        self::$db->exec('INSERT INTO p2g_charge (invoice_id, row_no, account_id, order_line_id, kind) VALUES (?, 1, ?, ?, ?)', [$inv, $acct, $line, $kind]);
        return $inv;
    }

    /** Its share booked to an order's parcel, the label's first parcel pinned to it (the rows as Parcel2Go places it: DB16). */
    private static function onOrder(int $inv, int $ch, string $ref, string $day, int $pence, int $acct, int $line): void
    {
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, order_ref, parcel_ref, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'label', NULL, 'order', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))", [$inv, $ch, $ref, 'odl:' . $ref, $day, $pence]);
        self::$db->exec('UPDATE p2g_parcel SET cw_channel_id = ?, cw_order_ref = ?, cw_parcel_ref = ?, pinned_at = UTC_TIMESTAMP(6) WHERE account_id = ? AND order_line_id = ? '
            . 'AND parcel_no = 1', [$ch, $ref, 'odl:' . $ref, $acct, $line]);
        $paid = self::$db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, $ref]);
        if ($paid !== null) {
            ProfitDays::bump(self::$db, $ch, (string) $paid, ['delivery_cost' => $pence]); // the profit days as Parcel2Go's store moves them
        }
    }

    /** astra High 2: Vape Big's parcel (the unread account, read back 120 days) priced by Parcel2Go in September keeps its real charge as it ages. */
    public function test_h2_an_old_unread_parcel_priced_by_parcel2go_never_regains_an_estimate(): void
    {
        $vb = (int) $this->site('vapebig', 'live')->channelId;
        $vbParty = self::$db->insert("INSERT INTO delivery_party (code, name, channel_id) VALUES ('vapebig', 'Vape Big', ?)", [$vb]);
        $off = self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, main_party_id, state) VALUES ('royal_mail', 'vapebig-pending', "
            . "'Royal Mail OBA (Vape Big)', 'rm_oba_page', 'click_and_drop', ?, 'off')", [$vbParty]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2020-01-01')", [$off, $vbParty]);
        self::rmOrder($this->vpg, '54', '3400054', '2026-11-20', 'JV640000054GB');
        $this->labels([RmFixtures::label('JV640000054GB', 'TPL48HV', '2026-11-20', '3400054')]);
        $this->rmBill([RmBill::line('2026-11-20', 'TPL', 1, 254, '901')], '9070000110', 'Nov 23, 2026');
        self::rmOrder($vb, '55', '35055', '2026-09-15', 'JV640000055GB');
        self::rmOrder($vb, '56', '35056', '2026-11-27', 'JV640000056GB');
        self::setting('delivery.est_unread', 'royal_mail:vapebig:0706703000:2026-08-15');
        $acct = $this->p2gAccount();
        self::onOrder($this->p2gBill($acct, 'TX-55', '2026-09-15', 289, 150000055, ['JV640000055GB']), $vb, '55', '2026-09-15', 289, $acct, 150000055);
        $ev = self::ev();
        self::assertSame('real', self::st($ev, $vb, '55'), 'priced by Parcel2Go in September: its real charge, no estimate beside it');
        self::assertSame('estimated', self::st($ev, $vb, '56'), 'a recent one of the same account is estimated');
    }

    /** astra High 3: the Parcel2Go bill of a 20-day-old DPD parcel undone after the DPD bills passed it: re-opened and estimated, never left with nothing. */
    public function test_h3_undoing_a_parcel2go_price_reopens_its_parcel(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '30', '4300030', '2026-11-10', '6830000030');
        self::dpdOrder($this->vpg, '31', '4300031', '2026-11-28', '6830000031');
        $this->dpdBill([self::dpdLine('2026-11-28', '6830000031', 376)], '62930001');
        $acct = $this->p2gAccount();
        $inv = $this->p2gBill($acct, 'TX-30', '2026-11-10', 400, 150000030, ['6830000030']);
        self::onOrder($inv, $this->vpg, '30', '2026-11-10', 400, $acct, 150000030);
        self::assertSame('not read', self::st(self::ev(), $this->vpg, '30'), 'before the scope, its charge Parcel2Go\'s');
        $now = '2026-11-30 11:00:00.000000';
        self::$db->exec('UPDATE carrier_allocation SET ended_at = ? WHERE invoice_id = ?', [$now, $inv]);
        self::$db->exec("UPDATE carrier_invoice SET status = 'undone', ended_actor = 'system:est_test', ended_at = ? WHERE id = ?", [$now, $inv]);
        ProfitDays::bump(self::$db, $this->vpg, '2026-11-10', ['delivery_cost' => -400]);
        self::$db->exec("UPDATE p2g_line SET price_state = 'due', invoice_id = NULL WHERE invoice_id = ?", [$inv]); // as undoAll leaves it
        self::assertSame('estimated_replaced', self::st(self::ev(), $this->vpg, '30'), 'its charge gone with the undo: re-opened and estimated');
    }

    /** astra High 4 (Parcel2Go): a share pinned to an order NOT paid covers no paid parcel of the same tracking number. */
    public function test_h4_a_parcel2go_price_on_an_unpaid_order_covers_no_paid_parcel(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '40', '4400040', '2026-11-26', '6840000040');
        self::order($this->vpg, '41', '4400041', null, [['odl:41', '6840000040', 'dpd', '2026-11-25 10:00:00', '12', 'DPD']]);
        self::dpdOrder($this->vpg, '42', '4400042', '2026-11-26', '6840000042');
        $this->dpdBill([self::dpdLine('2026-11-26', '6840000042', 376)], '62940001');
        $acct = $this->p2gAccount();
        self::onOrder($this->p2gBill($acct, 'TX-41', '2026-11-25', 400, 150000041, ['6840000040']), $this->vpg, '41', '2026-11-25', 400, $acct, 150000041);
        self::assertSame('estimated', self::st(self::ev(), $this->vpg, '40'), 'the unpaid order\'s share counts nowhere yet: the paid parcel keeps its estimate');
    }

    /** astra High 4 (Royal Mail): a label priced on an order NOT paid never makes another paid parcel of its number "covered elsewhere". */
    public function test_h4_a_royal_mail_price_on_an_unpaid_order_covers_no_paid_parcel(): void
    {
        self::rmOrder($this->vpg, '43', '4400043', '2026-11-24', 'JV940000043GB');
        self::order($this->vpg, '44', '4400044', null, [['odl:44', 'JV940000043GB', 'royal_mail', '2026-11-24 09:00:00', 'TPL48HV']]);
        $this->labels([RmFixtures::label('JV940000043GB', 'TPL48HV', '2026-11-24', '4400044')]);
        $this->rmBill([RmBill::line('2026-11-24', 'TPL', 1, 254, '901')], '9070004401', 'Nov 26, 2026');
        $label = (int) self::$db->value("SELECT id FROM carrier_label WHERE tracking_no = 'JV940000043GB'");
        // its price as the planner books a label of an order: on that order's parcel (the unpaid one)
        self::$db->exec("UPDATE carrier_allocation SET dest = 'order', channel_id = ?, order_ref = '44', parcel_ref = 'odl:44', held_reason = NULL WHERE label_id = ? AND kind = 'label'",
            [$this->vpg, $label]);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM carrier_allocation WHERE label_id = ? AND dest = 'order' AND order_ref = '44' AND ended_at IS NULL", [$label]));
        $st = self::st(self::ev(), $this->vpg, '43');
        self::assertNotSame('covered_elsewhere', $st, 'a price on an order not paid is money nowhere yet');
        self::assertContains($st, DeliveryEstimates::ESTIMATED);
    }

    /** astra High 6: the revision's row missing: no kept estimate served (the page says "updating", logged); a writer's bump moves nothing and says so. */
    public function test_h6_a_missing_revision_row_serves_no_kept_estimate(): void
    {
        DeliveryEstimateCache::$enabled = true;
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-27', '6530000002');
        $this->dpdBill([self::dpdLine('2026-11-26', '6530000001', 376)], '62400001');
        self::ev();
        $logged = [];
        DeliveryEstimates::$log = static function (string $m) use (&$logged): void {
            $logged[] = $m;
        };
        $rev = (int) self::$db->value('SELECT rev FROM delivery_est_revision WHERE id = 1');
        self::$db->exec('DELETE FROM delivery_est_revision');
        try {
            $rows = (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', $this->vpg, false, 'on');
            self::assertTrue(DeliveryEstimates::updating(), 'no revision: no kept estimate may be served');
            self::assertSame([false, 0], [$rows[0]['est_on'], $rows[0]['delivery_est']]);
            self::assertNotSame([], $logged);
            $logged = [];
            self::$db->transaction(static function (\CW\Db $db): void {
                DeliveryEstimateRevision::bump($db, 'test.write');
            });
            self::assertStringContainsString("'test.write' moved nothing", implode("\n", $logged), 'the bump says it moved nothing');
        } finally {
            self::$db->exec("INSERT INTO delivery_est_revision (id, rev, why) VALUES (1, ?, 'seeded')", [$rev]);
        }
    }

    /** astra Medium 1: a parcel read twice (re-opened before the scope and found by the reach-back) takes ONE unit; the newer parcel takes the other. */
    public function test_m1_one_parcel_takes_one_billed_unit(): void
    {
        $acc = [1 => ['no' => '0706703000']];
        $gk = '0706703000|2026-11-25|TPL';
        $parcels = [['2026-11-20 10:00:00', 'old', 'TPL', ['2026-11-25'], [1]], ['2026-11-20 10:00:00', 'old', 'TPL', ['2026-11-25'], [1]],
            ['2026-11-24 10:00:00', 'new', 'TPL', ['2026-11-25'], [1]]];
        self::assertSame(['old' => $gk, 'new' => $gk], DeliveryEstimates::reconcile([$gk => 2], $parcels, $acc));
    }

    /** astra Medium 2: an Extra Payment (a Parcel2Go surcharge) on an older parcel never keeps it from its billed unit; the newer parcel keeps its estimate. */
    public function test_m2_a_parcel2go_surcharge_never_disqualifies_an_older_parcel(): void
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
        // the 11 Nov parcel's Extra Payment on Parcel2Go (no price of it there)
        $acct = $this->p2gAccount();
        self::onOrder($this->p2gBill($acct, 'TX-S11', '2026-11-12', 150, 150000911, [sprintf('JV94%07dGB', 11)], 'surcharge'), $this->vpg, '11', '2026-11-12', 150, $acct, 150000911);
        $ev = self::ev();
        self::assertSame('2026-11-14', $ev['scope']['royal_mail|' . $this->vpg]);
        self::assertSame('estimated', self::st($ev, $this->vpg, '14'), 'the 11 Nov parcel takes the 14 Nov unit as before: a surcharge is no base charge');
    }

    /** astra Medium (stamp churn): a bill's "loading" step (its invoice and allocations, counting nowhere) never makes the next page cold. */
    public function test_m_a_bill_s_loading_step_keeps_the_kept_estimate(): void
    {
        DeliveryEstimateCache::$enabled = true;
        self::rmOrder($this->vpg, '7101', '2000101', '2026-11-24', 'JV970007101GB');
        $this->labels([RmFixtures::label('JV970007101GB', 'TPL48HV', '2026-11-24', '2000101')]);
        $this->rmBill([RmBill::line('2026-11-24', 'TPL', 1, 254, '901')], '9070005001', 'Nov 26, 2026');
        self::ev();
        $label = (int) self::$db->value("SELECT id FROM carrier_label WHERE tracking_no = 'JV970007101GB'");
        $inv = self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, gross_pence, "
            . "line_count, file_sha256, status, uploaded_actor, uploaded_at) VALUES ('royal_mail', '0706703000', '9070005002', '2026-11-30', '2026-11-24', '2026-11-24', ?, 254, 51, 305, "
            . "1, ?, 'loading', 'system:est_test', UTC_TIMESTAMP(6))", [$this->vpg, hash('sha256', 'loading')]);
        self::$db->exec("INSERT INTO carrier_bill_row (invoice_id, row_no, service_date, product_code, qty, net_pence, gross_pence, vat_code, ref_kind) VALUES (?, 1, '2026-11-24', 'TPL', 1, 254, 305, 'T', 'none')",
            [$inv]);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, order_ref, parcel_ref, day, pence, made_at) VALUES "
            . "(?, 1, 'label', 'flat', ?, 'order', ?, '7101', 'odl:7101', '2026-11-24', 254, UTC_TIMESTAMP(6))", [$inv, $label, $this->vpg]);
        $n = DeliveryEstimates::$evaluations;
        $c = DeliveryEstimateCache::$counts['missed'];
        self::ev();
        self::assertSame([0, 0], [DeliveryEstimates::$evaluations - $n, DeliveryEstimateCache::$counts['missed'] - $c], 'loading counts nowhere: the kept estimate served');
    }

    /** astra Medium (lost lock): the lock's connection lost before the write: nothing published through a new one. */
    public function test_m_a_lost_lock_connection_publishes_nothing(): void
    {
        DeliveryEstimateCache::$enabled = true;
        self::assertTrue(DeliveryEstimateCache::lock(self::$db));
        $sideId = (int) DeliveryEstimateCache::side(self::$db)->value('SELECT CONNECTION_ID()');
        self::$db->pdo()->exec('KILL ' . $sideId);
        usleep(300000);
        $refused = false;
        try {
            DeliveryEstimateCache::publish(self::$db, [[DeliveryEstimateCache::EVALUATION, str_repeat('a', 64), ['x' => 1], 0.1, Clock::db(DeliveryEstimates::now())]],
                str_repeat('b', 32), 'page');
        } catch (\CW\Profit\DeliveryEstimateUnavailable) {
            $refused = true;
        }
        self::assertTrue($refused, 'the lock was lost with its connection: refused');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache'), 'nothing published');
    }

    /** astra Medium (paid weeks): the note holds the real figures of every paid day it holds an estimate for (paid 2 Nov, labelled 26 Nov). */
    public function test_m_the_note_holds_the_real_figures_of_its_paid_days(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '50', '4500050', '2026-11-02', '6850000050', 'DPD', '2026-11-26 10:00:00');
        self::dpdOrder($this->vpg, '51', '4500051', '2026-11-02', '6850000051');
        $this->dpdBill([self::dpdLine('2026-11-03', '6850000051', 376), self::dpdLine('2026-11-27', '6850009999', 376)], '62950001');
        DeliveryEstimates::note(self::$db);
        $row = self::$db->one("SELECT real_on_orders, est_pence FROM delivery_est_snapshot WHERE channel_id = ? AND day = '2026-11-02' AND carrier = 'dpd'", [$this->vpg]);
        self::assertNotNull($row);
        self::assertSame([376, 376], [(int) $row['real_on_orders'], (int) $row['est_pence']], 'the 2 Nov bill beside the 2 Nov estimate');
    }

    /** astra Low (the ended list): a parcel paid through a live Parcel2Go price is never listed as ended. */
    public function test_l_the_ended_list_never_lists_a_parcel_priced_by_parcel2go(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '60', '4600060', '2026-11-10', '6860000060');
        self::dpdOrder($this->vpg, '61', '4600061', '2026-11-28', '6860000061');
        $this->dpdBill([self::dpdLine('2026-11-28', '6860000061', 376)], '62960001');
        $acct = $this->p2gAccount();
        self::onOrder($this->p2gBill($acct, 'TX-60', '2026-11-10', 400, 150000060, ['6860000060']), $this->vpg, '60', '2026-11-10', 400, $acct, 150000060);
        $exits = ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::exits(self::$db, DeliveryEstimates::evaluate(self::$db), null));
        self::assertNotContains('60', array_column($exits, 'order_ref'), 'billed by Parcel2Go: no "ended" for it');
    }

    /** astra Medium (the notes' table missing): health says so (it was silent). */
    public function test_m_health_says_when_the_notes_table_is_missing(): void
    {
        self::$db->exec('RENAME TABLE delivery_est_snapshot TO delivery_est_snapshot_gone');
        try {
            $kinds = array_column(DeliveryEstimates::health(self::$db, new \DateTimeImmutable($this->at, new \DateTimeZone('UTC'))), 'kind');
        } finally {
            self::$db->exec('RENAME TABLE delivery_est_snapshot_gone TO delivery_est_snapshot');
        }
        self::assertContains('est_note_missing', $kinds);
        self::assertTrue(TestDb::name() !== '');
    }
}
