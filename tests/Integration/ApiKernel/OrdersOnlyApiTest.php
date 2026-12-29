<?php

declare(strict_types=1);

namespace CW\Tests\Integration\ApiKernel;

use CW\Api\Response;
use CW\Caller;
use CW\Clock;
use CW\Tests\Support\ApiKernelTestCase;

/**
 * CW-1145 (0089, docs/decisions.md HY1-HY10; PLAN v3 4.2, 9 "CW"): an orders_only channel (Hayati Vapes, `hayativapes`) through the real
 * /v1 kernel. Written against the plan's API only (the connector builds against the same): the route allow-list (a negative test per
 * route, and the units read refused to a website), the per-unit commit (a code linked, a merged code followed to the kept item, an unknown
 * code and a shop's own item refused with a staff exception, the other units recorded), `paid_import`, the ship's note and the late ship's
 * count review, the unship rules under the balance lock (needs_count, after the count only the hold returns, undo and counted_since), and
 * the read route with its count history. Literals only (no class of the release is named), so the file runs on the base and fails there
 * on its assertions (red first).
 *
 * The kernel's Reservations reads the REAL clock, so the stock tests' clock is moved to now and every reported time is relative to it.
 * CW-1224 (docs/decisions.md HS2), changed on purpose: the item stock read POST /v1/items/stock is one of its routes now (open in mode off,
 * refused to a website like the units read); peek and order-discounts are named among the routes it is still refused.
 * CW-1327 (docs/decisions.md RW1), changed on purpose: the return is one of its routes now (OrdersOnlyReturnTest).
 */
