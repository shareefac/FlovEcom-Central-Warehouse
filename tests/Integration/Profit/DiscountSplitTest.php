<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\CwException;
use CW\Profit\OrderSnapshots;
use CW\Profit\SaleDiscounts;
use CW\Profit\OwnerDayFacts;
use CW\Profit\ProfitDays;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1204 (migration 0090; docs/decisions.md PC1-PC8; the owner, 1 Dec 2026: "i just need points and coupon codes. those breakdown"): the
 * points spent and the coupon codes of each shop order, as connector 0.4.21 sends them in the snapshot's `discounts` list: stored per order
 * (sale_discount + sale_discount_entry), replaced whole with each newer snapshot, marked when they differ from the order's discount; shown on
 * Profit > the order's page and split on the Dashboard's discounts card (points, coupons, the coupon codes used). Made-up codes and orders only.
 * Each test was seen failing on 04953cc on its assertion.
 */
final class DiscountSplitTest extends OwnerViewTestCase
{
    /** @param list<array<string, mixed>>|null $discounts null: no list (an older connector) */
    private static function body(int $version, ?array $discounts, array $more = []): array
    {
        $paid = '2026-11-18T10:00:00Z';
        // two lines carrying £15.70 of discount (the shop spreads points + coupons over the lines)
        $b = ['v' => 1, 'version' => $version, 'order_no' => '1567469', 'status' => 'completed', 'placed_at' => $paid, 'paid_at' => $paid, 'gateway' => 'globalpay',
            'currency' => 'GBP', 'parent_ref' => null, 'lines' => [
                ['line_id' => '91000011', 'variant_id' => '1', 'qty' => 1, 'price_inc' => 2000, 'discount_inc' => 1000, 'cancelled' => false, 'refund_inc' => 0, 'free' => false],
                ['line_id' => '91000012', 'variant_id' => '1', 'qty' => 1, 'price_inc' => 1500, 'discount_inc' => 570, 'cancelled' => false, 'refund_inc' => 0, 'free' => false]],
            'delivery' => null, 'order_refund_inc' => 0, 'grand_inc' => 1930, 'parcels' => []];
        $b = $more + $b; // what the test names wins
        if ($discounts !== null) {
            $b['discounts'] = $discounts;
        }
        return $b;
    }

    /** @return list<array<string, mixed>> */
    private static function list(): array
    {
        return [['kind' => 'coupon', 'code' => 'ZZTEST20', 'amount_inc' => 320, 'refunded' => false],
            ['kind' => 'points', 'points' => 1250, 'amount_inc' => 1250, 'refunded' => false]];
    }

