<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * The ONE deliberate re-cost of sales already stored (bin/recost_sales.php; docs/decisions.md PR16): the lines of the orders paid on the
 * days asked for, whose cost came from the sources asked for (default: none), get the buying price at the time they were paid again
 * (ItemCosts::at, from today's history), with costed_by `recost`. A line with no item takes the item its listing is linked to now. Each
 * order through its own service (OrderSnapshots::recompute), so its totals and the day summaries follow. A cost is never changed silently:
 * only this command and the ERPNext history import change a fixed cost.
 */
final class RecostSales
{
    public const SOURCES = ['none', 'estimate', 'cw_cost', 'erp_at_sale'];
    /**
     * What `--source=all` means: every source but ERPNext's own cost at the sale (erp_at_sale is corrected by the ERPNext import run again,
     * never by CW's price; withdrawing it takes an explicit --source=erp_at_sale: the third final review, a-M / c-M5, PR154).
     */
    public const ALL = ['none', 'estimate', 'cw_cost'];

    /**
     * The sources a --source argument names: "all" is ALL; else the comma-separated list as given (each checked by run()).
     *
     * @return list<string>
     */
    public static function sources(string $arg): array
    {
        return $arg === 'all' ? self::ALL : array_values(array_unique(array_map('trim', explode(',', $arg))));
    }

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, private readonly ?\Closure $clock = null)
    {
    }

    /**
     * @param list<string> $sources
     * @return array{orders: int, lines: int, moves: array<string, int>, deferred: int, pending: int} deferred: orders left because a newer
     *         snapshot waits for the money job (run again after it; with --apply also an order with nothing left to write, read under its guard:
     *         the last Codex check of a46cc3d, H5; and an order whose guard or rows another money writer holds: the last fix round, H9); pending (CW-1153, the final review, H9): lines of these sources left because
     *         the cost job has not reached their paid time (a correction can move a fixed line's paid time past it): counted, never passed over
     *         silently (run the cost job, then this again)
     */
    public function run(string $from, string $to, array $sources, ?string $channelCode, bool $apply, ?array $skuIds = null): array
    {
        // CW-1153 (docs/decisions.md VB12): with $skuIds only the lines of those items are re-costed, in the choice of orders AND in each order's
        // plan under its locks: every other line of a mixed order keeps its cost, its source and its time to the penny.
        $skuIds = $skuIds === null ? null : array_values(array_unique(array_map('intval', $skuIds)));
        if ($skuIds === []) {
            throw new \InvalidArgumentException('an empty list of items');
        }
        foreach ($sources as $s) {
            if (!in_array($s, self::SOURCES, true)) {
                throw new \InvalidArgumentException("unknown cost source {$s}");
            }
        }
        $channel = null;
        if ($channelCode !== null) {
            $channel = $this->db->value('SELECT id FROM channel WHERE code = ?', [$channelCode]);
            if ($channel === null) {
                throw new \InvalidArgumentException("no store {$channelCode}");
            }
        }
        $in = implode(', ', array_fill(0, count($sources), '?'));
        $items = $skuIds === null ? '' : ' AND sku_id IN (' . implode(', ', array_fill(0, count($skuIds), '?')) . ')';
        $orders = $this->db->all("SELECT DISTINCT channel_id, order_ref FROM sale_line WHERE day BETWEEN ? AND ? AND cost_source IN ({$in}) AND removed_at IS NULL"
            . ($channel === null ? '' : ' AND channel_id = ?') . $items . ' ORDER BY channel_id, order_ref',
            [$from, $to, ...$sources, ...($channel === null ? [] : [(int) $channel]), ...($skuIds ?? [])]);
        $settings = new ProfitSettings($this->db);
        $costs = new ItemCosts($this->db, $settings);
        $service = new OrderSnapshots($this->db, $this->clock, $settings);
        $out = ['orders' => 0, 'lines' => 0, 'moves' => [], 'deferred' => 0, 'pending' => 0];
        // CW-1230 (MC6): the money channels (an orders_only shop with its money switch on): a line with no item takes the item its CW code names now
        $moneyIds = array_flip(\CW\ChannelKind::moneyIds($this->db));
        foreach ($orders as $o) {
            $ch = (int) $o['channel_id'];
            $ref = (string) $o['order_ref'];
            $money = isset($moneyIds[$ch]);
            $plan = static fn (Db $db): ?array => self::plan($db, $costs, $ch, $ref, $sources, $from, $to, $skuIds, $money);
            // What would move, read now (the dry run's figures); written under the order's locks from what is stored THEN (a line an import
            // fixed meanwhile is no longer of these sources and is left alone: the Codex review of 92efa82, a11/b11).
            $p = $plan($this->db);
            if ($p === null) {
                continue;
            }
            if (!$apply && $p['override'] === []) {
                $out['pending'] += $p['pending'];
                continue;
            }
            if ($apply) {
                // What was really written, worked out again under the order's locks (the Codex check of c48683e: never the plan read before).
                // Also when nothing is left to write (the last Codex check of a46cc3d, H5): under the order's guard recompute() says a newer snapshot
                // waiting in the queue (`deferred`: it could move the payment across a receipt, and its money work keeps a fixed cost), and the
                // lines left for the cost job are those of the plan worked out THERE (a correction applied since the read above may leave only them).
                $done = null;
                $locked = null;
                // With $skuIds every line it does not name keeps its stored row exactly (the Codex review of bd9104d, H4: never the replay's cost
                // of an unlisted line whose paid time the cost job has reached since).
                try {
                    $wrote = $service->recompute($ch, $ref, static function (Db $db) use ($plan, &$done, &$locked): ?array {
                        $locked = $plan($db);
                        $done = $locked === null || $locked['override'] === [] ? null : $locked;
                        return $done === null ? null : $locked['override'];
                    }, $skuIds !== null);
                } catch (\Throwable $e) {
                    // CW-1153 (the last fix round, H9): another money writer holds the order's guard or its rows: this order is left for later
                    // (`deferred`, rolled back whole) and the batch goes on; anything else is an error of the run
                    if (!OrderSnapshots::isBusy($e)) {
                        throw $e;
                    }
                    $out['deferred']++;
                    continue;
                }
                // Counted only when recompute() says it committed: a change rolled back at its commit (a snapshot of the order stored meanwhile)
                // is left for later, `deferred`, whatever the function worked out (the second final review of 3c31d94, a-M6, b-M7, c-M4, PR136).
                if (!$wrote || $done === null) {
                    $out['deferred'] += $service->deferred ? 1 : 0;
                    $out['pending'] += !$service->deferred && $locked !== null ? $locked['pending'] : 0;
                    continue;
                }
                $p = $done;
            }
            $out['pending'] += $p['pending'];
            foreach ($p['moves'] as $k => $n) {
                $out['moves'][$k] = ($out['moves'][$k] ?? 0) + $n;
            }
            $out['orders']++;
            $out['lines'] += count($p['override']);
        }
        ksort($out['moves']);
        return $out;
    }

    /**
     * One order's lines of these sources and the cost each would get now (null: not paid, or none of these sources).
     *
     * @param list<string> $sources
     * @return array{override: array<string, array<string, mixed>>, moves: array<string, int>, pending: int}|null
     */
    private static function plan(Db $db, ItemCosts $costs, int $ch, string $ref, array $sources, string $from, string $to, ?array $skuIds = null,
        bool $money = false): ?array
    {
        // Still paid on one of the days asked for, read again under the order's locks when it is written (a newer snapshot may have moved its
        // payment to another day meanwhile: the final review of 6d59eda, c-M8, PR110).
        $o = $db->one('SELECT paid_at, day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$ch, $ref]);
        if ($o === null || $o['paid_at'] === null || (string) $o['day'] < $from || (string) $o['day'] > $to) {
            return null;
        }
        $paid = (string) $o['paid_at'];
        $in = implode(', ', array_fill(0, count($sources), '?'));
        // CW-1230 (MC6): a money channel's line names its CW item code (no listing): the item of that code now, never one merged into another (as
        // OrderSnapshots::itemsByCode); a website's: its listing's link, exactly as before
        $lines = $db->all("SELECT l.line_id, l.sku_id, l.cost_source, l.costed_by, l.unit_cost_e4, l.variant_id, "
            . ($money ? "c.id AS now_sku, 1 AS now_upi, 'mapped' AS status FROM sale_line l LEFT JOIN sku c ON c.code = l.variant_id AND c.merged_into_sku_id IS NULL "
                : 'c.sku_id AS now_sku, c.units_per_item AS now_upi, c.status FROM sale_line l LEFT JOIN channel_listing c ON c.channel_id = l.channel_id AND c.external_variant_id = l.variant_id ')
            . "WHERE l.channel_id = ? AND l.order_ref = ? AND l.removed_at IS NULL AND l.cost_source IN ({$in})"
            . ($skuIds === null ? '' : ' AND l.sku_id IN (' . implode(', ', array_fill(0, count($skuIds), '?')) . ')'), [$ch, $ref, ...$sources, ...($skuIds ?? [])]);
        if ($lines === []) {
            return null;
        }
        $linked = static fn (array $l): bool => $l['sku_id'] === null && $l['now_sku'] !== null && in_array($l['status'], ['mapped', 'quarantined'], true);
        $skus = [];
        foreach ($lines as $l) {
            if ($l['sku_id'] !== null || $linked($l)) {
                $skus[] = $l['sku_id'] !== null ? (int) $l['sku_id'] : (int) $l['now_sku'];
            }
        }
        $at = $costs->at($skus, (string) $paid);
        $override = [];
        $moves = [];
        $pending = 0;
        foreach ($lines as $l) {
            $relinked = $linked($l);
            $sku = $l['sku_id'] !== null ? (int) $l['sku_id'] : ($relinked ? (int) $l['now_sku'] : null);
            $c = $sku === null ? ['e4' => null, 'source' => 'none'] : ($at[$sku] ?? ['e4' => null, 'source' => 'none']);
            if ($c['source'] === ItemCosts::PENDING) {
                $pending++; // the cost job has not reached its paid time: left as it is, and counted (H9)
                continue;
            }
            $source = $c['e4'] === null ? 'none' : $c['source'];
            if (!$relinked && $l['costed_by'] === 'recost' && (string) $l['cost_source'] === $source
                && ($l['unit_cost_e4'] === null ? null : (int) $l['unit_cost_e4']) === $c['e4']) {
                continue; // re-costed to this very cost before: its time fixed stays (the final review of 6d59eda, a-LOW)
            }
            $override[(string) $l['line_id']] = ['e4' => $c['e4'], 'source' => $source, 'by' => 'recost']
                + ($relinked ? ['sku' => (int) $l['now_sku'], 'upi' => max(1, (int) $l['now_upi'])] : []);
            $k = $l['cost_source'] . ' > ' . $override[(string) $l['line_id']]['source'];
            $moves[$k] = ($moves[$k] ?? 0) + 1;
        }
        return ['override' => $override, 'moves' => $moves, 'pending' => $pending];
    }
}
