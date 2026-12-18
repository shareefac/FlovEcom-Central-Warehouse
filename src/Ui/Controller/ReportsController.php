<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Clock;
use CW\Output\CsvWriter;
use CW\Output\XlsxWriter;
use CW\Reports\ReportRefresh;
use CW\Reports\ReportViews;
use CW\Settings;
use CW\Ui\Context;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * The Reports tabs (pack E; docs/decisions.md PE1, PE8-PE11): Stock by Store, Sales by Store, Low Stock, Stock Value (money: values.view)
 * and Slow Stock, each a read-only page and the same list as a CSV (FilesController::download, the CsvWriter's safe cells). The
 * figures: Reports\ReportViews; the numbers that decide a list (the low level, the slow and dead days, the longest period) are
 * settings (reports.*), read on every request. Nothing here writes.
 */
final class ReportsController
{
    /** path slug => the permission its page and CSV need (Ui\Kernel adds both routes; Ui\Sections names the same permission). */
    public const PAGES = [
        'stock-by-store' => 'reports.view',
        'sales-by-store' => 'reports.view',
        'low-stock' => 'reports.view',
        'stock-value' => 'values.view',
        'slow-stock' => 'reports.view',
    ];
    /** The periods of Sales by Store (`period`), besides "choose the days". */
    public const PERIODS = ['last_7', 'last_30', 'this_month', 'last_month'];

    public function page(Context $ctx): HtmlResponse
    {
        return match (self::slug($ctx)) {
            'stock-by-store' => $this->stockByStore($ctx, false),
            'sales-by-store' => $this->salesByStore($ctx, false),
            'low-stock' => $this->lowStock($ctx, false),
            'stock-value' => $this->stockValue($ctx, false),
            default => $this->slowStock($ctx, false),
        };
    }

    /** The file the report's download writes: `csv` (CsvWriter) or `xlsx` (XlsxWriter: the same columns and rows; docs/decisions.md DG7). */
    private string $format = 'csv';

    /** GET /ui/reports/stock-value.pdf: the valuation as a PDF, the same rows as its files (A4; docs/decisions.md AO5). */
    public function pdf(Context $ctx): HtmlResponse
    {
        $this->format = 'pdf';
        try {
            return $this->stockValue($ctx, true);
        } finally {
            $this->format = 'csv';
        }
    }

    /**
     * The valuation's PDF (AO5): the company, the report's name, the day ("As of" a past day or today), the warehouse, then the table with the
     * same columns and rows as the CSV, money right-aligned.
     *
     * @param list<array{0: string, 1: 'text'|'number'}> $cols
     * @param list<list<scalar|null>> $data
     */
    private static function valuePdf(Context $ctx, array $cols, array $data, ?string $day, ?string $warehouse, string $name): HtmlResponse
    {
        $shared = self::shared($ctx, 'stock_value');
        $line = implode(' · ', [Words::say('RD_REPORTS', 'as_of', Html::day($day ?? ReportRefresh::ukDay(Clock::db(Clock::now())))),
            $warehouse ?? Words::RD_REPORTS['all_warehouses'], Words::RD_REPORTS['at_cost']]);
        $pdf = new \CW\Output\PdfWriter(Words::RD_REPORTS['stock_value'], $shared['company'] . ' · ' . $line);
        if ($day !== null) {
            $pdf->paragraph(Words::RD_REPORTS['as_of_note']);
        }
        $width = 180 / max(1, count($cols));
        $pdf->table(array_map(static fn (array $c): array => ['title' => str_replace('_', ' ', $c[0]), 'width_mm' => $width, 'align' => $c[1] === 'number' ? 'R' : 'L'], $cols),
            array_map(static fn (array $r): array => array_map(static fn (mixed $v): string => $v === null ? '' : (string) $v, $r), $data));
        return FilesController::download($pdf->output(), 'application/pdf', $name . '.pdf');
    }

    /** A UK day asked for as `asof` (Y-m-d) that is a real day before today, else null (docs/decisions.md AO1). */
    private static function pastDay(?string $v): ?string
    {
        if ($v === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) !== 1) {
            return null;
        }
        [$y, $m, $dd] = array_map('intval', explode('-', $v));
        if (!checkdate($m, $dd, $y) || $y < 2000) {
            return null; // not a real day (year 0000 too: the Codex review of 18ca94b, LOW 6), or long before CW
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v, new \DateTimeZone('Europe/London'));
        return $d !== false && $d->format('Y-m-d') === $v && $v < ReportRefresh::ukDay(Clock::db(Clock::now())) ? $v : null;
    }

    /** The end of a UK day (its next day's midnight, UK time) as a UTC database time. */
    private static function endOfDay(string $day): string
    {
        return Clock::db((new \DateTimeImmutable($day . ' 00:00', new \DateTimeZone('Europe/London')))->modify('+1 day')->setTimezone(Clock::utc()));
    }

    /** GET /ui/reports/{slug}.xlsx: the same rows as the CSV, as an Excel file (the Reports board's Export; docs/decisions.md DG7). */
    public function xlsx(Context $ctx): HtmlResponse
    {
        $this->format = 'xlsx';
        try {
            return $this->csv($ctx);
        } finally {
            $this->format = 'csv';
        }
    }

    /** @param list<array{0: string, 1: 'text'|'number'}> $columns @return CsvWriter|XlsxWriter the file's writer, by the format asked */
    private function sheet(array $columns): CsvWriter|XlsxWriter
    {
        return $this->format === 'xlsx' ? new XlsxWriter($columns) : new CsvWriter($columns);
    }

    /** The download of a report file: its name without the extension. */
    private function file(CsvWriter|XlsxWriter $out, string $name): HtmlResponse
    {
        return $this->format === 'xlsx'
            ? FilesController::download($out->output(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $name . '.xlsx')
            : FilesController::download($out->output(), 'text/csv; charset=utf-8', $name . '.csv');
    }

    public function csv(Context $ctx): HtmlResponse
    {
        return match (self::slug($ctx)) {
            'stock-by-store' => $this->stockByStore($ctx, true),
            'sales-by-store' => $this->salesByStore($ctx, true),
            'low-stock' => $this->lowStock($ctx, true),
            'stock-value' => $this->stockValue($ctx, true),
            default => $this->slowStock($ctx, true),
        };
    }

    private function stockByStore(Context $ctx, bool $csv): HtmlResponse
    {
        $req = $ctx->req;
        $views = new ReportViews($ctx->db);
        $stores = $views->stores();
        $figures = $views->storeFigures($stores);
        $id = UiRequest::id($req->param('store'));
        $store = null;
        foreach ($stores as $s) {
            if ($store === null || $s['id'] === $id) {
                $store = $s;
            }
            if ($s['id'] === $id) {
                break;
            }
        }
        $f = ['store' => $store['id'] ?? null, 'q' => self::text($req->param('q')),
            'show' => in_array($req->param('show'), ReportViews::STORE_SHOW, true) ? (string) $req->param('show') : 'all',
            'page' => UiRequest::id($req->param('page')) ?? 1];
        $result = $store === null ? ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1]
            : $views->storeItems($store['id'], $store['warehouse_id'], $f['q'], $f['show'], $f['page'], $csv ? null : ReportViews::PAGE);
        if ($csv) {
            $out = $this->sheet([['store', 'text'], ['cw_code', 'text'], ['product', 'text'], ['brand', 'text'], ['warehouse_units_it_can_sell', 'number'],
                ['units_per_sale', 'number'], ['website_uses_its_own_stock', 'text']]);
            foreach ($result['rows'] as $r) {
                $out->add([$store['name'] ?? '', (string) $r['code'], (string) $r['name'], $r['brand'] === null ? null : (string) $r['brand'], (int) $r['available'],
                    (int) $r['pack'], $r['sell_policy'] === 'legacy' ? 'yes' : 'no']);
            }
            return $this->file($out, 'stock-by-store-' . ($store['code'] ?? 'none'));
        }
        $query = ['store' => $f['store'], 'q' => $f['q'], 'show' => $f['show'] === 'all' ? null : $f['show']];
        return $ctx->page('report_store', self::shared($ctx, 'stock_by_store') + [
            'f' => $f,
            'stores' => array_map(static fn (array $s): array => $s + ['figures' => $figures[$s['id']]], $stores),
            'store' => $store,
            'rows' => array_map(static fn (array $r): array => ['sku_id' => (int) $r['sku_id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'],
                'brand' => $r['brand'] === null ? null : (string) $r['brand'], 'available' => (int) $r['available'], 'pack' => (int) $r['pack'],
                'policy' => (string) $r['sell_policy']], $result['rows']),
            'total' => $result['total'], 'page_no' => $result['page'], 'pages' => $result['pages'],
            'filtered' => $f['q'] !== '' || $f['show'] !== 'all',
            'csv_link' => Html::url('/ui/reports/stock-by-store.csv', $query), 'xlsx_link' => Html::url('/ui/reports/stock-by-store.xlsx', $query),
            'clear_link' => Html::url('/ui/reports/stock-by-store', ['store' => $f['store']]),
            'prev_link' => $result['page'] > 1 ? Html::url('/ui/reports/stock-by-store', $query + ['page' => $result['page'] - 1]) : null,
            'next_link' => $result['page'] < $result['pages'] ? Html::url('/ui/reports/stock-by-store', $query + ['page' => $result['page'] + 1]) : null,
        ], 200, ['title' => Words::MENU['stock_by_store']]);
    }

    private function salesByStore(Context $ctx, bool $csv): HtmlResponse
    {
        $req = $ctx->req;
        $views = new ReportViews($ctx->db);
        $stores = $views->stores();
        $max = Settings::number($ctx->db, 'reports.sales_max_days', 366);
        $today = ReportRefresh::ukDay(Clock::db(Clock::now()));
        [$period, $from, $to, $warn] = self::period($req, $today, $max);
        $storeId = UiRequest::id($req->param('store'));
        $storeId = in_array($storeId, array_column($stores, 'id'), true) ? $storeId : null;
        $sales = $views->sales($from, $to, $storeId);
        $zero = ['orders' => 0, 'units_sold' => 0, 'units_sent' => 0, 'units_cancelled' => 0, 'units_returned' => 0];
        $byStore = [];
        $total = $zero;
        foreach ($stores as $s) {
            $x = $sales['stores'][$s['id']] ?? $zero;
            $byStore[] = ['id' => $s['id'], 'name' => $s['name']] + $x;
            foreach ($x as $k => $v) {
                $total[$k] += $v;
            }
        }
        if ($csv) {
            $out = $this->sheet([['day', 'text'], ['store', 'text'], ['orders', 'number'], ['units_sold', 'number'], ['units_sent', 'number'],
                ['units_cancelled', 'number'], ['units_returned', 'number']]);
            $name = $storeId === null ? Words::REPORTS['all_stores'] : (string) (array_column($stores, 'name', 'id')[$storeId] ?? '');
            foreach ($sales['days'] as $d) {
                $out->add([$d['day'], $name, $d['orders'], $d['units_sold'], $d['units_sent'], $d['units_cancelled'], $d['units_returned']]);
            }
            return $this->file($out, "sales-by-store-{$from}-{$to}");
        }
        $query = ['period' => $period, 'from' => $period === 'choose' ? $from : null, 'to' => $period === 'choose' ? $to : null, 'store' => $storeId];
        return $ctx->page('report_sales', self::shared($ctx, 'sales_by_store') + [
            'period' => $period, 'periods' => self::PERIODS, 'from' => $from, 'to' => $to, 'warn' => $warn, 'max' => $max,
            'stores' => $stores, 'storeId' => $storeId, 'byStore' => $byStore, 'total' => $total, 'days' => $sales['days'],
            'any' => $total !== $zero,
            'csv_link' => Html::url('/ui/reports/sales-by-store.csv', $query), 'xlsx_link' => Html::url('/ui/reports/sales-by-store.xlsx', $query),
            'asOf' => self::asOf($ctx),
        ], 200, ['title' => Words::MENU['sales_by_store']]);
    }

    private function lowStock(Context $ctx, bool $csv): HtmlResponse
    {
        $req = $ctx->req;
        $default = Settings::number($ctx->db, 'reports.low_stock_default', 5);
        $f = ['q' => self::text($req->param('q')), 'show' => in_array($req->param('show'), ReportViews::LOW_SHOW, true) ? (string) $req->param('show') : 'low',
            'page' => UiRequest::id($req->param('page')) ?? 1];
        $result = (new ReportViews($ctx->db))->lowStock($f['show'], $f['q'], $default, $f['page'], $csv ? null : ReportViews::PAGE);
        if ($csv) {
            $out = $this->sheet([['cw_code', 'text'], ['product', 'text'], ['brand', 'text'], ['units_the_stores_can_sell', 'number'], ['low_at', 'number'],
                ['own_low_level', 'text']]);
            foreach ($result['rows'] as $r) {
                $out->add([(string) $r['code'], (string) $r['name'], $r['brand'] === null ? null : (string) $r['brand'], (int) $r['available'], (int) $r['low_at'],
                    $r['min_stock'] === null ? 'no' : 'yes']);
            }
            return $this->file($out, 'low-stock-' . $f['show']);
        }
        $query = ['q' => $f['q'], 'show' => $f['show'] === 'low' ? null : $f['show']];
        return $ctx->page('report_low', self::shared($ctx, 'low_stock') + [
            'f' => $f, 'default' => $default, 'counts' => ['low' => $result['low'], 'out' => $result['out']],
            'rows' => array_map(static fn (array $r): array => ['sku_id' => (int) $r['sku_id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'],
                'brand' => $r['brand'] === null ? null : (string) $r['brand'], 'available' => (int) $r['available'], 'low_at' => (int) $r['low_at'],
                'own' => $r['min_stock'] !== null, 'bond' => (int) ($r['bond'] ?? 0)], $result['rows']),
            'bondName' => $result['bond_name'], // CW-1279 (BWS11): where the units are, beside each row's figure
            'total' => $result['total'], 'page_no' => $result['page'], 'pages' => $result['pages'],
            'canReorder' => $ctx->me()->can('reorder.view'),
            'csv_link' => Html::url('/ui/reports/low-stock.csv', $query), 'xlsx_link' => Html::url('/ui/reports/low-stock.xlsx', $query),
            'prev_link' => $result['page'] > 1 ? Html::url('/ui/reports/low-stock', $query + ['page' => $result['page'] - 1]) : null,
            'next_link' => $result['page'] < $result['pages'] ? Html::url('/ui/reports/low-stock', $query + ['page' => $result['page'] + 1]) : null,
        ], 200, ['title' => Words::MENU['low_stock']]);
    }

    private function stockValue(Context $ctx, bool $csv): HtmlResponse
    {
        $req = $ctx->req;
        $views = new ReportViews($ctx->db);
        // The board's Warehouse (DG7): all of ours, or one of ours (another account's room, or a number that is none, is no choice: all).
        $ours = $ctx->db->all("SELECT id, name FROM warehouse WHERE stock_owner = 'own' ORDER BY sort_order, id");
        $wh = UiRequest::id($req->param('wh'));
        $wh = $wh !== null && in_array($wh, array_map(static fn (array $w): int => (int) $w['id'], $ours), true) ? $wh : null;
        // "As of" a past UK day (docs/decisions.md AO1-AO6; the owner's "Yes, A B C"): the valuation from the ledger as it stood at the end of
        // that day; no day, today or later, or not a real day: today's report as before.
        $day = self::pastDay($req->param('asof'));
        $f = ['by' => in_array($req->param('by'), ReportViews::VALUE_BY, true) ? (string) $req->param('by') : 'product', 'q' => self::text($req->param('q')),
            // (a page number beyond any list is the last page; never an offset too big for the SQL: the Codex re-check of 4e37d82)
            'nocost' => $req->param('nocost') === '1', 'page' => min(UiRequest::id($req->param('page')) ?? 1, 1_000_000), 'wh' => $wh, 'asof' => $day];
        // The one search finds a brand or an item (the approved TP_Report, W13.3): grouped by brand or by warehouse, the rows whose name
        // holds the words (the page and its file alike); by item, the item search as before.
        $holds = static fn (?string $name): bool => $f['q'] === '' || mb_stripos((string) $name, $f['q']) !== false;
        // Today's reads, or (a past day) the same reads as of the end of that day, every statement bounded (AO3, AO6).
        $read = $day === null ? $views : $views->at(self::endOfDay($day));
        $per = $csv ? null : ReportViews::PAGE;
        $load = static function () use ($read, $f, $per, $wh, $holds, $day): array {
            $products = $f['by'] === 'product' ? $read->valueByProduct($f['q'], $f['nocost'], $f['page'], $per, $wh) : null;
            $brands = $f['by'] === 'brand' ? array_values(array_filter($read->valueByBrand($wh),
                static fn (array $b): bool => $holds($b['brand'] ?? Words::REPORTS['no_brand']))) : [];
            $warehouses = $f['by'] === 'warehouse' ? array_values(array_filter($read->valueByWarehouse(),
                static fn (array $w): bool => $holds($w['name']) && ($wh === null || $w['id'] === $wh))) : [];
            $figures = $read->valueFigures();
            $first = $day !== null && $figures['items'] === 0 && $figures['theirs'] === 0 ? $read->firstRecordDay() : null;
            return [$products, $brands, $warehouses, $figures, $first !== null && $first > $day ? $first : null];
        };
        $tooFar = false;
        try {
            [$products, $brands, $warehouses, $figures, $before] = $day === null ? $load() : $read->bounded($load);
        } catch (\PDOException $e) {
            if ($day === null || (int) ($e->errorInfo[1] ?? 0) !== 3024) {
                throw $e;
            }
            // a statement ran out of its time (ReportViews::AS_OF_MAX_MS): too far back to read now; no table, and no file (the Codex
            // review of 18ca94b, HIGH 1: an empty file would read as an empty valuation)
            $tooFar = true;
            [$products, $brands, $warehouses, $figures, $before] = [null, [], [], ['value' => '0.00', 'costed' => 0, 'not_costed' => 0, 'items' => 0, 'theirs' => 0], null];
            if ($csv) {
                return $ctx->error(503, 'too_far', Words::RD_REPORTS['too_far'], [Html::url('/ui/reports/stock-value', ['asof' => $day]), Words::RD_REPORTS['stock_value']]);
            }
        }
        if ($csv) {
            $data = [];
            if ($products !== null) {
                $cols = [['cw_code', 'text'], ['product', 'text'], ['brand', 'text'], ['units', 'number'], ['average_cost_gbp', 'number'], ['value_gbp', 'number']];
                foreach ($products['rows'] as $r) {
                    $data[] = [(string) $r['code'], (string) $r['name'], $r['brand'] === null ? null : (string) $r['brand'], (int) $r['units'],
                        $r['avg_cost'] === null ? null : (string) $r['avg_cost'], $r['avg_cost'] === null ? null : (string) $r['value']];
                }
            } elseif ($f['by'] === 'brand') {
                $cols = [['brand', 'text'], ['products', 'number'], ['units', 'number'], ['value_gbp', 'number'], ['units_without_a_cost', 'number']];
                foreach ($brands as $b) {
                    $data[] = [$b['brand'], $b['products'], $b['units'], $b['value'], $b['not_costed']];
                }
            } else {
                $cols = [['warehouse', 'text'], ['ours', 'text'], ['products', 'number'], ['units', 'number'], ['value_gbp', 'number'], ['units_without_a_cost', 'number']];
                foreach ($warehouses as $w) {
                    $data[] = [$w['name'], $w['ours'] ? 'yes' : 'no', $w['products'], $w['units'], $w['value'], $w['not_costed']];
                }
            }
            $name = 'stock-value-by-' . $f['by'] . ($day === null ? '' : '-as-of-' . $day);
            if ($this->format === 'pdf') {
                return self::valuePdf($ctx, $cols, $data, $day, $wh === null ? null : (string) (array_column($ours, 'name', 'id')[$wh] ?? ''), $name);
            }
            $out = $this->sheet($cols);
            foreach ($data as $row) {
                $out->add($row);
            }
            return $this->file($out, $name);
        }
        $query = ['by' => $f['by'] === 'product' ? null : $f['by'], 'q' => $f['q'], 'nocost' => $f['nocost'] && $f['by'] === 'product' ? '1' : null, 'wh' => $wh,
            'asof' => $day];
        $slowDays = Settings::number($ctx->db, 'reports.slow_after_days', 60);
        // Each brand's or our warehouse's share of our stock value (whole percent, for the bar), and the shown rows added up (W13.3; the
        // total row of the approved TP_Report). Pennies, so the total is exact; another account's warehouse has no share and no part in it.
        $pence = static fn (string $v): int => (int) round((float) $v * 100);
        $whole = $pence($figures['value']);
        $share = static fn (array $r): ?int => ($r['ours'] ?? true) && $whole > 0 ? (int) round($pence($r['value']) * 100 / $whole) : null;
        $sum = static function (array $rows) use ($pence): array {
            $t = ['products' => 0, 'units' => 0, 'pence' => 0];
            foreach ($rows as $r) {
                if ($r['ours'] ?? true) {
                    $t = ['products' => $t['products'] + $r['products'], 'units' => $t['units'] + $r['units'], 'pence' => $t['pence'] + $pence($r['value'])];
                }
            }
            return ['products' => $t['products'], 'units' => $t['units'], 'value' => number_format($t['pence'] / 100, 2, '.', '')];
        };
        $brands = array_map(static fn (array $b): array => $b + ['share' => $share($b)], $brands);
        $warehouses = array_map(static fn (array $w): array => $w + ['share' => $share($w)], $warehouses);
        return $ctx->page('report_value', self::shared($ctx, 'stock_value') + [
            'f' => $f, 'figures' => $figures,
            'sum' => $f['by'] === 'brand' ? $sum($brands) : $sum($warehouses),
            // "Not sold in N days" (W13.3): N is Slow Stock's own setting, so the figure and that report's lists agree.
            // (a past day has no "not sold" figure: the sales report's days are today's)
            'slowDays' => $slowDays, 'notSold' => $day === null ? $views->notSoldValue(ReportRefresh::ukDay(Clock::db(Clock::now())), $slowDays) : null,
            'pastDay' => $day, 'tooFar' => $tooFar, 'beforeRecords' => $before,
            'rows' => $products === null ? [] : array_map(static fn (array $r): array => ['sku_id' => (int) $r['sku_id'], 'code' => (string) $r['code'],
                'name' => (string) $r['name'], 'brand' => $r['brand'] === null ? null : (string) $r['brand'], 'units' => (int) $r['units'],
                'avg' => $r['avg_cost'] === null ? null : (string) $r['avg_cost'], 'value' => $r['avg_cost'] === null ? null : (string) $r['value']], $products['rows']),
            'brands' => $brands, 'warehouses' => $warehouses,
            'total' => $products['total'] ?? 0, 'page_no' => $products['page'] ?? 1, 'pages' => $products['pages'] ?? 1,
            'groupings' => ReportViews::VALUE_BY,
            'ours' => array_map(static fn (array $w): array => ['id' => (int) $w['id'], 'name' => (string) $w['name']], $ours),
            'whName' => $wh === null ? null : (string) (array_column($ours, 'name', 'id')[$wh] ?? ''),
            'filtered' => $f['q'] !== '' || $f['nocost'] || $wh !== null || $day !== null,
            // the list is a part of the stock (the Total row is the whole's only then); a past day is still the whole of that day
            'narrowed' => $f['q'] !== '' || $f['nocost'] || $wh !== null,
            'csv_link' => Html::url('/ui/reports/stock-value.csv', $query), 'xlsx_link' => Html::url('/ui/reports/stock-value.xlsx', $query),
            'pdf_link' => Html::url('/ui/reports/stock-value.pdf', $query),
            'nocost_link' => Html::url('/ui/reports/stock-value', ['nocost' => '1']),
            'all_link' => Html::url('/ui/reports/stock-value'),
            'prev_link' => ($products['page'] ?? 1) > 1 ? Html::url('/ui/reports/stock-value', $query + ['page' => $products['page'] - 1]) : null,
            'next_link' => ($products['page'] ?? 1) < ($products['pages'] ?? 1) ? Html::url('/ui/reports/stock-value', $query + ['page' => $products['page'] + 1]) : null,
            'asOf' => self::asOf($ctx),
        ], 200, ['title' => Words::MENU['stock_value']]);
    }

    private function slowStock(Context $ctx, bool $csv): HtmlResponse
    {
        $req = $ctx->req;
        $slowDays = Settings::number($ctx->db, 'reports.slow_after_days', 60);
        $deadDays = max($slowDays, Settings::number($ctx->db, 'reports.dead_after_days', 180));
        $today = ReportRefresh::ukDay(Clock::db(Clock::now()));
        $f = ['q' => self::text($req->param('q')), 'show' => in_array($req->param('show'), ReportViews::SLOW_SHOW, true) ? (string) $req->param('show') : 'slow',
            'page' => UiRequest::id($req->param('page')) ?? 1];
        $result = (new ReportViews($ctx->db))->slow($f['show'], $f['q'], $today, $slowDays, $deadDays, $f['page'], $csv ? null : ReportViews::PAGE);
        $money = $ctx->me()->can('values.view');
        $days = static fn (string $since): int => (int) (new \DateTimeImmutable($since))->diff(new \DateTimeImmutable($today))->days;
        if ($csv) {
            $cols = [['cw_code', 'text'], ['product', 'text'], ['brand', 'text'], ['units', 'number'], ['last_sale_uk_day', 'text'], ['stock_since_uk_day', 'text'],
                ['days_without_a_sale', 'number']];
            if ($money) {
                $cols[] = ['value_gbp', 'number'];
            }
            $out = $this->sheet($cols);
            foreach ($result['rows'] as $r) {
                $row = [(string) $r['code'], (string) $r['name'], $r['brand'] === null ? null : (string) $r['brand'], (int) $r['units'],
                    $r['last_sale_on'] === null ? null : (string) $r['last_sale_on'], $r['first_in_on'] === null ? null : (string) $r['first_in_on'], $days((string) $r['since'])];
                if ($money) {
                    $row[] = (string) $r['value'];
                }
                $out->add($row);
            }
            return $this->file($out, 'slow-stock-' . $f['show']);
        }
        $query = ['q' => $f['q'], 'show' => $f['show'] === 'slow' ? null : $f['show']];
        return $ctx->page('report_slow', self::shared($ctx, 'slow_stock') + [
            'f' => $f, 'slowDays' => $slowDays, 'deadDays' => $deadDays, 'showValue' => $money, 'counts' => ['slow' => $result['slow'], 'dead' => $result['dead']],
            'rows' => array_map(static fn (array $r): array => ['sku_id' => (int) $r['sku_id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'],
                'brand' => $r['brand'] === null ? null : (string) $r['brand'], 'units' => (int) $r['units'],
                'last_sale' => $r['last_sale_on'] === null ? null : (string) $r['last_sale_on'], 'since' => $r['first_in_on'] === null ? null : (string) $r['first_in_on'],
                'days' => $days((string) $r['since']), 'value' => (string) $r['value']], $result['rows']),
            'total' => $result['total'], 'page_no' => $result['page'], 'pages' => $result['pages'],
            'csv_link' => Html::url('/ui/reports/slow-stock.csv', $query), 'xlsx_link' => Html::url('/ui/reports/slow-stock.xlsx', $query),
            'prev_link' => $result['page'] > 1 ? Html::url('/ui/reports/slow-stock', $query + ['page' => $result['page'] - 1]) : null,
            'next_link' => $result['page'] < $result['pages'] ? Html::url('/ui/reports/slow-stock', $query + ['page' => $result['page'] + 1]) : null,
            'asOf' => self::asOf($ctx),
        ], 200, ['title' => Words::MENU['slow_stock']]);
    }

    /**
     * The days Sales by Store shows: a named period, or "choose" with from/to (UK dates, both included; swapped when given the wrong
     * way round; at most $max days, the last ones kept). An unreadable choice falls back to the last 30 days, and says so.
     *
     * @return array{0: string, 1: string, 2: string, 3: ?string} period, from, to, a warning in words
     */
    public static function period(UiRequest $req, string $today, int $max, string $default = 'last_30'): array
    {
        $t = new \DateTimeImmutable($today);
        $period = (string) ($req->param('period') ?? $default);
        $warn = null;
        if ($period === 'choose') {
            $from = self::date($req->param('from'));
            $to = self::date($req->param('to'));
            if ($from === null || $to === null) {
                $period = 'last_30';
                $warn = Words::REPORTS['bad_dates'];
            } else {
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }
                return self::limitPeriod('choose', $from, $to, $warn, $max);
            }
        }
        [$period, $from, $to, $warn] = match ($period) {
            'last_7' => ['last_7', $t->modify('-6 days')->format('Y-m-d'), $today, $warn],
            'this_month' => ['this_month', $t->format('Y-m-01'), $today, $warn],
            'last_month' => ['last_month', $t->modify('first day of last month')->format('Y-m-d'), $t->modify('last day of last month')->format('Y-m-d'), $warn],
            default => ['last_30', $t->modify('-29 days')->format('Y-m-d'), $today, $warn],
        };
        return self::limitPeriod($period, $from, $to, $warn, $max);
    }

    /** @return array{0: string, 1: string, 2: string, 3: ?string} */
    private static function limitPeriod(string $period, string $from, string $to, ?string $warn, int $max): array
    {
        $first = (new \DateTimeImmutable($to))->modify('-' . ($max - 1) . ' days')->format('Y-m-d');
        if ($from < $first) {
            $from = $first;
            $limit = Words::say('REPORTS', 'too_long', number_format($max));
            $warn = $warn === null ? $limit : $warn . ' ' . $limit;
        }
        return [$period, $from, $to, $warn];
    }

    /** "Sales and costs were last brought up to date …", or why not. */
    private static function asOf(Context $ctx): string
    {
        $state = (new ReportRefresh($ctx->db))->state();
        $off = !Settings::flag($ctx->db, 'reports.refresh_on', true);
        $line = $state['ran_at'] === null ? Words::REPORTS['never_run'] : Words::say('REPORTS', 'figures_at', Html::when((string) $state['ran_at']));
        return $off ? $line . ' ' . Words::REPORTS['job_off'] : $line;
    }

    /**
     * What every report page shows besides its own figures (the approved Reports artboard of 30 Oct 2026; docs/decisions.md RD-C11): the
     * company's name for the report's head (CW's company details; none set: the head says Central Warehouse alone) and the "All reports" list
     * as this person may open it, the report shown ($current, its key in Words::RD_REPORTS) not a link. Only reports CW has: the five
     * reports, the duty register and the reorder list, each behind the permission its route checks (Ui\Kernel).
     *
     * @return array{company: string, allReports: list<array{label: string, links: list<array{href: string, label: string, current: bool}>}>, today: string}
     */
    public static function shared(Context $ctx, string $current): array
    {
        $me = $ctx->me();
        $groups = [
            'group_inventory' => ['stock_value' => ['/ui/reports/stock-value', 'values.view'], 'stock_by_store' => ['/ui/reports/stock-by-store', 'reports.view'],
                'slow_stock' => ['/ui/reports/slow-stock', 'reports.view'], 'low_stock' => ['/ui/reports/low-stock', 'reports.view']],
            'group_sales' => ['sales_by_store' => ['/ui/reports/sales-by-store', 'reports.view']],
            'group_purchases' => ['duty' => [DutyController::PATH, 'duty.view'], 'reorder' => ['/ui/purchasing/reorder', 'reorder.view']],
        ];
        $all = [];
        foreach ($groups as $group => $reports) {
            $links = [];
            foreach ($reports as $key => [$href, $perm]) {
                if ($me->can($perm)) {
                    $links[] = ['href' => $href, 'label' => Words::RD_REPORTS[$key], 'current' => $key === $current];
                }
            }
            if ($links !== []) {
                $all[] = ['label' => Words::RD_REPORTS[$group], 'links' => $links];
            }
        }
        $name = trim((string) ($ctx->company()->current()['legal_name'] ?? ''));
        return ['company' => $name === '' ? Words::RD_REPORTS['cw'] : Words::say('RD_REPORTS', 'company_line', $name), 'allReports' => $all,
            'today' => Clock::db(Clock::now())];
    }

    private static function slug(Context $ctx): string
    {
        $path = $ctx->req->path;
        $slug = substr($path, strlen('/ui/reports/'));
        // the page, its CSV or its Excel file (DG7)
        return (string) preg_replace('/\.(csv|xlsx)$/D', '', $slug);
    }

    private static function text(?string $v): string
    {
        return mb_substr(trim((string) $v), 0, 100);
    }

    private static function date(?string $v): ?string
    {
        if ($v === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) !== 1) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
        return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
    }
}
