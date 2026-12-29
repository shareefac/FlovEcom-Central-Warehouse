<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Stock;

use CW\Caller;
use CW\Tests\Support\OpWorkers;
use CW\Tests\Support\StockTestCase;

/**
 * CW-1327 (docs/decisions.md RW1, RW4): goods of an orders_only shop's sent order come back while something else touches the same unit or
 * the same item (two presses, a count, a merge): forced interleavings, one process per call (tests/Support/op_worker.php).
 */
final class OrdersOnlyReturnRaceTest extends StockTestCase
{
    use OpWorkers;

    protected function tearDown(): void
    {
        $this->stopWorkers();
        parent::tearDown();
    }

    /** @return array{0: Caller, 1: int} the shop and the item of its order W700.1: 3 units sent at 12:00, 7 of 10 left */
    private function sent(): array
    {
        $site = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only' WHERE id = ?", [$site->channelId]);
        $a = $this->item('strict', 10);
        $units = ['W700.1.1', 'W700.1.2', 'W700.1.3'];
        $this->ok($this->commit($site, 'W700.1', [self::line((string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$a]), ...$units)], 'unreserved'));
        $this->ok($this->ship($site, 'W700.1', $units));
        $this->assertBal(7, 0, 0, $a);
        return [$site, $a];
    }

    /** @return array<string, mixed> */
    private static function back(Caller $site, string $key): array
    {
        return self::op($site, 'return', ['order_ref' => 'W700.1', 'unit_ids' => ['W700.1.1'], 'key' => $key, 'at' => '2026-09-26T17:00:00Z', 'earliest' => '2026-09-26T16:00:00Z']);
    }

    private function waiting(string $table, int $n): void
    {
        for ($i = 0; $i < 5000 && $this->locks($table, 'WAITING') < $n; $i++) {
            usleep(4_000);
        }
        self::assertSame($n, $this->locks($table, 'WAITING'), "{$n} waiting on {$table}");
    }

    /** @return array<string, mixed> the one answer of worker $w */
    private function answer(int $w): array
    {
        $r = $this->collect($w)['results'][0];
        self::assertSame(200, $r['status'], json_encode($r));
        return $r['body'];
    }

    public function testTwoPressesAtOnceAddTheUnitOnce(): void
    {
        [$site, $a] = $this->sent();
        $hold = self::session();
        $hold->one("SELECT id FROM reservation WHERE order_ref = 'W700.1' FOR UPDATE");
        $w = [$this->spawn([self::back($site, 'back-1')]), $this->spawn([self::back($site, 'back-2')])];
        $this->waiting('reservation', 2);
        $hold->pdo()->commit();
        $got = array_map(fn (int $i): string => (string) $this->answer($i)['units'][0]['result'], $w);
        sort($got);
        self::assertSame(['already_returned', 'returned'], $got);
        $this->assertBal(8, 0, 0, $a);
    }

    public function testACountAtTheSameMomentIsNeverAddedTo(): void
    {
        [$site, $a] = $this->sent();
        $hold = self::session();
        $hold->one('SELECT on_hand FROM stock_balance WHERE warehouse_id = ? AND sku_id = ? FOR UPDATE', [self::warehouseId('MAIN'), $a]);
        $count = $this->spawn([['op' => 'move', 'key' => 'count-1', 'request' => ['type' => 'count', 'warehouse' => 'MAIN', 'doc_ref' => 'DOC-1',
            'counted_at' => '2026-09-26T17:59:00Z', 'lines' => [['sku_id' => $a, 'qty' => 9]]]]]);
        $this->waiting('stock_balance', 1);
        $back = $this->spawn([self::back($site, 'back-1')]);
        $this->waiting('stock_balance', 2);
        $hold->pdo()->commit();
        $this->answer($count);
        self::assertStringStartsWith('returned', (string) $this->answer($back)['units'][0]['result']);
        $this->assertBal(9, 0, 0, $a); // what was counted, whichever came first
        self::assertSame('returned', $this->unitState($site, 'W700.1.1'));
    }

    public function testAMergeInFlightIsSeen(): void
    {
        [$site, $a] = $this->sent();
        $b = $this->item('strict', 5);
        $merge = self::session();
        $merge->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$b, $a]);
        $back = $this->spawn([self::back($site, 'back-1')]);
        $this->waiting('sku', 1);
        $merge->pdo()->commit();
        self::assertSame('needs_count', $this->answer($back)['units'][0]['result']);
        $this->assertBal(7, 0, 0, $a);
        $this->assertBal(5, 0, 0, $b);
        self::assertSame($b, (int) self::$db->value("SELECT sku_id FROM count_review WHERE source = 'orders_only_back' AND status = 'open'"));
    }
}
