<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;
use CW\Reports\ReportRefresh;

/**
 * Where a label's cost belongs (shipping plan v3 section 2; docs/decisions.md DL57, DL58). Reads only.
 *
 * On an ORDER only when ALL of these hold (else HELD, in no shop's profit, with the reason): (a) the label is a carrier_label row of THIS
 * account; (b) its tracking number is on exactly ONE CW parcel (not removed, with a label time whose UK day is at most WINDOW_BEFORE days
 * before the label's manifest day and at most WINDOW_AFTER after it: two_parcels); (c) that parcel's shop is a party the account serves on
 * that day (other_shop); (d) the parcel's carrier fits: royal_mail, or a manual label with a Royal Mail number (carrier); (e) when the label
 * carries a reference it is the parcel's order number (# and digits never is: ref_differs), and when its channel's rules name a party, that is
 * the parcel's shop (shop_differs). Never by the reference alone.
 *
 * A label on NO CW parcel goes by the account's party rules (CarrierSettings::rule; channel, then the reference's form): a party with a
 * shop in CW on that day: before CW start (the day on or before the shop's start, or the reference an order number below its first order:
 * DL10, DL30) or the shop's "not on an order" (a label made on Click & Drop's own site); a before-start rule (DL78: Electrofag's API labels
 * with 4 digits below its first CW order number, a setting): that shop's before CW start whatever the day; a party with no shop (or not yet
 * in CW on that day): its own line; no party, or a party the account does not serve that day: held (shop_unknown, not_served).
 *
 * A label whose price is already on an order stays on that order (sticky: as DPD's DL7, a cost put on an order is never moved to another).
 *
 * CW-1230 (docs/decisions.md MC9-MC11; DL57 narrowed for these two parties only): a MONEY channel (an orders_only WooCommerce shop with its money
 * switch on: Hayati Vapes, Elux Salt) writes its own reference on its labels (REF_FORMS: Hayati `#<order number>`, Elux `8` + the order number
 * zero-padded to 7 digits). (1) Check e of a label ON one of its parcels takes that form as the parcel's order number. (2) A label on NO CW parcel
 * whose party (by the account's rules) is a money channel's, served and in CW on the label's day, goes on the ORDER its reference names when
 * exactly ONE order of that shop has that number, paid, and the label's day is within [its paid UK day - REF_DAYS_BEFORE, + REF_DAYS_AFTER]; else
 * the party's rules as before. Such an allocation has no parcel (parcel_ref NULL: 0095 lets an order allocation have none) and is never pinned
 * (RoyalMailBills pins parcels only); the plan's write checks the orders a reference named again (refEvidence(): the same candidates).
 *
 * CW-1247 (docs/decisions.md MC39; 0100): a label PLACED BY HAND (a live carrier_label_placed row, written only by the one-off server tool through
 * RoyalMailBills::placeLabels) goes on the order its placement names, as a reference's does (no parcel, never pinned), whatever the rules say:
 * after a pin (sticky stays first) and before the parcels and the rules. Only while that order is in CW and its shop is a money channel; else
 * the label goes by the parcels and the rules as before (placed(): such a row is not read at all).
 */
final class LabelDestinations
{
    /** CW-1230 (MC10): a money channel's label reference form, by its code: the order number is the (part). */
    public const REF_FORMS = ['hayativapes' => '/^#([1-9][0-9]{0,9})$/D', 'eluxsalt' => '/^8([0-9]{7})$/D'];
    /** CW-1230 (MC10): the label's day may be this many days before the order's paid UK day ... */
    public const REF_DAYS_BEFORE = 1;
    /** ... and this many after it. */
    public const REF_DAYS_AFTER = 21;

    /** The reasons a label is held (a fixed list: shown on the bill's page). */
    public const HELD = ['two_parcels', 'other_shop', 'carrier', 'ref_differs', 'ref_unusable', 'shop_differs', 'shop_unknown', 'not_served'];
    /** What a plan names for an order it saw at two snapshots: no write passes with it (it is tried again). */
    public const CONFLICT = 'conflict';
    /** A Royal Mail tracking number's shape (a manual label in CW with one may be a Royal Mail label of the account: check d). */
    public const RM_TRACKING = '/^[A-Z]{2}[0-9]{9}GB$/D';

