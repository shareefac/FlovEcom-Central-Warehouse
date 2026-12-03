<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\CwException;
use CW\Profit\SnapshotBody;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The swap release (docs/decisions.md SW1; DESIGN D1.1, D1.2): a snapshot line's optional `replaces` (1-10 line ids of the original, the
 * LINE_ID shape, none twice, never the line itself) and `reason` (not_on_shelf | damaged | other; any other string = other; a non-string 400).
 * Absent: the body and its hash exactly as before (no flood, no "changed" order after the upgrade); `reason` without `replaces` is checked but
 * never kept. Made-up numbers only. Seen failing on 1ebf6492 on its assertions (the base keeps neither key, and refuses nothing).
 */
final class SwapSnapshotParseTest extends TestCase
{
    /** @return array<string, mixed> a sub order with one free B line (made-up numbers); the shapes of the three shops' numbers in $ref */
    private static function raw(array $line = [], string $b = '8812399', string $sub = '1567469'): array
    {
        $t = '2026-12-03T10:00:00Z';
        return ['v' => 1, 'version' => 7, 'order_no' => '1567470', 'status' => 'completed', 'placed_at' => $t, 'paid_at' => $t, 'gateway' => 'office',
            'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => $sub,
            'lines' => [$line + ['line_id' => $b, 'variant_id' => '40124', 'qty' => 1, 'price_inc' => 0, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
                'free' => true]],
            'delivery' => ['method_id' => '4', 'method' => null, 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 0, 'parcels' => []];
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-03T12:00:00Z');
    }

    public function testReplacesAndReasonAreKeptOnTheLineOnlyWhenReplacesIsSent(): void
    {
        $with = SnapshotBody::parse(self::raw(['replaces' => ['8812345', 8812346], 'reason' => 'not_on_shelf']), self::now());
        self::assertSame(['8812345', '8812346'], $with['lines'][0]['replaces'] ?? null, 'the ids as strings, in the order sent');
        self::assertSame('not_on_shelf', $with['lines'][0]['reason'] ?? 'absent');
        $without = SnapshotBody::parse(self::raw(), self::now());
        self::assertSame(['line_id', 'variant_id', 'qty', 'price_inc', 'discount_inc', 'cancelled', 'refund_inc', 'free'], array_keys($without['lines'][0]),
            'no replaces: the line exactly as CW stored it before (no key at all)');
        // reason without replaces: checked, never kept, and the hash is the one of the body without it
        $reasonOnly = SnapshotBody::parse(self::raw(['reason' => 'damaged']), self::now());
        self::assertArrayNotHasKey('reason', $reasonOnly['lines'][0]);
        self::assertSame(SnapshotBody::hash($without), SnapshotBody::hash($reasonOnly), 'reason alone changes nothing');
        self::assertNotSame(SnapshotBody::hash($without), SnapshotBody::hash($with), 'a link is other content');
        // replaces without reason: the reason key is there, null
        $noReason = SnapshotBody::parse(self::raw(['replaces' => ['8812345']]), self::now());
        self::assertArrayHasKey('reason', $noReason['lines'][0]);
        self::assertNull($noReason['lines'][0]['reason']);
        // the fixed hash of the line shape before the release (byte for byte what 1ebf6492 stores for this body)
        self::assertSame(hash('sha256', \CW\Idempotency::canonicalJson(array_diff_key($without, ['version' => 1]))), SnapshotBody::hash($without));
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function reasons(): array
    {
        return ['not_on_shelf' => ['not_on_shelf', 'not_on_shelf'], 'damaged' => ['damaged', 'damaged'], 'other' => ['other', 'other'],
            'a word not in the list' => ['missing', 'other'], 'a name' => ['Jane Smith', 'other'], 'an e-mail' => ['jane@example.com', 'other'],
            'upper case' => ['NOT_ON_SHELF', 'other'], 'empty' => ['', 'other']];
    }

    #[DataProvider('reasons')]
    public function testAReasonIsOneOfThreeWordsAndAnyOtherStringIsKeptAsOther(string $sent, string $kept): void
    {
        $b = SnapshotBody::parse(self::raw(['replaces' => ['8812345'], 'reason' => $sent]), self::now());
        self::assertSame($kept, $b['lines'][0]['reason'] ?? null, 'no free text is ever kept');
        self::assertSame($kept, SnapshotBody::reason($sent, 'reason', 'bad_request'), 'the cancel takes the same word list');
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function bad(): array
    {
        return [
            'replaces null' => [['replaces' => null], 'lines[0].replaces'],
            'replaces a text' => [['replaces' => '8812345'], 'lines[0].replaces'],
            'replaces a number' => [['replaces' => 8812345], 'lines[0].replaces'],
            'replaces empty' => [['replaces' => []], 'lines[0].replaces'],
            'replaces of 11' => [['replaces' => array_map('strval', range(8812301, 8812311))], 'lines[0].replaces'],
            'replaces an object' => [['replaces' => ['a' => '8812345']], 'lines[0].replaces'],
            'an id with a space' => [['replaces' => ['8812345', '88 12346']], 'lines[0].replaces[1]'],
            'an id with letters' => [['replaces' => ['Jane']], 'lines[0].replaces[0]'],
            'an e-mail as an id' => [['replaces' => ['jane@example.com']], 'lines[0].replaces[0]'],
            'a phone number' => [['replaces' => ['07700900123']], 'lines[0].replaces[0]'],
            'an id of 0' => [['replaces' => [0]], 'lines[0].replaces[0]'],
            'a negative id' => [['replaces' => [-5]], 'lines[0].replaces[0]'],
            'a float id' => [['replaces' => [8812345.0]], 'lines[0].replaces[0]'],
            'an id twice' => [['replaces' => ['8812345', '8812345']], 'lines[0].replaces[1]'],
            'an id twice in another case' => [['replaces' => ['proto1-8812345', 'PROTO1-8812345']], 'lines[0].replaces[1]'],
            'the line itself' => [['replaces' => ['8812399']], 'lines[0].replaces[0]'],
            'a null in the list' => [['replaces' => ['8812345', null]], 'lines[0].replaces[1]'],
            'reason null' => [['replaces' => ['8812345'], 'reason' => null], 'lines[0].reason'],
            'reason a number' => [['replaces' => ['8812345'], 'reason' => 3], 'lines[0].reason'],
            'reason a list' => [['replaces' => ['8812345'], 'reason' => ['not_on_shelf']], 'lines[0].reason'],
            'reason true' => [['reason' => true], 'lines[0].reason'],
        ];
    }

    #[DataProvider('bad')]
    public function testABadShapeIsRefusedNamingTheField(array $line, string $field): void
    {
        try {
            SnapshotBody::parse(self::raw($line), self::now());
            self::fail('accepted');
        } catch (CwException $e) {
            self::assertSame(['bad_snapshot', 400, $field], [$e->errorCode, $e->httpStatus, $e->detail['field'] ?? null]);
            self::assertStringNotContainsString('jane', strtolower($e->getMessage()), 'a refusal never repeats the content');
        }
    }

    public function testTheThreeShopsNumberShapesAndAProtoPrefixAreTaken(): void
    {
        // Vape and Go 7 digits, Vape Big 5, Electrofag 4, and a proto copy's prefix
        foreach ([['1567469', '8812399', '8812345'], ['15674', '88123', '88124'], ['1567', '8812', '8813'], ['proto1-1567469', 'proto1-8812399', 'proto1-8812345']]
            as [$sub, $b, $a]) {
            $p = SnapshotBody::parse(self::raw(['replaces' => [$a], 'reason' => 'not_on_shelf'], $b, $sub), self::now());
            self::assertSame([$a], $p['lines'][0]['replaces'] ?? null, $sub);
        }
    }

    public function testAJsonObjectWhereTheListBelongsIsRefusedAsTheListsOwnShape(): void
    {
        // {"0": "8812345"} decodes to a PHP list: refused from the JSON's own shape, as the lines and parcels are
        $json = (string) json_encode(self::raw(['replaces' => new \stdClass()]));
        $json = str_replace('"replaces":{}', '"replaces":{"0":"8812345"}', $json);
        try {
            SnapshotBody::checkJsonShapes($json);
            self::fail('accepted');
        } catch (CwException $e) {
            self::assertSame('lines[0].replaces', $e->detail['field'] ?? null);
        }
        SnapshotBody::checkJsonShapes((string) json_encode(self::raw(['replaces' => ['8812345']])));
        SnapshotBody::checkJsonShapes((string) json_encode(self::raw()));
        self::assertTrue(true);
    }
}
