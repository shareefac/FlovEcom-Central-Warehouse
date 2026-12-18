<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\CwException;
use CW\Profit\SnapshotBody;
use PHPUnit\Framework\TestCase;

/**
 * CW-1147 part 1 (docs/decisions.md RPL2; build/CONTRACT.md change 10): the order snapshot's OPTIONAL `replacement` object. Absent or null: no
 * key in the normalised body, so every body CW holds today keeps exactly its normalised shape and its hash. An object: {kind, reason, of} only,
 * in that order; kind free or paid (anything else refused, naming the field); reason one word of the shops' list, any other string `other`;
 * of the shop's order number (the order it replaces) in the parent_ref shape, never another order than parent_ref when both are sent; a note or
 * any other key is never kept. A list in its place is refused.
 */
final class ReplacementSnapshotParseTest extends TestCase
{
    /** @return array<string, mixed> a valid body (made-up numbers) */
    private static function raw(array $over = []): array
    {
        $t = '2026-12-14T10:00:00Z';
        return $over + ['v' => 1, 'version' => 5, 'order_no' => '1609640', 'status' => 'completed', 'placed_at' => $t, 'paid_at' => $t, 'gateway' => 'office',
            'currency' => 'GBP', 'parent_ref' => '1580016', 'sub_of' => null,
            'lines' => [['line_id' => '8812345', 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 0, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
                'free' => true]],
            'delivery' => ['method_id' => '4', 'method' => 'DPD', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 0, 'parcels' => []];
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-15T10:00:00Z');
    }

    private static function refusal(array $raw): ?string
    {
        try {
            SnapshotBody::parse($raw, self::now());
        } catch (CwException $e) {
            self::assertSame(['bad_snapshot', 400], [$e->errorCode, $e->httpStatus], $e->getMessage());
            return (string) ($e->detail['field'] ?? '');
        }
        return null;
    }

    public function testAnAbsentOrNullObjectIsNoKeyAndTheBodyAndHashAreAsBefore(): void
    {
        $without = SnapshotBody::parse(self::raw(), self::now());
        self::assertArrayNotHasKey('replacement', $without, 'no object: no key, exactly the body CW stored before');
        self::assertSame(['v', 'version', 'order_no', 'status', 'placed_at', 'paid_at', 'gateway', 'currency', 'parent_ref', 'sub_of', 'lines', 'delivery',
            'order_refund_inc', 'grand_inc', 'parcels'], array_keys($without), 'the normalised shape of every body CW holds today');
        $null = SnapshotBody::parse(self::raw(['replacement' => null]), self::now());
        self::assertSame($without, $null, 'null: the same as absent');
        self::assertSame(SnapshotBody::hash($without), SnapshotBody::hash($null), 'and the same hash: the same content again is "same"');
        // a body with discounts and swap links too (every optional part CW knows): the object's absence changes none of them
        $full = self::raw(['discounts' => [['kind' => 'points', 'points' => 5, 'amount_inc' => 5, 'refunded' => false]]]);
        self::assertSame(SnapshotBody::hash(SnapshotBody::parse($full, self::now())), SnapshotBody::hash(SnapshotBody::parse($full + ['replacement' => null], self::now())));
    }

    public function testAnObjectKeepsItsKindReasonAndOrderOnlyInItsShape(): void
    {
        $b = SnapshotBody::parse(self::raw(['replacement' => ['kind' => 'free', 'reason' => 'lost', 'of' => '1580016', 'note' => 'Jane Smith, 07700 900123',
            'email' => 'jane@example.com']]), self::now());
        self::assertSame(['kind' => 'free', 'reason' => 'lost', 'of' => '1580016'], $b['replacement'], 'a note or any other key is never kept');
        self::assertSame('replacement', array_key_last($b), 'after every field the body had before');
        self::assertNotSame(SnapshotBody::hash(SnapshotBody::parse(self::raw(), self::now())), SnapshotBody::hash($b), 'its content is part of the hash');
        // CW-1278 (RPL14): returned_undelivered, a parcel that came back to the shop not delivered, is a word of the list too
        foreach (['lost', 'damaged', 'faulty', 'wrong_item', 'missing', 'goodwill', 'other', 'returned_undelivered'] as $reason) {
            self::assertSame($reason, SnapshotBody::parse(self::raw(['replacement' => ['kind' => 'free', 'reason' => $reason]]), self::now())['replacement']['reason']);
        }
        // any other STRING is kept as other (no free text is ever kept); none sent: null
        foreach (['Lost', 'lost in the post', 'Jane Smith', '', 'Returned_Undelivered', 'returned undelivered'] as $odd) {
            self::assertSame('other', SnapshotBody::parse(self::raw(['replacement' => ['kind' => 'free', 'reason' => $odd]]), self::now())['replacement']['reason'], $odd);
        }
        self::assertSame(['kind' => 'paid', 'reason' => null, 'of' => null], SnapshotBody::parse(self::raw(['replacement' => ['kind' => 'paid']]), self::now())['replacement']);
        self::assertSame(['kind' => 'paid', 'reason' => null, 'of' => null], SnapshotBody::parse(self::raw(['replacement' => ['kind' => 'paid', 'reason' => null, 'of' => null]]),
            self::now())['replacement']);
        // the shop's PAID kind is an ordinary order (no parent_ref) that names the order it replaces; an integer is taken as its digits
        $paid = SnapshotBody::parse(self::raw(['parent_ref' => null, 'gateway' => 'viva', 'replacement' => ['kind' => 'paid', 'reason' => 'damaged', 'of' => 1583422]]),
            self::now());
        self::assertSame(['kind' => 'paid', 'reason' => 'damaged', 'of' => '1583422'], $paid['replacement']);
        // of = parent_ref (a proto copy's prefix too): one order, kept as sent
        self::assertSame('proto1-1580016', SnapshotBody::parse(self::raw(['parent_ref' => 'proto1-1580016', 'replacement' => ['kind' => 'free', 'of' => 'proto1-1580016']]),
            self::now())['replacement']['of'] ?? null, 'kept as sent');
    }

    public function testABadObjectIsRefusedNamingItsField(): void
    {
        foreach ([['replacement' => ['free']], ['replacement' => 'free'], ['replacement' => true], ['replacement' => 3]] as $bad) {
            self::assertSame('replacement', self::refusal(self::raw($bad)), (string) json_encode($bad));
        }
        foreach ([[], ['reason' => 'lost'], ['kind' => null], ['kind' => 'Free'], ['kind' => 'customer_paid'], ['kind' => 1], ['kind' => ['free']]] as $obj) {
            self::assertSame('replacement.kind', self::refusal(self::raw(['replacement' => $obj])), (string) json_encode($obj));
        }
        foreach ([3, true, ['lost'], ['why' => 'lost']] as $reason) {
            self::assertSame('replacement.reason', self::refusal(self::raw(['replacement' => ['kind' => 'free', 'reason' => $reason]])), (string) json_encode($reason));
        }
        foreach (['Jane Smith', '07700900123', 'jane@example.com', '0', '', -5, 1.5, true, ['1580016']] as $of) {
            self::assertSame('replacement.of', self::refusal(self::raw(['parent_ref' => null, 'replacement' => ['kind' => 'paid', 'of' => $of]])), (string) json_encode($of));
        }
        // another order than the re-send's parent_ref: refused (one replacement replaces one order)
        self::assertSame('replacement.of', self::refusal(self::raw(['replacement' => ['kind' => 'free', 'of' => '1580017']])));
    }

    public function testAJsonListInItsPlaceIsRefused(): void
    {
        $json = (string) json_encode(self::raw(['replacement' => ['kind' => 'free']]));
        SnapshotBody::checkJsonShapes($json); // an object: fine
        SnapshotBody::checkJsonShapes((string) json_encode(self::raw(['replacement' => null])));
        foreach (['[]', '["free"]', '"free"', '1'] as $shape) {
            try {
                SnapshotBody::checkJsonShapes(str_replace('"replacement":{"kind":"free"}', '"replacement":' . $shape, $json));
                self::fail("{$shape}: a replacement that is no object is refused");
            } catch (CwException $e) {
                self::assertSame('replacement', $e->detail['field'] ?? null, $shape);
            }
        }
    }
}
