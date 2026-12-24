<?php

declare(strict_types=1);

namespace CW;

/**
 * CW-1313 (0111; docs/decisions.md OI1-OI6): which CW items an orders_only shop (Elux Salt, Hayati Vapes) sells, by its CW numbers.
 *
 * Such a shop is matched to nothing in CW: its products carry the CW number itself, and its own link asks CW for the stock of every one of them each
 * minute (POST /v1/items/stock, HS1). So what it asks for IS what it sells (its private products too, and for a moment the items of a paid order CW has not
 * taken yet). note() keeps that (orders_only_item), the staff pages read it: an item the shop asks for is linked there, with nothing for a person to match.
 * A channel_listing row says less: CW makes one only at the item's FIRST order (HY4).
 *
 * "Asked for" is measured against the shop's own newest ask, never against the clock (KEPT_HOURS): while a shop's link stands still, its picture stays as
 * it was; while it asks, an item no longer on its site drops off by itself.
 */
final class OrdersOnlyItems
{
    /** An item's last time is written again when it is older than this: a shop asks each minute, and once an hour is enough for the pages. */
    public const NOTE_EVERY_MIN = 60;
    /** An item the shop last asked for more than this before its newest ask is not on its site now. */
    public const KEPT_HOURS = 6;
    /** The longest the note waits for a row, in seconds: the shop waits for its answer. */
    private const WAIT_SEC = 2;
    /**
     * An item that is some shop's own now is answered to no other shop (own_item, OrdersOnlyCodes), whatever its link asked for before: an SQL condition on `%s.sku_id`
     * (item_owner.open_sku: the item of an open period, 0083). */
    public const NOT_OWN = 'NOT EXISTS (SELECT 1 FROM item_owner w WHERE w.open_sku = %s.sku_id)';

    /**
     * Notes that shop $channelId asked for the items with these codes (the kept codes of the answer; null: a code that named no item of the shop's).
     * One read; one statement more only when an item is new or its time is older than NOTE_EVERY_MIN. A note is worth less than the answer it comes with:
     * whatever goes wrong here is left to the next minute's call.
     *
     * @param list<?string> $codes
     */
    public static function note(Db $db, int $channelId, array $codes, ?\DateTimeImmutable $now = null): void
    {
        $codes = array_values(array_unique(array_filter($codes, static fn (?string $c): bool => $c !== null)));
        if ($codes === []) {
            return;
        }
        $now ??= Clock::now();
        $due = $now->modify('-' . self::NOTE_EVERY_MIN . ' minutes');
        try {
            $ids = array_map('intval', $db->column(
                'SELECT s.id FROM sku s LEFT JOIN orders_only_item o ON o.channel_id = ? AND o.sku_id = s.id WHERE s.code IN (' . self::marks($codes) . ') '
                . 'AND (o.sku_id IS NULL OR o.last_asked_at < ?) ORDER BY s.id',
                [$channelId, ...$codes, Clock::db($due)],
            ));
            if ($ids === []) {
                return;
            }
            $at = Clock::db($now);
            $values = [];
            foreach ($ids as $id) {
                array_push($values, $channelId, $id, $at, $at);
            }
            $db->waitsUntil(microtime(true) + self::WAIT_SEC, static fn (): int => $db->exec(
                'INSERT INTO orders_only_item (channel_id, sku_id, first_asked_at, last_asked_at) VALUES ' . implode(', ', array_fill(0, count($ids), '(?, ?, ?, ?)'))
                // (two calls at the same moment: the second finds the first one's time and leaves it)
                . ' AS new ON DUPLICATE KEY UPDATE last_asked_at = IF(orders_only_item.last_asked_at < ?, new.last_asked_at, orders_only_item.last_asked_at)',
                [...$values, Clock::db($due)],
            ));
        } catch (\Throwable $e) {
            error_log('[cw] items asked for by shop ' . $channelId . ' not noted: ' . get_class($e) . ': ' . $e->getMessage()); // the next call writes it (OI2)
        }
    }

    /**
     * The shops whose link has asked at least once, each with the moment from which an item it asked for counts as on its site now. A shop that is not in
     * it has told CW nothing yet: its pages go by its listings, as before.
     *
     * @return array<int, string> channel id => a UTC moment (Clock::db's form)
     */
    public static function shops(Db $db): array
    {
        $out = [];
        foreach ($db->all("SELECT o.channel_id, DATE_SUB(MAX(o.last_asked_at), INTERVAL " . self::KEPT_HOURS . " HOUR) AS since FROM orders_only_item o "
            . "JOIN channel c ON c.id = o.channel_id AND c.kind = 'orders_only' GROUP BY o.channel_id") as $r) {
            $out[(int) $r['channel_id']] = (string) $r['since'];
        }
        return $out;
    }

    /**
     * Which of these items each shop of shops() asked for, and whether it still does.
     *
     * @param array<int, string> $shops shops()
     * @param list<int> $skuIds
     * @return array<int, array<int, bool>> item id => channel id => on its site now (false: it was, and is not now); no key: never asked for
     */
    public static function of(Db $db, array $shops, array $skuIds): array
    {
        $out = [];
        if ($shops === [] || $skuIds === []) {
            return $out;
        }
        foreach ($db->all('SELECT o.channel_id, o.sku_id, o.last_asked_at, ' . sprintf(self::NOT_OWN, 'o') . ' AS free FROM orders_only_item o WHERE o.sku_id IN (' . self::marks($skuIds) . ')',
            array_values($skuIds)) as $r) {
            $since = $shops[(int) $r['channel_id']] ?? null;
            if ($since !== null) {
                $out[(int) $r['sku_id']][(int) $r['channel_id']] = (int) $r['free'] === 1 && (string) $r['last_asked_at'] >= $since;
            }
        }
        return $out;
    }

    /** @param list<mixed> $list */
    private static function marks(array $list): string
    {
        return implode(',', array_fill(0, count($list), '?'));
    }
}
