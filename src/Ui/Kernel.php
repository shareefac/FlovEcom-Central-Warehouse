<?php

declare(strict_types=1);

namespace CW\Ui;

use CW\Auth\Csrf;
use CW\Auth\Permissions;
use CW\Auth\Sessions;
use CW\Config;
use CW\ConfigException;
use CW\CwException;
use CW\Db;
use CW\Ops\TestRefPurge;
use CW\Ui\Controller\AccessController;
use CW\Ui\Controller\ApisController;
use CW\Ui\Controller\ApprovalsController;
use CW\Ui\Controller\ArrivalsController;
use CW\Ui\Controller\AuthController;
use CW\Ui\Controller\BarcodesController;
use CW\Ui\Controller\BulkController;
use CW\Ui\Controller\ChatController;
use CW\Ui\Controller\ByItemBulkController;
use CW\Ui\Controller\ByProductController;
use CW\Ui\Controller\CompanyController;
use CW\Ui\Controller\CountsController;
use CW\Ui\Controller\DashboardController;
use CW\Ui\Controller\DocumentsController;
use CW\Ui\Controller\DuplicatesController;
use CW\Ui\Controller\FilesController;
use CW\Ui\Controller\IncidentsController;
use CW\Ui\Controller\InvoicesController;
use CW\Ui\Controller\ItemCardsController;
use CW\Ui\Controller\ItemController;
use CW\Ui\Controller\ItemNameController;
use CW\Ui\Controller\NewVariantsController;
use CW\Ui\Controller\OtherAccountsController;
use CW\Ui\Controller\PaypalLooksController;
use CW\Ui\Controller\PeopleController;
use CW\Ui\Controller\PurchaseOrdersController;
use CW\Ui\Controller\ReasonsController;
use CW\Ui\Controller\ReceivingController;
use CW\Ui\Controller\ReferenceController;
use CW\Ui\Controller\ReorderController;
use CW\Ui\Controller\ProfitController;
use CW\Ui\Controller\DeliveryBillsController;
use CW\Ui\Controller\ExpensesController;
use CW\Ui\Controller\GpFeesController;
use CW\Ui\Controller\ExpenseTypesController;
use CW\Ui\Controller\OwnItemsController;
use CW\Ui\Controller\RegularCostsController;
use CW\Ui\Controller\ReportsController;
use CW\Ui\Controller\ReservationsController;
use CW\Ui\Controller\SalesController; // pack D
use CW\Ui\Controller\DispatchController; // pack D
use CW\Ui\Controller\SalesReturnsController; // pack D
use CW\Ui\Controller\ReviewController;
use CW\Ui\Controller\ReviewsController;
use CW\Ui\Controller\SalesHistoryController;
use CW\Ui\Controller\SamplesController;
use CW\Ui\Controller\SearchController;
use CW\Ui\Controller\SellingModeController;
use CW\Ui\Controller\SettingsController;
use CW\Ui\Controller\SimpleMatchController;
use CW\Ui\Controller\StaffRequestsController;
use CW\Ui\Controller\StockController;
use CW\Ui\Controller\StockOpsController;
use CW\Ui\Controller\StoreNewItemsController;
use CW\Ui\Controller\StoreProductsController;
use CW\Ui\Controller\SupplierItemsController;
use CW\Ui\Controller\SupplierReturnsController;
use CW\Ui\Controller\SuppliersController;
use CW\Ui\Controller\SystemController;
use CW\Ui\Controller\WarehousesController;
// Pack B
use CW\Ui\Controller\FamiliesController;
use CW\Ui\Controller\HandMadeController;
use CW\Ui\Controller\PacksController;
use CW\Ui\Controller\Parcel2GoController;
use CW\Ui\Controller\RepackController;

/**
 * The /ui staff screens (plan §7.1, §11): one request in, one HTML page out.
 *
 *   1. route (404 / 405; no database work for a path that does not exist, unless a session cookie came with it: a signed-in
 *      person gets that page in their own frame, with Home and the menu)
 *   2. connect as the app login (cw_app) and load `ui_secret_key` (CSRF); 503 page when either fails
 *   3. resolve the session cookie: live session (not revoked, MFA done, idle and age within the limits of the settings
 *      session.idle_minutes and session.absolute_hours, 30 minutes and 12 hours by default: Auth\Sessions::limits) or nobody;
 *      it is marked seen, except by a passive route (Route::$passive: the poll of who is here) that does not say active=1
 *   4. access: public routes; otherwise sign-in (303 to /ui/login; a passive route: 401 {"signed_out": true}, never a redirect), forced
 *      password change (a passive route: the same 401),
 *      then the route's permission (Auth\Permissions::MAP, checked against the roles read for this
 *      request: a page a person cannot open is refused 403, not only left out of their menu, I11)
 *   5. every POST: same-origin check (Origin / Sec-Fetch-Site when sent) and the CSRF token
 *   6. the controller
 * Every answer carries the security headers (CSP `default-src 'self'`: no inline script or style,
 * no third-party anything; frame-ancestors 'none'; no-store). A download (a PDF, a CSV, a stored file:
 * Controller\FilesController::download) is an attachment and carries a second policy, `sandbox`, which the
 * browser enforces together with the first. Unexpected failures are a plain
 * 500 page with a request id (503 when the database is unavailable or busy); details go to the
 * error log only.
 */
final class Kernel
{
    public const CSP = "default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";
    public const SESSION_COOKIE = 'cw_session';
    public const PRE_COOKIE = 'cw_pre';
    /** The step token of a sign-in being set up (Staff\Enrolment, /ui/new-code): only the browser that passed the first step has it. */
    public const SETUP_COOKIE = 'cw_setup';

    /**
     * The open-to-all routes (Route::ANY) a person who holds a limited job may reach (CW-1198, OV9), by method and pattern: Home (it sends them
     * to the first page of their menu), their own password and sign-out, and Profit > Delivery not billed yet (its page asks profit.view
     * itself). Every other ANY route answers them 403 (Kernel::guarded).
     */
    public const LIMITED_ANY = ['GET /ui', 'GET /ui/', 'GET /ui/password', 'POST /ui/password', 'POST /ui/logout', 'GET /ui/profit/not-billed',
        // CW-1271 (the owner's Q1, 16 Dec 2026 11:15 UK: "Yes, include Salman"): the staff chat's routes, nothing else (ChatPolicy::LIMITED_IN_CHAT)
        'POST /ui/chat/poll', 'GET /ui/chat/people', 'POST /ui/chat/history', 'POST /ui/chat/send', 'POST /ui/chat/edit', 'POST /ui/chat/delete',
        'POST /ui/chat/read', 'POST /ui/chat/ticket', 'GET /ui/chat/file', 'POST /ui/chat/go'];

    /**
     * The open-to-all routes (Route::ANY) the bond keeper's job reaches (CW-1279, BW26; R3-12: its OWN list, sharing only Home, the password and
     * sign-out with the business owner's; never the chat or the Profit drill-down). Its pages are the Bond pages its two permissions open.
     */
    public const BOND_KEEPER_ANY = ['GET /ui', 'GET /ui/', 'GET /ui/password', 'POST /ui/password', 'POST /ui/logout'];

    /** Each limited job's own open-to-all routes (Permissions::LIMITED): a person holding two (only SQL could) reaches what both lists name. */
    public const LIMITED_ROUTES = ['owner_view' => self::LIMITED_ANY, 'bond_keeper' => self::BOND_KEEPER_ANY];

    private const BUSY_CODES = [1205, 1213];
    private const UNAVAILABLE_CODES = [1040, 1044, 1045, 1049, 1203, 2002, 2003, 2005, 2006, 2013];

    private ?Router $router = null;
    private ?bool $isTestSystem = null;
    /** This request's session cookie was checked and resolved to nobody (dispatch): its answer clears it, whatever the answer is. */
    private bool $deadCookie = false;
    /**
     * The pages whose GET takes something once (OL1): Claude's reading of a delivery bill or an expense (DocumentReader::take: the answer is shown
     * once and then gone). A new page like that belongs here.
     */
    private const USED_UP_BY_OPENING = '#^/ui/profit/(delivery|expenses)/read/#';

    /**
     * @param \Closure(): Db $connect
     * @param \Closure(): ?string $secretKey base64 ui_secret_key
     * @param \Closure(string): void $log
     * @param (\Closure(Db): array<string, \CW\Documents\DocumentHandler>)|null $handlers the live document types
     *        (default CW\Documents\DocumentHandlers::all: PO since I-2; tests add the fixture ADJ type)
     * @param (\Closure(): bool)|null $testSystem whether this is a test system (app.env environment=staging): every page then
     *        carries the strip "TEST SYSTEM: nothing here is real"
     * @param \CW\Invoices\ErpTransport|null $erpTransport how Settings › APIs' "Check the connection" reaches ERPNext (null: the real
     *        transport; the tests give fixtures: no network in a test; docs/decisions.md AK8)
     * @param (\Closure(): Config)|null $erpConfig where Settings › APIs reads app.env's ERPNext key from (null: Config::loadApp())
     */
    public function __construct(
        private readonly \Closure $connect,
        private readonly \Closure $secretKey,
        private readonly \Closure $log,
        private readonly ?\Closure $handlers = null,
        private readonly ?\Closure $testSystem = null,
        private readonly ?\CW\Invoices\ErpTransport $erpTransport = null,
        private readonly ?\Closure $erpConfig = null,
    ) {
    }

    /** The front controller's kernel: app.env only (like the API), CW_* overrides from the process env. */
    public static function fromEnvironment(): self
    {
        return new self(
            // A persistent link: the worker's next page skips the TCP + TLS + login handshake (Db's class comment says why it is safe).
            static fn (): Db => Db::connect(Config::loadApp()->dbApp(), true),
            static fn (): ?string => Config::loadApp()->get('ui_secret_key'),
            static function (string $message): void {
                error_log('[cw-ui] ' . $message);
            },
            null,
            static fn (): bool => strtolower(trim((string) Config::loadApp()->appFile(TestRefPurge::ENV_KEY))) === 'staging',
        );
    }

