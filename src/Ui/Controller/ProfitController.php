<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Profit\Replacements;
use CW\Profit\SaleSwaps;
use CW\Settings;
use CW\Ui\Context;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * The Profit section (profit step 1; docs/decisions.md PR23-PR28): read only, profit.view (the Finance job). The summary (today, yesterday,
 * the last 7 and 30 days, this month and last month), by day / week / month, by shop / product / brand / supplier, the orders (a period
 * and a store, an order number, lowest margin first) with each order's page, and the items sold with no buying price. Every figure comes
 * from CW\Profit\ProfitViews; the days are UK days; the longest period is the reports' own setting (reports.sales_max_days).
 */
final class ProfitController
{
    public const PATH = '/ui/profit';
    public const PERM = 'profit.view';

    public function summary(Context $ctx): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        $stores = $views->stores();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        $today = ProfitViews::today();
        $storeParam = self::param($ctx, $store);
        $rows = array_map(static fn (array $p): array => $p + ['label' => Words::PROFIT[$p['key']],
            'no_cost_href' => Html::url(self::PATH . '/no-cost', ['period' => 'choose', 'from' => $p['from'], 'to' => $p['to'], 'store' => $storeParam]),
            'orders_href' => Html::url(self::PATH . '/orders', ['period' => 'choose', 'from' => $p['from'], 'to' => $p['to'], 'store' => $storeParam])],
            $views->summary($today, $store));
        return $ctx->page('profit_summary', ['rows' => $rows, 'stores' => $stores, 'storeId' => $store, 'today' => $today], 200,
            ['title' => Words::MENU['profit_summary']]);
    }

    /**
     * Profit > Dashboard (CW-1198, 0088; docs/decisions.md OV9, OV11-OV14; PLAN 4 and 13): the Profit section's first page, read only
     * (profit.view). For the shop (Ui\StoreChoice) and the days chosen (at most the smaller of 366 days and reports.sales_max_days, worked out
     * once: every link carries exactly those From / To dates), every figure from Profit\OwnerDashboard's one snapshot; each opens the Profit page
     * behind it for the same shop and days. Without expenses.view the real profit parts are not read and not drawn (EX22).
     */
    public function dashboard(Context $ctx): HtmlResponse
    {
        $stores = (new \CW\Expenses\ExpenseViews($ctx->db))->realShops(); // CW-1230 (MC15): the three shops and the money channels
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        $req = $ctx->req;
        $max = min(\CW\Profit\OwnerDashboard::MAX_DAYS, Settings::number($ctx->db, 'reports.sales_max_days', 366));
        $today = ProfitViews::today();
        [$period, $from, $to, $cut] = \CW\Profit\OwnerDashboard::period($req->param('period'), $req->param('from'), $req->param('to'), $today, $max);
        // The tick: on unless the form (which always sends `cmp`) left it unticked.
        $compare = $req->param('cmp') === null || $req->param('compare') === '1';
        $me = $ctx->me();
        $withExpenses = $me->can(ExpensesController::PERM_VIEW);
        $by = in_array($req->param('by'), ['product', 'brand', 'supplier'], true) ? (string) $req->param('by') : 'product';
        $d = (new \CW\Profit\OwnerDashboard($ctx->db, $ctx->caller(), $withExpenses, $me->can(DeliveryBillsController::PERM_VIEW), null, $stores))
            ->build($store, $from, $to, $compare, $today, gmdate('Y-m-d H:i:s'), static fn (string $m) => $ctx->log($m), 'page', $by);
        $sc = $ctx->storeChoice();
        $sp = $sc->param($store);
        $days = ['period' => 'choose', 'from' => $from, 'to' => $to];
        $at = static fn (string $path, array $q = []): string => Html::url($path, $q);
        $links = [
            'orders' => $at(self::PATH . '/orders', $days + ['store' => $sp]),
            'real' => $at(self::PATH . '/real', $days + ['store' => $sp]),
            'periods' => $at(self::PATH . '/periods', $days + ['store' => $sp]),
            'products' => $at(self::PATH . '/by', $days + ['by' => 'product', 'store' => $sp]),
            'by_shop' => $at(self::PATH . '/by', $days + ['by' => 'shop', 'store' => $sp]),
            'no_cost' => $at(self::PATH . '/no-cost', $days + ['store' => $sp]),
            'loss' => $at(self::PATH . '/orders', $days + ['store' => $sp, 'low' => '1']),
            'est' => $at(self::PATH . '/not-billed', $days + ['store' => $sp]),
            'expenses' => $withExpenses ? $at(ExpensesController::PATH, ['from' => $from, 'to' => $to, 'shop' => $sp]) : null,
            'regular' => $withExpenses ? $at(RegularCostsController::PATH, ['from' => $from, 'to' => $to, 'shop' => $sp]) : null,
            'card_fees' => $withExpenses ? GpFeesController::PATH : null,
            'bills' => $me->can(DeliveryBillsController::PERM_VIEW) ? DeliveryBillsController::PATH : null,
            'refresh' => $at(self::PATH . '/dashboard', ['period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null,
                'store' => $sp]),
        ];
        // The day chart's points, each bar a link to Profit by day for its days.
        $line = in_array($req->param('line'), ['real', 'profit', 'orders'], true) ? (string) $req->param('line') : ($d['realNow'] !== null ? 'real' : 'profit');
        $points = [];
        foreach ($d['points']['list'] as $p) {
            $lv = match ($line) { 'orders' => null, 'profit' => $p['profit'], default => $p['real'] };
            $label = $d['points']['by'] === 'month' ? (new \DateTimeImmutable($p['from']))->format('M') : (new \DateTimeImmutable($p['from']))->format('j M');
            $tip = [$p['from'] === $p['to'] ? Html::day($p['from']) : Html::day($p['from']) . ' - ' . Html::day($p['to']),
                Words::DASH['sales'] . ' ' . \CW\Ui\Charts::pounds($p['sales']), Words::DASH['orders'] . ' ' . number_format($p['orders']),
                Words::DASH['line_profit'] . ' ' . \CW\Ui\Charts::pounds($p['profit']) . ' (' . ProfitViews::pct($p['margin_bp']) . ')'];
            if ($p['real'] !== null) {
                $tip[] = Words::DASH['real'] . ' ' . \CW\Ui\Charts::pounds($p['real']);
            }
            $points[] = ['bar' => $line === 'orders' ? $p['orders'] : $p['sales'], 'line' => $lv, 'faint' => $line === 'orders' ? null : $p['before'], 'label' => $label,
                'tip' => $tip, 'part' => $p['to'] === $today, 'href' => $at(self::PATH . '/periods', ['by' => 'day', 'period' => 'choose', 'from' => $p['from'], 'to' => $p['to'], 'store' => $sp])];
        }
        $chart = \CW\Ui\Charts::bars($points, [$line === 'orders' ? Words::DASH['line_orders'] : Words::DASH['bars_sales'],
            $line === 'orders' ? null : ($d['daysOk'] || $line === 'profit' ? Words::DASH['line_' . $line] : null), $d['prev'] !== null && $line !== 'orders' ? Words::DASH['faint_before'] : null],
            'day-chart', $line !== 'orders');
        // The waterfall's steps, each a link to what is in it.
        $wfChart = null;
        $marks = self::realMarks($d['rows'], $d['wf']);
        $gpEst = $marks['gp_est'];
        if ($d['wf'] !== null && $d['wf']['started'] && $d['wf']['ok']) {
            $hrefs = ['goods' => $links['orders'], 'cost' => $links['orders'], 'delivery' => $links['by_shop'], 'delivery_cost' => $links['by_shop'], 'delivery_est' => $links['est'],
                'fees' => $links['real'], 'gp' => $links['card_fees'], 'expenses' => $links['expenses'], 'regular' => $links['regular']];
            $steps = array_map(static fn (array $st): array => ['label' => Words::DASH['wf_' . $st['key']], 'amount' => (int) $st['amount'], 'href' => $hrefs[$st['key']] ?? null,
                // "estimated": the delivery not billed yet always; the card fees only when the payment card says so (part estimated, or an
                // invoice still being spread: Codex 28)
                'mark' => $st['key'] === 'delivery_est' || ($st['key'] === 'gp' && $gpEst) ? Words::DASH['estimated'] : null,
                // and the card fees' row shows it as a chip, as the Payment fees card does (the owner, 1 Dec 2026); the delivery's row says it in
                // its own words ("Delivery not billed yet (estimated)")
                'chips' => $st['key'] === 'gp' && $gpEst ? [['text' => Words::DASH['estimated'], 'tip' => Words::DASH['gp_tip']]] : []], $d['wf']['steps']);
            // the Real profit row: exactly the Real profit tile's chips, their tips too (one list, realMarks), so the two never disagree
            $realWords = array_column($marks['chips'], 'text');
            $wfChart = \CW\Ui\Charts::waterfall($steps, ['label' => Words::DASH['wf_real'], 'amount' => (int) $d['wf']['real'], 'href' => $links['real'],
                'mark' => $realWords === [] ? null : implode(', ', $realWords), 'chips' => $marks['chips']]);
        }
        $hours = [];
        foreach ($d['today']['today']['hours'] as $h => $n) {
            if ($h > $d['today']['hour']) {
                break;
            }
            $hours[] = ['bar' => $n, 'line' => $d['today']['last']['hours'][$h], 'faint' => null, 'label' => (string) $h, 'part' => $h === $d['today']['hour'],
                'tip' => explode('|', Words::say('DASH', 'hour_tip', str_pad((string) $h, 2, '0', STR_PAD_LEFT), str_pad((string) (($h + 1) % 24), 2, '0', STR_PAD_LEFT),
                    number_format($n), \CW\Ui\Charts::pounds($d['today']['today']['hourSales'][$h]), number_format($d['today']['last']['hours'][$h]))), 'href' => null];
        }
        $hourChart = \CW\Ui\Charts::bars($hours, [Words::DASH['hours'], Words::DASH['line_orders'], null], 'hour-chart', false);
        $ways = [];
        foreach ($d['orders']['ways'] ?? [] as $code => $n) {
            $ways[] = ['label' => self::gateway((string) $code), 'value' => $n];
        }
        $gifts = $req->param('gifts') !== '1';
        $names = array_column($stores, 'name', 'id');
        // a shop row opens that shop for this page only: no pick (only "Keep this shop" keeps one; the Codex review of stage B, #13)
        $shopLinks = [];
        foreach ($d['shops'] as $row) {
            $shopLinks[$row['id']] = $at(self::PATH . '/dashboard', ['store' => $sc->param($row['id']), 'period' => 'choose', 'from' => $from, 'to' => $to]);
        }
        return $ctx->page('profit_dashboard', [
            'd' => $d, 'links' => $links, 'chart' => $chart, 'line' => $line, 'wfChart' => $wfChart, 'hourChart' => $hourChart, 'waysChart' => $ways === [] ? null
                : \CW\Ui\Charts::share($ways, Words::DASH['ways']), 'ways' => $ways, 'by' => $by, 'gifts' => $gifts, 'shopLinks' => $shopLinks,
            'shopName' => $store === null ? Words::DASH['all_shops'] : (string) ($names[$store] ?? ''), 'storeId' => $store, 'stores' => $stores, 'storeParam' => $sp,
            'period' => $period, 'periods' => \CW\Profit\OwnerDashboard::PERIODS, 'from' => $from, 'to' => $to, 'cut' => $cut, 'max' => $max, 'compare' => $compare,
            'today' => $today, 'asAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/London'))->format('H:i'),
            'firstName' => (string) (explode(' ', trim($me->displayName))[0] ?? ''),
            'gpEst' => $gpEst, 'noCost' => $marks['no_cost'], 'realChips' => $marks['chips'],
            // a download is the table as shown: its shop, days, list and gift setting (the Codex review of stage B, #12)
            'download' => static fn (string $table, string $fmt): string => $at(self::PATH . '/dashboard.' . $fmt, ['table' => $table, 'period' => 'choose', 'from' => $from, 'to' => $to,
                'store' => $sp, 'by' => $table === 'products' ? $by : null, 'gifts' => $table === 'products' && !$gifts ? '1' : null]),
        ], 200, ['title' => Words::MENU['profit_dashboard']]);
    }

    /**
     * The Dashboard's marks of Real profit (CW-1198 follow-up, the owner on live, 1 Dec 2026), from Real profit's rows of the page's shop(s) and
     * the waterfall: `gp_est` the card fees estimated on a started shop (a part of them estimated, or an invoice of these days still being
     * spread: Codex 28; the Payment fees card, Needs a look and the waterfall's card fees row), `no_cost` the units of the started shops waiting
     * for their buying price, and `chips` THE one list of the Real profit tile AND the waterfall's Real profit row (so the two never disagree):
     * "estimated" while the delivery not billed yet is in it (the estimate on) or the card fees are estimated, its tip saying which; "not
     * complete" while a unit waits for its buying price. No chip while there is no Real profit to show (no waterfall, or no shop started).
     *
     * @param list<array<string, mixed>> $rows Real profit's rows (ExpenseViews::realProfit)
     * @param ?array<string, mixed> $wf the waterfall (OwnerDashboard::waterfall), null without the expenses
     * @return array{gp_est: bool, no_cost: int, chips: list<array{text: string, tip: string}>}
     */
    public static function realMarks(array $rows, ?array $wf): array
    {
        $gpEst = false;
        $noCost = 0;
        foreach ($rows as $r) {
            if ($r['started']) {
                $gpEst = $gpEst || (int) $r['gp_est'] > 0 || (bool) $r['gp_due'];
                $noCost += (int) $r['no_cost'];
            }
        }
        $chips = [];
        if ($wf !== null && $wf['started']) {
            $why = array_merge((bool) $wf['est_on'] ? [Words::DASH['est_tip']] : [], $gpEst ? [Words::DASH['gp_tip']] : []);
            if ($why !== []) {
                $chips[] = ['text' => Words::DASH['estimated'], 'tip' => implode(' ', $why)];
            }
            if ($noCost > 0) {
                $chips[] = ['text' => Words::DASH['incomplete'], 'tip' => Words::say('DASH', 'incomplete_tip', number_format($noCost))];
            }
        }
        return ['gp_est' => $gpEst, 'no_cost' => $noCost, 'chips' => $chips];
    }

    /** GET /ui/profit/periods.csv | .xlsx (CW-1198, PLAN 5.5, 7.2 b): Profit by day's rows as the page shows them, for its shop and days. */
    public function periodsCsv(Context $ctx): HtmlResponse
    {
        return $this->periodsFile($ctx, 'csv');
    }

    public function periodsXlsx(Context $ctx): HtmlResponse
    {
        return $this->periodsFile($ctx, 'xlsx');
    }

    private function periodsFile(Context $ctx, string $fmt): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        [$store] = self::store($ctx, $views->stores());
        [, $from, $to] = self::period($ctx);
        $by = in_array($ctx->req->param('by'), ProfitViews::GROUPS, true) ? (string) $ctx->req->param('by') : 'day';
        // the rows and whether the estimate is in them from ONE moment; with it on, its column is in the file as on the page (the Codex review of
        // stage B, #12: the delivery after cost is then reconciled in the file too)
        [$rows, $estOn] = ProfitDays::snapshot($ctx->db, static fn (): array => [$views->periods($from, $to, $store, $by), $views->estOn()]);
        $cols = [['from', 'text'], ['to', 'text'], ['orders', 'number'], ['units', 'number'], ['goods_sold_ex_vat', 'number'], ['buying_cost', 'number'], ['profit', 'number'],
            ['margin_pct', 'number'], ['delivery_charged_ex_vat', 'number'], ['delivery_cost', 'number'], ['charges_not_on_an_order', 'number'],
            ...($estOn ? [['delivery_not_billed_estimated', 'number']] : []), ['delivery_after_cost', 'number'], ['units_no_price', 'number']];
        $out = $fmt === 'xlsx' ? new \CW\Output\XlsxWriter($cols) : new \CW\Output\CsvWriter($cols);
        foreach ($rows as $r) {
            $f = $r['f'];
            $out->add([$r['from'], $r['to'], $f['orders'], $f['units'], ProfitViews::gbp($f['goods']), ProfitViews::gbp($f['cost']), ProfitViews::gbp($f['profit']),
                ProfitViews::pctCell($f['margin_bp']), ProfitViews::gbp($f['delivery']), ProfitViews::gbp($f['delivery_cost']), ProfitViews::gbp($f['delivery_other']),
                ...($estOn ? [ProfitViews::gbp($f['delivery_est'])] : []), ProfitViews::gbp($f['delivery_result']), $f['no_cost'] + $f['pending']]);
        }
        // CW-1197 DE18: the estimate "updating" on this request (its column left out, as on the page): the file says so (its last row)
        if (\CW\Profit\DeliveryEstimates::updating()) {
            $out->add([Words::PROFIT['est_updating'], ...array_fill(0, count($cols) - 1, null)]);
        }
        return self::file($out, $fmt, 'profit-by-' . $by . '-' . $from . '-' . $to);
    }

    /** GET /ui/profit/by.csv | .xlsx (CW-1198, PLAN 5.5, 7.2 b): Profit by product / brand / supplier / shop rows as the page shows them. */
    public function breakdownCsv(Context $ctx): HtmlResponse
    {
        return $this->breakdownFile($ctx, 'csv');
    }

    public function breakdownXlsx(Context $ctx): HtmlResponse
    {
        return $this->breakdownFile($ctx, 'xlsx');
    }

    private function breakdownFile(Context $ctx, string $fmt): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        [$store] = self::store($ctx, $views->stores());
        [, $from, $to] = self::period($ctx);
        $by = in_array($ctx->req->param('by'), ProfitViews::BY, true) ? (string) $ctx->req->param('by') : 'product';
        $sort = in_array($ctx->req->param('sort'), ProfitViews::SORTS, true) ? (string) $ctx->req->param('sort') : 'profit';
        // The page's columns for this caller (the final review of f2b4b0c3, astra 20): the margin's "not complete" mark and the units with no
        // buying price (and those waiting); by shop its delivery, the estimate while it is on, and with expenses.view its expenses, regular
        // costs and Real profit, all from the page's ONE moment. Money and margins are number cells (null when there is none; Fable L3).
        $withExpenses = $by === 'shop' && $ctx->me()->can(ExpensesController::PERM_VIEW);
        $exp = new \CW\Expenses\ExpenseViews($ctx->db, $ctx->caller());
        [$result, $real] = ProfitDays::snapshot($ctx->db, static fn (): array => [$views->breakdown($from, $to, $store, $by, $sort),
            $withExpenses ? $exp->realProfit($from, $to, $store) : []]);
        $real = array_column($real, null, 'shop_id');
        $rows = $result['rows'];
        $estOn = $by === 'shop' && ($rows[0]['f']['est_on'] ?? false) === true;
        $cols = [['name', 'text'], ['code', 'text'], ['units', 'number'], ['goods_sold_ex_vat', 'number'], ['buying_cost', 'number'], ['profit', 'number'], ['margin_pct', 'number'],
            ['margin_not_complete', 'text'], ['units_no_price', 'number'], ['units_waiting_price', 'number'],
            ...($by === 'shop' ? [['delivery_charged_ex_vat', 'number'], ['delivery_cost', 'number'], ['charges_not_on_an_order', 'number'],
                ...($estOn ? [['delivery_not_billed_estimated', 'number']] : []), ['delivery_after_cost', 'number']] : []),
            ...($withExpenses ? [['expenses', 'number'], ['regular_costs', 'number'], ['real_profit', 'number'], ['real_profit_note', 'text']] : [])];
        $out = $fmt === 'xlsx' ? new \CW\Output\XlsxWriter($cols) : new \CW\Output\CsvWriter($cols);
        $notStarted = static fn (?string $first): string => $first === null ? Words::PROFIT['real_not_set'] : Words::say('PROFIT', 'real_not_started', Html::day($first));
        foreach ($rows as $r) {
            $f = $r['f'];
            $line = [$r['label'], $r['code'], $f['units'], ProfitViews::gbp($f['goods']), ProfitViews::gbp($f['cost']), ProfitViews::gbp($f['profit']), ProfitViews::pctCell($f['margin_bp']),
                $f['incomplete'] ? Words::PROFIT['incomplete'] : '', $f['no_cost'], $f['pending']];
            if ($by === 'shop') {
                $line = [...$line, ProfitViews::gbp($f['delivery']), ProfitViews::gbp($f['delivery_cost']), ProfitViews::gbp($f['delivery_other']),
                    ...($estOn ? [ProfitViews::gbp($f['delivery_est'])] : []), ProfitViews::gbp($f['delivery_result'])];
            }
            if ($withExpenses) {
                $rp = $real[(int) $r['id']] ?? null;
                $line = [...$line, ...match (true) {
                    $rp === null => [null, null, null, Words::PROFIT['real_not_a_shop']],
                    !$rp['started'] => [null, null, null, $notStarted($rp['from'])],
                    default => [ProfitViews::gbp((int) $rp['expenses']), ProfitViews::gbp((int) $rp['regular']), ProfitViews::gbp((int) $rp['real']),
                        trim(($rp['counted_from'] !== null ? Words::say('PROFIT', 'real_cell_from', Html::day((string) $rp['counted_from'])) : '')
                            . ($rp['incomplete'] ? ' ' . Words::PROFIT['real_cell_incomplete'] : ''))],
                }];
            }
            $out->add($line);
        }
        // CW-1197 DE18: the estimate "updating" on this request (its column left out, as on the page): the file says so (its last row)
        if ($by === 'shop' && \CW\Profit\DeliveryEstimates::updating()) {
            $out->add([Words::PROFIT['est_updating'], ...array_fill(0, count($cols) - 1, null)]);
        }
        return self::file($out, $fmt, 'profit-by-' . $by . '-' . $from . '-' . $to);
    }

    /** A download of a Profit table (FilesController::download: an attachment with its sandbox policy). */
    private static function file(\CW\Output\CsvWriter|\CW\Output\XlsxWriter $out, string $fmt, string $name): HtmlResponse
    {
        return $fmt === 'xlsx' ? FilesController::download($out->output(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $name . '.xlsx')
            : FilesController::download($out->output(), 'text/csv; charset=utf-8', $name . '.csv');
    }

    /** GET /ui/profit/dashboard.csv | .xlsx?table=days|shops|products (CW-1198, PLAN 5.5): the Dashboard's tables as shown, for its shop and days. */
    public function dashboardCsv(Context $ctx): HtmlResponse
    {
        return $this->dashboardFile($ctx, 'csv');
    }

    public function dashboardXlsx(Context $ctx): HtmlResponse
    {
        return $this->dashboardFile($ctx, 'xlsx');
    }

    private function dashboardFile(Context $ctx, string $fmt): HtmlResponse
    {
        $stores = (new \CW\Expenses\ExpenseViews($ctx->db))->realShops(); // CW-1230 (MC15): the three shops and the money channels
        // A download never keeps a shop: the address's shop, or the shop the page would show
        [$store] = self::store($ctx, $stores);
        $req = $ctx->req;
        $max = min(\CW\Profit\OwnerDashboard::MAX_DAYS, Settings::number($ctx->db, 'reports.sales_max_days', 366));
        $today = ProfitViews::today();
        [, $from, $to] = \CW\Profit\OwnerDashboard::period($req->param('period'), $req->param('from'), $req->param('to'), $today, $max);
        $me = $ctx->me();
        $withExpenses = $me->can(ExpensesController::PERM_VIEW);
        $table = in_array($req->param('table'), ['days', 'shops', 'products'], true) ? (string) $req->param('table') : 'days';
        $by = in_array($req->param('by'), ['product', 'brand', 'supplier'], true) ? (string) $req->param('by') : 'product';
        // only what the file exports is built (the Codex review of stage B, #5), with the page's own columns and filters (#12)
        $d = (new \CW\Profit\OwnerDashboard($ctx->db, $ctx->caller(), $withExpenses, false, null, $stores))
            ->build($store, $from, $to, false, $today, gmdate('Y-m-d H:i:s'), static fn (string $m) => $ctx->log($m), $table, $by);
        $money = static fn (?int $p): ?string => $p === null ? null : ProfitViews::gbp($p);
        if ($table === 'shops') {
            // Real profit: only with the expenses (as the page's column), each shop's row (a shop not started: when it starts, as the page)
            // money and margins as number cells, null when there is none; a shop's start in a text column of its own (astra 27, Fable L3)
            $cols = [['shop', 'text'], ['orders', 'number'], ['sales_ex_vat', 'number'], ['profit_on_goods', 'number'], ['margin_pct', 'number'],
                ...($withExpenses ? [['real_profit', 'number'], ['real_profit_note', 'text']] : [])];
            $rows = array_map(static fn (array $r): array => [$r['name'], $r['f']['orders'], $money($r['f']['goods']), $money($r['f']['profit']), ProfitViews::pctCell($r['f']['margin_bp']),
                ...($withExpenses ? match (true) {
                    $r['real'] === null => [null, ''],
                    !$r['real']['started'] => [null, $r['real']['from'] === null ? Words::DASH['no_start'] : Words::say('DASH', 'not_started', Html::day((string) $r['real']['from']))],
                    default => [$r['real']['real'] === null ? null : $money((int) $r['real']['real']), ''],
                } : [])], $d['shops']);
        } elseif ($table === 'products') {
            // the gift setting of the table: gifts left out unless gifts=1 (the page's tick)
            $cols = [['list', 'text'], ['name', 'text'], ['units', 'number'], ['sales_ex_vat', 'number'], ['cost', 'number'], ['profit', 'number'], ['margin_pct', 'number']];
            $rows = [];
            $lists = ['top' => 'top', 'losses' => $req->param('gifts') === '1' ? 'losses' : 'losses_no_gifts'];
            foreach ($lists as $list => $key) {
                foreach ($d['products'][$by][$key] ?? [] as $r) {
                    $rows[] = [$list, $r['label'], $r['f']['units'], $money($r['f']['goods']), $money($r['f']['cost']), $money($r['f']['profit']), ProfitViews::pctCell($r['f']['margin_bp'])];
                }
            }
        } else {
            // the daily Real profit only while the day check holds (#3) and with the expenses (the page's column)
            $real = $withExpenses && $d['daysOk'];
            $cols = [['from', 'text'], ['to', 'text'], ['orders', 'number'], ['sales_ex_vat', 'number'], ['profit_on_goods', 'number'], ['margin_pct', 'number'], ...($real ? [['real_profit', 'number']] : [])];
            $rows = array_map(static fn (array $p): array => [$p['from'], $p['to'], $p['orders'], $money($p['sales']), $money($p['profit']), ProfitViews::pctCell($p['margin_bp']),
                ...($real ? [$money($p['real'])] : [])], $d['points']['list']);
        }
        // CW-1197 DE18: the estimate "updating" on this request: the Real profit in the file is without it, and the file says so (its last row)
        if (($d['updating'] ?? false) && $withExpenses && $table !== 'products') {
            $rows[] = [Words::PROFIT['est_updating'], ...array_fill(0, count($cols) - 1, null)];
        }
        $out = $fmt === 'xlsx' ? new \CW\Output\XlsxWriter($cols) : new \CW\Output\CsvWriter($cols);
        foreach ($rows as $r) {
            $out->add($r);
        }
        return self::file($out, $fmt, 'dashboard-' . $table . '-' . $from . '-' . $to);
    }

    public function periods(Context $ctx): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        $stores = $views->stores();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        [$period, $from, $to, $warn] = self::period($ctx);
        $by = in_array($ctx->req->param('by'), ProfitViews::GROUPS, true) ? (string) $ctx->req->param('by') : 'day';
        // The rows and the footer from ONE moment of the database (the final review of 6d59eda, c-M9, PR103).
        [$rows, $total] = ProfitDays::snapshot($ctx->db, static fn (): array => [$views->periods($from, $to, $store, $by), $views->totals($from, $to, $store)]);
        return $ctx->page('profit_periods', ['rows' => $rows, 'total' => $total, 'by' => $by,
            'groups' => ProfitViews::GROUPS, 'period' => $period, 'periods' => ReportsController::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn,
            'stores' => $stores, 'storeId' => $store,
            // CW-1198 (PLAN 5.5, 7.2 b): the rows shown, as a file
            'fileQuery' => ['by' => $by, 'period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null,
                'store' => self::param($ctx, $store)]], 200, ['title' => Words::MENU['profit_periods']]);
    }

    public function breakdown(Context $ctx): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        $stores = $views->stores();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        [$period, $from, $to, $warn] = self::period($ctx);
        $by = in_array($ctx->req->param('by'), ProfitViews::BY, true) ? (string) $ctx->req->param('by') : 'product';
        $sort = in_array($ctx->req->param('sort'), ProfitViews::SORTS, true) ? (string) $ctx->req->param('sort') : 'profit';
        $query = ['by' => $by, 'period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null,
            'store' => self::param($ctx, $store)];
        // A product's name opens its item card only for who may open the cards (catalogue.view; CW-1198, the Codex review of the plan, L1).
        $cards = $ctx->me()->can('catalogue.view');
        // By shop, each shop's expenses and regular costs of the days too, and its real profit (CW-1150, docs/decisions.md EX15), from the same moment;
        // only for those who see the expenses (expenses.view: the Codex check r1, H10; checked again inside the read, EX48). The three columns are
        // Real profit's own figures of the shop: counted from the shop's first day (EX39: "not started" before it, never a figure) and marked
        // not complete while any unit counted has no buying price (the final review of 70ab3d2, astra MEDIUM).
        $exp = new \CW\Expenses\ExpenseViews($ctx->db, $ctx->caller());
        $withExpenses = $by === 'shop' && $ctx->me()->can(ExpensesController::PERM_VIEW);
        [$result, $orderRefunds, $pending, $real] = ProfitDays::snapshot($ctx->db, static fn (): array => [$views->breakdown($from, $to, $store, $by, $sort),
            $by === 'shop' ? 0 : $views->orderRefunds($from, $to, $store), array_sum($views->pending($from, $to, $store)),
            $withExpenses ? $exp->realProfit($from, $to, $store) : []]);
        $rows = array_map(static fn (array $r): array => $r + ['href' => match (true) {
            $by === 'product' && $r['id'] !== null && $r['id'] > 0 => $cards ? '/ui/items/' . $r['id'] : null,
            $by === 'shop' && $r['id'] !== null => Html::url(self::PATH . '/orders', ['period' => $query['period'], 'from' => $query['from'], 'to' => $query['to'],
                'store' => $r['id']]),
            default => null,
        }], $result['rows']);
        return $ctx->page('profit_breakdown', ['rows' => $rows, 'more' => $result['more'], 'by' => $by, 'bys' => ProfitViews::BY, 'sort' => $sort,
            'orderRefunds' => $orderRefunds,
            'pending' => $pending,
            'withExpenses' => $withExpenses,
            'real' => array_column($real, null, 'shop_id'),
            'sorts' => ProfitViews::SORTS, 'sortLinks' => array_map(static fn (string $s): array => ['key' => $s, 'href' => Html::url(self::PATH . '/by', $query + ['sort' => $s]),
                'current' => $s === $sort], ProfitViews::SORTS),
            'period' => $period, 'periods' => ReportsController::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn, 'stores' => $stores, 'storeId' => $store,
            'limit' => ProfitViews::ROW_LIMIT,
            // CW-1198 (PLAN 5.5, 7.2 b): the rows shown, as a file
            'fileQuery' => $query + ['sort' => $sort]], 200, ['title' => Words::MENU['profit_breakdown']]);
    }

    public function orders(Context $ctx): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        $stores = $views->stores();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        [$period, $from, $to, $warn] = self::period($ctx);
        $q = trim((string) ($ctx->req->param('q') ?? ''));
        $q = preg_match('/^[\x21-\x7e]{1,64}$/D', $q) === 1 ? $q : '';
        $low = $ctx->req->param('low') === '1';
        if ($low && (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days >= ProfitViews::LOWEST_MAX_DAYS) {
            $from = (new \DateTimeImmutable($to))->modify('-' . (ProfitViews::LOWEST_MAX_DAYS - 1) . ' days')->format('Y-m-d');
            $warn = trim(($warn ?? '') . ' ' . Words::say('PROFIT', 'lowest_max', ProfitViews::LOWEST_MAX_DAYS));
        }
        $after = self::cursor($ctx, $low);
        // The rows and their chains' figures from ONE moment of the database (the Codex check of the fix round, MEDIUM 3, PR152).
        $r = ProfitDays::snapshot($ctx->db, static fn (): array => $views->orders($from, $to, $store, $q, $low, $after));
        $query = ['period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null, 'store' => self::param($ctx, $store),
            'q' => $q === '' ? null : $q, 'low' => $low ? '1' : null];
        $rows = array_map(static fn (array $o): array => $o + ['href' => Html::url(self::PATH . '/orders/view', ['store' => $o['store_id'], 'ref' => $o['ref']]),
            'gateway_words' => self::gateway($o['gateway'])], $r['rows']);
        return $ctx->page('profit_orders', ['rows' => $rows, 'total' => $r['total'], 'q' => $q, 'low' => $low,
            'period' => $period, 'periods' => ReportsController::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn, 'stores' => $stores, 'storeId' => $store,
            'first_link' => $after !== null ? Html::url(self::PATH . '/orders', $query) : null,
            'next_link' => $r['next'] !== null ? Html::url(self::PATH . '/orders', $query + ['ak' => $r['next'][0], 'ac' => $r['next'][1], 'ar' => $r['next'][2]]) : null],
            200, ['title' => Words::MENU['profit_orders']]);
    }

    public function order(Context $ctx): HtmlResponse
    {
        $store = UiRequest::id($ctx->req->param('store'));
        $ref = (string) ($ctx->req->param('ref') ?? '');
        // The order, its lines and its re-sends from ONE moment of the database (PR103; the Codex check of c48683e).
        $o = $store === null || preg_match('/^[\x21-\x7e]{1,64}$/D', $ref) !== 1 ? null
            : ProfitDays::snapshot($ctx->db, static fn (): ?array => (new ProfitViews($ctx->db))->order($store, $ref));
        if ($o === null) {
            return $ctx->error(404, 'not_found', 'there is no such order', [self::PATH . '/orders', Words::MENU['profit_orders']]);
        }
        $link = static fn (?string $r): ?string => $r === null ? null : Html::url(self::PATH . '/orders/view', ['store' => $store, 'ref' => $r]);
        // the swap release (SW7): each link of the order, from its side (an original: what its lines were swapped for; a sub order: what each sent
        // line replaces), with the other order's page
        $mineRef = (string) $o['order']['order_ref'];
        $swapLinks = array_map(static fn (array $w): array => $w + ['mine_is_original' => strcasecmp((string) ($w['orig_ref'] ?? ''), $mineRef) === 0
            && strcasecmp((string) $w['sub_ref'], $mineRef) !== 0, 'sub_href' => $link((string) $w['sub_ref']), 'orig_href' => $link($w['orig_ref'] === null ? null : (string) $w['orig_ref'])],
            $o['swaps'] ?? []);
        return $ctx->page('profit_order', $o + ['parent_href' => $link($o['order']['parent_ref']), 'sub_href' => $link($o['order']['sub_of']), 'swap_links' => $swapLinks,
            'itemLinks' => $ctx->me()->can('catalogue.view'),
            'gateway_words' => self::gateway((string) $o['order']['gateway']),
            'resend_href' => array_map(static fn (array $r): string => (string) $link((string) $r['order_ref']), $o['resends'])],
            200, ['title' => Words::say('PROFIT', 'order_title', (string) ($o['order']['order_no'] !== '' ? $o['order']['order_no'] : $o['order']['order_ref']))]);
    }

    /**
     * Profit › Swap links to look at (the swap release, docs/decisions.md SW7): the links a shop sent (an item sent in place of one not found on the
     * shelf) that CW does not count yet, newest first, with what is missing for each; one shop or all (the Profit pages' shop rule). Read only.
     */
    public function swaps(Context $ctx): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        $stores = $views->stores();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        $r = SaleSwaps::toLookAt($ctx->db, $store);
        $rows = array_map(static fn (array $w): array => $w + [
            'sub_href' => Html::url(self::PATH . '/orders/view', ['store' => (string) $w['channel_id'], 'ref' => (string) $w['sub_ref']]),
            'orig_href' => $w['orig_ref'] === null ? null : Html::url(self::PATH . '/orders/view', ['store' => (string) $w['channel_id'], 'ref' => (string) $w['orig_ref']]),
            'why_words' => Words::SWAP_WHY[(string) $w['why']] ?? (string) $w['why'], 'reason_words' => $w['reason'] === null ? null : (Words::SWAP_REASON[(string) $w['reason']] ?? null),
        ], $r['rows']);
        return $ctx->page('profit_swaps', ['rows' => $rows, 'more' => $r['more'] ? Words::say('PROFIT', 'swap_more', SaleSwaps::PAGE) : null, 'stores' => $stores, 'storeId' => $store],
            200, ['title' => Words::MENU['profit_swaps']]);
    }

    /**
     * Profit > Replacements (CW-1147 part 1; docs/decisions.md RPL3-RPL7): for the days chosen (this month unless asked, as Real profit) and a shop
     * or all, the replacements (re-sends, and the orders the shops say replace another) with their goods cost, postage, what the customer paid and
     * the net cost to us: the total, by the courier of the original order, by reason, free or paid, and the list (the newest LIST_LIMIT; the
     * files hold every row). Everything from Profit\Replacements::read in ONE snapshot. Read only (profit.view).
     */
    public function replacements(Context $ctx): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        $stores = $views->stores();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        [$period, $from, $to, $warn] = self::period($ctx, 'this_month');
        $r = ProfitDays::snapshot($ctx->db, static fn (\CW\Db $db): array => Replacements::read($db, $from, $to, $store));
        $rows = array_map(static fn (array $w): array => $w + self::replacementLinks($w), array_slice($r['rows'], 0, Replacements::LIST_LIMIT));
        return $ctx->page('profit_replacements', ['r' => $r, 'rows' => $rows,
            'more' => count($r['rows']) > Replacements::LIST_LIMIT ? Words::say('PROFIT', 'repl_more', Replacements::LIST_LIMIT, count($r['rows'])) : null,
            'fileQuery' => ['period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null, 'store' => self::param($ctx, $store)],
            'period' => $period, 'periods' => ReportsController::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn, 'stores' => $stores, 'storeId' => $store],
            200, ['title' => Words::MENU['profit_replacements']]);
    }

    /** GET /ui/profit/replacements.csv | .xlsx (CW-1147, RPL6): Profit > Replacements' list, every row of its shop and days, the page's columns. */
    public function replacementsCsv(Context $ctx): HtmlResponse
    {
        return $this->replacementsFile($ctx, 'csv');
    }

    public function replacementsXlsx(Context $ctx): HtmlResponse
    {
        return $this->replacementsFile($ctx, 'xlsx');
    }

    private function replacementsFile(Context $ctx, string $fmt): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        [$store] = self::store($ctx, $views->stores());
        [, $from, $to] = self::period($ctx, 'this_month');
        $r = ProfitDays::snapshot($ctx->db, static fn (\CW\Db $db): array => Replacements::read($db, $from, $to, $store));
        $cols = [['date', 'text'], ['shop', 'text'], ['original_order', 'text'], ['replacement_order', 'text'], ['reason', 'text'], ['free_or_paid', 'text'],
            ['free_or_paid_sent', 'text'], ['original_courier', 'text'], ['replacement_courier', 'text'], ['units', 'number'], ['goods_cost', 'number'], ['postage', 'number'],
            ['postage_estimated', 'number'], ['postage_not_billed', 'text'], ['paid_by_customer', 'number'], ['net_cost', 'number'], ['cost_not_complete', 'text']];
        $out = $fmt === 'xlsx' ? new \CW\Output\XlsxWriter($cols) : new \CW\Output\CsvWriter($cols);
        $yes = static fn (bool $b): string => Words::PROFIT[$b ? 'repl_yes' : 'repl_no'];
        foreach ($r['rows'] as $w) {
            $out->add([$w['day'], $w['store'], self::replacementOriginal($w), $w['no'] !== '' ? $w['no'] : $w['ref'], self::replacementWords('reason', $w['reason'] ?? 'none'),
                self::replacementWords('kind', $w['kind']), $yes($w['kind_sent']), self::replacementWords('courier', $w['orig_courier']),
                self::replacementWords('courier', $w['own_courier']), $w['units'], ProfitViews::gbp($w['cost']), ProfitViews::gbp($w['postage']), ProfitViews::gbp($w['est']),
                $yes($w['waiting']), ProfitViews::gbp($w['paid']), ProfitViews::gbp($w['net']), $yes($w['incomplete'])]);
        }
        // CW-1197 DE18: the estimate "updating" on this request (no estimate in the file): the file says so (its last row)
        if (\CW\Profit\DeliveryEstimates::updating()) {
            $out->add([Words::PROFIT['est_updating'], ...array_fill(0, count($cols) - 1, null)]);
        }
        return self::file($out, $fmt, 'replacements-' . $from . '-' . $to);
    }

    /**
     * How the page and the files name a replacement's original (the final review C6: one rule): its order number when it has one, else the shop's
     * ref of it, else "" (none sent).
     *
     * @param array<string, mixed> $w a row of Replacements::read
     */
    public static function replacementOriginal(array $w): string
    {
        return $w['orig_no'] !== null && $w['orig_no'] !== '' ? (string) $w['orig_no'] : (string) ($w['orig_ref'] ?? '');
    }

    /** A replacement's words of the page and the files: its reason, its kind or a courier (Words::PROFIT repl_<what>_<code>). */
    public static function replacementWords(string $what, string $code): string
    {
        return Words::PROFIT['repl_' . $what . '_' . $code] ?? $code;
    }

    /** @param array<string, mixed> $w a row of Replacements::read @return array{href: string, orig_href: ?string} its order's page and its original's */
    private static function replacementLinks(array $w): array
    {
        return ['href' => Html::url(self::PATH . '/orders/view', ['store' => $w['store_id'], 'ref' => $w['ref']]),
            'orig_href' => $w['orig_in_cw'] ? Html::url(self::PATH . '/orders/view', ['store' => $w['store_id'], 'ref' => (string) $w['orig_ref']]) : null];
    }

    public function noCost(Context $ctx): HtmlResponse
    {
        $views = new ProfitViews($ctx->db);
        $stores = $views->stores();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        [$period, $from, $to, $warn] = self::period($ctx);
        // CW-1153 (the Codex review of bd9104d, M20): the selling shop's own items with no price, a list of their own (never in ours)
        [$noCost, $pending, $ownRows, $ownPending] = ProfitDays::snapshot($ctx->db, static fn (): array => [$views->noCost($from, $to, $store),
            array_sum($views->pending($from, $to, $store)), $views->noCost($from, $to, $store, true), array_sum($views->pending($from, $to, $store, true))]);
        return $ctx->page('profit_no_cost', ['rows' => $noCost, 'pending' => $pending, 'own_rows' => $ownRows, 'own_pending' => $ownPending,
            'itemLinks' => $ctx->me()->can('catalogue.view'),
            'own_shop' => (string) (\CW\Items\ItemOwners::shop($ctx->db)['name'] ?? ''),
            'limit' => ProfitViews::ROW_LIMIT, 'period' => $period,
            'periods' => ReportsController::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn, 'stores' => $stores, 'storeId' => $store],
            200, ['title' => Words::MENU['profit_no_cost']]);
    }

    /**
     * Profit > Real profit (CW-1150, the brief's point 4; docs/decisions.md EX15; the approved drawing ProfitMonth of 24 Nov 2026): for the
     * days chosen (this month unless asked) and per shop, the lines of the other Profit pages (sales less refunds, what the goods cost, delivery
     * charged, the carriers' bills), payment fees (not built yet), the expenses (invoices added, by invoice date), the regular costs (per day)
     * and the real profit. Each line opens what is in it.
     */
    public function real(Context $ctx): HtmlResponse
    {
        // The three shops only, offered and taken (the Codex re-check of 8dbee81, C7; EX44): another channel asked for shows all three.
        $stores = (new \CW\Expenses\ExpenseViews($ctx->db))->realShops(); // CW-1230 (MC15): the three shops and the money channels
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        // This month unless other days are asked for (the drawing's month), through the same choices and limit as a period chosen (the Codex
        // check r1, H6: the first page is exactly "This month" chosen).
        [$period, $from, $to, $warn] = self::period($ctx, 'this_month');
        // The expenses, the regular costs and the real profit only for those who see the expenses (expenses.view, LOCKED: Finance and the
        // Expenses job): profit.view may be given to another job on the Roles page (the Codex check r1, H10; docs/decisions.md EX22).
        $canExpenses = $ctx->me()->can(ExpensesController::PERM_VIEW);
        // Without it the expense reads are not made at all (the final review of 70ab3d2, astra MEDIUM; EX48); with it they check it again inside.
        $shops = (new \CW\Expenses\ExpenseViews($ctx->db, $ctx->caller()))->realProfit($from, $to, $store, $canExpenses);
        // CW-1197 (DE18): the estimate could not be worked out in time (another worker is working it out): Real profit without its line, and the
        // page says "updating" (profit_options)
        $estUpdating = \CW\Profit\DeliveryEstimates::updating();
        $query = ['period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null];
        $links = [];
        foreach ($shops as $s) {
            // Each line opens exactly these days of this shop (the Codex check r1, M7): from its first day when it starts later (EX39).
            $a = $s['counted_from'] ?? $from;
            $q = $a === $from ? $query : ['period' => 'choose', 'from' => $a, 'to' => $to];
            $links[$s['shop_id']] = [
                'goods' => Html::url(self::PATH . '/orders', $q + ['store' => $s['shop_id']]),
                'delivery' => Html::url(self::PATH . '/by', $q + ['by' => 'shop', 'store' => $s['shop_id']]),
                'expenses' => Html::url(ExpensesController::PATH, ['from' => $a, 'to' => $to, 'shop' => $s['shop_id']]),
                'regular' => Html::url(RegularCostsController::PATH, ['from' => $a, 'to' => $to, 'shop' => $s['shop_id']]),
                // CW-1174 (GPF11): the card fees line opens Profit > Card fees (for those who see it: expenses.view)
                'gp' => $canExpenses ? GpFeesController::PATH : null,
                // CW-1197 (DE10): the estimate line opens Profit > Delivery not billed yet for exactly these days and this shop
                'est' => Html::url(self::PATH . '/not-billed', $q + ['store' => $s['shop_id']]),
            ];
        }
        // CW-1174 (0084, docs/decisions.md GPF9): the expenses of a Global Payments supplier that may be an invoice entered on Card fees (flagged)
        $gpDoubt = $canExpenses ? \CW\Profit\GpInvoices::doubtful($ctx->db, $from, $to, $store) : [];
        // CW-1197 (DE17 5, DE18): when the estimate on the page was worked out (its snapshot's time); none while it is updating
        $estAt = $estUpdating ? null : \CW\Profit\DeliveryEstimates::workedOut();
        return $ctx->page('profit_real', ['shops' => $shops, 'links' => $links, 'canExpenses' => $canExpenses, 'vatPct' => ExpensesController::vatPct($ctx), 'gpDoubt' => $gpDoubt,
            'estAt' => $estAt,
            'period' => $period, 'periods' => ReportsController::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn, 'stores' => $stores, 'storeId' => $store],
            200, ['title' => Words::MENU['profit_real']]);
    }

    /**
     * Profit > Delivery not billed yet (CW-1197, docs/decisions.md DE10, DE12; read only, profit.view): for the days chosen (this month unless asked)
     * and a shop or all, per day and carrier the parcels estimated and their amount, the Royal Mail labels priced whose units are still to be charged,
     * the prices in use and their basis, the bills loaded per account (and a missing week), each bucket of parcels with no estimate and why, the
     * parcels themselves, and how close the estimate was (from CW's nightly note). Everything from THE evaluation of the page's ONE snapshot, beside
     * Real profit's own line for the same days and shop from the same moment. Off: there is no such page; preview: settings.manage only.
     */
    public function notBilled(Context $ctx): HtmlResponse
    {
        $stores = (new \CW\Expenses\ExpenseViews($ctx->db))->realShops(); // CW-1230 (MC15): the three shops and the money channels
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        [$period, $from, $to, $warn] = self::period($ctx, 'this_month');
        $exp = new \CW\Expenses\ExpenseViews($ctx->db, $ctx->caller());
        $me = $ctx->me();
        // the mode, who may look, and everything shown from ONE snapshot (the Codex review of d10a2030, M4): on, profit.view; preview, settings.manage
        // (an admin or a reviewer, Finance or not); off, nobody
        $read = ProfitDays::snapshot($ctx->db, static function () use ($ctx, $exp, $me, $from, $to, $store): ?array {
            $mode = \CW\Profit\DeliveryEstimates::mode($ctx->db);
            if (!(($mode === 'on' && $me->can(self::PERM)) || ($mode === 'preview' && $me->can('settings.manage')))) {
                return null;
            }
            if (\CW\Profit\DeliveryEstimates::updating()) {
                return ['mode' => $mode, 'updating' => true]; // DE18: being worked out by another worker past the wait: the page says so
            }
            $ev = \CW\Profit\DeliveryEstimates::evaluate($ctx->db);
            // Real profit's line from the same moment (the estimate as on: the preview shows what the switch would show), no expense read; the
            // 60-day ended list of the evaluation's own generation (DE18: the refresh keeps it with the evaluation; null until it has)
            return ['mode' => $mode, 'ev' => $ev, 'real' => $exp->realProfit($from, $to, $store, false, 'on'), 'panel' => \CW\Profit\DeliveryEstimates::panel($ctx->db, $ev, $store),
                'exits' => \CW\Profit\DeliveryEstimates::endedList($ctx->db, $ev, $store)];
        });
        if ($read === null) {
            return $ctx->error(404, 'not_found', Words::PROFIT['est_off'], [self::PATH . '/real', Words::MENU['profit_real']]);
        }
        if ($read['updating'] ?? false) {
            return $ctx->page('profit_not_billed', ['mode' => $read['mode'], 'updating' => true, 'period' => $period, 'periods' => ReportsController::PERIODS, 'from' => $from,
                'to' => $to, 'warn' => $warn, 'stores' => $stores, 'storeId' => $store], 200, ['title' => Words::PROFIT['est_title']]);
        }
        ['mode' => $mode, 'ev' => $ev, 'real' => $real, 'panel' => $panel, 'exits' => $exits] = $read;
        $exitsPending = $exits === null;
        $exits ??= [];
        $names = array_column($stores, 'name', 'id');
        // each shop from Real profit's own first day for it (EX39): the page explains exactly its line (the Codex review of d10a2030, M2)
        $shopFrom = [];
        foreach ($real as $r) {
            if ($r['started']) {
                $shopFrom[(int) $r['shop_id']] = (string) ($r['counted_from'] ?? $from);
            }
        }
        $in = static fn (int $ch, string $d): bool => isset($shopFrom[$ch]) && $d >= $shopFrom[$ch] && $d <= $to;
        $total = ['parcels' => 0, 'pence' => 0, 'part_b' => 0, 'total' => 0];
        foreach ($shopFrom as $ch => $f) {
            foreach (\CW\Profit\DeliveryEstimates::sum($ev, $f, $to, $ch) as $k => $v) {
                $total[$k] += $v;
            }
        }
        $days = [];
        foreach ($ev['days'] as $ch => $ds) {
            foreach ($ds as $d => $f) {
                if (!$in((int) $ch, (string) $d)) {
                    continue;
                }
                foreach (['dpd', 'royal_mail'] as $c) {
                    if (($f[$c][0] ?? 0) > 0) {
                        $days[] = ['day' => $d, 'shop' => (string) ($names[$ch] ?? $ch), 'carrier' => $c, 'parcels' => (int) $f[$c][0], 'pence' => (int) $f[$c][1]];
                    }
                }
            }
        }
        usort($days, static fn (array $a, array $b): int => [$b['day'], $a['shop'], $a['carrier']] <=> [$a['day'], $b['shop'], $b['carrier']]);
        $partB = [];
        foreach ($ev['part_b'] as $g) {
            // each amount on its own shop and profit day (a Special Delivery rise lands on its order's paid day: the Codex check of f84bc386)
            $share = 0;
            foreach ($g['by'] ?? [] as $ch => $ds) {
                foreach ($ds as $d => $p) {
                    $share += $in((int) $ch, (string) $d) ? $p : 0;
                }
            }
            if ($share !== 0) {
                $partB[] = $g + ['share' => $share];
            }
        }
        $buckets = [];
        foreach ($ev['buckets'] as $ch => $b) {
            if (!isset($shopFrom[(int) $ch])) {
                continue;
            }
            foreach ($b as $k => $n) {
                if ($k !== 'real') {
                    $buckets[$k] = ($buckets[$k] ?? 0) + $n;
                }
            }
        }
        foreach ($exits as $x) {
            $buckets[$x['status'] === 'ended' ? 'ended_' . $x['reason'] : (string) $x['status']] = ($buckets[$x['status'] === 'ended' ? 'ended_' . $x['reason'] : (string) $x['status']] ?? 0) + 1;
        }
        ksort($buckets);
        $listed = [];
        foreach ([...array_values($ev['parcels']), ...$exits] as $p) {
            if ($p['status'] === 'estimated' || !isset($shopFrom[(int) $p['ch']]) || ($p['status'] !== 'ended' && !$in((int) $p['ch'], (string) $p['day']))) {
                continue;
            }
            $listed[] = $p + ['shop' => (string) ($names[$p['ch']] ?? $p['ch']), 'href' => Html::url(self::PATH . '/orders/view', ['store' => $p['ch'], 'ref' => $p['order_ref']])];
            if (count($listed) >= ProfitViews::ROW_LIMIT) {
                break;
            }
        }
        $realLine = 0;
        foreach ($real as $r) {
            $realLine += $r['started'] ? (int) $r['delivery_est'] : 0;
        }
        return $ctx->page('profit_not_billed', ['mode' => $mode, 'ev' => $ev, 'total' => $total, 'days' => $days, 'exitsPending' => $exitsPending,
            'partB' => $partB, 'buckets' => $buckets, 'listed' => $listed, 'realLine' => $realLine, 'real' => $real, 'panel' => $panel, 'names' => $names,
            'period' => $period, 'periods' => ReportsController::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn, 'stores' => $stores, 'storeId' => $store],
            200, ['title' => Words::PROFIT['est_title']]);
    }

    /** What an order's page says of a parcel not billed yet (CW-1197, DE10): its estimate and rate, or why it has none (evaluate()'s own entry). */
    public static function estWords(?array $p): string
    {
        if ($p === null) {
            return Words::PROFIT['not_billed'];
        }
        $gbp = \CW\Expenses\ExpenseMoney::gbp((int) ($p['rate'] ?? 0));
        return match ((string) $p['status']) {
            'estimated' => Words::say('PROFIT', 'est_order', $gbp),
            'estimated_held' => Words::say('PROFIT', 'est_order_held', $gbp),
            'estimated_replaced' => Words::say('PROFIT', 'est_order_replaced', $gbp),
            'covered_p2g', 'covered_dpd', 'covered_elsewhere', 'covered_excess', 'outside', 'no_rate', 'ended' => Words::PROFIT['est_order_' . $p['status']],
            default => Words::PROFIT['not_billed'],
        };
    }

    /** A payment way in words: the shop's code (CONTRACT change 3) named, an unknown one as it came. */
    public static function gateway(string $code): string
    {
        return $code === '' ? Words::PROFIT['gateway_none'] : (Words::PROFIT['gateway_' . $code] ?? $code);
    }

    /**
     * The page cursor of Profit by order (the last row of the page before: ak = its paid time, or its margin with low=1; ac = its store;
     * ar = its order ref); null when there is none or it is not one.
     *
     * @return array{0: string, 1: int, 2: string}|null
     */
    private static function cursor(Context $ctx, bool $low): ?array
    {
        $k = (string) ($ctx->req->param('ak') ?? '');
        $c = UiRequest::id($ctx->req->param('ac'));
        $r = (string) ($ctx->req->param('ar') ?? '');
        if ($low) {
            $keyOk = preg_match('/^-?[0-9]{1,18}$/D', $k) === 1;
        } else {
            // A real time, as the database writes it (the Codex review of 57d98ad, N11): anything else starts again from the first page.
            // Its shape first (a NUL or any other character never reaches the parser: the Codex re-check of 37a2cf0, R7).
            $t = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D', $k) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $k, new \DateTimeZone('UTC')) : false;
            $keyOk = $t !== false && $t->format('Y-m-d H:i:s.u') === $k;
        }
        return $keyOk && $c !== null && preg_match('/^[\x21-\x7e]{1,64}$/D', $r) === 1 ? [$k, $c, $r] : null;
    }

    /**
     * The shop the page shows (null: all shops) through the one rule of the Profit pages (CW-1198, Ui\StoreChoice; docs/decisions.md OV8):
     * for a person with no shop shown first exactly as before; and the 303 of a shop switch taken (null: none).
     *
     * @param list<array{id: int}> $stores
     * @return array{0: ?int, 1: ?HtmlResponse}
     */
    private static function store(Context $ctx, array $stores): array
    {
        return $ctx->storeChoice()->resolve(array_map('intval', array_column($stores, 'id')));
    }

    /** The value a link carries for $store (null: all shops): `all` for a person with a shop shown first, else as before (OV8). */
    private static function param(Context $ctx, ?int $store): int|string|null
    {
        return $ctx->storeChoice()->param($store);
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} the period asked for (the reports' choices), at most reports.sales_max_days */
    private static function period(Context $ctx, string $default = 'last_30'): array
    {
        return ReportsController::period($ctx->req, ProfitViews::today(), Settings::number($ctx->db, 'reports.sales_max_days', 366), $default);
    }
}
