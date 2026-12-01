<?php

declare(strict_types=1);

namespace CW\Ops;

use CW\Clock;
use CW\Db;
use DateTimeImmutable;

/**
 * Reads channel_health (one row per site heartbeat, D18) and lists what needs attention
 * (plan §6.3 "CW also alerts centrally from channel_health", §6.2 "a mismatch alerts"). bin/health_alert.php prints them, and since
 * pack F (docs/decisions.md PF10) CW\Ops\Alerts adds CW's own checks and AlertDispatch sends them to a person.
 *
 * Only channels in `shadow` or `live` are expected to report; `off` channels are skipped.
 *   stale          no heartbeat at all, or the newest is older than the threshold (the site
 *                  worker sends one every 60 s, so the default of 180 s = three missed beats)
 *   dead_letters   the newest heartbeat reports more dead-lettered outbox rows than allowed (default: any)
 *   mode_mismatch  the site's own CW_MODE differs from channel.mode (effective = the lower)
 * With $limits (pack F; each a setting alerts.*, checked only when given):
 *   outbox_deep    more messages waiting in the site's outbox than `outbox_depth`
 *   outbox_old     the oldest waiting message is older than `outbox_age` seconds
 *   feed_lag       at its newest heartbeat the site was `feed_lag` seconds or more behind CW's change feed: the time from the first
 *                  change after the last seq it applied to the heartbeat (a change made after the heartbeat is not counted)
 * CW-1145 (0089, docs/decisions.md HY5, HY8): an orders_only shop (Hayati Vapes) reads no feed, so it is never `feed_lag`; it keeps `stale`
 * (its own heartbeat) and adds, in any mode:
 *   hayati_item    item codes its paid orders named that CW could not link (orders_only_exception, open): how many, the units, the
 *                  oldest's age and the codes (a person links or fixes the item; the connector's next commit closes it)
 *   hayati_flagged its newest heartbeat says units the connector flagged for a person (PLAN 6.6: `flagged_units`, `flagged_oldest_age_sec`,
 *                  plain counts in the heartbeat body) and the oldest is older than FLAGGED_ALERT_SEC (60 minutes): an alert each run
 */
