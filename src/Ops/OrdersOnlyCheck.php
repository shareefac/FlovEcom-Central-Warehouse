<?php

declare(strict_types=1);

namespace CW\Ops;

use CW\ChannelKind;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\OrdersOnlyCodes;

/**
 * CW-1145 (0089; docs/decisions.md HY13; PLAN 4.2, 7.3, 8): the READ-ONLY check of an orders_only shop's stock in CW, for the go-live kit
 * and the daily status line (bin/hayati_check.php). Nothing is written, nothing is locked; plain reads of the channel's reservations,
 * units and ledger rows.
 *
 *   codes()     which CW item codes could NOT be linked by a commit and why (the commit's own rule, OrdersOnlyCodes): unknown_item,
 *               own_item; and which are merged codes (linked to the kept item).
 *   manifest()  the go-live manifest (PLAN 7.3) against CW, independently of the connector:
 *                 - per manifest order (woo_order_id), CW's ALLOCATED units of its refs (`W<woo id>.<seq>`, PLAN 6.4) per (line, item)
 *                   equal the manifest's units to hold (its `lines`, plus the rows of its undecided parcels); the line is the unit id's
 *                   (`W<woo id>.<line id>.<n>`), the item the manifest code resolved as a commit would (a merged code: the kept item);
 *                 - per manifest parcel, the units whose ship row carries the parcel's note (stock_ledger.doc_ref, the ship's `note`) and
 *                   that are still shipped equal its rows per (line, item), one per row, of that parcel's order; each with its on-hand
 *                   move: normal, or pre_count (listed: the count review);
 *                 - nothing more: an allocated unit of an order the manifest does not hold, a ship row of a note no manifest parcel has.
 *               ok only when every entry matches on both sides.
 *               With a PIN (the dry run's time: --pinned-at, else the manifest's `pinned_at`) and the shop's own EVENTS after it (Codex final
 *               #3: CW's own times - when a commit or a ship reached CW - prove nothing, the backfill makes them all), what such an event
 *               EXPLAINS is no difference but listed under `after_pin`: an order the manifest does not hold whose Woo payment (`woo_paid_at`)
 *               is after the pin explains at most the units its event lines name (per line and item); a ship note no manifest parcel names
 *               whose label (`label_at`) is after the pin explains at most its event rows (per line and item, of its order). A manifest order
 *               is compared as it stood at the pin: its allocated units plus its units an explained post-pin parcel took off. Anything an
 *               event does not explain - an order or a parcel with no event, an event at or before the pin, units beyond what it names -
 *               stays a difference.
 *               The events (from the connector's dry run: the manifest's `events`, or --events=<file> with the same shape):
 *                 {"orders":  [{"woo_order_id": 702, "woo_paid_at": "<UTC ISO>", "lines": [{"line_id": 1, "item": "CW-000123", "units": 1}]}],
 *                  "parcels": [{"note": "wp:11", "woo_order_id": 700, "label_at": "<UTC ISO>", "rows": [{"line_id": 1, "item": "CW-000123"}]}]}
 *   totals()    per item: CW's allocated units, shipped units and pre_count ship rows of the channel (PLAN 8's daily line).
 *
 * The manifest (JSON, ids and item codes only; written by the connector's dry run):
 *   {"channel": "hayativapes"?, "pinned_at": "<UTC ISO time of the dry run>"?,
 *    "orders":    [{"woo_order_id": 123, "lines": [{"line_id": 5, "item": "CW-000123", "units": 3}]}],
 *    "parcels":   [{"parcel_id": 7, "woo_order_id": 123, "note": "<the ship note>"?, "rows": [{"row_id": 70, "line_id": 5, "item": "CW-000123"}]}],
 *    "undecided": [{"parcel_id": 8, "woo_order_id": 123, "rows": [{"row_id": 80, "line_id": 5, "item": "CW-000123"}]}]}
 * A parcel's note defaults to its parcel id as a string. Anything else in the file is ignored; a field of the wrong type refuses the file.
 */
