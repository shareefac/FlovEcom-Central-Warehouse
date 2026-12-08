<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;
use CW\Reports\ReportRefresh;

/**
 * The Dashboard's order cards per shop and UK day (CW-1198, 0088; docs/decisions.md OV17; the lead, 1 Dec 2026, after the year-size benchmark:
 * the cards read every order and parcel of the days, 4-16 s at 31-93 days): a sibling of profit_day, kept the same way and in the same
 * transactions, so the page reads one row per shop and day and works out nothing per order.
 *
 *  - owner_day_fact (channel, day): of the orders PAID that day that are not re-sends (the cards' definition): how many; with units left
 *    (the Orders tile's); with nothing left; refunded; the goods' and delivery refunds; discounts; goods; their re-sends, re-sent orders and
 *    the re-sends' cost; sold at a loss; with a discount; sent in part (a part parcel); in two or more parcels; and the FOLLOW-UP parcels
 *    LABELLED that UK day (every live labelled parcel of an order not a re-send after its first live labelled parcel, by label time then key);
 *    of the orders sent in part, those whose REST WAS REFUNDED (0097, OV18: restRefunded(); compared and shown only once its own backfill
 *    verified it: PART_JOB, bin/rebuild_profit_days.php --part-refunded).
 *  - owner_day_way (channel, day, gateway): the orders with units left by payment way.
 *
 * Every writer takes the facts' own lock of each store-day it writes first (lock(), owner_day_lock; the lead's D1). Kept by:
 * (1) OrderSnapshots::apply, under that lock (the paid days AND the label days of the order's parcels, before and now, and its chain's day):
 * the order's own facts now less before (ofOrder(): change()), as profit_day's orderShare(); refreshParent: a first order's re-send figures;
 * (2) ProfitDays::rebuild(channel, day): the day's rows worked out again from sale_order and sale_parcel and replaced (rebuild()), in the
 * same transaction as profit_day, so bin/rebuild_profit_days.php (the batches, the nightly --days=3) keeps both; --owner-facts rebuilds
 * these alone over the history (the go-live backfill), then marks them ready (profit_job JOB). The page shows the cards only once ready.
 * The invariant and the kit's gate compare the rows with a recomputation (differences()).
 */
final class OwnerDayFacts
{
    /** The day's figures, in owner_day_fact's column order. */
    public const FIELDS = ['paid', 'counted', 'nothing_left', 'refunded', 'goods_refund_inc', 'delivery_refund_inc', 'discount_inc', 'goods_inc', 'resends',
        'resent_orders', 'resend_cost', 'at_loss', 'with_discount', 'part_orders', 'multi_orders', 'follow_parcels', 'part_refunded'];
    /** profit_job's row that says the rows are whole (the go-live backfill done): its mark_at; null: not ready, the page says "being prepared". */
    public const JOB = 'owner_day_fact';
    /**
     * OV18 (the final review of the release, High): profit_job's row that says part_refunded is whole for every day (its backfill,
     * bin/rebuild_profit_days.php --part-refunded, verified it): mark_at; null: not yet - the page shows the one column "Orders sent in part" as
     * before and OV17 does not compare part_refunded. Its summary is the backfill's progress (from, applied_to, checked_to, verified_to) so a run
     * can stop and go on. Round 3 (the Codex re-check): the check only VERIFIES (verified_to: every day to that day checked, none differing); the
     * mark is set by --part-refunded --publish alone, once the go-live's own gates passed. Emptied by --part-refunded --unmark (the undo before its
     * switch, and every apply: the release before rebuilds rows with the column 0).
     */
    public const PART_JOB = 'owner_day_fact_part';
    /** OV18 round 3: the migration that adds part_refunded (Cli: --part-refunded --unmark alone runs while it is the only one pending and its column is there). */
    public const PART_MIGRATION = '0097_part_refunded.sql';
    /** The invariant checks this many last days of every shop (the nightly run's). */
    public const CHECK_DAYS = 3;

