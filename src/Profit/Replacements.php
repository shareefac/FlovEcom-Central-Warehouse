<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * Profit > Replacements (CW-1147 part 1; docs/decisions.md RPL3-RPL7): what replacements cost us, by the courier of the order that went wrong,
 * by reason and by who paid. Reads only; every figure is one the other Profit pages already hold, never a new rule of money.
 *
 * A replacement is an order of the days (its paid UK day, sale_order.day, as the day summaries count a re-send) that is
 *  - a re-send: parent_ref set (the shop's free clone; PR8, PR129: no money in, its cost belongs to the first order), read per shop by
 *    ix_sale_order_parent; or
 *  - an order whose snapshot sent a `replacement` object (repl_kind set; the shop's PAID kind is an ordinary office order naming the order it
 *    replaces in replacement.of), read by ix_sale_order_repl (0104).
 * A replacement with no units (every line cancelled: no re-send in the day summaries) is listed only when it cost us something (goods, an item
 * sent in place of one of its lines, postage billed, estimated or still to come); the final review C3.
 * Per replacement: its units and OUR goods cost as the profit counts a re-send's (OrderSnapshots::resendFigures: its cost and the items sent in
 * place of its lines, less the selling shop's own goods of both; the final review C2), its postage (its own carrier
 * bills: DeliveryBills::orderCost's two reads; and, while the delivery estimate is on, its parcels' estimate from THE evaluation of the page's
 * snapshot, marked), what the customer paid without VAT (our goods sold, once, less our share of the refunds kept on the order: sale_ex is
 * already net of them; and delivery charged less refunded: 0 on every re-send, PR129; the final review C1), and the net cost to us = goods
 * cost + postage - paid. The original order = parent_ref, else replacement.of; its courier from its outgoing parcels (courier()), else its
 * delivery method. The reason as sent; a replacement the shop sends as PAID with no reason: "customer paid" (RPL12); else none: "not recorded
 * yet" (only these count as having no reason); free or paid as sent,
 * else worked out (paid > 0). Every grouping adds up to the total, penny for penny.
 *
 * Call it inside ProfitDays::snapshot (the evaluation refuses to run outside one): every read sees one moment.
 */
final class Replacements
{
    /** The couriers, in the order the page shows them. */
    public const COURIERS = ['dpd', 'royal_mail', 'evri', 'parcel2go', 'in_store', 'manual', 'other', 'several', 'none', 'not_in_cw'];
    /**
     * The reasons, in the order the page shows them ("customer_paid": sent as paid with no reason, RPL12; "none": not recorded yet): every word of
     * SnapshotBody::REPLACEMENT_REASONS once, "other" after the named ones (CW-1278, RPL15: returned_undelivered sits at the END of the stored
     * list, so the page's order is written out here; ReplacementsTest holds the two lists to the same words).
     */
    public const REASONS = ['lost', 'damaged', 'faulty', 'wrong_item', 'missing', 'goodwill', 'returned_undelivered', 'other', 'customer_paid', 'none'];
    public const KINDS = SnapshotBody::REPLACEMENT_KINDS;
    /** The most rows the page lists (newest first); the files hold them all. */
    public const LIST_LIMIT = 300;
    /** A parcel's carrier word (SnapshotBody::CARRIERS) => its courier. */
    private const CARRIER = ['dpd' => 'dpd', 'dpd_local' => 'dpd', 'royal_mail' => 'royal_mail', 'evri' => 'evri', 'hermes' => 'evri', 'parcel2go' => 'parcel2go',
        'in_store' => 'in_store', 'collection' => 'in_store', 'manual' => 'manual'];
    /** A label that never went: not how the order was sent. */
    private const DEAD = ['cancelled', 'canceled', 'void', 'voided', 'error', 'failed', 'rejected'];
    /** How many refs one IN list holds. */
    private const CHUNK = 500;

