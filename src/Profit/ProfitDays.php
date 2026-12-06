<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * The day summaries of the Profit screens (profit_day per store and UK day; profit_item_day per store, day and item; docs/decisions.md
 * PR22). What an order counts for is orderShare(), the ONE definition both ways use:
 *
 *  change()   the snapshot path: adds what an order counts now and takes away what it counted before, in the same transaction, row by
 *             row in key order (an increment: two orders of the same day never overwrite each other);
 *  rebuild()  the batch tools: a store's day worked out again from its sale_order and sale_line rows (the same orderShare()), its rows
 *             replaced; what change() kept must equal it (tests: ProfitSnapshotTest).
 *  guard()    THE lock of a store's day (its profit_day row, made when missing): every snapshot takes it for its day (and the day it
 *             counted on before) before it reads or writes anything of the order, and a rebuild takes it before it reads the day's orders,
 *             so a rebuild never replaces the day with figures that miss a snapshot committed meanwhile (the Codex review of 92efa82, c1).
 *
 * An order counts on the UK day it was paid (sale_order.day); an unpaid one counts nothing. `orders` counts the paid orders with at
 * least one unit that counts and no parent (`resends` the ones with one); sale_ex is the lines' (the order-level refunds apart).
 *
 * The delivery bills (0077; docs/decisions.md DL11-DL14): delivery_cost is what the live carrier bill lines on an order cost (its parcels'
 * lines and the collections on it), counted on the order's day like its goods (a re-send's on the re-send's own day); delivery_other is
 * what the live lines on no order (not matched, ambiguous) cost, on their own date in the shop the account bills. A snapshot passes the
 * order's delivery cost to orderShare() (DeliveryBills::orderCost), so an order paid or moved to another day takes it along; the bills'
 * own writes (CW\Profit\DeliveryBills) change the same two figures under the same day locks; compute() works both out from scratch.
 *
 * PayPal's money (0080; docs/decisions.md PPF7): fee_cost is the PayPal money on orders (a sale's fee on the order's paid day, passed to
 * orderShare() as PaypalFees::orderFee so it moves with the order; a refund's fee back, a chargeback's money and fees on their own day),
 * fee_other the PayPal money on no CW order on its own day; PaypalFees' writes go through the same guarded write as the bills'.
 */
final class ProfitDays
{
    public const DAY_FIELDS = ['orders', 'resends', 'units', 'sale_ex', 'order_refund_ex', 'cost', 'units_no_cost', 'delivery_ex', 'delivery_cost', 'delivery_other',
        'fee_cost', 'fee_other',
        // the swap release (0092, docs/decisions.md SW4): the swap-only sub orders of the day (not orders)
        'swaps',
        // CW-1153 (0083, docs/decisions.md VB10): the selling shop's own goods' part of units, sale_ex, order_refund_ex, cost and units_no_cost
        // (inside them: the whole figures never change; ours = whole - own)
        'own_units', 'own_sale_ex', 'own_refund_ex', 'own_cost', 'own_no_cost',
        // CW-1174 (0084, docs/decisions.md GPF4): Global Payments' card fees on the day's orders, the part of them still estimated, and an
        // invoice's charge on no order
        'gp_fee', 'gp_fee_est', 'gp_other'];
    public const ITEM_FIELDS = ['units', 'sale_ex', 'cost', 'units_no_cost', 'own_units', 'own_sale_ex', 'own_cost', 'own_no_cost'];
    /** bin/rebuild_profit_days.php --apply waits at most this long for a store-day's row held elsewhere, then names it and goes on (PR132). */
    public const REBUILD_LOCK_WAIT_SEC = 10;

