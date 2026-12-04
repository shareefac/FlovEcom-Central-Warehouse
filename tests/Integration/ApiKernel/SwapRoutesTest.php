<?php

declare(strict_types=1);

namespace CW\Tests\Integration\ApiKernel;

use CW\Tests\Support\ApiKernelTestCase;

/**
 * The swap release through the real /v1 kernel (docs/decisions.md SW13, SW21-SW23; DESIGN D1.2, D1.3, D5, D7):
 *  - the cancel's optional `reason`: one word, any other string kept as other, a non-string 400 naming it; an orders_only shop's is ignored
 *    (never part of its request); absent: the request as before;
 *  - POST /v1/stock/peek {variant_ids}: per variant of the calling store, shelf (on hand, signed) and on_way (incoming) in LISTING units, summed
 *    over its sellable warehouse; both null for a variant not linked or another store's; every mode; no Idempotency-Key needed; nothing written;
 *    an orders_only store is refused (403).
 * Seen failing on 1ebf6492 on its assertions (no route: 404; the reason ignored).
 */
final class SwapRoutesTest extends ApiKernelTestCase
{
    /** @return array<string, string> unit => result|outcome */
    private static function results(array $d): array
    {
        $out = [];
        foreach ($d['units'] as $u) {
            $out[$u['unit_id']] = $u['result'] . (isset($u['outcome']) ? '|' . $u['outcome'] : '');
        }
        return $out;
    }

    public function testTheCancelReasonIsTakenOnTheRouteAndCheckedStrictly(): void
    {
        [$site, $key] = $this->apiSite('vapeandgo', 'live');
        $sku = $this->item('backorder', 0);
        $this->listing($site, '40123', $sku);
        $this->commit($site, '1567469', [self::line('40123', '8812345', '8812346', '8812347')]);
        $r = self::data($this->call('POST', '/v1/reservations/1567469/cancel', $key, ['unit_ids' => ['8812345'], 'restockable' => false, 'reason' => 'not_on_shelf']));
        self::assertSame(['8812345' => 'cancelled|on_its_way'], self::results($r));
        // any other word: other (as before: written off at once)
        $r = self::data($this->call('POST', '/v1/reservations/1567469/cancel', $key, ['unit_ids' => ['8812346'], 'restockable' => false, 'reason' => 'Jane Smith']));
        self::assertSame(['8812346' => 'cancelled|written_off'], self::results($r));
        self::assertSame('reason_other', self::$db->value("SELECT note FROM stock_ledger WHERE unit_id = '8812346' AND movement_type = 'cancel'"),
            'no free text is ever kept: the word other');
        foreach ([null, 3, true, ['not_on_shelf']] as $bad) {
            $e = self::envelope($this->call('POST', '/v1/reservations/1567469/cancel', $key, ['unit_ids' => ['8812347'], 'restockable' => false, 'reason' => $bad]),
                400, 'bad_request');
            self::assertSame('reason', $e['data']['field'] ?? null, (string) json_encode($e));
        }
        self::assertSame('allocated', $this->unitState($site, '8812347'), 'a refused cancel moves nothing');
    }

