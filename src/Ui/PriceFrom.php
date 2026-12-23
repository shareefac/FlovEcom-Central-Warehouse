<?php

declare(strict_types=1);

namespace CW\Ui;

/**
 * Where a supplier's price in force comes from, in words (CW-1301; docs/decisions.md SP5), beside the price wherever a page shows it: "from invoice
 * SINV-000263, 20 Dec 2026", "typed 14 Dec 2026", "last order price"; and what it was before when it more than doubled or halved. Read only: these
 * words and that price are never a form's value.
 */
final class PriceFrom
{
    /** @param array<string, mixed>|null $p SupplierPrices::of(), or a Reorder line's `price_from` (null: no price, or a line stored before this) */
    public static function words(?array $p): ?string
    {
        if ($p === null) {
            return null;
        }
        $day = Html::day($p['on'] ?? null);
        return match ((string) $p['source']) {
            'invoice' => Words::say('PRICE_FROM', 'invoice', (string) $p['ref'], $day),
            'delivery' => Words::say('PRICE_FROM', 'delivery', (string) $p['ref'], $day),
            'typed' => Words::say('PRICE_FROM', 'typed', $day),
            'import' => Words::say('PRICE_FROM', 'import', $day),
            'copied' => Words::say('PRICE_FROM', 'copied', $day),
            default => Words::PRICE_FROM['order'],
        };
    }

    /** "was £0.45 on 23 Sep 2026" when the price more than doubled or halved, else null. @param array<string, mixed>|null $p */
    public static function was(?array $p): ?string
    {
        $was = $p['was'] ?? null;
        return $was === null ? null : Words::say('PRICE_FROM', 'was', Html::money($was['pack_price']), Html::day((string) $was['on']));
    }
}
