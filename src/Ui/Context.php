<?php

declare(strict_types=1);

namespace CW\Ui;

use CW\Auth\Csrf;
use CW\Auth\Permissions;
use CW\Auth\Sessions;
use CW\Auth\StaffIdentity;
use CW\Caller;
use CW\Catalogue\BarcodeReviews;
use CW\Catalogue\ItemCards;
use CW\Company\CompanyDetails;
use CW\Config;
use CW\Counts\CountReviews;
use CW\Counts\CountSheets;
use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Files\FileStore;
use CW\Mapping\DecisionService;
use CW\Receiving\GoodsReceipts;
use CW\Receiving\Incidents;
use CW\Settings;
use CW\Staff\SecretBox;
use CW\StockOps\OtherAccounts;
use CW\StockOps\StockOps;
use CW\Suppliers\SupplierItems;
use CW\Suppliers\Suppliers;

/**
 * Everything a controller needs for one /ui request: the request, the database, the signed-in
 * person (null only on public routes), CSRF tokens, the renderer and the route's `{id}` values.
 */
final class Context
{
    private ?Queries $queries = null;
    private ?DecisionService $decisions = null;
    private ?Documents $documents = null;
    private ?FileStore $files = null;
    private ?Settings $settings = null;
    private ?Suppliers $suppliers = null;
    private ?SupplierItems $supplierItems = null;
    private ?CompanyDetails $company = null;
    private ?ItemCards $itemCards = null;
    private ?GoodsReceipts $goodsReceipts = null;
    private ?StockOps $stockOps = null;
    private ?CountSheets $countSheets = null;
    private ?\CW\Invoices\SupplierInvoices $supplierInvoices = null;
    private ?\CW\Invoices\SupplierReturns $supplierReturns = null;
    /** @var array<string, array{review: int, approval: int}>|null the tasks this person may decide, by document type (checks()) */
    private ?array $checksByType = null;
    /** @var array<string, int>|null the badge counts of this request (computed once) */
    private ?array $badges = null;
    /** @var array{approval: int, review: int, deliveries: int}|null the review queue's tasks this person may decide, by kind (checks()) */
    private ?array $checks = null;

    /** Badge (Sections::MAP) of a stock record's tab => its document type: the reviews and OKs of that kind this person may decide (pack A1). */
    public const STOCK_BADGES = ['stock_in_open' => 'SIN', 'stock_out_open' => 'SOUT', 'transfers_open' => 'TRF', 'releases_open' => 'REL', 'adjustments_open' => 'ADJ'];

    /** Pages without a menu item of their own => the menu item that stays marked. */
    private const ACTIVE_ALIAS = ['reasons' => 'settings', 'series' => 'settings', 'setting' => 'settings', 'access' => 'settings'];

    /**
     * @param array<string, string> $params route parameters
     * @param string|null $pre the login form's pre-session cookie value (public routes)
     * @param (\Closure(Db): array<string, \CW\Documents\DocumentHandler>)|null $handlers the live document types (Kernel)
     * @param (\Closure(string): void)|null $log the kernel's error log (file integrity failures land there with the request id)
     */
    public function __construct(
        public readonly UiRequest $req,
        public readonly Db $db,
        public readonly ?StaffIdentity $who,
        public readonly Csrf $csrf,
        public readonly array $params,
        public readonly string $rid,
        public readonly ?string $pre = null,
        #[\SensitiveParameter] private readonly string $secretKey = '',
        private readonly ?\Closure $handlers = null,
        private readonly ?\Closure $log = null,
        /** app.env says environment=staging: every page carries the "TEST SYSTEM" strip. */
        public readonly bool $testSystem = false,
        /** The staff sessions of this request (the kernel's, which resolved the cookie; null: made on first use). */
        private ?Sessions $sessions = null,
    ) {
    }

    /**
     * The staff sessions of this request: the one the kernel resolved the cookie with, so the session limits (the settings
     * session.idle_minutes and session.absolute_hours) are read once per request (docs/decisions.md SL2).
     */
    public function sessions(): Sessions
    {
        return $this->sessions ??= new Sessions($this->db);
    }

    /**
     * Nobody is signed in, but the browser brought the cookie of a session that was (away too long, too old, signed out or switched off
     * elsewhere): the sign-in page says why (plan F056). A cookie nobody issued is the same as none.
     */
    public function sessionEnded(): bool
    {
        $id = $this->who === null ? Sessions::idOf($this->req->cookie(Kernel::SESSION_COOKIE)) : null;
        return $id !== null && $this->db->value('SELECT 1 FROM staff_session WHERE id = ?', [$id]) !== null;
    }

