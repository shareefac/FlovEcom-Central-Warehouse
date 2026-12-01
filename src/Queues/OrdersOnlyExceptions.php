<?php

declare(strict_types=1);

namespace CW\Queues;

use CW\Audit;
use CW\Auth\Permissions;
use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Staff\StaffRoles;

/**
 * CW-1145 (0089; docs/decisions.md HY5): the staff exceptions of an orders_only shop (Hayati Vapes): item codes its paid orders named that
 * CW could not link (no such item, a shop's own item), so no stock is held for those units. Store listings > More > Shop items not linked.
 *
 *   list()   the open ones oldest first, or the closed ones newest first (with how and by whom), at most $limit.
 *   close()  by hand, with a typed reason of REASON_MIN to REASON_MAX characters, by a holder of mapping_lead or manager only (re-read in
 *            the transaction, as every service checks its people: StaffRoles::active; a mixed limited set holds nothing), the row FOR UPDATE,
 *            open only (409 not_open), audited `orders_only_exception.close`. A closed exception never reopens: a new problem opens a new row.
 * They also close by themselves (Reservations): when the code links on a later commit (`linked`) or every unit of their order is cancelled
 * (`cancelled`).
 */
final class OrdersOnlyExceptions
{
    /** Who may close one by hand (the lead, 1 Dec 2026: "holders of mapping_lead or manager only"). */
    public const CLOSERS = ['mapping_lead', 'manager'];
    public const REASON_MIN = 10;
    public const REASON_MAX = 191;
    public const PAGE = 100;

    public function __construct(private readonly Db $db)
    {
    }

    public function openCount(): int
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM orders_only_exception WHERE status = 'open'");
    }

    /** Whether these roles may close an exception by hand. @param list<string> $roles */
    public static function mayClose(array $roles): bool
    {
        return array_intersect($roles, self::CLOSERS) !== [] && !Permissions::mixedLimited($roles);
    }

    /**
     * @return list<array{id: int, channel: string, order_key: string, order_ref: string, seen: int, item_code: string, reason: string, units: int, status: string,
     *     first_seen_at: string, last_seen_at: string, closed_at: ?string, closed_how: ?string, closed_note: ?string, closed_by: ?string}>
     */
    public function list(string $status = 'open', int $limit = self::PAGE): array
    {
        $open = $status !== 'closed';
        $rows = $this->db->all('SELECT e.id, c.name AS channel, e.order_key, e.order_ref, e.seen, e.item_code, e.reason, e.units, CAST(e.status AS CHAR) AS status, e.first_seen_at, '
            . 'e.last_seen_at, e.closed_at, CAST(e.closed_how AS CHAR) AS closed_how, e.closed_note, u.display_name AS closed_by FROM orders_only_exception e '
            . 'JOIN channel c ON c.id = e.channel_id LEFT JOIN staff_user u ON u.id = e.closed_by WHERE e.status = ? '
            . 'ORDER BY ' . ($open ? 'e.first_seen_at, e.id' : 'e.closed_at DESC, e.id DESC') . ' LIMIT ' . max(1, min(1000, $limit)), [$open ? 'open' : 'closed']);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'channel' => (string) $r['channel'], 'order_key' => (string) $r['order_key'],
            'order_ref' => (string) $r['order_ref'], 'seen' => (int) $r['seen'],
            'item_code' => (string) $r['item_code'], 'reason' => (string) $r['reason'], 'units' => (int) $r['units'], 'status' => (string) $r['status'],
            'first_seen_at' => (string) $r['first_seen_at'], 'last_seen_at' => (string) $r['last_seen_at'],
            'closed_at' => $r['closed_at'] === null ? null : (string) $r['closed_at'], 'closed_how' => $r['closed_how'] === null ? null : (string) $r['closed_how'],
            'closed_note' => $r['closed_note'] === null ? null : (string) $r['closed_note'], 'closed_by' => $r['closed_by'] === null ? null : (string) $r['closed_by']], $rows);
    }

    /** Closes one open exception by hand (class docblock). 403 not_allowed, 400 bad_reason, 404 unknown_exception, 409 not_open. */
    public function close(Caller $caller, int $id, string $reason): void
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
        if (mb_strlen($reason) < self::REASON_MIN || mb_strlen($reason) > self::REASON_MAX) {
            throw new CwException('bad_reason', 'Say in ' . self::REASON_MIN . ' to ' . self::REASON_MAX . ' characters why it is closed.', 400, ['field' => 'reason']);
        }
        $this->db->transaction(function (Db $db) use ($caller, $id, $reason): void {
            if ($caller->staffUserId === null || !self::mayClose(StaffRoles::active($db, $caller->staffUserId))) {
                throw new CwException('not_allowed', 'a matching lead or a manager closes a shop item that is not linked', 403);
            }
            $row = $db->one('SELECT id, channel_id, order_key, order_ref, item_code, reason, units, CAST(status AS CHAR) AS status FROM orders_only_exception WHERE id = ? FOR UPDATE', [$id])
                ?? throw new CwException('unknown_exception', 'there is no such shop item', 404);
            if ($row['status'] !== 'open') {
                throw new CwException('not_open', 'it is closed already', 409);
            }
            $db->exec("UPDATE orders_only_exception SET status = 'closed', closed_at = ?, closed_how = 'person', closed_by = ?, closed_note = ? WHERE id = ?",
                [Clock::db(Clock::now()), $caller->staffUserId, $reason, $id]);
            Audit::write($db, $caller, 'orders_only_exception.close', 'orders_only_exception', (string) $id, null, ['channel_id' => (int) $row['channel_id'],
                'order' => (string) $row['order_key'], 'order_ref' => (string) $row['order_ref'], 'item_code' => (string) $row['item_code'], 'why_open' => (string) $row['reason'],
                'units' => (int) $row['units'], 'reason' => $reason]);
        });
    }
}