    private static function tableExists(string $t): bool
    {
        return (int) self::$db->value('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]) === 1;
    }

    /** @return array<string, int|string|null>|null the order's sale_discount row (numbers as ints) */
    private static function head(int $ch, string $ref): ?array
    {
        $r = self::$db->one('SELECT day, points, points_inc, points_n, coupons_inc, coupons_n, refunded_inc, order_discount_inc, differs, snapshot_version FROM sale_discount '
            . 'WHERE channel_id = ? AND order_ref = ?', [$ch, $ref]);
        return $r === null ? null : array_map(static fn ($v) => $v === null ? null : (is_numeric($v) && !str_contains((string) $v, '-') ? (int) $v : (string) $v), $r);
    }

    /** @return list<list<string|int|null>> */
    private static function entries(int $ch, string $ref): array
    {
        return array_map(static fn (array $r): array => [(int) $r['pos'], (string) $r['kind'], $r['code'] === null ? null : (string) $r['code'],
            $r['points'] === null ? null : (int) $r['points'], (int) $r['amount_inc'], (int) $r['refunded'], $r['day'] === null ? null : (string) $r['day']],
            self::$db->all('SELECT pos, kind, code, points, amount_inc, refunded, day FROM sale_discount_entry WHERE channel_id = ? AND order_ref = ? ORDER BY pos', [$ch, $ref]));
    }

    public function testTheOrdersPointsAndCouponsAreStoredAndReplacedWholeWithEachNewerSnapshot(): void
    {
        self::assertTrue(self::tableExists('sale_discount') && self::tableExists('sale_discount_entry'), 'migration 0090: the two tables');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        $s = new OrderSnapshots(self::$db);
        self::assertSame('stored', $s->store($ch, '1567469', self::body(1, self::list()), 'api')['result']);
        self::assertSame(['day' => '2026-11-18', 'points' => 1250, 'points_inc' => 1250, 'points_n' => 1, 'coupons_inc' => 320, 'coupons_n' => 1, 'refunded_inc' => 0,
            'order_discount_inc' => 1570, 'differs' => 0, 'snapshot_version' => 1], self::head($ch, '1567469'), 'the order: its points and coupons added up, its day');
        self::assertSame([[0, 'coupon', 'ZZTEST20', null, 320, 0, '2026-11-18'], [1, 'points', null, 1250, 1250, 0, '2026-11-18']], self::entries($ch, '1567469'),
            'each entry as sent, in its order');
        self::assertSame('same', $s->store($ch, '1567469', self::body(2, self::list()), 'api')['result'], 'the same list again: same');
        // a newer snapshot: the coupon given back on a refund, the points gone: the list replaced whole
        $v3 = [['kind' => 'coupon', 'code' => 'ZZTEST20', 'amount_inc' => 320, 'refunded' => true]];
        self::assertSame('stored', $s->store($ch, '1567469', self::body(3, $v3), 'api')['result']);
        self::assertSame([[0, 'coupon', 'ZZTEST20', null, 320, 1, '2026-11-18']], self::entries($ch, '1567469'));
        $h = self::head($ch, '1567469');
        self::assertSame([0, 0, 320, 320, 1, 3], [$h['points'], $h['points_inc'], $h['coupons_inc'], $h['refunded_inc'], $h['differs'], $h['snapshot_version']],
            'points gone, the coupon given back counted as given back; £12.50 of the order\'s discount no longer explained: marked');
        // an older connector's snapshot (no list: e.g. after an undo of the connector) says nothing about points and coupons: what was sent
        // is kept with the version it came with (never wiped, never read as "none"); its day and its mark follow the order (paid a day later)
        self::assertSame('stored', $s->store($ch, '1567469', self::body(4, null, ['paid_at' => '2026-11-19T10:00:00Z']), 'api')['result']);
        self::assertSame([[0, 'coupon', 'ZZTEST20', null, 320, 1, '2026-11-19']], self::entries($ch, '1567469'));
        $h = self::head($ch, '1567469');
        self::assertSame(['2026-11-19', 320, 1570, 1, 3], [$h['day'], $h['coupons_inc'], $h['order_discount_inc'], $h['differs'], $h['snapshot_version']]);
        // an older version never overwrites the list of a newer one
        self::assertSame('stored', $s->store($ch, '1567469', self::body(6, self::list()), 'api')['result']);
        self::assertSame('older_ignored', $s->store($ch, '1567469', self::body(5, $v3), 'api')['result']);
        self::assertSame(2, count(self::entries($ch, '1567469')));
        // a refused list is never half stored: the whole snapshot is refused, what CW holds stays
        try {
            $s->store($ch, '1567469', self::body(7, [['kind' => 'multibuy', 'amount_inc' => 1, 'refunded' => false]]), 'api');
            self::fail('a multi-buy entry is refused');
        } catch (CwException $e) {
            self::assertSame('discounts[0].kind', $e->detail['field'] ?? null);
        }
        self::assertSame(6, self::head($ch, '1567469')['snapshot_version']);
        // the money of the order is what it always was: the list changes no figure
        self::assertSame([3500, 1570, 1930], array_map('intval', array_values((array) self::$db->one(
            "SELECT goods_inc, discount_inc, sale_inc FROM sale_order WHERE order_ref = '1567469'"))));
    }

    public function testTheMarkWhenPointsAndCouponsDifferFromTheOrdersDiscountAndTheDayOnlyOfAPaidFirstOrder(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        $s = new OrderSnapshots(self::$db);
        $near = [['kind' => 'coupon', 'code' => 'ZZTEST20', 'amount_inc' => 325, 'refunded' => false], ['kind' => 'points', 'points' => 1250, 'amount_inc' => 1250, 'refunded' => false]];
        $s->store($ch, '1567470', self::body(1, $near, ['lines' => [['line_id' => '91000021'] + self::body(1, null)['lines'][0], ['line_id' => '91000022'] + self::body(1, null)['lines'][1]]]), 'api');
        self::assertSame(0, self::head($ch, '1567470')['differs'], '5p apart (the shop\'s spread leaves pennies): not marked');
        $far = [['kind' => 'coupon', 'code' => 'ZZTEST20', 'amount_inc' => 326, 'refunded' => false], ['kind' => 'points', 'points' => 1250, 'amount_inc' => 1250, 'refunded' => false]];
        $s->store($ch, '1567471', self::body(1, $far, ['lines' => [['line_id' => '91000031'] + self::body(1, null)['lines'][0], ['line_id' => '91000032'] + self::body(1, null)['lines'][1]]]), 'api');
        self::assertSame(1, self::head($ch, '1567471')['differs'], '6p apart: kept as sent, and marked');
        // an office order with a staff discount and no coupon or points: an empty list; its discount is not explained: marked
        $s->store($ch, '1567472', self::body(1, [], ['gateway' => 'office', 'lines' => [['line_id' => '91000041'] + self::body(1, null)['lines'][0]]]), 'api');
        self::assertSame(['day' => '2026-11-18', 'points_inc' => 0, 'coupons_inc' => 0, 'order_discount_inc' => 1000, 'differs' => 1],
            array_intersect_key((array) self::head($ch, '1567472'), array_flip(['day', 'points_inc', 'coupons_inc', 'order_discount_inc', 'differs'])));
        // not paid: kept, but on no day; a re-send (the shop's clone): kept, on no day (the discounts card counts paid first orders only)
        $s->store($ch, '1567473', self::body(1, self::list(), ['status' => 'pending', 'paid_at' => null, 'lines' => [['line_id' => '91000051'] + self::body(1, null)['lines'][0],
            ['line_id' => '91000052'] + self::body(1, null)['lines'][1]]]), 'api');
        self::assertSame([null, [null, null]], [self::head($ch, '1567473')['day'], array_column(self::entries($ch, '1567473'), 6)]);
        $s->store($ch, '1567474', self::body(1, self::list(), ['parent_ref' => '1567470', 'lines' => [['line_id' => '91000061'] + self::body(1, null)['lines'][0],
            ['line_id' => '91000062'] + self::body(1, null)['lines'][1]]]), 'api');
        self::assertNull(self::head($ch, '1567474')['day']);
        // paid later: its day comes with the newer snapshot
        $s->store($ch, '1567473', self::body(2, self::list(), ['lines' => [['line_id' => '91000051'] + self::body(1, null)['lines'][0],
            ['line_id' => '91000052'] + self::body(1, null)['lines'][1]]]), 'api');
        self::assertSame(['2026-11-18', ['2026-11-18', '2026-11-18']], [self::head($ch, '1567473')['day'], array_column(self::entries($ch, '1567473'), 6)]);
    }

    public function testTheInvariantFindsAListThatNoLongerAddsUpOrCountsOnAnotherDay(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-5 minutes')->format('Y-m-d\TH:i:s\Z');
        (new OrderSnapshots(self::$db))->store($ch, '1567490', self::body(1, self::list(), ['placed_at' => $now, 'paid_at' => $now,
            'lines' => [['line_id' => '91000111'] + self::body(1, null)['lines'][0], ['line_id' => '91000112'] + self::body(1, null)['lines'][1]]]), 'api');
        $today = \CW\Reports\ReportRefresh::ukDay(\CW\Clock::db(\CW\Clock::now()));
        self::assertSame([], \CW\Profit\SaleDiscounts::invariants(self::$db, $today), 'as written: clean');
        self::$db->exec("UPDATE sale_discount SET coupons_inc = coupons_inc + 1 WHERE order_ref = '1567490'");
        self::assertStringContainsString('coupons_inc', implode(' | ', \CW\Profit\SaleDiscounts::invariants(self::$db, $today)), 'a sum that no longer adds up');
        self::$db->exec("UPDATE sale_discount SET coupons_inc = coupons_inc - 1 WHERE order_ref = '1567490'");
        self::$db->exec("UPDATE sale_discount_entry SET day = DATE_SUB(day, INTERVAL 1 DAY) WHERE order_ref = '1567490' AND pos = 1");
        self::assertStringContainsString('an entry counts on', implode(' | ', \CW\Profit\SaleDiscounts::invariants(self::$db, $today)), 'an entry on another day');
        self::$db->exec("UPDATE sale_discount_entry SET day = DATE_ADD(day, INTERVAL 1 DAY) WHERE order_ref = '1567490' AND pos = 1");
        self::$db->exec("UPDATE sale_discount SET differs = 1 WHERE order_ref = '1567490'");
        self::assertStringContainsString('its mark says 1', implode(' | ', \CW\Profit\SaleDiscounts::invariants(self::$db, $today)), 'a mark its figures do not say');
        self::$db->exec("UPDATE sale_discount SET differs = 0 WHERE order_ref = '1567490'");
        self::assertSame([], \CW\Profit\SaleDiscounts::invariants(self::$db, $today), 'put back: clean (the after-test invariants run too)');
    }

    public function testAListOnlyChangeNeverWorksTheOrdersMoneyOutAgain(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        // R1 #7 (Codex round 1): a back-filled snapshot that only adds or changes the list never reruns the money work (a CW unit marked
        // returned since, a cost moved, a fee setting changed: none of it may move an order's figures because its coupons were sent)
        $t = new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('UTC'));
        $s = new OrderSnapshots(self::$db, static function () use (&$t): \DateTimeImmutable {
            return $t;
        });
        $lines = ['lines' => [['line_id' => '91000131'] + self::body(1, null)['lines'][0], ['line_id' => '91000132'] + self::body(1, null)['lines'][1]]];
        self::assertSame('stored', $s->store($ch, '1567495', self::body(1, null, $lines), 'api')['result'], 'an older connector\'s snapshot first');
        $before = [self::$db->all("SELECT * FROM sale_line WHERE order_ref = '1567495' ORDER BY line_id"), self::$db->one("SELECT * FROM sale_order WHERE order_ref = '1567495'"),
            self::$db->all('SELECT * FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch])];
        $t = $t->modify('+1 hour');
        self::assertSame('stored', $s->store($ch, '1567495', self::body(2, self::list(), $lines), 'api')['result'], 'the back-fill: the same money with its list');
        $after = [self::$db->all("SELECT * FROM sale_line WHERE order_ref = '1567495' ORDER BY line_id"), self::$db->one("SELECT * FROM sale_order WHERE order_ref = '1567495'"),
            self::$db->all('SELECT * FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch])];
        self::assertSame($before, $after, 'its lines, its order row and its day as they were (not even their times moved)');
        self::assertSame([1250, 320, 2], [self::head($ch, '1567495')['points_inc'], self::head($ch, '1567495')['coupons_inc'], self::head($ch, '1567495')['snapshot_version']],
            'the list is there, with the version it came with');
        self::assertSame(2, (int) self::$db->value("SELECT version FROM order_snapshot WHERE order_ref = '1567495'"), 'the snapshot CW holds is the newer one');
        // the list changes again (a coupon given back), the money not: the list alone again
        $t = $t->modify('+1 hour');
        $v3 = [['kind' => 'coupon', 'code' => 'ZZTEST20', 'amount_inc' => 320, 'refunded' => true], self::list()[1]];
        $s->store($ch, '1567495', self::body(3, $v3, $lines), 'api');
        self::assertSame($before[0], self::$db->all("SELECT * FROM sale_line WHERE order_ref = '1567495' ORDER BY line_id"), 'its lines untouched again');
        self::assertSame(320, self::head($ch, '1567495')['refunded_inc']);
        // the money changes (a refund): the money work runs, as always
        $t = $t->modify('+1 hour');
        $refund = $lines;
        $refund['lines'][0]['refund_inc'] = 500;
        $s->store($ch, '1567495', self::body(4, $v3, $refund), 'api');
        self::assertSame(500, (int) self::$db->value("SELECT refund_inc FROM sale_line WHERE line_id = '91000131'"), 'a money change is worked out');
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, mixed>|null, 2: list<array<string, mixed>>} an order's lines, its row and the shop's days */
    private static function money(int $ch, string $ref): array
    {
        return [self::$db->all('SELECT * FROM sale_line WHERE order_ref = ? ORDER BY line_id', [$ref]), self::$db->one('SELECT * FROM sale_order WHERE order_ref = ?', [$ref]),
            self::$db->all('SELECT * FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch])];
    }

    /** @return list<array<string, mixed>> two lines of the test body with these line ids */
    private static function linesOf(string $a, string $b): array
    {
        return ['lines' => [['line_id' => $a] + self::body(1, null)['lines'][0], ['line_id' => $b] + self::body(1, null)['lines'][1]]];
    }

    public function testABackFillReplayWithTheSameMoneyChangesItsListAloneEvenTheSameList(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        // F1 #2 (the final review): a shop's back-fill replay (marked ?history=1; a forced one sends the same list again) with the money CW worked
        // out last changes its list and version alone: the money work never runs for it (a unit marked returned since, a cost moved: no figure
        // of the order may move because its coupons were sent again); here seen by the rows' own times, the clock an hour on
        $t = new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('UTC'));
        $s = new OrderSnapshots(self::$db, static function () use (&$t): \DateTimeImmutable {
            return $t;
        });
        $lines = self::linesOf('91000141', '91000142');
        self::assertSame('stored', $s->store($ch, '1567511', self::body(1, self::list(), $lines), 'api')['result'], 'worked out with its list (live)');
        $before = self::money($ch, '1567511');
        $t = $t->modify('+1 hour');
        $r = $s->accept($ch, '1567511', self::body(2, self::list(), $lines), 'api', false, true);
        self::assertSame('same', $r['result'], 'the same content, a newer version');
        self::assertSame(1, (int) self::$db->value("SELECT history FROM order_snapshot_queue WHERE order_ref = '1567511'"), 'its queue row marked a back-fill one');
        $s->applyQueued();
        self::assertSame($before, self::money($ch, '1567511'), 'its lines, its order row and the days as they were (not even their times moved): no money work');
        self::assertSame([2, 2], [self::head($ch, '1567511')['snapshot_version'], (int) self::$db->value("SELECT version FROM order_snapshot WHERE order_ref = '1567511'")],
            'its list and the snapshot CW holds take the newer version');
        // a LIVE snapshot with the same content and a newer version keeps the path it always had (the money work runs: the order row's time moves)
        $t = $t->modify('+1 hour');
        $s->store($ch, '1567511', self::body(3, self::list(), $lines), 'api');
        self::assertNotSame($before[1]['updated_at'] ?? null, self::$db->value("SELECT updated_at FROM sale_order WHERE order_ref = '1567511'"), 'a live one is worked out again');
    }

    public function testAListCwTookIsKeptWhenNewerSnapshotsWithoutOneReplaceItBeforeTheJob(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        // F1 #3 (the final review): v1 with a list waits for the money job; v2 (no list: a connector that could not send it whole, or an older
        // one) replaces it before the job, then v3 (no list, a refund): the list CW acknowledged with v1 is kept, with the version it came with
        $s = new OrderSnapshots(self::$db);
        $lines = self::linesOf('91000171', '91000172');
        self::assertSame('stored', $s->accept($ch, '1567531', self::body(1, self::list(), $lines), 'api')['result']);
        self::assertSame('stored', $s->accept($ch, '1567531', self::body(2, null, $lines), 'api')['result']);
        self::assertSame(1, (int) self::$db->value("SELECT discounts_from FROM order_snapshot_queue WHERE order_ref = '1567531'"), 'the waiting row keeps v1\'s list');
        $refund = $lines;
        $refund['lines'][0]['refund_inc'] = 500;
        self::assertSame('stored', $s->accept($ch, '1567531', self::body(3, null, $refund), 'api')['result']);
        $s->applyQueued();
        self::assertSame([1250, 320, 1], [self::head($ch, '1567531')['points_inc'] ?? null, self::head($ch, '1567531')['coupons_inc'] ?? null,
            self::head($ch, '1567531')['snapshot_version'] ?? null], 'v1\'s list, recorded with v1');
        self::assertSame(500, (int) self::$db->value("SELECT refund_inc FROM sale_line WHERE line_id = '91000171'"), 'v3\'s money worked out');
        self::assertSame(3, (int) self::$db->value("SELECT version FROM order_snapshot WHERE order_ref = '1567531'"));
        self::assertTrue(SaleDiscounts::ofOrder(self::$db, $ch, '1567531')['older'] ?? false, 'the order page says the list came with an earlier version');
    }

    public function testTheMoneyJobWorksTheLiveSnapshotsBeforeTheBackFillOnes(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        // F1 #4 (the final review): a back-fill snapshot waiting first, a live one after it: the money job takes the live one first
        $t = new \DateTimeImmutable('2026-11-20 10:00:00', new \DateTimeZone('UTC'));
        $s = new OrderSnapshots(self::$db, static function () use (&$t): \DateTimeImmutable {
            return $t;
        });
        $s->accept($ch, '1567521', self::body(1, self::list(), self::linesOf('91000151', '91000152')), 'api', false, true);
        $t = $t->modify('+1 minute');
        $s->accept($ch, '1567522', self::body(1, self::list(), self::linesOf('91000161', '91000162')), 'api');
        $r = $s->applyQueued(1);
        self::assertSame([1, ['1567521']], [$r['applied'], self::$db->column('SELECT order_ref FROM order_snapshot_queue WHERE failed = 0')],
            'the live one worked out first; the back-fill one still waits');
        // a back-fill snapshot replacing a live one that waits keeps it live
        $t = $t->modify('+1 minute');
        $s->accept($ch, '1567522', self::body(2, self::list(), ['grand_inc' => 1900] + self::linesOf('91000161', '91000162')), 'api');
        $s->accept($ch, '1567522', self::body(3, self::list(), ['grand_inc' => 1910] + self::linesOf('91000161', '91000162')), 'api', false, true);
        self::assertSame(0, (int) self::$db->value("SELECT history FROM order_snapshot_queue WHERE order_ref = '1567522'"), 'once live, live');
        $s->applyQueued();
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM order_snapshot_queue WHERE failed = 0'));
    }

    public function testTheCodesTableCountsEachOrderOnceInItsOtherCodesRowAndItsTotal(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        $s = new OrderSnapshots(self::$db);
        $c = static fn (string $code, int $p): array => ['kind' => 'coupon', 'code' => $code, 'amount_inc' => $p, 'refunded' => false];
        $order = static function (string $ref, array $list) use ($s, $ch): void {
            $disc = array_sum(array_column($list, 'amount_inc'));
            $s->store($ch, $ref, ['v' => 1, 'version' => 1, 'order_no' => $ref, 'status' => 'completed', 'placed_at' => '2026-11-12T10:00:00Z', 'paid_at' => '2026-11-12T10:00:00Z',
                'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'lines' => [['line_id' => $ref . '1', 'variant_id' => '1', 'qty' => 1, 'price_inc' => 5000,
                'discount_inc' => $disc, 'cancelled' => false, 'refund_inc' => 0, 'free' => false]], 'delivery' => null, 'order_refund_inc' => 0, 'grand_inc' => 5000 - $disc,
                'parcels' => [], 'discounts' => $list], 'api');
        };
        // R1 #15: 20 large codes, one order each; P uses two small codes; Q uses a large one and a small one
        for ($i = 1; $i <= 20; $i++) {
            $order((string) (4000 + $i), [$c(sprintf('ZZA%02d', $i), 100 + $i)]);
        }
        $order('4101', [$c('ZZB1', 5), $c('ZZB2', 6)]);
        $order('4102', [$c('ZZA01', 100), $c('ZZB1', 5)]);
        ProfitDays::rebuild(self::$db, $ch, '2026-11-12');
        OwnerDayFacts::markReady(self::$db, '2026-01-01', '2026-11-30', '2026-11-30 12:00:00');
        $page = $this->signIn($this->uiUser('finance'))->get('/ui/profit/dashboard', ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        self::assertSame(200, $page->status, $page->describe());
        self::assertSame('22', self::rows($page, 'dash-discount-table')[0][6], 'the day: 22 orders with a coupon');
        self::assertSame(['ZZA01', '2', '£2.01'], self::rows($page, 'dash-codes-table')[0], 'a code\'s orders: each order using it once');
        self::assertSame([[Words::say('DASH', 'code_rest', 2), '2', '£0.16'], [Words::DASH['total'], '22', '£23.26']], self::rows($page, 'dash-codes-table', 'tfoot'),
            'the other codes\' row and the total count each ORDER once (P used two of the other codes; Q a large and a small one): as the day table says');
    }

    /** @return list<list<string>> the rows of a table (by class) as text */
    private static function rows(UiResponse $r, string $class, string $part = 'tbody'): array
    {
        $xp = new \DOMXPath($r->dom());
        $out = [];
        foreach ($xp->query("//table[contains(@class, \"{$class}\")]/{$part}/tr") ?: [] as $tr) {
            $row = [];
            foreach ($xp->query('th|td', $tr) ?: [] as $c) {
                $row[] = trim((string) preg_replace('/\s+/u', ' ', (string) $c->textContent));
            }
            $out[] = $row;
        }
        return $out;
    }

    public function testTheOrderPageShowsItsPointsAndCouponCodes(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        $s = new OrderSnapshots(self::$db);
        $list = [['kind' => 'points', 'points' => 1250, 'amount_inc' => 1250, 'refunded' => false],
            ['kind' => 'coupon', 'code' => 'ZZTEST20', 'amount_inc' => 300, 'refunded' => false],
            ['kind' => 'coupon', 'code' => null, 'amount_inc' => 20, 'refunded' => true]];
        $s->store($ch, '1567480', self::body(1, $list, ['lines' => [['line_id' => '91000071'] + self::body(1, null)['lines'][0], ['line_id' => '91000072'] + self::body(1, null)['lines'][1]]]), 'api');
        $s->store($ch, '1567481', self::body(1, [], ['lines' => [['line_id' => '91000081', 'discount_inc' => 0] + self::body(1, null)['lines'][0]]]), 'api');
        $s->store($ch, '1567482', self::body(1, null, ['lines' => [['line_id' => '91000091'] + self::body(1, null)['lines'][0]]]), 'api');
        $s->store($ch, '1567483', self::body(1, [['kind' => 'coupon', 'code' => 'ZZTEST5', 'amount_inc' => 500, 'refunded' => false]],
            ['lines' => [['line_id' => '91000101'] + self::body(1, null)['lines'][0]]]), 'api');
        // a list sent with an earlier snapshot, the newest without one (an older connector): kept, and said to be from an earlier snapshot
        $s->store($ch, '1567484', self::body(1, self::list(), ['lines' => [['line_id' => '91000121'] + self::body(1, null)['lines'][0],
            ['line_id' => '91000122'] + self::body(1, null)['lines'][1]]]), 'api');
        $s->store($ch, '1567484', self::body(2, null, ['lines' => [['line_id' => '91000121'] + self::body(1, null)['lines'][0],
            ['line_id' => '91000122'] + self::body(1, null)['lines'][1]]]), 'api');
        $web = $this->signIn($this->uiUser('finance'));
        $page = static fn (string $ref): UiResponse => $web->get('/ui/profit/orders/view', ['store' => (string) $ch, 'ref' => $ref]);
        $p = $page('1567480');
        self::assertSame(200, $p->status, $p->describe());
        self::assertStringContainsString('<h2>' . Words::PROFIT['disc_table'] . '</h2>', $p->body);
        self::assertSame([
            [Words::say('PROFIT', 'disc_points', 1250), '£12.50'],
            [Words::say('PROFIT', 'disc_coupon', 'ZZTEST20'), '£3.00'],
            [Words::PROFIT['disc_coupon_nocode'] . ' ' . Words::PROFIT['disc_refunded'], '£0.20'],
            [Words::PROFIT['disc_total'], '£15.70'],
        ], self::rows($p, 'profit-order-discounts'), 'one row per entry (the code as sent), the one given back said so, the total');
        self::assertStringNotContainsString('disc-differs', $p->body, 'they add up to the order\'s discount: no note');
        self::assertStringContainsString(Words::PROFIT['disc_none'], $page('1567481')->text(), 'an empty list: none used');
        $notSent = $page('1567482');
        self::assertStringContainsString(Words::PROFIT['disc_not_sent'], $notSent->text(), 'no list from the shop: not sent yet');
        self::assertSame([], self::rows($notSent, 'profit-order-discounts'));
        $differs = $page('1567483');
        self::assertStringContainsString(Words::say('PROFIT', 'disc_differs', '£10.00', '£5.00'), $differs->text(), 'the mark: the order\'s discount and what the list adds up to');
        self::assertStringContainsString('disc-differs', $differs->body);
        $older = $page('1567484');
        self::assertSame(3, count(self::rows($older, 'profit-order-discounts')), 'the kept list: two entries and the total');
        self::assertStringContainsString(Words::PROFIT['disc_older'], $older->text());
        self::assertStringNotContainsString(Words::PROFIT['disc_older'], $p->text(), 'a list of the newest snapshot: no such note');
        // the page's look: CW's blocks, no inline style
        self::assertStringNotContainsString('style=', (string) preg_replace('/.*<main|<\/main>.*/s', '', $p->body));
    }

    /** Vape and Go's November: four paid orders with points / coupons, one without a list (an older connector), one re-send (not counted). */
    private function november(): int
    {
        $ch = (int) $this->site('vapeandgo', 'live')->channelId;
        $s = new OrderSnapshots(self::$db);
        $line = static fn (string $id, int $disc): array => ['line_id' => $id, 'variant_id' => '1', 'qty' => 1, 'price_inc' => 5000, 'discount_inc' => $disc,
            'cancelled' => false, 'refund_inc' => 0, 'free' => false];
        $order = static function (string $ref, string $paid, int $disc, ?array $list, array $more = []) use ($s, $ch, $line): void {
            $b = ['v' => 1, 'version' => 1, 'order_no' => $ref, 'status' => 'completed', 'placed_at' => $paid, 'paid_at' => $paid, 'gateway' => 'globalpay', 'currency' => 'GBP',
                'parent_ref' => null, 'lines' => [$line($ref . '1', $disc)], 'delivery' => null, 'order_refund_inc' => 0, 'grand_inc' => 5000 - $disc, 'parcels' => []];
            $b = $more + $b; // what the call names wins
            if ($list !== null) {
                $b['discounts'] = $list;
            }
            $s->store($ch, $ref, $b, 'api');
        };
        $c = static fn (string $code, int $p): array => ['kind' => 'coupon', 'code' => $code, 'amount_inc' => $p, 'refunded' => false];
        $pt = static fn (int $n): array => ['kind' => 'points', 'points' => $n * 100, 'amount_inc' => $n * 100, 'refunded' => false];
        $order('2001', '2026-11-03T10:00:00Z', 1500, [$pt(10), $c('ZZAAA', 500)]);
        $order('2002', '2026-11-03T11:00:00Z', 700, [$c('ZZBBB', 700)]);
        $order('2003', '2026-11-04T10:00:00Z', 900, [$pt(9)]);
        $order('2004', '2026-11-04T12:00:00Z', 400, null); // an older connector's snapshot: not split
        $order('2005', '2026-11-04T13:00:00Z', 300, [$c('ZZAAA', 300)], ['parent_ref' => '2001']); // a re-send: counted on no day
        // 24 more codes on the 10th, 1p to 24p each (26 codes in the period: the 20 largest shown, the 6 smallest summed)
        for ($i = 1; $i <= 24; $i++) {
            $order((string) (3000 + $i), '2026-11-10T10:00:00Z', $i, [$c(sprintf('ZZC%02d', $i), $i)]);
        }
        foreach (['2026-11-03', '2026-11-04', '2026-11-10'] as $d) {
            ProfitDays::rebuild(self::$db, $ch, $d);
        }
        OwnerDayFacts::markReady(self::$db, '2026-01-01', '2026-11-30', '2026-11-30 12:00:00');
        return $ch;
    }

    public function testTheDashboardSplitsTheDiscountsIntoPointsAndCouponsAndListsTheCodes(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = $this->november();
        $q = ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        foreach (['finance' => $this->uiUser('finance'), 'the business owner (view only)' => $this->ownerUser()] as $who => $user) {
            $page = $this->signIn($user)->get('/ui/profit/dashboard', $q);
            self::assertSame(200, $page->status, $who . ' ' . $page->describe() . ' ' . implode(' | ', self::$log));
            $head = self::rows($page, 'dash-discount-table', 'thead');
            self::assertSame([[Words::DASH['day_col'], Words::DASH['discount_orders'], Words::DASH['discount_total'], Words::DASH['disc_points'],
                Words::DASH['disc_points_orders'], Words::DASH['disc_coupons'], Words::DASH['disc_coupon_orders'], Words::DASH['disc_other']]], $head, $who);
            self::assertSame([
                [\CW\Ui\Html::day('2026-11-03'), '2', '£22.00', '£10.00', '1', '£12.00', '2', '£0.00'],
                [\CW\Ui\Html::day('2026-11-04'), '2', '£13.00', '£9.00', '1', '£0.00', '0', '£4.00'],
                [\CW\Ui\Html::day('2026-11-10'), '24', '£3.00', '£0.00', '0', '£3.00', '24', '£0.00'],
            ], self::rows($page, 'dash-discount-table'), "{$who}: each day split (the re-send counted on no day; the order without a list not split)");
            self::assertSame([[Words::DASH['total'], '28', '£38.00', '£19.00', '2', '£15.00', '26', '£4.00']], self::rows($page, 'dash-discount-table', 'tfoot'), $who);
            // the coupon codes used: by the money taken off, the largest first; the 20 largest, the rest summed in one row
            $codes = self::rows($page, 'dash-codes-table');
            self::assertCount(20, $codes, $who);
            self::assertSame([['ZZBBB', '1', '£7.00'], ['ZZAAA', '1', '£5.00'], ['ZZC24', '1', '£0.24']], array_slice($codes, 0, 3), "{$who}: the re-send's use of ZZAAA is not counted");
            self::assertSame(['ZZC07', '1', '£0.07'], $codes[19], $who);
            self::assertSame([[Words::say('DASH', 'code_rest', 6), '6', '£0.21'], [Words::DASH['total'], '26', '£15.00']], self::rows($page, 'dash-codes-table', 'tfoot'),
                "{$who}: the 6 smallest codes summed (1p + 2p + ... + 6p), then the period's coupons");
            self::assertStringContainsString('data-sortable="1"', (string) preg_replace('/^.*(<table[^>]*dash-codes-table[^>]*>).*$/s', '$1', $page->body), 'sortable');
            self::assertStringNotContainsString('Coupons and points used apart: coming', $page->text(), 'the "coming" note is gone');
        }
    }

    public function testOverThirtyOneDaysTheCardKeepsItsTotalsAndSaysToChooseFewerDays(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = $this->november();
        $page = $this->signIn($this->uiUser('finance'))->get('/ui/profit/dashboard', ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-08-01',
            'to' => '2026-11-30']);
        self::assertSame(200, $page->status, $page->describe());
        self::assertSame([[\CW\Ui\Html::day('2026-11-03'), '2', '£22.00', '-', '-', '-', '-', '-']], array_slice(self::rows($page, 'dash-discount-table'), 0, 1),
            'the day\'s totals as always; points and coupons not read over 31 days');
        self::assertSame([], self::rows($page, 'dash-codes-table'));
        self::assertStringContainsString(Words::say('DASH', 'disc_max_days', \CW\Profit\SaleDiscounts::MAX_DAYS), $page->text());
    }

    public function testAnOrdersOnlyChannelIsLeftOutOfTheCardAndTheInvariant(): void
    {
        // R2 (CW-1145 live, 0089): an orders_only channel (Hayati Vapes) has no sale_order and no snapshot: the Dashboard's shops, its split and
        // the invariant's channel list leave it out (the All shops card is the three websites' only)
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = $this->november();
        $hy = (int) $this->site('hayativapes', 'shadow')->channelId;
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$hy]);
        $page = $this->signIn($this->uiUser('finance'))->get('/ui/profit/dashboard', ['store' => 'all', 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame([Words::DASH['total'], '28', '£38.00', '£19.00', '2', '£15.00', '26', '£4.00'], self::rows($page, 'dash-discount-table', 'tfoot')[0],
            'All shops: the websites\' figures, the orders_only shop adds nothing');
        self::assertStringNotContainsString('Hayati Vapes', (string) preg_replace('/<nav.*?<\/nav>/s', '', (string) preg_replace('/^.*?<main/s', '', $page->body)),
            'no orders_only shop on the card');
        self::assertTrue(property_exists(\CW\Profit\SaleDiscounts::class, 'listed'), 'the invariant says which channels it reads (tests only)');
        $sql = '';
        \CW\Profit\SaleDiscounts::$listed = static function (string $q) use (&$sql): void {
            $sql = $q;
        };
        try {
            self::assertSame([], \CW\Profit\SaleDiscounts::invariants(self::$db, '2026-11-12'));
        } finally {
            \CW\Profit\SaleDiscounts::$listed = null;
        }
        self::assertStringContainsString("kind <> 'orders_only'", $sql, 'the invariant lists the websites only');
        self::assertGreaterThan(0, $ch);
    }

    public function testBeforeTheDailyFactsAreWholeTheCardSaysBeingPreparedAndReadsNoSplit(): void
    {
        self::assertTrue(self::tableExists('sale_discount'), 'migration 0090');
        $ch = $this->november();
        self::$db->exec("DELETE FROM profit_job WHERE job = 'owner_day_fact'");
        $page = $this->signIn($this->uiUser('finance'))->get('/ui/profit/dashboard', ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        self::assertSame(200, $page->status);
        self::assertSame([], self::rows($page, 'dash-codes-table'), 'no codes table before the facts are whole');
        self::assertStringContainsString(Words::DASH['facts_preparing'], $page->text());
    }
}
