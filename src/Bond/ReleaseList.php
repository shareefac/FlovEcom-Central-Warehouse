<?php

declare(strict_types=1);

namespace CW\Bond;

use CW\Clock;
use CW\Db;
use CW\Settings;
use DateTimeImmutable;

/**
 * The release list (CW-1279 B2; PLAN s7, R3-8, R3-9; Codex round 2 #15; docs/decisions.md BWS8): the accepted risk of "the websites show both
 * buildings" made visible. Orders reserve, ship, cancel and return only here (MAIN); when the shops sold units the bond holds, MAIN's free figure
 * goes below 0 and the paid orders wait for a TAKE-OUT. Per item the bond holds (BOND on hand > 0), read only, no lock:
 *
 *   paid_short     units of PAID orders here not covered by what is here: paidShort() = max(0, allocated - max(0, on hand));
 *   packs_waiting  the paid packs (reservation units, each units_per_item: whole packs, R3-8) that what is here cannot pack, judged oldest paid
 *                  first: a pack fits only whole (a ten-pack with 5 here waits; the singles after it are packed from the 5);
 *   orders         the waiting paid orders, oldest first (shop, order, when paid, packs, units);
 *   holds_short    units of unpaid checkout holds not covered after the paid ones: shown apart, never suggested (they may never be paid);
 *   deficit        MAIN on hand below 0 (records say fewer than nothing: a dispatch with nothing recorded here): apart, never suggested (count
 *                  here first: a take-out would hide it);
 *   suggest        min(releasable(), the bond's on hand): what the page offers to take out; the keeper picks the places (places: where it is).
 *                  releasable() = paid_short, but nothing while on hand here is below 0 (fix round 2, #2, BW43): the cap a take-out started from
 *                  this list re-reads under the MAIN lock (BondService::takeOut, fromReleaseList: R3-9; 409 over_shortage / deficit_here), so two
 *                  lists open at once never take out twice for the same orders, and a deficit is never filled by a take-out of the list;
 *
 * health() is bin/health_alert.php's BOND_RELEASE_WAITING: a paid order waiting longer than bond.release_alert_hours for a take-out.
 * Reads: the items with their balances here (one statement), their places (one per 1,000 items), and the paid units of each SHORT item only
 * (ix_reservation_unit_sku_state).
 */
final class ReleaseList
{
    /** Waiting orders listed per item at most (the page shows the oldest). */
    public const ORDERS_PER_ITEM = 50;
    /** The alert's kind (alert_state.kind; health_alert prints it upper case). */
    public const ALERT = 'bond_release_waiting';

    /** @var \Closure(): DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): DateTimeImmutable)|null $clock CW's clock (tests pin it) */
    public function __construct(private readonly Db $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => Clock::now();
    }

    /** The paid shortage here of one item, in units: the units of paid orders here not covered by what is here (shown on the list). */
    public static function paidShort(int $onHand, int $allocated): int
    {
        return max(0, $allocated - max(0, $onHand));
    }

    /**
     * THE units the list suggests and a take-out started from it may bring (the cap of R3-9: BondService::takeOut reads the same under the MAIN
     * lock). Fix round 2 (#2, docs/decisions.md BW43): nothing while the records here are below 0. A take-out raises on hand here; with a deficit
     * it would fill the deficit first, the same paid orders would read short again and a second take-out would release the same shortage twice
     * (MAIN -5, 5 paid: two take-outs of 5 for 5 paid units). The deficit is shown apart and put right by a count here; then the paid shortage.
     */
    public static function releasable(int $onHand, int $allocated): int
    {
        return $onHand < 0 ? 0 : self::paidShort($onHand, $allocated);
    }

