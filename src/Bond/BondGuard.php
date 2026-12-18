<?php

declare(strict_types=1);

namespace CW\Bond;

use CW\CwException;
use CW\Db;

/**
 * The bond's guards on the rest of CW (CW-1279, docs/decisions.md BW5, BW9-BW11; PLAN s5, R3-2, R3-5, R3-6). Read only.
 *
 *  - refuseWarehouse(): every entry point that names a warehouse (documents and their lines, a transfer's destination, the movement route, the
 *    stores' queues, the opening tools) refuses the bond up front with words a person can act on; Stock::apply() refuses it again underneath.
 *  - itemsInBond(): an item ever admitted to the bond (a bond_item row, withdrawn or not: its bond history stays) is never merged or split, never
 *    set by an ERPNext correction or an opening import (their figures do not know the bond).
 *  - latestTransfers() + crosses(): a count here is refused when it was counted at or before the item's latest move between the two buildings (a
 *    put-in, a take-out, a correction of one): it would rebuild units that left, or drop units that came (R3-2). One check for CountPosting's
 *    preview and Movements::count, ONE read of the bond's journal per sheet (fix round 1, L5; docs/decisions.md BW11, BW41).
 *  - shownOnTop() + coveredHere(): the everyday stock-outs here (StockOps, repacks, returns to the supplier, hand-overs, a take-back's
 *    cancellation) judge a strict or stopped item on the shops' figure, here + the warehouses shown with it (the bond while the switch is on),
 *    and never take more units than this building holds (fix round 1, M2; docs/decisions.md BW35).
 */
final class BondGuard
{
    /** The warehouse here: the bond's records move stock between it and the bond. */
    public const HERE = 'MAIN';

    public static function isBond(Db $db, int $warehouseId): bool
    {
        $w = $db->one('SELECT * FROM warehouse WHERE id = ?', [$warehouseId]);
        return $w !== null && ($w['kind'] ?? 'normal') === 'bond';
    }

    /** @param array<string, mixed> $warehouseRow a warehouse row (SELECT *) */
    public static function isBondRow(array $warehouseRow): bool
    {
        return ($warehouseRow['kind'] ?? 'normal') === 'bond';
    }

    public static function refusal(string $field = 'warehouse'): CwException
    {
        return new CwException('bond_warehouse', "{$field}: the bonded warehouse's stock is changed only by its own records (put in, take out, move, count "
            . 'on the Bond pages)', 422, ['field' => $field]);
    }

    public static function refuseWarehouse(Db $db, int $warehouseId, string $field = 'warehouse'): void
    {
        if (self::isBond($db, $warehouseId)) {
            throw self::refusal($field);
        }
    }