    /**
     * @param array<string, mixed>|null $order a sale_order row (or the row about to be written)
     * @param array<string, array<string, mixed>> $lines its sale_line rows
     * @param int $deliveryCost what the live carrier bill lines on the order cost (DeliveryBills::orderCost), pence ex VAT
     * @param int $feeCost its PayPal sale fees (PaypalFees::orderFee, 0080: docs/decisions.md PPF7), pence: they count on its paid day
     * @param array{fee: int, est: int} $gp its Global Payments card fee and the part of it still estimated (GpFees::share, 0084: GPF4): on its paid day
     * @return array{days: array<string, array<string, int>>, items: array<string, array<string, int>>} "day" and "day|sku" => figures
     */
    public static function orderShare(?array $order, array $lines, int $deliveryCost = 0, int $feeCost = 0, array $gp = ['fee' => 0, 'est' => 0]): array
    {
        if ($order === null || $order['day'] === null) {
            return ['days' => [], 'items' => []];
        }
        $day = (string) $order['day'];
        $units = (int) $order['units'];
        $resend = $order['parent_ref'] !== null;
        $refundEx = (int) $order['order_refund_ex'];
        // The swap release (SW4): a sub order that is only a swap is no order (`swaps` instead); an original whose every line was swapped still is
        // one (its kept sale: swap_kept), with no units of its own left
        $swapOnly = (int) ($order['swap_only'] ?? 0) === 1;
        $isOrder = !$resend && !$swapOnly && ($units > 0 || (int) ($order['swap_kept'] ?? 0) > 0);
        $days = [$day => ['orders' => $isOrder ? 1 : 0, 'resends' => $resend && $units > 0 ? 1 : 0, 'units' => $units,
            'sale_ex' => (int) $order['sale_ex'] + $refundEx, 'order_refund_ex' => $refundEx, 'cost' => (int) $order['cost'],
            'units_no_cost' => (int) $order['units_no_cost'], 'delivery_ex' => (int) $order['delivery_ex'], 'delivery_cost' => $deliveryCost, 'delivery_other' => 0,
            'fee_cost' => $feeCost, 'fee_other' => 0, 'swaps' => $swapOnly && !$resend && $units > 0 ? 1 : 0,
            'own_units' => (int) ($order['own_units'] ?? 0), 'own_sale_ex' => (int) ($order['own_sale_ex'] ?? 0), 'own_refund_ex' => (int) ($order['own_refund_ex'] ?? 0),
            'own_cost' => (int) ($order['own_cost'] ?? 0), 'own_no_cost' => (int) ($order['own_no_cost'] ?? 0),
            // CW-1230 (0094, MC12): a money channel's payment fee of the order (its row: 0 on every other order) counts in the same card fee figures
            'gp_fee' => (int) $gp['fee'] + (int) ($order['pay_fee'] ?? 0), 'gp_fee_est' => (int) $gp['est'] + (int) ($order['pay_fee_est'] ?? 0), 'gp_other' => 0]];
        $items = [];
        foreach ($lines as $r) {
            if ($r['removed_at'] !== null) {
                continue;
            }
            $f = ['units' => (int) $r['units'], 'sale_ex' => (int) $r['sale_ex'], 'cost' => (int) $r['cost'], 'units_no_cost' => OrderSnapshots::unitsNoCost($r)];
            if ($f === ['units' => 0, 'sale_ex' => 0, 'cost' => 0, 'units_no_cost' => 0]) {
                continue;
            }
            // CW-1153 (VB10): a line of the shop's own goods counts in its item's own figures too
            $own = ($r['item_owner'] ?? null) !== null;
            $f += ['own_units' => $own ? $f['units'] : 0, 'own_sale_ex' => $own ? $f['sale_ex'] : 0, 'own_cost' => $own ? $f['cost'] : 0,
                'own_no_cost' => $own ? $f['units_no_cost'] : 0];
            $k = $day . '|' . (int) ($r['sku_id'] ?? 0);
            $items[$k] ??= array_fill_keys(self::ITEM_FIELDS, 0);
            foreach ($f as $field => $v) {
                $items[$k][$field] += $v;
            }
        }
        return ['days' => $days, 'items' => $items];
    }

