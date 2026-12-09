<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Profit\P2gApi;
use CW\Tests\Support\P2gFixtures;
use PHPUnit\Framework\TestCase;

/**
 * CW-1234 fix 2 (docs/decisions.md PGL18): Parcel2Go's recent list leaves a line's Hash EMPTY (the lead's read-only probe of the real list,
 * 9 Dec 2026: null on 25 of 25 lines) and gives it in the line's three label links instead
 * (www.parcel2go.com/label/orderline?media=<n>&orderlineid=<the line>&hash=<74 letters and digits>), so no line kept a hash and no label was
 * read live. keepLine now takes the hash from the label links when Hash is empty: only when every label link names this very line and the
 * same hash, in the kept shape, each parameter once; never from the invoice or order pages (their hash is the basket's); else none.
 * Made-up values only.
 */
final class P2gApiLabelLinkTest extends TestCase
{
    private const OLID = 150000501;

    /** @param list<array{Name?: mixed, Link?: mixed}>|mixed $links @return array<string, mixed> */
    private static function line(mixed $links, mixed $hash = null): array
    {
        return ['Hash' => $hash, 'Links' => $links] + P2gFixtures::apiLine(self::OLID, 95000501, '2026-12-08T10:00:00Z');
    }

    private static function label(int $media, string $olid, string $hash): array
    {
        return ['Name' => 'Label' . $media, 'Link' => 'https://www.parcel2go.com/label/orderline?media=' . $media . '&orderlineid=' . $olid . '&hash=' . $hash];
    }

    /** @return list<array{Name: string, Link: string}> the basket's pages and the tracking page (no label link) */
    private static function pages(): array
    {
        return array_slice(P2gFixtures::links(self::OLID, 95000501), 0, 3);
    }

    public function testTheRealListsShapeGivesTheLabelLinksHash(): void
    {
        $kept = P2gApi::keepLine(P2gFixtures::apiLine(self::OLID, 95000501, '2026-12-08T10:00:00Z'), 1);
        self::assertSame(P2gFixtures::labelHash(self::OLID), $kept['doc_hash'], 'Hash empty: the label links\' hash');
        $real = str_repeat('aB3', 24) . 'xY'; // 74 letters and digits, as the real ones
        self::assertSame($real, P2gApi::keepLine(self::line([...self::pages(), self::label(1, (string) self::OLID, $real), self::label(2, (string) self::OLID, $real),
            self::label(3, (string) self::OLID, $real)]), 1)['doc_hash']);
    }

    public function testAHashGivenAsHashCountsOnlyWhenTheLinksDoNotSayOtherwise(): void
    {
        // the final review of 9 Dec: a Hash that is not the label links' (e.g. the basket's) is never kept - a kept hash is never replaced
        $links = P2gFixtures::links(self::OLID, 95000501);
        self::assertSame('given1234', P2gApi::keepLine(self::line(self::pages(), 'given1234'), 1)['doc_hash'], 'no label link: the documented field');
        self::assertNull(P2gApi::keepLine(self::line($links, 'given1234'), 1)['doc_hash'], 'Hash and the label links differ: none');
        self::assertSame(P2gFixtures::labelHash(self::OLID), P2gApi::keepLine(self::line($links, P2gFixtures::labelHash(self::OLID)), 1)['doc_hash'], 'the same: kept');
        self::assertSame(P2gFixtures::labelHash(self::OLID), P2gApi::keepLine(self::line($links, 'bad hash!'), 1)['doc_hash'],
            'a Hash of another form: the label links\'');
    }

