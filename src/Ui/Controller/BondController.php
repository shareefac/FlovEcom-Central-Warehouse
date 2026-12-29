<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Bond\BondChoices;
use CW\Bond\BondService;
use CW\Bond\BondViews;
use CW\Bond\PlaceCode;
use CW\CwException;
use CW\Db;
use CW\OpResult;
use CW\Output\CsvWriter;
use CW\Output\PdfWriter;
use CW\Ui\Context;
use CW\Ui\FormOnce;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Router;
use CW\Ui\Words;

/**
 * The Bond section (CW-1279; PLAN s8, s9, s18; docs/decisions.md BW27-): the bonded warehouse's pages. Every change goes through
 * Bond\BondService (its permission re-read inside its transaction, under its locks) and, for the record forms, through FormOnce (one record per
 * form: a double click, a resubmit or the back button replays the first answer); every read through Bond\BondViews. NO prices, costs or
 * customer data on any of them (the owner, 18 Dec 2026: the bond's pages are for its stock and what HMRC wants).
 *
 *   Stock          by place (/ui/bond), by item, the journal (every change of a place) and their files (CSV)          bond.view
 *   Put-ins, Take-outs (the HMRC page: period totals, duty from bond.duty_from, CSV), Moves: the lists, each record   bond.view
 *                  and the one-page forms (an item from the admitted list, a place by its code, units; Tab moves on)    bond.record
 *   Corrections    a line put right from its record's page                                                              bond.correct
 *   Counts         one place per sheet: open (the place is frozen), type what is there, post (a difference needs a     bond.view / bond.record
 *                  reason), or abandon with a reason
 *   Release list   the selling side's list (Bond\ReleaseList, B2): paid orders short here; "Take out" caps by them    bond.view
 *   Places         bays, levels, lines (CW-1283: A1, A1-3), names, on/off, labels (PDF), in the walking order       bond.view / bond.setup
 *   Allowed items  allow one or several (CW-1306; the service's word is admit), end, finish its first stock-in        bond.view / bond.setup
 *   Choices        the dropdowns' answers (CW-1306, BE1-BE5): products, places (bond.record), items to allow (bond.setup): GET, a fragment
 *   Shops          "Show bond stock on the shops" (Bond\BondSwitch, B2): its state, who changed it last, the switch    bond.setup
 */
final class BondController
{
    public const PATH = '/ui/bond';
    /**
     * Lines a new record form starts with, and at most. CW-1306 (BE8): 3, the script adds an empty one whenever the last one is used; without it
     * "More lines" adds FORM_LINES_MORE each time.
     */
    public const FORM_LINES = 3;
    public const FORM_LINES_MORE = 8;
    public const FORM_LINES_MAX = 64;
    /** The record kinds with a form and a list, by their path. */
    public const RECORD_PATHS = ['put-ins' => 'put_in', 'take-outs' => 'take_out', 'moves' => 'move'];

    /**
     * The release list's source (tests give a fake of the selling side's shape; null: Bond\ReleaseList when the selling side is in the build).
     *
     * @var (\Closure(Db): ?array<string, mixed>)|null
     */
    public static ?\Closure $releaseSource = null;
    /**
     * The shops' switch (tests give a fake; null: Bond\BondSwitch when the selling side is in the build): fn (Db, Caller, bool on, reason, ?seen).
     *
     * @var (\Closure(Db, \CW\Caller, bool, string, ?int): array<string, mixed>)|null
     */
    public static ?\Closure $switchService = null;

