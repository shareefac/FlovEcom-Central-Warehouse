<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDayFacts;
use CW\Profit\PendingCosts;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Tests\Support\StockTestCase;
use CW\Tests\Support\TestDb;

/**
 * The swap release, the money side (docs/decisions.md SW1-SW12; DESIGN D2): a packer could not find item A, the shop cancelled A's unit without
 * a refund and sent B on an office sub order (sub_of the original) at GBP 0; connector 0.4.22 says on B's line which line it `replaces`.
 *
 * The owner's example worked by hand: the customer paid GBP 10.00 inc VAT for A (GBP 8.33 ex VAT at 20%), B costs GBP 4.00: the original keeps
 * its sale of GBP 10.00 (8.33 ex VAT), the cost is GBP 4.00 (on the sub order's own day), and it is ONE order (the sub order is a swap, not an
 * order). The original's margin with its swap: (8.33 - 4.00) / 8.33 = 51.98%. Before this release: no sale anywhere, GBP 4.00 of cost, and the
 * sub order counted as the order.
 *
 * While a link does not resolve, every figure is today's: proved by a second store that gets the same snapshots without `replaces` (its rows
 * are today's rules exactly) and comparing. Made-up numbers only. Seen failing on 1ebf6492 on its assertions (the base keeps no link: the
 * original sells nothing and the sub order is the order).
 */
final class SwapMoneyTest extends StockTestCase
{
    private const DAY = '2026-11-28';
    private const PAID = '2026-11-28T10:00:00Z';
    private const SUB_PAID = '2026-11-28T15:00:00Z';
    private const O = '9300001';
    private const S = '9300002';
    private const A = '9400001';
    private const B = '9400002';

    private int $a = 0;
    private int $b = 0;

