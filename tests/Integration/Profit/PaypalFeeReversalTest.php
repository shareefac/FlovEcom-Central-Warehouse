<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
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

/**
 * CW-1274: PayPal's "fee reversal" (T1108: a dispute or chargeback fee given back, e.g. +GBP 14.00 after a dispute was won, 16 Dec 2026,
 * Electrofag order 3732) is a fee like the one it gives back: its money counts, as money back, on its order on its own day, or on the shop's
 * "not on an order" line when CW holds no such order - never left as "needs a look". A row CW stored as an unknown code before this release
 * is decided again when PayPal's window is read again (the go-live kit reads its day again). Made-up rows from a fake PayPal (no network).
 */
final class PaypalFeeReversalTest extends StockTestCase
{
    private const KEY = ['client_id' => 'AclientIDmadeUp0123456789', 'client_secret' => 'EsecretMadeUp0123456789xyz', 'api_base' => 'https://api-m.paypal.com',
        'shop' => 'vapeandgo', 'account' => 'vapeandgo', 'merchant_id' => 'TESTACCOUNT'];
    private const PP_NOW = '2026-11-25 05:20:00';

    /** @var array<string, string> */
    private array $settingsBefore = [];

    protected function tearDown(): void
    {
        foreach ($this->settingsBefore as $k => $v) {
            self::$db->exec('UPDATE app_setting SET value_json = ? WHERE setting_key = ?', [$v, $k]);
        }
        parent::tearDown();
    }

    public function testAFeeGivenBackCountsOnItsOrderOnItsOwnDay(): void
    {
        $ch = $this->shop();
        $http = new FakePaypalHttp([
            PaypalTx::row('7A0000000000000F1', 'T0114', '2026-11-07T12:06:00Z', '-14.00', null, '1312002'),
            PaypalTx::row('7A0000000000000F2', 'T1108', '2026-11-20T16:19:00Z', '14.00', null, '1312002', 'S', ['paypal_reference_id' => '7A0000000000000F1']),
        ]);
        self::fees()->run(self::system(), self::api($http), '2026-10-31', '2026-11-24', 'backfill');
        self::assertSame(['fee', 'counts', 'order', 'order', '1002', '2026-11-07', 1400], self::where('7A0000000000000F1|T0114'), 'the dispute fee');
        self::assertSame(['fee', 'counts', 'order', 'order', '1002', '2026-11-20', -1400], self::where('7A0000000000000F2|T1108'), 'the fee given back');
        self::assertNull(self::rows()['7A0000000000000F2|T1108']['look_reason']);
        self::assertSame(['2026-11-07|fee_cost' => 1400, '2026-11-20|fee_cost' => -1400], self::days($ch));
        $o = (new ProfitViews(self::$db))->order($ch, '1002');
        self::assertSame([['T0114', '2026-11-07', 1400], ['T1108', '2026-11-20', -1400]],
            array_map(static fn (array $l): array => [$l['code'], $l['counts_on'], $l['pence']], $o['paypal']));
        self::assertSame([], PaypalInvariants::check(self::$db));
        self::assertDaysRebuild($ch);
    }

    public function testAFeeGivenBackOfAnOrderCwDoesNotHoldGoesOnTheShopsLine(): void
    {
        $ch = $this->shop();
        // as on 16 Dec 2026: the order is older than CW's orders, so neither the dispute's money given back (T1202) nor its fee given back is on
        // an order: both are money back on the shop's "not on an order" line of their day
        $http = new FakePaypalHttp([
            PaypalTx::row('7B0000000000000C1', 'T1202', '2026-11-16T16:19:00Z', '55.00', null, '1312999'),
            PaypalTx::row('7B0000000000000F1', 'T1108', '2026-11-16T16:19:30Z', '14.00', null, '1312999', 'S', ['paypal_reference_id' => '7B00000000000OLD']),
        ]);
        self::fees()->run(self::system(), self::api($http), '2026-10-31', '2026-11-24', 'backfill');
        self::assertSame(['chargeback', 'counts', 'no_order', 'shop', null, '2026-11-16', -5500], self::where('7B0000000000000C1|T1202'));
        self::assertSame(['fee', 'counts', 'no_order', 'shop', null, '2026-11-16', -1400], self::where('7B0000000000000F1|T1108'));
        self::assertSame(['2026-11-16|fee_other' => -6900], self::days($ch));
        self::assertSame([], PaypalInvariants::check(self::$db));
        self::assertDaysRebuild($ch);
    }