final class OrdersOnlyCheck
{
    /** The unit id and ref forms of PLAN 6.4 (the connector's): W<woo id>.<line id>.<n> and W<woo id>.<seq>. */
    public const UNIT_FORM = '/^W([0-9]{1,12})\.([0-9]{1,12})\.([0-9]{1,6})$/D';
    public const MAX_DIFFERENCES = 500;

    public function __construct(private readonly Db $db)
    {
    }

    /** @return array{id: int, code: string} */
    public function channel(string $code): array
    {
        $row = $this->db->one('SELECT * FROM channel WHERE code = ?', [$code]);
        if ($row === null) {
            throw new CwException('unknown_channel', "no channel {$code}", 404);
        }
        if (ChannelKind::fromRow($row) !== ChannelKind::ORDERS_ONLY) {
            throw new CwException('not_orders_only', "{$code} is not an orders_only channel", 422);
        }
        return ['id' => (int) $row['id'], 'code' => (string) $row['code']];
    }

    /**
     * @param list<string> $codes
     * @return array{codes: int, linkable: int, all_linkable: bool, not_linkable: list<array{code: string, reason: string}>, merged: list<array{code: string, kept: string}>}
     */
    public function codes(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map('trim', $codes), static fn (string $c): bool => $c !== '')));
        sort($codes, SORT_STRING);
        $not = [];
        $merged = [];
        foreach (OrdersOnlyCodes::resolve($this->db, $codes, false) as $code => $r) {
            if ($r['sku_id'] === null) {
                $not[] = ['code' => (string) $code, 'reason' => (string) $r['reason']];
            } elseif ($r['alias_of'] !== null) {
                $merged[] = ['code' => (string) $code, 'kept' => (string) $r['sku_code']];
            }
        }
        return ['codes' => count($codes), 'linkable' => count($codes) - count($not), 'all_linkable' => $not === [], 'not_linkable' => $not, 'merged' => $merged];
    }

    /**
     * @param array<string, mixed> $manifest
     * @param ?string $pinnedAt the pin given on the command line (wins over the manifest's `pinned_at`)
     * @param ?array<string, mixed> $events the shop's events given on the command line (win over the manifest's `events`)
     * @return array{ok: bool, pinned_at: ?string, orders: int, parcels: int, undecided: int, units_held: int, units_shipped: int, differences: list<string>,
     *     pre_count: list<array{parcel: string, unit_id: string, item: string}>, after_pin: array{orders: list<array<string, mixed>>, parcels: list<array<string, mixed>>, units: int}}
     */
    public function manifest(array $ch, array $manifest, ?string $pinnedAt = null, ?array $events = null): array
    {
        if (isset($manifest['channel']) && $manifest['channel'] !== $ch['code']) {
            throw new CwException('bad_manifest', 'the manifest is for channel ' . mb_substr((string) json_encode($manifest['channel']), 0, 40), 422);
        }
        $pinRaw = $pinnedAt ?? ($manifest['pinned_at'] ?? null);
        $pin = null;
        if ($pinRaw !== null) {
            try {
                $pin = Clock::db(Clock::parse($pinRaw, 'pinned_at'));
            } catch (CwException) {
                throw new CwException('bad_manifest', 'pinned_at must be a UTC time like 2026-12-04T18:30:00Z', 422);
            }
        }
        $orders = self::list($manifest, 'orders');
        $parcels = self::list($manifest, 'parcels');
        $undecided = self::list($manifest, 'undecided');
        $events ??= $manifest['events'] ?? [];
        if (!is_array($events) || ($events !== [] && array_is_list($events))) {
            throw new CwException('bad_manifest', 'events must be an object {orders, parcels}', 422);
        }
        $evOrders = self::list($events, 'orders');
        $evParcels = self::list($events, 'parcels');
        $codes = [];
        foreach ([...$orders, ...$parcels, ...$undecided, ...$evOrders, ...$evParcels] as $o) {
            foreach (array_merge(self::list($o, 'lines'), self::list($o, 'rows')) as $l) {
                $codes[self::str($l, 'item')] = true;
            }
        }
        $resolved = OrdersOnlyCodes::resolve($this->db, array_map('strval', array_keys($codes)), false);
        $item = static fn (string $code): string => $resolved[$code]['sku_code'] ?? ('?' . $code);
        $diff = [];
        // expected holds per order: "line|item" => units
        $hold = [];
        foreach ($orders as $o) {
            $woo = self::int($o, 'woo_order_id');
            $hold[$woo] ??= [];
            foreach (self::list($o, 'lines') as $l) {
                $k = self::int($l, 'line_id') . '|' . $item(self::str($l, 'item'));
                $hold[$woo][$k] = ($hold[$woo][$k] ?? 0) + self::int($l, 'units');
            }
        }
        foreach ($undecided as $p) {
            $woo = self::int($p, 'woo_order_id');
            $hold[$woo] ??= [];
            foreach (self::list($p, 'rows') as $r) {
                $k = self::int($r, 'line_id') . '|' . $item(self::str($r, 'item'));
                $hold[$woo][$k] = ($hold[$woo][$k] ?? 0) + 1;
            }
        }
        // CW's allocated units of the channel, per order and (line, item)
        $have = [];
        $held = 0;
        foreach ($this->db->all("SELECT u.unit_id, s.code FROM reservation_unit u LEFT JOIN sku s ON s.id = u.sku_id WHERE u.channel_id = ? AND u.state = 'allocated' "
            . 'ORDER BY u.unit_id', [$ch['id']]) as $u) {
            $held++;
            if (preg_match(self::UNIT_FORM, (string) $u['unit_id'], $m) !== 1) {
                $diff[] = "unit {$u['unit_id']} is allocated but is not in the form W<order>.<line>.<n>";
                continue;
            }
            $k = $m[2] . '|' . (string) ($u['code'] ?? '?');
            $have[(int) $m[1]][$k] = ($have[(int) $m[1]][$k] ?? 0) + 1;
        }
        // Codex final #3: the shop's own events after the pin (never CW's times): per order its paid time and lines, per ship note its label
        // time and rows; an event at or before the pin explains nothing
        $time = static function (array $e, string $k): string {
            try {
                return Clock::db(Clock::parse($e[$k] ?? null, $k));
            } catch (CwException) {
                throw new CwException('bad_manifest', "{$k} must be a UTC time like 2026-12-04T18:30:00Z", 422);
            }
        };
        $paidAfter = [];
        foreach ($evOrders as $e) {
            $woo = self::int($e, 'woo_order_id');
            $at = $time($e, 'woo_paid_at');
            if ($pin === null || $at <= $pin) {
                continue;
            }
            $paidAfter[$woo] ??= ['at' => $at, 'units' => []];
            foreach (self::list($e, 'lines') as $l) {
                $k = self::int($l, 'line_id') . '|' . $item(self::str($l, 'item'));
                $paidAfter[$woo]['units'][$k] = ($paidAfter[$woo]['units'][$k] ?? 0) + self::int($l, 'units');
            }
        }
        $labelAfter = [];
        foreach ($evParcels as $e) {
            $note = self::str($e, 'note');
            $woo = self::int($e, 'woo_order_id');
            $at = $time($e, 'label_at');
            if ($pin === null || $at <= $pin) {
                continue;
            }
            $labelAfter[$note] ??= ['at' => $at, 'woo' => $woo, 'units' => []];
            foreach (self::list($e, 'rows') as $r) {
                $k = self::int($r, 'line_id') . '|' . $item(self::str($r, 'item'));
                $labelAfter[$note]['units'][$k] = ($labelAfter[$note]['units'][$k] ?? 0) + 1;
            }
        }
        // the still-shipped units by note; a note no manifest parcel names is explained only by its post-pin label event, unit by unit (of its
        // order, per line and item, at most the rows the event names); what it explains was still held at the pin: added back to its order
        $shippedAll = $this->shippedUnits($ch['id']);
        $byNote = [];
        foreach ($shippedAll as $su) {
            $byNote[$su['note'] ?? ''][] = $su;
        }
        ksort($byNote, SORT_STRING);
        $manifestNotes = [];
        foreach ($parcels as $p) {
            $manifestNotes[array_key_exists('note', $p) ? self::str($p, 'note') : (string) self::int($p, 'parcel_id')] = true;
        }
        $addBack = [];
        $afterParcels = [];
        foreach ($byNote as $n => $units) {
            if ($n !== '' && isset($manifestNotes[$n])) {
                continue;
            }
            $ev = $n === '' ? null : ($labelAfter[$n] ?? null);
            $left = $ev['units'] ?? [];
            $explained = [];
            $unexplained = 0;
            foreach ($units as $u) {
                $ok = $ev !== null && preg_match(self::UNIT_FORM, $u['unit_id'], $m) === 1 && (int) $m[1] === $ev['woo'];
                $k = $ok ? $m[2] . '|' . $u['code'] : null;
                if ($ok && ($left[$k] ?? 0) > 0) {
                    $left[$k]--;
                    $explained[] = $u['code'];
                    $addBack[(int) $m[1]][$k] = ($addBack[(int) $m[1]][$k] ?? 0) + 1;
                } else {
                    $unexplained++;
                }
            }
            if ($explained !== []) {
                $items = array_count_values($explained);
                ksort($items, SORT_STRING);
                $afterParcels[] = ['note' => (string) $n, 'label_at' => Clock::iso($ev['at']), 'units' => count($explained), 'items' => $items];
            }
            if ($unexplained > 0) {
                $diff[] = "CW has {$unexplained} units taken off with the note " . ($n === '' ? '(no note)' : $n) . ', which no manifest parcel or label after the pin explains';
            }
        }
        $afterOrders = [];
        foreach ($hold + array_fill_keys(array_keys($have), []) as $woo => $want) {
            $got = $have[$woo] ?? [];
            if (!isset($hold[$woo])) {
                // not in the manifest: only what its post-pin payment event names is explained; the rest is a difference
                $ev = $paidAfter[$woo] ?? null;
                $items = [];
                foreach ($got as $k => $n) {
                    $ok = min($n, $ev['units'][$k] ?? 0);
                    [$line, $code] = explode('|', (string) $k, 2);
                    if ($ok > 0) {
                        $items[$code] = ($items[$code] ?? 0) + $ok;
                    }
                    if ($n > $ok) {
                        $diff[] = "order {$woo} line {$line} item {$code}: CW holds " . ($n - $ok) . ' units the manifest does not hold and no payment after the pin explains';
                    }
                }
                if ($items !== []) {
                    ksort($items, SORT_STRING);
                    $afterOrders[] = ['woo_order_id' => (int) $woo, 'woo_paid_at' => Clock::iso($ev['at']), 'units' => array_sum($items), 'items' => $items];
                }
                continue;
            }
            foreach ($addBack[$woo] ?? [] as $k => $n) {
                $got[$k] = ($got[$k] ?? 0) + $n; // held at the pin, taken off by an explained parcel after it
            }
            foreach ($want + $got as $k => $_) {
                if (($want[$k] ?? 0) !== ($got[$k] ?? 0)) {
                    [$line, $code] = explode('|', (string) $k, 2);
                    $diff[] = "order {$woo} line {$line} item {$code}: CW holds " . ($got[$k] ?? 0) . ', the manifest ' . ($want[$k] ?? 0);
                }
            }
        }
        // sent parcels: CW's still-shipped units whose ship row carries the parcel's note
        $notes = [];
        $pre = [];
        $shipped = 0;
        foreach ($parcels as $p) {
            $pid = self::int($p, 'parcel_id');
            $woo = self::int($p, 'woo_order_id');
            $note = array_key_exists('note', $p) ? self::str($p, 'note') : (string) $pid;
            if (isset($notes[$note])) {
                throw new CwException('bad_manifest', "two parcels have the note {$note}", 422);
            }
            $notes[$note] = true;
            $want = [];
            foreach (self::list($p, 'rows') as $r) {
                $k = self::int($r, 'line_id') . '|' . $item(self::str($r, 'item'));
                $want[$k] = ($want[$k] ?? 0) + 1;
            }
            $got = [];
            foreach ($this->shipRows($ch['id'], $note) as $s) {
                if (preg_match(self::UNIT_FORM, $s['unit_id'], $m) !== 1 || (int) $m[1] !== $woo) {
                    $diff[] = "parcel {$pid}: unit {$s['unit_id']} is not a unit of order {$woo}";
                    continue;
                }
                $shipped++;
                $k = $m[2] . '|' . $s['code'];
                $got[$k] = ($got[$k] ?? 0) + 1;
                if ($s['pre_count']) {
                    $pre[] = ['parcel' => (string) $pid, 'unit_id' => $s['unit_id'], 'item' => $s['code']];
                }
            }
            foreach ($want + $got as $k => $_) {
                if (($want[$k] ?? 0) !== ($got[$k] ?? 0)) {
                    [$line, $code] = explode('|', (string) $k, 2);
                    $diff[] = "parcel {$pid} (order {$woo}) line {$line} item {$code}: CW has " . ($got[$k] ?? 0) . ' units taken off, the manifest ' . ($want[$k] ?? 0) . ' rows';
                }
            }
        }
        return ['ok' => $diff === [], 'pinned_at' => $pin === null ? null : Clock::iso($pin), 'orders' => count($orders), 'parcels' => count($parcels),
            'undecided' => count($undecided), 'units_held' => $held, 'units_shipped' => $shipped, 'differences' => array_slice($diff, 0, self::MAX_DIFFERENCES),
            'pre_count' => $pre, 'after_pin' => ['orders' => $afterOrders, 'parcels' => $afterParcels,
                'units' => array_sum(array_column($afterOrders, 'units')) + array_sum(array_column($afterParcels, 'units'))]];
    }

    /** @return array{items: list<array{item: string, allocated: int, shipped: int, pre_count_rows: int}>, allocated: int, shipped: int, pre_count_rows: int} */
    public function totals(array $ch): array
    {
        $items = [];
        foreach ($this->db->all("SELECT COALESCE(s.code, '?') AS code, SUM(u.state = 'allocated') AS a, SUM(u.state = 'shipped') AS sh FROM reservation_unit u "
            . 'LEFT JOIN sku s ON s.id = u.sku_id WHERE u.channel_id = ? GROUP BY s.code ORDER BY s.code', [$ch['id']]) as $r) {
            $items[(string) $r['code']] = ['item' => (string) $r['code'], 'allocated' => (int) $r['a'], 'shipped' => (int) $r['sh'], 'pre_count_rows' => 0];
        }
        foreach ($this->db->all("SELECT s.code, COUNT(*) AS n FROM stock_ledger l JOIN sku s ON s.id = l.sku_id WHERE l.channel_id = ? AND l.movement_type = 'ship' "
            . "AND l.bucket = 'allocated' AND l.note = 'pre_count' GROUP BY s.code", [$ch['id']]) as $r) {
            $items[(string) $r['code']] ??= ['item' => (string) $r['code'], 'allocated' => 0, 'shipped' => 0, 'pre_count_rows' => 0];
            $items[(string) $r['code']]['pre_count_rows'] = (int) $r['n'];
        }
        ksort($items, SORT_STRING);
        $list = array_values($items);
        return ['items' => $list, 'allocated' => array_sum(array_column($list, 'allocated')), 'shipped' => array_sum(array_column($list, 'shipped')),
            'pre_count_rows' => array_sum(array_column($list, 'pre_count_rows'))];
    }

    /**
     * PLAN 4.4 (HY11): the finance fingerprint the go-live kit takes before and after the CW release AND after the channel is made, and
     * compares byte for byte (sha256 of the printed JSON): every PayPal account's formsSig (or the refusal its shop list gets), the count
     * and sums of paypal_txn per (alloc_channel, alloc_dest, count_state, status) of the days [$from, $to], profit_day per channel summed
     * over [$from, $to], every delivery_party row, and the live Royal Mail allocations per (party, dest, shop). Needs no orders_only
     * channel (it runs before one exists). Days are UK days; the default window is the 60 days ending yesterday (closed days: a paid order
     * arriving during the go-live does not move it). A table missing on an older schema prints null.
     *
     * @return array<string, mixed>
     */
    public function finance(string $from, string $to): array
    {
        return FinanceFingerprint::of($this->db, $from, $to); // Codex final #1: the class the release ships (src/), one source
    }

    /**
     * A3: every still-shipped (or returned) unit of the channel with its NEWEST ship row: the item, when it was sent (effective_at), the
     * ship's note (doc_ref) and whether it was pre_count. One read (ix_stock_ledger_order per unit through the join).
     *
     * @return list<array{unit_id: string, code: string, at: ?string, note: ?string, pre_count: bool}>
     */
    private function shippedUnits(int $channelId): array
    {
        $out = [];
        foreach ($this->db->all("SELECT u.unit_id, COALESCE(s.code, '?') AS code, l.effective_at, l.doc_ref, l.note FROM reservation_unit u "
            . 'JOIN reservation r ON r.id = u.reservation_id '
            . "JOIN stock_ledger l ON l.id = (SELECT MAX(l2.id) FROM stock_ledger l2 WHERE l2.channel_id = u.channel_id AND l2.order_ref = r.order_ref AND l2.unit_id = u.unit_id "
            . "AND l2.movement_type = 'ship' AND l2.bucket = 'allocated') LEFT JOIN sku s ON s.id = u.sku_id "
            . "WHERE u.channel_id = ? AND u.state IN ('shipped', 'returned') ORDER BY u.unit_id", [$channelId]) as $r) {
            $out[] = ['unit_id' => (string) $r['unit_id'], 'code' => (string) $r['code'], 'at' => $r['effective_at'] === null ? null : (string) $r['effective_at'],
                'note' => $r['doc_ref'] === null ? null : (string) $r['doc_ref'], 'pre_count' => $r['note'] === 'pre_count'];
        }
        return $out;
    }

    /** @return list<array{unit_id: string, code: string, pre_count: bool}> the still-shipped units whose newest ship row carries $note */
    private function shipRows(int $channelId, string $note): array
    {
        $out = [];
        foreach ($this->db->all("SELECT l.unit_id, l.note, COALESCE(s.code, '?') AS code FROM stock_ledger l "
            . 'JOIN reservation_unit u ON u.channel_id = l.channel_id AND u.unit_id = l.unit_id LEFT JOIN sku s ON s.id = l.sku_id '
            . "WHERE l.doc_ref = ? AND l.channel_id = ? AND l.movement_type = 'ship' AND l.bucket = 'allocated' AND u.state IN ('shipped', 'returned') "
            . 'AND l.id = (SELECT MAX(l2.id) FROM stock_ledger l2 WHERE l2.channel_id = l.channel_id AND l2.order_ref = l.order_ref AND l2.unit_id = l.unit_id '
            . "AND l2.movement_type = 'ship' AND l2.bucket = 'allocated') ORDER BY l.unit_id", [$note, $channelId]) as $r) {
            $out[] = ['unit_id' => (string) $r['unit_id'], 'code' => (string) $r['code'], 'pre_count' => $r['note'] === 'pre_count'];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function list(array $a, string $k): array
    {
        $v = $a[$k] ?? [];
        if (!is_array($v) || !array_is_list($v)) {
            throw new CwException('bad_manifest', "{$k} must be a list", 422);
        }
        foreach ($v as $i => $x) {
            if (!is_array($x)) {
                throw new CwException('bad_manifest', "{$k}[{$i}] must be an object", 422);
            }
        }
        return $v;
    }

    private static function int(array $a, string $k): int
    {
        $v = $a[$k] ?? null;
        if (!is_int($v) || $v < 0) {
            throw new CwException('bad_manifest', "{$k} must be a whole number", 422);
        }
        return $v;
    }

    private static function str(array $a, string $k): string
    {
        $v = $a[$k] ?? null;
        if (!is_string($v) || $v === '' || strlen($v) > 64) {
            throw new CwException('bad_manifest', "{$k} must be 1-64 characters", 422);
        }
        return $v;
    }
}