    /**
     * @param array<string, mixed> $account CarrierSettings::account()
     * @param array<int, array<string, mixed>> $labels by id: tracking_no, reference, channel_code, manifest_day
     * @param array<int, array<string, mixed>> $sticky label id => its order destination now (live allocations on an order)
     * @param array<string, string>|null $versions filled: each order a label was put on here (not sticky), "channel|lower-case ref" => the
     *   snapshot it was read at ("version|updated_at": DeliveryBills::orderVersions), so a write can tell the order changed since (DL68)
     * @param array<int, array{placement_id: int, channel_id: int, order_ref: string, snapshot_version: string, updated_at: string}> $placed
     *   CW-1247 (MC39): the labels placed by hand (placed()), each on its order after a pin, before the parcels and the rules
     * @return array<int, array{dest: string, channel_id: ?int, order_ref: ?string, parcel_ref: ?string, party_id: ?int, held_reason: ?string}>
     */
    public static function resolve(Db $db, array $account, array $labels, array $sticky, ?array &$versions = null, array $placed = []): array
    {
        $versions = [];
        $parties = CarrierSettings::parties($db, (int) $account['id']);
        $rules = CarrierSettings::rules($db, (int) $account['id']);
        $byChannel = [];
        foreach ($parties as $pid => $p) {
            if ($p['channel_id'] !== null) {
                $byChannel[$p['channel_id']] = $pid;
            }
        }
        // CW-1230 (MC9): the money channels among the parties' shops (channel id => its code), and the orders their labels' references name
        $money = self::moneyShops($db, $parties);
        $refOrders = $money === [] ? [] : self::refOrders($db, $money, $labels);
        $need = [];
        foreach ($labels as $id => $l) {
            if (!isset($sticky[$id]) && !isset($placed[$id])) {
                $need[(string) $l['tracking_no']] = true;
            }
        }
        $parcels = self::parcels($db, array_keys($need));
        $out = [];
        $first = [];
        $start = [];
        foreach ($labels as $id => $l) {
            if (isset($sticky[$id])) {
                $out[$id] = $sticky[$id];
                continue;
            }
            // CW-1247 (MC39): placed by hand on one order of a money channel (placed() read only a live placement whose order CW holds and whose
            // shop is a money channel): on that order, no parcel, never pinned; its snapshot guards the write as every order destination (DL68)
            if (isset($placed[$id])) {
                $h = $placed[$id];
                $out[$id] = ['dest' => 'order', 'channel_id' => (int) $h['channel_id'], 'order_ref' => (string) $h['order_ref'], 'parcel_ref' => null,
                    'party_id' => null, 'held_reason' => null];
                $vk = (int) $h['channel_id'] . '|' . strtolower((string) $h['order_ref']);
                $seen = $h['snapshot_version'] . '|' . $h['updated_at'];
                $versions[$vk] = isset($versions[$vk]) && $versions[$vk] !== $seen ? self::CONFLICT : $seen;
                continue;
            }
            $day = (string) ($l['manifest_day'] ?? '');
            $fits = [];
            foreach ($parcels[(string) $l['tracking_no']] ?? [] as $p) {
                $gap = $day === '' ? 0 : DeliveryBills::daysBetween((string) $p['label_day'], $day);
                if ($gap >= -DeliveryBills::WINDOW_AFTER && $gap <= DeliveryBills::WINDOW_BEFORE) {
                    $fits[strtolower($p['channel_id'] . '|' . $p['order_ref'] . '|' . $p['parcel_ref'])] = $p;
                }
            }
            // the rules as they name a party for check e of a label ON a CW parcel: a before-start rule is for a label on NO CW parcel only, it
            // never holds a label its tracking number puts on an order (the Codex check r4, D2 MEDIUM; DL80)
            $ruled = CarrierSettings::rule($rules, $l['channel_code'] ?? null, $l['reference'] ?? null, $parties, false)['party_id'] ?? null;
            if (count($fits) > 1) {
                $out[$id] = self::held('two_parcels');
                continue;
            }
            if (count($fits) === 1) {
                $p = array_values($fits)[0];
                $pid = $byChannel[(int) $p['channel_id']] ?? null;
                $ref = $l['reference'] ?? null;
                $carrier = strtolower((string) $p['carrier']);
                // CW-1230 (MC9): a money channel's own reference form names the parcel's order number (check e); a website's: as before
                $moneyNo = isset($money[(int) $p['channel_id']]) ? self::refNumber($money[(int) $p['channel_id']], $ref === null ? null : (string) $ref) : null;
                $ownRef = $moneyNo !== null && $moneyNo === DeliveryBills::orderNumber((string) $p['order_no']);
                $out[$id] = match (true) {
                    $pid === null || !self::serves($parties[$pid], $day) => self::held('other_shop'),
                    // royal_mail; or a label made by hand (carrier manual, or none given with the manual flag) with a Royal Mail number; never
                    // another carrier's parcel, manual flag or not (the Codex check r1, MEDIUM 9)
                    !($carrier === 'royal_mail' || (($carrier === 'manual' || ($carrier === '' && (int) $p['is_manual'] === 1))
                        && preg_match(self::RM_TRACKING, (string) $l['tracking_no']) === 1)) => self::held('carrier'),
                    $ref !== null && !$ownRef && (str_starts_with((string) $ref, '#') || DeliveryBills::orderNumber((string) $ref) !== DeliveryBills::orderNumber((string) $p['order_no']))
                        => self::held('ref_differs'),
                    // a reference given but unusable (kept as a flag only): never put on an order by its tracking number alone (the final review, F6)
                    !empty($l['ref_unusable']) => self::held('ref_unusable'),
                    ($l['channel_code'] ?? null) !== null && $ruled !== null && $ruled !== $pid => self::held('shop_differs'),
                    default => ['dest' => 'order', 'channel_id' => (int) $p['channel_id'], 'order_ref' => (string) $p['order_ref'], 'parcel_ref' => (string) $p['parcel_ref'],
                        'party_id' => null, 'held_reason' => null],
                };
                if ($out[$id]['dest'] === 'order') {
                    // an order seen at two snapshots in one plan (its parcels are read 500 numbers a statement, it was stored again in between)
                    // names no snapshot a write could pass with: CONFLICT (the Codex check r1, HIGH 3)
                    $vk = (int) $p['channel_id'] . '|' . strtolower((string) $p['order_ref']);
                    $seen = $p['snapshot_version'] . '|' . $p['updated_at'];
                    $versions[$vk] = isset($versions[$vk]) && $versions[$vk] !== $seen ? self::CONFLICT : $seen;
                }
                continue;
            }
            $rule = CarrierSettings::rule($rules, $l['channel_code'] ?? null, $l['reference'] ?? null, $parties);
            $ruled = $rule['party_id'] ?? null;
            if ($ruled === null) {
                $out[$id] = self::held('shop_unknown');
                continue;
            }
            if (!isset($parties[$ruled]) || !self::served($parties[$ruled], $day)) {
                $out[$id] = self::held('not_served');
                continue;
            }
            $party = $parties[$ruled];
            // CW-1230 (MC10): a money channel's party in CW on the day: the order its reference names, when exactly one fits
            if ($party['channel_id'] !== null && isset($money[(int) $party['channel_id']]) && ($party['channel_from'] === null || $day >= $party['channel_from'])) {
                $hit = self::byReference($refOrders, (int) $party['channel_id'], $money[(int) $party['channel_id']], $l['reference'] ?? null, $day);
                if ($hit !== null) {
                    $out[$id] = ['dest' => 'order', 'channel_id' => (int) $party['channel_id'], 'order_ref' => (string) $hit['order_ref'], 'parcel_ref' => null,
                        'party_id' => null, 'held_reason' => null];
                    $vk = (int) $party['channel_id'] . '|' . strtolower((string) $hit['order_ref']);
                    $seen = $hit['snapshot_version'] . '|' . $hit['updated_at'];
                    $versions[$vk] = isset($versions[$vk]) && $versions[$vk] !== $seen ? self::CONFLICT : $seen;
                    continue;
                }
            }
            if ($rule['before_first'] && $party['channel_id'] !== null) {
                // below the shop's first CW order number: its order is older than its shop in CW, whatever the label's day (DL78)
                $out[$id] = ['dest' => 'before_start', 'channel_id' => (int) $party['channel_id'], 'order_ref' => null, 'parcel_ref' => null, 'party_id' => null,
                    'held_reason' => null];
                continue;
            }
            if ($party['channel_id'] === null || ($party['channel_from'] !== null && $day < $party['channel_from'])) {
                $out[$id] = ['dest' => 'party', 'channel_id' => null, 'order_ref' => null, 'parcel_ref' => null, 'party_id' => $ruled, 'held_reason' => null];
                continue;
            }
            $ch = (int) $party['channel_id'];
            $first[$ch] ??= null;
            $start[$ch] ??= null;
            // the shop's first order and its start day read once per shop for the whole plan (M2)
            $before = DeliveryBills::beforeStart($db, $ch, $day, $l['reference'] ?? null, $first[$ch], $start[$ch]);
            $out[$id] = ['dest' => $before ? 'before_start' : 'shop', 'channel_id' => $ch, 'order_ref' => null, 'parcel_ref' => null, 'party_id' => null, 'held_reason' => null];
        }
        ksort($out);
        ksort($versions, SORT_STRING);
        return $out;
    }

