<?php

declare(strict_types=1);

namespace CW\Reports;

use CW\Db;
use CW\Ui\StockViews;

/**
 * The read side of the Reports tabs (docs/decisions.md PE1, PE8-PE11). Reads only. What a store can sell, what is low and what the stock
 * is worth come from stock_balance as it is now (the same reads as Stock › Overview: one row per item and warehouse, never the
 * ledger); the average cost, the first day in stock and the last sale come from report_item, and the sales from report_sales_day,
 * both kept by the report job (ReportRefresh) every 15 minutes. Lists are paged by PAGE with a COUNT, as Stock › Overview; a CSV
 * takes every row of the same list (limit: null).
 *
 * Money: the average cost of an item is in_value / in_units rounded half up to 6 decimals (CostHints::average's rule); the value of
 * an item in a warehouse is its units there (above zero) times that cost, rounded half up to pennies, and every total is the sum of
 * those, so a product, a brand, a warehouse and the whole stock add up exactly. Stock in another account's warehouse is not ours: it
 * is shown apart and never in our value.
 */
final class ReportViews
{
    public const PAGE = 50;
    public const STORE_SHOW = ['all', 'in', 'out'];
    public const LOW_SHOW = ['low', 'out'];
    public const SLOW_SHOW = ['slow', 'dead'];
    public const VALUE_BY = ['product', 'brand', 'warehouse'];
    /** The average cost in SQL (NULL when no unit came in with a cost) and a unit's value at it, in pennies, rounded half up. */
    private const AVG = 'IF(r.in_units > 0, ROUND(r.in_value / r.in_units, 6), NULL)';
    private const VALUE = 'IF(r.in_units > 0, ROUND(b.on_hand * ROUND(r.in_value / r.in_units, 6), 2), 0)';

    /** The end of a past UK day the valuation reads are as of (at()), or null: today's tables. */
    private ?string $end = null;

    public function __construct(private readonly Db $db)
    {
    }

    // ---- Stock by Store ------------------------------------------------------------------------------------------------------------

