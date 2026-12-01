<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDayFacts;
use CW\Profit\ProfitDays;
use CW\Tests\Support\StockTestCase;

/**
 * CW-1198 (0088, docs/decisions.md OV17; the lead, 1 Dec 2026): the Dashboard's daily facts are kept by every order snapshot under its day
 * guards (the paid day, the parcels' LABEL days before and now, the chain's first order's day) and by ProfitDays::rebuild in the same
 * transaction: after each step the stored rows are exactly what the orders and parcels say (differences() = []), a follow-up labelled days
 * after the order is paid counts on its label day, and a rebuild of any day changes nothing.
 */
final class OwnerDayFactsTest extends StockTestCase
{
    private const DAYS = ['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-05', '2026-11-10'];

    protected function setUp(): void
    {
        parent::setUp();
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** @return array<string, mixed> */
    private static function sl(string $id, int $price, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => '9300009', 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
            'free' => false];
    }

    /** @return array<string, mixed> */
    private static function parcel(string $ref, string $label, bool $partial = false): array
    {
        return ['parcel_ref' => $ref, 'tracking_no' => null, 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV', 'service' => 'Royal Mail Tracked 48 (2-4 Working Days)',
            'status' => 'generated', 'label_at' => $label, 'shipped_at' => null, 'manual' => false, 'partial' => $partial];
    }

