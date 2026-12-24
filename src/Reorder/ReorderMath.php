<?php

declare(strict_types=1);

namespace CW\Reorder;

/**
 * One reorder line (IM9 basic, spec §7.4; docs/decisions.md I64): pure integer arithmetic, no database.
 *
 *   d   = rate(s) × φ                                   (central units a day; rate e4 × φ e2 = e6)
 *   T   = ⌈d·(L+R+S)⌉, then max(T, min_stock ?? 0), then min(T, max_stock) when set          (target)
 *   ROP = max(⌈d·(L+S)⌉, min_stock ?? 0), then min(ROP, T) when max_stock is set (I80)         (reorder point)
 *   P   = A + O       (available, which may be negative, + on order; units in drafts are shown, never counted)
 *   N   = max(0, T - P)                                                                      (need)
 *   k0  = N / upp;  k = ⌈k0⌉, or ⌊k0 + ½⌋ when pack_rounding = 'nearest';  N = 0 or k = 0 -> k = 0, otherwise
 *         k = max(k, moq) and k = ⌈k / mult⌉ · mult                                          (packs)
 *   Bought singly and nothing says otherwise (upp = moq = mult = 1, no min_stock, no max_stock; CW-1303, docs/decisions.md RF2): k > 0 becomes
 *         max(s, ⌊(2k + s) / 2s⌋·s), s = round_to: the nearest step, never below one step. s = 1 (or not given): the exact amount.
 *   suggested units = k·upp; value = k·the main supplier's pack price in force (SP1), at most VALUE_MAX_E4;  urgent ⇔ P < ROP;  cover_now = P / d (∞ when d = 0).
 *   SS  = max(⌈d·S⌉, min_stock ?? 0), then min(SS, max_stock) when set                      (safety stock; pack G, PG5)
 *   below_safety ⇔ A < SS (stock available now, orders not counted: ERPNext's "Items Below Safety Stock"), never for an item never
 *   suggested.
 * An item never suggested (do_not_reorder, merged) gets k = 0 whatever its need.
 */
final class ReorderMath
{
    /**
     * The largest cost of a line (e4: £100,000,000,000,000.00; docs/decisions.md BF13). A line bought for many days at the largest accepted
     * demand and price can cost more than a whole number holds; its cost is held here instead (never a float), so the list's cost, its total,
     * its order and its download stay whole numbers that print. Such a line cannot be ordered anyway (an order line takes at most 1,000,000
     * packs).
     */
    public const VALUE_MAX_E4 = 1_000_000_000_000_000_000;