    /** @var array{0: ?string}|null the switch of the code, read once per request (codeOffUntil()) */
    private ?array $codeOff = null;

    /**
     * Until when the sign-in asks for no 6-digit code (Auth\SecondStep, the setting auth.totp_off_until; docs/decisions.md TF1-TF6), as a
     * UTC database time for `$when`, or null: the code is asked for. Read once per request, for what the pages say (the sign-in page,
     * the Dashboard's and Settings › System's warnings); Auth\Login reads it again itself under the sign-in's locks.
     */
    public function codeOffUntil(): ?string
    {
        if ($this->codeOff === null) {
            $at = \CW\Auth\SecondStep::offUntil($this->db);
            $this->codeOff = [$at === null ? null : \CW\Clock::db($at)];
        }
        return $this->codeOff[0];
    }

    /**
     * The staff chat's own key for its request fingerprints (CW-1271, PLAN 2.2): derived from ui_secret_key with its own context, so the key
     * that seals the sign-in codes never meets the chat's; the key itself never leaves this class.
     */
    public function chatKey(): string
    {
        $master = base64_decode($this->secretKey, true);
        if ($master === false || $master === '') {
            throw new \LogicException('no ui_secret_key for the chat');
        }
        return hash_hkdf('sha256', $master, 32, 'cw-chat-request-fp-v1');
    }

    /** The box that seals TOTP secrets (app.env ui_secret_key). */
    public function secretBox(): SecretBox
    {
        return SecretBox::fromBase64($this->secretKey);
    }

    public function me(): StaffIdentity
    {
        return $this->who ?? throw new \LogicException('this route needs a signed-in person');
    }

    public function caller(): Caller
    {
        return Caller::staff($this->me()->id, $this->req->ip);
    }

    public function queries(): Queries
    {
        return $this->queries ??= new Queries($this->db);
    }

    public function decisions(): DecisionService
    {
        return $this->decisions ??= new DecisionService($this->db);
    }

    /** The document base with the live document types (none in I-1: DocumentHandlers::all). */
    public function documents(): Documents
    {
        return $this->documents ??= new Documents($this->db, $this->handlers !== null ? ($this->handlers)($this->db) : DocumentHandlers::all($this->db));
    }

    /** CW's settings (app_setting), read once per request. */
    public function settings(): Settings
    {
        return $this->settings ??= new Settings($this->db);
    }

    /** Suppliers and their approvals (IM4). */
    public function suppliers(): Suppliers
    {
        return $this->suppliers ??= new Suppliers($this->db, $this->settings());
    }

    /** Supplier items and prices (IM4). */
    public function supplierItems(): SupplierItems
    {
        return $this->supplierItems ??= new SupplierItems($this->db);
    }

    /** The company details printed on POs (company_profile, I90-I99). */
    public function company(): CompanyDetails
    {
        return $this->company ??= new CompanyDetails($this->db);
    }

    /** The item cards (IM3, I100-I105). */
    public function itemCards(): ItemCards
    {
        return $this->itemCards ??= new ItemCards($this->db);
    }

    /** Goods receipts (IM6, I125-I147), with the file store when this server has one (attach() answers 503 otherwise). */
    public function goodsReceipts(): GoodsReceipts
    {
        return $this->goodsReceipts ??= new GoodsReceipts($this->db, $this->documents(), $this->settings(), fn (): FileStore => $this->files());
    }

    /** The stock records of pack A1 (Stock In, Stock Out, Adjustments, Transfers, Releases), with the file store for their attachments. */
    public function stockOps(): StockOps
    {
        return $this->stockOps ??= new StockOps($this->db, $this->documents(), fn (): FileStore => $this->files());
    }

    /** Count sheets (pack A2a, Stock > Counts): opened, entered, posted through the document base and the count engine. */
    public function countSheets(): CountSheets
    {
        return $this->countSheets ??= new CountSheets($this->db, $this->documents());
    }

    /** The count differences to check (pack A2a): the list, accept, reject. */
    public function countReviews(): CountReviews
    {
        return new CountReviews($this->db, $this->documents());
    }
    // --- Pack C (IM7): supplier invoices, credit notes and returns to the supplier, with the file store for their papers.
    public function supplierInvoices(): \CW\Invoices\SupplierInvoices
    {
        return $this->supplierInvoices ??= new \CW\Invoices\SupplierInvoices($this->db, $this->documents(), fn (): FileStore => $this->files());
    }