    /** Whether the pages carry the test-system strip (read once; a config that cannot be read says no). */
    private function testSystem(): bool
    {
        if ($this->isTestSystem === null) {
            try {
                $this->isTestSystem = $this->testSystem !== null && ($this->testSystem)() === true;
            } catch (\Throwable) {
                $this->isTestSystem = false;
            }
        }
        return $this->isTestSystem;
    }

    public function handle(UiRequest $req): HtmlResponse
    {
        $rid = bin2hex(random_bytes(8));
        $this->deadCookie = false;
        // CW-1197 (DE18): each page decides for itself whether the delivery estimate is being worked out past its wait ("updating")
        \CW\Profit\DeliveryEstimates::markUpdating(false);
        try {
            $response = $this->dispatch($req, $rid);
        } catch (CwException $e) {
            $response = self::withAllow($this->bare($e->httpStatus, $e->errorCode, Words::error($e->errorCode, $e->getMessage()), $rid), $e);
        } catch (\Throwable $e) {
            $response = $this->failure($e, $req, $rid);
        }
        // A session cookie that resolved to nobody (its session ended, or nobody issued it) is cleared on every answer that does not set
        // a new one: the public pages too (the sign-in page opened after the session ended, a failed sign-in, a mistyped address) and a
        // failure page (500, 503), since the cookie outlives the browser (Max-Age, SL3; SL7, SL8). A cookie the request never got to check
        // (a failure before or while it was checked) is left alone: it may be live.
        if ($this->deadCookie && !self::setsCookie($response, self::SESSION_COOKIE)) {
            $response->withoutCookie(self::SESSION_COOKIE, $req->secure);
        }
        // Every answer of the staff chat's file route, a refusal too, sends no referrer: its address holds a download ticket (CW-1271, the
        // re-read's #23)
        if ($req->path === '/ui/chat/file' && $response->header('Referrer-Policy') === null) {
            $response->withHeader('Referrer-Policy', 'no-referrer');
        }
        return self::secure($response, $req->secure)->withHeader('X-Request-Id', $rid);
    }

    public static function secure(HtmlResponse $r, bool $https): HtmlResponse
    {
        $r->withHeader('Content-Security-Policy', self::CSP)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY');
        if ($r->header('Referrer-Policy') === null) {
            // Not 'no-referrer': under it a browser sends `Origin: null` on the page's own form posts (Fetch
            // spec), so checkOrigin() refused every sign-in from a real browser (U24). (Every answer of the staff chat's file route has its
            // own, no-referrer: CW-1271, handle() above.)
            $r->withHeader('Referrer-Policy', 'same-origin');
        }
        $r->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->withHeader('Cross-Origin-Resource-Policy', 'same-origin');
        if ($r->header('Cache-Control') === null) {
            $r->withHeader('Cache-Control', 'no-store')->withHeader('Pragma', 'no-cache');
        }
        if ($https) {
            $r->withHeader('Strict-Transport-Security', 'max-age=31536000');
        }
        return $r;
    }

    private function dispatch(UiRequest $req, string $rid): HtmlResponse
    {
        try {
            [$route, $params] = $this->router()->match($req->method, $req->path);
        } catch (CwException $e) {
            // A mistyped address (no such page, or the wrong method): without a session cookie it never touches the database.
            if ($req->cookie(self::SESSION_COOKIE) === null) {
                throw $e;
            }
            return $this->missed($req, $rid, $e);
        }
        try {
            $db = ($this->connect)();
            // Pack E (PE2): the permission map in force (role_permission), read like the roles, on every request.
            \CW\Auth\RoleMap::load($db);
            $key = ($this->secretKey)();
            if ($key === null || $key === '') {
                ($this->log)("{$rid} ui_secret_key is not set in app.env (run bin/create_staff.php or deploy/staging/install_ui.sh)");
                return $this->bare(503, 'unavailable', Words::error('unconfigured'), $rid);
            }
            $csrf = Csrf::fromSecretKey($key);
        } catch (ConfigException | \PDOException $e) {
            ($this->log)("{$rid} unavailable: " . self::describe($e));
            return $this->bare(503, 'unavailable', Words::error('unavailable'), $rid)->withHeader('Retry-After', '5');
        }

        // One Sessions for the request: its limits (the settings session.*) are read once (SL2), here and by the controllers (Context).
        $sessions = new Sessions($db);
        // A passive route (the poll of who is here on a draft) marks the session seen only when it says the person did something (LV4), and
        // only once its origin and token have passed (guarded(); CW-1271, the final review's M20): a refused post never extends a session.
        $who = $sessions->resolve($req->cookie(self::SESSION_COOKIE), !$route->passive);
        $this->deadCookie = $who === null && $req->cookie(self::SESSION_COOKIE) !== null;
        $pre = $req->cookie(self::PRE_COOKIE);
        $pre = $pre !== null && preg_match('/^[A-Za-z0-9_-]{43}$/D', $pre) === 1 ? $pre : null;
        $ctx = new Context($req, $db, $who, $csrf, $params, $rid, $pre, $key, $this->handlers, $this->log, $this->testSystem(), $sessions);
        try {
            return $this->guarded($route, $ctx);
        } catch (CwException $e) {
            return $ctx->error($e->httpStatus, $e->errorCode, $e->getMessage());
        }
    }

    /**
     * A mistyped address sent with a session cookie (seen 2 Nov 2026): a signed-in person gets the page in their own frame, with Home and
     * the menu, never "Back to sign in". A cookie that resolves to nobody, or any failure on the way (the database, the key, the frame),
     * gives the plain page with the same 404 or 405 (and its Allow), never a 503 in its place.
     */
    private function missed(UiRequest $req, string $rid, CwException $miss): HtmlResponse
    {
        try {
            $db = ($this->connect)();
            \CW\Auth\RoleMap::load($db);
            $key = ($this->secretKey)();
            if ($key === null || $key === '') {
                throw $miss;
            }
            $sessions = new Sessions($db);
            $who = $sessions->resolve($req->cookie(self::SESSION_COOKIE));
            $this->deadCookie = $who === null;
            if ($who === null) {
                throw $miss;
            }
            $ctx = new Context($req, $db, $who, Csrf::fromSecretKey($key), [], $rid, null, $key, $this->handlers, $this->log, $this->testSystem(),
                $sessions);
            return self::withAllow($ctx->error($miss->httpStatus, $miss->errorCode, $miss->getMessage()), $miss);
        } catch (\Throwable $e) {
            if ($e !== $miss) {
                ($this->log)("{$rid} {$req->method} {$req->path}: the signed-in frame of a {$miss->httpStatus} failed: " . self::describe($e));
            }
            throw $miss;
        }
    }

    /** The methods a page takes, on the answer to the wrong one (405). */
    private static function withAllow(HtmlResponse $r, CwException $e): HtmlResponse
    {
        if ($e->errorCode === 'method_not_allowed' && is_array($e->detail['allow'] ?? null)) {
            $r->withHeader('Allow', implode(', ', $e->detail['allow']));
        }
        return $r;
    }

    /** Whether $res sets (or clears) the cookie $name. */
    private static function setsCookie(HtmlResponse $res, string $name): bool
    {
        foreach ($res->headerValues('Set-Cookie') as $line) {
            if (str_starts_with($line, $name . '=')) {
                return true;
            }
        }
        return false;
    }

    private function guarded(Route $route, Context $ctx): HtmlResponse
    {
        $req = $ctx->req;
        $who = $ctx->who;
        if ($route->access === Route::PUBLIC) {
            if ($who !== null && $req->method !== 'POST') {
                // Signed in already (another tab): the sign-in page leads on to the page it was asked for (behaviour item 1).
                return HtmlResponse::redirect(($req->path === '/ui/login' ? AuthController::safeBack($req->param('back')) : null) ?? '/ui/');
            }
        } else {
            // The staff chat's routes (CW-1271, PLAN 3.4 item 2) answer the page's script like a passive route, sent by itself or not: 401, never
            // the sign-in page, so no chat address ever goes into its back=.
            if (($route->passive || str_starts_with($route->pattern, ChatController::PATH . '/')) && ($who === null || $who->mustChangePassword)) {
                // A passive route (the poll of who is here) is never sent on to the sign-in or the password page: a page's goodbye
                // (navigator.sendBeacon) follows redirects, and the page it lands on would mark a session seen (the Codex review of
                // c62e742, a2; docs/decisions.md LV26). The page's script reads 401 as signed out. handle() still clears a dead cookie.
                return $ctx->json(['signed_out' => true], 401);
            }
            if ($who === null) {
                if ($req->cookie(self::SESSION_COOKIE) === null && self::openedFromElsewhere($req)) {
                    return self::opening(self::signInPath($req, false));
                }
                // A session that ended: the sign-in page says why (plan F056)
                return HtmlResponse::redirect(self::signInPath($req, $ctx->sessionEnded())); // handle() clears the cookie
            }
            if ($who->mustChangePassword && !in_array($req->path, ['/ui/password', '/ui/logout'], true)) {
                return HtmlResponse::redirect('/ui/password');
            }
            if ($route->access !== Route::ANY && !$who->can($route->access)) {
                throw new CwException($route->access === Route::LEAD ? 'lead_required' : 'role_not_allowed', self::refusal($route->access, $who, $req->method), 403);
            }
            // CW-1198 (0088; docs/decisions.md OV9; the Codex review of the plan, H1): a person who holds a limited job reaches only the open-to-all
            // routes listed by hand for THAT job (CW-1279, BW26: LIMITED_ROUTES, each job its own; Home, which sends them on; their own password and
            // sign-out; the owner's Real profit drill-down and chat); every other one (a page that refuses the others itself) is refused here,
            // before its handler, and a new one stays refused until listed.
            if ($route->access === Route::ANY && Permissions::hasLimited($who->roles) && !in_array($route->method . ' ' . $route->pattern, self::limitedAny($who->roles), true)) {
                throw new CwException('role_not_allowed', Words::say('UI', Permissions::limitedJobs($who->roles) === [Permissions::BOND_KEEPER] ? 'keeper_refused'
                    : 'limited_refused', Words::roles($who->roles)), 403);
            }
        }
        if ($req->method === 'POST') {
            // Goods in on one page (docs/decisions.md GV19): a delivery's form whose photos and papers were too big together (PHP's
            // post_max_size) arrived empty: its page again, saying what to do, instead of a bare error. Nothing is changed (no form came).
            if ($req->post === [] && $req->files === [] && (int) ($req->header('content-length') ?? '0') > UiRequest::postMaxBytes()
                && preg_match('#^/ui/receiving/([1-9][0-9]{0,17})/lines$#D', $req->path, $m) === 1) {
                $this->checkOrigin($req);
                return (new \CW\Ui\Controller\ReceivingController())->droppedBody($ctx, (int) $m[1]);
            }
            // A body over the UI pool's post_max_size (2M) reaches PHP with no fields and no files at all: say so (413)
            // rather than "this form has expired" (the CSRF field was dropped with the rest).
            if ($req->post === [] && $req->files === [] && (int) ($req->header('content-length') ?? '0') > UiRequest::MAX_UPLOAD_BYTES) {
                throw new CwException('too_large', Words::error('too_large', '', intdiv(UiRequest::MAX_UPLOAD_BYTES, 1_048_576)), 413);
            }
            // PHP drops the fields past max_input_vars without a word: a POST that arrives with that many may have lost
            // some (a typed charge, a line's packs), so nothing is done with it (I73).
            if (count($req->post) >= UiRequest::maxInputVars()) {
                throw new CwException('form_truncated', Words::error('form_truncated', '', UiRequest::maxInputVars()), 400);
            }
            $this->checkOrigin($req);
            $token = $req->field('csrf');
            // A public form (the sign-in) always carries the pre-login token, even when the browser holds a
            // session by now (a second tab): that POST replaces the session. Every other form is bound to the session.
            $ok = $route->access !== Route::PUBLIC && $who !== null
                ? $ctx->csrf->validForSession($who->sessionId, $token)
                : $ctx->csrf->validForPre($ctx->pre, $token);
            if (!$ok) {
                if ($route->access === Route::PUBLIC && $req->path === '/ui/login') {
                    // The sign-in form was open longer than its cookie lives (1 hour), or the cookie went: the form again, with the
                    // e-mail kept and a plain word, instead of an error page (behaviour item 3, F059). Still 403 and no sign-in attempt.
                    return (new AuthController())->expired($ctx);
                }
                throw new CwException('csrf', Words::error('csrf'), 403);
            }
            if ($route->passive && $who !== null && $req->field('active') === '1') {
                $ctx->sessions()->touch($who->sessionId); // the person did something: seen now, after the checks (M20)
            }
        }
        return ($route->handler)($ctx);
    }

