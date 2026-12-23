<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Suppliers\SupplierPrices;
use PHPUnit\Framework\TestCase;

/**
 * CW-1301 (docs/decisions.md SP1-SP5): which of a supplier's prices of a product is in force, and what it is for a pack. No database: the
 * candidates are made up here; tests/Integration/Suppliers/SupplierPricesTest reads real ones. Integers only (GBP x 10,000 over the pack).
 */
final class SupplierPricesTest extends TestCase
{
    private const TODAY = '2026-12-23';

    /** @param array<string, mixed> $over @return array<string, mixed> a candidate: $price4 (GBP x 10,000) for a pack of $upp, on a day */
    private static function c(string $source, string $on, int $price4, int $upp = 1, array $over = []): array
    {
        return $over + ['source' => $source, 'on' => $on, 'at' => '', 'document_id' => null, 'line_no' => 0, 'ref' => null, 'upp' => $upp, 'num' => $price4, 'den' => $upp,
            'active' => true];
    }

    /** @param list<array<string, mixed>> $c @return array{0: ?string, 1: ?string, 2: ?string} the price, where from, the day */
    private static function got(array $c, int $upp = 1): array
    {
        $r = SupplierPrices::inForce($c, $upp, self::TODAY);
        return [$r['pack_price'] ?? null, $r['source'] ?? null, $r['on'] ?? null];
    }

    public function testTheNewestDayWinsWhateverItsKind(): void
    {
        $typed = self::c('typed', '2026-12-01', 20000);
        $delivery = self::c('delivery', '2026-12-20', 21000);
        $invoice = self::c('invoice', '2026-12-10', 22000);
        self::assertSame(['2.1000', 'delivery', '2026-12-20'], self::got([$typed, $delivery, $invoice]), 'a delivery newer than the price on file');
        self::assertSame(['2.1000', 'delivery', '2026-12-20'], self::got([$invoice, $delivery, $typed]), 'in any order');
        self::assertSame(['1.9500', 'typed', '2026-12-21'], self::got([self::c('typed', '2026-12-21', 19500), $delivery, $invoice]), 'typed after the delivery');
        self::assertSame([null, null, null], self::got([]));
    }

    public function testTheOrderOfPreferenceOnOneDay(): void
    {
        $day = '2026-12-14';
        $all = [self::c('import', $day, 10000), self::c('delivery', $day, 20000), self::c('invoice', $day, 30000), self::c('typed', $day, 40000)];
        self::assertSame('typed', self::got($all)[1]);
        self::assertSame('invoice', self::got(array_slice($all, 0, 3))[1]);
        self::assertSame('delivery', self::got(array_slice($all, 0, 2))[1]);
        self::assertSame('delivery', self::got([self::c('copied', $day, 10000), $all[1]])[1], 'a price copied from ERPNext is on file, below a delivery');
        // Deliveries of one day by the time they came, then the highest document, then its last line.
        $a = self::c('delivery', $day, 11000, 1, ['at' => '2026-12-14 09:00:00.000000', 'document_id' => 9, 'line_no' => 3]);
        $b = self::c('delivery', $day, 12000, 1, ['at' => '2026-12-14 15:00:00.000000', 'document_id' => 7, 'line_no' => 1]);
        self::assertSame('1.2000', self::got([$a, $b])[0]);
        $c = self::c('invoice', $day, 13000, 1, ['document_id' => 9, 'line_no' => 1]);
        $d = self::c('invoice', $day, 14000, 1, ['document_id' => 10, 'line_no' => 1]);
        $e = self::c('invoice', $day, 15000, 1, ['document_id' => 10, 'line_no' => 2]);
        self::assertSame('1.5000', self::got([$e, $c, $d])[0]);
        self::assertSame('1.4000', self::got([$c, $d])[0]);
    }

