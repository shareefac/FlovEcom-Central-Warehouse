<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Auth\Permissions;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;

/**
 * CW-1198, the Codex review of the plan, round 1, HIGH 1 and M1 (PLAN 7.3 T1): every (method, address) the business owner's job may reach is
 * listed here BY HAND, each marked: PUBLIC (no sign-in), OWN (his own password and sign-out), HOME (both Home addresses: 303 to the
 * Dashboard) or READ (a GET that changes nothing). The test fails when the router knows a route that is not listed and lets him in, when a
 * listed route is gone, when any route under the job's three permissions is not a GET, or when a READ changes the content of any business
 * table. Run through the real kernel, signed in, three times: with the code's map, with production's stored rows, and with stored rows that
 * name the job far beyond its three (purchasing.view, documents.view, staff.manage, expenses.edit, papers.view, catalogue.view, reference.view).
 */
final class OwnerViewRoutesTest extends OwnerViewTestCase
{
    /** The hand-classified list (never generated from the router). */
    private const HAND = [
        'GET /ui/login' => 'PUBLIC', 'POST /ui/login' => 'PUBLIC', 'GET /ui/logout' => 'PUBLIC', 'GET /ui/enrol' => 'PUBLIC', 'POST /ui/enrol' => 'PUBLIC',
        'GET /ui/new-code' => 'PUBLIC', 'POST /ui/new-code' => 'PUBLIC',
        'POST /ui/logout' => 'OWN', 'GET /ui/password' => 'OWN', 'POST /ui/password' => 'OWN',
        'GET /ui' => 'HOME', 'GET /ui/' => 'HOME',
        'GET /ui/profit/dashboard' => 'READ', 'GET /ui/profit/dashboard.csv' => 'READ', 'GET /ui/profit/dashboard.xlsx' => 'READ',
        'GET /ui/profit/periods.csv' => 'READ', 'GET /ui/profit/periods.xlsx' => 'READ', 'GET /ui/profit/by.csv' => 'READ', 'GET /ui/profit/by.xlsx' => 'READ',
        'GET /ui/profit' => 'READ', 'GET /ui/profit/real' => 'READ', 'GET /ui/profit/periods' => 'READ', 'GET /ui/profit/by' => 'READ',
        'GET /ui/profit/orders' => 'READ', 'GET /ui/profit/orders/view' => 'READ', 'GET /ui/profit/no-cost' => 'READ', 'GET /ui/profit/not-billed' => 'READ',
        'GET /ui/profit/swaps' => 'READ', // the swap release (SW7): the swap links not counted yet, a Profit page like the others
        // CW-1147 (RPL3): the replacements, their cost by courier and reason, a Profit page like the others, and its list as files
        'GET /ui/profit/replacements' => 'READ', 'GET /ui/profit/replacements.csv' => 'READ', 'GET /ui/profit/replacements.xlsx' => 'READ',
        'GET /ui/profit/delivery' => 'READ', 'GET /ui/profit/delivery/parcel2go' => 'READ', 'GET /ui/profit/delivery/{id}' => 'READ',
        'GET /ui/profit/expenses' => 'READ', 'GET /ui/profit/expenses/suppliers' => 'READ', 'GET /ui/profit/expenses/{id}' => 'READ',
        'GET /ui/profit/regular' => 'READ', 'GET /ui/profit/regular/{id}' => 'READ',
        'GET /ui/profit/card-fees' => 'READ', 'GET /ui/profit/card-fees/{id}' => 'READ',
        'GET /ui/profit/paypal' => 'READ', // CW-1177 (PPF82): PayPal to look at, a Profit page like the others (its two POSTs are the Expenses job's)
        // CW-1271 (the owner's Q1, 16 Dec 2026: "Yes, include Salman"): the staff chat, like everyone; nothing else opens
        'POST /ui/chat/poll' => 'CHAT', 'GET /ui/chat/people' => 'CHAT', 'POST /ui/chat/history' => 'CHAT', 'POST /ui/chat/send' => 'CHAT', 'POST /ui/chat/edit' => 'CHAT',
        'POST /ui/chat/delete' => 'CHAT', 'POST /ui/chat/read' => 'CHAT', 'POST /ui/chat/ticket' => 'CHAT', 'GET /ui/chat/file' => 'CHAT', 'POST /ui/chat/go' => 'CHAT',
    ];