    /**
     * The open-to-all routes a holder of limited jobs reaches (BW26): those every job they hold lists (LIMITED_ROUTES); [] for nobody else.
     *
     * @param list<string> $roles
     * @return list<string>
     */
    public static function limitedAny(array $roles): array
    {
        $out = null;
        foreach (Permissions::limitedJobs($roles) as $job) {
            $list = self::LIMITED_ROUTES[$job] ?? [];
            $out = $out === null ? $list : array_values(array_intersect($out, $list));
        }
        return $out ?? [];
    }

    /**
     * Where a request without a live session is sent (behaviour item 1, F056, F057): the sign-in page, saying why when a session
     * ended (`why=signed_out`) or when a form was sent that is now lost (`why=lost`: "What you sent was NOT saved"), and with the
     * page to return to after the sign-in (`back`): the page itself for a GET, the page the form was on for a POST (its
     * same-origin Referer). Only a safe local page path is carried (AuthController::safeBack); Home is the default anyway.
     */
    private static function signInPath(UiRequest $req, bool $ended): string
    {
        $query = [];
        if ($req->method === 'POST') {
            // Signing out without a session: there is nothing to lose.
            if ($req->path !== '/ui/logout') {
                $query['why'] = 'lost';
                $query['back'] = AuthController::safeBack(self::refererPath($req));
            }
        } else {
            if ($ended) {
                $query['why'] = 'signed_out';
            }
            $own = $req->query;
            // a "Done: …" of the last visit is not said again; a shop switch is never carried through the sign-in (CW-1198, OV8: it belongs
            // to the session that drew it)
            unset($own['notice'], $own['prev'], $own[StoreChoice::PICK]);
            $qs = http_build_query($own, '', '&', PHP_QUERY_RFC3986);
            $query['back'] = AuthController::safeBack($req->path . ($qs === '' ? '' : '?' . $qs));
        }
        $query = array_filter($query, static fn (?string $v): bool => $v !== null);
        return '/ui/login' . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * A page of its own opened by a link on another site, in a web mail or a chat (OL1): the browser says so (Sec-Fetch-*). It then keeps our
     * SameSite=Strict cookies back, so CW cannot know whether this person is signed in. Never a form, a frame, a picture or a script, and
     * never a page that uses something up when it opens (USED_UP_BY_OPENING): another site must not be able to open that one.
     */
    private static function openedFromElsewhere(UiRequest $req): bool
    {
        return $req->method === 'GET' && $req->header('sec-fetch-site') === 'cross-site' && $req->header('sec-fetch-mode') === 'navigate'
            && $req->header('sec-fetch-dest') === 'document' && preg_match(self::USED_UP_BY_OPENING, $req->path) !== 1;
    }

    /**
     * The opening page (OL1): it leads on at once to the sign-in address, asked for by this site itself this time, so the cookies come along: a
     * signed-in person goes on to the page (guarded()), anybody else gets the sign-in form. That address never answers with this page: no circle.
     */
    private static function opening(string $signInPath): HtmlResponse
    {
        $to = Html::e($signInPath);
        return new HtmlResponse(200, '<!doctype html><html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta http-equiv="refresh" content="0;url=' . $to . '"><title>' . Html::e(Words::UI['opening']) . '</title></head><body><p><a href="' . $to . '">'
            . Html::e(Words::UI['opening_go']) . '</a></p></body></html>');
    }

    /** The path and query of the Referer when it is this site's own page, else null. */
    private static function refererPath(UiRequest $req): ?string
    {
        $ref = $req->header('referer');
        $host = $req->header('host');
        if ($ref === null || $host === null || strlen($ref) > 2048) {
            return null;
        }
        $p = parse_url($ref);
        if (!is_array($p) || !isset($p['host'], $p['path'])) {
            return null;
        }
        $given = $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        if (strcasecmp($given, $host) !== 0) {
            return null;
        }
        return $p['path'] . (isset($p['query']) && $p['query'] !== '' ? '?' . $p['query'] : '');
    }

    /** A browser that says where the POST came from must say "here". (Absent headers: the token and SameSite=Strict decide.) */
    private function checkOrigin(UiRequest $req): void
    {
        $site = $req->header('sec-fetch-site');
        if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) {
            throw new CwException('csrf', Words::error('cross_site'), 403);
        }
        $origin = $req->header('origin');
        if ($origin !== null) {
            $host = $req->header('host');
            $originHost = parse_url($origin, PHP_URL_HOST);
            $originPort = parse_url($origin, PHP_URL_PORT);
            $given = is_string($originHost) ? $originHost . (is_int($originPort) ? ':' . $originPort : '') : null;
            if ($host === null || $given === null || strcasecmp($given, $host) !== 0) {
                throw new CwException('csrf', Words::error('cross_site'), 403);
            }
        }
    }

    /**
     * Why a page or a button is refused, in jobs (plan F037-F040): who it is for and what the person is, or, when it is Admin
     * alone that keeps it from them, that and the one fix (correction a: ask for Admin to be taken off, never a second account).
     */
    public static function refusal(string $access, \CW\Auth\StaffIdentity $who, string $method = 'GET'): string
    {
        $perm = $access; // Route::DECIDE and Route::LEAD are permissions too
        $look = $method === 'GET' || $method === 'HEAD';
        if (Permissions::blockedByAdmin($who->roles, $perm)) {
            $jobs = array_values(array_filter(Permissions::switchedOff($who->roles), static fn (string $r): bool => Permissions::can([$r], $perm)));
            return ($look ? 'You cannot open this page' : 'You cannot do this') . ' while this account has Admin: Admin switches off your '
                . Words::andList(array_map(static fn (string $r): string => Words::of('ROLE', $r), $jobs)) . (count($jobs) === 1 ? ' job.' : ' jobs.')
                . ($look ? '' : ' Nothing was changed.') . ' Ask ' . Words::ASK . ' to take Admin off this account.';
        }
        return match ($access) {
            Route::DECIDE => Words::error('decide_required'),
            Route::LEAD => Words::error('lead_only'),
            default => ($look ? 'This page is for ' . Words::whoCan($perm) . '.'
                    : 'Only ' . Words::whoCan($perm) . ' can do this. Nothing was changed.')
                . ' You work as: ' . Words::roles($who->roles) . '. If you need it for your work, ask ' . Words::ASK_ROLE . '.',
        };
    }