    public function supplierReturns(): \CW\Invoices\SupplierReturns
    {
        return $this->supplierReturns ??= new \CW\Invoices\SupplierReturns($this->db, $this->documents(), fn (): FileStore => $this->files());
    }
    // --- end of pack C

    /** Another account's stock in our building and the balance owed to it (pack A1). */
    public function otherAccounts(): OtherAccounts
    {
        return new OtherAccounts($this->db);
    }

    /** The file store app.env names (file_store_dir / CW_FILE_STORE_DIR); 503 file_store_unconfigured without one. */
    public function files(): FileStore
    {
        $log = $this->log;
        $rid = $this->rid;
        return $this->files ??= FileStore::fromConfig(Config::loadApp(), $this->db, static function (string $m) use ($log, $rid): void {
            if ($log !== null) {
                $log("{$rid} {$m}");
            } else {
                error_log("[cw-ui] {$rid} {$m}");
            }
        });
    }

    public function id(string $name = 'id'): int
    {
        return (int) ($this->params[$name] ?? 0);
    }

    /** The CSRF token for the forms of this page (bound to the session, or to the login form's cookie). */
    public function token(): string
    {
        if ($this->who !== null) {
            return $this->csrf->forSession($this->who->sessionId);
        }
        return $this->pre !== null ? $this->csrf->forPre($this->pre) : '';
    }

    /**
     * A page in the layout (frame()).
     *
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $layout title, active (nav key), notice ...
     */
    public function page(string $template, array $vars, int $status = 200, array $layout = []): HtmlResponse
    {
        $token = $this->token();
        $shared = ['csrf' => $token, 'who' => $this->who];
        if ($this->storeChoice !== null) {
            // CW-1198 (OV8): a Profit page's shop filter: "All shops" spelt `all` and the token of its own "Keep this shop" button, for a person
            // with a shop shown first only ('' and null for everyone else: their forms are as before).
            $shared += ['shopAll' => $this->storeChoice->allValue(), 'shopPick' => $this->storeChoice->pick(StoreChoice::FORM)];
        }
        $view = new View(View::defaultDir(), $shared);
        $layout += $this->frame();
        $layout['active'] = self::ACTIVE_ALIAS[$layout['active']] ?? $layout['active'];
        $res = new HtmlResponse($status, $view->page($template, $vars, $layout));
        // CW-1198 (OV8): the kept shop of a Profit page moved on, set or cleared (only for a person with a shop shown first); every Profit page
        // shown is use of them, a record's page too (the Codex review of stage A, L6).
        if ($status < 400 && $this->who !== null && str_starts_with($this->req->path, '/ui/profit')) {
            $this->storeChoice()->renew();
        }
        return $this->storeChoice?->finish($res) ?? $res;
    }

    private ?StoreChoice $storeChoice = null;

    /** The shop rule of the Profit pages for this request (StoreChoice; CW-1198, OV8), made on first use. */
    public function storeChoice(): StoreChoice
    {
        return $this->storeChoice ??= new StoreChoice($this, $this->secretKey);
    }

    /**
     * A part of a page without the layout, for app.js to put into the page it came from (By Item's quick match: a cell's variants).
     * The same templates, helpers and CSRF token as a page; the kernel adds the same headers.
     *
     * @param array<string, mixed> $vars
     */
    public function fragment(string $template, array $vars, int $status = 200): HtmlResponse
    {
        return new HtmlResponse($status, (new View(View::defaultDir(), ['csrf' => $this->token(), 'who' => $this->who]))->render($template, $vars));
    }

    /** A line in the kernel's error log under this request's id (the server's log only: never shown on a page). */
    public function log(string $message): void
    {
        $log = $this->log ?? static function (string $m): void {
            error_log('[cw-ui] ' . $m);
        };
        $log("{$this->rid} {$message}");
    }