    public function testOnlyTheHandListedRoutesOpenAndEveryOtherIsRefused(): void
    {
        $routes = [];
        foreach ($this->kernel()->router()->routes() as $route) {
            $routes[$route->method . ' ' . $route->pattern] = $route;
        }
        // (2) every listed route exists
        self::assertSame([], array_values(array_diff(array_keys(self::HAND), array_keys($routes))), 'every route of the hand list exists');
        // (3) nothing under the job's three permissions changes anything: every such route is a GET
        $writes = [];
        foreach ($routes as $key => $route) {
            if (in_array($route->access, Permissions::OWNER_VIEW_TASKS, true) && $route->method !== 'GET') {
                $writes[] = $key;
            }
        }
        self::assertSame([], $writes, 'no route under owner_view\'s permissions is anything but a GET');

        $owner = $this->ownerUser();
        foreach (['code' => fn () => self::codeRows(), 'production' => fn () => self::productionRows(), 'overbroad' => fn () => self::overbroadRows()] as $variant => $rows) {
            $rows();
            $this->sweep($owner, $routes, $variant);
        }
    }

    /**
     * Every route of the router, signed in as the owner: the listed GETs answer (never 403, never a server error); Home answers 303 to the
     * Dashboard; every unlisted route answers 403 (a POST with a valid CSRF token too); and the content of no business table changes.
     *
     * @param array<string, \CW\Ui\Route> $routes
     */
    private function sweep(array $owner, array $routes, string $variant): void
    {
        $web = $this->signIn($owner, new KernelBrowser($this->kernel()));
        $token = $web->get('/ui/password')->form('/ui/logout')['csrf'] ?? '';
        self::assertNotSame('', $token, $variant);
        $before = self::checksums();
        $opened = [];
        foreach ($routes as $key => $route) {
            $path = (string) preg_replace('/\{[a-z_]+\}/', '1', $route->pattern);
            $class = self::HAND[$key] ?? null;
            if ($class === 'PUBLIC' || $class === 'OWN') {
                continue; // the public forms and his own account: checked by their own tests (signing out here would end the sweep)
            }
            $r = $route->method === 'GET' ? $web->get($path) : $web->post($path, ['csrf' => $token]);
            if ($class === 'HOME') {
                self::assertSame(303, $r->status, "{$variant} {$key}: " . $r->describe());
                self::assertSame('/ui/profit/dashboard', $r->location(), "{$variant} {$key}");
                continue;
            }
            if ($class === 'CHAT') {
                // the chat's routes answer him like anyone (chat.mode is off here: {"mode": "off"}, or the file's 404), never 403
                self::assertNotSame(403, $r->status, "{$variant} {$key}: " . $r->describe());
                self::assertLessThan(500, $r->status, "{$variant} {$key}: " . $r->describe());
                continue;
            }
            if ($class === 'READ') {
                self::assertNotSame(403, $r->status, "{$variant} {$key}: a listed page is refused: " . $r->describe());
                self::assertLessThan(500, $r->status, "{$variant} {$key}: " . $r->describe() . ' ' . implode(' | ', self::$log));
                continue;
            }
            if ($r->status !== 403) {
                $opened[] = "{$key} ({$r->status})";
            } elseif ($route->access === \CW\Ui\Route::ANY) {
                // an open-to-all route not listed for him is refused by the kernel itself, before its handler (Kernel::LIMITED_ANY)
                self::assertStringContainsString(\CW\Ui\Words::say('UI', 'limited_refused', \CW\Ui\Words::ROLE['owner_view']), $r->text(), "{$variant} {$key}");
            }
        }
        // (1) a route the router knows, not in the hand list, never lets him in
        self::assertSame([], $opened, "{$variant}: every route not listed by hand is refused (403)");
        // (4) content, not counts: only the sessions, the sign-in attempts and the audit log may move
        self::assertSame($before, self::checksums(), "{$variant}: no business table's content changed");
        self::assertSame(0, (int) self::$db->value('SELECT revoked FROM staff_session WHERE id = ?', [hash('sha256', (string) $web->cookies['cw_session'])]),
            "{$variant}: still signed in (no request ended the session)");
    }
}