    /**
     * The replacements of the days $from..$to (UK days; one shop, or all), newest first, with the total and the three groupings.
     *
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>, by_courier: array<string, array<string, mixed>>,
     *   by_reason: array<string, array<string, mixed>>, by_kind: array<string, array<string, mixed>>, no_reason: int, est_on: bool}
     */
    public static function read(Db $db, string $from, string $to, ?int $store): array
    {
        $views = new ProfitViews($db);
        $stores = array_column($views->stores(), 'name', 'id');
        $cols = 'o.channel_id, o.order_ref, o.order_no, o.day, o.paid_at, o.parent_ref, o.repl_kind, o.repl_reason, o.repl_of, o.units, o.own_units, o.cost, o.own_cost, '
            . 'o.swap_cost, o.swap_own_cost, o.swap_open, o.swap_own_open, '
            . 'o.units_no_cost, o.own_no_cost, o.sale_ex, o.own_sale_ex, o.order_refund_ex, o.own_refund_ex, o.delivery_ex, o.delivery_method';
        $found = [];
        foreach (array_keys($stores) as $ch) {
            if ($store !== null && $ch !== $store) {
                continue;
            }
            // the re-sends (ix_sale_order_parent: the shop's re-sends only, a few hundred a month)
            foreach ($db->all("SELECT {$cols} FROM sale_order o WHERE o.channel_id = ? AND o.parent_ref IS NOT NULL AND o.day BETWEEN ? AND ?", [$ch, $from, $to]) as $r) {
                $found[$ch . '|' . strtolower((string) $r['order_ref'])] = $r;
            }
        }
        // the replacements the shops say are one with no parent_ref (ix_sale_order_repl), of the shops the Profit pages show
        foreach ($db->all("SELECT {$cols} FROM sale_order o WHERE o.repl_kind IS NOT NULL AND o.parent_ref IS NULL AND o.day BETWEEN ? AND ?", [$from, $to]) as $r) {
            $ch = (int) $r['channel_id'];
            if (isset($stores[$ch]) && ($store === null || $ch === $store)) {
                $found[$ch . '|' . strtolower((string) $r['order_ref'])] = $r;
            }
        }
        $orders = array_values($found);
        usort($orders, static fn (array $a, array $b): int => [(string) $b['paid_at'], (int) $b['channel_id'], (string) $b['order_ref']]
            <=> [(string) $a['paid_at'], (int) $a['channel_id'], (string) $a['order_ref']]);

        // what each needs, read per shop in chunks: the originals, every parcel of both, the bills on the replacements, their units waiting for a cost
        $refs = [];
        $origRefs = [];
        foreach ($orders as $o) {
            $ch = (int) $o['channel_id'];
            $refs[$ch][] = (string) $o['order_ref'];
            $orig = self::original($o);
            if ($orig !== null) {
                $origRefs[$ch][] = $orig;
            }
        }
        $origRows = [];
        $parcels = [];
        $billed = [];
        $waitingLines = [];
        foreach ($refs as $ch => $list) {
            foreach (array_chunk(array_values(array_unique($origRefs[$ch] ?? [])), self::CHUNK) as $chunk) {
                foreach ($db->all('SELECT order_ref, order_no, delivery_method FROM sale_order WHERE channel_id = ? AND order_ref IN (' . self::marks($chunk) . ')',
                    [$ch, ...$chunk]) as $r) {
                    $origRows[$ch . '|' . strtolower((string) $r['order_ref'])] = $r;
                }
            }
            foreach (array_chunk(array_values(array_unique([...$list, ...($origRefs[$ch] ?? [])])), self::CHUNK) as $chunk) {
                foreach ($db->all('SELECT order_ref, parcel_ref, carrier, is_manual, status, removed_at FROM sale_parcel WHERE channel_id = ? AND order_ref IN ('
                    . self::marks($chunk) . ')',
                    [$ch, ...$chunk]) as $p) {
                    $parcels[$ch . '|' . strtolower((string) $p['order_ref'])][] = $p;
                }
            }
            foreach (array_chunk($list, self::CHUNK) as $chunk) {
                $in = self::marks($chunk);
                // DeliveryBills::orderCost's two reads, for many orders at once: the live matched and collection lines, the live pooled allocations
                foreach ($db->all("SELECT l.order_ref, SUM(l.cost) AS c FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' "
                    . "WHERE l.channel_id = ? AND l.order_ref IN ({$in}) AND l.match_state IN ('matched', 'collection') GROUP BY l.order_ref", [$ch, ...$chunk]) as $r) {
                    $billed[$ch . '|' . strtolower((string) $r['order_ref'])] = ($billed[$ch . '|' . strtolower((string) $r['order_ref'])] ?? 0) + (int) $r['c'];
                }
                foreach ($db->all("SELECT a.order_ref, SUM(a.pence) AS c FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
                    . "WHERE a.channel_id = ? AND a.order_ref IN ({$in}) AND a.dest = 'order' AND a.ended_at IS NULL GROUP BY a.order_ref", [$ch, ...$chunk]) as $r) {
                    $billed[$ch . '|' . strtolower((string) $r['order_ref'])] = ($billed[$ch . '|' . strtolower((string) $r['order_ref'])] ?? 0) + (int) $r['c'];
                }
                // our units still waiting for their cost (the cost job fixes them within minutes): the cost is not complete meanwhile
                foreach ($db->all("SELECT order_ref, COUNT(*) AS n FROM sale_line WHERE channel_id = ? AND order_ref IN ({$in}) AND cost_source IS NULL AND removed_at IS NULL "
                    . 'AND units > 0 AND restocked = 0 AND item_owner IS NULL GROUP BY order_ref', [$ch, ...$chunk]) as $r) {
                    $waitingLines[$ch . '|' . strtolower((string) $r['order_ref'])] = (int) $r['n'];
                }
            }
        }
        // the estimate of each order's parcels not billed yet, from THE evaluation of this snapshot (only while the estimate is on), and the parcels
        // it could not price
        $estOn = $views->estOn();
        $est = [];
        $noRate = [];
        if ($estOn && $orders !== []) {
            foreach (DeliveryEstimates::evaluate($db)['parcels'] as $p) {
                $k = (int) $p['ch'] . '|' . strtolower((string) $p['order_ref']);
                if (!isset($found[$k])) {
                    continue;
                }
                if (in_array($p['status'], DeliveryEstimates::ESTIMATED, true) && $p['rate'] !== null) {
                    $est[$k] = ($est[$k] ?? 0) + (int) $p['rate'];
                } elseif ($p['status'] === 'no_rate') {
                    $noRate[$k] = true;
                }
            }
        }

        $rows = [];
        foreach ($orders as $o) {
            $ch = (int) $o['channel_id'];
            $k = $ch . '|' . strtolower((string) $o['order_ref']);
            $origRef = self::original($o);
            $orig = $origRef === null ? null : ($origRows[$ch . '|' . strtolower($origRef)] ?? null);
            $own = self::outgoing($parcels[$k] ?? []);
            $b = $billed[$k] ?? 0;
            $e = $est[$k] ?? 0;
            // a parcel of a carrier whose bills CW reads, with nothing billed on the order: "not billed yet" (with the estimate on: one it could not price)
            $waiting = $estOn ? isset($noRate[$k]) : $b === 0 && array_filter($own, static fn (array $p): bool => in_array(self::carrierOf($p), ['dpd', 'royal_mail'], true))
                !== [];
            $units = (int) $o['units'] - (int) $o['own_units'];
            // our goods cost as the profit counts a re-send's (OrderSnapshots::resendFigures; the final review C2): its own cost and the items sent in
            // place of its lines (swap_cost), less the selling shop's own goods of both
            $cost = ((int) $o['cost'] + (int) $o['swap_cost']) - ((int) $o['own_cost'] + (int) $o['swap_own_cost']);
            // a replacement with no units that cost us nothing (no goods, no swap, no postage billed, estimated or still to come) is no replacement
            // here, as the day summaries count no re-send with no units (ProfitDays: resends only with units; the final review C3)
            if ((int) $o['units'] <= 0 && $cost === 0 && $b === 0 && $e === 0 && !$waiting) {
                continue;
            }
            // what the customer paid, ours, without VAT (the final review C1): sale_ex is ALREADY net of the order-level refund (OrderSnapshots::totals)
            // and own_sale_ex is before it (own_refund_ex its share): our goods sold = sale_ex - (own_sale_ex - own_refund_ex); delivery charged less
            // refunded
            $paid = (int) $o['sale_ex'] - (int) $o['own_sale_ex'] + (int) $o['own_refund_ex'] + (int) $o['delivery_ex'];
            $kindSent = $o['repl_kind'] !== null;
            $rows[] = [
                'store_id' => $ch, 'store' => (string) ($stores[$ch] ?? $ch), 'ref' => (string) $o['order_ref'], 'no' => (string) $o['order_no'], 'day' => (string) $o['day'],
                'paid_at' => (string) $o['paid_at'], 'orig_ref' => $origRef, 'orig_in_cw' => $orig !== null, 'orig_no' => $orig === null ? null : (string) $orig['order_no'],
                'orig_courier' => $origRef === null ? 'none' : ($orig === null ? 'not_in_cw' : self::courier($parcels[$ch . '|' . strtolower($origRef)] ?? [],
                    $orig['delivery_method'] === null ? null : (string) $orig['delivery_method'])),
                'own_courier' => self::courier($parcels[$k] ?? [], $o['delivery_method'] === null ? null : (string) $o['delivery_method']),
                // the reason as sent; sent as PAID with none: the customer paid for it, which is why (RPL12: the owner, 16 Dec 2026); else none
                'reason' => $o['repl_reason'] !== null ? (string) $o['repl_reason'] : ($kindSent && (string) $o['repl_kind'] === 'paid' ? 'customer_paid' : null),
                'kind' => $kindSent ? (string) $o['repl_kind'] : ($paid > 0 ? 'paid' : 'free'), 'kind_sent' => $kindSent,
                'units' => $units, 'cost' => $cost, 'billed' => $b, 'est' => $e, 'postage' => $b + $e, 'waiting' => $waiting, 'paid' => $paid,
                'net' => $cost + $b + $e - $paid,
                // (the final review C2: an item of ours sent in place of one of its lines with no known cost too, as resendFigures' open)
                'incomplete' => (int) $o['units_no_cost'] - (int) $o['own_no_cost'] > 0 || ($waitingLines[$k] ?? 0) > 0
                    || (int) $o['swap_open'] - (int) $o['swap_own_open'] > 0,
            ];
        }
        $total = self::zero();
        $groups = ['by_courier' => array_fill_keys(self::COURIERS, null), 'by_reason' => array_fill_keys(self::REASONS, null), 'by_kind' => array_fill_keys(self::KINDS, null)];
        $noReason = 0;
        foreach ($rows as $r) {
            $total = self::add($total, $r);
            foreach (['by_courier' => $r['orig_courier'], 'by_reason' => $r['reason'] ?? 'none', 'by_kind' => $r['kind']] as $g => $key) {
                $groups[$g][$key] = self::add($groups[$g][$key] ?? self::zero(), $r);
            }
            $noReason += $r['reason'] === null ? 1 : 0;
        }
        foreach ($groups as $g => $list) {
            $groups[$g] = array_filter($list, static fn (?array $f): bool => $f !== null);
        }
        return ['rows' => $rows, 'total' => $total, ...$groups, 'no_reason' => $noReason, 'est_on' => $estOn];
    }

