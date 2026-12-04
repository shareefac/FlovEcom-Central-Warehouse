<?php

declare(strict_types=1);

namespace CW\Counts;

use CW\Audit;
use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Queues\QueueRules;
use CW\Reservations;

/**
 * Inventory › Counts › Count today (the swap release, docs/decisions.md SW18-SW20; DESIGN D4; CW-1217 in part): the owner's count list.
 *
 *  1. the open "not on the shelf" marks (count_review source not_on_shelf, Reservations::markNotOnShelf: one open per warehouse and item): the
 *     item, the warehouse, what CW holds on the shelf there now and on its way, how many times it was reported, the first and the last report
 *     (when, which shop, which order);
 *  2. "Below zero now": the items whose stock figure is below zero at a selling warehouse, read from stock_balance (never from the old
 *     negative_on_hand marks, which are left alone).
 *
 * A mark closes by itself when a count of that item at that warehouse is booked (Movements::count, in the count's own transaction:
 * resolution `counted`); a person who can count may clear it with a note (clear(): resolution `cleared`, audited). Reads: ONE statement for the
 * marks (ix_count_review_open, then each mark's item, warehouse and balance by their keys), ONE for the shop names, two for "below zero now".
 */
final class CountToday
{
    /** The most marks one page lists (newest first); the page says when there are more. */
    public const PAGE = 200;
    /** The most "below zero now" rows the page lists (the lowest first). */
    public const BELOW_MAX = 200;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
    }

    /**
     * The open marks, newest first: id, warehouse, item (sku_id, code, name), on hand and on its way there now, times reported, the first and the
     * last report ({at, channel_id, store, order_ref, unit_id}).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function marks(): array
    {
        $stores = $this->stores();
        $rows = [];
        foreach ($this->db->all('SELECT r.id, r.warehouse_id, w.name AS warehouse, r.sku_id, s.code, s.name, CAST(r.detail AS CHAR) AS detail, r.created_at, '
            . 'COALESCE(b.on_hand, 0) AS on_hand, COALESCE(b.incoming, 0) AS incoming, COALESCE(b.allocated, 0) AS allocated '
            . 'FROM count_review r FORCE INDEX (ix_count_review_open) JOIN sku s ON s.id = r.sku_id JOIN warehouse w ON w.id = r.warehouse_id '
            . 'LEFT JOIN stock_balance b ON b.warehouse_id = r.warehouse_id AND b.sku_id = r.sku_id '
            . "WHERE r.status = 'open' AND r.source = ? ORDER BY r.id DESC LIMIT " . (self::PAGE + 1), [Reservations::REVIEW_NOT_ON_SHELF]) as $r) {
            $d = json_decode((string) $r['detail'], true);
            $d = is_array($d) ? $d : [];
            $report = static function (mixed $x) use ($stores): ?array {
                if (!is_array($x)) {
                    return null;
                }
                $ch = isset($x['channel_id']) ? (int) $x['channel_id'] : null;
                return ['at' => isset($x['at']) ? (string) $x['at'] : null, 'channel_id' => $ch, 'store' => $ch === null ? null : ($stores[$ch]['name'] ?? null),
                    'store_code' => $ch === null ? null : ($stores[$ch]['code'] ?? null),
                    'order_ref' => isset($x['order_ref']) ? (string) $x['order_ref'] : null, 'unit_id' => isset($x['unit_id']) ? (string) $x['unit_id'] : null];
            };
            $rows[] = ['id' => (int) $r['id'], 'warehouse_id' => (int) $r['warehouse_id'], 'warehouse' => (string) $r['warehouse'], 'sku_id' => (int) $r['sku_id'],
                'code' => (string) $r['code'], 'name' => (string) $r['name'], 'on_hand' => (int) $r['on_hand'], 'incoming' => (int) $r['incoming'],
                'allocated' => (int) $r['allocated'], 'times' => max(1, (int) ($d['times'] ?? 1)), 'first' => $report($d['first'] ?? null),
                'last' => $report($d['last'] ?? null), 'created_at' => (string) $r['created_at']];
        }
        $total = count($rows) > self::PAGE ? $this->openCount() : count($rows);
        return ['rows' => array_slice($rows, 0, self::PAGE), 'total' => $total];
    }

    /**
     * "Below zero now": the items whose on hand is below zero at a selling warehouse (stock_balance; not the old negative_on_hand marks), the
     * lowest first, at most BELOW_MAX, and how many there are.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function belowZero(): array
    {
        $rows = array_map(static fn (array $r): array => ['warehouse_id' => (int) $r['warehouse_id'], 'warehouse' => (string) $r['warehouse'], 'sku_id' => (int) $r['sku_id'],
            'code' => (string) $r['code'], 'name' => (string) $r['name'], 'on_hand' => (int) $r['on_hand'], 'incoming' => (int) $r['incoming']],
            $this->db->all('SELECT b.warehouse_id, w.name AS warehouse, b.sku_id, s.code, s.name, b.on_hand, b.incoming FROM stock_balance b '
                . 'JOIN warehouse w ON w.id = b.warehouse_id AND w.is_sellable = 1 JOIN sku s ON s.id = b.sku_id WHERE b.on_hand < 0 '
                . 'ORDER BY b.on_hand, b.warehouse_id, b.sku_id LIMIT ' . self::BELOW_MAX));
        $total = count($rows) < self::BELOW_MAX ? count($rows) : (int) $this->db->value('SELECT COUNT(*) FROM stock_balance b JOIN warehouse w ON w.id = b.warehouse_id '
            . 'AND w.is_sellable = 1 WHERE b.on_hand < 0');
        return ['rows' => $rows, 'total' => $total];
    }

    /** The open marks (the menu badge and Home's card). */
    /**
     * Doubtful stock's menu count (StockDoubt::openCount(), every store) and Count today's (openCount()) in ONE statement: every page of a person
     * who counts shows both (Ui\Context::badges()), so no page costs a statement more than before this release (the full suite's page budgets,
     * docs/decisions.md SW40).
     *
     * @return array{0: int, 1: int} the open stock_doubt rows, the open not_on_shelf marks
     */
    public static function withDoubt(Db $db): array
    {
        $r = $db->one("SELECT (SELECT COUNT(*) FROM stock_doubt WHERE status = 'open') AS doubt, "
            . "(SELECT COUNT(*) FROM count_review FORCE INDEX (ix_count_review_open) WHERE status = 'open' AND source = ?) AS today", [Reservations::REVIEW_NOT_ON_SHELF]);
        return [(int) ($r['doubt'] ?? 0), (int) ($r['today'] ?? 0)];
    }

    public function openCount(): int
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM count_review FORCE INDEX (ix_count_review_open) WHERE status = 'open' AND source = ?",
            [Reservations::REVIEW_NOT_ON_SHELF]);
    }

    /**
     * A person who can count clears a mark with a note (3-500 characters): resolution `cleared`, who, when, the note; its key retired so the next
     * report opens a new mark; audited. The permission is checked before and again under the row's lock (CountSheets::mayCount: doc.CNT.post,
     * never admin). The same person clearing it again with the same note (a double click) is no second effect; anyone else on a closed mark: 409.
     */
    public function clear(Caller $caller, int $id, string $note): void
    {
        $note = QueueRules::note($note);
        CountSheets::mayCount($this->db, $caller);
        $this->db->transaction(function (Db $db) use ($caller, $id, $note): void {
            $row = $db->one('SELECT id, warehouse_id, sku_id, CAST(status AS CHAR) AS status, resolution, resolved_by, note FROM count_review WHERE id = ? AND source = ? FOR UPDATE',
                [$id, Reservations::REVIEW_NOT_ON_SHELF]) ?? throw new CwException('unknown_mark', 'there is no such item on the count list', 404);
            CountSheets::mayCount($db, $caller); // who, again, now that the row is held
            if ($row['status'] !== 'open') {
                if ($row['resolution'] === 'cleared' && $row['resolved_by'] !== null && (int) $row['resolved_by'] === $caller->staffUserId && $row['note'] === $note) {
                    return; // the same answer again: nothing more happens
                }
                throw new CwException('mark_closed', "this item is off the count list already ({$row['resolution']})", 409, ['resolution' => $row['resolution']]);
            }
            $db->exec("UPDATE count_review SET status = 'dismissed', resolution = 'cleared', resolved_by = ?, resolved_at = ?, note = ?, dedupe_key = CONCAT(dedupe_key, '#', id) "
                . "WHERE id = ? AND status = 'open'", [$caller->staffUserId, Clock::db(($this->clock)()), $note, $id]);
            Audit::write($db, $caller, 'count_today.clear', 'count_review', (string) $id, null, ['warehouse_id' => (int) $row['warehouse_id'],
                'sku_id' => (int) $row['sku_id'], 'note' => $note]);
        });
    }

    /** @return array<int, array{code: string, name: string}> every shop by id (one read) */
    private function stores(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT id, code, name FROM channel') as $c) {
            $out[(int) $c['id']] = ['code' => (string) $c['code'], 'name' => (string) $c['name']];
        }
        return $out;
    }
}
