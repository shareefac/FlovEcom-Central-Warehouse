<?php

declare(strict_types=1);

namespace CW\Api;

use CW\Api\Controller\AvailabilityController;
use CW\Api\Controller\ChangesController;
use CW\Api\Controller\HealthController;
use CW\Api\Controller\HeartbeatController;
use CW\Api\Controller\ItemStockController;
use CW\Api\Controller\ItemSuggestionsController;
use CW\Api\Controller\ListingsController;
use CW\Api\Controller\MovementsController;
use CW\Api\Controller\OpeningOrdersController;
use CW\Api\Controller\OrderSnapshotController;
use CW\Api\Controller\PurchasingController;
use CW\Api\Controller\OrderDiscountsController;
use CW\Api\Controller\RelayController;
use CW\Api\Controller\ReservationsController;
use CW\Api\Controller\SnapshotController;
use CW\Api\Controller\StockPeekController;
use CW\Api\Controller\StoreChoicesController;
use CW\Config;
use CW\ConfigException;
use CW\CwException;
use CW\Db;

/**
 * The /v1 API (plan §3, §11): one request in, one JSON envelope out.
 *
 *   1. a well-formed Bearer token, else 401 (no database work for junk traffic)
 *   2. connect as the app login (cw_app; the web process reads app.env only, never db.env), then
 *      authenticate: the key's hash AND the channel's IP allowlist (Auth)     401 / 403
 *   3. route                                                                    404 / 405
 *   3b. CW-1145 (HY2): a route this channel's KIND may not call                 403 not_for_this_channel
 *       (an orders_only channel: only ORDERS_ONLY_ROUTES, and MONEY_ROUTES while its money switch is on (CW-1230, MC2); a website: never the
 *       orders_only routes ORDERS_ONLY_OWN, CW-1224 HS2)
 *   4. a stock-writing route while the channel is `off`                        409 channel_off
 *   5. every POST needs an Idempotency-Key                                      400
 *   6. the controller; domain outcomes come back as stored OpResults (replays included)
 *
 * Every answer to an authenticated caller (step 2 passed), errors and replays included, carries
 * `X-CW-Channel-Mode: off|shadow|live`: the channel's mode as this request read it, so the site
 * learns CW's mode from every call (plan §6.2, F1). An answer before authentication (401, 403, a 503
 * before the database answered) never carries it.
 *
 * Nothing that failed in steps 1-5, and no CwException from the core, is stored under the
 * Idempotency-Key, so the site may retry the same key. Unexpected failures answer
 * 500 "internal" (or 503 when the database is unavailable or busy) with a request id; the
 * details go to the error log only.
 */
final class Kernel
{
    /** The channel's mode, on every answer after authentication (A13). */
    public const MODE_HEADER = 'X-CW-Channel-Mode';
    /**
     * CW-1145 (0089, docs/decisions.md HY2): the ONLY routes an orders_only channel (Hayati Vapes) may call, as "METHOD pattern". Every
     * other route answers it 403 not_for_this_channel, before the off gate and before any controller: no hold at checkout (reserve,
     * release, uncancel), no listings, store choices, snapshots, order snapshots, movements, relay, feed, availability,
     * purchasing or item suggestions. The kind is the server's, never a picker hidden on a page (PLAN 4.2, Codex #13).
     * CW-1327 (docs/decisions.md RW1): the return (goods of a sent order are back) is one of its routes.
     * CW-1224 (docs/decisions.md HS2): its item stock read (POST /v1/items/stock) is one of its routes; the feed, availability, snapshot, peek
     * and purchasing stay refused (its figures are asked per CW item code, never through listings).
     */
    public const ORDERS_ONLY_ROUTES = [
        'GET /v1/health',
        'POST /v1/heartbeat',
        'POST /v1/reservations/{ref}/commit',
        'POST /v1/reservations/{ref}/ship',
        'POST /v1/reservations/{ref}/unship',
        'POST /v1/reservations/{ref}/cancel',
        'POST /v1/reservations/{ref}/return',
        self::UNITS_ROUTE,
        self::ITEM_STOCK_ROUTE,
    ];
    /**
     * The swap release (docs/decisions.md SW22): POST routes that only READ (no lock, no write, no idempotency row): no Idempotency-Key needed.
     * CW-1224 (HS1): the orders_only item stock read too (its one write is a note after its answer, OI2: sent again it does no more).
     */
    public const READ_POSTS = ['POST /v1/stock/peek', self::ITEM_STOCK_ROUTE];
    /** HY6: the read route of an orders_only channel's units (its connector's repair and the go-live kit); a website is refused it. */
    public const UNITS_ROUTE = 'GET /v1/reservations/{ref}/units';
    /**
     * CW-1224 (HS1, HS2): an orders_only channel's stock figure per CW item code, for its own link that writes its site's stock (Hayati Vapes):
     * a read in any mode; a website is refused it (it has the feed).
     */
    public const ITEM_STOCK_ROUTE = 'POST /v1/items/stock';
    /** The routes ONLY an orders_only channel may call: a website is refused each (403 not_for_this_channel). */
    public const ORDERS_ONLY_OWN = [self::UNITS_ROUTE, self::ITEM_STOCK_ROUTE];
    /**
     * CW-1230 (docs/decisions.md MC2): the route an orders_only channel may call ONLY while its money switch is on (a money channel:
     * CW\ChannelKind::moneyFrom): its order snapshots. Switched off: 403 not_for_this_channel, as before (HY2). A website: as before.
     */
    public const MONEY_ROUTES = ['PUT /v1/orders/{ref}/snapshot'];

