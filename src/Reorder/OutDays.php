<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Clock;
use CW\Db;
use CW\Settings;

/**
 * Since when a product with nothing left has had nothing (CW-1303; docs/decisions.md RF4): from CW's own nightly stock record (SalesFold::stockDays: the
 * warehouse the shops sell from, at the end of each UK day), counted back from its newest day without a gap, LIMIT days at most. The answer is the first
 * DAY of the run, never a number of days, so a stored line does not change every night; `open`: the record does not say what was before it ("or more").
 *
 * Says nothing when the record's newest day is not yesterday (UK), and reads nothing while no shop's sales come from CW's own record or its stock days are
 * switched off (reorder.own_sales_stores, reorder.own_stock_from).
 */
final class OutDays
{
    public const LIMIT = 60;

    private readonly Settings $settings;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?Settings $settings = null, ?\Closure $clock = null)
    {
        $this->settings = $settings ?? new Settings($db);
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
    }

    /**
     * @param list<int> $skus products with nothing left NOW (the caller read their stock)
     * @return array<int, array{since: string, open: bool}> since: the first UK day at whose end it was out; today when it still had some at the end of
     *   yesterday. No key: nothing can be said (no stock record of it).
     */
    public function since(array $skus): array
    {
        if ($skus === []) {
            return [];
        }
        $e = ReorderSettings::engine($this->settings);
        if ($e['own_stores'] === [] || $e['stock_from'] === null) {
            return [];
        }
        $fold = new SalesFold($this->db, $this->settings, $this->clock);
        $today = $fold->today();
        $last = $fold->lastStockDay();
        $warehouses = array_map('intval', $this->db->column('SELECT DISTINCT warehouse_id FROM channel_warehouse WHERE is_sellable = 1 ORDER BY warehouse_id'));
        if ($last !== $today - 1 || $warehouses === []) {
            return [];
        }
        $from = $last - self::LIMIT + 1;
        ['days' => $days, 'low' => $low] = $fold->stockDays($warehouses, $skus, $from, $last);
        $out = [];
        $had = [];
        foreach ($skus as $sku) {
            $d = $last;
            while ($d >= $from && isset($days[$d], $low[$sku][$d]) && $low[$sku][$d] <= 0) {
                $d--;
            }
            if ($d === $last) {
                $had[] = $sku;
                continue;
            }
            $out[$sku] = ['since' => DemandMath::date($d + 1), 'open' => $d < $from || !isset($days[$d])];
        }
        // Not out at the end of yesterday, nothing left now: sold out today - when CW keeps a stock figure of it here at all.
        foreach (array_chunk($had, 1000) as $chunk) {
            foreach ($this->db->column('SELECT DISTINCT sku_id FROM stock_balance WHERE warehouse_id IN (' . implode(', ', array_fill(0, count($warehouses), '?')) . ') AND sku_id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')', [...$warehouses, ...$chunk]) as $sku) {
                $out[(int) $sku] = ['since' => DemandMath::date($today), 'open' => false];
            }
        }
        return $out;
    }
}