    /**
     * Adds $new and takes away $old (orderShare()s of one order), in key order.
     *
     * @param array{days: array<string, array<string, int>>, items: array<string, array<string, int>>} $old
     * @param array{days: array<string, array<string, int>>, items: array<string, array<string, int>>} $new
     */
    public static function change(Db $db, int $channelId, array $old, array $new): void
    {
        $items = self::diff($old['items'], $new['items'], self::ITEM_FIELDS);
        $days = self::diff($old['days'], $new['days'], self::DAY_FIELDS);
        if ($items !== []) {
            $params = [];
            foreach ($items as $k => $f) {
                [$day, $sku] = explode('|', $k);
                array_push($params, $channelId, $day, (int) $sku, ...array_values($f));
            }
            $db->exec('INSERT INTO profit_item_day (channel_id, day, sku_id, ' . implode(', ', self::ITEM_FIELDS) . ') VALUES '
                . implode(', ', array_fill(0, count($items), '(?, ?, ?, ' . implode(', ', array_fill(0, count(self::ITEM_FIELDS), '?')) . ')'))
                . ' AS n ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "{$c} = profit_item_day.{$c} + n.{$c}", self::ITEM_FIELDS)),
                $params);
        }
        foreach ($days as $day => $f) {
            $db->exec('INSERT INTO profit_day (channel_id, day, ' . implode(', ', self::DAY_FIELDS) . ') VALUES (?, ?, '
                . implode(', ', array_fill(0, count(self::DAY_FIELDS), '?')) . ') AS n ON DUPLICATE KEY UPDATE '
                . implode(', ', array_map(static fn (string $c): string => "{$c} = profit_day.{$c} + n.{$c}", self::DAY_FIELDS)),
                [$channelId, $day, ...array_values($f)]);
        }
    }

    /**
     * A store's day worked out again from sale_order and sale_line, its two summaries' rows replaced (one transaction).
     *
     * @return array<string, int> the day's figures
     */
    /**
     * Locks the summary rows of a store's days (made when missing), in day order, inside the caller's transaction.
     *
     * @param list<string> $days
     */
    public static function guard(Db $db, int $channelId, array $days): void
    {
        $days = array_values(array_unique($days));
        sort($days, SORT_STRING);
        foreach ($days as $d) {
            $db->exec('INSERT INTO profit_day (channel_id, day) VALUES (?, ?) AS n ON DUPLICATE KEY UPDATE channel_id = n.channel_id', [$channelId, $d]);
        }
    }

    /**
     * A store's day's figures moved by $delta (only figures of DAY_FIELDS; the row made when missing), inside the caller's transaction, under
     * that day's guard: the card fees' writes (GpFees, 0084: GPF4), which change no order.
     *
     * @param array<string, int> $delta
     */
    public static function bump(Db $db, int $channelId, string $day, array $delta): void
    {
        $delta = array_filter($delta, static fn (int $v): bool => $v !== 0);
        if ($delta === []) {
            return;
        }
        $fields = array_keys($delta);
        if (array_diff($fields, self::DAY_FIELDS) !== []) {
            throw new \LogicException('only the day figures move');
        }
        $db->exec('INSERT INTO profit_day (channel_id, day, ' . implode(', ', $fields) . ') VALUES (?, ?, ' . implode(', ', array_fill(0, count($fields), '?'))
            . ') AS n ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(static fn (string $c): string => "{$c} = profit_day.{$c} + n.{$c}", $fields)),
            [$channelId, $day, ...array_values($delta)]);
    }

    public static function rebuild(Db $db, int $channelId, string $day): array
    {
        return $db->transaction(static function (Db $db) use ($channelId, $day): array {
            // CW-1198 (D1, E4: ONE lock order for every writer): the daily facts' lock of the day first, then its guard
            OwnerDayFacts::lock($db, $channelId, [$day]);
            self::guard($db, $channelId, [$day]);
            ['day' => $f, 'items' => $items, 'any' => $any] = self::compute($db, $channelId, $day);
            $db->exec('DELETE FROM profit_item_day WHERE day = ? AND channel_id = ?', [$day, $channelId]);
            $db->exec('DELETE FROM profit_day WHERE day = ? AND channel_id = ?', [$day, $channelId]);
            foreach (array_chunk($items, 500, true) as $chunk) {
                $params = [];
                foreach ($chunk as $sku => $g) {
                    array_push($params, $channelId, $day, (int) $sku, ...array_values($g));
                }
                $db->exec('INSERT INTO profit_item_day (channel_id, day, sku_id, ' . implode(', ', self::ITEM_FIELDS) . ') VALUES '
                    . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ' . implode(', ', array_fill(0, count(self::ITEM_FIELDS), '?')) . ')')), $params);
            }
            if ($any) {
                $db->exec('INSERT INTO profit_day (channel_id, day, ' . implode(', ', self::DAY_FIELDS) . ') VALUES (?, ?, '
                    . implode(', ', array_fill(0, count(self::DAY_FIELDS), '?')) . ')', [$channelId, $day, ...array_values($f)]);
            }
            // CW-1198 (0088, docs/decisions.md OV17): the Dashboard's daily facts of the store's day, worked out again in the same transaction, under
            // their own lock (taken first above)
            OwnerDayFacts::rebuild($db, $channelId, $day);
            return $f;
        });
    }

