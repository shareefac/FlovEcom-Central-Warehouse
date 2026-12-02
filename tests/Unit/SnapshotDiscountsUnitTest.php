<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\CwException;
use CW\Profit\SnapshotBody;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CW-1204 (docs/decisions.md PC1-PC3; the owner, 1 Dec 2026: "i just need points and coupon codes. those breakdown"): the snapshot's optional
 * `discounts` list (connector 0.4.21) is checked strictly and normalised; a body without it is exactly what it was (its hash unchanged, so an
 * older connector's snapshot is still "same"). Made-up codes only. Each test was seen failing on 04953cc on its assertion.
 */
final class SnapshotDiscountsUnitTest extends TestCase
{
    /** @return array<string, mixed> a valid body (made-up numbers) */
    private static function raw(): array
    {
        $t = '2026-11-18T10:00:00Z';
        return ['v' => 1, 'version' => 5, 'order_no' => '1567469', 'status' => 'completed', 'placed_at' => $t, 'paid_at' => $t, 'gateway' => 'globalpay',
            'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null,
            'lines' => [['line_id' => '8812345', 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 2000, 'discount_inc' => 1570, 'cancelled' => false, 'refund_inc' => 0,
                'free' => false]],
            'delivery' => ['method_id' => '4', 'method' => null, 'charged_inc' => 399, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 829, 'parcels' => []];
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-11-20T10:00:00Z');
    }

    /** @return list<array<string, mixed>> */
    private static function good(): array
    {
        return [['kind' => 'coupon', 'code' => 'ZZ-TEST20', 'amount_inc' => 320, 'refunded' => false],
            ['kind' => 'coupon', 'code' => null, 'amount_inc' => 0, 'refunded' => true],
            ['kind' => 'points', 'points' => 1250, 'amount_inc' => 1250, 'refunded' => false]];
    }

    public function testTheListIsTakenInItsShapeAndAnAbsentListIsNoKeyAtAll(): void
    {
        $with = SnapshotBody::parse(self::raw() + ['discounts' => self::good()], self::now());
        self::assertSame(self::good(), $with['discounts'] ?? null, 'every entry in its fixed shape, in the order sent');
        // a points entry never keeps a code, a coupon entry never keeps points; unknown keys are never kept (no personal data can ride in)
        $odd = SnapshotBody::parse(self::raw() + ['discounts' => [['kind' => 'points', 'points' => 5, 'amount_inc' => 5, 'refunded' => false, 'code' => 'ZZ1',
            'email' => 'jane@example.com'], ['kind' => 'coupon', 'code' => 'ZZ2', 'amount_inc' => 7, 'refunded' => false, 'points' => 3, 'name' => 'Jane']]], self::now());
        self::assertSame([['kind' => 'points', 'points' => 5, 'amount_inc' => 5, 'refunded' => false], ['kind' => 'coupon', 'code' => 'ZZ2', 'amount_inc' => 7,
            'refunded' => false]], $odd['discounts'] ?? null);
        self::assertSame([], SnapshotBody::parse(self::raw() + ['discounts' => []], self::now())['discounts'] ?? 'absent', 'an empty list: "none on this order"');
        $without = SnapshotBody::parse(self::raw(), self::now());
        self::assertArrayNotHasKey('discounts', $without, 'no list: no key ("not sent by this shop yet"), exactly the body CW stored before');
        self::assertSame(['v', 'version', 'order_no', 'status', 'placed_at', 'paid_at', 'gateway', 'currency', 'parent_ref', 'sub_of', 'lines', 'delivery',
            'order_refund_inc', 'grand_inc', 'parcels'], array_keys($without));
        self::assertNotSame(SnapshotBody::hash($without), SnapshotBody::hash(SnapshotBody::parse(self::raw() + ['discounts' => []], self::now())),
            'a body with a list is other content than one without');
        self::assertSame('discounts', array_key_last($with), 'the list is the last key');
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function bad(): array
    {
        $g = self::good();
        return [
            'not a list' => [['kind' => 'coupon'], 'discounts'],
            'null' => [null, 'discounts'],
            'a text' => ['ZZ-TEST20', 'discounts'],
            '21 entries' => [array_fill(0, 21, $g[0]), 'discounts'],
            'an entry that is no object' => [['ZZ-TEST20'], 'discounts[0]'],
            'a multi-buy' => [[['kind' => 'multibuy', 'amount_inc' => 100, 'refunded' => false]], 'discounts[0].kind'],
            'no kind' => [[['amount_inc' => 100, 'refunded' => false]], 'discounts[0].kind'],
            'Coupon with a capital' => [[['kind' => 'Coupon'] + $g[0]], 'discounts[0].kind'],
            'a code with a space' => [[$g[2], ['code' => 'ZZ TEST'] + $g[0]], 'discounts[1].code'],
            'a code in lower case' => [[['code' => 'zz-test20'] + $g[0]], 'discounts[0].code'],
            'an e-mail as a code' => [[['code' => 'JANE@EXAMPLE.COM'] + $g[0]], 'discounts[0].code'],
            'a code of 65' => [[['code' => str_repeat('Z', 65)] + $g[0]], 'discounts[0].code'],
            'a code that is a number' => [[['code' => 2026] + $g[0]], 'discounts[0].code'],
            'a coupon without its code key' => [[['kind' => 'coupon', 'amount_inc' => 1, 'refunded' => false]], 'discounts[0].code'],
            'points below 0' => [[['points' => -1] + $g[2]], 'discounts[0].points'],
            'points as a text' => [[['points' => '1250'] + $g[2]], 'discounts[0].points'],
            'points not whole' => [[['points' => 12.5] + $g[2]], 'discounts[0].points'],
            'points too many' => [[['points' => 2_147_483_648] + $g[2]], 'discounts[0].points'],
            'no points' => [[['kind' => 'points', 'amount_inc' => 1, 'refunded' => false]], 'discounts[0].points'],
            'a negative amount' => [[['amount_inc' => -1] + $g[0]], 'discounts[0].amount_inc'],
            'an amount as a text' => [[['amount_inc' => '3.20'] + $g[0]], 'discounts[0].amount_inc'],
            'no amount' => [[['kind' => 'coupon', 'code' => null, 'refunded' => false]], 'discounts[0].amount_inc'],
            'refunded as 0' => [[['refunded' => 0] + $g[0]], 'discounts[0].refunded'],
            'no refunded' => [[['kind' => 'coupon', 'code' => null, 'amount_inc' => 1]], 'discounts[0].refunded'],
        ];
    }

    #[DataProvider('bad')]
    public function testEveryBadListOrEntryIsRefusedNamingItsField(mixed $discounts, string $field): void
    {
        try {
            SnapshotBody::parse(self::raw() + ['discounts' => $discounts], self::now());
            self::fail('refused: ' . $field);
        } catch (CwException $e) {
            self::assertSame(['bad_snapshot', 400, $field], [$e->errorCode, $e->httpStatus, $e->detail['field'] ?? null], $e->getMessage());
            self::assertStringNotContainsString('JANE', $e->getMessage(), 'a refusal names the field, never its content');
        }
    }

    public function testTheListInTheJsonMustBeAJsonArray(): void
    {
        foreach (['{"discounts": {}}' => 'discounts', '{"discounts": {"0": {"kind": "coupon"}}}' => 'discounts'] as $json => $field) {
            try {
                SnapshotBody::checkJsonShapes($json);
                self::fail('refused: ' . $json);
            } catch (CwException $e) {
                self::assertSame($field, $e->detail['field'] ?? null, $json);
            }
        }
        SnapshotBody::checkJsonShapes('{"discounts": []}');
        SnapshotBody::checkJsonShapes('{"lines": []}');
        self::assertTrue(true, 'a JSON array and no list at all are fine');
    }
}