    private static function price(int $sku, int $e4): void
    {
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'erp_bin', '2026-11-16 00:00:00', "
            . "'2026-11-16 00:00:00')", [$sku, $e4]);
        self::$db->exec("INSERT INTO item_cost_event (sku_id, at, source_at, kind, source_key, new_cost_e4) VALUES (?, '2026-11-16 00:00:00', '2026-11-16 00:00:00', 'start', ?, ?)",
            [$sku, 'start:' . $sku, $e4]);
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** @return array<string, mixed> */
    private static function sl(string $id, string $variant, int $price, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => $variant, 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
            'free' => false];
    }

    /** @return array<string, mixed> */
    private static function body(array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => self::O, 'status' => 'completed', 'placed_at' => '2026-11-28T09:59:00Z', 'paid_at' => self::PAID,
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => null, 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1000, 'parcels' => []];
    }

    /** The original: A at GBP 10.00 inc VAT; cancelled (the swap) or not. */
    private static function original(bool $cancelled, array $over = [], array $line = []): array
    {
        return self::body([self::sl(self::A, '9200001', 1000, $line + ['cancelled' => $cancelled])], $over + ['version' => $cancelled ? 1001 : 1000]);
    }

    /** The sub order: B free, sent in place of A ($link false: the same snapshot without `replaces`, as a 0.4.21 connector sends it). */
    private static function sub(bool $link, array $over = [], array $line = []): array
    {
        return self::body([self::sl(self::B, '9200002', 0, $line + ['free' => true] + ($link ? ['replaces' => [self::A], 'reason' => 'not_on_shelf'] : []))],
            $over + ['order_no' => self::S, 'gateway' => 'office', 'sub_of' => self::O, 'paid_at' => self::SUB_PAID, 'placed_at' => '2026-11-28T14:59:00Z',
                'grand_inc' => 0, 'version' => 2000]);
    }

    /** A store whose listings sell A (GBP 2.50 a unit) and B (GBP 4.00 a unit). */
    private function shop(string $code): int
    {
        $site = $this->site($code, 'live');
        if ($this->a === 0) {
            $this->a = $this->item('legacy');
            $this->b = $this->item('legacy');
            self::price($this->a, 25000);
            self::price($this->b, 40000);
        }
        $this->listing($site, '9200001', $this->a);
        $this->listing($site, '9200002', $this->b);
        return (int) $site->channelId;
    }

    /** The money work with CW's clock on 3 Dec 2026 (every time of these snapshots is before it). */
    private static function svc(): OrderSnapshots
    {
        return new OrderSnapshots(self::$db, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-03 18:00:00', new \DateTimeZone('UTC')));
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

    /**
     * Every figure of a store a swap may move, without its store: orders and lines (money and counts), the day and item-day summaries, the
     * Dashboard's daily facts. $swapCols false: without the swap release's own columns (today's rules compared with a store with no link).
     *
     * @return array<string, mixed>
     */
    private static function figures(int $ch, bool $swapCols = true): array
    {
        $oc = 'order_ref, units, goods_inc, discount_inc, line_refund_inc, sale_inc, sale_ex, cost, units_no_cost, order_refund_ex, resends, resend_cost, margin_bp, '
            . 'own_units, own_sale_ex, own_cost' . ($swapCols ? ', swap_kept, swaps, swap_cost, swap_open, swap_only' : '');
        $lc = 'line_id, order_ref, units, sale_inc, sale_ex, cost, cancelled, removed_at IS NOT NULL AS removed' . ($swapCols ? ', swap_kept' : '');
        return [
            'orders' => self::$db->all("SELECT {$oc} FROM sale_order WHERE channel_id = ? ORDER BY order_ref", [$ch]),
            'lines' => self::$db->all("SELECT {$lc} FROM sale_line WHERE channel_id = ? ORDER BY line_id", [$ch]),
            'days' => self::$db->all('SELECT day, ' . implode(', ', array_diff(ProfitDays::DAY_FIELDS, $swapCols ? [] : ['swaps'])) . ' FROM profit_day WHERE channel_id = ? '
                . 'AND (orders <> 0 OR units <> 0 OR sale_ex <> 0 OR cost <> 0 OR swaps <> 0 OR resends <> 0) ORDER BY day', [$ch]),
            'items' => self::$db->all('SELECT day, sku_id, ' . implode(', ', ProfitDays::ITEM_FIELDS) . ' FROM profit_item_day WHERE channel_id = ? '
                . 'AND (units <> 0 OR sale_ex <> 0 OR cost <> 0) ORDER BY day, sku_id', [$ch]),
            'facts' => self::$db->all('SELECT day, ' . implode(', ', OwnerDayFacts::FIELDS) . ' FROM owner_day_fact WHERE channel_id = ? ORDER BY day', [$ch]),
            'ways' => self::$db->all('SELECT day, gateway, orders FROM owner_day_way WHERE channel_id = ? AND orders <> 0 ORDER BY day, gateway', [$ch]),
        ];
    }

    /** The days' summaries and facts are what their orders add up to (the nightly rebuild would change nothing). */
    private static function assertDaysWhole(int $ch, string ...$days): void
    {
        foreach ($days === [] ? [self::DAY] : $days as $d) {
            // (a row of zeros an item's day keeps after a line moved off it is the known empty-row case of today's code, lesson 34: not a swap's)
            self::assertSame([], array_values(array_filter(ProfitDays::differences(self::$db, $ch, $d), static fn (string $m): bool => !str_contains($m, 'a row of zeros kept'))),
                "profit day {$d} is what its orders add up to");
            self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, $d), "the daily facts of {$d} are what its orders add up to");
        }
    }

    /** @return list<string> the link's resolved and why */
    private static function link(int $ch): array
    {
        return self::row('SELECT resolved, why, CAST(reason AS CHAR), orig_ref, removed_at IS NOT NULL FROM sale_swap WHERE channel_id = ? AND b_line_id = ? AND a_line_id = ?',
            [$ch, self::B, self::A]);
    }

    private function assertTheOwnersExample(int $ch, string $why): void
    {
        self::assertSame(['1000', '833', '0', '0', '1', '1', '400', '0', '0', '5198'], self::row('SELECT sale_inc, sale_ex, units, cost, swap_kept, swaps, swap_cost, '
            . 'swap_open, swap_only, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, self::O]),
            "the original keeps its sale of £10.00 (£8.33 ex VAT), its swap costs £4.00, its margin (8.33 - 4.00) / 8.33 ({$why})");
        self::assertSame(['1', '1', '0', '1000', '833', '0'], self::row('SELECT cancelled, swap_kept, units, sale_inc, sale_ex, cost FROM sale_line WHERE channel_id = ? '
            . 'AND line_id = ?', [$ch, self::A]), "A's line: cancelled, its sale kept, no units, no cost ({$why})");
        self::assertSame(['1', '0', '400', '1', 'null'], self::row('SELECT units, sale_ex, cost, swap_only, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?',
            [$ch, self::S]), "the sub order: B's unit and £4.00 cost, a swap ({$why})");
        self::assertSame(['1', '1', '0', '1', '833', '400'], self::row('SELECT orders, swaps, resends, units, sale_ex, cost FROM profit_day WHERE channel_id = ? AND day = ?',
            [$ch, self::DAY]), "the day: ONE order, one swap, £8.33 sold, £4.00 cost ({$why})");
        self::assertSame(['0', '833', '0'], self::row('SELECT units, sale_ex, cost FROM profit_item_day WHERE channel_id = ? AND day = ? AND sku_id = ?',
            [$ch, self::DAY, $this->a]), "A's sale stays under A ({$why})");
        self::assertSame(['1', '0', '400'], self::row('SELECT units, sale_ex, cost FROM profit_item_day WHERE channel_id = ? AND day = ? AND sku_id = ?',
            [$ch, self::DAY, $this->b]), "B's cost under B ({$why})");
        self::assertSame(['1', '1', '0'], self::row('SELECT paid, counted, nothing_left FROM owner_day_fact WHERE channel_id = ? AND day = ?', [$ch, self::DAY]),
            "the Dashboard: one paid order, counted ({$why})");
        self::assertSame(['1', 'null', 'not_on_shelf', self::O, '0'], self::link($ch), "the link resolves ({$why})");
        self::assertDaysWhole($ch);
    }

    public function testTheOwnersExampleTheOriginalKeepsItsSaleTheSwapCostsItsCostAndItIsOneOrder(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, self::O, self::original(false));
        self::store($ch, self::O, self::original(true));
        self::store($ch, self::S, self::sub(true));
        $this->assertTheOwnersExample($ch, 'original first');
        // Profit by order: the original with its swap; the sub order shown as a swap, never as an order sold at a loss
        $rows = [];
        foreach ((new ProfitViews(self::$db))->orders(self::DAY, self::DAY, $ch, '', false)['rows'] as $r) {
            $rows[$r['ref']] = [$r['sale'], $r['cost'], $r['swaps'], $r['swap_cost'], $r['with_swaps'], $r['margin_bp'], $r['swap_only']];
        }
        ksort($rows);
        self::assertSame([self::O => [833, 0, 1, 400, 433, 5198, false], self::S => [0, 400, 0, 0, null, null, true]], $rows);
        self::assertSame([self::O], array_column((new ProfitViews(self::$db))->orders(self::DAY, self::DAY, $ch, '', true)['rows'], 'ref'),
            'the lowest margin list: the original with its margin, never the swap');
        // the order's page lists the link
        $page = (new ProfitViews(self::$db))->order($ch, self::O);
        self::assertSame([[self::B, self::A, 1]], array_map(static fn (array $l): array => [$l['b_line_id'], $l['a_line_id'], $l['resolved']], $page['swaps']));
    }

    public function testEitherArrivalOrderEndsInTheSameRows(): void
    {
        $x = $this->shop('vapeandgo');
        $y = $this->shop('vapebig');
        $z = $this->shop('electrofag');
        // x: the original, its cancel, then the sub order; y: the sub order first, then the original already cancelled; z: the sub order first,
        // then the original before its cancel, then the cancel
        self::store($x, self::O, self::original(false));
        self::store($x, self::O, self::original(true));
        self::store($x, self::S, self::sub(true));
        self::store($y, self::S, self::sub(true));
        self::assertSame(['0', 'not_on_original'], array_slice(self::link($y), 0, 2), 'the original not in CW yet: kept and listed, no figure moves');
        self::store($y, self::O, self::original(true));
        self::store($z, self::S, self::sub(true));
        self::store($z, self::O, self::original(false));
        self::assertSame(['0', 'not_cancelled'], array_slice(self::link($z), 0, 2));
        self::store($z, self::O, self::original(true));
        $this->assertTheOwnersExample($x, 'x');
        $this->assertTheOwnersExample($y, 'y');
        $this->assertTheOwnersExample($z, 'z');
        self::assertSame(self::figures($x), self::figures($y), 'either order: the same rows');
        self::assertSame(self::figures($x), self::figures($z), 'either order: the same rows');
    }

    public function testBothSnapshotsAtTheSameMomentEndInTheSameRows(): void
    {
        $x = $this->shop('vapeandgo');
        $y = $this->shop('vapebig');
        self::store($x, self::O, self::original(true));
        self::store($x, self::S, self::sub(true));
        // y: both stored at once, each by a process of its own (the API's money job and the bulk files are separate processes): the guards
        // (named locks, both orders' in name order) put one after the other, whichever comes first
        $start = microtime(true) + 1.5;
        $procs = [];
        foreach ([[self::S, self::sub(true)], [self::O, self::original(true)]] as [$ref, $body]) {
            $pipes = [];
            $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', __DIR__ . '/swap_snapshot_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes, dirname(__DIR__, 3), ['CW_SLOT' => (string) getenv('CW_SLOT'), 'CW_DB_NAME' => TestDb::name()] + getenv());
            fwrite($pipes[0], json_encode(['channel' => $y, 'ref' => $ref, 'body' => $body, 'start' => $start], JSON_THROW_ON_ERROR) . "\n");
            fclose($pipes[0]);
            $procs[] = [$p, $pipes];
        }
        $results = [];
        foreach ($procs as [$p, $pipes]) {
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($p), $err . $out);
            $results[] = json_decode(trim($out), true, 16, JSON_THROW_ON_ERROR)['result'] ?? null;
        }
        self::assertSame(['stored', 'stored'], $results);
        $this->assertTheOwnersExample($y, 'at the same moment');
        self::assertSame(self::figures($x), self::figures($y));
    }

    public function testALinkThatStopsResolvingGivesTodaysFiguresAndComesBack(): void
    {
        $w = $this->shop('vapeandgo'); // with the link
        $t = $this->shop('vapebig'); // the same snapshots, no link: today's rules
        $both = static function (string $ref, array $withLink, array $without) use ($w, $t): void {
            self::store($w, $ref, $withLink);
            self::store($t, $ref, $without);
        };
        $both(self::O, self::original(true), self::original(true));
        $both(self::S, self::sub(true), self::sub(false));
        $this->assertTheOwnersExample($w, 'resolved');
        // A taken back (un-cancelled on the original): the link stops resolving, every figure is today's
        $both(self::O, self::original(false, ['version' => 1002]), self::original(false, ['version' => 1002]));
        self::assertSame(['0', 'not_cancelled'], array_slice(self::link($w), 0, 2));
        self::assertSame(self::figures($t, false), self::figures($w, false), 'A un-cancelled: today\'s figures');
        self::assertDaysWhole($w);
        // cancelled again: resolves again
        $both(self::O, self::original(true, ['version' => 1003]), self::original(true, ['version' => 1003]));
        $this->assertTheOwnersExample($w, 'cancelled again');
        // B cancelled on the sub order: today's
        $both(self::S, self::sub(true, ['version' => 2001], ['cancelled' => true]), self::sub(false, ['version' => 2001], ['cancelled' => true]));
        self::assertSame(['0', 'replacement_cancelled'], array_slice(self::link($w), 0, 2));
        self::assertSame(self::figures($t, false), self::figures($w, false), 'B cancelled: today\'s figures');
        self::assertDaysWhole($w);
        // a newer sub order snapshot without `replaces`: the link is kept, removed, and every figure is today's
        $both(self::S, self::sub(false, ['version' => 2002]), self::sub(false, ['version' => 2002]));
        self::assertSame('1', self::link($w)[4], 'the link kept, marked removed');
        self::assertSame(self::figures($t, false), self::figures($w, false), 'no link: today\'s figures');
        self::assertDaysWhole($w);
        // the link sent again: back, resolved
        $both(self::S, self::sub(true, ['version' => 2003]), self::sub(false, ['version' => 2003]));
        $this->assertTheOwnersExample($w, 'sent again');
        // the sub order not paid (any more): today's
        $both(self::S, self::sub(true, ['version' => 2004, 'paid_at' => null]), self::sub(false, ['version' => 2004, 'paid_at' => null]));
        self::assertSame(['0', 'not_paid'], array_slice(self::link($w), 0, 2));
        self::assertSame(self::figures($t, false), self::figures($w, false), 'not paid: today\'s figures');
        // the sub order names no original any more: today's
        $both(self::S, self::sub(true, ['version' => 2005, 'sub_of' => null]), self::sub(false, ['version' => 2005, 'sub_of' => null]));
        self::assertSame(['0', 'not_sub_order'], array_slice(self::link($w), 0, 2));
        self::assertSame(self::figures($t, false), self::figures($w, false), 'no sub order: today\'s figures');
        self::assertDaysWhole($w);
    }

    public function testAPricedBKeepsItsOwnSaleAndARefundOnAComesOffAsOnAnyLine(): void
    {
        $ch = $this->shop('vapeandgo');
        // A refunded £3.00 on its line before it was swapped, and an order-level refund of £2.00; B priced at £12.00
        self::store($ch, self::O, self::original(true, ['order_refund_inc' => 200], ['refund_inc' => 300]));
        self::store($ch, self::S, self::sub(true, ['grand_inc' => 1200], ['free' => false, 'price_inc' => 1200]));
        // A's kept sale: 10.00 - 3.00 = 7.00 inc (5.83 ex); the order-level refund of 2.00 comes off as before (1.67 ex): 5.83 - 1.67 = 4.16 ex
        self::assertSame(['700', '583', '167', '500', '416', '1', '400'], self::row('SELECT (SELECT sale_inc FROM sale_line l WHERE l.channel_id = o.channel_id AND l.line_id = ?), '
            . '(SELECT sale_ex FROM sale_line l WHERE l.channel_id = o.channel_id AND l.line_id = ?), order_refund_ex, sale_inc, sale_ex, swaps, swap_cost FROM sale_order o '
            . 'WHERE channel_id = ? AND order_ref = ?', [self::A, self::A, $ch, self::O]));
        // the priced B: its own sale (£10.00 ex VAT) on the sub order, still a swap (every counting line a resolved replacement), not an order; no
        // margin of its own (round 1, the ONE display rule: a swap-only sub order has none)
        self::assertSame(['1000', '400', '1', 'null'], self::row('SELECT sale_ex, cost, swap_only, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?',
            [$ch, self::S]));
        // the day: one order, one swap; sold 5.83 + 10.00 less the order refund 1.67 = 14.16 (sale_ex before the order refund 15.83)
        self::assertSame(['1', '1', '1583', '167', '400'], self::row('SELECT orders, swaps, sale_ex, order_refund_ex, cost FROM profit_day WHERE channel_id = ? AND day = ?',
            [$ch, self::DAY]));
        self::assertDaysWhole($ch);
    }

    public function testASubOrderWithOtherLinesTooStaysAnOrder(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, self::O, self::original(true));
        $sub = self::sub(true);
        $sub['lines'][] = self::sl('9400003', '9200001', 600); // a priced line of A's item besides the replacement
        self::store($ch, self::S, $sub);
        self::assertSame(['0', '2', '500', '650'], self::row('SELECT swap_only, units, sale_ex, cost FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, self::S]));
        self::assertSame(['2', '0', '1333'], self::row('SELECT orders, swaps, sale_ex FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, self::DAY]),
            'two orders: the original (its kept sale) and the sub order with a line of its own');
        self::assertDaysWhole($ch);
    }

    public function testASwapOfAnOrderOfAClosedMonthNeverMovesThatMonthsSale(): void
    {
        $ch = $this->shop('vapeandgo');
        // the original paid on 28 Nov, the swap made and paid on 2 Dec
        self::store($ch, self::O, self::original(false));
        $nov = self::row('SELECT orders, sale_ex FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, self::DAY]);
        self::store($ch, self::O, self::original(true));
        self::store($ch, self::S, self::sub(true, ['paid_at' => '2026-12-02T11:00:00Z', 'placed_at' => '2026-12-02T10:59:00Z']));
        self::assertSame($nov, self::row('SELECT orders, sale_ex FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, self::DAY]),
            "November keeps its order and its sale (A's sale stays on the original's day)");
        self::assertSame(['1', '0', '0', '0'], self::row('SELECT orders, units, cost, swaps FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, self::DAY]),
            'November: A never left (no units, no cost of its own)');
        self::assertSame(['0', '1', '1', '0', '400'], self::row('SELECT orders, swaps, units, sale_ex, cost FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, '2026-12-02']),
            "December: B's cost on the day it went, a swap, no order");
        self::assertSame(['400', '5198'], self::row('SELECT swap_cost, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, self::O]));
        self::assertDaysWhole($ch, self::DAY, '2026-12-02');
    }

    public function testTheBackfillAndTheLiveFeedAgreeRowForRow(): void
    {
        $api = $this->shop('vapeandgo');
        $bulk = $this->shop('vapebig');
        $s = self::svc();
        // the API: accepted, then the money job (the sub order first: it waits for its original)
        foreach ([[self::S, self::sub(true)], [self::O, self::original(true)]] as [$ref, $body]) {
            $s->accept($api, $ref, $body, 'api');
        }
        self::assertSame(2, $s->applyQueued()['applied']);
        // the bulk files: stored and worked out at once, the other way round
        foreach ([[self::O, self::original(true)], [self::S, self::sub(true)]] as [$ref, $body]) {
            $s->store($bulk, $ref, $body, 'bulk');
        }
        $this->assertTheOwnersExample($api, 'the API');
        $this->assertTheOwnersExample($bulk, 'the bulk files');
        self::assertSame(self::figures($api), self::figures($bulk), 'the backfill and the live feed can never disagree');
        // and a rebuild of the day (the nightly, the batch tools) gives the same rows again
        ProfitDays::rebuild(self::$db, $api, self::DAY);
        $this->assertTheOwnersExample($api, 'rebuilt');
        // the returns sweep's, the re-cost's and the ERPNext import's way (recompute from the stored snapshot) changes nothing
        $before = self::figures($api);
        self::assertTrue($s->recompute($api, self::S));
        self::assertTrue($s->recompute($api, self::O));
        self::assertSame($before, self::figures($api));
    }

    public function testACostThatWaitsLeavesNoMarginAndTheCostJobCarriesItToTheOriginal(): void
    {
        $ch = $this->shop('vapeandgo');
        // the cost job has not reached the sub order's paid time yet: B's cost waits
        self::$db->exec("UPDATE profit_job SET mark_at = '2026-11-28 12:00:00' WHERE job = 'item_cost'");
        self::store($ch, self::O, self::original(true));
        self::store($ch, self::S, self::sub(true));
        self::assertSame(['1', '0', '1', 'null'], self::row('SELECT swaps, swap_cost, swap_open, margin_bp FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, self::O]),
            'B waits for its cost: the original has no margin meanwhile');
        // the job reaches it: the pending costs fix B's line, and the original gets the swap's cost and its margin
        self::$db->exec("UPDATE profit_job SET mark_at = '2030-01-01' WHERE job = 'item_cost'");
        self::assertSame(1, (new PendingCosts(self::$db))->run()['orders']);
        $this->assertTheOwnersExample($ch, 'after the cost job');
    }

    public function testAnotherStoresLineNeverResolvesAndMovesNothingThere(): void
    {
        $vpg = $this->shop('vapeandgo');
        $vb = $this->shop('vapebig');
        $t = $this->shop('electrofag'); // today's rules for vpg's orders
        self::store($vpg, self::O, self::original(true));
        self::store($t, self::O, self::original(true));
        // Vape Big's sub order names Vape and Go's order and line: never resolved, nothing of Vape and Go moves
        self::store($vb, self::S, self::sub(true));
        self::assertSame(['0', 'not_on_original'], array_slice(self::link($vb), 0, 2));
        self::assertSame([], self::$db->all('SELECT * FROM sale_swap WHERE channel_id = ?', [$vpg]));
        self::assertSame(self::figures($t), self::figures($vpg), 'Vape and Go: today\'s figures');
        self::assertSame(['1', '1'], self::row('SELECT orders, swaps + 1 FROM profit_day WHERE channel_id = ? AND day = ?', [$vb, self::DAY]),
            'Vape Big: its sub order stays an order (no link resolves)');
    }

    /** bin/swap_rework.php against this test schema. @return array{code: int, out: string, err: string} */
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

    private static function rule(string $v): void
    {
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE(?) WHERE setting_key = 'profit.swap_rule'", [$v]);
    }

    public function testTheMoneyRuleSwitchedOffAndReworkedIsTodaysFiguresRowForRowAndBackOnIsTheSwap(): void
    {
        $w = $this->shop('vapeandgo'); // with links
        $t = $this->shop('vapebig'); // the same orders without links: today's rules
        foreach ([[self::O, self::original(false)], [self::O, self::original(true)], [self::S, self::sub(true)]] as [$ref, $body]) {
            self::store($w, $ref, $body);
        }
        foreach ([[self::O, self::original(false)], [self::O, self::original(true)], [self::S, self::sub(false)]] as [$ref, $body]) {
            self::store($t, $ref, $body);
        }
        $this->assertTheOwnersExample($w, 'on');
        $swapped = self::figures($w);
        self::assertSame(['1', 'null', 'not_on_shelf', self::O, '0'], self::link($w));
        // off: nothing moves until the orders are worked out again; the dry run writes nothing
        self::rule('off');
        self::assertSame($swapped, self::figures($w), 'the setting alone moves no figure');
        $dry = self::rework();
        self::assertSame(0, $dry['code'], $dry['err'] . $dry['out']);
        self::assertStringContainsString('2 orders would be worked out again (dry run: add --go)', $dry['out']);
        self::assertSame($swapped, self::figures($w), 'the dry run writes nothing');
        // a bounded run says where to go on; the rest from there
        $one = self::rework('--go', '--max=1');
        self::assertSame(0, $one['code'], $one['err'] . $one['out']);
        self::assertSame(1, preg_match('/go on with --after=(\d+:\S+)/', $one['out'], $m), $one['out']);
        $rest = self::rework('--go', '--after=' . $m[1]);
        self::assertSame(0, $rest['code'], $rest['err'] . $rest['out']);
        self::assertStringNotContainsString('more orders are left', $rest['out']);
        self::assertSame(self::figures($t, false), self::figures($w, false), 'off, worked out again: today\'s figures row for row');
        self::assertSame(['0', '0', '0', '0', '0'], self::row('SELECT swap_kept, swaps, swap_cost, swap_open, swap_only FROM sale_order WHERE channel_id = ? AND order_ref = ?',
            [$w, self::O]));
        self::assertSame(['0', 'rule_off', 'not_on_shelf', self::O, '0'], self::link($w), 'the link kept and listed, with why');
        self::assertSame(1, \CW\Profit\SaleSwaps::toLookAtCount(self::$db, $w));
        self::assertDaysWhole($w);
        // a new swap stored while the rule is off: kept and listed, no figure moves
        self::store($w, self::S, self::sub(true, ['version' => 2001]));
        self::assertSame(self::figures($t, false), self::figures($w, false));
        // on again, worked out again: the swap figures
        self::rule('on');
        self::assertSame(0, self::rework('--go')['code']);
        $this->assertTheOwnersExample($w, 'on again');
        self::assertSame($swapped, self::figures($w), 'back on: the same rows as before');
    }

    public function testAShopThatSendsNoLinkKeepsEveryFigureAndBodyAsBefore(): void
    {
        $ch = $this->shop('vapeandgo');
        self::store($ch, self::O, self::original(true));
        self::store($ch, self::S, self::sub(false));
        self::assertSame([], self::$db->all('SELECT * FROM sale_swap'), 'nothing written for a shop that sends no link');
        self::assertSame(['0', '1', '0', '0', '400'], self::row('SELECT swaps, orders, units - 1, sale_ex, cost FROM profit_day WHERE channel_id = ? AND day = ?', [$ch, self::DAY]),
            "today's rules: the sub order is the order, no sale");
        self::assertStringNotContainsString('replaces', (string) self::$db->value('SELECT CAST(body AS CHAR) FROM order_snapshot WHERE channel_id = ? AND order_ref = ?',
            [$ch, self::S]));
        self::assertDaysWhole($ch);
    }
}
