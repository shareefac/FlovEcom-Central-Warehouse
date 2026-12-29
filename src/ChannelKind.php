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
 *                the invariants check it has none of a website's rows (HY12). Its sent goods come back through the return route (CW-1327, RW1).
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
     * CW-1230 (0094, docs/decisions.md MC1): the setting that switches an orders_only channel's MONEY on: this prefix + its code, a UK day
     * ("" = off). A "money channel" is an orders_only channel whose day is set: its order snapshots are taken from that day (in place of the
     * three shops' first reservation), it is a shop of the profit pages; its kind, its stock routes and every refusal of HY7 but the snapshots,
     * the re-cost and (by a guarded tool) its Royal Mail party stay as they are.
     */
    public const MONEY_FROM = 'profit.money_from_';

    /** The day a money channel's money counts from (UK day), read from the channel row ($row: SELECT *); null: a website, or no day set. */
    public static function moneyFromRow(Db $db, array $row): ?string
    {
        return self::fromRow($row) === self::ORDERS_ONLY ? self::moneyDay($db, (string) $row['code']) : null;
    }

    /** The day a money channel's money counts from (UK day); null: no such channel, a website, or an orders_only channel switched off. */
    public static function moneyFrom(Db $db, int $channelId): ?string
    {
        $row = $db->one('SELECT * FROM channel WHERE id = ?', [$channelId]);
        return $row === null ? null : self::moneyFromRow($db, $row);
    }

    public static function isMoney(Db $db, int $channelId): bool
    {
        return self::moneyFrom($db, $channelId) !== null;
    }

    /** The day set for shop $code (its MONEY_FROM setting: a real Y-m-d; "", no row or anything else: null). Reads the setting only. */
    public static function moneyDay(Db $db, string $code): ?string
    {
        $v = $db->value('SELECT JSON_UNQUOTE(value_json) FROM app_setting WHERE setting_key = ?', [self::MONEY_FROM . $code]);
        if (!is_string($v) || preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $v) !== 1) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, Clock::utc());
        return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
    }

    /**
     * The money channels' ids now (MC1), in id order: orders_only channels whose day is set. A schema before 0089: none. One read of the
     * channels and one of their settings.
     *
     * @return list<int>
     */
    public static function moneyIds(Db $db): array
    {
        return self::moneyRead($db) ?? [];
    }

    /**
     * The money channels' ids in ONE statement (the orders_only channels with their switch's value; the day checked here); null: a schema before
     * 0089 (no channel.kind: every channel is a site). Both columns compare in the schema's one collation (utf8mb4_0900_ai_ci).
     *
     * @return list<int>|null
     */
    private static function moneyRead(Db $db): ?array
    {
        try {
            $rows = $db->all("SELECT c.id, JSON_UNQUOTE(s.value_json) AS d FROM channel c LEFT JOIN app_setting s ON s.setting_key = CONCAT('" . self::MONEY_FROM . "', c.code) "
                . "WHERE c.kind = 'orders_only' ORDER BY c.id");
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === 1054) {
                return null; // no channel.kind yet
            }
            throw $e;
        }
        $out = [];
        foreach ($rows as $r) {
            $v = $r['d'];
            $d = is_string($v) && preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $v) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v, Clock::utc()) : false;
            if ($d !== false && $d->format('Y-m-d') === $v) {
                $out[] = (int) $r['id'];
            }
        }
        return $out;
    }

    /** The SQL condition "channel <alias> is a money channel" (its ids inlined: whole numbers read here; none: never). */
    public static function moneySql(Db $db, string $alias = ''): string
    {
        $ids = self::moneyIds($db);
        return $ids === [] ? '1 = 0' : ($alias === '' ? '' : $alias . '.') . 'id IN (' . implode(', ', $ids) . ')';
    }

    /**
     * CW-1230 (D6, MC15): the SQL condition "channel <alias> is a shop of CW's profit": a website, or a money channel. On a schema before 0089:
     * always true (every channel is a site). One statement (moneyRead), as many as siteSql() reads.
     */
    public static function profitSql(Db $db, string $alias = ''): string
    {
        $ids = self::moneyRead($db);
        if ($ids === null) {
            return '1 = 1';
        }
        $p = $alias === '' ? '' : $alias . '.';
        return $ids === [] ? "{$p}kind = 'site'" : "({$p}kind = 'site' OR {$p}id IN (" . implode(', ', $ids) . '))';
    }

    /** The UTC moment (Clock::db's form) a UK day starts: a money channel's boundary for the day files (MC4). */
    public static function dayStartUtc(string $day): string
    {
        $t = new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone('Europe/London'));
        return Clock::db($t->setTimezone(Clock::utc()));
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