    public function testADayAfterTodayNeverCounts(): void
    {
        self::assertSame(['2.0000', 'typed', '2026-12-01'], self::got([self::c('invoice', '2026-12-24', 30000), self::c('typed', '2026-12-01', 20000)]));
        self::assertSame('invoice', self::got([self::c('invoice', self::TODAY, 30000), self::c('typed', '2026-12-01', 20000)])[1], 'today does');
        self::assertNull(self::got([self::c('typed', '2027-01-02', 20000)])[0]);
        // The last order's price the same, also when nothing else is known.
        $order = self::c('order', '2026-12-24', 30000);
        self::assertNull(self::got([$order])[0], 'an order dated after today');
        self::assertSame(['8.0000', 'order', '2026-12-01'], self::got([$order, self::c('order', '2026-12-01', 40000, 5)], 10), 'the one of another pack, of a day that was');
        self::assertSame(['3.0000', 'order', self::TODAY], self::got([self::c('order', self::TODAY, 30000)]), 'today does');
        self::assertSame(['3.0000', 'order', null], self::got([self::c('order', '', 30000)]), 'an order without a day on file, as before');
    }

    public function testThePackIsWorkedOutBothWaysWithOneRounding(): void
    {
        $five = self::c('delivery', '2026-12-20', 145000, 5);
        self::assertSame('2.9000', self::got([$five], 1)[0], 'a pack of 5 at 14.50: 2.90 a piece');
        self::assertSame('14.5000', self::got([$five], 5)[0], 'the same pack: exactly its own price');
        self::assertSame('29.0000', self::got([$five], 10)[0]);
        self::assertSame('24.0000', self::got([self::c('typed', '2026-12-20', 20000)], 12)[0], 'a case of 12 of a product priced by the piece');
        // 10.0000 for 3 is 3.33333...: rounded once, at the end, never through a rounded piece price.
        $three = self::c('invoice', '2026-12-20', 100000, 3);
        self::assertSame(['3.3333', '10.0000', '6.6667', '40.0000'], array_map(static fn (int $upp): ?string => self::got([$three], $upp)[0], [1, 3, 2, 12]));
        self::assertSame('0.0001', self::got([self::c('typed', '2026-12-20', 1, 2)], 1)[0], '0.00005 rounds up');
        // A correction's price of one unit (6 decimals): x 12 in one step.
        self::assertSame('7.0000', self::got([self::c('delivery', '2026-12-20', 0, 12, ['num' => 583333, 'den' => 100])], 12)[0]);
    }

    public function testAFreeOrImpossiblePriceNeverSetsOne(): void
    {
        $typed = self::c('typed', '2026-12-01', 20000);
        self::assertSame('typed', self::got([self::c('delivery', '2026-12-20', 0), $typed])[1], 'a 0.00 delivery');
        self::assertSame('typed', self::got([self::c('invoice', '2026-12-20', 1, 100), $typed], 1)[1], 'less than 0.0001 for this pack');
        self::assertSame('typed', self::got([self::c('delivery', '2026-12-20', 99_999_999_999, 1), $typed], 2)[1], 'more than an order can hold');
        self::assertSame('typed', self::got([self::c('delivery', '2026-12-20', 0, 1, ['num' => 99_999_999_999_999, 'den' => 100]), $typed], 100_000)[1], 'no overflow either');
    }

    public function testThePriceOnFileOfErpnextsFreeGoodsIsNotAPrice(): void
    {
        $file = static fn (?string $price, ?string $source, int $upp = 1): ?array => SupplierPrices::onFile(['units_per_pack' => $upp, 'is_active' => 1,
            'last_pack_price' => $price, 'last_price_on' => $price === null ? null : '2026-11-04', 'last_price_source' => $source]);
        self::assertNull($file(null, null));
        self::assertNull($file('0.0000', 'manual'));
        self::assertNull($file('0.0100', 'import'), 'ERPNext wrote "free" as a penny');
        self::assertNull($file('1.0000', 'invoice', 100), 'a penny a unit');
        self::assertSame(['import', 10001, 100], [$file('1.0001', 'import', 100)['source'] ?? null, $file('1.0001', 'import', 100)['num'] ?? null, $file('1.0001', 'import', 100)['den'] ?? null]);
        self::assertSame('typed', $file('1.0000', 'manual', 100)['source'] ?? null, 'typed by a person: a pack of 100 for 1.00 is real');
        self::assertSame('typed', $file('0.0100', 'manual')['source'] ?? null);
        self::assertSame('copied', $file('2.0000', 'invoice')['source'] ?? null);
    }