    /**
     * The courier an order went with: its outgoing parcels' (outgoing()) carriers as couriers (carrierOf()); a hand-marked row ("Mark as dispatched":
     * carrier manual, or no carrier with the manual flag) counts only
     * when nothing else does; two couriers or more: "several". No parcel: its delivery method's name (SnapshotBody::SERVICE_NAMES); else "none".
     *
     * @param list<array<string, mixed>> $parcels its sale_parcel rows (parcel_ref, carrier, is_manual, status, removed_at)
     */
    public static function courier(array $parcels, ?string $method): string
    {
        $seen = [];
        foreach (self::outgoing($parcels) as $p) {
            $seen[self::carrierOf($p)] = true;
        }
        if (count($seen) > 1) {
            unset($seen['manual']);
        }
        if (count($seen) === 1) {
            return (string) array_key_first($seen);
        }
        if ($seen !== []) {
            return 'several';
        }
        $m = strtolower(trim((string) $method));
        return match (true) {
            str_starts_with($m, 'dpd') => 'dpd',
            str_starts_with($m, 'royal mail') => 'royal_mail',
            str_starts_with($m, 'evri') => 'evri',
            str_starts_with($m, 'in store') => 'in_store',
            default => 'none',
        };
    }

    /**
     * The parcels that went out: not removed from the order, not a return label (orl:, coming back), not a label that never went (cancelled, void,
     * failed).
     *
     * @param list<array<string, mixed>> $parcels
     * @return list<array<string, mixed>>
     */
    private static function outgoing(array $parcels): array
    {
        return array_values(array_filter($parcels, static fn (array $p): bool => $p['removed_at'] === null
            && !str_starts_with(strtolower((string) $p['parcel_ref']), 'orl:') && !in_array(strtolower((string) $p['status']), self::DEAD, true)));
    }

