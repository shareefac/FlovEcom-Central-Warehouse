<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Settings;

/**
 * Rebuilds reorder_demand from the imported sales history (spec §7.3; docs/decisions.md I62, I63): one row per item that
 * has a linked (status mapped) listing on a covered channel that sold in the 365 days read, or a minimum stock.
 *
 *   1. GET_LOCK('cw_reorder_build:<schema>', 0): one build at a time; busy -> 409 build_running.
 *   2. Coverage per channel: [S_c, E_c] = [min date_from, max date_to] over its loaded sales_import_batch rows.
 *   3. Promotions per channel: one aggregate over sales_history_day ⋈ channel_listing ⋈ sku per (sale_date, brand), then
 *      PromoDetector per brand.
 *   4. Items in chunks of 1,000 sku ids; per channel the history of their variants (sale_date range, the primary key) over
 *      366 days to E_c, the unsellable days of the long window, then DemandMath per listing and the item's sums.
 *   5. ONE transaction: DELETE FROM reorder_demand, then 500-row INSERTs.
 *
 * Reads only, except reorder_demand (spec §6.9: it takes no other lock). Nothing books stock.
 *
 * Pack G (docs/decisions.md PG2): a store named in reorder.own_sales_stores that has connected takes its days from the first whole UK
 * day after its connect moment from CW's own record (reorder_sales_day, SalesFold) up to the newest day folded; its earlier days come
 * from the imported history as before. A day inside the store's span that neither source covers (the import ended before the record
 * began) is "no data" (DemandMath's gap), never a day without sales. CW-1211 (PG18, PG19): the connect moment is the store's T0, else
 * its first order in CW (SalesFold::connects()), so a store with no T0 and no import (Electrofag, Vape Big, the orders_only shops) is
 * covered from its record alone; an orders_only shop's listings are its CW item codes (units per item 1), joined like any other.
 */
final class DemandBuilder
{
    public const CHUNK = 1000;
    public const INSERT_CHUNK = 500;
    public const LOCK_PREFIX = 'cw_reorder_build:';
    /** The history read per listing: 366 days to E_c (12 calendar months and the 365 days of units_365 / first()). */
    public const READ_DAYS = 366;