    public function testThisPacksOwnPriceOnFileComesBeforeAnotherPacks(): void
    {
        $case = self::c('typed', '2026-12-01', 150000, 10);
        $piece = self::c('typed', '2026-12-14', 20000, 1);
        self::assertSame(['15.0000', 'typed', '2026-12-01'], self::got([$case, $piece], 10), 'a case has its own price: never ten times the piece\'s');
        self::assertSame(['2.0000', 'typed', '2026-12-14'], self::got([$case, $piece], 1));
        self::assertSame(['24.0000', 'typed', '2026-12-14'], self::got([$case, $piece], 12), 'a pack with no price of its own: the newest of the others');
        self::assertSame(['20.0000', 'typed', '2026-12-14'], self::got([$piece], 10));
        self::assertNull(self::got([['active' => false] + $piece], 10)[0], 'another pack that is not bought any more gives no price');
        self::assertSame('2.0000', self::got([['active' => false] + $piece], 1)[0], 'its own price is still its price');
        self::assertSame(['25.0000', 'delivery', '2026-12-20'], self::got([$case, $piece, self::c('delivery', '2026-12-20', 25000, 1)], 10), 'a newer delivery wins over both');
    }

    public function testTheLastOrderPriceOnlyWhenNothingElseIsKnown(): void
    {
        $order = self::c('order', '2026-12-22', 30000);
        self::assertSame(['3.0000', 'order', '2026-12-22'], self::got([$order]));
        self::assertSame('typed', self::got([$order, self::c('typed', '2025-01-01', 20000)])[1], 'an older price that was paid or typed comes first');
        self::assertSame('3.0000', self::got([$order, self::c('delivery', '2026-12-20', 0)])[0], 'a free delivery is no price');
        self::assertNull(self::got([self::c('order', '2026-12-22', 0)])[0]);
        self::assertSame('9.0000', self::got([$order, self::c('order', '2026-11-01', 90000, 5)], 5)[0], 'this pack\'s own last order');
    }

    /** The price of one unit, exactly, beside the rounded pack price: whoever works out another pack from it rounds once (SP2, SP8). */
    public function testThePriceInForceSaysItsUnitExactly(): void
    {
        $case = [self::c('typed', '2026-12-01', 100000, 3)];
        foreach ([[1, '3.3333'], [3, '10.0000'], [120, '400.0000']] as [$upp, $pack]) {
            $r = SupplierPrices::inForce($case, $upp, self::TODAY);
            self::assertSame([$pack, '100000/3'], [$r['pack_price'] ?? null, $r['unit'] ?? null], "a pack of {$upp}");
        }
        // Of the price in force, not of the one before it.
        self::assertSame('9500/1', SupplierPrices::inForce([...$case, self::c('delivery', '2026-12-20', 9500)], 1, self::TODAY)['unit'] ?? null);
    }

    public function testAJumpNamesTheOneBefore(): void
    {
        $was = static fn (array $c, int $upp = 1): ?array => SupplierPrices::inForce($c, $upp, self::TODAY)['was'] ?? null;
        $old = self::c('invoice', '2026-09-23', 4500, 1, ['ref' => 'SINV-000012', 'document_id' => 12]);
        self::assertSame(['pack_price' => '0.4500', 'on' => '2026-09-23', 'source' => 'invoice', 'ref' => 'SINV-000012'],
            $was([$old, self::c('delivery', '2026-12-20', 9500)]), 'more than twice');
        self::assertNull($was([$old, self::c('delivery', '2026-12-20', 9000)]), 'exactly twice is not');
        self::assertNull($was([$old, self::c('delivery', '2026-12-20', 2250)]), 'exactly half is not');
        self::assertSame('0.4500', $was([$old, self::c('delivery', '2026-12-20', 2249)])['pack_price'] ?? null, 'less than half');
        self::assertSame('0.9000', $was([$old, self::c('delivery', '2026-12-20', 9500)], 2)['pack_price'] ?? null, 'for the same pack');
        self::assertNull($was([self::c('delivery', '2026-12-20', 9500), self::c('order', '2026-12-01', 100)]), 'the last order is not "the one before"');
    }

    public function testEveryPriceTheseWouldGiveForAPack(): void
    {
        $c = [self::c('typed', '2026-12-01', 150000, 10), self::c('typed', '2026-12-14', 20000), self::c('delivery', '2026-12-20', 21000), self::c('order', '2026-12-22', 30000),
            self::c('delivery', '2026-12-19', 0)];
        self::assertSame(['15.0000', '20.0000', '21.0000', '30.0000'], SupplierPrices::offered($c, 10));
        self::assertSame([], SupplierPrices::offered([], 10));
    }
}