    /**
     * CW-1230 (MC9): the money channels among the account's parties' shops: channel id => its code (only a code with a REF_FORMS form).
     *
     * @param array<int, array<string, mixed>> $parties CarrierSettings::parties()
     * @return array<int, string>
     */
    public static function moneyShops(Db $db, array $parties): array
    {
        $ids = array_flip(\CW\ChannelKind::moneyIds($db));
        $out = [];
        foreach ($parties as $p) {
            if ($p['channel_id'] !== null && isset($ids[(int) $p['channel_id']])) {
                $code = (string) $db->value('SELECT code FROM channel WHERE id = ?', [(int) $p['channel_id']]);
                if (isset(self::REF_FORMS[$code])) {
                    $out[(int) $p['channel_id']] = $code;
                }
            }
        }
        ksort($out);
        return $out;
    }

    /** CW-1230 (MC10): the order number a money channel's label reference names (its form, the zeros before it taken off); null: not its form. */
    public static function refNumber(string $code, ?string $ref): ?string
    {
        $re = self::REF_FORMS[$code] ?? null;
        if ($re === null || $ref === null || preg_match($re, $ref, $m) !== 1) {
            return null;
        }
        $no = ltrim($m[1], '0');
        return $no === '' ? null : $no;
    }

    /**
     * CW-1230 (MC10): the orders of the money channels whose numbers these labels' references name, read once per plan (one statement per
     * channel, by ix_sale_order_no): channel id => order number => its orders (every one of that number, paid or not).
     *
     * @param array<int, string> $money moneyShops()
     * @param array<int, array<string, mixed>> $labels
     * @return array<int, array<string, list<array{order_ref: string, day: ?string, snapshot_version: string, updated_at: string}>>>
     */
    public static function refOrders(Db $db, array $money, array $labels): array
    {
        $out = [];
        foreach ($money as $ch => $code) {
            $nos = [];
            foreach ($labels as $l) {
                $no = self::refNumber($code, isset($l['reference']) ? (string) $l['reference'] : null);
                if ($no !== null) {
                    $nos[$no] = true;
                }
            }
            $out[$ch] = [];
            foreach (array_chunk(array_map('strval', array_keys($nos)), 500) as $chunk) {
                foreach ($db->all('SELECT order_ref, order_no, day, snapshot_version, updated_at FROM sale_order WHERE order_no IN ('
                    . implode(', ', array_fill(0, count($chunk), '?')) . ') AND channel_id = ? ORDER BY order_ref', [...$chunk, $ch]) as $r) {
                    $out[$ch][(string) $r['order_no']][] = ['order_ref' => (string) $r['order_ref'], 'day' => $r['day'] === null ? null : (string) $r['day'],
                        'snapshot_version' => (string) $r['snapshot_version'], 'updated_at' => (string) $r['updated_at']];
                }
            }
        }
        return $out;
    }