    public function router(): Router
    {
        if ($this->router !== null) {
            return $this->router;
        }
        $auth = new AuthController();
        $dash = new DashboardController();
        $review = new ReviewController();
        $items = new ItemController();
        $search = new SearchController();
        $people = new PeopleController();
        $documents = new DocumentsController();
        $reviews = new ReviewsController();
        $reference = new ReferenceController();
        $files = new FilesController();
        $suppliers = new SuppliersController();
        $supplierItems = new SupplierItemsController();
        $orders = new PurchaseOrdersController();
        $reorder = new ReorderController();
        $sales = new SalesHistoryController();
        $r = new Router();
        $r->add('GET', '/ui/login', Route::PUBLIC, $auth->loginForm(...));
        $r->add('POST', '/ui/login', Route::PUBLIC, $auth->login(...));
        $r->add('POST', '/ui/logout', Route::ANY, $auth->logout(...));
        // The sign-out address opened from the history or a bookmark (behaviour item 2, F043): never signs anybody out (a GET
        // could be sent by any page); signed in it leads Home, signed out to the sign-in page.
        $r->add('GET', '/ui/logout', Route::PUBLIC, $auth->signedOut(...));
        // A person sets their own password with their phone's code (G06, Y20, Y22): set up on the screen, or told to choose a new one.
        $r->add('GET', '/ui/enrol', Route::PUBLIC, $auth->enrolForm(...));
        $r->add('POST', '/ui/enrol', Route::PUBLIC, $auth->enrol(...));
        $r->add('GET', '/ui/new-code', Route::PUBLIC, $auth->newCodeForm(...));
        $r->add('POST', '/ui/new-code', Route::PUBLIC, $auth->newCode(...));
        $r->add('GET', '/ui/password', Route::ANY, $auth->passwordForm(...));
        $r->add('POST', '/ui/password', Route::ANY, $auth->password(...));
        $r->add('GET', '/ui', Route::ANY, $dash->index(...));
        $r->add('GET', '/ui/', Route::ANY, $dash->index(...));
        // The linking screens: linking.view (the inventory roles never had them, I14); search and items: catalogue.view.
        $r->add('GET', '/ui/review', 'linking.view', $review->queue(...));
        $r->add('GET', '/ui/review/listing/{id}', 'linking.view', $review->listing(...));
        $r->add('POST', '/ui/review/listing/{id}/decide', Route::DECIDE, $review->decide(...));
        // The lists' Check & match fold (docs/decisions.md CM1): read only, a fragment for app.js; its answers post to the decide route.
        $r->add('GET', '/ui/review/listing/{id}/check', Route::DECIDE, $review->check(...));
        $r->add('POST', '/ui/review/decision/{id}/approve', Route::LEAD, $review->approve(...));
        $r->add('POST', '/ui/review/decision/{id}/withdraw', Route::DECIDE, $review->withdraw(...));
        // Store-wise review and bulk action (M46-M53, U106-U112): Store Products for everyone with linking.view; the ticked rows of a
        // list for whoever may decide one (each row checked again by BulkDecisions and DecisionService); the batch page is the result.
        $bulk = new BulkController();
        $r->add('GET', '/ui/review/store', 'linking.view', (new StoreProductsController())->index(...));
        $r->add('POST', '/ui/review/bulk', Route::DECIDE, $bulk->run(...));
        $r->add('GET', '/ui/review/batches/{id}', 'linking.view', $bulk->show(...));
        // Store Products' "Create new warehouse products for these" (NF1-NF8), a matching lead's: the preview of the new
        // product each ticked row would get (a POST because it carries the ticks; it saves nothing), and its apply, row by row through
        // BulkDecisions and DecisionService `new_item`, ending on the batch page above.
        $storeNew = new StoreNewItemsController();
        $r->add('POST', StoreNewItemsController::PREVIEW, Route::LEAD, $storeNew->preview(...));
        $r->add('POST', StoreNewItemsController::APPLY, Route::LEAD, $storeNew->apply(...));
        // By Item (U113-U122, M54): every warehouse product with its match on each store, and its CSV, for everyone with
        // linking.view; the picker of a website product for one product on one store for whoever may decide. All three only read:
        // "Choose" leads to the website product's page above, whose decide route is the only one that changes a match.
        $byProduct = new ByProductController();
        $r->add('GET', '/ui/review/products', 'linking.view', $byProduct->index(...));
        $r->add('GET', '/ui/review/products.csv', 'linking.view', $byProduct->csv(...));
        $r->add('GET', '/ui/review/products/{id}/map', Route::DECIDE, $byProduct->map(...));
        // Its quick match in a cell of the list (the owner's request of 20 Oct 2026): the same variants as a fragment, read only.
        $r->add('GET', '/ui/review/products/{id}/map/options', Route::DECIDE, $byProduct->options(...));
        // By Item's bulk action (M55-M59, U123-U130), for whoever may decide: the preview of what would happen to the suggested
        // variants of the ticked items (a POST because it carries the ticked rows; it saves nothing), and its apply, which goes
        // row by row through BulkDecisions and DecisionService and ends on the batch page above.
        $byItemBulk = new ByItemBulkController();
        $r->add('POST', '/ui/review/products/bulk', Route::DECIDE, $byItemBulk->preview(...));
        $r->add('POST', '/ui/review/products/bulk/apply', Route::DECIDE, $byItemBulk->apply(...));
        // Simple matching (docs/decisions.md SM1-SM9; the owner's request of 25 Oct 2026): every warehouse product with its match on each
        // store, for everyone with linking.view; a cell's choices (read only, a fragment for app.js) and its Apply for whoever may decide.
        // Apply sends the decide route's request (ReviewController::decisionRequest) to DecisionService, the only code that changes a match.
        $simple = new SimpleMatchController();
        $r->add('GET', SimpleMatchController::PATH, 'linking.view', $simple->index(...));
        $r->add('GET', SimpleMatchController::OPTIONS, Route::DECIDE, $simple->options(...));
        $r->add('POST', SimpleMatchController::APPLY, Route::DECIDE, $simple->apply(...));
        // New Variants (M60-M62, U131-U138): one store's variants first seen in a period, and its CSV, for everyone with linking.view.
        // Both only read: the seed ("Create as new items") is the bulk route above (source `new`), each row checked again by
        // BulkDecisions and DecisionService; "Open" is the website product's page above.
        $newVariants = new NewVariantsController();
        $r->add('GET', NewVariantsController::PATH, 'linking.view', $newVariants->index(...));
        $r->add('GET', NewVariantsController::PATH . '.csv', 'linking.view', $newVariants->csv(...));
        // Duplicates (M34): Vape and Go's own duplicate listings; everyone with linking.view looks, a mapping lead decides (merge,
        // keep separate, split), checked again by DecisionService.
        $duplicates = new DuplicatesController();
        $r->add('GET', '/ui/review/duplicates', 'linking.view', $duplicates->index(...));
        $r->add('GET', '/ui/review/duplicates/{id}', 'linking.view', $duplicates->show(...));
        $r->add('POST', '/ui/review/duplicates/{id}/decide', Route::LEAD, $duplicates->decide(...));
        $r->add('POST', '/ui/review/duplicates/{id}/split', Route::LEAD, $duplicates->split(...));
        // CW-1145 (HY5): the shop items an orders_only shop's paid orders named that CW could not link; everyone with linking.view looks, a
        // matching lead or a manager closes one with a reason (checked again by CW\Queues\OrdersOnlyExceptions).
        $shopItems = new \CW\Ui\Controller\ShopItemsController();
        $r->add('GET', \CW\Ui\Controller\ShopItemsController::PATH, 'linking.view', $shopItems->index(...));
        // (the Close is not a matching decision, so it is not under /ui/review/: those need a deciding role, and a manager closes too)
        $r->add('POST', \CW\Ui\Controller\ShopItemsController::CLOSE . '/{id}/close', 'linking.view', $shopItems->close(...));
        // The Key spot-check (M28): read-only; the owner decides each member on the listing page above.
        $samples = new SamplesController();
        $r->add('GET', '/ui/review/samples', 'linking.view', $samples->index(...));
        $r->add('GET', '/ui/review/samples/{id}', 'linking.view', $samples->show(...));
        $r->add('GET', '/ui/items/{id}', 'catalogue.view', $items->show(...));
        // The Suppliers card's "+ Add" (docs/decisions.md DG3): opens the chosen supplier's "add an item" form with this item chosen.
        $r->add('GET', '/ui/items/{id}/add-supplier', 'suppliers.manage', $items->addSupplier(...));
        $r->add('GET', '/ui/search', 'catalogue.view', $search->index(...));
        // The item card and barcodes (IM3, I100-I112): everyone with catalogue.view reads the cards list and the item page; the
        // catalogue team (catalogue.edit, checked again by CW\Catalogue\*, never admin) changes cards, barcodes and decides the
        // barcode review.
        $cards = new ItemCardsController();
        $barcodes = new BarcodesController();
        $r->add('GET', '/ui/items/cards', 'catalogue.view', $cards->index(...));
        $r->add('GET', '/ui/items/cards.csv', 'catalogue.view', $cards->csv(...));
        $r->add('GET', '/ui/items/cards/import', 'catalogue.edit', $cards->importForm(...));
        $r->add('POST', '/ui/items/cards/import', 'catalogue.edit', $cards->import(...));
        $r->add('GET', '/ui/items/{id}/card', 'catalogue.edit', $cards->form(...));
        $r->add('POST', '/ui/items/{id}/card', 'catalogue.edit', $cards->save(...));
        $r->add('POST', '/ui/items/{id}/card/accept', 'catalogue.edit', $cards->accept(...));
        $r->add('POST', '/ui/items/{id}/card/confirm', 'catalogue.edit', $cards->confirm(...));
        $r->add('POST', '/ui/items/{id}/barcodes', 'catalogue.edit', $barcodes->add(...));
        // IM10 (I158): the selling-mode switch of a legacy item, per website.
        $r->add('POST', '/ui/items/{id}/selling-mode', 'modes.set', (new SellingModeController())->set(...));
        $r->add('POST', '/ui/items/{id}/barcodes/remove', 'catalogue.edit', $barcodes->remove(...));
        $r->add('POST', '/ui/items/{id}/barcodes/units', 'catalogue.edit', $barcodes->setUnits(...));
        // An item's own name (docs/decisions.md IR1-IR4): the catalogue team, checked again by CW\Catalogue\ItemNames (never admin).
        $r->add('POST', '/ui/items/{id}/name', 'catalogue.edit', (new ItemNameController())->save(...));
        $r->add('GET', '/ui/items/barcodes', 'catalogue.edit', $barcodes->queue(...));
        $r->add('POST', '/ui/items/barcodes/{id}/decide', 'catalogue.edit', $barcodes->decide(...));
        // People and roles (I13): admin and auditor look, admin changes.
        $r->add('GET', '/ui/people', 'staff.view', $people->index(...));
        $r->add('GET', '/ui/people/{id}', 'staff.view', $people->show(...));
        $r->add('POST', '/ui/people/{id}/roles', 'staff.manage', $people->roles(...));
        $r->add('POST', '/ui/people/{id}/active', 'staff.manage', $people->active(...));
        $r->add('GET', '/ui/people.csv', 'staff.view', $people->csv(...));
        // The set-it-yourself pack (G06, Y20-Y25): add a person (their QR code once), a new sign-in code, a new password chosen by the
        // person, signing out one device or all, withdrawing a request for Admin or Reviewer. Only an admin (staff.manage), checked
        // again by StaffAdmin / RoleRequests; a reviewer decides the requests (staff.approve).
        $r->add('POST', '/ui/people', 'staff.manage', $people->create(...));
        $r->add('POST', '/ui/people/{id}/sheet', 'staff.manage', $people->newSheet(...));
        $r->add('POST', '/ui/people/{id}/authenticator', 'staff.manage', $people->authenticator(...));
        $r->add('POST', '/ui/people/{id}/password', 'staff.manage', $people->password(...));
        // CW-1198 (0088, OV8): the shop the person's Profit pages open on
        $r->add('POST', '/ui/people/{id}/default-shop', 'staff.manage', $people->defaultShopSave(...));
        $r->add('POST', '/ui/people/{id}/sign-out', 'staff.manage', $people->signOut(...));
        $r->add('POST', '/ui/people/{id}/request/withdraw', 'staff.manage', $people->withdrawRequest(...));
        $requests = new StaffRequestsController();
        $r->add('GET', '/ui/staff-requests', 'staff.approve', $requests->index(...));
        $r->add('POST', '/ui/staff-requests/{id}/approve', 'staff.approve', $requests->approve(...));
        $r->add('POST', '/ui/staff-requests/{id}/reject', 'staff.approve', $requests->reject(...));
        // Documents (IM1, I17-I27): the list and pages for documents.view; posting and reversing are checked per type by
        // CW\Documents\Documents (doc.<TYPE>.post), the kind of a review task likewise (documents.review / documents.approve).
        $r->add('GET', '/ui/documents', 'documents.view', $documents->index(...));
        $r->add('GET', '/ui/documents/reviews', 'documents.review', $reviews->queue(...));
        $r->add('POST', '/ui/documents/reviews/{id}/approve', 'documents.review', $reviews->approve(...));
        $r->add('POST', '/ui/documents/reviews/{id}/reject', 'documents.review', $reviews->reject(...));
        $r->add('GET', '/ui/documents/{id}', 'documents.view', $documents->show(...));
        $r->add('GET', '/ui/documents/{id}/pdf', 'documents.view', $documents->pdf(...));
        $r->add('POST', '/ui/documents/{id}/reverse', 'documents.view', $documents->reverse(...));
        $r->add('GET', '/ui/files/{id}', 'documents.view', $files->show(...));
        // The set-it-yourself pack (0019, Y4-Y19, Y30-Y35): everyone looks at the settings, rules, reasons and warehouses
        // (reference.view); an admin or a reviewer changes them (settings.manage, checked again by the services). The websites, the
        // safety checks (system.view) and the audit log (audit.view) are read only.
        $reasons = new ReasonsController();
        $r->add('GET', '/ui/reference/reasons', 'reference.view', $reasons->index(...));
        $r->add('POST', '/ui/reference/reasons', 'settings.manage', $reasons->add(...));
        $r->add('GET', '/ui/reference/reasons/reason', 'reference.view', $reasons->show(...));
        $r->add('POST', '/ui/reference/reasons/reason', 'settings.manage', $reasons->change(...));
        $r->add('GET', '/ui/reference/reasons.csv', 'reference.view', $reference->reasonsCsv(...));
        $r->add('GET', '/ui/reference/series', 'reference.view', $reference->series(...));
        $r->add('GET', '/ui/reference/settings', 'reference.view', $reference->settings(...));
        $setting = new SettingsController();
        $r->add('GET', '/ui/reference/settings/setting', 'reference.view', $setting->show(...));
        $r->add('POST', '/ui/reference/settings/setting', 'settings.manage', $setting->save(...));
        $approvals = new ApprovalsController();
        $r->add('GET', '/ui/reference/approvals', 'reference.view', $approvals->index(...));
        $r->add('POST', '/ui/reference/approvals', 'settings.manage', $approvals->save(...));
        $warehouses = new WarehousesController();
        $r->add('GET', '/ui/reference/warehouses', 'reference.view', $warehouses->index(...));
        $r->add('POST', '/ui/reference/warehouses', 'settings.manage', $warehouses->add(...));
        $r->add('GET', '/ui/reference/warehouses/{id}', 'reference.view', $warehouses->show(...));
        $r->add('POST', '/ui/reference/warehouses/{id}', 'settings.manage', $warehouses->change(...));
        $access = new AccessController();
        $r->add('GET', '/ui/reference/access', 'reference.view', $access->index(...));
        // ---- Pack E (PE2-PE8): which jobs can do a task, changed by an admin or a reviewer (Admin\RolePermissions re-checks every rule).
        $r->add('POST', '/ui/reference/access', 'settings.manage', $access->save(...));
        // ---- Pack E (PE1, PE8-PE11): the Reports tabs, read only (each also as a CSV of what the page lists).
        $reports = new ReportsController();
        foreach (ReportsController::PAGES as $slug => $perm) {
            $r->add('GET', '/ui/reports/' . $slug, $perm, $reports->page(...));
            $r->add('GET', '/ui/reports/' . $slug . '.csv', $perm, $reports->csv(...));
            // the same rows as an Excel file (the Reports board's Export, docs/decisions.md DG7)
            $r->add('GET', '/ui/reports/' . $slug . '.xlsx', $perm, $reports->xlsx(...));
        }
        // the valuation as a PDF (docs/decisions.md AO5)
        $r->add('GET', '/ui/reports/stock-value.pdf', ReportsController::PAGES['stock-value'], $reports->pdf(...));
        // ---- end Pack E
        // ---- Profit step 1 (0074; docs/decisions.md PR23-PR28): read only, the Finance job (profit.view).
        $profit = new ProfitController();
        $r->add('GET', ProfitController::PATH, ProfitController::PERM, $profit->summary(...));
        $r->add('GET', ProfitController::PATH . '/periods', ProfitController::PERM, $profit->periods(...));
        $r->add('GET', ProfitController::PATH . '/by', ProfitController::PERM, $profit->breakdown(...));
        $r->add('GET', ProfitController::PATH . '/orders', ProfitController::PERM, $profit->orders(...));
        $r->add('GET', ProfitController::PATH . '/orders/view', ProfitController::PERM, $profit->order(...));
        $r->add('GET', ProfitController::PATH . '/no-cost', ProfitController::PERM, $profit->noCost(...));
        // the swap release (docs/decisions.md SW7): the swap links not counted yet, read only (profit.view)
        $r->add('GET', ProfitController::PATH . '/swaps', ProfitController::PERM, $profit->swaps(...));
        // CW-1147 (docs/decisions.md RPL3-RPL7): Profit > Replacements, read only (profit.view), and its list as files
        $r->add('GET', ProfitController::PATH . '/replacements', ProfitController::PERM, $profit->replacements(...));
        $r->add('GET', ProfitController::PATH . '/replacements.csv', ProfitController::PERM, $profit->replacementsCsv(...));
        $r->add('GET', ProfitController::PATH . '/replacements.xlsx', ProfitController::PERM, $profit->replacementsXlsx(...));
        // ---- CW-1198 (0088; docs/decisions.md OV9): the Dashboard, the Profit section's first page, read only (profit.view).
        $r->add('GET', ProfitController::PATH . '/dashboard', ProfitController::PERM, $profit->dashboard(...));
        // its tables, and Profit by day's and Profit by product's, as files (CW-1198, PLAN 5.5; the owner's Q1: downloads yes)
        $r->add('GET', ProfitController::PATH . '/dashboard.csv', ProfitController::PERM, $profit->dashboardCsv(...));
        $r->add('GET', ProfitController::PATH . '/dashboard.xlsx', ProfitController::PERM, $profit->dashboardXlsx(...));
        $r->add('GET', ProfitController::PATH . '/periods.csv', ProfitController::PERM, $profit->periodsCsv(...));
        $r->add('GET', ProfitController::PATH . '/periods.xlsx', ProfitController::PERM, $profit->periodsXlsx(...));
        $r->add('GET', ProfitController::PATH . '/by.csv', ProfitController::PERM, $profit->breakdownCsv(...));
        $r->add('GET', ProfitController::PATH . '/by.xlsx', ProfitController::PERM, $profit->breakdownXlsx(...));
        // ---- The delivery bills (0077; docs/decisions.md DL23): Finance and the Delivery bills job look; the job uploads, replaces and undoes.
        $bills = new DeliveryBillsController();
        $r->add('GET', DeliveryBillsController::PATH, DeliveryBillsController::PERM_VIEW, $bills->list(...));
        $r->add('POST', DeliveryBillsController::PATH . '/upload', DeliveryBillsController::PERM_UPLOAD, $bills->upload(...));
        $r->add('POST', DeliveryBillsController::PATH . '/store', DeliveryBillsController::PERM_UPLOAD, $bills->store(...)); // a checked Royal Mail bill (DL79)
        $r->add('POST', DeliveryBillsController::PATH . '/labels', DeliveryBillsController::PERM_UPLOAD, $bills->labels(...));
        // a Royal Mail bill's PDF or photo Claude reads for the person who sent it (CW-1182, AI3): the page that waits, then the check
        $r->add('GET', DeliveryBillsController::PATH . '/read/{id}', DeliveryBillsController::PERM_UPLOAD, $bills->reading(...));
        // Parcel2Go (CW-1160, 0085; docs/decisions.md PGL11): its labels (Finance and the Delivery bills job look) and the write-only key page (the job)
        $p2g = new Parcel2GoController();
        $r->add('GET', Parcel2GoController::PATH, Parcel2GoController::PERM_VIEW, $p2g->lines(...));
        $r->add('GET', Parcel2GoController::PATH . '/key', Parcel2GoController::PERM_KEY, $p2g->keyPage(...));
        $r->add('POST', Parcel2GoController::PATH . '/key', Parcel2GoController::PERM_KEY, $p2g->key(...));
        $r->add('GET', DeliveryBillsController::PATH . '/{id}', DeliveryBillsController::PERM_VIEW, $bills->bill(...));
        $r->add('POST', DeliveryBillsController::PATH . '/{id}/replace', DeliveryBillsController::PERM_UPLOAD, $bills->replace(...));
        $r->add('POST', DeliveryBillsController::PATH . '/{id}/undo', DeliveryBillsController::PERM_UPLOAD, $bills->undo(...));
        // ---- CW-1150 (0079; docs/decisions.md EX13-EX15): the real profit (Finance), the expenses and the regular costs (Finance and the
        // Expenses job look; the job writes), Settings > Expense types (everyone looks; an admin or a reviewer changes them).
        $r->add('GET', ProfitController::PATH . '/real', ProfitController::PERM, $profit->real(...));
        // CW-1197 (0087; docs/decisions.md DE12): Profit > Delivery not billed yet, read only (no POST), the Real profit line's drill-down
        // open to every signed-in person: the page itself lets in profit.view while the estimate is on, settings.manage in preview, nobody while off
        // (the Codex review of d10a2030, M4), checked inside the page's own snapshot
        $r->add('GET', ProfitController::PATH . '/not-billed', \CW\Ui\Route::ANY, $profit->notBilled(...));
        $exp = new ExpensesController();
        $r->add('GET', ExpensesController::PATH, ExpensesController::PERM_VIEW, $exp->list(...));
        $r->add('GET', ExpensesController::PATH . '/new', ExpensesController::PERM_EDIT, $exp->newForm(...));
        $r->add('POST', ExpensesController::PATH . '/new', ExpensesController::PERM_EDIT, $exp->add(...));
        // an invoice's PDF or photo Claude reads to fill the form (CW-1182, AI5): sent from the add form or an expense's Change, then the page that waits
        $r->add('POST', ExpensesController::PATH . '/read', ExpensesController::PERM_EDIT, $exp->read(...));
        $r->add('GET', ExpensesController::PATH . '/read/{id}', ExpensesController::PERM_EDIT, $exp->reading(...));
        $r->add('POST', ExpensesController::PATH . '/{id}/read', ExpensesController::PERM_EDIT, $exp->readChange(...));
        $r->add('GET', ExpensesController::PATH . '/suppliers', ExpensesController::PERM_VIEW, $exp->suppliers(...));
        $r->add('POST', ExpensesController::PATH . '/suppliers/add', ExpensesController::PERM_EDIT, $exp->addSupplier(...));
        $r->add('POST', ExpensesController::PATH . '/suppliers/{id}/change', ExpensesController::PERM_EDIT, $exp->changeSupplier(...));
        $r->add('GET', ExpensesController::PATH . '/{id}', ExpensesController::PERM_VIEW, $exp->show(...));
        // an expense's scanned file (its PDF or photo): papers.view (CW-1198, OV7; the owner's Q1: not the business owner's job)
        $r->add('GET', ExpensesController::PATH . '/{id}/file', ExpensesController::PERM_PAPERS, $exp->file(...));
        $r->add('POST', ExpensesController::PATH . '/{id}/change', ExpensesController::PERM_EDIT, $exp->change(...));
        $r->add('POST', ExpensesController::PATH . '/{id}/delete', ExpensesController::PERM_EDIT, $exp->delete(...));
        $reg = new RegularCostsController();
        $r->add('GET', RegularCostsController::PATH, ExpensesController::PERM_VIEW, $reg->list(...));
        $r->add('GET', RegularCostsController::PATH . '/new', ExpensesController::PERM_EDIT, $reg->newForm(...));
        $r->add('POST', RegularCostsController::PATH . '/new', ExpensesController::PERM_EDIT, $reg->add(...));
        $r->add('GET', RegularCostsController::PATH . '/{id}', ExpensesController::PERM_VIEW, $reg->show(...));
        $r->add('POST', RegularCostsController::PATH . '/{id}/change', ExpensesController::PERM_EDIT, $reg->change(...));
        $r->add('POST', RegularCostsController::PATH . '/{id}/amount', ExpensesController::PERM_EDIT, $reg->amount(...));
        $r->add('POST', RegularCostsController::PATH . '/{id}/delete', ExpensesController::PERM_EDIT, $reg->delete(...));
        // CW-1174 (0084; docs/decisions.md GPF12): Profit > Card fees: Finance and the Expenses job look; the job enters, changes and deletes invoices.
        $gpf = new GpFeesController();
        $r->add('GET', GpFeesController::PATH, GpFeesController::PERM_VIEW, $gpf->list(...));
        $r->add('POST', GpFeesController::PATH . '/new', GpFeesController::PERM_EDIT, $gpf->add(...));
        $r->add('GET', GpFeesController::PATH . '/{id}', GpFeesController::PERM_VIEW, $gpf->show(...));
        $r->add('POST', GpFeesController::PATH . '/{id}/change', GpFeesController::PERM_EDIT, $gpf->change(...));
        $r->add('POST', GpFeesController::PATH . '/{id}/delete', GpFeesController::PERM_EDIT, $gpf->delete(...));
        // CW-1177 (0096; docs/decisions.md PPF82): Profit > PayPal to look at: Finance (and the business owner) look (profit.view); the Expenses job
        // closes a PayPal payment out with no fee as a business cost or not business, and opens it again (expenses.edit; checked again by
        // PaypalFees inside its transaction, under the account's lock)
        $ppl = new PaypalLooksController();
        $r->add('GET', PaypalLooksController::PATH, PaypalLooksController::PERM_VIEW, $ppl->list(...));
        $r->add('POST', PaypalLooksController::PATH . '/{id}/close', PaypalLooksController::PERM_EDIT, $ppl->close(...));
        $r->add('POST', PaypalLooksController::PATH . '/{id}/reopen', PaypalLooksController::PERM_EDIT, $ppl->reopen(...));
        $types = new ExpenseTypesController();
        $r->add('GET', ExpenseTypesController::PATH, 'reference.view', $types->index(...));
        $r->add('POST', ExpenseTypesController::PATH . '/add', 'settings.manage', $types->add(...));
        $r->add('POST', ExpenseTypesController::PATH . '/{id}/change', 'settings.manage', $types->change(...));
        // Settings > Own items (CW-1153; docs/decisions.md VB4): everyone who reads the settings looks; an admin or a reviewer changes the list.
        $own = new OwnItemsController();
        $r->add('GET', OwnItemsController::PATH, 'reference.view', $own->index(...));
        $r->add('POST', OwnItemsController::PATH . '/add', 'settings.manage', $own->add(...));
        $r->add('POST', OwnItemsController::PATH . '/remove', 'settings.manage', $own->remove(...));
        $system = new SystemController();
        $r->add('GET', '/ui/system/sites', 'system.view', $system->sites(...));
        $r->add('GET', '/ui/system/checks', 'system.view', $system->checks(...));
        $r->add('GET', '/ui/system/audit', 'audit.view', $system->audit(...));
        $r->add('GET', '/ui/system/audit.csv', 'audit.view', $system->auditCsv(...));
        // Settings › APIs (0063; docs/decisions.md AK1-AK12): who looks after the system looks (as Stores); an Admin or a Reviewer saves,
        // checks and removes a key (settings.manage, checked again by Admin\ApiCredentials inside its transaction).
        $apis = new ApisController($this->erpTransport, $this->erpConfig);
        $r->add('GET', ApisController::PATH, 'system.view', $apis->show(...));
        $r->add('POST', ApisController::PATH, 'settings.manage', $apis->save(...));
        $r->add('POST', ApisController::PATH . '/check', 'settings.manage', $apis->check(...));
        $r->add('POST', ApisController::PATH . '/remove', 'settings.manage', $apis->remove(...));
        // The company details printed on POs (I90-I99): everyone reads; company.edit saves, company.confirm confirms and decides a
        // review of another reviewer's change (reviewer today, never admin; checked again by CW\Company\CompanyDetails).
        $company = new CompanyController();
        $r->add('GET', '/ui/reference/company', 'reference.view', $company->show(...));
        $r->add('GET', '/ui/reference/company/sample.pdf', 'reference.view', $company->samplePdf(...));
        $r->add('GET', '/ui/reference/company/edit', 'company.edit', $company->editForm(...));
        $r->add('POST', '/ui/reference/company', 'company.edit', $company->save(...));
        $r->add('POST', '/ui/reference/company/confirm', 'company.confirm', $company->confirm(...));
        $r->add('POST', '/ui/reference/company/reviews/{id}/approve', 'company.confirm', $company->approveReview(...));
        $r->add('POST', '/ui/reference/company/reviews/{id}/reject', 'company.confirm', $company->rejectReview(...));
        // Purchasing, Phase I-2 (IM4 suppliers, I38-I47): everyone with suppliers.view looks; buyers change (suppliers.manage,
        // checked again by CW\Suppliers\*); reviewers decide supplier tasks (suppliers.approve and the second-person rule).
        $r->add('GET', '/ui/purchasing/suppliers', 'suppliers.view', $suppliers->index(...));
        $r->add('GET', '/ui/purchasing/suppliers.csv', 'suppliers.view', $suppliers->csv(...));
        $r->add('GET', '/ui/purchasing/suppliers/new', 'suppliers.manage', $suppliers->newForm(...));
        $r->add('POST', '/ui/purchasing/suppliers', 'suppliers.manage', $suppliers->create(...));
        $r->add('POST', '/ui/purchasing/suppliers/tasks/{id}/approve', 'suppliers.approve', $suppliers->approve(...));
        $r->add('POST', '/ui/purchasing/suppliers/tasks/{id}/reject', 'suppliers.approve', $suppliers->reject(...));
        $r->add('POST', '/ui/purchasing/suppliers/tasks/{id}/withdraw', 'suppliers.manage', $suppliers->withdraw(...));
        $r->add('GET', '/ui/purchasing/suppliers/{id}', 'suppliers.view', $suppliers->show(...));
        $r->add('GET', '/ui/purchasing/suppliers/{id}/edit', 'suppliers.manage', $suppliers->editForm(...));
        $r->add('POST', '/ui/purchasing/suppliers/{id}', 'suppliers.manage', $suppliers->update(...));
        $r->add('POST', '/ui/purchasing/suppliers/{id}/request-activation', 'suppliers.manage', $suppliers->requestActivation(...));
        $r->add('POST', '/ui/purchasing/suppliers/{id}/deactivate', 'suppliers.manage', $suppliers->deactivate(...));
        $r->add('POST', '/ui/purchasing/suppliers/{id}/check-alone', 'suppliers.approve', $suppliers->checkAlone(...));
        $r->add('POST', '/ui/purchasing/suppliers/{id}/evidence', 'suppliers.manage', $suppliers->evidence(...));
        $r->add('GET', '/ui/purchasing/suppliers/{id}/items', 'suppliers.view', $supplierItems->index(...));
        $r->add('GET', '/ui/purchasing/suppliers/{id}/items.csv', 'suppliers.view', $supplierItems->csv(...));
        $r->add('GET', '/ui/purchasing/suppliers/{id}/items/new', 'suppliers.manage', $supplierItems->newForm(...));
        $r->add('POST', '/ui/purchasing/suppliers/{id}/items', 'suppliers.manage', $supplierItems->create(...));
        $r->add('GET', '/ui/purchasing/supplier-items/{id}', 'suppliers.view', $supplierItems->show(...));
        $r->add('POST', '/ui/purchasing/supplier-items/{id}', 'suppliers.manage', $supplierItems->update(...));
        $r->add('POST', '/ui/purchasing/supplier-items/{id}/price', 'suppliers.manage', $supplierItems->price(...));
        // Purchase orders (IM5, I48-I59): purchasing.view looks; doc.PO.post (buyers) acts, checked again by CW\PurchaseOrders\PurchaseOrders
        // (a draft is any buyer's to change: docs/decisions.md DA1); reviewers decide on the order's page through /ui/documents/reviews/{id}/*.
        $r->add('GET', '/ui/purchasing/orders', 'purchasing.view', $orders->index(...));
        $r->add('GET', '/ui/purchasing/orders.csv', 'purchasing.view', $orders->csv(...));
        // PO on one page (docs/decisions.md PX1-PX9): "New purchase order" is the page itself (no draft until its first real action); its one
        // form posts here (FormOnce) and, once the draft exists, to /{id}/lines; "+ Add new supplier" / "+ Add new item" are actions of that
        // form (suppliers.manage / items.create checked for the action and again by the services); the product box's choices are a
        // read-only fragment.
        $r->add('GET', '/ui/purchasing/orders/new', 'doc.PO.post', $orders->newPage(...));
        $r->add('GET', '/ui/purchasing/orders/products', 'doc.PO.post', $orders->products(...));
        $r->add('GET', '/ui/purchasing/orders/fetch', 'doc.PO.post', $orders->fetch(...)); // Fetch items (docs/decisions.md RF10)
        $r->add('POST', '/ui/purchasing/orders', 'doc.PO.post', $orders->create(...));
        // The lines' grid's "+ Add new item" by the script (docs/decisions.md KG21): the item and its pack, never the order; items.create inside.
        $r->add('POST', \CW\Ui\Controller\PoAddNew::NEW_ITEM['po'], 'doc.PO.post', static fn (Context $ctx): HtmlResponse => \CW\Ui\Controller\PoAddNew::newItemLine($ctx, 'po'));
        $r->add('GET', '/ui/purchasing/orders/{id}', 'purchasing.view', $orders->show(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/lines', 'doc.PO.post', $orders->lines(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/lines/import', 'doc.PO.post', $orders->import(...));
        $r->add('GET', '/ui/purchasing/orders/{id}/lines.csv', 'purchasing.view', $orders->linesCsv(...));
        $r->add('GET', '/ui/purchasing/orders/{id}/lines.xlsx', 'purchasing.view', $orders->linesXlsx(...));
        $r->add('GET', '/ui/purchasing/orders/{id}/pdf', 'purchasing.view', $orders->pdf(...));
        $r->add('GET', '/ui/purchasing/orders/{id}/items.pdf', 'purchasing.view', $orders->itemsPdf(...)); // the same order without prices (PL4)
        $r->add('POST', '/ui/purchasing/orders/{id}/approve', 'doc.PO.post', $orders->approve(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/send', 'doc.PO.post', $orders->send(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/cancel', 'doc.PO.post', $orders->cancel(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/amend', 'doc.PO.post', $orders->amend(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/copy', 'doc.PO.post', $orders->copy(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/close', 'doc.PO.post', $orders->close(...));
        $r->add('POST', '/ui/purchasing/orders/{id}/reopen', 'doc.PO.post', $orders->reopen(...)); // pack PO (PO8)
        $r->add('POST', '/ui/purchasing/orders/{id}/withdraw', 'doc.PO.post', $orders->withdraw(...));
        // Who is here on a draft order (the live drafts plan, step 3; docs/decisions.md LV3): the page's poll, for whoever may open the order; passive.
        \CW\Ui\Controller\LiveController::routes($r);
        // The reorder list and the sales history (IM9 basic, I60-I71): reorder.view looks; reorder.manage changes settings and
        // recalculates (checked again by CW\Reorder\ReorderSettings); doc.PO.post makes the drafts (checked again by PurchaseOrders).
        $r->add('GET', '/ui/purchasing/reorder', 'reorder.view', $reorder->index(...));
        $r->add('GET', '/ui/purchasing/reorder.csv', 'reorder.view', $reorder->csv(...));
        $r->add('POST', '/ui/purchasing/reorder/draft', 'doc.PO.post', $reorder->draft(...));
        $r->add('POST', '/ui/purchasing/reorder/later', 'reorder.manage', $reorder->later(...)); // CW-1303 (RF5)
        $r->add('POST', '/ui/purchasing/reorder/recalculate', 'reorder.manage', $reorder->recalculate(...));
        $r->add('GET', '/ui/purchasing/reorder/items/{id}', 'reorder.view', $reorder->item(...));
        $r->add('POST', '/ui/purchasing/reorder/items/{id}', 'reorder.manage', $reorder->saveItem(...));
        $r->add('GET', '/ui/purchasing/reorder/brands', 'reorder.view', $reorder->brands(...));
        $r->add('POST', '/ui/purchasing/reorder/brands', 'reorder.manage', $reorder->saveBrand(...));
        $r->add('GET', '/ui/purchasing/reorder/anomalies', 'reorder.view', $reorder->anomalies(...));
        $r->add('POST', '/ui/purchasing/reorder/anomalies', 'reorder.manage', $reorder->addAnomaly(...));
        $r->add('POST', '/ui/purchasing/reorder/anomalies/{id}/end', 'reorder.manage', $reorder->endAnomaly(...));
        $r->add('GET', '/ui/purchasing/sales-history', 'reorder.view', $sales->index(...));
        $r->add('GET', '/ui/purchasing/sales-history/unlinked.csv', 'reorder.view', $sales->unlinkedCsv(...));
        // --- Pack G: the reorder engine (docs/decisions.md PG6, PG7, PG9): the suppliers' spare days, the low-stock warnings CW keeps for the
        // websites, and "work out the list again" (reorder.view looks; reorder.manage changes, checked again by CW\Reorder\ReorderSettings).
        $reorderEngine = new Controller\ReorderEngineController();
        $r->add('GET', '/ui/purchasing/reorder/suppliers', 'reorder.view', $reorderEngine->suppliers(...));
        $r->add('POST', '/ui/purchasing/reorder/suppliers', 'reorder.manage', $reorderEngine->saveSupplier(...));
        $r->add('GET', '/ui/purchasing/reorder/low-stock', 'reorder.view', $reorderEngine->lowStock(...));
        $r->add('POST', '/ui/purchasing/reorder/low-stock', 'reorder.manage', $reorderEngine->saveLowStock(...));
        $r->add('POST', '/ui/purchasing/reorder/refresh', 'reorder.manage', $reorderEngine->refresh(...));
        // --- end of Pack G
        // Receiving (IM6, I-3; I125-I147): receiving.view looks; doc.GRN.post (goods_in, purchasing_desk, purchasing_manager) keys,
        // checks at the bench and posts, checked again by CW\Receiving\GoodsReceipts (a draft's lines anyone's who receives goods, DA1);
        // reviewers decide on the receipt's page through /ui/documents/reviews/{id}/*; incidents.view / incidents.resolve the register.
        $recv = new ReceivingController();
        $incidents = new IncidentsController();
        $r->add('GET', '/ui/receiving', 'receiving.view', $recv->index(...));
        $r->add('POST', '/ui/receiving', 'doc.GRN.post', $recv->create(...));
        $r->add('GET', '/ui/receiving/template.csv', 'receiving.view', $recv->template(...));
        $r->add('GET', '/ui/receiving/new', 'doc.GRN.post', $recv->newPage(...)); // Goods in on one page (GV13): the one way to start a delivery
        $r->add('GET', '/ui/receiving/bench', 'doc.GRN.post', $recv->benchList(...));
        $r->add('GET', '/ui/receiving/incidents', 'incidents.view', $incidents->index(...));
        $r->add('POST', '/ui/receiving/incidents/{id}', 'incidents.resolve', $incidents->resolve(...));
        $r->add('GET', '/ui/receiving/{id}', 'receiving.view', $recv->show(...));
        $r->add('POST', '/ui/receiving/{id}/lines', 'doc.GRN.post', $recv->lines(...));
        $r->add('GET', '/ui/receiving/{id}/products', 'doc.GRN.post', $recv->choices(...)); // the scan box's choices (docs/decisions.md GW3)
        $r->add('POST', '/ui/receiving/{id}/copy', 'doc.GRN.post', $recv->copy(...));
        $r->add('POST', '/ui/receiving/{id}/import', 'doc.GRN.post', $recv->import(...));
        $r->add('POST', '/ui/receiving/{id}/files', 'doc.GRN.post', $recv->files(...));
        $r->add('POST', '/ui/receiving/{id}/post', 'doc.GRN.post', $recv->post(...));
        $r->add('POST', '/ui/receiving/{id}/cancel', 'doc.GRN.post', $recv->cancel(...));
        $r->add('POST', '/ui/receiving/{id}/invoice', 'doc.GRN.post', $recv->invoice(...));
        $r->add('POST', '/ui/receiving/{id}/reverse', 'doc.GRN.post', $recv->reverse(...));
        $r->add('GET', '/ui/receiving/{id}/bench', 'doc.GRN.post', $recv->benchForm(...));
        $r->add('POST', '/ui/receiving/{id}/bench', 'doc.GRN.post', $recv->bench(...));
        // Stock (the owner's request of 8 Oct 2026): what each warehouse holds and every change, read only, for everyone who sees an
        // item's stock on its page (catalogue.view). Quality comes with pack A2b (Ui\Sections: "Soon").
        $stock = new StockController();
        $r->add('GET', '/ui/stock', 'catalogue.view', $stock->overview(...));
        $r->add('GET', '/ui/stock/movements', 'catalogue.view', $stock->movements(...));
        // Reservations (docs/decisions.md RS1-RS12): the stock the engine keeps for the stores' orders, for the same people. Read
        // only: GET routes and nothing else (CW\Reservations stays the only writer).
        $reservations = new ReservationsController();
        $r->add('GET', ReservationsController::PATH, 'catalogue.view', $reservations->index(...));
        $r->add('GET', ReservationsController::PATH . '.csv', 'catalogue.view', $reservations->csv(...));
        $r->add('GET', ReservationsController::PATH . '/{id}', 'catalogue.view', $reservations->show(...));
        // ---- Pack D (docs/decisions.md PD1, PD2): Stock › Sales, each store's orders, dispatch and returns. Read only: GET routes and
        // nothing else (CW\Reservations stays the only writer of an order, CW\Stock of the ledger), for sales.view. ----
        $storeOrders = new SalesController();
        $dispatch = new DispatchController();
        $returns = new SalesReturnsController();
        $r->add('GET', SalesController::PATH, 'sales.view', $storeOrders->index(...));
        $r->add('GET', SalesController::PATH . '.csv', 'sales.view', $storeOrders->csv(...));
        $r->add('GET', DispatchController::PATH, 'sales.view', $dispatch->index(...));
        $r->add('GET', SalesReturnsController::PATH, 'sales.view', $returns->index(...));
        $r->add('GET', SalesReturnsController::PATH . '.csv', 'sales.view', $returns->csv(...));
        $r->add('GET', SalesController::PATH . '/{id}', 'sales.view', $storeOrders->show(...));
        // ---- end of pack D ----
        // The stock records of pack A1 (docs/decisions.md SO10): documents.view looks; doc.<TYPE>.post keeps them (checked again by
        // CW\StockOps\StockOps and the document base, never admin). The balance owed to another account: documents.view looks,
        // accounts.pay records and reverses payments (checked again by CW\StockOps\OtherAccounts).
        StockOpsController::routes($r);
        // Stock > Counts (pack A2a; docs/decisions.md CT14): documents.view looks; doc.CNT.post opens a sheet, enters its quantities,
        // posts it and clears count differences (checked again by CW\Counts\CountSheets, CountReviews and the document base, never admin).
        CountsController::routes($r);
        // Inventory › Doubtful stock (0066; docs/decisions.md DS1): documents.view looks; doc.CNT.post saves a shelf count of one item or says it
        // is not needed (checked again by CW\Counts\StockDoubt and the counts engine, never admin).
        \CW\Ui\Controller\DoubtController::routes($r);
        // Inventory › Counts › Count today (the swap release, docs/decisions.md SW18): documents.view looks; doc.CNT.post clears a mark with a note
        // (checked again by CW\Counts\CountToday under the row's lock, never admin).
        \CW\Ui\Controller\CountTodayController::routes($r);
        // ---- Pack H (0038; docs/decisions.md PH13): Stock > Hand-overs (documents.view looks; doc.TRD.post keeps hand-overs,
        // handovers.customers the customer list and its prices, handovers.pay the payments received) and Purchasing > Goods in > Duty
        // register (duty.view, read only). Checked again by CW\Handovers\* and the document base, never admin. ----
        \CW\Ui\Controller\HandoversController::routes($r);
        \CW\Ui\Controller\DutyController::routes($r);
        // CW-1279 (0107; PLAN s9; docs/decisions.md BW27): the Bond section (bond.view looks; bond.record, bond.setup, bond.correct act; every change
        // re-checked by Bond\BondService inside its transaction). The bond keeper's job reaches these and LIMITED_ROUTES' own list only.
        \CW\Ui\Controller\BondController::routes($r);
        $accounts = new OtherAccountsController();
        $r->add('GET', '/ui/stock/accounts', 'documents.view', $accounts->index(...));
        $r->add('POST', '/ui/stock/accounts/{id}/payments', 'accounts.pay', $accounts->pay(...));
        $r->add('POST', '/ui/stock/accounts/payments/{id}/reverse', 'accounts.pay', $accounts->reverse(...));
        // ---- Pack B, Item Management (docs/decisions.md PB1-PB13). Products › Add Item: items.create makes an item by hand and checks
        // another's (CW\Items\HandMade, never admin). Products › Families: everyone who sees products reads; families.manage changes
        // (CW\Items\Families). Products › Multipacks: everyone who sees products reads the pack items, catalogue.edit defines them
        // (CW\Items\Packs); the pack links are a matching page (linking.view). Stock › Repack: documents.view reads, doc.RPK.post books
        // (CW\Items\Repacks and the document base). Every service checks the person again.
        $hand = new HandMadeController();
        $r->add('GET', HandMadeController::PATH, 'items.create', $hand->form(...));
        $r->add('POST', HandMadeController::PATH, 'items.create', $hand->create(...));
        $r->add('POST', HandMadeController::PATH . '/{id}/check', 'items.create', $hand->check(...));
        $families = new FamiliesController();
        $r->add('GET', FamiliesController::PATH, 'catalogue.view', $families->index(...));
        $r->add('POST', FamiliesController::PATH, 'families.manage', $families->create(...));
        $r->add('GET', FamiliesController::PATH . '/{id}', 'catalogue.view', $families->show(...));
        $r->add('POST', FamiliesController::PATH . '/{id}/rename', 'families.manage', $families->rename(...));
        $r->add('POST', FamiliesController::PATH . '/{id}/switch', 'families.manage', $families->switch(...));
        $r->add('POST', FamiliesController::PATH . '/{id}/add', 'families.manage', $families->add(...));
        // The family page's picker (docs/decisions.md FP1-FP11): its choices are read by everyone who reads the family, read only; the ticked
        // items are put in by whoever keeps the families, as the pasted list is.
        $r->add('GET', FamiliesController::PATH . '/{id}/find', 'catalogue.view', $families->find(...));
        $r->add('POST', FamiliesController::PATH . '/{id}/pick', 'families.manage', $families->pick(...));
        $r->add('POST', FamiliesController::PATH . '/{id}/remove', 'families.manage', $families->remove(...));
        $r->add('POST', '/ui/items/{id}/family', 'families.manage', $families->itemFamily(...));
        $packs = new PacksController();
        $r->add('GET', PacksController::PATH, 'catalogue.view', $packs->index(...));
        $r->add('POST', PacksController::PATH, 'catalogue.edit', $packs->create(...));
        $r->add('POST', PacksController::PATH . '/{id}/switch', 'catalogue.edit', $packs->switch(...));
        $r->add('GET', PacksController::LINKS_PATH, 'linking.view', $packs->links(...));
        $repack = new RepackController();
        $r->add('GET', RepackController::PATH, 'documents.view', $repack->index(...));
        $r->add('POST', RepackController::PATH, 'doc.RPK.post', $repack->book(...));
        $r->add('POST', RepackController::PATH . '/{id}/post', 'doc.RPK.post', $repack->post(...));
        $r->add('POST', RepackController::PATH . '/{id}/cancel', 'doc.RPK.post', $repack->cancel(...));
        $r->add('POST', RepackController::PATH . '/{id}/withdraw', 'doc.RPK.post', $repack->withdraw(...));
        // ---- end of pack B
        // --- Pack C (IM7, docs/decisions.md PC17): Purchasing › Invoices (invoices, credit notes, "To match", not invoiced yet) and
        // Purchasing › Returns. invoices.view / returns.view look; doc.SINV.post, doc.SCN.post, doc.DN.post keep the records (checked
        // again by CW\Invoices\* and the document base, never admin); invoices.accept accepts an invoice's differences.
        InvoicesController::routes($r);
        SupplierReturnsController::routes($r);
        // --- Pack J (0041, docs/decisions.md PJ14): Goods In › Arriving and "Receive", a receipt's claim, Purchasing › Invoices › Timed, a
        // supplier's arrival choices (receiving.view / doc.GRN.post / doc.DN.post / invoices.view / suppliers.manage; checked again by
        // CW\Arrivals\Arrivals and the services, never admin).
        ArrivalsController::routes($r);
        // ---- Pack F (docs/decisions.md PF5-PF9): Approvals › From the stores. queues.view looks; each answer needs its queue's permission
        // (queues.suspense, queues.corrections, queues.modes, queues.oversell), checked again by CW\Queues\* (never admin). ----
        \CW\Ui\Controller\StoreQueuesController::routes($r);
        // Approvals › Waiting for you (docs/decisions.md AV1-AV14): every record the person may answer on one page. Any signed-in person
        // asks; the page refuses whoever answers none of its kinds. Its answers are the forms of the kinds' own routes (above).
        \CW\Ui\Controller\InboxController::routes($r);
        // The staff chat (CW-1271; docs/decisions.md CH1-CH40): every signed-in person, the business owner's job too (LIMITED_ANY).
        ChatController::routes($r);
        return $this->router = $r;
    }

    /** A page for a failure before the person is known (no navigation). */
    private function bare(int $status, string $code, string $message, string $rid): HtmlResponse
    {
        $view = new View(View::defaultDir(), ['csrf' => '', 'who' => null]);
        $html = $view->page('error', ['status' => $status, 'code' => $code, 'heading' => Words::errorTitle($status), 'message' => $message, 'rid' => $rid],
            ['title' => Words::errorTitle($status), 'active' => '', 'notice' => null, 'nav' => [], 'tabs' => [], 'searchBox' => false,
                'testSystem' => $this->testSystem()]);
        return new HtmlResponse($status, $html);
    }

    private function failure(\Throwable $e, UiRequest $req, string $rid): HtmlResponse
    {
        ($this->log)("{$rid} {$req->method} {$req->path} failed: " . self::describe($e));
        $code = Db::driverCode($e) ?? ($e->getPrevious() !== null ? Db::driverCode($e->getPrevious()) : null);
        if ($code !== null && in_array($code, self::BUSY_CODES, true)) {
            return $this->bare(503, 'busy', Words::error('busy'), $rid)->withHeader('Retry-After', '1');
        }
        if ($code !== null && in_array($code, self::UNAVAILABLE_CODES, true)) {
            return $this->bare(503, 'unavailable', Words::error('unavailable'), $rid)->withHeader('Retry-After', '5');
        }
        return $this->bare(500, 'internal', Words::error('internal'), $rid);
    }

    private static function describe(\Throwable $e): string
    {
        $s = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
        return $e->getPrevious() !== null ? $s . ' <- ' . self::describe($e->getPrevious()) : $s;
    }
}
