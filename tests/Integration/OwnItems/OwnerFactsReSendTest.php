<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnItems;

use CW\Caller;
use CW\Items\ItemOwners;
use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDayFacts;
use CW\Tests\Support\StockTestCase;

/**
 * CW-1198 F3 (the tester's check of F2): the Dashboard's "sold at a loss" fact of a first order follows Profit by order's rule (only CW's share of a
 * re-send is deducted) on the SNAPSHOT path too (point 9's test gap), and when a re-send's goods become the shop's own after it was stored (an
 * item mark backdated before its paid time: OrderSnapshots::reown of the re-send), the first order's fact moves with it (M1). After each step the
 * stored facts are exactly what the orders say (OwnerDayFacts::differences = []).
 */
final class OwnerFactsReSendTest extends StockTestCase
{
    private const DAY = '2026-11-19';
    private Caller $vb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vb = $this->site('vapebig', 'live');
    }

    /** An item's buying price from $at, the cost job's mark far ahead (costs are fixed at once). */
    private static function price(int $sku, int $e4): void
    {
        $at = '2026-11-16 00:00:00';
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', ?, ?) AS n "
            . 'ON DUPLICATE KEY UPDATE unit_cost_e4 = n.unit_cost_e4', [$sku, $e4, $at, $at]);
        self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, ?, ?, 'start', ?, ?)",
            [$sku, $at, $at, 'start:' . $sku . ':' . bin2hex(random_bytes(4)), $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** @return array<string, mixed> */
    private static function sl(string $id, string $variant, int $price): array
    {
        return ['line_id' => $id, 'variant_id' => $variant, 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false];
    }

    /** @return array<string, mixed> */
    private static function body(array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => 'VBF', 'status' => 'completed', 'placed_at' => '2026-11-19T09:59:00Z', 'paid_at' => '2026-11-19T10:00:00Z',
            'gateway' => 'paypal', 'currency' => 'GBP', 'parent_ref' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0,
            'grand_inc' => 1200, 'parcels' => []];
    }

    /** Our item at £5 a unit, the item that will be Vape Big's own at £10 a unit; sold at £12 inc VAT (£10 ex). @return array{0: int, 1: int} */
    private function items(): array
    {
        $ours = $this->item('legacy', 0, 'Our liquid 10ml');
        $own = $this->item('legacy', 0, 'Hayati 4000 Blue Razz');
        self::price($ours, 50000);
        self::price($own, 100000);
        $this->listing($this->vb, '41001', $ours);
        $this->listing($this->vb, '41002', $own);
        return [$ours, $own];
    }

    private function store(string $ref, array $lines, array $over = []): void
    {
        $r = (new OrderSnapshots(self::$db))->store((int) $this->vb->channelId, $ref, self::body($lines, $over), 'api');
        self::assertContains($r['result'], ['stored', 'same']);
    }

    private function loss(): int
    {
        return (int) (self::$db->value('SELECT at_loss FROM owner_day_fact WHERE channel_id = ? AND day = ?', [$this->vb->channelId, self::DAY]) ?? 0);
    }

    private function assertWhole(string $when): void
    {
        self::assertSame([], OwnerDayFacts::differences(self::$db, (int) $this->vb->channelId, self::DAY), $when);
    }

    /** Point 9 on the snapshot path: a first order's £5 CW profit with a paid re-send of the shop's own goods (£10) is no loss. */
    public function testAReSendOfTheShopsOwnGoodsIsNoLossOnTheSnapshotPath(): void
    {
        [, $own] = $this->items();
        (new ItemOwners(self::$db))->add(Caller::system('own_items_kit'), (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$own]), 'Vape Big\'s own goods',
            '2026-11-16 00:00:00');
        $this->store('9501', [self::sl('9501-1', '41001', 1200)]);
        $this->assertWhole('the first order');
        self::assertSame(0, $this->loss(), '£5 of CW profit');
        $this->store('9502', [self::sl('9502-1', '41002', 0)], ['order_no' => 'VBF2', 'parent_ref' => '9501', 'paid_at' => '2026-11-19T12:00:00Z']);
        self::assertSame(1000, (int) self::$db->value("SELECT own_cost FROM sale_order WHERE order_ref = '9502'"), 'the re-send sent the shop\'s own goods');
        $this->assertWhole('the re-send of the shop\'s own goods');
        self::assertSame(0, $this->loss(), 'only CW\'s share of the re-send is deducted: no loss, as Profit by order shows');
    }

    /** M1: the re-send's goods marked the shop's own after it was stored (its split changed by reown): the first order's fact follows. */
    public function testAReSendMadeTheShopsOwnLaterMovesTheFirstOrdersLoss(): void
    {
        [, $own] = $this->items();
        $this->store('9601', [self::sl('9601-1', '41001', 1200)]);
        $this->store('9602', [self::sl('9602-1', '41002', 0)], ['order_no' => 'VBF3', 'parent_ref' => '9601', 'paid_at' => '2026-11-19T12:00:00Z']);
        $this->assertWhole('a re-send of our goods');
        self::assertSame(1, $this->loss(), 'our £10 re-send: a loss');
        // the item marked Vape Big's own from before the re-send was paid (the go-live kit's backdated mark), the re-send's split written again
        (new ItemOwners(self::$db))->add(Caller::system('own_items_kit'), (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$own]), 'Vape Big\'s own goods',
            '2026-11-16 00:00:00');
        (new OrderSnapshots(self::$db))->reown((int) $this->vb->channelId, '9602');
        self::assertSame(1000, (int) self::$db->value("SELECT own_cost FROM sale_order WHERE order_ref = '9602'"), 'the re-send is the shop\'s own goods now');
        $this->assertWhole('after the re-send\'s split moved');
        self::assertSame(0, $this->loss(), 'the first order is no loss any more, as Profit by order shows');
    }
}
