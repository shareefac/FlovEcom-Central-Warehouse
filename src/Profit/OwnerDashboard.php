<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Caller;
use CW\Db;
use CW\Expenses\ExpenseViews;
use CW\Expenses\RegularCostMath;

/**
 * Profit > Dashboard's figures (CW-1198, 0088; docs/decisions.md OV11-OV14; PLAN 4 and section 13): every widget read in ONE consistent
 * snapshot (ProfitDays::snapshot), two kinds of figure never mixed (PLAN 4.1): TRADING figures (sales, profit on goods, margin, orders, average
 * order, units: the profit days, every day CW holds, as Profit summary and Profit by day) and REAL PROFIT figures (Real profit's own rows,
 * ExpenseViews::realProfit, each shop from its own first day, with CW-1197's estimate only while it is on; the day line from the canonical day
 * set ExpenseViews::realProfitDays). Two independent checks on every request, each guarding its own picture (PLAN 4.2; the Codex reviews of
 * the plan, H3 and r2 M5): (1) the waterfall's signed steps add up to `real`, else the waterfall is withheld; (2) the day set, summed per field,
 * is the realProfit() row per field and shop, else the day line is withheld; either failure goes to the log with the request id.
 *
 * Pure reads, no write. Amounts are pence, ex VAT unless a field says _inc.
 */
final class OwnerDashboard
{
    /** The Dashboard's day choices (PLAN 4), in order; plus `choose` (From / To). */
    public const PERIODS = ['today', 'yesterday', 'last_7', 'this_week', 'last_week', 'this_month', 'last_month', 'last_30'];
    /** The longest period the Dashboard shows (and never more than reports.sales_max_days; PLAN 4, r2 M4). */
    public const MAX_DAYS = 366;
    /** The products' lists are read up to this many days; over it the card links to Profit by product (PLAN 5.6). */
    public const PRODUCT_MAX_DAYS = 93;
    /** A product sold under this many pence a unit is a gift (the tick "leave out gifts"). */
    public const GIFT_PENCE = 5;
    /** The day chart: by day up to this many days, by week up to WEEKS_MAX weeks, else by month. */
    public const DAYS_MAX = 62;
    public const WEEKS_MAX = 26;
    /** Tests only: changes the data a check guards before it runs (proves each check withholds its own picture): ($what, $data) => $data. */
    public static ?\Closure $tamper = null;
    /**
     * The go-live kit's gate G5 only (its own CLI process, never the web): the estimate's mode the Dashboard and its downloads are read in, so
     * the gate times every mode (off / preview / on) without writing the setting; null: the constructor's, else the setting.
     */
    public static ?string $estModeFor = null;

    /**
     * @param list<array{id: int, code: string, name: string}>|null $shops the three shops as the request read them already (ExpenseViews::shops();
     *   CW-1198, #5: not read again); null: read here
     */
    public function __construct(private readonly Db $db, private readonly Caller $viewer, private readonly bool $withExpenses,
        private readonly bool $seesBills = false, private readonly ?string $estMode = null, private readonly ?array $shops = null)
    {
    }