    /**
     * A parcel's courier: its carrier word's (CARRIER), any other word "other"; a row with no carrier and the manual flag is a hand-marked
     * dispatch, "manual" (the final review C4: as DeliveryEstimates, LabelDestinations and RoyalMailLook read sale_parcel.is_manual).
     *
     * @param array<string, mixed> $p
     */
    private static function carrierOf(array $p): string
    {
        $c = strtolower(trim((string) $p['carrier']));
        return $c === '' && (int) ($p['is_manual'] ?? 0) === 1 ? 'manual' : (self::CARRIER[$c] ?? 'other');
    }

    /** The order a replacement replaces: its parent_ref (a re-send), else what its snapshot named (replacement.of); null: not known. */
    private static function original(array $o): ?string
    {
        return $o['parent_ref'] !== null ? (string) $o['parent_ref'] : ($o['repl_of'] !== null ? (string) $o['repl_of'] : null);
    }

    /** @return array<string, mixed> */
    private static function zero(): array
    {
        return ['n' => 0, 'units' => 0, 'cost' => 0, 'postage' => 0, 'est' => 0, 'paid' => 0, 'net' => 0, 'waiting' => 0, 'incomplete' => false];
    }

    /** @param array<string, mixed> $f @param array<string, mixed> $r @return array<string, mixed> */
    private static function add(array $f, array $r): array
    {
        return ['n' => $f['n'] + 1, 'units' => $f['units'] + $r['units'], 'cost' => $f['cost'] + $r['cost'], 'postage' => $f['postage'] + $r['postage'],
            'est' => $f['est'] + $r['est'], 'paid' => $f['paid'] + $r['paid'], 'net' => $f['net'] + $r['net'], 'waiting' => $f['waiting'] + ($r['waiting'] ? 1 : 0),
            'incomplete' => $f['incomplete'] || $r['incomplete']];
    }

    /** @param list<mixed> $a */
    private static function marks(array $a): string
    {
        return implode(', ', array_fill(0, count($a), '?'));
    }
}
