<?php

declare(strict_types=1);

namespace CW;

/**
 * Per-listing availability and the change feed (plan §3 GET /v1/changes, /v1/availability,
 * snapshot; §4 "values, not deltas").
 *
 * A listing view: link status, central code, policy, u, available, state, version.
 *   available = floor(SUM over the channel's sellable warehouse(s) of (on_hand + incoming - allocated - held) / u)
 *               (incoming: the units of final supplier invoices on their way, pack J PJ1)
 *               (null when the listing is not linked; 0 when the item has no balance yet)
 *   state     = unlinked | legacy (whatever the listing's status, R8) | stopped (policy stopped,
 *               or the listing is quarantined) | in_stock (available >= 1) | out_of_stock (strict)
 *               | backorder (backorder item)
 *   version   = MAX(seq) of the stock_change rows that affect the listing (D38): rows for the
 *               listing itself, for its item (sku rows), for its channel, and global rows.
 *   site      = what the site stock writer writes for the listing (IM10; SiteWriter\SiteView): writer (the site's switch is on
 *               and the listing linked), qty, mode, backorders, low_stock_threshold, why, meaning; on /v1/changes pages also
 *               moves (the item's non-sale movements behind the change). The switch, a per-site mode, a threshold and a block of
 *               the item card all write feed rows, so a listing's version moves with its `site` values too.
 *
 * Values are read AFTER the versions, so a value is never older than its version; a site applies
 * a value only when its version is newer than the one it holds.
 */
