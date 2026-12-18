<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\CwException;
use CW\Db;
use CW\Documents\Document;
use CW\Documents\Documents;
use CW\Documents\DraftChanges;
use CW\OpResult;
use CW\Output\CsvWriter;
use CW\PurchaseOrders\PoLinesFile;
use CW\PurchaseOrders\PoMath;
use CW\Receiving\GoodsReceipts;
use CW\Receiving\Incidents;
use CW\Receiving\ReceiptMath;
use CW\Receiving\ReceiptPlan;
use CW\Receiving\SellingModes;
use CW\Suppliers\SupplierItems;
use CW\Ui\Context;
use CW\Ui\DocGrid;
use CW\Ui\FormOnce;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\ReceiptWords;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * The receiving screens (IM6 Receive (+ invoice), Phase I-3; docs/decisions.md I141; Goods in on ONE page since 29 Oct 2026, GV1-GV10):
 * the Goods in board (Arriving orders with "Receive", Being checked, Ready to book in, Booked in today; Show; one search) with the "new
 * delivery" drawer; a delivery not booked in yet on ONE page for everyone who receives goods (onePage(): its details, the scan box, the
 * lines with their check and duty stamp, the problem panel on the row, the prices fold for the buying desk, photos and papers, "Book in";
 * one form, lines()); "receive all as ordered" from the PO, the supplier-sheet import, the files; the read-only page of a delivery booked
 * in (what was booked where, the incidents, the review and reversal) and of a draft for someone who only looks; the bench list.
 *
 * receiving.view looks; doc.GRN.post (goods_in, purchasing_desk, purchasing_manager) acts, checked again by CW\Receiving\GoodsReceipts:
 * a draft's header and lines are anyone's who receives goods, not only its keyer's (saveDraft, docs/decisions.md DA1); so is the check
 * (bench()), a draft's supplier invoice (setInvoice) and booking it in (post()); reviewers decide on the delivery's page (the forms post to /ui/documents/reviews/{task}/...,
 * which come back here). The "new delivery" form and each Arriving "Receive" carry a FormOnce key; every other form the version it was drawn
 * with, and the one page the stamps of what it shows (a save drawn before someone else's is saved while what it changes was not changed
 * meanwhile, else drawn again with what was typed: GV4). The one page sends `version`, `page`, `line_count` and `lines_editable` first and
 * shows as many lines as max_input_vars carries (pageSize()), a page at a time beyond that (GV7).
 *
 * Plain words (U85-U90): every word of these pages comes from Ui\Words (GI, GI_STATE, GI_CHECK, GI_DUTY, RECEIVING, RECEIPT, BENCH,
 * RECEIPT_NOTICE, RECEIPT_ERROR, ...); the services' refusals are said again by error code (plain()), and the goods-in plan's problems and
 * warnings by Ui\ReceiptWords. The services' own messages are unchanged.
 */
final class ReceivingController
{
    /** The notices named in a redirect (their words: Words::RECEIPT_NOTICE). */
    public const NOTICES = Words::RECEIPT_NOTICE;
    /** The old links' state filter (Home's cards): a delivery's state, or "checked at the bench, not booked in yet", or "refused at the bench". */
    public const STATE_FILTERS = ['draft', 'checked', 'refused', 'posted', 'reversed', 'cancelled'];
    /** The board's Show menu (docs/decisions.md GV1): today and open (''), every delivery, the cancelled ones. */
    public const SHOWS = ['', 'all', 'cancelled'];
    /** Where a delivery is on the board (Words::GI_STATE), and the board's groups in their order with their colours. */
    public const BOARD_STATES = ['todo', 'checking', 'refused', 'ready', 'posted', 'reversed', 'cancelled'];
    public const BOARD = ['arriving' => 'info', 'checking' => 'review', 'ready' => 'needs', 'today' => 'done', 'booked' => 'done', 'cancelled' => 'off'];
    public const LIST_LIMIT = 300;
    /** A duty line's stamp answer (Words::GI_DUTY): the kind of stamp on the pack, on the pack without its kind (older checks), or none. */
    public const DUTY_ANSWERS = ['digital', 'transitional', 'yes', 'none'];
    /**
     * The one page's fields outside its line rows (docs/decisions.md GV7): csrf, version, page, line_count, lines_editable, from, page_count,
     * stamp, bench_was, inv_was, header_present, the 9 header fields, paperwork_ok, bench_note, arrived_now, q, packs, price, action, fine, next,
     * add_si / add_sku, file_role, form_key, new_lines, prices_ok and gi_script (CW-1237): 36, with room to spare (a file field, the papers' or a
     * line's photo, is not one of max_input_vars).
     */
    public const ONE_FIXED_FIELDS = 40;
    /**
     * "All fine" pressed (`fine=<n>`, the button without the script) or marked (`b_<n>_fine`, the script's) on a refused form: drawn back as
     * the answers it stands for (answers()), so the page drawn again keeps that check.
     *
     * @param array<string, mixed> $typed
     * @return array<string, mixed>
     */
    private static function withFine(array $typed, UiRequest $req): array
    {
        $nos = [];
        $fine = UiRequest::id($req->field('fine'));
        if ($fine !== null) {
            $nos[] = $fine;
        }
        foreach ($req->fieldsMatching('/^b_[1-9][0-9]{0,4}_fine$/') as $name => $v) {
            if ($v === '1') {
                $nos[] = (int) substr($name, 2, -5);
            }
        }
        foreach (array_unique($nos) as $no) {
            if (isset($typed["b_{$no}_present"])) {
                $typed = array_replace($typed, ["b_{$no}_ok" => '1', "b_{$no}_short" => '0', "b_{$no}_over" => '0', "b_{$no}_damaged" => '0', "b_{$no}_wrong" => '0']
                    + (array_key_exists("b_{$no}_duty", $typed) ? ["b_{$no}_unstamped" => '0', "b_{$no}_action" => '', "b_{$no}_evidence" => ''] : []));
            }
        }
        unset($typed['fine']);
        return $typed;
    }

    /**
     * What a form refused as changed meanwhile draws back (stale(), lines()): the line checks ("All fine" included), the paperwork and the bench
     * note, the new lines typed in the grid (they name their item: KG6), never a keyer's field (the details, each line's packs, price, order
     * line, selling mode, note), "they arrived now" (it was ticked against the arrival drawn then) nor the stamp and version of the page,
     * and no check of a line whose product or quantity changed, nor any when lines were added or removed. Returns them and those lines.
     *
     * @param array<string, mixed> $typed
     * @return array{0: array<string, mixed>, 1: list<int>, 2: bool} what is drawn back, the lines whose checks are not, whether lines were added
     *   or removed (then no check is drawn back)
     */
    private static function checksOnly(array $typed, UiRequest $req, GoodsReceipts $svc, int $id, int $count): array
    {
        $typed = self::withFine($typed, $req);
        $identity = $svc->benchStamps($id)['identity'];
        $moved = [];
        foreach ($req->fieldsMatching('/^b_[1-9][0-9]{0,4}_present$/') as $name => $drawn) {
            $no = (int) substr($name, 2, -8);
            if (($identity[$no] ?? '') !== (string) $drawn) {
                $moved[] = $no;
            }
        }
        sort($moved);
        $sameLines = count($svc->lines($id)) === $count;
        $kept = array_filter($typed, static function ($k) use ($moved, $sameLines): bool {
            $k = (string) $k;
            // "They arrived now" goes with the arrival it was ticked against (the Codex review, round 4): never drawn back over another arrival.
            if (str_starts_with($k, 'line_') || in_array($k, self::KEYER_HEADER_FIELDS, true) || $k === 'stamp' || $k === 'version' || $k === 'arrived_now') {
                return false;
            }
            if (str_starts_with($k, 'b_') && !$sameLines) {
                return false;
            }
            return preg_match('/^b_([0-9]+)_/', $k, $m) !== 1 || !in_array((int) $m[1], $moved, true);
        }, ARRAY_FILTER_USE_KEY);
        return [$kept, $sameLines ? $moved : [], !$sameLines];
    }

    /**
     * The lines a refused form typed checks on that the delivery no longer has (removed meanwhile): a line's answers sent back other than as
     * its row drew them, or "All fine" pressed on it (withFine() first). The page drawn again cannot show them (lostChecks: onePage()).
     *
     * @param array<string, mixed> $typed
     * @param array<int, array<string, mixed>> $lines the delivery's lines now, by line number
     * @return list<int>
     */
    private static function lostChecks(array $typed, array $lines): array
    {
        $lost = [];
        foreach (array_keys($typed) as $k) {
            if (preg_match('/^b_([1-9][0-9]{0,4})_present$/D', (string) $k, $m) !== 1 || isset($lines[(int) $m[1]])) {
                continue;
            }
            $no = (int) $m[1];
            [, $fp] = array_pad(explode('.', (string) ($typed["b_{$no}_was"] ?? ''), 2), 2, '');
            if (!hash_equals(self::answersFp(self::answersFrom($typed, $no, array_key_exists("b_{$no}_duty", $typed))), $fp)) {
                $lost[] = $no;
            }
        }
        sort($lost);
        return $lost;
    }

    /** The delivery's details on the one page that are the keyer's part (saveDraft), drawn back after a refusal from what was typed. */
    private const KEYER_HEADER_FIELDS = ['header_present', 'invoice_number', 'invoice_date', 'delivery_note', 'received_at', 'paper_sheet', 'backdate_reason', 'note',
        'supplier_id', 'po_id'];

    /** A line's fields of its keyer: packs, items a pack, price, the items a pack its price is for (CW-1237, GIP1), order line, selling mode, note. */
    public const ONE_DESK_FIELDS = 7;
    /** A line's check fields: present, was, checked, fine, duty, code, short, over, over right, damaged, wrong, no stamp, what to do, proof. */
    public const ONE_BENCH_FIELDS = 14;

    /** Lines on one page of the delivery (all of them while they fit max_input_vars, I73): with its keyer's fields ($desk) or the check only. */
    public static function pageSize(bool $desk): int
    {
        return max(1, intdiv(UiRequest::maxInputVars() - 1 - self::ONE_FIXED_FIELDS, self::ONE_BENCH_FIELDS + ($desk ? self::ONE_DESK_FIELDS : 0)));
    }

    /** Whether the one page carries $n lines with their keyer's fields at once (else it shows them a page at a time). */
    public static function editorFits(int $n): bool
    {
        return $n <= self::pageSize(true);
    }

    /** The most lines one page shows with their keyer's fields (the truncation refusal says it). */
    public static function editorMaxLines(): int
    {
        return self::pageSize(true);
    }

    // ------------------------------------------------------------------------------------------
    // The list
    // ------------------------------------------------------------------------------------------

    /**
     * The Goods in board (the owner's approved design of 29 Oct 2026, GI_List; docs/decisions.md GV1): one search (a scanned delivery note,
     * the supplier, the order, the number, the invoice), one Show menu (today and open, all, cancelled) and "+ New delivery" (the drawer
     * #new) in the toolbar; then the groups, each a coloured heading with its count over a white card with its colour on the left edge:
     * Arriving (the open orders that still expect goods and have no delivery being checked, each with "Receive"), Being checked (not started,
     * part checked, paperwork not right), Ready to book in (checked at the bench), Booked in today (or Booked in, under Show "all"), and
     * Cancelled only under Show. The old links' state and supplier filters (Home's cards) still narrow it.
     */
    public function index(Context $ctx, int $status = 200, ?string $error = null): HtmlResponse
    {
        $f = self::filters($ctx->req);
        $me = $ctx->me();
        $canPost = Documents::mayPost($me->roles, 'GRN');
        $typedPo = UiRequest::id($ctx->req->param('po'));
        if ($typedPo !== null && $canPost) {
            // An older link to the board's start form with an order chosen (the order's "Receive the goods" before GV13).
            return HtmlResponse::redirect(Html::url('/ui/receiving/new', ['po' => $typedPo]));
        }
        $rows = array_map(self::screenRow(...), $this->rows($ctx, $f));
        $arriving = $f['show'] === 'cancelled' || $f['state'] !== null ? [] : $this->arriving($ctx, $f, $canPost);
        return $ctx->page('receipts', [
            'rows' => $rows,
            'groups' => self::boardGroups($rows, $arriving, $f['show']),
            'arrivingCount' => count($arriving),
            'filters' => $f,
            'filtered' => $f['state'] !== null || $f['supplier'] !== null || $f['q'] !== '' || $f['show'] !== '',
            'limit' => self::LIST_LIMIT,
            'error' => $error,
            'canPost' => $canPost,
            'canSeeOrders' => $me->can('purchasing.view'),
            'lookOnly' => $canPost ? null : Words::whoCan('doc.GRN.post'),
        ], $status, ['title' => Words::MENU['receiving'], 'active' => 'receiving', 'notice' => self::NOTICES[$ctx->req->param('notice') ?? ''] ?? null]);
    }

    /**
     * One delivery of the board as the screen shows it: its name (the number once booked in, else "Delivery 12"), the order (or "no order")
     * and the invoice under it, where it is on the board (BOARD_STATES) and that state's words and colour, the bench's progress, its size.
     *
     * @param array<string, mixed> $r a rows() row
     * @return array<string, mixed>
     */
    public static function screenRow(array $r): array
    {
        $sub = [$r['po_number'] !== null ? (string) $r['po_number'] : Words::GI['no_order']];
        if ($r['external_ref'] !== null && $r['external_ref'] !== '') {
            $sub[] = Words::say('GI', 'invoice_no', (string) $r['external_ref']);
        }
        $lines = (int) $r['lines'];
        $bench = $r['status'] === 'draft' ? self::benchState($r) : null;
        $state = match (true) {
            $r['status'] === 'draft' => match ($bench) {
                'done' => 'ready',
                'refused' => 'refused',
                'todo' => 'todo',
                default => 'checking',
            },
            $r['status'] === 'reversed' => 'reversed',
            $r['status'] === 'cancelled' => 'cancelled',
            default => 'posted',
        };
        $problems = (int) ($r['problem_lines'] ?? 0);
        return $r + [
            'name' => $r['number'] ?? Words::say('GI', 'draft_name', (int) $r['id']),
            'sub_line' => implode(' · ', $sub),
            'board_state' => $state,
            'state_tone' => Words::tone('GI_STATE', $state),
            'state_word' => Words::of('GI_STATE', $state),
            'problems_line' => $state !== 'ready' || $problems === 0 ? null : ($problems === 1 ? Words::GI['problems_one'] : Words::say('GI', 'problems_many', $problems)),
            // The board's status cell (GI_List, DC17): a checked delivery says "Checked" and its problems in one; the others their state.
            'board_word' => $state !== 'ready' ? Words::of('GI_STATE', $state) : match ($problems) {
                0 => Words::GI['checked'],
                1 => Words::GI['checked_one'],
                default => Words::say('GI', 'checked_many', $problems),
            },
            'arrived_line' => \CW\Ui\Html::near(isset($r['received_at']) ? (string) $r['received_at'] : null),
            'bench_state' => $bench,
            'size_line' => $lines === 1 ? Words::say('RECEIVING', 'size_one', (int) $r['units']) : Words::say('RECEIVING', 'size_many', $lines, (int) $r['units']),
            'incidents_line' => (int) $r['open_incidents'] === 0 ? null : ((int) $r['open_incidents'] === 1 ? Words::RECEIVING['open_incidents_one']
                : Words::say('RECEIVING', 'open_incidents', (int) $r['open_incidents'])),
        ];
    }

    /**
     * How far the goods-in bench got with a delivery not booked in yet (BENCH_STATE): todo (nothing answered), part, done (the
     * paperwork looks right and every line is checked), refused (the paperwork is not right).
     *
     * @param array<string, mixed> $r checked_at, paperwork_ok, lines, checked_lines
     */
    public static function benchState(array $r): string
    {
        if ($r['checked_at'] !== null && $r['paperwork_ok'] !== null && (int) $r['paperwork_ok'] === 0) {
            return 'refused';
        }
        $checked = (int) ($r['checked_lines'] ?? 0);
        if ($r['checked_at'] !== null && (int) $r['lines'] > 0 && $checked === (int) $r['lines']) {
            return 'done';
        }
        return $r['checked_at'] === null && $checked === 0 ? 'todo' : 'part';
    }

    /**
     * The board's groups (BOARD's order, only those with rows): Arriving (the orders), Being checked, Ready to book in, Booked in today (or
     * Booked in under Show "all"), Cancelled.
     *
     * @param list<array<string, mixed>> $rows screenRow() rows
     * @param list<array<string, mixed>> $arriving arriving() rows
     * @return list<array{key: string, tone: string, name: string, rows: list<array<string, mixed>>}>
     */
    public static function boardGroups(array $rows, array $arriving, string $show): array
    {
        $by = $arriving === [] ? [] : ['arriving' => $arriving];
        foreach ($rows as $r) {
            $key = match ($r['board_state']) {
                'ready' => 'ready',
                'todo', 'checking', 'refused' => 'checking',
                'cancelled' => 'cancelled',
                default => $show === '' ? 'today' : 'booked',
            };
            $by[$key][] = $r;
        }
        $out = [];
        foreach (self::BOARD as $key => $tone) {
            if (isset($by[$key])) {
                $out[] = ['key' => $key, 'tone' => $tone, 'name' => Words::GI['group_' . $key], 'rows' => $by[$key]];
            }
        }
        return $out;
    }

    /**
     * The open orders that still expect goods (approved, sent, part received; GoodsReceipts::receivableOrders) and have no delivery being
     * checked, as the board's Arriving rows: the order, its state, the supplier, expected (late when passed), the items still to come, and
     * for someone who receives goods a "Receive" form (a delivery with the order's lines still to come, FormOnce).
     *
     * @param array{state: ?string, supplier: ?int, q: string, show: string} $f
     * @return list<array<string, mixed>>
     */
    private function arriving(Context $ctx, array $f, bool $canPost): array
    {
        $busy = array_flip(array_map('intval', array_column($ctx->db->all("SELECT DISTINCT g.po_document_id FROM goods_receipt g JOIN document d ON d.id = g.document_id "
            . "WHERE d.status = 'draft' AND g.po_document_id IS NOT NULL"), 'po_document_id')));
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d');
        $q = mb_strtolower($f['q']);
        $out = [];
        foreach ($ctx->goodsReceipts()->receivableOrders($f['supplier']) as $o) {
            if ((int) $o['outstanding'] <= 0 || isset($busy[(int) $o['id']])) {
                continue;
            }
            if ($q !== '' && !str_contains(mb_strtolower((string) $o['number']), $q) && !str_contains(mb_strtolower((string) $o['supplier_name']), $q)) {
                continue;
            }
            $out[] = $o + [
                'state_tone' => Words::tone('PO_STATE', (string) $o['state']),
                'state_word' => Words::of('PO_STATE', (string) $o['state']),
                'late' => $o['expected_date'] !== null && (string) $o['expected_date'] <= $today,
                'is_today' => $o['expected_date'] !== null && (string) $o['expected_date'] === $today,
                'formKey' => $canPost ? FormOnce::newKey() : null,
            ];
        }
        return $out;
    }