    public function testALinkWithASpaceOrAControlCharacterGivesNone(): void
    {
        // the final review of 9 Dec: parse_url turns a tab of a query into "_" ("abcd\tefgh" would be kept as "abcd_efgh")
        $h = 'LinkHash0001';
        foreach (['a tab in the hash' => [self::label(1, (string) self::OLID, "abcd\tefgh12")], 'a space in the hash' => [self::label(1, (string) self::OLID, 'abcd efgh12')],
            'a new line after it' => [self::label(1, (string) self::OLID, $h . "\n")], 'a NUL in the path' => [['Name' => 'Label1',
                'Link' => "https://www.parcel2go.com/label/order\0line?media=1&orderlineid=" . self::OLID . '&hash=' . $h]],
            'a tab in another link' => [self::label(1, (string) self::OLID, $h), ['Name' => 'Invoice', 'Link' => "https://www.parcel2go.com/order/invoice?id=1&hash=a\tb"]]]
            as $why => $links) {
            self::assertNull(P2gApi::keepLine(self::line([...self::pages(), ...$links]), 1)['doc_hash'], $why);
        }
        self::assertSame($h, P2gApi::keepLine(self::line([...self::pages(), self::label(1, (string) self::OLID, $h)]), 1)['doc_hash'], 'the same link without it: kept');
    }

    public function testNoGuessWhenTheLinksDoNotAgreeOrNameAnotherLine(): void
    {
        $h = 'LinkHash0001';
        foreach ([
            'two hashes' => [self::label(1, (string) self::OLID, $h), self::label(2, (string) self::OLID, 'LinkHash0002')],
            'another line' => [self::label(1, (string) self::OLID, $h), self::label(2, '150000502', $h)],
            'no line named' => [['Name' => 'Label1', 'Link' => 'https://www.parcel2go.com/label/orderline?media=1&hash=' . $h]],
            'no hash' => [['Name' => 'Label1', 'Link' => 'https://www.parcel2go.com/label/orderline?media=1&orderlineid=' . self::OLID]],
            'a parameter twice' => [['Name' => 'Label1', 'Link' => 'https://www.parcel2go.com/label/orderline?media=1&orderlineid=' . self::OLID . '&hash=' . $h . '&hash=' . $h]],
            'a short hash' => [self::label(1, (string) self::OLID, 'abc123')],
            'a hash too long' => [self::label(1, (string) self::OLID, str_repeat('a', 129))],
            'a hash of another form' => [self::label(1, (string) self::OLID, 'abc%20def%21gh')],
            'the line as P2G...' => [self::label(1, 'P2G' . self::OLID, $h)],
            'only the basket pages' => self::pages(),
            'no links' => [],
        ] as $why => $links) {
            self::assertNull(P2gApi::keepLine(self::line([...self::pages(), ...$links]), 1)['doc_hash'], $why);
        }
        foreach (['Links not a list' => 'https://www.parcel2go.com/label/orderline?media=1&orderlineid=' . self::OLID . '&hash=' . $h, 'Links null' => null,
            'a link not a string' => [['Name' => 'Label1', 'Link' => ['orderlineid' => self::OLID, 'hash' => $h]]]] as $why => $links) {
            self::assertNull(P2gApi::keepLine(self::line($links), 1)['doc_hash'], $why);
        }
    }

    public function testOnlyTheHashIsKeptAndAnEncodedOneIsReadAsWritten(): void
    {
        // an escaped hash is read as it stands for (labelTracking writes it back with rawurlencode); case of the path and names does not matter
        $links = [['Name' => 'Label1', 'Link' => 'https://www.parcel2go.com/Label/OrderLine/?Media=1&OrderLineId=' . self::OLID . '&Hash=ab%2Bc%2Fd%3D12_-XYZ']];
        $kept = P2gApi::keepLine(self::line([...self::pages(), ...$links]), 1);
        self::assertSame('ab+c/d=12_-XYZ', $kept['doc_hash']);
        $json = (string) json_encode($kept);
        foreach (['parcel2go.com', 'InvHash', 'TK' . self::OLID, 'orderline', 'media'] as $never) {
            self::assertStringNotContainsString($never, $json, "{$never} is never kept");
        }
    }
}
