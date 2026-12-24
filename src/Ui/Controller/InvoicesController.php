<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\Arrivals\UkTime;
use CW\CwException;
use CW\Db;
use CW\Documents\Document;
use CW\Documents\Documents;
use CW\Invoices\ErpInvoiceCopy;
use CW\Invoices\InvoiceMath;
use CW\Invoices\SupplierInvoices;
use CW\OpResult;
use CW\Ui\Context;
use CW\Ui\FormOnce;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Router;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * Purchasing › Invoices (pack C, plan IM7; docs/decisions.md PC17): the supplier invoices and the supplier's credit notes, the "To
 * match" list (posted invoices whose 3-way match needs a person) and the deliveries not invoiced yet (where "Book its invoice" starts
 * the quick way). One page per invoice or credit note: its details and lines while it is a draft (its creator changes them: a
 * delivery, an order, an item, a charge, a credit of an invoice line), what stops it from being posted, its match line by line with
 * the acceptance of its differences, its credit notes, what it records for the value engine, its files, post / stop / cancel / take
 * back, the reviewer's decide box and its history.
 *
 * Who: invoices.view looks; doc.SINV.post / doc.SCN.post keep them (checked again by SupplierInvoices and the document base, never
 * admin); invoices.accept accepts differences. Every refusal comes back on the page in words (INVOICE_ERROR by code).
 */
final class InvoicesController
{
    public const TO_MATCH = '/ui/purchasing/invoices/to-match';
    public const NOT_INVOICED = '/ui/purchasing/invoices/not-invoiced';
    public const FROM_RECEIPT = '/ui/purchasing/invoices/from-receipt';
    public const FROM_RETURN = '/ui/purchasing/credit-notes/from-return';
    /** CW-917 (docs/decisions.md EC14): the ERPNext purchase invoices CW copies. */
    public const FROM_ERPNEXT = '/ui/purchasing/invoices/from-erpnext';
    /** POST actions of one record (both kinds). */
    public const ACTIONS = ['details', 'lines', 'add-delivery', 'add-order', 'add-item', 'add-charge', 'add-credit', 'post', 'cancel', 'reverse', 'withdraw', 'files',
        'receiving', 'schedule', // pack J: how its goods come in, when it becomes final
        'separate']; // CW-1152 (NI8): "This is a separate delivery" (deliveries of the same products wait for their invoice)

