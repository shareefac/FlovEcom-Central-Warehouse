<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDashboard;
use CW\Profit\OwnerDayFacts;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitMath;
use CW\Profit\ProfitViews;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * The swap release, fix round 2 (the lead's decisions on the second Codex review and the tester's re-check, LEAD_DECISIONS_R2.md; docs/decisions.md
 * SW34-SW38), the money side:
 *  - A1 (Codex r2 3 and 8): ONE relationship per order: a re-send (parent_ref) is never a swap's sub order, its links stay unresolved (re_send) and
 *    every figure is today's (PR8), whatever arrives first; the supported case (a swap on an ORDINARY sub order of a re-send) gives its chain's first
 *    order the same figures in every arrival order; bin/swap_rework.php --verify-off re-derives every chain's first order and the days of those
 *    orders and fails while a stored figure differs;
 *  - A3 (Codex r2 6): a mixed sub order's real loss stays on the loss list while its replacement's cost is not known (no price, or waiting);
 *  - A4 (Codex r2 7, the tester's T2-L2): an owner correction of a replacement moves its original's swap figures; a chain's first order whose re-sent
 *    unit was swapped (re-sends 0, their cost not 0) carries its re-sends' cost and split.
 * Made-up numbers only. Seen failing on 2de3a2b7 on their assertions, except where a test says it guards behaviour 2de3a2b7 already had.
 */
final class SwapRound2Test extends StockTestCase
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

    /** R sold A (cancelled: not on the shelf) and C at GBP 10.00 each. */
    private static function original(string $ref, string $aLine, string $cLine): array
    {
        return self::body($ref, [self::sl($aLine, '9200001', 1000, ['cancelled' => true]), self::sl($cLine, '9200003', 1000)]);
    }

    /** X: B sent free in place of A on an order that names R as BOTH its parent_ref (a re-send) and its sub_of; $link: with `replaces`. */
    private static function reSendNamingItsOriginal(string $ref, string $of, string $bLine, string $aLine, bool $link): array
    {
        $x = self::sub($ref, $of, $bLine, $aLine, ['parent_ref' => $of]);
        if (!$link) {
            unset($x['lines'][0]['replaces'], $x['lines'][0]['reason']);
        }
        return $x;
    }

    // ---- A1: one relationship per order ---------------------------------------------------------------------------------------------------

    public function testAReSendIsNeverASwapsSubOrderWhateverArrivesFirst(): void
    {
        $w = $this->shop('vapeandgo'); // its re-send sends the link
        $t = $this->shop('vapebig'); // the same snapshots without the link: today's rules (PR8)
        $pairs = ['9300020' => ['9300021', '9400020', '9400021', '9400022'], '9300030' => ['9300031', '9400030', '9400031', '9400032'],
            '9300040' => ['9300041', '9400040', '9400041', '9400042']];
        // the original first
        foreach ([$w, $t] as $ch) {
            [$x, $a, $b, $c] = $pairs['9300020'];
            self::store($ch, '9300020', self::original('9300020', $a, $c));
            self::store($ch, $x, self::reSendNamingItsOriginal($x, '9300020', $b, $a, $ch === $w));
        }
        // the re-send first (Codex r2 3: R read the re-send's GBP 4.00 before the link was settled and added it again as a swap)
        foreach ([$w, $t] as $ch) {
            [$x, $a, $b, $c] = $pairs['9300030'];
            self::store($ch, $x, self::reSendNamingItsOriginal($x, '9300030', $b, $a, $ch === $w));
            self::store($ch, '9300030', self::original('9300030', $a, $c));
        }
        // both at once (two money writers; the store without the link one after the other)
        [$x, $a, $b, $c] = $pairs['9300040'];
        self::together([[$w, '9300040', self::original('9300040', $a, $c)], [$w, $x, self::reSendNamingItsOriginal($x, '9300040', $b, $a, true)]]);
        self::store($t, '9300040', self::original('9300040', $a, $c));
        self::store($t, $x, self::reSendNamingItsOriginal($x, '9300040', $b, $a, false));

        foreach ($pairs as $r => [$x]) {
            self::assertSame(['0', 're_send'], self::row('SELECT resolved, why FROM sale_swap WHERE channel_id = ? AND sub_ref = ?', [$w, $x]),
                "{$x}: a re-send is never a swap's sub order");
            // R keeps no sale of A; the re-send's GBP 4.00 once, as its re-send cost: (8.33 - 2.50 - 4.00) / 8.33
            self::assertSame(['0', '0', '1', '400', '2197'], self::row('SELECT swap_kept, swap_cost, resends, resend_cost, margin_bp FROM sale_order WHERE channel_id = ? '
                . 'AND order_ref = ?', [$w, (string) $r]), "{$r}: PR8 alone");
            self::assertSame(['0', '0'], self::row('SELECT swap_only, swap_out_cost FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$w, $x]));
        }
        self::assertSame(self::figures($t), self::figures($w), 'every figure as today\'s rules give them');
        // Codex r2 8: "today so far" counts the re-send as today does (never a swap-only sub order left out of the money)
        $today = static fn (int $ch): array => (new OwnerDashboard(self::$db, Caller::system('t'), false))->build($ch, self::DAY, self::DAY, false, self::DAY,
            self::DAY . ' 23:00:00', static fn (string $m) => null)['today']['today'];
        self::assertSame($today($t), $today($w));
        self::assertDaysWhole($w);
    }

    /** A re-send A1 of R (R sold A at GBP 10.00) whose unit was not on the shelf: cancelled, B sent on an ORDINARY sub order S of A1 (the supported case). */
    private function swapOnAReSend(int $ch, string $r, string $a1, string $s, string $order): void
    {
        $n = substr($r, -2);
        $bodies = [
            'r' => [$r, self::body($r, [self::sl("94{$n}0", '9200001', 1000)])],
            'a' => [$a1, self::body($a1, [self::sl("94{$n}1", '9200001', 1000, ['cancelled' => true])], ['parent_ref' => $r, 'gateway' => 'office'])],
            's' => [$s, self::sub($s, $a1, "94{$n}2", "94{$n}1")],
        ];
        if (str_contains($order, '+')) {
            [$first, $rest] = explode('+', $order, 2);
            foreach (str_split($first) as $k) {
                self::store($ch, ...$bodies[$k]);
            }
            self::together(array_map(static fn (string $k): array => [$ch, ...$bodies[$k]], str_split($rest)));
            return;
        }
        foreach (str_split($order) as $k) {
            self::store($ch, ...$bodies[$k]);
        }
    }

    public function testASwapOnAnOrdinarySubOrderOfAReSendGivesTheFirstOrderTheSameFiguresInEveryArrivalOrder(): void
    {
        $ch = $this->shop('vapeandgo');
        $cases = ['ras' => '930001', 'sar' => '930002', 'rsa' => '930003', 'asr' => '930004', 'r+as' => '930005'];
        foreach ($cases as $order => $p) {
            $this->swapOnAReSend($ch, "{$p}0", "{$p}1", "{$p}2", $order);
        }
        foreach ($cases as $order => $p) {
            // R: the replacement of its re-sent unit once, as its re-send cost (the re-send counts no unit: re-sends 0); (8.33 - 2.50 - 4.00) / 8.33
            self::assertSame(['0', '400', '2197'], self::row('SELECT resends, resend_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, "{$p}0"]),
                "arriving {$order}: the first order");
            self::assertSame(['1', '1', '400'], self::row('SELECT swap_kept, swaps, swap_cost FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, "{$p}1"]),
                "arriving {$order}: the re-send keeps its sale, its swap's cost on it");
            self::assertSame(['1', null], array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v,
                array_values((array) self::$db->one('SELECT resolved, why FROM sale_swap WHERE channel_id = ? AND sub_ref = ?', [$ch, "{$p}2"]))));
        }
        self::assertDaysWhole($ch);
        // the way back from these rows: the rule off, the re-work, the check
        self::rule('off');
        self::assertSame(0, self::rework('--go')['code']);
        $v = self::rework('--verify-off');
        self::assertSame(0, $v['code'], $v['err'] . $v['out']);
        self::assertDaysWhole($ch);
    }

    public function testTheWayBackChecksEveryChainsFirstOrderAndItsDays(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, '9300020', self::original('9300020', '9400020', '9400022'));
        self::store($ch, '9300021', self::reSendNamingItsOriginal('9300021', '9300020', '9400021', '9400020', true));
        $this->swapOnAReSend($ch, '9300010', '9300011', '9300012', 'sar');
        self::rule('off');
        self::assertSame(0, self::rework('--go')['code']);
        $clean = self::rework('--verify-off');
        self::assertSame(0, $clean['code'], $clean['err'] . $clean['out']);
        // a first order whose stored re-send cost (and its day's facts, written from it) its chain does not give (Codex r2 3: what a stale root
        // looked like; the day adds up to its rows, so only the chain shows it): the check fails
        self::$db->exec("UPDATE sale_order SET resend_cost = resend_cost + 400 WHERE channel_id = ? AND order_ref = '9300020'", [$ch]);
        self::$db->exec('UPDATE owner_day_fact SET resend_cost = resend_cost + 400 WHERE channel_id = ? AND day = ?', [$ch, self::DAY]);
        $root = self::rework('--verify-off');
        self::assertSame(1, $root['code'], 'a chain\'s first order whose stored figures differ from its chain: ' . $root['out']);
        self::assertStringContainsString('1 chain first orders and 0 days', $root['out']);
        self::$db->exec("UPDATE sale_order SET resend_cost = resend_cost - 400 WHERE channel_id = ? AND order_ref = '9300020'", [$ch]);
        self::$db->exec('UPDATE owner_day_fact SET resend_cost = resend_cost - 400 WHERE channel_id = ? AND day = ?', [$ch, self::DAY]);
        self::assertSame(0, self::rework('--verify-off')['code']);
        // ... and a day whose facts are not what its orders add up to
        self::$db->exec('UPDATE owner_day_fact SET resend_cost = resend_cost + 400 WHERE channel_id = ? AND day = ?', [$ch, self::DAY]);
        $day = self::rework('--verify-off');
        self::assertSame(1, $day['code'], 'a day whose facts differ: ' . $day['out']);
        self::assertStringContainsString('0 chain first orders and 1 days', $day['out']);
        self::$db->exec('UPDATE owner_day_fact SET resend_cost = resend_cost - 400 WHERE channel_id = ? AND day = ?', [$ch, self::DAY]);
        self::assertSame(0, self::rework('--verify-off')['code']);
    }

    // ---- A3: a real loss stays on the loss list while the replacement's cost is not known ------------------------------------------------------

    public function testAMixedSubOrdersRealLossStaysOnTheLossListWhileItsReplacementsCostIsNotKnown(): void
    {
        $ch = $this->shop('vapebig');
        self::own($this->d, $ch); // D is Vape Big's own goods
        // a mixed sub order: the free replacement N has no buying price; C (ours) sold at GBP 2.00 (1.67 ex VAT, cost 2.50: a real loss); D the shop's own
        $mixed = [self::sl('9400003', '9200003', 200), self::sl('9400006', '9200004', 500)];
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001', [], $mixed, ['variant_id' => '9200005']));
        // the same with a replacement that is waiting for its cost (added to the sub order after its other lines were costed, the cost job behind)
        self::store($ch, '9300004', self::body('9300004', [self::sl('9400004', '9200001', 1000, ['cancelled' => true])]));
        $later = self::sub('9300005', '9300004', '9400005', '9400004', [], [self::sl('9400007', '9200003', 200), self::sl('9400008', '9200004', 500)]);
        $first = $later;
        array_shift($first['lines']);
        self::store($ch, '9300005', ['version' => 1999] + $first);
        self::$db->exec("UPDATE profit_job SET mark_at = '2026-11-28 12:00:00' WHERE job = 'item_cost'");
        self::store($ch, '9300005', $later);
        $v = new ProfitViews(self::$db);
        $rows = [];
        foreach ($v->orders(self::DAY, self::DAY, $ch, '', false)['rows'] as $r) {
            $rows[$r['ref']] = $r;
        }
        foreach (['9300002', '9300005'] as $ref) {
            $r = $rows[$ref];
            self::assertNotNull($r['margin_bp'], "{$ref}: ours is known (the replacement's unknown cost is the original's)");
            self::assertSame(ProfitMath::marginBp($r['sale'] - $r['cost'], $r['sale']), $r['margin_bp'], "{$ref}: ours on its ordinary line of ours");
            self::assertLessThan(0, $r['margin_bp']);
        }
        self::assertNull($rows['9300001']['margin_bp'], 'the original carries its replacement\'s unknown cost');
        $lowest = array_column($v->orders(self::DAY, self::DAY, $ch, '', true)['rows'], 'margin_bp', 'ref');
        self::assertSame(['9300002', '9300005'], array_map('strval', array_keys(array_filter($lowest, static fn (?int $m): bool => $m !== null && $m < 0))),
            'both on the loss list');
        self::assertSame(['2'], self::row('SELECT at_loss FROM owner_day_fact WHERE channel_id = ? AND day = ?', [$ch, self::DAY]), 'sold at a loss: both');
        self::assertSame(['1', '0'], self::row("SELECT swap_out_nc, swap_out_wait FROM sale_order WHERE channel_id = ? AND order_ref = '9300002'", [$ch]));
        self::assertSame(['0', '1'], self::row("SELECT swap_out_nc, swap_out_wait FROM sale_order WHERE channel_id = ? AND order_ref = '9300005'", [$ch]));
        self::assertDaysWhole($ch);
    }

    // ---- A4: owner corrections; a first order whose re-sent unit was swapped ----------------------------------------------------------------

    public function testAnOwnerCorrectionOfTheReplacementMovesItsOriginalsSwapFigures(): void
    {
        $ch = $this->shop('vapebig');
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true])]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'));
        self::assertSame(['400', '0'], self::row("SELECT swap_cost, swap_own_cost FROM sale_order WHERE channel_id = ? AND order_ref = '9300001'", [$ch]));
        // B turns out to be Vape Big's own goods since 1 Nov (a period added after the sale): the sale's owners are put right
        self::own($this->b, $ch);
        self::assertTrue(self::svc()->reown($ch, '9300002'));
        self::assertSame(['400', '400'], self::row("SELECT swap_out_cost, swap_out_own_cost FROM sale_order WHERE channel_id = ? AND order_ref = '9300002'", [$ch]));
        self::assertSame(['400', '400'], self::row("SELECT swap_cost, swap_own_cost FROM sale_order WHERE channel_id = ? AND order_ref = '9300001'", [$ch]),
            'the original\'s swap is now the shop\'s own goods');
        $row = null;
        foreach ((new ProfitViews(self::$db))->orders(self::DAY, self::DAY, $ch, '', false)['rows'] as $r) {
            $row = $r['ref'] === '9300001' ? $r : $row;
        }
        self::assertNotNull($row);
        self::assertSame([0, 10000, 400], [$row['swap_cost'], $row['margin_bp'], $row['shop_own']['swap_cost'] ?? null], 'ours: the shop\'s own replacement never costs us');
        self::assertDaysWhole($ch);
    }

    /**
     * OV18 (the final review of the release, Medium): an original sent in part whose cancelled line A was swapped (B sent on a sub order) has its
     * rest to follow; with the swap rule switched off, an owner correction of the original (reown) settles it again and the swap ends (A's
     * swap_kept 0): its rest is refunded now, and its daily facts say so (the correction passes its lines before and after, with its parcels).
     */
    public function testAnOwnerCorrectionThatEndsASwapMovesSentInPartRestRefunded(): void
    {
        $ch = $this->shop('vapebig');
        $part = ['parcel_ref' => 'odl:71', 'tracking_no' => null, 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV', 'service' => 'Royal Mail Tracked 48 (2-4 Working Days)',
            'status' => 'generated', 'label_at' => '2026-11-28T12:00:00Z', 'shipped_at' => null, 'manual' => false, 'partial' => true];
        self::store($ch, '9300001', self::body('9300001', [self::sl('9400001', '9200001', 1000, ['cancelled' => true]), self::sl('9400009', '9200003', 500)], ['parcels' => [$part]]));
        self::store($ch, '9300002', self::sub('9300002', '9300001', '9400002', '9400001'));
        $facts = static fn (): array => self::row('SELECT part_orders, part_refunded FROM owner_day_fact WHERE channel_id = ? AND day = ?', [$ch, self::DAY]);
        self::assertSame(['1'], self::row("SELECT swap_kept FROM sale_line WHERE channel_id = ? AND line_id = '9400001'", [$ch]));
        self::assertSame(['1', '0'], $facts(), 'the replacement was sent: rest to follow');
        self::rule('off');
        self::own($this->c, $ch); // the original's ordinary line C turns out to be Vape Big's own goods: its owners are put right
        self::assertTrue(self::svc()->reown($ch, '9300001'));
        self::assertSame(['0'], self::row("SELECT swap_kept FROM sale_line WHERE channel_id = ? AND line_id = '9400001'", [$ch]), 'the swap ended (the rule is off)');
        self::assertSame(['1', '1'], $facts(), 'rest refunded now');
        self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, self::DAY, OwnerDayFacts::FIELDS), 'the daily facts are what the orders say, part_refunded too');
    }

    public function testAFirstOrderWhoseReSentUnitWasSwappedCarriesItsReSendsCostAndSplit(): void
    {
        $ch = $this->shop('vapebig');
        self::own($this->b, $ch); // the replacement is Vape Big's own goods
        $this->swapOnAReSend($ch, '9300010', '9300011', '9300012', 'ras');
        self::assertSame(['0', '400'], self::row("SELECT resends, resend_cost FROM sale_order WHERE channel_id = ? AND order_ref = '9300010'", [$ch]));
        $row = null;
        foreach ((new ProfitViews(self::$db))->orders(self::DAY, self::DAY, $ch, '', false)['rows'] as $r) {
            $row = $r['ref'] === '9300010' ? $r : $row;
        }
        self::assertNotNull($row);
        // ours: 8.33 - 2.50, no re-send cost of ours (the replacement is the shop's own); the shop's own: GBP 4.00 of re-sends' cost
        self::assertSame([true, 0, 400, 583], [$row['has_resends'] ?? null, $row['resend_cost'], $row['shop_own_resend_cost'], $row['with_resends']]);
        $page = (new ProfitViews(self::$db))->order($ch, '9300010');
        self::assertNotNull($page);
        self::assertSame([0, 583, 400], [$page['split']['ours']['resend_cost'], $page['split']['ours']['with_resends'], $page['split']['own']['resend_cost']]);
        self::assertDaysWhole($ch);
    }
}