    private readonly Settings $settings;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;
    /** @var array<string, mixed> reads made once a build (the snapshot days of a store, the stores' warehouses; CW-1211 D13) */
    private array $cache = [];
    /** @var array<string, mixed> reads made once a chunk (round 2, G10: the stock rows of a warehouse set) */
    private array $chunk = [];

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?Settings $settings = null, ?\Closure $clock = null)
    {
        $this->settings = $settings ?? new Settings($db);
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
    }

    /**
     * Recalculates every item's demand.
     *
     * @return array{items: int, listings: int, channels: array<string, array{from: string, to: string}>, promo_days: array<string, int>, ms: int, computed_at: string}
     */
    public function rebuild(): array
    {
        $t0 = hrtime(true);
        $lock = self::LOCK_PREFIX . (string) $this->db->value('SELECT DATABASE()');
        if ((int) $this->db->value('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            throw new CwException('build_running', 'the demand is being recalculated right now: try again in a minute', 409);
        }
        try {
            // CW-1211 round 2 (G3, PG32): never from a record whose folds are not complete through its newest day (the rollout's refold, the
            // stock back-fill); nothing is written, so the scheduled build is not held back by a refused one
            $fold = new SalesFold($this->db, $this->settings, $this->clock);
            // final review (C1, PG38): the record's cutoff read ONCE: the folds are checked against it and the stores covered up to it, so a day
            // the fold commits while this build runs (its stock not worked out yet) is never used
            $cut = $fold->cutoff();
            $why = $fold->incomplete($cut);
            if ($why !== null) {
                throw new CwException('fold_behind', "CW's own sales record is still being worked out ({$why} days): the sales are worked out once it is complete", 409);
            }
            $p = ReorderSettings::params($this->settings);
            $math = new DemandMath($p['short_window'], $p['long_window'], $p['weight_e6'], $p['min_short'], $p['min_long'], $p['cap_multiple'], $p['cap_floor']);
            $all = $this->channels($cut);
            $channels = self::usable($all);
            $anomalies = $this->anomalies();
            $promo = $this->promotions($channels, $anomalies, $p);
            $skus = $this->itemIds(array_keys($channels));
            $globalEnd = $channels === [] ? null : max(array_column($channels, 'end'));
            $rows = [];
            $listings = 0;
            $this->cache = [];
            foreach (array_chunk($skus, self::CHUNK) as $chunk) {
                foreach ($this->compute($math, $p, $channels, $anomalies, $promo, $chunk, $globalEnd, false) as $sku => $item) {
                    $listings += count($item['listings']);
                    if ($item['listings'] === [] && $item['min_stock'] === null) {
                        continue;
                    }
                    $rows[$sku] = $item;
                }
            }
            $computedAt = Clock::db(($this->clock)());
            $promoDays = [];
            foreach ($channels as $c) {
                $promoDays[$c['code']] = array_sum(array_map('count', $promo[$c['id']] ?? []));
            }
            [$last, $stockTo] = $cut;
            $result = [
                'items' => count($rows),
                'listings' => $listings,
                'channels' => array_map(static fn (array $c): array => ['from' => DemandMath::date($c['start']), 'to' => DemandMath::date($c['end'])],
                    array_column($channels, null, 'code')),
                // CW-1211 (D9, PG26): what this build covered, per store (the list's header, Home and Sales history read the last good build's)
                'coverage' => self::coverage($all),
                // round 2 (G3): the folds it was worked out from; (G11) its stores' days, for the item page
                'folds' => ['sales_to' => $last === null ? null : DemandMath::date($last), 'stock_to' => $stockTo === null ? null : DemandMath::date($stockTo),
                    'rule' => SalesFold::RULE],
                'plan' => self::planOf($channels),
                'promo_days' => $promoDays,
                'ms' => intdiv(hrtime(true) - $t0, 1_000_000),
                'computed_at' => $computedAt,
            ];
            $this->write($rows, $computedAt, $result);
            return $result;
        } finally {
            $this->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /**
     * CW-1211 (D9, PG26): each store's coverage as a build records it: code => {from, to (the newest day used), own (its newest days are CW's
     * own record), silent (no sale for more than reorder.own_store_silent_days: its days after its last sale are left out), silent_since (its
     * last sale, null: none in the last SalesFold::LOOK_DAYS days)}. A silent store with no day left to use is listed too (the warning names it).
     *
     * @param array<int, array<string, mixed>> $channels channels()
     * @return array<string, array{from: string, to: string, own: bool, own_from: ?string, silent: bool, silent_since: ?string}>
     */
    public static function coverage(array $channels): array
    {
        $out = [];
        foreach ($channels as $c) {
            $out[$c['code']] = ['from' => DemandMath::date($c['start']), 'to' => DemandMath::date($c['end']), 'own' => $c['own_from'] !== null,
                'own_from' => $c['own_from'] === null ? null : DemandMath::date($c['own_from']), 'silent' => $c['silent'],
                'silent_since' => $c['silent_since'] === null ? null : DemandMath::date($c['silent_since'])];
        }
        return $out;
    }

    /**
     * The stores with a day to use (end >= start): a silent store whose last sale came before its record began, with no import, has none.
     *
     * @param array<int, array<string, mixed>> $channels
     * @return array<int, array<string, mixed>>
     */
    public static function usable(array $channels): array
    {
        return array_filter($channels, static fn (array $c): bool => $c['end'] >= $c['start']);
    }

    /**
     * The demand of one item computed now, day by day (the item's reorder page): what rebuild() would store, plus every day of
     * the long window per listing with its units, its exclusion and whether it was capped. Null when the item has no linked
     * listing on a covered channel.
     *
     * @return array<string, mixed>|null
     */
    public function item(int $skuId): ?array
    {
        $p = ReorderSettings::params($this->settings);
        $math = new DemandMath($p['short_window'], $p['long_window'], $p['weight_e6'], $p['min_short'], $p['min_long'], $p['cap_multiple'], $p['cap_floor']);
        // round 2 (G11): the stores' days of the last good build, as the header. Final review C6: none kept (the last good build is the release
        // before's, during the rollout): the import alone, as that build used it, until the first complete build; never a record half folded again
        $channels = self::usable($this->lastPlan() ?? $this->channels(null, false));
        if ($channels === []) {
            return null;
        }
        $anomalies = $this->anomalies();
        $brand = $this->db->value('SELECT brand FROM sku WHERE id = ?', [$skuId]);
        $promo = $this->promotions($channels, $anomalies, $p, $brand === null ? null : (string) $brand);
        $this->cache = [];
        $out = $this->compute($math, $p, $channels, $anomalies, $promo, [$skuId], max(array_column($channels, 'end')), true);
        return $out[$skuId] ?? null;
    }

    /**
     * Coverage per channel with loaded history or CW's own record: id => {id, code, start, end, imp_start, imp_end, imp_use, own_from, own_end,
     * silent, silent_since} (day numbers; imp_* null without imported history, own_* null when the store's days do not come from CW's own
     * record; imp_use the last imported day the demand uses).
     *
     * CW-1211: a named store's days end on its last eligible OWN day (D5: a later import never hides that the record stopped); its imported days
     * end the day before its record begins (imp_use); a named store with no sale in its record for more than reorder.own_store_silent_days
     * (SalesFold::lastSales, the last LOOK_DAYS days) is silent (D2): its days after its last sale are "no data", never days without a sale
     * (with no sale in those days, its record ends LOOK_DAYS days back). A store whose end is before its start has no day to use (usable()).
     *
     * $cutoff (SalesFold::cutoff(), final review C1): the newest folded day the build checked; the record is covered up to it (null: read now).
     * $own false (final review C6, the item page with no build of this release kept): the imported history alone, the record not read.
     *
     * @param array{0: ?int, 1: ?int}|null $cutoff
     * @return array<int, array{id: int, code: string, start: int, end: int, imp_start: ?int, imp_end: ?int, imp_use: ?int, own_from: ?int, own_end: ?int,
     *   silent: bool, silent_since: ?int}>
     */
    public function channels(?array $cutoff = null, bool $own = true): array
    {
        $out = [];
        foreach ($this->db->all("SELECT b.channel_id, c.code, MIN(b.date_from) AS s, MAX(b.date_to) AS e FROM sales_import_batch b JOIN channel c ON c.id = b.channel_id "
            . "WHERE b.status = 'loaded' GROUP BY b.channel_id, c.code ORDER BY c.code") as $r) {
            $s = DemandMath::day((string) $r['s']);
            $e = DemandMath::day((string) $r['e']);
            $out[(int) $r['channel_id']] = ['id' => (int) $r['channel_id'], 'code' => (string) $r['code'], 'start' => $s, 'end' => $e, 'imp_start' => $s, 'imp_end' => $e,
                'imp_use' => $e, 'own_from' => null, 'own_end' => null, 'silent' => false, 'silent_since' => null];
        }
        if (!$own) {
            return $out;
        }
        $fold = new SalesFold($this->db, $this->settings, $this->clock);
        $last = $cutoff === null ? $fold->lastDay() : $cutoff[0];
        if ($last !== null) {
            $starts = $fold->starts();
            $sales = $starts === [] ? [] : $fold->lastSales($last);
            $silentDays = $starts === [] ? 0 : ReorderSettings::engine($this->settings)['silent_days'];
            foreach ($starts as $id => $st) {
                if ($last < $st['from']) {
                    continue; // nothing folded since the store connected yet: the import alone
                }
                $lastSale = $sales[$id] ?? null;
                $silent = $lastSale === null || $last - $lastSale > $silentDays;
                $ownEnd = $silent ? ($lastSale ?? $last - SalesFold::LOOK_DAYS) : $last;
                $c = $out[$id] ?? ['id' => $id, 'code' => $st['code'], 'imp_start' => null, 'imp_end' => null];
                $c['own_from'] = $st['from'];
                $c['own_end'] = $ownEnd;
                $c['silent'] = $silent;
                $c['silent_since'] = $silent ? $lastSale : null;
                $c['start'] = min($c['imp_start'] ?? $st['from'], $st['from']);
                $c['end'] = $ownEnd; // D5: the store's last eligible own day
                $c['imp_use'] = $c['imp_end'] === null ? null : min($c['imp_end'], $st['from'] - 1, $ownEnd);
                // round 2 (G2): a day the store's record holds no sale at all is no data, whenever it was (an outage stays left out after it ends)
                $sold = $fold->saleDays($id, max($st['from'], $ownEnd - self::READ_DAYS + 1), $ownEnd);
                $c['empty'] = [];
                for ($d = max($st['from'], $ownEnd - self::READ_DAYS + 1); $d <= $ownEnd; $d++) {
                    if (!isset($sold[$d])) {
                        $c['empty'][$d] = true;
                    }
                }
                $out[$id] = $c;
            }
            uasort($out, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));
        }
        return $out;
    }

    /**
     * Whether a day of a channel has sales data (from the import or CW's own record; channels() explains the split).
     *
     * @param array{start: int, end: int, imp_start: ?int, imp_end: ?int, imp_use?: ?int, own_from: ?int, own_end: ?int} $c
     */
    public static function covered(array $c, int $day): bool
    {
        if ($c['own_from'] !== null && $day >= $c['own_from']) {
            return $day <= (int) $c['own_end'] && !isset($c['empty'][$day]); // round 2 (G2): a day of no sale at all is no data
        }
        return $c['imp_start'] !== null && $day >= $c['imp_start'] && $day <= (int) ($c['imp_use'] ?? $c['imp_end']);
    }

    /**
     * The active anomaly windows, oldest first.
     *
     * @return list<array{id: int, from: int, to: int, channel_id: ?int, brand: ?string, label: string, date_from: string, date_to: string}>
     */
    public function anomalies(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT id, date_from, date_to, channel_id, brand, label FROM demand_anomaly WHERE is_active = 1 ORDER BY id') as $r) {
            $out[] = ['id' => (int) $r['id'], 'from' => DemandMath::day((string) $r['date_from']), 'to' => DemandMath::day((string) $r['date_to']),
                'channel_id' => $r['channel_id'] === null ? null : (int) $r['channel_id'], 'brand' => $r['brand'] === null ? null : self::brandKey((string) $r['brand']),
                'label' => (string) $r['label'], 'date_from' => (string) $r['date_from'], 'date_to' => (string) $r['date_to']];
        }
        return $out;
    }

    /**
     * The days an active anomaly excludes for (channel, brand) within [$from, $to]: day => the first window's id.
     *
     * @param list<array<string, mixed>> $anomalies
     * @return array<int, int>
     */
    public static function anomalyDays(array $anomalies, int $channelId, ?string $brandKey, int $from, int $to): array
    {
        $out = [];
        foreach ($anomalies as $a) {
            if (($a['channel_id'] !== null && $a['channel_id'] !== $channelId) || ($a['brand'] !== null && $a['brand'] !== $brandKey)) {
                continue;
            }
            for ($t = max($from, $a['from']); $t <= min($to, $a['to']); $t++) {
                $out[$t] ??= $a['id'];
            }
        }
        return $out;
    }

    /** How brands are compared (the collation of sku.brand ignores case and accents; trimmed, lower case here). */
    public static function brandKey(string $brand): string
    {
        return mb_strtolower(trim($brand));
    }

    /**
     * Promotion days per channel and brand: channel id => brand key => day => true.
     *
     * @param array<int, array<string, mixed>> $channels channels()
     * @param list<array<string, mixed>> $anomalies
     * @param array<string, mixed> $p
     * @return array<int, array<string, array<int, true>>>
     */
    public function promotions(array $channels, array $anomalies, array $p, ?string $onlyBrand = null): array
    {
        $detector = new PromoDetector($p['promo_min_units'], $p['promo_drop'], $p['promo_uplift']);
        $out = [];
        foreach ($channels as $c) {
            // CW-1211 (D6): only the imported days the demand uses (a named store's end the day before its record; D13: none, none read)
            $to = $c['imp_use'] ?? null;
            if ($to === null) {
                continue;
            }
            $to = min($to, $c['end']);
            $from = $c['end'] - $p['long_window'] - PromoDetector::REFERENCE_DAYS + 1;
            $readFrom = $from - PromoDetector::REFERENCE_DAYS;
            $sql = 'SELECT h.sale_date, s.brand, SUM(h.units_online) AS u, SUM(h.net_online) AS n FROM sales_history_day h '
                . 'JOIN channel_listing l ON l.channel_id = h.channel_id AND l.external_variant_id = h.external_variant_id JOIN sku s ON s.id = l.sku_id '
                . "WHERE h.channel_id = ? AND h.sale_date BETWEEN ? AND ? AND l.status = 'mapped' AND s.merged_into_sku_id IS NULL AND s.brand IS NOT NULL "
                . ($onlyBrand === null ? '' : 'AND s.brand = ? ') . 'GROUP BY h.sale_date, s.brand';
            $params = [$c['id'], DemandMath::date($readFrom), DemandMath::date($to)];
            if ($onlyBrand !== null) {
                $params[] = $onlyBrand;
            }
            $daily = [];
            foreach ($this->db->all($sql, $params) as $r) {
                $k = self::brandKey((string) $r['brand']);
                if ($k === '') {
                    continue;
                }
                $day = DemandMath::day((string) $r['sale_date']);
                $daily[$k][$day][0] = ($daily[$k][$day][0] ?? 0) + (int) $r['u'];
                $daily[$k][$day][1] = ($daily[$k][$day][1] ?? 0) + self::pence((string) $r['n']);
            }
            foreach ($daily as $k => $days) {
                $excluded = array_map(static fn (): bool => true, self::anomalyDays($anomalies, $c['id'], $k, $readFrom, $to));
                $flags = $detector->flag($days, $from, $to, $excluded);
                if ($flags !== []) {
                    $out[$c['id']][$k] = $flags;
                }
            }
        }
        return $out;
    }

    /**
     * The items to compute: those with a mapped listing on a covered channel, and those with a minimum stock (not merged).
     *
     * @param list<int> $channelIds
     * @return list<int>
     */
    private function itemIds(array $channelIds): array
    {
        $ids = [];
        if ($channelIds !== []) {
            foreach ($this->db->column("SELECT DISTINCT l.sku_id FROM channel_listing l JOIN sku s ON s.id = l.sku_id WHERE l.status = 'mapped' "
                . 'AND s.merged_into_sku_id IS NULL AND l.channel_id IN (' . implode(', ', array_fill(0, count($channelIds), '?')) . ')', $channelIds) as $id) {
                $ids[(int) $id] = true;
            }
        }
        foreach ($this->db->column('SELECT r.sku_id FROM item_reorder r JOIN sku s ON s.id = r.sku_id WHERE r.min_stock IS NOT NULL AND s.merged_into_sku_id IS NULL') as $id) {
            $ids[(int) $id] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    /**
     * The demand of a chunk of items: sku id => {rate_e4, rate_short_e4, rate_long_e4, rate_raw30_e4, main fields, units_365,
     * first, last, monthly, listings (detail), min_stock}.
     *
     * @param array<string, mixed> $p
     * @param array<int, array<string, mixed>> $channels channels()
     * @param list<array<string, mixed>> $anomalies
     * @param array<int, array<string, array<int, true>>> $promo
     * @param list<int> $skus
     * @return array<int, array<string, mixed>>
     */
    private function compute(DemandMath $math, array $p, array $channels, array $anomalies, array $promo, array $skus, ?int $globalEnd, bool $withDays): array
    {
        $in = implode(', ', array_fill(0, count($skus), '?'));
        $items = [];
        foreach ($this->db->all("SELECT s.id, s.brand, r.min_stock FROM sku s LEFT JOIN item_reorder r ON r.sku_id = s.id WHERE s.id IN ({$in})", $skus) as $r) {
            $items[(int) $r['id']] = ['brand' => $r['brand'] === null ? null : self::brandKey((string) $r['brand']),
                'min_stock' => $r['min_stock'] === null ? null : (int) $r['min_stock'], 'listings' => []];
        }
        $byChannel = [];
        if ($channels !== []) {
            $cin = implode(', ', array_fill(0, count($channels), '?'));
            foreach ($this->db->all("SELECT id, channel_id, external_variant_id, units_per_item, sku_id FROM channel_listing WHERE status = 'mapped' "
                . "AND sku_id IN ({$in}) AND channel_id IN ({$cin}) ORDER BY id", [...$skus, ...array_keys($channels)]) as $l) {
                $byChannel[(int) $l['channel_id']][(string) $l['external_variant_id']] = ['id' => (int) $l['id'], 'sku' => (int) $l['sku_id'],
                    'u' => (int) $l['units_per_item'], 'variant' => (string) $l['external_variant_id']];
            }
        }
        // round 2 (G10): this chunk's items and the widest days its named stores need (their stock rows are read once a chunk)
        $this->chunk = ['skus' => $skus, 'stock' => []];
        foreach ($channels as $c) {
            if ($c['own_from'] !== null) {
                $f = max($c['end'] - $p['long_window'] + 1, (int) $c['own_from'], (int) $this->stockFrom());
                $r0 = $this->chunk['range'] ?? [$f, (int) $c['own_end']];
                $this->chunk['range'] = [min($r0[0], $f), max($r0[1], (int) $c['own_end'])];
            }
        }
        $results = [];
        foreach ($byChannel as $cid => $variants) {
            $c = $channels[$cid];
            if ($c['own_from'] !== null) {
                // CW-1211 (D1, D6, D7, D8; PG25-PG28): a store named for CW's own record, per item
                foreach ($this->computeOwn($math, $p, $c, $variants, $items, $anomalies, $promo, $withDays) as $sku => $r) {
                    $results[$sku][] = $r;
                }
                continue;
            }
            $longFrom = $c['end'] - $p['long_window'] + 1;
            $readFrom = max($c['start'], $c['end'] - self::READ_DAYS + 1);
            $q = [];
            $unsellable = [];
            $impEnd = $c['imp_end'];
            // The variant ids as strings: a numeric one is an int as an array key, and a VARCHAR compared with an int is cast on every
            // row, so MySQL read all of the site's sales history (600,000 rows) instead of the variants' own rows.
            foreach (array_chunk(array_map('strval', array_keys($variants)), self::CHUNK) as $vchunk) {
                $vin = implode(', ', array_fill(0, count($vchunk), '?'));
                if ($impEnd !== null && $impEnd >= $readFrom) {
                    foreach ($this->db->all("SELECT external_variant_id, sale_date, units_online + units_office AS q FROM sales_history_day WHERE channel_id = ? "
                        . "AND external_variant_id IN ({$vin}) AND sale_date BETWEEN ? AND ?", [$cid, ...$vchunk, DemandMath::date($readFrom), DemandMath::date($impEnd)]) as $h) {
                        $q[(string) $h['external_variant_id']][DemandMath::day((string) $h['sale_date'])] = (int) $h['q'];
                    }
                }
                foreach ($this->db->all("SELECT external_variant_id, stock_date FROM listing_stock_day WHERE channel_id = ? AND external_variant_id IN ({$vin}) "
                    . 'AND stock_date BETWEEN ? AND ?', [$cid, ...$vchunk, DemandMath::date($longFrom), DemandMath::date($c['end'])]) as $s) {
                    $unsellable[(string) $s['external_variant_id']][DemandMath::day((string) $s['stock_date'])] = true;
                }
            }
            $snapshot = $this->snapshotDays($cid, $longFrom, $c['end']);
            $gap = [];
            for ($t = max($c['start'], $longFrom); $t <= $c['end']; $t++) {
                if (!self::covered($c, $t)) {
                    $gap[$t] = true;
                }
            }
            $anomalyCache = [];
            foreach ($variants as $v => $l) {
                $brand = $items[$l['sku']]['brand'] ?? null;
                $akey = $brand ?? "\0";
                $anomalyCache[$akey] ??= self::anomalyDays($anomalies, $cid, $brand, $longFrom, $c['end']);
                $r = $math->listing($c['end'], $c['start'], $q[$v] ?? [], $anomalyCache[$akey], $brand === null ? [] : ($promo[$cid][$brand] ?? []), $snapshot,
                    $unsellable[$v] ?? [], $withDays, $gap);
                if ($r === null) {
                    continue;
                }
                $r['listing_id'] = $l['id'];
                $r['channel'] = $c['code'];
                $r['channel_id'] = $cid;
                $r['variant'] = $l['variant'];
                $r['u'] = $l['u'];
                $r['window_end'] = $c['end'];
                $r['history'] = $q[$v] ?? [];
                $results[$l['sku']][] = $r;
            }
        }
        $anomalyInfo = array_column($anomalies, null, 'id');
        $out = [];
        foreach ($items as $sku => $item) {
            $ls = $results[$sku] ?? [];
            usort($ls, static fn (array $a, array $b): int => [$b['u'] * $b['rate_e4'], $b['u'] * $b['units_365'], $a['listing_id']]
                <=> [$a['u'] * $a['rate_e4'], $a['u'] * $a['units_365'], $b['listing_id']]);
            $rate = 0;
            $rateS = null;
            $rateL = null;
            $raw = [];
            $units = 0;
            $first = null;
            $last = null;
            // CW-1211 (D14): the 12 months to the newest end of the item's own stores (a store named elsewhere never moves them)
            $months = self::months($ls === [] ? $globalEnd : max(array_column($ls, 'window_end')));
            $detail = [];
            foreach ($ls as $l) {
                $u = $l['u'];
                $rate += $u * $l['rate_e4'];
                if ($l['r_short_e4'] !== null) {
                    $rateS = ($rateS ?? 0) + $u * $l['r_short_e4'];
                }
                if ($l['r_long_e4'] !== null) {
                    $rateL = ($rateL ?? 0) + $u * $l['r_long_e4'];
                }
                $raw[] = $u * $l['sum_raw30'];
                $units += $u * $l['units_365'];
                $first = $first === null ? $l['first'] : min($first, $l['first']);
                $last = $last === null ? $l['last'] : max($last, $l['last']);
                foreach ($l['history'] as $day => $qt) {
                    $m = substr(DemandMath::date($day), 0, 7);
                    if (isset($months[$m])) {
                        $months[$m] += $u * $qt;
                    }
                }
                $windows = [];
                foreach ($l['anomalies'] as $id => [$short, $long]) {
                    $a = $anomalyInfo[$id] ?? null;
                    $windows[] = ['id' => (int) $id, 'label' => $a['label'] ?? '', 'from' => $a['date_from'] ?? '', 'to' => $a['date_to'] ?? '', 'short' => $short, 'long' => $long];
                }
                $d = ['channel' => $l['channel'], 'variant' => $l['variant'], 'listing_id' => $l['listing_id'], 'u' => $u, 'window_end' => DemandMath::date($l['window_end']),
                    ...(isset($l['variants']) ? ['variants' => $l['variants'], 'warehouse_units' => true] : []),
                    'valid_short' => $l['valid_short'], 'valid_long' => $l['valid_long'], 'excluded' => $l['excluded'], 'excluded_short' => $l['excluded_short'],
                    'anomalies' => $windows, 'cap' => $l['cap'], 'capped' => $l['capped'],
                    'r_short' => $l['r_short_e4'] === null ? null : DemandMath::e4($l['r_short_e4']),
                    'r_long' => $l['r_long_e4'] === null ? null : DemandMath::e4($l['r_long_e4']), 'rate' => DemandMath::e4($l['rate_e4']), 'method' => $l['method'],
                    'first_sale' => DemandMath::date($l['first']), 'last_sale' => DemandMath::date($l['last']), 'units_365' => $l['units_365']];
                if ($withDays) {
                    $d['days'] = [];
                    foreach ($l['days'] as $day => $dd) {
                        [$qt, $reason, $capped] = $dd;
                        // final review C7: what a capped day was lowered to: a named store's day its own figure (warehouse units), else the cap
                        $d['days'][] = ['date' => DemandMath::date($day), 'q' => $qt, 'reason' => $reason, 'capped' => $capped,
                            'capped_to' => $capped ? (int) ($dd[3] ?? $l['cap']) : null,
                            'anomaly' => $reason === 'anomaly' ? ($anomalyInfo[self::anomalyDays($anomalies, $l['channel_id'], $item['brand'], $day, $day)[$day] ?? 0]['label'] ?? null) : null];
                    }
                }
                $detail[] = $d;
            }
            $main = $ls[0] ?? null;
            $out[$sku] = [
                'rate_e4' => $rate,
                'rate_short_e4' => $rateS,
                'rate_long_e4' => $rateL,
                'rate_raw30_e4' => DemandMath::rawRateE4($raw),
                'valid_short' => $main['valid_short'] ?? 0,
                'valid_long' => $main['valid_long'] ?? 0,
                'excluded_anomaly' => $main['excluded']['anomaly'] ?? 0,
                'excluded_promo' => $main['excluded']['promo'] ?? 0,
                'excluded_oos' => $main['excluded']['oos'] ?? 0,
                'excluded_other' => ($main['excluded']['nodata'] ?? 0) + ($main['excluded']['before_first'] ?? 0),
                'capped' => $main['capped'] ?? 0,
                'units_365' => $units,
                'first' => $first === null ? null : DemandMath::date($first),
                'last' => $last === null ? null : DemandMath::date($last),
                'monthly' => $months,
                'listings' => $detail,
                'min_stock' => $item['min_stock'],
            ];
        }
        return $out;
    }

    /**
     * CW-1211 (docs/decisions.md PG25-PG28): the demand of the items of a store named for CW's own record, ONE line per item (D8: the store's
     * listings of the same item, aliases and merged codes, are summed day by day before the rate is worked out), in WAREHOUSE units (D7: the
     * record's days are the units as sold, `central`; an imported day is its units x the listing's units per sale, the only figure the import
     * has), so the line's u is 1:
     *   - the imported days up to imp_use (the day before the record begins), the record's days from own_from to own_end (D5);
     *   - the days left out as sold out: an imported day the store's snapshot covered on which every listing of the item was unsellable (only up
     *     to imp_use, D6), and CW's own day the item was out of stock at the day's end in the store's warehouse(s) (D1, reorder_stock_day; with
     *     several sellable warehouses, out of stock in each), on the days CW's stock was worked out (reorder_stock_fold);
     *   - promotions only on the imported days (D6: promotions() stops at imp_use); anomaly windows on every day; "no data" as covered().
     * The import is not read for a store with none (D13).
     *
     * @param array<string, mixed> $p
     * @param array<string, mixed> $c channels()
     * @param array<string, array{id: int, sku: int, u: int, variant: string}> $variants
     * @param array<int, array<string, mixed>> $items
     * @param list<array<string, mixed>> $anomalies
     * @param array<int, array<string, array<int, true>>> $promo
     * @return array<int, array<string, mixed>> sku => the line
     */
    private function computeOwn(DemandMath $math, array $p, array $c, array $variants, array $items, array $anomalies, array $promo, bool $withDays): array
    {
        $cid = $c['id'];
        $longFrom = $c['end'] - $p['long_window'] + 1;
        $readFrom = max($c['start'], $c['end'] - self::READ_DAYS + 1);
        $impUse = $c['imp_use'];
        $imported = [];
        $unsellable = [];
        $own = [];
        $fold = $this->fold();
        foreach (array_chunk(array_map('strval', array_keys($variants)), self::CHUNK) as $vchunk) {
            $vin = implode(', ', array_fill(0, count($vchunk), '?'));
            if ($impUse !== null && $impUse >= $readFrom) {
                foreach ($this->db->all("SELECT external_variant_id, sale_date, units_online + units_office AS q FROM sales_history_day WHERE channel_id = ? "
                    . "AND external_variant_id IN ({$vin}) AND sale_date BETWEEN ? AND ?", [$cid, ...$vchunk, DemandMath::date($readFrom), DemandMath::date($impUse)]) as $h) {
                    $imported[(string) $h['external_variant_id']][DemandMath::day((string) $h['sale_date'])] = (int) $h['q'];
                }
            }
            if ($impUse !== null && $impUse >= $longFrom) {
                foreach ($this->db->all("SELECT external_variant_id, stock_date FROM listing_stock_day WHERE channel_id = ? AND external_variant_id IN ({$vin}) "
                    . 'AND stock_date BETWEEN ? AND ?', [$cid, ...$vchunk, DemandMath::date($longFrom), DemandMath::date($impUse)]) as $s) {
                    $unsellable[(string) $s['external_variant_id']][DemandMath::day((string) $s['stock_date'])] = true;
                }
            }
            foreach ($fold->historyBoth($cid, $vchunk, max($readFrom, (int) $c['own_from']), (int) $c['own_end']) as $v => $days) {
                $own[(string) $v] = $days;
            }
        }
        $snapshot = $impUse !== null && $impUse >= $longFrom ? $this->snapshotDays($cid, $longFrom, $impUse) : [];
        $bySku = [];
        foreach ($variants as $v => $l) {
            $bySku[$l['sku']][(string) $v] = $l;
        }
        // round 2 (G10): the stock rows of this chunk read once per warehouse set, over every named store's days (the stores share MAIN)
        // round 3 (H1): CW's own sold-out days only from reorder.own_stock_from, and none while it is not set (its off-switch)
        $from0 = $this->stockFrom();
        $stockFrom = max($longFrom, (int) $c['own_from'], (int) $from0);
        $stockTo = $from0 === null ? $stockFrom - 1 : (int) $c['own_end'];
        $stock = $stockTo < $stockFrom ? ['days' => [], 'low' => []] : $this->chunkStock($this->warehouses($cid), $stockFrom, $stockTo);
        $stockDays = array_filter($stock['days'], static fn (int $d): bool => $d >= $stockFrom && $d <= $stockTo, ARRAY_FILTER_USE_KEY);
        $snapshot += $stockDays;
        $gap = [];
        for ($t = max($c['start'], $longFrom); $t <= $c['end']; $t++) {
            if (!self::covered($c, $t)) {
                $gap[$t] = true;
            }
        }
        // round 2 (G6): the spike cap of each listing in its own units, as before; then the capped days in warehouse units, summed
        $noCap = new DemandMath($math->shortWindow, $math->longWindow, $math->weightE6, $math->minShort, $math->minLong, 1, PHP_INT_MAX);
        $out = [];
        foreach ($bySku as $sku => $ls) {
            ksort($ls, SORT_STRING);
            $uns = [];
            $smallest = min(array_map(static fn (array $l): int => max(1, $l['u']), $ls));
            foreach ($snapshot as $day => $_) {
                if (isset($stockDays[$day])) {
                    // round 2 (G4): sold out when the store's summed figure could not sell even its smallest pack
                    if (isset($stock['low'][$sku][$day]) && $stock['low'][$sku][$day] < $smallest) {
                        $uns[$day] = true;
                    }
                    continue;
                }
                $all = true;
                foreach (array_keys($ls) as $v) {
                    $all = $all && isset($unsellable[$v][$day]);
                }
                if ($all) {
                    $uns[$day] = true;
                }
            }
            $brand = $items[$sku]['brand'] ?? null;
            $anomaly = self::anomalyDays($anomalies, $cid, $brand, $longFrom, $c['end']);
            $promoDays = $brand === null ? [] : ($promo[$cid][$brand] ?? []);
            $raw = [];
            $capped = [];
            $cappedDays = [];
            foreach ($ls as $v => $l) {
                $q = []; // the listing's own units
                $w = []; // warehouse units a listing unit was sold as, that day
                foreach ($imported[$v] ?? [] as $day => $n) {
                    $q[$day] = $n;
                    $w[$day] = [$n * $l['u'], $n];
                }
                foreach ($own[$v] ?? [] as $day => [$n, $central]) {
                    if ($n > 0) { // final review C4: a pack-mix day with 0 own units has no own units to cap; its warehouse units still count
                        $q[$day] = $n;
                    }
                    $w[$day] = [$central, $n];
                }
                // a listing whose biggest day in the long window is not above the cap's floor is never capped: no run needed (most listings)
                $peak = 0;
                foreach ($q as $day => $n) {
                    if ($day >= $longFrom && $n > $peak) {
                        $peak = $n;
                    }
                }
                $r = $peak > $math->capFloor ? $math->listing($c['end'], $c['start'], $q, $anomaly, $promoDays, $snapshot, $uns, false, $gap) : null;
                $cap = $r === null ? null : $r['cap'];
                foreach ($w as $day => [$wu, $n]) {
                    $raw[$day] = ($raw[$day] ?? 0) + $wu;
                    $over = $cap !== null && $n > 0 && $n > $cap && $day >= $longFrom; // 0 own units (C4): never capped, nothing divided by it
                    $capped[$day] = ($capped[$day] ?? 0) + ($over ? DemandMath::halfUpDiv($wu * $cap, $n) : $wu);
                    if ($over) {
                        $cappedDays[$day] = true;
                    }
                }
            }
            ksort($raw);
            ksort($capped);
            $r = $noCap->listing($c['end'], $c['start'], $raw, $anomaly, $promoDays, $snapshot, $uns, $withDays, $gap);
            if ($r === null) {
                continue;
            }
            if ($cappedDays !== []) { // the rates from the capped days (no day capped: the same days)
                $rc = $noCap->listing($c['end'], $c['start'], $capped, $anomaly, $promoDays, $snapshot, $uns, false, $gap);
                foreach (['r_short_e4', 'r_long_e4', 'rate_e4', 'method', 'valid_short'] as $k) {
                    $r[$k] = $rc[$k];
                }
            }
            $r['cap'] = null;
            // the capped days the rate counts (a day with a sale is valid unless before the first sale, no data, an anomaly or a promotion)
            $r['capped'] = count(array_filter(array_keys($cappedDays), static fn (int $day): bool => $day >= $r['first'] && !isset($gap[$day]) && $day >= $c['start']
                && !isset($anomaly[$day]) && !isset($promoDays[$day])));
            if ($withDays) {
                foreach ($cappedDays as $day => $_) {
                    if (isset($r['days'][$day])) {
                        $r['days'][$day][2] = true;
                        $r['days'][$day][3] = $capped[$day]; // final review C7: what the day was lowered to, in warehouse units (no single cap)
                    }
                }
            }
            $r['listing_id'] = min(array_column($ls, 'id'));
            $r['channel'] = $c['code'];
            $r['channel_id'] = $cid;
            $r['variant'] = implode(',', array_map('strval', array_keys($ls)));
            $r['variants'] = array_map('strval', array_keys($ls));
            $r['u'] = 1;
            $r['window_end'] = $c['end'];
            $r['history'] = $raw;
            $out[$sku] = $r;
        }
        return $out;
    }

    /**
     * Round 2 (G10): the stock rows of the current chunk for a warehouse set, read once over the widest days any named store of the build needs
     * (the stores share MAIN): [days, low] as SalesFold::stockDays.
     *
     * @param list<int> $warehouses
     * @return array{days: array<int, true>, low: array<int, array<int, int>>}
     */
    private function chunkStock(array $warehouses, int $from, int $to): array
    {
        $key = implode(',', $warehouses);
        if (!isset($this->chunk['stock'][$key])) {
            [$lo, $hi] = $this->chunk['range'] ?? [$from, $to];
            $this->chunk['stock'][$key] = $this->fold()->stockDays($warehouses, $this->chunk['skus'] ?? [], min($lo, $from), max($hi, $to));
        }
        return $this->chunk['stock'][$key];
    }

    /** Round 3 (H1): reorder.own_stock_from as a day number (null: CW's own sold-out days are not used), read once a build. */
    private function stockFrom(): ?int
    {
        if (!array_key_exists('stock_from', $this->cache)) {
            $this->cache['stock_from'] = ReorderSettings::engine($this->settings)['stock_from'];
        }
        return $this->cache['stock_from'];
    }

    /** The build's own SalesFold (its stock dates read once a build, G10). */
    private function fold(): SalesFold
    {
        return $this->cache['fold'] ??= new SalesFold($this->db, $this->settings, $this->clock);
    }

    /** The days a store's imported stock snapshot covered in [$from, $to], read once a build per store and range (D13). @return array<int, true> */
    private function snapshotDays(int $channelId, int $from, int $to): array
    {
        $key = "snap:{$channelId}:{$from}:{$to}";
        if (!isset($this->cache[$key])) {
            $days = [];
            foreach ($this->db->column('SELECT snapshot_date FROM channel_snapshot_day WHERE channel_id = ? AND snapshot_date BETWEEN ? AND ?',
                [$channelId, DemandMath::date($from), DemandMath::date($to)]) as $d) {
                $days[DemandMath::day((string) $d)] = true;
            }
            $this->cache[$key] = $days;
        }
        return $this->cache[$key];
    }

    /** The warehouse(s) a store sells from (channel_warehouse is_sellable), read once a build. @return list<int> */
    private function warehouses(int $channelId): array
    {
        if (!isset($this->cache['wh'])) {
            $wh = [];
            foreach ($this->db->all('SELECT channel_id, warehouse_id FROM channel_warehouse WHERE is_sellable = 1 ORDER BY channel_id, warehouse_id') as $r) {
                $wh[(int) $r['channel_id']][] = (int) $r['warehouse_id'];
            }
            $this->cache['wh'] = $wh;
        }
        return $this->cache['wh'][$channelId] ?? [];
    }

    /**
     * The 12 calendar months ending with the month of $end: 'YYYY-MM' => 0.
     *
     * @return array<string, int>
     */
    public static function months(?int $end): array
    {
        if ($end === null) {
            return [];
        }
        [$y, $m] = array_map('intval', explode('-', substr(DemandMath::date($end), 0, 7)));
        $out = [];
        for ($i = 11; $i >= 0; $i--) {
            $mm = $m - $i;
            $yy = $y;
            while ($mm < 1) {
                $mm += 12;
                $yy--;
            }
            $out[sprintf('%04d-%02d', $yy, $mm)] = 0;
        }
        return $out;
    }

    /**
     * The demand, and (CW-1211 round 2, G7) the demand job's success with this build's result (its coverage), in ONE transaction: a stop after
     * it never leaves new figures beside the old coverage. ReorderJobs::record() writes the same success again with the run's time.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $result
     */
    private function write(array $rows, string $computedAt, array $result): void
    {
        $this->db->transaction(function (Db $db) use ($rows, $computedAt, $result): void {
            $db->exec('DELETE FROM reorder_demand');
            foreach (array_chunk($rows, self::INSERT_CHUNK, true) as $chunk) {
                $params = [];
                foreach ($chunk as $sku => $r) {
                    array_push($params, $sku, $computedAt, DemandMath::e4($r['rate_e4']), $r['rate_short_e4'] === null ? null : DemandMath::e4($r['rate_short_e4']),
                        $r['rate_long_e4'] === null ? null : DemandMath::e4($r['rate_long_e4']), DemandMath::e4($r['rate_raw30_e4']), $r['valid_short'], $r['valid_long'],
                        $r['excluded_anomaly'], $r['excluded_promo'], $r['excluded_oos'], $r['excluded_other'], $r['capped'], $r['units_365'], $r['first'], $r['last'],
                        json_encode((object) $r['monthly'], JSON_THROW_ON_ERROR), json_encode(['listings' => $r['listings']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                }
                $db->exec('INSERT INTO reorder_demand (sku_id, computed_at, rate, rate_short, rate_long, rate_raw_30, valid_days_short, valid_days_long, excluded_anomaly, '
                    . 'excluded_promo, excluded_oos, excluded_other, capped_days, units_365, first_sale_date, last_sale_date, monthly, detail) VALUES '
                    . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')), $params);
            }
            $db->exec("INSERT INTO reorder_job (job, started_at, finished_at, ok_at, ms, runs, result, error) VALUES ('demand', ?, ?, ?, ?, 0, CAST(? AS JSON), NULL) "
                . 'AS new ON DUPLICATE KEY UPDATE finished_at = new.finished_at, ok_at = new.ok_at, ms = new.ms, result = new.result, error = NULL',
                [$computedAt, $computedAt, $computedAt, (int) $result['ms'], json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        });
    }

    /**
     * Round 2 (G11): the stores' days of a build (channels() with each day number), kept in its result for the item page.
     *
     * @param array<int, array<string, mixed>> $channels
     * @return list<array<string, mixed>>
     */
    private static function planOf(array $channels): array
    {
        $out = [];
        foreach ($channels as $c) {
            $out[] = ['empty' => array_keys($c['empty'] ?? [])] + $c;
        }
        return $out;
    }

    /**
     * Round 2 (G11): the stores' days of the last good build (reorder_job `demand`), as channels() gives them; null: none kept.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function lastPlan(): ?array
    {
        $r = $this->db->value("SELECT CAST(result AS CHAR) FROM reorder_job WHERE job = 'demand' AND ok_at IS NOT NULL");
        $res = $r === null ? null : json_decode((string) $r, true);
        if (!is_array($res) || !is_array($res['plan'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($res['plan'] as $c) {
            if (!is_array($c) || !isset($c['id'], $c['code'], $c['start'], $c['end'])) {
                return null;
            }
            $c['empty'] = array_fill_keys(array_map('intval', (array) ($c['empty'] ?? [])), true);
            $out[(int) $c['id']] = $c;
        }
        return $out;
    }

    /** A DECIMAL money string as pence ('12.34' -> 1234; more places are cut, the sums of DECIMAL(14,2) have none). */
    public static function pence(string $v): int
    {
        if (preg_match('/^(-?)(\d+)(?:\.(\d{1,2})\d*)?$/D', trim($v), $m) !== 1) {
            return 0;
        }
        $n = (int) $m[2] * 100 + (int) str_pad($m[3] ?? '', 2, '0');
        return $m[1] === '-' ? -$n : $n;
    }
}
