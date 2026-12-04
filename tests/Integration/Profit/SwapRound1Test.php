<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDashboard;
use CW\Profit\OwnerDayFacts;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Tests\Support\HookedStatement;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * The swap release, fix round 1 (the lead's decisions on the Codex review and the tester's check, LEAD_DECISIONS_R1.md; docs/decisions.md
 * SW26-SW30), the money side:
 *  - Codex 3: a swap on an order that is itself a re-send, and a sub order naming one order as both parent_ref and sub_of: each replacement
 *    line's cost is counted ONCE on the first order of the chain (its re-send cost or its swap cost, never both, never neither);
 *  - Codex 5 + the tester's M1/M2 (the ONE display rule): a sub order's margin and the loss lists leave a resolved replacement's cost out (a
 *    swap-only one has no margin; a mixed one is ranked on its ordinary lines); its money stays in its own profit and day;
 *  - Codex 6 / T-8b: a replacement that is the selling shop's own goods is split out of OUR swap cost and its unknown flag (item-owner periods);
 *  - Codex 7: a cancelled line that keeps its sale weighs in the order-level refund's split;
 *  - Codex 8: the Dashboard's "today so far" keeps a swap-only sub order's money, not as an order;
 *  - Codex 9: the money job works a snapshot out only under the guards THAT body needs (a queue row replaced at the same seq is read again);
 *  - Codex 12 / 13: bin/swap_rework.php never skips a busy order, and --verify-off;
 *  - T-obs: a sub order cancelled as a whole (its lines not cancelled, the link dropped) counts as today's rules say.
 * Made-up numbers only. Each test seen failing on fbdd55df on its assertions.
 */
final class SwapRound1Test extends StockTestCase
{
    private const DAY = '2026-11-28';
    private const PAID = '2026-11-28T10:00:00Z';
    private const SUB_PAID = '2026-11-28T15:00:00Z';

    private int $a = 0;
    private int $b = 0;
    private int $c = 0;

