<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Clock;
use CW\Profit\OrderSnapshots;
use CW\Profit\ReturnsSweep;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * DL92, the final Astra review (Medium): a return whose order is BUSY when the returns sweep works it out (another writer holds its guards: a
 * Royal Mail bill's long hold) keeps the sweep's mark at that return, so the next sweep reads it again, even when the next sweep's window would
 * otherwise start after it (a backlog older than the one-hour overlap); a refusal moves the mark on as before (the nightly check reads it).
 */
final class ReturnsSweepBusyTest extends StockTestCase
{
    public function testAReturnOfABusyOrderIsReadAgainByTheNextSweep(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $a = $this->item('legacy', 10);
        $at = '2026-11-16 00:00:00';
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, 10000, 'erp_bin', ?, ?)", [$a, $at, $at]);
        self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, ?, ?, 'start', ?, 10000)", [$a, $at, $at, 'start:' . $a]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
        $this->listing($site, '1', $a);
        $this->ok($this->commit($site, '9001', [self::line('1', '9100026')]));
        $this->ok($this->ship($site, '9001', ['9100026']));
        (new OrderSnapshots(self::$db))->store($ch, '9001', ['v' => 1, 'version' => 1000, 'order_no' => 'VPG1', 'status' => 'completed',
            'placed_at' => '2026-11-19T09:59:00Z', 'paid_at' => '2026-11-19T10:00:00Z', 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => '9100026', 'variant_id' => '1', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 1200,
                'free' => false]],
            'delivery' => ['method_id' => '12', 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0,
            'grand_inc' => 0, 'parcels' => []], 'api');
        $this->ok($this->res->returnUnits($site, '9001', ['9100026'], $this->key('ret')));
        $restocked = static fn (): string => (string) self::$db->value("SELECT restocked FROM sale_line WHERE channel_id = ? AND line_id = '9100026'", [$ch]);
        self::assertSame('0', $restocked());

        // three hours on (a backlog): the order's guards held elsewhere while the sweep works it out
        $other = TestDb::connect();
        self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 0)', [OrderSnapshots::lockName($ch, '9001')]));
        try {
            $r = (new ReturnsSweep(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('+3 hours')))->run();
        } finally {
            $other->value('SELECT RELEASE_ALL_LOCKS()');
        }
        self::assertSame([0, 1], [$r['orders'], $r['failed']], 'busy: counted and named');
        self::assertSame('0', $restocked());
        $ret = (string) self::$db->value("SELECT MIN(created_at) FROM stock_ledger WHERE movement_type = 'return' AND channel_id = ?", [$ch]);
        self::assertLessThanOrEqual($ret, $r['mark_at'], 'the mark stays at that return');

        // the next sweep, two hours later (its window would start after that return): it is read again and worked out
        $r = (new ReturnsSweep(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('+5 hours')))->run();
        self::assertSame([1, 0], [$r['orders'], $r['failed']]);
        self::assertSame('1', $restocked());
    }
}
