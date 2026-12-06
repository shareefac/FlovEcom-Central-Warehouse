<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\CwException;
use CW\Profit\DeliveryBills;
use CW\Profit\OrderSnapshots;
use CW\Profit\PartyLink;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\StockTestCase;

/**
 * CW-1230 (docs/decisions.md MC8-MC11; DESIGN D4): Royal Mail's labels of a money channel (Hayati Vapes, made-up rows). Before its party is
 * linked: on the party's own line, its parcels' labels held (other shop), as today. The guarded link (PartyLink: a dry run, the hold, the
 * money day, read back) and the nightly replan: a label on one of its parcels goes on that order (check e takes `#<order number>`); a label on
 * no parcel goes on the order its reference names when exactly one order has that number and the label's day is within [paid day - 1, + 21],
 * else the shop's "not on an order"; a reference naming another order than the parcel's stays held. Vape and Go's and Electrofag's allocations
 * do not move by a penny; the days rebuild; the allocations are a plan from scratch; the way back (unlink) moves them back.
 */
final class MoneyChannelsRoyalMailTest extends StockTestCase
{
    private const START = '2026-10-28 10:28:00.000000';
    private const RUN = 'cw1230-test-hold';

    private int $vpg;
    private int $ef;
    private int $hy;
    /** @var array{account: int, vpg_party: int, ef_party: ?int, hayati: int} */
    private array $acct;
    /** @var array<string, ?string> */
    private array $restore = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        $this->ef = (int) $this->site('electrofag', 'live')->channelId;
        $this->hy = (int) $this->site('hayativapes', 'shadow')->channelId;
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$this->hy]);
        foreach ([$this->vpg, $this->ef] as $ch) {
            self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '9000000', 'committed', ?, ?)",
                [$ch, self::START, self::START]);
        }
        $this->setting('profit.money_from_hayativapes', '2026-11-01');
        $this->acct = RmFixtures::account(self::$db, $this->vpg, $this->ef);
    }

    protected function tearDown(): void
    {
        $this->hold(false); // a failed test never leaves the writes held for the next one (app_setting is a seed table)
        foreach ($this->restore as $key => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json ?? '""', $key]);
        }
        $this->restore = [];
        parent::tearDown();
    }

    private function setting(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->restore)) {
            $old = self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
            $this->restore[$key] = $old === null ? null : (string) $old;
        }
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', [$value, $key]);
    }

    private static function system(): Caller
    {
        return Caller::system('rm_test');
    }

    private static function rm(): RoyalMailBills
    {
        return new RoyalMailBills(self::$db);
    }

    /** A Hayati order (a money body: one unit of a CW code) with its Woo parcels (tracking => label time), stored and worked out now. */
    private function hayati(string $ref, string $no, string $paid, array $parcels = []): void
    {
        $p = [];
        $i = 0;
        foreach ($parcels as $tracking => $label) {
            $p[] = ['parcel_ref' => 'wpa:' . ((int) $ref * 10 + $i++), 'tracking_no' => $tracking, 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV', 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => false, 'partial' => false];
        }
        $sku = $this->item('legacy');
        (new OrderSnapshots(self::$db))->store($this->hy, $ref, ['v' => 1, 'version' => 1, 'order_no' => $no, 'status' => 'completed', 'placed_at' => '2026-11-01T09:00:00Z',
            'paid_at' => $paid, 'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) ((int) $ref * 1000 + 1), 'variant_id' => (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]), 'qty' => 1,
                'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => null, 'method' => null, 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1599, 'parcels' => $p,
            'payment_fee_pence' => 50], 'api');
    }

    private static function vpgOrder(int $ch, string $ref, string $no, string $paid, array $parcels): void
    {
        $p = [];
        $i = 0;
        foreach ($parcels as $tracking => $label) {
            $p[] = ['parcel_ref' => 'odl:' . ((int) $ref * 10 + $i++), 'tracking_no' => $tracking, 'carrier' => 'royal_mail', 'service_code' => '', 'service' => '',
                'status' => 'generated', 'label_at' => $label, 'shipped_at' => $label, 'manual' => false, 'partial' => false];
        }
        (new OrderSnapshots(self::$db))->store($ch, $ref, ['v' => 1, 'version' => 1, 'order_no' => $no, 'status' => 'completed', 'placed_at' => '2026-11-01T09:00:00Z',
            'paid_at' => $paid, 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) (8000000 + (int) $ref), 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => '5', 'method' => 'Royal Mail', 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1599,
            'parcels' => $p], 'api');
    }

    /** @return array<string, int> where a bill's live money went: "dest|shop or party|reason" => pence */
    private static function where(int $invoiceId): array
    {
        $out = [];
        foreach (self::$db->all('SELECT dest, channel_id, party_id, held_reason, SUM(pence) AS p FROM carrier_allocation WHERE invoice_id = ? AND ended_at IS NULL '
            . 'GROUP BY dest, channel_id, party_id, held_reason', [$invoiceId]) as $r) {
            $out[$r['dest'] . '|' . ($r['channel_id'] ?? $r['party_id'] ?? '') . '|' . ($r['held_reason'] ?? '')] = (int) $r['p'];
        }
        ksort($out);
        return $out;
    }

    /** @return array<string, string> label tracking => "dest|channel|order|parcel|reason" of its live label allocation */
    private static function labels(int $invoiceId): array
    {
        $out = [];
        foreach (self::$db->all("SELECT l.tracking_no, a.dest, a.channel_id, a.order_ref, a.parcel_ref, a.held_reason, a.party_id FROM carrier_allocation a JOIN carrier_label l "
            . "ON l.id = a.label_id WHERE a.invoice_id = ? AND a.ended_at IS NULL AND a.kind = 'label' ORDER BY l.tracking_no", [$invoiceId]) as $r) {
            $out[(string) $r['tracking_no']] = implode('|', [$r['dest'], $r['channel_id'] ?? $r['party_id'] ?? '', $r['order_ref'] ?? '', $r['parcel_ref'] ?? '', $r['held_reason'] ?? '']);
        }
        return $out;
    }

    /** @return list<array<string, mixed>> the three shops' live allocations as they are (no id, no times): they must never move */
    private function websites(): array
    {
        return self::$db->all('SELECT invoice_id, row_no, label_id, kind, how, dest, channel_id, order_ref, parcel_ref, party_id, held_reason, day, pence FROM carrier_allocation '
            . 'WHERE ended_at IS NULL AND channel_id IN (?, ?) ORDER BY invoice_id, row_no, label_id, kind, dest, order_ref', [$this->vpg, $this->ef]);
    }

    private function hold(bool $on): void
    {
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', [$on ? self::RUN : '', RoyalMailBills::HOLD_SETTING]);
    }

    private function assertRebuilds(): void
    {
        foreach ([$this->vpg, $this->ef, $this->hy] as $ch) {
            foreach (['2026-11-01', '2026-11-09', '2026-11-10', '2026-11-23'] as $d) {
                $diff = array_values(array_filter(ProfitDays::differences(self::$db, $ch, $d), static fn (string $l): bool => !str_contains($l, 'row of zeros')));
                self::assertSame([], $diff, "shop {$ch} day {$d}: the kept figures are what a rebuild works out");
            }
        }
        self::assertSame([], RoyalMailBills::drift(self::$db, $this->acct['account']), 'the allocations are a plan from scratch');
    }

    /** @return list<string> the account's days due to be planned again */
    private function dueDays(): array
    {
        return array_map('strval', self::$db->column('SELECT day FROM carrier_replan_due WHERE account_id = ? ORDER BY day', [$this->acct['account']]));
    }

    /** Round 3 (A3-H1): the link, the unlink and the cutover replan run under the delivery bills' lock (the lock the hold is set and cleared under). */
    public function testTheLinkAndTheCutoverTakeTheBillsLock(): void
    {
        $this->hold(true);
        $other = \CW\Tests\Support\TestDb::connect();
        $name = 'cw_delivery_bills:' . (string) self::$db->value('SELECT DATABASE()');
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$name]));
        $link = new PartyLink(self::$db, 1);
        $code = static function (callable $fn): string {
            try {
                $fn();
            } catch (CwException $e) {
                return $e->errorCode;
            }
            return 'none';
        };
        try {
            self::assertSame('busy', $code(static fn () => $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', self::RUN)));
            self::assertSame('busy', $code(static fn () => $link->cutoverReplan(self::system(), self::RUN)));
            self::assertNull(self::$db->value("SELECT channel_id FROM delivery_party WHERE code = 'hayativapes'"), 'nothing written while another write holds the lock');
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$name]);
        }
        self::assertSame('link', $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', self::RUN)['result']);
        self::assertSame('unlink', $link->link(self::system(), 'hayativapes', null, null, true, 'tester', self::RUN)['result']);
        $this->hold(false);
    }

    /**
     * Round 3 (A3-M2): with no money channel switched on, the pin statements of the three shops are the base release's (059e5310) byte for byte,
     * and a website's label whose shop left the account's parties between its write and its pin is pinned and stays on its order, as before.
     */
    public function testTheWebsitesPinsAreTheBaseReleasesStatements(): void
    {
        $this->setting('profit.money_from_hayativapes', '');
        self::vpgOrder($this->ef, '2001', '2833', '2026-11-09T09:00:00Z', ['JV000000005GB' => '2026-11-10T10:00:00Z']);
        $rec = \CW\Tests\Support\TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\CW\Tests\Support\RecordingStatement::class, []]);
        \CW\Tests\Support\RecordingStatement::$sql = [];
        $rm = new RoyalMailBills($rec);
        RmFixtures::labels($rm, self::system(), $this->acct['account'], [RmFixtures::label('JV000000005GB', 'TPL48HV', '2026-11-10', '2833')], 'report');
        $id = $rm->upload(self::system(), $this->acct['account'], RmBill::page([RmBill::line('2026-11-10', 'TPL', 1, 254, '943')]))['invoice_id'];
        self::assertSame(['order|' . $this->ef . '|2001|odl:20010|'], array_values(self::labels($id)));
        self::assertSame('odl:20010', self::$db->value("SELECT cw_parcel_ref FROM carrier_label WHERE tracking_no = 'JV000000005GB'"));
        // the pin taken off and the shop's membership gone before the nightly pins it again: pinned and on its order, as the base release does
        self::$db->exec("UPDATE carrier_label SET cw_channel_id = NULL, cw_order_ref = NULL, cw_parcel_ref = NULL WHERE tracking_no = 'JV000000005GB'");
        self::$db->exec('DELETE FROM carrier_account_party WHERE party_id = ?', [$this->acct['ef_party']]);
        $rm->replan(self::system(), null, 3650);
        self::assertSame('odl:20010', self::$db->value("SELECT cw_parcel_ref FROM carrier_label WHERE tracking_no = 'JV000000005GB'"));
        self::assertSame(['order|' . $this->ef . '|2001|odl:20010|'], array_values(self::labels($id)));
        $sql = array_map(static fn (string $s): string => (string) preg_replace('/\s+/', ' ', $s), \CW\Tests\Support\RecordingStatement::$sql);
        $base = ["SELECT a.label_id, MIN(a.channel_id) AS ch, MIN(a.order_ref) AS oref, MIN(a.parcel_ref) AS pref FROM carrier_allocation a JOIN carrier_invoice i ON i.id = "
            . "a.invoice_id AND i.status = 'live' JOIN carrier_label l ON l.id = a.label_id AND l.cw_parcel_ref IS NULL WHERE a.ended_at IS NULL AND a.dest = 'order' "
            . 'AND a.label_id IS NOT NULL GROUP BY a.label_id',
            "SELECT a.label_id, MIN(a.channel_id) AS ch, MIN(a.order_ref) AS oref, MIN(a.parcel_ref) AS pref FROM carrier_allocation a JOIN carrier_label l ON l.id = "
            . "a.label_id AND l.cw_parcel_ref IS NULL WHERE a.invoice_id = ? AND a.dest = 'order' AND a.label_id IS NOT NULL AND a.made_at <= ? AND (a.ended_at IS NULL "
            . 'OR a.ended_at > ?) GROUP BY a.label_id'];
        foreach ($base as $b) {
            self::assertContains($b, $sql, 'the base release\'s statement, byte for byte');
        }
        self::assertSame([], array_values(array_filter($sql, static fn (string $s): bool => str_contains($s, 'delivery_party dp') || str_contains($s, 'a.parcel_ref IS NOT NULL'))),
            'no money channel: none of the money channels\' conditions');
    }

    public function testTheLinkPutsTheShopsLabelsOnItsOrdersByParcelOrReferenceAndTheWebsitesDoNotMove(): void
    {
        $this->hayati('5001', '5001', '2026-11-09T09:00:00Z');
        $this->hayati('5002', '5002', '2026-11-01T09:00:00Z');
        $this->hayati('5005', '5005', '2026-11-09T09:00:00Z');
        $this->hayati('5006', '5005', '2026-11-09T09:00:00Z'); // a second order of the number 5005
        $this->hayati('5007', '5007', '2026-11-10T09:00:00Z', ['JV000000307GB' => '2026-11-10T10:00:00Z']);
        $this->hayati('5008', '5008', '2026-11-10T09:00:00Z', ['JV000000308GB' => '2026-11-10T10:00:00Z']);
        self::vpgOrder($this->vpg, '1001', '1360001', '2026-11-09T09:00:00Z', ['JV000000001GB' => '2026-11-10T10:00:00Z']);
        $woo = ['channel_code' => 'woocommerce'];
        RmFixtures::labels(self::rm(), self::system(), $this->acct['account'], [
            RmFixtures::label('JV000000001GB', 'TPL48HV', '2026-11-10', '1360001'),
            RmFixtures::label('JV000000301GB', 'TPL48HV', '2026-11-10', '#5001', $woo), // no parcel: its reference, 1 day after it was paid
            RmFixtures::label('JV000000302GB', 'TPL48HV', '2026-11-23', '#5002', $woo), // 22 days after: out of the window
            RmFixtures::label('JV000000303GB', 'TPL48HV', '2026-11-10', '#5003', $woo), // no such order
            RmFixtures::label('JV000000305GB', 'TPL48HV', '2026-11-10', '#5005', $woo), // two orders of the number
            RmFixtures::label('JV000000307GB', 'TPL48HV', '2026-11-10', '#5007', $woo), // on its parcel, its own reference form
            RmFixtures::label('JV000000308GB', 'TPL48HV', '2026-11-10', '#5007', $woo), // on 5008's parcel, naming another order
        ], 'report');
        $id = self::rm()->upload(self::system(), $this->acct['account'], RmBill::page([RmBill::line('2026-11-10', 'TPL', 6, 6 * 254, '943'),
            RmBill::line('2026-11-23', 'TPL', 1, 254, '943')]))['invoice_id'];
        $h = $this->acct['hayati'];
        // not linked: as today (its party's line; its parcels' labels held: the parcel's shop is no party the account serves)
        $was = ['held||other_shop' => 508, "order|{$this->vpg}|" => 254, "party|{$h}|" => 1016];
        ksort($was);
        self::assertSame($was, self::where($id));
        $websites = $this->websites();
        self::assertNotSame([], $websites);
        // the guarded link: refused without the hold, before the money day, for a website; a dry run writes nothing
        $link = new PartyLink(self::$db);
        $code = static function (callable $fn): string {
            try {
                $fn();
            } catch (CwException $e) {
                return $e->errorCode;
            }
            return 'none';
        };
        $run = self::RUN;
        self::assertSame('not_held', $code(static fn () => $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', $run)));
        $this->hold(true);
        // round 2 (A-H2): only the hold's own run links (another run: refused); A-M9: only the designated pairs, by code
        self::assertSame('not_held', $code(static fn () => $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', 'another-run-1')));
        self::assertSame('not_held', $code(static fn () => $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', null)));
        self::assertSame('before_money', $code(static fn () => $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-10-31', true, 'tester', $run)));
        self::assertSame('not_pair', $code(static fn () => $link->link(self::system(), 'hayativapes', 'vapeandgo', '2026-11-01', true, 'tester', $run)));
        self::assertSame('not_pair', $code(static fn () => $link->link(self::system(), 'vapeandgo', 'hayativapes', '2026-11-01', true, 'tester', $run)));
        self::$db->exec("INSERT INTO delivery_party (code, name) VALUES ('eluxsalt', 'Elux Salt')");
        self::assertSame('not_pair', $code(static fn () => $link->link(self::system(), 'eluxsalt', 'hayativapes', '2026-11-01', true, 'tester', $run)),
            'the Elux party never goes to Hayati');
        $dry = $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', false);
        self::assertSame(['link', false, ['channel' => null, 'from' => null]], [$dry['result'], $dry['applied'], $dry['before']]);
        self::assertNull(self::$db->value("SELECT channel_id FROM delivery_party WHERE code = 'hayativapes'"), 'a dry run writes nothing');
        $done = $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', $run);
        self::assertSame(['link', true, ['channel' => 'hayativapes', 'from' => '2026-11-01']], [$done['result'], $done['applied'], $done['after']]);
        self::assertSame('same', $link->link(self::system(), 'hayativapes', 'hayativapes', '2026-11-01', true, 'tester', $run)['result'], 'again: nothing to do');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'delivery_party.link' AND entity_id = 'hayativapes'"));
        // round 3 (A3-M3): every day of the party's live allocations is due, whatever its age (the cutover replan plans due days beyond its window)
        self::assertSame(['2026-11-10', '2026-11-23'], $this->dueDays(), 'the link made the party\'s days due');
        // the nightly (and any other writer) waits while held (DL90 K2); A-H2: the hold's OWN run plans the cutover under the hold, another run is refused
        self::assertSame('writes_held', $code(static fn () => self::rm()->replan(self::system(), null, 3650)));
        self::assertSame('not_held', $code(static fn () => $link->cutoverReplan(self::system(), 'another-run-1')));
        self::assertGreaterThan(0, $link->cutoverReplan(self::system(), $run));
        self::assertSame(self::RUN, RoyalMailBills::heldBy(self::$db), 'still held: the kit compares before it lets the writes go');
        self::assertSame(['order|' . $this->hy . '|5001||', 'shop|' . $this->hy . '|||', 'shop|' . $this->hy . '|||', 'shop|' . $this->hy . '|||',
            'order|' . $this->hy . '|5007|wpa:50070|', 'held||||ref_differs', 'order|' . $this->vpg . '|1001|odl:10010|'],
            [self::labels($id)['JV000000301GB'], self::labels($id)['JV000000302GB'], self::labels($id)['JV000000303GB'], self::labels($id)['JV000000305GB'],
                self::labels($id)['JV000000307GB'], self::labels($id)['JV000000308GB'], self::labels($id)['JV000000001GB']]);
        $want = ['held||ref_differs' => 254, "order|{$this->hy}|" => 508, "order|{$this->vpg}|" => 254, "shop|{$this->hy}|" => 762];
        ksort($want);
        self::assertSame($want, self::where($id));
        self::assertSame(7 * 254, array_sum(self::where($id)), 'every penny of the bill once');
        self::assertSame($websites, $this->websites(), 'Vape and Go\'s and Electrofag\'s allocations did not move');
        self::assertSame([254, 254, 0], [DeliveryBills::orderCost(self::$db, $this->hy, '5001'), DeliveryBills::orderCost(self::$db, $this->hy, '5007'),
            DeliveryBills::orderCost(self::$db, $this->hy, '5002')]);
        self::assertSame(['254', '254'], [(string) self::$db->value("SELECT delivery_cost FROM profit_day WHERE channel_id = ? AND day = '2026-11-09'", [$this->hy]),
            (string) self::$db->value("SELECT delivery_cost FROM profit_day WHERE channel_id = ? AND day = '2026-11-10'", [$this->hy])], 'on the orders\' paid days');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM carrier_label WHERE cw_parcel_ref IS NULL AND cw_order_ref IS NOT NULL"), 'a reference is never pinned');
        self::assertSame('wpa:50070', self::$db->value("SELECT cw_parcel_ref FROM carrier_label WHERE tracking_no = 'JV000000307GB'"), 'its parcel\'s label is pinned');
        $this->assertRebuilds();
        $this->hold(false);
        // the way back: unlinked under the hold; A-M5: the shop's pinned labels are unpinned with it, so the cutover replan puts every one of them
        // back by the party's rules (its parcel's label held again: the parcel's shop is no party the account serves)
        $this->hold(true);
        self::assertSame('unlink', $link->link(self::system(), 'hayativapes', null, null, true, 'tester', $run)['result']);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM carrier_label WHERE cw_channel_id = ?', [$this->hy]), 'its pins taken off');
        self::assertSame(['2026-11-10', '2026-11-23'], $this->dueDays(), 'A3-M3: every day of the shop\'s live allocations due (its reference\'s and its "not on an order" too)');
        $link->cutoverReplan(self::system(), $run);
        self::assertSame(["party|{$h}|||", 'held||||other_shop'], [self::labels($id)['JV000000301GB'], self::labels($id)['JV000000307GB']]);
        self::assertSame($was, self::where($id), 'exactly as before the link');
        self::assertSame([], RoyalMailBills::drift(self::$db, $this->acct['account']));
        self::assertSame($websites, $this->websites(), 'and back: the websites still did not move');
        $this->hold(false);
        // (put right for the invariants: a money channel's party linked from its day, or none)
    }
}
