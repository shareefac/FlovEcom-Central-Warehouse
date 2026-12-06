<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\CwException;
use CW\Idempotency;
use CW\Profit\LabelDestinations;
use CW\Profit\MoneyFees;
use CW\Profit\OrderSnapshots;
use CW\Profit\SnapshotBody;
use PHPUnit\Framework\TestCase;

/**
 * CW-1230 (docs/decisions.md MC3, MC4, MC10; DESIGN D3, D7): a money channel's snapshot body (an orders_only WooCommerce shop with its money switch
 * on) has its own shapes (variant_id = a CW item code, parcel_ref = wpa:<digits>, the optional payment_fee_pence), checked only for such a
 * channel; a website's body is parsed exactly as before: a real-shaped Vape and Go body gives the SAME normalised body and hash as the base
 * release 059e5310 did (the two hashes below were printed by the base's own SnapshotBody on this very body, 6 Dec 2026), payment_fee_pence never
 * kept. No database: made-up numbers only.
 */
final class MoneySnapshotBodyTest extends TestCase
{
    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-20 00:00:00', new \DateTimeZone('UTC'));
    }

    /** @return array<string, mixed> a real-shaped Vape and Go body: every kind of line, both parcel kinds, a discounts list, two fields CW does not keep */
    private static function vpgBody(): array
    {
        return ['v' => 1, 'version' => 1567469001, 'order_no' => '1567469', 'status' => 'completed', 'placed_at' => '2026-11-19T09:59:00Z', 'paid_at' => '2026-11-19T10:00:00Z',
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null,
            'lines' => [
                ['line_id' => '8812345', 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1299, 'discount_inc' => 200, 'cancelled' => false, 'refund_inc' => 0, 'free' => false],
                ['line_id' => '8812346', 'variant_id' => '40124', 'qty' => 1, 'price_inc' => 500, 'discount_inc' => -2, 'cancelled' => true, 'refund_inc' => 498, 'free' => false,
                    'reason' => 'damaged'],
                ['line_id' => '8812347', 'variant_id' => '0', 'qty' => 1, 'price_inc' => 0, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => true],
                ['line_id' => '8812348', 'variant_id' => 40125, 'qty' => 1, 'price_inc' => 349, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false,
                    'replaces' => ['8812346'], 'reason' => 'not_on_shelf'],
            ],
            'delivery' => ['method_id' => 12, 'method' => 'Royal Mail Tracked 48 (2-4 Working Days)', 'charged_inc' => 399, 'refund_inc' => 0],
            'order_refund_inc' => 100, 'grand_inc' => 2047,
            'parcels' => [
                ['parcel_ref' => 'odl:991', 'tracking_no' => 'jv 0000 0001 2gb', 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV',
                    'service' => 'Royal Mail Tracked 48 (2-4 Working Days)', 'status' => 'Generated', 'label_at' => '2026-11-19T12:00:00Z', 'shipped_at' => null, 'manual' => false,
                    'partial' => false],
                ['parcel_ref' => 'orl:17', 'tracking_no' => '15501234567890', 'carrier' => 'dpd', 'service_code' => 12, 'service' => 'DPD', 'status' => 'dispatched',
                    'label_at' => '2026-11-19T13:00:00+00:00', 'shipped_at' => '2026-11-19T15:00:00Z', 'manual' => false, 'partial' => true],
            ],
            'discounts' => [['kind' => 'coupon', 'code' => 'SAVE10', 'amount_inc' => 100, 'refunded' => false], ['kind' => 'points', 'points' => 500, 'amount_inc' => 100,
                'refunded' => false]],
            'discounts_as_of' => '2026-11-19T10:00:01.123Z',
            'payment_fee_pence' => 77, 'unknown_field' => 'x'];
    }

    /** @return array<string, mixed> a Hayati-shaped money body (made-up): 3 units of one Woo line, a pack line U=2, a multibuy spread, a refund */
    public static function hayatiBody(array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1, 'order_no' => '5001', 'status' => 'completed', 'placed_at' => '2026-11-09T08:00:00Z', 'paid_at' => '2026-11-09T08:01:00Z',
            'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [
                ['line_id' => '101001', 'variant_id' => 'CW-000101', 'qty' => 1, 'price_inc' => 500, 'discount_inc' => 66, 'cancelled' => false, 'refund_inc' => 0, 'free' => false],
                ['line_id' => '101002', 'variant_id' => 'CW-000101', 'qty' => 1, 'price_inc' => 500, 'discount_inc' => 65, 'cancelled' => false, 'refund_inc' => 0, 'free' => false],
                ['line_id' => '101003', 'variant_id' => 'CW-000101', 'qty' => 1, 'price_inc' => 500, 'discount_inc' => 65, 'cancelled' => false, 'refund_inc' => 435, 'free' => false],
                ['line_id' => '102001', 'variant_id' => 'CW-000102', 'qty' => 1, 'price_inc' => 400, 'discount_inc' => 52, 'cancelled' => false, 'refund_inc' => 0, 'free' => false],
                ['line_id' => '102002', 'variant_id' => 'CW-000102', 'qty' => 1, 'price_inc' => 400, 'discount_inc' => 52, 'cancelled' => false, 'refund_inc' => 0, 'free' => false],
            ],
            'delivery' => ['method_id' => null, 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 399, 'refund_inc' => 0],
            'order_refund_inc' => 0, 'grand_inc' => 2399, 'parcels' => [], 'payment_fee_pence' => 101];
    }

    public function testARealShapedWebsiteBodyIsNormalisedAndHashedExactlyAsTheBaseRelease(): void
    {
        $n = SnapshotBody::parse(self::vpgBody(), self::now());
        self::assertSame('e64486fb7e4b80cae98eb7c3b4d65106806127671f283590857cfdcf82ef330d', SnapshotBody::hash($n), 'the hash the base release gives');
        self::assertSame('fd0b6c12f82cea554b5f13c318d8504845bb04c6806e725eda12e7bc799c6716', hash('sha256', Idempotency::canonicalJson($n)), 'the whole normalised body too');
        self::assertArrayNotHasKey('payment_fee_pence', $n, 'a website\'s body never keeps the field');
        self::assertSame($n, SnapshotBody::parse(self::vpgBody(), self::now(), false), 'false is the default');
        // a website's body with a money shape is refused as before
        foreach ([['lines', 0, 'variant_id', 'CW-000101', 'lines[0].variant_id'], ['parcels', 0, 'parcel_ref', 'wpa:1', 'parcels[0].parcel_ref']] as [$list, $i, $k, $v, $field]) {
            $b = self::vpgBody();
            $b[$list][$i][$k] = $v;
            self::assertSame($field, self::refusedField(static fn () => SnapshotBody::parse($b, self::now())));
        }
    }

    public function testAMoneyBodyTakesItsOwnShapesAndKeepsThePaymentFee(): void
    {
        $n = SnapshotBody::parse(self::hayatiBody(), self::now(), true);
        self::assertSame(['CW-000101', 'CW-000101', 'CW-000101', 'CW-000102', 'CW-000102'], array_column($n['lines'], 'variant_id'));
        self::assertSame(101, $n['payment_fee_pence']);
        self::assertSame('paypal', $n['gateway']);
        // absent or null: not known, no key (CW estimates it from a rate, or none)
        $b = self::hayatiBody();
        unset($b['payment_fee_pence']);
        self::assertArrayNotHasKey('payment_fee_pence', SnapshotBody::parse($b, self::now(), true));
        self::assertArrayNotHasKey('payment_fee_pence', SnapshotBody::parse(['payment_fee_pence' => null] + $b, self::now(), true));
        // a fee is whole pence from 0
        foreach ([-1, 1.5, '101'] as $bad) {
            self::assertSame('payment_fee_pence', self::refusedField(static fn () => SnapshotBody::parse(['payment_fee_pence' => $bad] + $b, self::now(), true)));
        }
        // Elux: viva, a Woo parcel row's ref
        $e = self::hayatiBody(['gateway' => 'viva', 'parcels' => [['parcel_ref' => 'wpa:4411', 'tracking_no' => 'JV000000401GB', 'carrier' => 'royal_mail',
            'service_code' => 'TPL48HV', 'service' => '', 'status' => 'generated', 'label_at' => '2026-11-09T12:00:00Z', 'shipped_at' => null, 'manual' => false,
            'partial' => false]]]);
        $en = SnapshotBody::parse($e, self::now(), true);
        self::assertSame(['viva', 'wpa:4411', 'JV000000401GB'], [$en['gateway'], $en['parcels'][0]['parcel_ref'], $en['parcels'][0]['tracking_no']]);
        // its shapes only: a website's variant number, an odl parcel, a code in lower case or too short are refused, naming the field
        foreach ([['lines', 0, 'variant_id', '40123', 'lines[0].variant_id'], ['lines', 1, 'variant_id', 'cw-000101', 'lines[1].variant_id'],
            ['lines', 2, 'variant_id', 'CW-12345', 'lines[2].variant_id'], ['parcels', 0, 'parcel_ref', 'odl:991', 'parcels[0].parcel_ref']] as [$list, $i, $k, $v, $field]) {
            $x = $e;
            $x[$list][$i][$k] = $v;
            self::assertSame($field, self::refusedField(static fn () => SnapshotBody::parse($x, self::now(), true)), $field);
        }
        // the same content, another version: the same hash (the live sender's version 100 + wo_version replaces the history's 1)
        self::assertSame(SnapshotBody::hash($n), SnapshotBody::hash(SnapshotBody::parse(self::hayatiBody(['version' => 107]), self::now(), true)));
    }

    public function testTheMoneyBoundaryIsTheUkDayOfTheSwitch(): void
    {
        self::assertTrue(OrderSnapshots::beforeMoneyFrom('2026-11-01', '2026-10-31 23:59:59.999999'));
        self::assertFalse(OrderSnapshots::beforeMoneyFrom('2026-11-01', '2026-11-01 00:00:00.000000'));
        self::assertTrue(OrderSnapshots::beforeMoneyFrom('2026-11-01', null), 'no placing time: before it, as the backfill reads it');
        // a summer day: London is UTC+1, so 23:30 UTC the day before is already the day
        self::assertFalse(OrderSnapshots::beforeMoneyFrom('2026-07-01', '2026-06-30 23:30:00.000000'));
        self::assertSame('2026-06-30 23:00:00.000000', \CW\ChannelKind::dayStartUtc('2026-07-01'));
        self::assertSame('2026-11-01 00:00:00.000000', \CW\ChannelKind::dayStartUtc('2026-11-01'));
    }

    public function testALabelReferenceOfAMoneyChannelNamesItsOrderNumber(): void
    {
        self::assertSame('5001', LabelDestinations::refNumber('hayativapes', '#5001'));
        self::assertNull(LabelDestinations::refNumber('hayativapes', '5001'));
        self::assertNull(LabelDestinations::refNumber('hayativapes', '#05001'), 'no zeros before the number');
        self::assertSame('5004', LabelDestinations::refNumber('eluxsalt', '80005004'));
        self::assertSame('1234567', LabelDestinations::refNumber('eluxsalt', '81234567'));
        self::assertNull(LabelDestinations::refNumber('eluxsalt', '8000500'), 'exactly 7 digits after the 8');
        self::assertNull(LabelDestinations::refNumber('eluxsalt', '80000000'), 'order 0 is none');
        self::assertNull(LabelDestinations::refNumber('vapeandgo', '#5001'), 'a website has no reference form here');
        $orders = [4 => ['5001' => [['order_ref' => '5001', 'day' => '2026-11-09', 'snapshot_version' => '1', 'updated_at' => 'x']],
            '5005' => [['order_ref' => '5005', 'day' => '2026-11-09', 'snapshot_version' => '1', 'updated_at' => 'x'],
                ['order_ref' => '5006', 'day' => '2026-11-09', 'snapshot_version' => '1', 'updated_at' => 'x']],
            '5009' => [['order_ref' => '5009', 'day' => null, 'snapshot_version' => '1', 'updated_at' => 'x']]]];
        $hit = static fn (string $ref, string $day): ?string => LabelDestinations::byReference($orders, 4, 'hayativapes', $ref, $day)['order_ref'] ?? null;
        self::assertSame(['5001', '5001', '5001', null, null], [$hit('#5001', '2026-11-08'), $hit('#5001', '2026-11-09'), $hit('#5001', '2026-11-30'),
            $hit('#5001', '2026-11-07'), $hit('#5001', '2026-12-01')], 'the day window: paid day - 1 to + 21');
        self::assertNull($hit('#5005', '2026-11-09'), 'two orders of one number: none');
        self::assertNull($hit('#5009', '2026-11-09'), 'not paid: none');
        self::assertNull($hit('#5002', '2026-11-09'), 'no such order');
    }

    public function testAnEstimateIsTheRateOfWhatWasCharged(): void
    {
        self::assertSame(['pay_fee' => 0, 'pay_fee_est' => 0, 'pay_fee_rate_e4' => null, 'pay_fee_unknown' => 0], MoneyFees::forOrder(self::noDb(), null, ['payment_fee_pence' => 5], 2399, '2026-11-09', false),
            'a website: none');
        self::assertSame(['pay_fee' => 101, 'pay_fee_est' => 0, 'pay_fee_rate_e4' => null, 'pay_fee_unknown' => 0], MoneyFees::forOrder(self::noDb(), 'hayativapes', ['payment_fee_pence' => 101], 2399,
            '2026-11-09', false), 'the shop\'s own figure');
        self::assertSame(['pay_fee' => 0, 'pay_fee_est' => 0, 'pay_fee_rate_e4' => null, 'pay_fee_unknown' => 0], MoneyFees::forOrder(self::noDb(), 'hayativapes', ['payment_fee_pence' => 101], 2399,
            null, false), 'not paid: none');
        self::assertSame(['pay_fee' => 0, 'pay_fee_est' => 0, 'pay_fee_rate_e4' => null, 'pay_fee_unknown' => 0], MoneyFees::forOrder(self::noDb(), 'hayativapes', ['payment_fee_pence' => 101], 2399,
            '2026-11-09', true), 'a re-send: none');
    }

    /** A Db that must not be read (the cases above decide without it). */
    private static function noDb(): \CW\Db
    {
        return (new \ReflectionClass(\CW\Db::class))->newInstanceWithoutConstructor();
    }

    private static function refusedField(callable $fn): string
    {
        try {
            $fn();
        } catch (CwException $e) {
            return (string) ($e->detail['field'] ?? $e->errorCode);
        }
        self::fail('expected a refusal');
    }
}