    /**
     * One order's facts (OrderSnapshots: as stored before, and now): its paid day's (when paid and not a re-send) and the follow-ups among its
     * parcels on their UK label days (not a re-send).
     *
     * @param array<string, mixed>|null $order a sale_order row (or the row being written)
     * @param list<array<string, mixed>> $parcels its sale_parcel rows (parcel_ref, label_at, is_partial, removed_at)
     * @param iterable<array<string, mixed>> $lines its sale_line rows (cancelled, swap_kept, removed_at: restRefunded()); a caller that passes no
     *        parcels (its parcels are not what moves) may pass none
     * @param bool|null $atLoss whether it was sold at a loss as Profit by order shows it (atLoss(): its waiting lines and its re-sends' split;
     *        null: from the row alone, no line waiting and no re-send)
     * @return array{days: array<string, array<string, int>>, ways: array<string, int>} ways keyed "day|gateway"
     */
    public static function ofOrder(?array $order, array $parcels, iterable $lines, ?bool $atLoss = null): array
    {
        $out = ['days' => [], 'ways' => []];
        // the swap release (SW4): a sub order that is only a swap is no order, as a re-send (nothing of it is a card's figure)
        if ($order === null || ($order['parent_ref'] ?? null) !== null || (int) ($order['swap_only'] ?? 0) === 1) {
            return $out;
        }
        $live = array_values(array_filter($parcels, static fn (array $p): bool => ($p['removed_at'] ?? null) === null));
        if (($order['paid_at'] ?? null) !== null && ($order['day'] ?? null) !== null) {
            $d = (string) $order['day'];
            $units = (int) $order['units'];
            // (SW4: an original whose every line was swapped still counts: its kept sale, swap_kept)
            $counts = $units > 0 || (int) ($order['swap_kept'] ?? 0) > 0;
            $f = array_fill_keys(self::FIELDS, 0);
            $f['paid'] = 1;
            $f['counted'] = $counts ? 1 : 0;
            $f['nothing_left'] = $counts ? 0 : 1;
            $f['refunded'] = (int) $order['line_refund_inc'] + (int) $order['order_refund_inc'] + (int) $order['delivery_refund_inc'] > 0 ? 1 : 0;
            $f['goods_refund_inc'] = (int) $order['line_refund_inc'] + (int) $order['order_refund_inc'];
            $f['delivery_refund_inc'] = (int) $order['delivery_refund_inc'];
            $f['discount_inc'] = (int) $order['discount_inc'];
            $f['goods_inc'] = (int) $order['goods_inc'];
            $f['resends'] = (int) $order['resends'];
            $f['resent_orders'] = (int) $order['resends'] > 0 ? 1 : 0;
            $f['resend_cost'] = (int) $order['resend_cost'];
            // sold at a loss as Profit by order shows it (ours: the selling shop's own goods apart, CW's share of a re-send; Codex 9)
            $f['at_loss'] = ($atLoss ?? ProfitViews::soldAtLoss($order, 0, 0, null)) ? 1 : 0;
            $f['with_discount'] = (int) $order['discount_inc'] > 0 ? 1 : 0;
            $f['part_orders'] = array_filter($live, static fn (array $p): bool => (int) $p['is_partial'] === 1) !== [] ? 1 : 0;
            $f['part_refunded'] = $f['part_orders'] === 1 && self::restRefunded($live, $lines) ? 1 : 0;
            $f['multi_orders'] = count($live) >= 2 ? 1 : 0;
            $out['days'][$d] = $f;
            if ($counts) {
                $out['ways'][$d . '|' . (string) $order['gateway']] = 1;
            }
        }
        foreach (array_slice(self::labelled($live), 1) as $p) {
            $ld = ReportRefresh::ukDay((string) $p['label_at']);
            $out['days'][$ld] ??= array_fill_keys(self::FIELDS, 0);
            $out['days'][$ld]['follow_parcels']++;
        }
        return $out;
    }

    /**
     * OV18 (0097; the owner, 8 Dec 2026, after the Dashboard counted Vape and Go order 1406347 as sent in part - 11 of its 12 items went, the 12th
     * was never packed and was cancelled and refunded, which staff see as "one item refunded": "then you have to fix that tab. i need those in
     * seperate coloum"): whether an order SENT IN PART had its REST REFUNDED (nothing left to send), from what CW keeps of its snapshot:
     *  - it has a live line the shop cancelled that is not a swapped one (sale_line.cancelled = 1, swap_kept = 0, removed_at NULL): Vape and Go,
     *    Electrofag and Vape Big send orders_items.ordi_iscancelled (a refunded unit is cancelled there), the Woo shops a unit taken off the order;
     *    a swapped line's replacement WAS sent (on its sub order);
     *  - and its only live parcel that sends goods (a return label, orl:, sends none) is ITSELF the part parcel: nothing went after it (the final
     *    review of the release, Medium: a whole parcel beside a part-marked return label is no part sending; part_orders counts as before).
     * Every other order sent in part is "rest to follow" (no line cancelled: the rest waits; or a later parcel took some or all of it). The shops
     * do not send which line went in which parcel, so an order with a line cancelled BEFORE packing whose missing item still waits counts as rest
     * refunded until that item's parcel is made. compute() says the same in SQL.
     *
     * @param list<array<string, mixed>> $live the order's live parcels
     * @param iterable<array<string, mixed>> $lines
     */
    private static function restRefunded(array $live, iterable $lines): bool
    {
        $out = array_values(array_filter($live, static fn (array $p): bool => stripos((string) $p['parcel_ref'], 'orl:') !== 0));
        if (count($out) !== 1 || (int) $out[0]['is_partial'] !== 1) {
            return false;
        }
        foreach ($lines as $l) {
            if ((int) ($l['cancelled'] ?? 0) === 1 && (int) ($l['swap_kept'] ?? 0) === 0 && ($l['removed_at'] ?? null) === null) {
                return true;
            }
        }
        return false;
    }

    /** Tests only: run inside backfillDay() right after its lock is taken (proves a writer of the same day waits for it). */
    public static ?\Closure $afterLock = null;

