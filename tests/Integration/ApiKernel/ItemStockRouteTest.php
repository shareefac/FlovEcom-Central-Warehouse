<?php

declare(strict_types=1);

namespace CW\Tests\Integration\ApiKernel;

use CW\Api\Kernel;
use CW\Api\Request;
use CW\Api\Response;
use CW\Availability;
use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\ChannelAdmin;
use CW\Clock;
use CW\Ops\ChannelHealth;
use CW\OrdersOnlyCodes;
use CW\Tests\Support\ApiKernelTestCase;
use CW\Tests\Support\Documents\FixtureDocuments;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1224 (docs/decisions.md HS1-HS11; DESIGN D1, D5): POST /v1/items/stock through the real /v1 kernel. An orders_only shop (Hayati Vapes)
 * asks, per CW item code, the stock figure the three websites are told: `available` = SUM over the channel's sellable warehouse of
 * (on_hand + incoming - allocated - held), the feed's figure of a units_per_item 1 listing.
 *  - PARITY (decisive): in every state the tests can make (on hand, on its way, a held unit, an allocated unit, below zero, no balance row,
 *    a merged item, a blocked item card, policy stopped) a mapped u = 1 listing of a website on the same warehouse shows the SAME `available`
 *    in GET /v1/availability as the route; the route's `why` matches the website's `site.why` for a block and a stop; another shop's own item
 *    and an unknown code are null; the code is resolved by the commit's own rule (OrdersOnlyCodes::resolve);
 *  - the body is checked strictly (1-200 codes, strings of 1-32 printable characters, none twice, no other key, the JSON's own shape);
 *  - only an orders_only shop may ask (a website: 403 not_for_this_channel), in every mode; no Idempotency-Key needed, one sent is ignored;
 *  - nothing is written (no idempotency, listing, audit, feed, ledger or exception row) but the note of what was asked for (CW-1313, OI2);
 *  - the statements of one call do not grow with the number of codes (no query per code);
 *  - the answer is ONE moment: a commit by another session between two of its reads never shows (fix round 1, HS10);
 *  - the feed's own figure SQL is byte for byte what it was (the expression is shared, not copied);
 *  - an orders_only heartbeat may carry a `stock` object: accepted and stored as every heartbeat body is today (D5).
 * Literals only for the new route (no class of the release is named), so the file runs on the base (46b0eaf4) and fails there on its assertions.
 */
final class ItemStockRouteTest extends ApiKernelTestCase
{
    private const ROUTE = '/v1/items/stock';

    private int $staffSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Clock::now(); // the kernel's Reservations read the real clock (as OrdersOnlyApiTest)
    }

    /** The core invariants (J1 / J4: incoming without its invoice's arrival rows are the invoices' to check, as SwapRoutesTest leaves them). */
    protected function assertPostConditions(): void
    {
        self::assertSame([], array_values(array_filter(\CW\Invariants::check(self::$db), static fn (string $v): bool => !str_starts_with($v, 'J1 ')
            && !str_starts_with($v, 'J4 '))), 'invariants violated');
    }

    /** @return array{0: Caller, 1: string} the Hayati channel (kind orders_only) and its key */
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

    /** @param list<mixed> $codes */
    private function ask(string $key, array $codes, ?string $idem = ''): Response
    {
        return $this->call('POST', self::ROUTE, $key, ['codes' => $codes], $idem);
    }

    /** @return array<string, mixed> the route's one entry for $code */
    private function stockOf(string $key, string $code): array
    {
        $d = self::data($this->ask($key, [$code]));
        self::assertSame(['items', 'seq'], array_keys($d));
        self::assertCount(1, $d['items']);
        return $d['items'][0];
    }

    /** @return array<string, mixed> the website's listing view from GET /v1/availability */
    private function feedOf(string $key, string $variant): array
    {
        $d = self::data($this->call('GET', '/v1/availability?variant_ids=' . rawurlencode($variant), $key));
        self::assertCount(1, $d['listings']);
        return $d['listings'][0];
    }

    /**
     * THE parity check: the website's u = 1 listing $variant and the route's entry for $code show the same `available`; the entry is $expected
     * (entry()); $siteWhy: the website's `site.why` (its writer is on), when given.
     *
     * @param array<string, mixed> $expected
     */
    private function assertParity(string $siteKey, string $variant, string $hyKey, string $code, array $expected, ?string $siteWhy = null): void
    {
        $f = $this->feedOf($siteKey, $variant);
        $s = $this->stockOf($hyKey, $code);
        self::assertSame($expected, $s, "the route's entry for {$code}");
        self::assertSame(1, $f['units_per_item']);
        self::assertSame($f['available'], $s['available'], "parity: GET /v1/availability's {$variant} = the route's {$code}");
        if ($siteWhy !== null) {
            self::assertSame($siteWhy, $f['site']['why'] ?? null, "the website's site.why for {$variant}");
        }
    }

    /**
     * One entry of the answer. Its keys come in canonical (sorted) order, as every answer's of the API (Response::envelope canonicalises the
     * data): a reader takes them by name, never by position.
     *
     * @return array{available: ?int, code: string, item: ?string, sell: bool, why: string}
     */
    private static function entry(string $code, ?string $item, bool $sell, string $why, ?int $available): array
    {
        return ['available' => $available, 'code' => $code, 'item' => $item, 'sell' => $sell, 'why' => $why];
    }

    private function staffUser(string $role): Caller
    {
        $n = ++$this->staffSeq;
        $id = self::$db->insert('INSERT INTO staff_user (username, display_name, email, password_hash, is_active) VALUES (?, ?, ?, ?, 1)',
            ["{$role}{$n}@test.invalid", "{$role} {$n}", "{$role}{$n}@test.invalid", 'x']);
        self::$db->exec('INSERT INTO staff_role (staff_user_id, role) VALUES (?, ?)', [$id, $role]);
        return Caller::staff($id);
    }

    /** A 20 ml nicotine refill card, confirmed by a person: blocked for selling (I103, the 'sell' test SiteView uses). */
    private function blockedCard(int $sku): void
    {
        $cards = new ItemCards(self::$db);
        $editor = $this->staffUser('stock_controller');
        $r = $cards->save($editor, $sku, 0, ['product_type' => 'e_liquid', 'liquid_ml' => '20', 'nicotine_mg' => '6', 'duty_liable' => 'yes']);
        $cards->confirm($editor, $sku, $r['version'], true);
    }

    /** @return array<string, int> rows of every table a write would touch */
    private static function counts(): array
    {
        $out = [];
        foreach (['idempotency', 'channel_listing', 'audit_log', 'stock_change', 'stock_ledger', 'stock_balance', 'orders_only_exception', 'channel_health',
            'reservation', 'reservation_unit', 'oversell_event', 'count_review'] as $t) {
            $out[$t] = (int) self::$db->value("SELECT COUNT(*) FROM {$t}");
        }
        $out['balances'] = (int) self::$db->value('SELECT COALESCE(SUM(on_hand * 7 + incoming * 5 + allocated * 3 + held), 0) FROM stock_balance');
        return $out;
    }

    // ---- parity with the feed (decisive) -----------------------------------------------------------------------------------------------

    public function testTheFigureIsTheFeedsFigureOfAUnitListingInEveryState(): void
    {
        [$vpg, $vk] = $this->apiSite('vapeandgo', 'live');
        [, $hk] = $this->hayati();
        (new ChannelAdmin(self::$db))->configure('vapeandgo', null, null, 'tester', true, true); // the site writer on: site.why says blocked / stopped

        // on hand only
        $x = $this->item('strict', 10);
        $cx = self::code($x);
        $this->listing($vpg, 'V1', $x);
        $this->assertParity($vk, 'V1', $hk, $cx, self::entry($cx, $cx, true, 'ok', 10), 'strict');
        // stock in a warehouse that is no channel's sellable one: counted by neither
        $this->book('goods_in', $x, 2, 'UNSTAMPED');
        $this->assertParity($vk, 'V1', $hk, $cx, self::entry($cx, $cx, true, 'ok', 10));
        // on its way: a final supplier invoice's incoming (pack J, PJ1) IS counted
        $number = FixtureDocuments::posted(self::$db, 9301, 'ADJ', 1);
        self::$db->transaction(fn (): array => $this->moves->bookForDocument(self::staff(), ['document_id' => 9301, 'doc_ref' => $number], 'doc:9301:post',
            [['type' => 'incoming', 'warehouse' => 'MAIN', 'lines' => [['document_line' => 1, 'sku_id' => $x, 'qty' => 7]]]]));
        $this->assertParity($vk, 'V1', $hk, $cx, self::entry($cx, $cx, true, 'ok', 17));
        // a held unit (a website's checkout hold)
        $this->ok($this->reserve($vpg, 'O1', [self::line('V1', 'u1')]));
        self::assertSame(1, $this->bal($x)['held']);
        $this->assertParity($vk, 'V1', $hk, $cx, self::entry($cx, $cx, true, 'ok', 16));
        // an allocated unit (a Hayati paid order through its own commit)
        self::data($this->call('POST', '/v1/reservations/W1.1/commit', $hk, ['lines' => [self::line($cx, 'W1.1.1')], 'origin' => 'unreserved']));
        self::assertSame(1, $this->bal($x)['allocated']);
        $this->assertParity($vk, 'V1', $hk, $cx, self::entry($cx, $cx, true, 'ok', 15));
        // the hold paid (held -> allocated): the same figure
        $this->ok($this->commit($vpg, 'O1', [self::line('V1', 'u1')]));
        $this->assertBal(10, 2, 0, $x);
        $this->assertParity($vk, 'V1', $hk, $cx, self::entry($cx, $cx, true, 'ok', 15));

        // below zero: a back-order item sold and shipped with none on the shelf, then a Hayati order of it too
        $neg = $this->item('backorder', 0);
        $cn = self::code($neg);
        $this->listing($vpg, 'V2', $neg);
        $this->ok($this->commit($vpg, 'O2', [self::line('V2', 'u2')], 'unreserved'));
        $this->ok($this->ship($vpg, 'O2', ['u2'], self::ago(120)));
        $this->assertBal(-1, 0, 0, $neg);
        $this->assertParity($vk, 'V2', $hk, $cn, self::entry($cn, $cn, true, 'ok', -1), 'backorder');
        self::data($this->call('POST', '/v1/reservations/W2.1/commit', $hk, ['lines' => [self::line($cn, 'W2.1.1', 'W2.1.2')], 'origin' => 'unreserved']));
        $this->assertParity($vk, 'V2', $hk, $cn, self::entry($cn, $cn, true, 'ok', -3));

        // no balance row at all: 0 on both
        $none = self::makeSku('No stock yet');
        $c0 = self::code($none);
        self::assertNull(self::$db->value('SELECT 1 FROM stock_balance WHERE sku_id = ?', [$none]), 'the item has no balance row');
        $this->listing($vpg, 'V3', $none);
        $this->assertParity($vk, 'V3', $hk, $c0, self::entry($c0, $c0, true, 'ok', 0));

        // a merged item: the code is followed to the kept item (two hops too), as the commit follows it; the figure is the kept item's
        $kept = $this->item('strict', 5);
        $old = self::makeSku('Joined item');
        $older = self::makeSku('Joined earlier');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $old]);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$old, $older]);
        [$ck, $co, $coo] = [self::code($kept), self::code($old), self::code($older)];
        $this->listing($vpg, 'V4', $kept);
        $this->assertParity($vk, 'V4', $hk, $co, self::entry($co, $ck, true, 'ok', 5));
        $this->assertParity($vk, 'V4', $hk, $coo, self::entry($coo, $ck, true, 'ok', 5));
        $this->assertParity($vk, 'V4', $hk, strtolower($co), self::entry(strtolower($co), $ck, true, 'ok', 5));

        // a blocked item card: not for sale, the figure for the record (the same 'sell' test the website's site block uses)
        $b = $this->item('strict', 6);
        $cb = self::code($b);
        $this->listing($vpg, 'V5', $b);
        $this->blockedCard($b);
        $this->assertParity($vk, 'V5', $hk, $cb, self::entry($cb, $cb, false, 'blocked', 6), 'blocked');

        // policy stopped: not for sale, the figure for the record
        $s = $this->item('stopped', 4);
        $cs = self::code($s);
        $this->listing($vpg, 'V6', $s);
        self::assertSame('stopped', $this->feedOf($vk, 'V6')['state']);
        $this->assertParity($vk, 'V6', $hk, $cs, self::entry($cs, $cs, false, 'stopped', 4), 'stopped');
        // blocked AND stopped: blocked first (as SiteView::rule)
        $this->ok($this->stock->setPolicy(self::staff(), $b, 'stopped', $this->key('policy')));
        $this->assertParity($vk, 'V5', $hk, $cb, self::entry($cb, $cb, false, 'blocked', 6), 'blocked');

        // another shop's own item (CW-1153): no figure (the commit refuses it as own_item)
        $vb = $this->site('vapebig', 'live');
        $own = $this->item('strict', 3);
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, '2026-11-01 00:00:00', "
            . "'Vape Big own', 'test', '2026-11-01 00:00:00')", [$own, $vb->channelId]);
        $cown = self::code($own);
        self::assertSame(self::entry($cown, null, false, 'own_item', null), $this->stockOf($hk, $cown));

        // unknown codes (no such item, another form): null, as the feed's unknown variant is null
        $unknownFeed = $this->feedOf($vk, 'NOPE');
        foreach (['CW-999999', 'ABC', 'CW-12345', 'CW-000001X', '123456'] as $u) {
            $e = $this->stockOf($hk, $u);
            self::assertSame(self::entry($u, null, false, 'unknown_item', null), $e);
            self::assertSame($unknownFeed['available'], $e['available']);
        }

        // a merge chain that never ends (a loop): unknown, as the commit says
        $l1 = self::makeSku('Loop one');
        $l2 = self::makeSku('Loop two');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$l2, $l1]);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$l1, $l2]);
        $cl = self::code($l1);
        self::assertSame(self::entry($cl, null, false, 'unknown_item', null), $this->stockOf($hk, $cl));

        // ONE call of every code, in a mixed order: one entry per code, in the order asked, each as asked alone; item and why are the commit's rule
        $codes = ['CW-999999', $cs, strtolower($co), $cx, $cown, $c0, $cb, $coo, 'ABC', $cn, $cl, $co, '123456'];
        $d = self::data($this->ask($hk, $codes));
        self::assertSame($codes, array_column($d['items'], 'code'), 'in the order asked');
        $rule = OrdersOnlyCodes::resolve(self::$db, $codes, false);
        foreach ($codes as $i => $c) {
            self::assertSame($this->stockOf($hk, $c), $d['items'][$i], "{$c}: the same as asked alone");
            self::assertSame($rule[$c]['sku_code'], $d['items'][$i]['item'], "{$c}: the commit's item");
            self::assertSame($rule[$c]['reason'] ?? ($d['items'][$i]['sell'] ? 'ok' : $d['items'][$i]['why']), $d['items'][$i]['why'], "{$c}: the commit's reason");
        }
        self::assertIsInt($d['seq']);
        self::assertSame((int) self::$db->value('SELECT COALESCE(MAX(seq), 0) FROM stock_change'), $d['seq'], 'the feed head at the read');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = NULL WHERE id IN (?, ?)', [$l1, $l2]);
    }

    // ---- the body, strictly --------------------------------------------------------------------------------------------------------------

    public function testTheBodyIsCheckedStrictly(): void
    {
        [, $hk] = $this->hayati();
        $a = self::makeSku('Asked item');
        $ca = self::code($a);
        $before = self::counts();
        $bad = [
            'no codes' => ['codes' => []],
            '201 codes' => ['codes' => array_map(static fn (int $i): string => sprintf('CW-%06d', 900000 + $i), range(1, 201))],
            'a code twice' => ['codes' => [$ca, 'CW-999999', $ca]],
            'a number' => ['codes' => [123456]],
            'null' => ['codes' => [null]],
            'true' => ['codes' => [true]],
            'a list' => ['codes' => [[$ca]]],
            'an object' => ['codes' => [['code' => $ca]]],
            'another key' => ['codes' => [$ca], 'x' => 1],
            'only another key' => ['items' => [$ca]],
            'empty object' => new \stdClass(),
            '33 characters' => ['codes' => ['CW-' . str_repeat('0', 30)]],
            'empty string' => ['codes' => ['']],
            'a space' => ['codes' => ['CW 000001']],
            'a leading space' => ['codes' => [' ' . $ca]],
            'not ascii' => ['codes' => ["CW-00000\u{e9}"]],
            'a control character' => ['codes' => ["CW-000001\n"]],
            'codes a string' => ['codes' => $ca],
            'codes null' => ['codes' => null],
            'codes a number' => ['codes' => 5],
        ];
        foreach ($bad as $what => $body) {
            $r = $this->call('POST', self::ROUTE, $hk, $body, '');
            self::assertSame(400, $r->status, "{$what}: " . $r->json());
            self::envelope($r, 400, 'bad_request');
        }
        // {"codes": {}} decodes as an empty list and {"codes": {"0": ...}} as a list: both refused from the JSON's own shape
        foreach (['{"codes":{}}', '{"codes":{"0":"' . $ca . '"}}', '{"codes":["' . $ca . '"],"codes2":[]}'] as $raw) {
            self::envelope($this->call('POST', self::ROUTE, $hk, null, '', ['Content-Type' => 'application/json'], $raw), 400, 'bad_request');
        }
        // not JSON, no body, a list at the top: the shared rule of every route (400 bad_json)
        foreach (['{"codes": [', '', '["' . $ca . '"]'] as $raw) {
            self::envelope($this->call('POST', self::ROUTE, $hk, null, '', ['Content-Type' => 'application/json'], $raw), 400, 'bad_json');
        }
        self::assertSame($before, self::counts(), 'a refused call writes nothing');

        // the limits themselves are fine: 32 characters, 200 codes (one entry per code, in the order asked)
        self::assertSame(self::entry('CW-' . str_repeat('0', 29), null, false, 'unknown_item', null), $this->stockOf($hk, 'CW-' . str_repeat('0', 29)));
        $many = array_map(static fn (int $i): string => sprintf('CW-%06d', 900000 + $i), range(1, 199));
        $many[] = $ca;
        $d = self::data($this->ask($hk, $many));
        self::assertCount(200, $d['items']);
        self::assertSame($many, array_column($d['items'], 'code'));
        self::assertSame(self::entry($ca, $ca, true, 'ok', 0), $d['items'][199]);
        // the same code in another case is another string: answered twice, each as sent
        $d = self::data($this->ask($hk, [$ca, strtolower($ca)]));
        self::assertSame([self::entry($ca, $ca, true, 'ok', 0), self::entry(strtolower($ca), $ca, true, 'ok', 0)], $d['items']);
    }

    // ---- who may ask, in which mode --------------------------------------------------------------------------------------------------------

    public function testOnlyAnOrdersOnlyShopMayAskInAnyMode(): void
    {
        [, $vk] = $this->apiSite('vapeandgo', 'live');
        [$hy, $hk] = $this->hayati();
        $a = $this->item('strict', 4);
        $ca = self::code($a);
        $before = self::counts();
        // a website has the feed: refused before any controller, the mode header on it, nothing stored
        $r = $this->ask($vk, [$ca], $this->key('site'));
        self::envelope($r, 403, 'not_for_this_channel');
        self::assertSame('live', self::header($r, 'X-CW-Channel-Mode'));
        self::assertSame($before, self::counts());
        // the orders_only shop: every mode (reads work in any mode; only the stock-writing routes have the off gate)
        foreach (['shadow', 'live', 'off'] as $mode) {
            self::$db->exec('UPDATE channel SET mode = ? WHERE id = ?', [$mode, $hy->channelId]);
            $r = $this->ask($hk, [$ca]);
            self::assertSame([self::entry($ca, $ca, true, 'ok', 4)], self::data($r)['items'], "mode {$mode}");
            self::assertSame($mode, self::header($r, 'X-CW-Channel-Mode'));
        }
        // the method is POST only
        self::envelope($this->call('GET', self::ROUTE . '?codes=' . $ca, $hk), 405, 'method_not_allowed');
        // no key: 401 before anything
        self::envelope($this->call('POST', self::ROUTE, null, ['codes' => [$ca]], ''), 401);
        self::assertSame($before, self::counts());
        // the controller refuses a website again (lesson 10: the route AND the service), were the kernel's gate ever bypassed
        $controller = 'CW\\Api\\Controller\\ItemStockController';
        self::assertTrue(class_exists($controller), 'the route\'s controller');
        $site = new \CW\Api\ApiChannel(1, 'vapeandgo', 'live');
        $req = Request::create('POST', self::ROUTE, ['Content-Type' => 'application/json'], (string) json_encode(['codes' => [$ca]]), self::CLIENT_IP);
        try {
            (new $controller())->stock(new \CW\Api\Context($req, $site, self::$db, []));
            self::fail('a website was answered');
        } catch (\CW\CwException $e) {
            self::assertSame(['not_for_this_channel', 403], [$e->errorCode, $e->httpStatus]);
        }
    }

    // ---- nothing written; no Idempotency-Key -------------------------------------------------------------------------------------------------

    public function testItWritesNothingAndNeedsNoIdempotencyKey(): void
    {
        [$vpg] = $this->apiSite('vapeandgo', 'live');
        [$hy, $hk] = $this->hayati();
        $a = $this->item('strict', 9);
        $ca = self::code($a);
        $this->listing($vpg, 'V1', $a);
        $old = self::makeSku('Joined');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$a, $old]);
        $codes = [$ca, self::code($old), 'CW-999999', 'nonsense'];
        $before = self::counts();
        $hayatiListings = (int) self::$db->value('SELECT COUNT(*) FROM channel_listing WHERE channel_id = ?', [$hy->channelId]);
        $none = self::data($this->ask($hk, $codes, ''));
        // with a key: the same answer, nothing stored under it; the same key with ANOTHER body is not a 422 (nothing was kept to compare)
        self::assertSame($none['items'], self::data($this->ask($hk, $codes, 'hs-key-0001'))['items']);
        self::assertSame([self::entry($ca, $ca, true, 'ok', 9)], self::data($this->ask($hk, [$ca], 'hs-key-0001'))['items']);
        self::assertSame($before, self::counts(), 'no idempotency, listing, audit, feed, ledger, balance, exception or health row');
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM idempotency WHERE channel_id = ? OR path LIKE '%items/stock%'", [$hy->channelId]),
            'no idempotency row of the shop or the route (the fixtures\' own staff rows are theirs)');
        self::assertSame($hayatiListings, (int) self::$db->value('SELECT COUNT(*) FROM channel_listing WHERE channel_id = ?', [$hy->channelId]),
            'no listing is made for a code asked (only a commit links)');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM orders_only_exception'), 'an unknown code asked opens no staff exception');
    }

    // ---- the note of what a shop asks for (CW-1313, docs/decisions.md OI1, OI2) ---------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    private static function noted(int $channel): array
    {
        return self::$db->all('SELECT sku_id, first_asked_at, last_asked_at FROM orders_only_item WHERE channel_id = ? ORDER BY sku_id', [$channel]);
    }

    public function testEachItemAShopAsksForIsNotedOnceAndItsTimeAtMostOnceAnHour(): void
    {
        [$hy, $hk] = $this->hayati();
        $a = $this->item('strict', 9);
        $b = $this->item('strict', 0);
        $old = self::makeSku('Joined');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$b, $old]);
        $first = self::data($this->ask($hk, [self::code($a), self::code($old), 'CW-999999', 'nonsense']));
        self::assertSame([$a, $b], array_map(static fn (array $r): int => (int) $r['sku_id'], self::noted($hy->channelId)), 'the kept item of a joined one; no code that names no item');
        foreach (self::noted($hy->channelId) as $r) {
            self::assertSame($r['first_asked_at'], $r['last_asked_at']);
            self::assertLessThan(120, abs(time() - strtotime($r['last_asked_at'] . ' UTC')));
        }
        // asked again a minute later: the same answer, not one row written
        $before = self::noted($hy->channelId);
        self::assertSame($first['items'], self::data($this->ask($hk, [self::code($a), self::code($old), 'CW-999999', 'nonsense']))['items']);
        self::assertSame($before, self::noted($hy->channelId));
        // its time older than an hour: written again, the first time kept; the other one is left
        self::$db->exec('UPDATE orders_only_item SET first_asked_at = DATE_SUB(first_asked_at, INTERVAL 3 DAY), last_asked_at = DATE_SUB(last_asked_at, INTERVAL 61 MINUTE) WHERE sku_id = ?', [$a]);
        self::$db->exec('UPDATE orders_only_item SET last_asked_at = DATE_SUB(last_asked_at, INTERVAL 59 MINUTE) WHERE sku_id = ?', [$b]);
        $was = array_column(self::noted($hy->channelId), null, 'sku_id');
        self::data($this->ask($hk, [self::code($a), self::code($b)]));
        $is = array_column(self::noted($hy->channelId), null, 'sku_id');
        self::assertSame($was[$a]['first_asked_at'], $is[$a]['first_asked_at']);
        self::assertGreaterThan($was[$a]['last_asked_at'], $is[$a]['last_asked_at']);
        self::assertSame($was[$b], $is[$b]);
        // another shop's asks are its own
        [$ex, $ek] = $this->apiSite('eluxsalt', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Elux Salt' WHERE id = ?", [$ex->channelId]);
        self::data($this->ask($ek, [self::code($b)]));
        self::assertSame([[$a, $b], [$b]], [array_map('intval', array_column(self::noted($hy->channelId), 'sku_id')), array_map('intval', array_column(self::noted($ex->channelId), 'sku_id'))]);
    }

    /** The note is worth less than the answer: a row someone holds, or a table that is not there, never fails or holds up the shop's question. */
    public function testTheShopHasItsAnswerWhenTheNoteCannotBeWritten(): void
    {
        [$hy, $hk] = $this->hayati();
        $a = $this->item('strict', 4);
        self::data($this->ask($hk, [self::code($a)]));
        self::$db->exec('UPDATE orders_only_item SET last_asked_at = DATE_SUB(last_asked_at, INTERVAL 2 HOUR)');
        $was = self::noted($hy->channelId);
        $other = TestDb::connect();
        $other->pdo()->beginTransaction();
        $other->all('SELECT * FROM orders_only_item WHERE channel_id = ? AND sku_id = ? FOR UPDATE', [$hy->channelId, $a]);
        $log = tempnam(sys_get_temp_dir(), 'cw1313');
        $to = ini_set('error_log', (string) $log);
        try {
            $t = microtime(true);
            self::assertSame(self::entry(self::code($a), self::code($a), true, 'ok', 4), $this->stockOf($hk, self::code($a)));
            self::assertLessThan(6.0, microtime(true) - $t);
            $said = (string) file_get_contents((string) $log);
        } finally {
            ini_set('error_log', (string) $to);
            unlink((string) $log);
            $other->pdo()->rollBack();
        }
        self::assertStringContainsString('items asked for by shop ' . $hy->channelId . ' not noted', $said, 'and the error log says so');
        self::assertSame($was, self::noted($hy->channelId));
        self::data($this->ask($hk, [self::code($a)]));
        self::assertGreaterThan($was[0]['last_asked_at'], self::noted($hy->channelId)[0]['last_asked_at'], 'the next minute writes it');
    }

    // ---- no query per code ---------------------------------------------------------------------------------------------------------------------

    public function testTheStatementsOfACallDoNotGrowWithTheCodes(): void
    {
        [, $hk] = $this->hayati();
        $real = [];
        for ($i = 0; $i < 40; $i++) {
            $real[] = self::code(self::makeSku("Bench {$i}"));
        }
        $kept = self::makeSku('Kept');
        $old = self::makeSku('Joined');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $old]);
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        $kernel = new Kernel(static fn (): \CW\Db => $rec, static function (string $m): void {
        });
        $run = static function (array $codes) use ($kernel, $hk): array {
            RecordingStatement::$sql = [];
            $r = $kernel->handle(Request::create('POST', self::ROUTE, ['Authorization' => 'Bearer ' . $hk, 'Content-Type' => 'application/json'],
                (string) json_encode(['codes' => $codes]), self::CLIENT_IP));
            self::assertSame(200, $r->status, $r->json());
            $sql = RecordingStatement::$sql;
            RecordingStatement::$sql = [];
            return $sql;
        };
        self::data($this->ask($hk, [self::code($old), ...$real])); // asked for within the hour already: the note has nothing to write
        $one = $run([self::code($old)]);
        $codes = [self::code($old), ...$real];
        for ($i = count($codes); $i < 200; $i++) {
            $codes[] = sprintf('CW-%06d', 800000 + $i);
        }
        $all = $run($codes);
        self::assertCount(count($one), $all, "200 codes read with as many statements as one:\n" . implode("\n", $all));
        self::assertLessThanOrEqual(9, count($all), implode("\n", $all)); // the note's one read more (CW-1313); nothing due: no write
        self::assertCount(1, array_filter($all, static fn (string $s): bool => str_contains($s, 'FROM sku WHERE code IN (')), 'the codes in one statement');
        $figure = array_values(array_filter($all, static fn (string $s): bool => str_contains($s, 'SUM(b.on_hand + b.incoming - b.allocated - b.held)')));
        self::assertCount(1, $figure, 'the figure in one statement');
        self::assertStringContainsString('(SELECT SUM(b.on_hand + b.incoming - b.allocated - b.held) FROM channel_warehouse cw    JOIN stock_balance b '
            . 'ON b.warehouse_id = cw.warehouse_id AND b.sku_id = s.id    WHERE cw.channel_id = ? AND (cw.is_sellable = 1 OR cw.shows_stock = 1))', $figure[0],
            'the feed\'s own expression (Availability), for the item (CW-1279 B2: the rows of the figure are the sellable one and the shown bond)');
        foreach ($all as $s) {
            self::assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b|FOR (UPDATE|SHARE)/i', $s, 'a read without locks: ' . $s);
        }
    }

    // ---- one moment (fix round 1, Codex 15; HS10) ------------------------------------------------------------------------------------------------

    /**
     * Another session commits a change BETWEEN two of the route's reads (HookedStatement runs it just before the named read, on the kernel's own
     * connection): the answer is still ONE moment - every entry and the seq exactly what a call just before the change answers - never a mix of
     * the moment before and the moment after. A call after it shows the change (it really happened). Each change writes a feed row, so a mixed
     * answer would also tell a figure, a policy or a block that its own `seq` never had.
     */
    public function testTheAnswerIsOneMomentWhateverCommitsBetweenItsReads(): void
    {
        [$vpg] = $this->apiSite('vapeandgo', 'live');
        [, $hk] = $this->hayati();
        $x = $this->item('strict', 10);
        $cx = self::code($x);
        $this->listing($vpg, 'V1', $x);
        $mid = $this->item('strict', 4);
        $old = self::makeSku('Joined earlier');
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$mid, $old]);
        $kept = $this->item('strict', 9);
        $vb = $this->site('vapebig', 'live');
        $codes = [$cx, self::code($old)];

        $hooked = TestDb::connect();
        $hooked->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\CW\Tests\Support\HookedStatement::class, []]);
        $kernel = new Kernel(static fn (): \CW\Db => $hooked, static function (string $m): void {
        });
        $askHooked = static function (array $codes) use ($kernel, $hk): array {
            $r = $kernel->handle(Request::create('POST', self::ROUTE, ['Authorization' => 'Bearer ' . $hk, 'Content-Type' => 'application/json'],
                (string) json_encode(['codes' => $codes]), self::CLIENT_IP));
            self::assertSame(200, $r->status, $r->json());
            return self::data($r);
        };
        $changes = [
            // after the feed head, before the codes: a stock move (goods in +5: a ledger row and a feed row)
            'a stock move after the head' => ['SELECT id, code, merged_into_sku_id FROM sku WHERE code IN (', fn () => $this->book('goods_in', $x, 5)],
            // after the codes, before the merge level: the kept item of the asked merged code is merged on into another item
            'a merge after the codes' => ['SELECT id, code, merged_into_sku_id FROM sku WHERE id IN (', static function () use ($mid, $kept): void {
                self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $mid]);
            }],
            // after the owners, before the figures: the item is stopped (a policy change: a feed row)
            'a stop before the figures' => ['SELECT s.id, s.sell_policy, ', fn () => $this->ok($this->stock->setPolicy(self::staff(), $x, 'stopped', $this->key('policy')))],
            // after the figures, before the cards: a blocking card is confirmed (a feed row)
            'a block after the figures' => ['SELECT sku_id, product_type', fn () => $this->blockedCard($x)],
            // after the merge level, before the owners: the item becomes another shop's own item
            'an owner after the merge level' => ['SELECT sku_id, channel_id FROM item_owner', static function () use ($x, $vb): void {
                self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, '2026-11-01 00:00:00', "
                    . "'Vape Big own', 'test', '2026-11-01 00:00:00')", [$x, $vb->channelId]);
            }],
        ];
        $mixed = [];
        try {
            foreach ($changes as $what => [$prefix, $change]) {
                $before = self::data($this->ask($hk, $codes));
                \CW\Tests\Support\HookedStatement::$before = [$prefix => $change];
                $during = $askHooked($codes);
                self::assertSame([], \CW\Tests\Support\HookedStatement::$before, "{$what}: the change ran between the route's reads");
                if ($during !== $before) {
                    $mixed[$what] = ['before' => $before, 'answered' => $during];
                }
                self::assertNotSame($before['items'], self::data($this->ask($hk, $codes))['items'], "{$what}: a call after it shows the change");
            }
        } finally {
            \CW\Tests\Support\HookedStatement::$before = [];
        }
        self::assertSame([], $mixed, 'one moment, the one before the change: these answers mixed two moments');
        // what the changes did, read after them all: X is another shop's own item; the merged code follows the new merge
        self::assertSame([self::entry($cx, null, false, 'own_item', null), self::entry(self::code($old), self::code($kept), true, 'ok', 9)],
            self::data($this->ask($hk, $codes))['items']);
        // the own mark ended: X is blocked (before stopped), its figure the 10 + 5
        self::$db->exec("UPDATE item_owner SET to_at = '2026-11-02 00:00:00', remove_reason = 'not own', removed_actor = 'test' WHERE sku_id = ?", [$x]);
        self::assertSame(self::entry($cx, $cx, false, 'blocked', 15), self::data($this->ask($hk, [$cx]))['items'][0]);
    }

    // ---- the feed's SQL is unchanged (the expression is shared, not copied) ---------------------------------------------------------------------

    public function testTheFeedReadsItsFigureWithTheSameSqlAsBefore(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $a = $this->item('strict', 3);
        $this->listing($site, 'V1', $a);
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        RecordingStatement::$sql = [];
        $v = (new Availability($rec))->forVariants((int) $site->channelId, ['V1']);
        $sql = RecordingStatement::$sql;
        RecordingStatement::$sql = [];
        self::assertSame(3, $v[0]['available']);
        // the text of Availability::values() at 46b0eaf4, byte for byte, but for its one change on purpose: CW-1279 B2 (PLAN s6.1) counts the rows
        // of the channel that are sold from OR shown (the bond, while the switch is on): Availability::FIGURE_ROWS
        $expected = 'SELECT cl.id, cl.external_variant_id, cl.status, cl.units_per_item, '
            . "IF(cl.status IN ('mapped', 'quarantined'), cl.sku_id, NULL) AS sku_id, s.code, s.sell_policy, "
            . '(SELECT SUM(b.on_hand + b.incoming - b.allocated - b.held) FROM channel_warehouse cw '
            . '   JOIN stock_balance b ON b.warehouse_id = cw.warehouse_id AND b.sku_id = cl.sku_id '
            . '   WHERE cw.channel_id = cl.channel_id AND (cw.is_sellable = 1 OR cw.shows_stock = 1)) AS avail '
            . "FROM channel_listing cl LEFT JOIN sku s ON s.id = cl.sku_id AND cl.status IN ('mapped', 'quarantined') "
            . 'WHERE cl.channel_id = ? AND cl.id IN (?) ORDER BY cl.id';
        self::assertContains($expected, $sql, "the feed's figure statement:\n" . implode("\n", $sql));
    }

    // ---- the heartbeat may carry a `stock` object (D5) ---------------------------------------------------------------------------------------

    public function testAnOrdersOnlyHeartbeatMayCarryAStockObject(): void
    {
        [$hy, $hk] = $this->hayati();
        $stock = ['mode' => 'dry', 'due' => 3, 'errors' => 0, 'oldest_due_sec' => 45, 'last_ok_at' => '2026-12-04T12:00:00Z'];
        $d = self::data($this->call('POST', '/v1/heartbeat', $hk, ['outbox_depth' => 0, 'connector_version' => '0.4.23', 'stock' => $stock]));
        self::assertSame('recorded', $d['result']);
        $row = self::$db->one('SELECT connector_version, payload FROM channel_health WHERE channel_id = ? ORDER BY id DESC LIMIT 1', [$hy->channelId]);
        self::assertSame('0.4.23', $row['connector_version']);
        $payload = json_decode((string) $row['payload'], true, 16, JSON_THROW_ON_ERROR);
        self::assertEquals($stock, $payload['stock'], 'stored as it came (canonical key order)');
        $withStock = (new ChannelHealth(self::$db))->problems();
        // the same heartbeat without it: the health check shows nothing new for it
        self::data($this->call('POST', '/v1/heartbeat', $hk, ['outbox_depth' => 0, 'connector_version' => '0.4.23']));
        self::assertSame((new ChannelHealth(self::$db))->problems(), $withStock, 'nothing new shown');
        // the heartbeat's size rule still holds for it
        $big = $stock + ['pad' => str_repeat('x', 17000)];
        self::envelope($this->call('POST', '/v1/heartbeat', $hk, ['outbox_depth' => 0, 'stock' => $big]), 413);
    }
}
