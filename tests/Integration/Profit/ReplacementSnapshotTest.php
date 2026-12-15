<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\CwException;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Profit\SnapshotBody;
use CW\Tests\Support\StockTestCase;

/**
 * CW-1147 part 1 (docs/decisions.md RPL2, RPL8; build/CONTRACT.md change 10): the snapshot's optional `replacement` is kept on its order
 * (sale_order.repl_kind, repl_reason, repl_of: the newest worked-out snapshot's, NULL without one) and in the stored body (no note), the answer
 * says it was kept (`replacement_kept`), and NOTHING else moves: every figure of the orders, their lines, the day and item-day summaries, the
 * first order's re-send cost and margin, Profit by order and the summary are the same with it, without it and after it is taken away; a body
 * without it is stored exactly as before (its hash; null is the same as absent: "same").
 */
final class ReplacementSnapshotTest extends StockTestCase
{
    private const DAY = '2026-12-14';
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/cw_c1147_' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** A day file of these orders (each with its `ref`) and its matching .sum (FinalReview3SnapshotTest's shape). */
    private function dayFile(array $orders, string $day = self::DAY): string
    {
        $file = "{$this->dir}/snapshots_vapeandgo_{$day}.jsonl";
        file_put_contents($file, implode("\n", array_map(static fn (array $o): string => json_encode($o, JSON_THROW_ON_ERROR), $orders)) . "\n");
        $lines = 0;
        $goods = 0;
        $delivery = 0;
        foreach ($orders as $o) {
            $lines += count($o['lines']);
            $goods += array_sum(array_map(static fn (array $l): int => $l['price_inc'] - $l['discount_inc'], $o['lines']));
            $delivery += (int) ($o['delivery']['charged_inc'] ?? 0);
        }
        file_put_contents("{$this->dir}/snapshots_vapeandgo_{$day}.sum", json_encode(['channel' => 'vapeandgo', 'day' => $day, 'orders' => count($orders), 'lines' => $lines,
            'goods_inc' => $goods, 'delivery_inc' => $delivery, 'file_sha256' => hash_file('sha256', $file)], JSON_THROW_ON_ERROR));
        return $file;
    }

    private static function price(int $sku, int $e4): void
    {
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', '2026-11-16 00:00:00', "
            . "'2026-11-16 00:00:00')", [$sku, $e4]);
        self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, '2026-11-16 00:00:00', '2026-11-16 00:00:00', 'start', ?, ?)",
            [$sku, 'start:' . $sku, $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** @return array<string, mixed> */
    private static function sl(string $id, int $price, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => '9100003', 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
            'free' => false];
    }

    /** @return array<string, mixed> */
    private static function body(array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => '9100004', 'status' => 'completed', 'placed_at' => '2026-12-14T09:59:00Z', 'paid_at' => '2026-12-14T10:00:00Z',
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => 'DPD', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1200,
            'parcels' => [['parcel_ref' => 'odl:91', 'tracking_no' => '15501234567890', 'carrier' => 'dpd', 'service_code' => '12', 'service' => 'DPD', 'status' => 'generated',
                'label_at' => '2026-12-14T11:00:00Z', 'shipped_at' => null, 'manual' => false, 'partial' => false]]];
    }

    /** The free re-send (the shop's clone: GBP 0, its parent the first order) and the paid replacement (an office order naming the first order). */
    private static function resend(int $version, array $over = []): array
    {
        return self::body([self::sl('9100012', 0, ['free' => true])], $over + ['version' => $version, 'order_no' => '9100005', 'parent_ref' => '9100004', 'gateway' => 'office',
            'grand_inc' => 0, 'paid_at' => '2026-12-14T15:00:00Z', 'parcels' => []]);
    }

    private static function paid(int $version, array $over = []): array
    {
        return self::body([self::sl('9100013', 600)], $over + ['version' => $version, 'order_no' => '9100006', 'gateway' => 'viva', 'grand_inc' => 960,
            'delivery' => ['method_id' => '12', 'method' => 'DPD', 'charged_inc' => 360, 'refund_inc' => 0], 'paid_at' => '2026-12-14T16:00:00Z', 'parcels' => []]);
    }

    /** Every figure CW keeps of the shop's orders and their days, as rows of strings (the replacement's own columns and the write times left out). */
    private static function figures(int $ch): array
    {
        $rows = static fn (string $sql): array => array_map(static fn (array $r): array => array_map(static fn (mixed $v): string => $v === null ? 'null' : (string) $v, $r),
            self::$db->all($sql, [$ch]));
        $orders = array_map(static function (array $r): array {
            unset($r['repl_kind'], $r['repl_reason'], $r['repl_of'], $r['updated_at'], $r['snapshot_version']);
            return $r;
        }, $rows('SELECT * FROM sale_order WHERE channel_id = ? ORDER BY order_ref'));
        $lines = array_map(static function (array $r): array {
            unset($r['updated_at'], $r['cost_at']);
            return $r;
        }, $rows('SELECT * FROM sale_line WHERE channel_id = ? ORDER BY line_id'));
        $v = new ProfitViews(self::$db);
        return ['orders' => $orders, 'lines' => $lines, 'days' => $rows('SELECT * FROM profit_day WHERE channel_id = ? ORDER BY day'),
            'items' => $rows('SELECT * FROM profit_item_day WHERE channel_id = ? ORDER BY day, sku_id'),
            'facts' => $rows('SELECT * FROM owner_day_fact WHERE channel_id = ? ORDER BY day'),
            'totals' => $v->totals(self::DAY, self::DAY, $ch),
            'by_order' => array_map(static fn (array $o): array => array_diff_key($o, ['href' => 1]), ProfitDays::snapshot(self::$db,
                static fn (): array => $v->orders(self::DAY, self::DAY, $ch, '', false)['rows'])),
            'first' => ProfitDays::snapshot(self::$db, static fn (): array => array_intersect_key((array) $v->order($ch, '9100004'), ['split' => 1, 'resends' => 1]))];
    }

    /** @return list<?string> the order's kind, reason and order replaced */
    private static function repl(int $ch, string $ref): array
    {
        return array_values((array) self::$db->one('SELECT repl_kind, repl_reason, repl_of FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, $ref]));
    }

    public function testTheObjectIsKeptOnItsOrderAndNoFigureMoves(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $a = $this->item('legacy');
        self::price($a, 30000);
        $this->listing($site, '9100003', $a);
        $s = new OrderSnapshots(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('UTC')));
        self::assertSame(['result' => 'stored', 'version' => 1000], $s->store($ch, '9100004', self::body([self::sl('9100011', 1200)]), 'api'));
        self::assertSame(['result' => 'stored', 'version' => 1000], $s->store($ch, '9100005', self::resend(1000), 'api'), 'no object: the answer as before');
        $s->store($ch, '9100006', self::paid(1000), 'api');
        $before = self::figures($ch);
        self::assertSame([null, null, null], self::repl($ch, '9100005'), 'no object: NULL');
        $hash = (string) self::$db->value("SELECT body_hash FROM order_snapshot WHERE channel_id = ? AND order_ref = '9100005'", [$ch]);
        self::assertSame(SnapshotBody::hash(SnapshotBody::parse(self::resend(1000), new \DateTimeImmutable('2026-12-15 10:00:00'))), $hash);
        // null is the same as absent: the same content, "same"
        self::assertSame(['result' => 'same', 'version' => 1000], $s->store($ch, '9100005', self::resend(1000, ['replacement' => null]), 'api'));

        // the shop sends the object (part 2): kept on the order and in the body (never the note), the answer says so, NO figure moves
        $r = $s->store($ch, '9100005', self::resend(1001, ['replacement' => ['kind' => 'free', 'reason' => 'lost', 'of' => '9100004', 'note' => 'Jane Smith 07700 900123']]), 'api');
        self::assertSame(['result' => 'stored', 'version' => 1001, 'replacement_kept' => true], $r);
        self::assertSame(['result' => 'stored', 'version' => 1001, 'replacement_kept' => true],
            $s->store($ch, '9100006', self::paid(1001, ['replacement' => ['kind' => 'paid', 'reason' => 'wrong item', 'of' => 9100004]]), 'api'));
        self::assertSame(['free', 'lost', '9100004'], self::repl($ch, '9100005'));
        self::assertSame(['paid', 'other', '9100004'], self::repl($ch, '9100006'), 'any other word: other');
        $body = json_decode((string) self::$db->value("SELECT body FROM order_snapshot WHERE channel_id = ? AND order_ref = '9100005'", [$ch]), true);
        self::assertEquals(['kind' => 'free', 'reason' => 'lost', 'of' => '9100004'], $body['replacement'] ?? null, 'the stored body (canonical JSON: its keys sorted)');
        self::assertStringNotContainsString('Jane', (string) self::$db->value("SELECT body FROM order_snapshot WHERE channel_id = ? AND order_ref = '9100005'", [$ch]));
        self::assertSame(['result' => 'same', 'version' => 1001, 'replacement_kept' => true],
            $s->store($ch, '9100005', self::resend(1001, ['replacement' => ['kind' => 'free', 'reason' => 'lost', 'of' => '9100004']]), 'api'), 'the same again: same, kept');
        self::assertEquals($before, self::figures($ch), 'every figure as without the object');
        self::assertSame([], ProfitDays::differences(self::$db, $ch, self::DAY), 'the day is what its orders add up to');

        // a newer snapshot without it (the newest worked-out snapshot is what the order says): NULL again, every figure the same
        self::assertSame(['result' => 'stored', 'version' => 1002], $s->store($ch, '9100005', self::resend(1002), 'api'));
        self::assertSame([null, null, null], self::repl($ch, '9100005'));
        self::assertSame(['paid', 'other', '9100004'], self::repl($ch, '9100006'), 'the other order keeps its own');
        self::assertEquals($before, self::figures($ch));
        self::assertSame([], ProfitDays::differences(self::$db, $ch, self::DAY));
        // the rebuild of the day from its orders gives the same rows
        self::assertSame([], ProfitDays::differences(self::$db, $ch, self::DAY));
    }

    public function testTheOrderItReplacesIsAnotherOrder(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $s = new OrderSnapshots(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-15 10:00:00', new \DateTimeZone('UTC')));
        try {
            $s->store($ch, '9100006', self::paid(1000, ['replacement' => ['kind' => 'paid', 'of' => '9100006']]), 'api');
            self::fail('an order never replaces itself');
        } catch (CwException $e) {
            self::assertSame(['bad_snapshot', 'replacement.of'], [$e->errorCode, $e->detail['field'] ?? null]);
        }
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = '9100006'", [$ch]), 'nothing stored');
    }

    /**
     * The final review C5 (Codex M5): the bulk files' dry run refuses an order that names itself as the order it replaces, as the API does (ONE check
     * for both, beside the parent_ref one); the write refuses it too and stores nothing.
     */
    public function testTheBulkFilesRefuseAnOrderThatReplacesItselfAsTheApiDoes(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $f = $this->dayFile([['ref' => '9100006'] + self::paid(1000, ['placed_at' => '2026-12-14T15:59:00Z', 'replacement' => ['kind' => 'paid', 'of' => '9100006']])]);
        foreach ([true, false] as $dry) {
            $log = [];
            $r = (new \CW\Profit\SnapshotImport(self::$db))->file('vapeandgo', $f, $dry, function (string $m) use (&$log): void {
                $log[] = $m;
            });
            self::assertSame(1, $r['refused'], ($dry ? 'the dry run: ' : 'the write: ') . implode("\n", $log));
            self::assertStringContainsString('(replacement.of): replacement.of must be another order', implode("\n", $log));
        }
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = '9100006'", [$ch]), 'nothing stored');
        self::assertNull(self::$db->value("SELECT 1 FROM order_snapshot WHERE channel_id = ? AND order_ref = '9100006'", [$ch]));
    }
}