    /**
     * The period asked for: [period, from, to, warn]: a named choice worked out from $today, or From / To (`choose`), at most $max days (the
     * later end kept); a bad From / To reads as this month.
     *
     * @return array{0: string, 1: string, 2: string, 3: bool}
     */
    public static function period(?string $period, ?string $from, ?string $to, string $today, int $max): array
    {
        $t = new \DateTimeImmutable($today);
        $p = $period !== null && (in_array($period, self::PERIODS, true) || $period === 'choose') ? $period : 'this_month';
        $isDay = static fn (?string $d): bool => is_string($d) && RegularCostMath::isDay($d);
        if ($p === 'choose' && !($isDay($from) && $isDay($to))) {
            $p = 'this_month';
        }
        [$a, $b] = match ($p) {
            'choose' => $from <= $to ? [$from, $to] : [$to, $from],
            'today' => [$today, $today],
            'yesterday' => [$t->modify('-1 day')->format('Y-m-d'), $t->modify('-1 day')->format('Y-m-d')],
            'last_7' => [$t->modify('-6 days')->format('Y-m-d'), $today],
            'this_week' => [$t->modify('monday this week')->format('Y-m-d'), $today],
            'last_week' => [$t->modify('monday last week')->format('Y-m-d'), $t->modify('sunday last week')->format('Y-m-d')],
            'last_month' => [$t->modify('first day of last month')->format('Y-m-d'), $t->modify('last day of last month')->format('Y-m-d')],
            'last_30' => [$t->modify('-29 days')->format('Y-m-d'), $today],
            default => [$t->format('Y-m-01'), $today],
        };
        $cut = false;
        if (RegularCostMath::days((string) $a, (string) $b) > $max) {
            $a = RegularCostMath::addDays((string) $b, -($max - 1));
            $cut = true;
        }
        return [$p, (string) $a, (string) $b, $cut];
    }