    public function testARowStoredAsUnknownBeforeThisReleaseIsDecidedAgainWhenItsDayIsReadAgain(): void
    {
        $ch = $this->shop();
        // the state row 13400 is in on live (Codex review of CW-1274): read while its code was unknown - an unknown code, waiting for a look,
        // counting nothing. Made by CW's own reading (a code CW still does not know), then given the code it has on live.
        $legacy = PaypalTx::row('7C0000000000000F1', 'T0107', '2026-11-16T16:19:00Z', '14.00', null, '1312002');
        self::fees()->run(self::system(), self::api(new FakePaypalHttp([$legacy])), '2026-10-31', '2026-11-24', 'backfill');
        self::assertSame(['unknown', 'look', null, null, null, null, 0], self::where('7C0000000000000F1|T0107'));
        self::$db->exec("UPDATE paypal_txn SET event_code = 'T1108' WHERE txn_id = '7C0000000000000F1'");
        self::assertSame([], self::days($ch), 'nothing counted');
        // the nightly check does not call it wrong: it counts nothing and the health alert shows it (needs a look) until its day is read again
        self::assertSame([], PaypalInvariants::check(self::$db));
        // the go-live kit reads its day again: a change, decided by the rules of now, counted on its order: GBP 14.00 back on the order's day
        $hist = (int) self::$db->value('SELECT MAX(h.version) FROM paypal_txn_history h JOIN paypal_txn t ON t.id = h.txn_row WHERE t.txn_id = ?', ['7C0000000000000F1']);
        $r = self::fees()->run(self::system(), self::api(new FakePaypalHttp([['transaction_event_code' => 'T1108'] + $legacy])), '2026-11-16', '2026-11-16', 'backfill');
        self::assertSame([0, 1], [$r['new'], $r['changed']]);
        self::assertSame(['fee', 'counts', 'order', 'order', '1002', '2026-11-16', -1400], self::where('7C0000000000000F1|T1108'));
        self::assertNull(self::rows()['7C0000000000000F1|T1108']['look_reason']);
        self::assertSame(['changed', 'allocated'], array_map('strval', self::$db->column('SELECT h.what FROM paypal_txn_history h JOIN paypal_txn t '
            . 'ON t.id = h.txn_row WHERE t.txn_id = ? AND h.version > ? ORDER BY h.version', ['7C0000000000000F1', $hist])));
        self::assertSame(['2026-11-16|fee_cost' => -1400], self::days($ch));
        self::assertSame([], PaypalInvariants::check(self::$db));
        self::assertDaysRebuild($ch);
    }

    public function testARowThatCountsIsStillCheckedAgainstTheRules(): void
    {
        $this->shop();
        $http = new FakePaypalHttp([PaypalTx::row('7D0000000000000F1', 'T1108', '2026-11-16T16:19:00Z', '14.00', null, '1312002')]);
        self::fees()->run(self::system(), self::api($http), '2026-10-31', '2026-11-24', 'backfill');
        // counted, but stored as an unknown code costing nothing: the nightly check reports it (the CW-1274 exception is for rows counting nothing)
        self::$db->exec("UPDATE paypal_txn SET kind = 'unknown', cost_pence = 0 WHERE txn_id = '7D0000000000000F1'");
        $pp3 = array_values(array_filter(PaypalInvariants::check(self::$db), static fn (string $v): bool => str_starts_with($v, 'PP3 ')));
        self::assertCount(1, $pp3);
        self::assertStringContainsString('stored as unknown costing 0p, its rules say fee costing -1400p', $pp3[0]);
        // put back as CW stored it (the class's after-test check wants every rule to hold)
        self::$db->exec("UPDATE paypal_txn SET kind = 'fee', cost_pence = -1400 WHERE txn_id = '7D0000000000000F1'");
        self::assertSame([], PaypalInvariants::check(self::$db));
    }