    private static function price(int $sku, int $e4): void
    {
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', '2026-11-16 00:00:00', "
            . "'2026-11-16 00:00:00')", [$sku, $e4]);
        self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, '2026-11-16 00:00:00', '2026-11-16 00:00:00', 'start', ?, ?)",
            [$sku, 'start:' . $sku, $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** A store whose listings sell A (GBP 2.50 a unit), B (GBP 4.00) and C (GBP 2.50). */
    private function shop(string $code): int
    {
        $site = $this->site($code, 'live');
        if ($this->a === 0) {
            $this->a = $this->item('legacy');
            $this->b = $this->item('legacy');
            $this->c = $this->item('legacy');
            self::price($this->a, 25000);
            self::price($this->b, 40000);
            self::price($this->c, 25000);
        }
        $this->listing($site, '9200001', $this->a);
        $this->listing($site, '9200002', $this->b);
        $this->listing($site, '9200003', $this->c);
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

    /** A sub order of $of: B free, replacing $a ($over: more of the body; $extra: more lines). */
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

    /** @return list<string> */
    private static function row(string $sql, array $params): array
    {
        return array_map(static fn (mixed $v): string => $v === null ? 'null' : (string) $v, array_values((array) self::$db->one($sql, $params)));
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

    // ---- Codex 3: a swap on a re-send ---------------------------------------------------------------------------------------------------

    public function testASwapOnAReSendPutsTheReplacementsCostOnceOnTheFirstOrder(): void
    {
        $ch = $this->shop('vapeandgo');
        // R sold A at GBP 10.00 (8.33 ex VAT, cost 2.50); A1 re-sent it (a clone of R: its cost 2.50 is R's re-send cost)
        self::store($ch, '9300010', self::body('9300010', [self::sl('9400010', '9200001', 1000)]));
        self::store($ch, '9300011', self::body('9300011', [self::sl('9400011', '9200001', 1000)], ['parent_ref' => '9300010', 'gateway' => 'office']));
        self::assertSame(['250', '3998'], self::row('SELECT resend_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300010']),
            '(8.33 - 2.50 - 2.50) / 8.33');
        // the re-send's unit was not on the shelf: cancelled, B (GBP 4.00) sent on a sub order of the re-send
        self::store($ch, '9300011', self::body('9300011', [self::sl('9400011', '9200001', 1000, ['cancelled' => true])], ['parent_ref' => '9300010', 'gateway' => 'office',
            'version' => 1001]));
        self::store($ch, '9300012', self::sub('9300012', '9300011', '9400012', '9400011'));
        self::assertSame(['1', '400'], self::row('SELECT swaps, swap_cost FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300011']));
        // R's re-send cost is the replacement's GBP 4.00 (the re-sent unit never left): (8.33 - 2.50 - 4.00) / 8.33
        self::assertSame(['400', '2197'], self::row('SELECT resend_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300010']),
            'the replacement of a re-sent unit costs the first order once');
        self::assertDaysWhole($ch);
    }

    public function testASubOrderNamingOneOrderAsParentAndSubOfCountsTheReplacementOnce(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, '9300020', self::body('9300020', [self::sl('9400020', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300021', self::sub('9300021', '9300020', '9400021', '9400020', ['parent_ref' => '9300020']));
        // R keeps its sale (8.33) with no cost of its own; the GBP 4.00 once: (8.33 - 4.00) / 8.33
        self::assertSame(['400', '0', '5198'], self::row('SELECT swap_cost, resend_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300020']),
            'its swap cost, never also its re-send cost');
        self::assertSame(['400', '400'], self::row('SELECT cost, swap_out_cost FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300021']));
        self::assertSame(['1', '833', '400'], self::row('SELECT orders, sale_ex, cost FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, self::DAY]),
            'the day: one order, its sale, the cost once');
        self::assertDaysWhole($ch);
    }

    // ---- Codex 5 + the tester's M1/M2: the ONE display rule ------------------------------------------------------------------------------

    public function testASubOrdersMarginLeavesTheReplacementOutAndItsMoneyAddsUpToTheDay(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        // a mixed sub order: the free replacement (4.00) and an ordinary line C at 6.00 (5.00 ex VAT, cost 2.50)
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001', [], [self::sl('9400003', '9200003', 600)]));
        // its margin on its ordinary line only: (5.00 - 2.50) / 5.00; never a loss (today: (5.00 - 6.50) / 5.00 = -30%)
        self::assertSame(['0', '650', '400', '5000'], self::row('SELECT swap_only, cost, swap_out_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?',
            [$ch, '9300002']));
        $v = new ProfitViews(self::$db);
        $rows = [];
        foreach ($v->orders(self::DAY, self::DAY, $ch, '', false)['rows'] as $r) {
            $rows[$r['ref']] = [$r['profit'], $r['margin_bp']];
        }
        ksort($rows);
        self::assertSame(['9300001' => [833, 5198], '9300002' => [-150, 5000]], $rows, 'each row its own money; the margins as the quality rule says');
        $day = $v->totals(self::DAY, self::DAY, $ch);
        self::assertSame($day['profit'], array_sum(array_column($rows, 0)), 'the Profit column adds up to the day');
        self::assertSame(['9300002', '9300001'], array_column($v->orders(self::DAY, self::DAY, $ch, '', true)['rows'], 'ref'),
            'the lowest margin first: the sub order on its ordinary line (50%), then the original with its swap (51.98%)');
        // a priced swap-only sub order: no margin of its own at all (its sale and cost stay in its money)
        self::store($ch, '9300004', self::body('9300004', [self::sl('9400004', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300005', self::sub('9300005', '9300004', '9400005', '9400004', ['grand_inc' => 1200], [], ['free' => false, 'price_inc' => 1200]));
        self::assertSame(['1', 'null'], self::row('SELECT swap_only, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300005']));
        self::assertDaysWhole($ch);
    }

    // ---- Codex 6 / T-8b: a shop's own replacement --------------------------------------------------------------------------------------

    public function testAShopsOwnReplacementIsSplitOutOfOurSwapCost(): void
    {
        $ch = $this->shop('vapebig');
        self::own($this->b, $ch); // B is Vape Big's own goods
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'));
        self::assertSame(['400', '400'], self::row('SELECT swap_cost, swap_own_cost FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300001']));
        $row = null;
        foreach ((new ProfitViews(self::$db))->orders(self::DAY, self::DAY, $ch, '', false)['rows'] as $r) {
            $row = $r['ref'] === '9300001' ? $r : $row;
        }
        self::assertNotNull($row);
        self::assertSame([0, 10000, 400], [$row['swap_cost'], $row['margin_bp'], $row['shop_own']['swap_cost'] ?? null],
            'ours: the shop\'s own replacement never costs us (our margin 100%); the shop\'s own side carries it');
        self::assertSame(['400', '400'], self::row('SELECT cost, own_cost FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, self::DAY]), 'the day splits it the same way');
        // the shop's own replacement waiting for its cost leaves OUR margin known
        self::$db->exec("UPDATE profit_job SET mark_at = '2026-11-28 12:00:00' WHERE job = 'item_cost'");
        self::store($ch, '9300004', self::body('9300004', [self::sl('9400004', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300005', self::sub('9300005', '9300004', '9400005', '9400004'));
        $page = (new ProfitViews(self::$db))->order($ch, '9300004');
        self::assertSame([1, 1, 10000], [(int) $page['order']['swap_open'], (int) $page['order']['swap_own_open'], $page['split']['ours']['margin_bp']]);
        self::assertDaysWhole($ch);
    }

    // ---- Codex 7: the order-level refund's split -------------------------------------------------------------------------------------------

    public function testAKeptSaleWeighsInTheOrderRefundsSplit(): void
    {
        $ch = $this->shop('vapebig');
        self::own($this->a, $ch); // the original's only line is the shop's own goods
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])], ['order_refund_inc' => 200]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'));
        // kept sale 10.00 (8.33 ex), refund 2.00 (1.67 ex): all of it the shop's own, none ours
        self::assertSame(['833', '167', '167'], self::row('SELECT own_sale_ex, own_refund_ex, order_refund_ex FROM sale_order WHERE channel_id = ? AND order_ref = ?',
            [$ch, '9300001']));
        self::assertDaysWhole($ch);
    }

    // ---- Codex 8: today so far ---------------------------------------------------------------------------------------------------------

    public function testTodaySoFarKeepsTheSwapsMoneyButNotAsAnOrder(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'));
        $d = (new OwnerDashboard(self::$db, Caller::system('t'), false))->build($ch, self::DAY, self::DAY, false, self::DAY, self::DAY . ' 23:00:00', static fn (string $m) => null);
        self::assertSame([1, 833, 400], [$d['today']['today']['orders'], $d['today']['today']['sales'], $d['today']['today']['cost']],
            'one order; the swap\'s GBP 4.00 in the cost, as the day has it');
    }

    // ---- Codex 9: the guards of the exact body -----------------------------------------------------------------------------------------

    public function testTheMoneyJobWorksABodyOutOnlyUnderTheGuardsThatBodyNeeds(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        // the sub order's first snapshot waits, without sub_of and without a link: its guards are its own only
        self::svc()->accept($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001', ['sub_of' => null, 'version' => 1999]), 'api');
        $w = TestDb::connect();
        $w->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookedStatement::class, []]);
        $wid = (int) $w->value('SELECT CONNECTION_ID()');
        $holder = 'unseen';
        HookedStatement::$before = [
            // once the worker holds the guards it chose, another worker works that row out and takes it away, and a new snapshot of the order WITH
            // its link arrives: a new queue row, again at seq 1
            'SELECT seq, version, body_hash, source, first_at' => static function () use ($ch): void {
                self::$db->exec("DELETE FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = '9300002'", [$ch]);
                self::svc()->accept($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'), 'api');
            },
            // while the link is written: whose is the original's guard
            'INSERT INTO sale_swap' => static function () use ($ch, &$holder): void {
                $holder = self::$db->value('SELECT IS_USED_LOCK(?)', [OrderSnapshots::lockName($ch, '9300001')]);
            },
        ];
        try {
            self::svc($w)->applyQueued();
        } finally {
            HookedStatement::$before = [];
        }
        self::assertSame($wid, $holder === null || $holder === 'unseen' ? $holder : (int) $holder, 'the body with the link is worked out under the original\'s guard');
        self::assertSame(['1', '400', '5198'], self::row('SELECT swap_kept, swap_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, '9300001']));
        self::assertDaysWhole($ch);
    }

    // ---- Codex 12 / 13: the re-work command -----------------------------------------------------------------------------------------------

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

    /** Two swap pairs of the shop (originals 9300001, 9300003; their sub orders 9300002, 9300004). */
    private function twoPairs(): int
    {
        $ch = $this->shop('vapeandgo');
        foreach ([['9300001', '9300002', '9400001', '9400002'], ['9300003', '9300004', '9400003', '9400004']] as [$o, $s, $a, $b]) {
            self::store($ch, $o, self::body($o, [self::sl($a, '9200001', 1000, ['cancelled' => true])]));
            self::store($ch, $s, self::sub($s, $o, $b, $a));
        }
        return $ch;
    }

    public function testTheReworkNeverSkipsABusyOrder(): void
    {
        $ch = $this->twoPairs();
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('off') WHERE setting_key = 'profit.swap_rule'");
        // the second pair's original is held by another money writer: both of its orders are left busy, named, and the --after stays before them
        $guard = OrderSnapshots::lockName($ch, '9300003');
        self::assertSame(1, (int) self::$db->value('SELECT GET_LOCK(?, 0)', [$guard]));
        try {
            $busy = self::rework('--go');
        } finally {
            self::$db->value('SELECT RELEASE_LOCK(?)', [$guard]);
        }
        self::assertSame(1, $busy['code'], 'exit 1 while an order is left busy: ' . $busy['err'] . $busy['out']);
        self::assertStringContainsString("{$ch}:9300003", $busy['err']);
        self::assertStringContainsString("{$ch}:9300004", $busy['err']);
        self::assertStringContainsString("go on with --after={$ch}:9300002", $busy['out'], 'the resume point stays before the first busy order');
        self::assertSame(['1', '1'], self::row("SELECT swap_kept, swaps FROM sale_order WHERE channel_id = ? AND order_ref = '9300003'", [$ch]), 'still swapped: not skipped');
        $rest = self::rework('--go', '--after=' . $ch . ':9300002');
        self::assertSame(0, $rest['code'], $rest['err'] . $rest['out']);
        self::assertSame(['0', '0'], self::row("SELECT swap_kept, swaps FROM sale_order WHERE channel_id = ? AND order_ref = '9300003'", [$ch]));
    }

    public function testVerifyOffSaysWhatStillCarriesASwap(): void
    {
        $ch = $this->twoPairs();
        $not = self::rework('--verify-off');
        self::assertSame(1, $not['code'], $not['err'] . $not['out']);
        self::assertStringContainsString('ON (set it off first)', $not['out']);
        self::assertStringContainsString('4 orders, 2 lines, 1 day rows; 2 links resolved', $not['out']);
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('off') WHERE setting_key = 'profit.swap_rule'");
        self::assertSame(1, self::rework('--verify-off')['code'], 'the rule off alone: the figures still carry the swaps');
        self::assertSame(0, self::rework('--go')['code']);
        $clean = self::rework('--verify-off');
        self::assertSame(0, $clean['code'], $clean['err'] . $clean['out']);
        self::assertStringContainsString('clean', $clean['out']);
        self::assertSame(2, self::rework('--verify-off', '--go')['code'], '--verify-off reads only');
        self::assertGreaterThan(0, $ch);
    }

    // ---- T-obs: a sub order cancelled as a whole -------------------------------------------------------------------------------------

    public function testASubOrderCancelledAsAWholeCountsAsTodaysRulesSay(): void
    {
        $w = $this->shop('vapeandgo');
        $t = $this->shop('vapebig'); // the same snapshots, no link ever: today's rules
        foreach ([$w, $t] as $ch) {
            self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        }
        self::store($w, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'));
        $plain = self::sub('9300002', '9300001', '9400002', '9400001');
        unset($plain['lines'][0]['replaces'], $plain['lines'][0]['reason']);
        self::store($t, '9300002', $plain);
        // the shop cancels the sub order as a whole: its status cancelled, its line not cancelled (the shop's own rows), the link dropped by 0.4.22
        $whole = ['status' => 'cancelled', 'version' => 2001];
        $cancelled = array_replace($plain, $whole);
        self::store($w, '9300002', $cancelled);
        self::store($t, '9300002', $cancelled);
        $f = static fn (int $ch): array => self::$db->all('SELECT order_ref, units, sale_ex, cost, margin_bp FROM sale_order WHERE channel_id = ? ORDER BY order_ref', [$ch]);
        self::assertSame($f($t), $f($w), 'as today: the line is not cancelled, so B\'s unit and cost count (the money follows the lines, PR6, never the status)');
        self::assertSame(['1', '400'], self::row("SELECT units, cost FROM sale_order WHERE channel_id = ? AND order_ref = '9300002'", [$w]));
        self::assertDaysWhole($w);
    }
}
