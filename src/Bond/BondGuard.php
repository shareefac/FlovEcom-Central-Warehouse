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
 *  - countCrossesBond(): a count here is refused when it was counted at or before the item's latest move between the two buildings (a put-in,
 *    a take-out, a correction of one): it would rebuild units that left, or drop units that came (R3-2). One check for CountPosting's preview
 *    and Movements::count.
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

    /** The refusal of an item with bond history ($what: what was asked, in words). */
    public static function itemRefusal(int $skuId, string $what): CwException
    {
        return new CwException('bond_item', "item {$skuId} is (or was) in the bonded warehouse: {$what} is not done for it (the bond's figures "
            . 'are kept by its own records)', 409, ['sku_id' => $skuId]);
    }

    /** When the item last moved between here and the bond (put-in, take-out, a correction of one), or null. */
    public static function latestTransferAt(Db $db, int $skuId): ?string
    {
        if (!self::installed($db)) {
            return null;
        }
        $at = $db->value('SELECT MAX(at) FROM bond_journal WHERE sku_id = ? AND main_ledger_id IS NOT NULL', [$skuId]);
        return $at === null ? null : (string) $at;
    }

    /**
     * The latest move between the buildings at or after $countedAt (a DATETIME(6) string) when a count of the item at $warehouseId (the warehouse
     * here) would cross it; null when the count is fine. $hereId: the id of the warehouse here when the caller knows it (no read).
     */
    public static function countCrossesBond(Db $db, int $warehouseId, int $skuId, string $countedAt, ?int $hereId = null): ?string
    {
        if ($hereId !== null ? $warehouseId !== $hereId : (string) $db->value('SELECT code FROM warehouse WHERE id = ?', [$warehouseId]) !== self::HERE) {
            return null;
        }
        $at = self::latestTransferAt($db, $skuId);
        return $at !== null && $at >= $countedAt ? $at : null;
    }

    public static function crossRefusal(int $skuId, string $at, ?int $line = null): CwException
    {
        return new CwException('count_crosses_bond', ($line === null ? '' : "line {$line}: ") . "item {$skuId} moved between here and the bond at {$at}, "
            . 'after it was counted: count it again', 409, ['sku_id' => $skuId, 'bond_at' => $at] + ($line === null ? [] : ['line' => $line]));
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
