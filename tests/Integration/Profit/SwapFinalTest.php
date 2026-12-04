<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDayFacts;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * The swap release, the FINAL review's fixes on the money side (the lead's FINAL_DECISIONS.md; docs/decisions.md SW42-SW46):
 *  - 6: bin/swap_rework.php finds an order whose stored body sends links but has no sale_swap row (the release before's money job worked it out
 *    after a rollback) and works it out again; --verify-off counts such bodies;
 *  - 8: --verify-off requires every one of the thirteen order columns of 0092 to be zero;
 *  - 13: order refs compared as strings: a numeric-ref mixed-owner sub order worked out again three times keeps its day and its facts;
 *  - 14: a first order whose re-sent unit was swapped for a replacement with no known cost shows NO margin (list, ranking, loss facts);
 *  - F4: another bin/swap_rework.php run holding its lock = exit 4 (BUSY), nothing done or verified.
 * Made-up numbers only. Each seen failing on e258a29d on its assertions.
 */
final class SwapFinalTest extends StockTestCase
{
    private const DAY = '2026-11-28';
    private const PAID = '2026-11-28T10:00:00Z';
    private const SUB_PAID = '2026-11-28T15:00:00Z';

    private int $a = 0;
    private int $b = 0;
    private int $c = 0;
    private int $d = 0;
    private int $n = 0;