    /**
     * CW-1230 (MC10): the one order a money channel's label reference names: exactly ONE order of the shop has that number, it is paid, and the
     * label's day is from REF_DAYS_BEFORE days before its paid UK day to REF_DAYS_AFTER days after it; else null (two orders of one number, none,
     * not paid, out of the window, no day: the party's rules as before).
     *
     * @param array<int, array<string, list<array<string, mixed>>>> $refOrders refOrders()
     * @return array{order_ref: string, day: ?string, snapshot_version: string, updated_at: string}|null
     */
    public static function byReference(array $refOrders, int $ch, string $code, mixed $reference, string $day): ?array
    {
        $no = self::refNumber($code, is_string($reference) ? $reference : null);
        $rows = $no === null ? [] : ($refOrders[$ch][$no] ?? []);
        if (count($rows) !== 1 || $rows[0]['day'] === null || $day === '') {
            return null;
        }
        $gap = DeliveryBills::daysBetween((string) $rows[0]['day'], $day);
        return $gap >= -self::REF_DAYS_BEFORE && $gap <= self::REF_DAYS_AFTER ? $rows[0] : null;
    }

    /**
     * CW-1230 (MC10; lesson 11): what a plan's reference matches rest on, read again by its write under its guards: for every label whose
     * reference has a money channel's form, the orders of that number ("channel|lower-case ref|paid day", sorted). Another order of that number
     * stored since, or one paid on another day, makes the plan old (made again).
     *
     * @param array<string, mixed> $account
     * @param array<int, array<string, mixed>> $labels
     * @return array<int, list<string>>
     */
    public static function refEvidence(Db $db, array $account, array $labels): array
    {
        $money = self::moneyShops($db, CarrierSettings::parties($db, (int) $account['id']));
        if ($money === []) {
            return [];
        }
        $orders = self::refOrders($db, $money, $labels);
        $out = [];
        foreach ($labels as $id => $l) {
            foreach ($money as $ch => $code) {
                $no = self::refNumber($code, isset($l['reference']) ? (string) $l['reference'] : null);
                if ($no === null) {
                    continue;
                }
                foreach ($orders[$ch][$no] ?? [] as $o) {
                    $out[(int) $id][] = $ch . '|' . strtolower($o['order_ref']) . '|' . ($o['day'] ?? '');
                }
                $out[(int) $id] ??= [];
            }
        }
        foreach ($out as &$list) {
            sort($list, SORT_STRING);
        }
        unset($list);
        ksort($out);
        return $out;
    }

