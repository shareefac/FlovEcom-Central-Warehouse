<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * Each shop order's points spent and coupon codes (CW-1204, migration 0090; docs/decisions.md PC1-PC8; the owner, 1 Dec 2026: "i just need
 * points and coupon codes. those breakdown"), as its newest snapshot's `discounts` list says (connector 0.4.21; SnapshotBody PC2):
 *
 *  - write(): OrderSnapshots::apply, inside the snapshot's transaction, holding the order's guards, after its sale_order row is written: the
 *    order's rows replaced whole by a snapshot WITH a list (sale_discount: the entries added up, its day, the mark, the snapshot version the
 *    list came with; sale_discount_entry: each entry as sent). A snapshot WITHOUT one (an older connector, e.g. after its undo; a 0.4.21 that
 *    could not send the order's list whole) says nothing about points and coupons: what was sent is kept as it was (never wiped, never read as
 *    "none"), only its day and its mark follow the order as written now; the page says it came with an earlier snapshot. Only this order's
 *    writer touches these rows (its guards), so no other lock order is involved; the two foreign keys read the order's own rows, already held.
 *  - the mark (PC4): points + coupons differ from the order's discount on its lines (sale_order.discount_inc) by more than DIFF_PENCE: both
 *    kept as sent, `differs` = 1; the order's page and the Dashboard say so. Nothing is refused for it.
 *  - the day (PC5): the order's paid day when it is paid and not a re-send (owner_day_fact's definition of the discounts card), else NULL; it
 *    moves only with the order's own snapshot (only apply() changes sale_order.day / parent_ref), so it always matches the order.
 *  - ofOrder(): the order's page; read(): the Dashboard's discounts card (per day: points and coupons, their orders; the marked orders; the
 *    coupon codes of the period: the CODES_TOP largest by the money taken off, the rest added up in one row; up to MAX_DAYS). Pure reads,
 *    inside the caller's snapshot.
 *
 * Money: pence inc VAT, as the shop stores it; nothing here changes any profit, cost or day summary.
 */
final class SaleDiscounts
{
    /** How far (pence) points + coupons may differ from the order's discount before the order is marked: the shop's spread leaves pennies. */
    public const DIFF_PENCE = 5;
    /** The Dashboard's coupon codes: this many shown by the money taken off, the rest added up in one row (the brief: top 20). */
    public const CODES_TOP = 20;
    /**
     * The longest period the Dashboard reads points and coupons for: they are read from the orders' entries, not from a summary per day
     * (measured on the CW test box, tests/perf/discount_split_bench.php, Vape and Go's November size: ~115 ms one shop / ~155 ms all shops for
     * 30 days, ~330 / ~500 ms for 93 days): a month and a day ("this month", "last month", "last 30 days" and every shorter choice). Longer
     * periods keep the card's totals and say to choose fewer days (a summary per day would lift it: not built).
     */
    public const MAX_DAYS = 31;

    /** F2 (PC12): the most orders one POST /v1/order-discounts call carries. */
    public const BACKFILL_MAX_ORDERS = 200;
    /** F2: how far ahead of CW's clock a back-fill's as_of may be (a shop clock a little fast): beyond it the order is `bad`. */
    public const BACKFILL_AHEAD_SEC = 600;
    /** F3 #8 (Codex final2): the earliest as_of taken (no list was read before CW-1204's year): anything before it is `bad`, never a negative version. */
    public const AS_OF_FIRST = '2026-01-01T00:00:00Z';

