<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\CwException;
use CW\Ops\FinanceFingerprint;
use CW\Profit\OrderSnapshots;
use CW\Profit\PaypalApi;
use CW\Profit\PaypalFees;
use CW\Profit\PaypalInvariants;
use CW\Profit\PaypalKey;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Tests\Support\FakePaypalHttp;
use CW\Tests\Support\PaypalTx;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * The PayPal choice (CW-1177; docs/decisions.md PPF82; the owner, 4 Dec 2026: "Yes, build it"): a person with the Expenses job closes a PayPal
 * row CW flags ("needs a look") that is MONEY GOING OUT WITH NO FEE, as "Business cost" or "Not business" with a note: both mean not a sale,
 * nothing counted; the row is not_counted, the daily needs-a-look message no longer counts it, and CW keeps who chose and when. "Open again" puts
 * it back. PayPal saying something else about that payment later voids the choice and the row is flagged again; a row that is no longer a look
 * voids it too. From MADE-UP PayPal rows served by the fake PayPal (no network), through the real PaypalFees::run().
 * The profit is IDENTICAL before a close, after it and after "open again": a closable row counts nothing (PPF82, D9).
 */
final class PaypalChoiceTest extends StockTestCase
{
    private const KEY = ['client_id' => 'AclientIDmadeUp0123456789', 'client_secret' => 'EsecretMadeUp0123456789xyz', 'api_base' => 'https://api-m.paypal.com',
        'shop' => 'vapeandgo', 'account' => 'vapeandgo', 'merchant_id' => 'TESTACCOUNT'];
    private const PP_NOW = '2026-11-25 05:20:00';
    private const N1 = '7A0000000000000N1';

    private int $vpg = 0;
    private int $people = 0;
    /** @var array<string, string> */
    private array $settingsBefore = [];

    protected function tearDown(): void
    {
        foreach ($this->settingsBefore as $k => $v) {
            self::$db->exec('UPDATE app_setting SET value_json = ? WHERE setting_key = ?', [$v, $k]);
        }
        parent::tearDown();
    }

    private function setting(string $key, string $json): void
    {
        $this->settingsBefore[$key] ??= (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
        self::$db->exec('UPDATE app_setting SET value_json = ? WHERE setting_key = ?', [$json, $key]);
    }

    private static function fees(?\CW\Db $db = null): PaypalFees
    {
        return new PaypalFees($db ?? self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::PP_NOW, new \DateTimeZone('UTC')));
    }

    private static function api(FakePaypalHttp $http): PaypalApi
    {
        return new PaypalApi(PaypalKey::fromArray(self::KEY, 'vapeandgo'), $http, static function (int $s): void {
        });
    }

    private static function system(): Caller
    {
        return Caller::system('paypal_test');
    }

    /** A staff member with these jobs (the page's caller). */
    private function person(array $roles = ['finance', 'expenses']): Caller
    {
        $n = ++$this->people;
        $id = self::$db->insert("INSERT INTO staff_user (username, email, display_name, password_hash) VALUES (?, ?, ?, 'x')", ["ppc{$n}", "ppc{$n}@example.com", "Staff {$n}"]);
        foreach ($roles as $role) {
            self::$db->exec('INSERT INTO staff_role (staff_user_id, role) VALUES (?, ?)', [$id, $role]);
        }
        return Caller::staff($id);
    }

    private static function order(int $ch, string $ref, string $no, ?string $paid, int $refundInc = 0): void
    {
        (new OrderSnapshots(self::$db))->store($ch, $ref, ['v' => 1, 'version' => 1, 'order_no' => $no, 'status' => 'completed',
            'placed_at' => '2026-11-01T09:00:00Z', 'paid_at' => $paid, 'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => (string) (8000000 + (int) $ref), 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 6000, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => '5', 'method' => 'DPD', 'charged_inc' => 499, 'refund_inc' => 0], 'order_refund_inc' => $refundInc, 'grand_inc' => 6499,
            'parcels' => []], 'api');
    }

    /**
     * The made-up month: a sale that counts, and the looks: N1 money out with no fee (PayPal Checkout, the owner's 353.95 of 3 Dec in shape),
     * U1 an unknown code's money out with no fee (both closable); M1 money IN, F1 money out WITH a fee, H1 a chargeback whose money is held
     * (refund_not_on_paypal), C1 money out in euros, P1 two contents of one row in one answer (pp_conflict): none closable; O1 a closable row
     * from before the shop's first fee day (the alert does not count it).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function month(): array
    {
        $p1 = PaypalTx::row('7A0000000000000P1', 'T0006', '2026-11-14T10:00:00Z', '-10.00', null);
        return [
            'A1' => PaypalTx::sale('7A0000000000000A1', '2026-11-03T10:01:00Z', '50.00', '-1.20', '1312001'),
            'N1' => PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '-353.95', null),
            'U1' => PaypalTx::row('7A0000000000000U1', 'T0107', '2026-11-19T10:00:00Z', '-1.00', null),
            'M1' => PaypalTx::row('7A0000000000000M1', 'T0107', '2026-11-18T10:00:00Z', '5.00', null),
            'F1' => PaypalTx::row('7A0000000000000F1', 'T0006', '2026-11-17T10:00:00Z', '-20.00', '-0.50'),
            'H1' => PaypalTx::row('7A0000000000000H1', 'T1201', '2026-11-16T12:00:00Z', '-30.00', null, '1312002'),
            'C1' => PaypalTx::row('7A0000000000000C1', 'T0006', '2026-11-15T10:00:00Z', '-12.00', null, null, 'S',
                ['transaction_amount' => ['currency_code' => 'EUR', 'value' => '-12.00']]),
            'P1' => $p1,
            'P1b' => ['transaction_amount' => ['currency_code' => 'GBP', 'value' => '-20.00']] + $p1,
            'O1' => PaypalTx::row('7A0000000000000O1', 'T0107', '2026-10-31T10:00:00Z', '-2.00', null),
            // money to the bank: ignored, not counted (round 1, R8: a choice forged on it is no close a person could make)
            'I1' => PaypalTx::row('7A0000000000000I1', 'T0403', '2026-11-12T10:00:00Z', '-900.00', null),
        ];
    }

    /** @return FakePaypalHttp PayPal serving the month, read (backfill 31 Oct - 24 Nov) and decided */
    private function world(): FakePaypalHttp
    {
        $this->setting('profit.paypal_from_vapeandgo', '"2026-11-01"');
        $this->setting('profit.paypal_merchant_vapeandgo', '"TESTACCOUNT"');
        $this->vpg = (int) $this->site('vapeandgo', 'live')->channelId;
        self::order($this->vpg, '1001', '1312001', '2026-11-03T10:00:00Z');
        self::order($this->vpg, '1002', '1312002', '2026-11-04T09:00:00Z', 2000);
        $http = new FakePaypalHttp(array_values(self::month()));
        self::fees()->run(self::system(), self::api($http), '2026-10-31', '2026-11-24', 'backfill');
        return $http;
    }