    /** @return list<array{id: int, code: string, name: string, warehouse_id: ?int, warehouse: ?string}> every store, with the warehouse it sells from */
    public function stores(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'],
            'warehouse_id' => $r['warehouse_id'] === null ? null : (int) $r['warehouse_id'], 'warehouse' => $r['wname'] === null ? null : (string) $r['wname']],
            $this->db->all('SELECT c.id, c.code, c.name, cw.warehouse_id, w.name AS wname FROM channel c '
                . 'LEFT JOIN channel_warehouse cw ON cw.channel_id = c.id AND cw.is_sellable = 1 LEFT JOIN warehouse w ON w.id = cw.warehouse_id '
                // CW-1145 (HY8): an orders_only shop's listings are CW's own codes, not an assortment: not a store here
                . 'WHERE ' . \CW\ChannelKind::siteSql($this->db, 'c') . ' ORDER BY c.id'));
    }

    /**
     * CW-1279 (BWS11): one item's units a store can sell, as SQL (a scalar subquery; $sku an SQL column, the store bound as `?`): on hand less
     * reserved over the store's rows of its figure (Availability::FIGURE_ROWS: where it sells from, and the bond while the shops show it).
     */
    private static function storeFree(string $sku): string
    {
        return '(SELECT SUM(b.on_hand - b.allocated - b.held) FROM channel_warehouse cw JOIN stock_balance b ON b.warehouse_id = cw.warehouse_id AND b.sku_id = '
            . $sku . ' WHERE cw.channel_id = ? AND ' . \CW\Availability::FIGURE_ROWS . ')';
    }

    /**
     * Per store: its matched products (each warehouse item once), how many have something to sell, how many not, and the units it can
     * sell (each item's available units in the store's warehouse, above zero; CW-1279: with the bond while the shops show it, storeFree()).
     *
     * @param list<array{id: int, warehouse_id: ?int}> $stores
     * @return array<int, array{matched: int, in: int, out: int, units: int}>
     */
    public function storeFigures(array $stores): array
    {
        $out = [];
        foreach ($stores as $s) {
            $r = $this->db->one('SELECT COUNT(*) AS matched, COALESCE(SUM(x.a > 0), 0) AS in_n, COALESCE(SUM(GREATEST(x.a, 0)), 0) AS units '
                . 'FROM (SELECT COALESCE(' . self::storeFree('m.sku_id') . ', 0) AS a '
                . "FROM (SELECT DISTINCT sku_id FROM channel_listing WHERE channel_id = ? AND status = 'mapped') m) x", [$s['id'], $s['id']]) ?? [];
            $matched = (int) ($r['matched'] ?? 0);
            $in = $s['warehouse_id'] === null ? 0 : (int) ($r['in_n'] ?? 0);
            $out[$s['id']] = ['matched' => $matched, 'in' => $in, 'out' => $matched - $in, 'units' => $s['warehouse_id'] === null ? 0 : (int) ($r['units'] ?? 0)];
        }
        return $out;
    }

    /**
     * One store's matched products with what it can sell: the available units in the store's warehouse (on hand less reserved; CW-1279: with
     * the bond while the shops show it, storeFree(); $warehouseId is no longer read), the selling policy, and the biggest "1 sale = N units"
     * of its listings. Out of stock first, then by name.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function storeItems(int $storeId, ?int $warehouseId, string $q, string $show, int $page, ?int $limit = self::PAGE): array
    {
        [$where, $params] = StockViews::skuMatch($q, 's');
        $inner = 'SELECT s.id AS sku_id, s.code, s.name, s.brand, s.sell_policy, COALESCE(' . self::storeFree('s.id') . ', 0) AS available, '
            . 'MAX(cl.units_per_item) AS pack FROM channel_listing cl JOIN sku s ON s.id = cl.sku_id '
            . "WHERE cl.channel_id = ? AND cl.status = 'mapped'" . ($where === [] ? '' : ' AND ' . implode(' AND ', $where))
            . ' GROUP BY s.id, s.code, s.name, s.brand, s.sell_policy'
            . ($show === 'in' ? ' HAVING available > 0' : ($show === 'out' ? ' HAVING available <= 0' : ''));
        return $this->paged($inner, [$storeId, $storeId, ...$params], 'available > 0, name, sku_id', $page, $limit);
    }

    // ---- Low Stock -----------------------------------------------------------------------------------------------------------------

    /**
     * The products the stores sell (matched on a store; not merged into another, not marked discontinued on their card) whose units
     * the stores can sell (the sellable warehouses' on hand less reserved; CW-1279 BWS11: and the bond's while the shops show it,
     * Availability::shopWarehouses) are at or below their low level: their own "least stock to keep" (item_reorder.min_stock), else
     * $default. `low`: above zero; `out`: zero or less. Fewest first. `low` and `out` count both lists (with the search). Each row also says
     * `bond`: what the bond holds of it (shown or not: where it is), and the result the bond's name (null: no bond).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, low: int, out: int}
     */
    public function lowStock(string $show, string $q, int $default, int $page, ?int $limit = self::PAGE): array
    {
        [$where, $params] = StockViews::skuMatch($q, 's');
        $sellable = \CW\Availability::shopWarehouses($this->db);
        $bond = \CW\Bond\BondService::bondWarehouse($this->db);
        $inner = 'SELECT s.id AS sku_id, s.code, s.name, s.brand, COALESCE(SUM(b.on_hand - b.allocated - b.held), 0) AS available, o.min_stock, '
            . 'COALESCE(o.min_stock, ?) AS low_at, '
            . ($bond === null ? '0' : '(SELECT COALESCE(SUM(x.on_hand), 0) FROM stock_balance x WHERE x.warehouse_id = ' . $bond['id'] . ' AND x.sku_id = s.id)') . ' AS bond FROM sku s '
            . 'LEFT JOIN stock_balance b ON b.sku_id = s.id AND b.warehouse_id IN (' . ($sellable === [] ? '0' : implode(', ', $sellable)) . ') '
            . 'LEFT JOIN item_reorder o ON o.sku_id = s.id LEFT JOIN item_card c ON c.sku_id = s.id '
            . "WHERE s.merged_into_sku_id IS NULL AND COALESCE(c.discontinued, 0) = 0 AND EXISTS (SELECT 1 FROM channel_listing cl "
            // CW-1145 (HY8): matched on a WEBSITE (an orders_only shop's listings are CW's own codes, not something a store sells)
            . 'JOIN channel ch ON ch.id = cl.channel_id AND ' . \CW\ChannelKind::siteSql($this->db, 'ch') . " WHERE cl.sku_id = s.id AND cl.status = 'mapped')"
            . $this->notOwn('s.id') // CW-1153 (VB14): a shop's own items are not ours to restock
            . ($where === [] ? '' : ' AND ' . implode(' AND ', $where))
            . ' GROUP BY s.id, s.code, s.name, s.brand, o.min_stock HAVING available <= low_at';
        $show = $show === 'out' ? 'out' : 'low';
        $r = $this->paged($inner, [$default, ...$params], 'available, name, sku_id', $page, $limit, $show === 'out' ? 'available <= 0' : 'available > 0',
            ['low' => 'available > 0', 'out' => 'available <= 0'], $show);
        return $r + ['low' => $r['counts']['low'] ?? 0, 'out' => $r['counts']['out'] ?? 0, 'bond_name' => $bond['name'] ?? null];
    }

    // ---- Stock Value ---------------------------------------------------------------------------------------------------------------

    /**
     * The figures over the tab: our stock's value at average cost, its units with a cost and without one, how many items have some
     * (W13.3: the approved TP_Report's "Items with stock"), and the units in another account's warehouses (left out of our value).
     *
     * @return array{value: string, costed: int, not_costed: int, items: int, theirs: int, own: list<array<string, mixed>>}
     */
    public function valueFigures(): array
    {
        $out = ['value' => '0.00', 'costed' => 0, 'not_costed' => 0, 'items' => 0, 'theirs' => 0];
        [$bal, $rep, $src] = $this->sources();
        foreach ($this->db->all('SELECT w.stock_owner, COALESCE(SUM(' . self::VALUE . '), 0) AS value, COALESCE(SUM(IF(r.in_units > 0, b.on_hand, 0)), 0) AS costed, '
            . "COALESCE(SUM(IF(r.in_units > 0, 0, b.on_hand)), 0) AS not_costed, COUNT(DISTINCT b.sku_id) AS items FROM {$bal} b JOIN warehouse w ON w.id = b.warehouse_id "
            . "LEFT JOIN {$rep} r ON r.sku_id = b.sku_id WHERE b.on_hand > 0" . $this->notOwn('b.sku_id') . ' GROUP BY w.stock_owner', $src) as $r) {
            if ($r['stock_owner'] === 'own') {
                $out['value'] = (string) $r['value'];
                $out['costed'] = (int) $r['costed'];
                $out['not_costed'] = (int) $r['not_costed'];
                $out['items'] = (int) $r['items'];
            } else {
                $out['theirs'] += (int) $r['costed'] + (int) $r['not_costed'];
            }
        }
        // CW-1153 (VB14): the shops' own stock, never in our value: shown apart (its own line under the report's head)
        $out['own'] = $this->ownValue();
        return $out;
    }

    /**
     * Our products in stock with their units (our warehouses, above zero), average cost and value: the biggest value first; with
     * $noCost only those with no unit that came in with a cost (their value is not known), the most units first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int}
     */
    public function valueByProduct(string $q, bool $noCost, int $page, ?int $limit = self::PAGE, ?int $warehouseId = null): array
    {
        [$where, $params] = StockViews::skuMatch($q, 's');
        if ($warehouseId !== null) {
            // one of our warehouses (the Reports board's Warehouse, docs/decisions.md DG7)
            $where[] = 'b.warehouse_id = ?';
            $params[] = $warehouseId;
        }
        if ($noCost) {
            $where[] = 'COALESCE(r.in_units, 0) = 0';
        }
        [$bal, $rep, $src] = $this->sources();
        $inner = 'SELECT s.id AS sku_id, s.code, s.name, s.brand, SUM(b.on_hand) AS units, ' . self::AVG . ' AS avg_cost, SUM(' . self::VALUE . ') AS value '
            . "FROM {$bal} b JOIN warehouse w ON w.id = b.warehouse_id AND w.stock_owner = 'own' JOIN sku s ON s.id = b.sku_id "
            . "LEFT JOIN {$rep} r ON r.sku_id = b.sku_id WHERE b.on_hand > 0" . $this->notOwn('b.sku_id') . ($where === [] ? '' : ' AND ' . implode(' AND ', $where))
            . ' GROUP BY s.id, s.code, s.name, s.brand, r.in_units, r.in_value';
        return $this->paged($inner, [...$src, ...$params], $noCost ? 'units DESC, name, sku_id' : 'value DESC, name, sku_id', $page, $limit);
    }

    /**
     * The value of our stock that has not sold for $days days or more (W13.3: the approved TP_Report's "Not sold in … days"): the same
     * products as Slow Stock's two lists together (their last sale, else the day stock first came in, at least $days before $today; a
     * product the report job has not read yet is left out), each at its average cost, added up as every other total here.
     */
    public function notSoldValue(string $today, int $days): string
    {
        $cut = (new \DateTimeImmutable($today))->modify("-{$days} days")->format('Y-m-d');
        return (string) $this->db->value('SELECT COALESCE(SUM(' . self::VALUE . '), 0) FROM stock_balance b '
            . "JOIN warehouse w ON w.id = b.warehouse_id AND w.stock_owner = 'own' JOIN report_item r ON r.sku_id = b.sku_id "
            . 'WHERE b.on_hand > 0 AND COALESCE(r.last_sale_on, r.first_in_on) <= ?' . $this->notOwn('b.sku_id'), [$cut]);
    }

    /** @return list<array{brand: ?string, products: int, units: int, value: string, not_costed: int}> our stock by brand, the biggest value first */
    public function valueByBrand(?int $warehouseId = null): array
    {
        [$bal, $rep, $src] = $this->sources();
        return array_map(static fn (array $r): array => ['brand' => $r['brand'] === null || $r['brand'] === '' ? null : (string) $r['brand'],
            'products' => (int) $r['products'], 'units' => (int) $r['units'], 'value' => (string) $r['value'], 'not_costed' => (int) $r['not_costed']],
            $this->db->all('SELECT s.brand, COUNT(DISTINCT b.sku_id) AS products, SUM(b.on_hand) AS units, SUM(' . self::VALUE . ') AS value, '
                . "SUM(IF(r.in_units > 0, 0, b.on_hand)) AS not_costed FROM {$bal} b JOIN warehouse w ON w.id = b.warehouse_id AND w.stock_owner = 'own' "
                . "JOIN sku s ON s.id = b.sku_id LEFT JOIN {$rep} r ON r.sku_id = b.sku_id WHERE b.on_hand > 0" . $this->notOwn('b.sku_id') . ($warehouseId === null ? '' : ' AND b.warehouse_id = ?')
                . ' GROUP BY s.brand ORDER BY value DESC, s.brand', $warehouseId === null ? $src : [...$src, $warehouseId]));
    }

    /** @return list<array{id: int, name: string, ours: bool, products: int, units: int, value: string, not_costed: int}> every warehouse with stock, ours first */
    public function valueByWarehouse(): array
    {
        [$bal, $rep, $src] = $this->sources();
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'ours' => $r['stock_owner'] === 'own',
            'products' => (int) $r['products'], 'units' => (int) $r['units'], 'value' => (string) $r['value'], 'not_costed' => (int) $r['not_costed']],
            $this->db->all('SELECT w.id, w.name, w.stock_owner, COUNT(*) AS products, SUM(b.on_hand) AS units, SUM(' . self::VALUE . ') AS value, '
                . "SUM(IF(r.in_units > 0, 0, b.on_hand)) AS not_costed FROM {$bal} b JOIN warehouse w ON w.id = b.warehouse_id "
                . "LEFT JOIN {$rep} r ON r.sku_id = b.sku_id WHERE b.on_hand > 0" . $this->notOwn('b.sku_id') . ' GROUP BY w.id, w.name, w.stock_owner, w.sort_order '
                . "ORDER BY w.stock_owner = 'own' DESC, w.sort_order, w.id", $src));
    }

    // ---- Inventory valuation as of a past moment (docs/decisions.md AO1-AO6) ---------------------------------------------------------

    /** The longest one statement of a past day's valuation may run (ms): a day too far back says so instead of loading the database. */
    public const AS_OF_MAX_MS = 20000;

    /**
     * The same reads as of a past moment (docs/decisions.md AO1-AO6; the owner's "Yes, A B C"): $end, a UTC database time (the end of a UK
     * day). The four valuation reads below keep their own SQL (grouping, collation, NULL brands, order, paging: as today's to the letter) with
     * their two sources as they stood then (sources()): the balances (each balance's on-hand ledger rows that happened before $end, rule A:
     * COALESCE(effective_at, created_at); invariant 2) and report_item's two sums (every on-hand rise with a unit cost, any warehouse, before
     * $end: rule B, CW's own average). Run them inside bounded().
     */
    public function at(string $end): self
    {
        $c = clone $this;
        $c->end = $end;
        return $c;
    }

    /**
     * Runs $read in one read-only REPEATABLE READ transaction (one snapshot for every read) with every statement of this session bounded by
     * AS_OF_MAX_MS (`max_execution_time`, put back after, whatever happens):
     * a past day's reads read the whole ledger. A statement that runs out throws a PDOException 3024 (the caller says "choose a later day").
     *
     * @template T
     * @param callable(): T $read
     * @return T
     */
    public function bounded(callable $read): mixed
    {
        $was = (int) $this->db->value('SELECT @@SESSION.max_execution_time');
        $this->db->exec('SET SESSION max_execution_time = ' . self::AS_OF_MAX_MS);
        // One moment for every read (the Codex re-check of 4e37d82): a read-only REPEATABLE READ transaction, so the rows, the totals and the
        // shares come from one snapshot even when a back-dated record commits between two of them (READ COMMITTED reads each statement anew).
        $own = !$this->db->inTransaction();
        try {
            if ($own) {
                $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                $this->db->pdo()->beginTransaction();
            }
            try {
                return $read();
            } finally {
                if ($own && $this->db->inTransaction()) {
                    $this->db->pdo()->commit();
                }
            }
        } finally {
            $this->db->exec('SET SESSION max_execution_time = ' . $was);
        }
    }

    /**
     * CW-1153 (docs/decisions.md VB14): the condition that leaves out the items that are a shop's own goods (not ours: never in our value,
     * low stock or slow stock) at the moment read: now, or (at()) as they were at its end (the periods of that moment). $col: the item's id.
     */
    private function notOwn(string $col): string
    {
        $at = $this->end === null ? 'p.to_at IS NULL'
            : 'p.from_at < ' . $this->db->pdo()->quote($this->end) . ' AND (p.to_at IS NULL OR p.to_at >= ' . $this->db->pdo()->quote($this->end) . ')';
        return " AND NOT EXISTS (SELECT 1 FROM item_owner p WHERE p.sku_id = {$col} AND {$at})";
    }

    /**
     * CW-1153 (VB14): the shops' own stock, shown apart from ours: per shop, its items with stock (on hand above zero, every warehouse), their
     * units and their value at each item's buying price now (item_cost: 0 is free, a price; an item with none is counted in `unpriced`); as of
     * a past moment (at()): the price in force then (M17).
     *
     * @return list<array{shop: string, items: int, units: int, value: string, unpriced: int}>
     */
    public function ownValue(): array
    {
        [$bal, , $src] = $this->sources();
        if ($this->end === null) {
            return array_map(static fn (array $r): array => ['shop' => (string) $r['shop'], 'items' => (int) $r['items'], 'units' => (int) $r['units'],
                'value' => number_format(((int) $r['value_e4']) / 10000, 2, '.', ''), 'unpriced' => (int) $r['unpriced']],
                $this->db->all("SELECT c.name AS shop, COUNT(DISTINCT b.sku_id) AS items, SUM(b.on_hand) AS units, COALESCE(SUM(b.on_hand * ic.unit_cost_e4), 0) AS value_e4, "
                    . "COUNT(DISTINCT IF(ic.unit_cost_e4 IS NULL, b.sku_id, NULL)) AS unpriced FROM {$bal} b JOIN item_owner p ON p.sku_id = b.sku_id AND p.to_at IS NULL "
                    . 'JOIN channel c ON c.id = p.channel_id LEFT JOIN item_cost ic ON ic.sku_id = b.sku_id WHERE b.on_hand > 0 GROUP BY c.id, c.name ORDER BY c.name'));
        }
        // As of a past moment (the Codex review of bd9104d, M17): the units each shop held of its own items then (their periods then), each at
        // the buying price IN FORCE then (ItemCosts::at, the cost history: 0 is free, a known price), never today's; a moment the cost job has
        // not reached yet: today's price.
        $q = $this->db->pdo()->quote($this->end);
        $rows = $this->db->all("SELECT c.id AS ch, c.name AS shop, b.sku_id, SUM(b.on_hand) AS units FROM {$bal} b JOIN item_owner p ON p.sku_id = b.sku_id "
            . "AND p.from_at < {$q} AND (p.to_at IS NULL OR p.to_at >= {$q}) JOIN channel c ON c.id = p.channel_id WHERE b.on_hand > 0 "
            . 'GROUP BY c.id, c.name, b.sku_id ORDER BY c.name, b.sku_id', array_slice($src, 0, 1));
        if ($rows === []) {
            return [];
        }
        $skus = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['sku_id'], $rows)));
        // the price in force BEFORE the cut-off, which is exclusive for the units and the periods too (the final review of 2d13f32, M19: an event
        // at exactly the next midnight is the next day's)
        $cut = \CW\Clock::db(\CW\Clock::fromDb((string) $this->end)->modify('-1 microsecond'));
        $then = (new \CW\Profit\ItemCosts($this->db, new \CW\Profit\ProfitSettings($this->db)))->at($skus, $cut);
        $now = [];
        foreach (array_chunk($skus, 500) as $chunk) {
            foreach ($this->db->all('SELECT sku_id, unit_cost_e4 FROM item_cost WHERE sku_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $now[(int) $r['sku_id']] = $r['unit_cost_e4'] === null ? null : (int) $r['unit_cost_e4'];
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $sku = (int) $r['sku_id'];
            $c = $then[$sku] ?? ['e4' => null, 'source' => 'none'];
            $e4 = $c['source'] === \CW\Profit\ItemCosts::PENDING ? ($now[$sku] ?? null) : $c['e4'];
            $o = &$out[(int) $r['ch']];
            $o ??= ['shop' => (string) $r['shop'], 'items' => 0, 'units' => 0, 'value_e4' => 0, 'unpriced' => 0];
            $o['items']++;
            $o['units'] += (int) $r['units'];
            $o['value_e4'] += $e4 === null ? 0 : (int) $r['units'] * $e4;
            $o['unpriced'] += $e4 === null ? 1 : 0;
            unset($o);
        }
        return array_values(array_map(static fn (array $o): array => ['shop' => $o['shop'], 'items' => $o['items'], 'units' => $o['units'],
            'value' => number_format($o['value_e4'] / 10000, 2, '.', ''), 'unpriced' => $o['unpriced']], $out));
    }

    /**
     * The FROM sources of the valuation reads: [balances `b`, report_item `r`, their values in that order]: today's tables, or (at()) the
     * same columns as they stood at the end.
     *
     * @return array{0: string, 1: string, 2: list<string>}
     */
    private function sources(): array
    {
        if ($this->end === null) {
            return ['stock_balance', 'report_item', []];
        }
        $at = 'COALESCE(l.effective_at, l.created_at) < ?';
        return ["(SELECT l.warehouse_id, l.sku_id, SUM(l.qty_delta) AS on_hand FROM stock_ledger l WHERE l.bucket = 'on_hand' AND {$at} GROUP BY l.warehouse_id, l.sku_id)",
            "(SELECT l.sku_id, SUM(l.qty_delta) AS in_units, SUM(l.qty_delta * l.unit_cost) AS in_value FROM stock_ledger l WHERE l.bucket = 'on_hand' "
            . "AND l.qty_delta > 0 AND l.unit_cost IS NOT NULL AND {$at} GROUP BY l.sku_id)", [$this->end, $this->end]];
    }

    /** The UK day of CW's first stock record (a ledger row's own day, rule A), or null when there is none; read it inside bounded(). */
    public function firstRecordDay(): ?string
    {
        $v = $this->db->value("SELECT MIN(COALESCE(effective_at, created_at)) FROM stock_ledger WHERE bucket = 'on_hand'");
        return $v === null ? null : ReportRefresh::ukDay((string) $v);
    }

    // ---- Slow Stock ----------------------------------------------------------------------------------------------------------------

    /**
     * Our products in stock (our warehouses, above zero) whose last sale (else, never sold, the day stock first came in) is at least
     * $slowDays ago and less than $deadDays (`slow`), or at least $deadDays ago (`dead`). A product the report job has not read yet is
     * left out (nothing is known of it). The longest without a sale first. `slow` and `dead` count both lists (with the search).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, slow: int, dead: int}
     */
    public function slow(string $show, string $q, string $today, int $slowDays, int $deadDays, int $page, ?int $limit = self::PAGE): array
    {
        [$where, $params] = StockViews::skuMatch($q, 's');
        $slowCut = (new \DateTimeImmutable($today))->modify("-{$slowDays} days")->format('Y-m-d');
        $deadCut = (new \DateTimeImmutable($today))->modify("-{$deadDays} days")->format('Y-m-d');
        $inner = 'SELECT s.id AS sku_id, s.code, s.name, s.brand, SUM(b.on_hand) AS units, r.last_sale_on, r.first_in_on, '
            . 'COALESCE(r.last_sale_on, r.first_in_on) AS since, SUM(' . self::VALUE . ') AS value '
            . "FROM stock_balance b JOIN warehouse w ON w.id = b.warehouse_id AND w.stock_owner = 'own' JOIN sku s ON s.id = b.sku_id "
            . 'JOIN report_item r ON r.sku_id = b.sku_id WHERE b.on_hand > 0 AND COALESCE(r.last_sale_on, r.first_in_on) <= ?' . $this->notOwn('b.sku_id')
            . ($where === [] ? '' : ' AND ' . implode(' AND ', $where))
            . ' GROUP BY s.id, s.code, s.name, s.brand, r.last_sale_on, r.first_in_on, r.in_units, r.in_value';
        $show = $show === 'dead' ? 'dead' : 'slow';
        // The cuts are dates this method made (Y-m-d), named as literals in the conditions on the inner's columns.
        $r = $this->paged($inner, [$slowCut, ...$params], 'since, name, sku_id', $page, $limit, $show === 'dead' ? "since <= '{$deadCut}'" : "since > '{$deadCut}'",
            ['slow' => "since > '{$deadCut}'", 'dead' => "since <= '{$deadCut}'"], $show);
        return $r + ['slow' => $r['counts']['slow'] ?? 0, 'dead' => $r['counts']['dead'] ?? 0];
    }

    // ---- Sales by Store ------------------------------------------------------------------------------------------------------------

    /**
     * Per store over the days $from..$to (UK days, both included): orders, units sold, sent, cancelled and returned; and the same per
     * day for one store ($storeId) or all of them added up (null).
     *
     * @return array{stores: array<int, array<string, int>>, days: list<array<string, mixed>>}
     */
    public function sales(string $from, string $to, ?int $storeId): array
    {
        $cols = 'SUM(orders) AS orders, SUM(units_sold) AS units_sold, SUM(units_sent) AS units_sent, SUM(units_cancelled) AS units_cancelled, '
            . 'SUM(units_returned) AS units_returned';
        $stores = [];
        foreach ($this->db->all("SELECT channel_id, {$cols} FROM report_sales_day WHERE sale_date BETWEEN ? AND ? GROUP BY channel_id", [$from, $to]) as $r) {
            $stores[(int) $r['channel_id']] = self::ints($r);
        }
        $days = [];
        foreach ($this->db->all("SELECT sale_date, {$cols} FROM report_sales_day WHERE sale_date BETWEEN ? AND ?"
            . ($storeId === null ? '' : ' AND channel_id = ?') . ' GROUP BY sale_date ORDER BY sale_date DESC', $storeId === null ? [$from, $to] : [$from, $to, $storeId]) as $r) {
            $days[] = ['day' => (string) $r['sale_date']] + self::ints($r);
        }
        return ['stores' => $stores, 'days' => $days];
    }

    /** @param array<string, mixed> $r @return array<string, int> */
    private static function ints(array $r): array
    {
        $out = [];
        foreach (['orders', 'units_sold', 'units_sent', 'units_cancelled', 'units_returned'] as $k) {
            $out[$k] = (int) ($r[$k] ?? 0);
        }
        return $out;
    }

    /**
     * A page of an inner GROUP BY query in ONE pass over it: the page's rows with the size of the list and $counts (name => a condition
     * on the inner's columns) worked out by window functions over the whole inner before the LIMIT. $filter narrows the list (a
     * condition on the inner's columns, no parameters); the total is the count named $totalKey, else the filtered list's own. $limit
     * null = every row (a CSV). A page past the end shows the last page (one more read only then).
     *
     * @param list<mixed> $params
     * @param array<string, string> $counts
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, counts: array<string, int>}
     */
    private function paged(string $inner, array $params, string $order, int $page, ?int $limit, ?string $filter = null, array $counts = [],
        ?string $totalKey = null): array
    {
        $where = $filter === null ? '' : ' WHERE ' . $filter;
        if ($limit === null) {
            $rows = $this->db->all('SELECT * FROM (' . $inner . ') x' . $where . ' ORDER BY ' . $order, $params);
            return ['rows' => $rows, 'total' => count($rows), 'page' => 1, 'pages' => 1, 'counts' => []];
        }
        $win = '';
        foreach ($counts as $k => $cond) {
            $win .= ", SUM({$cond}) OVER () AS _c_{$k}";
        }
        // The list's size: over the inner when the filter is one of the counts (it applies after the window), else over the filtered rows.
        $sql = $totalKey === null ? 'SELECT x.*, COUNT(*) OVER () AS _n' . $win . ' FROM (' . $inner . ') x' . $where
            : 'SELECT * FROM (SELECT x.*, COUNT(*) OVER () AS _n' . $win . ' FROM (' . $inner . ') x) y' . $where;
        $read = function (int $page) use ($sql, $order, $limit, $params): array {
            return $this->db->all($sql . ' ORDER BY ' . $order . ' LIMIT ' . $limit . ' OFFSET ' . (max(1, $page) - 1) * $limit, $params);
        };
        $rows = $limit === 0 ? [] : $read($page);
        if ($rows === []) {
            $sums = '';
            foreach ($counts as $k => $cond) {
                $sums .= ", COALESCE(SUM({$cond}), 0) AS _c_{$k}";
            }
            $first = $this->db->one('SELECT COUNT(*) AS _n' . $sums . ' FROM (' . $inner . ') x' . ($totalKey === null ? $where : ''), $params) ?? ['_n' => 0];
        } else {
            $first = $rows[0];
        }
        $got = [];
        foreach (array_keys($counts) as $k) {
            $got[$k] = (int) ($first['_c_' . $k] ?? 0);
        }
        $total = $totalKey === null ? (int) ($first['_n'] ?? 0) : $got[$totalKey];
        $pages = max(1, intdiv($total + max(1, $limit) - 1, max(1, $limit)));
        if ($rows === [] && $limit > 0 && $page > $pages && $total > 0) {
            $page = $pages;
            $rows = $read($page);
        }
        $rows = array_map(static fn (array $r): array => array_filter($r, static fn (string $k): bool => !str_starts_with($k, '_'), ARRAY_FILTER_USE_KEY), $rows);
        return ['rows' => $rows, 'total' => $total, 'page' => min(max(1, $page), $pages), 'pages' => $pages, 'counts' => $got];
    }
}
