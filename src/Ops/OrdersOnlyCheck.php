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
 * units and ledger rows (the manifest check reads CW's units in ONE consistent snapshot, Snapshot::read).
 *
 *   codes()     which CW item codes could NOT be linked by a commit and why (the commit's own rule, OrdersOnlyCodes): unknown_item,
 *               own_item; and which are merged codes (linked to the kept item).
 *   manifest()  the go-live manifest (PLAN 7.3) and the shop's own events after it, against CW, independently of the connector. F2 (Codex
 *               T2-5, T1-3): BOTH directions at ONE cutoff, every unit counted per order and (line, item) and per parcel and (line, item):
 *               what the shop says CW must hold and have taken off at the cutoff (the manifest at the pin, moved by the shop's events after
 *               it up to the cutoff) against what CW holds and has taken off. CW holding or shipping fewer is a difference exactly as CW
 *               holding or shipping more; an order or a parcel the shop names that CW has nothing of is a difference; a (line, item) never
 *               hides another of the same item.
 *                 - the line is the unit id's (`W<woo id>.<line id>.<n>`, PLAN 6.4), the item the code resolved as a commit would (a merged
 *                   code: the kept item); a parcel's units are CW's still-shipped units whose newest ship row carries its note
 *                   (stock_ledger.doc_ref), each a unit of the parcel's order; a pre_count one is listed (the count review);
 *                 - an order the manifest has (held, undecided or sent at the pin): CW holds what the shop's event for it says the shop
 *                   holds at the cutoff (F3, M4: a line added or shipped after the pin is in them); with no event, its manifest units less
 *                   the rows of its parcels labelled after the pin - and when those rows are MORE than the manifest held (never "expect
 *                   -1"), a difference for a person;
 *                 - an order the manifest does not have: CW holds what the shop's event says the shop holds for it at the cutoff, when the
 *                   order was PAID AFTER THE PIN - N2 (the lead's choice a): the manifest's `seen` (every order the dry run saw at the pin,
 *                   with its status) does not have it, or has it unpaid; with no `seen` (an older manifest) only when its event's
 *                   woo_paid_at is after the pin. An order paid at the pin that the manifest does not hold: every unit of it is a difference
 *                   (Codex final #3);
 *                 - a parcel labelled after the pin (label_at; a note the manifest does not have) of an order the manifest has or one paid
 *                   after the pin: CW has taken off exactly its rows; one labelled at or before the pin that the manifest misses, or of an
 *                   order neither held at the pin nor paid after it, is a difference, and CW's units with its note too;
 *                 - a note CW has that no such parcel names: a difference.
 *               CW's own times (when a commit or a ship reached CW) explain nothing: the backfill makes them all. ok only when nothing
 *               differs. What the explained events name is listed under `after_pin` (its `items` per kept item code).
 *               Without a pin, no event counts: CW must equal the manifest.
 *               The events (the connector's --events-out: the manifest's `events`, or --events=<file> with the same shape):
 *                 {"cutoff": "<UTC ISO: the shop's reading the last reconcile sent to CW>"?,
 *                  "orders":  [{"woo_order_id": 702, "woo_paid_at": "<UTC ISO>", "lines": [{"line_id": 1, "item": "CW-000123", "units": 1}]}],
 *                  "parcels": [{"note": "wp:11", "woo_order_id": 700, "label_at": "<UTC ISO>", "rows": [{"line_id": 1, "item": "CW-000123"}]}]}
 *                  "needs_look": [{"woo_order_id": 703, "reason": "no create time"}]?}
 *               an order event's lines = what the shop HOLDS for the order at the cutoff (its free units and its undecided parcels' rows),
 *               for an order the manifest has too; its sent parcels are parcel events. L4 + F3 (M7): an event whose time is missing or no
 *               UTC time, and a row the shop sends under `needs_look`, is set aside ALONE into the output's `needs_look` (never the whole
 *               file), explains nothing and is a difference (`blocking`: the check never passes on it); an event after the cutoff is set
 *               aside and listed only. A cutoff before the pin, or a field of the wrong type, refuses the file.
 *   totals()    per item: CW's allocated units, shipped units and pre_count ship rows of the channel (PLAN 8's daily line).
 *
 * The manifest (JSON, ids and item codes only; written by the connector's dry run):
 *   {"channel": "hayativapes"?, "pinned_at": "<UTC ISO time of the dry run>"?,
 *    "orders":    [{"woo_order_id": 123, "lines": [{"line_id": 5, "item": "CW-000123", "units": 3}]}],
 *    "parcels":   [{"parcel_id": 7, "woo_order_id": 123, "note": "<the ship note>"?, "rows": [{"row_id": 70, "line_id": 5, "item": "CW-000123"}]}],
 *    "undecided": [{"parcel_id": 8, "woo_order_id": 123, "rows": [{"row_id": 80, "line_id": 5, "item": "CW-000123"}]}],
 *    "seen":      [{"woo_order_id": 124, "status": "pending", "paid": false}]?}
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
     * @return array{ok: bool, pinned_at: ?string, cutoff: ?string, orders: int, parcels: int, undecided: int, seen: ?int, units_held: int, units_shipped: int,
     *     differences: list<string>, pre_count: list<array{parcel: string, unit_id: string, item: string}>,
     *     after_pin: array{orders: list<array<string, mixed>>, parcels: list<array<string, mixed>>, units: int}, needs_look: list<array<string, mixed>>}
     */
    public function manifest(array $ch, array $manifest, ?string $pinnedAt = null, ?array $events = null): array
    {
        if (isset($manifest['channel']) && $manifest['channel'] !== $ch['code']) {
            throw new CwException('bad_manifest', 'the manifest is for channel ' . mb_substr((string) json_encode($manifest['channel']), 0, 40), 422);
        }
        $utc = static function (mixed $v, string $k): string {
            try {
                return Clock::db(Clock::parse($v, $k));
            } catch (CwException) {
                throw new CwException('bad_manifest', "{$k} must be a UTC time like 2026-12-04T18:30:00Z", 422);
            }
        };
        $pinRaw = $pinnedAt ?? ($manifest['pinned_at'] ?? null);
        $pin = $pinRaw === null ? null : $utc($pinRaw, 'pinned_at');
        $orders = self::list($manifest, 'orders');
        $parcels = self::list($manifest, 'parcels');
        $undecided = self::list($manifest, 'undecided');
        $seenGiven = array_key_exists('seen', $manifest);
        $seen = self::list($manifest, 'seen');
        $events ??= $manifest['events'] ?? [];
        if (!is_array($events) || ($events !== [] && array_is_list($events))) {
            throw new CwException('bad_manifest', 'events must be an object {cutoff, orders, parcels}', 422);
        }
        $evOrders = self::list($events, 'orders');
        $evParcels = self::list($events, 'parcels');
        $cutoff = ($events['cutoff'] ?? null) === null ? null : $utc($events['cutoff'], 'events.cutoff');
        if ($cutoff !== null && $pin !== null && $cutoff < $pin) {
            throw new CwException('bad_manifest', 'events.cutoff is before the pin', 422);
        }
        $codes = [];
        foreach ([...$orders, ...$parcels, ...$undecided, ...$evOrders, ...$evParcels] as $o) {
            foreach (array_merge(self::list($o, 'lines'), self::list($o, 'rows')) as $l) {
                $codes[self::str($l, 'item')] = true;
            }
        }
        $resolved = OrdersOnlyCodes::resolve($this->db, array_map('strval', array_keys($codes)), false);
        $item = static fn (string $code): string => $resolved[$code]['sku_code'] ?? ('?' . $code);
        $lineKey = static fn (array $l): string => self::int($l, 'line_id') . '|' . $item(self::str($l, 'item'));
        $diff = [];
        $needs = [];

        // ---- the shop at the pin (the manifest): holds per order and (line, item), sent parcels by note, every order it saw and whether paid
        $hold = [];
        $atPin = []; // the orders the manifest has (held, undecided or sent): what the shop did to them after the pin moves them from this
        foreach ($orders as $o) {
            $woo = self::int($o, 'woo_order_id');
            $atPin[$woo] = true;
            $hold[$woo] ??= [];
            foreach (self::list($o, 'lines') as $l) {
                $k = $lineKey($l);
                $hold[$woo][$k] = ($hold[$woo][$k] ?? 0) + self::int($l, 'units');
            }
        }
        foreach ($undecided as $p) {
            $woo = self::int($p, 'woo_order_id');
            $atPin[$woo] = true;
            $hold[$woo] ??= [];
            foreach (self::list($p, 'rows') as $r) {
                $k = $lineKey($r);
                $hold[$woo][$k] = ($hold[$woo][$k] ?? 0) + 1;
            }
        }
        $sent = []; // note => {pid, woo, units, after}
        foreach ($parcels as $p) {
            $pid = self::int($p, 'parcel_id');
            $woo = self::int($p, 'woo_order_id');
            $note = array_key_exists('note', $p) ? self::str($p, 'note') : (string) $pid;
            if (isset($sent[$note])) {
                throw new CwException('bad_manifest', "two parcels have the note {$note}", 422);
            }
            $atPin[$woo] = true;
            $units = [];
            foreach (self::list($p, 'rows') as $r) {
                $k = $lineKey($r);
                $units[$k] = ($units[$k] ?? 0) + 1;
            }
            $sent[$note] = ['pid' => (string) $pid, 'woo' => $woo, 'units' => $units, 'after' => false];
        }
        $seenPaid = []; // N2 (lead's choice a): every order the dry run SAW at the pin, paid or not
        foreach ($seen as $s) {
            $woo = self::int($s, 'woo_order_id');
            if (isset($seenPaid[$woo])) {
                throw new CwException('bad_manifest', "seen lists order {$woo} twice", 422);
            }
            self::str($s, 'status');
            if (!is_bool($s['paid'] ?? null)) {
                throw new CwException('bad_manifest', 'seen[].paid must be true or false', 422);
            }
            $seenPaid[$woo] = $s['paid'];
        }

        // ---- the shop's events after the pin, up to the cutoff (never CW's own times: the backfill makes them all). An event whose time is
        // missing, no time or after the cutoff is set aside ALONE into needs_look (L4: never the whole file)
        $when = static function (array $e, string $k) use ($cutoff): array {
            $v = $e[$k] ?? null;
            if ($v === null) {
                return [null, 'no time'];
            }
            try {
                $at = Clock::db(Clock::parse($v, $k));
            } catch (CwException) {
                return [null, 'not a UTC time'];
            }
            return $cutoff !== null && $at > $cutoff ? [$at, 'after the cutoff'] : [$at, null];
        };
        // F3 (M7): a row of the shop with no time (or one that is no UTC time), or one the shop itself sends as needing a look, is NEVER
        // accepted: it explains nothing, is listed, and is a difference (blocking: the check cannot pass on it); one after the cutoff is only
        // listed (CW is compared without it)
        $barred = [];
        $look = static function (string $kind, int $woo, ?string $note, string $reason, bool $blocking) use (&$needs, &$diff, &$barred): void {
            $needs[] = ['kind' => $kind, 'woo_order_id' => $woo] + ($note === null ? [] : ['note' => $note]) + ['reason' => $reason, 'blocking' => $blocking];
            if ($blocking) {
                $barred[$woo] = true;
                $diff[] = ($note === null ? "order {$woo}" : "parcel {$note} (order {$woo})") . ": needs a look ({$reason}): never accepted automatically";
            }
        };
        foreach (self::list($events, 'needs_look') as $n) {
            $look('shop', self::int($n, 'woo_order_id'), null, 'the shop: ' . self::text($n, 'reason'), true);
        }
        $newOrders = []; // woo => {at, units}: the shop's holds of an order the manifest does not have, at the cutoff
        $seenEv = [];
        foreach ($evOrders as $e) {
            $woo = self::int($e, 'woo_order_id');
            if (isset($seenEv[$woo])) {
                throw new CwException('bad_manifest', "the events list order {$woo} twice", 422);
            }
            $seenEv[$woo] = true;
            $units = [];
            foreach (self::list($e, 'lines') as $l) {
                $k = $lineKey($l);
                $units[$k] = ($units[$k] ?? 0) + self::int($l, 'units');
            }
            [$at, $why] = $when($e, 'woo_paid_at');
            if ($why !== null) {
                $look('order', $woo, null, $why, $why !== 'after the cutoff');
                continue;
            }
            if ($pin !== null) {
                $newOrders[$woo] = ['at' => $at, 'units' => $units];
            }
        }
        // N2 (a): an order the manifest does not hold is paid after the pin when the dry run did not see it, or saw it unpaid; without `seen`
        // (an older manifest) only when its own event says so. Never with no pin.
        $paidAfter = static function (int $woo) use ($pin, $atPin, $seenGiven, $seenPaid, &$newOrders, &$barred): bool {
            if ($pin === null || isset($atPin[$woo]) || isset($barred[$woo])) {
                return false;
            }
            if ($seenGiven) {
                return !($seenPaid[$woo] ?? false);
            }
            return isset($newOrders[$woo]) && $newOrders[$woo]['at'] !== null && $newOrders[$woo]['at'] > $pin;
        };
        $because = static function (int $woo) use (&$barred, $seenGiven): string {
            return isset($barred[$woo]) ? "the shop's row for it needs a look" : ($seenGiven ? 'the order was paid at the pin' : 'no payment after the pin explains');
        };
        $taken = []; // woo => (line, item) => units a label after the pin took off an order the manifest has
        $afterParcels = [];
        $seenNote = [];
        foreach ($evParcels as $e) {
            $note = self::str($e, 'note');
            $woo = self::int($e, 'woo_order_id');
            if (isset($seenNote[$note])) {
                throw new CwException('bad_manifest', "the events list the parcel {$note} twice", 422);
            }
            $seenNote[$note] = true;
            $units = [];
            foreach (self::list($e, 'rows') as $r) {
                $k = $lineKey($r);
                $units[$k] = ($units[$k] ?? 0) + 1;
            }
            [$at, $bad] = $when($e, 'label_at');
            if ($bad !== null) {
                $look('parcel', $woo, $note, $bad, $bad !== 'after the cutoff');
                continue;
            }
            if ($pin === null) {
                continue;
            }
            if (isset($sent[$note])) {
                if ($at > $pin) {
                    $diff[] = "parcel {$note}: the manifest has it as sent at the pin and the shop's events again with a label after it";
                }
                continue;
            }
            if ($at <= $pin) {
                $diff[] = "the shop's parcel {$note} (order {$woo}) has its label at " . Clock::iso($at) . ', at or before the pin, but the manifest does not have it as sent';
                continue;
            }
            if (!isset($atPin[$woo]) && !$paidAfter($woo)) {
                $diff[] = "parcel {$note} (label after the pin) is for order {$woo}, which the manifest does not hold and " . $because($woo);
                continue;
            }
            if (isset($atPin[$woo])) {
                foreach ($units as $k => $n) {
                    $taken[$woo][$k] = ($taken[$woo][$k] ?? 0) + $n;
                }
            }
            $sent[$note] = ['pid' => $note, 'woo' => $woo, 'units' => $units, 'after' => true];
            $afterParcels[] = ['note' => $note, 'label_at' => Clock::iso($at), 'units' => array_sum($units), 'items' => self::items($units)];
        }
        $afterOrders = [];
        $atCutoff = []; // F3 (M4): woo => the shop's holds at the cutoff of an order the manifest has (its event): compared as they are
        foreach ($newOrders as $woo => $e) {
            if (isset($atPin[$woo])) {
                $atCutoff[$woo] = $e['units'];
                unset($newOrders[$woo]);
                // listed under after_pin when its holds moved otherwise than by its parcels after the pin (a line added, say): the kit's
                // item sample leaves its items out
                $derived = $hold[$woo] ?? [];
                foreach ($taken[$woo] ?? [] as $k => $n) {
                    $derived[$k] = ($derived[$k] ?? 0) - $n;
                }
                $nz = static fn (array $u): array => array_filter($u, static fn (int $n): bool => $n !== 0);
                $a = $nz($e['units']);
                $b = $nz($derived);
                ksort($a, SORT_STRING);
                ksort($b, SORT_STRING);
                if ($a !== $b) {
                    $moved = []; // every item whose holds moved, with the shop's holds of it at the cutoff (0 included)
                    foreach (array_keys($a + $b) as $k) {
                        $code = explode('|', (string) $k, 2)[1];
                        $moved[$code] = ($moved[$code] ?? 0) + ($e['units'][$k] ?? 0);
                    }
                    ksort($moved, SORT_STRING);
                    $afterOrders[] = ['woo_order_id' => (int) $woo, 'woo_paid_at' => Clock::iso($e['at']), 'units' => array_sum($e['units']), 'items' => $moved,
                        'pinned' => true];
                }
            } elseif (!$paidAfter($woo)) {
                if (array_sum($e['units']) > 0) {
                    $diff[] = "order {$woo}: the shop holds " . array_sum($e['units']) . ' units for it, '
                        . ($seenGiven ? 'it was paid at the pin' : 'paid at ' . Clock::iso($e['at']) . ', at or before the pin,') . ' and the manifest does not hold it';
                }
                unset($newOrders[$woo]);
            } else {
                $afterOrders[] = ['woo_order_id' => (int) $woo, 'woo_paid_at' => Clock::iso($e['at']), 'units' => array_sum($e['units']), 'items' => self::items($e['units'])];
            }
        }

        usort($afterOrders, static fn (array $a, array $b): int => $a['woo_order_id'] <=> $b['woo_order_id']);
        usort($afterParcels, static fn (array $a, array $b): int => strcmp($a['note'], $b['note']));

        // ---- CW, read at ONE instant (a consistent snapshot): its allocated units per order and (line, item); its still-shipped units by note
        [$cwUnits, $shippedAll] = Snapshot::read($this->db, fn (Db $db): array => [
            $db->all("SELECT u.unit_id, s.code FROM reservation_unit u LEFT JOIN sku s ON s.id = u.sku_id WHERE u.channel_id = ? AND u.state = 'allocated' ORDER BY u.unit_id",
                [$ch['id']]),
            $this->shippedUnits($ch['id']),
        ]);
        $have = [];
        $held = 0;
        foreach ($cwUnits as $u) {
            $held++;
            if (preg_match(self::UNIT_FORM, (string) $u['unit_id'], $m) !== 1) {
                $diff[] = "unit {$u['unit_id']} is allocated but is not in the form W<order>.<line>.<n>";
                continue;
            }
            $k = $m[2] . '|' . (string) ($u['code'] ?? '?');
            $have[(int) $m[1]][$k] = ($have[(int) $m[1]][$k] ?? 0) + 1;
        }

        // ---- both directions, per order and (line, item), every unit counted: what the shop says CW must hold at the cutoff against what it holds
        $all = array_fill_keys(array_keys($atPin), true) + array_fill_keys(array_keys($newOrders), true) + array_fill_keys(array_keys($have), true);
        ksort($all);
        foreach (array_keys($all) as $woo) {
            $got = $have[$woo] ?? [];
            $want = isset($atPin[$woo]) ? ($atCutoff[$woo] ?? $hold[$woo] ?? []) : ($newOrders[$woo]['units'] ?? []);
            $keys = array_keys($want + $got + ($taken[$woo] ?? []) + ($hold[$woo] ?? []));
            sort($keys, SORT_STRING);
            foreach ($keys as $k) {
                [$line, $code] = explode('|', (string) $k, 2);
                $g = $got[$k] ?? 0;
                if (isset($atCutoff[$woo])) {
                    // M4: the shop's own holds at the cutoff (a line added or shipped after the pin is in them); its parcels are checked alone
                    if ($g !== ($want[$k] ?? 0)) {
                        $diff[] = "order {$woo} line {$line} item {$code}: CW holds {$g}, the shop holds " . ($want[$k] ?? 0) . ' at the cutoff';
                    }
                } elseif (isset($atPin[$woo])) {
                    $h = $hold[$woo][$k] ?? 0;
                    $t = $taken[$woo][$k] ?? 0;
                    if ($t > $h) {
                        // M4: never "expect -1": the shop sent more after the pin than the manifest held then, and its holds at the cutoff are
                        // not in the events: a person looks (the connector sends an order event for such an order)
                        $diff[] = "order {$woo} line {$line} item {$code}: the shop sent {$t} after the pin, more than the manifest's {$h}, and its holds at the "
                            . "cutoff are not in the events (CW holds {$g}): a person looks";
                    } elseif ($g !== $h - $t) {
                        $diff[] = "order {$woo} line {$line} item {$code}: CW holds {$g}, the manifest {$h}" . ($t === 0 ? '' : " less {$t} sent after the pin (= " . ($h - $t) . ')');
                    }
                } elseif ($paidAfter($woo)) {
                    if ($g !== ($want[$k] ?? 0)) {
                        $diff[] = "order {$woo} line {$line} item {$code}: CW holds {$g}, the shop holds " . ($want[$k] ?? 0) . ' after the pin';
                    }
                } elseif ($g > 0) {
                    $diff[] = "order {$woo} line {$line} item {$code}: CW holds {$g} units the manifest does not hold and " . $because((int) $woo);
                }
            }
        }
        // every sent parcel (at the pin, or labelled after it and explained): CW's still-shipped units whose newest ship row carries its note,
        // each a unit of the parcel's order, per (line, item) equal to its rows; a note CW has that no such parcel names is a difference
        $byNote = [];
        foreach ($shippedAll as $su) {
            $byNote[(string) ($su['note'] ?? '')][] = $su;
        }
        $pre = [];
        $shipped = 0;
        foreach ($sent as $note => $p) {
            $note = (string) $note;
            $name = $p['after'] ? "parcel {$note} (order {$p['woo']}, label after the pin)" : "parcel {$p['pid']} (order {$p['woo']})";
            $got = [];
            foreach ($byNote[$note] ?? [] as $s) {
                if (preg_match(self::UNIT_FORM, $s['unit_id'], $m) !== 1 || (int) $m[1] !== $p['woo']) {
                    $diff[] = ($p['after'] ? "parcel {$note}" : "parcel {$p['pid']}") . ": unit {$s['unit_id']} is not a unit of order {$p['woo']}";
                    continue;
                }
                $shipped++;
                $k = $m[2] . '|' . $s['code'];
                $got[$k] = ($got[$k] ?? 0) + 1;
                if ($s['pre_count']) {
                    $pre[] = ['parcel' => $p['pid'], 'unit_id' => $s['unit_id'], 'item' => $s['code']];
                }
            }
            $keys = array_keys($p['units'] + $got);
            sort($keys, SORT_STRING);
            foreach ($keys as $k) {
                if (($p['units'][$k] ?? 0) !== ($got[$k] ?? 0)) {
                    [$line, $code] = explode('|', (string) $k, 2);
                    $diff[] = "{$name} line {$line} item {$code}: CW has " . ($got[$k] ?? 0) . ' units taken off, the ' . ($p['after'] ? "shop's label " : 'manifest ')
                        . ($p['units'][$k] ?? 0) . ' rows';
                }
            }
        }
        ksort($byNote, SORT_STRING);
        foreach ($byNote as $n => $units) {
            if (!isset($sent[$n]) || $n === '') {
                $diff[] = 'CW has ' . count($units) . ' units taken off with the note ' . ($n === '' ? '(no note)' : $n) . ', which no manifest parcel or label after the pin explains';
            }
        }
        return ['ok' => $diff === [], 'pinned_at' => $pin === null ? null : Clock::iso($pin), 'cutoff' => $cutoff === null ? null : Clock::iso($cutoff),
            'orders' => count($orders), 'parcels' => count($parcels), 'undecided' => count($undecided), 'seen' => $seenGiven ? count($seen) : null,
            'units_held' => $held, 'units_shipped' => $shipped, 'differences' => array_slice($diff, 0, self::MAX_DIFFERENCES), 'pre_count' => $pre,
            'after_pin' => ['orders' => $afterOrders, 'parcels' => $afterParcels,
                'units' => array_sum(array_column($afterOrders, 'units')) + array_sum(array_column($afterParcels, 'units'))],
            'needs_look' => $needs];
    }

    /** @param array<string, int> $units "line|item" => n @return array<string, int> item => n (sorted) */
    private static function items(array $units): array
    {
        $items = [];
        foreach ($units as $k => $n) {
            $code = explode('|', (string) $k, 2)[1];
            $items[$code] = ($items[$code] ?? 0) + $n;
        }
        ksort($items, SORT_STRING);
        return array_filter($items, static fn (int $n): bool => $n > 0);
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
    public function finance(string $from, string $to, ?array $pins = null): array
    {
        return FinanceFingerprint::of($this->db, $from, $to, $pins); // Codex final #1: the class the release ships (src/), one source; F2: the pins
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

    private static function text(array $a, string $k): string
    {
        $v = $a[$k] ?? null;
        if (!is_string($v) || preg_match('/^[\x20-\x7e]{1,200}$/D', $v) !== 1) {
            throw new CwException('bad_manifest', "{$k} must be 1-200 printable characters", 422);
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