    private static function price(int $sku, int $e4): void
    {
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', '2026-11-16 00:00:00', "
            . "'2026-11-16 00:00:00')", [$sku, $e4]);
        self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, '2026-11-16 00:00:00', '2026-11-16 00:00:00', 'start', ?, ?)",
            [$sku, 'start:' . $sku, $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** A store whose listings sell A (cost GBP 2.50), B (4.00), C (2.50), D (2.00) and N (no buying price). */
    private function shop(string $code): int
    {
        $site = $this->site($code, 'live');
        if ($this->a === 0) {
            $this->a = $this->item('legacy');
            $this->b = $this->item('legacy');
            $this->c = $this->item('legacy');
            $this->d = $this->item('legacy');
            $this->n = $this->item('legacy');
            self::price($this->a, 25000);
            self::price($this->b, 40000);
            self::price($this->c, 25000);
            self::price($this->d, 20000);
        }
        foreach ([['9200001', $this->a], ['9200002', $this->b], ['9200003', $this->c], ['9200004', $this->d], ['9200005', $this->n]] as [$v, $sku]) {
            $this->listing($site, $v, $sku);
        }
        return (int) $site->channelId;
    }

    /** @return array<string, mixed> */
    private static function sl(string $id, string $variant, int $price, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => $variant, 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
            'free' => false];
    }

    /** @return array<string, mixed> */
    private static function body(string $no, array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => $no, 'status' => 'completed', 'placed_at' => '2026-11-28T09:59:00Z', 'paid_at' => self::PAID,
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => null, 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1000, 'parcels' => []];
    }

    /** A sub order of $of: B free, replacing $a ($over: more of the body; $extra: more lines; $bLine: more of B's line). */
    private static function sub(string $no, string $of, string $b, string $a, array $over = [], array $extra = [], array $bLine = []): array
    {
        return self::body($no, [self::sl($b, '9200002', 0, $bLine + ['free' => true, 'replaces' => [$a], 'reason' => 'not_on_shelf']), ...$extra],
            $over + ['gateway' => 'office', 'sub_of' => $of, 'paid_at' => self::SUB_PAID, 'placed_at' => '2026-11-28T14:59:00Z', 'grand_inc' => 0, 'version' => 2000]);
    }

    private static function svc(?\CW\Db $db = null): OrderSnapshots
    {
        return new OrderSnapshots($db ?? self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', new \DateTimeZone('UTC')));
    }

    private static function store(int $ch, string $ref, array $body): void
    {
        self::svc()->store($ch, $ref, $body, 'api');
    }

    /**
     * Stores the snapshots at the same moment, each by its own process (accept + the money work, as the bulk files do: swap_snapshot_worker.php).
     *
     * @param list<array{0: int, 1: string, 2: array<string, mixed>}> $jobs
     */
    private static function together(array $jobs): void
    {
        $start = microtime(true) + 1.5;
        $procs = [];
        foreach ($jobs as [$ch, $ref, $body]) {
            $pipes = [];
            $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', __DIR__ . '/swap_snapshot_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes, dirname(__DIR__, 3), ['CW_SLOT' => (string) getenv('CW_SLOT'), 'CW_DB_NAME' => TestDb::name()] + getenv());
            fwrite($pipes[0], json_encode(['channel' => $ch, 'ref' => $ref, 'body' => $body, 'start' => $start], JSON_THROW_ON_ERROR) . "\n");
            fclose($pipes[0]);
            $procs[] = [$p, $pipes];
        }
        foreach ($procs as [$p, $pipes]) {
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($p), $err . $out);
            self::assertSame('stored', json_decode(trim($out), true, 16, JSON_THROW_ON_ERROR)['result'] ?? $out);
        }
    }

    /** @return list<string> */
    private static function row(string $sql, array $params): array
    {
        return array_map(static fn (mixed $v): string => $v === null ? 'null' : (string) $v, array_values((array) self::$db->one($sql, $params)));
    }

    /** Every money figure of a store's orders, lines, days and daily facts (to compare two stores fed the same snapshots). */
    private static function figures(int $ch): array
    {
        $oc = 'order_ref, units, goods_inc, discount_inc, line_refund_inc, sale_inc, sale_ex, cost, units_no_cost, order_refund_ex, resends, resend_cost, margin_bp, '
            . 'own_units, own_sale_ex, own_cost, swap_kept, swaps, swap_cost, swap_open, swap_out_cost, swap_only';
        return [
            'orders' => self::$db->all("SELECT {$oc} FROM sale_order WHERE channel_id = ? ORDER BY order_ref", [$ch]),
            'lines' => self::$db->all('SELECT line_id, order_ref, units, sale_inc, sale_ex, cost, cancelled, swap_kept FROM sale_line WHERE channel_id = ? ORDER BY line_id', [$ch]),
            'days' => self::$db->all('SELECT day, ' . implode(', ', ProfitDays::DAY_FIELDS) . ' FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch]),
            'facts' => self::$db->all('SELECT day, ' . implode(', ', OwnerDayFacts::FIELDS) . ' FROM owner_day_fact WHERE channel_id = ? ORDER BY day', [$ch]),
        ];
    }

    private static function assertDaysWhole(int $ch, string ...$days): void
    {
        foreach ($days === [] ? [self::DAY] : $days as $d) {
            self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, $ch, $d), static fn (string $m): bool => !str_contains($m, 'a row of zeros kept'))),
                "profit day {$d} is what its orders add up to");
            self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, $d), "the daily facts of {$d} are what its orders add up to");
        }
    }

    /** item $sku is the selling shop $ch's own goods from 1 Nov 2026 (CW-1153's periods) */
    private static function own(int $sku, int $ch): void
    {
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, '2026-11-01 00:00:00', 'the shop own', 'test', "
            . "'2026-11-01 00:00:00')", [$sku, $ch]);
    }

    private static function rule(string $v): void
    {
        self::$db->exec('UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = ?', [$v, 'profit.swap_rule']);
    }

    /** @return array{code: int, out: string, err: string} */
    private static function rework(string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/swap_rework.php", '--db=' . TestDb::name(), '--admin', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out, 'err' => $err];
    }


    /** @return array<string, mixed> the money rows of a store (orders, days, facts) */
    private static function money(int $ch): array
    {
        return [
            'orders' => self::$db->all('SELECT order_ref, units, sale_ex, cost, own_cost, margin_bp, swap_kept, swap_cost, swap_own_cost, swap_out_cost, swap_out_own_cost, '
                . 'swap_only FROM sale_order WHERE channel_id = ? ORDER BY order_ref', [$ch]),
            'days' => self::$db->all('SELECT day, ' . implode(', ', ProfitDays::DAY_FIELDS) . ' FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch]),
            'facts' => self::$db->all('SELECT day, ' . implode(', ', OwnerDayFacts::FIELDS) . ' FROM owner_day_fact WHERE channel_id = ? ORDER BY day', [$ch]),
        ];
    }

    // ---- 13: refs as strings ------------------------------------------------------------------------------------------------------------

    public function testANumericRefMixedOwnerSubOrderWorkedOutAgainThreeTimesKeepsItsDayAndFacts(): void
    {
        $ch = $this->shop('vapebig');
        self::own($this->d, $ch); // D is Vape Big's own goods
        // the sub order: B free in place of A (ours, GBP 4.00), C ours at GBP 6.60 (5.50 ex VAT, cost 2.50: GBP 3.00 of margin), D the shop's own
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001', [], [self::sl('9400003', '9200003', 660), self::sl('9400004', '9200004', 500)]));
        self::assertSame(['400', '400'], self::row("SELECT swap_out_cost, cost - own_cost - 250 FROM sale_order WHERE channel_id = ? AND order_ref = '9300002'", [$ch]));
        self::assertDaysWhole($ch);
        $first = self::money($ch);
        for ($n = 1; $n <= 3; $n++) {
            self::assertTrue(self::svc()->recompute($ch, '9300002'), "work-out {$n}");
            self::assertDaysWhole($ch);
            self::assertSame($first, self::money($ch), "work-out {$n}: every figure as before");
        }
        self::assertSame(['0'], self::row('SELECT at_loss FROM owner_day_fact WHERE channel_id = ? AND day = ?', [$ch, self::DAY]), 'not sold at a loss: ours makes GBP 3.00');
    }

    // ---- 14: any re-send reads its chain --------------------------------------------------------------------------------------------

    public function testAFirstOrderWhoseSwappedReSentUnitsReplacementHasNoCostShowsNoMargin(): void
    {
        $ch = $this->shop('vapebig');
        self::own($this->d, $ch);
        // R sold A (ours) and D (the shop's own); A1 re-sent A, its unit not on the shelf: N (no buying price) sent in its place on a sub order of A1
        self::store($ch, '9300010', self::body('9300010', [self::sl('9400010', '9200001', 1000), self::sl('9400013', '9200004', 500)]));
        self::store($ch, '9300011', self::body('9300011', [self::sl('9400011', '9200001', 1000, ['cancelled' => true])], ['parent_ref' => '9300010', 'gateway' => 'office']));
        self::store($ch, '9300012', self::sub('9300012', '9300011', '9400012', '9400011', [], [], ['variant_id' => '9200005']));
        self::assertSame(['0', '0', 'null'], self::row("SELECT resends, resend_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = '9300010'", [$ch]),
            'its re-sends count no unit and no known cost; its margin is not known');
        $v = new ProfitViews(self::$db);
        $row = null;
        foreach ($v->orders(self::DAY, self::DAY, $ch, '', false)['rows'] as $r) {
            $row = $r['ref'] === '9300010' ? $r : $row;
        }
        self::assertNotNull($row);
        self::assertNull($row['margin_bp'], 'Profit by order: no margin while its replacement has no known cost');
        self::assertNotContains('9300010', array_column($v->orders(self::DAY, self::DAY, $ch, '', true)['rows'], 'ref'), 'never ranked by a margin it does not have');
        self::assertDaysWhole($ch);
    }

    // ---- 6: a linked body without its links ------------------------------------------------------------------------------------------

    public function testTheReworkFindsALinkedBodyTheOldMoneyJobAppliedWithoutItsLinks(): void
    {
        $ch = $this->shop('vapeandgo');
        $now = new OrderSnapshots(self::$db); // CW's real clock: the body is stored after 0092 was applied here
        $now->store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]), 'api');
        $now->store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'), 'api');
        self::assertSame(['1'], self::row("SELECT resolved FROM sale_swap WHERE channel_id = ? AND sub_ref = '9300002'", [$ch]));
        // a rollback: the release before's money job works both orders out again from the stored bodies, ignoring `replaces` (today's figures),
        // and never makes a link
        self::rule('off');
        self::assertSame(0, self::rework('--go')['code']);
        self::$db->exec('DELETE FROM sale_swap WHERE channel_id = ?', [$ch]);
        self::assertSame(['0', '0'], self::row("SELECT swap_kept, swap_cost FROM sale_order WHERE channel_id = ? AND order_ref = '9300001'", [$ch]));
        $v = self::rework('--verify-off');
        self::assertSame(1, $v['code'], 'a stored body with links not worked out under this release: not clean: ' . $v['out']);
        self::assertStringContainsString('1 stored bodies with links not worked out', $v['out']);
        // forward again: the re-work finds it, its link made and resolved
        self::rule('on');
        $go = self::rework('--go');
        self::assertSame(0, $go['code'], $go['err'] . $go['out']);
        self::assertSame(['1'], self::row("SELECT resolved FROM sale_swap WHERE channel_id = ? AND sub_ref = '9300002'", [$ch]));
        self::assertSame(['1', '400'], self::row("SELECT swap_kept, swap_cost FROM sale_order WHERE channel_id = ? AND order_ref = '9300001'", [$ch]));
        self::assertDaysWhole($ch);
    }

    // ---- 8: every order column of 0092 -------------------------------------------------------------------------------------------------

    public function testVerifyOffRequiresEveryOrderColumnOf0092ToBeZero(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'));
        self::rule('off');
        self::assertSame(0, self::rework('--go')['code']);
        self::assertSame(0, self::rework('--verify-off')['code']);
        foreach (['swap_out_own_nc', 'swap_out_own_wait'] as $col) {
            self::$db->exec("UPDATE sale_order SET {$col} = 1 WHERE channel_id = ? AND order_ref = '9300002'", [$ch]);
            $v = self::rework('--verify-off');
            self::assertSame(1, $v['code'], "{$col} left at 1: not clean: " . $v['out']);
            self::assertStringContainsString('still carrying a swap figure: 1 orders', $v['out']);
            self::$db->exec("UPDATE sale_order SET {$col} = 0 WHERE channel_id = ? AND order_ref = '9300002'", [$ch]);
        }
        self::assertSame(0, self::rework('--verify-off')['code']);
    }

    // ---- F4: one run at a time, said -------------------------------------------------------------------------------------------------

    public function testAnotherReworkRunHoldingTheLockIsBusyNeverDone(): void
    {
        $this->shop('vapeandgo');
        $lock = 'cw_job:swap_rework:' . TestDb::name();
        self::assertSame(1, (int) self::$db->value('SELECT GET_LOCK(?, 0)', [$lock]));
        try {
            foreach ([['--go'], ['--verify-off']] as $args) {
                $r = self::rework(...$args);
                self::assertSame(4, $r['code'], implode(' ', $args) . ': BUSY, never 0: ' . $r['out'] . $r['err']);
                self::assertStringContainsString('not run: another run of bin/swap_rework.php holds its lock', $r['err']);
                self::assertStringNotContainsString(' ok', $r['out']);
            }
        } finally {
            self::$db->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
        self::assertNotSame(4, self::rework('--verify-off')['code'], 'the lock free again: it runs');
    }
}
