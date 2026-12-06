<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * CW-1230 (0094; docs/decisions.md MC12-MC14; DESIGN D5): the payment fee of a MONEY channel's order (an orders_only WooCommerce shop with its
 * money switch on), counted in the day's card fee figures (profit_day.gp_fee, and gp_fee_est for the part estimated) on the order's paid day.
 *
 * A small sibling of GpFees, not GpFees itself (the builder's choice, D5): Global Payments' fees are an account's MONTHLY invoice spread over its
 * card orders (gp_fee_order rows, months queued, invoices, the overdue alert, the quick stop): none of that fits a shop whose fee the shop
 * itself reports per order (Hayati: PayPal's fee in the order's meta) or that is a fixed percent with no invoice CW reads (Elux: Viva.com). The
 * fee is a figure OF THE ORDER, so it lives on the order's row (sale_order.pay_fee, pay_fee_est, pay_fee_rate_e4), worked out by the ONE money
 * path (OrderSnapshots::apply) under the order's day guards and counted by ProfitDays::orderShare from that row: a rebuild of the day gives the
 * same figure, it moves with the order to another day, and no other table (gp_fee_order, the PayPal tables) ever holds a row of the shop
 * (invariant OO5 stays as it was). Never an invoice-overdue alert: GpFees::health reads its own accounts only.
 *
 *  - The shop's own figure (`payment_fee_pence` in the snapshot, whole pence from 0): that, nothing estimated.
 *  - Else the shop's rate setting (profit.card_rate_<code>, a percent with up to four decimals, with its history as every setting): what was
 *    charged (grand_inc) x the rate, rounded half up per order (GpFees::estimate), all of it estimated. No rate set: no fee ("fee not known").
 *  - A refund changes nothing (as a card account's: the fee is what the payment cost); a re-send (parent_ref) and an unpaid order: none.
 *  - A rate changed: the orders estimated at another rate are worked out again by the money job (stale(), catchUp()), each through
 *    OrderSnapshots::recompute (the one path: its day figures move by the difference).
 */
final class MoneyFees
{
    /** The rate setting of a money channel: this prefix + its code (empty: no estimate). */
    public const RATE = 'profit.card_rate_';
    /** The most orders one run of the money job works out again for a changed rate (the rest: its next runs). */
    public const CATCH_UP_MAX = 200;

    /**
     * The fee columns of an order now (sale_order.pay_fee, pay_fee_est, pay_fee_rate_e4). $code: the money channel's code (null: a website,
     * whose columns stay 0 / 0 / NULL).
     *
     * Round 2 (Codex 1, A-L11): a money channel's paid first order with neither (no figure from the shop, no rate) is "fee not known"
     * (pay_fee_unknown 1), never a 0 fee: the pages say so.
     *
     * @param array<string, mixed> $body the normalised snapshot (SnapshotBody::parse)
     * @return array{pay_fee: int, pay_fee_est: int, pay_fee_rate_e4: ?int, pay_fee_unknown: int}
     */
    public static function forOrder(Db $db, ?string $code, array $body, int $grandInc, ?string $day, bool $clone): array
    {
        $none = ['pay_fee' => 0, 'pay_fee_est' => 0, 'pay_fee_rate_e4' => null, 'pay_fee_unknown' => 0];
        if ($code === null || $day === null || $clone) {
            return $none;
        }
        if (array_key_exists('payment_fee_pence', $body)) {
            return ['pay_fee' => (int) $body['payment_fee_pence'], 'pay_fee_est' => 0, 'pay_fee_rate_e4' => null, 'pay_fee_unknown' => 0];
        }
        $rate = self::rate($db, $code);
        if ($rate === null) {
            return ['pay_fee_unknown' => 1] + $none;
        }
        $fee = GpFees::estimate($grandInc, $rate);
        return ['pay_fee' => $fee, 'pay_fee_est' => $fee, 'pay_fee_rate_e4' => $rate, 'pay_fee_unknown' => 0];
    }

    /** A money channel's rate in millionths (its setting; empty, missing or not a rate: null). */
    public static function rate(Db $db, string $code): ?int
    {
        $v = $db->value('SELECT JSON_UNQUOTE(value_json) FROM app_setting WHERE setting_key = ?', [self::RATE . $code]);
        return is_string($v) && $v !== '' ? ProfitMath::rateE4($v) : null;
    }

    /**
     * The paid orders (first orders, not re-sends) of the money channels whose fee is an estimate at another rate than the setting's now, or
     * none while a rate is set, or one while none is: never an order whose snapshot carries the shop's own figure. Oldest day first.
     *
     * @return list<array{0: int, 1: string}> [channel id, order ref]
     */
    public static function stale(Db $db, int $limit = self::CATCH_UP_MAX): array
    {
        $out = [];
        foreach (\CW\ChannelKind::moneyIds($db) as $ch) {
            $code = (string) $db->value('SELECT code FROM channel WHERE id = ?', [$ch]);
            $rate = self::rate($db, $code);
            foreach ($db->all('SELECT o.order_ref FROM sale_order o JOIN order_snapshot s ON s.channel_id = o.channel_id AND s.order_ref = o.order_ref '
                . "WHERE o.channel_id = ? AND o.day IS NOT NULL AND o.parent_ref IS NULL AND NOT JSON_CONTAINS_PATH(s.body, 'one', '$.payment_fee_pence') "
                . 'AND NOT (o.pay_fee_rate_e4 <=> ?) ORDER BY o.day, o.order_ref LIMIT ' . max(1, $limit - count($out)), [$ch, $rate]) as $r) {
                $out[] = [$ch, (string) $r['order_ref']];
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * The stale orders worked out again (at most $max), each through the one money path; one that fails is counted and named, the next goes on.
     *
     * @return array{orders: int, failed: int, errors: list<array<string, mixed>>}
     */
    public static function catchUp(Db $db, OrderSnapshots $snapshots, int $max = self::CATCH_UP_MAX): array
    {
        $out = ['orders' => 0, 'failed' => 0, 'errors' => []];
        foreach (self::stale($db, $max) as [$ch, $ref]) {
            try {
                $out['orders'] += $snapshots->recompute($ch, $ref) ? 1 : 0;
            } catch (\Throwable $e) {
                PendingCosts::failed($out, $ch, $ref, $e);
            }
        }
        return $out;
    }
}
