<?php

declare(strict_types=1);

namespace CW;

/**
 * GET /v1/purchasing (plan §3, §9 "purchasing view"): per item, CW's stock and demand across
 * every site, paged by sku id.
 *
 *   on_hand / allocated / held / available   summed over SELLABLE warehouses and the bonded warehouse (STOCK_WAREHOUSES; central units)
 *   non_sellable_on_hand                     VERIFY, UNSTAMPED, ... (not available to sell; never the bond, CW-1279)
 *   counted_at                               the latest count of the item at a sellable
 *                                            warehouse (stock_balance.counted_at, R11)
 *   units_90d                                {channel code: central units} of units in a
 *                                            committed order committed in the last 90 days and
 *                                            not cancelled (allocated, shipped or returned),
 *                                            opening orders included; linked units only
 */
final class Purchasing
{
    public const DEFAULT_LIMIT = 500;
    public const MAX_LIMIT = 2000;
    /**
     * CW-1279 (B2; PLAN s6.6; Codex #22; docs/decisions.md BWS6): the warehouses whose stock is OURS TO SELL for buying (alias w = warehouse):
     * the sellable ones and the bonded warehouse (its stock reaches the shops by a take-out, whether or not they show it now). Each physical
     * warehouse once (a join of warehouse, never of channel_warehouse: five channels showing the bond never count it five times); incoming stays
     * apart (stockOf's own field). One text for stockOf(), report() and the purchase order editor's figure.
     */
    public const STOCK_WAREHOUSES = "(w.is_sellable = 1 OR w.kind = 'bond')";

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * CW-1153 (docs/decisions.md VB15): with $channelId (the shop calling), an item that is ANOTHER shop's own goods now is not in its
     * report at all (neither its stock nor its sales): only its own shop sees it.
     *
     * @return array{items: list<array<string, mixed>>, next_after_sku: ?int}
     */
    public function report(int $afterSku = 0, int $limit = self::DEFAULT_LIMIT, ?int $channelId = null): array
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $notTheirs = $channelId === null ? '' : ' AND NOT EXISTS (SELECT 1 FROM item_owner p WHERE p.sku_id = s.id AND p.to_at IS NULL AND p.channel_id <> ?)';
        $rows = $this->db->all(
            'SELECT s.id, s.code, s.name, s.brand, s.sell_policy, MAX(IF(w.is_sellable = 1, b.counted_at, NULL)) AS counted_at, '
            . 'COALESCE(SUM(IF(' . self::STOCK_WAREHOUSES . ', b.on_hand, 0)), 0) AS on_hand, '
            . 'COALESCE(SUM(IF(' . self::STOCK_WAREHOUSES . ', b.allocated, 0)), 0) AS allocated, '
            . 'COALESCE(SUM(IF(' . self::STOCK_WAREHOUSES . ', b.held, 0)), 0) AS held, '
            . 'COALESCE(SUM(IF(' . self::STOCK_WAREHOUSES . ', 0, b.on_hand)), 0) AS other_on_hand '
            . 'FROM sku s LEFT JOIN stock_balance b ON b.sku_id = s.id LEFT JOIN warehouse w ON w.id = b.warehouse_id '
            . 'WHERE s.id > ?' . $notTheirs . ' GROUP BY s.id ORDER BY s.id LIMIT ?',
            [$afterSku, ...($channelId === null ? [] : [$channelId]), $limit],
        );
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        /** @var array<int, array<string, int>> $units */
        $units = [];
        if ($ids !== []) {
            foreach ($this->db->all(
                'SELECT ru.sku_id, c.code, SUM(ru.units_per_item) AS units FROM reservation_unit ru '
                . 'JOIN reservation r ON r.id = ru.reservation_id JOIN channel c ON c.id = ru.channel_id '
                . "WHERE ru.sku_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND ru.state IN ('allocated', 'shipped', 'returned') "
                . "AND r.status = 'committed' AND r.committed_at >= UTC_TIMESTAMP(6) - INTERVAL 90 DAY "
                . 'GROUP BY ru.sku_id, c.code ORDER BY ru.sku_id, c.code',
                $ids,
            ) as $u) {
                $units[(int) $u['sku_id']][(string) $u['code']] = (int) $u['units'];
            }
        }
        $items = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $onHand = (int) $r['on_hand'];
            $allocated = (int) $r['allocated'];
            $held = (int) $r['held'];
            $items[] = [
                'sku_id' => $id,
                'sku_code' => $r['code'],
                'name' => $r['name'],
                'brand' => $r['brand'],
                'policy' => $r['sell_policy'],
                'counted_at' => Clock::iso($r['counted_at'] === null ? null : (string) $r['counted_at']),
                'on_hand' => $onHand,
                'allocated' => $allocated,
                'held' => $held,
                'available' => $onHand - $allocated - $held,
                'non_sellable_on_hand' => (int) $r['other_on_hand'],
                'units_90d' => $units[$id] ?? new \stdClass(),
            ];
        }
        return ['items' => $items, 'next_after_sku' => count($rows) === $limit ? end($ids) : null];
    }

    /**
     * CW's stock of an arbitrary set of items (the reorder list, I-2; a document's lines, docs/decisions.md KG34): per item, summed over
     * STOCK_WAREHOUSES (the sellable ones and, CW-1279, the bond: each once), on_hand, allocated, held, incoming (on its way: the item page's
     * "incoming") and available = on_hand - allocated - held (which may be negative), as report() reads them. Every id asked for is a key (zeros when the item has no balance). Ids are
     * read in chunks of 1,000 (ix_stock_balance_sku).
     *
     * @param list<int> $skuIds
     * @return array<int, array{on_hand: int, allocated: int, held: int, incoming: int, available: int}>
     */
    public function stockOf(array $skuIds): array
    {
        $out = [];
        $ids = array_values(array_unique(array_map('intval', $skuIds)));
        foreach ($ids as $id) {
            $out[$id] = ['on_hand' => 0, 'allocated' => 0, 'held' => 0, 'incoming' => 0, 'available' => 0];
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->db->all(
                'SELECT b.sku_id, SUM(b.on_hand) AS on_hand, SUM(b.allocated) AS allocated, SUM(b.held) AS held, SUM(b.incoming) AS incoming FROM stock_balance b '
                . 'JOIN warehouse w ON w.id = b.warehouse_id AND ' . self::STOCK_WAREHOUSES . ' WHERE b.sku_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') '
                . 'GROUP BY b.sku_id',
                $chunk,
            ) as $r) {
                $onHand = (int) $r['on_hand'];
                $allocated = (int) $r['allocated'];
                $held = (int) $r['held'];
                $out[(int) $r['sku_id']] = ['on_hand' => $onHand, 'allocated' => $allocated, 'held' => $held, 'incoming' => (int) $r['incoming'],
                    'available' => $onHand - $allocated - $held];
            }
        }
        return $out;
    }
}
