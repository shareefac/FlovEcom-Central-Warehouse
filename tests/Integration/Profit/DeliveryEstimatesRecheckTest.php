<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Clock;
use CW\Profit\DeliveryEstimateCache;
use CW\Profit\DeliveryEstimateUnavailable;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * The Codex astra RE-CHECK of e9ab77bd (R10): each concrete case of a point not fixed by R9, or found in R9's fixes, as a test: shown failing on
 * e9ab77bd on an ASSERTION first (logs/r10_red.log), then green. SYNTHETIC data only. Today is 30 Nov 2026 (the age cap 16 Oct; Vape Big's
 * unread account read back 120 days).
 */
final class DeliveryEstimatesRecheckTest extends EstTestCase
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

    /** A Parcel2Go bill of one price row of a label of these tracking numbers, paid on $day (its row's day); no allocation yet. @param list<string> $tracking */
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

    /** Its share booked to an order's parcel, the label's first parcel pinned to it (DB16), the profit day moved as Parcel2Go's store moves it. */
    private static function onOrder(int $inv, int $ch, string $ref, string $day, int $pence, int $acct, int $line): void
    {
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, order_ref, parcel_ref, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'label', NULL, 'order', ?, ?, ?, ?, ?, UTC_TIMESTAMP(6))", [$inv, $ch, $ref, 'odl:' . $ref, $day, $pence]);
        self::$db->exec('UPDATE p2g_parcel SET cw_channel_id = ?, cw_order_ref = ?, cw_parcel_ref = ?, pinned_at = UTC_TIMESTAMP(6) WHERE account_id = ? AND order_line_id = ? '
            . 'AND parcel_no = 1', [$ch, $ref, 'odl:' . $ref, $acct, $line]);
        ProfitDays::bump(self::$db, $ch, (string) self::$db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, $ref]), ['delivery_cost' => $pence]);
    }

    /** Its share booked to a shop ("not on an order": no CW parcel matched when Parcel2Go placed it), on its own day in that shop. */
    private static function onShop(int $inv, int $ch, string $day, int $pence): void
    {
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, order_ref, parcel_ref, day, pence, made_at) VALUES "
            . "(?, 1, 'row', 'no_parcel', NULL, 'shop', ?, NULL, NULL, ?, ?, UTC_TIMESTAMP(6))", [$inv, $ch, $day, $pence]);
        ProfitDays::bump(self::$db, $ch, $day, ['delivery_other' => $pence]);
    }

    /** The Parcel2Go bill undone as undoAll leaves it (its shares ended, the bill undone, the line due again, the profit day back). */
    private static function undo(int $inv, int $ch, string $paidDay, int $pence): void
    {
        $now = '2026-11-30 11:00:00.000000';
        self::$db->exec('UPDATE carrier_allocation SET ended_at = ? WHERE invoice_id = ?', [$now, $inv]);
        self::$db->exec("UPDATE carrier_invoice SET status = 'undone', ended_actor = 'system:est_test', ended_at = ? WHERE id = ?", [$now, $inv]);
        ProfitDays::bump(self::$db, $ch, $paidDay, ['delivery_cost' => -$pence]);
        self::$db->exec("UPDATE p2g_line SET price_state = 'due', invoice_id = NULL WHERE invoice_id = ?", [$inv]);
    }

    /** Vape Big as the unread Royal Mail account (from 15 Aug, read back 120 days), with Vape and Go's Royal Mail price of Tracked 48 to rate it. */
    private function vapeBigUnread(): int
    {
        $vb = (int) $this->site('vapebig', 'live')->channelId;
        $vbParty = self::$db->insert("INSERT INTO delivery_party (code, name, channel_id) VALUES ('vapebig', 'Vape Big', ?)", [$vb]);
        $off = self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, main_party_id, state) VALUES ('royal_mail', 'vapebig-pending', "
            . "'Royal Mail OBA (Vape Big)', 'rm_oba_page', 'click_and_drop', ?, 'off')", [$vbParty]);
        self::$db->exec("INSERT INTO carrier_account_party (account_id, party_id, from_day) VALUES (?, ?, '2020-01-01')", [$off, $vbParty]);
        self::rmOrder($this->vpg, '54', '3400054', '2026-11-20', 'JV640000054GB');
        $this->labels([RmFixtures::label('JV640000054GB', 'TPL48HV', '2026-11-20', '3400054')]);
        $this->rmBill([RmBill::line('2026-11-20', 'TPL', 1, 254, '901')], '9070000110', 'Nov 23, 2026');
        self::setting('delivery.est_unread', 'royal_mail:vapebig:0706703000:2026-08-15');
        return $vb;
    }

    /** Point 1 (astra H3 rest): a 40-day-old DPD parcel priced by Parcel2Go 52 days ago (in its window), the price undone: re-opened and estimated. */
    public function test_r10_1_an_undone_parcel2go_price_older_than_the_bill_cutoff_reopens_its_parcel(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '70', '4700070', '2026-10-21', '6870000070');
        self::dpdOrder($this->vpg, '71', '4700071', '2026-11-28', '6870000071');
        $this->dpdBill([self::dpdLine('2026-11-28', '6870000071', 376)], '62970001');
        $acct = $this->p2gAccount();
        $inv = $this->p2gBill($acct, 'TX-70', '2026-10-09', 400, 150000070, ['6870000070']);
        self::onOrder($inv, $this->vpg, '70', '2026-10-09', 400, $acct, 150000070);
        self::undo($inv, $this->vpg, '2026-10-21', 400);
        self::assertSame('estimated_replaced', self::st(self::ev(), $this->vpg, '70'), 'its charge gone with the undo (the price 52 days old, the cutoff 48): re-opened and estimated');
    }

    /** Point 13 (astra High): Vape Big's 46-day-old parcel (the unread account's 120-day limit), its Parcel2Go price undone: estimated, not ended. */
    public function test_r10_13_a_reopened_unread_parcel_keeps_the_unread_age_limit(): void
    {
        $vb = $this->vapeBigUnread();
        self::rmOrder($vb, '57', '35057', '2026-10-15', 'JV640000057GB');
        $acct = $this->p2gAccount();
        $inv = $this->p2gBill($acct, 'TX-57', '2026-10-15', 289, 150000057, ['JV640000057GB']);
        self::onOrder($inv, $vb, '57', '2026-10-15', 289, $acct, 150000057);
        self::undo($inv, $vb, '2026-10-15', 289);
        self::assertSame('estimated_replaced', self::st(self::ev(), $vb, '57'), '46 days old, inside the unread account\'s 120 days: re-opened and estimated');
    }

    /** Point 12 (astra High): a shop-booked Parcel2Go price 90 days old covers no NEW Vape Big parcel that uses its tracking number again. */
    public function test_r10_12_a_reused_tracking_number_outside_parcel2go_s_window_is_not_covered(): void
    {
        $vb = $this->vapeBigUnread();
        $acct = $this->p2gAccount();
        self::onShop($this->p2gBill($acct, 'TX-60', '2026-09-01', 300, 150000060, ['JV640000060GB']), $vb, '2026-09-01', 300);
        self::rmOrder($vb, '60', '35060', '2026-11-25', 'JV640000060GB');
        self::rmOrder($vb, '61', '35061', '2026-09-02', 'JV640000061GB');
        self::onShop($this->p2gBill($acct, 'TX-61', '2026-09-01', 300, 150000061, ['JV640000061GB']), $vb, '2026-09-01', 300);
        $ev = self::ev();
        self::assertSame('estimated', self::st($ev, $vb, '60'), 'the 1 Sep price (85 days before its label) is another parcel\'s: the new one keeps its estimate');
        self::assertSame('covered_p2g', self::st($ev, $vb, '61'), 'inside the window (a day after the price): still covered by it');
    }

    /** Point 14 (astra High): a parcel whose tracking number was corrected after DPD matched it keeps its DPD charge when a Parcel2Go undo re-opens it. */
    public function test_r10_14_a_reopened_parcel_s_dpd_charge_is_found_by_its_key(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '80', '4800080', '2026-11-10', '6880000080');
        self::dpdOrder($this->vpg, '81', '4800081', '2026-11-28', '6880000081');
        // one bill to 28 Nov: the read window starts late in November; the 10 Nov line is read only by the parcel's own evidence
        $this->dpdBill([self::dpdLine('2026-11-10', '6880000080', 376), self::dpdLine('2026-11-28', '6880000081', 376)], '62980001');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM carrier_invoice_line WHERE order_ref = '80' AND match_state = 'matched'"));
        $acct = $this->p2gAccount();
        $inv = $this->p2gBill($acct, 'TX-80', '2026-11-10', 400, 150000080, ['6880000080']);
        self::onOrder($inv, $this->vpg, '80', '2026-11-10', 400, $acct, 150000080);
        self::$db->exec("UPDATE sale_parcel SET tracking_no = '6880000099' WHERE channel_id = ? AND order_ref = '80'", [$this->vpg]); // corrected by the shop since
        self::undo($inv, $this->vpg, '2026-11-10', 400);
        self::assertSame('real', self::st(self::ev(), $this->vpg, '80'), 'its DPD charge is still on it: real, no estimate beside it');
    }

    /** Point 10 (astra L1): a parcel whose tracking number holds a live Parcel2Go price booked to the SHOP is never listed as ended. */
    public function test_r10_10_the_ended_list_never_lists_a_parcel_covered_by_a_shop_s_parcel2go_price(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '62', '4600062', '2026-11-10', '6860000062');
        self::dpdOrder($this->vpg, '63', '4600063', '2026-11-28', '6860000063');
        $this->dpdBill([self::dpdLine('2026-11-28', '6860000063', 376)], '62960002');
        $acct = $this->p2gAccount();
        self::onShop($this->p2gBill($acct, 'TX-62', '2026-11-10', 400, 150000062, ['6860000062']), $this->vpg, '2026-11-10', 400);
        $exits = ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::exits(self::$db, DeliveryEstimates::evaluate(self::$db), null));
        self::assertNotContains('62', array_column($exits, 'order_ref'), 'billed by Parcel2Go to the shop: no "ended" for it');
    }

    /** Point 8 (astra M13): a DPD line dated the Thursday before the note's first Monday, on an order paid that Monday, is in the note's real figure. */
    public function test_r10_8_the_note_counts_a_line_dated_before_its_first_monday(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        self::dpdOrder($this->vpg, '50', '4500050', '2026-11-02', '6850000050', 'DPD', '2026-11-26 10:00:00');
        self::dpdOrder($this->vpg, '52', '4500052', '2026-11-02', '6850000052', 'DPD', '2026-11-01 10:00:00');
        $this->dpdBill([self::dpdLine('2026-10-29', '6850000052', 376), self::dpdLine('2026-11-27', '6850009999', 376)], '62950002');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM carrier_invoice_line WHERE order_ref = '52' AND match_state = 'matched' AND line_date = '2026-10-29'"));
        DeliveryEstimates::note(self::$db);
        $row = self::$db->one("SELECT real_on_orders, est_pence FROM delivery_est_snapshot WHERE channel_id = ? AND day = '2026-11-02' AND carrier = 'dpd'", [$this->vpg]);
        self::assertNotNull($row);
        self::assertSame([376, 376], [(int) $row['real_on_orders'], (int) $row['est_pence']], 'the 29 Oct line of the order paid on Monday 2 Nov counts on 2 Nov, as profit_day counts it');
    }

    /**
     * Point 7 (the tester's check of R10): the connection ALIVE but the lock LOST before the write: (a) released on it and taken by another
     * connection; (b) the lock's connection died and side() opened a new one, which holds nothing. Nothing is written: the guard in the write itself
     * (each id NULL unless that connection holds the lock) is what refuses it (a publish without that guard writes the row).
     */
    public function test_r10_7b_an_alive_connection_that_lost_the_lock_publishes_nothing(): void
    {
        DeliveryEstimateCache::$enabled = true;
        $name = DeliveryEstimateCache::lockName(self::$db);
        $publish = static function (): bool {
            try {
                DeliveryEstimateCache::publish(self::$db, [[DeliveryEstimateCache::EVALUATION, str_repeat('a', 64), ['x' => 1], 0.1, Clock::db(DeliveryEstimates::now())]],
                    str_repeat('b', 32), 'page');
            } catch (DeliveryEstimateUnavailable) {
                return true;
            }
            return false;
        };
        // (a) released on the lock's own connection, then taken by another
        self::assertTrue(DeliveryEstimateCache::lock(self::$db));
        $side = DeliveryEstimateCache::side(self::$db);
        self::assertSame(1, (int) $side->value('SELECT RELEASE_LOCK(?)', [$name]));
        $other = \CW\Db::connect(self::$db->settings);
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$name]));
        try {
            $refused = $publish();
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$name]);
        }
        self::assertSame([true, 0], [$refused, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache')], 'the lock taken by another connection: refused, nothing written');
        // (b) the lock's connection killed, side() reconnects (alive, holding nothing), then the write
        self::assertTrue(DeliveryEstimateCache::lock(self::$db));
        self::$db->pdo()->exec('KILL ' . (int) DeliveryEstimateCache::side(self::$db)->value('SELECT CONNECTION_ID()'));
        usleep(300000);
        $alive = DeliveryEstimateCache::side(self::$db);
        self::assertSame(1, (int) $alive->value('SELECT 1'), 'side() reconnected: alive');
        self::assertSame([true, 0], [$publish(), (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache')], 'an alive connection without the lock: refused, nothing written');
    }

    /** Point 7 (astra M10): the lock's connection lost AFTER the ownership check: nothing written through a new connection (a row only while its writer holds the lock). */
    public function test_r10_7_a_lock_lost_after_its_check_publishes_nothing_through_a_new_connection(): void
    {
        DeliveryEstimateCache::$enabled = true;
        self::assertTrue(DeliveryEstimateCache::lock(self::$db));
        $side = DeliveryEstimateCache::side(self::$db);
        $sideId = (int) $side->value('SELECT CONNECTION_ID()');
        $name = DeliveryEstimateCache::lockName(self::$db);
        $main = self::$db;
        // the side connection dies before its THIRD statement from here: on e9ab77bd that is side()'s check before the write, after the ownership check
        $n = 0;
        $hook = static function () use (&$n, $main, $sideId): void {
            if (++$n === 3) {
                $main->pdo()->exec('KILL ' . $sideId);
                usleep(300000);
            }
        };
        (fn () => $this->before = $hook)->call($side);
        $refused = false;
        try {
            DeliveryEstimateCache::publish(self::$db, [[DeliveryEstimateCache::EVALUATION, str_repeat('a', 64), ['x' => 1], 0.1, Clock::db(DeliveryEstimates::now())]],
                str_repeat('b', 32), 'page');
        } catch (DeliveryEstimateUnavailable) {
            $refused = true;
        } finally {
            (fn () => $this->before = null)->call($side);
        }
        $rows = (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache');
        $holder = (int) (self::$db->value('SELECT IS_USED_LOCK(?)', [$name]) ?? 0);
        self::assertTrue($rows === 0 || $holder === $sideId, sprintf('a row (%d) is written only while its writer holds the lock (held by %d, the writer %d; refused: %s)',
            $rows, $holder, $sideId, $refused ? 'yes' : 'no'));
        // and a connection lost BEFORE the write: refused, nothing written
        DeliveryEstimateCache::unlock(self::$db);
        self::$db->exec('DELETE FROM delivery_est_cache');
        self::assertTrue(DeliveryEstimateCache::lock(self::$db));
        $sideId = (int) DeliveryEstimateCache::side(self::$db)->value('SELECT CONNECTION_ID()');
        self::$db->pdo()->exec('KILL ' . $sideId);
        usleep(300000);
        $refused = false;
        try {
            DeliveryEstimateCache::publish(self::$db, [[DeliveryEstimateCache::EVALUATION, str_repeat('a', 64), ['x' => 1], 0.1, Clock::db(DeliveryEstimates::now())]],
                str_repeat('b', 32), 'page');
        } catch (DeliveryEstimateUnavailable) {
            $refused = true;
        }
        self::assertSame([true, 0], [$refused, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache')], 'the lock lost before the write: refused, nothing written');
    }
}