    public static function routes(Router $r): void
    {
        $c = new self();
        $p = self::PATH;
        $r->add('GET', $p, 'bond.view', $c->stock(...));
        $r->add('GET', "{$p}/by-item", 'bond.view', $c->byItem(...));
        $r->add('GET', "{$p}/stock.csv", 'bond.view', $c->stockCsv(...));
        $r->add('GET', "{$p}/journal", 'bond.view', $c->journal(...));
        $r->add('GET', "{$p}/journal.csv", 'bond.view', $c->journalCsv(...));
        foreach (self::RECORD_PATHS as $path => $kind) {
            $r->add('GET', "{$p}/{$path}", 'bond.view', fn (Context $ctx): HtmlResponse => $c->records($ctx, $kind));
            $r->add('GET', "{$p}/{$path}/new", 'bond.record', fn (Context $ctx): HtmlResponse => $c->newRecord($ctx, $kind));
            $r->add('POST', "{$p}/{$path}", 'bond.record', fn (Context $ctx): HtmlResponse => $c->create($ctx, $kind));
            $r->add('GET', "{$p}/{$path}/{id}", 'bond.view', fn (Context $ctx): HtmlResponse => $c->record($ctx, $kind));
        }
        $r->add('GET', "{$p}/take-outs.csv", 'bond.view', $c->takeOutsCsv(...));
        $r->add('GET', "{$p}/corrections/{id}", 'bond.view', fn (Context $ctx): HtmlResponse => $c->record($ctx, 'correction'));
        $r->add('POST', "{$p}/lines/{id}/correct", 'bond.correct', $c->correct(...));
        $r->add('GET', "{$p}/counts", 'bond.view', $c->counts(...));
        $r->add('POST', "{$p}/counts", 'bond.record', $c->openCount(...));
        $r->add('GET', "{$p}/counts/{id}", 'bond.view', fn (Context $ctx): HtmlResponse => $c->record($ctx, 'count'));
        $r->add('POST', "{$p}/counts/{id}/post", 'bond.record', $c->postCount(...));
        $r->add('POST', "{$p}/counts/{id}/abandon", 'bond.record', $c->abandonCount(...));
        $r->add('GET', "{$p}/release", 'bond.view', $c->release(...));
        $r->add('GET', "{$p}/places", 'bond.view', $c->places(...));
        $r->add('POST', "{$p}/places", 'bond.setup', $c->placesChange(...));
        $r->add('GET', "{$p}/places/labels.pdf", 'bond.view', $c->labels(...));
        $r->add('GET', "{$p}/items", 'bond.view', $c->items(...));
        $r->add('POST', "{$p}/items", 'bond.setup', $c->itemsChange(...));
        $r->add('GET', "{$p}/choices/products", 'bond.record', $c->choicesProducts(...));
        $r->add('GET', "{$p}/choices/places", 'bond.record', $c->choicesPlaces(...));
        $r->add('GET', "{$p}/choices/scan", 'bond.record', $c->choicesScan(...));
        $r->add('GET', "{$p}/choices/admit", 'bond.setup', $c->choicesAdmit(...));
        $r->add('GET', "{$p}/shops", 'bond.setup', $c->shops(...));
        $r->add('POST', "{$p}/shops", 'bond.setup', $c->shopsChange(...));
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Stock, journal
    // ------------------------------------------------------------------------------------------------------------------------------------

    public function stock(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        $q = self::q($ctx);
        return $ctx->page('bond_stock', ['bond' => $bond, 'q' => $q, 'by' => 'place', 'rows' => $bond === null ? [] : $v->stockByPlace($bond['id'], $q),
            'totals' => $bond === null ? null : $v->totals($bond['id']), 'csv' => Html::url(self::PATH . '/stock.csv', $q === '' ? [] : ['q' => $q]),
            'canRecord' => $ctx->me()->can('bond.record'), 'canSetup' => $ctx->me()->can('bond.setup')] + self::notice($ctx),
            200, ['title' => Words::SEGMENT['bond_by_place'], 'notice' => self::notice($ctx)['notice']]);
    }

    public function byItem(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        $q = self::q($ctx);
        return $ctx->page('bond_stock', ['bond' => $bond, 'q' => $q, 'by' => 'item', 'rows' => $bond === null ? [] : $v->stockByItem($bond['id'], $q),
            'totals' => $bond === null ? null : $v->totals($bond['id']), 'csv' => Html::url(self::PATH . '/stock.csv', $q === '' ? [] : ['q' => $q]),
            'canRecord' => $ctx->me()->can('bond.record'), 'canSetup' => $ctx->me()->can('bond.setup'), 'notice' => null], 200, ['title' => Words::SEGMENT['bond_by_item']]);
    }

    /** What each place holds (the same rows as the page, all of them): place, item, barcode, units, ml. */
    public function stockCsv(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        $out = new CsvWriter([['place', 'text'], ['place_name', 'text'], ['cw_number', 'text'], ['item', 'text'], ['barcode', 'text'], ['units', 'number'],
            ['ml_per_unit', 'number'], ['ml_total', 'number']]);
        // fix round 2 (#20, BW56): every page of the file in ONE snapshot
        foreach ($bond === null ? [] : $v->exportStock($bond['id'], self::q($ctx)) as $r) {
            $out->add([$r['place'], $r['place_name'], $r['code'], $r['name'], (string) ($r['barcode'] ?? ''), $r['qty'], $r['ml'], self::plainMl($r['ml_total'])]);
        }
        return FilesController::download($out->output(), 'text/csv; charset=utf-8', 'bond-stock.csv');
    }

    public function journal(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        [$from, $to] = self::days($ctx);
        $q = self::q($ctx);
        return $ctx->page('bond_journal', ['bond' => $v->bond(), 'rows' => $v->journal($from, $to, $q), 'from' => $from, 'to' => $to, 'q' => $q,
            'csv' => Html::url(self::PATH . '/journal.csv', array_filter(['from' => $from, 'to' => $to, 'q' => $q === '' ? null : $q], static fn (mixed $x): bool => $x !== null)),
            'max' => BondViews::PAGE_ROWS], 200, ['title' => Words::SEGMENT['bond_journal']]);
    }

    /**
     * The journal as a file (PLAN s9, #25): every bond row of the period, oldest first: the record, its line, the place, the item (CW number,
     * name, barcode), the units and what the place held after, the ml and the duty snapshot of its line, who and when (UK time).
     */
    public function journalCsv(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        [$from, $to] = self::days($ctx);
        $out = new CsvWriter([['at_uk', 'text'], ['record', 'text'], ['kind', 'text'], ['line', 'number'], ['place', 'text'], ['cw_number', 'text'], ['item', 'text'],
            ['barcode', 'text'], ['units', 'number'], ['place_holds_after', 'number'], ['ml_per_unit', 'number'], ['ml', 'number'], ['duty_liable', 'text'],
            ['pence_per_ml', 'number'], ['line_duty_gbp', 'number'], ['trial', 'text'], ['who', 'text'], ['ledger_row', 'number'], ['ledger_row_here', 'number']]);
        foreach ($v->exportJournal($from, $to, self::q($ctx)) as $r) {
            $out->add([self::uk($r['at']), $r['number'], Words::of('BOND_KIND', $r['kind']), $r['line_no'], $r['place'], $r['code'], $r['name'], (string) ($r['barcode'] ?? ''),
                $r['delta'], $r['qty_after'], $r['ml'], self::plainMl($r['ml_total']), $r['duty_liable'] === null ? '' : ($r['duty_liable'] ? 'yes' : 'no'),
                $r['pence_per_ml'], $r['duty_pence'] === null ? null : self::gbp($r['duty_pence']), $r['trial'] ? 'yes' : 'no', $r['who'], $r['ledger_id'], $r['main_ledger_id']]);
        }
        return FilesController::download($out->output(), 'text/csv; charset=utf-8', 'bond-journal.csv');
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Records: lists, one record, the forms
    // ------------------------------------------------------------------------------------------------------------------------------------

    public function records(Context $ctx, string $kind): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        [$from, $to] = self::days($ctx);
        $q = self::q($ctx);
        $vars = ['bond' => $v->bond(), 'kind' => $kind, 'rows' => $v->records($kind, $from, $to, $q), 'from' => $from, 'to' => $to, 'q' => $q,
            'path' => self::PATH . '/' . array_search($kind, self::RECORD_PATHS, true), 'canRecord' => $ctx->me()->can('bond.record')] + self::notice($ctx);
        if ($kind === 'take_out') {
            return $this->takeOuts($ctx, $v, $from, $to, $q, $vars);
        }
        return $ctx->page('bond_records', $vars, 200, ['title' => Words::MENU[self::entry($kind)], 'notice' => $vars['notice']]);
    }

    /**
     * Take-outs, the HMRC page (PLAN s9): every take-out line of the period (corrections as lines of their own): date, number, who, item, units,
     * ml, place, duty; the period's totals; duty counted only from bond.duty_from (earlier lines "trial - no duty owed").
     *
     * @param array<string, mixed> $vars
     */
    private function takeOuts(Context $ctx, BondViews $v, ?string $from, ?string $to, string $q, array $vars): HtmlResponse
    {
        $settings = $v->settings();
        // The paper's head is the house report's (LOOK-8, BW65): the company first, as every report names it (ReportsController::shared)
        $name = trim((string) ($ctx->company()->current()['legal_name'] ?? ''));
        $vars['company'] = $name === '' ? Words::RD_REPORTS['cw'] : Words::say('RD_REPORTS', 'company_line', $name);
        return $ctx->page('bond_take_outs', $vars + ['lines' => $v->takeOutLines($from, $to, $q), 'totals' => $v->takeOutTotals($from, $to, $q), 'dutyFrom' => $settings['duty_from'],
            'csv' => Html::url(self::PATH . '/take-outs.csv', array_filter(['from' => $from, 'to' => $to, 'q' => $q === '' ? null : $q], static fn (mixed $x): bool => $x !== null)),
            'max' => BondViews::PAGE_ROWS], 200, ['title' => Words::MENU['bond_take_outs'], 'notice' => $vars['notice']]);
    }

    /** The HMRC file: every take-out line of the period, oldest first, with ml, the duty status, rate and duty, trial or owed. */
    public function takeOutsCsv(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        [$from, $to] = self::days($ctx);
        $out = new CsvWriter([['date_uk', 'text'], ['time_uk', 'text'], ['record', 'text'], ['kind', 'text'], ['corrects', 'text'], ['who', 'text'], ['cw_number', 'text'],
            ['item', 'text'], ['units', 'number'], ['ml_per_unit', 'number'], ['ml', 'number'], ['place', 'text'], ['duty_liable', 'text'], ['pence_per_ml', 'number'],
            ['duty_gbp', 'number'], ['duty', 'text']]);
        foreach (array_reverse($v->exportTakeOutLines($from, $to, self::q($ctx))) as $r) {
            $back = $r['kind'] === 'correction';
            $units = $back ? -$r['qty'] : $r['qty'];
            $t = \CW\Clock::fromDb($r['at'])->setTimezone(new \DateTimeZone('Europe/London'));
            $out->add([$t->format('Y-m-d'), $t->format('H:i'), $r['number'], Words::of('BOND_KIND', $r['kind']), (string) ($r['corrects'] ?? ''), $r['who'], $r['code'], $r['name'],
                $units, $r['ml'], $r['ml_total'] === null ? null : ($back ? '-' : '') . self::plainMl($r['ml_total']), (string) ($back ? $r['to'] : $r['from']),
                $r['duty_liable'] === null ? '' : ($r['duty_liable'] ? 'yes' : 'no'), $r['pence_per_ml'], $r['duty_pence'] === null ? null : self::gbp($r['duty_pence']),
                Words::BOND['csv_' . self::dutyState($r)]]);
        }
        return FilesController::download($out->output(), 'text/csv; charset=utf-8', 'bond-take-outs.csv');
    }

    /** @param array<string, mixed> $typed */
    public function record(Context $ctx, string $kind, ?CwException $error = null, array $typed = [], ?int $id = null): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $rec = $v->record($id ?? $ctx->id());
        if ($rec === null || $rec['kind'] !== $kind) {
            return $ctx->error(404, 'not_found', Words::BOND['no_record'], [self::PATH, Words::SECTION['bond']]);
        }
        $me = $ctx->me();
        $vars = ['rec' => $rec, 'error' => $error === null ? null : $this->plain($ctx, $error), 'errorCode' => $error?->errorCode, 'typed' => $typed,
            'canRecord' => $me->can('bond.record'), 'canCorrect' => $me->can('bond.correct'), 'formKey' => FormOnce::newKey(),
            'another' => isset(BondViews::KIND_PATH[$kind]) && in_array($kind, self::RECORD_PATHS, true) && $me->can('bond.record') ? self::PATH . '/' . BondViews::KIND_PATH[$kind] . '/new' : null,
            'listPath' => self::PATH . '/' . ($kind === 'correction' ? 'journal' : BondViews::KIND_PATH[$kind]), 'dutyFrom' => $v->settings()['duty_from']] + self::notice($ctx);
        if ($kind === 'count' && $rec['status'] === 'open') {
            $vars['admitted'] = $v->admittedChoices();
            $vars['heldNow'] = BondService::heldAt($ctx->db, (int) $rec['place_id']);
            $vars['names'] = self::names($ctx->db, array_column($vars['heldNow'], 'sku_id'));
            // BW30 + fix round 2 (#16, BW57): what was there is shown only when a COMPLETE count (every line counted, all checks passed) differs,
            // and only on the lines that differ; never for a sheet sent with a line missing or wrong.
            $vars['reveal'] = $error?->errorCode === 'reason_required';
            $vars['focus'] = $error === null ? '' : self::countFocus($error, $typed['lines'] ?? []);
        }
        return $ctx->page('bond_record', $vars, $error?->httpStatus ?? 200, ['title' => $rec['number'], 'notice' => $vars['notice']]);
    }

    /**
     * Where the cursor stands on a count sheet that came back (CW-1306, BE28), a box's name: the reason or the count that is asked for, the item that was
     * refused; the first line when the refusal names none. '' when the sheet itself was not sent (an abandon refused: its own box is open).
     *
     * @param array<int, array{item: string, counted: string, reason: string}> $lines as they were typed
     */
    private static function countFocus(CwException $e, array $lines): string
    {
        if ($lines === []) {
            return '';
        }
        $line = $e->detail['line'] ?? null;
        if ($e->errorCode === 'bad_reason') {
            foreach ($lines as $i => $l) {
                $n = mb_strlen(self::text($l['reason']));
                if ($n > 0 && $n < BondService::REASON_MIN) {
                    $line = $i;
                    break;
                }
            }
        }
        return match ($e->errorCode) {
            'reason_required', 'bad_reason' => 'reason_', 'form_counted', 'form_many' => 'counted_', default => 'item_',
        } . (is_int($line) ? $line : 1);
    }