    /**
     * The order's list replaced whole (inside apply()'s transaction, under the order's guards; $order = its sale_order row as just written,
     * with `snapshot_version` = the version the list comes with). $list null (a snapshot without one: an older connector, or a 0.4.21 that
     * could not send the list whole): the order's rows are KEPT as they were sent (PC5), only their day, the order's discount and the mark follow
     * the order as written now. F2 (PC12): the NEWEST list wins: a list whose version is below the one CW holds (a shop's back-fill read the
     * order later than this snapshot was built) is kept out the same way. F3 #7 (Codex final2), the tie rule for both sources: an EQUAL version
     * never replaces what CW holds (the first one written stays; the same list again is a no-op). Returns written | same (an equal version,
     * the same list: nothing changed) | kept (a list not taken) | none (no list).
     *
     * @param list<array<string, mixed>>|null $list SnapshotBody's normalised entries
     * @param array<string, mixed> $order
     */
    public static function write(Db $db, int $channelId, string $ref, ?array $list, array $order, string $now): string
    {
        $day = ($order['paid_at'] ?? null) !== null && ($order['parent_ref'] ?? null) === null && ($order['day'] ?? null) !== null ? (string) $order['day'] : null;
        $orderDiscount = (int) ($order['discount_inc'] ?? 0);
        $kept = false;
        $same = false;
        if ($list !== null) {
            $held = $db->value('SELECT snapshot_version FROM sale_discount WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $ref]);
            $kept = $held !== null && (int) $held >= (int) ($order['snapshot_version'] ?? 0);
            $same = $kept && (int) $held === (int) ($order['snapshot_version'] ?? 0) && self::entriesOf($db, $channelId, $ref) === self::entryRows($list);
        }
        if ($list === null || $kept) {
            // no list: what was sent stays; its day and its mark follow the order as written now (the invariant's terms)
            $h = $db->one('SELECT points_inc, coupons_inc, day, order_discount_inc, differs FROM sale_discount WHERE channel_id = ? AND order_ref = ? FOR UPDATE',
                [$channelId, $ref]);
            $differs = $h === null ? 0 : (abs((int) $h['points_inc'] + (int) $h['coupons_inc'] - $orderDiscount) > self::DIFF_PENCE ? 1 : 0);
            // (F3 #7: written only when the day, the order's discount or the mark moved: the same list again changes nothing at all)
            if ($h !== null && ($h['day'] !== $day || (int) $h['order_discount_inc'] !== $orderDiscount || (int) $h['differs'] !== $differs)) {
                $db->exec('UPDATE sale_discount SET day = ?, order_discount_inc = ?, differs = ?, updated_at = ? WHERE channel_id = ? AND order_ref = ?',
                    [$day, $orderDiscount, $differs, $now, $channelId, $ref]);
                $db->exec('UPDATE sale_discount_entry SET day = ? WHERE channel_id = ? AND order_ref = ?', [$day, $channelId, $ref]);
            }
            return $same ? 'same' : ($kept ? 'kept' : 'none');
        }
        $db->exec('DELETE FROM sale_discount_entry WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
        $sum = self::sum($list);
        $differs = abs($sum['points_inc'] + $sum['coupons_inc'] - $orderDiscount) > self::DIFF_PENCE ? 1 : 0;
        $db->exec('INSERT INTO sale_discount (channel_id, order_ref, day, points, points_inc, points_n, coupons_inc, coupons_n, refunded_inc, order_discount_inc, differs, '
            . 'snapshot_version, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) AS n ON DUPLICATE KEY UPDATE day = n.day, points = n.points, '
            . 'points_inc = n.points_inc, points_n = n.points_n, coupons_inc = n.coupons_inc, coupons_n = n.coupons_n, refunded_inc = n.refunded_inc, '
            . 'order_discount_inc = n.order_discount_inc, differs = n.differs, snapshot_version = n.snapshot_version, updated_at = n.updated_at',
            [$channelId, $ref, $day, $sum['points'], $sum['points_inc'], $sum['points_n'], $sum['coupons_inc'], $sum['coupons_n'], $sum['refunded_inc'], $orderDiscount,
                $differs, (int) ($order['snapshot_version'] ?? 0), $now]);
        if ($list === []) {
            return 'written';
        }
        $vals = [];
        $params = [];
        foreach (array_values($list) as $pos => $e) {
            $vals[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
            array_push($params, $channelId, $ref, $pos, (string) $e['kind'], $e['kind'] === 'coupon' ? $e['code'] : null,
                $e['kind'] === 'points' ? (int) $e['points'] : null, (int) $e['amount_inc'], $e['refunded'] ? 1 : 0, $day);
        }
        $db->exec('INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc, refunded, day) VALUES ' . implode(', ', $vals), $params);
        return 'written';
    }

    /**
     * CW-1204 F2 (docs/decisions.md PC12): POST /v1/order-discounts, a shop's back-fill of its orders' points and coupon codes. Each item
     * {order_ref, discounts, as_of} is checked as a snapshot's list is (SnapshotBody), then, in a short transaction of its own: the order's
     * sale_order row read with a SHARED lock (never written: no money table, no order snapshot and no money job's queue row is touched), its
     * list written by write() with the version = as_of in milliseconds (the connector's snapshot versions are its clock's milliseconds too), so
     * the NEWEST list wins both ways: a list older than the one CW holds (from a live snapshot built after the back-fill read the shop) is kept
     * out, and a live snapshot older than the back-fill's read keeps the back-fill's list. Per item: written | skipped_newer | unknown_order (no
     * such order of this shop in CW) | bad (with the field). Idempotent: the same list again is written again, the same rows.
     *
     * F3 #5 (Codex final2): $shapes = the JSON shape fault of item i as the raw body has it (OrderDiscountsController::shapes: an item not an
     * object, order_ref not a string, discounts not a JSON array or an entry not an object, as_of not a string): `bad` before anything is read
     * or written for it.
     *
     * @param list<mixed> $items
     * @param array<int, string> $shapes
     * @return list<array{order_ref: string|null, result: string, field?: string}>
     */
    public static function backfill(Db $db, int $channelId, array $items, \DateTimeImmutable $now, array $shapes = []): array
    {
        $out = [];
        $at = \CW\Clock::db($now);
        foreach ($items as $i => $it) {
            $ref = is_array($it) && is_string($it['order_ref'] ?? null) ? $it['order_ref'] : null;
            try {
                if (isset($shapes[$i])) {
                    throw new \CW\CwException('bad_request', 'this order is not in the contract\'s JSON shape', 400, ['field' => $shapes[$i]]);
                }
                if (!is_array($it) || !is_string($it['order_ref'] ?? null)) {
                    throw new \CW\CwException('bad_request', 'each order is an object with a string order_ref', 400, ['field' => "orders[{$i}]"]);
                }
                $ref = SnapshotBody::orderRef((string) ($it['order_ref'] ?? ''), "orders[{$i}].order_ref");
                $list = SnapshotBody::discountsList($it['discounts'] ?? null, "orders[{$i}].");
                $version = self::asOfMs($it['as_of'] ?? null, $now, "orders[{$i}].as_of");
            } catch (\CW\CwException $e) {
                $out[] = ['order_ref' => $ref, 'result' => 'bad', 'field' => (string) ($e->detail['field'] ?? "orders[{$i}]")];
                continue;
            }
            $r = $db->transaction(static function (Db $db) use ($channelId, $ref, $list, $version, $at): string {
                $order = $db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR SHARE', [$channelId, $ref]);
                if ($order === null) {
                    return 'unknown_order';
                }
                // (F3 #7: the same list at the same version again is a no-op, said `written`; another list at an equal or older version: skipped)
                return in_array(self::write($db, $channelId, $ref, $list, ['snapshot_version' => $version] + $order, $at), ['written', 'same'], true) ? 'written' : 'skipped_newer';
            });
            $out[] = ['order_ref' => $ref, 'result' => $r];
        }
        return $out;
    }

    /** F2: a back-fill item's as_of (UTC, YYYY-MM-DDTHH:MM:SS[.fff]Z) in milliseconds; refused when not that shape or too far ahead of CW. */
    public static function asOfMs(mixed $v, \DateTimeImmutable $now, string $field): int
    {
        if (!is_string($v) || preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2})(?:\.([0-9]{1,6}))?Z$/D', $v, $m) !== 1) {
            throw new \CW\CwException('bad_request', 'as_of is a UTC time: YYYY-MM-DDTHH:MM:SS[.fff]Z', 400, ['field' => $field]);
        }
        $t = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s', $m[1], new \DateTimeZone('UTC'));
        if ($t === false || $t->format('Y-m-d\\TH:i:s') !== $m[1]) {
            throw new \CW\CwException('bad_request', 'as_of is not a real time', 400, ['field' => $field]);
        }
        if ($t->getTimestamp() > $now->getTimestamp() + self::BACKFILL_AHEAD_SEC) {
            throw new \CW\CwException('bad_request', 'as_of is ahead of CW\'s clock', 400, ['field' => $field]);
        }
        if ($t->getTimestamp() < (new \DateTimeImmutable(self::AS_OF_FIRST))->getTimestamp()) {
            throw new \CW\CwException('bad_request', 'as_of is before ' . self::AS_OF_FIRST, 400, ['field' => $field]);
        }
        return $t->getTimestamp() * 1000 + (int) substr(str_pad($m[2] ?? '', 3, '0'), 0, 3);
    }

    /** @return list<array{0: string, 1: ?string, 2: ?int, 3: int, 4: int}> the order's entries CW holds (kind, code, points, amount, refunded), in order */
    private static function entriesOf(Db $db, int $channelId, string $ref): array
    {
        return array_map(static fn (array $r): array => [(string) $r['kind'], $r['code'] === null ? null : (string) $r['code'], $r['points'] === null ? null : (int) $r['points'],
            (int) $r['amount_inc'], (int) $r['refunded']], $db->all('SELECT kind, code, points, amount_inc, refunded FROM sale_discount_entry WHERE channel_id = ? AND order_ref = ? '
            . 'ORDER BY pos', [$channelId, $ref]));
    }

    /**
     * @param list<array<string, mixed>> $list
     * @return list<array{0: string, 1: ?string, 2: ?int, 3: int, 4: int}> a list as entriesOf() reads it back
     */
    private static function entryRows(array $list): array
    {
        return array_map(static fn (array $e): array => [(string) $e['kind'], $e['kind'] === 'coupon' ? $e['code'] : null, $e['kind'] === 'points' ? (int) $e['points'] : null,
            (int) $e['amount_inc'], $e['refunded'] ? 1 : 0], array_values($list));
    }

    /** Tests only: told the invariant's read of the orders' points and coupons (R2: it lists the websites, never an orders_only shop). */
    public static ?\Closure $listed = null;

    /** The invariant checks this many last UK days of every shop (as the daily facts' own: OwnerDayFacts::CHECK_DAYS). */
    public const CHECK_DAYS = 3;

    /**
     * The invariant (PC5; Invariants::check, the nightly run and after every test): every order counted on one of the last CHECK_DAYS UK days
     * (by the (channel, day) index) holds what its entries say (points, their value, coupons, given back, the counts), its entries carry its
     * day, and its day, its order discount and its mark are what its sale_order row says now. A schema before 0090 checks nothing.
     *
     * @return list<string>
     */
    public static function invariants(Db $db, string $today): array
    {
        if ($db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sale_discount'") === null) {
            return [];
        }
        $since = (new \DateTimeImmutable($today))->modify('-' . (self::CHECK_DAYS - 1) . ' days')->format('Y-m-d');
        $v = [];
        // the websites only (R2: CW-1145's orders_only shop, 0089, has no sale_order and no snapshot; 0090 comes after 0089, so channel.kind is there)
        $sql = 'SELECT d.*, o.day AS o_day, o.paid_at AS o_paid, o.parent_ref AS o_parent, o.discount_inc AS o_discount FROM sale_discount d '
            . "JOIN sale_order o ON o.channel_id = d.channel_id AND o.order_ref = d.order_ref WHERE d.channel_id IN (SELECT id FROM channel WHERE kind <> 'orders_only') "
            . 'AND d.day >= ? ORDER BY d.channel_id, d.order_ref LIMIT 50000';
        if (self::$listed !== null) {
            (self::$listed)($sql);
        }
        $heads = $db->all($sql, [$since]);
        $entries = [];
        foreach (array_chunk($heads, 500) as $chunk) {
            $keys = [];
            $params = [];
            foreach ($chunk as $h) {
                $keys[] = '(?, ?)';
                array_push($params, (int) $h['channel_id'], (string) $h['order_ref']);
            }
            foreach ($db->all('SELECT channel_id, order_ref, kind, code, points, amount_inc, refunded, day FROM sale_discount_entry WHERE (channel_id, order_ref) IN ('
                . implode(', ', $keys) . ') ORDER BY channel_id, order_ref, pos', $params) as $e) {
                $entries[$e['channel_id'] . '|' . strtolower((string) $e['order_ref'])][] = ['kind' => (string) $e['kind'], 'code' => $e['code'],
                    'points' => $e['points'] === null ? null : (int) $e['points'], 'amount_inc' => (int) $e['amount_inc'], 'refunded' => (int) $e['refunded'] === 1,
                    'day' => $e['day'] === null ? null : (string) $e['day']];
            }
        }
        foreach ($heads as $h) {
            $where = "order {$h['order_ref']} of shop {$h['channel_id']}";
            $list = $entries[$h['channel_id'] . '|' . strtolower((string) $h['order_ref'])] ?? [];
            $sum = self::sum($list);
            foreach ($sum as $k => $want) {
                if ((int) $h[$k] !== $want) {
                    $v[] = "{$where}: its points and coupons say {$k} {$h[$k]}, its entries {$want}";
                }
            }
            $day = $h['o_paid'] !== null && $h['o_parent'] === null && $h['o_day'] !== null ? (string) $h['o_day'] : null;
            if ($day !== (string) $h['day']) {
                $v[] = "{$where}: its points and coupons count on {$h['day']}, the order on " . ($day ?? 'no day');
            }
            foreach ($list as $e) {
                if ($e['day'] !== (string) $h['day']) {
                    $v[] = "{$where}: an entry counts on " . ($e['day'] ?? 'no day') . ", its order on {$h['day']}";
                    break;
                }
            }
            if ((int) $h['order_discount_inc'] !== (int) $h['o_discount']) {
                $v[] = "{$where}: its points and coupons were stored against a discount of {$h['order_discount_inc']}, the order has {$h['o_discount']}";
            }
            $differs = abs($sum['points_inc'] + $sum['coupons_inc'] - (int) $h['o_discount']) > self::DIFF_PENCE ? 1 : 0;
            if ((int) $h['differs'] !== $differs) {
                $v[] = "{$where}: its mark says {$h['differs']}, its figures {$differs}";
            }
            if (count($v) >= 100) {
                break;
            }
        }
        return $v;
    }

    /**
     * The entries added up (pure).
     *
     * @param list<array<string, mixed>> $list
     * @return array{points: int, points_inc: int, points_n: int, coupons_inc: int, coupons_n: int, refunded_inc: int}
     */
    public static function sum(array $list): array
    {
        $s = ['points' => 0, 'points_inc' => 0, 'points_n' => 0, 'coupons_inc' => 0, 'coupons_n' => 0, 'refunded_inc' => 0];
        foreach ($list as $e) {
            if ($e['kind'] === 'points') {
                $s['points'] += (int) $e['points'];
                $s['points_inc'] += (int) $e['amount_inc'];
                $s['points_n']++;
            } else {
                $s['coupons_inc'] += (int) $e['amount_inc'];
                $s['coupons_n']++;
            }
            if ($e['refunded']) {
                $s['refunded_inc'] += (int) $e['amount_inc'];
            }
        }
        return $s;
    }

    /**
     * One order's points and coupons for its page (two primary-key reads): null when its shop sent no list (not sent yet); else its entries in
     * their order, their total, the order's discount, the mark, and `older`: the list came with an earlier snapshot than the newest CW holds of
     * the order (order_snapshot: the newest had none; R1: a list-only or no-list snapshot never rewrites the order's own row). F4 N2 (the tester):
     * compared with the newest snapshot's OWN list read time (its discounts_as_of), else its version: a live list read a moment before its
     * snapshot's version was given shows no such note; a list kept from an earlier snapshot (F1 #3: the newest came without one) still does.
     *
     * @return array{entries: list<array{kind: string, code: ?string, points: ?int, amount_inc: int, refunded: bool}>, total: int, order_discount: int, differs: bool, older: bool}|null
     */
    public static function ofOrder(Db $db, int $channelId, string $ref): ?array
    {
        $h = $db->one('SELECT d.points_inc, d.coupons_inc, d.order_discount_inc, d.differs, d.snapshot_version, '
            . "COALESCE(CAST(JSON_EXTRACT(s.body, '$.discounts_as_of') AS UNSIGNED), s.version) AS newest FROM sale_discount d "
            . 'LEFT JOIN order_snapshot s ON s.channel_id = d.channel_id AND s.order_ref = d.order_ref WHERE d.channel_id = ? AND d.order_ref = ?', [$channelId, $ref]);
        if ($h === null) {
            return null;
        }
        $entries = array_map(static fn (array $r): array => ['kind' => (string) $r['kind'], 'code' => $r['code'] === null ? null : (string) $r['code'],
            'points' => $r['points'] === null ? null : (int) $r['points'], 'amount_inc' => (int) $r['amount_inc'], 'refunded' => (int) $r['refunded'] === 1],
            $db->all('SELECT kind, code, points, amount_inc, refunded FROM sale_discount_entry WHERE channel_id = ? AND order_ref = ? ORDER BY pos', [$channelId, $ref]));
        return ['entries' => $entries, 'total' => (int) $h['points_inc'] + (int) $h['coupons_inc'], 'order_discount' => (int) $h['order_discount_inc'],
            'differs' => (int) $h['differs'] === 1, 'older' => $h['newest'] !== null && (int) $h['snapshot_version'] < (int) $h['newest']];
    }

    /**
     * The Dashboard's discounts card of the days $from..$to of the shops $ids (three reads, each answered from one index alone): per day the
     * points and coupons taken off and the orders with each (the orders' entries: only orders with points or a coupon have any); the orders of
     * the days whose points and coupons differ from their discount (the mark's own index); the coupon codes of the period, the CODES_TOP largest
     * by the money taken off (then by orders, then by code), the rest added up in one row, and the period's coupons in total. A code the shop had
     * in another shape is one row of its own (code null). A code's orders are the orders using it (an order with two codes is in both rows);
     * the other codes' row and the total count each order once (R1 #15). The caller keeps the period within MAX_DAYS.
     *
     * @param list<int> $ids
     * @return array{days: array<string, array{points_inc: int, points_orders: int, coupons_inc: int, coupon_orders: int}>,
     *   codes: list<array{code: ?string, orders: int, inc: int}>, rest: array{codes: int, orders: int, inc: int}, coupons: array{orders: int, inc: int}, differs: int}
     */
    public static function read(Db $db, string $from, string $to, array $ids): array
    {
        $out = ['days' => [], 'codes' => [], 'rest' => ['codes' => 0, 'orders' => 0, 'inc' => 0], 'coupons' => ['orders' => 0, 'inc' => 0], 'differs' => 0];
        if ($ids === []) {
            return $out;
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        // the entry index named (FORCE INDEX): it bounds both reads by the days asked for, however long the shop's history grows (with one month
        // of rows the optimizer picks the primary key, which reads every entry of the shop)
        foreach ($db->all('SELECT day, kind, SUM(amount_inc) AS inc, COUNT(DISTINCT channel_id, order_ref) AS orders FROM sale_discount_entry FORCE INDEX (ix_sale_discount_entry_day) '
            . "WHERE channel_id IN ({$in}) AND kind IN ('coupon', 'points') AND day BETWEEN ? AND ? GROUP BY kind, day", [...$ids, $from, $to]) as $r) {
            $d = (string) $r['day'];
            $out['days'][$d] ??= ['points_inc' => 0, 'points_orders' => 0, 'coupons_inc' => 0, 'coupon_orders' => 0];
            $k = (string) $r['kind'] === 'points' ? 'points' : 'coupons';
            $out['days'][$d][$k . '_inc'] = (int) $r['inc'];
            $out['days'][$d][$k === 'points' ? 'points_orders' : 'coupon_orders'] = (int) $r['orders'];
        }
        $out['differs'] = (int) $db->value("SELECT COUNT(*) FROM sale_discount FORCE INDEX (ix_sale_discount_differs) WHERE channel_id IN ({$in}) AND differs = 1 "
            . 'AND day BETWEEN ? AND ?', [...$ids, $from, $to]);
        $codes = array_map(static fn (array $r): array => ['code' => $r['code'] === null ? null : (string) $r['code'], 'orders' => (int) $r['orders'], 'inc' => (int) $r['inc']],
            $db->all('SELECT code, COUNT(DISTINCT channel_id, order_ref) AS orders, SUM(amount_inc) AS inc FROM sale_discount_entry FORCE INDEX (ix_sale_discount_entry_day) '
                . "WHERE channel_id IN ({$in}) AND kind = 'coupon' AND day BETWEEN ? AND ? GROUP BY code", [...$ids, $from, $to]));
        usort($codes, static fn (array $a, array $b): int => [$b['inc'], $b['orders'], (string) $a['code']] <=> [$a['inc'], $a['orders'], (string) $b['code']]);
        foreach ($codes as $i => $c) {
            $out['coupons']['inc'] += $c['inc'];
            if ($i < self::CODES_TOP) {
                $out['codes'][] = $c;
                continue;
            }
            $out['rest']['codes']++;
            $out['rest']['inc'] += $c['inc'];
        }
        // R1 #15 (Codex round 1): the total and the other codes' row count each ORDER once (an order with two codes is in two code rows):
        // the total = the days' orders with a coupon (an order counts on one day only), so it agrees with the day table; the other codes' row
        // by one more read (only when there are other codes), on the same index
        $out['coupons']['orders'] = array_sum(array_column($out['days'], 'coupon_orders'));
        if ($out['rest']['codes'] > 0) {
            $top = array_column($out['codes'], 'code');
            $out['rest']['orders'] = (int) $db->value('SELECT COUNT(DISTINCT channel_id, order_ref) FROM sale_discount_entry FORCE INDEX (ix_sale_discount_entry_day) '
                . "WHERE channel_id IN ({$in}) AND kind = 'coupon' AND day BETWEEN ? AND ? AND NOT (" . implode(' OR ', array_fill(0, count($top), 'code <=> ?')) . ')',
                [...$ids, $from, $to, ...$top]);
        }
        return $out;
    }
}