    /**
     * A store's day worked out from sale_order and sale_line (orderShare(), as rebuild()), nothing written.
     *
     * @return array{day: array<string, int>, items: array<int, array<string, int>>, any: bool} items by item id, in item order
     */
    public static function compute(Db $db, int $channelId, string $day): array
    {
        $orders = [];
        foreach ($db->all('SELECT * FROM sale_order WHERE day = ? AND channel_id = ?', [$day, $channelId]) as $o) {
            $orders[(string) $o['order_ref']] = ['o' => $o, 'lines' => []];
        }
        // Each line under the ref of the order it joins (the key compares without case: a line stored as ord1 of ORD1 is ORD1's, never an
        // order of its own that the day loses: the second final review of 3c31d94, a-M8, c-M7, PR132).
        foreach ($db->all('SELECT l.*, o.order_ref AS of_order FROM sale_line l JOIN sale_order o ON o.channel_id = l.channel_id AND o.order_ref = l.order_ref '
            . 'WHERE o.day = ? AND o.channel_id = ?', [$day, $channelId]) as $l) {
            $orders[(string) $l['of_order']]['lines'][strtolower((string) $l['line_id'])] = $l;
        }
        // The delivery bills' lines of the day (0077, DL11): on each paid order, and on no order dated that day.
        $delivery = DeliveryBills::dayFigures($db, $channelId, $day);
        // PayPal's money (0080, PPF7): the sale fees on each paid order, and what counts on the day itself (on orders: refunds, chargebacks,
        // fees; on no order).
        $fees = PaypalFees::dayFigures($db, $channelId, $day);
        // Global Payments' card fees (0084, GPF4): each paid order's, and an invoice's charge on no order dated that day.
        $gp = GpFees::dayFigures($db, $channelId, $day);
        $days = [];
        $items = [];
        foreach ($orders as $ref => $x) {
            if (!isset($x['o'])) {
                continue;
            }
            $s = self::orderShare($x['o'], $x['lines'], $delivery['orders'][strtolower((string) $ref)] ?? 0, $fees['orders'][strtolower((string) $ref)] ?? 0,
                $gp['orders'][strtolower((string) $ref)] ?? ['fee' => 0, 'est' => 0]);
            $days = self::add($days, $s['days'], self::DAY_FIELDS);
            $items = self::add($items, $s['items'], self::ITEM_FIELDS);
        }
        if ($delivery['other_lines'] > 0) {
            $days[$day] ??= array_fill_keys(self::DAY_FIELDS, 0);
            $days[$day]['delivery_other'] += $delivery['other'];
        }
        if ($fees['rows'] > 0) {
            $days[$day] ??= array_fill_keys(self::DAY_FIELDS, 0);
            $days[$day]['fee_cost'] += $fees['on_orders'];
            $days[$day]['fee_other'] += $fees['other'];
        }
        if ($gp['rows'] > 0) {
            $days[$day] ??= array_fill_keys(self::DAY_FIELDS, 0);
            $days[$day]['gp_other'] += $gp['other'];
        }
        $bySku = [];
        foreach ($items as $k => $f) {
            $bySku[(int) explode('|', (string) $k)[1]] = $f;
        }
        ksort($bySku);
        return ['day' => $days[$day] ?? array_fill_keys(self::DAY_FIELDS, 0), 'items' => $bySku, 'any' => isset($days[$day])];
    }