    /**
     * @param array{rate_e4: int, factor_e2: int, lead: int, review: int, safety: int, min_stock: ?int, max_stock: ?int, available: int,
     *   on_order: int, in_drafts: int, upp: int, moq: int, mult: int, rounding: string, never: bool, pack_price_e4: ?int, round_to?: int} $in
     * @return array{d_e6: int, cover_days: int, target: int, target_raw: int, min_applied: bool, max_applied: bool, rop: int, position: int,
     *   need: int, packs_raw: int, packs: int, moq_applied: bool, mult_applied: bool, units: int, value_e4: ?int, urgent: bool, cover_now_e1: ?int,
     *   safety_stock: int, below_safety: bool, round_applied: bool}
     */
    public static function line(array $in): array
    {
        foreach (['upp', 'moq', 'mult'] as $k) {
            if ($in[$k] < 1) {
                throw new \InvalidArgumentException("{$k} must be at least 1");
            }
        }
        if ($in['rate_e4'] < 0 || $in['factor_e2'] < 0 || $in['lead'] < 0 || $in['review'] < 0 || $in['safety'] < 0) {
            throw new \InvalidArgumentException('rates, factors and days are never negative');
        }
        $d = $in['rate_e4'] * $in['factor_e2'];
        $days = $in['lead'] + $in['review'] + $in['safety'];
        $raw = DemandMath::ceilDiv($d * $days, 1_000_000);
        $target = $raw;
        $minApplied = false;
        $maxApplied = false;
        if ($in['min_stock'] !== null && $in['min_stock'] > $target) {
            $target = $in['min_stock'];
            $minApplied = true;
        }
        if ($in['max_stock'] !== null && $target > $in['max_stock']) {
            $target = $in['max_stock'];
            $maxApplied = true;
        }
        $rop = max(DemandMath::ceilDiv($d * ($in['lead'] + $in['safety']), 1_000_000), $in['min_stock'] ?? 0);
        if ($in['max_stock'] !== null) {
            $rop = min($rop, $target); // a maximum below the cover: never "urgent" with nothing to order (review finding, I80)
        }
        $safetyStock = max(DemandMath::ceilDiv($d * $in['safety'], 1_000_000), $in['min_stock'] ?? 0);
        if ($in['max_stock'] !== null) {
            $safetyStock = min($safetyStock, $in['max_stock']);
        }
        $position = $in['available'] + $in['on_order'];
        $need = max(0, $target - $position);
        $upp = $in['upp'];
        $packsRaw = $in['rounding'] === 'nearest' ? intdiv(2 * $need + $upp, 2 * $upp) : DemandMath::ceilDiv($need, $upp);
        $packs = $packsRaw;
        $moqApplied = false;
        $multApplied = false;
        $roundApplied = false;
        if ($in['never'] || $need === 0 || $packs === 0) {
            $packs = 0;
        } else {
            $step = self::step($in);
            if ($step > 1) { // RF2: the same formula as ReorderLines::PACKS_N
                $packs = max($step, intdiv(2 * $packs + $step, 2 * $step) * $step);
                $roundApplied = $packs !== $packsRaw;
            }
            if ($packs < $in['moq']) {
                $packs = $in['moq'];
                $moqApplied = true;
            }
            $rounded = DemandMath::ceilDiv($packs, $in['mult']) * $in['mult'];
            $multApplied = $rounded !== $packs;
            $packs = $rounded;
        }
        return [
            'd_e6' => $d,
            'cover_days' => $days,
            'target' => $target,
            'target_raw' => $raw,
            'min_applied' => $minApplied,
            'max_applied' => $maxApplied,
            'rop' => $rop,
            'position' => $position,
            'need' => $need,
            'packs_raw' => $packsRaw,
            'packs' => $packs,
            'moq_applied' => $moqApplied,
            'mult_applied' => $multApplied,
            'units' => $packs * $upp,
            'value_e4' => $in['pack_price_e4'] === null ? null : self::value($packs, $in['pack_price_e4']),
            'urgent' => $position < $rop,
            'cover_now_e1' => $d === 0 ? null : DemandMath::halfUpDiv($position * 10_000_000, $d),
            'safety_stock' => $safetyStock,
            'below_safety' => !$in['never'] && $in['available'] < $safetyStock,
            'round_applied' => $roundApplied,
        ];
    }

    /**
     * The step single items are suggested in (RF2): round_to when the thing is bought singly and nothing else says how many (pack 1, smallest order 1,
     * steps of 1, no smallest and no largest stock of the product's own), else 1. Worked out from the pack in use, never stored (E4).
     *
     * @param array<string, mixed> $in line()'s
     */
    public static function step(array $in): int
    {
        return $in['upp'] === 1 && $in['moq'] === 1 && $in['mult'] === 1 && $in['min_stock'] === null && $in['max_stock'] === null ? max(1, (int) ($in['round_to'] ?? 1)) : 1;
    }

    /** packs × price (e4), held at VALUE_MAX_E4 (BF13): never past it, never a float; exact below it. */
    public static function value(int $packs, int $priceE4): int
    {
        if ($packs > 0 && $priceE4 > intdiv(self::VALUE_MAX_E4, $packs)) {
            return self::VALUE_MAX_E4;
        }
        return $packs * $priceE4;
    }

    /** Two costs (e4) added, held at VALUE_MAX_E4 like each line's (BF13): a list's total never leaves the whole numbers. */
    public static function addCost(int $a, int $b): int
    {
        return $a > self::VALUE_MAX_E4 - $b ? self::VALUE_MAX_E4 : $a + $b;
    }

    /**
     * The list order (CW-1303, docs/decisions.md RF1; spec §7.4 before): urgent first, then the fastest seller (sales a day), then the fewest days
     * left, then the item. No sales: 0 a day, so last by itself. The cost has no say. The same words as ReorderLines::ORDER.
     *
     * @param array{urgent: bool, d_e6: int, cover_now_e1: ?int, sku_id: int} $a
     * @param array{urgent: bool, d_e6: int, cover_now_e1: ?int, sku_id: int} $b
     */
    public static function compare(array $a, array $b): int
    {
        return [$b['urgent'], $b['d_e6'], $a['cover_now_e1'] ?? 0, $a['sku_id']] <=> [$a['urgent'], $a['d_e6'], $b['cover_now_e1'] ?? 0, $b['sku_id']];
    }
}