    /**
     * The form of a new put-in, take-out or move, empty, started from a page (`sku`: the product; `place`: the code it is taken from; `qty`; the release
     * list's `release=1`) or refused ($error, with all that was typed). CW-1306: a product started from a page whose stock is on ONE place has that
     * place filled in too (BE7, BE10), the cursor then stands in Units; the figures beside the lines (of 3,600 there) are drawn here for the lines it
     * is drawn with, the script keeps them up to date.
     */
    public function newRecord(Context $ctx, string $kind, ?CwException $error = null, ?array $typed = null): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        $showHere = self::showsHere($ctx);
        $rows = (int) ($typed['rows'] ?? $ctx->req->param('lines') ?? self::FORM_LINES);
        $rows = max(1, min(self::FORM_LINES_MAX, $rows));
        $release = $kind === 'take_out' && ($typed['release'] ?? $ctx->req->param('release')) === '1';
        $figures = ['here' => [], 'places' => []];
        $one = false; // started from a page with its product: one line, then its button (BE23)
        if ($typed === null) {
            $typed = ['lines' => [], 'note' => '', 'reason' => '', 'release' => $release ? '1' : ''];
            // From the release list, or "Take out" of the stock pages: the item, its place when it is known, its units when they are.
            $sku = (int) ($ctx->req->param('sku') ?? 0);
            $name = $sku > 0 && $bond !== null ? (self::namesFor($ctx, [$sku])[$sku] ?? null) : null;
            if ($name !== null) {
                $one = true;
                $figures = (new BondChoices($ctx->db))->figures($bond['id'], [$sku], $showHere);
                $qty = (int) ($ctx->req->param('qty') ?? 0);
                $from = $kind === 'put_in' ? '' : self::startPlace($figures['places'][$sku] ?? [], (string) ($ctx->req->param('place') ?? ''));
                $typed['lines'][1] = ['item' => $name, 'qty' => $qty > 0 ? (string) $qty : '', 'place' => $kind === 'move' ? '' : $from, 'from' => $kind === 'move' ? $from : '', 'to' => ''];
            }
        } elseif ($bond !== null) {
            $typed['lines'] = self::named($ctx, $typed['lines']);
            $figures = (new BondChoices($ctx->db))->figures($bond['id'], array_filter(array_map(BondViews::cwNumber(...), array_column($typed['lines'], 'item'))), $showHere);
        }
        $typed['lines'] = self::withFigures($kind, $typed['lines'], $figures);
        $places = $bond === null ? [] : array_values(array_filter($v->places($bond['id']), static fn (array $p): bool => $p['is_active']));
        $path = self::PATH . '/' . array_search($kind, self::RECORD_PATHS, true);
        $key = (string) ($typed['form_key'] ?? '');
        $bad = $error?->detail['row'] ?? $error?->detail['line'] ?? null;
        $bad = is_int($bad) ? $bad : null;
        // The record this form made already (BE28): the way to it, and no second one
        $made = $error?->errorCode === 'form_used' && $key !== '' ? $ctx->db->one('SELECT id, number FROM bond_doc WHERE form_key = ? AND kind = ?', [$key, $kind]) : null;
        return $ctx->page('bond_record_form', ['bond' => $bond, 'kind' => $kind, 'typed' => $typed, 'rows' => $rows, 'one' => $one,
            'formKey' => preg_match('/^[0-9a-f]{32}$/D', $key) === 1 ? $key : FormOnce::newKey(), 'badLine' => $bad, 'focus' => self::focusOf($kind, $typed['lines'], $error, $bad),
            'items' => $v->admittedChoices(), 'places' => $places, 'action' => $path, 'listPath' => $path, 'release' => $release, 'settings' => $v->settings(), 'canCorrect' => $ctx->me()->can('bond.correct'), 'made' => $made,
            'error' => $error === null ? null : $this->plain($ctx, $error), 'errorCode' => $error?->errorCode], $error?->httpStatus ?? 200,
            ['title' => Words::BOND['new_' . $kind]]);
    }

    /**
     * Whether the person may see what the warehouse HERE holds (CW-1306, BE4): the items' and stock's own right (catalogue.view). The bond keeper has only
     * the bond's two rights (BW6), so "383 here" is left out for them, on the lists and beside the units.
     */
    private static function showsHere(Context $ctx): bool
    {
        return $ctx->me()->can('catalogue.view');
    }

    /**
     * Where a take-out or move started from a page begins: the place asked for when it holds the item, else the only place that does; '' when it is not
     * one place, or it is being counted (nothing leaves it meanwhile: the person chooses).
     *
     * @param array<string, array{units: int, name: string, counting: bool}> $holds
     */
    private static function startPlace(array $holds, string $asked): string
    {
        $code = isset($holds[$asked]) ? $asked : ($asked === '' && count($holds) === 1 ? (string) array_key_first($holds) : null);
        return $code === null || $holds[$code]['counting'] ? '' : BondChoices::placeText($code, $holds[$code]['name']);
    }

    /**
     * The typed lines with each item named in full where its CW number was typed or chosen: what is posted is cut at the box's 160 characters, a longer name
     * would come back short.
     *
     * @param array<int, array<string, string>> $lines
     * @return array<int, array<string, string>>
     */
    private static function named(Context $ctx, array $lines): array
    {
        $names = self::namesFor($ctx, array_filter(array_map(BondViews::cwNumber(...), array_column($lines, 'item'))));
        foreach ($lines as $i => $l) {
            $sku = BondViews::cwNumber($l['item']);
            if ($sku !== null && isset($names[$sku])) {
                $lines[$i]['item'] = $names[$sku];
            }
        }
        return $lines;
    }

    /**
     * The figure beside each line's Units (`holds`, null when it is not known or not to be shown): a put-in's what is here, a take-out's and a move's what
     * the chosen place holds of the item; `units`: all the bond holds of it (or what is here), the list's own figure.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param array{here: array<int, int>, places: array<int, array<string, array{units: int, name: string, counting: bool}>>} $figures
     * @return array<int, array<string, mixed>>
     */
    private static function withFigures(string $kind, array $lines, array $figures): array
    {
        foreach ($lines as $i => $l) {
            $sku = BondViews::cwNumber((string) $l['item']);
            $held = $sku === null ? [] : ($figures['places'][$sku] ?? []);
            if ($kind === 'put_in') {
                $lines[$i]['units'] = $lines[$i]['holds'] = $sku === null ? null : ($figures['here'][$sku] ?? null);
                continue;
            }
            $code = strtoupper((string) strtok((string) $l[$kind === 'move' ? 'from' : 'place'], ' '));
            $lines[$i]['units'] = $sku === null ? null : array_sum(array_column($held, 'units'));
            $lines[$i]['holds'] = $held[$code]['units'] ?? null;
        }
        return $lines;
    }

    /**
     * Where the cursor stands when the form opens (CW-1306, BE8): the reason that was asked for; the line that was refused; the units of a line that has its
     * item and its place; else the first line's product.
     *
     * @param array<int, array<string, mixed>> $lines
     */
    private static function focusOf(string $kind, array $lines, ?CwException $error, ?int $bad): string
    {
        if ($error?->errorCode === 'reason_required' || $error?->errorCode === 'bad_reason') {
            return 'reason';
        }
        $first = $lines[1] ?? null;
        if ($error === null && $first !== null && $first['item'] !== '') {
            $empty = array_values(array_filter($kind === 'move' ? ['from', 'to', 'qty'] : ['place', 'qty'], static fn (string $f): bool => $first[$f] === ''));
            return ($empty[0] ?? 'qty') . '_1';
        }
        return match ($error?->errorCode) {
            'form_qty', 'form_many', 'short_here', 'short_place', 'over_shortage', 'bad_qty' => 'qty_', 'same_place' => 'to_',
            // (`box`: which of a move's two places it is, BE28)
            'form_place', 'place_off', 'place_counting', 'level_has_spots', 'place_full' => ($error->detail['box'] ?? ($kind === 'move' ? 'from' : 'place')) . '_',
            default => 'item_',
        } . ($bad ?? 1);
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // The dropdowns' answers (CW-1306, BE1-BE5): GET, read only, a fragment (data-bond-fragment), one statement each
    // ------------------------------------------------------------------------------------------------------------------------------------

    /** GET /ui/bond/choices/products?kind=put_in|take_out|move|count&q=: the products a line offers (BondChoices::products), as its dropdown draws them. */
    public function choicesProducts(Context $ctx): HtmlResponse
    {
        $kind = (string) ($ctx->req->param('kind') ?? '');
        $bond = (new BondViews($ctx->db))->bond();
        if (!in_array($kind, BondChoices::KINDS, true) || $bond === null) {
            return $ctx->error(404, 'not_found', $bond === null ? Words::BOND['no_bond'] : Words::BOND_ERROR['bad_form'], [self::PATH, Words::SECTION['bond']]);
        }
        $place = (string) ($ctx->req->param('place') ?? ''); // CW-1308 (SC6): only what one place holds, for the choice after its label
        if ($place !== '' && (PlaceCode::parse($place) === null || !in_array($kind, ['take_out', 'move'], true))) {
            return $ctx->error(404, 'not_found', Words::BOND_ERROR['bad_form'], [self::PATH, Words::SECTION['bond']]);
        }
        $q = self::q($ctx);
        $list = (new BondChoices($ctx->db))->products($bond['id'], $kind, $q, $kind === 'put_in' && self::showsHere($ctx), $place);
        $here = $kind === 'put_in';
        $rows = array_map(static fn (array $r): array => ['value' => BondChoices::itemText($r['code'], $r['name']), 'sku' => $r['sku_id'], 'code' => $r['code'], 'name' => $r['name'],
            'units' => $r['units'], 'one' => $r['one'], 'exact' => $r['exact'], 'off' => null,
            'right' => $r['units'] === null ? null : Words::say('BOND', $here ? 'n_here' : ($place === '' ? 'n_in_bond' : 'n_there'), number_format($r['units']))], $list['rows']);
        $held = $kind === 'take_out' || $kind === 'move';
        // BE24: who may allow an item goes on to that page from here, in a tab of its own: the half filled form stays
        $allow = !$held && $q !== '' && $ctx->me()->can('bond.setup');
        return self::choices($ctx, $rows, $list['more'], $q === '' ? ($held ? 'pick_none_held' : 'pick_none_allowed') : ($held ? 'pick_no_held' : ($allow ? 'pick_not_allowed' : 'pick_no_allowed')),
            link: $allow ? ['/ui/bond/items#new', Words::BOND['pick_allow_link']] : null);
    }

    /** GET /ui/bond/choices/places?side=into|from, &item=<id> (from: what holds it; into: a place full of other items is not offered for it), &q=. */
    public function choicesPlaces(Context $ctx): HtmlResponse
    {
        $side = (string) ($ctx->req->param('side') ?? '');
        $bond = (new BondViews($ctx->db))->bond();
        if (!in_array($side, ['into', 'from'], true) || $bond === null) {
            return $ctx->error(404, 'not_found', $bond === null ? Words::BOND['no_bond'] : Words::BOND_ERROR['bad_form'], [self::PATH, Words::SECTION['bond']]);
        }
        $q = self::q($ctx);
        $c = new BondChoices($ctx->db);
        $item = preg_match('/^[1-9]\d{0,8}$/D', (string) ($ctx->req->param('item') ?? '')) === 1 ? (int) $ctx->req->param('item') : 0;
        if ($side === 'from') {
            $list = $item === 0 ? ['rows' => [], 'more' => false] : $c->placesFrom($bond['id'], $item, $q);
            $none = $item === 0 ? 'pick_item_first' : ($q === '' ? 'pick_none_from' : 'pick_no_from');
        } else {
            $list = $c->placesInto($bond['id'], $q, $item === 0 ? null : $item);
            $none = $q === '' ? 'pick_none_place' : 'pick_no_place';
        }
        $rows = array_map(static function (array $r) use ($side): array {
            $has = $side === 'from' ? null : ($r['items'] === 0 ? Words::BOND['place_empty'] : Words::say('BOND', 'place_has', (string) $r['first'], number_format($r['first_units']))
                . ($r['items'] > 1 ? ' ' . Words::say('BOND', 'more_items', $r['items'] - 1) : ''));
            return ['value' => BondChoices::placeText($r['code'], $r['name']), 'sku' => null, 'code' => $r['code'], 'name' => $r['name'] === $r['code'] ? '' : $r['name'], 'units' => $r['units'] ?? null,
                'one' => null, 'exact' => $r['exact'], 'off' => $r['off'] === null ? null : Words::say('BOND', 'pick_off_' . $r['off'], ...($r['off'] === 'full' ? [BondService::PLACE_ITEMS_MAX] : [])),
                'has' => $has, 'empty' => $side === 'into' && $r['items'] === 0 && $r['off'] === null,
                'right' => $side === 'from' ? Words::say('BOND', 'n_there', number_format($r['units'])) : null];
        }, $list['rows']);
        return self::choices($ctx, $rows, $list['more'], $none, 'place');
    }

    /** GET /ui/bond/choices/scan?q= (CW-1308, SC5-SC7): what a scan on New take-out names (BondChoices::scan), as the script fills the line; else one sentence. */
    public function choicesScan(Context $ctx): HtmlResponse
    {
        $bond = (new BondViews($ctx->db))->bond();
        if ($bond === null) {
            return $ctx->error(404, 'not_found', Words::BOND['no_bond'], [self::PATH, Words::SECTION['bond']]);
        }
        $found = (new BondChoices($ctx->db))->scan($bond['id'], self::q($ctx));
        return $ctx->fragment('bond_choices', ['what' => 'product', 'says' => $found['rows'] === [] ? Words::say('BOND_SCAN', $found['why'], ...$found['args']) : '',
            'rows' => array_map(static fn (array $r): array => ['value' => BondChoices::itemText($r['code'], $r['name']), 'sku' => $r['sku_id'], 'code' => $r['code'], 'name' => $r['name'],
                'units' => $r['units'], 'one' => $r['one'], 'exact' => true, 'off' => null, 'right' => null], $found['rows'])]);
    }

    /** GET /ui/bond/choices/admit?q= (bond.setup): every CW item to allow in the bond, the ones allowed already greyed with the word. */
    public function choicesAdmit(Context $ctx): HtmlResponse
    {
        $q = self::q($ctx);
        $list = (new BondChoices($ctx->db))->toAllow($q);
        $rows = array_map(static fn (array $r): array => ['value' => BondChoices::itemText($r['code'], $r['name']), 'sku' => $r['sku_id'], 'code' => $r['code'], 'name' => $r['name'],
            'units' => null, 'one' => null, 'exact' => $r['exact'], 'off' => $r['off'] === null ? null : Words::BOND['pick_off_' . $r['off']], 'right' => null], $list['rows']);
        return self::choices($ctx, $rows, $list['more'], 'pick_no_item');
    }

    /** @param list<array<string, mixed>> $rows @param string $none the word (Words::BOND) that says why there is nothing @param array{0: string, 1: string}|null $link after it: its address, its words */
    private static function choices(Context $ctx, array $rows, bool $more, string $none, string $what = 'product', ?array $link = null): HtmlResponse
    {
        return $ctx->fragment('bond_choices', ['rows' => $rows, 'what' => $what, 'link' => $rows === [] ? $link : null,
            'says' => $rows === [] ? Words::BOND[$none] : ($more ? Words::say('BOND', 'pick_first', BondChoices::SHOWN) : '')]);
    }

    /** POST a put-in, take-out or move: the form's lines (empty lines skipped), one record through FormOnce, then its page. */
    public function create(Context $ctx, string $kind): HtmlResponse
    {
        $req = $ctx->req;
        $sent = (int) ($req->field('rows') ?? self::FORM_LINES);
        $rows = max(1, min(self::FORM_LINES_MAX, $sent));
        $typed = ['rows' => $rows, 'note' => (string) ($req->field('note') ?? ''), 'reason' => (string) ($req->field('reason') ?? ''),
            'release' => $kind === 'take_out' && $req->field('release') === '1' ? '1' : '', 'form_key' => (string) ($req->field(FormOnce::FIELD) ?? ''), 'lines' => []];
        for ($i = 1; $i <= $rows; $i++) {
            $line = [];
            foreach (['item', 'qty', 'place', 'from', 'to'] as $f) {
                $line[$f] = mb_substr(trim((string) ($req->field("{$f}_{$i}") ?? '')), 0, 160);
            }
            $typed['lines'][$i] = $line;
        }
        if ($req->field('action') === 'more') {
            // More lines (without the script): the same form again with what was typed and FORM_LINES_MORE more empty lines; nothing is saved (the same form key)
            $typed['rows'] = min(self::FORM_LINES_MAX, $rows + self::FORM_LINES_MORE);
            return $this->newRecord($ctx, $kind, null, $typed);
        }
        try {
            if ($sent > self::FORM_LINES_MAX) {
                // fix round 2 (#3, BW46): a form longer than the page draws is refused whole, never cut
                throw new CwException('form_too_long', "a form has at most " . self::FORM_LINES_MAX . " lines: {$sent} were sent, nothing was saved", 422);
            }
            $lines = $this->lines($ctx, $kind, $typed['lines']);
            $request = ['kind' => $kind, 'lines' => $lines, 'note' => $typed['note'], 'reason' => $typed['reason'], 'release' => $typed['release']];
            $key = (string) $req->field(FormOnce::FIELD);
            $r = FormOnce::run($ctx, 'ui.bond.' . $kind, $request, static function (Db $db) use ($ctx, $kind, $lines, $typed, $key): OpResult {
                $s = new BondService($db);
                $note = $typed['note'] === '' ? null : $typed['note'];
                $done = match ($kind) {
                    'put_in' => $s->putIn($ctx->caller(), $key, $lines, $typed['reason'] === '' ? null : $typed['reason'], $note),
                    'take_out' => $s->takeOut($ctx->caller(), $key, $lines, $note, $typed['release'] === '1'),
                    default => $s->move($ctx->caller(), $key, $lines, $note),
                };
                return OpResult::of(303, ['doc_id' => $done['doc_id'], 'redirect' => Html::url(self::PATH . '/' . BondViews::KIND_PATH[$kind] . '/' . $done['doc_id'],
                    ['notice' => 'saved'])]);
            });
        } catch (CwException $e) {
            if ($e->errorCode === 'bad_form_key') {
                $typed['form_key'] = FormOnce::newKey();
            } elseif ($e->errorCode === 'idempotency_key_reused') {
                // BE28: this form made its record already and came back with other lines (the browser's Back, a line more). It keeps its key: with a new one the
                // next press would book the lines of that record a second time. What is missing goes on a new form.
                $e = new CwException('form_used', $e->getMessage(), $e->httpStatus);
            }
            return $this->newRecord($ctx, $kind, self::onRow($e, $typed['lines'], $lines ?? []), $typed);
        }
        return FormOnce::redirect($r);
    }

    /**
     * A refusal of the service said about the form's own line (CW-1306, BE8): the service counts the lines it was given, the form may have an empty one
     * between them. `line` (in the words) becomes the form's number; `row`: the line to mark and to put the cursor in, also for a refusal that names the
     * item only (more than there is: the line where the units asked, counted line by line, go over it, as the screen shows them; a full place: the line it goes
     * over at, BE28). `box`: which place of the line it is about (place, from, to).
     *
     * @param array<int, array<string, string>> $typed the form's lines by their number
     * @param list<array<string, int>> $lines what the service was given ([] when the form itself was refused: its numbers are the form's already)
     */
    private static function onRow(CwException $e, array $typed, array $lines): CwException
    {
        $d = $e->detail;
        if ($lines === []) {
            return $e;
        }
        $at = array_keys(array_filter($typed, static fn (array $l): bool => implode('', $l) !== ''));
        if (isset($d['line']) && is_int($d['line']) && isset($at[$d['line'] - 1])) {
            $l = $lines[$d['line'] - 1] ?? [];
            $d['row'] = $d['line'] = $at[$d['line'] - 1];
            $d['box'] = isset($d['place_id']) && ($l['to_place_id'] ?? null) === $d['place_id'] ? 'to' : (isset($l['from_place_id']) ? 'from' : 'place');
        } elseif ($e->errorCode === 'place_full') { // what goes INTO it: a move's To
            foreach ($lines as $n => $l) {
                if ($l['sku_id'] === $d['sku_id'] && ($l['to_place_id'] ?? $l['place_id'] ?? null) === $d['place_id']) {
                    $d['row'] = $d['line'] = $at[$n] ?? null;
                    $d['box'] = isset($l['to_place_id']) ? 'to' : 'place';
                    break;
                }
            }
        } elseif (isset($d['sku_id'])) {
            $there = $d['holds'] ?? $d['on_hand'] ?? $d['short'] ?? 0; // (`short`: over_shortage, what the paid orders are short here: BE29)
            foreach ($lines as $n => $l) {
                if ($l['sku_id'] === $d['sku_id'] && (!isset($d['place_id']) || in_array($d['place_id'], [$l['place_id'] ?? null, $l['from_place_id'] ?? null], true))) {
                    $d['row'] = $at[$n] ?? null;
                    $there -= $l['qty'];
                    if ($there < 0) {
                        break;
                    }
                }
            }
        }
        return new CwException($e->errorCode, $e->getMessage(), $e->httpStatus, $d);
    }

    /**
     * The form's filled lines as BondService takes them: an item named by its CW number (the list writes "CW-000123 Name") or a barcode, places
     * by their codes, whole units above 0. A line with nothing typed is skipped; a line half filled is refused, naming it.
     *
     * @param array<int, array<string, string>> $typed
     * @return list<array<string, int>>
     */
    private function lines(Context $ctx, string $kind, array $typed): array
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond() ?? throw new CwException('no_bond', 'there is no bonded warehouse yet', 409);
        $out = [];
        foreach ($typed as $i => $l) {
            $fields = $kind === 'move' ? ['item', 'qty', 'from', 'to'] : ['item', 'qty', 'place'];
            $filled = array_filter($fields, static fn (string $f): bool => $l[$f] !== '');
            if ($filled === []) {
                continue;
            }
            $sku = $v->skuFromText($l['item']);
            if ($sku === null) {
                throw new CwException('form_item', "line {$i}: no such item", 422, ['line' => $i]);
            }
            if (self::tooMany($l['qty'])) {
                throw new CwException('form_many', "line {$i}: units", 422, ['line' => $i]);
            }
            if (preg_match('/^[1-9]\d{0,6}$/D', $l['qty']) !== 1) {
                throw new CwException('form_qty', "line {$i}: units", 422, ['line' => $i]);
            }
            $line = ['sku_id' => $sku];
            foreach ($kind === 'move' ? ['from' => 'from_place_id', 'to' => 'to_place_id'] : ['place' => 'place_id'] as $f => $k) {
                $place = $v->placeFromText($bond['id'], $l[$f]);
                if ($place === null) {
                    throw new CwException('form_place', "line {$i}: no such place", 422, ['line' => $i, 'box' => $f]);
                }
                $line[$k] = $place;
            }
            $line['qty'] = (int) $l['qty'];
            $out[] = $line;
        }
        if ($out === []) {
            throw new CwException('form_empty', 'no line filled in', 422);
        }
        return $out;
    }

    /** A whole number of units that is more than a line may have (BondService::MAX_QTY): a 0 too many, or a barcode read into the box. */
    private static function tooMany(string $units): bool
    {
        return preg_match('/^0*([1-9]\d*)$/D', $units, $m) === 1 && (strlen($m[1]) > strlen((string) BondService::MAX_QTY) || (int) $m[1] > BondService::MAX_QTY);
    }

    /**
     * POST /ui/bond/lines/{id}/correct (bond.correct): a recording mistake put right, through FormOnce; then the correction's page. The form asks what the
     * number should have been (`right`, 0 = none; CW-1306, BE22); the service is given the difference, as before. `qty`, the units to put back, is still
     * read from a page opened before the change.
     */
    public function correct(Context $ctx): HtmlResponse
    {
        $lineId = $ctx->id();
        $doc = $ctx->db->one('SELECT d.id, d.kind FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE l.id = ?', [$lineId]);
        if ($doc === null || !isset(BondViews::KIND_PATH[(string) $doc['kind']])) {
            return $ctx->error(404, 'not_found', Words::BOND['no_record'], [self::PATH, Words::SECTION['bond']]);
        }
        $typed = ['line' => $lineId, 'qty' => trim((string) ($ctx->req->field('qty') ?? '')), 'reason' => (string) ($ctx->req->field('reason') ?? ''),
            'note' => (string) ($ctx->req->field('note') ?? '')];
        $right = $ctx->req->field('right');
        if ($right !== null) {
            $typed = ['right' => trim($right)] + $typed;
        }
        $key = (string) $ctx->req->field(FormOnce::FIELD);
        try {
            if ($right === null ? preg_match('/^[1-9]\d{0,6}$/D', $typed['qty']) !== 1 : preg_match('/^(?:0|[1-9]\d{0,6})$/D', $typed['right']) !== 1) {
                throw new CwException($right === null ? 'form_qty' : 'form_right', 'units', 422);
            }
            $should = $right === null ? null : (int) $typed['right'];
            $now = $should === null ? 0 : (new BondViews($ctx->db))->standing($lineId);
            $r = FormOnce::run($ctx, 'ui.bond.correct', $typed, static function (Db $db) use ($ctx, $lineId, $typed, $key, $should, $now): OpResult {
                // in here, so that the same form sent twice gets its first answer (FormOnce), not "it says that already"
                if ($should !== null && $should >= $now) {
                    throw new CwException($should === $now ? 'correct_same' : 'correct_more', "line {$lineId} stands at {$now} units, asked for {$should}", 409);
                }
                $done = (new BondService($db))->correct($ctx->caller(), $key, $lineId, $should === null ? (int) $typed['qty'] : $now - $should, $typed['reason'],
                    $typed['note'] === '' ? null : $typed['note']);
                if ($should !== null && $done['left'] !== $should) {
                    // someone put it right between the reading and the lock: thrown inside the transaction, nothing of this one stays
                    throw new CwException('correct_changed', "line {$lineId} would stand at {$done['left']} units, asked for {$should}", 409);
                }
                return OpResult::of(303, ['doc_id' => $done['doc_id'], 'redirect' => Html::url(self::PATH . '/corrections/' . $done['doc_id'], ['notice' => 'corrected'])]);
            });
        } catch (CwException $e) {
            return $this->record($ctx, (string) $doc['kind'], $e, $typed, (int) $doc['id']);
        }
        return FormOnce::redirect($r);
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Counts
    // ------------------------------------------------------------------------------------------------------------------------------------

    public function counts(Context $ctx, ?CwException $error = null, array $typed = []): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        [$from, $to] = self::days($ctx);
        $places = $bond === null ? [] : array_values(array_filter($v->places($bond['id']), self::countable(...)));
        if ($typed === []) {
            $typed = ['place' => (string) ($ctx->req->param('place') ?? '')]; // CW-1306/1308 (BE27): from "Count this place"; one not offered: nothing chosen
        }
        return $ctx->page('bond_counts', ['bond' => $bond, 'rows' => $v->records('count', $from, $to, self::q($ctx)), 'from' => $from, 'to' => $to, 'q' => self::q($ctx),
            'places' => $places, 'canRecord' => $ctx->me()->can('bond.record'), 'formKey' => FormOnce::newKey(), 'typed' => $typed,
            'error' => $error === null ? null : $this->plain($ctx, $error), 'errorCode' => $error?->errorCode] + self::notice($ctx), $error?->httpStatus ?? 200,
            ['title' => Words::MENU['bond_counts'], 'notice' => self::notice($ctx)['notice']]);
    }

    /**
     * May a new count sheet be opened of the place? fix round 2 (#17, BW52): a level is counted as a place of its own while none of its lines is
     * switched on (BondService::openCount).
     */
    private static function countable(array $p): bool
    {
        return $p['is_active'] && $p['counting'] === null && $p['active_lines'] === 0;
    }

    /** POST /ui/bond/counts: opens a count sheet of one place (the place is frozen from now on), then the sheet. */
    public function openCount(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $typed = ['place' => (string) ($ctx->req->field('place') ?? ''), 'note' => (string) ($ctx->req->field('note') ?? '')];
        $key = (string) $ctx->req->field(FormOnce::FIELD);
        try {
            $bond = $v->bond() ?? throw new CwException('no_bond', 'there is no bonded warehouse yet', 409);
            $place = $v->placeFromText($bond['id'], $typed['place']) ?? throw new CwException('form_place', 'no such place', 422);
            $r = FormOnce::run($ctx, 'ui.bond.count_open', $typed, static function (Db $db) use ($ctx, $place, $typed, $key): OpResult {
                $done = (new BondService($db))->openCount($ctx->caller(), $key, $place, $typed['note'] === '' ? null : $typed['note']);
                return OpResult::of(303, ['doc_id' => $done['doc_id'], 'redirect' => Html::url(self::PATH . '/counts/' . $done['doc_id'], ['notice' => 'count_open'])]);
            });
        } catch (CwException $e) {
            return $this->counts($ctx, $e, $typed);
        }
        return FormOnce::redirect($r);
    }

    /**
     * POST /ui/bond/counts/{id}/post: the counted units of every item at the place (the items it holds and any found; each line once). A
     * difference without a reason comes back to the sheet with the differences shown and their reason boxes (nothing booked).
     *
     * Fix round 2 (docs/decisions.md BW46, BW57, BW58): EVERY line sent is read before any is judged (a refusal shows the sheet with all that was
     * typed); a sheet of more than BondService::COUNT_LINES_MAX lines is refused whole, never cut (#3); a sheet that was posted meanwhile is "already
     * posted" only when it was posted by this very sheet (the version it carried, the same lines, counts and reasons): other figures are a 409
     * conflict, never "Count posted" (#15).
     */
    public function postCount(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $req = $ctx->req;
        $typed = ['version' => (int) ($req->field('version') ?? 0), 'lines' => []];
        $sent = (int) ($req->field('rows') ?? 0);
        $rows = max(1, min(BondService::COUNT_LINES_MAX, $sent));
        $lines = [];
        $at = []; // the sheet's own number of each line the service is given: an empty line is left out
        try {
            if ($sent > BondService::COUNT_LINES_MAX) {
                throw new CwException('count_too_long', 'a count sheet has at most ' . BondService::COUNT_LINES_MAX . " lines: {$sent} were sent, nothing was posted", 422);
            }
            // Every line first, as typed (#16): a refusal shows the sheet with all of it.
            for ($i = 1; $i <= $rows; $i++) {
                $typed['lines'][$i] = ['item' => mb_substr(trim((string) ($req->field("item_{$i}") ?? '')), 0, 160),
                    'counted' => mb_substr(trim((string) ($req->field("counted_{$i}") ?? '')), 0, 20),
                    'reason' => mb_substr(trim((string) ($req->field("reason_{$i}") ?? '')), 0, 500)];
            }
            $v = new BondViews($ctx->db);
            $seen = [];
            foreach ($typed['lines'] as $i => $t) {
                if ($t['item'] === '' && $t['counted'] === '') {
                    continue;
                }
                $sku = $v->skuFromText($t['item']) ?? throw new CwException('form_item', "line {$i}: no such item", 422, ['line' => $i]);
                if (self::tooMany($t['counted'])) {
                    throw new CwException('form_many', "line {$i}: counted", 422, ['line' => $i]);
                }
                if (preg_match('/^\d{1,7}$/D', $t['counted']) !== 1) {
                    throw new CwException('form_counted', "line {$i}: counted", 422, ['line' => $i]);
                }
                if (isset($seen[$sku])) {
                    throw new CwException('item_twice', "line {$i}: twice", 422, ['line' => $i]);
                }
                $seen[$sku] = true;
                $at[] = $i;
                $lines[] = ['sku_id' => $sku, 'counted' => (int) $t['counted'], 'reason' => $t['reason'] === '' ? null : $t['reason']];
            }
            try {
                (new BondService($ctx->db))->postCount($ctx->caller(), $id, $typed['version'], $lines);
            } catch (CwException $e) { // the service counts the lines it was given
                $line = $e->detail['line'] ?? null;
                throw is_int($line) && isset($at[$line - 1]) ? new CwException($e->errorCode, $e->getMessage(), $e->httpStatus, ['line' => $at[$line - 1]] + $e->detail) : $e;
            }
        } catch (CwException $e) {
            $done = self::alreadyDone($ctx->db, $id, 'posted', $typed['version'], $e);
            if ($done !== null) {
                if ($done === self::countPayload($lines)) {
                    // the same sheet sent twice (a double click, the back button): the first posted it; show it, as a replayed form would
                    return HtmlResponse::redirect(Html::url(self::PATH . '/counts/' . $id, ['notice' => 'count_posted']));
                }
                // posted meanwhile with other figures (someone else's sheet of the same version): theirs stands, these were not kept
                $e = new CwException('count_conflict', 'this count was posted meanwhile with other figures: what you typed was not kept', 409);
            }
            return $this->record($ctx, 'count', $e, $typed);
        }
        return HtmlResponse::redirect(Html::url(self::PATH . '/counts/' . $id, ['notice' => 'count_posted']));
    }

    /** POST /ui/bond/counts/{id}/abandon: the sheet abandoned with its reason (audited); the place is free again; nothing booked. */
    public function abandonCount(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $typed = ['abandon_reason' => (string) ($ctx->req->field('reason') ?? '')];
        $version = (int) ($ctx->req->field('version') ?? 0);
        try {
            (new BondService($ctx->db))->abandonCount($ctx->caller(), $id, $version, $typed['abandon_reason']);
        } catch (CwException $e) {
            $done = self::alreadyDone($ctx->db, $id, 'abandoned', $version, $e);
            if ($done !== null && $done === self::text($typed['abandon_reason'])) {
                return HtmlResponse::redirect(Html::url(self::PATH . '/counts/' . $id, ['notice' => 'count_abandoned']));
            }
            return $this->record($ctx, 'count', $done === null ? $e : new CwException('count_conflict', 'this count was closed meanwhile', 409), $typed);
        }
        return HtmlResponse::redirect(Html::url(self::PATH . '/counts/' . $id, ['notice' => 'count_abandoned']));
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Release list
    // ------------------------------------------------------------------------------------------------------------------------------------

    /**
     * The release list (PLAN s7, R3-8, R3-9; the selling side's Bond\ReleaseList, B2): per item, the paid orders short here, the checkout holds
     * and the unexplained deficits apart; "Take out" opens a take-out of the paid shortage (capped again under the lock when it is posted).
     */
    public function release(Context $ctx): HtmlResponse
    {
        $list = self::releaseList($ctx->db);
        return $ctx->page('bond_release', ['list' => $list, 'canRecord' => $ctx->me()->can('bond.record')], 200, ['title' => Words::MENU['bond_release']]);
    }

    /**
     * Whether a count sheet's post or abandon refused as "not open" / "changed" met a sheet closed exactly ONE step after the version the form
     * carried (the sheet's version moves once, by the posting or the abandon) the way the form asks ($status): then what it was closed WITH, to
     * compare with what the form sent (#15, BW58): a posting's lines (countPayload()), an abandon's reason. null: not that case.
     */
    private static function alreadyDone(Db $db, int $id, string $status, int $version, CwException $e): ?string
    {
        if (!in_array($e->errorCode, ['not_open', 'version_conflict'], true) || $version < 1) {
            return null;
        }
        $d = $db->one("SELECT status, version, abandon_reason FROM bond_doc WHERE id = ? AND kind = 'count'", [$id]);
        if ($d === null || (string) $d['status'] !== $status || (int) $d['version'] !== $version + 1) {
            return null;
        }
        if ($status === 'abandoned') {
            return self::text((string) $d['abandon_reason']);
        }
        return self::countPayload(array_map(static fn (array $l): array => ['sku_id' => (int) $l['sku_id'], 'counted' => (int) $l['counted'], 'reason' => $l['reason']],
            $db->all('SELECT sku_id, counted, reason FROM bond_line WHERE doc_id = ?', [$id])));
    }

    /**
     * A count's lines as one comparable text: each item once, by id, with its count and its reason as BondService keeps it (spaces folded, none = '').
     *
     * @param list<array{sku_id: int, counted: int, reason: ?string}> $lines
     */
    private static function countPayload(array $lines): string
    {
        $out = [];
        foreach ($lines as $l) {
            $out[(int) $l['sku_id']] = [(int) $l['counted'], self::text((string) ($l['reason'] ?? ''))];
        }
        ksort($out);
        return json_encode($out, JSON_THROW_ON_ERROR);
    }

    /** A reason as the service keeps it: trimmed, its spaces folded to one. */
    private static function text(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** @return array<string, mixed>|null the selling side's list (its shape: B2_API ReleaseList::items), null when it is not in this build */
    public static function releaseList(Db $db): ?array
    {
        if (self::$releaseSource !== null) {
            return (self::$releaseSource)($db);
        }
        $class = 'CW\\Bond\\ReleaseList';
        return class_exists($class) ? (new $class($db))->items() : null;
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Places, labels
    // ------------------------------------------------------------------------------------------------------------------------------------

    /** The sheet the labels are printed on when nothing else is chosen (CW-1312: the owner's stickers, 3 across and 9 down). */
    private const LABELS_PER = '27-63';

    /**
     * Bond set-up > Places (CW-1283, docs/decisions.md BW68): the places by bay in the walking order (bay A first on the left inside the door, Z
     * before AA; a level, then its lines). The add-a-bay form offers the free bays within bond.bays_max in order, the first free one chosen.
     */
    public function places(Context $ctx, ?CwException $error = null, array $typed = []): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        $settings = $v->settings();
        $all = $bond === null ? [] : $v->places($bond['id']);
        // round 2 (Codex M5): the bays and their top levels from their own read, never from the list
        $tops = $bond === null ? [] : $v->bayLevels($bond['id']);
        $byBay = [];
        // CW-1306 (BE16): a level that is split shows the sum of its lines (its own row holds 0), and every place what is on it, from one read
        $has = $bond === null ? [] : $v->contents($bond['id']);
        $onLines = [];
        foreach ($all as $p) {
            if ($p['parent_id'] !== null) {
                $onLines[$p['parent_id']] = ($onLines[$p['parent_id']] ?? 0) + $p['units'];
            }
        }
        foreach ($all as $p) {
            $p['units_all'] = $p['units'] + ($onLines[$p['id']] ?? 0);
            $p['has'] = $has[$p['id']] ?? ['items' => [], 'more' => 0];
            $p['can_count'] = $p['units'] > 0 && self::countable($p); // CW-1306/1308 (BE27)
            $code = PlaceCode::parse($p['code']);
            $p['level_no'] = $code['level'] ?? 0;
            $p['line_no'] = $code['line'] ?? null;
            $byBay[$code['bay'] ?? '?'][] = $p;
        }
        $free = [];
        for ($n = 1; $n <= $settings['bays_max']; $n++) {
            $letters = PlaceCode::bayLetters($n);
            if (!isset($tops[$letters])) {
                $free[] = $letters;
            }
        }
        $bays = [];
        foreach ($byBay as $letters => $list) {
            $letters = (string) $letters;
            $top = $tops[$letters] ?? 0;
            // the next level on top of the bay (null: the bay has its 9 levels)
            $bays[] = ['bay' => $letters, 'places' => $list, 'levels' => $top,
                'next' => $top >= BondService::LEVELS_MAX || PlaceCode::bayNumber($letters) === null ? null : PlaceCode::level($letters, $top + 1)];
        }
        // round 2 (Codex M8): a bay typed that is not free (taken meanwhile, or none) is never swapped for another: no bay is chosen, the person chooses
        $asked = ($typed['do'] ?? '') === 'bay' ? strtoupper((string) ($typed['bay'] ?? '')) : '';
        $nextBay = $asked === '' ? ($free[0] ?? null) : (in_array($asked, $free, true) ? $asked : null);
        $askedNote = $asked !== '' && $nextBay === null ? (isset($tops[$asked]) ? Words::say('BOND', 'bay_taken', $asked) : Words::BOND['bay_choose']) : null;
        return $ctx->page('bond_places', ['bond' => $bond, 'places' => $all, 'bays' => $bays, 'free' => $free, 'nextBay' => $nextBay, 'askedNote' => $askedNote,
            'canSetup' => $ctx->me()->can('bond.setup'), 'canRecord' => $ctx->me()->can('bond.record'), 'typed' => $typed,
            'formKey' => FormOnce::newKey(), 'sheets' => array_keys(PdfWriter::STICKERS), 'perPage' => array_keys(PdfWriter::LABELS_PER_PAGE),
            'labels' => $typed['labels'] ?? ['per' => self::LABELS_PER, 'first' => '1', 'bay' => '', 'ticked' => []],
            'error' => $error === null ? null : $this->plain($ctx, $error), 'errorCode' => $error?->errorCode] + self::notice($ctx), $error?->httpStatus ?? 200,
            ['title' => Words::SEGMENT['bond_places'], 'notice' => self::notice($ctx)['notice']]);
    }

    /** The place set-up changes that ADD something: one per form (FormOnce), as the records (fix round 1, L6; docs/decisions.md BW39). */
    private const PLACES_ONCE = ['warehouse', 'bay', 'level', 'line', 'split'];

    /**
     * POST /ui/bond/places (bond.setup): `do` = warehouse | bay | level | line | split | rename | off | on, each with its reason (CW-1283: a bay
     * with its levels and the lines on each, the next level of a bay, the next line of a level). What adds something (PLACES_ONCE) runs through
     * FormOnce: the same form sent twice adds once and the second press lands where the first did; a form without its key adds nothing (400
     * bad_form_key). A rename or a switch on / off changes nothing twice and needs no key. Any other `do` (the old row, shelf and spot of a page
     * opened before CW-1283) is refused in words (400 bad_form), what was typed kept, nothing changed.
     */
    public function placesChange(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $f = static fn (string $k): string => trim((string) ($req->field($k) ?? ''));
        $typed = ['do' => $f('do'), 'place' => (int) $f('place'), 'bay' => $f('bay'), 'levels' => $f('levels'), 'lines' => $f('lines'), 'name' => $f('name'),
            'code' => $f('code'), 'reason' => $f('reason')];
        $back = static function (string $notice) use ($typed): string {
            $bay = strtoupper($typed['bay']);
            return Html::url(self::PATH . '/places', ['notice' => $notice]) . ($typed['place'] > 0 ? '#place-' . $typed['place']
                : (PlaceCode::bayNumber($bay) !== null ? '#bay-' . $bay : ''));
        };
        try {
            if (in_array($typed['do'], self::PLACES_ONCE, true)) {
                $key = (string) $req->field(FormOnce::FIELD);
                $r = FormOnce::run($ctx, 'ui.bond.places.' . $typed['do'], $typed, static function (Db $db) use ($ctx, $typed, $key, $back): OpResult {
                    $s = new BondService($db);
                    $c = $ctx->caller();
                    $num = static fn (string $v): int => preg_match('/^\d{1,3}$/D', $v) === 1 ? (int) $v : -1;
                    $notice = match ($typed['do']) {
                        'warehouse' => [$s->createWarehouse($c, $typed['code'], $typed['name'], $typed['reason']), 'bond_made'][1],
                        'bay' => [$s->addBay($c, $typed['bay'], $num($typed['levels']), $num($typed['lines']), $typed['reason']), 'bay_added'][1],
                        'level' => [$s->addLevel($c, $typed['bay'], $typed['reason']), 'level_added'][1],
                        'line' => [$s->addLine($c, $typed['place'], $typed['reason']), 'line_added'][1],
                        'split' => [$s->splitLevel($c, $typed['place'], $num($typed['lines']), $typed['reason'], $key), 'split'][1],
                        default => throw new CwException('bad_form', 'unknown change', 400),
                    };
                    return OpResult::of(303, ['redirect' => $back($notice)]);
                });
                return FormOnce::redirect($r);
            }
            $s = new BondService($ctx->db);
            $c = $ctx->caller();
            $notice = match ($typed['do']) {
                'rename' => [$s->renamePlace($c, $typed['place'], $typed['name'], $typed['reason']), 'renamed'][1],
                'off', 'on' => [$s->setPlaceActive($c, $typed['place'], $typed['do'] === 'on', $typed['reason']), $typed['do'] === 'on' ? 'place_on' : 'place_off'][1],
                default => throw new CwException('bad_form', 'unknown change', 400),
            };
        } catch (CwException $e) {
            return $this->places($ctx, $e, $typed);
        }
        return HtmlResponse::redirect($back($notice));
    }

    /**
     * The most characters of `places` that are read. The page never sends more: such a list has 363 commas or more (one after 21 characters at most), three
     * characters each in an address, and that is over the 8,190 Apache takes. The longest of 2,000 places with numbers of four figures has 6,669.
     */
    private const RANGES_MAX = 8000;

    /**
     * Which of $ids are in $ranges, the ticks as the page's script sends them (CW-1329, docs/decisions.md BW74): "16-19,21,30-35". Not written so (broken,
     * reversed, too long): none. A range is never counted out: "1-9999999999" costs what "1" costs.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private static function inRanges(string $ranges, array $ids): array
    {
        if (strlen($ranges) > self::RANGES_MAX) {
            return [];
        }
        $spans = [];
        foreach (explode(',', $ranges) as $part) {
            if (preg_match('/^(\d{1,10})(?:-(\d{1,10}))?$/D', $part, $m) !== 1 || (int) ($m[2] ?? $m[1]) < (int) $m[1]) {
                return [];
            }
            $spans[] = [(int) $m[1], (int) ($m[2] ?? $m[1])];
        }
        sort($spans);
        sort($ids);
        $in = [];
        $at = 0;
        foreach ($ids as $id) { // both rising: one walk along the two
            while (isset($spans[$at]) && $spans[$at][1] < $id) {
                $at++;
            }
            if (isset($spans[$at]) && $spans[$at][0] <= $id) {
                $in[] = $id;
            }
        }
        return $in;
    }

    /**
     * The places' labels: the places ticked (`place[]`, or `places`, their ids as number ranges: what app.js sends, CW-1329), or a whole bay (`bay` = its
     * letters, any case; CW-1283), in the walking order. `per` = the sheet they are printed on: one of PdfWriter::STICKERS (27 stickers that peel off,
     * CW-1312; `first` = the sticker the first label goes on, for a sheet some were taken from), or a number of labels a page on plain paper
     * (LABELS_PER_PAGE). Each label: the code, big, the place's name, the barcode.
     */
    public function labels(Context $ctx): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        if ($bond === null) {
            return $ctx->error(404, 'not_found', Words::BOND['no_bond'], [self::PATH . '/places', Words::SEGMENT['bond_places']]);
        }
        $per = (string) ($ctx->req->param('per') ?? '');
        $per = isset(PdfWriter::STICKERS[$per]) || isset(PdfWriter::LABELS_PER_PAGE[$per]) ? $per : self::LABELS_PER;
        $sticker = PdfWriter::STICKERS[$per] ?? null;
        $first = trim($ctx->req->param('first') ?? '1'); // an address without it (a bookmark): the first sticker; the box emptied is asked again
        $ids = $ctx->req->query['place'] ?? [];
        $ids = is_array($ids) ? array_slice(array_values(array_filter($ids, static fn (mixed $id): bool => is_string($id) && preg_match('/^[1-9]\d{0,9}$/D', $id) === 1)), 0, 2000) : [];
        $bay = strtoupper(trim((string) ($ctx->req->param('bay') ?? '')));
        $bay = PlaceCode::bayNumber($bay) === null ? '' : $bay;
        $all = $v->places($bond['id']);
        $chosen = [];
        $ranged = self::inRanges($ctx->req->param('places') ?? '', array_column($all, 'id'));
        $want = $bay !== '' ? [] : array_flip([...$v->placeIds($bond['id'], $ids), ...$ranged]); // a bay is that bay only: its button sends the ticks of the page too (BE16)
        foreach ($all as $p) {
            if (isset($want[$p['id']]) || ($bay !== '' && (PlaceCode::parse($p['code'])['bay'] ?? null) === $bay)) {
                $chosen[] = ['code' => $p['code'], 'name' => $p['name']];
            }
        }
        $typed = ['labels' => ['per' => $per, 'first' => $first, 'bay' => $bay, 'ticked' => [...array_map(intval(...), $ids), ...$ranged]]];
        if ($chosen === []) {
            return $this->places($ctx, new CwException('no_labels', 'no place chosen', 422), $typed);
        }
        $at = 1;
        if ($sticker !== null) {
            // a wrong number is asked again, never read as 1: that would print on places where the stickers are gone
            $at = preg_match('/^\d{1,2}$/D', $first) === 1 ? (int) $first : 0;
            if ($at < 1 || $at > $sticker['cols'] * $sticker['rows']) {
                return $this->places($ctx, new CwException('bad_first_sticker', 'no such sticker on the sheet', 422), $typed);
            }
        }
        $pdf = new PdfWriter(Words::BOND['labels_title'], '', true, false);
        $pdf = $sticker !== null ? $pdf->stickers($chosen, $per, $at) : $pdf->labels($chosen, (int) $per);
        return FilesController::download($pdf->output(), 'application/pdf', 'bond-place-labels.pdf');
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Admitted items
    // ------------------------------------------------------------------------------------------------------------------------------------

    /** Allowed items (fix round 2, #26, BW55; "Admitted items" until CW-1306, BE19): a search box (CW number, name, barcode) and pages, the open admissions first. */
    public function items(Context $ctx, ?CwException $error = null, array $typed = []): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $bond = $v->bond();
        $q = self::q($ctx);
        $page = preg_match('/^\d{1,6}$/D', (string) ($ctx->req->param('page') ?? '')) === 1 ? (int) $ctx->req->param('page') : 0;
        $list = $bond === null ? ['rows' => [], 'page' => 0, 'more' => false, 'active' => 0, 'ended' => 0] : $v->admitted($bond['id'], $q, $page);
        return $ctx->page('bond_items', ['bond' => $bond, 'rows' => $list['rows'], 'list' => $list, 'q' => $q, 'canSetup' => $ctx->me()->can('bond.setup'),
            'ticked' => self::ticked($ctx->db, (string) ($typed['items'] ?? '')), 'admitMax' => BondService::ADMIT_MAX,
            'typed' => $typed, 'error' => $error === null ? null : $this->plain($ctx, $error), 'errorCode' => $error?->errorCode] + self::notice($ctx),
            $error?->httpStatus ?? 200, ['title' => Words::SEGMENT['bond_items'], 'notice' => self::notice($ctx)['notice']]);
    }

    /**
     * The ids of the ONE field `items` ("12,34": what is ticked), each once; [] when nothing was sent, null when it is anything else, or longer than
     * any list of BondService::ADMIT_MAX ids: never cut, a number cut short is another item.
     *
     * @return list<int>|null
     */
    private static function ids(string $sent): ?array
    {
        if ($sent === '') {
            return [];
        }
        return strlen($sent) <= 1000 && preg_match('/^[1-9]\d{0,8}(?:,[1-9]\d{0,8})*$/D', $sent) === 1 ? array_values(array_unique(array_map('intval', explode(',', $sent)))) : null;
    }

    /**
     * POST /ui/bond/items (bond.setup): `do` = admit (`items`: the ids ticked in the dropdown, all of them or none, CW-1306 BE12; or `item`: one by its CW
     * number or barcode) | withdraw | close (its opening, with the count here).
     */
    public function itemsChange(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $f = static fn (string $k): string => trim((string) ($req->field($k) ?? ''));
        $typed = ['do' => $f('do'), 'item' => mb_substr($f('item'), 0, 160), 'items' => $f('items'), 'sku' => (int) $f('sku'), 'note' => $f('note'), 'reason' => $f('reason'), 'counted' => $f('counted')];
        $s = new BondService($ctx->db);
        try {
            $notice = match ($typed['do']) {
                'admit' => $this->admit($ctx, $s, $typed),
                'withdraw' => [$s->withdraw($ctx->caller(), $typed['sku'], $typed['reason']), 'withdrawn'][1],
                'close' => [$s->closeOpening($ctx->caller(), $typed['sku'], preg_match('/^\d{1,7}$/D', $typed['counted']) === 1 ? (int) $typed['counted'] : -1, $typed['reason']),
                    'opening_closed'][1],
                default => throw new CwException('bad_form', 'unknown change', 400),
            };
        } catch (CwException $e) {
            return $this->items($ctx, $e, $typed);
        }
        return HtmlResponse::redirect(Html::url(self::PATH . '/items', ['notice' => $notice]));
    }

    /** What a refused form had ticked, in the order it was ticked. @return array<int, string> item id => "CW-000123 Name" */
    private static function ticked(Db $db, string $sent): array
    {
        $names = self::names($db, self::ids($sent) ?? []);
        $out = [];
        foreach (self::ids($sent) ?? [] as $id) {
            if (isset($names[$id])) {
                $out[$id] = $names[$id];
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $typed @return string the notice */
    private function admit(Context $ctx, BondService $s, array $typed): string
    {
        $note = $typed['note'] === '' ? null : $typed['note'];
        $ids = self::ids($typed['items']) ?? throw new CwException('bad_form', 'items: ids, a comma between them', 400);
        if ($ids !== []) {
            return count($s->admitAll($ctx->caller(), $ids, $note)) === 1 ? 'admitted' : 'admitted_all';
        }
        $s->admit($ctx->caller(), (new BondViews($ctx->db))->skuFromText($typed['item']) ?? throw new CwException('form_item', 'no such item', 422), $note);
        return 'admitted';
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // The shops' switch
    // ------------------------------------------------------------------------------------------------------------------------------------

    public function shops(Context $ctx, ?CwException $error = null, array $typed = []): HtmlResponse
    {
        $v = new BondViews($ctx->db);
        $state = self::switchState($ctx->db);
        return $ctx->page('bond_shops', ['bond' => $v->bond(), 'state' => $state, 'last' => $v->switchState(), 'ready' => self::$switchService !== null
            || class_exists('CW\\Bond\\BondSwitch'), 'typed' => $typed, 'error' => $error === null ? null : $this->plain($ctx, $error), 'errorCode' => $error?->errorCode]
            + self::notice($ctx), $error?->httpStatus ?? 200, ['title' => Words::SEGMENT['bond_shops'], 'notice' => self::notice($ctx)['notice']]);
    }

    /** POST /ui/bond/shops (bond.setup): the switch "Show bond stock on the shops" through the selling side's Bond\BondSwitch, with a reason. */
    public function shopsChange(Context $ctx): HtmlResponse
    {
        $on = (string) ($ctx->req->field('on') ?? '');
        $typed = ['on' => $on === '1', 'reason' => (string) ($ctx->req->field('reason') ?? ''), 'seen' => (string) ($ctx->req->field('seen') ?? '')];
        try {
            // fix round 2 (#22, BW59): the page's form always says which way (on = 0 or 1) and the version it showed; a form without either is
            // refused (400), never read as "off" or as "no check" (a stale page would undo someone's switch and resync every shop)
            if (!in_array($on, ['0', '1'], true) || preg_match('/^\d{1,9}$/D', $typed['seen']) !== 1) {
                throw new CwException('bad_switch_form', 'the switch\'s form says on (0 or 1) and the version the page showed: reload the page', 400);
            }
            $seen = (int) $typed['seen'];
            if (self::$switchService !== null) {
                $r = (self::$switchService)($ctx->db, $ctx->caller(), $typed['on'], $typed['reason'], $seen);
            } elseif (class_exists('CW\\Bond\\BondSwitch')) {
                $class = 'CW\\Bond\\BondSwitch';
                $r = (new $class($ctx->db))->set($ctx->caller(), $typed['on'], $typed['reason'], $seen);
            } else {
                throw new CwException('switch_not_ready', 'the selling side is not in this build', 409);
            }
        } catch (CwException $e) {
            return $this->shops($ctx, $e, $typed);
        }
        return HtmlResponse::redirect(Html::url(self::PATH . '/shops', ['notice' => ($r['changed'] ?? true) ? ($typed['on'] ? 'shops_on' : 'shops_off') : 'unchanged']));
    }

    /** @return array<string, mixed> the selling side's state of the switch (Bond\BondSwitch::state), or the setting alone when it is not in this build */
    private static function switchState(Db $db): array
    {
        $class = 'CW\\Bond\\BondSwitch';
        if (self::$switchService === null && class_exists($class)) {
            return $class::state($db);
        }
        $raw = $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'bond.shown_on_shops'");
        $version = $db->value("SELECT MAX(version) FROM config_change WHERE subject_type = 'setting' AND subject_key = 'bond.shown_on_shops'");
        return ['on' => $raw !== null && json_decode((string) $raw, false, 4) === 'on', 'version' => (int) ($version ?? 0), 'bond' => null, 'channels' => []];
    }

    // ------------------------------------------------------------------------------------------------------------------------------------
    // Words, small helpers
    // ------------------------------------------------------------------------------------------------------------------------------------

    /**
     * A refusal in the page's words (Words::BOND_ERROR by its code; the line it names first; the item's name for an item named by its id); any
     * other code keeps Words::error's or the service's message.
     */
    private function plain(Context $ctx, CwException $e): string
    {
        $d = $e->detail;
        $line = isset($d['line']) && is_int($d['line']) ? Words::say('BOND', 'line_n', $d['line']) . ' ' : '';
        $item = isset($d['sku_id']) && is_int($d['sku_id']) ? (self::namesFor($ctx, [$d['sku_id']])[$d['sku_id']] ?? '') : '';
        $text = Words::BOND_ERROR[$e->errorCode] ?? null;
        if ($text === null) {
            return $line . Words::error($e->errorCode, $e->getMessage());
        }
        $figures = array_values(array_filter([$item, isset($d['place']) && is_string($d['place']) ? $d['place'] : null, isset($d['on_hand']) ? Words::say('BOND', 'here_holds', (int) $d['on_hand']) : null,
            isset($d['holds']) ? Words::say('BOND', 'place_holds', (int) $d['holds']) : null, isset($d['short']) ? Words::say('BOND', 'short_now', (int) $d['short']) : null,
            isset($d['left']) ? Words::say('BOND', 'left_now', (int) $d['left']) : null, isset($d['until']) && is_string($d['until']) ? Html::day($d['until']) : null,
            isset($d['main_on_hand']) ? Words::say('BOND', 'here_holds', (int) $d['main_on_hand']) : null],
            static fn (?string $x): bool => $x !== null && $x !== ''));
        return $line . $text . ($figures === [] ? '' : ' (' . implode('; ', $figures) . ')');
    }

    /** @param list<int> $ids @return array<int, string> item id => "CW-000123 Name" (the form's list writes items so) */
    public static function names(Db $db, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($db->all('SELECT id, code, name FROM sku WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
            $out[(int) $r['id']] = trim((string) ($r['code'] ?? '') . ' ' . (string) $r['name']);
        }
        return $out;
    }

    /**
     * names() for what a person's own address or typing named (CW-1306, BE24): who may see the items sees any; who sees only the bond, the items the bond
     * may hold or holds (BondViews::known), so that trying numbers names nothing else.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function namesFor(Context $ctx, array $ids): array
    {
        if (!self::showsHere($ctx)) {
            $v = new BondViews($ctx->db);
            $bond = $v->bond();
            $ids = $bond === null ? [] : $v->known($bond['id'], $ids);
        }
        return self::names($ctx->db, $ids);
    }

    /** The entry (Sections) of a record kind. */
    public static function entry(string $kind): string
    {
        return match ($kind) {
            'put_in' => 'bond_put_ins', 'take_out' => 'bond_take_outs', 'move' => 'bond_moves', 'count' => 'bond_counts', default => 'bond_stock',
        };
    }

    /** owed | trial | not_liable | unknown: what a take-out line's duty is (the HMRC page and file). @param array<string, mixed> $l */
    public static function dutyState(array $l): string
    {
        // fix round 2 (#19, BW54; BondViews::UNKNOWN_SQL is the totals' same rule): duty-liable with no ml or no duty worked out (a device kit with
        // ml) is "not known", never "no duty"; only a line whose item is not duty-liable is "no duty"
        return match (true) {
            $l['duty_liable'] === null => 'unknown',
            $l['duty_liable'] === false => 'not_liable',
            $l['ml'] === null || $l['duty_pence'] === null => 'unknown',
            $l['trial'] => 'trial',
            default => 'owed',
        };
    }

    /** Pence as "12.34" (a CSV's number, sign kept). */
    public static function gbp(int $pence): string
    {
        $sign = $pence < 0 ? '-' : '';
        $p = abs($pence);
        return $sign . intdiv($p, 100) . '.' . str_pad((string) ($p % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function plainMl(?string $ml): ?string
    {
        return $ml === null ? null : str_replace(',', '', $ml);
    }

    private static function uk(string $dbTime): string
    {
        return \CW\Clock::fromDb($dbTime)->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d H:i:s');
    }

    private static function q(Context $ctx): string
    {
        return mb_substr(trim((string) ($ctx->req->param('q') ?? '')), 0, 100);
    }

    /** @return array{0: ?string, 1: ?string} the page's period (UK days), each only when it is a date */
    private static function days(Context $ctx): array
    {
        $day = static fn (?string $d): ?string => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2),
            (int) substr($d, 0, 4)) ? $d : null;
        return [$day($ctx->req->param('from')), $day($ctx->req->param('to'))];
    }

    /** @return array{notice: ?string} the notice a redirect named (Words::BOND_NOTICE) */
    private static function notice(Context $ctx): array
    {
        $n = (string) ($ctx->req->param('notice') ?? '');
        return ['notice' => Words::BOND_NOTICE[$n] ?? null];
    }
}
