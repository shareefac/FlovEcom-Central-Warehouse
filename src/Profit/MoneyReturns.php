<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * CW-1327 (docs/decisions.md RW2): which money rows of a money channel's order (a WooCommerce shop) are goods back in stock. Read from CW's own
 * units, never sent by the shop: one truth, right by itself while a unit waits for a count, and right whichever of the snapshot and the return
 * comes first.
 *
 * Paired by COUNT per shop order line: a money row is `<shop line> x 1000 + position` (MC3), a unit `<letter><order>.<shop line>.<n>` (HY3), and
 * n can pass the line's quantity (cancelled, then paid again), so it is never taken for the position. Marked: as many rows as units came back,
 * the highest first (the shop puts a refund on the last rows), at most the line's rows that are not cancelled less its units still allocated or
 * shipped (a line packed again keeps the cost of what the customer has). The rows of a line have one item and one paid time, so one cost.
 */
final class MoneyReturns
{
    private const UNIT = '/^([A-Za-z])([1-9][0-9]*)\.([1-9][0-9]*)\.[1-9][0-9]*$/D';
    /** Orders read by one statement. */
    private const CHUNK = 200;

    /**
     * The rows of this snapshot that are back in stock (OrderSnapshots::apply). One small indexed read when nothing of the order came back.
     *
     * @param list<array<string, mixed>> $lines the normalised snapshot's
     * @return array<array-key, true> line id => true
     */
    public static function lines(Db $db, int $channelId, string $ref, array $lines): array
    {
        $units = self::units($db, $channelId, $ref);
        return $units === [] ? [] : self::mark($units[$ref], array_column(array_filter($lines, static fn (array $l): bool => !$l['cancelled']), 'line_id'));
    }

    /**
     * The orders whose stored rows say something else than that rule (ReturnsSweep::run): their snapshot was worked out before the return, or
     * before the line was packed again. An order with no snapshot yet is not one of them.
     *
     * @return list<string>
     */
    public static function due(Db $db, int $channelId): array
    {
        $out = [];
        foreach (array_chunk(self::units($db, $channelId), self::CHUNK, true) as $orders) {
            $live = [];
            $marked = [];
            foreach ($db->all('SELECT order_ref, line_id, cancelled, restocked FROM sale_line WHERE channel_id = ? AND removed_at IS NULL AND order_ref IN ('
                . implode(', ', array_fill(0, count($orders), '?')) . ')', [$channelId, ...array_map('strval', array_keys($orders))]) as $r) {
                $marked[$r['order_ref']] ??= [];
                if ((int) $r['restocked'] === 1) {
                    $marked[$r['order_ref']][$r['line_id']] = true;
                }
                if ((int) $r['cancelled'] === 0) {
                    $live[$r['order_ref']][] = $r['line_id'];
                }
            }
            foreach ($marked as $ref => $has) {
                $is = self::mark($orders[$ref], $live[$ref] ?? []);
                if (array_diff_key($is, $has) !== [] || array_diff_key($has, $is) !== []) {
                    $out[] = (string) $ref;
                }
            }
        }
        return $out;
    }

    /**
     * The orders with units that came back (one order's: $ref), each with its shop lines' units: back, and still out (allocated or shipped).
     *
     * @return array<array-key, array<array-key, array{back: int, out: int}>> order => shop line => units
     */
    private static function units(Db $db, int $channelId, ?string $ref = null): array
    {
        $orders = [];
        $starts = [];
        // one order: by the start of its unit ids, for every letter a shop's can begin with (which letter is whose is the connector's to know, not
        // CW's): the same few index reads however much came back in the shop
        $begin = $ref === null ? [] : array_map(static fn (string $letter): string => $letter . addcslashes($ref, '\\%_') . '.%', range('A', 'Z'));
        foreach ($db->column('SELECT unit_id FROM reservation_unit FORCE INDEX (' . ($ref === null ? 'ix_reservation_unit_store_state' : 'PRIMARY') . ") WHERE channel_id = ? "
            . "AND state = 'returned'" . ($ref === null ? '' : ' AND (' . implode(' OR ', array_fill(0, count($begin), 'unit_id LIKE ?')) . ')'), [$channelId, ...$begin]) as $id) {
            if (preg_match(self::UNIT, (string) $id, $m) === 1 && ($ref === null || $m[2] === $ref)) {
                $orders[$m[2]][$m[3]] ??= ['back' => 0, 'out' => 0];
                $orders[$m[2]][$m[3]]['back']++;
                $starts["{$m[1]}{$m[2]}.%"] = true;
            }
        }
        foreach (array_chunk(array_keys($starts), self::CHUNK) as $chunk) {
            foreach ($db->column("SELECT unit_id FROM reservation_unit FORCE INDEX (PRIMARY) WHERE channel_id = ? AND state IN ('allocated', 'shipped') AND ("
                . implode(' OR ', array_fill(0, count($chunk), 'unit_id LIKE ?')) . ')', [$channelId, ...$chunk]) as $id) {
                if (preg_match(self::UNIT, (string) $id, $m) === 1 && isset($orders[$m[2]][$m[3]])) {
                    $orders[$m[2]][$m[3]]['out']++;
                }
            }
        }
        return $orders;
    }

    /**
     * THE rule (class docblock), for one order.
     *
     * @param array<array-key, array{back: int, out: int}> $units shop line => its units
     * @param list<string|int> $live the order's money rows that are not cancelled
     * @return array<array-key, true>
     */
    private static function mark(array $units, array $live): array
    {
        $rows = [];
        foreach ($live as $id) {
            $rows[intdiv((int) $id, 1000)][] = (int) $id;
        }
        $out = [];
        foreach ($units as $line => $n) {
            $of = $rows[$line] ?? [];
            rsort($of);
            foreach (array_slice($of, 0, max(0, min($n['back'], count($of) - $n['out']))) as $id) {
                $out[$id] = true;
            }
        }
        return $out;
    }
}