    /**
     * The list (class docblock): every item the bond holds, or only $skuId (listed while the bond has its balance, 0 included). Waiting items first
     * (the oldest waiting order first), then by code.
     *
     * @return array{bond: ?array{id: int, code: string}, shown: bool, at: string, items: list<array<string, mixed>>}
     */
    public function items(?int $skuId = null, int $ordersPerItem = self::ORDERS_PER_ITEM): array
    {
        $at = (string) Clock::iso(Clock::db(($this->clock)()->setTimezone(Clock::utc())));
        $bond = BondService::bondWarehouse($this->db);
        if ($bond === null) {
            return ['bond' => null, 'shown' => false, 'at' => $at, 'items' => []];
        }
        $here = (int) $this->db->value('SELECT id FROM warehouse WHERE code = ?', [BondGuard::HERE]);
        $rows = $this->db->all('SELECT s.id, s.code, s.name, b.on_hand AS bond_on_hand, COALESCE(m.on_hand, 0) AS on_hand, COALESCE(m.allocated, 0) AS allocated, '
            . 'COALESCE(m.held, 0) AS held, COALESCE(m.incoming, 0) AS incoming FROM stock_balance b JOIN sku s ON s.id = b.sku_id '
            . 'LEFT JOIN stock_balance m ON m.warehouse_id = ? AND m.sku_id = b.sku_id WHERE b.warehouse_id = ? '
            . ($skuId === null ? 'AND b.on_hand > 0 ' : 'AND b.sku_id = ? ') . 'ORDER BY s.code',
            [$here, $bond['id'], ...($skuId === null ? [] : [$skuId])]);
        // The places of every listed item in one read (never one per item), in the walking order (CW-1283: bond_place.sort_key).
        $places = [];
        foreach (array_chunk(array_map(static fn (array $r): int => (int) $r['id'], $rows), 1000) as $chunk) {
            foreach ($this->db->all('SELECT s.sku_id, p.id, p.code, p.name, s.qty FROM bond_stock s JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? AND s.qty > 0 '
                . 'AND s.sku_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY s.sku_id, p.sort_key, p.id', [$bond['id'], ...$chunk]) as $p) {
                $places[(int) $p['sku_id']][] = ['place_id' => (int) $p['id'], 'code' => (string) $p['code'], 'name' => (string) $p['name'], 'qty' => (int) $p['qty']];
            }
        }
        $items = [];
        foreach ($rows as $r) {
            $sku = (int) $r['id'];
            $m = ['on_hand' => (int) $r['on_hand'], 'allocated' => (int) $r['allocated'], 'held' => (int) $r['held'], 'incoming' => (int) $r['incoming']];
            $bondOnHand = (int) $r['bond_on_hand'];
            $paid = self::paidShort($m['on_hand'], $m['allocated']);
            $waiting = $paid > 0 ? self::waiting($this->db, $here, $sku, $m['on_hand']) : [];
            $items[] = [
                'sku_id' => $sku, 'code' => (string) $r['code'], 'name' => (string) $r['name'], 'here' => $m, 'bond_on_hand' => $bondOnHand,
                'paid_short' => $paid,
                'packs_waiting' => array_sum(array_column($waiting, 'packs')),
                'holds_short' => max(0, $m['allocated'] + $m['held'] - max(0, $m['on_hand'])) - $paid,
                'deficit' => max(0, -$m['on_hand']),
                'suggest' => min(self::releasable($m['on_hand'], $m['allocated']), max(0, $bondOnHand)),
                'oldest_waiting_at' => $waiting === [] ? null : $waiting[0]['committed_at'],
                'orders' => array_slice($waiting, 0, max(0, $ordersPerItem)),
                'places' => $places[$sku] ?? [],
            ];
        }
        usort($items, static fn (array $a, array $b): int => [$a['oldest_waiting_at'] === null, $a['oldest_waiting_at'] ?? '', $a['code']]
            <=> [$b['oldest_waiting_at'] === null, $b['oldest_waiting_at'] ?? '', $b['code']]);
        return ['bond' => ['id' => $bond['id'], 'code' => $bond['code']], 'shown' => BondSwitch::isOn($this->db), 'at' => $at, 'items' => $items];
    }

