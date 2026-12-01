<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * Each shop order's points spent and coupon codes (CW-1204, migration 0090; docs/decisions.md PC1-PC8; the owner, 1 Dec 2026: "i just need
 * points and coupon codes. those breakdown"), as its newest snapshot's `discounts` list says (connector 0.4.21; SnapshotBody PC2):
 *
 *  - write(): OrderSnapshots::apply, inside the snapshot's transaction, holding the order's guards, after its sale_order row is written: the
 *    order's rows replaced whole (sale_discount: the entries added up, its day, the mark; sale_discount_entry: each entry as sent). A snapshot
 *    without the list leaves none. Only this order's writer touches them (its guards), so no other lock order is involved; the two foreign keys
 *    read the order's own rows, already held.
 *  - the mark (PC4): points + coupons differ from the order's discount on its lines (sale_order.discount_inc) by more than DIFF_PENCE: both
 *    kept as sent, `differs` = 1; the order's page and the Dashboard say so. Nothing is refused for it.
 *  - the day (PC5): the order's paid day when it is paid and not a re-send (owner_day_fact's definition of the discounts card), else NULL; it
 *    moves only with the order's own snapshot (only apply() changes sale_order.day / parent_ref), so it always matches the order.
 *  - ofOrder(): the order's page; read(): the Dashboard's discounts card (per day: points and coupons, their orders; the coupon codes of the
 *    period: the CODES_TOP largest by the money taken off, the rest added up in one row). Pure reads, inside the caller's snapshot.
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
     * The order's list replaced whole (inside apply()'s transaction, under the order's guards; $order = its sale_order row as just written).
     * $list null (a snapshot without one): the order's rows removed.
     *
     * @param list<array<string, mixed>>|null $list SnapshotBody's normalised entries
     * @param array<string, mixed> $order
     */
    public static function write(Db $db, int $channelId, string $ref, ?array $list, array $order, string $now): void
    {
        $db->exec('DELETE FROM sale_discount_entry WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
        if ($list === null) {
            $db->exec('DELETE FROM sale_discount WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
            return;
        }
        $day = ($order['paid_at'] ?? null) !== null && ($order['parent_ref'] ?? null) === null && ($order['day'] ?? null) !== null ? (string) $order['day'] : null;
        $sum = self::sum($list);
        $orderDiscount = (int) ($order['discount_inc'] ?? 0);
        $differs = abs($sum['points_inc'] + $sum['coupons_inc'] - $orderDiscount) > self::DIFF_PENCE ? 1 : 0;
        $db->exec('INSERT INTO sale_discount (channel_id, order_ref, day, points, points_inc, points_n, coupons_inc, coupons_n, refunded_inc, order_discount_inc, differs, '
            . 'snapshot_version, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) AS n ON DUPLICATE KEY UPDATE day = n.day, points = n.points, '
            . 'points_inc = n.points_inc, points_n = n.points_n, coupons_inc = n.coupons_inc, coupons_n = n.coupons_n, refunded_inc = n.refunded_inc, '
            . 'order_discount_inc = n.order_discount_inc, differs = n.differs, snapshot_version = n.snapshot_version, updated_at = n.updated_at',
            [$channelId, $ref, $day, $sum['points'], $sum['points_inc'], $sum['points_n'], $sum['coupons_inc'], $sum['coupons_n'], $sum['refunded_inc'], $orderDiscount,
                $differs, (int) ($order['snapshot_version'] ?? 0), $now]);
        if ($list === []) {
            return;
        }
        $vals = [];
        $params = [];
        foreach (array_values($list) as $pos => $e) {
            $vals[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
            array_push($params, $channelId, $ref, $pos, (string) $e['kind'], $e['kind'] === 'coupon' ? $e['code'] : null,
                $e['kind'] === 'points' ? (int) $e['points'] : null, (int) $e['amount_inc'], $e['refunded'] ? 1 : 0, $day);
        }
        $db->exec('INSERT INTO sale_discount_entry (channel_id, order_ref, pos, kind, code, points, amount_inc, refunded, day) VALUES ' . implode(', ', $vals), $params);
    }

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
        $heads = $db->all('SELECT d.*, o.day AS o_day, o.paid_at AS o_paid, o.parent_ref AS o_parent, o.discount_inc AS o_discount FROM sale_discount d '
            . 'JOIN sale_order o ON o.channel_id = d.channel_id AND o.order_ref = d.order_ref WHERE d.channel_id IN (SELECT id FROM channel) AND d.day >= ? '
            . 'ORDER BY d.channel_id, d.order_ref LIMIT 50000', [$since]);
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
     * their order, their total, the order's discount when stored and the mark.
     *
     * @return array{entries: list<array{kind: string, code: ?string, points: ?int, amount_inc: int, refunded: bool}>, total: int, order_discount: int, differs: bool}|null
     */
    public static function ofOrder(Db $db, int $channelId, string $ref): ?array
    {
        $h = $db->one('SELECT points_inc, coupons_inc, order_discount_inc, differs FROM sale_discount WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
        if ($h === null) {
            return null;
        }
        $entries = array_map(static fn (array $r): array => ['kind' => (string) $r['kind'], 'code' => $r['code'] === null ? null : (string) $r['code'],
            'points' => $r['points'] === null ? null : (int) $r['points'], 'amount_inc' => (int) $r['amount_inc'], 'refunded' => (int) $r['refunded'] === 1],
            $db->all('SELECT kind, code, points, amount_inc, refunded FROM sale_discount_entry WHERE channel_id = ? AND order_ref = ? ORDER BY pos', [$channelId, $ref]));
        return ['entries' => $entries, 'total' => (int) $h['points_inc'] + (int) $h['coupons_inc'], 'order_discount' => (int) $h['order_discount_inc'],
            'differs' => (int) $h['differs'] === 1];
    }

    /**
     * The Dashboard's discounts card of the days $from..$to of the shops $ids (two reads, each on its (channel, day) index): per day the points
     * and coupons taken off and the orders with each, the orders whose list was sent and the marked ones; the coupon codes of the period, the
     * CODES_TOP largest by the money taken off (then by uses, then by code), the rest added up in one row; the period's coupons in total. A code
     * the shop had in another shape is one row of its own (code null). An order using two codes counts once under each.
     *
     * @param list<int> $ids
     * @return array{days: array<string, array{points_inc: int, points_orders: int, coupons_inc: int, coupon_orders: int, sent: int, differs: int}>,
     *   codes: list<array{code: ?string, orders: int, inc: int}>, rest: array{codes: int, orders: int, inc: int}, coupons: array{orders: int, inc: int}, differs: int}
     */
    public static function read(Db $db, string $from, string $to, array $ids): array
    {
        $out = ['days' => [], 'codes' => [], 'rest' => ['codes' => 0, 'orders' => 0, 'inc' => 0], 'coupons' => ['orders' => 0, 'inc' => 0], 'differs' => 0];
        if ($ids === []) {
            return $out;
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        foreach ($db->all('SELECT day, SUM(points_inc) AS points_inc, SUM(points_n > 0) AS points_orders, SUM(coupons_inc) AS coupons_inc, SUM(coupons_n > 0) AS coupon_orders, '
            . "COUNT(*) AS sent, SUM(differs) AS differs FROM sale_discount WHERE channel_id IN ({$in}) AND day BETWEEN ? AND ? GROUP BY day ORDER BY day",
            [...$ids, $from, $to]) as $r) {
            $out['days'][(string) $r['day']] = ['points_inc' => (int) $r['points_inc'], 'points_orders' => (int) $r['points_orders'], 'coupons_inc' => (int) $r['coupons_inc'],
                'coupon_orders' => (int) $r['coupon_orders'], 'sent' => (int) $r['sent'], 'differs' => (int) $r['differs']];
            $out['differs'] += (int) $r['differs'];
        }
        $codes = array_map(static fn (array $r): array => ['code' => $r['code'] === null ? null : (string) $r['code'], 'orders' => (int) $r['orders'], 'inc' => (int) $r['inc']],
            $db->all("SELECT code, COUNT(DISTINCT channel_id, order_ref) AS orders, SUM(amount_inc) AS inc FROM sale_discount_entry WHERE channel_id IN ({$in}) AND day BETWEEN ? AND ? AND kind = 'coupon' "
                . 'GROUP BY code', [...$ids, $from, $to]));
        usort($codes, static fn (array $a, array $b): int => [$b['inc'], $b['orders'], (string) $a['code']] <=> [$a['inc'], $a['orders'], (string) $b['code']]);
        foreach ($codes as $i => $c) {
            $out['coupons']['orders'] += $c['orders'];
            $out['coupons']['inc'] += $c['inc'];
            if ($i < self::CODES_TOP) {
                $out['codes'][] = $c;
                continue;
            }
            $out['rest']['codes']++;
            $out['rest']['orders'] += $c['orders'];
            $out['rest']['inc'] += $c['inc'];
        }
        return $out;
    }
}