    /** Adds every route (Kernel::router). */
    public static function routes(Router $r): void
    {
        $c = new self();
        $one = new InvoiceOnePage(); // the supplier invoice on one page (docs/decisions.md PV)
        $r->add('GET', InvoiceOnePage::NEW, 'doc.SINV.post', $one->newPage(...));
        $r->add('GET', InvoiceOnePage::PRODUCTS, 'doc.SINV.post', $one->products(...));
        $r->add('GET', InvoiceOnePage::FETCH, 'doc.SINV.post', $one->fetch(...)); // Fetch items (docs/decisions.md RF10)
        // The lines' grid's "+ Add new item" by the script (docs/decisions.md KG21): the item and its pack, never the invoice; items.create inside.
        $r->add('POST', PoAddNew::NEW_ITEM['pi'], 'doc.SINV.post', static fn (Context $ctx): HtmlResponse => PoAddNew::newItemLine($ctx, 'pi'));
        $r->add('GET', self::TO_MATCH, 'invoices.view', $c->toMatch(...));
        $r->add('POST', self::TO_MATCH . '/recheck', 'doc.SINV.post', $c->recheck(...));
        $r->add('GET', self::NOT_INVOICED, 'invoices.view', $c->notInvoiced(...));
        $r->add('GET', self::FROM_ERPNEXT, 'invoices.view', $c->fromErpnext(...));
        $r->add('POST', self::FROM_RECEIPT, 'doc.SINV.post', $c->fromReceipt(...));
        $r->add('POST', self::FROM_RETURN, 'doc.SCN.post', $c->fromReturn(...));
        foreach (SupplierInvoices::PATHS as $kind => $base) {
            $post = 'doc.' . SupplierInvoices::KINDS[$kind] . '.post';
            $r->add('GET', $base, 'invoices.view', static fn (Context $ctx): HtmlResponse => $c->index($ctx, $kind));
            // An invoice's new page and its draft's one form (PV); a credit note keeps its forms (pack C).
            $r->add('POST', $base, $post, static fn (Context $ctx): HtmlResponse => $kind === 'invoice' ? $one->create($ctx) : $c->create($ctx, $kind));
            $r->add('GET', $base . '/{id}', 'invoices.view', static fn (Context $ctx): HtmlResponse => $c->show($ctx, $kind));
            foreach (self::ACTIONS as $action) {
                $method = lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $action))));
                $r->add('POST', $base . '/{id}/' . $action, $post, $action === 'lines' && $kind === 'invoice'
                    ? $one->lines(...) : static fn (Context $ctx): HtmlResponse => $c->{$method}($ctx, $kind));
            }
        }
        $r->add('POST', SupplierInvoices::PATHS['invoice'] . '/{id}/accept', 'invoices.accept', $c->accept(...));
    }

    // ------------------------------------------------------------------------------------------
    // Lists
    // ------------------------------------------------------------------------------------------

    /** @param array<string, mixed>|null $typed what a refused create form sent */
    public function index(Context $ctx, string $kind, int $status = 200, ?CwException $error = null, ?array $typed = null): HtmlResponse
    {
        $type = SupplierInvoices::KINDS[$kind];
        $me = $ctx->me();
        $canPost = Documents::mayPost($me->roles, $type);
        $f = self::filters($ctx->req);
        $listed = $ctx->supplierInvoices()->list($kind, $f);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $listed);
        // PV: what is still owed on each final invoice (its total less its final credit notes), in one grouped read.
        $credited = $kind === 'invoice' ? $ctx->supplierInvoices()->creditedOn($ids) : [];
        $refs = $ctx->supplierInvoices()->refsOf($ids);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d');
        $rows = array_map(fn (array $r): array => self::listRow($kind, $r, $credited[(int) $r['id']] ?? 0, $refs[(int) $r['id']] ?? null, $today), $listed);
        $k = Words::INVOICE_KIND[$kind];
        return $ctx->page('invoices', [
            'kind' => $kind,
            'k' => $k,
            'base' => SupplierInvoices::PATHS[$kind],
            'rows' => $rows,
            // The board (the owner's approved design, docs/decisions.md PV18): needs a look, draft, final; cancelled under Show.
            'groups' => self::boardGroups($rows, $kind),
            'limit' => SupplierInvoices::LIST_LIMIT,
            'f' => $f,
            'filtered' => $f['q'] !== '' || $f['state'] !== null || $f['supplier'] !== null || $f['match'] !== null || $f['cancelled'] || $f['show'] !== 'open',
            'states' => array_intersect_key(Words::DOC_STATUS, array_flip(SupplierInvoices::STATES)),
            'matchStates' => Words::MATCH_STATE,
            'suppliers' => self::suppliers($ctx),
            'canPost' => $canPost,
            // A credit note is still started from its fold (pack C); a new invoice is its own page (PV1).
            'formKey' => $canPost && $kind === 'credit_note' ? FormOnce::newKey() : null,
            'typed' => $typed ?? [],
            'lookOnly' => $canPost ? null : Words::whoCan('doc.' . $type . '.post'),
            'error' => $error === null ? null : self::plain($error),
            'errorCode' => $error?->errorCode,
        ], $status, ['title' => $k['tab']]);
    }

    /** GET to-match: posted invoices whose match needs a person (or, show=accepted, whose differences were accepted). */
    /**
     * The page intro (Words::PAGE_INTRO) of a supplier's paper: an invoice or a credit note, a draft or final, or the cancellation of
     * one (which tells what it did only once it is final).
     */
    public static function introKey(bool $isReversal, string $kind, string $status): string
    {
        return match (true) {
            $isReversal => $status === 'posted' ? 'supplier_paper_reversal' : 'supplier_paper_reversal_pending',
            $kind === 'credit_note' => $status === 'posted' ? 'supplier_credit_note_final' : 'supplier_credit_note',
            default => $status === 'posted' ? 'supplier_invoice_final' : 'supplier_invoice',
        };
    }

    /** A claim against an invoice in words, by how much the supplier credited of it. @param array{number: string, claim_total: string, credit_state: ?string} $c */
    private static function claimText(array $c): string
    {
        return Words::say('INVOICES', match ($c['credit_state']) { 'credited' => 'claimed_credited', 'part' => 'claimed_part', default => 'claimed_on' },
            $c['number'], Html::money($c['claim_total']));
    }

    public function toMatch(Context $ctx, int $status = 200, ?CwException $error = null): HtmlResponse
    {
        $show = $ctx->req->param('show') === 'accepted' ? 'accepted' : 'needs_review';
        $rows = $ctx->supplierInvoices()->toMatch($show);
        // CW-1155 (RR13): what may still wait for the rest (one grouped read), worked out for those only; one still waiting that the list leaves
        // out (within the quantity tolerance) is listed under its own state.
        $maybe = $ctx->supplierInvoices()->mayWaitForTheRest();
        $rest = self::restOnRows($ctx, array_keys($maybe));
        if ($show === 'needs_review') {
            $listed = array_map(static fn (array $r): int => (int) $r['id'], $rows);
            $more = array_values(array_filter(array_keys($rest), static fn (int $id): bool => !in_array($id, $listed, true) && ($maybe[$id] ?? '') !== 'accepted'));
            $rows = [...$rows, ...$ctx->supplierInvoices()->toMatchRows($more)];
        }
        $claims = $ctx->supplierInvoices()->claimsOn(array_map(static fn (array $r): int => (int) $r['id'], $rows));
        $notice = $ctx->req->param('notice');
        $rows = array_map(static fn (array $r): array => $r + ['href' => SupplierInvoices::PATHS['invoice'] . '/' . (int) $r['id'], 'group' => (string) $r['match_state'],
            'claims' => array_map(static fn (array $c): string => self::claimText($c), $claims[(int) $r['id']] ?? []), 'rest' => $rest[(int) $r['id']] ?? null], $rows);
        $order = [];
        foreach (['needs_review', 'accepted', 'within_tolerance', 'matched'] as $m) {
            $order[$m] = [Words::tone('MATCH_STATE', $m), Words::MATCH_STATE[$m]];
        }
        return $ctx->page('invoices_to_match', [
            'show' => $show,
            'rows' => $rows,
            // The board (docs/decisions.md W9.8): the invoices by their match.
            'groups' => Html::groups($rows, $order),
            'limit' => SupplierInvoices::LIST_LIMIT,
            'canRecheck' => Documents::mayPost($ctx->me()->roles, 'SINV') && $rows !== [],
            'rules' => self::rulesText($ctx),
            'error' => $error === null ? null : self::plain($error),
            'errorCode' => $error?->errorCode,
        ], $status, ['title' => Words::SEGMENT['to_match'], 'notice' => $notice === 'rechecked'
            ? Words::say('INVOICE_NOTICE', 'rechecked', (int) ($ctx->req->param('changed') ?? 0)) : null]);
    }

    /**
     * CW-1155 (docs/decisions.md RR13): what these invoices still wait for after their first receipt ("Waiting for the rest: 5 (£5.00)", the
     * days, late; the late days read once).
     *
     * @param list<int> $ids
     * @return array<int, array{text: string, days: string, late: bool}>
     */
    private static function restOnRows(Context $ctx, array $ids): array
    {
        $out = [];
        $prices = $ctx->me()->can('invoices.view');
        $late = \CW\Arrivals\ArrivalRest::lateDays($ctx->db);
        $now = \CW\Clock::now();
        foreach ($ids as $id) {
            $w = \CW\Arrivals\ArrivalRest::waiting($ctx->db, (int) $id, $now, $late);
            if ($w !== null) {
                $out[(int) $id] = ['text' => $prices ? Words::say('ARRIVALS', 'rest_waiting', $w['units'], Html::money($w['amount']))
                    : Words::say('ARRIVALS', 'rest_waiting_items', $w['units']), 'days' => ArrivalsController::daysText($w['days'], $w['late']), 'late' => $w['late']];
            }
        }
        return $out;
    }

    /** @return array{rest_units: int, rest_owed: string} what an invoice still waits for, for its accept form (CW-1155, RR9) */
    private static function restOwedView(Context $ctx, int $id): array
    {
        $owed = \CW\Arrivals\ArrivalRest::owed($ctx->db, $id);
        return ['rest_units' => array_sum(array_column($owed, 'units')),
            'rest_owed' => implode(',', array_map(static fn (array $o): string => $o['line_no'] . ':' . $o['units'], $owed))];
    }

    /** POST to-match/recheck: works the listed invoices' matches out again with the tolerances now. */
    public function recheck(Context $ctx): HtmlResponse
    {
        $si = $ctx->supplierInvoices();
        $ids = array_map(static fn (array $r): int => (int) $r['id'], [...$si->toMatch('needs_review'), ...$si->toMatch('accepted')]);
        // CW-1155 (RR13): and the invoices the list shows because they still wait for the rest (within the tolerance).
        $ids = array_values(array_unique([...$ids, ...array_keys(self::restOnRows($ctx, array_keys($si->mayWaitForTheRest())))]));
        try {
            $changed = $si->recheck($ctx->caller(), $ids);
        } catch (CwException $e) {
            return $this->toMatch($ctx, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url(self::TO_MATCH, ['notice' => 'rechecked', 'changed' => $changed]));
    }

    /** GET not-invoiced: every posted delivery with units still to invoice, and "Book its invoice". */
    /**
     * GET from-erpnext (CW-917, docs/decisions.md EC14): the ERPNext purchase invoices CW copies. `show`: waiting (the default: those that
     * wait, and copies with a problem, oldest first), copied, reversed (cancelled in ERPNext), skipped (not copied); each row says why it
     * waits and opens its copy when there is one. The switch and the last run in one line on top. Look only: nothing is done here.
     */
    public function fromErpnext(Context $ctx): HtmlResponse
    {
        $copy = new ErpInvoiceCopy($ctx->db);
        $show = $ctx->req->param('show');
        $show = in_array($show, ['waiting', 'copied', 'reversed', 'skipped'], true) ? $show : 'waiting';
        $tone = ['waiting' => 'needs', 'copied' => 'done', 'reversed' => 'off', 'skipped' => 'off'];
        $rows = array_map(static function (array $r) use ($tone): array {
            $state = $r['state'] === 'copied' && $r['problem'] !== null ? 'waiting' : (string) $r['state'];
            $kind = (int) $r['is_return'] === 1 ? 'credit_note' : 'invoice';
            return ['name' => (string) $r['name'], 'supplier' => (string) ($r['cw_supplier'] ?? $r['supplier_name'] ?? $r['supplier']),
                'sub' => (int) $r['is_return'] === 1 ? Words::say('ERP_COPY', 'debit_note', (string) ($r['return_against'] ?? '')) : (string) ($r['bill_no'] ?? ''),
                'state' => (string) $r['state'], 'tone' => $tone[$state] ?? 'off', 'state_word' => Words::of('ERP_COPY_STATE', (string) $r['state']),
                'why' => $r['problem'] === null ? null : Words::of('ERP_COPY_WHY', (string) $r['problem']) . ($r['problem_line'] !== null
                    ? ' ' . Words::say('ERP_COPY', 'row', (int) $r['problem_line']) . '.' : '') . ($r['problem_detail'] !== null ? ' (' . (string) $r['problem_detail'] . ')' : ''),
                'date' => Html::day((string) ($r['bill_date'] ?? $r['posting_date'])),
                'total' => (string) $r['grand_total'],
                'copy' => $r['document_id'] === null || $r['number'] === null ? null : ['text' => Words::say('ERP_COPY', 'copy', (string) $r['number']),
                    'href' => SupplierInvoices::PATHS[$kind] . '/' . (int) $r['document_id']]];
        }, $copy->list($show));
        $last = $copy->lastRun();
        $sum = $last === null || $last['summary'] === null ? [] : (array) json_decode((string) $last['summary'], true);
        $runLine = match (true) {
            $last === null => Words::ERP_COPY['no_run'],
            $last['status'] === 'failed' => Words::say('ERP_COPY', 'last_failed', Html::when((string) $last['started_at'])),
            default => Words::say('ERP_COPY', 'last_run', Html::when((string) $last['started_at']), (int) ($sum['read'] ?? 0), (int) ($sum['counts']['copied'] ?? 0),
                (int) ($sum['counts']['waiting'] ?? 0)),
        };
        return $ctx->page('invoices_from_erpnext', [
            'rows' => $rows,
            'show' => $show,
            'counts' => $copy->counts(),
            'on' => $copy->settings()['on'],
            'runLine' => $runLine,
            'limit' => ErpInvoiceCopy::LIST_LIMIT,
        ], 200, ['title' => Words::SEGMENT['from_erpnext']]);
    }

    public function notInvoiced(Context $ctx, int $status = 200, ?CwException $error = null): HtmlResponse
    {
        $q = mb_substr(trim((string) $ctx->req->param('q')), 0, 100);
        $supplier = UiRequest::id($ctx->req->param('supplier'));
        $rows = $ctx->supplierInvoices()->notInvoiced($supplier, $q);
        $canPost = Documents::mayPost($ctx->me()->roles, 'SINV');
        $rows = array_map(static fn (array $r): array => $r + ['form_key' => $canPost ? FormOnce::newKey() : null, 'group' => 'waiting'], $rows);
        return $ctx->page('invoices_not_invoiced', [
            // One key a row: each "Book its invoice" is its own form (FormOnce: a double click books one invoice).
            'rows' => $rows,
            // The board (docs/decisions.md W9.8): one group, the deliveries waiting for their invoice.
            'groups' => Html::groups($rows, ['waiting' => ['needs', Words::INVOICES['group_not_invoiced']]]),
            'q' => $q,
            'supplier' => $supplier,
            'suppliers' => self::suppliers($ctx),
            'total' => array_sum(array_map(static fn (array $r): int => InvoiceMath::e2((string) $r['value_left']), $rows)),
            'limit' => SupplierInvoices::LIST_LIMIT,
            'canPost' => $canPost,
            'lookOnly' => $canPost ? null : Words::whoCan('doc.SINV.post'),
            'error' => $error === null ? null : self::plain($error),
            'errorCode' => $error?->errorCode,
        ], $status, ['title' => Words::SEGMENT['not_invoiced']]);
    }

    // ------------------------------------------------------------------------------------------
    // Creating
    // ------------------------------------------------------------------------------------------

    /** POST {base}: a new draft (FormOnce): the supplier, their number and date; a credit note may name the invoice it reduces. */
    public function create(Context $ctx, string $kind): HtmlResponse
    {
        $req = $ctx->req;
        $typed = ['supplier_id' => (string) ($req->field('supplier_id') ?? ''), 'invoice_number' => (string) ($req->field('invoice_number') ?? ''),
            'invoice_date' => (string) ($req->field('invoice_date') ?? ''), 'credits_id' => (string) ($req->field('credits_id') ?? '')];
        try {
            $supplier = UiRequest::id($typed['supplier_id']) ?? throw new CwException('supplier_required', Words::INVOICE_ERROR['supplier_required'], 422);
            $r = FormOnce::run($ctx, 'ui.invoice.create', ['kind' => $kind] + $typed, function (Db $db) use ($ctx, $kind, $supplier, $typed): OpResult {
                $header = ['invoice_number' => $typed['invoice_number'], 'invoice_date' => $typed['invoice_date']];
                if ($kind === 'credit_note') {
                    $header['credits_id'] = $typed['credits_id'];
                }
                $d = $ctx->supplierInvoices()->createDraft($ctx->caller(), $kind, $supplier, $header);
                return OpResult::of(303, ['result' => 'created', 'document_id' => $d->id,
                    'redirect' => Html::url(SupplierInvoices::PATHS[$kind] . '/' . $d->id, ['notice' => 'created'])]);
            });
        } catch (CwException $e) {
            return $this->index($ctx, $kind, $e->httpStatus, $e, $typed);
        }
        return FormOnce::redirect($r);
    }

    /** POST from-receipt: the quick way, the invoice of a posted delivery (FormOnce). */
    public function fromReceipt(Context $ctx): HtmlResponse
    {
        $grn = UiRequest::id($ctx->req->field('grn_id'));
        try {
            if ($grn === null) {
                throw new CwException('delivery_not_posted', Words::INVOICE_ERROR['delivery_not_posted'], 422);
            }
            $r = FormOnce::run($ctx, 'ui.invoice.from_receipt', ['grn_id' => $grn], function (Db $db) use ($ctx, $grn): OpResult {
                $x = $ctx->supplierInvoices()->createFromReceipt($ctx->caller(), $grn);
                $d = $x['document'];
                return OpResult::of(303, ['result' => 'created', 'document_id' => $d->id, 'redirect' => Html::url(SupplierInvoices::PATHS['invoice'] . '/' . $d->id,
                    ['notice' => $x['number_taken'] === null ? 'from_receipt' : 'number_taken', 'other' => $x['number_taken']])]);
            });
        } catch (CwException $e) {
            return $this->notInvoiced($ctx, $e->httpStatus, $e);
        }
        return FormOnce::redirect($r);
    }

    /** POST credit-notes/from-return: the credit note of one of our returns (FormOnce). */
    public function fromReturn(Context $ctx): HtmlResponse
    {
        $dn = UiRequest::id($ctx->req->field('dn_id'));
        try {
            if ($dn === null) {
                throw new CwException('return_not_posted', Words::INVOICE_ERROR['return_not_posted'], 422);
            }
            $r = FormOnce::run($ctx, 'ui.invoice.from_return', ['dn_id' => $dn], function (Db $db) use ($ctx, $dn): OpResult {
                $d = $ctx->supplierInvoices()->createFromReturn($ctx->caller(), $dn);
                return OpResult::of(303, ['result' => 'created', 'document_id' => $d->id,
                    'redirect' => Html::url(SupplierInvoices::PATHS['credit_note'] . '/' . $d->id, ['notice' => 'from_return'])]);
            });
        } catch (CwException $e) {
            return (new SupplierReturnsController())->page($ctx, $dn ?? 0, $e->httpStatus, $e);
        }
        return FormOnce::redirect($r);
    }

    // ------------------------------------------------------------------------------------------
    // One record
    // ------------------------------------------------------------------------------------------

    public function show(Context $ctx, string $kind): HtmlResponse
    {
        $n = $ctx->req->param('notice');
        $notice = null;
        if ($n !== null) {
            $notice = match (true) {
                $n === 'posted' || $n === 'reversed' => Words::say('INVOICE_NOTICE', $n, (string) ($ctx->req->param('number') ?? '')),
                $n === 'number_taken' => Words::say('INVOICE_NOTICE', 'number_taken', (string) ($ctx->req->param('other') ?? '')),
                isset(Words::INVOICE_NOTICE[$n]) => Words::INVOICE_NOTICE[$n],
                isset(Words::RECORD_NOTICE[$n]) => Words::RECORD_NOTICE[$n],
                default => null,
            };
        }
        return $this->page($ctx, $kind, $ctx->id(), 200, null, $notice);
    }

    /** POST {id}/details: the draft's number, date, totals, note (a credit note: the invoice it reduces, the return it answers). */
    public function details(Context $ctx, string $kind): HtmlResponse
    {
        $typed = [];
        foreach (['invoice_number', 'invoice_date', 'net_total', 'vat_total', 'gross_total', 'note', 'credits_id', 'debit_note_id'] as $f) {
            $v = $ctx->req->field($f);
            if ($v !== null && ($kind === 'credit_note' || !in_array($f, ['credits_id', 'debit_note_id'], true))) {
                $typed[$f] = $v;
            }
        }
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $typed): array {
            $si->saveHeader($ctx->caller(), $id, $version, $typed);
            return ['notice' => 'header'];
        }, ['header' => $typed]);
    }

    /** POST {id}/lines: every line as the table sent it (packs and pack price of a goods line, amount and words of a charge; "remove"). */
    public function lines(Context $ctx, string $kind): HtmlResponse
    {
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx): array {
            $si->saveLines($ctx->caller(), $id, $version, self::editedLines($ctx, $id));
            return ['notice' => 'lines'];
        });
    }

    public function addDelivery(Context $ctx, string $kind): HtmlResponse
    {
        $grn = UiRequest::id($ctx->req->field('grn_id'));
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $grn): array {
            $si->addReceipt($ctx->caller(), $id, $version, $grn ?? throw new CwException('delivery_not_posted', Words::INVOICE_ERROR['delivery_not_posted'], 422));
            return ['notice' => 'delivery_added'];
        });
    }

    public function addOrder(Context $ctx, string $kind): HtmlResponse
    {
        $po = UiRequest::id($ctx->req->field('po_id'));
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $po): array {
            $si->addOrder($ctx->caller(), $id, $version, $po ?? throw new CwException('order_not_posted', Words::INVOICE_ERROR['order_not_posted'], 422));
            return ['notice' => 'order_added'];
        });
    }

    /** POST {id}/add-item: an item by barcode, CW number or words (`choices` drawn on the page), or one chosen from the choices. */
    public function addItem(Context $ctx, string $kind): HtmlResponse
    {
        $req = $ctx->req;
        $typed = ['q' => (string) ($req->field('q') ?? ''), 'packs' => trim((string) ($req->field('packs') ?? '1')), 'price' => (string) ($req->field('price') ?? '')];
        $choice = UiRequest::id($req->field('sku_id'));
        $extra = [];
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $typed, $choice, &$extra): array {
            if (preg_match('/^[0-9]{1,7}$/D', $typed['packs']) !== 1 || (int) $typed['packs'] < 1) {
                throw new CwException('bad_line', Words::INVOICE_ERROR['bad_packs'], 422, ['field' => 'packs']);
            }
            $r = $si->addItem($ctx->caller(), $id, $version, $typed['q'], (int) $typed['packs'], trim($typed['price']) === '' ? null : $typed['price'], $choice);
            if ($r['status'] === 'choices') {
                $extra = ['choices' => $r['choices'], 'typedAdd' => $typed];
                return ['page' => true];
            }
            if ($r['status'] === 'not_found') {
                throw new CwException('not_found', 'nothing matches', 422, ['q' => mb_substr($typed['q'], 0, 60)]);
            }
            return ['notice' => 'item_added'];
        }, ['add' => $typed], $extra);
    }

    public function addCharge(Context $ctx, string $kind): HtmlResponse
    {
        $typed = ['kind' => (string) ($ctx->req->field('line_kind') ?? ''), 'amount' => (string) ($ctx->req->field('amount') ?? ''),
            'description' => (string) ($ctx->req->field('description') ?? '')];
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $typed): array {
            $si->addCharge($ctx->caller(), $id, $version, $typed['kind'], $typed['amount'], $typed['description']);
            return ['notice' => 'charge_added'];
        }, ['charge' => $typed]);
    }

    /** POST {id}/add-credit: a credit note credits units of one line of the invoice it reduces. */
    public function addCredit(Context $ctx, string $kind): HtmlResponse
    {
        $typed = ['line' => (string) ($ctx->req->field('line') ?? ''), 'units' => trim((string) ($ctx->req->field('units') ?? '')),
            'price' => (string) ($ctx->req->field('price') ?? '')];
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $typed): array {
            $line = UiRequest::id($typed['line']) ?? throw new CwException('credit_line_mismatch', Words::INVOICE_ERROR['credit_line_mismatch'], 422);
            if (preg_match('/^[0-9]{1,8}$/D', $typed['units']) !== 1) {
                throw new CwException('credit_more_than_invoiced', Words::INVOICE_ERROR['bad_units'], 422, ['field' => 'units']);
            }
            $si->addCredit($ctx->caller(), $id, $version, $line, (int) $typed['units'], trim($typed['price']) === '' ? null : $typed['price']);
            return ['notice' => 'credit_added'];
        }, ['credit' => $typed]);
    }

    /**
     * POST {id}/post: pack C's "Make it final" of a draft. A credit note's as before. A supplier invoice's asks first, as its editor does
     * (the Codex re-check of 33eb962; docs/decisions.md KG36, KG37): made final NOW only with `post_now_confirmed=1`; without it 422
     * confirm_final_now before anything is read or changed (a timed invoice keeps its time), its page drawn with the question open and any
     * posting time sent kept. No page sends an invoice here any more (its editor makes it final), so only a hand-made POST meets this.
     */
    public function post(Context $ctx, string $kind): HtmlResponse
    {
        $asks = $kind === 'invoice' && $ctx->req->field(InvoiceOnePage::CONFIRM) !== '1';
        $carry = $kind === 'invoice' ? InvoiceOnePage::postingCarried($ctx->req) : [];
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $asks): array {
            if ($asks && $ctx->documents()->get($id)->status === 'draft') { // one not a draft: submit() refuses it as before
                throw new CwException('confirm_final_now', Words::DOC_GRID['final_ask'], 422, ['field' => 'submit_date']);
            }
            // Pack J (PJ9): "book as received" books its receipt first (SupplierInvoices::submit).
            $d = $si->submit($ctx->caller(), $id, $version);
            return $d->status === 'awaiting_approval' ? ['notice' => 'submitted'] : ['notice' => 'posted', 'query' => ['number' => $d->number]];
        }, ['typed' => $carry]);
    }

    /**
     * Pack J (PJ6, PJ9): POST {id}/receiving: how the draft's goods come in, and the duty stamp per line for "book as received". It is the
     * invoice editor's own form sent here (its "Save" a button of that form with this formaction, its choices the form's: docs/decisions.md
     * KG37, the Codex re-checks of f4358b7 and 33eb962), so the posting date, time and clock typed come with it, script or not: half a time
     * (or one that is not one) is refused as the main button refuses it (422, under the fields, nothing saved); else they are carried to
     * the page after it, saved or refused, and never set by it. The rest of the editor's form is not read here.
     */
    public function receiving(Context $ctx, string $kind): HtmlResponse
    {
        $mode = (string) ($ctx->req->field('receive_mode') ?? '');
        $carry = $kind === 'invoice' ? InvoiceOnePage::postingCarried($ctx->req) : [];
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $mode, $carry, $kind): array {
            if ($kind === 'invoice') {
                self::postingTyped($ctx->req); // half a time, or one that is not one: refused before anything is saved
            }
            $stamps = [];
            foreach ($si->lines($id) as $l) {
                if ($l['kind'] === 'goods' && $l['grn_document_id'] === null) {
                    $v = $ctx->req->field('stamp_' . (int) $l['line_no']);
                    if ($v !== null) {
                        $stamps[(int) $l['line_no']] = (string) $v;
                    }
                }
            }
            $si->setReceiving($ctx->caller(), $id, $version, $mode, $stamps);
            return ['notice' => 'receiving_saved', 'query' => $carry];
        }, ['typed' => $carry]);
    }

    /**
     * CW-1152 (docs/decisions.md NI8): POST {id}/separate: the tick "This is a separate delivery" with its reason, for a draft invoice whose goods
     * would come in while deliveries of the same products wait for their invoice. Not ticked: refused (422), nothing saved.
     */
    public function separate(Context $ctx, string $kind): HtmlResponse
    {
        $ticked = $ctx->req->field('separate') === '1';
        $reason = (string) ($ctx->req->field('separate_reason') ?? '');
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $ticked, $reason): array {
            if (!$ticked) {
                throw new CwException('separate_not_ticked', Words::INVOICE_ERROR['separate_not_ticked'], 422, ['field' => 'separate']);
            }
            $si->setSeparateDelivery($ctx->caller(), $id, $version, $reason === '' ? 'x' : $reason); // an empty reason is refused, never "taken off" here
            return ['notice' => 'separate_saved'];
        });
    }

    /**
     * Pack J (PJ10): POST {id}/schedule: the time the draft is made final by itself (submit_at, UK time), or `clear` to take it off. A
     * time that comes twice (the hour the clocks go back; review finding 6, Codex 15 Oct) is not guessed: both are shown and the person
     * chooses (`submit_clock` BST or GMT; 422 ambiguous_submit_at until then); a time that does not happen is refused.
     */
    /**
     * The posting time typed in the invoice editor's own form (docs/decisions.md KG32, KG33: its main button with a time saves the draft and
     * sets the time in one request, as this route sets it): its date and its time, each its own field (`submit_date`, `submit_time`; an
     * older form's one `submit_at` is read when neither is sent). Null only when BOTH are empty (made final now); one without the other is
     * refused (422 partial_submit_at), as is a date or time that is not one, or a moment that does not happen (422 bad_submit_at); a time
     * that comes twice needs `submit_clock` (422 ambiguous_submit_at). The service refuses a time gone, as the caller does first.
     */
    public static function postingMoment(UiRequest $req): ?\DateTimeImmutable
    {
        $typed = self::postingTyped($req);
        if ($typed === null) {
            return null;
        }
        $moments = UkTime::moments($typed);
        if ($moments === []) {
            throw new CwException('bad_submit_at', Words::ARRIVAL_ERROR['bad_submit_at'], 422, ['field' => 'submit_at']);
        }
        $clock = (string) ($req->field('submit_clock') ?? '');
        if (count($moments) > 1 && !isset($moments[$clock])) {
            throw new CwException('ambiguous_submit_at', Words::ARRIVAL_ERROR['ambiguous_submit_at'], 422, ['field' => 'submit_clock']);
        }
        return count($moments) > 1 ? $moments[$clock] : reset($moments);
    }

    /** The posting date and time sent, as one UK `Y-m-d\TH:i` (null: none, both empty); 422 partial / bad as postingMoment() says. */
    public static function postingTyped(UiRequest $req): ?string
    {
        $date = $req->field('submit_date');
        $time = $req->field('submit_time');
        if ($date === null && $time === null) {
            $at = trim((string) ($req->field('submit_at') ?? ''));
            return $at === '' ? null : $at;
        }
        $date = trim((string) $date);
        $time = trim((string) $time);
        if ($date === '' && $time === '') {
            return null;
        }
        if ($date === '' || $time === '') {
            throw new CwException('partial_submit_at', Words::ARRIVAL_ERROR['partial_submit_at'], 422, ['field' => 'submit_date']);
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $d) !== 1 || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])
            || preg_match('/^([01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $time) !== 1) {
            throw new CwException('bad_submit_at', Words::ARRIVAL_ERROR['bad_submit_at'], 422, ['field' => 'submit_date']);
        }
        return $date . 'T' . substr($time, 0, 5);
    }

    public function schedule(Context $ctx, string $kind): HtmlResponse
    {
        $clear = $ctx->req->field('clear') === '1';
        $typed = trim((string) ($ctx->req->field('submit_at') ?? ''));
        $clock = (string) ($ctx->req->field('submit_clock') ?? '');
        $moments = UkTime::moments($typed);
        $twice = count($moments) > 1 ? ['clock' => ['typed' => $typed, 'time' => substr($typed, 11, 5)]] : [];
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $clear, $moments, $clock): array {
            if ($clear) {
                $si->schedule($ctx->caller(), $id, $version, null);
                return ['notice' => 'untimed'];
            }
            if ($moments === []) {
                throw new CwException('bad_submit_at', Words::ARRIVAL_ERROR['bad_submit_at'], 400, ['field' => 'submit_at']);
            }
            if (count($moments) > 1 && !isset($moments[$clock])) {
                throw new CwException('ambiguous_submit_at', Words::ARRIVAL_ERROR['ambiguous_submit_at'], 422, ['field' => 'submit_clock']);
            }
            $si->schedule($ctx->caller(), $id, $version, count($moments) > 1 ? $moments[$clock] : reset($moments));
            return ['notice' => 'timed'];
        }, $twice);
    }

    public function cancel(Context $ctx, string $kind): HtmlResponse
    {
        $why = (string) ($ctx->req->field('reason') ?? '');
        return $this->act($ctx, $kind, static function (SupplierInvoices $si, int $id, int $version) use ($ctx, $why): array {
            $si->cancel($ctx->caller(), $id, $version, $why);
            return ['notice' => 'cancelled'];
        }, ['stop' => $why]);
    }

    /** POST {id}/reverse: cancels a posted invoice or credit note by its reversal; the person lands on the reversal. */
    public function reverse(Context $ctx, string $kind): HtmlResponse
    {
        $id = $ctx->id();
        $code = (string) ($ctx->req->field('reason_code') ?? '');
        $note = $ctx->req->field('note');
        if (!$this->belongs($ctx, $kind, $id)) {
            return $this->notFound($ctx, $kind);
        }
        try {
            $rev = $ctx->supplierInvoices()->reverse($ctx->caller(), $id, $code, $note === null || trim($note) === '' ? null : $note);
        } catch (CwException $e) {
            return $this->page($ctx, $kind, $id, $e->httpStatus, $e, null, ['typedCancel' => ['code' => $code, 'note' => (string) $note]]);
        }
        return HtmlResponse::redirect(Html::url(SupplierInvoices::PATHS[$kind] . '/' . $rev->id, ['notice' => 'reversed', 'number' => $rev->number]));
    }

    public function withdraw(Context $ctx, string $kind): HtmlResponse
    {
        $id = $ctx->id();
        if (!$this->belongs($ctx, $kind, $id)) {
            return $this->notFound($ctx, $kind);
        }
        try {
            $ctx->supplierInvoices()->withdraw($ctx->caller(), $id);
        } catch (CwException $e) {
            return $this->page($ctx, $kind, $id, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url(SupplierInvoices::PATHS[$kind] . '/' . $id, ['notice' => 'withdrawn']));
    }

    /** POST {id}/files: the supplier's paper or other evidence (multipart; FileStore). */
    public function files(Context $ctx, string $kind): HtmlResponse
    {
        $id = $ctx->id();
        if (!$this->belongs($ctx, $kind, $id)) {
            return $this->notFound($ctx, $kind);
        }
        try {
            $file = self::upload($ctx);
            $r = $ctx->supplierInvoices()->attach($ctx->caller(), $id, $file['path'], $file['name'], (string) ($ctx->req->field('role') ?? ''));
        } catch (CwException $e) {
            return $this->page($ctx, $kind, $id, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url(SupplierInvoices::PATHS[$kind] . '/' . $id, ['notice' => $r['attached'] ? 'file' : 'file_again']) . '#files');
    }

    /** POST invoices/{id}/accept: a person accepts the differences of an invoice that needs review (invoices.accept). */
    public function accept(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $note = (string) ($ctx->req->field('note') ?? '');
        if (!$this->belongs($ctx, 'invoice', $id)) {
            return $this->notFound($ctx, 'invoice');
        }
        try {
            $seen = $ctx->req->field('rest_owed'); // CW-1155 (RR9): the lines still waited for the form showed ("line:units", ...)
            $ctx->supplierInvoices()->accept($ctx->caller(), $id, $note, (string) ($ctx->req->field('match_fingerprint') ?? ''),
                // a form without it (drawn before CW-1155, or made by hand) showed nothing waited for: '' (refused while something is)
                is_string($seen) && preg_match('/^([0-9]{1,9}:[0-9]{1,9}(,[0-9]{1,9}:[0-9]{1,9})*)?$/D', $seen) === 1 ? $seen : '');
        } catch (CwException $e) {
            return $this->page($ctx, 'invoice', $id, $e->httpStatus, $e, null, ['typedAccept' => $note]);
        }
        return HtmlResponse::redirect(Html::url(SupplierInvoices::PATHS['invoice'] . '/' . $id, ['notice' => 'accepted']) . '#match');
    }

    /**
     * A record's page, also after a refused form (the error in words, what was typed kept: $extra header, add, charge, credit, stop,
     * typedCancel, typedAccept, choices).
     *
     * @param array<string, mixed> $extra
     */
    public function page(Context $ctx, string $kind, int $id, int $status, ?CwException $error, ?string $notice = null, array $extra = []): HtmlResponse
    {
        $si = $ctx->supplierInvoices();
        $rec = $si->record($id);
        if ($rec === null || $rec['kind'] !== $kind) {
            return $this->notFound($ctx, $kind);
        }
        $me = $ctx->me();
        $doc = Document::fromRow($rec);
        $type = $ctx->documents()->typeInfo($doc->docType);
        $canPost = Documents::mayPost($me->roles, $doc->docType);
        // Anyone allowed to post its type changes a draft, not only the person who started it (docs/decisions.md DA1).
        $editable = $doc->status === 'draft' && $canPost;
        if ($editable && $kind === 'invoice') {
            // The supplier invoice on one page (docs/decisions.md PV3): a draft is the same page as a new invoice; what a
            // refused form of another route typed comes back in it.
            $typed = ($extra['typed'] ?? []) + ($extra['header'] ?? []) + ($extra['add'] ?? []);
            return (new InvoiceOnePage())->editPage($ctx, $id, $status, $error, $notice, ['typed' => $typed] + $extra);
        }
        $lines = $si->lines($id);
        $tasks = DocumentsController::tasks($ctx->db, $id);
        $open = null;
        foreach ($tasks as $t) {
            if ($t['state'] === 'open') {
                $open = $t;
            }
        }
        $k = Words::INVOICE_KIND[$kind];
        $supplier = (int) $rec['supplier_id'];
        $isInvoice = $kind === 'invoice';
        $original = !$doc->isReversal();
        $match = $isInvoice && $original && in_array($doc->status, ['draft', 'awaiting_approval', 'posted'], true) && $lines !== [] ? $si->matchOf($id) : null;
        if ($match !== null) {
            $match['lines_off'] = (int) ($match['lines_off'] ?? 0);
        }
        $sum = 0;
        foreach ($lines as $l) {
            $sum += $l['amount'] === null ? 0 : InvoiceMath::e2((string) $l['amount']);
        }
        $reversedBy = $rec['reversed_by_id'] === null ? null : ['id' => (int) $rec['reversed_by_id'], 'number' => $rec['reversed_by_number'],
            'status' => (string) $rec['reversed_by_status']];
        $ruleWaits = $doc->status === 'draft' && ($type['approval_rule'] !== 'none' || (int) ($type['size_approval'] ?? 0) === 1);
        $creditLines = [];
        if (!$isInvoice && $editable && $rec['credits_document_id'] !== null) {
            foreach ($si->lines((int) $rec['credits_document_id']) as $l) {
                if ($l['kind'] === 'goods') {
                    $left = (int) $l['qty'] - $si->creditedUnits((int) $rec['credits_document_id'], (int) $l['line_no'], $id);
                    $creditLines[] = ['line_no' => $l['line_no'], 'label' => Words::say('INVOICES', 'credit_line_choice', (int) $l['line_no'], (string) ($l['name'] ?? ''),
                        max(0, $left)), 'left' => $left];
                }
            }
        }
        // CW-917 (EC7): a copy of an ERPNext invoice is changed, credited and cancelled in ERPNext: here it is read, its differences accepted
        // and files added only.
        $erpCopy = ($rec['origin'] ?? 'cw') === 'erpnext';
        $canAcceptNow = $isInvoice && $doc->status === 'posted' && $original && $rec['match_state'] === 'needs_review' && $me->can('invoices.accept');
        $canCreditNow = $isInvoice && $doc->status === 'posted' && $original && Documents::mayPost($me->roles, 'SCN') && !$erpCopy;
        $canWithdrawNow = $doc->status === 'awaiting_approval' && $doc->submittedBy === $me->id && $original;
        $canReverseNow = $doc->status === 'posted' && $original && $reversedBy === null && $canPost && !$erpCopy;
        $has = ['accept' => $canAcceptNow && $match !== null, 'withdraw' => $canWithdrawNow, 'credit' => $canCreditNow, 'file' => $canPost && $doc->status !== 'cancelled',
            'reverse' => $canReverseNow];
        $main = match (true) { $has['accept'] => 'accept', $has['withdraw'] => 'withdraw', $has['credit'] => 'credit', $has['file'] => 'file', default => null };
        return $ctx->page('supplier_invoice', [
            'kind' => $kind,
            // The saved paper's action bar (PV19): the next step in the accent, the others under More (si_action).
            'mainAction' => $main,
            'moreActions' => array_values(array_filter(array_keys($has), static fn (string $a): bool => $has[$a] && $a !== $main)),
            // The final returns (debit notes) that claim against this invoice, each in words with its credit (the 6.3 browser test).
            'claims' => $kind === 'invoice' && !$doc->isReversal()
                ? array_map(static fn (array $c): array => $c + ['text' => self::claimText($c)], $ctx->supplierInvoices()->claimsOn([$doc->id])[$doc->id] ?? []) : [],
            // What the record is: an invoice or a credit note, a draft or final, or the cancellation of one.
            'introKey' => self::introKey($doc->isReversal(), $kind, $doc->status),
            // CW-917 (EC14): the badge of a copy of an ERPNext invoice (or of its cancellation), and its ERPNext number.
            'erpCopy' => $erpCopy ? ['badge' => Words::ERP_COPY[$isInvoice ? 'badge' : 'badge_credit'], 'help' => Words::ERP_COPY['badge_help'],
                'name' => self::erpName($ctx, $doc->isReversal() ? (int) $doc->reversesId : $doc->id)] : null,
            'k' => $k,
            'base' => SupplierInvoices::PATHS[$kind],
            'doc' => $doc,
            'rec' => $rec,
            'title' => Words::docTitle($doc->docType, $doc->number, (string) ($rec['supplier_name'] ?? ''), $original ? null : (string) ($rec['reverses_number'] ?? '#' . $doc->reversesId)),
            'facts' => self::facts($rec, $doc, $kind),
            // The saved document's head and totals (PV: the shared pieces doc_party and doc_totals).
            'party' => self::party($ctx, $rec) + ['big' => $isInvoice && $doc->status === 'posted' && $original && $rec['owed_e2'] !== null
                ? ['label' => Words::DOC['balance'], 'value' => Html::money(InvoiceMath::fromE2((int) $rec['owed_e2'])),
                    'note' => $rec['credit_notes'] === [] ? Words::DOC['no_credits'] : null] : null],
            'docFacts' => self::docFacts($rec, $doc, $kind, $lines),
            'totalRows' => self::totalRows($rec, $doc, $kind, $sum),
            // The approved design (PV19): what differs first, the three ways side by side, from the match as it stands.
            'diff' => $match !== null && $doc->status === 'posted' && (int) $match['lines_off'] > 0 ? self::diffPanel($ctx, $lines, $match) : null,
            'lines' => array_map(static fn (array $l): array => $l + ['kind_word' => Words::of('INVOICE_LINE', (string) $l['kind']),
                'packs_text' => $l['kind'] === 'goods' ? ReceivingController::packsText((int) $l['packs'], (string) ($l['purchase_unit'] ?? 'each'), (int) $l['units_per_pack']) : null,
                'match' => $match['lines'][(int) $l['line_no']] ?? null], $lines),
            'sum' => $sum,
            'stock' => \CW\Ui\DocGrid::stock($ctx->db, array_column($lines, 'sku_id')), // each line's item's current stock (KG34), one query
            'match' => $match === null ? null : self::matchView($match, $doc->status === 'posted')
                + ($isInvoice && $doc->status === 'posted' ? self::restOwedView($ctx, $id) : ['rest_units' => 0, 'rest_owed' => '']), // CW-1155 (RR9)
            'storedMatch' => $isInvoice && $doc->status === 'posted' && $original ? (string) $rec['match_state'] : null,
            'problems' => $editable ? $si->problems($id) : [],
            'editable' => $editable,
            'version' => $doc->version,
            'form' => self::form($rec, $extra['header'] ?? null),
            'deliveries' => $editable && $isInvoice ? array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'label' => Words::say('INVOICES', 'delivery_choice',
                (string) $r['number'], Html::day((string) $r['doc_date']), (int) $r['units_left'])], $si->notInvoiced($supplier)) : [],
            'orders' => $editable && $isInvoice ? $si->orderChoices($supplier) : [],
            'invoiceChoices' => $editable && !$isInvoice ? $si->invoiceChoices($supplier) : [],
            'returnChoices' => $editable && !$isInvoice ? $ctx->db->all("SELECT d.id, d.number FROM supplier_return r JOIN document d ON d.id = r.document_id AND d.status = 'posted' "
                . 'WHERE r.supplier_id = ? ORDER BY d.id DESC LIMIT 50', [$supplier]) : [],
            'creditLines' => $creditLines,
            'chargeKinds' => array_intersect_key(Words::INVOICE_LINE, array_flip(SupplierInvoices::CHARGE_KINDS)),
            'decide' => DocumentsController::decideBox($ctx, $doc, $tasks, $type, $rec['gross_total'] === null ? null : (string) $rec['gross_total']),
            'waiting' => $open !== null,
            'history' => DocumentsController::history($tasks),
            'changes' => DocumentsController::changes($ctx->db, $id),
            'canWithdraw' => $doc->status === 'awaiting_approval' && $doc->submittedBy === $me->id && $original,
            'reverse' => $doc->status === 'posted' && $original && $reversedBy === null && $canPost && !$erpCopy
                ? ['reasons' => $ctx->db->all("SELECT code, label, needs_note FROM reason_code WHERE FIND_IN_SET('reversal', applies_to) > 0 AND system_only = 0 "
                    . "AND is_active = 1 AND code NOT IN ('po_amended', 'supplier_cannot_supply', 'not_needed') ORDER BY sort_order, code")] : null,
            'reversedBy' => $reversedBy,
            'ruleWaits' => $ruleWaits,
            'arrival' => ArrivalsController::invoiceBox($ctx, $rec, $doc, $editable, $lines), // pack J (PJ6, PJ9, PJ10)
            'clockChoice' => $extra['clock'] ?? null, // pack J, review finding 6: a time typed that comes twice
            'canAccept' => $isInvoice && $doc->status === 'posted' && $original && $rec['match_state'] === 'needs_review' && $me->can('invoices.accept'),
            'canCredit' => $isInvoice && $doc->status === 'posted' && $original && Documents::mayPost($me->roles, 'SCN') && !$erpCopy,
            'creditKey' => FormOnce::newKey(),
            'events' => $doc->isPosted() || $doc->isReversal() ? $si->valueEvents($id) : [],
            'files' => array_map(static fn (array $f): array => $f + ['what' => Words::INVOICE_FILE[(string) $f['role']] ?? Words::of('RECEIPT_FILE', (string) $f['role'])],
                ReceivingController::fileRows($ctx->db->all('SELECT f.id, f.original_name, f.mime, f.size_bytes, df.role, df.attached_at FROM document_file df '
                . 'JOIN stored_file f ON f.id = df.file_id WHERE df.document_id = ? ORDER BY df.attached_at, f.id', [$id]))),
            'fileRoles' => array_intersect_key(Words::INVOICE_FILE, SupplierInvoices::FILE_ROLES),
            'canFile' => $canPost && $doc->status !== 'cancelled',
            'maxMb' => intdiv(UiRequest::MAX_UPLOAD_BYTES, 1_048_576),
            'choices' => $extra['choices'] ?? null,
            'typedAdd' => $extra['typedAdd'] ?? $extra['add'] ?? ['q' => '', 'packs' => '1', 'price' => ''],
            'typedCharge' => $extra['charge'] ?? ['kind' => 'freight', 'amount' => '', 'description' => ''],
            'typedCredit' => $extra['credit'] ?? ['line' => '', 'units' => '', 'price' => ''],
            'typedCancel' => $extra['typedCancel'] ?? ['code' => '', 'note' => ''],
            'typedStop' => (string) ($extra['stop'] ?? ''),
            'typedAccept' => (string) ($extra['typedAccept'] ?? ''),
            'lookOnly' => $canPost ? null : Words::whoCan('doc.' . $doc->docType . '.post'),
            // Someone's save after this page was drawn: who and when (DA3).
            'error' => $error === null ? null : ($error->errorCode === 'version_conflict' ? DocumentsController::conflictText($ctx, $id, self::plain($error)) : self::plain($error)),
            'errorCode' => $error?->errorCode,
            'problemsOfError' => $error !== null && is_array($error->detail['problems'] ?? null) ? array_map(static fn (array $p): string => self::problemText($p),
                $error->detail['problems']) : [],
        ], $status, ['title' => Words::docTitle($doc->docType, $doc->number), 'notice' => $notice]);
    }

    /** The ERPNext name of the invoice a copy was made from (CW-917), or null. */
    private static function erpName(Context $ctx, int $documentId): ?string
    {
        // Its current copy, or the copy of it the job cancelled last (an invoice changed in ERPNext and copied again, EC7).
        $v = $ctx->db->value("SELECT name FROM erp_pi WHERE document_id = ? OR reversal_document_id = (SELECT r.id FROM document r WHERE r.reverses_id = ? AND r.status = 'posted' "
            . 'LIMIT 1) ORDER BY document_id = ? DESC LIMIT 1', [$documentId, $documentId, $documentId]);
        return $v === null ? null : (string) $v;
    }

    /** A refusal in words, by its code (INVOICE_ERROR; the stock records' and the document base's), filled in from its detail. */
    public static function plain(CwException $e): string
    {
        $d = $e->detail;
        if ($e->errorCode === 'bad_field' && in_array($d['field'] ?? null, ['invoice_date', 'due_date'], true)) {
            return Words::INVOICE_ERROR['bad_date']; // a date that is not one (the Codex review of 6418b15, finding 8)
        }
        return match ($e->errorCode) {
            'duplicate_invoice' => Words::say('INVOICE_ERROR', 'duplicate_invoice', (string) ($d['key'] ?? ''), (string) ($d['other_label'] ?? '')),
            'not_found' => Words::say('STOCK_ERROR', 'not_found', (string) ($d['q'] ?? '')),
            'below_zero' => Words::say('STOCK_ERROR', 'below_zero', (int) ($d['line'] ?? 0), (string) ($d['sku_code'] ?? ''), (int) ($d['have'] ?? 0), (int) ($d['wanted'] ?? 0)),
            'credit_more_than_invoiced' => isset($d['left']) ? Words::say('INVOICE_ERROR', 'credit_left', (int) $d['left']) : self::problemText(['code' => $e->errorCode,
                'message' => $e->getMessage()] + (isset($d['line']) ? ['line' => (int) $d['line']] : [])),
            'note_required' => Words::INVOICE_ERROR['accept_note'],
            'scan_pending', 'not_final', 'form_again', 'confirm_final_now' => $e->getMessage(), // made in words (the invoice on one page, PV; form_again: PV32; KG36)
            default => isset(Words::INVOICE_ERROR[$e->errorCode]) && is_int($d['line'] ?? null)
                ? Words::say('INVOICE_ERROR', 'on_line', (int) $d['line'], Words::INVOICE_ERROR[$e->errorCode])
                : (Words::INVOICE_ERROR[$e->errorCode] ?? Words::ARRIVAL_ERROR[$e->errorCode] ?? Words::STOCK_ERROR[$e->errorCode] ?? Words::RECEIPT_ERROR[$e->errorCode]
                    ?? Words::error($e->errorCode, $e->getMessage())),
        };
    }

    /** One problem of a posting in words (its code's, naming its line), else the service's own sentence. @param array<string, mixed> $p */
    public static function problemText(array $p): string
    {
        $w = Words::INVOICE_ERROR[(string) ($p['code'] ?? '')] ?? Words::ARRIVAL_ERROR[(string) ($p['code'] ?? '')] ?? null;
        if ($w === null) {
            return (string) ($p['message'] ?? '');
        }
        return is_int($p['line'] ?? null) ? Words::say('INVOICE_ERROR', 'on_line', (int) $p['line'], $w) : $w;
    }

    // ------------------------------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------------------------------

    /**
     * Runs one change of a draft (the form's version first), then lands back on the record with a notice; a refusal shows the page
     * with the error and what was typed.
     *
     * @param \Closure(SupplierInvoices, int, int): array{notice?: string, query?: array<string, mixed>, page?: bool} $fn
     * @param array<string, mixed> $typed
     * @param array<string, mixed> $extra
     */
    private function act(Context $ctx, string $kind, \Closure $fn, array $typed = [], array &$extra = []): HtmlResponse
    {
        $id = $ctx->id();
        if (!$this->belongs($ctx, $kind, $id)) {
            return $this->notFound($ctx, $kind);
        }
        $version = UiRequest::id($ctx->req->field('version'));
        if ($version === null) {
            return $ctx->error(400, 'bad_version', 'this form has no version: reload the page');
        }
        try {
            $r = $fn($ctx->supplierInvoices(), $id, $version);
        } catch (CwException $e) {
            return $this->page($ctx, $kind, $id, $e->httpStatus, $e, null, $typed);
        }
        if (($r['page'] ?? false) === true) {
            return $this->page($ctx, $kind, $id, 200, null, null, $extra);
        }
        return HtmlResponse::redirect(Html::url(SupplierInvoices::PATHS[$kind] . '/' . $id, ['notice' => $r['notice'] ?? null] + ($r['query'] ?? [])));
    }

    private function belongs(Context $ctx, string $kind, int $id): bool
    {
        return $ctx->supplierInvoices()->kindOfDocument($id) === $kind;
    }

    private function notFound(Context $ctx, string $kind): HtmlResponse
    {
        return $ctx->error(404, 'not_found', 'there is no such record', [SupplierInvoices::PATHS[$kind], Words::INVOICE_KIND[$kind]['tab']]);
    }

    /** @return array{name: string, path: string} the uploaded file (400/413 in words otherwise) */
    public static function upload(Context $ctx): array
    {
        $file = $ctx->req->file('file');
        if ($file === null) {
            throw new CwException('no_file', Words::RECEIPT_ERROR['no_file'], 400, ['field' => 'file']);
        }
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > UiRequest::MAX_UPLOAD_BYTES) {
            throw new CwException('too_large', Words::say('RECEIPT_ERROR', 'too_large', intdiv(UiRequest::MAX_UPLOAD_BYTES, 1_048_576)), 413);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || $file['path'] === '') {
            throw new CwException('upload_failed', Words::RECEIPT_ERROR['upload_failed'], 400);
        }
        return ['name' => (string) $file['name'], 'path' => (string) $file['path']];
    }

    /** @return list<array{id: int, label: string}> the suppliers an invoice or a return may name (active, or switched off since) */
    public static function suppliers(Context $ctx): array
    {
        return array_map(static fn (array $s): array => ['id' => (int) $s['id'], 'label' => (string) $s['name'] . ' (' . (string) $s['code'] . ')'],
            $ctx->db->all("SELECT id, code, name FROM supplier WHERE status IN ('active', 'inactive') ORDER BY name, id"));
    }

    /** The board's groups (PV18), in their order, with their tone: needs a look, draft (and waiting for an OK), final, cancelled. */
    public const BOARD = ['look' => 'needs', 'draft' => 'waiting', 'final' => 'done', 'cancelled' => 'off'];

    /**
     * @param list<array<string, mixed>> $rows listRow() rows
     * @return list<array{key: string, tone: string, name: string, rows: list<array<string, mixed>>}>
     */
    public static function boardGroups(array $rows, string $kind = 'invoice'): array
    {
        $by = [];
        foreach ($rows as $r) {
            $by[$r['group']][] = $r;
        }
        $out = [];
        foreach (self::BOARD as $key => $tone) {
            if (isset($by[$key])) {
                // The invoices' groups are named as the approved PurchaseInvoices.dc.html names them (RD-B2: needs a look, to match, matched); a
                // credit note is never matched: its groups keep draft and final.
                $out[] = ['key' => $key, 'tone' => $tone, 'name' => Words::INVOICES[($kind === 'invoice' && isset(Words::INVOICES['group_' . $key . '_inv']) ? 'group_' . $key . '_inv' : 'group_' . $key)],
                    'rows' => $by[$key]];
            }
        }
        return $out;
    }

    /**
     * `show` (the board's one Show menu, PV18): open (the default), all, cancelled; an old `cancelled=1` link is "all" until a choice is made in
     * the menu, which always sends its own value (the Codex review of 9ce3515, L5; PV26).
     *
     * @return array{q: string, state: ?string, supplier: ?int, match: ?string, cancelled: bool, show: string}
     */
    private static function filters(UiRequest $req): array
    {
        $state = $req->param('state');
        $match = $req->param('match');
        $show = $req->param('show');
        return [
            'show' => in_array($show, ['open', 'all', 'cancelled'], true) ? $show : ($req->param('cancelled') === '1' ? 'all' : 'open'),
            'q' => mb_substr(trim((string) $req->param('q')), 0, 100),
            'state' => $state !== null && in_array($state, SupplierInvoices::STATES, true) ? $state : null,
            'supplier' => UiRequest::id($req->param('supplier')),
            'match' => $match !== null && in_array($match, InvoiceMath::STATES, true) ? $match : null,
            'cancelled' => $req->param('cancelled') === '1',
        ];
    }

    /**
     * @param array<string, mixed> $r SupplierInvoices::list() row
     * @return array<string, mixed>
     */
    public static function listRow(string $kind, array $r, int $creditedE2 = 0, ?array $refs = null, string $today = ''): array
    {
        $status = (string) $r['status'];
        $reversal = $r['reverses_id'] !== null;
        // CW-1153 (VB7): a shop's own bill (its goods all that shop's own items) is never owed by us: no balance, never late.
        $own = ($r['item_owner'] ?? null) !== null ? Words::say('INVOICES', 'own_bill', (string) ($r['item_owner_name'] ?? '')) : null;
        $owedE2 = $own === null && $kind === 'invoice' && !$reversal && $status === 'posted' && $r['gross_total'] !== null
            ? InvoiceMath::e2((string) $r['gross_total']) - $creditedE2 : null;
        $owed = $owedE2 === null ? null : Html::money(InvoiceMath::fromE2($owedE2));
        $look = !$reversal && $status === 'posted' && $r['match_state'] === 'needs_review';
        // The board (PV18): its group, the status cell's words and colour, the match as a soft tag, a due date passed with money owed.
        $group = match (true) {
            $reversal || in_array($status, ['cancelled', 'reversed'], true) => 'cancelled',
            $look => 'look',
            $status === 'posted' => 'final',
            default => 'draft',
        };
        $off = (int) ($r['match_lines_off'] ?? 0);
        $tag = match (true) {
            $kind !== 'invoice' || $group === 'cancelled' => null,
            $status !== 'posted' => ['tone' => '', 'text' => Words::INVOICES['tag_unchecked']],
            $r['match_state'] === 'needs_review' => ['tone' => 'needs', 'text' => Words::say('INVOICES', $off === 1 ? 'tag_diff_one' : 'tag_diff_many', max(1, $off))],
            $r['match_state'] === 'accepted' => ['tone' => 'done', 'text' => Words::INVOICES['tag_accepted']],
            $r['match_state'] === null => null,
            default => ['tone' => 'done', 'text' => Words::INVOICES['tag_matches']],
        };
        $ref = $refs === null ? null : ($refs['po'] ?? $refs['grn']);
        $due = ($r['due_date'] ?? null) === null || $reversal ? null : (string) $r['due_date'];
        $erpCopy = ($r['origin'] ?? 'cw') === 'erpnext';
        // A due date passed with money owed: red, and how late. Never on a copy of an ERPNext invoice (CW-918, owner 6 Nov 2026): suppliers
        // are paid outside ERPNext and outside CW for now, so ERPNext's due date says nothing about what is still to pay.
        $late = !$erpCopy && $due !== null && $today !== '' && $due < $today && $owedE2 !== null && $owedE2 > 0;
        return [
            // CW-917 (EC14): a copy of an ERPNext invoice says so, and that its stock was booked already.
            'erp' => $erpCopy ? Words::ERP_COPY[$kind === 'invoice' ? 'badge' : 'badge_credit'] : null,
            'group' => $group,
            'cell_tone' => $look ? 'needs' : ($reversal ? 'off' : Words::tone('DOC_STATUS', $status)),
            'cell_word' => $look ? Words::INVOICES['needs_look'] : ($reversal ? Words::INVOICES['reversal'] : Words::of('DOC_STATUS', $status)),
            'tag' => $tag,
            'title' => $r['external_ref'] !== null && $r['external_ref'] !== '' ? (string) $r['external_ref'] : ($r['number'] ?? Words::INVOICES['no_number_yet']),
            'refs' => implode(' · ', array_values(array_filter([$ref, $r['external_ref'] !== null && $r['external_ref'] !== '' ? $r['number'] : null,
                $reversal ? Words::say('STOCK_OPS', 'cancels', (string) ($r['reverses_number'] ?? '')) : null], static fn (?string $v): bool => $v !== null && $v !== ''))),
            'late' => $late,
            // How late, as PI_List says it beside the due date (DC21): whole days from the due date to today (UK).
            'late_line' => !$late || $due === null ? null
                : self::daysLate((int) round((strtotime(substr($today, 0, 10) . ' 00:00:00 UTC') - strtotime(substr($due, 0, 10) . ' 00:00:00 UTC')) / 86400)),
            'href' => SupplierInvoices::PATHS[$kind] . '/' . (int) $r['id'],
            'number' => $r['number'] === null ? Words::STOCK_OPS['no_number'] : (string) $r['number'],
            'sub' => $reversal ? Words::say('STOCK_OPS', 'cancels', (string) ($r['reverses_number'] ?? '')) : (string) ($r['external_ref'] ?? ''),
            'supplier' => (string) ($r['supplier_name'] ?? ''),
            'date' => $r['doc_date'] === null ? '' : Html::day((string) $r['doc_date']),
            'gross' => $reversal ? null : $r['gross_total'],
            'credits' => $r['credits_number'],
            'status' => $status,
            'tone' => $reversal ? 'off' : Words::tone('DOC_STATUS', $status),
            'state_word' => $reversal ? Words::INVOICES['reversal'] : Words::of('DOC_STATUS', $status),
            'match' => $r['match_state'],
            'made_by' => (string) ($r['created_by_name'] ?? ''),
            'due' => ($r['due_date'] ?? null) === null || $reversal ? '' : Html::day((string) $r['due_date']),
            'balance' => $owed,
            // What is still owed, under the total only when a credit note took some off (RD-B2: the old Balance column; CW does not know payments).
            'owed_line' => $own ?? ($owed !== null && $owedE2 !== InvoiceMath::e2((string) $r['gross_total']) ? Words::say('INVOICES', 'owed_line', $owed) : null),
            'own' => $own,
        ];
    }

    /**
     * The header facts of a record's page.
     *
     * @param array<string, mixed> $rec SupplierInvoices::record()
     * @return list<array{label: string, value: string, href?: string}>
     */
    private static function facts(array $rec, Document $doc, string $kind): array
    {
        $by = static fn (?string $at, ?string $who): ?string => $at === null ? null : Words::say('STOCK_OPS', 'by', Html::when($at), (string) ($who ?? Words::RECORD['by_cw']));
        $money = static fn (mixed $v): ?string => $v === null ? null : Html::money((string) $v);
        $rows = [
            [Words::INVOICES['supplier'], (string) ($rec['supplier_name'] ?? '')],
            [Words::INVOICE_KIND[$kind]['number'], $doc->externalRef],
            [Words::INVOICE_KIND[$kind]['date'], $doc->docDate === null ? null : Html::day($doc->docDate)],
            [Words::INVOICES['net'], $money($rec['net_total'])],
            [Words::INVOICES['vat'], $money($rec['vat_total'])],
            [Words::INVOICE_KIND[$kind]['gross'], $money($rec['gross_total'])],
            [Words::INVOICES['credits'], $kind === 'credit_note' ? ($rec['credits_number'] === null ? Words::INVOICES['on_account'] : (string) $rec['credits_number']) : null],
            [Words::INVOICES['debit_note'], $kind === 'credit_note' && $rec['debit_note_number'] !== null ? (string) $rec['debit_note_number'] : null],
            [Words::INVOICES['credited'], $kind === 'invoice' && $rec['credited_e2'] > 0 ? Html::money(InvoiceMath::fromE2((int) $rec['credited_e2'])) : null],
            [Words::INVOICES['owed'], $kind === 'invoice' && $rec['owed_e2'] !== null && $doc->status === 'posted' ? Html::money(InvoiceMath::fromE2((int) $rec['owed_e2'])) : null],
            // CW-1153 (VB7): whose bill it is when it is a shop's own
            [Words::INVOICES['own_bill_label'], ($rec['item_owner'] ?? null) !== null ? Words::say('INVOICES', 'own_bill', (string) ($rec['item_owner_name'] ?? '')) : null],
            [Words::STOCK_OPS['note_short'], $doc->note],
            [Words::STOCK_OPS['made'], $by($doc->createdAt, $rec['created_by_name'] === null ? null : (string) $rec['created_by_name'])],
            [Words::STOCK_OPS['asked'], $by($doc->submittedAt, $rec['submitted_by_name'] === null ? null : (string) $rec['submitted_by_name'])],
            [Words::INVOICES['posted'], $by($doc->postedAt, $rec['posted_by_name'] === null ? null : (string) $rec['posted_by_name'])],
            [Words::STOCK_OPS['stopped_at'], $doc->cancelledAt === null ? null : $by($doc->cancelledAt, $rec['cancelled_by_name'] === null ? null : (string) $rec['cancelled_by_name'])
                . ': ' . (string) $doc->cancelReason],
        ];
        $out = [];
        foreach ($rows as [$label, $value]) {
            if ($value !== null && $value !== '') {
                $out[] = ['label' => $label, 'value' => $value];
            }
        }
        return $out;
    }

    /**
     * The supplier's block of a saved invoice or credit note (PV, doc_party): its name and page, its address and e-mail.
     *
     * @param array<string, mixed> $rec SupplierInvoices::record()
     * @return array{label: string, name: string, href: string, lines: list<string>}
     */
    private static function party(Context $ctx, array $rec): array
    {
        $s = $ctx->db->one('SELECT address_line1, address_line2, city, postcode, email, phone FROM supplier WHERE id = ?', [(int) $rec['supplier_id']]) ?? [];
        $place = trim(implode(' ', array_filter([(string) ($s['city'] ?? ''), (string) ($s['postcode'] ?? '')], static fn (string $v): bool => $v !== '')));
        return ['label' => Words::DOC['party'], 'name' => (string) ($rec['supplier_name'] ?? ''), 'href' => '/ui/purchasing/suppliers/' . (int) $rec['supplier_id'],
            'lines' => array_values(array_filter([(string) ($s['address_line1'] ?? ''), (string) ($s['address_line2'] ?? ''), $place, (string) ($s['email'] ?? ''),
                (string) ($s['phone'] ?? '')], static fn (string $v): bool => trim($v) !== ''))];
    }

    /**
     * A saved invoice's or credit note's facts beside the supplier's block (PV): its numbers and dates, the records it names (links), who
     * made it and when; the money is in the totals block.
     *
     * @param array<string, mixed> $rec
     * @return list<array{label: string, value: string, href?: string}>
     */
    private static function docFacts(array $rec, Document $doc, string $kind, array $lines = []): array
    {
        // The order(s) and delivery(ies) it is for (PV19), each a link.
        $for = [];
        foreach ($lines as $l) {
            if (($l['po_number'] ?? null) !== null) {
                $for['po:' . $l['po_document_id']] = ['text' => (string) $l['po_number'], 'href' => '/ui/purchasing/orders/' . (int) $l['po_document_id']];
            }
            if (($l['grn_number'] ?? null) !== null) {
                $for['grn:' . $l['grn_document_id']] = ['text' => (string) $l['grn_number'], 'href' => '/ui/receiving/' . (int) $l['grn_document_id']];
            }
        }
        $by = static fn (?string $at, ?string $who): ?string => $at === null ? null : Words::say('STOCK_OPS', 'by', Html::when($at), (string) ($who ?? Words::RECORD['by_cw']));
        $base = SupplierInvoices::PATHS[$kind];
        $rows = [
            ['label' => Words::INVOICE_KIND[$kind]['number'], 'value' => $doc->externalRef],
            ['label' => Words::INVOICE_KIND[$kind]['date'], 'value' => $doc->docDate === null ? null : Html::day($doc->docDate)],
            ['label' => Words::PI_ONE['due'], 'value' => $kind === 'invoice' && ($rec['due_date'] ?? null) !== null ? Html::day((string) $rec['due_date']) : null],
            ['label' => Words::DOC['for'], 'value' => $for === [] ? null : implode(' · ', array_column($for, 'text')), 'links' => $for === [] ? null : array_values($for)],
            ['label' => Words::INVOICES['credits'], 'value' => $kind === 'credit_note' ? ($rec['credits_number'] === null ? Words::INVOICES['on_account'] : (string) $rec['credits_number']) : null,
                'href' => $kind === 'credit_note' && $rec['credits_document_id'] !== null ? '/ui/purchasing/invoices/' . (int) $rec['credits_document_id'] : null],
            ['label' => Words::INVOICES['debit_note'], 'value' => $kind === 'credit_note' && $rec['debit_note_number'] !== null ? (string) $rec['debit_note_number'] : null,
                'href' => $kind === 'credit_note' && $rec['debit_note_document_id'] !== null ? '/ui/purchasing/returns/' . (int) $rec['debit_note_document_id'] : null],
            // CW-1153 (VB7; the final review, Fable M5): whose bill it is, on the final bill's own page (an owner is given when it is made final)
            ['label' => Words::INVOICES['own_bill_label'], 'value' => ($rec['item_owner'] ?? null) !== null
                ? Words::say('INVOICES', 'own_bill', (string) ($rec['item_owner_name'] ?? '')) : null],
            ['label' => Words::RECORD['cancels'], 'value' => $doc->isReversal() ? (string) ($rec['reverses_number'] ?? '') : null,
                'href' => $doc->isReversal() ? $base . '/' . (int) $doc->reversesId : null],
            ['label' => Words::STOCK_OPS['cancelled_by'], 'value' => $rec['reversed_by_id'] === null ? null : (string) ($rec['reversed_by_number'] ?? Words::STOCK_OPS['cancel_waiting']),
                'href' => $rec['reversed_by_id'] === null ? null : $base . '/' . (int) $rec['reversed_by_id']],
            ['label' => Words::STOCK_OPS['made'], 'value' => $by($doc->createdAt, $rec['created_by_name'] === null ? null : (string) $rec['created_by_name'])],
            ['label' => Words::STOCK_OPS['asked'], 'value' => $by($doc->submittedAt, $rec['submitted_by_name'] === null ? null : (string) $rec['submitted_by_name'])],
            ['label' => Words::INVOICES['posted'], 'value' => $by($doc->postedAt, $rec['posted_by_name'] === null ? null : (string) $rec['posted_by_name'])],
            ['label' => Words::STOCK_OPS['stopped_at'], 'value' => $doc->cancelledAt === null ? null : $by($doc->cancelledAt, $rec['cancelled_by_name'] === null ? null
                : (string) $rec['cancelled_by_name']) . ': ' . (string) $doc->cancelReason],
        ];
        return array_values(array_map(static fn (array $r): array => array_filter($r, static fn (mixed $v): bool => $v !== null),
            array_filter($rows, static fn (array $r): bool => $r['value'] !== null && $r['value'] !== '')));
    }

    /**
     * The differences panel of an invoice whose match is off (PV19, the approved design), from the match as it stands (no new rule; PV24):
     * per goods line the units ordered (the order line the match priced from), received (the accepted units of the delivery line the match
     * used, an arriving invoice's receipt too; what it leaves for this invoice when that differs), invoiced (net of the posted credit notes,
     * the credited ones said), the reference price a unit and the invoice's, and the money charged over; the cells the match finds different
     * are marked (`diff`). One read besides the match (PV25).
     *
     * @param list<array<string, mixed>> $lines SupplierInvoices::lines()
     * @param array<string, mixed> $match InvoiceMatch::compute()
     * @return array{title: string, total: string, rows: list<array<string, mixed>>}
     */
    private static function diffPanel(Context $ctx, array $lines, array $match): array
    {
        // Every figure is the match's (the Codex review of 9ce3515, M1 and M4; PV24, PV25): the units billed net of the posted credit notes,
        // what the delivery received (the receipt that took an arriving invoice in, too) and what it leaves for this invoice, the
        // reference price and where it is from. Only the ordered units are read here: one read of the order lines the match priced from.
        $keys = [];
        foreach ($match['lines'] as $m) {
            if (($m['po_key'] ?? null) !== null) {
                $keys[(string) $m['po_key']] = true;
            }
        }
        $ordered = [];
        $pos = array_values(array_unique(array_map(static fn (string $k): int => (int) strstr($k, ':', true), array_keys($keys))));
        foreach (array_chunk($pos, 500) as $chunk) {
            foreach ($ctx->db->all('SELECT document_id, line_no, qty FROM document_line WHERE document_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $ordered[$r['document_id'] . ':' . $r['line_no']] = (int) $r['qty'];
            }
        }
        $unit = static fn (?string $v): ?string => $v === null ? null : Html::money(rtrim(rtrim($v, '0'), '.'));
        $rows = [];
        foreach ($lines as $l) {
            if ($l['kind'] !== 'goods') {
                continue;
            }
            $m = $match['lines'][(int) $l['line_no']] ?? [];
            $why = (array) ($m['why'] ?? []);
            $available = ($m['available'] ?? null) === null ? null : (int) $m['available'];
            $restIn = (int) ($m['rest_accepted'] ?? 0); // CW-1155 (RR13): what the receipts of the rest brought of it into stock
            [$received, $receivedNote] = match (true) {
                (bool) ($m['reversed'] ?? false) => [null, Words::DOC['delivery_cancelled']],
                ($m['accepted'] ?? null) !== null => [(int) $m['accepted'] + $restIn, $available !== null && $available !== (int) $m['accepted'] + $restIn
                    ? Words::say('DOC', 'left_to_bill', max(0, $available)) : null],
                $restIn > 0 => [$restIn, $available !== null && $available !== $restIn ? Words::say('DOC', 'left_to_bill', max(0, $available)) : null],
                (bool) ($m['arriving'] ?? false) => [null, Words::DOC['arriving']],
                $available === 0 => [0, null], // received without it: nothing came (PJ8)
                default => [null, null],
            };
            $credited = (int) ($m['credited_units'] ?? 0);
            $diff = (int) ($m['diff_e2'] ?? 0);
            $poKey = ($m['po_key'] ?? null) === null ? null : (string) $m['po_key'];
            $rows[] = ['name' => (string) ($l['name'] ?? ''), 'code' => (string) ($l['code'] ?? ''),
                'ordered' => $poKey === null ? null : ($ordered[$poKey] ?? null), 'received' => $received, 'received_note' => $receivedNote,
                'invoiced' => (int) ($m['units'] ?? $l['qty']), 'invoiced_note' => $credited > 0 ? Words::say('DOC', 'credited_units', $credited) : null,
                'ref' => ($m['ref_unit_e6'] ?? null) === null ? null : $unit(\CW\PurchaseOrders\PoMath::fromE6((int) $m['ref_unit_e6'])),
                'ref_delivery' => ($m['ref_from'] ?? null) === 'delivery', 'price' => $unit($l['unit_cost'] === null ? null : (string) $l['unit_cost']),
                'diff' => $diff === 0 ? null : Html::money(InvoiceMath::fromE2($diff)),
                'qty_off' => array_intersect($why, ['qty_over', 'no_delivery', 'delivery_reversed']) !== [], 'price_off' => array_intersect($why, ['price_over', 'price_under']) !== []];
        }
        $off = (int) $match['lines_off'];
        return ['title' => $off === 1 ? Words::DOC['diff_one'] : Words::say('DOC', 'diff_many', $off),
            'total' => Words::say('DOC', 'diff_total', Html::money(InvoiceMath::fromE2((int) $match['difference_e2']))), 'rows' => $rows];
    }

    /**
     * A saved invoice's or credit note's totals (PV, doc_totals): the lines' sub total, the total without VAT and the VAT as the paper says
     * them, the total; an invoice's credit notes and what is still owed once it is final.
     *
     * @param array<string, mixed> $rec
     * @return list<array{label: string, value: string, grand?: bool}>
     */
    private static function totalRows(array $rec, Document $doc, string $kind, int $sumE2): array
    {
        $money = static fn (mixed $v): string => Html::money((string) $v);
        $rows = [['label' => Words::DOC['sub_total'], 'value' => Html::money(InvoiceMath::fromE2($sumE2))]];
        if ($rec['net_total'] !== null && InvoiceMath::e2((string) $rec['net_total']) !== $sumE2) {
            $rows[] = ['label' => Words::PI_ONE['paper_net'], 'value' => $money($rec['net_total'])];
        }
        if ($rec['vat_total'] !== null) {
            $rows[] = ['label' => Words::INVOICES['vat'], 'value' => $money($rec['vat_total'])];
        }
        $rows[] = ['label' => Words::INVOICE_KIND[$kind]['gross'], 'value' => $rec['gross_total'] === null ? Html::money(InvoiceMath::fromE2($sumE2)) : $money($rec['gross_total']),
            'grand' => true];
        if ($kind === 'invoice' && (int) $rec['credited_e2'] > 0) {
            $rows[] = ['label' => Words::INVOICES['credited'], 'value' => Html::money(InvoiceMath::fromE2((int) $rec['credited_e2']))];
        }
        if ($kind === 'invoice' && $doc->status === 'posted' && $rec['owed_e2'] !== null) {
            $rows[] = ['label' => Words::DOC['balance'], 'value' => Html::money(InvoiceMath::fromE2((int) $rec['owed_e2']))];
        }
        return $rows;
    }

    /**
     * The details form's values: what a refused form sent, else the record's.
     *
     * @param array<string, mixed> $rec
     * @param array<string, mixed>|null $typed
     * @return array<string, string>
     */
    private static function form(array $rec, ?array $typed): array
    {
        $v = static function (string $field, mixed $fromRec) use ($typed): string {
            if ($typed !== null && array_key_exists($field, $typed)) {
                return (string) $typed[$field];
            }
            return $fromRec === null ? '' : (string) $fromRec;
        };
        return ['invoice_number' => $v('invoice_number', $rec['external_ref']), 'invoice_date' => $v('invoice_date', $rec['doc_date']),
            // The total to pay is typed only to check it (net + VAT): never filled in, so a changed VAT is not refused by an old total.
            'net_total' => $v('net_total', $rec['net_total']), 'vat_total' => $v('vat_total', $rec['vat_total']), 'gross_total' => $v('gross_total', null),
            'note' => $v('note', $rec['note']), 'credits_id' => $v('credits_id', $rec['credits_document_id']), 'debit_note_id' => $v('debit_note_id', $rec['debit_note_document_id'])];
    }

    /**
     * The match as the page shows it: the state's words and every goods line's figures in words.
     *
     * @param array<string, mixed> $m InvoiceMatch::compute()
     * @return array<string, mixed>
     */
    public static function matchView(array $m, bool $posted): array
    {
        $lines = [];
        foreach ($m['lines'] as $no => $l) {
            if ($l['kind'] !== 'goods') {
                continue;
            }
            $lines[$no] = [
                'state' => (string) $l['state'],
                'state_word' => Words::of('MATCH_LINE', (string) $l['state']),
                'tone' => Words::tone('MATCH_LINE', (string) $l['state']),
                'billed' => Words::say('INVOICES', 'billed', (int) $l['units'], Html::money(InvoiceMath::fromE2((int) $l['amount_e2']))),
                'there' => $l['available'] === null ? Words::INVOICES['nothing_there'] : Words::say('INVOICES', 'there', max(0, (int) $l['available'])),
                'ref' => $l['ref_unit_e6'] === null ? Words::INVOICES['no_ref'] : Words::say('INVOICES', $l['ref_from'] === 'order' ? 'ref_order' : 'ref_delivery',
                    Html::money(rtrim(rtrim(\CW\PurchaseOrders\PoMath::fromE6((int) $l['ref_unit_e6']), '0'), '.'))),
                'why' => implode(' ', array_map(static fn (string $w): string => Words::of('MATCH_WHY', $w), $l['why'])),
                'diff' => (int) $l['diff_e2'] === 0 ? '' : Html::money(InvoiceMath::fromE2((int) $l['diff_e2'])),
                // PC19: with the price not checked, the difference from the order (else the delivery) as information.
                'info' => ($l['price_note'] ?? null) === null ? null : Words::say('INVOICES', 'price_info_' . ($l['price_note'] === 'price_over' ? 'more' : 'less')
                    . ($l['ref_from'] === 'order' ? '' : '_delivery'), Html::money(InvoiceMath::fromE2(abs((int) $l['price_e2'])))),
                'credited' => (int) ($l['credited_units'] ?? 0) > 0 ? Words::say('INVOICES', 'credited_units', (int) $l['credited_units']) : null,
            ];
        }
        return ['state' => $m['state'], 'word' => Words::of('MATCH_STATE', (string) $m['state']), 'tone' => Words::tone('MATCH_STATE', (string) $m['state']),
            'lines' => $lines, 'off' => (int) $m['lines_off'], 'difference' => Html::money(InvoiceMath::fromE2((int) $m['difference_e2'])),
            'total_diff' => (int) $m['total_diff_e2'] === 0 ? null : Html::money(InvoiceMath::fromE2((int) $m['total_diff_e2'])), 'posted' => $posted,
            'fingerprint' => \CW\Invoices\InvoiceMatch::fingerprint($m)];
    }

    /** The tolerances in force, in one sentence (the "To match" page). */
    private static function rulesText(Context $ctx): string
    {
        $r = (new \CW\Invoices\InvoiceMatch($ctx->db))->typedRules();
        if ($r['check_price'] === '0') {
            // PC19: prices are not checked: the invoice's price is the right price.
            return Words::INVOICES['rules_no_price'] . ' ' . Words::say('INVOICES', 'rules_now_units', Html::dec($r['qty_pct']), Html::money($r['total_per_line']));
        }
        return Words::say('INVOICES', 'rules_now', Html::dec($r['price_pct']), Html::money($r['price_gbp']), Html::dec($r['qty_pct']), Html::money($r['total_per_line']));
    }

    /**
     * The lines of a draft with the table's edits applied: per stored line `p_<n>` (packs), `pp_<n>` (pack price), `a_<n>` (amount),
     * `d_<n>` (words) and `x_<n>` (remove), without the row $remove (the one page's remove button, PV). The table must hold the stored lines
     * (`line_count`): a draft changed meanwhile is refused. $nos: the number of each stored line kept, in order (the lines' grid points a
     * refusal at its row, docs/decisions.md KG4).
     *
     * @param list<int> $nos
     * @return list<array<string, mixed>>
     */
    public static function editedLines(Context $ctx, int $id, ?int $remove = null, array &$nos = []): array
    {
        $nos = [];
        $req = $ctx->req;
        $current = $ctx->db->all('SELECT dl.line_no, dl.sku_id, dl.amount, dl.description, sl.* FROM document_line dl JOIN sinv_line sl ON sl.document_id = dl.document_id '
            . 'AND sl.line_no = dl.line_no WHERE dl.document_id = ? ORDER BY dl.line_no', [$id]);
        if ((string) count($current) !== (string) ($req->field('line_count') ?? '')) {
            throw new CwException('version_conflict', 'the lines changed since this page was drawn', 409);
        }
        $out = [];
        $int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;
        foreach ($current as $l) {
            $n = (int) $l['line_no'];
            if ($req->field('x_' . $n) === '1' || $n === $remove) {
                continue; // its remove box, or the row's own remove (the invoice on one page, PV): not read
            }
            if ($l['kind'] === 'goods') {
                $packs = trim((string) ($req->field('p_' . $n) ?? (string) $l['packs']));
                if (preg_match('/^[0-9]{1,7}$/D', $packs) !== 1 || (int) $packs < 1) {
                    throw new CwException('bad_line', Words::INVOICE_ERROR['bad_packs'], 422, ['line' => $n, 'row' => 'line:' . $n]);
                }
                $out[] = ['kind' => 'goods', 'sku_id' => (int) $l['sku_id'], 'packs' => (int) $packs, 'units_per_pack' => (int) $l['units_per_pack'],
                    'pack_price' => trim((string) ($req->field('pp_' . $n) ?? (string) $l['pack_price'])), 'description' => $l['description'],
                    'grn_document_id' => $int($l['grn_document_id']), 'grn_line_no' => $int($l['grn_line_no']), 'po_document_id' => $int($l['po_document_id']),
                    'po_line_no' => $int($l['po_line_no']), 'credit_of_line_no' => $int($l['credit_of_line_no']), 'supplier_code' => $l['supplier_code'],
                    'purchase_unit' => $l['purchase_unit'], 'entry' => $l['entry']];
            } else {
                $out[] = ['kind' => (string) $l['kind'], 'amount' => trim((string) ($req->field('a_' . $n) ?? InvoiceMath::fromE2(InvoiceMath::e2((string) $l['amount'])))),
                    'description' => $req->field('d_' . $n) ?? $l['description'], 'entry' => $l['entry']];
            }
            $nos[] = $n;
        }
        return $out;
    }

    /** "1 day late", "12 days late" (PI_List's due cell, docs/decisions.md DC21). */
    public static function daysLate(int $days): string
    {
        return $days === 1 ? Words::INVOICES['late_one'] : Words::say('INVOICES', 'late_many', max(1, $days));
    }
}