    public function testAKnownCodeStoredAsUnknownIsStillReported(): void
    {
        $this->shop();
        // a dispute fee (T0114: known from the start) stored as an unknown code waiting for a look: its cost would be left out - reported
        // (the CW-1274 exception is only for the codes CW learned later; Codex re-read)
        $http = new FakePaypalHttp([PaypalTx::row('7E0000000000000F1', 'T0107', '2026-11-16T16:19:00Z', '-14.00', null, '1312002')]);
        self::fees()->run(self::system(), self::api($http), '2026-10-31', '2026-11-24', 'backfill');
        self::$db->exec("UPDATE paypal_txn SET event_code = 'T0114' WHERE txn_id = '7E0000000000000F1'");
        $pp3 = array_values(array_filter(PaypalInvariants::check(self::$db), static fn (string $v): bool => str_starts_with($v, 'PP3 ')));
        self::assertCount(1, $pp3);
        self::assertStringContainsString('(T0114): stored as unknown costing 0p, its rules say fee costing 1400p', $pp3[0]);
        // put back (the class's after-test check)
        self::$db->exec("UPDATE paypal_txn SET event_code = 'T0107' WHERE txn_id = '7E0000000000000F1'");
    }

    /** Vape and Go's PayPal switched on from 1 Nov, with order 1002 (number 1312002) paid on 4 Nov. */
    private function shop(): int
    {
        $this->setting('profit.paypal_from_vapeandgo', '"2026-11-01"');
        $this->setting('profit.paypal_merchant_vapeandgo', '"TESTACCOUNT"');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        (new OrderSnapshots(self::$db))->store($ch, '1002', ['v' => 1, 'version' => 1, 'order_no' => '1312002', 'status' => 'completed',
            'placed_at' => '2026-11-01T09:00:00Z', 'paid_at' => '2026-11-04T09:00:00Z', 'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => '8001002', 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => '5', 'method' => 'DPD', 'charged_inc' => 499, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1699, 'parcels' => []],
            'api');
        return $ch;
    }

    private function setting(string $key, string $json): void
    {
        $this->settingsBefore[$key] ??= (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
        self::$db->exec('UPDATE app_setting SET value_json = ? WHERE setting_key = ?', [$json, $key]);
    }

    private static function fees(): PaypalFees
    {
        return new PaypalFees(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::PP_NOW, new \DateTimeZone('UTC')));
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

    /** @return array<string, array<string, mixed>> the rows by PayPal id and code */
    private static function rows(): array
    {
        $out = [];
        foreach (self::$db->all('SELECT * FROM paypal_txn ORDER BY id') as $r) {
            $out[$r['txn_id'] . '|' . $r['event_code']] = $r;
        }
        return $out;
    }

    /** @return list<mixed> kind, count state, match, where it counts, its order, its day, its pence */
    private static function where(string $key): array
    {
        $r = self::rows()[$key];
        return [$r['kind'], $r['count_state'], $r['match_state'], $r['alloc_dest'], $r['alloc_order_ref'], $r['alloc_day'], (int) $r['alloc_pence']];
    }

    /** @return array<string, int> "day|field" => pence: the PayPal figures kept on the store's days (zeros left out) */
    private static function days(int $ch): array
    {
        $out = [];
        foreach (self::$db->all('SELECT day, fee_cost, fee_other FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch]) as $r) {
            foreach (['fee_cost', 'fee_other'] as $f) {
                if ((int) $r[$f] !== 0) {
                    $out[$r['day'] . '|' . $f] = (int) $r[$f];
                }
            }
        }
        return $out;
    }

    private static function assertDaysRebuild(int $ch): void
    {
        for ($d = '2026-10-25'; $d <= '2026-11-30'; $d = (new \DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
            $diff = array_values(array_filter(ProfitDays::differences(self::$db, $ch, $d), static fn (string $l): bool => !str_contains($l, 'row of zeros')));
            self::assertSame([], $diff, "day {$d}: the kept figures are what a rebuild works out");
        }
    }
}