    /**
     * A JSON answer for app.js (the poll of who is here on a draft, docs/decisions.md LV3; the only JSON of /ui: everything that draws stays an
     * HTML fragment, and the JSON carries no words, only names and numbers). The kernel adds the same headers as to a page (no-store, nosniff).
     *
     * @param array<string, mixed> $data
     */
    public function json(array $data, int $status = 200): HtmlResponse
    {
        return new HtmlResponse($status, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG
            | JSON_HEX_AMP), 'application/json; charset=utf-8');
    }

    /**
     * The layout's variables for this person, all from Ui\Sections (the roles read for this request, I14): the sidebar (`nav`), the
     * current section (`pagebar`: its specialist pages for the header's More), the current entry's Show choices (`segments`), the page's
     * create button (`actions`), whether the page is a list (`list`: no figure tiles), the phone's bottom bar (`tabs`), whether the find
     * box is theirs (catalogue.view), the stores under the sidebar's name (`stores`, Sidebar.dc.html), the test-system strip and the
     * strip that says which jobs Admin switches off. The current page is found from the request's path (Sections::locate), so a detail
     * page keeps its section and entry marked. During the forced password change there is no menu, no bar and no find box (every link
     * would lead back to the password page): only Sign out.
     *
     * @return array<string, mixed>
     */
    public function frame(): array
    {
        $who = $this->who;
        $forced = $who !== null && $who->mustChangePassword;
        $roles = $who === null || $forced ? [] : $who->roles;
        $f = Sections::frame($roles, $roles === [] ? [] : $this->badges(), $this->req->path, $this->req->query);
        return [
            'title' => Words::UI['brand'],
            'active' => '',
            'notice' => null,
            'nav' => $f['nav'],
            'pagebar' => $f['pagebar'],
            'segments' => $f['segments'],
            'actions' => $f['actions'],
            'list' => $f['list'],
            'searchBox' => !$forced && ($who?->can('catalogue.view') ?? false),
            // The find box finds orders too for who may look at sales (docs/decisions.md SS5): it says so then.
            'findOrders' => !$forced && ($who?->can('catalogue.view') ?? false) && ($who?->can('sales.view') ?? false),
            'stores' => $f['nav'] === [] ? [] : $this->queries()->storeNames(),
            'tabs' => $f['phone'],
            'testSystem' => $this->testSystem,
            'switchedOff' => $who === null ? null : Words::switchedOffNote($who->roles),
            'newDoc' => self::newDoc($roles, $this->req->path),
            // The staff chat's bubble (CW-1271, PLAN 4.1): a signed-in person, not in the forced password change, chat.mode on, a chat person.
            'chat' => $who === null || $forced ? null : $this->chatFrame($who),
        ];
    }

    /** @return array<string, mixed>|null the chat widget's data (Chat\ChatWidget::frame), null when not drawn; a failed read never breaks the page */
    private function chatFrame(StaffIdentity $who): ?array
    {
        try {
            // the session's idle limit for this person (a limited job's own: Sessions::limitsOf, BW23): read once per request already
            $idle = $this->sessions()->limitsOf(\CW\Auth\Permissions::limitedMask($who->roles))['idle'];
            return \CW\Chat\ChatWidget::frame($this->db, $who, (int) $idle);
        } catch (\Throwable $e) {
            $this->log('chat frame chat_failed ' . (new \ReflectionClass($e))->getShortName());
            return null;
        }
    }

    /**
     * Ctrl+B's new document of the page's kind (ERPNext's "new"; docs/decisions.md KG16): on the purchase orders' pages a new purchase order,
     * on the purchase invoices' a new supplier invoice, for who may make one (the page's own permission); none elsewhere.
     *
     * @param list<string> $roles
     * @return array{href: string, label: string}|null
     */
    public static function newDoc(array $roles, string $path): ?array
    {
        foreach (['/ui/purchasing/orders' => ['PO', Words::PO_ONE['title']], '/ui/purchasing/invoices' => ['SINV', Words::PI_ONE['title']]] as $base => [$type, $label]) {
            if (($path === $base || str_starts_with($path, $base . '/')) && $roles !== [] && Documents::mayPost($roles, $type)) {
                return ['href' => $base . '/new', 'label' => $label];
            }
        }
        return null;
    }

    /**
     * Badge counts, only of work this person can act on (plan F007), computed once per request:
     *         linking_pending (decisions waiting for a second approval that this matching lead did not make), linking_duplicates
     *         (open duplicate groups, M34, for a matching lead: they decide them), reviews_open (open review and approval tasks this
     *         person may decide: not opened by them, not on a document they created, submitted or posted, I19; plus the
     *         open supplier tasks they may decide: not on a supplier they created, asked for or last changed, I40; plus the
     *         open reviews of a change of the company details they did not make, I94; a goods receipt is not offered to the
     *         person who did its bench check, I133; the sum of checks()), barcodes_open (open barcode reviews, for catalogue.edit,
     *         I107), incidents_open (open incidents of posted receipts, for incidents.view, I131). Home's cards (Ui\HomeCounts)
     *         use the same numbers.
     *
     * @return array<string, int> badge name (Sections::MAP `badge`) => count
     */
    public function badges(): array
    {
        if ($this->badges !== null) {
            return $this->badges;
        }
        $out = [];
        if ($this->who !== null && $this->who->can('mapping.approve')) {
            $out['linking_pending'] = $this->queries()->pendingCountFor($this->who->id);
            $out['linking_duplicates'] = (new Duplicates($this->db))->openCount();
        }
        if ($this->who !== null && $this->who->can('catalogue.edit')) {
            // The barcode review queue (IM3, I107): open rows, for the people who decide them.
            $out['barcodes_open'] = (new BarcodeReviews($this->db))->openCount();
        }
        if ($this->who !== null && $this->who->can('incidents.view')) {
            // The incident register (IM6, I131): the open incidents of posted receipts.
            $out['incidents_open'] = (new Incidents($this->db))->openCount();
        }
        if ($this->who !== null && Documents::mayPost($this->who->roles, CountSheets::TYPE)) {
            // Stock > Counts > Differences (pack A2a): the open count differences this person may clear (not their own while a second
            // person is asked for).
            $out['counts_open'] = $this->countReviews()->openCount($this->who->id, $this->who->roles);
            // Inventory › Doubtful stock (0066; docs/decisions.md DS1): the items of every store still to check on the shelf, and Inventory › Counts ›
            // Count today (the swap release, docs/decisions.md SW18): the items packers did not find on the shelf, for the people who count, in ONE
            // read (SW40: no page costs a statement more than before this release)
            [$out['stock_doubt'], $out['count_today']] = \CW\Counts\CountToday::withDoubt($this->db);
        }
        // --- Pack C: the posted invoices whose 3-way match needs a person, for the people who post or accept invoices.
        if ($this->who !== null && ($this->who->can('doc.SINV.post') || $this->who->can('invoices.accept'))) {
            $out['invoices_to_match'] = $this->supplierInvoices()->toMatchCount();
        }
        // --- Pack J (docs/decisions.md PJ10, PJ14): timed invoices that could not be made final (for the people who make invoices final),
        // and final invoices whose goods are late on their way (for the people who see Goods In).
        if ($this->who !== null && $this->who->can('doc.SINV.post')) {
            $out['invoices_timed_failed'] = (int) $this->db->value("SELECT COUNT(*) FROM supplier_invoice si JOIN document d ON d.id = si.document_id AND d.status = 'draft' "
                . 'WHERE si.submit_at IS NOT NULL AND si.submit_failed_at IS NOT NULL');
        }
        if ($this->who !== null && $this->who->can('receiving.view')) {
            $late = $this->settings()->has('arrivals.late_hours') ? (int) $this->settings()->get('arrivals.late_hours') : 24;
            $out['arrivals_late'] = (int) $this->db->value("SELECT COUNT(DISTINCT a.sinv_document_id) FROM invoice_arrival a JOIN document d ON d.id = a.sinv_document_id "
                . "WHERE a.state = 'open' AND d.posted_at < UTC_TIMESTAMP(6) - INTERVAL ? HOUR", [$late]);
        }
        // ---- Pack F (docs/decisions.md PF5): Approvals › From the stores, for the people who may answer each queue. ----
        if ($this->who !== null && $this->who->can('queues.suspense')) {
            $out['queue_suspense'] = (new \CW\Queues\Suspense($this->db))->openCount();
        }
        if ($this->who !== null && $this->who->can('queues.corrections')) {
            $out['queue_corrections'] = (new \CW\Queues\Corrections($this->db))->openCount();
        }
        if ($this->who !== null && $this->who->can('queues.modes')) {
            $out['queue_modes'] = (new \CW\Queues\ModeChanges($this->db))->openCount();
        }
        if ($this->who !== null && $this->who->can('queues.oversell')) {
            $out['queue_oversold'] = (new \CW\Queues\Oversells($this->db))->openCount();
            // The website bugs (LP8): the same people sort out an order for a landing page with the customer.
            $out['queue_landing'] = (new \CW\Queues\LandingOrders($this->db))->openCount();
        }
        if ($this->who !== null && $this->who->can(\CW\Mapping\StoreChoices::PERM)) {
            // New products (0058, docs/decisions.md SC9): a store's choice at Add product that waits for a person, for who answers it.
            $out['queue_new_products'] = (new \CW\Mapping\StoreChoices($this->db, $this->decisions()))->openCount();
        }
        // ---- end of pack F ----
        $checks = $this->checks();
        if ($checks !== null) {
            $out['reviews_open'] = $checks['approval'] + $checks['review'];
            // The stock records' tabs (pack A1): the reviews and OKs of that kind this reviewer may decide.
            foreach (self::STOCK_BADGES as $badge => $type) {
                $out[$badge] = ($this->checksByType[$type]['review'] ?? 0) + ($this->checksByType[$type]['approval'] ?? 0);
            }
        }
        // Approvals › Waiting for you (docs/decisions.md AV10): every record this person may answer, each kind counted as on its own tab
        // (the stores' queues, the count differences, the reviews), and the staff requests they may decide.
        if ($this->who !== null && \CW\Ui\Controller\InboxController::kinds($this->who->roles) !== []) {
            $staff = $this->who->can('staff.approve') ? (new \CW\Staff\RoleRequests($this->db))->decidableCount($this->who->id, $this->who->roles) : 0;
            // The documents' checks count only for who may send their answers (their route: documents.review, AV16); the suppliers' and the
            // company's are counted by their own permissions already.
            $docs = array_sum(array_map(static fn (array $k): int => (int) ($k['review'] ?? 0) + (int) ($k['approval'] ?? 0), $this->checksByType ?? []));
            $reviews = ($out['reviews_open'] ?? 0) - ($this->who->can('documents.review') ? 0 : $docs);
            $out['approvals_inbox'] = $staff + $reviews + ($out['counts_open'] ?? 0) + ($out['queue_suspense'] ?? 0) + ($out['queue_corrections'] ?? 0)
                + ($out['queue_modes'] ?? 0) + ($out['queue_oversold'] ?? 0) + ($out['queue_landing'] ?? 0) + ($out['queue_new_products'] ?? 0);
        }
        return $this->badges = $out;
    }

    /**
     * The open tasks of the review queue this person may decide, by kind (computed once per request; null when their jobs
     * decide none): `approval` (blocking: nothing goes ahead until a reviewer says yes) and `review` (done already, a
     * reviewer checks it). Documents, suppliers and the company details share the queue (I40, I94); a check of the company
     * details is always a review. Their sum is the badge reviews_open; Home shows them as cards (approvals, done work to check, and
     * the deliveries booked in to check: `deliveries`, the GRN part of `review`, U87).
     *
     * @return array{approval: int, review: int, deliveries: int}|null
     */
    public function checks(): ?array
    {
        $who = $this->who;
        if ($who === null || !($who->can('documents.review') || $who->can('suppliers.approve') || $who->can('company.confirm'))) {
            return null;
        }
        if ($this->checks !== null) {
            return $this->checks;
        }
        // One query per source (documents and suppliers by kind, the company details): the same three as the badge before Home.
        // `deliveries` is the part of `review` that is deliveries booked in (Home's own card for them, U87), not a fourth count.
        $byType = $this->checksByType = $this->documents()->decidableCountsByType($who->id, $who->roles);
        $docs = ['review' => array_sum(array_column($byType, 'review')), 'approval' => array_sum(array_column($byType, 'approval'))];
        $sups = $this->suppliers()->decidableCounts($who->id, $who->roles);
        return $this->checks = [
            'approval' => $docs['approval'] + $sups['approval'],
            'review' => $docs['review'] + $sups['review'] + $this->company()->decidableCount($who->id, $who->roles),
            'deliveries' => $byType['GRN']['review'] ?? 0,
        ];
    }

    /**
     * An error page (with the navigation when signed in): the heading by status, the message by error code (Words::ERROR; a
     * service's own message where the code has none: those messages are the API's and stay as they are). $back, when given,
     * is the page to go back to ([path, its name], plan F048) besides Home.
     *
     * @param array{0: string, 1: string}|null $back
     */
    public function error(int $status, string $code, string $message, ?array $back = null): HtmlResponse
    {
        $heading = Words::errorTitle($status, $this->req->method === 'POST');
        return $this->page('error', ['status' => $status, 'code' => $code, 'heading' => $heading,
            'message' => Words::error($code, $message), 'rid' => $this->rid, 'back' => $back], $status, ['title' => $heading]);
    }
}