    /**
     * The facts' lock of a store's days (owner_day_lock, D1): each row made when missing and locked, in day order, inside the caller's
     * transaction. Every fact writer takes it for every day it writes, FIRST (E4: before profit_day's guard of its paid days, when it takes
     * one): a day with no trading row is locked all the same and gets no profit_day row.
     *
     * @param list<string|null> $days
     * @return list<string> the days locked, in order
     */
    public static function lock(Db $db, int $channelId, array $days): array
    {
        $days = array_values(array_unique(array_map('strval', array_filter($days, static fn (?string $d): bool => $d !== null))));
        sort($days, SORT_STRING);
        if ($days === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($days), '?'));
        $params = [];
        foreach ($days as $d) {
            array_push($params, $channelId, $d);
        }
        $db->exec('INSERT INTO owner_day_lock (channel_id, day) VALUES ' . implode(', ', array_fill(0, count($days), '(?, ?)')) . ' AS n ON DUPLICATE KEY UPDATE day = n.day', $params);
        $db->all("SELECT day FROM owner_day_lock WHERE channel_id = ? AND day IN ({$marks}) ORDER BY day FOR UPDATE", [$channelId, ...$days]);
        return $days;
    }

    /** One store-day's facts rebuilt under its lock, in a transaction of its own (the backfill: bin/rebuild_profit_days.php --owner-facts). */
    public static function backfillDay(Db $db, int $channelId, string $day): void
    {
        $db->transaction(static function (Db $db) use ($channelId, $day): void {
            self::lock($db, $channelId, [$day]);
            if (self::$afterLock !== null) {
                (self::$afterLock)();
            }
            self::rebuild($db, $channelId, $day);
        });
    }

    /**
     * The facts no longer whole (D3: the undo, before its release switch; the apply, before its invariants): the page says "being prepared".
     * The mark emptied (profit_job is never deleted from by the app login), the row kept.
     */
    public static function unmark(Db $db): void
    {
        $db->exec('UPDATE profit_job SET mark_at = NULL WHERE job = ?', [self::JOB]);
    }

    /**
     * The first day the facts hold anything (Codex 11): the earliest paid day of an order that is not a re-send, or UK label day of a live
     * labelled parcel of one (a follow-up counts on its label day, paid or not). The backfill starts there; null when there is nothing.
     */
    public static function firstDay(Db $db): ?string
    {
        $paid = $db->value('SELECT MIN(day) FROM sale_order WHERE paid_at IS NOT NULL AND parent_ref IS NULL');
        $label = $db->value('SELECT MIN(p.label_at) FROM sale_parcel p JOIN sale_order o ON o.channel_id = p.channel_id AND o.order_ref = p.order_ref '
            . 'AND o.parent_ref IS NULL WHERE p.removed_at IS NULL AND p.label_at IS NOT NULL');
        // and any day the facts already hold (a snapshot before the backfill can leave a figure on a day no order counts on now: the re-check)
        $kept = $db->value('SELECT LEAST(COALESCE((SELECT MIN(day) FROM owner_day_fact), \'9999-12-31\'), COALESCE((SELECT MIN(day) FROM owner_day_way), \'9999-12-31\'))');
        $days = array_values(array_filter([$paid === null ? null : (string) $paid, $label === null ? null : ReportRefresh::ukDay((string) $label),
            $kept === null || (string) $kept === '9999-12-31' ? null : (string) $kept]));
        return $days === [] ? null : min($days);
    }

    /**
     * @param iterable<array<string, mixed>> $lines an order's sale_line rows
     * @return array{0: int, 1: int} its lines waiting for a cost: ours, and the selling shop's own (as Profit by order's split counts them)
     */
    public static function waiting(iterable $lines): array
    {
        $n = [0, 0];
        foreach ($lines as $l) {
            if (($l['cost_source'] ?? null) === null && ($l['removed_at'] ?? null) === null && (int) ($l['units'] ?? 0) > 0 && (int) ($l['restocked'] ?? 0) === 0) {
                $n[($l['item_owner'] ?? null) === null ? 0 : 1]++;
            }
        }
        return $n;
    }

    /**
     * Whether $order was sold at a loss as Profit by order SHOWS it (ProfitViews::soldAtLoss): its lines' waiting counts and, for a first order with
     * re-sends, its re-sends' split ($rs: OrderSnapshots::resendFigures(), read here when not given).
     *
     * @param array<string, mixed>|null $order
     * @param iterable<array<string, mixed>> $lines
     * @param array<string, int|string>|null $rs
     */
    public static function atLoss(Db $db, int $channelId, ?array $order, iterable $lines, ?array $rs = null): ?bool
    {
        if ($order === null || ($order['parent_ref'] ?? null) !== null) {
            return null;
        }
        if ($rs === null && OrderSnapshots::hasChain($db, $channelId, $order)) { // (round 2, A4; the final review, 14: any re-send)
            $rs = OrderSnapshots::resendFigures($db, $channelId, (string) $order['order_ref']);
        }
        [$ours, $own] = self::waiting($lines);
        return ProfitViews::soldAtLoss($order, $ours, $own, $rs);
    }

    /** @param list<array<string, mixed>> $parcels @return list<string> the UK days the parcels were labelled on (the day guards of OrderSnapshots) */
    public static function labelDays(array $parcels): array
    {
        $out = [];
        foreach ($parcels as $p) {
            if (($p['label_at'] ?? null) !== null) {
                $out[] = ReportRefresh::ukDay((string) $p['label_at']);
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The facts of an order now less before, written (one statement per table, its rows in day order: the lock order every writer keeps),
     * inside the caller's transaction, under the days' guards.
     *
     * @param array{days: array<string, array<string, int>>, ways: array<string, int>} $old
     * @param array{days: array<string, array<string, int>>, ways: array<string, int>} $new
     */
    public static function change(Db $db, int $channelId, array $old, array $new): void
    {
        $days = [];
        foreach (array_unique([...array_keys($old['days']), ...array_keys($new['days'])]) as $d) {
            $delta = [];
            $any = false;
            foreach (self::FIELDS as $f) {
                $delta[$f] = ($new['days'][$d][$f] ?? 0) - ($old['days'][$d][$f] ?? 0);
                $any = $any || $delta[$f] !== 0;
            }
            if ($any) {
                $days[(string) $d] = $delta;
            }
        }
        ksort($days, SORT_STRING);
        if ($days !== []) {
            $params = [];
            foreach ($days as $d => $delta) {
                array_push($params, $channelId, $d, ...array_values($delta));
            }
            $db->exec('INSERT INTO owner_day_fact (channel_id, day, ' . implode(', ', self::FIELDS) . ') VALUES '
                . implode(', ', array_fill(0, count($days), '(?, ?, ' . implode(', ', array_fill(0, count(self::FIELDS), '?')) . ')'))
                . ' AS n ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "{$c} = owner_day_fact.{$c} + n.{$c}", self::FIELDS)), $params);
        }
        $ways = [];
        foreach (array_unique([...array_keys($old['ways']), ...array_keys($new['ways'])]) as $k) {
            $n = ($new['ways'][$k] ?? 0) - ($old['ways'][$k] ?? 0);
            if ($n !== 0) {
                $ways[(string) $k] = $n;
            }
        }
        ksort($ways, SORT_STRING);
        if ($ways !== []) {
            $params = [];
            foreach ($ways as $k => $n) {
                [$d, $g] = explode('|', $k, 2);
                array_push($params, $channelId, $d, $g, $n);
            }
            $db->exec('INSERT INTO owner_day_way (channel_id, day, gateway, orders) VALUES ' . implode(', ', array_fill(0, count($ways), '(?, ?, ?, ?)'))
                . ' AS n ON DUPLICATE KEY UPDATE orders = owner_day_way.orders + n.orders', $params);
        }
    }

    /**
     * A shop's day worked out from sale_order and sale_parcel (nothing written): its paid orders' figures, its follow-ups by label day and its
     * payment ways.
     *
     * @return array{day: array<string, int>, ways: array<string, int>}
     */
    public static function compute(Db $db, int $channelId, string $day): array
    {
        // (the swap release, SW4: a swap-only sub order is none of these; an original whose every line was swapped counts by its kept sale)
        $r = $db->one('SELECT COUNT(*) AS paid, COALESCE(SUM(units > 0 OR swap_kept > 0), 0) AS counted, COALESCE(SUM(units = 0 AND swap_kept = 0), 0) AS nothing_left, '
            . 'COALESCE(SUM(line_refund_inc + order_refund_inc + delivery_refund_inc > 0), 0) AS refunded, COALESCE(SUM(line_refund_inc + order_refund_inc), 0) AS goods_refund_inc, '
            . 'COALESCE(SUM(delivery_refund_inc), 0) AS delivery_refund_inc, COALESCE(SUM(discount_inc), 0) AS discount_inc, COALESCE(SUM(goods_inc), 0) AS goods_inc, '
            . 'COALESCE(SUM(resends), 0) AS resends, COALESCE(SUM(resends > 0), 0) AS resent_orders, COALESCE(SUM(resend_cost), 0) AS resend_cost, '
            . 'COALESCE(SUM(discount_inc > 0), 0) AS with_discount '
            . 'FROM sale_order o WHERE o.day = ? AND o.channel_id = ? AND o.paid_at IS NOT NULL AND o.parent_ref IS NULL AND o.swap_only = 0', [$day, $channelId]) ?? [];
        $f = array_fill_keys(self::FIELDS, 0);
        foreach ($r as $k => $v) {
            $f[$k] = (int) $v;
        }
        // sold at a loss: Profit by order's own rule, order by order (its lines waiting, ours and the shop's own; a first order's re-sends split)
        $wait = static fn (string $owner): string => '(SELECT COUNT(*) FROM sale_line l WHERE l.channel_id = o.channel_id AND l.order_ref = o.order_ref AND l.cost_source IS NULL '
            . "AND l.removed_at IS NULL AND l.units > 0 AND l.restocked = 0 AND l.item_owner IS {$owner})";
        // (the final review, 14: a first order with ANY re-send reads its chain: hasChain()'s rule in SQL)
        foreach ($db->all('SELECT o.*, ' . $wait('NULL') . ' AS w_ours, ' . $wait('NOT NULL') . ' AS w_own, '
            . 'EXISTS (SELECT 1 FROM sale_order c WHERE c.channel_id = o.channel_id AND c.parent_ref = o.order_ref) AS has_children FROM sale_order o '
            . 'WHERE o.day = ? AND o.channel_id = ? AND o.paid_at IS NOT NULL AND o.parent_ref IS NULL AND o.swap_only = 0 AND (o.units > 0 OR o.swap_kept > 0)',
            [$day, $channelId]) as $o) {
            $rs = (int) $o['resends'] > 0 || (int) $o['resend_cost'] !== 0 || (int) $o['has_children'] === 1
                ? OrderSnapshots::resendFigures($db, $channelId, (string) $o['order_ref']) : null;
            $f['at_loss'] += ProfitViews::soldAtLoss($o, (int) $o['w_ours'], (int) $o['w_own'], $rs) ? 1 : 0;
        }
        // (OV18, 0097: of the part orders, the rest refunded: restRefunded()'s rule; a return label orl: sends no goods, and the one parcel that
        // sends goods is itself the part parcel)
        $pm = $db->one('SELECT COALESCE(SUM(n >= 2), 0) AS multi, COALESCE(SUM(part = 1), 0) AS part, COALESCE(SUM(part = 1 AND sending = 1 AND sending_part = 1 '
            . 'AND EXISTS (SELECT 1 FROM sale_line l WHERE l.channel_id = x.channel_id AND l.order_ref = x.order_ref AND l.cancelled = 1 AND l.swap_kept = 0 '
            . 'AND l.removed_at IS NULL)), 0) AS part_refunded FROM (SELECT o.channel_id, o.order_ref, COUNT(*) AS n, MAX(p.is_partial) AS part, '
            . 'SUM(p.parcel_ref NOT LIKE \'orl:%\') AS sending, SUM(p.parcel_ref NOT LIKE \'orl:%\' AND p.is_partial = 1) AS sending_part '
            . 'FROM sale_order o JOIN sale_parcel p ON p.channel_id = o.channel_id AND p.order_ref = o.order_ref AND p.removed_at IS NULL '
            . 'WHERE o.day = ? AND o.channel_id = ? AND o.paid_at IS NOT NULL AND o.parent_ref IS NULL AND o.swap_only = 0 GROUP BY o.channel_id, o.order_ref '
            . 'HAVING COUNT(*) >= 2 OR MAX(p.is_partial) = 1) x',
            [$day, $channelId]) ?? [];
        $f['multi_orders'] = (int) ($pm['multi'] ?? 0);
        $f['part_orders'] = (int) ($pm['part'] ?? 0);
        $f['part_refunded'] = (int) ($pm['part_refunded'] ?? 0);
        [$lo, $hi] = ReportRefresh::bounds($day);
        $f['follow_parcels'] = (int) $db->value('SELECT COUNT(*) FROM sale_parcel p FORCE INDEX (ix_sale_parcel_label) JOIN sale_order o ON o.channel_id = p.channel_id '
            . 'AND o.order_ref = p.order_ref AND o.parent_ref IS NULL AND o.swap_only = 0 WHERE p.channel_id = ? AND p.label_at >= ? AND p.label_at < ? AND p.removed_at IS NULL '
            . 'AND EXISTS (SELECT 1 FROM sale_parcel q WHERE q.channel_id = p.channel_id AND q.order_ref = p.order_ref AND q.removed_at IS NULL AND q.label_at IS NOT NULL '
            . 'AND (q.label_at < p.label_at OR (q.label_at = p.label_at AND q.parcel_ref < p.parcel_ref)))',
            [$channelId, \CW\Clock::db($lo), \CW\Clock::db($hi)]);
        $ways = [];
        foreach ($db->all('SELECT gateway, SUM(units > 0 OR swap_kept > 0) AS n FROM sale_order WHERE day = ? AND channel_id = ? AND paid_at IS NOT NULL '
            . 'AND parent_ref IS NULL AND swap_only = 0 GROUP BY gateway HAVING n > 0 ORDER BY gateway', [$day, $channelId]) as $w) {
            $ways[(string) $w['gateway']] = (int) $w['n'];
        }
        return ['day' => $f, 'ways' => $ways];
    }

    /** A shop's day's rows replaced with compute()'s (inside the caller's transaction, under the day's facts lock: ProfitDays::rebuild, the backfill). */
    public static function rebuild(Db $db, int $channelId, string $day): void
    {
        ['day' => $f, 'ways' => $ways] = self::compute($db, $channelId, $day);
        $db->exec('DELETE FROM owner_day_way WHERE day = ? AND channel_id = ?', [$day, $channelId]);
        $db->exec('DELETE FROM owner_day_fact WHERE day = ? AND channel_id = ?', [$day, $channelId]);
        if (array_filter($f) !== []) {
            $db->exec('INSERT INTO owner_day_fact (channel_id, day, ' . implode(', ', self::FIELDS) . ') VALUES (?, ?, ' . implode(', ', array_fill(0, count(self::FIELDS), '?')) . ')',
                [$channelId, $day, ...array_values($f)]);
        }
        if ($ways !== []) {
            $params = [];
            foreach ($ways as $g => $n) {
                array_push($params, $channelId, $day, $g, $n);
            }
            $db->exec('INSERT INTO owner_day_way (channel_id, day, gateway, orders) VALUES ' . implode(', ', array_fill(0, count($ways), '(?, ?, ?, ?)')), $params);
        }
    }

    /**
     * What a rebuild of the day would change (nothing written; the invariant and the kit's gate): each figure and way whose kept value differs
     * from the worked-out one, in one consistent snapshot. [] when the rows are exactly what the orders and parcels say.
     *
     * OV18: part_refunded is compared only once it is marked whole (partReady(), read in the same snapshot): until its backfill it is 0 on the
     * days before the release. $fields: compare only these (the backfill's --check: ['part_refunded']), no payment ways. $keptRow (OV18 round 3,
     * the check's --save): the kept row's figures as compared, read in the same snapshot (all 0 when the day has no row).
     *
     * @param list<string>|null $fields
     * @param array<string, int>|null $keptRow
     * @return list<string>
     */
    public static function differences(Db $db, int $channelId, string $day, ?array $fields = null, ?array &$keptRow = null): array
    {
        [$c, $kept, $keptWays, $fields] = ProfitDays::snapshot($db, static function (Db $db) use ($channelId, $day, $fields): array {
            $k = $db->one('SELECT ' . implode(', ', self::FIELDS) . ' FROM owner_day_fact WHERE day = ? AND channel_id = ?', [$day, $channelId]);
            $w = [];
            foreach ($db->all('SELECT gateway, orders FROM owner_day_way WHERE day = ? AND channel_id = ? ORDER BY gateway', [$day, $channelId]) as $r) {
                if ((int) $r['orders'] !== 0) {
                    $w[(string) $r['gateway']] = (int) $r['orders'];
                }
            }
            $compare = $fields ?? (self::partReady($db) === null ? array_values(array_diff(self::FIELDS, ['part_refunded'])) : self::FIELDS);
            return [self::compute($db, $channelId, $day), $k === null ? array_fill_keys(self::FIELDS, 0) : array_map('intval', $k), $fields === null ? $w : null, $compare];
        });
        $keptRow = $kept;
        $out = [];
        foreach ($fields as $f) {
            if ($kept[$f] !== $c['day'][$f]) {
                $out[] = sprintf('store %d %s: %s kept %d, worked out %d', $channelId, $day, $f, $kept[$f], $c['day'][$f]);
            }
        }
        foreach ($keptWays === null ? [] : array_unique([...array_keys($keptWays), ...array_keys($c['ways'])]) as $g) {
            if (($keptWays[$g] ?? 0) !== ($c['ways'][$g] ?? 0)) {
                $out[] = sprintf('store %d %s: way %s kept %d, worked out %d', $channelId, $day, $g, $keptWays[$g] ?? 0, $c['ways'][$g] ?? 0);
            }
        }
        return $out;
    }

    /** OV18: when part_refunded was verified whole (PART_JOB), or null: not yet. */
    public static function partReady(Db $db): ?string
    {
        $v = $db->value('SELECT mark_at FROM profit_job WHERE job = ?', [self::PART_JOB]);
        return $v === null ? null : (string) $v;
    }

    /** The page's one read of both marks (inside its snapshot): [the facts whole (ready()), part_refunded whole (partReady())]. @return array{0: ?string, 1: ?string} */
    public static function marks(Db $db): array
    {
        $m = [self::JOB => null, self::PART_JOB => null];
        foreach ($db->all('SELECT job, mark_at FROM profit_job WHERE job IN (?, ?)', [self::JOB, self::PART_JOB]) as $r) {
            $m[(string) $r['job']] = $r['mark_at'] === null ? null : (string) $r['mark_at'];
        }
        return [$m[self::JOB], $m[self::PART_JOB]];
    }

    /**
     * OV18: the part_refunded backfill's progress (PART_JOB's summary): from, applied_to, checked_to, verified_to (round 3: the UK day the check
     * reached with every day from `from` checked and none differing; --publish needs it to be today). Null each until set.
     *
     * @return array{from: ?string, applied_to: ?string, checked_to: ?string, verified_to: ?string}
     */
    public static function partProgress(Db $db): array
    {
        $j = $db->value('SELECT CAST(summary AS CHAR) FROM profit_job WHERE job = ?', [self::PART_JOB]);
        $a = is_string($j) ? json_decode($j, true) : null;
        $a = is_array($a) ? $a : [];
        $day = static fn (mixed $v): ?string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) === 1 ? $v : null;
        return ['from' => $day($a['from'] ?? null), 'applied_to' => $day($a['applied_to'] ?? null), 'checked_to' => $day($a['checked_to'] ?? null),
            'verified_to' => $day($a['verified_to'] ?? null)];
    }

    /**
     * OV18: the backfill's progress written (and the mark, when $markAt is given; else the mark emptied), under the job's lock the CLI holds.
     *
     * @param array{from: ?string, applied_to: ?string, checked_to: ?string, verified_to: ?string} $progress
     */
    public static function partRecord(Db $db, array $progress, ?string $markAt, string $now): void
    {
        $db->exec('INSERT INTO profit_job (job, mark_at, ran_at, summary) VALUES (?, ?, ?, ?) AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at, ran_at = n.ran_at, summary = n.summary',
            [self::PART_JOB, $markAt, $now, json_encode($progress, JSON_THROW_ON_ERROR)]);
    }

    /**
     * OV18 round 3: the readiness mark SET, the progress kept (bin/rebuild_profit_days.php --part-refunded --publish, under the job's lock the CLI
     * holds, once the progress is verified to today from the current first day and the go-live's gates passed). Only when not set already.
     */
    public static function partPublish(Db $db, string $now): void
    {
        $db->exec('UPDATE profit_job SET mark_at = ?, ran_at = ? WHERE job = ? AND mark_at IS NULL', [$now, $now, self::PART_JOB]);
    }

    /**
     * OV18 round 3: owner_day_fact.part_refunded is there as 0097 makes it (INT NOT NULL DEFAULT 0): with PART_MIGRATION the only pending one, an
     * install stopped after 0097 ran and before it was recorded (Cli lets --part-refunded --unmark alone run then: the undo).
     */
    public static function partColumn(Db $db): bool
    {
        return (int) $db->value("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'owner_day_fact' "
            . "AND COLUMN_NAME = 'part_refunded' AND DATA_TYPE = 'int' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT = '0'") === 1;
    }

    /** OV18: part_refunded no longer whole, the progress forgotten (the undo before its switch; every apply): the page shows the one column again. */
    public static function partUnmark(Db $db): void
    {
        $db->exec('UPDATE profit_job SET mark_at = NULL, summary = NULL WHERE job = ?', [self::PART_JOB]);
    }

    /**
     * OV18 (the final review of the release, Medium: the backfill must not delete and make again the rows): ONE store-day's part_refunded set to
     * what its orders say and NOTHING else written, under the day's facts lock in a transaction of its own. Every other figure of the row must
     * already be what the orders say (compute()): otherwise nothing is written and those figures are named (OV17's drift is not this job's to
     * repair). No row is made or deleted (a day with no row works out 0 sent in part, so 0 rest refunded).
     *
     * @return array{changed: bool, other: list<string>}
     */
    public static function backfillPart(Db $db, int $channelId, string $day): array
    {
        return $db->transaction(static function (Db $db) use ($channelId, $day): array {
            self::lock($db, $channelId, [$day]);
            $c = self::compute($db, $channelId, $day)['day'];
            $k = $db->one('SELECT ' . implode(', ', self::FIELDS) . ' FROM owner_day_fact WHERE day = ? AND channel_id = ? FOR UPDATE', [$day, $channelId]);
            $kept = $k === null ? array_fill_keys(self::FIELDS, 0) : array_map('intval', $k);
            $other = [];
            foreach (self::FIELDS as $f) {
                if ($f !== 'part_refunded' && $kept[$f] !== $c[$f]) {
                    $other[] = sprintf('%s kept %d, worked out %d', $f, $kept[$f], $c[$f]);
                }
            }
            if ($other !== [] || $kept['part_refunded'] === $c['part_refunded']) {
                return ['changed' => false, 'other' => $other];
            }
            $db->exec('UPDATE owner_day_fact SET part_refunded = ? WHERE day = ? AND channel_id = ?', [$c['part_refunded'], $day, $channelId]);
            return ['changed' => true, 'other' => []];
        });
    }

    /** When the rows were made whole (the go-live backfill), or null: not yet (the page says "being prepared"). Read inside the page's snapshot. */
    public static function ready(Db $db): ?string
    {
        $v = $db->value('SELECT mark_at FROM profit_job WHERE job = ?', [self::JOB]);
        return $v === null ? null : (string) $v;
    }

    /** The rows marked whole (bin/rebuild_profit_days.php --owner-facts --apply, after the history from the first profit day to today). */
    public static function markReady(Db $db, string $from, string $to, string $now): void
    {
        $db->exec('INSERT INTO profit_job (job, mark_at, ran_at, summary) VALUES (?, ?, ?, ?) AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at, ran_at = n.ran_at, summary = n.summary',
            [self::JOB, $now, $now, json_encode(['from' => $from, 'to' => $to], JSON_THROW_ON_ERROR)]);
    }

    /**
     * The Dashboard's order cards of the days $from..$to of the shops $ids from the rows (one read per table): the paid orders' figures added
     * up (orderFacts()' "all"), the payment ways (most first), the discounts per day, and the days of part / two-parcel orders (paid day),
     * follow-up parcels (label day) and re-sent orders (paid day).
     *
     * The orders sent in part (part) come in two (OV18): rest refunded (refunded, part_refunded) and rest to follow (to_follow, the others);
     * 'split' says whether the page shows them apart ($partReady: part_refunded verified whole, partReady()) or the one column as before.
     *
     * @param list<int> $ids
     * @return array{all: array<string, int>, ways: array<string, int>, discounts: array<string, array{inc: int, orders: int}>, resent: array<string, int>,
     *   partial: array{days: array<string, array{part: int, refunded: int, to_follow: int, multi: int, follow: int, resent: int}>,
     *   total: array{part: int, refunded: int, to_follow: int, multi: int, follow: int, resent: int}, split: bool}}
     */
    public static function read(Db $db, string $from, string $to, array $ids, bool $partReady = false): array
    {
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $keys = ['paid', 'nothing_left', 'refunded', 'goods_refund_inc', 'delivery_refund_inc', 'discount_inc', 'goods_inc', 'resends', 'resent_orders', 'resend_cost', 'at_loss'];
        $all = array_fill_keys($keys, 0);
        $discounts = [];
        $resent = [];
        $blank = ['part' => 0, 'refunded' => 0, 'to_follow' => 0, 'multi' => 0, 'follow' => 0, 'resent' => 0];
        $days = [];
        foreach ($db->all('SELECT day, ' . implode(', ', array_map(static fn (string $f): string => "SUM({$f}) AS {$f}", self::FIELDS))
            . " FROM owner_day_fact WHERE day BETWEEN ? AND ? AND channel_id IN ({$in}) GROUP BY day ORDER BY day", [$from, $to, ...$ids]) as $r) {
            $d = (string) $r['day'];
            foreach ($keys as $k) {
                $all[$k] += (int) $r[$k];
            }
            if ((int) $r['paid'] > 0) {
                $discounts[$d] = ['inc' => (int) $r['discount_inc'], 'orders' => (int) $r['with_discount']];
            }
            if ((int) $r['resent_orders'] > 0) {
                $resent[$d] = (int) $r['resent_orders'];
            }
            $p = ['part' => (int) $r['part_orders'], 'refunded' => (int) $r['part_refunded'], 'to_follow' => (int) $r['part_orders'] - (int) $r['part_refunded'],
                'multi' => (int) $r['multi_orders'], 'follow' => (int) $r['follow_parcels'], 'resent' => (int) $r['resent_orders']];
            if (array_filter($p) !== []) {
                $days[$d] = $p;
            }
        }
        $total = $blank;
        foreach ($days as $p) {
            foreach ($blank as $k => $_) {
                $total[$k] += $p[$k];
            }
        }
        $ways = [];
        foreach ($db->all("SELECT gateway, SUM(orders) AS n FROM owner_day_way WHERE day BETWEEN ? AND ? AND channel_id IN ({$in}) GROUP BY gateway", [$from, $to, ...$ids]) as $w) {
            if ((int) $w['n'] > 0) {
                $ways[(string) $w['gateway']] = (int) $w['n'];
            }
        }
        // the most used way first, then by name (as the cards always had it)
        uksort($ways, static fn (string $a, string $b): int => [$ways[$b], $a] <=> [$ways[$a], $b]);
        return ['all' => $all, 'ways' => $ways, 'discounts' => $discounts, 'resent' => $resent, 'partial' => ['days' => $days, 'total' => $total, 'split' => $partReady]];
    }

    /**
     * The invariant (OV17): once the rows are whole, the last CHECK_DAYS days of every shop are what their orders and parcels say.
     *
     * @return list<string>
     */
    public static function invariants(Db $db, string $today): array
    {
        if ((int) $db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'owner_day_fact'") === 0
            || self::ready($db) === null) {
            return [];
        }
        $out = [];
        foreach ($db->column('SELECT id FROM channel ORDER BY id') as $ch) {
            for ($i = 0; $i < self::CHECK_DAYS; $i++) {
                $d = (new \DateTimeImmutable($today))->modify("-{$i} days")->format('Y-m-d');
                foreach (self::differences($db, (int) $ch, $d) as $x) {
                    $out[] = 'OV17 ' . $x;
                }
            }
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $live @return list<array<string, mixed>> the labelled parcels in label order (then key, without case as the table compares) */
    private static function labelled(array $live): array
    {
        $l = array_values(array_filter($live, static fn (array $p): bool => ($p['label_at'] ?? null) !== null));
        usort($l, static fn (array $a, array $b): int => [\CW\Clock::fromDb((string) $a['label_at'])->format('Y-m-d H:i:s.u'), strtolower((string) $a['parcel_ref'])]
            <=> [\CW\Clock::fromDb((string) $b['label_at'])->format('Y-m-d H:i:s.u'), strtolower((string) $b['parcel_ref'])]);
        return $l;
    }
}
