<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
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
     * Profit > Dashboard (CW-1198, 0088; docs/decisions.md OV9; PLAN 4): the Profit section's first page, read only (profit.view). STAGE A of the
     * build: the page with its shop switch (Ui\StoreChoice: each button a switch with this session's token) and the line that names the shop
     * and the days shown; its figures (the tiles, the charts, the waterfall, the shops side by side) come with stage B.
     */
    public function dashboard(Context $ctx): HtmlResponse
    {
        $stores = (new \CW\Expenses\ExpenseViews($ctx->db))->shops();
        [$store, $switched] = self::store($ctx, $stores);
        if ($switched !== null) {
            return $switched;
        }
        [$period, $from, $to, $warn] = self::period($ctx, 'this_month');
        $sc = $ctx->storeChoice();
        $dates = $period === 'this_month' ? [] : ['period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null];
        $switch = [];
        foreach ([...$stores, ['id' => null, 'name' => Words::PROFIT['all_stores']]] as $s) {
            $id = $s['id'] === null ? null : (int) $s['id'];
            $switch[] = ['name' => (string) $s['name'], 'current' => $id === $store,
                'href' => Html::url(self::PATH . '/dashboard', $dates + ['store' => $sc->param($id), 'pick' => $sc->pick($id ?? \CW\Ui\StoreChoice::ALL)])];
        }
        $names = array_column($stores, 'name', 'id');
        return $ctx->page('profit_dashboard', ['switch' => $switch, 'shopName' => $store === null ? Words::PROFIT['all_stores'] : (string) ($names[$store] ?? ''),
            'from' => $from, 'to' => $to, 'warn' => $warn, 'storeParam' => $sc->param($store)], 200, ['title' => Words::MENU['profit_dashboard']]);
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
            'stores' => $stores, 'storeId' => $store], 200, ['title' => Words::MENU['profit_periods']]);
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
            'limit' => ProfitViews::ROW_LIMIT], 200, ['title' => Words::MENU['profit_breakdown']]);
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
        return $ctx->page('profit_order', $o + ['parent_href' => $link($o['order']['parent_ref']), 'sub_href' => $link($o['order']['sub_of']),
            'itemLinks' => $ctx->me()->can('catalogue.view'),
            'gateway_words' => self::gateway((string) $o['order']['gateway']),
            'resend_href' => array_map(static fn (array $r): string => (string) $link((string) $r['order_ref']), $o['resends'])],
            200, ['title' => Words::say('PROFIT', 'order_title', (string) ($o['order']['order_no'] !== '' ? $o['order']['order_no'] : $o['order']['order_ref']))]);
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
        $stores = (new \CW\Expenses\ExpenseViews($ctx->db))->shops();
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
        $stores = (new \CW\Expenses\ExpenseViews($ctx->db))->shops();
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