final class ChannelHealth
{
    public const STALE_AFTER_SEC = 180;
    /** CW-1145 (PLAN 6.6): units an orders_only connector flagged for a person alert once the oldest is older than this. */
    public const FLAGGED_ALERT_SEC = 3600;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param array{outbox_depth?: int, outbox_age?: int, dead_letters?: int, feed_lag?: int} $limits
     * @return list<array{channel: string, channel_id: int, name: string, mode: string, problem: string, detail: string, data: array<string, int|string|null>}>
     */
    public function problems(?DateTimeImmutable $now = null, int $staleAfterSec = self::STALE_AFTER_SEC, array $limits = []): array
    {
        $now ??= Clock::now();
        $hasKind = \CW\ChannelKind::hasColumn($this->db);
        $rows = $this->db->all(
            'SELECT c.id, c.code, c.name, c.mode, h.received_at, h.site_mode, h.dead_letters, h.outbox_depth, h.outbox_oldest_age_sec, h.last_seq, '
            . ($hasKind ? "CAST(c.kind AS CHAR) AS kind, JSON_EXTRACT(h.payload, '$.flagged_units') AS flagged_units, "
                . "JSON_EXTRACT(h.payload, '$.flagged_oldest_age_sec') AS flagged_age, " : '')
            . '(SELECT sc.created_at FROM stock_change sc WHERE sc.seq > h.last_seq ORDER BY sc.seq LIMIT 1) AS first_unapplied_at '
            . 'FROM channel c LEFT JOIN channel_health h ON h.id = (SELECT MAX(h2.id) FROM channel_health h2 WHERE h2.channel_id = c.id) '
            . "WHERE c.mode <> 'off' ORDER BY c.code",
        );
        $out = $hasKind ? $this->itemExceptions($now) : [];
        foreach ($rows as $r) {
            $code = (string) $r['code'];
            $mode = (string) $r['mode'];
            $ordersOnly = \CW\ChannelKind::fromRow($r) === \CW\ChannelKind::ORDERS_ONLY;
            $base = ['channel' => $code, 'channel_id' => (int) $r['id'], 'name' => (string) $r['name'], 'mode' => $mode];
            if ($r['received_at'] === null) {
                $out[] = $base + ['problem' => 'stale', 'detail' => 'no heartbeat ever received', 'data' => ['age' => null, 'limit' => $staleAfterSec]];
                continue;
            }
            $age = (int) floor(Clock::diff(Clock::fromDb((string) $r['received_at']), $now));
            if ($age > $staleAfterSec) {
                $out[] = $base + ['problem' => 'stale',
                    'detail' => sprintf('last heartbeat %s (%d s ago; threshold %d s)', Clock::iso((string) $r['received_at']), $age, $staleAfterSec),
                    'data' => ['age' => $age, 'limit' => $staleAfterSec]];
            }
            $dead = (int) ($r['dead_letters'] ?? 0);
            $deadMax = $limits['dead_letters'] ?? 0;
            if ($dead > $deadMax) {
                $out[] = $base + ['problem' => 'dead_letters',
                    'detail' => sprintf('%d dead-lettered outbox rows (outbox depth %s, oldest %s s)', $dead, $r['outbox_depth'] ?? '?', $r['outbox_oldest_age_sec'] ?? '?'),
                    'data' => ['dead' => $dead, 'limit' => $deadMax]];
            }
            if (isset($limits['outbox_depth']) && $r['outbox_depth'] !== null && (int) $r['outbox_depth'] > $limits['outbox_depth']) {
                $out[] = $base + ['problem' => 'outbox_deep', 'detail' => sprintf('%d messages waiting in the outbox (limit %d)', (int) $r['outbox_depth'], $limits['outbox_depth']),
                    'data' => ['depth' => (int) $r['outbox_depth'], 'limit' => $limits['outbox_depth']]];
            }
            if (isset($limits['outbox_age']) && $r['outbox_oldest_age_sec'] !== null && (int) $r['outbox_oldest_age_sec'] > $limits['outbox_age']) {
                $out[] = $base + ['problem' => 'outbox_old',
                    'detail' => sprintf('the oldest outbox message is %d s old (limit %d s)', (int) $r['outbox_oldest_age_sec'], $limits['outbox_age']),
                    'data' => ['age' => (int) $r['outbox_oldest_age_sec'], 'limit' => $limits['outbox_age']]];
            }
            if ($ordersOnly && is_numeric($r['flagged_units'] ?? null) && (int) $r['flagged_units'] > 0 && is_numeric($r['flagged_age'] ?? null)
                && (int) $r['flagged_age'] > self::FLAGGED_ALERT_SEC) {
                $out[] = $base + ['problem' => 'hayati_flagged', 'detail' => sprintf('%d units flagged for a person by its connector, the oldest %d min ago (at its last heartbeat)',
                    (int) $r['flagged_units'], intdiv((int) $r['flagged_age'], 60)), 'data' => ['units' => (int) $r['flagged_units'], 'age' => (int) $r['flagged_age']]];
            }
            if (!$ordersOnly && isset($limits['feed_lag']) && $r['first_unapplied_at'] !== null && (string) $r['first_unapplied_at'] <= (string) $r['received_at']) {
                $lag = (int) floor(Clock::diff(Clock::fromDb((string) $r['first_unapplied_at']), Clock::fromDb((string) $r['received_at'])));
                if ($lag >= $limits['feed_lag']) {
                    $out[] = $base + ['problem' => 'feed_lag', 'detail' => sprintf('%d s behind the change feed at its last heartbeat (limit %d s)', $lag, $limits['feed_lag']),
                        'data' => ['lag' => $lag, 'limit' => $limits['feed_lag']]];
                }
            }
            if ($r['site_mode'] !== null && (string) $r['site_mode'] !== $mode) {
                $out[] = $base + ['problem' => 'mode_mismatch',
                    'detail' => "site reports CW_MODE={$r['site_mode']}, CW has {$mode} (the lower one applies)",
                    'data' => ['site_mode' => (string) $r['site_mode']]];
            }
        }
        return $out;
    }

    /**
     * HY5: one `hayati_item` problem per orders_only channel with open staff exceptions (any mode: they are there because the shop's paid
     * orders hold no stock for those codes): the count, the units, the oldest's age in minutes and up to 10 codes, oldest first.
     *
     * @return list<array{channel: string, channel_id: int, name: string, mode: string, problem: string, detail: string, data: array<string, int|string|null>}>
     */
    private function itemExceptions(DateTimeImmutable $now): array
    {
        if ($this->db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders_only_exception'") === null) {
            return [];
        }
        $out = [];
        foreach ($this->db->all("SELECT c.id, c.code, c.name, CAST(c.mode AS CHAR) AS mode, COUNT(*) AS n, SUM(e.units) AS units, MIN(e.first_seen_at) AS oldest "
            . "FROM orders_only_exception e JOIN channel c ON c.id = e.channel_id WHERE e.status = 'open' GROUP BY c.id, c.code, c.name, c.mode ORDER BY c.code") as $r) {
            $codes = array_map('strval', $this->db->column("SELECT DISTINCT item_code FROM orders_only_exception WHERE channel_id = ? AND status = 'open' "
                . 'ORDER BY item_code LIMIT 10', [(int) $r['id']]));
            $age = (int) floor(Clock::diff(Clock::fromDb((string) $r['oldest']), $now) / 60);
            $out[] = ['channel' => (string) $r['code'], 'channel_id' => (int) $r['id'], 'name' => (string) $r['name'], 'mode' => (string) $r['mode'],
                'problem' => 'hayati_item',
                'detail' => sprintf('%d item code(s) on paid orders CW could not link (%d units; oldest %d min ago): %s', (int) $r['n'], (int) $r['units'], $age,
                    implode(', ', $codes)),
                'data' => ['open' => (int) $r['n'], 'units' => (int) $r['units'], 'oldest_min' => $age, 'codes' => implode(',', $codes)]];
        }
        return $out;
    }
}