    /**
     * GET /ui/receiving/new: the one way to start a delivery (the board's "+ New delivery", the order's "Receive the goods" with `?po=`;
     * docs/decisions.md GV13): the order it is against or only its supplier, the supplier invoice number if it came, copy the order's
     * lines still to come. Opening it writes nothing; the form posts to POST /ui/receiving (FormOnce). A refusal comes back here.
     */
    public function newPage(Context $ctx, int $status = 200, ?string $error = null): HtmlResponse
    {
        $typedPo = UiRequest::id($ctx->req->param('po'));
        return $ctx->page('receipt_new', [
            'title' => Words::NEW['receiving'],
            'newSuppliers' => $ctx->db->all("SELECT id, code, name, status FROM supplier WHERE status <> 'inactive' ORDER BY name, id"),
            'orders' => $ctx->goodsReceipts()->receivableOrders(),
            'formKey' => $ctx->req->field(FormOnce::FIELD) ?? FormOnce::newKey(),
            'typed' => $error === null ? ($typedPo === null ? [] : ['po_id' => (string) $typedPo]) : $ctx->req->post,
            'error' => $error,
        ], $status, ['title' => Words::NEW['receiving'], 'active' => 'receiving']);
    }

    /** POST /ui/receiving: a new draft receipt (FormOnce: one draft however often the form is sent). */
    public function create(Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $poId = UiRequest::id($req->field('po_id'));
        $sid = UiRequest::id($req->field('supplier_id'));
        $invoice = $req->field('invoice_number');
        $copy = $req->field('copy') === '1';
        try {
            if ($sid === null && $poId !== null) {
                $sid = (int) ($ctx->db->value('SELECT supplier_id FROM purchase_order WHERE document_id = ?', [$poId]) ?? 0) ?: null;
            }
            if ($sid === null) {
                throw new CwException('choose_supplier', Words::RECEIPT_ERROR['choose_supplier'], 400, ['field' => 'supplier_id']);
            }
            $r = FormOnce::run($ctx, 'ui.grn.create', ['supplier_id' => $sid, 'po_id' => $poId, 'invoice_number' => $invoice, 'copy' => $copy],
                function (Db $db) use ($ctx, $sid, $poId, $invoice, $copy): OpResult {
                    $d = $ctx->goodsReceipts()->createDraft($ctx->caller(), $sid, ['invoice_number' => $invoice], $poId, $copy && $poId !== null);
                    return OpResult::of(303, ['result' => 'created', 'document_id' => $d->id,
                        'redirect' => Html::url('/ui/receiving/' . $d->id, ['notice' => $copy && $poId !== null ? 'copied' : 'created'])]);
                });
        } catch (CwException $e) {
            return $this->newPage($ctx, $e->httpStatus, self::plain($e));
        }
        return FormOnce::redirect($r);
    }

    /** A blank supplier sheet: the column names the import reads (any of their spellings work; ReceiptLinesFile::ALIASES). */
    public function template(Context $ctx): HtmlResponse
    {
        $csv = new CsvWriter([['code', 'text'], ['barcode', 'text'], ['description', 'text'], ['qty', 'number'], ['pack_size', 'number'], ['units', 'number'],
            ['price', 'number']]);
        $csv->add(['ABC-123', '5012345678900', 'Example liquid 10ml (delete this row)', 3, 10, 30, '12.50']);
        return FilesController::download($csv->output(), 'text/csv; charset=utf-8', 'receipt-sheet-template.csv');
    }

    // ------------------------------------------------------------------------------------------
    // One receipt
    // ------------------------------------------------------------------------------------------

    public function show(Context $ctx): HtmlResponse
    {
        $n = $ctx->req->param('notice');
        $id = $ctx->id();
        $notice = self::NOTICES[$n ?? ''] ?? null;
        if (in_array($n, ['added', 'incremented'], true) && ($line = UiRequest::id($ctx->req->param('line'))) !== null) {
            $notice = $this->addedNotice($ctx, $id, $n, $line, UiRequest::id($ctx->req->param('u')) ?? 0, $ctx->req->param('x') === 'case') ?? $notice;
        }
        if (($n === 'saved' || in_array($n, ['added', 'incremented'], true)) && preg_match('/^[1-9][0-9]{0,4}(,[1-9][0-9]{0,4}){0,199}$/D', $ctx->req->param('rc') ?? '') === 1) {
            $nos = array_map('intval', explode(',', (string) $ctx->req->param('rc')));
            $notice .= ' ' . Words::say('RECEIPT_ADDED', count($nos) === 1 ? 'cleared_one' : 'cleared_many', ReceiptPlan::lineList($nos));
        }
        return $this->page($ctx, $id, 200, null, $notice);
    }

    /**
     * GET /ui/receiving/{id}/products?q=: the scan box's choices on a delivery's page (docs/decisions.md GW3), a fragment the script draws in
     * the box's list (data-gi-fragment): what the delivery's Add would add for the words, read only (GoodsReceipts::resolveScan, Add's own
     * resolution: a barcode's units, a case, this supplier's code, a CW code, a search). Each choice: the item's name and CW code, its pack,
     * the packs one scan is (data-packs), the line of this delivery it adds to when it is already one (data-line, Add's same-line rule), the
     * case's words. No price: the save sets it as Add does (goods in never sees one, GV6). Nothing for one letter; words naming nothing: said.
     */
    public function choices(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $doc = $ctx->documents()->find($id);
        if ($doc === null || $doc->docType !== 'GRN' || $doc->reversesId !== null || $doc->status !== 'draft') {
            return $ctx->error(404, 'unknown_receipt', Words::RECEIPT_ERROR['unknown_receipt']);
        }
        $svc = $ctx->goodsReceipts();
        $q = mb_substr(trim($ctx->req->param('q') ?? ''), 0, 100);
        $choices = [];
        $says = '';
        if (mb_strlen($q) >= 2) {
            $r = $svc->resolveScan($id, $q);
            $rows = [];
            if ($r['status'] === 'found') {
                $l = $r['line'];
                $s = $ctx->db->one('SELECT code, name, brand FROM sku WHERE id = ?', [(int) $l['sku_id']]) ?? [];
                $si = $l['supplier_item_id'] === null ? null : $ctx->db->one('SELECT supplier_code FROM supplier_item WHERE id = ?', [(int) $l['supplier_item_id']]);
                $rows[] = ['sku_id' => (int) $l['sku_id'], 'sku_code' => (string) ($s['code'] ?? ''), 'name' => (string) ($s['name'] ?? ''), 'brand' => $s['brand'] ?? null,
                    'supplier_item_id' => $l['supplier_item_id'], 'units_per_pack' => (int) $l['units_per_pack'], 'supplier_code' => $si['supplier_code'] ?? null,
                    'purchase_unit' => (string) $l['purchase_unit'], 'per_scan' => (int) $r['per_scan'], 'note' => $r['note']];
            } else {
                foreach ($r['choices'] as $c) {
                    $rows[] = $c + ['per_scan' => 1, 'note' => null];
                }
                if ($r['status'] === 'choices' && $r['note'] !== null) {
                    $says = ReceiptWords::one((string) $r['note'], array_column($r['choices'], 'name', 'sku_code'));
                }
            }
            $lines = $svc->lines($id);
            foreach ($rows as $c) {
                $choice = PurchaseOrdersController::productChoice($c + ['last_pack_price' => null]);
                $upp = max(1, (int) ($c['units_per_pack'] ?? 1));
                $line = ['sku_id' => (int) $c['sku_id'], 'supplier_item_id' => $c['supplier_item_id'] === null ? null : (int) $c['supplier_item_id'], 'units_per_pack' => $upp];
                [, $at, $status] = GoodsReceipts::merge($lines, $line, 1, null);
                $choices[] = $choice + ['packs' => (string) max(1, (int) $c['per_scan']), 'line' => $status === 'incremented' ? (string) ($at + 1) : '',
                    'note' => ($c['note'] ?? null) !== null && $upp > 1 ? Words::say('RECEIPT_ADDED', 'case', $upp) : ''];
            }
            if ($choices === []) {
                $says = Words::say('RECEIPT_ERROR', 'not_found', $q);
            }
        }
        return $ctx->fragment('gi_products', ['choices' => $choices, 'says' => $says]);
    }

    /** "Added line 7: Name, 2 cases of 10 = 20 items at £18.50 a pack." / "Line 1, Name: +5 items (now 4 packs of 5 = 20 items)." */
    private function addedNotice(Context $ctx, int $id, string $kind, int $lineNo, int $unitsAdded, bool $case): ?string
    {
        $l = $ctx->db->one('SELECT g.packs, g.units_per_pack, g.purchase_unit, g.pack_price, s.code, s.name FROM grn_line g JOIN document_line dl ON dl.document_id = g.document_id '
            . 'AND dl.line_no = g.line_no JOIN sku s ON s.id = dl.sku_id WHERE g.document_id = ? AND g.line_no = ?', [$id, $lineNo]);
        if ($l === null) {
            return null;
        }
        $units = (int) $l['packs'] * (int) $l['units_per_pack'];
        $packs = self::packsText((int) $l['packs'], (string) $l['purchase_unit'], (int) $l['units_per_pack']);
        if ((int) $l['units_per_pack'] > 1) {
            $packs = Words::say('RECEIPT_ADDED', 'packs_items', $packs, $units);
        }
        $item = "{$l['code']} " . mb_substr((string) $l['name'], 0, 60);
        // Goods in never sees a price (docs/decisions.md GV6): the notice says the packs only to someone who does not read money.
        $text = $kind === 'added'
            ? Words::say('RECEIPT_ADDED', 'added', $lineNo, $item, !$ctx->me()->can('invoices.view') ? $packs : (PoMath::e4((string) $l['pack_price']) > 0
                ? Words::say('RECEIPT_ADDED', 'at_price', $packs, '£' . PoMath::price((string) $l['pack_price'])) : Words::say('RECEIPT_ADDED', 'no_price', $packs)))
            : Words::say('RECEIPT_ADDED', 'incremented', $lineNo, $item, $unitsAdded, $packs);
        if ($case) {
            $text .= ' ' . Words::say('RECEIPT_ADDED', 'case', (int) $l['units_per_pack']);
        }
        return $text . ' ' . Words::RECEIPT_ADDED['all_saved'];
    }