    /**
     * The items among $skuIds that were ever admitted to the bond.
     *
     * @param list<int|null> $skuIds
     * @return list<int>
     */
    public static function itemsInBond(Db $db, array $skuIds): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($skuIds, static fn ($v): bool => $v !== null))));
        if ($ids === [] || !self::installed($db)) {
            return [];
        }
        sort($ids);
        return array_map('intval', $db->column('SELECT DISTINCT sku_id FROM bond_item WHERE sku_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY sku_id',
            $ids));
    }

    /**
     * Of $skuIds, the items admitted to the bond NOW (an open admission), ascending; [] on a schema without the bond. Fix round 2 (#12, BW50): a
     * shop's own item is never admitted, and an admitted item is never made a shop's own (ItemOwners::add / markItems read this under the
     * item's row, the lock BondService::admit takes).
     *
     * @param list<int> $skuIds
     * @return list<int>
     */
    public static function admittedNow(Db $db, array $skuIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $skuIds)));
        if ($ids === [] || !self::installed($db)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, self::READ_CHUNK) as $chunk) {
            array_push($out, ...array_map('intval', $db->column('SELECT active_sku_id FROM bond_item WHERE active_sku_id IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY active_sku_id', $chunk)));
        }
        return $out;
    }

    /** The refusal of an item with bond history ($what: what was asked, in words). */
    public static function itemRefusal(int $skuId, string $what): CwException
    {
        return new CwException('bond_item', "item {$skuId} is (or was) in the bonded warehouse: {$what} is not done for it (the bond's figures "
            . 'are kept by its own records)', 409, ['sku_id' => $skuId]);
    }

    /** Item ids of one read at most (an IN list; a count sheet has at most 500 lines, the movement route fewer). */
    private const READ_CHUNK = 5000;

    /**
     * When each of $skuIds last moved between here and the bond (put-in, take-out, a correction of one): sku id => DATETIME(6); an item with no
     * such move is left out. ONE read for a whole sheet (L5, BW41; the index ix_bond_journal_sku), none on a schema without the bond. The caller
     * reads it for the items it counts HERE only.
     *
     * @param list<int> $skuIds
     * @return array<int, string>
     */
    public static function latestTransfers(Db $db, array $skuIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $skuIds)));
        if ($ids === [] || !self::installed($db)) {
            return [];
        }
        sort($ids);
        $out = [];
        foreach (array_chunk($ids, self::READ_CHUNK) as $chunk) {
            foreach ($db->all('SELECT sku_id, MAX(at) AS at FROM bond_journal WHERE main_ledger_id IS NOT NULL AND sku_id IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ') GROUP BY sku_id', $chunk) as $r) {
                $out[(int) $r['sku_id']] = (string) $r['at'];
            }
        }
        return $out;
    }

    /**
     * The item's latest move between the buildings ($latest, from latestTransfers()) when a count here at $countedAt (a DATETIME(6) string) would
     * cross it (at or after it: equal times are refused, BW11); null when the count is fine.
     */
    public static function crosses(?string $latest, string $countedAt): ?string
    {
        return $latest !== null && $latest >= $countedAt ? $latest : null;
    }

    public static function crossRefusal(int $skuId, string $at, ?int $line = null): CwException
    {
        return new CwException('count_crosses_bond', ($line === null ? '' : "line {$line}: ") . "item {$skuId} moved between here and the bond at {$at}, "
            . 'after it was counted: count it again', 409, ['sku_id' => $skuId, 'bond_at' => $at] + ($line === null ? [] : ['line' => $line]));
    }

    /**
     * M2 (BW35): what the shops' figure adds on top of warehouse $warehouseId's own free figure, per item of $skuIds: the figure (on hand + incoming -
     * allocated - held, as Availability::FIGURE_ROWS) of every warehouse shown with it (Stock::shownWith, the set Stock::flagShortfalls nets: the
     * bond while the switch is on). [] when nothing is shown with $warehouseId (no bond, the switch off, or not a warehouse the shops sell from):
     * the caller's rule is then exactly as before the bond. Read without a lock: the caller holds (posting) or reads (a preview) the item's balance
     * at $warehouseId, which every bond record locks too. Only read for an item the caller would otherwise refuse.
     *
     * @param list<int> $skuIds
     * @return array<int, int>
     */
    public static function shownOnTop(Db $db, int $warehouseId, array $skuIds): array
    {
        $with = \CW\Stock::shownWith($db)[$warehouseId] ?? [];
        $ids = array_values(array_unique(array_map('intval', $skuIds)));
        if ($with === [] || $ids === []) {
            return [];
        }
        $out = [];
        foreach ($db->all('SELECT sku_id, SUM(on_hand + incoming - allocated - held) AS a FROM stock_balance WHERE warehouse_id IN ('
            . implode(',', array_fill(0, count($with), '?')) . ') AND sku_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY sku_id',
            [...$with, ...$ids]) as $r) {
            $out[(int) $r['sku_id']] = (int) $r['a'];
        }
        return $out;
    }

    /**
     * M2 (BW35): whether a stock-out here that leaves a protected item's own free figure ($availableAfter) below 0 is still allowed: the shops'
     * figure covers it ($availableAfter + $shown, shownOnTop(), 0 or more) AND the units go out of this building only while it holds them
     * ($onHandAfter 0 or more: the bond's units are not here; take them out first). With nothing shown ($shown 0) never: the rule as before.
     */
    public static function coveredHere(int $onHandAfter, int $availableAfter, int $shown): bool
    {
        return $shown > 0 && $onHandAfter >= 0 && $availableAfter + $shown >= 0;
    }

    /** Whether 0107 is in (a scratch schema of an older migration has no bond tables). */
    private static function installed(Db $db): bool
    {
        self::$installed ??= new \WeakMap();
        return self::$installed[$db] ??= $db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bond_journal'") !== null;
    }

    /** @var \WeakMap<Db, bool>|null per connection: whether its schema has the bond's tables */
    private static ?\WeakMap $installed = null;
}