final class OrdersOnlyApiTest extends ApiKernelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Clock::now(); // Movements (the counts) and the API agree on "now"
    }

    /** @return array{0: Caller, 1: string} the Hayati channel (kind orders_only, as bin/create_channel.php --kind=orders_only makes it) and its key */
    private function hayati(string $mode = 'shadow'): array
    {
        [$site, $key] = $this->apiSite('hayativapes', $mode);
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$site->channelId]);
        return [$site, $key];
    }

    private static function code(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    private static function ago(int $seconds): string
    {
        return (new \DateTimeImmutable('@' . (time() - $seconds)))->format('Y-m-d\TH:i:s\Z');
    }

    /** @param list<array<string, mixed>> $lines */
    private function commitHy(string $key, string $ref, array $lines, string $origin = 'unreserved', ?string $idem = null): Response
    {
        return $this->call('POST', "/v1/reservations/{$ref}/commit", $key, ['lines' => $lines, 'origin' => $origin], $idem);
    }

    /** @param array<string, mixed> $body */
    private function post(string $key, string $ref, string $op, array $body, ?string $idem = null): Response
    {
        return $this->call('POST', "/v1/reservations/{$ref}/{$op}", $key, $body, $idem);
    }

    /** @return array<string, string> unit id => result */
    private static function results(Response $r): array
    {
        $out = [];
        foreach (self::data($r)['units'] as $u) {
            $out[(string) $u['unit_id']] = (string) $u['result'];
        }
        return $out;
    }

    private function unitOf(Caller $site, string $unit): ?string
    {
        return $this->unitState($site, $unit);
    }

    // ---- the route allow-list (HY2) -------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: string}> every route an orders_only channel may NOT call */
    public static function refusedRoutes(): array
    {
        return [
            'reserve' => ['POST', '/v1/reservations'],
            'release' => ['POST', '/v1/reservations/W1.1/release'],
            'uncancel' => ['POST', '/v1/reservations/W1.1/uncancel'],
            'opening_orders' => ['POST', '/v1/opening_orders'],
            'movements' => ['POST', '/v1/movements'],
            'relay reconciliations' => ['POST', '/v1/relay/reconciliations'],
            'relay modes' => ['POST', '/v1/relay/modes'],
            'changes' => ['GET', '/v1/changes'],
            'availability' => ['GET', '/v1/availability?variant_ids=1'],
            'snapshot' => ['GET', '/v1/snapshot'],
            'listings' => ['PUT', '/v1/listings'],
            'store-choices' => ['PUT', '/v1/store-choices'],
            'item-suggestions' => ['GET', '/v1/item-suggestions?q=abc'],
            'order snapshot' => ['PUT', '/v1/orders/W1/snapshot'],
            'purchasing' => ['GET', '/v1/purchasing'],
            // CW-1224 (HS2): the item stock read is ITS route now; every other read of stock stays refused (named here on purpose)
            'stock peek' => ['POST', '/v1/stock/peek'],
            'order discounts' => ['POST', '/v1/order-discounts'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedRoutes')]
    public function testAnOrdersOnlyChannelIsRefusedEveryOtherRoute(string $method, string $path): void
    {
        [, $key] = $this->hayati();
        $r = $this->call($method, $path, $key, ['x' => 1]);
        self::envelope($r, 403, 'not_for_this_channel');
        self::assertSame('shadow', self::header($r, 'X-CW-Channel-Mode'), 'authenticated: the mode header is on the refusal');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM idempotency'), 'nothing stored under the key');
    }

    public function testItsOwnRoutesAreOpenAndTheUnitsReadIsRefusedToAWebsite(): void
    {
        [, $key] = $this->hayati('off');
        $h = self::data($this->call('GET', '/v1/health', $key));
        self::assertSame(['hayativapes', 'off'], [$h['channel'], $h['mode']]);
        // its read route answers in any mode: an unknown ref is 404, never channel_off or a refusal
        self::envelope($this->call('GET', '/v1/reservations/W9.1/units', $key), 404, 'unknown_order');
        // its stock routes follow the off gate like any site's (409), never 403
        foreach (['commit', 'ship', 'unship', 'cancel', 'return'] as $op) {
            self::envelope($this->post($key, 'W9.1', $op, ['unit_ids' => ['W9.1.1'], 'lines' => [], 'restockable' => true, 'at' => self::ago(10)]), 409, 'channel_off');
        }
        $hb = $this->call('POST', '/v1/heartbeat', $key, ['outbox_depth' => 0]);
        self::assertNotSame(403, $hb->status, 'the heartbeat is one of its routes: ' . $hb->json());
        // CW-1224 (HS2): its item stock read answers in any mode (off too), without an Idempotency-Key
        $st = $this->call('POST', '/v1/items/stock', $key, ['codes' => ['CW-999999']], '');
        self::assertSame(200, $st->status, 'the item stock read is one of its routes: ' . $st->json());

        [, $vpg] = $this->apiSite('vpg', 'live');
        self::envelope($this->call('GET', '/v1/reservations/W9.1/units', $vpg), 403, 'not_for_this_channel');
        // a website has the feed: the item stock read is refused to it like the units read
        self::envelope($this->call('POST', '/v1/items/stock', $vpg, ['codes' => ['CW-999999']], ''), 403, 'not_for_this_channel');
        // a website's routes are as before
        self::envelope($this->call('GET', '/v1/reservations/W9.1/release', $vpg), 405, 'method_not_allowed');
    }

    // ---- the commit, per unit (HY3-HY5, HY9) ----------------------------------------------------------------------------------------

    public function testTheCommitLinksEachUnitByItsCodeFollowsAMergeAndRefusesWhatItCannotIdentify(): void
    {
        [$hy, $key] = $this->hayati();
        $vb = $this->site('vapebig', 'live');
        $a = $this->item('strict', 10);
        $kept = $this->item('strict', 5);
        $old = $this->item('strict', 0);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $old]);
        $own = $this->item('strict', 3);
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, '2026-11-01 00:00:00', "
            . "'Vape Big own', 'test', '2026-11-01 00:00:00')", [$own, $vb->channelId]);
        [$ca, $ck, $co, $cown] = [self::code($a), self::code($kept), self::code($old), self::code($own)];

        $idem = $this->key('hy');
        $r = $this->commitHy($key, 'W100.1', [self::line($ca, 'W100.1.1', 'W100.1.2'), self::line($co, 'W100.2.1'), self::line('CW-999999', 'W100.3.1'),
            self::line(strtolower($cown), 'W100.4.1')], 'unreserved', $idem);
        $d = self::data($r);
        self::assertSame('committed', $d['result']);
        // (a stored answer comes back with its keys in canonical order: compared as maps)
        self::assertEquals([
            ['unit_id' => 'W100.1.1', 'result' => 'allocated', 'sku_code' => $ca, 'units_per_item' => 1],
            ['unit_id' => 'W100.1.2', 'result' => 'allocated', 'sku_code' => $ca, 'units_per_item' => 1],
            ['unit_id' => 'W100.2.1', 'result' => 'allocated', 'sku_code' => $ck, 'units_per_item' => 1, 'alias_of' => $co],
            ['unit_id' => 'W100.3.1', 'result' => 'not_linked', 'sku_code' => null, 'units_per_item' => null, 'reason' => 'unknown_item'],
            ['unit_id' => 'W100.4.1', 'result' => 'not_linked', 'sku_code' => null, 'units_per_item' => null, 'reason' => 'own_item'],
        ], $d['units']);
        $this->assertBal(10, 2, 0, $a);
        $this->assertBal(5, 1, 0, $kept, 'MAIN');
        $this->assertBal(3, 0, 0, $own);
        self::assertSame(['W100.1.1', 'W100.1.2', 'W100.2.1'], array_map('strval', self::$db->column(
            'SELECT unit_id FROM reservation_unit WHERE channel_id = ? ORDER BY unit_id', [$hy->channelId])), 'a unit CW cannot link is not recorded');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM reservation_unit WHERE channel_id = ? AND sku_id IS NULL', [$hy->channelId]));
        self::assertSame([[$ca, $a, 1, 'mapped'], [$co, $kept, 1, 'mapped']], array_map(static fn (array $l): array => [(string) $l['external_variant_id'],
            (int) $l['sku_id'], (int) $l['units_per_item'], (string) $l['status']], self::$db->all(
            'SELECT external_variant_id, sku_id, units_per_item, status FROM channel_listing WHERE channel_id = ? ORDER BY external_variant_id', [$hy->channelId])),
            'one listing per code, linked by CW (the merged code to the kept item); none for a code CW cannot link');
        self::assertSame(2, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'listing.orders_only_link'"), 'each link audited');
        self::assertEqualsCanonicalizing([['W100.1', 'CW-999999', 'unknown_item', 1, 'open'], ['W100.1', $cown, 'own_item', 1, 'open']], array_map(static fn (array $e): array => [
            (string) $e['order_ref'], (string) $e['item_code'], (string) $e['reason'], (int) $e['units'], (string) $e['status']],
            self::$db->all('SELECT order_ref, item_code, reason, units, status FROM orders_only_exception WHERE channel_id = ? ORDER BY item_code', [$hy->channelId])),
            'a staff exception per code CW could not link');
        // the same key replays the same answer
        self::assertSame($d, self::data($this->commitHy($key, 'W100.1', [self::line($ca, 'W100.1.1', 'W100.1.2'), self::line($co, 'W100.2.1'),
            self::line('CW-999999', 'W100.3.1'), self::line(strtolower($cown), 'W100.4.1')], 'unreserved', $idem)));

        // the parcel of A and the merged code: both ship, the merged one on the KEPT item (where the 3 shops read it)
        self::assertSame(['W100.1.1' => 'shipped', 'W100.2.1' => 'shipped'], self::results($this->post($key, 'W100.1', 'ship',
            ['unit_ids' => ['W100.1.1', 'W100.2.1'], 'dispatched_at' => self::ago(120), 'note' => 'wpa:100'])));
        $this->assertBal(9, 1, 0, $a);
        $this->assertBal(4, 0, 0, $kept);

        // the shop's own mark ends: the connector's next commit (a new ref) records the unit, and the exception of that code closes
        self::$db->exec("UPDATE item_owner SET to_at = '2026-11-02 00:00:00', remove_reason = 'not own', removed_actor = 'test' WHERE sku_id = ?", [$own]);
        self::assertSame(['W100.4.2' => 'allocated'], self::results($this->commitHy($key, 'W100.2', [self::line($cown, 'W100.4.2')])));
        $this->assertBal(3, 1, 0, $own);
        self::assertSame(['closed', 'linked by W100.2'], array_values(array_map('strval', (array) self::$db->one(
            'SELECT status, closed_note FROM orders_only_exception WHERE item_code = ?', [$cown]))));
        self::assertSame('open', self::$db->value("SELECT status FROM orders_only_exception WHERE item_code = 'CW-999999'"));

        // nothing linkable: nothing recorded but the exception (no reservation)
        $none = self::data($this->commitHy($key, 'W101.1', [self::line('CW-999998', 'W101.1.1')]));
        self::assertSame(['not_linked', 'none'], [$none['result'], $none['status']]);
        self::assertNull(self::$db->value('SELECT id FROM reservation WHERE channel_id = ? AND order_ref = ?', [$hy->channelId, 'W101.1']));
        // a ref already committed answers as it always did
        self::assertSame('already_committed', self::data($this->commitHy($key, 'W100.1', [self::line($ca, 'W100.9.1')]))['result']);
    }

    public function testACommitWithAHoldOriginIsRefusedAndAShortItemIsAPaidImport(): void
    {
        [$hy, $key] = $this->hayati();
        $a = $this->item('strict', 0);
        self::envelope($this->commitHy($key, 'W300.1', [self::line(self::code($a), 'W300.1.1')], 'reserved'), 400, 'bad_origin');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM reservation WHERE channel_id = ?', [$hy->channelId]));
        $d = self::data($this->commitHy($key, 'W300.2', [self::line(self::code($a), 'W300.2.1')]));
        self::assertEquals([['sku_code' => self::code($a), 'kind' => 'paid_import', 'shortfall' => 1, 'available_after' => -1]], $d['oversell']);
        self::assertSame('paid_import', self::$db->value('SELECT kind FROM oversell_event WHERE channel_id = ?', [$hy->channelId]));
    }

    // ---- ship: the note, the late report (HY10) -------------------------------------------------------------------------------------

    public function testTheShipKeepsItsNoteAndALateShipOpensACountReview(): void
    {
        [$hy, $key] = $this->hayati();
        $a = $this->item('strict', 10);
        $ca = self::code($a);
        self::data($this->commitHy($key, 'W200.1', [self::line($ca, 'W200.1.1', 'W200.1.2')]));
        self::assertSame(['W200.1.1' => 'shipped'], self::results($this->post($key, 'W200.1', 'ship',
            ['unit_ids' => ['W200.1.1'], 'dispatched_at' => self::ago(1200), 'note' => 'wpa:7'])));
        $this->assertBal(9, 1, 0, $a);
        self::assertSame(['wpa:7', 'wpa:7'], array_map('strval', self::$db->column("SELECT doc_ref FROM stock_ledger WHERE channel_id = ? AND unit_id = 'W200.1.1' "
            . "AND movement_type = 'ship' ORDER BY id", [$hy->channelId])), 'both ship rows carry the parcel note');
        // a count at -5 min; a dispatch reported at -15 min: the count already had it off the shelf
        $this->book('count', $a, 9, 'MAIN', self::ago(300));
        self::assertSame(['W200.1.2' => 'shipped_pre_count'], self::results($this->post($key, 'W200.1', 'ship',
            ['unit_ids' => ['W200.1.2'], 'dispatched_at' => self::ago(900), 'note' => 'wpa:8'])));
        $this->assertBal(9, 0, 0, $a);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'orders_only_late' AND sku_id = ? AND status = 'open'", [$a]));
        // a website's ship takes no note
        [$vpgSite, $vpg] = $this->apiSite('vpg', 'live');
        $this->listing($vpgSite, 'V1', $a);
        $this->ok($this->commit($vpgSite, 'O1', [self::line('V1', 'u1')], 'unreserved'));
        self::envelope($this->post($vpg, 'O1', 'ship', ['unit_ids' => ['u1'], 'dispatched_at' => self::ago(60), 'note' => 'x']), 400, 'bad_request');
    }

    // ---- unship under the balance lock (HY10) ---------------------------------------------------------------------------------------

    /** @return array{0: Caller, 1: string, 2: int} a Hayati order W400.1 of 4 units of one item (10 on hand), all shipped 2 hours ago */
    private function shipped(): array
    {
        [$hy, $key] = $this->hayati();
        $a = $this->item('strict', 10);
        self::data($this->commitHy($key, 'W400.1', [self::line(self::code($a), 'W400.1.1', 'W400.1.2', 'W400.1.3', 'W400.1.4')]));
        self::assertSame(array_fill_keys(['W400.1.1', 'W400.1.2', 'W400.1.3', 'W400.1.4'], 'shipped'), self::results($this->post($key, 'W400.1', 'ship',
            ['unit_ids' => ['W400.1.1', 'W400.1.2', 'W400.1.3', 'W400.1.4'], 'dispatched_at' => self::ago(7200), 'note' => 'wpa:1'])));
        $this->assertBal(6, 0, 0, $a);
        return [$hy, $key, $a];
    }

    public function testAnUnshipWithoutACountBetweenIsTheNormalRule(): void
    {
        [$hy, $key, $a] = $this->shipped();
        self::assertSame(['W400.1.1' => 'unshipped'], self::results($this->post($key, 'W400.1', 'unship',
            ['unit_ids' => ['W400.1.1'], 'at' => self::ago(600), 'earliest' => self::ago(1800)])));
        $this->assertBal(7, 1, 0, $a);
        self::assertSame('allocated', $this->unitOf($hy, 'W400.1.1'));
    }

    public function testACountBetweenEarliestAndAtChangesNothingUntilTheItemIsCountedThenOnlyTheHoldReturns(): void
    {
        [$hy, $key, $a] = $this->shipped();
        $this->book('count', $a, 6, 'MAIN', self::ago(1200)); // between the cancel start (-30 min) and the cancel (-10 min)
        $before = $this->ledgerCount();
        self::assertSame(['W400.1.1' => 'needs_count'], self::results($this->post($key, 'W400.1', 'unship',
            ['unit_ids' => ['W400.1.1'], 'at' => self::ago(600), 'earliest' => self::ago(1800)])));
        $this->assertBal(6, 0, 0, $a);
        self::assertSame('shipped', $this->unitOf($hy, 'W400.1.1'));
        self::assertSame($before, $this->ledgerCount(), 'no ledger row');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'orders_only_return' AND status = 'open' AND sku_id = ?", [$a]));
        // a missing `at` and an `at` before the dispatch: the same case (needs_count, one review per unit and dispatch), never a 400
        self::assertSame(['W400.1.2' => 'needs_count'], self::results($this->post($key, 'W400.1', 'unship', ['unit_ids' => ['W400.1.2']])));
        self::assertSame(['W400.1.3' => 'needs_count'], self::results($this->post($key, 'W400.1', 'unship', ['unit_ids' => ['W400.1.3'], 'at' => self::ago(9000)])));
        $this->assertBal(6, 0, 0, $a);
        // staff count the item (the goods are back: 7); the next try: only the hold returns, on hand stays the count's
        $this->book('count', $a, 7, 'MAIN', self::ago(60));
        self::assertSame(['W400.1.1' => 'unshipped_pre_count'], self::results($this->post($key, 'W400.1', 'unship',
            ['unit_ids' => ['W400.1.1'], 'at' => self::ago(600), 'earliest' => self::ago(1800)])));
        $this->assertBal(7, 1, 0, $a);
        self::assertSame('allocated', $this->unitOf($hy, 'W400.1.1'));
        self::assertSame('resolved', self::$db->value("SELECT status FROM count_review WHERE source = 'orders_only_return' AND ref = ?",
            ["{$hy->channelId}:W400.1:W400.1.1"]));
    }

    /** R1 (Codex #2): a count TAKEN before the return's event but POSTED after CW asked does not clear the review; one taken after it does. */
    public function testACountTakenBeforeTheReturnButPostedAfterTheAskLeavesTheReviewOpen(): void
    {
        [$hy, $key, $a] = $this->shipped();
        $this->book('count', $a, 6, 'MAIN', self::ago(1500)); // 25 min ago: between the cancel start (-30) and the cancel (-20)
        $body = ['unit_ids' => ['W400.1.1'], 'at' => self::ago(1200), 'earliest' => self::ago(1800)];
        self::assertSame(['W400.1.1' => 'needs_count'], self::results($this->post($key, 'W400.1', 'unship', $body)));
        // a count taken 22 minutes ago (before the cancel at -20) is posted only now: it may not have the returned unit
        $this->book('count', $a, 6, 'MAIN', self::ago(1320));
        self::assertSame(['W400.1.1' => 'needs_count'], self::results($this->post($key, 'W400.1', 'unship', $body)), 'the review stays open');
        $this->assertBal(6, 0, 0, $a);
        self::assertSame('shipped', $this->unitOf($hy, 'W400.1.1'));
        self::assertSame('open', self::$db->value("SELECT status FROM count_review WHERE source = 'orders_only_return' AND ref = ?", ["{$hy->channelId}:W400.1:W400.1.1"]));
        // a count taken after the cancel clears it: only the hold returns
        $this->book('count', $a, 7, 'MAIN', self::ago(60));
        self::assertSame(['W400.1.1' => 'unshipped_pre_count'], self::results($this->post($key, 'W400.1', 'unship', $body)));
        $this->assertBal(7, 1, 0, $a);
        self::assertSame('resolved', self::$db->value("SELECT status FROM count_review WHERE source = 'orders_only_return' AND ref = ?", ["{$hy->channelId}:W400.1:W400.1.1"]));
    }

    public function testAnUndoCancelsTheUnitInOneStepUnlessTheItemWasCountedSinceTheDispatch(): void
    {
        [$hy, $key, $a] = $this->shipped();
        self::assertSame(['W400.1.1' => 'cancelled'], self::results($this->post($key, 'W400.1', 'unship',
            ['unit_ids' => ['W400.1.1'], 'at' => self::ago(30), 'undo' => true])));
        $this->assertBal(7, 0, 0, $a);
        self::assertSame('cancelled', $this->unitOf($hy, 'W400.1.1'));
        // "never left": the undo's on-hand row carries the dispatch time, so a count after it does not add the unit a second time
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM stock_ledger l JOIN stock_ledger s ON s.unit_id = l.unit_id AND s.movement_type = 'ship' "
            . "AND s.bucket = 'on_hand' WHERE l.unit_id = 'W400.1.1' AND l.movement_type = 'unship' AND l.bucket = 'on_hand' AND l.effective_at = s.effective_at"));
        // counted since the dispatch: nothing moves, a count review
        $this->book('count', $a, 7, 'MAIN', self::ago(120));
        $before = $this->ledgerCount();
        self::assertSame(['W400.1.2' => 'counted_since'], self::results($this->post($key, 'W400.1', 'unship',
            ['unit_ids' => ['W400.1.2'], 'at' => self::ago(30), 'undo' => true])));
        $this->assertBal(7, 0, 0, $a);
        self::assertSame('shipped', $this->unitOf($hy, 'W400.1.2'));
        self::assertSame($before, $this->ledgerCount());
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM count_review WHERE source = 'orders_only_return' AND ref = ?", ["{$hy->channelId}:W400.1:W400.1.2"]));
        // a website's unship takes no earliest / undo
        [$vpgSite, $vpg] = $this->apiSite('vpg', 'live');
        $this->listing($vpgSite, 'V1', $a);
        self::envelope($this->post($vpg, 'O1', 'unship', ['unit_ids' => ['u1'], 'at' => self::ago(60), 'undo' => true]), 400);
    }

    public function testAnUndoOfAPreCountDispatchIsCountedSince(): void
    {
        [$hy, $key] = $this->hayati();
        $a = $this->item('strict', 10);
        self::data($this->commitHy($key, 'W500.1', [self::line(self::code($a), 'W500.1.1')]));
        $this->book('count', $a, 10, 'MAIN', self::ago(300));
        self::assertSame(['W500.1.1' => 'shipped_pre_count'], self::results($this->post($key, 'W500.1', 'ship',
            ['unit_ids' => ['W500.1.1'], 'dispatched_at' => self::ago(900), 'note' => 'wpa:5'])));
        self::assertSame(['W500.1.1' => 'counted_since'], self::results($this->post($key, 'W500.1', 'unship',
            ['unit_ids' => ['W500.1.1'], 'at' => self::ago(30), 'undo' => true])));
        $this->assertBal(10, 0, 0, $a);
        self::assertSame('shipped', $this->unitOf($hy, 'W500.1.1'));
    }

    // ---- the read route (HY6) -------------------------------------------------------------------------------------------------------

    public function testTheUnitsReadSaysEachUnitsStateDispatchRowsAndTheCountsSince(): void
    {
        [$hy, $key, $a] = $this->shipped();
        $this->book('count', $a, 6, 'MAIN', self::ago(1200));
        $idem = $this->key('ush');
        self::assertSame(['W400.1.1' => 'unshipped'], self::results($this->post($key, 'W400.1', 'unship',
            ['unit_ids' => ['W400.1.1'], 'at' => self::ago(600), 'earliest' => self::ago(900)], $idem)));
        $d = self::data($this->call('GET', '/v1/reservations/W400.1/units', $key));
        self::assertSame(['W400.1', 'committed'], [$d['order_ref'], $d['status']]);
        self::assertSame(['W400.1.1', 'W400.1.2', 'W400.1.3', 'W400.1.4'], array_column($d['units'], 'unit_id'));
        $u1 = $d['units'][0];
        self::assertSame(['allocated', self::code($a), 1, null], [$u1['state'], $u1['sku_code'], $u1['units_per_item'], $u1['dispatched_at']]);
        self::assertSame(['ship', 'unship'], array_column($u1['ledger'], 'type'));
        self::assertSame([false, false], array_column($u1['ledger'], 'pre_count'));
        self::assertSame($idem, $u1['ledger'][1]['key']);
        self::assertSame('wpa:1', $u1['ledger'][0]['note']);
        self::assertCount(1, $u1['counts'], 'the count after its dispatch');
        $u2 = $d['units'][1];
        self::assertSame('shipped', $u2['state']);
        self::assertNotNull($u2['dispatched_at']);
        self::assertSame(['ship'], array_column($u2['ledger'], 'type'));
        self::assertCount(1, $u2['counts']);
    }
}