    /** @return array<string, mixed> the row of this PayPal id (its first event code) */
    private static function row(string $txn): array
    {
        $r = self::$db->one('SELECT * FROM paypal_txn WHERE txn_id = ? ORDER BY id LIMIT 1', [$txn]);
        self::assertNotNull($r, $txn);
        return $r;
    }

    private static function id(string $txn): int
    {
        return (int) self::row($txn)['id'];
    }

    private static function version(string $txn): int
    {
        return (int) self::row($txn)['version'];
    }

    /** @return array<string, mixed> everything a close or an open again could write */
    private static function snapshot(): array
    {
        return [
            'txn' => self::$db->all('SELECT * FROM paypal_txn ORDER BY id'),
            'choice' => self::$db->all('SELECT * FROM paypal_txn_choice ORDER BY id'),
            'history' => self::$db->all('SELECT * FROM paypal_txn_history ORDER BY id'),
            'audit' => self::$db->all("SELECT id, action, entity_id, detail FROM audit_log WHERE action LIKE 'paypal.%' ORDER BY id"),
            'days' => self::$db->all('SELECT * FROM profit_day ORDER BY channel_id, day'),
        ];
    }

    /** @return array<string, mixed> the profit as the pages read it: the day rows, the product days, the month's totals, the fingerprint's profit tables */
    private function profit(): array
    {
        $fp = FinanceFingerprint::of(self::$db, '2026-10-25', '2026-11-30');
        return [
            'days' => self::$db->all('SELECT * FROM profit_day ORDER BY channel_id, day'),
            'items' => self::$db->all('SELECT * FROM profit_item_day ORDER BY channel_id, day, sku_id'),
            'totals' => (new ProfitViews(self::$db))->totals('2026-11-01', '2026-11-30', $this->vpg),
            'fp' => array_intersect_key($fp, array_flip(['paypal_forms', 'profit_day', 'profit_item_day', 'owner_day_fact', 'gp_fee_order', 'delivery_party', 'rm_allocation'])),
            'alloc' => self::$db->all('SELECT id, alloc_dest, alloc_channel, alloc_order_ref, alloc_day, alloc_pence FROM paypal_txn ORDER BY id'),
        ];
    }