    /**
     * CW-1247 (MC39; 0100): the live placements by hand of these labels whose order CW holds and whose shop is a money channel ($money: the plan's
     * one read of them; any other placement is not followed: the label goes by the parcels and the rules), with the order's snapshot ("version|
     * updated_at" parts) for the write's guard. ONE statement a plan (R8): the account's live placements (a handful), kept for these labels;
     * none at all while no money channel is on. An order that is not paid (or no longer) keeps its label as a pin does: it counts on no day.
     * A schema before 0100 has no table: nothing is placed.
     *
     * @param array<int, array<string, mixed>> $labels by id
     * @param list<int> $money \CW\ChannelKind::moneyIds()
     * @return array<int, array{placement_id: int, channel_id: int, order_ref: string, snapshot_version: string, updated_at: string}>
     */
    public static function placed(Db $db, int $accountId, array $labels, array $money): array
    {
        if ($money === [] || $labels === [] || !self::placedTable($db)) {
            return [];
        }
        $out = [];
        foreach ($db->all('SELECT h.id, h.label_id, h.channel_id, h.order_ref, o.snapshot_version, o.updated_at FROM carrier_label_placed h JOIN carrier_label l '
            . 'ON l.id = h.label_id AND l.account_id = ? JOIN sale_order o ON o.channel_id = h.channel_id AND o.order_ref = h.order_ref WHERE h.live_label IS NOT NULL '
            . 'AND h.channel_id IN (' . implode(', ', array_map('intval', $money)) . ') ORDER BY h.label_id', [$accountId]) as $r) {
            if (isset($labels[(int) $r['label_id']])) {
                $out[(int) $r['label_id']] = ['placement_id' => (int) $r['id'], 'channel_id' => (int) $r['channel_id'], 'order_ref' => (string) $r['order_ref'],
                    'snapshot_version' => (string) $r['snapshot_version'], 'updated_at' => (string) $r['updated_at']];
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * CW-1247 (MC39; lesson 11): what a plan's placements rest on, read again by its write under its guards: label id => "channel|lower-case ref"
     * (the order's snapshot is the write's own version guard). A placement added, ended or followed no more since makes the plan old.
     *
     * @param array<int, array<string, mixed>> $placed placed()
     * @return array<int, string>
     */
    public static function placedEvidence(array $placed): array
    {
        $out = [];
        foreach ($placed as $id => $h) {
            $out[(int) $id] = $h['channel_id'] . '|' . strtolower((string) $h['order_ref']);
        }
        ksort($out);
        return $out;
    }

    /** @var \WeakMap<Db, true>|null the connections whose schema was seen to have 0100's table (read once a connection: a table is never dropped) */
    private static ?\WeakMap $hasPlaced = null;

    /** Whether the schema has 0100's table (a release runs a moment before its migration: nothing is placed then). */
    private static function placedTable(Db $db): bool
    {
        self::$hasPlaced ??= new \WeakMap();
        if (isset(self::$hasPlaced[$db])) {
            return true;
        }
        if ($db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carrier_label_placed'") === null) {
            return false;
        }
        self::$hasPlaced[$db] = true;
        return true;
    }

    /**
     * The CW parcels with these tracking numbers (not removed, with a label time), with their order's number.
     *
     * @param list<string> $tracking
     * @return array<string, list<array<string, mixed>>>
     */
    public static function parcels(Db $db, array $tracking): array
    {
        $out = [];
        foreach (array_chunk(array_map('strval', $tracking), 500) as $chunk) {
            foreach ($db->all('SELECT p.channel_id, p.order_ref, p.parcel_ref, p.tracking_no, p.carrier, p.is_manual, p.label_at, o.order_no, o.snapshot_version, '
                . 'o.updated_at FROM sale_parcel p '
                . 'JOIN sale_order o ON o.channel_id = p.channel_id AND o.order_ref = p.order_ref WHERE p.tracking_no IN (' . implode(', ', array_fill(0, count($chunk), '?'))
                . ') AND p.removed_at IS NULL AND p.label_at IS NOT NULL', $chunk) as $p) {
                $out[strtoupper((string) $p['tracking_no'])][] = $p + ['label_day' => ReportRefresh::ukDay((string) $p['label_at'])];
            }
        }
        return $out;
    }

    /** Whether the account serves the party on the day (a FROM day on or before it). @param array<string, mixed> $party */
    private static function served(array $party, string $day): bool
    {
        foreach ($party['from'] as $from) {
            if ($day !== '' && $from <= $day) {
                return true;
            }
        }
        return false;
    }

    /** served(), and the party's shop is in CW on the day (a party that joined CW later: from its FROM day). @param array<string, mixed> $party */
    private static function serves(array $party, string $day): bool
    {
        return self::served($party, $day) && ($party['channel_from'] === null || $day >= $party['channel_from']);
    }

    /** @return array{dest: string, channel_id: null, order_ref: null, parcel_ref: null, party_id: null, held_reason: string} */
    private static function held(string $reason): array
    {
        return ['dest' => 'held', 'channel_id' => null, 'order_ref' => null, 'parcel_ref' => null, 'party_id' => null, 'held_reason' => $reason];
    }
}