    /**
     * What a rebuild of a store's day would change, nothing written (bin/rebuild_profit_days.php without --apply: the go-live check, the
     * final review of 6d59eda, c-LOW4 / a-M8, PR104): each figure of the day and of each item whose kept value differs from the worked-out
     * one, read in one consistent snapshot. [] when the day's summaries are exactly what its orders add up to.
     *
     * @return list<string> "day: cost kept 9000, worked out 10000 (+1000)", "item 12: units kept 3, worked out 2 (-1)"
     */
    public static function differences(Db $db, int $channelId, string $day): array
    {
        $read = static function (Db $db) use ($channelId, $day): array {
            $c = self::compute($db, $channelId, $day);
            $keptDay = $db->one('SELECT ' . implode(', ', self::DAY_FIELDS) . ' FROM profit_day WHERE day = ? AND channel_id = ?', [$day, $channelId]);
            $keptItems = [];
            foreach ($db->all('SELECT sku_id, ' . implode(', ', self::ITEM_FIELDS) . ' FROM profit_item_day WHERE day = ? AND channel_id = ? ORDER BY sku_id', [$day, $channelId]) as $r) {
                $keptItems[(int) $r['sku_id']] = array_map('intval', array_intersect_key($r, array_flip(self::ITEM_FIELDS)));
            }
            return [$c, $keptDay === null ? array_fill_keys(self::DAY_FIELDS, 0) : array_map('intval', $keptDay), $keptItems, $keptDay !== null];
        };
        [$c, $keptDay, $keptItems, $keptRow] = self::snapshot($db, $read);
        $out = [];
        // A day's row kept with nothing to count (its last order moved to another day): a line of zeros on the pages that --apply takes away
        // (the Codex check of c48683e).
        if ($keptRow && !$c['any'] && array_filter($keptDay) === []) {
            $out[] = 'day: a summary row of zeros kept with no paid order on the day (--apply removes it)';
        }
        foreach (self::DAY_FIELDS as $f) {
            if ($keptDay[$f] !== $c['day'][$f]) {
                $out[] = sprintf('day: %s kept %d, worked out %d (%+d)', $f, $keptDay[$f], $c['day'][$f], $c['day'][$f] - $keptDay[$f]);
            }
        }
        $skus = array_unique([...array_keys($keptItems), ...array_keys($c['items'])]);
        sort($skus);
        foreach ($skus as $sku) {
            // An item's row kept with nothing of it sold on the day (its only sale moved to another day): a line of zeros on the lists by
            // product that --apply takes away (the Codex check of 2b718e7).
            if (isset($keptItems[$sku]) && !isset($c['items'][$sku]) && array_filter($keptItems[$sku]) === []) {
                $out[] = "item {$sku}: a row of zeros kept with no sale of it on the day (--apply removes it)";
                continue;
            }
            foreach (self::ITEM_FIELDS as $f) {
                $k = $keptItems[$sku][$f] ?? 0;
                $w = $c['items'][$sku][$f] ?? 0;
                if ($k !== $w) {
                    $out[] = sprintf('item %d: %s kept %d, worked out %d (%+d)', $sku, $f, $k, $w, $w - $k);
                }
            }
        }
        return $out;
    }

