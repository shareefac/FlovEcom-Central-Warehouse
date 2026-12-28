<?php

declare(strict_types=1);

namespace CW\Ui;

/**
 * The page of a store product in its own shop's admin (docs/decisions.md OI7, CW-1324): the admin of that shop, then the option's number there.
 * The same number is another product in another shop, so the shop always comes from the listing itself.
 */
final class ShopAdmin
{
    /** shop code => its admin's page of one option, the number to be added (the shops' own route `products_edit`; a shop not listed has no link) */
    public const OPTION_PAGE = [
        'vapeandgo' => 'https://vpg.floverfy.com/src/index.php#products_edit/',
        'electrofag' => 'https://alt.floverfy.com/src/index.php#products_edit/',
        'vapebig' => 'https://vapebig.floverfy.com/src/index.php#products_edit/',
    ];

    /** The admin page of an option, or null: a shop with no admin of this kind, or a number that is not one. */
    public static function optionPage(?string $channel, ?string $variant): ?string
    {
        $page = self::OPTION_PAGE[$channel ?? ''] ?? null;
        return $page !== null && preg_match('/^[1-9][0-9]{0,9}$/D', $variant ?? '') === 1 ? $page . $variant : null;
    }
}