    public function testAnOrdersOnlyShopsReasonIsIgnored(): void
    {
        [$hy, $key] = $this->apiSite('hayativapes', 'live');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$hy->channelId]);
        $sku = $this->item('strict', 4);
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
        self::data($this->call('POST', '/v1/reservations/W1.1/commit', $key, ['lines' => [self::line($code, 'W1.1.1')], 'origin' => 'unreserved']));
        $idem = $this->key('hy');
        $r = self::data($this->call('POST', '/v1/reservations/W1.1/cancel', $key, ['unit_ids' => ['W1.1.1'], 'restockable' => false, 'reason' => 'not_on_shelf'], $idem));
        self::assertSame(['W1.1.1' => 'cancelled|written_off'], self::results($r), 'untouched: the cancel rule as before');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'not_on_shelf'"));
        self::assertNull(self::$db->value("SELECT note FROM stock_ledger WHERE unit_id = 'W1.1.1' AND movement_type = 'cancel'"));
        // the reason is no part of its request: the same key with another reason (or none) is the stored answer
        foreach (['damaged', null] as $other) {
            $again = $this->call('POST', '/v1/reservations/W1.1/cancel', $key, ['unit_ids' => ['W1.1.1'], 'restockable' => false] + ($other === null ? [] : ['reason' => $other]),
                $idem);
            self::assertSame(200, $again->status, $again->json());
        }
    }

    public function testPeekGivesShelfAndOnTheWayInListingUnitsForTheStoresOwnVariantsOnly(): void
    {
        [$site, $key] = $this->apiSite('vapeandgo', 'off'); // every mode: off too
        [$other] = $this->apiSite('vapebig', 'live');
        $a = $this->item('strict', 13);
        $neg = $this->item('backorder', 0);
        $this->listing($site, '40123', $a);
        $this->listing($site, '40124', $a, 6); // a pack of six
        $this->listing($site, '40125', null); // not linked
        $this->listing($site, '40126', $neg);
        $this->listing($other, '50001', $a); // another store's variant
        // on hand -1 at MAIN for $neg (a backorder sold): its shelf is signed
        $this->commit($site, '1', [self::line('40126', '9001')]);
        $this->ok($this->ship($site, '1', ['9001']));
        $seq = (int) self::$db->value('SELECT COALESCE(MAX(seq), 0) FROM stock_change');
        $ledger = $this->ledgerCount();
        $r = $this->call('POST', '/v1/stock/peek', $key, ['variant_ids' => ['40123', 40124, '40125', '40126', '50001', '99999', '40123']], '');
        $d = self::data($r);
        self::assertEquals([
            ['variant_id' => '40123', 'shelf' => 13, 'on_way' => 0],
            ['variant_id' => '40124', 'shelf' => 2, 'on_way' => 0], // floor(13 / 6)
            ['variant_id' => '40125', 'shelf' => null, 'on_way' => null], // not linked
            ['variant_id' => '40126', 'shelf' => -1, 'on_way' => 0],
            ['variant_id' => '50001', 'shelf' => null, 'on_way' => null], // another store's: none of this store's
            ['variant_id' => '99999', 'shelf' => null, 'on_way' => null], // unknown
        ], $d['variants'], 'in the order asked, a variant asked twice answered once');
        self::assertSame($ledger, $this->ledgerCount(), 'nothing booked');
        self::assertSame($seq, (int) self::$db->value('SELECT COALESCE(MAX(seq), 0) FROM stock_change'), 'no feed row');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM idempotency WHERE path LIKE '%peek%'"), 'no idempotency row');
        // with an Idempotency-Key it answers the same (the key is not stored)
        self::assertSame($d, self::data($this->call('POST', '/v1/stock/peek', $key, ['variant_ids' => ['40123', 40124, '40125', '40126', '50001', '99999', '40123']])));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM idempotency WHERE path LIKE '%peek%'"));
    }

    public function testPeekCountsStockOnItsWay(): void
    {
        [$site, $key] = $this->apiSite('vapeandgo', 'live');
        $a = $this->item('strict', 1);
        $this->listing($site, '40123', $a);
        $number = \CW\Tests\Support\Documents\FixtureDocuments::posted(self::$db, 9301, 'ADJ', 1);
        self::$db->transaction(fn (): array => $this->moves->bookForDocument(self::staff(), ['document_id' => 9301, 'doc_ref' => $number], 'doc:9301:post',
            [['type' => 'incoming', 'warehouse' => 'MAIN', 'lines' => [['document_line' => 1, 'sku_id' => $a, 'qty' => 7]]]]));
        self::assertEquals([['variant_id' => '40123', 'shelf' => 1, 'on_way' => 7]],
            self::data($this->call('POST', '/v1/stock/peek', $key, ['variant_ids' => ['40123']], ''))['variants']);
    }

    /** The core invariants (J1 / J4: incoming without its invoice's arrival rows are the invoices' to check, as IncomingStockTest leaves them). */
    protected function assertPostConditions(): void
    {
        self::assertSame([], array_values(array_filter(\CW\Invariants::check(self::$db), static fn (string $v): bool => !str_starts_with($v, 'J1 ')
            && !str_starts_with($v, 'J4 '))), 'invariants violated');
    }

    public function testPeekIsStrictAndBounded(): void
    {
        [, $key] = $this->apiSite('vapeandgo', 'live');
        foreach ([['variant_ids' => []], ['variant_ids' => array_map('strval', range(1, 201))], ['variant_ids' => '40123'], ['variant_ids' => null], new \stdClass(),
            ['variant_ids' => ['40 123']], ['variant_ids' => [str_repeat('9', 65)]], ['variant_ids' => [-1]], ['variant_ids' => [1.5]], ['variant_ids' => [['40123']]]] as $i => $body) {
            $r = $this->call('POST', '/v1/stock/peek', $key, $body, '');
            self::envelope($r, 400, 'bad_request');
        }
        // {"variant_ids": {}} decodes as an empty list; {"variant_ids": {"0": "1"}} as a list: both refused from the JSON's own shape
        foreach (['{"variant_ids":{}}', '{"variant_ids":{"0":"40123"}}'] as $raw) {
            self::envelope($this->call('POST', '/v1/stock/peek', $key, null, '', ['Content-Type' => 'application/json'], $raw), 400, 'bad_request');
        }
        self::assertCount(200, self::data($this->call('POST', '/v1/stock/peek', $key, ['variant_ids' => array_map('strval', range(1, 200))], ''))['variants']);
    }

    /** @return array<string, mixed> a sub order of 1567469 with $n replacement lines (made-up numbers) */
    private static function subBody(int $n, array $over = []): array
    {
        $lines = [];
        for ($i = 0; $i < max(1, $n); $i++) {
            $lines[] = ['line_id' => (string) (8812400 + $i), 'variant_id' => '40124', 'qty' => 1, 'price_inc' => 0, 'discount_inc' => 0, 'cancelled' => false,
                'refund_inc' => 0, 'free' => true] + ($i < $n ? ['replaces' => [(string) (8812345 + $i)], 'reason' => 'not_on_shelf'] : []);
        }
        return $over + ['v' => 1, 'version' => 1763586245123, 'order_no' => '1567470', 'status' => 'completed', 'placed_at' => '2026-11-19T21:04:05Z',
            'paid_at' => '2026-11-19T21:05:00Z', 'gateway' => 'office', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => '1567469', 'lines' => $lines,
            'delivery' => null, 'order_refund_inc' => 0, 'grand_inc' => 0, 'parcels' => []];
    }

    /**
     * Round 1 (Codex 2; the seam with connector 0.4.22, LEAD_DECISIONS_R1 "links_kept"): a snapshot answer says how many lines of the body CW
     * holds `replaces` for (stored and same); none for a body without links or an older version (a CW before this release says none either).
     */
    public function testTheSnapshotAnswerSaysHowManyLinksCwKept(): void
    {
        [$site, $key] = $this->apiSite('vapeandgo', 'live');
        self::$db->exec("INSERT INTO reservation (channel_id, order_ref, status, committed_at, created_at) VALUES (?, '1500000', 'committed', ?, ?)",
            [$site->channelId, '2026-10-28 10:28:00.000000', '2026-10-28 10:28:00.000000']);
        $uri = '/v1/orders/1567470/snapshot';
        self::assertEquals(['result' => 'stored', 'version' => 1763586245123, 'links_kept' => 2], self::data($this->call('PUT', $uri, $key, self::subBody(2))));
        self::assertEquals(['result' => 'same', 'version' => 1763586245123, 'links_kept' => 2], self::data($this->call('PUT', $uri, $key, self::subBody(2))),
            'the same content again: same, and the links are held');
        self::assertEquals(['result' => 'same', 'version' => 1763586245200, 'links_kept' => 2],
            self::data($this->call('PUT', $uri, $key, self::subBody(2, ['version' => 1763586245200]))), 'a newer version of the same content');
        self::assertEquals(['result' => 'older_ignored', 'version' => 1763586245200], self::data($this->call('PUT', $uri, $key, self::subBody(1, ['version' => 5]))),
            'an older version: nothing kept from it, no count');
        self::assertEquals(['result' => 'stored', 'version' => 1763586245300], self::data($this->call('PUT', $uri, $key, self::subBody(0, ['version' => 1763586245300]))),
            'a body without links: no count');
        // (compared as maps: the answer's keys come in canonical order) the money rule off changes nothing of it: stored is stored
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('off') WHERE setting_key = 'profit.swap_rule'");
        self::assertEquals(['result' => 'stored', 'version' => 1763586245400, 'links_kept' => 1], self::data($this->call('PUT', $uri, $key, self::subBody(1, ['version' => 1763586245400]))));
    }

    public function testPeekIsRefusedToAnOrdersOnlyShop(): void
    {
        [$hy, $key] = $this->apiSite('hayativapes', 'live');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$hy->channelId]);
        self::envelope($this->call('POST', '/v1/stock/peek', $key, ['variant_ids' => ['1']], ''), 403, 'not_for_this_channel');
    }
}