    /**
     * Day ranges merged where they touch or overlap, in order (Codex 7: the day set reads only these days).
     *
     * @param list<array{0: string, 1: string}> $ranges
     * @return list<array{0: string, 1: string}>
     */
    public static function spans(array $ranges): array
    {
        usort($ranges, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        $out = [];
        foreach ($ranges as [$a, $b]) {
            $last = count($out) - 1;
            if ($last >= 0 && $a <= RegularCostMath::addDays($out[$last][1], 1)) {
                $out[$last][1] = max($out[$last][1], $b);
            } else {
                $out[] = [$a, $b];
            }
        }
        return $out;
    }

    /** The days before: the same number of days ending the day before $from. @return array{0: string, 1: string} */
    public static function before(string $from, string $to): array
    {
        $n = RegularCostMath::days($from, $to);
        $b = RegularCostMath::addDays($from, -1);
        return [RegularCostMath::addDays($b, -($n - 1)), $b];
    }

    /** The signed fields of a realProfit() row and of a day of the day set. */
    public const FIELDS = ['goods', 'cost', 'delivery', 'delivery_cost', 'delivery_est', 'fees', 'gp', 'expenses', 'regular', 'real'];

    /**
     * The waterfall of Real profit's rows (the started shops summed): + goods, - cost, + delivery, - delivery_cost, - delivery_est (only while the
     * estimate is on), - fees, - card fees, - expenses, - regular = real; `ok` is check (1): the signed steps add up to real, for EACH started
     * shop and for the shops together (the Codex review of stage B, #4: opposite errors in two shops never cancel).
     *
     * @param list<array<string, mixed>> $rows realProfit()'s rows
     * @return array{steps: list<array{key: string, amount: int}>, real: int, goods: int, ok: bool, est_on: bool, started: bool}
     */
    public static function waterfall(array $rows): array
    {
        $sum = array_fill_keys(self::FIELDS, 0);
        $estOn = false;
        $started = false;
        $eachOk = true;
        foreach ($rows as $r) {
            if (!$r['started'] || $r['real'] === null) {
                continue;
            }
            $started = true;
            $estOn = $estOn || (bool) $r['est_on'];
            foreach ($sum as $k => $v) {
                $sum[$k] = $v + (int) $r[$k];
            }
            $own = (int) $r['goods'] - (int) $r['cost'] + (int) $r['delivery'] - (int) $r['delivery_cost'] - ((bool) $r['est_on'] ? (int) $r['delivery_est'] : 0)
                - (int) $r['fees'] - (int) $r['gp'] - (int) $r['expenses'] - (int) $r['regular'];
            $eachOk = $eachOk && $own === (int) $r['real'];
        }
        $steps = [['key' => 'goods', 'amount' => $sum['goods']], ['key' => 'cost', 'amount' => -$sum['cost']], ['key' => 'delivery', 'amount' => $sum['delivery']],
            ['key' => 'delivery_cost', 'amount' => -$sum['delivery_cost']]];
        if ($estOn) {
            $steps[] = ['key' => 'delivery_est', 'amount' => -$sum['delivery_est']];
        }
        foreach (['fees', 'gp', 'expenses', 'regular'] as $k) {
            $steps[] = ['key' => $k, 'amount' => -$sum[$k]];
        }
        $wf = ['steps' => $steps, 'real' => $sum['real'], 'goods' => $sum['goods'], 'ok' => true, 'est_on' => $estOn, 'started' => $started];
        if (self::$tamper !== null) {
            $wf = (self::$tamper)('waterfall', $wf);
        }
        $wf['ok'] = $eachOk && array_sum(array_map(static fn (array $s): int => (int) $s['amount'], $wf['steps'])) === (int) $wf['real'];
        return $wf;
    }

    /**
     * Check (2), exact (the Codex review of stage B, #4): the day set holds exactly the shops of the rows, each with exactly its counted calendar
     * days of the spans ($spans, disjoint and in order, default the rows' days): in each, from the later of its first day and the shop's first
     * day (its row's `from`) to its last; none for a shop with no first day; never a shop the rows do not have. Every
     * field of every day is a number, and for each started shop the days of the rows' days ($from..$to), summed per field, are the row.
     * @param list<array<string, mixed>> $rows realProfit()'s rows
     * @param array<int, array<string, array<string, ?int>>> $days @return list<string> what differs ([] when it agrees)
     */
    public static function daysAgree(array $rows, array $days, string $from, string $to, ?array $spans = null): array
    {
        $spans ??= [[$from, $to]];
        $out = [];
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['shop_id']] = $r;
        }
        foreach ($days as $sid => $list) {
            if (!isset($byId[(int) $sid]) && $list !== []) {
                $out[] = "shop {$sid}: days of a shop the rows do not have";
            }
        }
        foreach ($byId as $sid => $r) {
            $started = $r['started'] && $r['real'] !== null;
            // the shop's first day: its row's `from` (a row without one: counted from the later of `counted_from` and the days' first)
            $start = array_key_exists('from', $r) ? $r['from'] : ($r['counted_from'] ?? null);
            $want = [];
            if ($start !== null || $started) {
                foreach ($spans as [$spanFrom, $spanTo]) {
                    $first = is_string($start) && $start > $spanFrom ? $start : $spanFrom;
                    for ($d = $first; $d <= $spanTo; $d = RegularCostMath::addDays($d, 1)) {
                        $want[] = $d;
                    }
                }
            }
            $have = array_map('strval', array_keys($days[$sid] ?? []));
            sort($have, SORT_STRING);
            if ($have !== $want) {
                $out[] = "shop {$sid}: the days are not its counted days" . ($want === [] ? ' (none)' : " {$want[0]}..{$want[count($want) - 1]}");
                continue;
            }
            foreach ($days[$sid] ?? [] as $d => $v) {
                foreach (self::FIELDS as $f) {
                    if (!is_int($v[$f] ?? null)) {
                        $out[] = "shop {$sid} {$f}: day {$d} has no figure";
                        continue 3;
                    }
                }
            }
            if (!$started) {
                continue;
            }
            foreach (self::FIELDS as $f) {
                $sum = 0;
                foreach ($days[$sid] ?? [] as $d => $v) {
                    $sum += $d >= $from && $d <= $to ? $v[$f] : 0;
                }
                if ($sum !== (int) $r[$f]) {
                    $out[] = "shop {$sid} {$f}: days {$sum}, row {$r[$f]}";
                }
            }
        }
        return $out;
    }

    /**
     * Everything the page draws, from one snapshot. $shop null: all shops. $log: the request's log (the checks' failures). $what: the page, or
     * only what one download exports (the Codex review of stage B, #5): `days` (the day table: trading by day, the rows and the day set for
     * the check), `shops` (the shops side by side) or `products` (the $by lists). $by: the products' list the page shows.
     *
     * @param \Closure(string): void $log
     * @return array<string, mixed>
     */
    public function build(?int $shop, string $from, string $to, bool $compare, string $today, string $nowUtc, \Closure $log, string $what = 'page', string $by = 'product'): array
    {
        $out = ProfitDays::snapshot($this->db, function () use ($shop, $from, $to, $compare, $today, $nowUtc, $log, $what, $by): array {
            // CW-1198 (#5): the estimate's mode read once for every read of the request (CW-1197's evaluation stays one per snapshot)
            $mode = $this->estMode ?? self::$estModeFor ?? DeliveryEstimates::mode($this->db);
            $sv = new ProfitViews($this->db, $mode);
            // CW-1197 (DE18): the estimate asked for FIRST (estOn(): mode on and not "updating"), so a page that finds none of its stamp stops
            // before any other read, and once worked out every part reads THE row of this snapshot (the memo): Real profit's rows and days
            if ($what !== 'products' && $sv->estOn()) {
                DeliveryEstimates::evaluate($this->db);
            }
            if ($what === 'products') {
                return ['products' => RegularCostMath::days($from, $to) <= self::PRODUCT_MAX_DAYS ? [$by => $sv->topAndBottom($from, $to, $shop, $by)] : null];
            }
            $xv = new ExpenseViews($this->db, $this->withExpenses ? $this->viewer : null);
            if ($this->shops !== null) {
                $xv->knownShops($this->shops);
            }
            $page = $what === 'page';
            [$cf, $ct] = self::before($from, $to);
            $t = new \DateTimeImmutable($today);
            // the day set's spans (Codex 7: only the dates the page needs, disjoint periods kept apart): the days (and the days before, when
            // compared), the chips' days (today, yesterday, the last 7, this month); a download: its days only
            $spans = self::spans([[$page && $compare ? $cf : $from, $to], ...($page ? [[min($t->modify('-6 days')->format('Y-m-d'), $t->format('Y-m-01')), $today]] : [])]);
            $spanSql = '(' . implode(' OR ', array_fill(0, count($spans), 'day BETWEEN ? AND ?')) . ')';
            $spanArgs = array_merge(...array_map(static fn (array $s): array => [$s[0], $s[1]], $spans));
            $shops = $xv->realShops(); // CW-1230 (MC15): the three shops and the money channels side by side
            $shopIds = array_map(static fn (array $s): int => (int) $s['id'], $shops);
            // the trading figures of "All shops" are every channel's, as Profit summary's (an id of 0 matches nothing: never an empty IN)
            $ids = $shop === null ? array_map(static fn (array $s): int => (int) $s['id'], $sv->stores()) : [$shop];
            $ids = $ids === [] ? [0] : $ids;
            $in = implode(', ', array_fill(0, count($ids), '?'));
            // the shops side by side (the page, its download) show the three shops, whatever shop the page shows
            $read = $what === 'days' ? $ids : array_values(array_unique([...$ids, ...$shopIds]));
            $inRead = implode(', ', array_fill(0, count($read), '?'));
            // trading: the profit days per shop and day over the whole span (chart, chips, tiles, shops side by side); the page: with, in the same
            // statement (#5), the first day CW holds of the page's shops (a row of channel -1: no channel has that id)
            $byDay = [];
            $byShop = [];
            $first = null;
            $pending = 0;
            $shopDayOrders = [];
            $cols = ['orders', 'units', 'sale_ex', 'order_refund_ex', 'cost', 'units_no_cost', 'delivery_ex', 'own_units', 'own_sale_ex', 'own_refund_ex', 'own_cost', 'own_no_cost'];
            foreach ($this->db->all('SELECT channel_id, day, COALESCE(SUM(orders), 0) AS orders, COALESCE(SUM(units), 0) AS units, COALESCE(SUM(sale_ex), 0) AS sale_ex, '
                . 'COALESCE(SUM(order_refund_ex), 0) AS order_refund_ex, COALESCE(SUM(cost), 0) AS cost, COALESCE(SUM(units_no_cost), 0) AS units_no_cost, '
                . 'COALESCE(SUM(delivery_ex), 0) AS delivery_ex, COALESCE(SUM(own_units), 0) AS own_units, COALESCE(SUM(own_sale_ex), 0) AS own_sale_ex, '
                . 'COALESCE(SUM(own_refund_ex), 0) AS own_refund_ex, COALESCE(SUM(own_cost), 0) AS own_cost, COALESCE(SUM(own_no_cost), 0) AS own_no_cost '
                . "FROM profit_day WHERE {$spanSql} AND channel_id IN ({$inRead}) GROUP BY channel_id, day"
                . ($page ? " UNION ALL SELECT -1, MIN(day), 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 FROM profit_day WHERE channel_id IN ({$in})"
                    // and the units waiting for their cost per day (ProfitViews::pending()'s read, ours: the Orders tile's note; channel -2)
                    . ' UNION ALL SELECT -2, day, SUM(units), 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 FROM sale_line WHERE cost_source IS NULL AND day BETWEEN ? AND ? '
                    . "AND removed_at IS NULL AND restocked = 0 AND item_owner IS NULL AND channel_id IN ({$in}) GROUP BY day" : ''),
                [...$spanArgs, ...$read, ...($page ? [...$ids, $from, $to, ...$ids] : [])]) as $r) {
                $ch = (int) $r['channel_id'];
                if ($ch === -1) {
                    $first = $r['day'] === null ? null : (string) $r['day'];
                    continue;
                }
                if ($ch === -2) {
                    // as pending(): a day counts only with a positive sum
                    $pending += max(0, (int) $r['orders']);
                    continue;
                }
                $d = (string) $r['day'];
                $shopDayOrders[$ch][$d] = (int) $r['orders'];
                foreach ($cols as $k) {
                    if (in_array($ch, $ids, true)) {
                        $byDay[$d][$k] = ($byDay[$d][$k] ?? 0) + (int) $r[$k];
                    }
                    if ($d >= $from && $d <= $to) {
                        $byShop[$ch][$k] = ($byShop[$ch][$k] ?? 0) + (int) $r[$k];
                    }
                }
            }
            $sum = static function (string $a, string $b) use ($byDay): array {
                $raw = [];
                foreach ($byDay as $d => $r) {
                    if ($d >= $a && $d <= $b) {
                        foreach ($r as $k => $v) {
                            $raw[$k] = ($raw[$k] ?? 0) + $v;
                        }
                    }
                }
                return ProfitViews::figures($raw);
            };
            $cur = $sum($from, $to);
            if ($page) {
                $cur['pending'] = $pending;
            }
            // the trading comparison: only when CW holds trading days from before (its own availability; the Codex review of stage B, #11)
            $hasBefore = $page && $compare && $first !== null && $first <= $cf;
            $prev = $hasBefore ? $sum($cf, $ct) : null;

            // real profit: Real profit's rows of the three shops, read together (#5: one statement per table, as for one shop), for the shops side
            // by side (the lead, 30 Nov: all three on a one-shop page too; the days download needs the page's shop only); the page's shop's
            // rows (All shops: the three) for the waterfall, the tiles and the checks; and the canonical day set of the page's shop
            $allRows = $xv->realProfit($from, $to, $what === 'days' ? $shop : null, $this->withExpenses, $mode);
            $rows = $shop === null ? $allRows : array_values(array_filter($allRows, static fn (array $r): bool => (int) $r['shop_id'] === $shop));
            $days = [];
            foreach ($this->withExpenses && $what !== 'shops' ? $spans : [] as [$a, $b]) {
                foreach ($xv->realProfitDays($a, $b, $shop, true, $mode) as $sid => $list) {
                    $days[$sid] = ($days[$sid] ?? []) + $list;
                }
            }
            if (self::$tamper !== null) {
                $days = (self::$tamper)('days', $days);
            }
            $wf = $this->withExpenses && $page ? self::waterfall($rows) : null;
            if ($wf !== null && $wf['started'] && !$wf['ok']) {
                $log('dashboard: the waterfall check failed (its steps do not add up to real ' . $wf['real'] . ', or a shop\'s steps do not add up to its own)');
            }
            $differ = $this->withExpenses && $what !== 'shops' ? self::daysAgree($rows, $days, $from, $to, $spans) : [];
            if ($differ !== []) {
                $log('dashboard: the day set check failed: ' . implode('; ', array_slice($differ, 0, 5)));
            }
            // a failed day check withholds the daily Real profit from EVERY presentation (the Codex review of stage B, #3: the line, the bars'
            // tips, the day table and both day downloads, the chips, the days before); the trading figures and the waterfall stay
            $daysOk = $differ === [];
            $useDays = $this->withExpenses && $daysOk ? $days : [];
            $realOn = static function (string $a, string $b) use ($useDays): ?array {
                $real = 0;
                $goods = 0;
                $any = false;
                foreach ($useDays as $ds) {
                    foreach ($ds as $d => $v) {
                        if ($d >= $a && $d <= $b && $v['real'] !== null) {
                            $real += (int) $v['real'];
                            $goods += (int) $v['goods'];
                            $any = true;
                        }
                    }
                }
                return $any ? ['real' => $real, 'goods' => $goods] : null;
            };
            $realNow = $wf !== null && $wf['started'] ? ['real' => $wf['real'], 'goods' => $wf['goods']] : null;
            // the days before's Real profit: whenever the counted shop-days of those days hold one (#11: an expense-only day counts), whatever the
            // trading comparison says
            $realPrev = $page && $compare && $this->withExpenses && $daysOk ? $realOn($cf, $ct) : null;
            $points = $this->points($byDay, $useDays, $from, $to, $prev !== null);
            // the orders of the started shops over the SAME shop-days as their Real profit's delivery (Codex 18: delivery per order)
            $rowOrders = 0;
            foreach ($rows as $r) {
                if ($r['started']) {
                    foreach ($shopDayOrders[(int) $r['shop_id']] ?? [] as $d => $n) {
                        $rowOrders += $d >= max($from, (string) ($r['from'] ?? $from)) && $d <= $to ? $n : 0;
                    }
                }
            }
            $names = array_column($shops, 'name', 'id');
            $byId = array_column($allRows, null, 'shop_id');
            $shopRows = [];
            foreach ($what === 'days' ? [] : $shopIds as $sid) {
                $shopRows[] = ['id' => $sid, 'name' => (string) ($names[$sid] ?? $sid), 'f' => ProfitViews::figures($byShop[$sid] ?? []), 'real' => $byId[$sid] ?? null];
            }
            $out = ['from' => $from, 'to' => $to, 'cf' => $cf, 'ct' => $ct, 'compare' => $compare, 'hasBefore' => $hasBefore, 'first' => $first,
                'cur' => $cur, 'prev' => $prev, 'realNow' => $realNow, 'realPrev' => $realPrev, 'rows' => $rows, 'wf' => $wf, 'daysOk' => $daysOk,
                'points' => $points, 'shops' => $shopRows, 'withExpenses' => $this->withExpenses, 'rowOrders' => $rowOrders];
            if (!$page) {
                return $out;
            }
            $glance = [];
            foreach (['today' => [$today, $today], 'yesterday' => [$t->modify('-1 day')->format('Y-m-d'), $t->modify('-1 day')->format('Y-m-d')],
                'last_7' => [$t->modify('-6 days')->format('Y-m-d'), $today], 'this_month' => [$t->format('Y-m-01'), $today]] as $k => [$a, $b]) {
                $glance[] = ['key' => $k, 'from' => $a, 'to' => $b, 'sales' => $sum($a, $b)['goods'], 'real' => $this->withExpenses ? $realOn($a, $b) : null];
            }
            // the order cards from the daily facts (OwnerDayFacts, OV17: one row per shop and day, whatever the days), once they are whole
            // (OV18: both marks in one read: part_refunded shown apart only once its backfill verified it, else the one column as before)
            [$factsReady, $partReady] = OwnerDayFacts::marks($this->db);
            $facts = $factsReady !== null ? OwnerDayFacts::read($this->db, $from, $to, $ids, $partReady !== null) : null;
            return $out + [
                'glance' => $glance, 'products' => RegularCostMath::days($from, $to) <= self::PRODUCT_MAX_DAYS ? [$by => $sv->topAndBottom($from, $to, $shop, $by)] : null,
                'today' => $this->todaySoFar($today, $nowUtc, $ids),
                'orders' => $facts === null ? null : ['ways' => $facts['ways'], 'all' => $facts['all'], 'discounts' => $facts['discounts'], 'resent' => $facts['resent'],
                    // CW-1204 (0090, docs/decisions.md PC7): the discounts card's points and coupons per day and the coupon codes of the days, the same
                    // shops, days and order definition (paid, not a re-send), in this same snapshot; read only with the cards (three index-only reads)
                    // and up to SaleDiscounts::MAX_DAYS (null over it: the card keeps its totals and says to choose fewer days)
                    'split' => RegularCostMath::days($from, $to) <= SaleDiscounts::MAX_DAYS ? SaleDiscounts::read($this->db, $from, $to, $ids) : null],
                'partial' => $facts['partial'] ?? null,
                'bills' => $this->seesBills ? $this->billsTo() : [],
            ];
        });
        // CW-1197 (DE18): the estimate could not be read on this request ("updating": its lock busy past the wait, or its tables refused): the
        // snapshot above ran without it (ProfitViews::estOn() is false, so is every row's est_on); the page and the downloads say so
        return $out + ['updating' => DeliveryEstimates::updating()];
    }

    /**
     * The day chart's points: by day (up to DAYS_MAX days), by week (Monday, up to WEEKS_MAX weeks) or by month: sales, orders, profit on goods,
     * real profit (the started shops' days; null where none counts) and, when compared, the sales of the SAME dates moved back by the period's
     * length (Codex 19: a bucket's own days, never another bucket's).
     *
     * @param array<string, array<string, int>> $byDay
     * @param array<int, array<string, array<string, ?int>>> $days
     * @return array{by: string, list: list<array<string, mixed>>}
     */
    private function points(array $byDay, array $days, string $from, string $to, bool $before): array
    {
        $n = RegularCostMath::days($from, $to);
        $by = $n <= self::DAYS_MAX ? 'day' : ($n <= self::WEEKS_MAX * 7 ? 'week' : 'month');
        $key = static function (string $d) use ($by): string {
            $x = new \DateTimeImmutable($d);
            return match ($by) {
                'week' => $x->modify('monday this week')->format('Y-m-d'),
                'month' => $x->format('Y-m-01'),
                default => $d,
            };
        };
        $out = [];
        for ($d = $from; $d <= $to; $d = RegularCostMath::addDays($d, 1)) {
            $k = $key($d);
            $out[$k] ??= ['key' => $k, 'from' => $d, 'to' => $d, 'raw' => [], 'real' => null];
            $out[$k]['to'] = $d;
            foreach ($byDay[$d] ?? [] as $f => $v) {
                $out[$k]['raw'][$f] = ($out[$k]['raw'][$f] ?? 0) + $v;
            }
            foreach ($days as $ds) {
                if (isset($ds[$d]) && $ds[$d]['real'] !== null) {
                    $out[$k]['real'] = ($out[$k]['real'] ?? 0) + (int) $ds[$d]['real'];
                }
            }
        }
        $list = [];
        foreach ($out as $p) {
            $f = ProfitViews::figures($p['raw']);
            $b = null;
            if ($before) {
                $raw = [];
                for ($d = RegularCostMath::addDays($p['from'], -$n); $d <= RegularCostMath::addDays($p['to'], -$n); $d = RegularCostMath::addDays($d, 1)) {
                    foreach ($byDay[$d] ?? [] as $k => $v) {
                        $raw[$k] = ($raw[$k] ?? 0) + $v;
                    }
                }
                $b = ProfitViews::figures($raw)['goods'];
            }
            $list[] = ['from' => $p['from'], 'to' => $p['to'], 'sales' => $f['goods'], 'orders' => $f['orders'], 'profit' => $f['profit'], 'margin_bp' => $f['margin_bp'],
                'real' => $p['real'], 'before' => $b];
        }
        return ['by' => $by, 'list' => $list];
    }

    /**
     * Today so far against the same UK clock time a week ago (PLAN 4.3 W2): both sides from sale_order with ONE order definition (paid, not a
     * re-send, units left: parent_ref IS NULL AND units > 0), cut at the same UK time of day, the hours as the headline; orders per UK hour.
     *
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    private function todaySoFar(string $today, string $nowUtc, array $ids): array
    {
        $uk = new \DateTimeZone('Europe/London');
        $now = (new \DateTimeImmutable($nowUtc, new \DateTimeZone('UTC')))->setTimezone($uk);
        $cut = $now->format('H:i:s');
        $last = (new \DateTimeImmutable($today))->modify('-7 days')->format('Y-m-d');
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $side = ['today' => ['sales' => 0, 'orders' => 0, 'cost' => 0, 'hours' => array_fill(0, 24, 0), 'hourSales' => array_fill(0, 24, 0)],
            'last' => ['sales' => 0, 'orders' => 0, 'cost' => 0, 'hours' => array_fill(0, 24, 0), 'hourSales' => array_fill(0, 24, 0)]];
        // ours as Profit by order shows it (sale_ex is already net of the order-level refund: Codex 8)
        foreach ($this->db->all('SELECT day, paid_at, sale_ex - own_sale_ex + own_refund_ex AS goods, cost - own_cost AS cost, swap_only FROM sale_order '
            // (the swap release, SW4; round 1, Codex 8: a swap-only sub order is no order, so it is left out of the order counters only: its money
            // (the replacement's cost on its own day) stays in the hours' and the headline's sums; an original whose every line was swapped is one)
            . "WHERE day IN (?, ?) AND paid_at IS NOT NULL AND parent_ref IS NULL AND (units > 0 OR swap_kept > 0 OR swap_only = 1) AND channel_id IN ({$in})",
            [$today, $last, ...$ids]) as $r) {
            $at = (new \DateTimeImmutable((string) $r['paid_at'], new \DateTimeZone('UTC')))->setTimezone($uk);
            $k = (string) $r['day'] === $today ? 'today' : 'last';
            // last week cut at the same UK clock time as today, for the hours as for the headline (the Codex review of stage B, #14)
            if ($k === 'last' && $at->format('H:i:s') > $cut) {
                continue;
            }
            $h = (int) $at->format('G');
            $order = (int) $r['swap_only'] === 0;
            $side[$k]['hours'][$h] += $order ? 1 : 0;
            $side[$k]['hourSales'][$h] += (int) $r['goods'];
            $side[$k]['sales'] += (int) $r['goods'];
            $side[$k]['cost'] += (int) $r['cost'];
            $side[$k]['orders'] += $order ? 1 : 0;
        }
        return $side + ['cut' => $now->format('H:i'), 'hour' => (int) $now->format('G'), 'lastDay' => $last];
    }

    /** The newest day each carrier's live bills reach (PLAN 4.3 W7): carrier => day. @return array<string, string> */
    private function billsTo(): array
    {
        $out = [];
        foreach ($this->db->all("SELECT carrier, MAX(period_to) AS d FROM carrier_invoice WHERE status = 'live' GROUP BY carrier ORDER BY carrier") as $r) {
            $out[(string) $r['carrier']] = (string) $r['d'];
        }
        return $out;
    }
}