    /** @return array<string, mixed> */
    private static function body(array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => 'VPG9300001', 'status' => 'completed', 'placed_at' => '2026-11-01T09:59:00Z', 'paid_at' => '2026-11-01T10:00:00Z',
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0,
            'grand_inc' => 0, 'parcels' => []];
    }

    private function assertWhole(int $ch, string $when): void
    {
        foreach (self::DAYS as $d) {
            self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, $d), "{$when}: {$d}");
        }
    }

    private static function fact(int $ch, string $day, string $field): int
    {
        return (int) (self::$db->value("SELECT {$field} FROM owner_day_fact WHERE channel_id = ? AND day = ?", [$ch, $day]) ?? 0);
    }

    public function testTheDailyFactsFollowEverySnapshotAndARebuildChangesNothing(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $a = $this->item('legacy');
        self::price($a, 30000);
        $this->listing($site, '9300009', $a);
        $s = new OrderSnapshots(self::$db);
        $p1 = self::parcel('odl:1', '2026-11-02T10:00:00Z');
        // 1. paid 1 Nov (UK), one parcel labelled 2 Nov
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200)], ['parcels' => [$p1]]), 'api');
        $this->assertWhole($ch, 'the first snapshot');
        self::assertSame([1, 1, 0], [self::fact($ch, '2026-11-01', 'paid'), self::fact($ch, '2026-11-01', 'counted'), self::fact($ch, '2026-11-01', 'multi_orders')]);
        // 2. a second parcel labelled 10 Nov: the order is in two parcels (its paid day) and the 10 Nov parcel a follow-up (its LABEL day)
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200)], ['version' => 1001, 'parcels' => [$p1, self::parcel('odl:2', '2026-11-10T10:00:00Z')]]), 'api');
        $this->assertWhole($ch, 'a parcel labelled nine days later');
        self::assertSame([1, 1, 0], [self::fact($ch, '2026-11-01', 'multi_orders'), self::fact($ch, '2026-11-10', 'follow_parcels'), self::fact($ch, '2026-11-02', 'follow_parcels')]);
        // 3. another order: paid 3 Nov by PayPal with a discount, sent in part
        $s->store($ch, '9300002', self::body([self::sl('9300102', 1000, ['discount_inc' => 200])], ['order_no' => 'VPG9300002', 'paid_at' => '2026-11-03T09:00:00Z',
            'gateway' => 'paypal', 'parcels' => [self::parcel('odl:3', '2026-11-03T12:00:00Z', true)]]), 'api');
        $this->assertWhole($ch, 'a part parcel and a discount');
        self::assertSame([1, 1, 200], [self::fact($ch, '2026-11-03', 'part_orders'), self::fact($ch, '2026-11-03', 'with_discount'), self::fact($ch, '2026-11-03', 'discount_inc')]);
        self::assertSame(1, (int) self::$db->value("SELECT orders FROM owner_day_way WHERE channel_id = ? AND day = '2026-11-03' AND gateway = 'paypal'", [$ch]));
        // 4. a re-send of the first order: its first order's re-send figures on ITS paid day (1 Nov); the re-send itself counts nowhere
        $s->store($ch, '9300003', self::body([self::sl('9300103', 0)], ['order_no' => 'VPG9300003', 'paid_at' => '2026-11-05T09:00:00Z', 'parent_ref' => '9300001']), 'api');
        $this->assertWhole($ch, 'a re-send');
        self::assertSame([1, 1, 0], [self::fact($ch, '2026-11-01', 'resends'), self::fact($ch, '2026-11-01', 'resent_orders'), self::fact($ch, '2026-11-05', 'paid')]);
        // 5. the first order refunded whole, its 10 Nov parcel gone
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200, ['refund_inc' => 1200])], ['version' => 1002, 'parcels' => [$p1]]), 'api');
        $this->assertWhole($ch, 'a refund and a parcel removed');
        self::assertSame([1, 0, 0], [self::fact($ch, '2026-11-01', 'refunded'), self::fact($ch, '2026-11-10', 'follow_parcels'), self::fact($ch, '2026-11-01', 'multi_orders')]);
        // 6. each day rebuilt: the same rows (the snapshots and the rebuild keep the same figures)
        $rows = static fn (): array => [self::$db->all('SELECT * FROM owner_day_fact WHERE channel_id = ? ORDER BY day', [$ch]),
            self::$db->all('SELECT * FROM owner_day_way WHERE channel_id = ? AND orders <> 0 ORDER BY day, gateway', [$ch])];
        $before = $rows();
        foreach (self::DAYS as $d) {
            ProfitDays::rebuild(self::$db, $ch, $d);
        }
        $after = $rows();
        $nonZero = static fn (array $list): array => array_values(array_filter($list, static fn (array $r): bool => array_filter(array_intersect_key($r, array_flip(OwnerDayFacts::FIELDS))) !== []));
        self::assertSame($nonZero($before[0]), $nonZero($after[0]), 'a rebuild changes no figure');
        self::assertSame($before[1], $after[1]);
        $this->assertWhole($ch, 'after the rebuild');
    }

    public function testTheBackfillRebuildsTheHistoryAndMarksItWholeOnlyWhenWhole(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, gateway, vat_bp, units, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'BF1', 'BF1', '2026-11-01 10:00:00', '2026-11-01', 'globalpay', 2000, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch]);
        self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units) VALUES (?, ?, 1, 1)', [$ch, '2026-11-01']);
        self::assertNull(OwnerDayFacts::ready(self::$db));
        self::assertSame(1, OwnerDayFacts::compute(self::$db, $ch, '2026-11-01')['day']['paid']);
        self::$db->exec('DELETE FROM owner_day_fact');
        self::$db->exec('DELETE FROM owner_day_way');
        self::assertNotSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-01'), 'not backfilled yet: the day differs');
        foreach (['2026-11-01', '2026-11-02'] as $d) {
            self::$db->transaction(static function (\CW\Db $db) use ($ch, $d): void {
                OwnerDayFacts::rebuild($db, $ch, $d);
            });
        }
        self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-01'));
        OwnerDayFacts::markReady(self::$db, '2026-11-01', '2026-11-02', '2026-11-02 12:00:00');
        self::assertNotNull(OwnerDayFacts::ready(self::$db));
        self::$db->exec("DELETE FROM profit_job WHERE job = 'owner_day_fact'");
    }
}
