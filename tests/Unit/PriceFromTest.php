<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\Permissions;
use CW\Ui\PriceFrom;
use PHPUnit\Framework\TestCase;

/** CW-1301 (docs/decisions.md SP5): where a supplier's price comes from, in words, and what it was when it jumped. */
final class PriceFromTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function p(string $source, ?string $on, ?string $ref = null, ?array $was = null): array
    {
        return ['source' => $source, 'on' => $on, 'ref' => $ref, 'was' => $was];
    }

    public function testEachSourceInWords(): void
    {
        self::assertSame(['typed 14 Dec 2026', 'from a price list, 3 Oct 2026', 'from a supplier invoice, 1 Oct 2026', 'from invoice SINV-000263, 20 Dec 2026',
            'from delivery GRN-000031, 21 Dec 2026', 'last order price', 'last order price', null], array_map(static fn (?array $p): ?string => PriceFrom::words($p, true), self::each()));
    }

    /** Who may not open the supplier's invoices reads that one gave the price, never its number (Permissions: invoices.view). */
    public function testTheInvoicesNumberIsForWhoMayOpenIt(): void
    {
        self::assertSame(['typed 14 Dec 2026', 'from a price list, 3 Oct 2026', 'from a supplier invoice, 1 Oct 2026', 'from a supplier invoice, 20 Dec 2026',
            'from delivery GRN-000031, 21 Dec 2026', 'last order price', 'last order price', null], array_map(static fn (?array $p): ?string => PriceFrom::words($p, false), self::each()));
    }

    /** As the jobs are set up, whoever sees Reorder may open the invoices; the page asks each reader's own right (SupplierPriceScreensTest: it can be changed). */
    public function testWhoeverSeesReorderMayOpenTheInvoices(): void
    {
        self::assertSame([], array_values(array_diff(Permissions::MAP['reorder.view'], Permissions::MAP['invoices.view'])));
    }

    /** @return list<array<string, mixed>|null> one of each source */
    private static function each(): array
    {
        return [self::p('typed', '2026-12-14'), self::p('import', '2026-10-03'), self::p('copied', '2026-10-01'), self::p('invoice', '2026-12-20', 'SINV-000263'),
            self::p('delivery', '2026-12-21', 'GRN-000031'), self::p('order', '2026-11-02'), self::p('order', null), null];
    }

    public function testAJumpSaysThePriceBeforeAndItsDay(): void
    {
        self::assertNull(PriceFrom::was(self::p('typed', '2026-12-14')));
        self::assertNull(PriceFrom::was(null));
        self::assertSame('was £0.45 on 23 Sep 2026', PriceFrom::was(self::p('invoice', '2026-12-20', 'SINV-000263',
            ['pack_price' => '0.4500', 'on' => '2026-09-23', 'source' => 'import', 'ref' => null])));
    }
}