    /**
     * $fn run on one consistent snapshot of the database (CW\Ops\Snapshot: REPEATABLE READ, WITH CONSISTENT SNAPSHOT, READ ONLY): every read
     * it makes sees the same moment (the Profit screens' figures and their waiting units: the final review of 6d59eda, c-M9, PR103). Inside
     * an open transaction, or a snapshot of its own, it runs in that one.
     *
     * @template T
     * @param \Closure(Db): T $fn
     * @return T
     */
    public static function snapshot(Db $db, \Closure $fn, bool $replay = true): mixed
    {
        $id = spl_object_id($db);
        if (isset(self::$reading[$id]) || $db->inTransaction()) {
            return $fn($db);
        }
        if (!$replay) {
            // the estimate's own workers (fill, the refresh): ONE attempt; a failure is theirs to handle (the final review of 7bbd8bd1, astra
            // Medium: a failed write never made a page work the evaluation out twice)
            return self::once($db, $id, $fn);
        }
        // CW-1197 (docs/decisions.md DE3): each outermost snapshot gets its own serial, so what is worked out once per snapshot (the delivery
        // estimate: DeliveryEstimates::evaluate) is never taken from an older one on the same connection. No money logic here.
        // CW-1197 (DE18): a page whose snapshot finds no kept delivery estimate of its stamp (DeliveryEstimateMiss) has it worked out OUTSIDE the
        // snapshot, under the estimate's lock and in a snapshot of its own opened after the lock (DeliveryEstimates::fill), then its reads run
        // again whole in a new snapshot. The lock not had within the wait (another worker is working it out), or still missing after two: the
        // reads run once more WITHOUT the estimate (DeliveryEstimates::updating(): the pages say "updating"); never worked out outside the lock.
        // Once so, the rest of the request is drawn without it too (one page never mixes figures with and without it, nor waits twice).
        for ($try = 0; ; $try++) {
            try {
                return self::once($db, $id, $fn);
            } catch (DeliveryEstimateMiss) {
                if ($try >= 2 || !DeliveryEstimates::fill($db)) {
                    DeliveryEstimates::markUpdating(true);
                    return self::once($db, $id, $fn);
                }
            } catch (DeliveryEstimateUnavailable $e) {
                // the estimate's own tables failed (missing, refused, a lock or connection error): logged, the reads run once more without it
                DeliveryEstimates::unavailable($e);
                return self::once($db, $id, $fn);
            }
        }
    }

    /** One outermost snapshot (snapshot()): its own serial (DE3), REPEATABLE READ, read only. */
    private static function once(Db $db, int $id, \Closure $fn): mixed
    {
        self::$reading[$id] = ++self::$serials;
        try {
            // REPEATABLE READ for this one transaction (CW's sessions read committed: CW\Ops\Snapshot), read only, no lock taken.
            return \CW\Ops\Snapshot::read($db, $fn);
        } finally {
            unset(self::$reading[$id]);
        }
    }

    /**
     * The serial of the snapshot this connection is inside (snapshot(): one consistent REPEATABLE READ moment), null when it is in none (CW-1197,
     * DE3: the delivery estimate refuses to be worked out outside one).
     */
    public static function serial(Db $db): ?int
    {
        return self::$reading[spl_object_id($db)] ?? null;
    }

    /** @var array<int, int> the connections inside snapshot() and the serial of each one's snapshot (a snapshot asked for inside one joins it) */
    private static array $reading = [];
    /** The last serial handed out (CW-1197, DE3). */
    private static int $serials = 0;

    /**
     * new - old per key and field, the keys in order, the rows with no difference left out.
     *
     * @param array<string, array<string, int>> $old
     * @param array<string, array<string, int>> $new
     * @param list<string> $fields
     * @return array<string, array<string, int>>
     */
    private static function diff(array $old, array $new, array $fields): array
    {
        $out = [];
        $keys = array_unique([...array_map('strval', array_keys($old)), ...array_map('strval', array_keys($new))]);
        sort($keys, SORT_STRING);
        foreach ($keys as $k) {
            $row = [];
            $any = false;
            foreach ($fields as $f) {
                $row[$f] = ($new[$k][$f] ?? 0) - ($old[$k][$f] ?? 0);
                $any = $any || $row[$f] !== 0;
            }
            if ($any) {
                $out[$k] = $row;
            }
        }
        return $out;
    }

    /**
     * @param array<string, array<string, int>> $sum
     * @param array<string, array<string, int>> $add
     * @param list<string> $fields
     * @return array<string, array<string, int>>
     */
    private static function add(array $sum, array $add, array $fields): array
    {
        foreach ($add as $k => $f) {
            $sum[$k] ??= array_fill_keys($fields, 0);
            foreach ($fields as $field) {
                $sum[$k][$field] += $f[$field];
            }
        }
        return $sum;
    }
}
