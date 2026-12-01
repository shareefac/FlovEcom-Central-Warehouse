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
    /**
     * The order-based cards (payment ways, refunds and discounts, sent in part and follow-ups, discounts per day, the orders sold at a loss) are
     * read up to this many days, as the products' lists (the lead, 1 Dec 2026, after the year-size benchmark: they read every order of the days);
     * over it they say "shown for up to 93 days"; the sales and profit figures and charts (the profit days) show the whole range.
     */
    public const ORDERS_MAX_DAYS = self::PRODUCT_MAX_DAYS;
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
     * days of the span ($spanFrom..$spanTo, default the rows' days): from the later of the span's first day and the shop's first day (its row's
     * `from`) to the span's last; none for a shop with no first day, or a first day after the span; never a shop the rows do not have. Every
     * field of every day is a number, and for each started shop the days of the rows' days ($from..$to), summed per field, are the row.
     * @param list<array<string, mixed>> $rows realProfit()'s rows
     * @param array<int, array<string, array<string, ?int>>> $days @return list<string> what differs ([] when it agrees)
     */
    public static function daysAgree(array $rows, array $days, string $from, string $to, ?string $spanFrom = null, ?string $spanTo = null): array
    {
        $spanFrom ??= $from;
        $spanTo ??= $to;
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
                $first = is_string($start) && $start > $spanFrom ? $start : $spanFrom;
                for ($d = $first; $d <= $spanTo; $d = RegularCostMath::addDays($d, 1)) {
                    $want[] = $d;
                }
            }
            $have = array_map('strval', array_keys($days[$sid] ?? []));
            if ($have !== $want) {
                $out[] = "shop {$sid}: the days are not its counted days" . ($want === [] ? ' (none)' : " {$want[0]}..{$spanTo}");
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
            // the day set's span: the page's days, the days before and the chips' days (a download: its days only)
            $spanFrom = $page ? min($from, $cf, $t->modify('-30 days')->format('Y-m-d'), $t->format('Y-m-01')) : $from;
            $spanTo = $page ? max($to, $today) : $to;
            $shops = $xv->shops();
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
            $cols = ['orders', 'units', 'sale_ex', 'order_refund_ex', 'cost', 'units_no_cost', 'delivery_ex', 'own_units', 'own_sale_ex', 'own_refund_ex', 'own_cost', 'own_no_cost'];
            foreach ($this->db->all('SELECT channel_id, day, COALESCE(SUM(orders), 0) AS orders, COALESCE(SUM(units), 0) AS units, COALESCE(SUM(sale_ex), 0) AS sale_ex, '
                . 'COALESCE(SUM(order_refund_ex), 0) AS order_refund_ex, COALESCE(SUM(cost), 0) AS cost, COALESCE(SUM(units_no_cost), 0) AS units_no_cost, '
                . 'COALESCE(SUM(delivery_ex), 0) AS delivery_ex, COALESCE(SUM(own_units), 0) AS own_units, COALESCE(SUM(own_sale_ex), 0) AS own_sale_ex, '
                . 'COALESCE(SUM(own_refund_ex), 0) AS own_refund_ex, COALESCE(SUM(own_cost), 0) AS own_cost, COALESCE(SUM(own_no_cost), 0) AS own_no_cost '
                . "FROM profit_day WHERE day BETWEEN ? AND ? AND channel_id IN ({$inRead}) GROUP BY channel_id, day"
                . ($page ? " UNION ALL SELECT -1, MIN(day), 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 FROM profit_day WHERE channel_id IN ({$in})"
                    // and the units waiting for their cost per day (ProfitViews::pending()'s read, ours: the Orders tile's note; channel -2)
                    . ' UNION ALL SELECT -2, day, SUM(units), 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 FROM sale_line WHERE cost_source IS NULL AND day BETWEEN ? AND ? '
                    . "AND removed_at IS NULL AND restocked = 0 AND item_owner IS NULL AND channel_id IN ({$in}) GROUP BY day" : ''),
                [$spanFrom, $spanTo, ...$read, ...($page ? [...$ids, $from, $to, ...$ids] : [])]) as $r) {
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
            $days = $this->withExpenses && $what !== 'shops' ? $xv->realProfitDays($spanFrom, $spanTo, $shop, true, $mode) : [];
            if (self::$tamper !== null) {
                $days = (self::$tamper)('days', $days);
            }
            $wf = $this->withExpenses && $page ? self::waterfall($rows) : null;
            if ($wf !== null && $wf['started'] && !$wf['ok']) {
                $log('dashboard: the waterfall check failed (its steps do not add up to real ' . $wf['real'] . ', or a shop\'s steps do not add up to its own)');
            }
            $differ = $this->withExpenses && $what !== 'shops' ? self::daysAgree($rows, $days, $from, $to, $spanFrom, $spanTo) : [];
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
            $points = $this->points($byDay, $useDays, $from, $to, $prev !== null ? [$cf, $ct] : null);
            $names = array_column($shops, 'name', 'id');
            $byId = array_column($allRows, null, 'shop_id');
            $shopRows = [];
            foreach ($what === 'days' ? [] : $shopIds as $sid) {
                $shopRows[] = ['id' => $sid, 'name' => (string) ($names[$sid] ?? $sid), 'f' => ProfitViews::figures($byShop[$sid] ?? []), 'real' => $byId[$sid] ?? null];
            }
            $out = ['from' => $from, 'to' => $to, 'cf' => $cf, 'ct' => $ct, 'compare' => $compare, 'hasBefore' => $hasBefore, 'first' => $first,
                'cur' => $cur, 'prev' => $prev, 'realNow' => $realNow, 'realPrev' => $realPrev, 'rows' => $rows, 'wf' => $wf, 'daysOk' => $daysOk,
                'points' => $points, 'shops' => $shopRows, 'withExpenses' => $this->withExpenses];
            if (!$page) {
                return $out;
            }
            $glance = [];
            foreach (['today' => [$today, $today], 'yesterday' => [$t->modify('-1 day')->format('Y-m-d'), $t->modify('-1 day')->format('Y-m-d')],
                'last_7' => [$t->modify('-6 days')->format('Y-m-d'), $today], 'this_month' => [$t->format('Y-m-01'), $today]] as $k => [$a, $b]) {
                $glance[] = ['key' => $k, 'from' => $a, 'to' => $b, 'sales' => $sum($a, $b)['goods'], 'real' => $this->withExpenses ? $realOn($a, $b) : null];
            }
            $orderDays = RegularCostMath::days($from, $to) <= self::ORDERS_MAX_DAYS;
            $orders = $orderDays ? $this->orderFacts($from, $to, $ids) : null;
            return $out + [
                'glance' => $glance, 'products' => RegularCostMath::days($from, $to) <= self::PRODUCT_MAX_DAYS ? [$by => $sv->topAndBottom($from, $to, $shop, $by)] : null,
                'today' => $this->todaySoFar($today, $nowUtc, $ids), 'orders' => $orders, 'partial' => $orders === null ? null : $this->partial($from, $to, $ids, $orders['resent']),
                'bills' => $this->seesBills ? $this->billsTo() : [],
            ];
        });
        // CW-1197 (DE18): the estimate could not be read on this request ("updating": its lock busy past the wait, or its tables refused): the
        // snapshot above ran without it (ProfitViews::estOn() is false, so is every row's est_on); the page and the downloads say so
        return $out + ['updating' => DeliveryEstimates::updating()];
    }

    /**
     * The day chart's points: by day (up to DAYS_MAX days), by week (Monday, up to WEEKS_MAX weeks) or by month: sales, orders, profit on goods,
     * real profit (the started shops' days; null where none counts) and the days before's sales at the same place (null when none).
     *
     * @param array<string, array<string, int>> $byDay
     * @param array<int, array<string, array<string, ?int>>> $days
     * @param array{0: string, 1: string}|null $before
     * @return array{by: string, list: list<array<string, mixed>>}
     */
    private function points(array $byDay, array $days, string $from, string $to, ?array $before): array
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
            $out[$k] ??= ['key' => $k, 'from' => $d, 'to' => $d, 'raw' => [], 'real' => null, 'before' => null];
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
        $i = 0;
        $prevKeys = [];
        if ($before !== null) {
            for ($d = $before[0]; $d <= $before[1]; $d = RegularCostMath::addDays($d, 1)) {
                $prevKeys[$key($d)][] = $d;
            }
        }
        $prevList = array_values($prevKeys);
        foreach ($out as $p) {
            $f = ProfitViews::figures($p['raw']);
            $b = null;
            if (isset($prevList[$i])) {
                $raw = [];
                foreach ($prevList[$i] as $d) {
                    foreach ($byDay[$d] ?? [] as $k => $v) {
                        $raw[$k] = ($raw[$k] ?? 0) + $v;
                    }
                }
                $b = ProfitViews::figures($raw)['goods'];
            }
            $list[] = ['from' => $p['from'], 'to' => $p['to'], 'sales' => $f['goods'], 'orders' => $f['orders'], 'profit' => $f['profit'], 'margin_bp' => $f['margin_bp'],
                'real' => $p['real'], 'before' => $b];
            $i++;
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
        foreach ($this->db->all('SELECT day, paid_at, sale_ex - order_refund_ex - own_sale_ex + own_refund_ex AS goods, cost - own_cost AS cost FROM sale_order '
            . "WHERE day IN (?, ?) AND paid_at IS NOT NULL AND parent_ref IS NULL AND units > 0 AND channel_id IN ({$in})", [$today, $last, ...$ids]) as $r) {
            $at = (new \DateTimeImmutable((string) $r['paid_at'], new \DateTimeZone('UTC')))->setTimezone($uk);
            $k = (string) $r['day'] === $today ? 'today' : 'last';
            // last week cut at the same UK clock time as today, for the hours as for the headline (the Codex review of stage B, #14)
            if ($k === 'last' && $at->format('H:i:s') > $cut) {
                continue;
            }
            $h = (int) $at->format('G');
            $side[$k]['hours'][$h]++;
            $side[$k]['hourSales'][$h] += (int) $r['goods'];
            $side[$k]['sales'] += (int) $r['goods'];
            $side[$k]['cost'] += (int) $r['cost'];
            $side[$k]['orders']++;
        }
        return $side + ['cut' => $now->format('H:i'), 'hour' => (int) $now->format('G'), 'lastDay' => $last];
    }

    /**
     * The orders' facts of the days (PLAN 4.3 W8-W10), in ONE read (CW-1198, #5): by payment way (the order definition of the Orders tile: units
     * left), all paid orders that are not re-sends (refunds, discounts, re-sends, the ones with nothing left), the orders sold at a loss, the
     * discounts per day and the re-sent orders per day.
     *
     * @param list<int> $ids
     * @return array{ways: array<string, int>, all: array<string, int>, discounts: array<string, array{inc: int, orders: int}>, resent: array<string, int>}
     */
    private function orderFacts(string $from, string $to, array $ids): array
    {
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $keys = ['paid', 'nothing_left', 'refunded', 'goods_refund_inc', 'delivery_refund_inc', 'discount_inc', 'goods_inc', 'resends', 'resent_orders', 'resend_cost', 'at_loss'];
        $all = array_fill_keys($keys, 0);
        $ways = [];
        $discounts = [];
        $resent = [];
        foreach ($this->db->all('SELECT day, gateway, COUNT(*) AS paid, SUM(units > 0) AS counted, SUM(units = 0) AS nothing_left, '
            . 'SUM(line_refund_inc + order_refund_inc + delivery_refund_inc > 0) AS refunded, SUM(line_refund_inc + order_refund_inc) AS goods_refund_inc, '
            . 'SUM(delivery_refund_inc) AS delivery_refund_inc, SUM(discount_inc) AS discount_inc, SUM(goods_inc) AS goods_inc, SUM(resends) AS resends, '
            . 'SUM(resends > 0) AS resent_orders, SUM(resend_cost) AS resend_cost, SUM(units > 0 AND margin_bp < 0) AS at_loss, SUM(discount_inc > 0) AS with_d '
            // the days' index (ix_sale_order_day): never the channel's whole primary key (the year-size benchmark: the optimiser took it)
            . "FROM sale_order FORCE INDEX (ix_sale_order_day) WHERE day BETWEEN ? AND ? AND paid_at IS NOT NULL AND parent_ref IS NULL AND channel_id IN ({$in}) "
            . 'GROUP BY day, gateway', [$from, $to, ...$ids]) as $r) {
            foreach ($keys as $k) {
                $all[$k] += (int) $r[$k];
            }
            $g = (string) $r['gateway'];
            if ((int) $r['counted'] > 0) {
                $ways[$g] = ($ways[$g] ?? 0) + (int) $r['counted'];
            }
            $d = (string) $r['day'];
            $discounts[$d] = ['inc' => ($discounts[$d]['inc'] ?? 0) + (int) $r['discount_inc'], 'orders' => ($discounts[$d]['orders'] ?? 0) + (int) $r['with_d']];
            if ((int) $r['resent_orders'] > 0) {
                $resent[$d] = ($resent[$d] ?? 0) + (int) $r['resent_orders'];
            }
        }
        // the most used way first, then by name (as before: ORDER BY n DESC, gateway)
        uksort($ways, static fn (string $a, string $b): int => [$ways[$b], $a] <=> [$ways[$a], $b]);
        ksort($discounts);
        return ['ways' => $ways, 'all' => $all, 'discounts' => $discounts, 'resent' => $resent];
    }

    /**
     * Sent in part and follow-ups per day (the owner's addition, PLAN 13): orders with a part parcel (sale_parcel.is_partial) and orders with two
     * or more parcels, on the order's paid day; follow-up parcels on their UK label day: every live labelled parcel of an order after its FIRST
     * live labelled parcel, the first found over the order's whole history (the Codex review of stage B, #10: an order paid before the days
     * still has its follow-ups in them); re-sent orders on the paid day ($resent: orderFacts()).
     *
     * @param list<int> $ids
     * @param array<string, int> $resent day => re-sent orders
     * @return array{days: array<string, array{part: int, multi: int, follow: int, resent: int}>, total: array{part: int, multi: int, follow: int, resent: int}}
     */
    private function partial(string $from, string $to, array $ids, array $resent): array
    {
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $days = [];
        $blank = ['part' => 0, 'multi' => 0, 'follow' => 0, 'resent' => 0];
        $uk = new \DateTimeZone('Europe/London');
        $lo = (new \DateTimeImmutable($from . ' 00:00:00', $uk))->modify('-1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $hi = (new \DateTimeImmutable($to . ' 23:59:59', $uk))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        // the orders paid on the days (by ix_sale_order_day) with their live parcels: those with a part parcel, those with two or more; per paid
        // day (the year-size benchmark of e05ecc6: ONE statement over a union of orders and parcels took 5.5 s for a month, the join of every
        // parcel of the whole table; these two each read their own index range)
        foreach ($this->db->all('SELECT day, COALESCE(SUM(n >= 2), 0) AS multi, COALESCE(SUM(part = 1), 0) AS part FROM (SELECT o.day AS day, COUNT(*) AS n, '
            . 'MAX(p.is_partial) AS part FROM sale_order o FORCE INDEX (ix_sale_order_day) JOIN sale_parcel p ON p.channel_id = o.channel_id AND p.order_ref = o.order_ref AND p.removed_at IS NULL '
            . "WHERE o.day BETWEEN ? AND ? AND o.parent_ref IS NULL AND o.channel_id IN ({$in}) GROUP BY o.channel_id, o.order_ref, o.day "
            . 'HAVING COUNT(*) >= 2 OR MAX(p.is_partial) = 1) x GROUP BY day', [$from, $to, ...$ids]) as $r) {
            $d = (string) $r['day'];
            $days[$d] = ['part' => (int) $r['part'], 'multi' => (int) $r['multi']] + $blank;
        }
        // the follow-ups: the live parcels labelled around the days (by ix_sale_parcel_label) of orders that are not re-sends, each with an EARLIER
        // live labelled parcel of its order (label time, then its key: the order's first labelled parcel, over its whole history, is never one)
        // counted per UTC hour in the database (a UK day is whole UTC hours, both clock changes too), the hours put on their UK day here
        foreach ($this->db->all("SELECT DATE_FORMAT(p.label_at, '%Y-%m-%d %H:00:00') AS h, COUNT(*) AS n FROM sale_parcel p FORCE INDEX (ix_sale_parcel_label) "
            . 'JOIN sale_order o ON o.channel_id = p.channel_id AND o.order_ref = p.order_ref AND o.parent_ref IS NULL '
            . "WHERE p.label_at BETWEEN ? AND ? AND p.removed_at IS NULL AND p.channel_id IN ({$in}) AND EXISTS (SELECT 1 FROM sale_parcel q "
            . 'WHERE q.channel_id = p.channel_id AND q.order_ref = p.order_ref AND q.removed_at IS NULL AND q.label_at IS NOT NULL '
            . 'AND (q.label_at < p.label_at OR (q.label_at = p.label_at AND q.parcel_ref < p.parcel_ref))) GROUP BY h', [$lo, $hi, ...$ids]) as $r) {
            $ld = (new \DateTimeImmutable((string) $r['h'], new \DateTimeZone('UTC')))->setTimezone($uk)->format('Y-m-d');
            if ($ld >= $from && $ld <= $to) {
                $days[$ld] ??= $blank;
                $days[$ld]['follow'] += (int) $r['n'];
            }
        }
        foreach ($resent as $d => $n) {
            $days[$d] ??= $blank;
            $days[$d]['resent'] = $n;
        }
        ksort($days);
        $total = $blank;
        foreach ($days as $d) {
            foreach ($blank as $k => $_) {
                $total[$k] += $d[$k];
            }
        }
        return ['days' => $days, 'total' => $total];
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