final class Availability
{
    public const STATES = ['in_stock', 'out_of_stock', 'backorder', 'stopped', 'unlinked', 'legacy'];
    public const DEFAULT_OVERLAP_SEC = 10;
    public const MAX_CHANGE_ROWS = 5000;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * Current values for some of a channel's variants (the cart pre-check). Unknown variants are
     * returned as unlinked with version 0.
     *
     * @param list<string|int> $variantIds
     * @return list<array<string, mixed>>
     */
    public function forVariants(int $channelId, array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_map('strval', $variantIds)));
        if ($variantIds === []) {
            return [];
        }
        $ids = [];
        $known = [];
        foreach (array_chunk($variantIds, 1000) as $chunk) {
            foreach ($this->db->all(
                'SELECT id, external_variant_id FROM channel_listing WHERE channel_id = ? AND external_variant_id IN ('
                . self::marks($chunk) . ')',
                [$channelId, ...$chunk],
            ) as $r) {
                $ids[] = (int) $r['id'];
                $known[(string) $r['external_variant_id']] = true;
            }
        }
        $out = $this->views($channelId, $ids);
        foreach ($variantIds as $v) {
            if (!isset($known[$v])) {
                $out[] = ['variant_id' => $v, 'listing_id' => null, 'link' => 'unknown', 'sku_code' => null, 'policy' => null,
                    'units_per_item' => 1, 'available' => null, 'state' => 'unlinked', 'version' => 0, 'site' => ['writer' => false, 'why' => 'unlinked']];
            }
        }
        return $out;
    }

    /**
     * The swap release (POST /v1/stock/peek; docs/decisions.md SW21-SW23): per variant of $channelId, what CW holds on the shelf (on_hand,
     * signed) and on its way (incoming, 0 or more), each in LISTING units (floor(central units / units_per_item), as `available`), summed over
     * the channel's sellable warehouse(s): the packing shelf, ONLY where the channel sells from, never the bond it may show (CW-1279 B2: so
     * `available` may be larger than shelf + on_way by the bond's units; a packer picks only what is here); both null for a variant that is not
     * linked (no listing of THIS channel: another store's variant is none of its; a listing not mapped or quarantined). ONE statement (uq_channel_listing_variant, then each linked item's
     * balances by their primary key), no lock, nothing written. In the order asked.
     *
     * @param list<string> $variantIds at most 200 (the controller's limit)
     * @return list<array{variant_id: string, shelf: ?int, on_way: ?int}>
     */
    public function peek(int $channelId, array $variantIds): array
    {
        $variantIds = array_values(array_unique(array_map('strval', $variantIds)));
        if ($variantIds === []) {
            return [];
        }
        $found = [];
        foreach ($this->db->all(
            "SELECT cl.external_variant_id AS v, cl.units_per_item AS u, IF(cl.status IN ('mapped', 'quarantined') AND cl.sku_id IS NOT NULL, 1, 0) AS linked, "
            . 'COALESCE(SUM(b.on_hand), 0) AS shelf, COALESCE(SUM(b.incoming), 0) AS on_way FROM channel_listing cl '
            . 'LEFT JOIN channel_warehouse cw ON cw.channel_id = cl.channel_id AND cw.is_sellable = 1 '
            . "LEFT JOIN stock_balance b ON b.warehouse_id = cw.warehouse_id AND b.sku_id = cl.sku_id AND cl.status IN ('mapped', 'quarantined') "
            . 'WHERE cl.channel_id = ? AND cl.external_variant_id IN (' . self::marks($variantIds) . ') GROUP BY cl.id, cl.external_variant_id, cl.units_per_item, cl.status, cl.sku_id',
            [$channelId, ...$variantIds],
        ) as $r) {
            $u = max(1, (int) $r['u']);
            $found[strtolower((string) $r['v'])] = (int) $r['linked'] === 1
                ? ['shelf' => Reservations::listingUnits((int) $r['shelf'], $u), 'on_way' => Reservations::listingUnits(max(0, (int) $r['on_way']), $u)]
                : ['shelf' => null, 'on_way' => null];
        }
        $out = [];
        foreach ($variantIds as $v) {
            $out[] = ['variant_id' => $v] + ($found[strtolower($v)] ?? ['shelf' => null, 'on_way' => null]);
        }
        return $out;
    }

    /**
     * CW-1224 (POST /v1/items/stock; docs/decisions.md HS1-HS11): per CW item code an orders_only shop asks, the figure the three websites are
     * told for a units_per_item 1 listing of that item on a channel selling from $channelId's sellable warehouse(s), and whether it may be sold.
     * Each code is resolved by the commit's own rule (OrdersOnlyCodes: the CW-nnnnnn form, merged items followed, another shop's own item refused),
     * the figure is the feed's own expression (availableSql(), floored by u = 1 as Reservations::listingUnits floors every listing), the block
     * is the item card's 'sell' test SiteView::blocks uses (ItemCompliance::selling) and `stopped` is the item's sell_policy. Entries, one per code
     * in the order given (`code` as given):
     *   item null, sell false, why unknown_item | own_item, available null      the code does not resolve / another shop's own item;
     *   item <the kept code>, sell false, why blocked, available <figure>       the item card forbids selling it (before stopped, as SiteView::rule);
     *   item <the kept code>, sell false, why stopped, available <figure>       sell_policy stopped;
     *   item <the kept code>, sell true, why ok, available <figure>             otherwise (legacy, strict and backorder alike; the figure is signed).
     * Every read - the feed head (`seq`), the codes, the merge levels, the owners, the figures with the policies, the cards - runs inside ONE
     * read-only consistent snapshot (Ops\Snapshot::read: REPEATABLE READ, START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY; fix round 1,
     * HS10): the answer is one moment, `seq` that moment's feed head, never a mix of a moment before and after a commit between two reads. No
     * lock, nothing written. A FIXED number of reads whatever the number of codes (HS7: the head, the codes, one per merge level only when a
     * merged code is asked, the owners, the figures, the cards; plus the snapshot's own three, HS10): no query per code.
     *
     * @param list<string> $codes at most 200 (the controller's limit), none twice
     * @return array{items: list<array{code: string, item: ?string, sell: bool, why: string, available: ?int}>, seq: int}
     */
    public function itemStock(int $channelId, array $codes): array
    {
        return Ops\Snapshot::read($this->db, fn (Db $db): array => $this->itemStockRead($db, $channelId, $codes));
    }

    /**
     * itemStock()'s reads, on $db inside the caller's snapshot.
     *
     * @param list<string> $codes
     * @return array{items: list<array{code: string, item: ?string, sell: bool, why: string, available: ?int}>, seq: int}
     */
    private function itemStockRead(Db $db, int $channelId, array $codes): array
    {
        $seq = $this->headSeq(); // $this->db is $db: the same connection, inside the snapshot
        $resolved = OrdersOnlyCodes::resolveMany($db, $codes);
        $skus = [];
        foreach ($resolved as $r) {
            if ($r['sku_id'] !== null) {
                $skus[$r['sku_id']] = true;
            }
        }
        $skus = array_keys($skus);
        $rows = [];
        $blocked = [];
        if ($skus !== []) {
            foreach ($db->all(
                'SELECT s.id, s.sell_policy, ' . self::availableSql('s.id', '?') . ' AS avail FROM sku s WHERE s.id IN (' . self::marks($skus) . ')',
                [$channelId, ...$skus],
            ) as $r) {
                $rows[(int) $r['id']] = ['policy' => $r['sell_policy'] === null ? null : (string) $r['sell_policy'], 'avail' => (int) ($r['avail'] ?? 0)];
            }
            $blocked = (new Catalogue\ItemCompliance($db))->selling($skus);
        }
        $items = [];
        foreach ($codes as $code) {
            $code = (string) $code;
            $r = $resolved[$code] ?? null;
            $sku = $r['sku_id'] ?? null;
            if ($r === null || $sku === null || !isset($rows[$sku])) {
                $items[] = ['code' => $code, 'item' => null, 'sell' => false, 'why' => $r['reason'] ?? 'unknown_item', 'available' => null];
                continue;
            }
            $why = match (true) {
                isset($blocked[$sku]) => 'blocked',
                $rows[$sku]['policy'] === 'stopped' => 'stopped',
                default => 'ok',
            };
            $items[] = ['code' => $code, 'item' => (string) $r['sku_code'], 'sell' => $why === 'ok', 'why' => $why,
                'available' => Reservations::listingUnits($rows[$sku]['avail'], 1)];
        }
        return ['items' => $items, 'seq' => $seq];
    }

    /**
     * One page of every listing of the channel, by listing id (the 15-minute snapshot).
     *
     * @return array{listings: list<array<string, mixed>>, next_after_listing: ?int, seq: int}
     */
    public function snapshot(int $channelId, int $afterListingId = 0, int $limit = 1000): array
    {
        $limit = max(1, min($limit, 5000));
        $seq = $this->headSeq();
        $ids = array_map('intval', $this->db->column(
            'SELECT id FROM channel_listing WHERE channel_id = ? AND id > ? ORDER BY id LIMIT ?',
            [$channelId, $afterListingId, $limit],
        ));
        return [
            'listings' => $this->views($channelId, $ids),
            'next_after_listing' => count($ids) === $limit ? end($ids) : null,
            'seq' => $seq,
        ];
    }

    /**
     * Listings of the channel affected by change rows with seq > $afterSeq, plus the listings and
     * items of every row created in the last $overlapSec seconds (a second line of defence, D16;
     * the feed clock already allocates seq in commit order, D39). A NEW channel-wide or global
     * row (seq > $afterSeq) sets `resync` (the site then pages through snapshot()); the same row
     * seen again in the overlap does not, so one warehouse change means one re-snapshot (R3).
     * `next_after` is the highest seq read; `more` means another call should follow at once.
     * `head_seq` is the feed head, MAX(seq), read after the page (so head_seq >= next_after unless
     * the caller's own `after` is beyond it). A head below the seq a site has already applied
     * means CW's feed went back (a restore): the site then re-snapshots (A15).
     *
     * @return array{listings: list<array<string, mixed>>, next_after: int, more: bool, resync: bool, head_seq: int}
     */
    public function changes(int $channelId, int $afterSeq, int $limit = self::MAX_CHANGE_ROWS, int $overlapSec = self::DEFAULT_OVERLAP_SEC): array
    {
        $limit = max(1, min($limit, self::MAX_CHANGE_ROWS));
        $new = $this->db->all(
            'SELECT seq, sku_id, listing_id, channel_id, created_at FROM stock_change WHERE seq > ? ORDER BY seq LIMIT ?',
            [$afterSeq, $limit],
        );
        $overlap = $overlapSec <= 0 ? [] : $this->db->all(
            'SELECT seq, sku_id, listing_id, channel_id, created_at FROM stock_change '
            . 'WHERE created_at >= UTC_TIMESTAMP(6) - INTERVAL ? SECOND AND seq <= ?',
            [$overlapSec, $afterSeq],
        );
        $next = $afterSeq;
        $resync = false;
        $listingIds = [];
        $skuIds = [];
        $from = null;
        $to = null;
        foreach ([...$overlap, ...$new] as $r) {
            $next = max($next, (int) $r['seq']);
            $at = (string) $r['created_at'];
            $from = $from === null || $at < $from ? $at : $from;
            $to = $to === null || $at > $to ? $at : $to;
            if ($r['listing_id'] !== null) {
                $listingIds[(int) $r['listing_id']] = true;
            } elseif ($r['sku_id'] !== null) {
                $skuIds[(int) $r['sku_id']] = true;
            } elseif ((int) $r['seq'] > $afterSeq && ($r['channel_id'] === null || (int) $r['channel_id'] === $channelId)) {
                $resync = true;
            }
        }
        $ids = [];
        foreach (array_chunk(array_keys($listingIds), 1000) as $chunk) {
            foreach ($this->db->column('SELECT id FROM channel_listing WHERE channel_id = ? AND id IN (' . self::marks($chunk) . ')', [$channelId, ...$chunk]) as $id) {
                $ids[(int) $id] = true;
            }
        }
        foreach (array_chunk(array_keys($skuIds), 1000) as $chunk) {
            foreach ($this->db->column(
                "SELECT id FROM channel_listing WHERE channel_id = ? AND status IN ('mapped', 'quarantined') AND sku_id IN (" . self::marks($chunk) . ')',
                [$channelId, ...$chunk],
            ) as $id) {
                $ids[(int) $id] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);
        $views = $this->views($channelId, $ids);
        if ($from !== null) {
            $views = $this->withMoves($channelId, $views, $from, (string) $to);
        }
        return [
            'listings' => $views,
            'next_after' => $next,
            'more' => count($new) === $limit,
            'resync' => $resync,
            'head_seq' => $this->headSeq(),
        ];
    }

    /**
     * The feed head: the highest seq written (0 on an empty feed). Pruning keeps the newest row of
     * every scope (H2), so the head never moves back except through a restore of the database.
     */
    public function headSeq(): int
    {
        return (int) ($this->db->value('SELECT MAX(seq) FROM stock_change') ?? 0);
    }

    /**
     * CW-1279 (B2; PLAN s6.1; docs/decisions.md BWS1): THE rows of a channel (channel_warehouse, alias cw) whose stock its figure counts: the
     * warehouse it sells from (is_sellable, exactly one: D9) and every warehouse it SHOWS on top (shows_stock: the bonded warehouse while the
     * switch "Show bond stock on the shops" is on, Bond\BondSwitch; never a sellable row, ck_channel_warehouse_shows). One text for every reader
     * of the figure: availableSql() (the feed, /v1/changes, /v1/snapshot, /v1/availability, the site writer's qty, /v1/items/stock) and the site's
     * stock log (SiteWriter\SiteView::moves). Orders still reserve, ship, cancel and return only where the channel sells from (Reservations).
     */
    public const FIGURE_ROWS = '(cw.is_sellable = 1 OR cw.shows_stock = 1)';

    /**
     * THE selling figure of one item for one channel, in central units, as SQL (a scalar subquery): SUM over the channel's FIGURE_ROWS
     * warehouses (the one it sells from, and the bond while it is shown) of (on_hand + incoming - allocated - held) (PJ1; Stock::available is
     * the same sum for one locked balance; the bond's allocated, held and incoming are always 0: Bond\BondInvariants BI2, so it adds its on hand).
     * NULL when the item has no balance there (a caller reads it as 0). $sku and $channel are SQL expressions (a column, or `?` bound by the
     * caller), never input. One text for the feed (values(): every listing view of /v1/changes, /v1/snapshot, /v1/availability) and the
     * orders_only item read (itemStock(), CW-1224 HS3), so the two can never tell a different figure; the feed's text is the one before HS3 but
     * for FIGURE_ROWS (CW-1279: ItemStockRouteTest pins it).
     */
    public static function availableSql(string $sku, string $channel): string
    {
        return '(SELECT SUM(b.on_hand + b.incoming - b.allocated - b.held) FROM channel_warehouse cw '
            . '   JOIN stock_balance b ON b.warehouse_id = cw.warehouse_id AND b.sku_id = ' . $sku . ' '
            . '   WHERE cw.channel_id = ' . $channel . ' AND ' . self::FIGURE_ROWS . ')';
    }

    /**
     * CW-1279 (B2; PLAN s6.7; docs/decisions.md BWS11): the warehouses the shops' figure counts, whatever the channel: every warehouse some channel
     * sells from, and every one shown on top (shows_stock: the bond while the switch is on) - FIGURE_ROWS for the screens that speak for all the
     * shops at once ("what we can sell": Stock, Home, Low stock, Goods in). By id; one small read.
     *
     * @return list<int>
     */
    public static function shopWarehouses(Db $db): array
    {
        return array_map('intval', $db->column('SELECT id FROM warehouse WHERE is_sellable = 1 UNION SELECT warehouse_id FROM channel_warehouse WHERE shows_stock = 1 ORDER BY 1'));
    }

    /** shopWarehouses() as SQL on a warehouse id column (ids from the database, never input): `<col> IN (...)`, or FALSE when there is none. */
    public static function shopWarehouseSql(Db $db, string $column): string
    {
        $ids = self::shopWarehouses($db);
        return $ids === [] ? 'FALSE' : $column . ' IN (' . implode(', ', $ids) . ')';
    }

    /**
     * CW-1279 (B2): the warehouses a channel's figure shows ON TOP of the one it sells from (shows_stock rows: the bond while the switch is on), by
     * id. Read without a lock: the reservation paths read it after their balance locks (a bond record holds the item's MAIN balance too, so the
     * bond's figure cannot move under them).
     *
     * @return list<int>
     */
    public static function shownWarehouses(Db $db, int $channelId): array
    {
        return array_map('intval', $db->column('SELECT warehouse_id FROM channel_warehouse WHERE channel_id = ? AND shows_stock = 1 ORDER BY warehouse_id', [$channelId]));
    }

    /**
     * Current views of listings of one channel. Versions are read first, values second; if a
     * listing's link changed in between, both are read again (bounded).
     *
     * @param list<int> $listingIds
     * @return list<array<string, mixed>>
     */
    public function views(int $channelId, array $listingIds): array
    {
        $listingIds = array_values(array_unique($listingIds));
        if ($listingIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($listingIds, 1000) as $chunk) {
            for ($pass = 0; ; $pass++) {
                $links = $this->links($channelId, $chunk);
                $versions = $this->versions($channelId, $links);
                $values = $this->values($channelId, $chunk);
                $moved = false;
                foreach ($values as $id => $val) {
                    if (($links[$id]['sku_id'] ?? null) !== $val['sku_id']) {
                        $moved = true;
                    }
                }
                if (!$moved || $pass >= 2) {
                    break;
                }
            }
            $site = SiteWriter\SiteView::blocks($this->db, $channelId, array_map(static fn (array $v): array => ['status' => $v['status'], 'sku_id' => $v['sku_id'],
                'policy' => $v['policy'], 'qty' => $v['sku_id'] === null ? null : Reservations::listingUnits($v['avail'], $v['u']), 'u' => $v['u']], $values));
            foreach ($values as $id => $val) {
                $out[] = self::view($val, $versions[$id] ?? 0, $site[$id] ?? ['writer' => false, 'why' => 'writer_off']);
            }
        }
        return $out;
    }

    /**
     * Adds `site.moves` (SiteView::moves) to the views the site writer looks after: the item's movements in the page's window
     * [$from, $to] (the created_at of its feed rows) that the site does not log itself, so its stock-log line can say what changed.
     *
     * @param list<array<string, mixed>> $views
     * @return list<array<string, mixed>>
     */
    private function withMoves(int $channelId, array $views, string $from, string $to): array
    {
        $skus = [];
        $codes = [];
        foreach ($views as $v) {
            if (($v['site']['writer'] ?? false) === true && $v['sku_code'] !== null) {
                $codes[(string) $v['sku_code']] = true;
            }
        }
        if ($codes === []) {
            return $views;
        }
        foreach (array_chunk(array_keys($codes), 1000) as $chunk) {
            foreach ($this->db->all('SELECT id, code FROM sku WHERE code IN (' . self::marks($chunk) . ')', $chunk) as $r) {
                $skus[(string) $r['code']] = (int) $r['id'];
            }
        }
        $moves = SiteWriter\SiteView::moves($this->db, $channelId, array_values($skus), $from, $to);
        foreach ($views as $i => $v) {
            if (($v['site']['writer'] ?? false) === true && $v['sku_code'] !== null) {
                $views[$i]['site']['moves'] = $moves[$skus[(string) $v['sku_code']] ?? 0] ?? [];
            }
        }
        return $views;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{sku_id: ?int}>
     */
    private function links(int $channelId, array $ids): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT id, IF(status IN ('mapped', 'quarantined'), sku_id, NULL) AS sku_id FROM channel_listing "
            . 'WHERE channel_id = ? AND id IN (' . self::marks($ids) . ')',
            [$channelId, ...$ids],
        ) as $r) {
            $out[(int) $r['id']] = ['sku_id' => $r['sku_id'] === null ? null : (int) $r['sku_id']];
        }
        return $out;
    }

    /**
     * @param array<int, array{sku_id: ?int}> $links
     * @return array<int, int> listing id => version
     */
    private function versions(int $channelId, array $links): array
    {
        if ($links === []) {
            return [];
        }
        $ids = array_keys($links);
        $byListing = [];
        foreach ($this->db->all(
            'SELECT listing_id, MAX(seq) AS v FROM stock_change WHERE listing_id IN (' . self::marks($ids) . ') GROUP BY listing_id',
            $ids,
        ) as $r) {
            $byListing[(int) $r['listing_id']] = (int) $r['v'];
        }
        $skus = array_values(array_unique(array_filter(array_column($links, 'sku_id'), static fn ($s): bool => $s !== null)));
        $bySku = [];
        if ($skus !== []) {
            foreach ($this->db->all(
                'SELECT sku_id, MAX(seq) AS v FROM stock_change WHERE sku_id IN (' . self::marks($skus) . ') AND listing_id IS NULL GROUP BY sku_id',
                $skus,
            ) as $r) {
                $bySku[(int) $r['sku_id']] = (int) $r['v'];
            }
        }
        $wide = (int) ($this->db->value(
            'SELECT MAX(seq) FROM stock_change WHERE sku_id IS NULL AND listing_id IS NULL AND (channel_id = ? OR channel_id IS NULL)',
            [$channelId],
        ) ?? 0);
        $out = [];
        foreach ($links as $id => $l) {
            $out[$id] = max($wide, $byListing[$id] ?? 0, $l['sku_id'] === null ? 0 : ($bySku[$l['sku_id']] ?? 0));
        }
        return $out;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function values(int $channelId, array $ids): array
    {
        $rows = $this->db->all(
            'SELECT cl.id, cl.external_variant_id, cl.status, cl.units_per_item, '
            . "IF(cl.status IN ('mapped', 'quarantined'), cl.sku_id, NULL) AS sku_id, s.code, s.sell_policy, "
            . self::availableSql('cl.sku_id', 'cl.channel_id') . ' AS avail '
            . "FROM channel_listing cl LEFT JOIN sku s ON s.id = cl.sku_id AND cl.status IN ('mapped', 'quarantined') "
            . 'WHERE cl.channel_id = ? AND cl.id IN (' . self::marks($ids) . ') ORDER BY cl.id',
            [$channelId, ...$ids],
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = [
                'listing_id' => (int) $r['id'],
                'variant_id' => (string) $r['external_variant_id'],
                'status' => (string) $r['status'],
                'u' => (int) $r['units_per_item'],
                'sku_id' => $r['sku_id'] === null ? null : (int) $r['sku_id'],
                'code' => $r['code'] === null ? null : (string) $r['code'],
                'policy' => $r['sell_policy'] === null ? null : (string) $r['sell_policy'],
                'avail' => (int) ($r['avail'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $v
     * @param array<string, mixed> $site SiteView::rule()
     */
    private static function view(array $v, int $version, array $site): array
    {
        $linked = $v['sku_id'] !== null;
        $available = $linked ? Reservations::listingUnits($v['avail'], $v['u']) : null;
        $state = match (true) {
            !$linked => 'unlinked',
            $v['policy'] === 'legacy' => 'legacy', // never refused (§2.3, R8); its quantity (and a mode CW set) reach the site only through the site block (I150)
            $v['status'] === 'quarantined', $v['policy'] === 'stopped' => 'stopped',
            $available >= 1 => 'in_stock',
            $v['policy'] === 'backorder' => 'backorder',
            default => 'out_of_stock',
        };
        return [
            'variant_id' => $v['variant_id'],
            'listing_id' => $v['listing_id'],
            'link' => $v['status'],
            'sku_code' => $v['code'],
            'policy' => $v['policy'],
            'units_per_item' => $v['u'],
            'available' => $available,
            'state' => $state,
            'version' => $version,
            'site' => $site,
        ];
    }

    /** @param array<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