    /**
     * BOND_RELEASE_WAITING (bin/health_alert.php, Ops\Alerts): one problem while any item the bond holds has a paid order here waiting longer than
     * bond.release_alert_hours (from when it was paid). Quiet with no bond warehouse. data: items (how many), oldest_hours, limit, codes (the
     * first five, oldest first).
     *
     * @return list<array{key: string, kind: string, channel: null, channel_id: null, name: null, mode: null, detail: string, data: array<string, int|string|null>}>
     */
    public static function health(Db $db, DateTimeImmutable $now): array
    {
        $bond = BondService::bondWarehouse($db);
        if ($bond === null) {
            return [];
        }
        $limit = max(1, Settings::number($db, 'bond.release_alert_hours', 4));
        $here = (int) $db->value('SELECT id FROM warehouse WHERE code = ?', [BondGuard::HERE]);
        $late = [];
        foreach ($db->all('SELECT m.sku_id, m.on_hand, s.code FROM stock_balance b JOIN stock_balance m ON m.warehouse_id = ? AND m.sku_id = b.sku_id '
            . 'JOIN sku s ON s.id = b.sku_id WHERE b.warehouse_id = ? AND b.on_hand > 0 AND m.allocated > GREATEST(m.on_hand, 0) ORDER BY m.sku_id', [$here, $bond['id']]) as $r) {
            $waiting = self::waiting($db, $here, (int) $r['sku_id'], (int) $r['on_hand']);
            if ($waiting === [] || $waiting[0]['committed_at'] === '') {
                continue;
            }
            $hours = intdiv(max(0, $now->getTimestamp() - (new DateTimeImmutable($waiting[0]['committed_at']))->getTimestamp()), 3600);
            if ($hours >= $limit) {
                $late[] = ['code' => (string) $r['code'], 'hours' => $hours];
            }
        }
        if ($late === []) {
            return [];
        }
        usort($late, static fn (array $a, array $b): int => [$b['hours'], $a['code']] <=> [$a['hours'], $b['code']]);
        $codes = implode(', ', array_column(array_slice($late, 0, 5), 'code'));
        return [['key' => self::ALERT, 'kind' => self::ALERT, 'channel' => null, 'channel_id' => null, 'name' => null, 'mode' => null,
            'detail' => sprintf('%d item(s) in the bond have paid orders waiting more than %d hours for a take-out (the oldest %d hours): %s. Take them out on '
                . 'Bond > Release list.', count($late), $limit, $late[0]['hours'], $codes),
            'data' => ['items' => count($late), 'oldest_hours' => $late[0]['hours'], 'limit' => $limit, 'codes' => $codes]]];
    }

    /**
     * The paid orders here of one item that what is here cannot pack (whole packs, oldest paid first; a pack that does not fit waits and the
     * smaller ones after it may still fit), grouped per order in the order they were paid.
     *
     * @return list<array{channel: string, order_ref: string, committed_at: string, packs: int, units: int}>
     */
    private static function waiting(Db $db, int $here, int $sku, int $onHand): array
    {
        $left = max(0, $onHand);
        $out = [];
        foreach ($db->all("SELECT ru.channel_id, c.code, r.order_ref, r.committed_at, ru.units_per_item AS u FROM reservation_unit ru "
            . 'JOIN reservation r ON r.id = ru.reservation_id JOIN channel c ON c.id = ru.channel_id '
            . "WHERE ru.sku_id = ? AND ru.warehouse_id = ? AND ru.state = 'allocated' ORDER BY r.committed_at, r.id, ru.unit_id", [$sku, $here]) as $u) {
            $size = max(1, (int) $u['u']);
            if ($size <= $left) {
                $left -= $size;
                continue;
            }
            $k = $u['channel_id'] . "\0" . $u['order_ref'];
            $out[$k] ??= ['channel' => (string) $u['code'], 'order_ref' => (string) $u['order_ref'],
                'committed_at' => (string) Clock::iso($u['committed_at'] === null ? null : (string) $u['committed_at']), 'packs' => 0, 'units' => 0];
            $out[$k]['packs']++;
            $out[$k]['units'] += $size;
        }
        return array_values($out);
    }
}