    /** MySQL errors that mean "try again shortly": deadlock after retries, lock wait timeout. */
    private const BUSY_CODES = [1205, 1213];
    /** Client-side / connection errors: the database is not reachable or refused the login. */
    private const UNAVAILABLE_CODES = [1040, 1044, 1045, 1049, 1203, 2002, 2003, 2005, 2006, 2013];

    private ?Router $router = null;

    /**
     * @param \Closure(): Db $connect
     * @param \Closure(string): void $log
     */
    public function __construct(private readonly \Closure $connect, private readonly \Closure $log)
    {
    }

    /** The web front controller's kernel: app.env only, CW_* overrides from the process env. */
    public static function fromEnvironment(): self
    {
        return new self(
            static fn (): Db => Db::connect(Config::loadApp()->dbApp()),
            static function (string $message): void {
                error_log('[cw-api] ' . $message);
            },
        );
    }

    public function handle(Request $req): Response
    {
        $rid = bin2hex(random_bytes(8));
        $channel = null;
        try {
            $response = $this->dispatch($req, $rid, $channel);
        } catch (CwException $e) {
            $response = Response::fromException($e);
            if ($e->errorCode === 'method_not_allowed' && is_array($e->detail['allow'] ?? null)) {
                $response->withHeader('Allow', implode(', ', $e->detail['allow']));
            }
            if ($e->httpStatus === 401) {
                $response->withHeader('WWW-Authenticate', 'Bearer');
            }
        } catch (\Throwable $e) {
            $response = $this->failure($e, $req, $rid);
        }
        if ($channel !== null) {
            $response->withHeader(self::MODE_HEADER, $channel->mode);
        }
        return $response->withHeader('X-Request-Id', $rid);
    }

    /** @param-out ?ApiChannel $channel the authenticated channel, set as soon as Auth accepted the caller */
    private function dispatch(Request $req, string $rid, ?ApiChannel &$channel): Response
    {
        Auth::bearer($req, $this->log); // 401 before any database work
        try {
            $db = ($this->connect)();
        } catch (ConfigException | \PDOException $e) {
            ($this->log)("{$rid} database unavailable: " . self::describe($e));
            return Response::error(503, 'unavailable', 'the service is temporarily unavailable; retry later')
                ->withHeader('Retry-After', '5');
        }
        $channel = (new Auth($db, $this->log))->authenticate($req);
        [$route, $params] = $this->router()->match($req->method, $req->path);
        $sig = $route->method . ' ' . $route->pattern;
        // (CW-1230, MC2: a money channel's snapshot route read only for an orders_only channel asking for it: one read of its setting)
        if ($channel->ordersOnly() ? !in_array($sig, self::ORDERS_ONLY_ROUTES, true)
                && !(in_array($sig, self::MONEY_ROUTES, true) && \CW\ChannelKind::isMoney($db, $channel->id))
            : in_array($sig, self::ORDERS_ONLY_OWN, true)) {
            throw new CwException('not_for_this_channel', $channel->ordersOnly()
                ? 'this shop\'s orders only hold and take stock in CW (orders_only): this call is not for it'
                : 'this call is for a shop whose orders only hold and take stock in CW (orders_only)', 403);
        }
        if ($route->stockWrite && $channel->mode === 'off') {
            throw new CwException('channel_off', 'this site is switched off in CW; stock calls start in shadow mode', 409);
        }
        $ctx = new Context($req, $channel, $db, $params);
        if ($req->method === 'POST' && !in_array($sig, self::READ_POSTS, true)) {
            $ctx->idemKey();
        }
        return ($route->handler)($ctx);
    }