    /**
     * POST /ui/receiving/{id}/lines: the delivery's one form (docs/decisions.md GV3, GV4). In ONE transaction: its keyer's save (the
     * header and every line of the page as edited: GoodsReceipts::saveDraft, anyone's who receives goods: DA1), the supplier invoice of someone who did
     * not key it (setInvoice, I172), the check of the lines this person touched (bench(): an answer changed, "All fine", the tick; the
     * lines at their numbers after the save), the file, then what was scanned or chosen. "Book in" (action=post) books in after that
     * commit, with the version the save left, in the posting's own transaction (GoodsReceipts::post: no outer transaction around it); a
     * refused booking leaves everything saved and says why. A form drawn before someone else's save is saved on the current version while
     * what it changes was not changed meanwhile (the keyer's stamp, I175; each touched line's stamp and the checklist's); otherwise it is
     * drawn again with what was typed (409), except on lines whose product or quantity changed.
     */
    public function lines(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $req = $ctx->req;
        $version = UiRequest::id($req->field('version'));
        if ($version === null) {
            return $ctx->error(400, 'bad_version', 'this form has no version: reload the page');
        }
        $count = $req->field('line_count');
        if ($count === null || preg_match('/^(0|[1-9][0-9]{0,4})$/D', $count) !== 1) {
            return $ctx->error(400, 'form_truncated', Words::RECEIPT_ERROR['form_truncated']);
        }
        $count = (int) $count;
        $editable = $req->field('lines_editable') === '1';
        $from = max(1, UiRequest::id($req->field('from')) ?? 1);
        $pageCount = $req->field('page_count') === null ? $count : (UiRequest::id($req->field('page_count')) ?? 0);
        $to = min($count, $from + $pageCount - 1);
        if ($editable) {
            $arrived = 0;
            for ($n = $from; $n <= $to; $n++) {
                $arrived += $req->field("line_{$n}_packs") === null ? 0 : 1;
            }
            if ($arrived < $to - $from + 1) {
                return $ctx->error(400, 'form_truncated', Words::say('RECEIPT_ERROR', 'form_truncated_lines', $to - $from + 1, $arrived, self::editorMaxLines()));
            }
        }
        $svc = $ctx->goodsReceipts();
        $typed = $req->post;
        $q = trim($req->field('q') ?? '');
        $packs = PoLinesFile::wholeNumber($req->field('packs') ?? '1') ?? 0;
        // CW-1237 (GIP5; GV6): a price is taken only from someone who reads money (invoices.view), whose page draws its boxes: the scan box's
        // price, a new line's and a line's (editedLines) sent by anyone else (a form made by hand) is not read, so the line keeps its price.
        $readsMoney = $ctx->me()->can('invoices.view');
        $price = $readsMoney ? trim($req->field('price') ?? '') : '';
        $price = $price === '' ? null : $price;
        $addSku = UiRequest::id($req->field('add_sku'));
        $addSi = UiRequest::id($req->field('add_si'));
        $posting = $req->field('action') === 'post' && $addSku === null && $addSi === null;
        $back = ['typed' => $typed, 'q' => $q, 'from' => $from];
        if ($posting && $q !== '') {
            return $this->page($ctx, $id, 422, new CwException('scan_pending', Words::say('RECEIPT_ERROR', 'scan_pending', $q), 422), null, $back);
        }
        $adding = $addSku !== null || $addSi !== null || ($req->field('action') === 'add' && $q !== '');
        // The lines added in the page (docs/decisions.md GW4): ONE field, `new_lines` (DocGrid's shape); anything else is 400 bad_form, nothing read.
        try {
            $new = DocGrid::read($req->field(DocGrid::FIELD), GoodsReceipts::MAX_LINES);
        } catch (CwException $e) {
            return $ctx->error(400, $e->errorCode, $e->getMessage());
        }
        if (!$readsMoney) {
            $new = array_map(static fn (array $n): array => ['p' => ''] + $n, $new); // GIP5: no price of someone who does not read money
        }
        // The keyer's part: the header and the lines, sent by anyone on the one page (DA1: not only the person who keyed it). A form without
        // them (made by hand) sends the supplier invoice through setInvoice instead (I172).
        $deskSave = $editable || $req->field('header_present') === '1' || $new !== [];
        $header = [];
        if ($deskSave) {
            foreach (['invoice_number', 'invoice_date', 'delivery_note', 'received_at', 'backdate_reason', 'note', 'supplier_id', 'po_id'] as $k) {
                $v = $req->field($k);
                if ($v !== null) {
                    $header[$k] = $v;
                }
            }
            if ($req->field('header_present') === '1') {
                $header['paper_sheet'] = $req->field('paper_sheet') === '1';
            }
        }
        try {
            // PHP drops the files past max_file_uploads without a word: a request at that many may have lost one, so none is kept (GV19).
            $sentFiles = count(array_filter($req->files, static fn (mixed $f): bool => is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
            if ($sentFiles >= UiRequest::maxFileUploads()) {
                throw new CwException('too_many_files', Words::say('RECEIPT_ERROR', 'too_many_files', UiRequest::maxFileUploads() - 1), 422);
            }
            $files = $req->file('file') === null ? [] : [self::upload($ctx) + ['role' => self::fileRole($req->field('file_role')), 'note' => null]];
            // A photo taken from a line's panel is that line's photo, with or without the script (the Codex review of d18e699, finding 4).
            foreach (array_keys($req->files) as $k) {
                if (preg_match('/^photo_([1-9][0-9]{0,4})$/D', (string) $k, $m) === 1 && $req->file((string) $k) !== null) {
                    $files[] = self::upload($ctx, (string) $k) + ['role' => 'photo', 'note' => self::photoNote($req, (int) $m[1])];
                }
            }
            $answers = self::answers($req);
            // "All fine" on a duty line needs its stamp answer, by the line's own facts, not by what the form sent (finding 3). It reads the
            // delivery as it is now, so a save that carries new lines checks it inside FormOnce, after the look for its first answer: the
            // same form sent again is that answer, never refused by what changed since (the Codex review of 78eed4e, 2; GW12).
            $fineCheck = static function () use ($svc, $id, $answers, $req): void {
                $fines = array_filter($answers, static fn (array $a): bool => $a['fine']);
                if ($fines === []) {
                    return;
                }
                $planLines = $svc->plan($id)['lines'];
                foreach (array_keys($fines) as $no) {
                    if (($planLines[$no]['stamp_required'] ?? false) === true) {
                        $duty = (string) ($req->field("b_{$no}_duty") ?? '');
                        if ($duty === '' || $duty === 'unchecked') {
                            throw new CwException('fine_needs_stamp', Words::say('RECEIPT_ERROR', 'fine_needs_stamp', $no), 422, ['line' => $no, 'field' => 'stamp_on_pack',
                                'row' => 'line:' . $no]);
                        }
                        if ($duty === 'none') {
                            throw new CwException('fine_no_stamp', Words::say('RECEIPT_ERROR', 'fine_no_stamp', $no), 422, ['line' => $no, 'field' => 'unstamped_units',
                                'row' => 'line:' . $no]);
                        }
                    }
                }
            };
            if ($new === []) {
                $fineCheck();
            }
            $checklist = self::checklist($req);
            $invoice = $deskSave ? null : self::invoiceSent($req);
        } catch (CwException $e) {
            return $this->page($ctx, $id, $e->httpStatus, $e, null, $back + ['open' => (int) ($e->detail['line'] ?? 0)]);
        }
        $keys = []; // each line's row on the page, in the order the lines go to the service (DocGrid::rowOf: a refusal on its row)
        $tries = 0;
        while (true) {
            $now = $ctx->documents()->find($id);
            if ($now === null || $now->docType !== 'GRN' || $now->reversesId !== null) {
                return $ctx->error(404, 'unknown_receipt', Words::RECEIPT_ERROR['unknown_receipt']);
            }
            $use = $version;
            $staleAnswer = null;
            // Someone else's save since this page was drawn (a moved version), or stamps a refused form carried back (GV16): look first.
            $look = function (Document $now) use ($ctx, $id, $version, $deskSave, $answers, $checklist, $invoice, $count, $back, &$staleAnswer): int {
                if ($now->status === 'draft' && ($now->version !== $version || $answers !== [] || $checklist['header'] !== [] || ($invoice['touched'] ?? false))) {
                    $staleAnswer = $this->stale($ctx, $id, $now, $deskSave, $answers, $checklist, $invoice, $count, $back);
                    if ($staleAnswer !== null) {
                        throw new CwException('form_stale', 'drawn again', 409);
                    }
                    return $now->version;
                }
                return $version;
            };
            try {
                if ($new === []) {
                    $use = $look($now);
                    $result = $ctx->db->transaction(fn (): array => $this->saveAll($ctx, $id, $use, $deskSave, $header, $editable, $count, $from, $to, $answers, $checklist,
                        $invoice, $files, $adding, $addSi, $addSku, $q, $packs, $price, [], $keys));
                } else {
                    // Lines added in the page (docs/decisions.md GW5, as KG5): the save adds them, so it runs through FormOnce as well as the
                    // version and the stamps: the same form sent again (a double click, the back button, a retry) is answered by its first
                    // answer and adds nothing twice. Everything of the save is inside it (the look, the save, the check, the files, the Add);
                    // an Add that finds several items or none leaves nothing saved (the page shows them with every line kept).
                    $once = FormOnce::run($ctx, 'ui.grn.grid', ['id' => $id] + array_diff_key($req->post, ['csrf' => 1, FormOnce::FIELD => 1]),
                        function () use ($ctx, $id, $look, $fineCheck, $deskSave, $header, $editable, $count, $from, $to, $pageCount, $answers, $checklist, $invoice,
                            $files, $adding, $addSi, $addSku, $q, $packs, $price, $new, $version, &$keys): OpResult {
                            $fineCheck();
                            $now = $ctx->documents()->get($id);
                            $use = $look($now);
                            $res = $this->saveAll($ctx, $id, $use, $deskSave, $header, $editable, $count, $from, $to, $answers, $checklist, $invoice, $files, $adding,
                                $addSi, $addSku, $q, $packs, $price, $new, $keys);
                            if ($res['status'] === 'choices' || $res['status'] === 'not_found') {
                                throw new CwException('grid_' . $res['status'], '', $res['status'] === 'choices' ? 200 : 422, ['choices' => $res['choices'] ?? [],
                                    'choice_note' => $res['choice_note'] ?? null]);
                            }
                            return OpResult::of(303, ['result' => $res['status'], 'document_id' => $id, 'version' => (int) $res['version'], 'same' => $use === $version,
                                'redirect' => self::savedAddress($id, $res, $ctx->req, $from, $pageCount)]);
                        });
                    $result = ['status' => 'once', 'body' => $once->body];
                }
                break;
            } catch (CwException $e) {
                if ($e->errorCode === 'form_stale' && $staleAnswer !== null) {
                    return $staleAnswer;
                }
                if ($e->errorCode === 'version_conflict' && ++$tries < 3) {
                    continue; // changed between the look and the save: look again
                }
                if ($e->errorCode === 'version_conflict') {
                    // Changed between the look and the save, three times: drawn as it is now with the checks typed (checksOnly, DA3).
                    [$kept, $movedLines, $linesChanged] = self::checksOnly($typed, $req, $svc, $id, $count);
                    return $this->page($ctx, $id, 409, self::conflict($ctx, $id, 'checks', $movedLines, $linesChanged), null, ['typed' => $kept, 'conflict' => true] + $back);
                }
                if ($e->errorCode === 'grid_choices') {
                    // Nothing was saved with it (FormOnce rolled the save back): the choices, with everything typed kept (the new lines too).
                    $choices = is_array($e->detail['choices'] ?? null) ? $e->detail['choices'] : [];
                    $named = array_column($choices, 'name', 'sku_code');
                    $note = $e->detail['choice_note'] ?? null;
                    return $this->page($ctx, $id, 200, null, is_string($note) ? ReceiptWords::one($note, $named) : null, ['choices' => $choices, 'q' => $q,
                        'packs' => max(1, $packs), 'price' => $price ?? ''] + $back);
                }
                if ($e->errorCode === 'grid_not_found') {
                    return $this->page($ctx, $id, 422, new CwException('not_found', Words::say('RECEIPT_ERROR', 'not_found_kept', $q), 422), null, $back);
                }
                // The refusal said on its row (KG6): the row the save named, else the line's place in the list mapped back to its row.
                $row = DocGrid::rowOf($e, $keys);
                $open = $row !== null && str_starts_with($row, 'line:') ? (int) substr($row, 5) : ($row === null ? (int) ($e->detail['line'] ?? 0) : 0);
                return $this->page($ctx, $id, $e->httpStatus, $e, null, $back + ['open' => $open, 'gridBad' => $row]);
            }
        }
        if ($result['status'] === 'once') {
            $body = $result['body'];
            if ($posting && !($body['same'] ?? false)) {
                return $this->page($ctx, $id, 409, new CwException('not_booked', Words::RECEIPT_ERROR['saved_not_booked_changed'], 409), null, ['from' => $from, 'ready' => true]);
            }
            if ($posting) {
                return $this->bookIn($ctx, $id, (int) ($body['version'] ?? 0), $from);
            }
            return FormOnce::redirect(OpResult::of(303, $body));
        }
        if ($result['status'] === 'choices') {
            // The note names the product by its name (U86): the choices carry it, also when it is not on the delivery yet.
            $named = array_column($result['choices'], 'name', 'sku_code');
            return $this->page($ctx, $id, 200, null, isset($result['choice_note']) ? ReceiptWords::one((string) $result['choice_note'], $named) : null, ['choices' => $result['choices'],
                'q' => $q, 'packs' => max(1, $packs), 'price' => $price ?? '', 'from' => $from]);
        }
        if ($result['status'] === 'not_found') {
            return $this->page($ctx, $id, 422, new CwException('not_found', Words::say('RECEIPT_ERROR', 'not_found', $q), 422), null, ['q' => $q, 'from' => $from]);
        }
        if ($posting && $use !== $version) {
            // Saved on a version the page was not drawn with (someone else's save meanwhile, which this form did not change): what would be
            // booked in is not what this person saw, so the booking waits for them to look again (the save stays).
            return $this->page($ctx, $id, 409, new CwException('not_booked', Words::RECEIPT_ERROR['saved_not_booked_changed'], 409), null, ['from' => $from, 'ready' => true]);
        }
        if ($posting) {
            return $this->bookIn($ctx, $id, (int) $result['version'], $from);
        }
        return HtmlResponse::redirect(self::savedAddress($id, $result, $req, $from, $pageCount));
    }

    /**
     * Where a save lands (lines()): the delivery with what was done (saved, added, incremented: the line; the checks this save took back),
     * on the page of lines the person was on (the next one after "Save and show the next lines"), at the line or the scan box.
     *
     * @param array<string, mixed> $result saveAll()'s
     */
    private static function savedAddress(int $id, array $result, UiRequest $req, int $from, int $pageCount): string
    {
        $query = ['notice' => $result['status']];
        if (isset($result['line_no'])) {
            $query += ['line' => $result['line_no'], 'u' => $result['units_added'] ?? null, 'x' => ($result['note'] ?? null) !== null ? 'case' : null];
        }
        if ($result['cleared'] !== []) {
            $query['rc'] = implode(',', array_slice($result['cleared'], 0, 200));
        }
        // The next page starts after this page's lines that are still there (a line removed here moved the later ones up: finding 5).
        // (None of them left: the next lines start where this page did; GV20.)
        $next = $req->field('next') === '1' ? $from + max(0, $pageCount - (int) $result['removed']) : $from;
        if ($next > 1) {
            $query['from'] = $next;
        }
        $anchor = match (true) {
            isset($result['line_no']) => '#line-' . $result['line_no'],
            $req->field('next') === '1' => '#lines',
            $result['checked'] !== [] => '#line-' . max($result['checked']),
            default => '#scan',
        };
        return Html::url('/ui/receiving/' . $id, $query) . $anchor;
    }

    /**
     * The one form's save, inside its transaction (lines()): the keyer's save, the invoice of someone else, the check of the touched lines
     * at their numbers after the save, the file, then the scan or the choice. Each service checks the version it is given and moves it.
     *
     * @param array<string, mixed> $header
     * @param array<int, array<string, mixed>> $answers answers()
     * @param array{stamp: string, header: array<string, mixed>} $checklist
     * @param array{fields: array<string, string>, touched: bool}|null $invoice
     * @param list<array{path: string, name: string, role: string, note: ?string}> $files
     * @param list<array{si: ?int, sku: ?int, u: ?int, line: ?int, q: string, p: string}> $new the lines added in the page (DocGrid::read)
     * @param list<string> $keys set here: each line's row on the page ('line:N' a saved line, 'new:J' the J-th new line), in the order of the save
     * @return array<string, mixed> status (saved, added, incremented, choices, not_found), version, checked (the lines whose check was written),
     *   cleared (the lines whose check this save took back), removed (this page's lines removed), and an add's line_no, units_added, note, choices
     */
    private function saveAll(Context $ctx, int $id, int $version, bool $deskSave, array $header, bool $editable, int $count, int $from, int $to, array $answers,
        array $checklist, ?array $invoice, array $files, bool $adding, ?int $addSi, ?int $addSku, string $q, int $packs, ?string $price, array $new = [],
        array &$keys = []): array
    {
        $keys = [];
        $svc = $ctx->goodsReceipts();
        $caller = $ctx->caller();
        $current = $svc->lines($id);
        $before = [];
        $map = [];
        foreach ($current as $l) {
            $map[$l['line_no']] = $l['line_no'];
            if ($l['checked_at'] !== null) {
                $before[$l['line_no']] = true;
            }
        }
        // Whether a touched line's answers differ from the line as it was drawn, decided before the keyer's save: a quantity changed in the
        // same form resets the stored answers, and an answer changed with it still counts the line (the Codex review of d18e699, finding 6).
        $byNo = array_column($current, null, 'line_no');
        $changedBefore = [];
        foreach ($answers as $old => $a) {
            $changedBefore[$old] = isset($byNo[$old]) && self::benchChanged(self::benchOf($a), $byNo[$old]);
        }
        $v = $version;
        $removed = 0;
        $merged = [];
        if ($deskSave) {
            // The arrival time as the page draws it (to the minute, UK time) sent back unchanged is not written again: a save that changes
            // nothing of the keyer's part leaves the desk stamp as it was, so another person's page drawn before it still saves (I175; since
            // DA1 everyone on the page sends the keyer's part).
            $storedAt = $svc->header($id)['received_at'] ?? null;
            if (isset($header['received_at']) && $storedAt !== null && $header['received_at'] === self::local((string) $storedAt)) {
                unset($header['received_at']);
            }
            $lines = $editable ? self::editedLines($ctx->req, $current, $count, $from, $to, $ctx->me()->can('invoices.view')) : $current;
            $keys = [];
            foreach ($lines as $l) {
                $keys[] = 'line:' . (int) $l['line_no'];
            }
            [$lines, $keys, $merged] = self::withNewLines($svc, $id, $lines, $keys, $new);
            $v = $svc->saveDraft($caller, $id, $v, $header, $lines)->version;
            $map = [];
            foreach ($lines as $i => $l) {
                if (isset($l['line_no'])) {
                    $map[(int) $l['line_no']] = $i + 1;
                }
            }
            foreach ($current as $l) {
                $removed += $l['line_no'] >= $from && $l['line_no'] <= $to && !isset($map[$l['line_no']]) ? 1 : 0;
            }
        }
        if ($invoice !== null && $invoice['touched'] && $invoice['fields'] !== []) {
            $v = $svc->setInvoice($caller, $id, $v, $invoice['fields'])->version;
        }
        // The check: only the lines this person touched (an untouched line is never written back as their page showed it), at their
        // numbers after the save; a line counted when ticked or an answer changed, uncounted when its tick was taken off (I168).
        $stored = [];
        foreach ($svc->lines($id) as $l) {
            $stored[$l['line_no']] = $l;
        }
        $bench = [];
        foreach ($answers as $old => $a) {
            $no = $map[$old] ?? null;
            if ($no === null || !isset($stored[$no])) {
                continue; // removed by this save
            }
            $f = self::benchOf($a);
            if ($a['sent']['ok'] === '1' || $changedBefore[$old] || self::benchChanged($f, $stored[$no])) {
                $bench[$no] = $f + ['over_confirmed' => $a['overok']];
            } elseif ($stored[$no]['checked_at'] !== null) {
                $bench[$no] = $f + ['checked' => false];
            }
        }
        ksort($bench);
        if ($bench !== [] || $checklist['header'] !== []) {
            $v = $svc->bench($caller, $id, $v, $checklist['header'], $bench)->version;
        }
        foreach ($files as $file) {
            $svc->attach($caller, $id, $file['path'], $file['name'], $file['role'], $file['note']);
        }
        $result = ['status' => 'saved'];
        if ($merged !== []) {
            // A new line that is the same purchase as a line already there was added to it, as Add does (a line of another page of a big
            // delivery: GW14): the page after the save says so, as Add's does ("Line 48, …: +2 items").
            $result = ['status' => 'incremented', 'line_no' => $merged[0]['line_no'], 'units_added' => $merged[0]['units'], 'note' => null];
        }
        if ($adding) {
            $result = $addSi !== null || $addSku !== null ? $svc->addChoice($caller, $id, $v, $addSi, $addSi === null ? $addSku : null, max(1, $packs), $price)
                : $svc->addLine($caller, $id, $v, $q, max(1, $packs), $price);
            $v = $result['document']->version;
        }
        // The lines whose check this save took back (their quantity or product changed, I168): said in the notice.
        $cleared = [];
        $back = array_flip($map);
        foreach ($svc->lines($id) as $l) {
            $was = $back[$l['line_no']] ?? null;
            if ($l['checked_at'] === null && $was !== null && isset($before[$was])) {
                $cleared[] = $l['line_no'];
            }
        }
        return $result + ['version' => $v, 'checked' => array_keys(array_filter($bench, static fn (array $b): bool => ($b['checked'] ?? true) !== false)),
            'cleared' => $cleared, 'removed' => $removed];
    }

    /**
     * The lines added in the page put in the save (docs/decisions.md GW4), each by today's Add rules (GoodsReceipts::newLine: this supplier's
     * pack, switched on; an item not joined; GoodsReceipts::merge: the same purchase already a line gets the packs added, as Add does), at
     * the packs typed (a whole number; 0 leaves it out) and the price typed (none: the save's own, as Add's; a price that is not one is
     * refused by the save in its words). A refusal names its row ('new:J', KG6). $keys: each line's row, kept in step.
     *
     * @param list<array<string, mixed>> $lines
     * @param list<string> $keys
     * @param list<array{si: ?int, sku: ?int, u: ?int, line: ?int, q: string, p: string}> $new
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: list<array{line_no: int, units: int}>} the lines, their rows, and the lines
     *   that were there already and a new line was added to (their number in the save, the items added)
     */
    private static function withNewLines(GoodsReceipts $svc, int $id, array $lines, array $keys, array $new): array
    {
        $merged = [];
        $there = count($lines);
        foreach ($new as $j => $n) {
            $row = 'new:' . ($j + 1);
            $at = count($lines) + 1;
            $packs = DocGrid::packs($n['q']);
            if ($packs === null || $packs > PoMath::MAX_PACKS) {
                throw new CwException('grid_packs', Words::say('RECEIPT_ERROR', 'grid_packs', $at), 422, ['line' => $at, 'field' => 'packs', 'row' => $row]);
            }
            if ($packs === 0) {
                continue;
            }
            try {
                $line = $svc->newLine($id, $n['si'], $n['sku'], $n['u'] ?? 1);
            } catch (CwException $e) {
                throw new CwException($e->errorCode, $e->getMessage(), $e->httpStatus, ['row' => $row] + $e->detail);
            }
            [$lines, $i, $status] = GoodsReceipts::merge($lines, $line + ['entry' => 'scan'], $packs, trim($n['p']) === '' ? null : trim($n['p']));
            if ($status === 'added') {
                $keys[] = $row;
            } elseif ($i < $there) {
                $merged[] = ['line_no' => $i + 1, 'units' => $packs * (int) $lines[$i]['units_per_pack']];
            }
        }
        return [$lines, $keys, $merged];
    }

    /**
     * The delivery's form arrived empty because its files were too big together (more than PHP's post_max_size; the kernel sends it here,
     * GV19): the page again, saying so and what to do. Nothing was saved: no field of the form came.
     */
    public function droppedBody(Context $ctx, int $id): HtmlResponse
    {
        return $this->page($ctx, $id, 413, new CwException('files_too_big', Words::say('RECEIPT_ERROR', 'files_too_big',
            intdiv(UiRequest::postMaxBytes(), 1_048_576)), 413));
    }

    /**
     * "Book in" after its save committed (docs/decisions.md GV3): GoodsReceipts::post with the version the save left. Refused: the delivery
     * stays a draft with everything saved and the page says why ("Saved. Not booked in yet: …", the problems under "Before it can be booked
     * in"); the same form sent twice lands on the delivery the other one booked in.
     */
    private function bookIn(Context $ctx, int $id, int $version, int $from): HtmlResponse
    {
        try {
            // CW-1237 (GIP2): the page's "the prices are right" (its stamp of the price gaps shown; '' when not ticked): the posting checks it.
            $ctx->goodsReceipts()->post($ctx->caller(), $id, $version, (string) ($ctx->req->field('prices_ok') ?? ''));
        } catch (CwException $e) {
            $now = $ctx->documents()->find($id);
            if ($now !== null && $now->status !== 'draft') {
                return HtmlResponse::redirect(Html::url('/ui/receiving/' . $id, ['notice' => $now->status === 'posted' ? 'posted' : null]));
            }
            if ($e->errorCode === 'prices_unconfirmed') {
                return $this->page($ctx, $id, $e->httpStatus, self::pricesRefusal($ctx, $e, Words::RECEIPT_ERROR['saved_not_booked_lead']), null, ['from' => $from,
                    'pricesAsk' => true]);
            }
            $problems = is_array($e->detail['problems'] ?? null) ? count($e->detail['problems']) : 0;
            $message = match (true) {
                $problems === 1 => Words::RECEIPT_ERROR['saved_not_booked_one'],
                $problems > 1 => Words::say('RECEIPT_ERROR', 'saved_not_booked', $problems),
                $e->errorCode === 'version_conflict' => Words::RECEIPT_ERROR['saved_not_booked_changed'],
                default => Words::RECEIPT_ERROR['saved_not_booked_lead'] . ' ' . self::plain($e),
            };
            return $this->page($ctx, $id, $e->httpStatus, new CwException('not_booked', $message, $e->httpStatus, $e->detail), null, ['from' => $from, 'ready' => true]);
        }
        return HtmlResponse::redirect(Html::url('/ui/receiving/' . $id, ['notice' => 'posted']));
    }

    /**
     * The refusal of the one form drawn before someone else's save of the keyer's part (409): who changed the delivery and when, when CW knows
     * (docs/decisions.md DA3), else "this delivery was changed since you opened it"; the page is drawn again with what was typed ($kind kept;
     * $moved: the lines whose typed values were not kept, their product or quantity changed), with only the line checks typed kept (checks:
     * another person changed it), or as it is now (save: the sheet import).
     *
     * @param list<int> $moved
     */
    private static function conflict(Context $ctx, int $id, string $kind = 'kept', array $moved = [], bool $linesChanged = false): CwException
    {
        if ($linesChanged) {
            // Lines were added or removed meanwhile: nothing typed on the lines is drawn back, and the words say so (the Codex review, round 3).
            return new CwException('version_conflict', DocumentsController::conflictText($ctx, $id, Words::RECEIPT_ERROR['version_conflict_choice'], 'save') . ' '
                . Words::DRAFT['lines_changed'], 409, ['said' => true]);
        }
        $text = DocumentsController::conflictText($ctx, $id, Words::RECEIPT_ERROR[$kind === 'save' ? 'version_conflict_choice' : 'version_conflict'], $kind);
        return new CwException('version_conflict', $moved === [] ? $text : $text . ' ' . Words::say('DRAFT', 'kept_except', ReceiptPlan::lineList($moved)), 409,
            ['said' => true]);
    }

    /**
     * A form drawn before someone else's save: null when what it changes was not changed meanwhile (it is saved on the current version),
     * else the page again (409) with what was typed: the keyer's part (the desk stamp, I175: drawn again without the line rows when the
     * lines were added or removed), the supplier invoice of someone else, or the check (the checklist's stamp and each touched line's;
     * what was typed stays, except on lines whose product or quantity changed).
     *
     * @param array<int, array<string, mixed>> $answers
     * @param array{stamp: string, header: array<string, mixed>} $checklist
     * @param array{fields: array<string, string>, touched: bool}|null $invoice
     * @param array<string, mixed> $back typed, q, from
     */
    private function stale(Context $ctx, int $id, Document $now, bool $deskSave, array $answers, array $checklist, ?array $invoice, int $count, array $back): ?HtmlResponse
    {
        $svc = $ctx->goodsReceipts();
        $req = $ctx->req;
        $typed = self::withFine($back['typed'], $req); // "All fine" pressed without the script: drawn back as its answers, whichever conflict
        $back['typed'] = $typed;
        if ($deskSave && !hash_equals($svc->deskStamp($id), (string) ($req->field('stamp') ?? ''))) {
            // The keyer's part changed since this page was drawn, and since DA1 anyone who receives goods sends it. The page is drawn as it is
            // now: no keyer's field typed here is drawn back (the details and each line's packs, price, order line, selling mode and note
            // show their values now), whoever changed it (the newest audit row does not say whose change this page missed), so a second
            // press never saves this page's old values over the change (the Codex reviews of the draft-anyone branch). Only the line checks,
            // "All fine" included, the paperwork and the bench note stay, and not even those on a line whose product or quantity changed
            // (their answers were for other figures) or when lines were added or removed.
            [$kept, $moved, $linesChanged] = self::checksOnly($typed, $req, $svc, $id, $count);
            return $this->page($ctx, $id, 409, self::conflict($ctx, $id, 'checks', $moved, $linesChanged), null, ['typed' => $kept, 'conflict' => true] + $back);
        }
        if ($invoice !== null && $invoice['touched']) {
            $g = $svc->header($id) ?? [];
            $drawn = (string) ($req->field('inv_was') ?? '');
            if (!hash_equals(self::answersFp(self::invoiceAnswers(['invoice_number' => $now->externalRef, 'invoice_date' => $g['invoice_date'] ?? null,
                'delivery_note' => $g['delivery_note'] ?? null])), $drawn)) {
                [$kept, $moved, $linesChanged] = self::checksOnly($back['typed'], $req, $svc, $id, $count);
                return $this->page($ctx, $id, 409, self::conflict($ctx, $id, 'checks', $moved, $linesChanged), null, ['typed' => $kept, 'conflict' => true] + $back);
            }
        }
        $stamps = $svc->benchStamps($id);
        $same = $checklist['header'] === [] || hash_equals($stamps['checklist'], $checklist['stamp']);
        $moved = [];
        foreach ($answers as $no => $a) {
            if (($stamps['lines'][$no] ?? '') !== $a['was']) {
                $same = false;
                if (($stamps['identity'][$no] ?? '') !== $a['identity']) {
                    $moved[] = $no;
                }
            }
        }
        if ($same) {
            return null;
        }
        // What was typed stays, except on lines whose item or quantity changed (their answers are for other figures), and "they arrived now"
        // (never drawn back after a conflict: the arrival may have moved since it was ticked; the Codex review, round 5). The keyer's part
        // typed stays with the desk stamp and version it was typed against (onePage()'s $keepDrawn), so the next save checks it again.
        $typed = array_filter($typed, static function ($k) use ($moved): bool {
            return $k !== 'arrived_now' && (preg_match('/^b_([0-9]+)_/', (string) $k, $m) !== 1 || !in_array((int) $m[1], $moved, true));
        }, ARRAY_FILTER_USE_KEY);
        return $this->page($ctx, $id, 409, new CwException('version_conflict', Words::say('RECEIPT_ERROR', 'version_conflict_bench',
            $moved === [] ? Words::RECEIPT_ERROR['bench_the_delivery'] : ReceiptPlan::lineList($moved),
            $moved === [] ? '' : Words::say('RECEIPT_ERROR', 'bench_except', ReceiptPlan::lineList($moved))), 409), null, ['typed' => $typed, 'conflict' => true] + $back);
    }

    /**
     * The check of each line drawn on the page that this person touched (docs/decisions.md GV4): its answers as sent (sentAnswers), the
     * stamp of the line as drawn (`b_<n>_was`: the bench stamp, then the fingerprint of the answers drawn) and its identity. A line whose
     * answers came back as drawn is left out (never written back as the page showed it). "All fine" (`fine` = the line's number, or the
     * script's `b_<n>_fine`) is the counted tick with no problem: a duty line needs its stamp answer first, and "No stamp" is not all fine.
     *
     * @return array<int, array{identity: string, was: string, sent: array<string, string>, stampReq: bool, fine: bool, overok: ?string}>
     */
    private static function answers(UiRequest $req): array
    {
        $fine = UiRequest::id($req->field('fine'));
        $out = [];
        foreach ($req->fieldsMatching('/^b_[1-9][0-9]{0,4}_present$/') as $name => $identity) {
            $no = (int) substr($name, 2, -8);
            [$was, $fp] = array_pad(explode('.', (string) ($req->field("b_{$no}_was") ?? ''), 2), 2, '');
            $stampReq = $req->field("b_{$no}_duty") !== null;
            $sent = self::sentAnswers($req, $no, $stampReq);
            $isFine = $fine === $no || $req->field("b_{$no}_fine") === '1';
            if ($isFine) {
                // (A duty line's stamp answer is asked for by lines(), from the line's own facts.)
                $sent = array_replace($sent, ['ok' => '1', 'short' => '0', 'over' => '0', 'damaged' => '0', 'wrong' => '0']
                    + ($stampReq ? ['unstamped' => '0', 'action' => '', 'evidence' => ''] : []));
            } elseif (hash_equals(self::answersFp($sent), $fp)) {
                continue; // not touched
            }
            $out[$no] = ['identity' => (string) $identity, 'was' => $was, 'sent' => $sent, 'stampReq' => $stampReq, 'fine' => $isFine,
                'overok' => $req->field("b_{$no}_overok")];
        }
        ksort($out);
        return $out;
    }

    /**
     * A line's answers as its row draws them (drawnAnswers) or as they came back (sentAnswers), in the same keys and the same plain strings:
     * checked, the problems (empty = 0), and for a duty line its stamp answer, code, items without a stamp, what to do and the proof.
     *
     * @param array<string, mixed> $l a lines() row
     * @return array<string, string>
     */
    public static function drawnAnswers(array $l, bool $stampReq): array
    {
        $a = ['ok' => $l['checked_at'] !== null ? '1' : '', 'short' => (string) (int) $l['short_units'], 'over' => (string) (int) $l['over_units'],
            'damaged' => (string) (int) $l['damaged_units'], 'wrong' => (string) (int) $l['wrong_item_units']];
        if ($stampReq) {
            $a += ['duty' => self::dutyAnswer($l) === 'unchecked' ? '' : self::dutyAnswer($l), 'code' => trim((string) ($l['stamp_code'] ?? '')), 'unstamped' => (string) (int) $l['unstamped_units'],
                'action' => (string) ($l['unstamped_action'] ?? ''), 'evidence' => trim((string) ($l['pre_october_evidence'] ?? ''))];
        }
        return $a;
    }

    /** @return array<string, string> */
    private static function sentAnswers(UiRequest $req, int $no, bool $stampReq): array
    {
        return self::answersFrom($req->post, $no, $stampReq);
    }

    /** A line's answers in a form's fields (a sent form, or the one a refused form brings back). @param array<string, mixed> $post @return array<string, string> */
    public static function answersFrom(array $post, int $no, bool $stampReq): array
    {
        $req = new class ($post) {
            /** @param array<string, mixed> $post */
            public function __construct(private readonly array $post)
            {
            }

            public function field(string $k): ?string
            {
                return is_string($this->post[$k] ?? null) ? $this->post[$k] : null;
            }
        };
        $num = static function (?string $v): string {
            $t = trim((string) ($v ?? ''));
            return $t === '' ? '0' : (string) (PoLinesFile::wholeNumber($t) ?? $t);
        };
        $a = ['ok' => $req->field("b_{$no}_ok") === '1' ? '1' : '', 'short' => $num($req->field("b_{$no}_short")), 'over' => $num($req->field("b_{$no}_over")),
            'damaged' => $num($req->field("b_{$no}_damaged")), 'wrong' => $num($req->field("b_{$no}_wrong"))];
        if ($stampReq) {
            $a += ['duty' => (string) $req->field("b_{$no}_duty"), 'code' => trim((string) ($req->field("b_{$no}_code") ?? '')),
                'unstamped' => $num($req->field("b_{$no}_unstamped")), 'action' => trim((string) ($req->field("b_{$no}_action") ?? '')),
                'evidence' => trim((string) ($req->field("b_{$no}_evidence") ?? ''))];
        }
        return $a;
    }

    /** A duty line's stamp answer from what is stored (DUTY_ANSWERS, or 'unchecked'). @param array<string, mixed> $l */
    public static function dutyAnswer(array $l): string
    {
        if (($l['stamp_on_pack'] ?? null) === null) {
            return 'unchecked';
        }
        if ((int) $l['stamp_on_pack'] === 0) {
            return 'none';
        }
        return in_array($l['stamp_type'] ?? null, ['digital', 'transitional'], true) ? (string) $l['stamp_type'] : 'yes';
    }

    /** Answers in one short fingerprint (the drawn and the sent compare by it). @param array<int|string, mixed> $answers */
    public static function answersFp(array $answers): string
    {
        return substr(sha1(json_encode(array_values($answers), JSON_THROW_ON_ERROR)), 0, 12);
    }

    /** The bench fields (GoodsReceipts::bench) of a touched line's answers: the stamp answer as stamp_on_pack and stamp_type (GV5). @param array<string, mixed> $a @return array<string, mixed> */
    private static function benchOf(array $a): array
    {
        $s = $a['sent'];
        $f = ['stamp_on_pack' => null, 'stamp_type' => null, 'stamp_code' => null, 'short_units' => $s['short'], 'over_units' => $s['over'], 'damaged_units' => $s['damaged'],
            'wrong_item_units' => $s['wrong'], 'unstamped_units' => null, 'unstamped_action' => null, 'pre_october_evidence' => null];
        if ($a['stampReq']) {
            [$on, $type] = match ($s['duty']) {
                'digital', 'transitional' => ['1', $s['duty']],
                'yes' => ['1', ''],
                'none' => ['0', ''],
                'unchecked', '' => ['', ''],
                default => [$s['duty'], ''], // not an answer: the service refuses it in words
            };
            $f = ['stamp_on_pack' => $on, 'stamp_type' => $type, 'stamp_code' => $s['code'], 'unstamped_units' => $s['unstamped'], 'unstamped_action' => $s['action'],
                'pre_october_evidence' => $s['evidence']] + $f;
        }
        return $f;
    }

    /**
     * The delivery's checklist as this person changed it (`bench_was`: its stamp as drawn, the paperwork answer drawn, the note's
     * fingerprint): only the answers changed are written (the paperwork answer names its checker, I133).
     *
     * @return array{stamp: string, header: array<string, mixed>}
     */
    private static function checklist(UiRequest $req): array
    {
        [$stamp, $paper, $noteFp] = array_pad(explode('.', (string) ($req->field('bench_was') ?? ''), 3), 3, '');
        $h = [];
        $p = $req->field('paperwork_ok');
        if ($p !== null && $p !== $paper) {
            $h['paperwork_ok'] = $p;
        }
        $n = $req->field('bench_note');
        if ($n !== null && !hash_equals(self::answersFp([trim($n)]), $noteFp)) {
            $h['bench_note'] = $n;
        }
        if ($req->field('arrived_now') === '1') {
            $h['arrived_now'] = true;
        }
        return ['stamp' => $stamp, 'header' => $h];
    }

    /**
     * The supplier invoice fields of someone who did not key the delivery (`inv_was`: the fingerprint of what was drawn): set through
     * GoodsReceipts::setInvoice only when changed (setting it keeps that person out of the delivery's review, I172).
     *
     * @return array{fields: array<string, string>, touched: bool}|null
     */
    private static function invoiceSent(UiRequest $req): ?array
    {
        $drawn = $req->field('inv_was');
        if ($drawn === null) {
            return null;
        }
        $fields = [];
        foreach (['invoice_number', 'invoice_date', 'delivery_note'] as $k) {
            if ($req->field($k) !== null) {
                $fields[$k] = (string) $req->field($k);
            }
        }
        return ['fields' => $fields, 'touched' => !hash_equals(self::answersFp(self::invoiceAnswers($fields)), $drawn)];
    }

    /** @param array<string, mixed> $v invoice_number, invoice_date, delivery_note @return list<string> */
    public static function invoiceAnswers(array $v): array
    {
        return [trim((string) ($v['invoice_number'] ?? '')), trim((string) ($v['invoice_date'] ?? '')), trim((string) ($v['delivery_note'] ?? ''))];
    }

    /** What a file of the one form is (GoodsReceipts::FILE_ROLES; a photo when the form says nothing). */
    private static function fileRole(?string $role): string
    {
        return isset(GoodsReceipts::FILE_ROLES[$role ?? '']) ? (string) $role : 'photo';
    }

    /** A photo taken from a line's panel names its line ("Line 3"), with the line's note when typed. */
    private static function photoNote(UiRequest $req, int $no): string
    {
        $note = trim((string) ($req->field("line_{$no}_note") ?? ''));
        return mb_substr($note === '' ? Words::say('GI', 'photo_of', $no) : Words::say('GI', 'found', $no, $note), 0, 255);
    }

    /** POST copy: "receive all as ordered" (the PO's outstanding lines not on the receipt yet). */
    public function copy(Context $ctx): HtmlResponse
    {
        return $this->act($ctx, function (GoodsReceipts $svc, int $id, int $version) use ($ctx): string {
            $svc->copyFromPo($ctx->caller(), $id, $version);
            return 'copied';
        });
    }

    /** The supplier's sheet (multipart `file`, `mode` append | replace, `version`): all or nothing. */
    public function import(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $version = UiRequest::id($ctx->req->field('version'));
        try {
            $file = self::upload($ctx);
            $r = $ctx->goodsReceipts()->importLines($ctx->caller(), $id, $version ?? 0, $file['path'], $file['name'], $ctx->req->field('mode') ?? '');
        } catch (CwException $e) {
            return $e->errorCode === 'version_conflict' ? $this->page($ctx, $id, 409, self::conflict($ctx, $id, 'save')) : $this->page($ctx, $id, $e->httpStatus, $e);
        }
        if ($r['errors'] !== []) {
            return $this->page($ctx, $id, 422, new CwException('import_refused', count($r['errors']) === 1 ? Words::RECEIPT_ERROR['import_refused_one']
                : Words::say('RECEIPT_ERROR', 'import_refused', count($r['errors'])), 422), null, ['importErrors' => $r['errors'], 'skipped' => $r['skipped']]);
        }
        return $this->page($ctx, $id, 200, null, self::NOTICES['imported'] . ($r['skipped'] === [] ? '' : ' ' . (count($r['skipped']) === 1
            ? Words::RECEIPT_ADDED['skipped_one'] : Words::say('RECEIPT_ADDED', 'skipped_many', count($r['skipped'])))), ['skipped' => $r['skipped']]);
    }

    /** A file for the receipt (multipart `file`, `role`, `note`): the invoice copy, a delivery note, a photo, duty evidence. */
    public function files(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        try {
            $file = self::upload($ctx);
            $ctx->goodsReceipts()->attach($ctx->caller(), $id, $file['path'], $file['name'], $ctx->req->field('role') ?? '', $ctx->req->field('note'));
        } catch (CwException $e) {
            return $this->page($ctx, $id, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url('/ui/receiving/' . $id, ['notice' => 'attached']));
    }

    /**
     * POST {id}/post: "Book in" from outside the one page (a draft's one page books in through its own form, GV3). CW-1237 (GIP2): it sends the
     * page's "the prices are right" too (`prices_ok`, none: not ticked), and the posting checks it as the one page's (GoodsReceipts::post).
     */
    public function post(Context $ctx): HtmlResponse
    {
        try {
            return $this->act($ctx, function (GoodsReceipts $svc, int $id, int $version) use ($ctx): string {
                $svc->post($ctx->caller(), $id, $version, (string) ($ctx->req->field('prices_ok') ?? ''));
                return 'posted';
            }, true);
        } catch (CwException $e) {
            if ($e->errorCode !== 'prices_unconfirmed') {
                throw $e;
            }
            return $this->page($ctx, $ctx->id(), $e->httpStatus, self::pricesRefusal($ctx, $e, Words::RECEIPT_ERROR['not_booked_lead']), null, ['pricesAsk' => true]);
        }
    }

    public function cancel(Context $ctx): HtmlResponse
    {
        return $this->act($ctx, function (GoodsReceipts $svc, int $id, int $version) use ($ctx): string {
            $svc->cancel($ctx->caller(), $id, $version, $ctx->req->field('reason') ?? '');
            return 'cancelled';
        });
    }

    /** POST reverse: a posted receipt reversed (a reversal reason, a note when it needs one): Documents::reverse. */
    public function reverse(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $reason = trim($ctx->req->field('reason_code') ?? '');
        try {
            if ($reason === '') {
                throw new CwException('reason_required', Words::RECEIPT_ERROR['reason_required'], 400);
            }
            $ctx->documents()->reverse($ctx->caller(), $id, $reason, $ctx->req->field('note'));
        } catch (CwException $e) {
            return $this->page($ctx, $id, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url('/ui/receiving/' . $id, ['notice' => 'reversed']));
    }

    // ------------------------------------------------------------------------------------------
    // The goods-in bench
    // ------------------------------------------------------------------------------------------

    /** GET /ui/receiving/bench: the draft receipts, the earliest delivery first, with how far their check got. */
    public function benchList(Context $ctx): HtmlResponse
    {
        $rows = $ctx->db->all(
            'SELECT d.id, d.status, d.external_ref, d.version, g.received_at, g.checked_at, g.paperwork_ok, s.code AS supplier_code, s.name AS supplier_name, '
            . 'p.number AS po_number, u.display_name AS created_by_name, c.display_name AS checked_by_name, '
            . '(SELECT COUNT(*) FROM grn_line l WHERE l.document_id = d.id) AS `lines`, (SELECT COUNT(*) FROM grn_line l WHERE l.document_id = d.id AND l.checked_at IS NOT NULL) AS checked_lines, '
            . '(SELECT COALESCE(SUM(dl.qty), 0) FROM document_line dl WHERE dl.document_id = d.id) AS units '
            . "FROM document d JOIN goods_receipt g ON g.document_id = d.id JOIN supplier s ON s.id = g.supplier_id LEFT JOIN document p ON p.id = g.po_document_id "
            . "LEFT JOIN staff_user u ON u.id = d.created_by LEFT JOIN staff_user c ON c.id = g.checked_by WHERE d.doc_type = 'GRN' AND d.status = 'draft' "
            . 'ORDER BY g.received_at, d.id LIMIT 200',
        );
        foreach ($rows as &$r) {
            $r['bench_state'] = self::benchState($r);
            $r['size_line'] = (int) $r['lines'] === 1 ? Words::say('RECEIVING', 'size_one', (int) $r['units'])
                : Words::say('RECEIVING', 'size_many', (int) $r['lines'], (int) $r['units']);
        }
        unset($r);
        return $ctx->page('bench_list', ['rows' => $rows], 200, ['title' => Words::MENU['bench'], 'active' => 'bench']);
    }

    /** GET /ui/receiving/{id}/bench (an old link): the check is part of the delivery's one page (docs/decisions.md GV2). */
    public function benchForm(Context $ctx): HtmlResponse
    {
        $doc = $ctx->documents()->find($ctx->id());
        if ($doc === null || $doc->docType !== 'GRN' || $doc->reversesId !== null) {
            return $ctx->error(404, 'unknown_receipt', Words::RECEIPT_ERROR['unknown_receipt']);
        }
        $from = UiRequest::id($ctx->req->param('from'));
        return HtmlResponse::redirect(Html::url('/ui/receiving/' . $doc->id, ['from' => $from !== null && $from > 1 ? $from : null]) . '#lines');
    }

    /**
     * POST /ui/receiving/{id}/bench: the older bench page's form (a page left open across the change to the one page, GV9), as before;
     * it lands on the delivery's one page. The bench check of one page of lines (b_<line>_<field>) and the delivery's checklist. A line is counted when its
     * "counted" box is ticked or one of its findings changed; unticking a counted line takes its count back (I168). The page
     * carries a stamp of each line and of the checklist as drawn: a save refused only because the desk changed something the
     * bench does not see (a price, a note) is saved again on the current version; otherwise the page is redrawn with what was
     * typed (the lines whose item or quantity changed show their new figures), nothing saved (I175).
     */
    public function bench(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $req = $ctx->req;
        $version = UiRequest::id($req->field('version'));
        if ($version === null) {
            return $ctx->error(400, 'bad_version', 'this form has no version: reload the page');
        }
        $from = max(1, UiRequest::id($req->field('from')) ?? 1);
        $svc = $ctx->goodsReceipts();
        $stored = [];
        foreach ($svc->lines($id) as $l) {
            $stored[$l['line_no']] = $l;
        }
        $drawn = [];
        $lines = [];
        foreach ($req->fieldsMatching('/^b_[1-9][0-9]{0,4}_present$/') as $name => $identity) {
            $no = (int) substr($name, 2, -8);
            $drawn[$no] = ['identity' => (string) $identity, 'was' => (string) ($req->field("b_{$no}_was") ?? '')];
            $f = [
                'stamp_on_pack' => $req->field("b_{$no}_stamp"),
                'stamp_type' => $req->field("b_{$no}_type"),
                'stamp_code' => $req->field("b_{$no}_code"),
                'short_units' => $req->field("b_{$no}_short"),
                'over_units' => $req->field("b_{$no}_over"),
                'damaged_units' => $req->field("b_{$no}_damaged"),
                'wrong_item_units' => $req->field("b_{$no}_wrong"),
                'unstamped_units' => $req->field("b_{$no}_unstamped"),
                'unstamped_action' => $req->field("b_{$no}_action"),
                'pre_october_evidence' => $req->field("b_{$no}_evidence"),
            ];
            $s = $stored[$no] ?? null;
            $ticked = $req->field("b_{$no}_ok") === '1';
            $changed = $s === null || self::benchChanged($f, $s);
            if ($ticked || $changed) {
                $lines[$no] = $f + ['over_confirmed' => $req->field("b_{$no}_overok")];
            } elseif ($s['checked_at'] !== null) {
                $lines[$no] = $f + ['checked' => false]; // unticked: the count is taken back
            }
        }
        ksort($lines);
        $header = [];
        if ($req->field('paperwork_ok') !== null) {
            $header['paperwork_ok'] = $req->field('paperwork_ok');
        }
        if ($req->field('bench_note') !== null) {
            $header['bench_note'] = $req->field('bench_note');
        }
        if ($req->field('arrived_now') === '1') {
            $header['arrived_now'] = true;
        }
        $retried = false;
        while (true) {
            try {
                $svc->bench($ctx->caller(), $id, $version, $header, $lines);
                break;
            } catch (CwException $e) {
                if ($e->errorCode !== 'version_conflict') {
                    return $this->page($ctx, $id, $e->httpStatus, $e, null, ['typed' => $req->post, 'from' => $from]);
                }
                $now = $ctx->documents()->find($id);
                $stamps = $svc->benchStamps($id);
                $same = $now !== null && $now->status === 'draft' && hash_equals($stamps['checklist'], (string) ($req->field('bench_was') ?? ''));
                $moved = [];
                foreach ($drawn as $no => $d) {
                    if (($stamps['lines'][$no] ?? '') !== $d['was']) {
                        $same = false;
                        if (($stamps['identity'][$no] ?? '') !== $d['identity']) {
                            $moved[] = $no;
                        }
                    }
                }
                if ($same && !$retried) {
                    $retried = true;
                    $version = $now->version;
                    continue;
                }
                // What was typed stays, except on lines whose item or quantity changed (their findings are for other figures).
                $typed = array_filter($req->post, static function ($k) use ($moved): bool {
                    return preg_match('/^b_([0-9]+)_/', (string) $k, $m) !== 1 || !in_array((int) $m[1], $moved, true);
                }, ARRAY_FILTER_USE_KEY);
                return $this->page($ctx, $id, 409, new CwException('version_conflict', Words::say('RECEIPT_ERROR', 'version_conflict_bench',
                    $moved === [] ? Words::RECEIPT_ERROR['bench_the_delivery'] : ReceiptPlan::lineList($moved),
                    $moved === [] ? '' : Words::say('RECEIPT_ERROR', 'bench_except', ReceiptPlan::lineList($moved))), 409), null, ['typed' => $typed, 'from' => $from]);
            }
        }
        $anchor = $lines === [] ? '' : '#line-' . array_key_last($lines);
        return HtmlResponse::redirect(Html::url('/ui/receiving/' . $id, ($from > 1 ? ['from' => $from] : []) + ['notice' => 'checked']) . $anchor);
    }

    /** POST invoice: the supplier invoice of a draft set by someone who did not key it (GoodsReceipts::setInvoice, I172). */
    public function invoice(Context $ctx): HtmlResponse
    {
        return $this->act($ctx, function (GoodsReceipts $svc, int $id, int $version) use ($ctx): string {
            $fields = [];
            foreach (['invoice_number', 'invoice_date', 'delivery_note'] as $k) {
                if ($ctx->req->field($k) !== null) {
                    $fields[$k] = $ctx->req->field($k);
                }
            }
            if ($ctx->req->field('invoice_split') === '1') {
                $fields['invoice_split'] = true; // pack PO (PO10): a later delivery on the same supplier invoice
            }
            $svc->setInvoice($ctx->caller(), $id, $version, $fields);
            return 'invoice_set';
        });
    }

    /**
     * Whether the bench fields sent for a line differ from what is stored (a change counts the line, I168).
     *
     * @param array<string, mixed> $f
     * @param array<string, mixed> $s a lines() row
     */
    private static function benchChanged(array $f, array $s): bool
    {
        $text = static fn (mixed $v): string => trim((string) ($v ?? ''));
        $num = static fn (mixed $v): string => $text($v) === '' ? '0' : (string) (PoLinesFile::wholeNumber($text($v)) ?? $text($v));
        foreach (['stamp_on_pack', 'stamp_type', 'stamp_code', 'unstamped_action', 'pre_october_evidence'] as $k) {
            if ($f[$k] !== null && $text($f[$k]) !== $text($s[$k])) {
                return true;
            }
        }
        foreach (['short_units', 'over_units', 'damaged_units', 'wrong_item_units', 'unstamped_units'] as $k) {
            if ($f[$k] !== null && $num($f[$k]) !== (string) (int) $s[$k]) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------------------------------
    // Pages
    // ------------------------------------------------------------------------------------------

    /**
     * The delivery's page: the one page (onePage()) for someone who receives goods while it is a draft, else the read-only view; also after a
     * refused form (the error shown, answered under its status). $extra: typed, q, choices, packs, price, importErrors, skipped, from, open,
     * ready.
     *
     * @param array<string, mixed> $extra
     */
    public function page(Context $ctx, int $id, int $status, ?CwException $error, ?string $notice = null, array $extra = []): HtmlResponse
    {
        $docs = $ctx->documents();
        $doc = $docs->find($id);
        if ($doc === null || $doc->docType !== 'GRN') {
            return $ctx->error(404, 'unknown_receipt', Words::RECEIPT_ERROR['unknown_receipt']);
        }
        if ($doc->reversesId !== null) {
            $doc = $docs->get($doc->reversesId);
        }
        $svc = $ctx->goodsReceipts();
        $db = $ctx->db;
        $me = $ctx->me();
        $gr = $svc->header($doc->id) ?? [];
        $canPost = Documents::mayPost($me->roles, 'GRN');
        // Goods in on one page (docs/decisions.md GV2): a delivery not booked in yet is the one page for everyone who receives goods (its
        // keyer changes everything; the others check it, set its supplier invoice and book it in); the others look at its read-only page.
        $onePage = $doc->status === 'draft' && $canPost;
        $plan = $doc->status === 'draft' ? $svc->plan($doc->id) : null;
        $supplier = $db->one('SELECT id, code, name, status FROM supplier WHERE id = ?', [(int) ($gr['supplier_id'] ?? 0)]) ?? [];
        $supplierName = (string) ($supplier['name'] ?? '');
        $lines = $this->lineRows($ctx, $doc->id, $plan);
        $products = self::products($lines);
        if ($plan !== null) {
            // The plan's own sentences, said again in the screens' words (Ui\ReceiptWords; one it does not know stays as it is).
            $plan['problems'] = array_map(static fn (array $p): array => ['message' => ReceiptWords::one((string) $p['message'], $products, $supplierName)] + $p,
                $plan['problems']);
            $plan['warnings'] = ReceiptWords::plain(array_map('strval', $plan['warnings']), $products, $supplierName);
            foreach ($lines as &$l) {
                $l['problems'] = ReceiptWords::plain(array_map('strval', $l['problems']), $products, $supplierName);
            }
            unset($l);
        }
        $names = [];
        foreach ($db->all('SELECT id, display_name FROM staff_user WHERE id IN (?, ?, ?, ?)', [$doc->createdBy ?? 0, $doc->postedBy ?? 0, $doc->cancelledBy ?? 0,
            (int) ($gr['checked_by'] ?? 0)]) as $u) {
            $names[(int) $u['id']] = (string) $u['display_name'];
        }
        $checkedLines = count(array_filter($lines, static fn (array $l): bool => $l['checked_at'] !== null));
        $data = [
            'doc' => $doc,
            'gr' => $gr,
            'supplier' => $supplier,
            'title' => self::title($doc->number, $doc->status, $supplierName),
            'po' => ($gr['po_document_id'] ?? null) === null ? null : $db->one('SELECT d.id, d.number, p.state FROM document d JOIN purchase_order p ON p.document_id = d.id WHERE d.id = ?',
                [(int) $gr['po_document_id']]),
            'lines' => $lines,
            'plan' => $plan,
            'totals' => self::totals($lines, $plan),
            'receivedLocal' => ($gr['received_at'] ?? null) === null ? '' : self::local((string) $gr['received_at']),
            // A supplier invoice's copy is shown as there, not as a link, to someone who does not read money (GV16; FilesController refuses it).
            'files' => array_map(static fn (array $f): array => $f + ['locked' => !$me->can('invoices.view') && FilesController::isInvoiceCopy($db, (int) $f['id'],
                (string) $f['kind_code'])],
                self::fileRows($db->all('SELECT f.id, f.original_name, f.mime, f.size_bytes, f.kind AS kind_code, df.role, df.attached_at FROM document_file df '
                . 'JOIN stored_file f ON f.id = df.file_id WHERE df.document_id = ? ORDER BY df.attached_at, f.id', [$doc->id]))),
            'incidents' => (new Incidents($db))->list(null, null, $doc->id),
            'changes' => DocumentsController::changes($db, $doc->id), // who keyed it and who changed or checked it (DA2)
            'error' => $error === null ? null : self::plain($error),
            'errorCode' => $error?->errorCode,
            'problems' => is_array($error?->detail['problems'] ?? null)
                ? ReceiptWords::plain(array_map('strval', array_column($error->detail['problems'], 'message')), $products, $supplierName) : [],
            'importErrors' => $extra['importErrors'] ?? [],
            'skipped' => $extra['skipped'] ?? [],
            'fileRoles' => Words::RECEIPT_FILE,
            'canPost' => $canPost,
            'canBench' => $canPost && $doc->status === 'draft',
            'people' => [
                'created' => $names[$doc->createdBy ?? 0] ?? $doc->createdActor,
                'posted' => $doc->postedBy === null ? $doc->postedActor : ($names[$doc->postedBy] ?? null),
                'cancelled' => $doc->cancelledBy === null ? null : ($names[$doc->cancelledBy] ?? null),
                'checked' => ($gr['checked_by'] ?? null) === null ? null : ($names[(int) $gr['checked_by']] ?? null),
            ],
            'benchState' => $doc->status !== 'draft' ? null : self::benchState(['checked_at' => $gr['checked_at'] ?? null, 'paperwork_ok' => $gr['paperwork_ok'] ?? null,
                'lines' => count($lines), 'checked_lines' => $checkedLines]),
            'maxMb' => intdiv(UiRequest::MAX_UPLOAD_BYTES, 1_048_576),
            // --- Pack PO (PO10, review finding 6): the number is on another delivery of the same order: "a later delivery on this invoice"
            // is offered as a second step (the /invoice form with invoice_split); and which delivery of its invoice this one is.
            'splitStep' => $doc->status === 'draft' && $canPost && $error?->errorCode === 'duplicate_invoice' && is_string($error->detail['split_po'] ?? null)
                ? ['po' => (string) $error->detail['split_po'], 'number' => (string) ($error->detail['number'] ?? '')] : null,
            'invoicePart' => (int) ($gr['invoice_part'] ?? 1),
            // --- end of pack PO
        ];
        if ($onePage) {
            return $this->onePage($ctx, $doc, $data, $status, $error, $notice, $extra);
        }
        $data['canSetInvoice'] = $canPost && $doc->status === 'draft'; // anyone who receives goods (I172, DA1); a draft for them is the one page
        // Prices and values only for someone who reads money (invoices.view; goods in does not: GV17).
        $data['prices'] = $me->can('invoices.view');
        // --- Pack C: the invoices that bill this delivery, and "Book its invoice" (the quick way) while units are left to invoice.
        $data['invoiceBook'] = self::invoiceBook($ctx, $doc);
        // CW-1152 (docs/decisions.md NI4): booked in without its supplier invoice and none bills it yet: "Invoice still to come".
        $data['invoiceToCome'] = $doc->status === 'posted' && $ctx->goodsReceipts()->invoiceToCome($doc->id);
        // --- Pack J (docs/decisions.md PJ14): a receipt made from an invoice names it, says what it did not bring, and claims it.
        $data['arrivalBox'] = ArrivalsController::receiptBox($ctx, $doc->id, $doc->status);
        return $ctx->page('receipt', $data + $this->viewData($ctx, $doc), $status, ['title' => $data['title'], 'active' => 'receiving', 'notice' => $notice]);
    }

    /**
     * The delivery on ONE page (the owner's approved design of 29 Oct 2026, Main and GI_Phone; docs/decisions.md GV2-GV7): its board state
     * in the head with "More" (copy the order, import the supplier's sheet, cancel: the keyer's), the progress strip (lines, checked, problems,
     * items in), the details (the keyer's fields, or the supplier invoice and the paperwork for someone else), the scan box, the lines as a
     * board (packs in, items, the check and the duty stamp as solid cells, "All fine" / "Problem" / "Open", the problem panel on the row), the
     * prices fold for the buying desk (invoices.view), photos and papers, the note, "Before it can be booked in" and the sticky bar. Lines are
     * shown a page at a time when they do not fit max_input_vars (GV7).
     *
     * @param array<string, mixed> $data page()'s
     * @param array<string, mixed> $extra
     */
    private function onePage(Context $ctx, Document $doc, array $data, int $status, ?CwException $error, ?string $notice, array $extra): HtmlResponse
    {
        $svc = $ctx->goodsReceipts();
        $db = $ctx->db;
        $me = $ctx->me();
        $gr = $data['gr'];
        $plan = $data['plan'];
        $all = $data['lines'];
        // Everyone on the one page (a draft, someone who receives goods) has the keyer's fields: the details, the lines, Add, copy and import,
        // not only the person who keyed it (docs/decisions.md DA1; the owner, 18 Nov 2026: "anyone who have access should be able to edit it").
        // A scanned code of a line still finds that line (the bench's way); cancelling stays the keyer's (GV17, GV22: canCancel).
        $keyer = true;
        $prices = $me->can('invoices.view');
        if (!$prices && $plan !== null) {
            // Goods in never sees a price (GV6): the warnings about one (a line at £0) are the buying desk's.
            $plan['warnings'] = array_values(array_filter($plan['warnings'], static fn (string $w): bool => !str_contains($w, '£')));
            $data['plan'] = $plan;
        }
        $count = count($all);
        $size = self::pageSize($keyer);
        $from = $count <= $size ? 1 : max(1, min($count, (int) ($extra['from'] ?? UiRequest::id($ctx->req->param('from') ?? '') ?? 1)));
        $page = array_slice($all, $from - 1, $size, true);
        $stamps = $svc->benchStamps($doc->id);
        $typed = $extra['typed'] ?? [];
        $open = (int) ($extra['open'] ?? 0);
        // A refused form drawn again (the Codex review of d18e699, finding 1, GV16): what this person did not touch is drawn as it is now;
        // what they changed keeps their words and, unless the refusal was the conflict itself (409, which they have now seen), the stamps of
        // the page they typed on, so someone else's check since is still a conflict at the next save.
        $conflict = (bool) ($extra['conflict'] ?? false);
        // Typed values of the keyer's part are drawn back only with the desk stamp and version they were typed against: after a refusal for
        // another reason, and after the bench's own conflict, which keeps them (the Codex review, round 5); a conflict of the keyer's part drops
        // them with the page's stamp and version (checksOnly), so its page is the one of now.
        $keepDrawn = is_string($typed['version'] ?? null) && UiRequest::id($typed['version']) !== null;
        $benchWas = $stamps['checklist'] . '.' . (($gr['paperwork_ok'] ?? null) === null ? '' : (string) (int) $gr['paperwork_ok']) . '.'
            . self::answersFp([trim((string) ($gr['bench_note'] ?? ''))]);
        if (isset($typed['bench_was'])) {
            [, $paper, $noteFp] = array_pad(explode('.', (string) $typed['bench_was'], 3), 3, '');
            if ((string) ($typed['paperwork_ok'] ?? '') === $paper && hash_equals(self::answersFp([trim((string) ($typed['bench_note'] ?? ''))]), $noteFp)
                && ($typed['arrived_now'] ?? '') !== '1') {
                unset($typed['paperwork_ok'], $typed['bench_note']);
            } elseif (!$conflict) {
                $benchWas = (string) $typed['bench_was'];
            }
        }
        $invWas = $keyer ? null : self::answersFp(self::invoiceAnswers(['invoice_number' => $doc->externalRef, 'invoice_date' => $gr['invoice_date'] ?? null,
            'delivery_note' => $gr['delivery_note'] ?? null]));
        if (!$keyer && isset($typed['inv_was'])) {
            if (hash_equals(self::answersFp(self::invoiceAnswers($typed)), (string) $typed['inv_was'])) {
                unset($typed['invoice_number'], $typed['invoice_date'], $typed['delivery_note']);
            } elseif (!$conflict) {
                $invWas = (string) $typed['inv_was'];
            }
        }
        // Each line's codes (the scan box finds its line by them), its check, its duty answer, what was ordered, its stamps.
        $codes = [];
        $skus = array_values(array_unique(array_map(static fn (array $l): int => (int) $l['sku_id'], $page)));
        if ($skus !== []) {
            foreach ($db->all('SELECT sku_id, barcode FROM sku_barcode WHERE is_usable = 1 AND sku_id IN (' . implode(', ', array_fill(0, count($skus), '?')) . ') ORDER BY sku_id, barcode',
                $skus) as $b) {
                $codes[(int) $b['sku_id']][] = (string) $b['barcode'];
            }
        }
        $rows = [];
        foreach ($page as $no => $l) {
            $stampReq = (bool) $l['stamp_req'];
            $was = ($stamps['lines'][$no] ?? '') . '.' . self::answersFp(self::drawnAnswers($l, $stampReq));
            $identity = $stamps['identity'][$no] ?? '';
            if (isset($typed["b_{$no}_present"])) {
                [, $typedFp] = array_pad(explode('.', (string) ($typed["b_{$no}_was"] ?? ''), 2), 2, '');
                if (($typed["b_{$no}_fine"] ?? '') !== '1' && hash_equals(self::answersFp(self::answersFrom($typed, $no, array_key_exists("b_{$no}_duty", $typed))), $typedFp)) {
                    $typed = array_filter($typed, static fn ($k): bool => !str_starts_with((string) $k, "b_{$no}_"), ARRAY_FILTER_USE_KEY);
                } elseif (!$conflict) {
                    $was = (string) ($typed["b_{$no}_was"] ?? $was);
                    $identity = (string) ($typed["b_{$no}_present"] ?? $identity);
                }
            }
            $rows[$no] = $l + [
                'check' => self::lineCheck($l, $stampReq),
                'duty' => $stampReq ? self::dutyAnswer($l) : 'not_needed',
                'ordered' => self::ordered($l, $plan['lines'][$no]['po_line'] ?? null),
                'accepted' => (int) ($l['split']['accepted'] ?? 0),
                'identity' => $identity,
                'was' => $was,
                'codes' => implode(' ', array_filter([(string) $l['sku_code'], (string) ($l['supplier_code'] ?? ''), ...($codes[(int) $l['sku_id']] ?? [])])),
                // The panel opens on the line a refusal names, a line with something to settle, and a line typed in before a refusal.
                'open' => $open === $no || $l['problems'] !== [] || self::typedProblem($typed, $no),
            ] + self::priceBox($l, $typed, (int) $no);
        }
        // CW-1237 (docs/decisions.md GIP2): the lines whose price an item is more than 10% away from their order line's, said on their line and
        // asked once over the bar ("the prices are right", its value the stamp of the gaps shown; the posting checks it, GoodsReceipts::post).
        $gapPct = $svc->priceGapPct();
        $gaps = $svc->priceGaps($doc->id, $gapPct);
        $checked = count(array_filter($all, static fn (array $l): bool => $l['checked_at'] !== null));
        $problemLines = count(array_filter($all, static fn (array $l): bool => $l['checked_at'] !== null && self::lineCheck($l, (bool) $l['stamp_req']) === 'problem'));
        $linked = false;
        foreach ($all as $l) {
            $linked = $linked || $l['po_line_no'] !== null;
        }
        $orders = [];
        if ($keyer && !$linked) {
            $orders = $svc->receivableOrders((int) ($gr['supplier_id'] ?? 0));
            if ($data['po'] !== null && !in_array((int) $data['po']['id'], array_map(static fn (array $o): int => (int) $o['id'], $orders), true)) {
                // The order it names, even when it expects nothing any more (closed, received): the select must not drop it unseen.
                array_unshift($orders, ['id' => (int) $data['po']['id'], 'number' => $data['po']['number'], 'outstanding' => 0]);
            }
        }
        $poLines = [];
        if ($keyer && $prices && $data['po'] !== null) {
            foreach ($db->all("SELECT pl.line_no, dl.qty, pl.received_units, s.code, s.name FROM po_line pl JOIN document_line dl ON dl.document_id = pl.document_id "
                . "AND dl.line_no = pl.line_no LEFT JOIN sku s ON s.id = dl.sku_id WHERE pl.document_id = ? AND pl.kind = 'item' ORDER BY pl.line_no", [(int) $data['po']['id']]) as $p) {
                $poLines[(int) $p['line_no']] = Words::say('RECEIPT', 'po_line_option', (int) $p['line_no'], (string) ($p['name'] ?? $p['code']),
                    max(0, (int) $p['qty'] - (int) $p['received_units']));
            }
        }
        $todayUk = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d');
        $hasInvoice = (bool) ($plan['header']['has_invoice_file'] ?? false);
        $benchState = (string) $data['benchState'];
        $state = match ($benchState) {
            'done' => 'ready',
            'refused' => 'refused',
            'todo' => 'todo',
            default => 'checking',
        };
        $arrival = ArrivalsController::receiptBox($ctx, $doc->id, $doc->status);
        $refusedPost = ($extra['ready'] ?? false) || ($error !== null && is_array($error->detail['problems'] ?? null));
        $backdateField = (bool) ($plan['header']['backdated'] ?? false) || (int) ($gr['paper_sheet'] ?? 0) === 1 || ($gr['backdate_reason'] ?? null) !== null;
        // The lines added in the page and not saved yet (a refusal draws them again, every one, with its words on its row: KG6, GW6); the
        // keyer's only, as Add is. The refusal's row: 'line:N' or 'new:J' (DocGrid::rowOf).
        $new = $keyer ? DocGrid::read($typed[DocGrid::FIELD] ?? null, GoodsReceipts::MAX_LINES, false) : [];
        $gridBad = is_string($extra['gridBad'] ?? null) ? (string) $extra['gridBad'] : null;
        $sentKey = (string) ($typed[FormOnce::FIELD] ?? '');
        // A refused form drawn again says at once which checks typed on it cannot be drawn again, their line removed meanwhile (the Codex review
        // of the draft-anyone branch, round 4): before this page's line count replaces the one it was typed on, so it is never lost unsaid.
        // (After the conflict itself, checksOnly() and conflict() have said it.)
        // (Also a page drawn again with choices to pick from and no refusal: round 5.)
        if ($typed !== [] && !$conflict) {
            $lost = self::lostChecks(self::withFine($typed, $ctx->req), $all);
            if ($lost !== []) {
                $data['error'] = trim((string) ($data['error'] ?? '') . ' ' . Words::say('DRAFT', 'lost_checks', ReceiptPlan::lineList($lost)));
            }
        }
        // The page's values, its version and its stamps are of one moment (round 4): page() read the delivery, its lines and its header, the
        // stamps were taken since; a save that landed meanwhile moved the version, and the page is drawn again (at most twice more), so a form
        // never carries older values under a newer stamp.
        $deskStamp = $keepDrawn ? (is_string($typed['stamp'] ?? null) ? $typed['stamp'] : '') : $svc->deskStamp($doc->id);
        if ((int) $db->value('SELECT version FROM document WHERE id = ?', [$doc->id]) !== $doc->version) {
            if ((int) ($extra['redrawn'] ?? 0) < 2) {
                return $this->page($ctx, $doc->id, $status, $error, $notice, ['redrawn' => (int) ($extra['redrawn'] ?? 0) + 1] + $extra);
            }
            $deskStamp = ''; // still moving after three draws: no stamp, so this form's next save is the conflict, never saved over (round 5)
        }
        return $ctx->page('receipt_edit', $data + [
            'fixes' => $refusedPost && $plan !== null ? self::fixes($plan, $rows, $backdateField, $doc->id) : [],
            'keyer' => $keyer,
            'prices' => $prices,
            'rows' => $rows,
            'count' => $count,
            'from' => $from,
            'pageSize' => $size,
            'paged' => $count > $size,
            'state' => $state,
            'progress' => ['lines' => $count, 'checked' => $checked, 'problems' => $problemLines, 'in' => (int) ($plan['totals']['accepted'] ?? 0),
                'of' => (int) ($plan['totals']['units'] ?? 0)],
            'left' => $count - $checked,
            'typed' => $typed,
            'choices' => $extra['choices'] ?? null,
            'q' => $extra['q'] ?? '',
            'packs' => (int) ($extra['packs'] ?? 1),
            'price' => (string) ($extra['price'] ?? ''),
            // A form refused for another reason (not the conflict itself) is drawn again on the desk stamp and the version of the page it was
            // typed on: its keyer's values are that page's, so a change by someone else since is still a conflict at the next save, never
            // saved over (the Codex review of the draft-anyone branch, round 2; DA3). After the conflict, the page as it is now.
            // (A form made by hand sent no stamp: none, so any change of the keyer's part since is a conflict: the Codex review, round 3.)
            'stamp' => $deskStamp,
            'formVersion' => $keepDrawn ? (int) UiRequest::id((string) $typed['version']) : $doc->version,
            'benchWas' => $benchWas,
            'invWas' => $invWas,
            'refusedPost' => $refusedPost,
            'reaches' => $prices ? self::reaches($this->receiptSites($ctx)) : '',
            'poLines' => $poLines,
            'suppliers' => $keyer && $all === [] ? $db->all("SELECT id, code, name, status FROM supplier WHERE status <> 'inactive' ORDER BY name, id") : [],
            'orders' => $orders,
            'linked' => $linked,
            'modeChoices' => GoodsReceipts::MODE_CHOICES,
            'refusal' => (bool) ($plan['header']['refusal_regime'] ?? true),
            'receivedToday' => ($plan['header']['received_uk'] ?? $todayUk) === $todayUk,
            'receivedDay' => (string) ($plan['header']['received_day'] ?? ''),
            'backdated' => (bool) ($plan['header']['backdated'] ?? false),
            'actions' => Words::UNSTAMPED_ACTION,
            'duties' => self::DUTY_ANSWERS,
            'fileRole' => $hasInvoice ? 'photo' : 'supplier_invoice',
            'maxBytes' => UiRequest::MAX_UPLOAD_BYTES,
            // One save's limits, PHP's own (GV19): its whole size and its number of files (one kept back: a request at the limit may have lost one).
            'postMax' => UiRequest::postMaxBytes(),
            'postMaxMb' => intdiv(UiRequest::postMaxBytes(), 1_048_576),
            'maxFiles' => UiRequest::maxFileUploads(),
            'canCancel' => $svc->mayCancel($me->id, $me->roles, $doc->id),
            'arrival' => $arrival,
            'canCopy' => $keyer && $data['po'] !== null,
            // The grid (docs/decisions.md GW): the new lines typed, drawn again; their one field; the save's FormOnce key (a refused save stored
            // nothing, so its key is drawn again; a page drawn after a save gets a new one); the row a refusal is about and its words.
            'newRows' => DocGrid::rows($db, $new),
            'newJson' => DocGrid::json($new),
            'formKey' => $keyer ? (preg_match('/^[0-9a-f]{32}$/D', $sentKey) === 1 ? $sentKey : FormOnce::newKey()) : null,
            'gridBad' => $gridBad,
            'gridBadText' => $gridBad === null || $error === null ? null : self::plain($error),
            'maxPacks' => PoMath::MAX_PACKS,
            'gridKeys' => $keyer ? ['tab', 'updown', 'new', 'del', 'undo', 'save'] : ['tab', 'scan', 'save'],
            'pageNotice' => $notice, // also the form's (data-gi-notice): a save without reload says it (GW7)
            'priceGaps' => self::priceGapWords($gaps, $prices, false, $gapPct),
            'priceGapLines' => self::priceGapWords($gaps, $prices, true, $gapPct),
            'priceGapPct' => $gapPct,
            'pricesStamp' => GoodsReceipts::priceGapsStamp($gaps),
            'pricesAsk' => (bool) ($extra['pricesAsk'] ?? false),
        ], $status, ['title' => $data['title'], 'active' => 'receiving', 'notice' => $notice]);
    }

    /**
     * What stops booking in, each as a short line to its field (the coordinator's Chrome check of d18e699; docs/decisions.md GV14): the
     * supplier invoice number and Paperwork (labels: a press focuses the field), the invoice copy (a link to the file field), the lines not
     * checked yet and a line's duty stamp (to its row, or its select when drawn), the reason it is keyed late; any other problem in the
     * plan's own words, to its line when it names one.
     *
     * A line of another page is linked to that page (`?from=` the line, then the line: the Codex review of 5c070f8, GV21).
     *
     * @param array<string, mixed> $plan page()'s plan (problems in the screens' words)
     * @param array<int, array<string, mixed>> $rows the lines drawn on this page
     * @return list<array{text: string, for: ?string, href: ?string}>
     */
    public static function fixes(array $plan, array $rows, bool $backdateField, int $docId = 0): array
    {
        $out = [];
        $unchecked = array_map('intval', (array) ($plan['header']['unchecked'] ?? []));
        $to = static fn (int $n): string => isset($rows[$n]) ? '#line-' . $n : Html::url('/ui/receiving/' . $docId, ['from' => $n > 1 ? $n : null]) . '#line-' . $n;
        $lines = static fn (): array => ['text' => Words::say('GI', 'fix_lines', ReceiptPlan::lineList($unchecked)), 'for' => null, 'href' => $to($unchecked[0])];
        $seen = [];
        foreach ($plan['problems'] as $p) {
            $code = (string) ($p['code'] ?? '');
            $line = isset($p['line']) ? (int) $p['line'] : null;
            $fix = match ($code) {
                'invoice_number_required' => [['text' => Words::GI['fix_invoice_number'], 'for' => 'gi-invoice', 'href' => null]],
                'invoice_file_required' => [['text' => Words::GI['fix_invoice_file'], 'for' => null, 'href' => '#gi-file']],
                // CW-1152 (NI7): without the invoice number, the delivery note or page number
                'delivery_ref_required' => [['text' => Words::GI['fix_delivery_ref'], 'for' => 'gi-delivery-note', 'href' => null]],
                'bench_check_required' => [['text' => Words::GI['fix_paperwork'], 'for' => 'gi-paperwork', 'href' => null], ...($unchecked === [] ? [] : [$lines()])],
                'paperwork_not_credible' => [['text' => Words::GI['fix_paperwork_no'], 'for' => 'gi-paperwork', 'href' => null]],
                'line_not_checked' => $unchecked === [] ? [] : [$lines()],
                'stamp_check_required', 'stamp_type_required' => [['text' => Words::say('GI', 'fix_duty', (int) $line), 'for' => isset($rows[$line]) ? 'gi-duty-' . $line : null,
                    'href' => isset($rows[$line]) ? null : $to((int) $line)]],
                'backdate_reason_required' => [['text' => Words::GI['fix_backdate'], 'for' => $backdateField ? 'gi-backdate' : null, 'href' => $backdateField ? null : '#gi-more']],
                default => [['text' => (string) $p['message'], 'for' => null, 'href' => $line === null ? null : $to($line)]],
            };
            foreach ($fix as $f) {
                if (!isset($seen[$f['text']])) {
                    $seen[$f['text']] = true;
                    $out[] = $f;
                }
            }
        }
        return $out;
    }

    /** A line's check on the page: not checked, checked, or checked with a problem (something short, over, damaged, wrong or without a stamp). @param array<string, mixed> $l */
    public static function lineCheck(array $l, bool $stampReq): string
    {
        if ($l['checked_at'] === null) {
            return 'todo';
        }
        $problem = (int) $l['short_units'] + (int) $l['over_units'] + (int) $l['damaged_units'] + (int) $l['wrong_item_units'] + (int) $l['unstamped_units'] > 0
            || ($stampReq && ($l['stamp_on_pack'] ?? null) !== null && (int) $l['stamp_on_pack'] === 0);
        return $problem ? 'problem' : 'done';
    }

    /**
     * What the order's line asked for, in this line's packs when it is the same pack (else in items): ['packs' => n] or ['items' => n], or
     * null for a line not against the order.
     *
     * @param array<string, mixed> $l
     * @param array<string, mixed>|null $po the plan's po_line
     * @return array{packs?: int, items?: int}|null
     */
    private static function ordered(array $l, ?array $po): ?array
    {
        if ($po === null || ($po['kind'] ?? 'item') !== 'item') {
            return null;
        }
        $upp = (int) $po['units_per_pack'];
        $qty = (int) $po['qty'];
        return $upp === (int) $l['units_per_pack'] && $upp > 0 && $qty % $upp === 0 ? ['packs' => intdiv($qty, $upp)] : ['items' => $qty];
    }

    /** Whether a refused form typed a problem on line $no (its panel opens again). @param array<string, mixed> $typed */
    private static function typedProblem(array $typed, int $no): bool
    {
        foreach (['short', 'over', 'damaged', 'wrong', 'unstamped'] as $k) {
            $v = trim((string) ($typed["b_{$no}_{$k}"] ?? ''));
            if ($v !== '' && $v !== '0') {
                return true;
            }
        }
        return ($typed["b_{$no}_duty"] ?? null) === 'none';
    }

    /**
     * Pack C (docs/decisions.md PC17): a posted delivery's supplier invoices (number, match) and, for someone who books invoices while
     * the delivery has units left to invoice, the form of "Book its invoice"; null for a delivery not posted or a reader of no invoices.
     *
     * @return array{invoices: list<array<string, mixed>>, left: int, formKey: ?string}|null
     */
    private static function invoiceBook(Context $ctx, \CW\Documents\Document $doc): ?array
    {
        $me = $ctx->me();
        if ($doc->status !== 'posted' || $doc->isReversal() || !$me->can('invoices.view')) {
            return null;
        }
        $invoices = $ctx->db->all("SELECT DISTINCT d.id, d.number, si.match_state FROM sinv_line sl JOIN supplier_invoice si ON si.document_id = sl.document_id "
            . "AND si.kind = 'invoice' JOIN document d ON d.id = sl.document_id AND d.status = 'posted' WHERE sl.grn_document_id = ? ORDER BY d.id", [$doc->id]);
        $left = 0;
        foreach ((new \CW\Invoices\InvoiceMatch($ctx->db))->receiptFacts([$doc->id]) as $f) {
            $left += max(0, $f['accepted'] - $f['returned'] - $f['invoiced_elsewhere']);
        }
        $canBook = $left > 0 && \CW\Documents\Documents::mayPost($me->roles, 'SINV');
        return ['invoices' => $invoices, 'left' => $left, 'formKey' => $canBook ? FormOnce::newKey() : null];
    }

    /** "GRN-000001 – Elux Wholesale"; "Delivery from Elux Wholesale (not booked in yet)" for a draft; "Delivery from …" for one cancelled before. */
    public static function title(?string $number, string $status, string $supplier): string
    {
        if ($number !== null) {
            return Words::say('RECEIPT', 'title', $number, $supplier);
        }
        return Words::say('RECEIPT', $status === 'draft' ? 'title_draft' : 'title_plain', $supplier);
    }

    /**
     * Which websites the editor's selling mode reaches, in a sentence (a website whose stock link is not on yet is named so).
     *
     * @param list<array{code: string, name: string, writer: bool}> $sites
     */
    public static function reaches(array $sites): string
    {
        if ($sites === []) {
            return Words::RECEIPT['reaches_none'];
        }
        return Words::say('RECEIPT', 'reaches', Words::andList(array_map(static fn (array $s): string => $s['writer'] ? $s['name'] : Words::say('RECEIPT', 'reaches_off', $s['name']),
            $sites)));
    }

    /** @param array<int, array<string, mixed>> $lines @return array<string, string> CW number => product name (Ui\ReceiptWords names the products) */
    private static function products(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            if ($l['sku_code'] !== null) {
                $out[(string) $l['sku_code']] = (string) $l['sku_name'];
            }
        }
        return $out;
    }

    /**
     * The files as the page shows them: what each is in words, its kind ("PDF", "Photo (JPEG)") and size ("12 KB").
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function fileRows(array $rows): array
    {
        return array_map(static fn (array $f): array => $f + [
            'role_word' => Words::of('RECEIPT_FILE', (string) $f['role']),
            'kind' => match ((string) ($f['mime'] ?? '')) {
                'application/pdf' => Words::RECEIPT['kind_pdf'],
                'image/jpeg' => Words::RECEIPT['kind_jpeg'],
                'image/png' => Words::RECEIPT['kind_png'],
                default => Words::RECEIPT['kind_other'],
            },
            'size' => Html::size((int) ($f['size_bytes'] ?? 0)),
        ], $rows);
    }

    /**
     * The websites a receipt's selling mode reaches (site_writer.receipt_mode_sites, I152), with whether their stock link is on
     * (the site stock writer on and the website connection live): the editor says so beside the mode column.
     *
     * @return list<array{code: string, name: string, writer: bool}>
     */
    private function receiptSites(Context $ctx): array
    {
        $ids = array_keys((new \CW\SiteWriter\SiteModes($ctx->db))->receiptChannels($ctx->settings()));
        if ($ids === []) {
            return [];
        }
        // The stock link is on when both switches are: the site writer and the website connection live (as on the product page).
        return array_map(static fn (array $r): array => ['code' => (string) $r['code'], 'name' => (string) $r['name'],
            'writer' => (int) $r['site_writer'] === 1 && (string) $r['mode'] === 'live'],
            $ctx->db->all('SELECT code, name, mode, site_writer FROM channel WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY id', $ids));
    }

    /** What each file of a delivery is (the upload's choice; the words of GoodsReceipts::FILE_ROLES). */
    public const FILE_ROLE_LABELS = Words::RECEIPT_FILE;
    /** Why a line gives its product that selling mode (the words of SellingModes' sources). */
    public const MODE_SOURCES = Words::MODE_SOURCE;

    /**
     * The services' refusals of these pages in words, by error code (the model of ReviewController::plain): the kernel's own codes
     * take Words::ERROR, the deliveries' RECEIPT_ERROR; a refused posting says how many things to settle (they are listed under
     * "Before it can be booked in"); a code without words shows the service's message as a sentence, then "Nothing was saved.".
     * The services' messages themselves are unchanged (they reach the tests and the logs).
     */
    public static function plain(CwException $e): string
    {
        $code = $e->errorCode;
        $problems = is_array($e->detail['problems'] ?? null) ? count($e->detail['problems']) : 0;
        $x = [];
        return match (true) {
            // The page's own refusals are made in words already.
            in_array($code, ['scan_pending', 'not_found', 'import_refused', 'choose_supplier', 'reason_required', 'fine_needs_stamp', 'fine_no_stamp', 'not_booked',
                'too_many_files', 'files_too_big', 'grid_packs', 'prices_unconfirmed'], true)
                => $e->getMessage(),
            $code === 'version_conflict' && (($e->detail['said'] ?? false) === true
                || in_array($e->getMessage(), [Words::RECEIPT_ERROR['version_conflict'], Words::RECEIPT_ERROR['version_conflict_choice']], true)
                || str_starts_with($e->getMessage(), (string) strstr(Words::RECEIPT_ERROR['version_conflict_bench'], '(', true))) => $e->getMessage(),
            $code === 'version_conflict' => Words::RECEIPT_ERROR['version_conflict_choice'],
            $problems === 1 => Words::RECEIPT_ERROR['not_ready_one'],
            $problems > 1 => Words::say('RECEIPT_ERROR', 'not_ready', $problems),
            $code === 'too_large' => Words::say('RECEIPT_ERROR', 'too_large', intdiv(UiRequest::MAX_UPLOAD_BYTES, 1_048_576)),
            $code === 'too_many_rows' => Words::say('RECEIPT_ERROR', 'too_many_rows', \CW\Receiving\ReceiptLinesFile::MAX_ROWS),
            $code === 'note_required' => Words::noteRequired($e->detail),
            $code === 'duplicate_invoice' && preg_match('/^this supplier\'s invoice (\S+) is already on (.+?): a supplier invoice is received once/s', $e->getMessage(), $x) === 1
                => Words::say('RECEIPT_ERROR', 'duplicate_invoice', $x[1], ReceiptWords::receiptLabel($x[2])),
            $code === 'invoice_copy_elsewhere' && preg_match('/^this file is already the supplier invoice of (.+?): a supplier\'s invoice is received once/s', $e->getMessage(), $x) === 1
                => Words::say('RECEIPT_ERROR', 'invoice_copy_elsewhere', ReceiptWords::receiptLabel($x[1])),
            $code === 'bad_field' && ($e->detail['field'] ?? null) === 'status' => Words::RECEIPT_ERROR['bad_status'],
            $code === 'bad_field' && ($e->detail['field'] ?? null) === 'note' => Words::RECEIPT_ERROR['note_length'],
            isset(Words::RECEIPT_ERROR[$code]) && !str_contains(Words::RECEIPT_ERROR[$code], '%') => Words::RECEIPT_ERROR[$code],
            isset(Words::ERROR[$code]) && !str_contains(Words::ERROR[$code], '%') => Words::ERROR[$code],
            isset(Words::ARRIVAL_ERROR[$code]) => Words::ARRIVAL_ERROR[$code], // pack J, CW-1155: the claim and the rest refused on a receipt's page
            default => Words::say('BUY_ERROR', 'other', PurchaseOrdersController::sentence($e->getMessage())),
        };
    }

    /**
     * The lines as the pages draw them: the document and receipt line, the item, stock now, and the plan's view of it (draft) or what
     * the posting booked (posted).
     *
     * @param array<string, mixed>|null $plan
     * @return array<int, array<string, mixed>> line_no => row
     */
    private function lineRows(Context $ctx, int $id, ?array $plan): array
    {
        $rows = $ctx->db->all(
            'SELECT dl.line_no, dl.sku_id, dl.qty, dl.unit_cost, dl.amount, dl.description, g.*, s.code AS sku_code, s.name AS sku_name, s.merged_into_sku_id '
            . 'FROM document_line dl JOIN grn_line g ON g.document_id = dl.document_id AND g.line_no = dl.line_no LEFT JOIN sku s ON s.id = dl.sku_id '
            . 'WHERE dl.document_id = ? ORDER BY dl.line_no',
            [$id],
        );
        $stock = $ctx->goodsReceipts()->stockNow(array_map(static fn (array $r): int => (int) $r['sku_id'], $rows));
        // CW-1279 (BWS11): the bond's name for "<bond>: N" beside a line's stock (where it is)
        $bondName = (\CW\Bond\BondService::bondWarehouse($ctx->db) ?? ['name' => null])['name'];
        $out = [];
        foreach ($rows as $r) {
            $no = (int) $r['line_no'];
            $p = $plan['lines'][$no] ?? null;
            $r['units'] = (int) $r['packs'] * (int) $r['units_per_pack'];
            $r['pack_label'] = PurchaseOrdersController::pack((string) $r['purchase_unit'], (int) $r['units_per_pack']);
            $r['packs_text'] = self::packsText((int) $r['packs'], (string) $r['purchase_unit'], (int) $r['units_per_pack']);
            $r['price'] = PoMath::price((string) $r['pack_price']);
            $r['net'] = PoMath::money(PoMath::e2((string) $r['amount']));
            $r['stock'] = ($stock[(int) $r['sku_id']] ?? ['on_hand' => 0, 'available' => 0, 'bond' => 0]) + ['bond_name' => $bondName];
            if ($p !== null) {
                $r['split'] = $p['split'];
                $r['stamp_req'] = $p['stamp_required'];
                $r['duty_unknown'] = $p['duty_unknown'];
                $r['mode_default'] = SellingModes::resolve($p['mode_current'], 'default', self::fallback($ctx));
                $r['mode_now'] = $p['mode_current']['mode'];
                $r['mode_resolved'] = $p['mode'];
                $r['duty_text'] = $p['expected_duty_pence'] === null ? null : ReceiptMath::money($p['expected_duty_pence']);
                $r['problems'] = $p['problems'];
                $r['warnings'] = $p['warnings'];
            } else {
                $r['split'] = ['accepted' => (int) $r['accepted_units'], 'verify' => (int) $r['verify_units'], 'quarantine' => (int) $r['quarantine_units'],
                    'refused' => (int) $r['refused_units'], 'short' => (int) $r['short_units'], 'po_units' => (int) $r['po_units']];
                $r['stamp_req'] = $r['stamp_required'] === null ? null : (int) $r['stamp_required'] === 1;
                $r['duty_unknown'] = false;
                $r['mode_default'] = null;
                $r['mode_now'] = null;
                $r['mode_resolved'] = $r['mode_source'] === null ? null : ['mode' => $r['selling_mode'] === null ? Words::RECEIPT['mode_kept'] : (string) $r['selling_mode'],
                    'source' => (string) $r['mode_source']];
                $r['duty_text'] = $r['expected_duty'] === null ? null : Html::money((string) $r['expected_duty']);
                $r['problems'] = [];
                $r['warnings'] = [];
            }
            $r['went'] = self::went($r['split']);
            $r['findings'] = self::findings($r);
            $out[$no] = $r;
        }
        return $out;
    }

    /** "13 into stock, 2 set aside to check" (where a line's items went, or will go). @param array<string, int> $split */
    public static function went(array $split): string
    {
        $parts = [];
        foreach (['accepted' => 'went_stock', 'verify' => 'went_aside', 'quarantine' => 'went_quarantine', 'refused' => 'went_refused', 'short' => 'went_short'] as $k => $word) {
            if ((int) ($split[$k] ?? 0) > 0) {
                $parts[] = Words::say('RECEIPT', $word, (int) $split[$k]);
            }
        }
        return $parts === [] ? Words::say('RECEIPT', 'went_stock', 0) : implode(', ', $parts);
    }

    /** What the bench found on a line: "short 2, damaged 1" ('' when nothing). @param array<string, mixed> $l */
    private static function findings(array $l): string
    {
        $parts = [];
        foreach (['short_units' => 'finding_short', 'over_units' => 'finding_over', 'damaged_units' => 'finding_damaged', 'wrong_item_units' => 'finding_wrong',
            'unstamped_units' => 'finding_unstamped'] as $k => $word) {
            if ((int) ($l[$k] ?? 0) > 0) {
                $parts[] = Words::say('RECEIPT', 'finding', Words::RECEIPT[$word], (int) $l[$k]);
            }
        }
        if ((int) ($l['unstamped_units'] ?? 0) > 0 && ($l['unstamped_action'] ?? null) !== null) {
            $parts[count($parts) - 1] .= ' (' . mb_strtolower(Words::of('UNSTAMPED_ACTION', (string) $l['unstamped_action'])) . ')';
        }
        return implode(', ', $parts);
    }

    /** "2 boxes of 10", "1 case of 5", "12 items" (each). */
    public static function packsText(int $packs, string $unit, int $upp): string
    {
        if ($upp === 1 && in_array($unit, ['each', 'unit'], true)) {
            return Words::say('RECEIPT_ADDED', $packs === 1 ? 'unit_one' : 'unit_many', $packs);
        }
        if (in_array($unit, ['each', 'unit', ''], true)) {
            $unit = 'pack'; // "each" of a pack of 5 reads as nonsense
        }
        $plural = $packs === 1 ? $unit : (preg_match('/(s|x|z|ch|sh)$/i', $unit) === 1 ? $unit . 'es'
            : (preg_match('/[^aeiou]y$/i', $unit) === 1 ? substr($unit, 0, -1) . 'ies' : $unit . 's'));
        return Words::say('RECEIPT_ADDED', 'pack_of', $packs, $plural, $upp);
    }

    private static function fallback(Context $ctx): string
    {
        $s = $ctx->settings();
        return $s->has('receiving.mode_after_out_of_stock') ? (string) $s->get('receiving.mode_after_out_of_stock') : 'From-Warehouse';
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, mixed>|null $plan
     * @return array<string, mixed>
     */
    private static function totals(array $lines, ?array $plan): array
    {
        $t = ['lines' => count($lines), 'units' => 0, 'accepted' => 0, 'verify' => 0, 'quarantine' => 0, 'refused' => 0, 'short' => 0, 'net_e2' => 0];
        foreach ($lines as $l) {
            $t['units'] += $l['units'];
            foreach (['accepted', 'verify', 'quarantine', 'refused', 'short'] as $k) {
                $t[$k] += (int) ($l['split'][$k] ?? 0);
            }
            $t['net_e2'] += PoMath::e2((string) $l['amount']);
        }
        $t['net'] = PoMath::money($t['net_e2']);
        $t['duty'] = $plan === null ? null : ReceiptMath::money((int) $plan['totals']['expected_duty_pence']);
        $t['size'] = $t['lines'] === 1 ? Words::say('RECEIPT', 'size_one', $t['units']) : Words::say('RECEIPT', 'size_many', $t['lines'], $t['units']);
        return $t;
    }

    /**
     * What the read-only view adds: the reversal, the review tasks as sentences and the reviewer's box (its two answers and what
     * each does, or why this person may not decide), the reversal form.
     *
     * @return array<string, mixed>
     */
    private function viewData(Context $ctx, Document $doc): array
    {
        $db = $ctx->db;
        $me = $ctx->me();
        $rev = $db->one("SELECT * FROM document WHERE reverses_id = ? AND status <> 'cancelled'", [$doc->id]);
        $revDoc = $rev === null ? null : Document::fromRow($rev);
        $ids = array_values(array_filter([$doc->id, $revDoc?->id]));
        $tasks = $db->all('SELECT t.*, o.display_name AS opened_by_name, x.display_name AS decided_by_name FROM review_task t LEFT JOIN staff_user o ON o.id = t.opened_by '
            . "LEFT JOIN staff_user x ON x.id = t.decided_by WHERE t.subject_type = 'document' AND t.subject_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY t.id',
            $ids);
        $now = gmdate('Y-m-d H:i:s');
        // A rejected review reverses the receipt; its order closed meanwhile stays closed while something of it is still delivered
        // (pack PO, PO8: it was refused, I176 (1)): the box says so before the reviewer presses reject.
        $poClosed = $doc->status === 'posted' && ($po = $db->one('SELECT d.number, p.state FROM goods_receipt g JOIN document d ON d.id = g.po_document_id '
            . 'JOIN purchase_order p ON p.document_id = d.id WHERE g.document_id = ?', [$doc->id])) !== null && $po['state'] === 'closed'
            && (int) $db->value('SELECT COALESCE(SUM(po_units), 0) FROM grn_line WHERE document_id = ?', [$doc->id]) > 0 ? (string) $po['number'] : null;
        $decide = [];
        foreach ($tasks as &$t) {
            $t['overdue'] = $t['state'] === 'open' && (string) $t['due_at'] < $now;
            $isReversal = (int) $t['subject_id'] !== $doc->id;
            $t['of'] = Words::RECEIPT[$isReversal ? 'of_reversal' : 'of_delivery'];
            if ($t['state'] === 'open' && ($me->can('documents.review') || $me->can('documents.approve'))) {
                $subject = $isReversal ? $revDoc : $doc;
                $no = $subject === null ? null : $ctx->documents()->refusalFor($me->id, $me->roles, $subject, (string) $t['kind']);
                $decide[] = [
                    'task' => $t,
                    'refusal' => $subject === null ? null : self::refusal($no, $subject, $me->id),
                    'reversal' => $isReversal,
                    'title' => Words::RECEIPT[$isReversal ? 'check_reversal_title' : 'check_title'],
                    'text' => Words::say('RECEIPT', $isReversal ? 'check_text_reversal' : 'check_text', Html::when((string) $t['opened_at']),
                        (string) ($t['opened_by_name'] ?? ''), Html::when((string) $t['due_at'])),
                    'poClosed' => !$isReversal ? $poClosed : null,
                ];
            }
        }
        unset($t);
        $canPost = Documents::mayPost($me->roles, 'GRN');
        return [
            'reversal' => $revDoc,
            'tasks' => $tasks,
            'decide' => $decide,
            'reverseReasons' => $canPost && $doc->status === 'posted' && $revDoc === null
                ? $db->all("SELECT code, label, needs_note FROM reason_code WHERE FIND_IN_SET('reversal', applies_to) > 0 AND system_only = 0 AND is_active = 1 "
                    . "AND code NOT IN ('po_amended', 'supplier_cannot_supply', 'not_needed') ORDER BY sort_order, code") : [],
            'canAttach' => $canPost && $doc->status !== 'cancelled',
            'canPostDraft' => $canPost && $doc->status === 'draft',
            'canResolve' => $me->can('incidents.resolve'),
        ];
    }

    /**
     * Why this person may not decide a delivery's check, in words: their own booking in or keying (RECEIPT's words), their bench
     * check or the invoice they set (ReviewInvolvement, I133, I172), else the refusal by its code (Words::refusal).
     *
     * @param array{code: string, message: string}|null $no Documents::refusalFor
     */
    private static function refusal(?array $no, Document $subject, int $me): ?string
    {
        if ($no === null) {
            return null;
        }
        if ($no['code'] !== 'own_document') {
            return Words::refusal($no);
        }
        return match (true) {
            $subject->postedBy === $me => Words::RECEIPT['refusal_posted'],
            $subject->createdBy === $me || $subject->submittedBy === $me => Words::RECEIPT['refusal_created'],
            str_contains($no['message'], 'goods-in bench') => Words::RECEIPT['refusal_bench'],
            str_contains($no['message'], 'supplier invoice') => Words::RECEIPT['refusal_invoice'],
            default => Words::refusal($no),
        };
    }

    /**
     * A POST that carries the version the page was drawn with; $fn returns the notice key.
     *
     * @param \Closure(GoodsReceipts, int, int): string $fn
     */
    private function act(Context $ctx, \Closure $fn, bool $pricesOut = false): HtmlResponse
    {
        $id = $ctx->id();
        $version = UiRequest::id($ctx->req->field('version'));
        if ($version === null) {
            return $ctx->error(400, 'bad_version', 'this form has no version: reload the page');
        }
        try {
            $notice = $fn($ctx->goodsReceipts(), $id, $version);
        } catch (CwException $e) {
            if ($pricesOut && $e->errorCode === 'prices_unconfirmed') {
                throw $e; // post(): said in its reader's words
            }
            if ($e->errorCode === 'version_conflict') {
                return $this->page($ctx, $id, 409, new CwException('version_conflict', Words::RECEIPT_ERROR['version_conflict_choice'], 409));
            }
            return $this->page($ctx, $id, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url('/ui/receiving/' . $id, ['notice' => $notice]));
    }

    /**
     * The delivery's lines with the edits of the page's rows applied (rows $from..$to; the other pages' lines as they are, GV7): packs (0
     * removes the line), pack price, units per pack (a line without a supplier item), PO line, selling mode, note. A field the page did
     * not draw (the prices, for someone who does not see them) keeps the line's value: CW-1237 (GIP5) the prices ($prices false: the person
     * does not read money, invoices.view) are not read even when a form made by hand sends them.
     *
     * @param list<array<string, mixed>> $current
     * @return list<array<string, mixed>>
     */
    private static function editedLines(UiRequest $req, array $current, int $count, int $from = 1, ?int $to = null, bool $prices = false): array
    {
        if ($count !== count($current)) {
            throw new CwException('version_conflict', 'the lines changed since this page was drawn', 409);
        }
        $to ??= $count;
        // CW-1237 (GIP1; the final review of 4cc9ae48, #1 and #2): the page's script says it drew the page (`gi_script` 1, set as it wires it):
        // then a line's `line_N_price_upp` is the pack the price sent is for, and that price is moved to the line's final items a pack.
        $script = $req->field('gi_script') === '1';
        $out = [];
        foreach ($current as $i => $l) {
            $n = $i + 1;
            if ($n < $from || $n > $to) {
                $out[] = $l;
                continue;
            }
            $p = PoLinesFile::wholeNumber(trim($req->field("line_{$n}_packs") ?? ''));
            if ($p === null) {
                throw new CwException('bad_line', "line {$n}, packs: a whole number (0 removes the line)", 422, ['line' => $n]);
            }
            if ($p === 0) {
                continue;
            }
            $l['packs'] = $p;
            $stored = (string) $l['pack_price'];
            $storedUpp = (int) $l['units_per_pack'];
            $price = $prices ? $req->field("line_{$n}_price") : null;
            if ($price !== null) {
                $l['pack_price'] = trim($price) === '' ? null : $price;
            }
            if ($l['supplier_item_id'] === null) {
                $upp = $req->field("line_{$n}_upp");
                $u = null; // the "Items a pack" box empty (or not drawn): the line keeps its stored items a pack
                if ($upp !== null && trim($upp) !== '') {
                    $u = PoLinesFile::wholeNumber($upp);
                    if ($u === null || $u < 1) {
                        throw new CwException('bad_line', "line {$n}, units per pack: a whole number of at least 1", 422, ['line' => $n]);
                    }
                    $l['units_per_pack'] = $u;
                }
                $l['pack_price'] = self::priceSaved($price, $stored, $storedUpp, $u, $prices ? $req->field("line_{$n}_price_upp") : null, $script);
            }
            $po = $req->field("line_{$n}_po");
            if ($po !== null) {
                $l['po_line_no'] = $po === '' || $po === '0' ? 0 : $po;
            }
            $mode = $req->field("line_{$n}_mode");
            if ($mode !== null) {
                $l['mode_choice'] = $mode;
            }
            $note = $req->field("line_{$n}_note");
            if ($note !== null) {
                $l['description'] = $note;
            }
            $out[] = $l;
        }
        return $out;
    }

    /**
     * CW-1237 (docs/decisions.md GIP1): a line's price box in the prices fold as drawn: the price shown (typed, else the line's), the items a pack
     * it is for (`line_N_price_upp`, typed, else the line's: the script moves both as the items a pack change, and the person's own price
     * sets it), the price the script moves from (`data-gi-base`, for `data-gi-base-upp` items) and "= £2.75 each" beside it (only for packs of
     * more than one item, the price as the save will take it: priceSaved; '' when the figures are not figures, or are past the largest an items
     * a pack or a price can be: no arithmetic with them, the final review of 4cc9ae48, #5).
     * The rounding base kept across a refused save (#6): drawn again with the typed figures, a typed price that is just the line's stored price
     * moved to the typed pack (£1.00 per 3 moved to singles: £0.3333) keeps the STORED price and pack as its base, so going back to the stored
     * pack gives the stored price exactly (£1.00, never £0.9999).
     *
     * @param array<string, mixed> $l
     * @param array<string, mixed> $typed
     * @return array{price_shown: string, price_for: string, price_base: string, price_base_for: string, each: string}
     */
    private static function priceBox(array $l, array $typed, int $no): array
    {
        $t = static fn (string $k): ?string => is_string($typed[$k] ?? null) ? $typed[$k] : null;
        $storedUpp = (int) $l['units_per_pack'];
        $sent = $t("line_{$no}_price");
        $sentFor = $t("line_{$no}_price_upp");
        $shown = $sent ?? (string) $l['price'];
        $for = $sentFor ?? (string) $storedUpp;
        $box = trim($t("line_{$no}_upp") ?? '');
        $typedUpp = $l['supplier_item_id'] === null && $box !== '' ? PoLinesFile::wholeNumber($box) : null;
        $upp = $typedUpp ?? $storedUpp;
        $base = $shown;
        $baseFor = $for;
        $each = '';
        try {
            $e4 = PoMath::e4(SupplierItems::packPrice($shown));
            $forUpp = PoLinesFile::wholeNumber($for) ?? $storedUpp;
            if ($e4 <= PoMath::MAX_PACK_PRICE_E4 && self::uppInRange($forUpp)) {
                if ($sent !== null && $sentFor !== null && $forUpp !== $storedUpp
                    && PoMath::e4(SupplierItems::packPrice((string) self::pricePerPackKept(null, (string) $l['pack_price'], $storedUpp, $forUpp, null))) === $e4) {
                    $base = (string) $l['price'];
                    $baseFor = (string) $storedUpp;
                }
                if ($upp > 1 && self::uppInRange($upp)) {
                    $kept = $l['supplier_item_id'] === null
                        ? self::priceSaved($sent, (string) $l['pack_price'], $storedUpp, $typedUpp, $sent === null ? null : $sentFor, $t('gi_script') === '1')
                        : ($sent ?? (string) $l['pack_price']);
                    $each = Words::say('GI', 'each', self::eachPrice(PoMath::e4(SupplierItems::packPrice((string) $kept)), $upp));
                }
            }
        } catch (CwException | \InvalidArgumentException | \RangeException) {
            $each = '';
        }
        return ['price_shown' => $shown, 'price_for' => $for, 'price_base' => $base, 'price_base_for' => $baseFor, 'each' => $each];
    }

    /**
     * CW-1237 (docs/decisions.md GIP1): the price a pack a save takes for a line without a supplier item (editedLines; priceBox says it as
     * "= £x each"). $sent: the price box as sent (null: not drawn, or not read: GIP5); $typedUpp: the "Items a pack" box's whole number (null:
     * the box empty, the line keeps its $storedUpp); $sentFor: `line_N_price_upp`; $script: the form says the script drew it (`gi_script` 1).
     * The items a pack changed, or the script says the price is for another pack than the final one: pricePerPackKept; else the price as sent.
     */
    private static function priceSaved(?string $sent, string $stored, int $storedUpp, ?int $typedUpp, ?string $sentFor, bool $script): ?string
    {
        if ($typedUpp !== null || ($script && $sent !== null && $sentFor !== null)) {
            return self::pricePerPackKept($sent, $stored, $storedUpp, $typedUpp ?? $storedUpp, $sentFor, $script);
        }
        return $sent === null ? $stored : (trim($sent) === '' ? null : $sent);
    }

    /** An items a pack the arithmetic takes: 1 to PoMath::MAX_UNITS_PER_PACK (100,000), as the save does. */
    private static function uppInRange(int $u): bool
    {
        return $u >= 1 && $u <= PoMath::MAX_UNITS_PER_PACK;
    }

    /**
     * CW-1237 (docs/decisions.md GIP1): a line's price a pack when its items a pack is $upp (it was $storedUpp), so that its price an item stays
     * what it was (£2.75 each, now packs of 5: £13.75 a pack). $sent: the price the form sent (null: the price box was not drawn, so the line's
     * own $stored price is the one to keep); $sentFor: the items a pack the sent price is for (`line_N_price_upp`).
     * - With the script ($script: `gi_script` 1, the final review of 4cc9ae48, #1 and #2) and a whole number in $sentFor: the script's word is the
     *   truth: the price sent is for $sentFor items, moved to $upp (the line's final items a pack: the box's, or the stored one when the box is
     *   empty); for the same pack, as sent.
     * - Without it (no script, or no $sentFor): the price as drawn is for the pack it was drawn with ($sentFor, else $storedUpp): a price equal to
     *   the line's own is moved; another figure is the person's, for the pack as it is now (a known limit, GIP1: retyping the line's own figure as
     *   the new pack's price reads as the old pack's).
     * Moved half-up to 1/10,000 of a pound (PoMath's 4 decimals). Anything that is not a price, an items a pack outside 1 to
     * PoMath::MAX_UNITS_PER_PACK or a price above PoMath::MAX_PACK_PRICE_E4 is left as sent, with no arithmetic (#5: the save refuses it in its
     * words, never a 500).
     * Back on its stored pack (round 5, Codex's re-check of 0e88438e: £1.00 per 3, the box to 1 (£0.3333 for 1), the box cleared): when $upp is the
     * line's stored items a pack and the price sent for $sentFor items is exactly the stored price moved to $sentFor, the line keeps its STORED
     * price (£1.00 per 3, never £0.9999 by a round trip); another figure is moved as above.
     */
    public static function pricePerPackKept(?string $sent, string $stored, int $storedUpp, int $upp, ?string $sentFor, bool $script = false): ?string
    {
        if ($sent !== null && trim($sent) === '') {
            return null; // an empty box: the save's own price, as before
        }
        try {
            $base = SupplierItems::packPrice($sent ?? $stored);
        } catch (CwException) {
            return $sent ?? $stored; // not a price: the save refuses it in its words
        }
        $said = $sent === null || $sentFor === null ? null : PoLinesFile::wholeNumber($sentFor);
        $for = $said ?? $storedUpp;
        if (!self::uppInRange($for) || !self::uppInRange($upp) || $for === $upp || PoMath::e4($base) > PoMath::MAX_PACK_PRICE_E4) {
            return $sent ?? $stored;
        }
        if ($said !== null && $upp === $storedUpp && PoMath::e4($base) === PoMath::e4((string) self::pricePerPackKept(null, $stored, $storedUpp, $for, null))) {
            return $stored; // the stored price moved to the pack sent, and the line back on its stored pack: the stored price, no round trip
        }
        if ($sent !== null && !($script && $said !== null) && PoMath::e4($base) !== PoMath::e4($stored)) {
            return $sent; // no script: typed by the person, theirs, for the pack as it is now
        }
        return PoMath::fromE4(intdiv(2 * PoMath::e4($base) * $upp + $for, 2 * $for));
    }

    /** "2.75" of a price an item: a pack's price over its items, half-up to 4 decimals, shown as PoMath::price (2 to 4 decimals). */
    public static function eachPrice(int $packE4, int $upp): string
    {
        return PoMath::price(PoMath::fromE4(intdiv(2 * $packE4 + max(1, $upp), 2 * max(1, $upp))));
    }

    /**
     * CW-1237 (docs/decisions.md GIP2): what the page says of each price gap (GoodsReceipts::priceGaps), in its reader's words: to someone who
     * reads money "£0.55 each here, the order says £2.75 each." (with "Line 3 (CW-…): " before it when $withLine); to goods in, who never sees
     * a price (GV6), that it is more than 10% away from the order's, without a figure.
     *
     * @param array<int, array<string, mixed>> $gaps
     * @return array<int, string> line_no => the words
     */
    public static function priceGapWords(array $gaps, bool $prices, bool $withLine, int $pct = GoodsReceipts::PRICE_GAP_DEFAULT_PCT): array
    {
        $out = [];
        foreach ($gaps as $no => $g) {
            $words = $prices ? Words::say('GI', 'price_gap', self::eachPrice((int) $g['here_e4'], (int) $g['here_upp']), self::eachPrice((int) $g['order_e4'], (int) $g['order_upp']))
                : Words::say('GI', 'price_gap_hidden', $pct);
            $out[(int) $no] = $withLine ? Words::say('GI', 'price_gap_line', (int) $no, (string) $g['sku_code'], $words) : $words;
        }
        return $out;
    }

    /** A refused booking-in because of the prices (prices_unconfirmed) in its reader's words: the gaps, then what to tick. */
    private static function pricesRefusal(Context $ctx, CwException $e, string $lead): CwException
    {
        $gaps = [];
        foreach (is_array($e->detail['price_gaps'] ?? null) ? $e->detail['price_gaps'] : [] as $g) {
            $gaps[(int) $g['line_no']] = $g;
        }
        $pct = (int) ($e->detail['pct'] ?? GoodsReceipts::PRICE_GAP_DEFAULT_PCT);
        return new CwException('prices_unconfirmed', trim($lead . ' ' . implode(' ', self::priceGapWords($gaps, $ctx->me()->can('invoices.view'), true, $pct)) . ' '
            . Words::say('RECEIPT_ERROR', 'prices_unconfirmed', Words::GI['prices_ok'])), $e->httpStatus, $e->detail);
    }

    /** @return array{path: string, name: string} the form's `file`, or a CwException (no file, too large, failed) */
    private static function upload(Context $ctx, string $field = 'file'): array
    {
        $file = $ctx->req->file($field);
        if ($file === null) {
            throw new CwException('no_file', Words::RECEIPT_ERROR['no_file'], 400, ['field' => $field]);
        }
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > UiRequest::MAX_UPLOAD_BYTES) {
            throw new CwException('too_large', Words::say('RECEIPT_ERROR', 'too_large', intdiv(UiRequest::MAX_UPLOAD_BYTES, 1_048_576)), 413);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || $file['path'] === '') {
            throw new CwException('upload_failed', Words::RECEIPT_ERROR['upload_failed'], 400);
        }
        return ['path' => $file['path'], 'name' => $file['name']];
    }

    /** "2026-10-07T09:30" in UK time of a stored UTC time (a datetime-local value). */
    public static function local(string $dbTime): string
    {
        return \CW\Clock::fromDb($dbTime)->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d\TH:i');
    }

    /** @return array{state: ?string, supplier: ?int, q: string, show: string} */
    private static function filters(UiRequest $req): array
    {
        $state = in_array($req->param('state'), self::STATE_FILTERS, true) ? $req->param('state') : null;
        $show = in_array($req->param('show'), self::SHOWS, true) ? (string) $req->param('show') : '';
        return [
            'state' => $state,
            'supplier' => UiRequest::id($req->param('supplier')),
            'q' => mb_substr(trim($req->param('q') ?? ''), 0, 100),
            // An old link's state (Home's cards: checked, refused, posted ...) looks at every delivery of that state, not only today's.
            'show' => $show === '' && $state !== null ? 'all' : $show,
        ];
    }

    /**
     * The deliveries of the board, newest first (LIST_LIMIT): today and open = every draft and what was booked in today (UK day); all;
     * the cancelled ones. The search finds the number, the supplier invoice, the order, the supplier and a scanned delivery note.
     *
     * @param array{state: ?string, supplier: ?int, q: string, show: string} $f
     * @return list<array<string, mixed>>
     */
    private function rows(Context $ctx, array $f): array
    {
        $where = ["d.doc_type = 'GRN'", 'd.reverses_id IS NULL'];
        $params = [];
        if ($f['show'] === '') {
            $midnight = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->setTime(0, 0);
            $where[] = "(d.status = 'draft' OR (d.status IN ('posted', 'awaiting_approval') AND d.posted_at >= ?))";
            $params[] = \CW\Clock::db($midnight);
        } elseif ($f['show'] === 'cancelled') {
            $where[] = "d.status = 'cancelled'";
        }
        if ($f['state'] === 'checked') {
            // Checked at the bench, not booked in yet: the paperwork looks right and every line is checked (Home's "to book in").
            $where[] = "d.status = 'draft' AND g.paperwork_ok = 1 AND EXISTS (SELECT 1 FROM grn_line l WHERE l.document_id = d.id) "
                . 'AND NOT EXISTS (SELECT 1 FROM grn_line l WHERE l.document_id = d.id AND l.checked_at IS NULL)';
        } elseif ($f['state'] === 'refused') {
            // Refused at the bench (the paperwork is not right), not cancelled yet (Home's "refused at the goods-in bench").
            $where[] = "d.status = 'draft' AND g.paperwork_ok = 0";
        } elseif ($f['state'] !== null) {
            $where[] = 'd.status = ?';
            $params[] = $f['state'];
        }
        if ($f['supplier'] !== null) {
            $where[] = 'g.supplier_id = ?';
            $params[] = $f['supplier'];
        }
        if ($f['q'] !== '') {
            $like = '%' . addcslashes($f['q'], '%_\\') . '%';
            $where[] = '(d.number LIKE ? OR d.external_ref LIKE ? OR p.number LIKE ? OR s.name LIKE ? OR g.delivery_note LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }
        return $ctx->db->all(
            'SELECT d.id, d.number, d.status, d.review_state, d.external_ref, d.posted_at, g.received_at, g.paper_sheet, g.checked_at, g.paperwork_ok, g.delivery_note, '
            . 's.code AS supplier_code, s.name AS supplier_name, (SELECT COUNT(*) FROM grn_line l WHERE l.document_id = d.id AND l.checked_at IS NOT NULL) AS checked_lines, '
            . '(SELECT COUNT(*) FROM grn_line l WHERE l.document_id = d.id AND l.checked_at IS NOT NULL AND (l.short_units + l.over_units + l.damaged_units '
            . '+ l.wrong_item_units + l.unstamped_units > 0 OR l.stamp_on_pack = 0)) AS problem_lines, '
            . 'p.number AS po_number, u.display_name AS created_by_name, pb.display_name AS posted_by_name, '
            . '(SELECT COUNT(*) FROM document_line l WHERE l.document_id = d.id) AS `lines`, (SELECT COALESCE(SUM(l.qty), 0) FROM document_line l WHERE l.document_id = d.id) AS units, '
            . "(SELECT COUNT(*) FROM incident i WHERE i.document_id = d.id AND i.status = 'open') AS open_incidents "
            . 'FROM document d JOIN goods_receipt g ON g.document_id = d.id JOIN supplier s ON s.id = g.supplier_id LEFT JOIN document p ON p.id = g.po_document_id '
            . 'LEFT JOIN staff_user u ON u.id = d.created_by LEFT JOIN staff_user pb ON pb.id = d.posted_by WHERE ' . implode(' AND ', $where)
            . ' ORDER BY d.id DESC LIMIT ' . self::LIST_LIMIT,
            $params,
        );
    }
}
