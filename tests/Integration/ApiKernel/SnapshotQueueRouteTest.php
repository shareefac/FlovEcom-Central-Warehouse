<?php

declare(strict_types=1);

namespace CW\Tests\Integration\ApiKernel;

use CW\Profit\OrderSnapshots;
use CW\Tests\Support\ApiKernelTestCase;

/**
 * CW-1204 R1 #8 (Codex round 1): GET /v1/snapshot-queue through the real /v1 kernel: CW's money queue (the snapshots waiting for the minute
 * job), shared by the three shops' discounts back-fills: how many wait, how old the oldest is, and whether a back-fill may queue more now
 * (below OrderSnapshots::BACKFILL_MAX_WAITING and BACKFILL_MAX_AGE_SEC: headroom for new orders). Read only, any mode, a store's key; no key
 * no answer. Made-up orders. Seen failing on 0c0b6566 on its assertion.
 */
final class SnapshotQueueRouteTest extends ApiKernelTestCase
{
    private static function wait(int $ch, int $n, string $at): void
    {
        for ($i = 1; $i <= $n; $i++) {
            self::$db->exec("INSERT INTO order_snapshot_queue (channel_id, order_ref, seq, version, body_hash, body, source, first_at, queued_at) VALUES (?, ?, 1, 1, ?, '{}', 'api', ?, ?)",
                [$ch, (string) (880000 + $i + 1000 * $n), str_repeat('a', 64), $at, $at]);
        }
    }

    public function testAStoreAsksWhetherCwsMoneyQueueTakesMoreBackFill(): void
    {
        [$site, $key] = $this->apiSite('vapebig', 'off');
        $res = $this->call('GET', '/v1/snapshot-queue', $key);
        self::assertSame(200, $res->status, 'the route exists (an older CW answers 404: the back-fill stops)');
        $d = self::data($res);
        ksort($d);
        self::assertSame(['backfill_ok' => true, 'max_age_sec' => OrderSnapshots::BACKFILL_MAX_AGE_SEC, 'max_waiting' => OrderSnapshots::BACKFILL_MAX_WAITING,
            'oldest_sec' => 0, 'waiting' => 0], $d, 'an empty queue: room');
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        self::wait((int) $site->channelId, 10, $now);
        $d = self::data($this->call('GET', '/v1/snapshot-queue', $key));
        self::assertSame([10, true], [$d['waiting'], $d['backfill_ok']], 'a few waiting, fresh: room');
        self::$db->exec('DELETE FROM order_snapshot_queue');
        self::wait((int) $site->channelId, OrderSnapshots::BACKFILL_MAX_WAITING, $now);
        self::assertFalse(self::data($this->call('GET', '/v1/snapshot-queue', $key))['backfill_ok'], 'as many as the limit wait: no more back-fill now');
        self::$db->exec('DELETE FROM order_snapshot_queue');
        $old = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-' . (OrderSnapshots::BACKFILL_MAX_AGE_SEC + 30) . ' seconds')->format('Y-m-d H:i:s.u');
        self::wait((int) $site->channelId, 1, $old);
        $d = self::data($this->call('GET', '/v1/snapshot-queue', $key));
        self::assertSame([1, false], [$d['waiting'], $d['backfill_ok']], 'the oldest waits longer than the limit (the job lags): no more back-fill now');
        self::assertGreaterThanOrEqual(OrderSnapshots::BACKFILL_MAX_AGE_SEC, $d['oldest_sec']);
        self::$db->exec("UPDATE order_snapshot_queue SET failed = 1");
        self::assertTrue(self::data($this->call('GET', '/v1/snapshot-queue', $key))['backfill_ok'], 'a refused snapshot (failed) is not waiting work');
        self::assertSame(401, $this->call('GET', '/v1/snapshot-queue', null)->status, 'no key, no answer');
        self::$db->exec('DELETE FROM order_snapshot_queue');
    }

    public function testAnOrdersOnlyShopIsRefusedTheRoute(): void
    {
        // R2 (CW-1145 live, 0089): an orders_only channel (Hayati Vapes) has no snapshots and no back-fill: the kernel's allow-list refuses it
        [$hy, $key] = $this->apiSite('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$hy->channelId]);
        $res = $this->call('GET', '/v1/snapshot-queue', $key);
        self::assertSame(403, $res->status, $res->json());
        self::assertStringContainsString('not_for_this_channel', $res->json());
    }
}
