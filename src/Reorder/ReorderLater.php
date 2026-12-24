<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Audit;
use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;

/**
 * "Supplier has none" (CW-1303; docs/decisions.md RF5): a product a buyer left off what to buy for 3, 7 or 14 days, because its main supplier has none.
 * One row for a product and THAT supplier (reorder_later), written again when it is pressed again, never deleted.
 *
 * Whether a row still counts is worked out at every read, so nothing has to be cleaned up and nothing can stay hidden by a job that did not run. It stops
 *  - on its day (UK), by itself;
 *  - at once when goods of the product were booked in, or came on their way on a final invoice of ours, after the figures the buyer saw were read
 *    (`seen_at`, less MARGIN seconds: a delivery being booked at that moment was not in them); a delivery or invoice taken back again does not count;
 *  - when another supplier is its main one now (that one may well have it), or it has none;
 *  - when a person says "Show it again now".
 * And it only MARKS the product, never hides it, while ANOTHER supplier we order from brought it in the last ELSEWHERE_DAYS days (`instead`): the shops can
 * have it from there, so out of sight would be the wrong answer.
 *
 * It changes no stock, no amount and no warning: Low-stock warnings and "every product" still show it.
 */
final class ReorderLater
{
    public const DAYS = [3, 7, 14];
    public const ELSEWHERE_DAYS = 90;
    /** Seconds a booking may take between its own time and the moment others can read it. */
    public const MARGIN = 30;
    /** Goods of l's product booked in since: standing, kept, ours (LastBought::STANDING). */
    private const DELIVERED = 'EXISTS (SELECT 1 FROM document_line dl JOIN grn_line gl ON gl.document_id = dl.document_id AND gl.line_no = dl.line_no '
        . "JOIN document d ON d.id = gl.document_id AND d.status = 'posted' AND d.posted_at > DATE_SUB(l.seen_at, INTERVAL " . self::MARGIN . ' SECOND) '
        . 'JOIN goods_receipt gr ON gr.document_id = d.id WHERE dl.sku_id = l.sku_id AND ' . LastBought::STANDING . ')';
    /** Goods of l's product on their way since, on a final invoice of ours (OnTheWay). */
    private const SENT = "EXISTS (SELECT 1 FROM invoice_arrival a JOIN document d ON d.id = a.sinv_document_id AND d.status = 'posted' "
        . 'JOIN supplier_invoice inv ON inv.document_id = d.id AND inv.item_owner IS NULL '
        . "WHERE a.sku_id = l.sku_id AND a.state = 'open' AND a.created_at > DATE_SUB(l.seen_at, INTERVAL " . self::MARGIN . ' SECOND))';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
    }

    /**
     * What counts now, of some products or of all: two reads, however many there are.
     *
     * @param list<int>|null $skus
     * @return array<int, array{supplier_id: int, supplier: string, until: string, on: string, days: int, by: string, hides: bool,
     *   instead: ?array{supplier_id: int, supplier: string, on: string}}> until, on: UK days; by: who pressed it; no key: nothing to say
     */
    public function now(?array $skus = null): array
    {
        if ($skus === []) {
            return [];
        }
        $uk = new \DateTimeZone('Europe/London');
        $want = $skus === null ? null : array_fill_keys($skus, true);
        $out = [];
        foreach ($this->db->all('SELECT l.sku_id, l.supplier_id, s.name, l.days, l.until_on, l.hidden_at, COALESCE(u.display_name, l.hidden_actor) AS who '
            . 'FROM reorder_later l JOIN supplier s ON s.id = l.supplier_id LEFT JOIN staff_user u ON u.id = l.hidden_by '
            . 'JOIN supplier_item si ON si.preferred_sku_id = l.sku_id AND si.supplier_id = l.supplier_id '
            . 'WHERE l.until_on > ? AND NOT ' . self::DELIVERED . ' AND NOT ' . self::SENT . ' ORDER BY l.sku_id', [$this->today()]) as $r) {
            if ($want === null || isset($want[(int) $r['sku_id']])) {
                $out[(int) $r['sku_id']] = ['supplier_id' => (int) $r['supplier_id'], 'supplier' => (string) $r['name'], 'until' => (string) $r['until_on'],
                    'on' => Clock::fromDb((string) $r['hidden_at'])->setTimezone($uk)->format('Y-m-d'), 'days' => (int) $r['days'], 'by' => (string) $r['who'],
                    'hides' => true, 'instead' => null];
            }
        }
        $since = Clock::db(($this->clock)()->modify('-' . self::ELSEWHERE_DAYS . ' days'));
        foreach (array_chunk(array_keys($out), 500) as $chunk) {
            foreach ($this->db->all('SELECT dl.sku_id, gr.supplier_id, s.name, gr.received_at FROM document_line dl JOIN grn_line gl ON gl.document_id = dl.document_id AND gl.line_no = dl.line_no '
                . "JOIN document d ON d.id = gl.document_id AND d.status = 'posted' JOIN goods_receipt gr ON gr.document_id = d.id AND gr.received_at >= ? "
                . "JOIN supplier s ON s.id = gr.supplier_id AND s.status = 'active' WHERE dl.sku_id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ') AND '
                . LastBought::STANDING . ' ORDER BY gr.received_at, gl.document_id', [$since, ...$chunk]) as $r) {
                $h = &$out[(int) $r['sku_id']];
                if ((int) $r['supplier_id'] !== $h['supplier_id']) { // the newest one stays
                    $h['hides'] = false;
                    $h['instead'] = ['supplier_id' => (int) $r['supplier_id'], 'supplier' => (string) $r['name'],
                        'on' => Clock::fromDb((string) $r['received_at'])->setTimezone($uk)->format('Y-m-d')];
                }
                unset($h);
            }
        }
        return $out;
    }

    /** The products a list of what to buy leaves out, of now()'s answer. @param array<int, array{hides: bool}> $now @return list<int> */
    public static function hidden(array $now): array
    {
        return array_keys(array_filter($now, static fn (array $h): bool => $h['hides']));
    }

    /**
     * Leaves a product off what to buy for $days days. $seenAt is when the figures the person looked at were read (the row's `read_at`: ReorderLines::lines()). Refused
     * when the page is behind: another main supplier (later_changed) or goods of it since (later_delivered). The same press twice is one.
     *
     * @return array{sku_id: int, code: string, name: string, supplier: string, until: string, hides: bool, instead: ?array{supplier_id: int, supplier: string, on: string}}
     */
    public function hide(Caller $caller, int $skuId, int $supplierId, int $days, string $seenAt): array
    {
        $now = ($this->clock)();
        $seen = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D', $seenAt) === 1 ? \DateTimeImmutable::createFromFormat(Clock::DB, $seenAt, Clock::utc()) : false;
        if (!in_array($days, self::DAYS, true) || $seen === false || Clock::db($seen) !== $seenAt || $seen > $now->modify('+1 minute')) {
            throw new CwException('bad_later', 'hide a product for 3, 7 or 14 days, from a list that was just read', 422);
        }
        return $this->db->transaction(function (Db $db) use ($caller, $skuId, $supplierId, $days, $seenAt, $now): array {
            (new ReorderSettings($db))->manager($caller);
            $sku = $this->product($db, $skuId);
            $main = $db->value('SELECT supplier_id FROM supplier_item WHERE preferred_sku_id = ?', [$skuId]);
            if ($main === null || (int) $main !== $supplierId) {
                throw new CwException('later_changed', 'its main supplier changed: look at it again', 409, ['sku_id' => $skuId]);
            }
            $gone = (array) $db->one('SELECT ' . self::DELIVERED . ' AS delivered, ' . self::SENT . ' AS sent FROM (SELECT CAST(? AS UNSIGNED) AS sku_id, CAST(? AS DATETIME(6)) AS seen_at) l',
                [$skuId, $seenAt]);
            if ((int) $gone['delivered'] === 1 || (int) $gone['sent'] === 1) {
                throw new CwException('later_delivered', 'goods of it were booked, or are on their way, since this list was worked out: look at it again', 409, ['sku_id' => $skuId]);
            }
            $until = $this->today($days);
            $old = $db->one('SELECT days, until_on, seen_at, hidden_by FROM reorder_later WHERE sku_id = ? AND supplier_id = ? FOR UPDATE', [$skuId, $supplierId]);
            if ($old === null || [(int) $old['days'], (string) $old['until_on'], (string) $old['seen_at'], (int) $old['hidden_by']] !== [$days, $until, $seenAt, $caller->staffUserId]) {
                $db->exec('INSERT INTO reorder_later (sku_id, supplier_id, days, until_on, seen_at, hidden_at, hidden_by, hidden_actor) VALUES (?, ?, ?, ?, ?, ?, ?, ?) AS new '
                    . 'ON DUPLICATE KEY UPDATE days = new.days, until_on = new.until_on, seen_at = new.seen_at, hidden_at = new.hidden_at, hidden_by = new.hidden_by, '
                    . 'hidden_actor = new.hidden_actor', [$skuId, $supplierId, $days, $until, $seenAt, Clock::db($now), $caller->staffUserId, $caller->actor]);
                Audit::write($db, $caller, 'reorder.later', 'sku', (string) $skuId, null, ['supplier_id' => $supplierId, 'days' => $days, 'until' => $until, 'seen_at' => $seenAt]);
            }
            $h = $this->now([$skuId])[$skuId] ?? null;
            return $sku + ['supplier' => (string) $db->value('SELECT name FROM supplier WHERE id = ?', [$supplierId]), 'until' => $until, 'hides' => $h['hides'] ?? false,
                'instead' => $h['instead'] ?? null];
        });
    }

    /**
     * "Show it again now": what was said of $supplierId, the supplier the person saw, ends today; a product that is back already stays as it is. Something said
     * since of another main supplier is not the person's to end from that page: 409 again_changed, nothing changed.
     *
     * @return array{sku_id: int, code: string, name: string}
     */
    public function again(Caller $caller, int $skuId, int $supplierId): array
    {
        return $this->db->transaction(function (Db $db) use ($caller, $skuId, $supplierId): array {
            (new ReorderSettings($db))->manager($caller);
            $sku = $this->product($db, $skuId);
            $h = $this->now([$skuId])[$skuId] ?? null;
            if ($h !== null && $h['supplier_id'] !== $supplierId) {
                throw new CwException('again_changed', 'its main supplier changed: look at it again', 409, ['sku_id' => $skuId]);
            }
            $today = $this->today();
            if ($db->exec('UPDATE reorder_later SET until_on = ? WHERE sku_id = ? AND supplier_id = ? AND until_on > ?', [$today, $skuId, $supplierId, $today]) > 0) {
                Audit::write($db, $caller, 'reorder.later_end', 'sku', (string) $skuId, null, ['supplier_id' => $supplierId, 'until' => $today]);
            }
            return $sku;
        });
    }

    /** @return array{sku_id: int, code: string, name: string} */
    private function product(Db $db, int $skuId): array
    {
        $r = $db->one('SELECT id, code, name FROM sku WHERE id = ? FOR SHARE', [$skuId]) ?? throw new CwException('unknown_item', 'no such item', 404);
        return ['sku_id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name']];
    }

    /** The UK day today, or some days on. */
    private function today(int $plus = 0): string
    {
        return ($this->clock)()->setTimezone(new \DateTimeZone('Europe/London'))->modify("+{$plus} days")->format('Y-m-d');
    }
}
