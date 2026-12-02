<?php

declare(strict_types=1);

namespace CW\Tests\Integration\ApiKernel;

use CW\Db;
use CW\Profit\OrderSnapshots;
use CW\Tests\Support\ApiKernelTestCase;
use CW\Tests\Support\TestDb;

/**
 * CW-1204 F2 (docs/decisions.md PC12): POST /v1/order-discounts through the real /v1 kernel: a shop's back-fill of its orders' points and coupon
 * codes writes ONLY the discount tables (never a money table, an order snapshot or the money job's queue) and the NEWEST list wins both ways
 * (an older back-fill list never beats a newer live one; an older live snapshot never beats a newer back-fill list). Made-up orders and codes.
 * Seen failing on fc530a44 (no such route).
 */
final class OrderDiscountsRouteTest extends ApiKernelTestCase
{
    private static function ms(string $utc): int
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp() * 1000;
    }

    /** @param list<array<string, mixed>>|null $discounts */
    private static function snap(int $version, string $line, ?array $discounts): array
    {
        $b = ['v' => 1, 'version' => $version, 'order_no' => 'VB' . $line, 'status' => 'completed', 'placed_at' => '2026-11-19T21:04:05Z',
            'paid_at' => '2026-11-19T21:05:00Z', 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => $line, 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1299, 'discount_inc' => 200, 'cancelled' => false,
                'refund_inc' => 0, 'free' => false]], 'delivery' => null, 'order_refund_inc' => 0, 'grand_inc' => 1099, 'parcels' => []];
        if ($discounts !== null) {
            $b['discounts'] = $discounts;
        }
        return $b;
    }

    /** @return list<array<string, mixed>> */
    private static function coupon(string $code): array
    {
        return [['kind' => 'coupon', 'code' => $code, 'amount_inc' => 200, 'refunded' => false]];
    }

    /** @return array<string, list<array<string, mixed>>> every money row of the shop (and its snapshots and queue) */
    private static function money(int $ch): array
    {
        $out = [];
        foreach (['sale_order', 'sale_line', 'sale_parcel', 'order_snapshot', 'order_snapshot_queue', 'profit_day'] as $t) {
            $out[$t] = self::$db->all("SELECT * FROM {$t} WHERE channel_id = ? ORDER BY 1, 2, 3", [$ch]);
        }
        return $out;
    }

    /** @return list<string|null> the order's coupon codes CW holds, in order */
    private static function codes(string $ref): array
    {
        return array_map(static fn ($v) => $v === null ? null : (string) $v, self::$db->column('SELECT code FROM sale_discount_entry WHERE order_ref = ? ORDER BY pos', [$ref]));
    }

    private function post(string $key, array $orders, string $idem): \CW\Api\Response
    {
        return $this->call('POST', '/v1/order-discounts', $key, ['orders' => $orders], $idem);
    }

    public function testAListIsWrittenAndNoMoneyTableMoves(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'live');
        $ch = (int) $site->channelId;
        // a live snapshot from an older connector (no list), worked out
        (new OrderSnapshots(self::$db))->store($ch, '1567601', self::snap(self::ms('2026-11-19T21:06:00Z'), '8816011', null), 'api');
        $before = self::money($ch);
        $d = self::data($this->post($key, [['order_ref' => '1567601', 'discounts' => self::coupon('ZZBACK1'), 'as_of' => '2026-12-01T10:00:00.250Z'],
            ['order_ref' => '9999901', 'discounts' => [], 'as_of' => '2026-12-01T10:00:00Z']], 'odb-test-0001'));
        self::assertSame([['order_ref' => '1567601', 'result' => 'written'], ['order_ref' => '9999901', 'result' => 'unknown_order']], $d['results']);
        self::assertSame([1, 0, 1, 0], [$d['written'], $d['skipped_newer'], $d['unknown_order'], $d['bad']]);
        self::assertSame($before, self::money($ch), 'no money table, order snapshot or money job row moved');
        self::assertSame(['ZZBACK1'], self::codes('1567601'));
        self::assertSame([200, self::ms('2026-12-01T10:00:00Z') + 250], array_map('intval', array_values(self::$db->one(
            "SELECT coupons_inc, snapshot_version FROM sale_discount WHERE order_ref = '1567601'") ?? [])), 'the list, with the version = as_of in milliseconds');
        // the same call again: the same rows (idempotent)
        self::assertSame(1, self::data($this->post($key, [['order_ref' => '1567601', 'discounts' => self::coupon('ZZBACK1'), 'as_of' => '2026-12-01T10:00:00.250Z']],
            'odb-test-0002'))['written']);
        self::assertSame(['ZZBACK1'], self::codes('1567601'));
        self::assertSame($before, self::money($ch));
    }

    public function testTheNewestListWinsBothWays(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'live');
        $ch = (int) $site->channelId;
        $s = new OrderSnapshots(self::$db);
        // a live snapshot built at 12:00 with coupon A
        $s->store($ch, '1567602', self::snap(self::ms('2026-12-01T12:00:00Z'), '8816021', self::coupon('ZZLIVEA')), 'api');
        // the back-fill read the shop at 11:00 (before that snapshot): its list never beats it
        $d = self::data($this->post($key, [['order_ref' => '1567602', 'discounts' => self::coupon('ZZOLDB'), 'as_of' => '2026-12-01T11:00:00Z']], 'odb-test-0003'));
        self::assertSame('skipped_newer', $d['results'][0]['result']);
        self::assertSame(['ZZLIVEA'], self::codes('1567602'), 'the live list stays');
        // the back-fill read the shop at 13:00 (after it): its list is the newest
        $d = self::data($this->post($key, [['order_ref' => '1567602', 'discounts' => self::coupon('ZZNEWC'), 'as_of' => '2026-12-01T13:00:00Z']], 'odb-test-0004'));
        self::assertSame('written', $d['results'][0]['result']);
        self::assertSame(['ZZNEWC'], self::codes('1567602'));
        // a live snapshot built at 12:30 (newer than CW's order snapshot, older than the back-fill's read) reaches CW late: its money is worked
        // out, its list is not the newest: the back-fill's stays
        $refund = self::snap(self::ms('2026-12-01T12:30:00Z'), '8816021', self::coupon('ZZLIVED'));
        $refund['lines'][0]['refund_inc'] = 100;
        self::assertSame('stored', $s->store($ch, '1567602', $refund, 'api')['result']);
        self::assertSame(100, (int) self::$db->value("SELECT refund_inc FROM sale_line WHERE line_id = '8816021'"), 'its money worked out');
        self::assertSame(['ZZNEWC'], self::codes('1567602'), 'the newest list (the back-fill read at 13:00) stays');
        // a live snapshot built after the back-fill's read wins again
        $s->store($ch, '1567602', self::snap(self::ms('2026-12-01T14:00:00Z'), '8816021', self::coupon('ZZLIVEE')), 'api');
        self::assertSame(['ZZLIVEE'], self::codes('1567602'));
    }

    public function testBadOrdersAreSaidPerOrderAndABadCallWritesNothing(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'live');
        $ch = (int) $site->channelId;
        (new OrderSnapshots(self::$db))->store($ch, '1567603', self::snap(self::ms('2026-11-19T21:06:00Z'), '8816031', null), 'api');
        $ahead = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d\TH:i:s\Z');
        $d = self::data($this->post($key, [['order_ref' => '1567603', 'discounts' => self::coupon('jane doe'), 'as_of' => '2026-12-01T10:00:00Z'],
            ['order_ref' => '1567603', 'discounts' => [], 'as_of' => $ahead], ['order_ref' => '1567603', 'discounts' => [], 'as_of' => '2026-12-01 10:00'],
            ['order_ref' => '1567603', 'discounts' => self::coupon('ZZFINE'), 'as_of' => '2026-12-01T10:00:00Z']], 'odb-test-0005'));
        self::assertSame([['bad', 'orders[0].discounts[0].code'], ['bad', 'orders[1].as_of'], ['bad', 'orders[2].as_of'], ['written', null]],
            array_map(static fn (array $r): array => [$r['result'], $r['field'] ?? null], $d['results']));
        self::assertSame(['ZZFINE'], self::codes('1567603'));
        self::envelope($this->post($key, array_fill(0, 201, ['order_ref' => '1567603', 'discounts' => [], 'as_of' => '2026-12-01T10:00:00Z']), 'odb-test-0006'), 400, 'bad_request');
        self::envelope($this->call('POST', '/v1/order-discounts', $key, ['orders' => 'all'], 'odb-test-0007'), 400, 'bad_request');
        self::assertSame(['ZZFINE'], self::codes('1567603'), 'nothing written by a refused call');
    }

    public function testJsonTypesTiesAndTheLowerBound(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'live');
        $ch = (int) $site->channelId;
        (new OrderSnapshots(self::$db))->store($ch, '1567605', self::snap(self::ms('2026-11-19T21:06:00Z'), '8816051', self::coupon('ZZKEEP')), 'api');
        // F3 #5 (Codex final2): the JSON types: {} is not a list, true is not a ref, [] is not an entry: bad before anything is written
        $raw = '{"orders":[{"order_ref":"1567605","discounts":{},"as_of":"2026-12-01T10:00:00Z"},'
            . '{"order_ref":true,"discounts":[],"as_of":"2026-12-01T10:00:00Z"},'
            . '{"order_ref":"1567605","discounts":[[]],"as_of":"2026-12-01T10:00:00Z"}]}';
        $d = self::data($this->call('POST', '/v1/order-discounts', $key, null, 'odb-test-0011', ['Content-Type' => 'application/json'], $raw));
        self::assertSame([['bad', 'orders[0].discounts'], ['bad', 'orders[1].order_ref'], ['bad', 'orders[2].discounts[0]']],
            array_map(static fn (array $r): array => [$r['result'], $r['field'] ?? null], $d['results']));
        self::assertSame(['ZZKEEP'], self::codes('1567605'), 'the stored list untouched (an empty-object list never erases it)');
        // F3 #8: an as_of before 2026 is bad (never a negative or pre-release version)
        $d = self::data($this->post($key, [['order_ref' => '1567605', 'discounts' => [], 'as_of' => '1969-12-31T23:59:59Z'],
            ['order_ref' => '1567605', 'discounts' => [], 'as_of' => '2025-12-31T23:59:59Z']], 'odb-test-0012'));
        self::assertSame([['bad', 'orders[0].as_of'], ['bad', 'orders[1].as_of']], array_map(static fn (array $r): array => [$r['result'], $r['field'] ?? null], $d['results']));
        self::assertSame(['ZZKEEP'], self::codes('1567605'));
        // F3 #7: one tie rule: an EQUAL version never replaces what CW holds; the same list again is a no-op
        $at = '2026-12-01T12:00:00.500Z';
        self::assertSame('written', self::data($this->post($key, [['order_ref' => '1567605', 'discounts' => self::coupon('ZZTIEA'), 'as_of' => $at]], 'odb-test-0013'))['results'][0]['result']);
        self::assertSame('skipped_newer', self::data($this->post($key, [['order_ref' => '1567605', 'discounts' => self::coupon('ZZTIEB'), 'as_of' => $at]], 'odb-test-0014'))['results'][0]['result']);
        self::assertSame(['ZZTIEA'], self::codes('1567605'), 'the first list at that version stays');
        $before = self::$db->one("SELECT updated_at FROM sale_discount WHERE order_ref = '1567605'");
        self::assertSame('written', self::data($this->post($key, [['order_ref' => '1567605', 'discounts' => self::coupon('ZZTIEA'), 'as_of' => $at]], 'odb-test-0015'))['results'][0]['result']);
        self::assertSame([['ZZTIEA'], $before], [self::codes('1567605'), self::$db->one("SELECT updated_at FROM sale_discount WHERE order_ref = '1567605'")],
            'the same list at the same version again: nothing written');
    }

    public function testALiveListIsVersionedWhenTheShopReadItNotWhenItWasQueued(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'live');
        $ch = (int) $site->channelId;
        $s = new OrderSnapshots(self::$db);
        $s->store($ch, '1567606', self::snap(self::ms('2026-12-01T09:00:00Z'), '8816061', self::coupon('ZZFIRST')), 'api');
        // F3 #4 (Codex final2): the live sender read coupon A at 12:00; the shop changed it to B; the back-fill read B at 13:00; the live sender
        // queued A at 14:00 (with a refund): its money is worked out, its list (read at 12:00) never beats B
        self::assertSame('written', self::data($this->post($key, [['order_ref' => '1567606', 'discounts' => self::coupon('ZZB'), 'as_of' => '2026-12-01T13:00:00Z']],
            'odb-test-0016'))['results'][0]['result']);
        $a = self::snap(self::ms('2026-12-01T14:00:00Z'), '8816061', self::coupon('ZZA')) + ['discounts_as_of' => '2026-12-01T12:00:00.000Z'];
        $a['lines'][0]['refund_inc'] = 100;
        self::assertSame('stored', $s->store($ch, '1567606', $a, 'api')['result']);
        self::assertSame(100, (int) self::$db->value("SELECT refund_inc FROM sale_line WHERE line_id = '8816061'"), 'its money worked out');
        self::assertSame(['ZZB'], self::codes('1567606'), 'the list the shop read later (the back-fill\'s B) stays');
        // a live list read after the back-fill's wins
        $c = self::snap(self::ms('2026-12-01T15:00:00Z'), '8816061', self::coupon('ZZC')) + ['discounts_as_of' => '2026-12-01T15:00:00.000Z'];
        $s->store($ch, '1567606', $c, 'api');
        self::assertSame(['ZZC'], self::codes('1567606'));
        self::assertSame(self::ms('2026-12-01T15:00:00Z'), (int) self::$db->value("SELECT snapshot_version FROM sale_discount WHERE order_ref = '1567606'"),
            'recorded with its read time');
    }

    public function testOrdersSentAsAnObjectAreRefusedAndTheOrderPageNoteFollowsTheListsOwnVersion(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'live');
        $ch = (int) $site->channelId;
        $s = new OrderSnapshots(self::$db);
        // F4 N2 (the tester): a live snapshot whose list was read a moment before the snapshot's version was given (as the connector sends it):
        // the order page must NOT say the list came with an earlier version
        $s->store($ch, '1567607', self::snap(self::ms('2026-12-01T12:00:00Z') + 40, '8816071', self::coupon('ZZLIVE')) + ['discounts_as_of' => '2026-12-01T12:00:00.000Z'], 'api');
        self::assertFalse(\CW\Profit\SaleDiscounts::ofOrder(self::$db, $ch, '1567607')['older'] ?? true, 'a live list read just before its snapshot: no "earlier version" note');
        // a newer snapshot WITHOUT a list (an older connector): the list CW keeps came with an earlier one: the note
        $refund = self::snap(self::ms('2026-12-01T13:00:00Z'), '8816071', null);
        $refund['lines'][0]['refund_inc'] = 100;
        $s->store($ch, '1567607', $refund, 'api');
        self::assertTrue(\CW\Profit\SaleDiscounts::ofOrder(self::$db, $ch, '1567607')['older'] ?? false, 'the newest snapshot without a list: the note');
        // F4 N3 (the tester): `orders` as a JSON OBJECT (its "0" key decodes like a list) is refused whole, the stored list untouched
        $raw = '{"orders":{"0":{"order_ref":"1567607","discounts":{},"as_of":"2026-12-01T14:00:00Z"}}}';
        self::envelope($this->call('POST', '/v1/order-discounts', $key, null, 'odb-test-0017', ['Content-Type' => 'application/json'], $raw), 400, 'bad_request');
        self::assertSame(['ZZLIVE'], self::codes('1567607'), 'nothing erased');
    }

    public function testAnOrdersOnlyShopIsRefused(): void
    {
        [$hy, $key] = $this->apiSite('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$hy->channelId]);
        $res = $this->post($key, [['order_ref' => 'W1.1', 'discounts' => [], 'as_of' => '2026-12-01T10:00:00Z']], 'odb-test-0008');
        self::assertSame(403, $res->status, $res->json());
        self::assertStringContainsString('not_for_this_channel', $res->json());
    }

    public function testOneCallAtATimePerShop(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'live');
        // another call of this shop is being worked (its lock held by another session)
        $other = Db::connect(TestDb::config()->dbAdmin()->withDatabase(TestDb::name()));
        $lock = 'cw_order_discounts:' . sha1(TestDb::name() . ':' . (string) $site->channelId);
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            $res = $this->post($key, [['order_ref' => '1567604', 'discounts' => [], 'as_of' => '2026-12-01T10:00:00Z']], 'odb-test-0009');
            self::envelope($res, 429, 'busy');
        } finally {
            $other->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        self::assertSame(200, $this->post($key, [['order_ref' => '1567604', 'discounts' => [], 'as_of' => '2026-12-01T10:00:00Z']], 'odb-test-0010')->status);
    }
}