    private function assertDaysRebuild(): void
    {
        for ($d = '2026-10-25'; $d <= '2026-11-30'; $d = (new \DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
            $diff = array_values(array_filter(ProfitDays::differences(self::$db, $this->vpg, $d), static fn (string $l): bool => !str_contains($l, 'row of zeros')));
            self::assertSame([], $diff, "day {$d}: the kept figures are what a rebuild works out");
        }
    }

    /** The daily "PayPal rows that need a look" message's count (0: none said). */
    private static function alertCount(): int
    {
        foreach (PaypalFees::health(self::$db, new \DateTimeImmutable(self::PP_NOW, new \DateTimeZone('UTC'))) as $a) {
            if ($a['kind'] === 'paypal_needs_look') {
                return (int) $a['data']['count'];
            }
        }
        return 0;
    }

    /** The refusal $fn raises: its code and status, and nothing written. */
    private static function refused(\Closure $fn, string $code, int $status, string $what): void
    {
        $before = self::snapshot();
        try {
            $fn();
            self::fail("{$what}: not refused");
        } catch (CwException $e) {
            self::assertSame([$code, $status], [$e->errorCode, $e->httpStatus], "{$what}: " . $e->getMessage());
        }
        self::assertSame($before, self::snapshot(), "{$what}: nothing written");
    }

    public function testACloseCountsNothingMoreAndOpenAgainBringsTheLookBack(): void
    {
        $this->world();
        $n1 = self::row(self::N1);
        self::assertSame(['sale', 'look', 'sign', -35395, 0, 0], [$n1['kind'], $n1['count_state'], $n1['look_reason'], (int) $n1['amount_pence'], (int) $n1['fee_pence'],
            (int) $n1['due']]);
        self::assertTrue(PaypalFees::closable($n1), 'money out, no fee, a sign look: closable');
        self::assertTrue(PaypalFees::closable(self::row('7A0000000000000U1')), 'an unknown code\'s money out, no fee: closable');
        foreach (['7A0000000000000A1' => 'it counts', '7A0000000000000M1' => 'money in', '7A0000000000000F1' => 'a fee', '7A0000000000000H1' => 'a held chargeback',
            '7A0000000000000C1' => 'not in pounds', '7A0000000000000P1' => 'two versions'] as $txn => $why) {
            self::assertFalse(PaypalFees::closable(self::row($txn)), "{$why}: not closable");
        }
        self::assertSame(['look', 'refund_not_on_paypal'], [self::row('7A0000000000000H1')['count_state'], self::row('7A0000000000000H1')['look_reason']]);
        self::assertSame(['look', 'pp_conflict'], [self::row('7A0000000000000P1')['count_state'], self::row('7A0000000000000P1')['look_reason']]);
        self::assertSame(['look', 'currency'], [self::row('7A0000000000000C1')['count_state'], self::row('7A0000000000000C1')['look_reason']]);
        self::assertSame(7, self::alertCount(), 'the seven looks since the first fee day (not the one of 31 Oct)');
        self::assertSame(0, PaypalFees::status(self::$db, 'vapeandgo')['closed']);
        $profit = $this->profit();
        $fpBefore = FinanceFingerprint::of(self::$db, '2026-10-25', '2026-11-30');

        $who = $this->person();
        $v = (int) $n1['version'];
        $r = self::fees()->closeLook($who, (int) $n1['id'], $v, 'not_business', '  paid for something personal  ');
        $n1 = self::row(self::N1);
        self::assertSame(['not_counted', null, null, 0, 0, $v + 1], [$n1['count_state'], $n1['look_reason'], $n1['alloc_dest'], (int) $n1['alloc_pence'], (int) $n1['due'],
            (int) $n1['version']], 'closed: counts nothing, as an ignored row; decided again through decide()');
        self::assertSame($v + 1, $r['version']);
        $c = self::$db->one('SELECT * FROM paypal_txn_choice WHERE id = ?', [$r['choice']]);
        self::assertSame([(int) $n1['id'], 'vapeandgo', 'not_business', 'paid for something personal', 'sign', PaypalFees::moneySig($n1), 'live', null, $who->staffUserId,
            'staff:' . $who->staffUserId, (int) $n1['id']], [(int) $c['txn_row'], $c['account'], $c['choice'], $c['note'], $c['look_reason_at'], $c['money_sig'], $c['state'],
            $c['void_reason'], (int) $c['made_by'], $c['made_actor'], (int) $c['live_row']], 'who chose, when, why it was a look, the money it was made on; the note trimmed');
        self::assertSame('2026-11-25 05:20:00.000000', $c['made_at']);
        $h = self::$db->one('SELECT what, actor, before_json, after_json FROM paypal_txn_history WHERE txn_row = ? AND version = ?', [(int) $n1['id'], $v + 1]);
        self::assertSame(['allocated', 'staff:' . $who->staffUserId, 'look', 'not_counted'], [$h['what'], $h['actor'], json_decode((string) $h['before_json'], true)['count_state'],
            json_decode((string) $h['after_json'], true)['count_state']], 'the history row is decide()\'s own');
        $a = self::$db->one("SELECT actor, staff_user_id, entity_type, entity_id, detail FROM audit_log WHERE action = 'paypal.look.close'");
        self::assertSame(['staff:' . $who->staffUserId, $who->staffUserId, 'paypal_txn', (string) $n1['id']], [$a['actor'], (int) $a['staff_user_id'], $a['entity_type'],
            $a['entity_id']]);
        $detail = (array) json_decode((string) $a['detail'], true);
        self::assertSame(['not_business', 'paid for something personal'], [$detail['choice'] ?? null, $detail['note'] ?? null]);
        self::assertSame(6, self::alertCount(), 'the needs-a-look message no longer counts it');
        self::assertSame(1, PaypalFees::status(self::$db, 'vapeandgo')['closed'], 'status: closed by a person: 1');
        self::assertSame($profit, $this->profit(), 'the profit is identical after the close');
        $fpAfter = FinanceFingerprint::of(self::$db, '2026-10-25', '2026-11-30');
        self::assertNotSame($fpBefore['paypal_txn'], $fpAfter['paypal_txn'], 'the fingerprint\'s PayPal rows by state move (look to not counted): the kit must know');
        $sum = static fn (array $fp): array => [array_sum(array_column($fp['paypal_txn'], 'n')), array_sum(array_column($fp['paypal_txn'], 'alloc')),
            array_sum(array_column($fp['paypal_txn'], 'cost'))];
        self::assertSame($sum($fpBefore), $sum($fpAfter), 'the same rows, the same money counted');
        self::assertSame([], PaypalInvariants::check(self::$db));
        $this->assertDaysRebuild();

        // the other closable row as a business cost (no note)
        $u1 = self::row('7A0000000000000U1');
        $r2 = self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'business_cost', '');
        self::assertSame(['business_cost', null], array_values((array) self::$db->one('SELECT choice, note FROM paypal_txn_choice WHERE id = ?', [$r2['choice']])),
            'an empty note: none');
        self::assertSame(['not_counted', null], [self::row('7A0000000000000U1')['count_state'], self::row('7A0000000000000U1')['look_reason']]);
        self::assertSame(5, self::alertCount());
        self::assertSame(2, PaypalFees::status(self::$db, 'vapeandgo')['closed']);
        self::assertSame($profit, $this->profit());

        // open again: the look comes back with the same reason, the choice void (reopened, by whom)
        $other = $this->person();
        $r3 = self::fees()->reopenLook($other, (int) $n1['id'], (int) $n1['version']);
        $n1 = self::row(self::N1);
        self::assertSame(['look', 'sign', $v + 2], [$n1['count_state'], $n1['look_reason'], (int) $n1['version']]);
        self::assertSame($v + 2, $r3['version']);
        $void = self::$db->one('SELECT state, void_reason, void_by, void_actor, void_at, live_row FROM paypal_txn_choice WHERE id = ?', [$r['choice']]) ?? [];
        self::assertSame(['void', 'reopened', $other->staffUserId, 'staff:' . $other->staffUserId, '2026-11-25 05:20:00.000000', null], [$void['state'], $void['void_reason'],
            (int) $void['void_by'], $void['void_actor'], $void['void_at'], $void['live_row']], 'void: why, by whom, when; out of the unique column');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'paypal.look.reopen' AND entity_id = ?", [(string) $n1['id']]));
        self::assertSame(6, self::alertCount(), 'counted again');
        self::assertSame(1, PaypalFees::status(self::$db, 'vapeandgo')['closed']);
        self::assertSame($profit, $this->profit(), 'the profit is identical after open again');
        self::assertSame([], PaypalInvariants::check(self::$db));
        $this->assertDaysRebuild();
        // closed again later: a new choice (the void one is kept)
        $r4 = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'business_cost', 'office chairs');
        self::assertNotSame($r['choice'], $r4['choice']);
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn_choice WHERE txn_row = ?', [(int) $n1['id']]), 'the void one kept, never deleted');
        self::assertSame($profit, $this->profit());
    }

    public function testEachRefusalWritesNothing(): void
    {
        $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        foreach (['7A0000000000000M1' => 'money in', '7A0000000000000F1' => 'a fee', '7A0000000000000H1' => 'a held reason (refund_not_on_paypal)',
            '7A0000000000000P1' => 'another reason (pp_conflict)', '7A0000000000000C1' => 'another reason (currency)', '7A0000000000000A1' => 'a row that counts'] as $txn => $what) {
            $row = self::row($txn);
            self::refused(static fn () => self::fees()->closeLook($who, (int) $row['id'], (int) $row['version'], 'not_business', null), 'paypal_not_closable', 409, $what);
        }
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'] - 1, 'not_business', null), 'changed_meanwhile', 409, 'a stale version');
        self::refused(static fn () => self::fees()->closeLook($who, 999999, 1, 'not_business', null), 'not_found', 404, 'no such row');
        self::refused(fn () => self::fees()->closeLook($this->person(['finance']), (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'role_not_allowed', 403,
            'no expenses.edit (Finance looks only)');
        self::refused(fn () => self::fees()->closeLook($this->person(['admin']), (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'admin_cannot_post', 403,
            'admin gives the job, never acts');
        self::refused(static fn () => self::fees()->closeLook(self::system(), (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'staff_required', 403,
            'a system caller');
        self::refused(static fn () => self::fees()->closeLook(Caller::channel(1, 'vapeandgo'), (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'staff_required',
            403, 'a shop');
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'count_it', null), 'paypal_bad_choice', 422, 'an unknown choice');
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], '', null), 'paypal_bad_choice', 422, 'no choice');
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', "bad \xC3\x28 bytes"), 'paypal_bad_note', 422,
            'a note that is not text');
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', str_repeat('é', 201)), 'paypal_bad_note', 422,
            'a note of 201 characters');
        // 200 characters after cleaning (accents count as one; a tab becomes a space, a soft hyphen goes: round 1b, N3), spaces around taken off: fine
        $ok = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', "  " . str_repeat('é', 99) . "\t\u{00AD}" . str_repeat('é', 100) . ' ');
        self::assertSame(str_repeat('é', 99) . ' ' . str_repeat('é', 100), self::$db->value('SELECT note FROM paypal_txn_choice WHERE id = ?', [$ok['choice']]));
        $n1 = self::row(self::N1);
        // a second close of a closed row (round 1, R6: a row with a live choice is decided again, which here changes nothing, and the page is
        // told to look again; never a second choice)
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'changed_meanwhile', 409,
            'a second close of a closed row');
        $u1 = self::row('7A0000000000000U1');
        self::refused(static fn () => self::fees()->reopenLook($who, (int) $u1['id'], (int) $u1['version']), 'paypal_not_closed', 409, 'an open again of an open row');
        self::refused(static fn () => self::fees()->reopenLook($who, (int) $n1['id'], (int) $n1['version'] - 1), 'changed_meanwhile', 409, 'open again: a stale version');
        self::refused(fn () => self::fees()->reopenLook($this->person(['finance']), (int) $n1['id'], (int) $n1['version']), 'role_not_allowed', 403, 'open again: Finance');
        self::refused(static fn () => self::fees()->reopenLook(self::system(), (int) $n1['id'], (int) $n1['version']), 'staff_required', 403, 'open again: a system caller');
        // a row CW has not decided since PayPal changed it (due): never closed on its old decision
        self::$db->exec('UPDATE paypal_txn SET due = 1, due_since = UTC_TIMESTAMP(6) WHERE id = ?', [(int) $u1['id']]);
        self::refused(static fn () => self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'not_business', null), 'paypal_row_due', 409, 'a due row');
        self::$db->exec('UPDATE paypal_txn SET due = 0, due_since = NULL WHERE id = ?', [(int) $u1['id']]);

        // the account's lock held (the nightly reading PayPal): busy within the short wait, nothing written
        $other = TestDb::connect();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [PaypalFees::lockName(self::$db, 'vapeandgo')]), 'another session holds the account\'s lock');
        try {
            $t = microtime(true);
            self::refused(static fn () => self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'not_business', null), 'busy', 409, 'the lock held');
            self::refused(static fn () => self::fees()->reopenLook($who, (int) $n1['id'], (int) $n1['version']), 'busy', 409, 'open again: the lock held');
            self::assertLessThan(14.0, microtime(true) - $t, 'the short wait (5 s each)');
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [PaypalFees::lockName(self::$db, 'vapeandgo')]);
        }
        $done = self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'business_cost', null);
        self::assertGreaterThan(0, $done['choice'], 'the lock free again: done');
    }

    public function testReDecisionsKeepAValidCloseAndAChangedPaymentIsFlaggedAgain(): void
    {
        $http = $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        $first = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', 'not ours');
        // a forms change (another shop's order-number pattern edited): every row due and decided again; the close stays
        $this->setting('profit.paypal_form_electrofag', '"^([0-9]{6})-[0-9]{10}$"');
        $marked = self::fees()->rematch('vapeandgo');
        self::assertGreaterThan(5, $marked, 'every decided row marked');
        self::assertSame(1, (int) self::row(self::N1)['due']);
        self::fees()->decideAll(self::system(), 'vapeandgo', null);
        self::assertSame(['not_counted', 'live', 0], [self::row(self::N1)['count_state'], self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$first['choice']]),
            (int) self::row(self::N1)['due']], 'a forms change keeps the close');
        self::assertSame([], PaypalInvariants::check(self::$db));
        // the nightly reading the same facts again: nothing changes
        $v = self::version(self::N1);
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertSame(['not_counted', $v], [self::row(self::N1)['count_state'], self::version(self::N1)]);
        // a newer version of PayPal with the same money (its update time, and an invoice now): read and decided again, the close stays
        $month = self::month();
        $month['N1'] = ['transaction_updated_date' => '2026-11-22T10:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '-353.95', null, '1312009');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        $n1 = self::row(self::N1);
        self::assertSame(['not_counted', null, 'vapeandgo', '1312009', 'live'], [$n1['count_state'], $n1['look_reason'], $n1['form_shop'], $n1['order_no'],
            self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$first['choice']])], 'the same money: still closed (its shop and number noted)');
        self::assertGreaterThan($v, (int) $n1['version']);
        self::assertSame([], PaypalInvariants::check(self::$db));

        // PayPal gives another amount: the choice void ('changed'), the row a look again with its reason
        $month['N1'] = ['transaction_updated_date' => '2026-11-23T10:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '-350.00', null, '1312009');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertSame(['look', 'sign'], [self::row(self::N1)['count_state'], self::row(self::N1)['look_reason']], 'flagged again');
        self::assertSame(['void', 'changed', null, 'system:paypal_test'], array_values((array) self::$db->one('SELECT state, void_reason, void_by, void_actor FROM paypal_txn_choice '
            . 'WHERE id = ?', [$first['choice']])));
        self::assertSame([], PaypalInvariants::check(self::$db));
        // closed again; PayPal then says it was reversed (another status): void again
        $n1 = self::row(self::N1);
        $second = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'business_cost', null);
        $month['N1'] = ['transaction_updated_date' => '2026-11-23T11:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '-350.00', null, '1312009', 'V');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertSame(['look', 'sign', 'void', 'changed'], [self::row(self::N1)['count_state'], self::row(self::N1)['look_reason'],
            self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$second['choice']]), self::$db->value('SELECT void_reason FROM paypal_txn_choice WHERE id = ?',
                [$second['choice']])]);
        // a fee appears: another money fact (and no longer closable): void
        $u1 = self::row('7A0000000000000U1');
        $third = self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'not_business', null);
        $month['U1'] = ['transaction_updated_date' => '2026-11-23T12:00:00Z'] + PaypalTx::row('7A0000000000000U1', 'T0107', '2026-11-19T10:00:00Z', '-1.00', '-0.10');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertSame(['look', 'unknown_code', 'changed'], [self::row('7A0000000000000U1')['count_state'], self::row('7A0000000000000U1')['look_reason'],
            self::$db->value('SELECT void_reason FROM paypal_txn_choice WHERE id = ?', [$third['choice']])]);

        // closed again; PayPal then gives it as money received (a sale): no longer a look, the choice void ('not_needed'), the sale counts
        $n1 = self::row(self::N1);
        $fourth = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        $month['N1'] = ['transaction_updated_date' => '2026-11-23T13:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '350.00', '-7.00', '1312009');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        $n1 = self::row(self::N1);
        self::assertSame(['counts', null, 'shop', 700], [$n1['count_state'], $n1['look_reason'], $n1['alloc_dest'], (int) $n1['alloc_pence']]);
        self::assertSame(['void', 'not_needed'], array_values((array) self::$db->one('SELECT state, void_reason FROM paypal_txn_choice WHERE id = ?', [$fourth['choice']])));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM paypal_txn_choice WHERE state = 'live'"));
        self::assertSame([], PaypalInvariants::check(self::$db));
        $this->assertDaysRebuild();
    }

    public function testCloseAndOpenAgainNeverTripTheLoopGuard(): void
    {
        $this->world();
        $who = $this->person();
        for ($i = 0; $i < 10; $i++) {
            $n1 = self::row(self::N1);
            self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', "round {$i}");
            $n1 = self::row(self::N1);
            self::fees()->reopenLook($who, (int) $n1['id'], (int) $n1['version']);
        }
        $n1 = self::row(self::N1);
        self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'business_cost', 'the last word');
        // the rows that follow it are due; one decideAll decides them (never more than 8 decisions of one row)
        self::$db->exec('UPDATE paypal_txn SET due = 1, due_since = UTC_TIMESTAMP(6) WHERE account = ?', ['vapeandgo']);
        self::assertSame(0, self::fees()->decideAll(self::system(), 'vapeandgo', null), 'decided again: nothing moves');
        self::assertSame(['not_counted', 1, 11], [self::row(self::N1)['count_state'], (int) self::$db->value("SELECT COUNT(*) FROM paypal_txn_choice WHERE state = 'live'"),
            (int) self::$db->value('SELECT COUNT(*) FROM paypal_txn_choice')]);
        self::assertSame([], PaypalInvariants::check(self::$db));
    }

    public function testTwoPeopleAtOnceAndACloseBesideADecisionLoseNothing(): void
    {
        $http = $this->world();
        $a = $this->person();
        $b = $this->person();
        $conn = TestDb::connect();
        $n1 = self::row(self::N1);
        // two people on the same page: one wins, the other is told it changed meanwhile (the version), nothing of theirs written
        self::fees()->closeLook($a, (int) $n1['id'], (int) $n1['version'], 'not_business', 'first');
        self::refused(static fn () => self::fees($conn)->closeLook($b, (int) $n1['id'], (int) $n1['version'], 'business_cost', 'second'), 'changed_meanwhile', 409,
            'the second person');
        self::assertSame(['not_business', 'first'], array_values((array) self::$db->one("SELECT choice, note FROM paypal_txn_choice WHERE state = 'live'")));
        $n1 = self::row(self::N1);
        self::fees($conn)->reopenLook($b, (int) $n1['id'], (int) $n1['version']);
        self::refused(static fn () => self::fees()->reopenLook($a, (int) $n1['id'], (int) $n1['version']), 'changed_meanwhile', 409, 'open again twice at once');

        // a decision (decideRows: no account lock, row locks only) holding the row: the close waits, then is busy, nothing written
        $n1 = self::row(self::N1);
        $conn->pdo()->beginTransaction();
        $conn->one('SELECT id FROM paypal_txn WHERE id = ? FOR UPDATE', [(int) $n1['id']]);
        try {
            self::refused(static fn () => self::fees()->closeLook($a, (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'busy', 409, 'the row held by a decision');
        } finally {
            $conn->pdo()->rollBack();
        }
        // the decision commits first and moves the row (PayPal's newer version with an invoice: its shop and number): the page's version is old
        $month = self::month();
        $month['N1'] = ['transaction_updated_date' => '2026-11-22T10:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '-353.95', null, '1312009');
        $http->set(array_values($month));
        self::fees($conn)->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertGreaterThan((int) $n1['version'], self::version(self::N1));
        self::refused(static fn () => self::fees()->closeLook($a, (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'changed_meanwhile', 409,
            'a decision moved it after the page was drawn');
        // the close commits first; then the decision (decideRows on the other connection) decides the same row: the close stays (no lost update)
        $n1 = self::row(self::N1);
        $c = self::fees()->closeLook($a, (int) $n1['id'], (int) $n1['version'], 'not_business', 'kept');
        $after = self::row(self::N1);
        $conn->exec('UPDATE paypal_txn SET due = 1, due_since = UTC_TIMESTAMP(6) WHERE id = ?', [(int) $n1['id']]);
        self::assertSame(0, self::fees($conn)->decideRows(self::system(), [(int) $n1['id']]), 'decided again: nothing moves');
        self::assertSame(['not_counted', (int) $after['version'], 0, 'live'], [self::row(self::N1)['count_state'], self::version(self::N1), (int) self::row(self::N1)['due'],
            self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$c['choice']])]);
        self::assertSame([], PaypalInvariants::check(self::$db));
    }

    public function testPp7FindsAChoiceItsRowNoLongerKeeps(): void
    {
        $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        $c = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        self::assertSame([], PaypalInvariants::check(self::$db));
        $pp7 = static fn (): array => array_values(array_filter(PaypalInvariants::check(self::$db), static fn (string $l): bool => str_starts_with($l, 'PP7')));
        // the row put back to look by hand while its choice is live
        self::$db->exec("UPDATE paypal_txn SET count_state = 'look', look_reason = 'sign' WHERE id = ?", [(int) $n1['id']]);
        self::assertNotSame([], $pp7(), 'a live choice on a look row');
        self::$db->exec("UPDATE paypal_txn SET count_state = 'not_counted', look_reason = NULL WHERE id = ?", [(int) $n1['id']]);
        self::assertSame([], $pp7());
        // its money changed under it with the row decided (not due)
        self::$db->exec('UPDATE paypal_txn SET amount_pence = amount_pence - 1 WHERE id = ?', [(int) $n1['id']]);
        self::assertNotSame([], $pp7(), 'its money is not what it was closed on');
        self::$db->exec('UPDATE paypal_txn SET amount_pence = amount_pence + 1 WHERE id = ?', [(int) $n1['id']]);
        self::assertSame([], $pp7());
        // round 1 (R8): a live choice forged on a row a person could never close (money to the bank: ignored, not counted, its own money signature)
        $i1 = self::row('7A0000000000000I1');
        self::assertSame(['ignore', 'not_counted'], [$i1['kind'], $i1['count_state']]);
        $forged = self::$db->insert("INSERT INTO paypal_txn_choice (txn_row, account, choice, look_reason_at, money_sig, state, made_by, made_actor, made_at) VALUES "
            . "(?, 'vapeandgo', 'not_business', 'unknown_code', ?, 'live', ?, ?, UTC_TIMESTAMP(6))", [(int) $i1['id'], PaypalFees::moneySig($i1), $who->staffUserId, $who->actor]);
        self::assertNotSame([], $pp7(), 'a choice its row\'s facts do not allow');
        self::$db->exec('DELETE FROM paypal_txn_choice WHERE id = ?', [$forged]);
        self::assertSame([], $pp7());
        // two live choices of one row, forced past the unique key
        $key = (string) self::$db->value("SELECT index_name AS k FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'paypal_txn_choice' "
            . "AND column_name = 'live_row'");
        self::assertSame('uq_paypal_txn_choice_live', $key);
        self::$db->pdo()->exec('ALTER TABLE paypal_txn_choice DROP INDEX ' . $key);
        try {
            self::$db->exec('INSERT INTO paypal_txn_choice (txn_row, account, choice, look_reason_at, money_sig, state, made_by, made_actor, made_at) SELECT txn_row, account, '
                . "choice, look_reason_at, money_sig, 'live', made_by, made_actor, made_at FROM paypal_txn_choice WHERE id = ?", [$c['choice']]);
            self::assertNotSame([], $pp7(), 'two live choices of one row');
        } finally {
            self::$db->exec('DELETE FROM paypal_txn_choice WHERE id <> ?', [$c['choice']]);
            self::$db->pdo()->exec('ALTER TABLE paypal_txn_choice ADD UNIQUE KEY ' . $key . ' (live_row)');
        }
        self::assertSame([], $pp7());
    }

    public function testTheMoneySignatureIsTheMoneyFactsOnly(): void
    {
        $this->world();
        $n1 = self::row(self::N1);
        $sig = PaypalFees::moneySig($n1);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $sig);
        foreach (['pp_updated_at' => '2026-12-01 10:00:00.000000', 'invoice_state' => 'order', 'invoice_shop' => 'vapeandgo', 'invoice_no' => '1312009', 'custom_state' => 'dropped',
            'count_state' => 'not_counted', 'look_reason' => null, 'version' => 99, 'day' => '2026-11-21', 'initiated_at' => '2026-11-21 10:00:00.000000'] as $k => $v) {
            self::assertSame($sig, PaypalFees::moneySig([$k => $v] + $n1), "{$k}: not a money fact");
        }
        foreach (['event_code' => 'T0005', 'status' => 'V', 'currency' => 'EUR', 'amount_pence' => -35394, 'fee_currency' => 'GBP', 'fee_pence' => -1, 'ref_txn_id' => 'OTHER1',
            'ref_type' => 'SUB'] as $k => $v) {
            self::assertNotSame($sig, PaypalFees::moneySig([$k => $v] + $n1), "{$k}: a money fact");
        }
        self::assertSame($sig, PaypalFees::moneySig(['amount_pence' => '-35395', 'fee_pence' => '0'] + $n1), 'numbers as the database gives them');
    }

    /** Round 1, R1 (Codex 1): a person's click never decides NEW PayPal facts: open again refuses a due row, as close does. */
    public function testOpenAgainNeverDecidesNewPaypalFacts(): void
    {
        $http = $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        $c = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        $profit = $this->profit();
        // a run stores PayPal's corrected payment (money received now, with a £7 fee) and stops before deciding it (its time ran out)
        $month = self::month();
        $month['N1'] = ['transaction_updated_date' => '2026-11-22T10:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '350.00', '-7.00', '1312009');
        $http->set(array_values($month));
        $stopping = new PaypalFees(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::PP_NOW, new \DateTimeZone('UTC')), null, PaypalFees::CHUNK,
            -30.0, 0.0);
        try {
            $stopping->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly', microtime(true) - 1);
            self::fail('the run stops before its decisions');
        } catch (CwException $e) {
            self::assertSame('paypal_deadline', $e->errorCode);
        }
        $n1 = self::row(self::N1);
        self::assertSame([1, 35000, -700, 'not_counted'], [(int) $n1['due'], (int) $n1['amount_pence'], (int) $n1['fee_pence'], $n1['count_state']], 'stored, not decided');
        self::refused(static fn () => self::fees()->reopenLook($who, (int) $n1['id'], (int) $n1['version']), 'paypal_row_due', 409, 'open again on a row of new facts');
        self::assertSame($profit, $this->profit(), 'no money moved');
        // the job decides it: the choice void (no longer a look), the sale's fee counts
        self::fees()->decideAll(self::system(), 'vapeandgo', null);
        self::assertSame(['counts', 700], [self::row(self::N1)['count_state'], (int) self::row(self::N1)['alloc_pence']]);
        self::assertSame(['void', 'not_needed', null], array_values((array) self::$db->one('SELECT state, void_reason, void_by FROM paypal_txn_choice WHERE id = ?',
            [$c['choice']])));
        self::assertSame([], PaypalInvariants::check(self::$db));
    }

    /**
     * Round 1, R2 (Codex 2): PayPal giving a closed payment again with other facts at the same update time (two reads disagree: pp_conflict) flags
     * it again, also for an unknown code (whose look reason comes before pp_conflict: the reason and the money CW keeps did not change).
     */
    public function testAConflictingSecondReadOfAClosedPaymentFlagsItAgain(): void
    {
        $http = $this->world();
        $who = $this->person();
        $u1 = self::row('7A0000000000000U1');
        $cu = self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'not_business', null);
        $n1 = self::row(self::N1);
        $cn = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'business_cost', null);
        $month = self::month();
        $month['U1'] = PaypalTx::row('7A0000000000000U1', 'T0107', '2026-11-19T10:00:00Z', '-1.00', '-0.10');
        $month['N1'] = PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '-353.95', '-0.10');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        $u1 = self::row('7A0000000000000U1');
        self::assertSame([1, 0], [(int) $u1['pp_conflict'], (int) $u1['fee_pence']], 'the facts CW had kept, the row in doubt');
        self::assertSame(['look', 'unknown_code'], [$u1['count_state'], $u1['look_reason']]);
        self::assertFalse(PaypalFees::closable($u1), 'a row in doubt is no row a person closes');
        self::assertSame(['void', 'changed'], array_values((array) self::$db->one('SELECT state, void_reason FROM paypal_txn_choice WHERE id = ?', [$cu['choice']])),
            'an unknown code: flagged again');
        self::assertSame(['look', 'pp_conflict', 'void', 'changed'], [self::row(self::N1)['count_state'], self::row(self::N1)['look_reason'],
            self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$cn['choice']]), self::$db->value('SELECT void_reason FROM paypal_txn_choice WHERE id = ?',
                [$cn['choice']])], 'a sale\'s code: flagged again');
        self::assertSame([], PaypalInvariants::check(self::$db));
    }

    /**
     * Round 1, R6 (Codex 6, tester F3): a code rollback and forward again. The release before decides a closed row as a look again (its version
     * moved, the choice, in a table it never reads, still live). The next nightly heals it (rematch() marks such a row due, the decision applies
     * the choice again); a press of Close before that never hits the unique key: the row is decided again now and the page is told to look again.
     */
    public function testARowAReleaseBeforeLeftAsALookWithItsChoiceHealsItself(): void
    {
        $http = $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        $c = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', 'kept');
        $back = static function () use ($n1): void {
            self::$db->exec("UPDATE paypal_txn SET count_state = 'look', look_reason = 'sign', version = version + 1 WHERE id = ?", [(int) $n1['id']]);
        };
        $pp7 = static fn (): array => array_values(array_filter(PaypalInvariants::check(self::$db), static fn (string $l): bool => str_starts_with($l, 'PP7')));
        $back();
        self::assertNotSame([], $pp7(), 'the release before left it a look with a live choice');
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertSame(['not_counted', 0, 'live'], [self::row(self::N1)['count_state'], (int) self::row(self::N1)['due'],
            self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$c['choice']])], 'the next nightly heals it');
        self::assertSame([], $pp7());
        // again, and a press of Close on it before the nightly: no database error; decided again now, the page told to look again
        $back();
        $row = self::row(self::N1);
        try {
            self::fees()->closeLook($who, (int) $row['id'], (int) $row['version'], 'business_cost', 'second press');
            self::fail('told to look again');
        } catch (CwException $e) {
            self::assertSame(['changed_meanwhile', 409, 'already_closed'], [$e->errorCode, $e->httpStatus, $e->detail['why'] ?? null], 'round 1b, N2: closed before');
        }
        self::assertSame(['not_counted', 1, 'not_business'], [self::row(self::N1)['count_state'], (int) self::$db->value("SELECT COUNT(*) FROM paypal_txn_choice WHERE state = 'live'"),
            self::$db->value("SELECT choice FROM paypal_txn_choice WHERE state = 'live'")], 'closed, its one choice the first one');
        self::assertSame([], $pp7());
    }

    /**
     * Round 1, R10 (tester F1): only a row the page lists may be closed (a hand-made POST): never one of an account whose PayPal fees are switched
     * off, never one from before the alert's first day (the page's "older" line). A close made stays valid when that day moves later.
     */
    public function testOnlyARowThePageListsCanBeClosed(): void
    {
        $this->world();
        $who = $this->person();
        $o1 = self::row('7A0000000000000O1');
        self::assertTrue(PaypalFees::closable($o1), 'closable by its facts');
        self::refused(static fn () => self::fees()->closeLook($who, (int) $o1['id'], (int) $o1['version'], 'not_business', null), 'paypal_not_closable', 409,
            'a row from before the first fee day');
        $n1 = self::row(self::N1);
        $this->setting('profit.paypal_from_vapeandgo', '""');
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null), 'paypal_not_closable', 409,
            'an account whose PayPal fees are switched off');
        $this->setting('profit.paypal_from_vapeandgo', '"2026-11-01"');
        $c = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        $this->setting('profit.paypal_from_vapeandgo', '"2026-11-21"');
        self::$db->exec('UPDATE paypal_txn SET due = 1, due_since = UTC_TIMESTAMP(6) WHERE id = ?', [(int) $n1['id']]);
        self::fees()->decideAll(self::system(), 'vapeandgo', null);
        self::assertSame(['not_counted', 'live'], [self::row(self::N1)['count_state'], self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$c['choice']])],
            'the first day moved after the close: the close stands');
    }

    /** Round 1, R11 (tester F4): an account that names no shop CW holds is refused in words, never a PHP error (the job's own decisions too). */
    public function testAnAccountThatNamesNoShopIsRefusedInWords(): void
    {
        $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        $n1 = self::row(self::N1);
        $u1 = self::row('7A0000000000000U1');
        $this->setting('profit.paypal_shops_vapeandgo', '"hayati"');
        $this->setting('profit.paypal_main_vapeandgo', '"hayati"');
        self::assertSame([], PaypalFees::accountShops(self::$db, 'vapeandgo'));
        self::refused(static fn () => self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'not_business', null), 'paypal_no_shops', 409, 'close');
        self::refused(static fn () => self::fees()->reopenLook($who, (int) $n1['id'], (int) $n1['version']), 'paypal_no_shops', 409, 'open again');
        self::$db->exec('UPDATE paypal_txn SET due = 1, due_since = UTC_TIMESTAMP(6) WHERE id = ?', [(int) $u1['id']]);
        try {
            self::fees()->decideRows(self::system(), [(int) $u1['id']]);
            self::fail('refused');
        } catch (CwException $e) {
            self::assertSame('paypal_no_shops', $e->errorCode);
        }
        self::$db->exec('UPDATE paypal_txn SET due = 0, due_since = NULL WHERE id = ?', [(int) $u1['id']]);
    }

    /**
     * Round 1b, N3 (replaces round 1's R13 refusals): the note is CLEANED, never refused for its characters: every format or direction character
     * removed, every control character one space, then trimmed of every kind of space; only more than 200 characters after cleaning is refused;
     * text that is not valid UTF-8 still is.
     */
    public function testTheNoteIsCleanedNeverRefusedForItsCharacters(): void
    {
        self::assertNull(PaypalFees::choiceNote("\u{00A0}\u{00A0}"), 'only no-break spaces: no note');
        self::assertSame('office chairs', PaypalFees::choiceNote("\u{2003} office chairs\u{00A0}\u{3000}"));
        foreach (["ab\u{00AD}c" => 'abc', "\u{202E}abc" => 'abc', "ab\u{200B}c" => 'abc', "\u{FEFF}abc" => 'abc', "\u{2066}x\u{2069}" => 'x', "a tab\there" => 'a tab here',
            "line one\nline two" => 'line one line two', "a nul\0" => 'a nul', "an escape \e[31m" => 'an escape  [31m', "a delete \x7f" => 'a delete', "\t\n" => null] as $note => $want) {
            self::assertSame($want, PaypalFees::choiceNote($note), json_encode($note));
        }
        self::assertSame(200, mb_strlen((string) PaypalFees::choiceNote(str_repeat('x', 200) . "\u{00AD}\u{200B}")), 'format characters do not count');
        foreach ([str_repeat('x', 201) => 'long', "x\t" . str_repeat('y', 199) => 'long', "bad \xC3\x28 bytes" => 'encoding'] as $note => $why) {
            try {
                PaypalFees::choiceNote($note);
                self::fail("{$why}: refused");
            } catch (CwException $e) {
                self::assertSame(['paypal_bad_note', 422, $why], [$e->errorCode, $e->httpStatus, $e->detail['why'] ?? null], $why);
            }
        }
    }

    /** Round 1, R15: the daily message says where the payments out with no fee can be closed; the words of the reasons are plain. */
    public function testTheWordsSayWhereToCloseAPayment(): void
    {
        $line = \CW\Ui\Words::say('ALERT', 'paypal_needs_look', 'Vape and Go', '7', 'x', '2026-11-20');
        self::assertStringContainsString('7 PayPal rows that need a look', $line);
        self::assertStringContainsString('Open Profit › PayPal to look at: payments out with no fee can be closed there.', $line);
        self::assertSame('money went the opposite way to what this type of payment should do', \CW\Ui\Words::PAYPAL_LOOK['sign']);
        self::assertSame('a type of PayPal entry CW does not know yet', \CW\Ui\Words::PAYPAL_LOOK['unknown_code'], 'round 1b, N3: type, never kind');
        foreach ([...array_values(\CW\Ui\Words::PAYPAL_LOOK), ...array_values(array_filter(\CW\Ui\Words::PROFIT, static fn (string $k): bool => str_starts_with($k, 'pp_'),
            ARRAY_FILTER_USE_KEY)), \CW\Ui\Words::MENU_HELP['profit_paypal'], ...\CW\Ui\Words::PAGE_INTRO['profit_paypal']] as $text) {
            self::assertDoesNotMatchRegularExpression('/\bkinds?\b/i', $text, 'type, never kind');
        }
        self::assertStringContainsString('CW cannot match that refund to PayPal (its fee is counted)', \CW\Ui\Words::PAYPAL_LOOK['refund_not_on_paypal']);
    }

    /**
     * The final review, row 1 (High): A PERSON'S CLICK NEVER MOVES MONEY. A release before this one (it never reads the choices) counted a £7 fee on
     * a closed payment PayPal corrected to a sale, then the shop's first fee day moved past it: Open again and Close (whose second decision after
     * the live choice is found would decide it) are refused, nothing written, the profit unchanged; the job's next run decides it (the choice void).
     */
    public function testAPersonsClickNeverMovesMoney(): void
    {
        $http = $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        $c = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        // the release before: the choice unseen, PayPal's correction read and decided (the fee counts on the shop's line), the choice live again
        self::$db->exec("UPDATE paypal_txn_choice SET state = 'void', void_reason = 'changed', void_actor = 'system:test', void_at = UTC_TIMESTAMP(6) WHERE id = ?", [$c['choice']]);
        $month = self::month();
        $month['N1'] = ['transaction_updated_date' => '2026-11-22T10:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '350.00', '-7.00', '1312009');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::$db->exec("UPDATE paypal_txn_choice SET state = 'live', void_reason = NULL, void_actor = NULL, void_at = NULL WHERE id = ?", [$c['choice']]);
        $n1 = self::row(self::N1);
        self::assertSame(['counts', 'shop', 700, 0], [$n1['count_state'], $n1['alloc_dest'], (int) $n1['alloc_pence'], (int) $n1['due']], 'the fee counted, the choice live');
        // the shop's first fee day moves past it (deciding the row again now would take the £7 out of the profit)
        $this->setting('profit.paypal_from_vapeandgo', '"2026-11-21"');
        $profit = $this->profit();
        self::refused(static fn () => self::fees()->reopenLook($who, (int) $n1['id'], (int) $n1['version']), 'paypal_row_due', 409, 'open again on a row with money');
        self::refused(static fn () => self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'business_cost', null), 'paypal_row_due', 409,
            'close (its second decision) on a row with money');
        self::assertSame($profit, $this->profit(), 'no money moved by a click');
        // the job's next run decides it: no longer a look, the choice void
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertSame(['void', 'not_needed'], array_values((array) self::$db->one('SELECT state, void_reason FROM paypal_txn_choice WHERE id = ?', [$c['choice']])));
        self::assertSame([], PaypalInvariants::check(self::$db));
    }

    /**
     * The final review, row 2: every run re-checks every live choice through the one decision path (rematch() marks every row with one). A release
     * before this one decided a closed payment as a denied sale (not counted, the choice still live): the next run makes the choice void. Closing
     * and deciding again never hit the loop guard.
     */
    public function testEveryRunRechecksEveryLiveChoice(): void
    {
        $http = $this->world();
        $who = $this->person();
        $n1 = self::row(self::N1);
        $c = self::fees()->closeLook($who, (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        $u1 = self::row('7A0000000000000U1');
        $cu = self::fees()->closeLook($who, (int) $u1['id'], (int) $u1['version'], 'business_cost', null);
        self::$db->exec("UPDATE paypal_txn_choice SET state = 'void', void_reason = 'changed', void_actor = 'system:test', void_at = UTC_TIMESTAMP(6) WHERE id = ?", [$c['choice']]);
        $month = self::month();
        $month['N1'] = ['transaction_updated_date' => '2026-11-22T10:00:00Z'] + PaypalTx::row(self::N1, 'T0006', '2026-11-20T22:09:11Z', '353.95', null, null, 'D');
        $http->set(array_values($month));
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::$db->exec("UPDATE paypal_txn_choice SET state = 'live', void_reason = NULL, void_actor = NULL, void_at = NULL WHERE id = ?", [$c['choice']]);
        self::assertSame(['not_counted', 'D', 0], [self::row(self::N1)['count_state'], self::row(self::N1)['status'], (int) self::row(self::N1)['due']]);
        self::assertNotSame([], array_values(array_filter(PaypalInvariants::check(self::$db), static fn (string $l): bool => str_starts_with($l, 'PP7'))), 'a stale choice');
        self::fees()->run(self::system(), self::api($http), '2026-11-18', '2026-11-24', 'nightly');
        self::assertSame(['void', 'not_needed'], array_values((array) self::$db->one('SELECT state, void_reason FROM paypal_txn_choice WHERE id = ?', [$c['choice']])),
            'the next run made it void');
        self::assertSame('live', self::$db->value('SELECT state FROM paypal_txn_choice WHERE id = ?', [$cu['choice']]), 'a choice that still holds stands');
        self::assertSame(0, self::fees()->decideAll(self::system(), 'vapeandgo', null), 'decided again: nothing moves, no loop');
        self::assertSame([], PaypalInvariants::check(self::$db));
    }

    /** The final review, row 15: the SQL form of the one rule (the page lists the rows a person can close first) says what closable() says, row by row. */
    public function testTheClosableRuleInSqlIsTheSameRule(): void
    {
        $this->world();
        self::assertStringContainsString("look_reason IN ('" . implode("', '", PaypalFees::CLOSABLE) . "')", PaypalFees::CLOSABLE_SQL);
        foreach (self::$db->all('SELECT t.*, (' . PaypalFees::CLOSABLE_SQL . ') AS by_sql FROM paypal_txn t ORDER BY id') as $r) {
            self::assertSame(PaypalFees::closable($r), (bool) $r['by_sql'], (string) $r['txn_id']);
        }
        self::$db->exec("UPDATE paypal_txn SET pp_conflict = 1 WHERE txn_id = ?", [self::N1]);
        $r = self::$db->one('SELECT t.*, (' . PaypalFees::CLOSABLE_SQL . ') AS by_sql FROM paypal_txn t WHERE txn_id = ?', [self::N1]) ?? [];
        self::assertSame([false, false], [PaypalFees::closable($r), (bool) $r['by_sql']]);
        self::$db->exec("UPDATE paypal_txn SET pp_conflict = 0 WHERE txn_id = ?", [self::N1]);
    }

    public function testStatusSaysClosedByAPerson(): void
    {
        $this->world();
        $n1 = self::row(self::N1);
        self::fees()->closeLook($this->person(), (int) $n1['id'], (int) $n1['version'], 'not_business', null);
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/paypal_fees.php", '--db=' . TestDb::name(), '--admin', '--account=vapeandgo', '--status'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($p), $err);
        self::assertStringContainsString('closed by a person: 1', $out);
        self::assertStringContainsString('needs a look: 7', $out, 'the closed row is not a look (O1 of 31 Oct is)');
    }
}
