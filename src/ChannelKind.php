<?php

declare(strict_types=1);

namespace CW;

/**
 * CW-1145 (0089; docs/decisions.md HY1-HY8): what kind of shop a channel is.
 *
 *   site         a website (Vape and Go, Electrofag, Vape Big): it holds at checkout, reads the feed, has its settings, writer, profit and
 *                pages. Every channel before 0089 is one (the column's default).
 *   orders_only  a shop whose PAID orders only hold, take off and give back stock (Hayati Vapes, a WooCommerce shop VPG's App imports, its
 *                channel code `hayativapes`): no checkout hold, no feed, no snapshot, no money, no writer, no selling mode (its own link
 *                writes its site's stock from POST /v1/items/stock, the feed's figure per CW item code: CW-1224 HS1-HS11). Its listings are
 *                CW's own (one per CW item code, 1 unit each, linked by CW at the commit, HY4) and its kind is enforced on the SERVER:
 *                the API answers 403 not_for_this_channel to every route but its own (Api\Kernel::ORDERS_ONLY_ROUTES, HY2), and each
 *                service that would treat it as a website refuses it (refuse(), HY7); the pages that list websites leave it out (HY8);
 *                the invariants check it has none of a website's rows (HY12).
 *
 * The reads tolerate a schema before 0089 (no column: every channel is a site), so a release that runs a moment before its migration (or
 * a rollback's code on the new schema) never fails a website's call on the missing column.
 */
final class ChannelKind
{
    public const SITE = 'site';
    public const ORDERS_ONLY = 'orders_only';
    public const KINDS = [self::SITE, self::ORDERS_ONLY];

    /** The error code of a service refusal (HY7): the thing asked for is a website's, and this channel is not one. */
    public const REFUSED = 'orders_only_channel';

    /** A channel row's kind (a row read with SELECT * or c.*; no `kind` key: a schema before 0089, a site). @param array<string, mixed> $row */
    public static function fromRow(array $row): string
    {
        $k = $row['kind'] ?? null;
        return is_string($k) && in_array($k, self::KINDS, true) ? $k : self::SITE;
    }

    /** The kind of channel $id (an unknown id: null). */
    public static function of(Db $db, int $channelId): ?string
    {
        $row = $db->one('SELECT * FROM channel WHERE id = ?', [$channelId]);
        return $row === null ? null : self::fromRow($row);
    }

    /** The kind of the channel with $code (none: null). */
    public static function ofCode(Db $db, string $code): ?string
    {
        $row = $db->one('SELECT * FROM channel WHERE code = ?', [$code]);
        return $row === null ? null : self::fromRow($row);
    }

    public static function isOrdersOnly(Db $db, int $channelId): bool
    {
        return self::of($db, $channelId) === self::ORDERS_ONLY;
    }

    /** Whether the schema has channel.kind (0089). */
    public static function hasColumn(Db $db): bool
    {
        return $db->value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel' AND COLUMN_NAME = 'kind'") !== null;
    }

    /**
     * The SQL condition "channel <alias> is a website" for the lists that show websites only (HY8). On a schema before 0089: always true.
     */
    public static function siteSql(Db $db, string $alias = ''): string
    {
        $col = ($alias === '' ? '' : $alias . '.') . 'kind';
        return self::hasColumn($db) ? "{$col} = 'site'" : '1 = 1';
    }

    /**
     * HY7: refuses (422 orders_only_channel) when channel $id is an orders_only channel. $what names what was asked for, in the words of the
     * refusal ("a delivery bill's shop", "a PayPal shop list", ...). An unknown id passes (the caller's own check answers it).
     */
    public static function refuse(Db $db, ?int $channelId, string $what): void
    {
        if ($channelId !== null && self::isOrdersOnly($db, $channelId)) {
            throw self::refusal($db, $channelId, $what);
        }
    }

    /** HY7 by code: refuses when the channel with $code is an orders_only channel. */
    public static function refuseCode(Db $db, ?string $code, string $what): void
    {
        if ($code !== null && $code !== '' && self::ofCode($db, $code) === self::ORDERS_ONLY) {
            throw new CwException(self::REFUSED, "{$code} is a shop whose orders only hold and take stock in CW (orders_only): it cannot be {$what}", 422,
                ['channel' => $code, 'what' => $what]);
        }
    }

    private static function refusal(Db $db, int $channelId, string $what): CwException
    {
        $code = (string) ($db->value('SELECT code FROM channel WHERE id = ?', [$channelId]) ?? $channelId);
        return new CwException(self::REFUSED, "{$code} is a shop whose orders only hold and take stock in CW (orders_only): it cannot be {$what}", 422,
            ['channel' => $code, 'what' => $what]);
    }
}