    public function router(): Router
    {
        if ($this->router !== null) {
            return $this->router;
        }
        $res = new ReservationsController();
        $r = new Router();
        $r->add('POST', '/v1/reservations', $res->reserve(...), true);
        $r->add('POST', '/v1/reservations/{ref}/commit', $res->commit(...), true);
        $r->add('POST', '/v1/reservations/{ref}/release', $res->release(...), true);
        $r->add('POST', '/v1/reservations/{ref}/cancel', $res->cancel(...), true);
        $r->add('POST', '/v1/reservations/{ref}/uncancel', $res->uncancel(...), true);
        $r->add('POST', '/v1/reservations/{ref}/ship', $res->ship(...), true);
        $r->add('POST', '/v1/reservations/{ref}/unship', $res->unship(...), true);
        $r->add('POST', '/v1/reservations/{ref}/return', $res->returnUnits(...), true);
        // CW-1145 (HY6): an orders_only shop's units of one ref with their ship / unship rows and the item's counts since: read only, in any mode.
        $r->add('GET', '/v1/reservations/{ref}/units', $res->units(...));
        $r->add('POST', '/v1/opening_orders', (new OpeningOrdersController())->create(...), true);
        $r->add('POST', '/v1/movements', (new MovementsController())->create(...), true);
        // Pack F (docs/decisions.md PF2, PF3): ERPNext's corrections and selling-mode changes, relayed by a store, to CW's queues.
        // Refused while the store is off, like every relayed message (the store keeps them and sends them later).
        $relay = new RelayController();
        $r->add('POST', '/v1/relay/reconciliations', $relay->reconciliations(...), true);
        $r->add('POST', '/v1/relay/modes', $relay->modes(...), true);
        $r->add('GET', '/v1/changes', (new ChangesController())->index(...));
        $r->add('GET', '/v1/availability', (new AvailabilityController())->index(...));
        // the swap release (SW21): what CW holds on the shelf and on its way, for a packing screen (a read: any mode, no Idempotency-Key)
        $r->add('POST', '/v1/stock/peek', (new StockPeekController())->peek(...));
        // CW-1224 (HS1-HS3): an orders_only shop's stock figure per CW item code, the feed's figure (a read: any mode, no Idempotency-Key)
        $r->add('POST', '/v1/items/stock', (new ItemStockController())->stock(...));
        $r->add('GET', '/v1/snapshot', (new SnapshotController())->index(...));
        $r->add('PUT', '/v1/listings', (new ListingsController())->put(...));
        // A store's choice at Add product (docs/decisions.md SC1, SC2): kept for bin/apply_store_choices.php; allowed while the store is off, like
        // its listings (a choice moves no stock).
        $r->add('PUT', '/v1/store-choices', (new StoreChoicesController())->put(...));
        // The store's Existing item box (docs/decisions.md SX2, SX3; CW-1138): which items a new variant may be, what a typed CW number is.
        // Read only, in any mode.
        $r->add('GET', '/v1/item-suggestions', (new ItemSuggestionsController())->index(...));
        // Profit step 1 (docs/decisions.md PR1-PR3): a store's money-and-parcels snapshot of one order. Moves no stock: accepted in any mode.
        $r->add('PUT', '/v1/orders/{ref}/snapshot', (new OrderSnapshotController())->put(...));
        // CW-1204 F2 (docs/decisions.md PC12): a shop's back-fill of its orders' points and coupon codes: writes ONLY the discount tables (never
        // money, never the money job's queue); any mode (display data); one call at a time per shop
        $r->add('POST', '/v1/order-discounts', (new OrderDiscountsController())->post(...));
        $r->add('POST', '/v1/heartbeat', (new HeartbeatController())->create(...));
        $r->add('GET', '/v1/purchasing', (new PurchasingController())->index(...));
        $r->add('GET', '/v1/health', (new HealthController())->show(...));
        return $this->router = $r;
    }

    private function failure(\Throwable $e, Request $req, string $rid): Response
    {
        ($this->log)("{$rid} {$req->method} {$req->path} failed: " . self::describe($e));
        $code = Db::driverCode($e) ?? ($e->getPrevious() !== null ? Db::driverCode($e->getPrevious()) : null);
        if ($code !== null && in_array($code, self::BUSY_CODES, true)) {
            return Response::error(503, 'busy', 'CW is busy; retry the same request shortly')->withHeader('Retry-After', '1');
        }
        if ($code !== null && in_array($code, self::UNAVAILABLE_CODES, true)) {
            return Response::error(503, 'unavailable', 'the service is temporarily unavailable; retry later')->withHeader('Retry-After', '5');
        }
        return Response::error(500, 'internal', 'internal error (request ' . $rid . ')');
    }

    /** Class + message + first frame, for the error log (never sent to the client). */
    private static function describe(\Throwable $e): string
    {
        $s = get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
        return $e->getPrevious() !== null ? $s . ' <- ' . self::describe($e->getPrevious()) : $s;
    }
}
