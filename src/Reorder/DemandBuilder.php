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
            $p = ReorderSettings::params($this->settings);
            $math = new DemandMath($p['short_window'], $p['long_window'], $p['weight_e6'], $p['min_short'], $p['min_long'], $p['cap_multiple'], $p['cap_floor']);
            $all = $this->channels();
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
            $this->write($rows, $computedAt);
            $promoDays = [];
            foreach ($channels as $c) {
                $promoDays[$c['code']] = array_sum(array_map('count', $promo[$c['id']] ?? []));
            }
            return [
                'items' => count($rows),
                'listings' => $listings,
                'channels' => array_map(static fn (array $c): array => ['from' => DemandMath::date($c['start']), 'to' => DemandMath::date($c['end'])],
                    array_column($channels, null, 'code')),
                // CW-1211 (D9, PG26): what this build covered, per store (the list's header, Home and Sales history read the last good build's)
                'coverage' => self::coverage($all),
                'promo_days' => $promoDays,
                'ms' => intdiv(hrtime(true) - $t0, 1_000_000),
                'computed_at' => $computedAt,
            ];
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
        $channels = self::usable($this->channels());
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
     * @return array<int, array{id: int, code: string, start: int, end: int, imp_start: ?int, imp_end: ?int, imp_use: ?int, own_from: ?int, own_end: ?int,
     *   silent: bool, silent_since: ?int}>
     */
    public function channels(): array
    {
        $out = [];
        foreach ($this->db->all("SELECT b.channel_id, c.code, MIN(b.date_from) AS s, MAX(b.date_to) AS e FROM sales_import_batch b JOIN channel c ON c.id = b.channel_id "
            . "WHERE b.status = 'loaded' GROUP BY b.channel_id, c.code ORDER BY c.code") as $r) {
            $s = DemandMath::day((string) $r['s']);
            $e = DemandMath::day((string) $r['e']);
            $out[(int) $r['channel_id']] = ['id' => (int) $r['channel_id'], 'code' => (string) $r['code'], 'start' => $s, 'end' => $e, 'imp_start' => $s, 'imp_end' => $e,
                'imp_use' => $e, 'own_from' => null, 'own_end' => null, 'silent' => false, 'silent_since' => null];
        }
        $fold = new SalesFold($this->db, $this->settings, $this->clock);
        $last = $fold->lastDay();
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
            return $day <= (int) $c['own_end'];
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
                    foreach ($l['days'] as $day => [$qt, $reason, $capped]) {
                        $d['days'][] = ['date' => DemandMath::date($day), 'q' => $qt, 'reason' => $reason, 'capped' => $capped,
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
        $fold = new SalesFold($this->db, $this->settings, $this->clock);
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
            foreach ($fold->history($cid, $vchunk, max($readFrom, (int) $c['own_from']), (int) $c['own_end'], true) as $v => $days) {
                $own[(string) $v] = $days;
            }
        }
        $snapshot = $impUse !== null && $impUse >= $longFrom ? $this->snapshotDays($cid, $longFrom, $impUse) : [];
        $bySku = [];
        foreach ($variants as $v => $l) {
            $bySku[$l['sku']][(string) $v] = $l;
        }
        $stock = $fold->stockDays($this->warehouses($cid), array_keys($bySku), max($longFrom, (int) $c['own_from']), (int) $c['own_end']);
        $snapshot += $stock['days'];
        $gap = [];
        for ($t = max($c['start'], $longFrom); $t <= $c['end']; $t++) {
            if (!self::covered($c, $t)) {
                $gap[$t] = true;
            }
        }
        $out = [];
        foreach ($bySku as $sku => $ls) {
            ksort($ls, SORT_STRING);
            $q = [];
            $uns = [];
            foreach ($ls as $v => $l) {
                foreach ($imported[$v] ?? [] as $day => $n) {
                    $q[$day] = ($q[$day] ?? 0) + $l['u'] * $n;
                }
                foreach ($own[$v] ?? [] as $day => $n) {
                    $q[$day] = ($q[$day] ?? 0) + $n;
                }
            }
            foreach ($snapshot as $day => $_) {
                if (isset($stock['days'][$day])) {
                    if (isset($stock['oos'][$sku][$day])) {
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
            ksort($q);
            $brand = $items[$sku]['brand'] ?? null;
            $r = $math->listing($c['end'], $c['start'], $q, self::anomalyDays($anomalies, $cid, $brand, $longFrom, $c['end']),
                $brand === null ? [] : ($promo[$cid][$brand] ?? []), $snapshot, $uns, $withDays, $gap);
            if ($r === null) {
                continue;
            }
            $r['listing_id'] = min(array_column($ls, 'id'));
            $r['channel'] = $c['code'];
            $r['channel_id'] = $cid;
            $r['variant'] = implode(',', array_map('strval', array_keys($ls)));
            $r['variants'] = array_map('strval', array_keys($ls));
            $r['u'] = 1;
            $r['window_end'] = $c['end'];
            $r['history'] = $q;
            $out[$sku] = $r;
        }
        return $out;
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

    /** @param array<int, array<string, mixed>> $rows */
    private function write(array $rows, string $computedAt): void
    {
        $this->db->transaction(function (Db $db) use ($rows, $computedAt): void {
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
        });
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
