<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\Csrf;
use CW\Auth\LoginLimiter;
use CW\Auth\Permissions;
use CW\Auth\StaffIdentity;
use CW\ConfigException;
use CW\CwException;
use CW\Staff\SecretBox;
use CW\Ui\Assets;
use CW\Ui\Compare;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\Kernel;
use CW\Ui\Route;
use CW\Ui\Router;
use CW\Ui\UiRequest;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/** The /ui pieces that need neither a database nor a web server. */
final class UiUnitTest extends TestCase
{
    private static function request(string $method = 'GET', string $path = '/ui/login', array $headers = [], bool $secure = false): UiRequest
    {
        return new UiRequest($method, $path, [], [], [], $headers, '127.0.0.1', $secure);
    }

    // ---- Html ------------------------------------------------------------------------------------------

    public function testEscapingIsTotalForTextAndQuotedAttributes(): void
    {
        self::assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', Html::e('<script>alert(1)</script>'));
        self::assertSame('&quot;&gt; &lt;img src=x onerror=alert(1)&gt; &apos;&amp;', Html::e('"> <img src=x onerror=alert(1)> \'&'));
        self::assertSame('', Html::e(null));
        self::assertSame('', Html::e(false));
        self::assertSame('1', Html::e(true));
        self::assertSame('0', Html::e(0));
        self::assertSame('1.5', Html::e(1.5));
        self::assertSame('&amp;lt;', Html::e('&lt;'), 'no double-decoding loophole: an entity in the data is shown as typed');
        self::assertSame("a\u{FFFD}(b", Html::e("a\xC3\x28b"), 'invalid UTF-8 is substituted, never passed through and never dropping the whole string');
        self::assertSame('ünï ☃', Html::e('ünï ☃'));
        $this->expectException(\InvalidArgumentException::class);
        Html::e(['a']);
    }

    public function testNumbersPercentagesDatesAndDecimals(): void
    {
        self::assertSame('1,234,567', Html::int(1234567));
        self::assertSame('1,234', Html::int('1234'));
        self::assertSame('0', Html::int(0));
        self::assertSame('-', Html::int(null));
        self::assertSame('-', Html::int(''));
        self::assertSame('6', Html::dec('6.00'));
        self::assertSame('0.5', Html::dec('0.50'));
        self::assertSame('10', Html::dec('10'), 'no zeros stripped from an integer');
        self::assertSame('100', Html::dec('100.000'));
        self::assertSame('', Html::dec(null));
        self::assertSame('', Html::dec(''));
        self::assertSame('2026-09-30 16:41', Html::dt('2026-09-30 16:41:07.123456'));
        self::assertSame('', Html::dt(null));
        self::assertSame('', Html::dt(''));
        self::assertSame('75.0%', Html::pct(3, 4));
        self::assertSame('37.5%', Html::pct(60, 160));
        self::assertSame('0.0%', Html::pct(0, 5));
        self::assertSame('100.0%', Html::pct(5, 5));
        self::assertSame('-', Html::pct(0, 0), 'nothing sold: no percentage');
        self::assertSame('-', Html::pct(3, 0));
        self::assertSame('1,234.6%', Html::pct(12345.6, 1000));
    }

    public function testUrlsAreBuiltEncodedWithoutEmptyValues(): void
    {
        self::assertSame('/ui/review', Html::url('/ui/review'));
        self::assertSame('/ui/review?queue=Key', Html::url('/ui/review', ['queue' => 'Key', 'channel' => '', 'min' => null, 'x' => false]));
        self::assertSame('/ui/review?q=a%20b%26c%3Dd', Html::url('/ui/review', ['q' => 'a b&c=d']));
        self::assertSame('/ui/s?q=%3Cscript%3E', Html::url('/ui/s', ['q' => '<script>']));
        self::assertSame('/ui/review?min=0', Html::url('/ui/review', ['min' => 0]), 'zero is a value');
        self::assertSame('/ui/s?q=%C3%BC', Html::url('/ui/s', ['q' => 'ü']));
    }

    public function testOnlyPlainHttpLinksAreEverClickable(): void
    {
        self::assertSame('https://shop.example/p/1?a=b&c=d', Html::safeUrl('https://shop.example/p/1?a=b&c=d'));
        self::assertSame('http://shop.example/', Html::safeUrl('http://shop.example/'));
        foreach (['javascript:alert(1)', 'JAVASCRIPT:alert(1)', 'data:text/html,<script>', 'vbscript:x', '//evil.test/', '/local', 'ftp://x.test/', ' https://x.test/', 'https://x.test/ y', 'https://x.test/"onmouseover="x', "https://x.test/'", 'https://x.test/<b>', "https://x.test/\nSet-Cookie: a=b", "https://x.test/\n", "https://x.test/\r\n", '', 'https://'] as $bad) {
            self::assertNull(Html::safeUrl($bad), $bad);
        }
        self::assertNull(Html::safeUrl(null));
    }

    public function testJsonAndListColumnsNeverBreakAPage(): void
    {
        self::assertSame(['a' => 1], Html::json('{"a":1}'));
        self::assertSame([], Html::json(null));
        self::assertSame([], Html::json(''));
        self::assertSame([], Html::json('{broken'));
        self::assertSame([], Html::json('"a string"'));
        self::assertSame([], Html::json('5'));
        self::assertSame(['a', '1', '2.5'], Html::strings(['a', 1, 2.5, null, ['x'], true, new \stdClass()]));
        self::assertSame([], Html::strings('x'));
        self::assertSame([], Html::strings(null));
    }

    // ---- HtmlResponse ----------------------------------------------------------------------------------

    public function testRedirectsStayOnThisSite(): void
    {
        $r = HtmlResponse::redirect('/ui/review?queue=Key&notice=x');
        self::assertSame(303, $r->status);
        self::assertSame('/ui/review?queue=Key&notice=x', $r->header('location'));
        self::assertSame(302, HtmlResponse::redirect('/ui/', 302)->status);
        foreach (['//evil.test/', 'https://evil.test/', 'ui/login', '', '/\\evil.test', "/ui/x\r\nSet-Cookie: a=b", "/ui/x\nX: y", '/ui\\x', 'javascript:alert(1)'] as $bad) {
            try {
                HtmlResponse::redirect($bad);
                self::fail('redirect accepted: ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testHeadersCannotBeInjected(): void
    {
        $r = new HtmlResponse(200, 'x');
        foreach ([["X-A", "b\r\nSet-Cookie: c=d"], ["X-A\r\nX-B", 'c'], ["X-A", "b\nc"]] as [$k, $v]) {
            try {
                $r->withHeader($k, $v);
                self::fail('header accepted');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        self::assertSame('text/html; charset=utf-8', $r->header('content-type'));
        self::assertNull($r->header('x-a'));
    }

    public function testCookiesAreHttpOnlySameSiteStrictAndSecureOnHttps(): void
    {
        $plain = (new HtmlResponse(200, ''))->withCookie('cw_session', 'abc-DEF_123', false, 1800)->headerValues('Set-Cookie')[0];
        self::assertSame('cw_session=abc-DEF_123; Path=/ui; HttpOnly; SameSite=Strict; Max-Age=1800', $plain);
        $https = (new HtmlResponse(200, ''))->withCookie('cw_session', 'abc', true)->headerValues('set-cookie')[0];
        self::assertSame('cw_session=abc; Path=/ui; HttpOnly; SameSite=Strict; Secure', $https);
        $gone = (new HtmlResponse(200, ''))->withoutCookie('cw_session', true)->headerValues('Set-Cookie')[0];
        self::assertSame('cw_session=; Path=/ui; HttpOnly; SameSite=Strict; Max-Age=0; Secure', $gone);
        $two = (new HtmlResponse(200, ''))->withCookie('a', '1', false)->withCookie('b', '2', false);
        self::assertCount(2, $two->headerValues('Set-Cookie'), 'Set-Cookie may repeat');
        foreach ([['a b', 'v'], ['a;b', 'v'], ['a', 'v;Domain=evil.test'], ['a', "v\r\nX: y"], ['a', 'v w'], ['a=', 'v'], ['', 'v'], ["a\n", 'v'], ['a', "v\n"]] as [$k, $v]) {
            try {
                (new HtmlResponse(200, ''))->withCookie($k, $v, false);
                self::fail('cookie accepted: ' . json_encode([$k, $v]));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    // ---- Kernel::secure and the failure pages ----------------------------------------------------------

    public function testEveryAnswerCarriesTheHardHeaders(): void
    {
        $r = Kernel::secure(new HtmlResponse(200, 'x'), false);
        self::assertSame("default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'", $r->header('Content-Security-Policy'));
        self::assertSame(Kernel::CSP, $r->header('Content-Security-Policy'));
        self::assertSame('nosniff', $r->header('X-Content-Type-Options'));
        self::assertSame('DENY', $r->header('X-Frame-Options'));
        self::assertSame('same-origin', $r->header('Referrer-Policy'), "'no-referrer' makes browsers post Origin: null (U24)");
        self::assertSame('same-origin', $r->header('Cross-Origin-Opener-Policy'));
        self::assertSame('same-origin', $r->header('Cross-Origin-Resource-Policy'));
        self::assertStringContainsString('camera=()', (string) $r->header('Permissions-Policy'));
        self::assertSame('no-store', $r->header('Cache-Control'));
        self::assertNull($r->header('Strict-Transport-Security'), 'HSTS only over HTTPS');
        $s = Kernel::secure(new HtmlResponse(200, 'x'), true);
        self::assertSame('max-age=31536000', $s->header('Strict-Transport-Security'));
        $cached = Kernel::secure((new HtmlResponse(200, 'x'))->withHeader('Cache-Control', 'no-cache'), false);
        self::assertSame(['no-cache'], $cached->headerValues('Cache-Control'), 'a page that chose its own caching keeps it');
    }

    public function testACorruptRouteOrNoDatabaseGivesAPlainPageNotATrace(): void
    {
        $logged = [];
        $kernel = new Kernel(
            static function (): never {
                throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused to db-secret-host.example:25060');
            },
            static fn (): ?string => null,
            static function (string $m) use (&$logged): void {
                $logged[] = $m;
            },
        );
        $r = $kernel->handle(self::request('GET', '/ui/login'));
        self::assertSame(503, $r->status);
        self::assertSame('5', $r->header('Retry-After'));
        self::assertStringNotContainsString('db-secret-host', $r->body, 'the database address is for the log, not the page');
        self::assertStringNotContainsString('SQLSTATE', $r->body);
        self::assertStringContainsString(Words::ERROR['unavailable'], $r->body);
        self::assertStringContainsString('<p class="ph-eyebrow">Error 503</p><div class="ph-title"><h1><span class="stmt">' . Words::ERROR_TITLE['503'] . '</span></h1>', $r->body);
        self::assertStringContainsString(Words::UI['quote_rid'] . ' <code>' . $r->header('X-Request-Id') . '</code>', $r->body, 'the number to quote, in words');
        self::assertNotNull($r->header('X-Request-Id'));
        self::assertStringContainsString($r->header('X-Request-Id') ?? '-', $logged[0] ?? '', 'the page shows the id that finds the log line');
        self::assertStringContainsString('db-secret-host', $logged[0] ?? '');
        self::assertSame(Kernel::CSP, $r->header('Content-Security-Policy'), 'error pages are hardened too');

        $config = new Kernel(
            static function (): never {
                throw new ConfigException('app.env is unreadable: /etc/cw/app.env');
            },
            static fn (): ?string => null,
            static function (string $m) use (&$logged): void {
                $logged[] = $m;
            },
        );
        $c = $config->handle(self::request('GET', '/ui/'));
        self::assertSame(503, $c->status);
        self::assertStringNotContainsString('/etc/cw', $c->body);

        $bug = new Kernel(
            static function (): never {
                throw new \RuntimeException('secret detail from a bug');
            },
            static fn (): ?string => null,
            static function (string $m) use (&$logged): void {
                $logged[] = $m;
            },
        );
        $b = $bug->handle(self::request('GET', '/ui/'));
        self::assertSame(500, $b->status);
        self::assertStringNotContainsString('secret detail', $b->body);
        self::assertStringContainsString(Html::e(Words::ERROR['internal']), $b->body);
        self::assertStringContainsString('data-code="internal"', $b->body);
        self::assertStringContainsString('secret detail', implode("\n", $logged));
    }

    /** On staging (app.env environment=staging) every page carries the test-system strip, the pages before a session too. */
    public function testTheTestSystemStrip(): void
    {
        $make = static fn (?\Closure $test): Kernel => new Kernel(static function (): never {
            throw new \RuntimeException('must not connect');
        }, static fn (): ?string => null, static function (): void {
        }, null, $test);
        $strip = '<p class="strip test-system" role="note">' . Words::UI['test_system'] . '</p>';
        self::assertStringContainsString($strip, $make(static fn (): bool => true)->handle(self::request('GET', '/ui/nothing-here'))->body);
        self::assertStringNotContainsString('test-system', $make(static fn (): bool => false)->handle(self::request('GET', '/ui/nothing-here'))->body);
        self::assertStringNotContainsString('test-system', $make(null)->handle(self::request('GET', '/ui/nothing-here'))->body);
        $broken = $make(static function (): never {
            throw new \RuntimeException('app.env unreadable');
        })->handle(self::request('GET', '/ui/nothing-here'));
        self::assertSame(404, $broken->status, 'a config that cannot be read does not break the page');
        self::assertStringNotContainsString('test-system', $broken->body);
    }

    public function testAnUnknownPathOrMethodNeverTouchesTheDatabase(): void
    {
        $touched = 0;
        $kernel = new Kernel(
            static function () use (&$touched): never {
                $touched++;
                throw new \RuntimeException('must not connect');
            },
            static fn (): ?string => null,
            static function (): void {
            },
        );
        $nf = $kernel->handle(self::request('GET', '/ui/nothing-here'));
        self::assertSame(404, $nf->status);
        $bad = $kernel->handle(self::request('GET', '/ui/review/listing/0'));
        self::assertSame(404, $bad->status, 'ids start at 1');
        $trav = $kernel->handle(self::request('GET', '/ui/../etc/passwd'));
        self::assertSame(404, $trav->status);
        $m = $kernel->handle(self::request('DELETE', '/ui/login'));
        self::assertSame(405, $m->status);
        self::assertSame('GET, POST', $m->header('Allow'));
        $p = $kernel->handle(self::request('GET', '/ui/review/listing/1/decide'));
        self::assertSame(405, $p->status, 'deciding is POST-only');
        self::assertSame('POST', $p->header('Allow'));
        self::assertSame(0, $touched);
        self::assertStringContainsString('<h1><span class="stmt">' . Words::ERROR_TITLE['404'] . '</span></h1>', $nf->body);
        self::assertStringContainsString(Words::ERROR['not_found'], $nf->body);
        self::assertStringContainsString('data-code="not_found"', $nf->body, 'the code stays for support and tests, not as words');
        self::assertStringNotContainsString('no such page', $nf->body);
        self::assertStringContainsString(Words::ERROR['method_not_allowed'], $p->body);
        self::assertStringContainsString('<title>' . Words::ERROR_TITLE['405'] . ' - Central Warehouse</title>', $p->body, 'the tab says it too');
        foreach ([$nf, $bad, $trav, $m, $p] as $r) {
            self::assertSame(Kernel::CSP, $r->header('Content-Security-Policy'));
        }
    }

    /** A mistyped address sent with a session cookie looks for the person's frame; a database that fails keeps the 404 / 405, never a 503. */
    public function testAMistypedAddressWithACookieKeepsItsStatusWhenTheDatabaseFails(): void
    {
        $logged = [];
        $kernel = new Kernel(
            static function (): never {
                throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused');
            },
            static fn (): ?string => 'k',
            static function (string $m) use (&$logged): void {
                $logged[] = $m;
            },
        );
        $with = static fn (string $method, string $path): UiRequest => new UiRequest($method, $path, [], [], ['cw_session' => str_repeat('A', 43)], [], '127.0.0.1', false);
        $nf = $kernel->handle($with('GET', '/ui/nothing-here'));
        self::assertSame(404, $nf->status);
        self::assertStringContainsString(Words::UI['back_sign_in'], $nf->body);
        self::assertSame([], $nf->headerValues('Set-Cookie'), 'a cookie never checked is left alone');
        $m = $kernel->handle($with('DELETE', '/ui/login'));
        self::assertSame(405, $m->status);
        self::assertSame('GET, POST', $m->header('Allow'));
        self::assertCount(2, $logged, 'each failure is logged');
        self::assertStringContainsString('Connection refused', $logged[0]);
    }

    // ---- Router ----------------------------------------------------------------------------------------

    public function testRouter(): void
    {
        $h = static fn (): HtmlResponse => new HtmlResponse(200, '');
        $r = new Router();
        $r->add('GET', '/ui/items/{id}', Route::ANY, $h)->add('POST', '/ui/items/{id}', Route::LEAD, $h)->add('GET', '/ui', Route::ANY, $h)->add('GET', '/ui/', Route::ANY, $h);
        [$route, $params] = $r->match('GET', '/ui/items/42');
        self::assertSame(['id' => '42'], $params);
        self::assertSame(Route::ANY, $route->access);
        [$head] = $r->match('HEAD', '/ui/items/42');
        self::assertSame('GET', $head->method, 'HEAD is answered like GET');
        [$post] = $r->match('POST', '/ui/items/7');
        self::assertSame(Route::LEAD, $post->access);
        foreach (['/ui/items/0', '/ui/items/007', '/ui/items/-1', '/ui/items/1.5', '/ui/items/1/', '/ui/items/', '/ui/items/1/x', '/ui/items/%31', '/ui/items/1%0a', "/ui/items/1\n", '/ui/items/1234567890123456789', '/UI/items/1', '/ui/items/a'] as $path) {
            try {
                $r->match('GET', $path);
                self::fail("{$path} matched");
            } catch (CwException $e) {
                self::assertSame(404, $e->httpStatus, $path);
            }
        }
        [, $big] = $r->match('GET', '/ui/items/999999999999999999');
        self::assertSame('999999999999999999', $big['id'], '18 digits fit an int');
        try {
            $r->match('PUT', '/ui/items/3');
            self::fail('405 expected');
        } catch (CwException $e) {
            self::assertSame(405, $e->httpStatus);
            self::assertSame(['GET', 'POST'], $e->detail['allow']);
        }
        [$root] = $r->match('GET', '/ui');
        [$slash] = $r->match('GET', '/ui/');
        self::assertSame('/ui', $root->pattern);
        self::assertSame('/ui/', $slash->pattern);

        // I11: access is public, any or a permission of the map; a typo fails when the route is added.
        $r->add('GET', '/ui/x', 'staff.view', $h);
        foreach (['decide', 'lead', 'admin', 'staff.View', 'staff.view ', '', 'doc.XX.post'] as $bad) {
            try {
                $r->add('GET', '/ui/y', $bad, $h);
                self::fail("access {$bad} accepted");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('access must be', $e->getMessage());
            }
        }
    }

    public function testEveryRealRouteHasADeliberateAccessLevel(): void
    {
        $kernel = new Kernel(static fn (): never => throw new \RuntimeException('no'), static fn (): ?string => null, static function (): void {
        });
        $byPath = [];
        foreach ($kernel->router()->routes() as $route) {
            $byPath[$route->method . ' ' . $route->pattern] = $route->access;
        }
        self::assertSame(Route::PUBLIC, $byPath['GET /ui/login']);
        self::assertSame(Route::PUBLIC, $byPath['POST /ui/login']);
        self::assertSame(Route::DECIDE, $byPath['POST /ui/review/listing/{id}/decide']);
        self::assertSame(Route::LEAD, $byPath['POST /ui/review/decision/{id}/approve']);
        self::assertSame(Route::DECIDE, $byPath['POST /ui/review/decision/{id}/withdraw']);
        self::assertSame(['mapping.decide', 'mapping.approve'], [Route::DECIDE, Route::LEAD]);
        self::assertSame(Route::ANY, $byPath['POST /ui/logout']);
        self::assertSame(Route::ANY, $byPath['GET /ui']);
        self::assertSame(Route::ANY, $byPath['GET /ui/'], 'everyone lands on /ui/: the dashboard or their home page');
        self::assertSame('linking.view', $byPath['GET /ui/review']);
        self::assertSame('linking.view', $byPath['GET /ui/review/listing/{id}']);
        self::assertSame('catalogue.view', $byPath['GET /ui/items/{id}']);
        self::assertSame('catalogue.view', $byPath['GET /ui/search']);
        // Duplicates (M34): everyone with the linking screens looks; merging, keeping separate and splitting are a mapping lead's.
        self::assertSame('linking.view', $byPath['GET /ui/review/duplicates']);
        self::assertSame('linking.view', $byPath['GET /ui/review/duplicates/{id}']);
        self::assertSame(Route::LEAD, $byPath['POST /ui/review/duplicates/{id}/decide']);
        self::assertSame(Route::LEAD, $byPath['POST /ui/review/duplicates/{id}/split']);
        // By Item (U113-U122, M54): the list and its CSV for everyone with the linking screens, the picker for whoever may decide.
        // One match at a time is made on the website product's page (the decide route above). Since M55 it has two POSTs, both
        // for whoever may decide: the preview of a bulk action (which saves nothing) and its apply (BulkDecisions, DecisionService).
        self::assertSame('linking.view', $byPath['GET /ui/review/products']);
        self::assertSame('linking.view', $byPath['GET /ui/review/products.csv']);
        self::assertSame(Route::DECIDE, $byPath['GET /ui/review/products/{id}/map']);
        // Its quick match (the owner's request of 20 Oct 2026): the picker's variants as a fragment for a cell of the list, read only,
        // for the same people; its "Match to …" is the decide route above.
        self::assertSame(Route::DECIDE, $byPath['GET /ui/review/products/{id}/map/options']);
        self::assertArrayNotHasKey('POST /ui/review/products/{id}/map/options', $byPath);
        self::assertSame(['POST /ui/review/products/bulk', 'POST /ui/review/products/bulk/apply'],
            array_values(array_filter(array_keys($byPath), static fn (string $k): bool => str_starts_with($k, 'POST /ui/review/products'))));
        self::assertSame([Route::DECIDE, Route::DECIDE], [$byPath['POST /ui/review/products/bulk'], $byPath['POST /ui/review/products/bulk/apply']]);
        // New Variants (M60-M62, U131-U138): the list and its CSV for everyone with the linking screens; no POST of its own: the
        // seed ("Create as new items") is the bulk route, row by row through BulkDecisions and DecisionService.
        self::assertSame('linking.view', $byPath['GET /ui/review/new-variants']);
        self::assertSame('linking.view', $byPath['GET /ui/review/new-variants.csv']);
        self::assertSame(Route::DECIDE, $byPath['POST /ui/review/bulk']);
        self::assertSame([], array_values(array_filter(array_keys($byPath), static fn (string $k): bool => str_starts_with($k, 'POST /ui/review/new-variants'))));
        // PO on one page (docs/decisions.md PX1-PX9): the page and its product box's choices are a buyer's (doc.PO.post), as is its one form
        // (the list's address for a new order, the draft's /lines after); "+ Add new" is an action of that form, so the side panel's and
        // the step's routes are gone.
        self::assertSame('doc.PO.post', $byPath['GET /ui/purchasing/orders/new']);
        self::assertSame('doc.PO.post', $byPath['GET /ui/purchasing/orders/products']);
        // Fetch items (docs/decisions.md RF10): its list, on an order for who writes orders, on an invoice for the invoice desk; read only.
        self::assertSame(['doc.PO.post', 'doc.SINV.post'], [$byPath['GET /ui/purchasing/orders/fetch'], $byPath['GET /ui/purchasing/invoices/fetch']]);
        self::assertArrayNotHasKey('POST /ui/purchasing/orders/fetch', $byPath);
        // A delivery's scan box (docs/decisions.md GW3): its choices are for who receives goods, read only.
        self::assertSame('doc.GRN.post', $byPath['GET /ui/receiving/{id}/products']);
        self::assertArrayNotHasKey('POST /ui/receiving/{id}/products', $byPath);
        // A family's picker (docs/decisions.md FP3, FP4): its choices are read by everyone who reads the family, read only; the ticked items are
        // put in by whoever keeps the families, as the pasted list is.
        self::assertSame('catalogue.view', $byPath['GET /ui/items/families/{id}/find']);
        self::assertArrayNotHasKey('POST /ui/items/families/{id}/find', $byPath);
        self::assertSame('families.manage', $byPath['POST /ui/items/families/{id}/pick']);
        self::assertSame('families.manage', $byPath['POST /ui/items/families/{id}/add']);
        // Lines to place as a board (docs/decisions.md LQ5): the item box's choices are for those who place lines, read only.
        self::assertSame('queues.suspense', $byPath['GET /ui/queues/suspense/items']);
        self::assertArrayNotHasKey('POST /ui/queues/suspense/items', $byPath);
        self::assertSame('doc.PO.post', $byPath['POST /ui/purchasing/orders']);
        self::assertSame('doc.PO.post', $byPath['POST /ui/purchasing/orders/{id}/lines']);
        foreach (['POST /ui/purchasing/orders/new-supplier', 'POST /ui/purchasing/orders/{id}/new-supplier', 'GET /ui/purchasing/orders/{id}/new-item',
            'POST /ui/purchasing/orders/{id}/new-item'] as $gone) {
            self::assertArrayNotHasKey($gone, $byPath, $gone);
        }
        // The supplier invoice on one page (docs/decisions.md PV): the page and its item box's choices are the invoice desk's (doc.SINV.post),
        // as is its one form (the list's address for a new invoice, the draft's /lines after).
        self::assertSame('doc.SINV.post', $byPath['GET /ui/purchasing/invoices/new']);
        self::assertSame('doc.SINV.post', $byPath['GET /ui/purchasing/invoices/products']);
        self::assertSame('doc.SINV.post', $byPath['POST /ui/purchasing/invoices']);
        self::assertSame('doc.SINV.post', $byPath['POST /ui/purchasing/invoices/{id}/lines']);
        // The order PDF and the same order without prices (the owner, 18 Nov 2026; docs/decisions.md PL4): whoever reads purchase orders, read only.
        self::assertSame('purchasing.view', $byPath['GET /ui/purchasing/orders/{id}/pdf']);
        self::assertSame('purchasing.view', $byPath['GET /ui/purchasing/orders/{id}/items.pdf']);
        self::assertArrayNotHasKey('POST /ui/purchasing/orders/{id}/items.pdf', $byPath);
        $people = 0;
        foreach ($byPath as $key => $access) {
            self::assertTrue(in_array($access, [Route::PUBLIC, Route::ANY], true) || isset(Permissions::MAP[$access]), "{$key}: {$access}");
            if (str_starts_with($key, 'POST /ui/people')) {
                self::assertSame('staff.manage', $access, "{$key}: only an admin changes people");
                $people++;
            }
            if (str_starts_with($key, 'GET /ui/people')) {
                self::assertSame('staff.view', $access, "{$key}: admin and auditor look");
                $people++;
            }
            if (str_starts_with($key, 'POST ')) {
                self::assertNotSame('', $access, $key);
            }
            // GET /ui/logout only leads on (behaviour item 2): Home when signed in, the sign-in page when not; it shows and changes nothing.
            // GET/POST /ui/enrol (G06, Y20): a person sets their own password with their phone's code (Staff\Enrolment's throttle).
            // GET/POST /ui/new-code (Y40-Y43): the person's own page with a fresh code, opened only with the step cookie of that browser.
            if (!in_array($key, ['GET /ui/login', 'POST /ui/login', 'GET /ui/logout', 'GET /ui/enrol', 'POST /ui/enrol', 'GET /ui/new-code', 'POST /ui/new-code'], true)) {
                self::assertNotSame(Route::PUBLIC, $access, "{$key} must need a sign-in");
            }
            // The set-it-yourself pack (0019, Y1): every change of a setting, rule, reason or warehouse needs settings.manage.
            if (preg_match('#^POST /ui/reference/(settings|approvals|reasons|warehouses)#', $key) === 1) {
                self::assertSame('settings.manage', $access, $key);
            }
            if (str_starts_with($key, 'GET /ui/system/')) {
                self::assertContains($access, ['system.view', 'audit.view'], $key);
            }
            if (str_starts_with($key, 'POST /ui/review/')) {
                self::assertContains($access, [Route::DECIDE, Route::LEAD], "{$key}: a decision needs a deciding role");
            }
            // Documents (0008): reading needs documents.view, the queue and its decisions documents.review (the service
            // checks the task's kind, the type's doc.<TYPE>.post and the own-document rule again), the lists reference.view.
            if (str_starts_with($key, 'POST /ui/documents/reviews/') || $key === 'GET /ui/documents/reviews') {
                self::assertSame('documents.review', $access, $key);
            } elseif (str_starts_with($key, 'GET /ui/documents') || str_starts_with($key, 'GET /ui/files/') || $key === 'POST /ui/documents/{id}/reverse') {
                self::assertSame('documents.view', $access, $key);
            }
            // Everyone reads the reference lists and the company details; only the company form and its POSTs need more (I90).
            if (str_starts_with($key, 'GET /ui/reference/') && $key !== 'GET /ui/reference/company/edit') {
                self::assertSame('reference.view', $access, $key);
            }
            if (str_starts_with($key, 'POST /ui/reference/company')) {
                self::assertContains($access, ['company.edit', 'company.confirm'], "{$key}: a reviewer, never admin");
            }
        }
        self::assertSame('company.edit', $byPath['GET /ui/reference/company/edit']);
        self::assertSame('company.edit', $byPath['POST /ui/reference/company']);
        self::assertSame('company.confirm', $byPath['POST /ui/reference/company/confirm']);
        self::assertSame('company.confirm', $byPath['POST /ui/reference/company/reviews/{id}/approve']);
        self::assertSame('company.confirm', $byPath['POST /ui/reference/company/reviews/{id}/reject']);
        self::assertSame('reference.view', $byPath['GET /ui/reference/company/sample.pdf']);
        self::assertSame('public', $byPath['GET /ui/logout'], 'the sign-out address opened from the history leads on (behaviour item 2); it signs nobody out');
        self::assertSame(12, $people, 'GET /ui/people, GET /ui/people.csv, GET /ui/people/{id}, POST .../roles, POST .../active; since 0019 POST /ui/people '
            . '(add a person), .../sheet, .../authenticator, .../password, .../sign-out, .../request/withdraw; CW-1198 POST .../default-shop');
        self::assertSame(Route::PUBLIC, $byPath['GET /ui/enrol']);
        self::assertSame(Route::PUBLIC, $byPath['GET /ui/new-code']);
        self::assertSame(Route::PUBLIC, $byPath['POST /ui/new-code']);
        self::assertSame('staff.approve', $byPath['POST /ui/staff-requests/{id}/approve']);
        self::assertSame('audit.view', $byPath['GET /ui/system/audit.csv']);
        self::assertArrayHasKey('POST /ui/people/{id}/roles', $byPath);
        self::assertArrayHasKey('POST /ui/people/{id}/active', $byPath);
        // Who is here on a draft order (the live drafts plan, step 3; docs/decisions.md LV4): the poll is for everyone who looks at orders, as
        // the order's page is; passive (it never keeps a session alive by itself).
        self::assertSame('purchasing.view', $byPath['POST /ui/purchasing/orders/{id}/live']);
        self::assertSame($byPath['GET /ui/purchasing/orders/{id}'], $byPath['POST /ui/purchasing/orders/{id}/live'], 'whoever may open the order');
        self::assertArrayNotHasKey('GET /ui/purchasing/orders/{id}/live', $byPath);
        // Each box saved by itself (step 4; docs/decisions.md LS10): the draft's own fragment for whoever may open the order, fetched by the page
        // by itself (passive too: a page left open never keeps its session alive by fetching it); a line and a head box saved for whoever writes
        // orders, as the whole form (a person's own act: not passive).
        self::assertSame('purchasing.view', $byPath['GET /ui/purchasing/orders/{id}/live/doc']);
        self::assertSame('doc.PO.post', $byPath['POST /ui/purchasing/orders/{id}/live/line']);
        self::assertSame('doc.PO.post', $byPath['POST /ui/purchasing/orders/{id}/live/header']);
        self::assertSame($byPath['POST /ui/purchasing/orders/{id}/lines'], $byPath['POST /ui/purchasing/orders/{id}/live/line'], 'whoever saves the whole form');
        $passive = [];
        foreach ($kernel->router()->routes() as $route) {
            if ($route->passive) {
                $passive[] = $route->method . ' ' . $route->pattern;
            }
        }
        // CW-1271 (PLAN section 2's table, H2): the staff chat's requests the page sends by itself, passive too
        self::assertSame(['POST /ui/purchasing/orders/{id}/live', 'GET /ui/purchasing/orders/{id}/live/doc', 'POST /ui/chat/poll', 'GET /ui/chat/people',
            'POST /ui/chat/history', 'POST /ui/chat/read', 'POST /ui/chat/ticket', 'GET /ui/chat/file'], $passive);
    }

    /**
     * A passive route (the live drafts plan, step 3; docs/decisions.md LV4): marked when it is added, never by default. The kernel then leaves the
     * session's last activity as it is unless the request says the person did something (active=1), so a page left open is still signed out.
     */
    public function testARouteIsPassiveOnlyWhenItIsAddedSo(): void
    {
        $h = static fn (): HtmlResponse => new HtmlResponse(200, '');
        $r = new Router();
        $r->add('POST', '/ui/things/{id}/live', 'purchasing.view', $h, passive: true)->add('POST', '/ui/things/{id}/lines', 'doc.PO.post', $h)
            ->add('GET', '/ui/things/{id}', 'purchasing.view', $h);
        [$live, $params] = $r->match('POST', '/ui/things/3/live');
        self::assertSame([true, 'purchasing.view', ['id' => '3']], [$live->passive, $live->access, $params]);
        [$lines] = $r->match('POST', '/ui/things/3/lines');
        [$page] = $r->match('GET', '/ui/things/3');
        self::assertSame([false, false], [$lines->passive, $page->passive]);
        self::assertFalse((new Route('GET', '/ui/x', '#^/ui/x$#D', $h, Route::ANY))->passive, 'not passive unless said');
        // The access rule is checked for a passive route as for any other.
        try {
            $r->add('POST', '/ui/things/{id}/other', 'purchasing.look', $h, passive: true);
            self::fail('a typo accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('access must be', $e->getMessage());
        }
    }

    // ---- UiRequest, roles ------------------------------------------------------------------------------

    public function testTheClientAddressIsRemoteAddrAndNothingElse(): void
    {
        $saved = [$_SERVER, $_GET, $_POST, $_COOKIE];
        try {
            $_SERVER = ['REQUEST_METHOD' => 'post', 'REQUEST_URI' => '/ui/login?x=1', 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1', 'HTTP_X_REAL_IP' => '198.51.100.2',
                'HTTP_ORIGIN' => 'http://h.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
            $_GET = ['x' => '1'];
            $_POST = ['a' => ['nested'], 'b' => 'text'];
            $_COOKIE = ['cw_session' => 'tok', 'arr' => ['x']];
            $req = UiRequest::fromGlobals();
            self::assertSame('POST', $req->method);
            self::assertSame('/ui/login', $req->path);
            self::assertSame('203.0.113.9', $req->ip, 'a forged X-Forwarded-For cannot dodge the limiter or land in audit_log');
            self::assertFalse($req->secure);
            self::assertSame('http://h.test', $req->header('Origin'));
            self::assertSame('same-origin', $req->header('sec-fetch-site'));
            self::assertSame('application/x-www-form-urlencoded', $req->header('content-type'));
            self::assertSame('1', $req->param('x'));
            self::assertSame('text', $req->field('b'));
            self::assertNull($req->field('a'), 'an array value is absent, not an error');
            self::assertNull($req->param('nope'));
            self::assertSame('tok', $req->cookie('cw_session'));
            self::assertNull($req->cookie('arr'));

            $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '//x?y', 'REMOTE_ADDR' => 'not-an-ip', 'HTTPS' => 'on'];
            $req = UiRequest::fromGlobals();
            self::assertSame('0.0.0.0', $req->ip);
            self::assertTrue($req->secure);
            $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '2001:db8::1', 'HTTPS' => 'off'];
            $req = UiRequest::fromGlobals();
            self::assertSame('2001:db8::1', $req->ip);
            self::assertFalse($req->secure, 'HTTPS=off is not HTTPS');
        } finally {
            [$_SERVER, $_GET, $_POST, $_COOKIE] = $saved;
        }
    }

    public function testIdsAreStrictPositiveIntegers(): void
    {
        self::assertSame(5, UiRequest::id('5'));
        self::assertSame(123456789012345678, UiRequest::id('123456789012345678'));
        foreach ([null, '', '0', '05', '-1', '1.0', ' 1', '1 ', '1e3', '0x1', 'a', '1234567890123456789', "1\n"] as $bad) {
            self::assertNull(UiRequest::id($bad), json_encode($bad));
        }
    }

    public function testRolesMapToWhatTheyMayDo(): void
    {
        $who = static fn (string ...$roles): StaffIdentity => new StaffIdentity(1, 'a@b.test', 'A', $roles, false, 'sid');
        self::assertTrue($who('mapper')->canDecide());
        self::assertFalse($who('mapper')->isLead());
        self::assertTrue($who('mapping_lead')->canDecide());
        self::assertTrue($who('mapping_lead')->isLead());
        foreach (['viewer', 'admin', 'warehouse', '', 'MAPPER', 'buyer', 'reviewer'] as $other) {
            self::assertFalse($who($other)->canDecide(), $other);
            self::assertFalse($who($other)->isLead(), $other);
        }
        // Several roles: the union of what each may do.
        $both = $who('viewer', 'mapping_lead', 'reviewer');
        self::assertTrue($both->canDecide());
        self::assertTrue($both->isLead());
        self::assertTrue($both->can('documents.review'));
        self::assertTrue($both->can('linking.view'));
        self::assertFalse($both->can('staff.view'));
        self::assertTrue($both->has('reviewer'));
        self::assertFalse($both->has('buyer'));
        self::assertSame(['mapping_lead', 'reviewer', 'viewer'], $both->roles, 'sorted');
        self::assertSame('mapping_lead, reviewer, viewer', $both->rolesLabel());
        self::assertSame('Your roles (mapping_lead, reviewer, viewer)', $both->rolesPhrase());
        self::assertSame('your role (viewer)', $who('viewer')->rolesPhrase(true));
        self::assertSame(['buyer'], $who('buyer', 'buyer', '')->roles, 'unique, no empty names');
        $none = $who();
        self::assertSame('no roles', $none->rolesLabel());
        self::assertFalse($none->can('catalogue.view'), 'no roles, no pages');
        $this->expectException(\InvalidArgumentException::class);
        $both->can('linking.veiw');
    }

    // ---- Compare ---------------------------------------------------------------------------------------

    public function testCompareMarksOnlyRealConflicts(): void
    {
        $card = ['brand' => 'Elux', 'strength_mg' => '20', 'nic_type' => 'salt', 'line' => 'Legend', 'form' => 'disposable', 'flavour' => 'Blue Razz', 'volume_ml' => null, 'puffs' => '3500', 'pack_units' => 1];
        $sku = ['brand' => 'ELUX ', 'strength_mg' => '20.00', 'nic_type' => 'freebase', 'line' => '', 'form' => 'disposable', 'flavour' => 'razz blue', 'volume_ml' => '2.00', 'puffs' => 3500, 'pack_units' => '1'];
        $rows = [];
        foreach (Compare::rows($card, $sku, ['5060000000001'], ['5060000000002']) as $row) {
            $rows[$row['field']] = $row;
        }
        self::assertSame(array_merge(array_keys(Compare::LABELS), ['barcodes']), array_keys($rows));
        self::assertSame('same', $rows['brand']['state'], 'case and padding do not matter');
        self::assertSame('same', $rows['strength_mg']['state'], '20 and 20.00');
        self::assertSame('differs', $rows['nic_type']['state']);
        self::assertSame('unknown', $rows['line']['state'], 'a field one side does not know is not a conflict');
        self::assertSame('same', $rows['flavour']['state'], 'word order does not matter');
        self::assertSame('unknown', $rows['volume_ml']['state']);
        self::assertSame('same', $rows['puffs']['state']);
        self::assertSame('same', $rows['pack_units']['state']);
        self::assertSame('differs', $rows['barcodes']['state'], 'both known, none shared');
        self::assertSame('20', $rows['strength_mg']['listing']);
        self::assertSame('20', $rows['strength_mg']['item'], 'shown without trailing zeros');
        self::assertSame('', $rows['volume_ml']['listing']);

        $shared = Compare::rows([], [], ['1', '2'], ['2', '3']);
        self::assertSame('same', end($shared)['state'], 'one barcode in common');
        $none = Compare::rows([], [], [], ['2']);
        self::assertSame('unknown', end($none)['state']);
        self::assertSame('1, 2', end($shared)['listing']);
    }

    /**
     * The sites spell brands differently: the brand row says `differs` only when the distinctive words
     * really differ (review finding, data lens: brand was the only "differs" row on 305 of 936 Key
     * screens). Pairs are the most frequent ones of run3's Key and Check proposals on staging.
     */
    public function testBrandsSpeltDifferentlyAreNotConflicts(): void
    {
        foreach ([
            ['OXVA', 'OXVA Brand', 'same'], ['Doozy Vape Co', 'Doozy Vape', 'same'], ['Vaporesso', 'Vaporesso Vape Kits & Accessories', 'same'],
            ['Crystal Clear', 'Crystal Clear Nic Salts', 'same'], ['Big Bar', 'Big Bar Vapes', 'same'], ['Titan', 'Titan 10K Disposable Vapes', 'same'],
            ['Kingston', 'Kingston E-Liquids', 'same'], ['Nasty Juice', 'Nasty Juice Salt', 'same'], ['IVG', 'IVG Nic Salts', 'same'],
            ['Elux Vapes, Pods and E-Liquids', 'Elux Nic Salt (Legend Salts) E-Liquids', 'alike'], ['Crystal Bar', 'SKE Crystal Bar', 'alike'],
            ['Crystal Bar', 'Crystal Pro CP', 'alike'], ['RandM', 'R and M Tornado Salts', 'alike'],
            ['Vapes Bars', 'PIXL', 'differs'], ['Instapod', 'InstaFill', 'differs'], ['Elf Bar', 'Lost Mary', 'differs'],
            ['Crystal Bar', 'SKE Crystal Nic Salt E-Liquids', 'differs'], ['', 'Elux', 'unknown'],
        ] as [$a, $b, $state]) {
            self::assertSame($state, Compare::brandState($a === '' ? null : $a, $b), "{$a} / {$b}");
            self::assertSame($state, Compare::brandState($b, $a === '' ? null : $a), "{$b} / {$a}");
        }
        // A confirmed brand alias (alias kind brand) makes a rename the same brand.
        self::assertSame('differs', Compare::brandState('Crystal Pro Max', 'Hayati Pro Max'));
        self::assertSame('same', Compare::brandState('Crystal Pro Max', 'Hayati Pro Max', ['crystal pro max' => 'hayati pro max']));
        $rows = array_column(Compare::rows(['brand' => 'OXVA'], ['brand' => 'OXVA Brand'], ['04006381333931'], ['4006381333931']), 'state', 'field');
        self::assertSame(['same', 'same'], [$rows['brand'], $rows['barcodes']], 'barcodes compare on their GTIN key (leading zeros do not count)');
    }

    // ---- Csrf, limiter, assets -------------------------------------------------------------------------

    public function testCsrfTokensAreBoundToTheirOwnerAndTheKey(): void
    {
        $key = SecretBox::newKeyBase64();
        $csrf = Csrf::fromSecretKey($key);
        $pre = str_repeat('a', 43);
        $t = $csrf->forSession('session-1');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $t);
        self::assertSame($t, $csrf->forSession('session-1'), 'stable within a session');
        self::assertNotSame($t, $csrf->forSession('session-2'));
        self::assertTrue($csrf->validForSession('session-1', $t));
        self::assertFalse($csrf->validForSession('session-2', $t), 'worthless in another session');
        self::assertFalse($csrf->validForSession('session-1', null));
        self::assertFalse($csrf->validForSession('session-1', ''));
        self::assertFalse($csrf->validForSession('session-1', strtoupper($t)));
        self::assertFalse($csrf->validForSession('session-1', $t . '0'));
        self::assertTrue($csrf->validForPre($pre, $csrf->forPre($pre)));
        self::assertFalse($csrf->validForPre($pre, $t), 'a session token is no login-form token');
        self::assertFalse($csrf->validForSession($pre, $csrf->forPre($pre)), 'and the other way round');
        self::assertFalse($csrf->validForPre(null, $csrf->forPre('')));
        self::assertFalse($csrf->validForPre('', $csrf->forPre('')), 'no cookie, no token');
        self::assertFalse($csrf->validForPre($pre, null));
        self::assertFalse(Csrf::fromSecretKey(SecretBox::newKeyBase64())->validForSession('session-1', $t), 'another key');
        foreach (['', 'short', base64_encode('short'), '!!!!'] as $bad) {
            try {
                Csrf::fromSecretKey($bad);
                self::fail('key accepted: ' . $bad);
            } catch (ConfigException) {
                self::assertTrue(true);
            }
        }
    }

    public function testTheLoginLimitsAreThePlanned(): void
    {
        self::assertSame(10, LoginLimiter::ACCOUNT_MAX, 'plan §11: lock after 10 failures');
        self::assertSame(15 * 60, LoginLimiter::WINDOW_SECONDS, '... for 15 minutes');
        self::assertGreaterThan(LoginLimiter::ACCOUNT_MAX, LoginLimiter::IP_MAX, 'an office shares one address');
    }

    /** CW-1315: a store product's name is not said twice. */
    public function testAStoreProductsNameIsSaidOnce(): void
    {
        foreach ([
            ['Banana Ice by Elux 10ml', 'Banana Ice by Elux 10ml | 5mg', 'Banana Ice by Elux 10ml | 5mg'],
            ["Banana  Ice\tby Elux", 'BANANA ICE BY ELUX - 5mg ', 'BANANA ICE BY ELUX - 5mg'],
            ['XROS 3 Kit', 'Black', 'XROS 3 Kit Black'],
            ['XROS 3 Kit', null, 'XROS 3 Kit'], ['XROS 3 Kit', ' ', 'XROS 3 Kit'], [null, 'Black', 'Black'], ['', '', ''], [null, null, ''],
        ] as [$product, $variant, $said]) {
            self::assertSame($said, Html::productName($product, $variant));
        }
    }

    public function testAssetsAreServedOnlyByNameAndRevalidated(): void
    {
        self::assertFileExists(Assets::dir() . '/app.css');
        self::assertFileExists(Assets::dir() . '/app.js');
        self::assertFileExists(Assets::dir() . '/icons.svg');
        $css = Assets::serve(self::request('GET', '/ui/assets/app.css'));
        self::assertSame(200, $css->status);
        self::assertSame('text/css; charset=utf-8', $css->header('Content-Type'));
        self::assertSame('nosniff', $css->header('X-Content-Type-Options'));
        self::assertSame(Kernel::CSP, $css->header('Content-Security-Policy'));
        self::assertSame('DENY', $css->header('X-Frame-Options'));
        self::assertSame('no-cache', $css->header('Cache-Control'));
        self::assertSame(file_get_contents(Assets::dir() . '/app.css'), $css->body);
        $js = Assets::serve(self::request('GET', '/ui/assets/app.js'));
        self::assertSame('text/javascript; charset=utf-8', $js->header('Content-Type'));
        $svg = Assets::serve(self::request('GET', '/ui/assets/icons.svg'));
        self::assertSame(200, $svg->status);
        self::assertSame('image/svg+xml', $svg->header('Content-Type'));
        self::assertSame('nosniff', $svg->header('X-Content-Type-Options'));
        self::assertSame(Kernel::CSP, $svg->header('Content-Security-Policy'));
        self::assertSame(file_get_contents(Assets::dir() . '/icons.svg'), $svg->body);
        $etag = (string) $css->header('ETag');
        self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $etag);
        $again = Assets::serve(self::request('GET', '/ui/assets/app.css', ['if-none-match' => $etag]));
        self::assertSame(304, $again->status);
        self::assertSame('', $again->body);
        self::assertSame(200, Assets::serve(self::request('GET', '/ui/assets/app.css', ['if-none-match' => '"other"']))->status);
        self::assertSame(200, Assets::serve(self::request('HEAD', '/ui/assets/app.css'))->status);
        self::assertSame(405, Assets::serve(self::request('POST', '/ui/assets/app.css'))->status);
        // Apache's compression adds "-gzip" to the ETag it passes on; the browser sends that back (weak or not, maybe in a list).
        foreach ([substr($etag, 0, -1) . '-gzip"', 'W/' . substr($etag, 0, -1) . '-gzip"', '"x", ' . $etag, substr($etag, 0, -1) . '-br"'] as $sent) {
            self::assertSame(304, Assets::serve(self::request('GET', '/ui/assets/app.css', ['if-none-match' => $sent]))->status, $sent);
        }
        self::assertSame(200, Assets::serve(self::request('GET', '/ui/assets/app.css', ['if-none-match' => substr($etag, 0, -2) . '-gzip"']))->status);
        foreach (['/ui/assets/', '/ui/assets/app.php', '/ui/assets/../index.php', '/ui/assets/..%2findex.php', '/ui/assets/app.css/', '/ui/assets/APP.css', '/ui/assets/other.css', '/ui/assets/app.css%00.php', '/ui/assets/sub/app.css', "/ui/assets/app.css\n",
            '/ui/assets/ICONS.svg', '/ui/assets/other.svg', '/ui/assets/icons.svg.php', '/ui/assets/icons.svgz'] as $path) {
            $r = Assets::serve(self::request('GET', $path));
            self::assertSame(404, $r->status, $path);
            self::assertSame(Kernel::CSP, $r->header('Content-Security-Policy'), $path);
            self::assertSame('text/plain; charset=utf-8', $r->header('Content-Type'), $path);
        }
    }

    public function testTheLayoutLinksTheAssetsByVersionAndThatUrlIsKeptForAYear(): void
    {
        foreach (['app.css', 'app.js', 'icons.svg'] as $name) {
            $hash = hash_file('sha256', Assets::dir() . '/' . $name);
            $url = Assets::url($name);
            self::assertSame('/ui/assets/' . $name . '?v=' . substr((string) $hash, 0, 16), $url);
            $req = new UiRequest('GET', '/ui/assets/' . $name, ['v' => substr((string) $hash, 0, 16)], [], [], [], '127.0.0.1', true);
            $r = Assets::serve($req);
            self::assertSame(200, $r->status);
            self::assertSame(Assets::IMMUTABLE, $r->header('Cache-Control'), 'the URL of this content never changes');
            self::assertNull($r->header('Pragma'));
            $etag = (string) $r->header('ETag');
            $again = Assets::serve(new UiRequest('GET', '/ui/assets/' . $name, ['v' => substr((string) $hash, 0, 16)], [], [], ['if-none-match' => $etag], '127.0.0.1', true));
            self::assertSame(304, $again->status);
            self::assertSame(Assets::IMMUTABLE, $again->header('Cache-Control'));
            // An older file's version (a page cached before a deploy) or a made-up one: today's file, revalidated as before.
            foreach (['0000000000000000', '', 'x', substr((string) $hash, 0, 15)] as $v) {
                $old = Assets::serve(new UiRequest('GET', '/ui/assets/' . $name, ['v' => $v], [], [], [], '127.0.0.1', true));
                self::assertSame(200, $old->status, $v);
                self::assertSame('no-cache', $old->header('Cache-Control'), $v);
            }
        }
        self::assertSame('/ui/assets/other.css', Assets::url('other.css'), 'only the asset files have a version');
        $view = new \CW\Ui\View(\CW\Ui\View::defaultDir(), ['csrf' => '', 'who' => null]);
        $html = $view->page('error', ['status' => 404, 'code' => 'not_found', 'heading' => 'Not found', 'message' => 'm', 'rid' => 'r'],
            ['title' => 'Not found', 'active' => '', 'notice' => null, 'menu' => [], 'badges' => [], 'searchBox' => false, 'testSystem' => false]);
        self::assertStringContainsString('<link rel="stylesheet" href="' . Assets::url('app.css') . '">', $html);
        self::assertStringContainsString('<script src="' . Assets::url('app.js') . '" defer></script>', $html);
    }

    /**
     * Design v5's icons: ONE same-origin sprite, a <view> per icon (no style, no script, nothing external), drawn by the stylesheet as a
     * mask under the sprite's current version; every icon a page names (.ico-<name>) is in the sprite and has its rule.
     */
    public function testTheIconSpriteIsCurrentAndHasEveryIconAPageNames(): void
    {
        $svg = (string) file_get_contents(Assets::dir() . '/icons.svg');
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($svg, LIBXML_NONET), 'the sprite is well-formed XML');
        self::assertSame(0, $doc->getElementsByTagName('script')->length + $doc->getElementsByTagName('style')->length + $doc->getElementsByTagName('image')->length
            + $doc->getElementsByTagName('foreignObject')->length);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=|href\s*=|url\(/i', $svg, 'no handler, no link, nothing fetched');
        $views = [];
        foreach ($doc->getElementsByTagName('view') as $v) {
            $views[] = $v->getAttribute('id');
        }
        self::assertGreaterThanOrEqual(20, count($views));
        $version = substr((string) hash('sha256', $svg), 0, 16);
        preg_match_all('#url\("icons\.svg\?v=([0-9a-f]+)\#([a-z-]+)"\)#', $css, $m, PREG_SET_ORDER);
        self::assertNotSame([], $m);
        foreach ($m as [, $v, $name]) {
            self::assertSame($version, $v, "{$name}: app.css names the sprite by its current version (sha256 of icons.svg, first 16)");
            self::assertContains($name, $views, "{$name}: in the sprite");
        }
        $used = [];
        foreach (glob(\CW\Ui\View::defaultDir() . '/*.php') ?: [] as $file) {
            preg_match_all('/\bico-([a-z][a-z-]*)\b/', (string) file_get_contents($file), $u);
            $used = array_merge($used, $u[1]);
        }
        foreach (\CW\Ui\Sections::ICON as $icon) {
            $used[] = $icon; // the sidebar's section chips and the phone bar's icons (docs/decisions.md RD1, RD5)
        }
        foreach (array_unique($used) as $name) {
            self::assertContains($name, $views, "ico-{$name}: a page names it, the sprite has it");
            self::assertStringContainsString('.ico-' . $name . ' { -webkit-mask-image: url("icons.svg?v=' . $version . '#' . $name . '")', $css, "ico-{$name}: its rule");
        }
    }

    /**
     * Design v5's colours meet WCAG 2.2 AA where the stylesheet uses them (Codex review of ui-v5, findings 3 and 4): a field's edge
     * at least 3:1 on a card and on the page (1.4.11); muted and body words, the eyebrow, the open sidebar item's words and white on
     * every status pill at least 4.5:1 (1.4.3); the bulk bar's store choice in light words on the dark bar (one rule only).
     */
    public function testTheDesignTokensMeetTheContrastTheyAreUsedFor(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, preg_match('/:root \{(.*?)\n\}/s', $css, $root));
        preg_match_all('/--([a-z0-9-]+):\s*([^;]+);/', $root[1], $m, PREG_SET_ORDER);
        $tokens = [];
        foreach ($m as [, $name, $value]) {
            $tokens[$name] = trim($value);
        }
        $hex = static function (string $name) use ($tokens): string {
            $v = $tokens[$name] ?? throw new \LogicException("no token --{$name}");
            for ($i = 0; $i < 10 && preg_match('/^var\(--([a-z0-9-]+)\)$/', $v, $r) === 1; $i++) {
                $v = $tokens[$r[1]] ?? throw new \LogicException("no token --{$r[1]}");
            }
            self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $v, "--{$name} is a colour");
            return $v;
        };
        $lum = static function (string $c): float {
            $rgb = array_map(static fn (string $h): float => hexdec($h) / 255, str_split(ltrim($c, '#'), 2));
            $lin = array_map(static fn (float $v): float => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $rgb);
            return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
        };
        $ratio = static function (string $a, string $b) use ($lum): float {
            [$x, $y] = [$lum($a) + 0.05, $lum($b) + 0.05];
            return max($x, $y) / min($x, $y);
        };
        foreach (['card', 'page'] as $bg) {
            self::assertGreaterThanOrEqual(3.0, $ratio($hex('field'), $hex($bg)), "a field's edge on --{$bg}");
            self::assertGreaterThanOrEqual(4.5, $ratio($hex('ink-muted'), $hex($bg)), "muted words on --{$bg}");
            self::assertGreaterThanOrEqual(4.5, $ratio($hex('ink-body'), $hex($bg)), "body words on --{$bg}");
            self::assertGreaterThanOrEqual(4.5, $ratio($hex('accent'), $hex($bg)), "the eyebrow on --{$bg}");
        }
        self::assertGreaterThanOrEqual(4.5, $ratio($hex('accent-hover'), $hex('accent-soft')), 'the open sidebar item');
        foreach (['st-green', 'st-amber', 'st-red', 'st-purple', 'st-blue', 'st-grey', 'st-navy', 'st-magenta', 'accent'] as $fill) {
            self::assertGreaterThanOrEqual(4.5, $ratio('#ffffff', $hex($fill)), "white words on --{$fill}");
        }
        self::assertStringContainsString('input[type="date"], input[type="datetime-local"], input[type="file"], select, textarea {', $css);
        self::assertMatchesRegularExpression('/select, textarea \{[^}]*border: 1px solid var\(--field\)/', $css, 'the fields use the --field edge');
        // The bulk bar's store choice: one rule, light words on the dark bar.
        self::assertSame(1, preg_match_all('/^\.bulkbar-choice \{/m', $css), 'one rule for the bulk bar\'s store choice');
        self::assertSame(1, preg_match('/^\.bulkbar-choice \{[^}]*color: rgba\(255, 255, 255, \.8\)/m', $css));
    }

    /**
     * The create drawers (Codex review of ui-v5, findings 1 and 2): a fold the server opened (a refused form says why above it, or
     * an empty list) stays a fold in the page, so its error stays in sight; and an open drawer follows the 700 px breakpoint both
     * ways, so it is never left under the dimmed layer.
     */
    public function testACreateDrawerTheServerOpenedStaysInThePageAndFollowsTheBreakpoint(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        self::assertSame(0, preg_match('/details\.drawer\[open\](?!:not\(\.is-inline\))/', $css), 'every drawer rule skips a fold kept in the page');
        self::assertStringContainsString("body:has(details.drawer[open]:not(.is-inline))::after", $css);
        self::assertStringContainsString("classList.add('is-inline')", $js, 'a fold open when the page arrives stays in the page');
        self::assertStringContainsString("classList.remove('is-inline')", $js, '... until it is closed and opened again');
        self::assertMatchesRegularExpression('/wide\.addEventListener\(\'change\'|wide\.addListener\(/', $js, 'the breakpoint is followed while a drawer is open');
        self::assertStringContainsString("querySelectorAll('details.drawer[open]:not(.is-inline)')", $js, 'Esc and the dimmed page act on a real drawer only ...');
        self::assertStringContainsString('all[all.length - 1]', $js, '... the one on top');
        // Codex's second review: one modal drawer at a time; the focus goes inside when widening makes a fold a drawer; a "New ..."
        // link opens its fold again although the address already ends in #new.
        self::assertStringContainsString("o.d.classList.add('is-inline'); o.settle();", $js, 'a second drawer sends the first back into the page');
        self::assertMatchesRegularExpression('/var enter = function \(\) \{.*?lift\(\);\s*if \(!d\.contains\(document\.activeElement\)\) \{/s', $js,
            'entering drawer mode (opened or widened) puts the focus inside');
        self::assertMatchesRegularExpression('/var place = function \(\) \{.*?enter\(\);/s', $js, 'widening enters drawer mode the same way');
        self::assertStringContainsString("closest('a[href*=\"#\"]')", $js, 'a link to a fold of this page opens it');
        // Codex's third review: only a plain click that stays in this tab opens it; the focus goes back to the fold's header when what
        // opened it is gone or hidden; a link is a drawer's opener only for a drawer and from outside it.
        self::assertStringContainsString('ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey', $js);
        self::assertStringContainsString("a.hasAttribute('download') || (a.target !== '' && a.target !== '_self')", $js);
        self::assertStringContainsString("if (!opener || document.activeElement !== opener) {", $js);
        self::assertStringContainsString("linkOpener = el.classList.contains('drawer') && !el.contains(a) ? a : null;", $js);
        self::assertStringContainsString('} else if (linkOpener && !d.contains(linkOpener)) {', $js);
    }

    /**
     * The lists' Check & match fold on a phone (docs/decisions.md CM1; Codex's review of 300657f): as a card, an open fold takes the
     * card's whole width (its name cell spans the row, the status chip goes under it), the comparison puts each fact's name on its own
     * line above the two values, and its chips are as narrow as their words, so both products' values keep their room at 320 px.
     */
    public function testTheCheckFoldTakesTheWholeCardOnAPhone(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, preg_match('/@container \(max-width: 640px\) \{\s*\/\* As a card: the fold.*?\n\}/s', $css, $m), 'the card rules of the fold');
        $card = $m[0];
        self::assertStringContainsString('table.stack tr:has(details.check-fold[open]) > .c-head { grid-column: 1 / -1; }', $card);
        self::assertStringContainsString('table.stack tr:has(details.check-fold[open]) > .c-status { grid-row: auto; }', $card);
        self::assertStringContainsString('.lc .lc-row { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }', $card);
        self::assertStringContainsString('.lc .lc-row > .lc-k { grid-column: 1 / -1; }', $card);
        self::assertStringContainsString('.lc .chip { min-width: 0; }', $css);
    }

    /**
     * Simple matching's box (docs/decisions.md SM4; Codex's review, MEDIUM 3 and LOW 4): one letter waits for the next, but one digit is
     * an ID and is asked at once; the line under the box wraps on a phone (only a matched product's short ID and notes keep to one line).
     */
    public function testSimpleMatchingsBoxAsksAOneDigitIdAndItsLineWraps(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $view = (string) file_get_contents(\CW\Ui\View::defaultDir() . '/simple_match.php');
        self::assertStringContainsString("if (v.length === 1 && !/^[0-9]$/.test(v)) {", $js);
        // Codex's second review, MEDIUM: a choice made while a search is on its way stays (that search's answer is not drawn).
        self::assertStringContainsString("turn++; // a search still on its way is not drawn: the choice stays", $js);
        // Codex's third review, HIGH: so does an ID typed whole that is one of the list's products: no search is started for it, and none
        // on its way can put a newer version or suggestion in its place (the choice is as the list showed it).
        self::assertStringContainsString("var chosen = pick();\n      if (chosen) {", $js);
        self::assertStringNotContainsString('if (chosen && chosen.value === input.value) {', $js);
        // Codex's fourth review, HIGH: when the words change, no answer asked for before them is drawn; and a choice made from an answer
        // stops the search waiting to start, so nothing can choose over it.
        self::assertStringContainsString("input.addEventListener('input', function () {\n      window.clearTimeout(timer);\n      // The words changed: no answer "
            . "asked for before them is drawn (it is about other words, and could choose over this one).\n      turn++;", $js);
        self::assertStringContainsString("if (pick()) {\n            window.clearTimeout(timer);", $js);
        // Codex's fifth review: the words a refusal kept in the box are looked for when the box is used again (no choice behind them).
        self::assertStringContainsString("input.addEventListener('focus', function () {\n      if (lid.value === '') {\n        load(input.value.trim());", $js);
        self::assertStringContainsString('<p class="sm-msg muted" data-sm-note', $view, 'the line app.js writes is its own class');
        self::assertSame(1, preg_match('/^\.sm-add \.sm-msg \{[^}]*white-space: normal/m', $css));
        self::assertSame(1, preg_match('/\/\* ==== simple-matching .*?\/\* ==== end simple-matching/s', $css, $block));
        preg_match_all('/^([^{}\n]+)\{[^}]*white-space: nowrap/m', $block[0], $m);
        self::assertNotSame([], $m[1]);
        foreach ($m[1] as $selector) {
            foreach (explode(',', $selector) as $one) {
                self::assertMatchesRegularExpression('/span\.(sm-id|sm-site|sm-note|sm-wait)\s*$/', trim($one), 'one line only for a short span');
            }
        }
    }

    /**
     * Simple matching's list (docs/decisions.md SM11; the owner, 26 Oct 2026: the browser's dropdown cut long names, "I want to still
     * see the full name"): the box is a combobox whose list app.js draws itself (no <datalist>), at the page's top level (no table
     * or card cuts it), two lines a choice that wrap, wider than the box where there is room, opening to the left near the right
     * edge of the screen and never past it, with its own scroll; Up, Down, Enter (which sends nothing while the list is open) and
     * Escape; a press on the list keeps the focus in the box, and a choice is an input event, as a datalist's was, so the race fixes
     * of SM4 follow it.
     */
    public function testSimpleMatchingsListIsThePagesOwnOnTwoLinesAndOpensToTheLeft(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $view = (string) file_get_contents(\CW\Ui\View::defaultDir() . '/simple_match.php');
        $fragment = (string) file_get_contents(\CW\Ui\View::defaultDir() . '/simple_match_options.php');
        foreach (['simple_match' => $view, 'simple_match_options' => $fragment] as $name => $src) {
            $markup = (string) preg_replace('/<\?php.*?\?>/s', '', $src); // (the templates' comments name what was there before)
            self::assertStringNotContainsString('<datalist', $markup, "{$name}: no native popup");
            self::assertStringNotContainsString(' list="', $markup, $name);
        }
        self::assertStringContainsString('role="listbox"', $view);
        self::assertStringNotContainsString("getAttribute('list')", $js);
        self::assertStringContainsString("var list = form.querySelector('ul[data-sm-list]');", $js);
        self::assertStringContainsString('document.body.appendChild(list);', $js, 'the list sits at the page\'s top level');
        foreach (["input.setAttribute('role', 'combobox');", "input.setAttribute('aria-controls', list.id);", "input.setAttribute('aria-expanded', 'true');",
            "input.setAttribute('aria-activedescendant', li.id);", "li.setAttribute('role', 'option');"] as $aria) {
            self::assertStringContainsString($aria, $js);
        }
        // Where it opens: from the box's left edge, wider than the box where there is room, to the left near the right edge of the
        // screen, never past it.
        self::assertStringContainsString('var width = Math.min(Math.max(36 * rem, r.width), vw - 2 * edge);', $js);
        self::assertStringContainsString('left = r.right - width; // near the right edge of the screen: it opens to the left', $js);
        self::assertStringContainsString('left = Math.max(edge, Math.min(left, vw - edge - width));', $js);
        // A box out of sight shuts its list: scrolled away up, down or sideways, or clipped by a scrolling box around it (the table's
        // own sideways scroll: the Codex review of 6af3c87, LOW).
        self::assertStringContainsString('r.bottom < 0 || r.top > vh || r.right < 0 || r.left > vw || clipped(r)', $js);
        self::assertStringContainsString("/(auto|scroll|hidden|clip)/.test(st.overflowX + ' ' + st.overflowY)", $js);
        // The keys, and the one tap.
        foreach (["ev.key === 'ArrowDown'", "ev.key === 'ArrowUp'", "ev.key === 'Escape'"] as $key) {
            self::assertStringContainsString($key, $js);
        }
        self::assertStringContainsString('ev.preventDefault(); // the list is open: Enter chooses, and sends nothing', $js);
        self::assertStringContainsString("list.addEventListener('mousedown', function (ev) {\n      ev.preventDefault();", $js, 'a press keeps the focus in the box');
        self::assertStringContainsString("input.dispatchEvent(new window.Event('input', { bubbles: true }));", $js, 'a choice is an input event, as a datalist\'s');
        // Each choice's two lines are built as text from the fragment's (nothing of its markup is kept).
        self::assertStringContainsString("span.textContent = part ? part.textContent.trim() : '';", $js);
        // The CSS: fixed, above the table, its own scroll; the lines wrap; 44 px to tap.
        self::assertSame(1, preg_match('/^\.sm-list \{[^}]*\}/m', $css, $list));
        foreach (['position: fixed', 'z-index: 35', 'overflow-y: auto', 'max-height: 24rem'] as $rule) {
            self::assertStringContainsString($rule, $list[0]);
        }
        self::assertSame(1, preg_match('/^\.sm-list > li \{[^}]*min-height: 44px[^}]*cursor: pointer/m', $css));
        self::assertSame(1, preg_match('/^\.sm-list \.sm-opt-name \{[^}]*overflow-wrap: anywhere/m', $css));
        self::assertSame(0, preg_match('/^\.sm-list[^{]*\{[^}]*(nowrap|text-overflow|ellipsis)/m', $css), 'a long name is never cut');
    }

    /**
     * PO on one page (docs/decisions.md PX6, PX7; the brief: reuse SM11's dropdown, never a second, different one): SM11's list is one
     * engine, combo(), that Simple matching's cells, the order's supplier box and its product box all go through: the list at the page's
     * top level, placed and moved the same way, the same keys and taps, one list open at a time. The supplier's select becomes a box whose
     * list is its options; the product's box asks the products route (the one fetch); each list ends with "+ Add new …", which opens that
     * form in the page (Enter in it sends that form), or with the line naming who to ask, which is not a choice.
     */
    public function testOneDropdownForTheMatchingCellsTheSupplierAndTheProduct(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, preg_match_all('/var combo = function \(input, list, cfg\) \{/', $js), 'one engine');
        self::assertSame(8, substr_count($js, ' = combo('), 'Simple matching\'s cells, the supplier, the product, Lines to place\'s item (LQ4), a quick adjustment\'s line (AG4), a grid line\'s item box (KG22), a delivery\'s scan box (GW3) and a count sheet\'s product box (CP1)');
        foreach (['document.body.appendChild(list);', "input.setAttribute('role', 'combobox');", "input.setAttribute('aria-activedescendant', li.id);",
            'var width = Math.min(Math.max(36 * rem, r.width), vw - 2 * edge);', "list.addEventListener('mousedown', function (ev) {"] as $once) {
            self::assertSame(1, substr_count($js, $once), "in the engine only: {$once}");
        }
        // The supplier: the select becomes a box, its options the list, "+ Add new supplier" (or the line naming who to ask) last.
        self::assertStringContainsString("each(document.querySelectorAll('select[data-po-supplier]'), function (select) {", $js);
        self::assertStringContainsString('select.hidden = true;', $js);
        // The product: the products route's fragment (the one fetch), a choice's hidden fields, "+ Add new item" last.
        self::assertStringContainsString("base.indexOf('/ui/purchasing/orders/products?') !== 0", $js);
        self::assertStringContainsString("fragment(base + key, '[data-po-fragment]')", $js);
        // The last line: "+ Add new …" opens its form in the page (the fold's own header hidden); Enter in that form sends it, not Add.
        self::assertStringContainsString("li.setAttribute('data-add', '1');", $js);
        self::assertStringContainsString('panel.open = true;', $js);
        self::assertStringContainsString("each(document.querySelectorAll('details[data-po-panel]'), function (panel) {", $js);
        self::assertStringContainsString("li.setAttribute('aria-disabled', 'true');", $js, 'the line naming who to ask is not a choice');
        // The search box over the old supplier list is gone with it.
        self::assertStringNotContainsString('data-filter-select', $js);
        self::assertSame(1, preg_match('/^\.sm-list > li\.sm-add \{/m', $css));
        self::assertSame(1, preg_match('/^\.sm-list > li\.sm-ask \{[^}]*cursor: default/m', $css));
    }

    /**
     * The Codex review of bd26fc3 (findings 1, 2, 5; the browser checks: runs/poone_js_harness/): the product box keeps the choice it made
     * itself (two packs of one product used to share their words, and the last one won), and words that name several choices name none,
     * in Simple matching's cells too; new words leave no choice marked (Enter brought the old one back) and hide the choices shown for other
     * words; the choice the page drew after a refusal is the box's own again.
     */
    public function testTheBoxesKeepTheChoiceMadeAndNeverAStaleOne(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        self::assertStringContainsString("if (chosen && list.contains(chosen) && chosen.getAttribute('data-label') === input.value) {", $js, 'finding 1: the choice itself');
        self::assertStringContainsString('found = same.length === 1 ? same[0] : null; // the words name one choice only', $js, 'finding 1: the product box');
        self::assertStringContainsString('var found = byLabel.length === 1 ? byLabel[0] : null; // the words name one choice only', $js, 'finding 1: Simple matching');
        self::assertStringNotContainsString("if (o.getAttribute('data-label') === input.value) { found = o; }", $js, 'no last-one-wins');
        self::assertStringContainsString("input.addEventListener('input', function () {\n      mark(-1); // the words changed: no choice stays marked, so Enter cannot bring an old one back", $js,
            'finding 2: in the engine, for every box');
        self::assertStringContainsString('draw([]); // the words changed: the choices on show were for other words', $js, 'finding 2: the product box');
        self::assertStringContainsString("draw(list.querySelectorAll('li[data-label]')); // the choice the page drew (kept after a refusal) is drawn as any other", $js,
            'finding 5');
    }

    /**
     * Lines to place as a board (docs/decisions.md LQ2-LQ4), driven in node outside the repo (runs/opfinal_js_harness/run_lq.js): the item box is
     * the site's one dropdown on the row's `item` box, asking only its own route; a choice sends its CW code and shows the green chip; Place
     * with words that are no choice is stopped before "send once"; the status cell is filled solid and the board has its coloured edge.
     */
    public function testLinesToPlaceUseTheOneDropdownAndTheBoardLook(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        self::assertStringContainsString("each(document.querySelectorAll('input[data-lq-pick]'), function (input) {", $js);
        self::assertStringContainsString("base.indexOf('/ui/queues/suspense/items?') !== 0", $js, 'a path of this site\'s own route, nothing else');
        self::assertStringContainsString("fragment(base + 'q=' + encodeURIComponent(q), '[data-lq-fragment]')", $js);
        self::assertStringContainsString("var c = combo(input, list, {\n      options: options,\n      choose: function (li) {\n        if (li.getAttribute('data-add') === '1') {\n          var href = input.getAttribute('data-add-href') || '';", $js);
        self::assertStringContainsString("        input.value = li.getAttribute('data-code') || '';", $js, 'a choice sends its CW code, as typing it does');
        self::assertStringContainsString("if (ev.target !== form || input.hidden || v === '' || /^cw-?[0-9]{1,10}$/i.test(v)) {", $js);
        // Enter chooses only the item a usable barcode or a CW number names exactly (the Codex review of 7fa7fd3, finding 5; LQ9).
        self::assertStringContainsString("if (enter && found.length === 1 && node.getAttribute('data-exact') === '1') {", $js);
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        // The board is the shared one (pi-design, RD8): the group with its dot, the plain card, the status a pill in its cell.
        $tpl = (string) file_get_contents(\CW\Ui\View::defaultDir() . '/queue_suspense.php');
        foreach (['grp-block doc-group', 'table-wrap doc-board', 'c-status doc-st', 'class="grp-toggle"'] as $shared) {
            self::assertStringContainsString($shared, $tpl, $shared);
        }
        self::assertSame(0, preg_match('/^\.doc-board \{[^}]*border-left/m', $css), 'no coloured edge (RD8)');
        self::assertStringContainsString('<span class="chip"><?= $e($r[\'st_word\']) ?></span>', $tpl, 'the status a pill in its cell');
        self::assertSame(0, preg_match('/td\.doc-st \{[^}]*background: var\(--t-fill/', $css), 'no filled status cell, not even on hover');
        self::assertStringNotContainsString('.lq-board', $css, 'no second copy of the board');
        self::assertSame(1, preg_match('/^\.lq-picked \{[^}]*background: var\(--sf-green\); color: var\(--sf-green-ink\)/m', $css), 'the green chip');
    }

    /**
     * "Final uses what is on the screen" (docs/decisions.md OV5, OV6), driven in node outside the repo (runs/opfinal_js_harness/): a send
     * stopped by the "not saved" question keeps its own form marked unsaved (a stock record's lines form both guards its edits and leaves
     * the page); the question looks at the other forms only; "send once" disables the buttons that name their form from outside it (the
     * count sheet's "Before you make it final").
     */
    public function testTheFinalButtonsSendOnceAndAStoppedSendKeepsItsEdits(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        self::assertStringContainsString("      window.setTimeout(function () {\n        if (!ev.defaultPrevented) {\n          form.removeAttribute('data-dirty');", $js);
        self::assertStringNotContainsString("form.addEventListener('submit', function () { form.removeAttribute('data-dirty'); });", $js);
        self::assertStringContainsString("        if (f !== form && dirty === null) {", $js);
        self::assertStringContainsString("var buttons = Array.prototype.filter.call(form.elements, function (el) {\n        return el.tagName === 'BUTTON' && el.getAttribute('type') === 'submit';", $js);
    }

    /**
     * The order page in a real Chrome (the coordinator, on 0917562): a closed "+ Add new" form drew an empty card (its header hidden by the
     * script, its card border and padding kept), and an open one pushed the header's other fields to the bottom of their row. With the script a
     * closed form takes no room at all (without it, its header shows and opens it); the header's fields keep to the top of their row.
     */
    public function testAClosedAddNewFormTakesNoRoomAndTheHeaderKeepsToTheTop(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, preg_match('/^html\.js form\.po-editor details\.po-add:not\(\[open\]\) \{[^}]*display: none/m', $css), 'with the script: no empty card');
        self::assertSame(0, preg_match('/^form\.po-editor details\.po-add:not\(\[open\]\) \{[^}]*display: none/m', $css), 'without it the header still shows');
        self::assertSame(1, preg_match('/^form\.po-editor fieldset\.po-header \{[^}]*align-items: flex-start/m', $css), 'the header\'s fields at the top');
        // "Cancel draft" is a small button, not a card: the page's generic <details> border and padding are taken off it (seen in a
        // real Chrome on staging, 26 Oct 2026: a wide empty outline around the button).
        self::assertSame(1, preg_match('/^section\.po-summary details\.po-cancel \{[^}]*border: 0;[^}]*padding: 0;[^}]*background: none/m', $css), 'no outline around Cancel draft');
    }

    /**
     * The supplier invoice on one page (docs/decisions.md PV; the brief: reuse the shared combo() and the order page's inline add-new forms,
     * never a second dropdown): its supplier box and item box ARE the order page's (no new combo() call), the item box asks the invoice's own
     * route for the same fragment (the one fetch, still only this site's own routes), "From" keeps the chosen supplier's deliveries and
     * orders, the due date follows the supplier's terms until the person types one. The layout pieces are plain shared classes: the header
     * grid (two columns, one on a phone), the lines, the totals on the right, the bar that stays at the bottom, the clean list whose row
     * opens the document, the document's action bar.
     */
    public function testTheInvoicePageUsesTheOrdersDropdownsAndTheSharedLayout(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        // No new dropdown for the invoice: its supplier and item boxes are the order page's. The fourth combo() call is Lines to place's item
        // box (docs/decisions.md LQ4) and the fifth a quick adjustment's line (AG4), on the same engine (testOneDropdownForTheMatchingCellsTheSupplierAndTheProduct counts them).
        self::assertSame(8, substr_count($js, ' = combo('), 'no new dropdown: the supplier and the item boxes are the order page\'s (and a grid line\'s item box, KG22; a delivery\'s scan box, GW3; a count sheet\'s product box, CP1)');
        self::assertStringContainsString("var ALSO = { '[data-po-fragment]': '/ui/purchasing/invoices/products?', '[data-aj-fragment]': '/ui/stock/counts/', '[data-fetch-fragment]': '/ui/purchasing/invoices/fetch?' };", $js,
            'the same fragment from the invoice\'s own route; the adjustment screen\'s product box from a count sheet\'s (docs/decisions.md CP2); Fetch items\' list for an invoice (RF10)');
        self::assertStringContainsString("if (!form || !/^\\/ui\\/stock\\/counts\\/[1-9][0-9]{0,17}\\/products\\?$/.test(base) || !window.fetch || !window.DOMParser) {", $js,
            'the count sheet\'s box asks only its own route');
        self::assertStringContainsString("if (path && url.indexOf(path) !== 0 && ALSO[marker] && url.indexOf(ALSO[marker]) === 0) {", $js);
        self::assertStringContainsString("(base.indexOf('/ui/purchasing/orders/products?') !== 0 && base.indexOf('/ui/purchasing/invoices/products?') !== 0)", $js);
        self::assertStringContainsString("each(document.querySelectorAll('select[data-pi-from]'), function (from) {", $js);
        self::assertStringContainsString("each(document.querySelectorAll('input[data-pi-due]'), function (due) {", $js);
        self::assertSame(3, preg_match_all('/\bfetch\s*\(/', $js), 'still the fragments\' one fetch (and the poll of who is here on a draft order, LV21; the staff chat\'s one, CW-1271)');
        // The Codex review of 6418b15, finding 4 (driven in node: runs/pione_js_harness/): the due date is filled only while the box is empty
        // or holds the date the page filled; a date typed, or the box cleared by the person, is theirs; due_shown follows what it shows.
        self::assertStringContainsString("if (typed || days === null || !m || (due.value !== '' && due.value !== auto)) {", $js);
        self::assertStringContainsString("due.addEventListener('input', function () { typed = true; });", $js);
        self::assertStringContainsString('shown.value = due.value;', $js);
        foreach (['/^\.doc-grid \{[^}]*display: grid;[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/m' => 'the header in two columns',
            '/^@media \(max-width: 639\.98px\) \{ \.doc-grid \{ grid-template-columns: minmax\(0, 1fr\); \} \}/m' => 'one column on a phone',
            '/^\.doc-bar \{[^}]*position: sticky;[^}]*bottom: 0/m' => 'the bar stays visible',
            '/^\.doc-totals \{[^}]*margin-left: auto/m' => 'the totals on the right',
            '/^table\.doc-list a\.row-link::after \{[^}]*position: absolute;[^}]*inset: 0/m' => 'a row opens its document',
            '/^\.doc-actions \{[^}]*display: flex/m' => 'the document\'s actions in one bar'] as $rule => $why) {
            self::assertSame(1, preg_match($rule, $css), $why);
        }
    }

    /**
     * The approved design (the owner's "yes" to the design canvas, 29 Oct 2026: "monday.com design style and color follow"), as plain shared
     * classes with CW's tokens: a list is a board (a group's coloured heading, a white card with a 6 px edge in the group's colour, the
     * status cell filled with its colour and centred white words, "+ New" at the end of the draft group), the saved document's status a solid
     * block with 8 px corners, one action bar with More, the order's progress strip, the invoice's differences panel with its tinted cells,
     * a soft button, the dashed drop area, a due date passed in red; on a phone the lines are cards with Qty, Price and Amount side by side and
     * the bar's two buttons are equal.
     */
    public function testTheBoardsAndTheDocumentsFollowTheApprovedDesign(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        foreach (['/^\.doc-board \{ border-radius: var\(--r-12\); \}/m' => 'the plain card, 12 px corners, no coloured edge (RD8)',
            '/^td\.doc-st \{ color: var\(--t-ink, var\(--sf-grey-ink\)\);/m' => 'the status cell holds the pill (its words the tone\'s ink)',
            '/^\.grp-title::before \{[^}]*width: 10px; height: 10px; border-radius: var\(--r-pill\); background: var\(--t-fill/m' => 'the group\'s dot',
            '/^\.doc-group > \.grp-title \{ color: var\(--ink\);/m' => 'the group\'s name in ink',
            '/^\.chip \{[^}]*border-radius: var\(--r-pill\)/m' => 'the pill\'s corners (RD8: every chip)',
            '/^\.chip\.lg, \.ph-title h1 \.chip, \.ph-meta \.chip \{ padding: 4px 12px;/m' => 'the pill beside a record\'s title',
            '/^details\.more \{/m' => 'More (DS4: the one More)', '/^\.doc-progress \{/m' => 'the progress strip',
            '/^\.doc-diff \{[^}]*border-left: 6px solid var\(--st-amber\)/m' => 'the differences panel',
            '/^\.doc-diff td\.diff \{[^}]*background: var\(--sf-amber\)/m' => 'a cell that differs',
            '/^\.btn\.soft \{/m' => 'the soft button', '/^\.doc-drop \{[^}]*dashed/m' => 'the drop area',
            '/^td\.late \{[^}]*color: var\(--st-red\)/m' => 'a due date passed',
            '/table\.stack\.doc-lines tr \{[^}]*grid-template-columns: repeat\(3, minmax\(0, 1fr\)\)/' => 'phone: Qty, Price, Amount side by side',
            '/\.doc-bar > button \{ flex: 1 1 0;/' => 'phone: the two buttons equal',
            // The Codex review of 9ce3515, M3 (PV26): on a phone More's menu is in the flow under its button (with or without the script),
            // never placed against the page.
            '/@media \(max-width: 639\.98px\) \{ details\.more \{[^}]*\} \.more-menu \{[^}]*position: static/' => 'phone: More opens under its button',
            // The coordinator's Chrome check of 8f6fbb7 (PV27, PV29): the totals' words have room; the action bar in the header, and on a
            // phone under the title, from the left; the new page's head one column and the "+ Add line" row's cells one under another.
            '/^\.doc-totals \{[^}]*max-width: 28rem/m' => 'the totals box wide enough',
            '/^\.doc-totals dl \{ grid-template-columns: minmax\(12rem, 1fr\) auto;/m' => 'the totals\' words have room',
            '/^\.ph-actions > \.doc-actions \{[^}]*margin: 0/m' => 'the bar in the header',
            '/@media \(max-width: 639\.98px\) \{ \.ph-actions \{[^}]*flex: 1 1 100%[^}]*\} \.ph-actions > \.doc-actions \{[^}]*justify-content: flex-start/' => 'phone: the bar under the title',
            '/@media \(max-width: 639\.98px\) \{ form\.po-editor fieldset\.doc-grid \{ grid-template-columns: minmax\(0, 1fr\);/' => 'phone: the head one column',
            '/^table\.pi-lines tr\.po-add-row > td \{/m' => 'the add row in its columns',
            '/table\.stack\.doc-lines tr\.grp-add > td \{ grid-column: 1 \/ -1; \}/' => 'phone: the add row\'s cells one under another'] as $rule => $why) {
            self::assertSame(1, preg_match($rule, $css), $why);
        }
        self::assertStringContainsString("hint.textContent = (hint.getAttribute('data-words') || '').replace('%s', String(days));", $js, 'the due date says where it comes from');
        // The Codex review of 8f6fbb7, M2 (PV32): a due date the person cleared, kept through a refused button (due_shown), stays theirs.
        self::assertStringContainsString("var typed = !!(shown && shown.value !== '' && due.value === '');", $js, 'a cleared due date stays cleared after a refusal');
        // The pieces drawn inside the action bar, its More menu and the paper close what they open (a stray </div> once closed the bar early
        // and pushed the next step out of it).
        foreach (['po_action', 'si_action', 'doc_party', 'doc_totals', 'doc_bar'] as $name) {
            $src = (string) file_get_contents(\CW\Ui\View::defaultDir() . '/' . $name . '.php');
            foreach (['div', 'details', 'form', 'section', 'table', 'p'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $src), substr_count($src, '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
    }

    /**
     * Stock counts, one way in and one way out (the owner's approved design of 29 Oct 2026, CT_Board / CT_Sheet / CT_Final / CT_Phone;
     * docs/decisions.md CV1-CV12): the shared board, status cell and bottom bar, with only what counting adds: More opens upwards from a
     * bar at the bottom of the screen, the big number box, on a phone the line to count now as one big card (a 64 px box) first and the
     * others as small cards; a group that starts folded is folded by the script only (without it every group is open); "N ticked" is the
     * script's; the "Saved" mark is found in the line's row, wherever its cell is. The count pages close every tag they open.
     */
    public function testTheCountPagesFollowTheApprovedDesign(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        foreach (['/^\.doc-bar details\.more > \.more-menu \{[^}]*top: auto;[^}]*bottom: calc\(100% \+ 6px\)/m' => 'More opens upwards from the bottom bar',
            '/^\.doc-bar details\.more > \.more-menu \{[^}]*max-height:[^}]*overflow-y: auto/m' => 'a tall step scrolls inside the menu',
            '/^table\.count-sheet input\.count-box \{[^}]*font-size: 18px/m' => 'the big number box',
            '/^\.count-scan input\[type="search"\] \{[^}]*min-height: 48px[^}]*font-size: 16px/m' => 'the big scan box',
            '/^table\.count-sheet tr\.now > \* \{[^}]*background: var\(--accent-soft\)/m' => 'the line to count now',
            '/table\.stack\.count-sheet tr\.now \{[^}]*order: -1;[^}]*border: 2px solid var\(--accent\)/' => 'phone: the line to count now first, one big card',
            '/table\.stack\.count-sheet tr\.now input\.count-box \{[^}]*min-height: 64px[^}]*font-size: 28px/' => 'phone: the 64 px box',
            '/^button\.save-next \{ display: none; \}/m' => 'Save and next item: the phone\'s',
            '/table\.stack\.count-sheet tr\.now button\.save-next \{[^}]*display: flex;[^}]*width: 100%/' => 'phone: Save and next item across the card',
            '/form\.count-lines > button\.po-default/' => 'the hidden first button: Enter saves'] as $rule => $why) {
            self::assertSame(1, preg_match($rule, $css), $why);
        }
        self::assertStringContainsString("each(document.querySelectorAll('button.grp-toggle[data-folded]'), function (b) { b.click(); });", $js,
            'a group drawn to start folded is folded by the script (the toggle\'s own code), never by the page');
        self::assertStringContainsString("each(document.querySelectorAll('[data-ticked]'), function (out) {", $js);
        self::assertStringContainsString("var row = input.closest ? input.closest('tr') : null;", $js, 'the Saved mark of the box\'s row');
        // CV14: a link that leaves the page while a form holds typed values goes nowhere the first time and says why in the page (a red
        // note at the bottom, role="alert": never a browser dialog, GV11); the same link again goes on, as a leaving form's second press.
        // Registered on window, so a component's own handler (a dropdown's link) has had its say first. A link to a part of the page, a
        // download, a new tab, a modified click and "Leave without saving" never stop. The current tab of the page shown is no link (CV13).
        self::assertStringContainsString("window.addEventListener('click', function (ev) {", $js);
        self::assertStringContainsString("if (!a || a.hasAttribute('download') || a.hasAttribute('data-leave') || (a.getAttribute('target') || '_self') !== '_self') {", $js);
        self::assertStringContainsString("var dirty = document.querySelector('form[data-unsaved][data-dirty]');", $js);
        self::assertStringContainsString("if (!dirty || a.getAttribute('data-go') === '1') {", $js);
        self::assertStringContainsString("leaveNote.className = 'toast error';", $js);
        self::assertStringContainsString("leaveNote.textContent = document.body.getAttribute('data-unsaved-link') ||", $js);
        self::assertMatchesRegularExpression('/^\.tab\[aria-current\]:not\(\[href\]\) \{[^}]*cursor: default/m', $css, 'the current tab is nothing to click');
        foreach (['stock_counts', 'stock_count', 'stock_count_before'] as $name) {
            $src = (string) file_get_contents(\CW\Ui\View::defaultDir() . '/' . $name . '.php');
            foreach (['div', 'details', 'form', 'section', 'table', 'p'] as $tag) {
                self::assertSame(preg_match_all('/<' . $tag . '\b/', $src), substr_count($src, '</' . $tag . '>'), "{$name}: every <{$tag}> closed");
            }
        }
    }

    /**
     * Goods in on one page (the owner's approved design of 29 Oct 2026, GI_List / Main / GI_Phone; docs/decisions.md GV): the board's purple
     * checked bar, the delivery's details in three columns (one on a phone), the big scan box, the problem panel that opens on its row with
     * the script (.open) and without it (:target), and on a phone the lines as cards with their check's colour on a 6 px left edge, 48 px
     * "All fine" and "Problem", the problem fields two a row. The script's hooks are the page's data- attributes (it only fills the form).
     */
    public function testTheGoodsInPagesFollowTheApprovedDesign(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        foreach (['/^\.doc-meter progress\.review::-webkit-progress-value \{[^}]*var\(--st-purple\)/m' => 'the board\'s checked bar in purple',
            '/^\.gi-details \{[^}]*grid-template-columns: repeat\(3, minmax\(0, 1fr\)\)/m' => 'the details: three columns',
            '/@media \(max-width: 639\.98px\) \{ \.gi-details \{ grid-template-columns: minmax\(0, 1fr\);/' => 'phone: one column',
            '/^\.gi-scan input\[type="search"\] \{[^}]*min-height: 48px/m' => 'the big scan box',
            '/^tr\.gi-panel \{ display: none; \}/m' => 'the problem panel is closed until asked',
            '/^tr\.gi-panel:target, tr\.gi-panel\.open \{ display: table-row; \}/m' => 'Problem opens it without the script (:target) and with it (.open)',
            '/table\.stack\.gi-lines tr\.gi-row \{[^}]*border-left: 6px solid var\(--t-fill/' => 'phone: a card with its check\'s colour on the left edge',
            '/table\.stack\.gi-lines \.gi-acts \.btn \{[^}]*min-height: 48px/' => 'phone: big All fine and Problem',
            '/table\.stack\.gi-lines \.gi-mini \{[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/' => 'phone: the problem fields two a row',
            '/table\.stack\.gi-lines tr\.gi-panel:target, table\.stack\.gi-lines tr\.gi-panel\.open \{ display: grid; \}/' => 'phone: the open panel a card',
            // The coordinator's phone check of 349dc13 (GV23-GV25); since the redesign (RD8) the cell holds the pill and has no fill of its own.
            '/table\.stack\.doc-lines\.gi-lines tr\.gi-row > td\.gi-check \{[^}]*grid-column: 2; grid-row: 1; justify-self: end;[^}]*padding: 0;/'
                => 'phone: the check\'s pill at the top right',
            '/table\.stack\.gi-lines tr\.gi-row > td\.gi-check::before \{ content: none; \}/' => 'phone: the chip without the column\'s name',
            // The duty stamp is in the line's answers (RD-B5, the approved GoodsReceived.dc.html): its name and its value visible on a phone.
            '/table\.stack\.gi-lines \.gi-acts > \.gi-duty \.gi-duty-name \{ color: var\(--ink-muted\); \}/' => 'phone: the duty stamp\'s label visible',
            '/table\.stack\.gi-lines \.gi-acts > \.gi-duty select \{[^}]*background-color: var\(--card\);[^}]*color: var\(--ink\);/' => 'phone: the duty stamp\'s value visible',
            '/^table\.gi-lines \.gi-duty \{[^}]*background: var\(--t-soft, var\(--sf-grey\)\);[^}]*color: var\(--t-ink, var\(--sf-grey-ink\)\);/m' => 'the duty stamp a small pill of its answer\'s colour',
            '/table\.stack\.gi-lines \.gi-acts \{[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/' => 'phone: All fine and Problem side by side',
            '/^\.crumbs \.gi-leave \{ display: none; \}/m' => 'Leave without saving in the head: a phone\'s only',
            '/@media \(max-width: 699\.98px\) \{ \.gi-form \.doc-bar > a\[data-leave\] \{ display: none; \} \.crumbs \.gi-leave \{ display: inline-flex; \} \}/'
                => 'phone: the bar without its Leave row (two rows at most)',
            '/\.gi-form \.doc-bar > \.doc-bar-note \{ font: 400 12px\/16px var\(--font\); \}/' => 'phone: what is left in small words over the buttons'] as $rule => $why) {
            self::assertSame(1, preg_match($rule, $css), $why);
        }
        self::assertSame(0, preg_match('/\.flow \{/', $css), 'no buying flow strip on any page, at any width (DC5)');
        // Wired by giWire(root): at load and again after a save without reload put the server's answer in place (docs/decisions.md GW7).
        foreach (["root.querySelectorAll('button[data-gi-fine]')", "root.querySelectorAll('a[data-gi-panel]')", "document.getElementById('gi-scan')",
            "document.querySelector('[data-gi-left]')", 'var giWire = function (root) {'] as $hook) {
            self::assertStringContainsString($hook, $js, $hook);
        }
        // Goods received as a standard grid (GW1-GW10): KG's look on the delivery's lines, the keys through the one layer (kb.grid), the
        // scan box's choices from its own route, the new lines in one field, Ctrl+S the page's Save (never "Book in").
        $from = (int) strpos($js, 'var giGrid = function (form) {');
        self::assertGreaterThan(0, $from, 'the delivery\'s grid');
        $gi = substr($js, $from, (int) strpos($js, 'var giSwap = function (form, part) {') - $from);
        foreach (["fragment(base + 'q=' + encodeURIComponent(q), '[data-gi-fragment]')", 'kb.grid = {', "form.querySelector('input[data-kg-field]')", 'JSON.stringify(out)',
            "form.querySelector('button[name=\"action\"][value=\"save\"]')", "fragment(form.getAttribute('action') || '', '[data-kg-editor]', data)",
            "flag.name = 'line_' + no + '_packs';"] as $hook) {
            self::assertStringContainsString($hook, $gi, $hook);
        }
        self::assertStringNotContainsString('value="post"', $gi, 'nothing of the grid presses "Book in"');
        self::assertSame(1, preg_match('/^\[data-gi-none\] \{ display: none; \}/m', $css), 'a keyer\'s empty delivery: the table waits for its first line');
        self::assertSame(1, preg_match('/^table\.gi-lines tr\.gi-panel input\[data-kg-cell\] \{ background-color: var\(--card\); \}/m', $css), 'the panel\'s boxes white');
        // The page's own pieces close what they open (the bar, the panel row, More).
        $src = (string) file_get_contents(\CW\Ui\View::defaultDir() . '/receipt_edit.php');
        foreach (['div', 'details', 'form', 'section', 'table', 'tr', 'fieldset', 'p'] as $tag) {
            self::assertSame(preg_match_all('/<' . $tag . '\b/', $src), substr_count($src, '</' . $tag . '>'), "receipt_edit: every <{$tag}> closed");
        }
    }

    /**
     * The script never opens a browser dialog (the coordinator's Chrome check of d18e699, 29 Oct 2026; docs/decisions.md GV11): a native
     * alert froze the tab until someone pressed OK. What it has to say is said in the page, next to what it is about, in a role="alert"
     * line: "All fine" without the duty stamp answer (in the line's row), a file too big (under its field), a photo still being made
     * smaller and changes not saved yet when another form leaves the page (in that form: pressing its button again goes on).
     */
    public function testTheScriptNeverOpensABrowserDialog(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $code = (string) preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $js);
        self::assertSame(0, preg_match_all('/\b(alert|confirm|prompt)\s*\(/', $code), 'no alert(, confirm( or prompt(');
        // The Codex review of 5c070f8 (GV19): a send stopped by any listener leaves the buttons as they were; the size of one save counts its
        // fields' parts too, and the number of files is PHP's max_file_uploads.
        self::assertStringContainsString("window.setTimeout(function () {\n        if (ev.defaultPrevented) {\n          return;\n        }\n        each(buttons, function (b) { b.disabled = true; });", $js,
            'sendOnce looks again after every listener ran');
        self::assertStringContainsString("form.getAttribute('data-max-files')", $js);
        self::assertStringContainsString('var giPart = ', $js, 'each part of the request counted');
        self::assertStringContainsString("setAttribute('role', 'alert')", $js, 'the line says it to a screen reader too');
        self::assertSame(1, preg_match('/^\.inline-alert \{[^}]*color: var\(--sf-red-ink\)/m', $css), 'the line\'s look');
        self::assertStringContainsString("form.setAttribute('data-go', '1')", $js, 'unsaved changes: the second press goes on');
        self::assertStringContainsString('data-gi-why', (string) file_get_contents(\CW\Ui\View::defaultDir() . '/receipt_edit.php'), 'the row\'s place for its reason');
        foreach (['RECEIPT' => 'unsaved', 'OP_FINAL' => 'unsaved', 'COUNTS' => 'unsaved_leave'] as $group => $code) {
            $text = \CW\Ui\Words::of($group, $code);
            self::assertDoesNotMatchRegularExpression('/\b(Cancel|OK)\b/', $text, "{$group} {$code}: no dialog's buttons to press");
            self::assertStringContainsString('again', $text, "{$group} {$code}: says the second press goes on");
        }
    }

    /**
     * The owner, 30 Oct 2026: "dont need tab view use sidebar and sub section" (docs/decisions.md DC28): no tab row (HV9's tab row and its More
     * are gone with it); the open section is the mockups' .nav.on and its pages the .sub items (13 px, 26 px in, 8 px corners, muted; the
     * current one the dark accent, semi-bold), a page's segments one more indent; 44 px to tap in the phone's menu.
     */
    public function testTheSidebarHoldsTheSectionsPagesAndNoPageHasATabRow(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $rule = static function (string $selector) use ($css): string {
            self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $m), "the rule {$selector}");
            return $m[1];
        };
        self::assertSame(0, preg_match('/\.tabs-row|\.tabs-more|\.tab-more|\.nav-seg|\.side-label/', $css), 'no tab row, no third level, no "Every day" group');
        // Sidebar.dc.html (RD1): 42 px rows, 10 px corners, the 28 px icon chip in the section's tint (white on the current one), the count a
        // pill in the section's colour; the current section tinted; its pages 34 px, 13 px, a 2 px line on their left, the current one in the
        // section's words on its tint; 264 px wide.
        foreach (['min-height: 42px', 'padding: 0 10px', 'border-radius: var(--r-10)', 'font: 500 14px/20px var(--font)'] as $want) {
            self::assertStringContainsString($want, $rule('.nav-item'), ".nav-item: {$want}");
        }
        self::assertSame(' background: var(--sec-tint); color: var(--ink); font-weight: 600; ', $rule('.nav-item[aria-current]'), 'the current section');
        self::assertStringContainsString('width: 28px; height: 28px; flex: none; border-radius: var(--r-8); background: var(--sec-tint); color: var(--sec);', $rule('.nav-chip'));
        self::assertSame(' background: var(--card); ', $rule('.nav-item[aria-current] .nav-chip'));
        self::assertStringContainsString('border-radius: var(--r-pill); background: var(--sec); color: var(--on-fill);', $rule('.nav-item > .count'));
        self::assertStringContainsString('font: 600 11px/16px var(--font)', $rule('.nav-item > .count'));
        self::assertStringContainsString('margin: 2px 0 8px 22px; padding: 0 0 0 12px; border-left: 2px solid var(--divider);', $rule('.nav-sub'));
        foreach (['min-height: 34px', 'border-radius: var(--r-8)', 'color: var(--ink-muted)', 'font: 500 13px/18px var(--font)'] as $want) {
            self::assertStringContainsString($want, $rule('.nav-sub-item'), ".nav-sub-item: {$want}");
        }
        self::assertSame(' background: var(--sec-tint); color: var(--sec-ink); font-weight: 600; ', $rule('.nav-sub-item[aria-current]'), 'the current page');
        self::assertSame(' height: 1px; margin: 10px 8px; border: 0; background: var(--divider); ', $rule('.nav-gap'));
        foreach (['items' => 'st-blue', 'inventory' => 'st-teal', 'purchases' => 'st-amber', 'sales' => 'st-green', 'approvals' => 'st-purple', 'reports' => 'st-navy'] as $key => $colour) {
            self::assertSame(1, preg_match('/^\.sec-' . $key . ' \{ --sec: var\(--' . $colour . '\);/m', $css), "{$key}: its colour");
        }
        self::assertStringContainsString('--st-teal: #0f7a72; --sf-teal: #e0f3f1;', $css);
        self::assertStringContainsString('--side-w: 264px; --topbar-h: 60px; --tabbar-h: 72px;', $css);
        self::assertStringContainsString('background: var(--st-blue); color: var(--on-fill); font: 600 13px/1 var(--font);', $rule('.avatar'), 'the person\'s circle');
        self::assertStringContainsString('  .nav-sub-item { min-height: 44px; font-size: 14px; }', $css, 'the phone\'s drawer: 44 px');
        // RD10: a list draws no figure tiles (Home and the reports keep theirs: Sections::FIGURES).
        self::assertSame(' display: none; ', $rule('.work.is-list .rp-figs:not(.rp-keep)'), 'a strip with a safety message stays (RD-B7)');
        // RD2: the Show looks like the artboards' 44 px select and opens a list of links.
        self::assertStringContainsString('min-height: 44px; height: 44px;', $rule('.show-select'));
        self::assertStringContainsString('border: 1px solid var(--field); border-radius: var(--r-10);', $rule('.show-select'));
        self::assertStringContainsString('position: absolute; top: calc(100% + 6px);', $rule('.show-list'));
        self::assertSame(' background: var(--accent-soft); color: var(--accent-hover); font-weight: 600; ', $rule('.show-item[aria-current]'));
    }

    /**
     * Wave w10 (docs/decisions.md W10): a board's or report's Show row may hold the days typed (Store orders, Sales by Store): each date box
     * with its word, as tall as the row's selects, and on a phone 44 px high, sharing the row without pushing the page sideways; and on a
     * phone a board's status cell keeps its fill.
     */
    public function testTheShowRowHoldsTheDaysTypedAtEveryWidth(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, preg_match('/^\.toolbar \.tb-state label\.tb-day \{([^}]*)\}/m', $css, $label));
        self::assertStringContainsString('display: inline-flex', $label[1], 'the word beside its box');
        self::assertSame(1, preg_match('/^\.toolbar \.tb-state label\.tb-day input\[type="date"\] \{([^}]*)\}/m', $css, $box));
        self::assertStringContainsString('height: 36px', $box[1], 'as tall as the row\'s selects');
        self::assertSame(1, preg_match('/@media \(max-width: 639\.98px\) \{\s*\.toolbar \.tb-state label\.tb-day \{([^}]*)\}\s*\.toolbar \.tb-state label\.tb-day input\[type="date"\] \{([^}]*)\}/', $css, $phone));
        self::assertStringContainsString('min-width: 0', $phone[1], 'a phone: the row wraps, never wider than the page');
        self::assertStringContainsString('min-height: 44px', $phone[2], 'a phone: 44 px to tap');
        // A board's status cell is no filled block on a phone either (RD8): its pill is the status.
        self::assertStringNotContainsString('table.stack td.doc-st:not(.gi-duty) { background', $css);
    }

    /**
     * The Codex review of a260cba (docs/decisions.md W10.12): on a phone an order's sold units are cards whose status takes its own width
     * (at most half the card) and wraps inside it, the item has the rest. The lines' three equal columns put the status in the last third
     * and kept it on one line, so at 500 px "Returned by the customer" lay over a long item name.
     */
    public function testAnOrdersUnitStatusTakesItsOwnWidthOnAPhone(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertGreaterThan(0, preg_match_all('/^@container \(max-width: 640px\) \{\n((?:  [^\n]*\n)*?)\}$/m', $css, $all));
        $blocks = array_values(array_filter($all[1], static fn (string $b): bool => str_contains($b, '.sales-units')));
        self::assertCount(1, $blocks, 'one phone block for an order\'s units');
        $rule = static function (string $selector) use ($blocks): string {
            self::assertSame(1, preg_match('/^  ' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $blocks[0], $m), "the rule {$selector}");
            return $m[1];
        };
        self::assertStringContainsString('grid-template-columns: minmax(0, 1fr) fit-content(50%)', $rule('table.stack.doc-lines.sales-units tr'),
            'the item the rest, the status its own width up to half the card');
        self::assertStringContainsString('grid-column: 1', $rule('table.stack.doc-lines.sales-units tr > th.c-head'), 'the item in the first column only');
        $status = $rule('table.stack.doc-lines.sales-units tr > td.c-status');
        self::assertStringContainsString('grid-column: 2', $status, 'the status in its own column');
        self::assertStringContainsString('white-space: normal', $status, 'a long status wraps inside its column');
    }

    /**
     * The Codex review of a260cba (docs/decisions.md W10.13): on a phone a filled status cell's own word for its column (Lines to place's
     * "Status") is in the cell's white, not the muted grey of a label on the white card; Goods in's duty cell, a white field there, keeps
     * its grey word.
     */
    public function testAFilledStatusCellsLabelIsInTheCellsWhiteOnAPhone(): void
    {
        // RD8: no filled status cell any more, so its word for its column is muted like every other label on a card; the duty cell keeps its rule.
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertStringNotContainsString('table.stack td.doc-st:not(.gi-duty)[data-label]::before { color: inherit; }', $css);
        self::assertStringContainsString('table.stack.gi-lines .gi-acts > .gi-duty .gi-duty-name { color: var(--ink-muted); }', $css, 'the duty stamp keeps its grey word (RD-B5)');
    }

    /**
     * One set of tabs, buttons and status parts for every page (the owner, 29 Oct 2026, looking at the item page's design: "tab change follow
     * this design pattern and button all design follow this"; the parts board TP_Parts and IT_Item; docs/decisions.md DS1-DS6), as CSS:
     * the tabs underline with a 3 px accent bar on the open tab and a count bubble that turns accent on it, 44 px to tap, one row that
     * scrolls inside itself with a fade; the buttons one base with the five variants and three sizes (48 px on a phone), disabled faded,
     * the More menu that needs no script and opens in the flow on a phone; the status as a solid block (32 px on a record), a solid cell,
     * a soft tag, in the same seven colours.
     */
    public function testTheOneTabsButtonsAndStatusPartsFollowThePartsBoard(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $rule = static function (string $selector) use ($css): string {
            self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $m), "the rule {$selector}");
            return $m[1];
        };
        // Tabs
        $tabs = $rule('.tabs');
        foreach (['display: flex', 'overflow-x: auto', 'overscroll-behavior-x: contain', 'box-shadow: inset 0 -1px 0 var(--hairline)'] as $want) {
            self::assertStringContainsString($want, $tabs, ".tabs: {$want}");
        }
        self::assertStringNotContainsString('wrap', $tabs, 'one row: it scrolls, never wraps');
        $tab = $rule('.tab');
        foreach (['min-height: 44px', 'font: 600 14px/20px var(--font)', 'color: var(--ink-muted)', 'border-bottom: 3px solid transparent', 'white-space: nowrap'] as $want) {
            self::assertStringContainsString($want, $tab, ".tab: {$want}");
        }
        self::assertSame(' color: var(--accent-hover); border-bottom-color: var(--accent); ', $rule('.tab[aria-current]'), 'the open tab: the dark accent, the accent bar');
        self::assertStringContainsString('border-radius: var(--r-pill)', $rule('.tab > .count'), 'the count is a bubble');
        self::assertSame(' background: var(--accent); color: var(--on-fill); ', $rule('.tab[aria-current] > .count:not(.soon)'), '... accent on the open tab');
        self::assertStringContainsString('margin-top: -16px', $rule('.tabs + .tabs'), 'the segments: a second row right under the first');
        self::assertStringContainsString("each(document.querySelectorAll('nav.tabs'), function (strip) {", $js, 'every row of tabs gets the fade ...');
        self::assertSame(1, preg_match('/^\.tabs\.more-right \{[^}]*mask-image: linear-gradient/m', $css), '... on the side that has more');
        // Buttons
        $base = $rule('.btn, button');
        foreach (['min-height: 40px', 'border-radius: var(--r-10)', 'border: 1px solid var(--hairline)', 'background: var(--card)', 'font: 600 14px/20px var(--font)'] as $want) {
            self::assertStringContainsString($want, $base, "the plain button: {$want}");
        }
        foreach (['.btn.primary' => 'background: var(--accent); border-color: var(--accent); color: var(--on-fill);',
            '.btn.soft' => 'background: var(--accent-soft); border-color: var(--accent-line); color: var(--accent-hover);',
            '.btn.ghost' => 'background: transparent; border-color: transparent; color: var(--ink-muted);',
            '.btn.ok' => 'background: var(--sf-green); border-color: var(--done-line); color: var(--sf-green-ink);',
            '.btn.risky' => 'background: var(--card); border-color: var(--block-line); color: var(--sf-red-ink);'] as $variant => $want) {
            self::assertStringContainsString($want, $rule($variant), $variant);
        }
        self::assertStringContainsString('min-height: 34px', $rule('.btn.sm'));
        self::assertStringContainsString('min-height: 48px', $rule('.btn.lg'));
        self::assertStringContainsString('opacity: .45; cursor: not-allowed', $rule('.btn[disabled], .btn[aria-disabled="true"]'), 'disabled: faded');
        self::assertStringContainsString('color: var(--ink-muted)', $rule('.btn-why'), '... with the reason in plain words beside it');
        self::assertStringContainsString('@media (max-width: 699.98px), (pointer: coarse) { .btn, .btn.sm { min-height: 44px; } }', $css, '44 px to tap');
        self::assertStringContainsString('@media (max-width: 699.98px) { .btn:not(.sm) { min-height: 48px; } }', $css, '48 px on a phone');
        // More: a <details> (no script), its arrow drawn, its menu placed under the button; in the flow on a phone.
        self::assertStringContainsString('list-style: none', $rule('details.more > summary'));
        self::assertStringContainsString('transform: rotate(45deg)', $rule('details.more > summary::after'), 'the drawn arrow');
        self::assertStringContainsString('position: absolute', $rule('.more-menu'));
        self::assertStringContainsString('@media (max-width: 639.98px) { details.more { position: static; } .more-menu { position: static;', $css);
        self::assertStringContainsString('color: var(--sf-red-ink)', $rule('.more-menu > .btn.risky, .more-menu > form > .btn.risky, .more-menu > details > summary.btn.risky'),
            'a risky step in red words, last in the menu');
        // Status (RD8): the pill (the tone's tint and its darker words), a little wider beside a record's title, held by a board's cell; the
        // soft tag; the seven colours.
        self::assertStringContainsString('padding: 3px 10px; border-radius: var(--r-pill);', $rule('.chip'));
        self::assertStringContainsString('background: var(--t-soft, var(--sf-grey)); color: var(--t-ink, var(--sf-grey-ink)); font: 600 12px/18px var(--font);', $rule('.chip'));
        self::assertStringContainsString('padding: 4px 12px', $rule('.chip.lg, .ph-title h1 .chip, .ph-meta .chip'));
        self::assertSame(0, preg_match('/td\.doc-st \{[^}]*background/', $css), 'the cell is not filled');
        self::assertStringContainsString('border-radius: var(--r-pill)', $rule('.tag'));
        self::assertStringContainsString('background: var(--sf-grey)', $rule('.tag'), 'a tag with no tone is grey ...');
        self::assertSame(' background: var(--t-soft); color: var(--t-ink); ', $rule('.tag:is(.needs, .done, .waiting, .blocked, .info, .off, .review)'),
            '... and never takes the tone of a row around it');
        foreach (['waiting' => 'st-grey', 'info' => 'st-blue', 'review' => 'st-purple', 'needs' => 'st-amber', 'done' => 'st-green', 'blocked' => 'st-red', 'off' => 'st-navy'] as $tone => $colour) {
            self::assertSame(1, preg_match('/^\.' . $tone . ' +\{ --t-fill: var\(--' . $colour . '\);/m', $css), "{$tone} is {$colour}");
        }
        self::assertSame(\CW\Ui\Words::TONES, ['needs', 'done', 'waiting', 'blocked', 'info', 'off', 'review'], 'the seven tones, no more');
        self::assertSame('off', \CW\Ui\Words::tone('PO_STATE', 'closed'), 'closed is navy (the approved canvas)');
    }

    /**
     * Design conformance (the owner, 30 Oct 2026: "strictly follow our design guidelines"; docs/decisions.md DC2, DC7-DC15): the stylesheet
     * takes the approved mockups' measurements, one pin per shared difference of the audit's section A: the heading 26 px / 1.25 (24 px on
     * the item and matching pages) with no drawn full stop, the eyebrow .08em and right on the heading, the 28/32 px gutters and the centred
     * 1,180 px column (Home 1,100), the tabs wrapping as TP_Parts draws them, the 40 px / 14 px search and Show with a search that fills
     * the row, the date-and-time field in the shared field, the boards' 16 px bold headings without a chevron while open, quiet add rows, 14
     * px cells, 48 px rows and the 170 px status cell, the chips with no minimum width, All fine's and the risky edges, More's TP_Parts menu,
     * the dock's 24/14 px and soft shadow, the saved paper's totals as rows, the shell's plain name, magenta counts and initials.
     */
    public function testTheSharedCssFollowsTheApprovedMockups(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $rule = static function (string $selector) use ($css): string {
            self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $m), "the rule {$selector}");
            return $m[1];
        };
        // DC2: the heading, the eyebrow, no full stop.
        self::assertSame(' font-size: 26px; font-weight: 600; line-height: 1.25; margin: 0 0 8px; ', $rule('h1'), 'the artboards\' heading: 26 px, 600 (RD3)');
        self::assertStringNotContainsString('stmt.stop', $css, 'no drawn full stop');
        self::assertStringContainsString('margin: 0; font: 600 12px/18px var(--font); letter-spacing: .08em;', $rule('.ph-eyebrow'));
        self::assertStringContainsString('flex-direction: column; gap: 4px;', $rule('.ph-text'), 'the back link, the title and the fact line 4 px apart (Item.dc.html)');
        self::assertStringContainsString('color: var(--ink-muted); font: 400 13px/18px var(--font);', $rule('.ph-back'), '"‹ Items": 13 px, muted');
        self::assertStringContainsString('content: "\\2039\\00a0" / "";', $rule('.ph-back a::before'), 'the "‹" drawn, not read');
        self::assertStringContainsString('color: var(--ink-muted); font: 400 14px/20px var(--font);', $rule('.ph-meta'), 'the fact line');
        self::assertStringContainsString('font-size: 24px; line-height: 1.3', $rule('.item-head .ph-title h1, .match-head .ph-title h1'), 'IT_Item and TP_Match: 24 px');
        // DC8: the page's width and gutters.
        self::assertStringContainsString('--gutter: 32px;', $css);
        self::assertStringContainsString('--page-w: 1180px;', $css);
        self::assertStringContainsString('padding: 28px var(--gutter) 48px', $rule('.work'));
        self::assertStringContainsString('max-width: var(--page-w); margin: 0 auto;', $rule('.page'), 'the column centred');
        self::assertSame(' max-width: calc(1100px / var(--zoom)); ', $rule('body:has(.hm-grid) .page'), 'Home\'s column (the Main artboard, RD-C15), 1100 px on the screen at any zoom');
        // DC9: TP_Parts' tabs wrap from 700 px up, 12 by 14 px, the open tab's bar over the row's line.
        self::assertSame(1, preg_match('/@media \(min-width: 700px\) \{\n  \.tabs \{ flex-wrap: wrap; overflow: visible; box-shadow: none; border-bottom: 1px solid var\(--hairline\); \}\n'
            . '  \.tabs > \.tab \{ margin-bottom: -1px; \}/', $css));
        self::assertStringContainsString('padding: 12px 14px', $rule('.tab'));
        // DC10: the toolbar's search and Show.
        self::assertStringContainsString('flex: 1 1 280px', $rule('.tb-search'), 'the search fills the row');
        self::assertStringContainsString('width: 100%; min-height: 40px; height: 40px; padding: 8px 12px 8px 36px; font: 400 14px/22px var(--font);', $rule('.tb-search input[type="search"]'));
        self::assertStringContainsString('min-width: 170px; min-height: 40px; height: 40px;', $rule('.toolbar .tb-state select'));
        self::assertStringContainsString('color: var(--ink-muted)', $rule('.toolbar .tb-state > label:not(.choice)'), 'the muted "Show"');
        // DC11: the date-and-time field is the shared field (its phone size too).
        self::assertStringContainsString('input[type="date"], input[type="datetime-local"], input[type="file"], select, textarea {', $css);
        self::assertStringContainsString('input[type="date"], input[type="datetime-local"], select, textarea { font-size: 16px; }', $css);
        // DC12: the boards.
        self::assertStringContainsString('font: 600 15px/22px var(--font)', $rule('.grp-toggle'), 'RD8: the name 15 px semi-bold in ink');
        self::assertSame(1, preg_match('/^\.grp-toggle\[aria-expanded="false"\]::before \{\n  content: "";/m', $css), 'the chevron only on a folded group');
        self::assertSame(0, preg_match('/^\.grp-toggle::before \{/m', $css), 'none on an open one');
        self::assertStringContainsString('color: var(--ink-muted); font: 400 15px/22px var(--font)', $rule('.grp-count'), 'the count in muted words');
        self::assertStringNotContainsString('dashed', $rule('.add-item'), 'the add row is quiet text');
        self::assertStringContainsString('color: var(--ink-muted)', $rule('.add-item'));
        self::assertSame(1, preg_match('/@container \(min-width: 641px\) \{\n  \.doc-board > table th, \.doc-board > table td \{ padding: 10px 16px; \}\n'
            . '  \.doc-board > table tbody > tr > \* \{ height: 48px; padding-top: 14px; padding-bottom: 14px; \}/', $css), 'RD8: 16 px sides, rows with 14 px padding');
        self::assertSame(' font-weight: 500; ', $rule('.doc-board > table thead th'), 'the head row 12 px muted, 500');
        // DC14: TP_Parts' chips, edges and More menu.
        self::assertStringNotContainsString('min-width: 110px', $rule('.chip'));
        self::assertStringContainsString('--done-line: #9fd4bf;', $css, 'All fine\'s edge');
        self::assertStringContainsString('--block-line: #f1b9c2;', $css, 'the risky edge');
        $menu = $rule('.more-menu');
        foreach (['padding: 0', 'overflow: hidden', 'border-radius: var(--r-12)', 'box-shadow: var(--shadow-menu)'] as $want) {
            self::assertStringContainsString($want, $menu, ".more-menu: {$want}");
        }
        self::assertStringContainsString('--shadow-menu: 0 8px 24px rgba(26, 21, 34, .10);', $css);
        self::assertStringContainsString('padding: 10px 14px; border: 0; border-radius: 0;', $rule('.more-menu > .btn, .more-menu > form > .btn, .more-menu > details > summary.btn, .menu-item'));
        // DC15: the dock and the saved paper's totals.
        self::assertStringContainsString('margin: 24px calc(-1 * var(--gutter)) 0; padding: 14px var(--gutter)', $rule('.doc-bar'));
        self::assertStringContainsString('--shadow-up: 0 -6px 16px rgba(26, 21, 34, .06);', $css);
        self::assertSame(' padding: 0; border: 0; border-radius: 0; background: none; ', $rule('.doc-view .doc-totals'));
        // DC5: no buying-flow strip.
        self::assertSame(0, preg_match('/^\.flow \{/m', $css));
        // DC7: the shell.
        // RD1, RD5: the shell of Sidebar.dc.html and Phone.dc.html.
        self::assertStringContainsString('width: 36px; height: 36px; flex: none; border-radius: var(--r-10);', $rule('.brand-tile'), 'the CW tile');
        self::assertStringContainsString('color: var(--ink); font: 600 15px/1.2 var(--font)', $rule('.brand-name'), 'the name');
        self::assertStringContainsString('color: var(--ink-muted); font: 400 11px/1.3 var(--font)', $rule('.brand-stores'), 'the stores');
        self::assertStringContainsString('  .appbar-home { flex: none; display: inline-grid; place-items: center; width: 44px; height: 44px;', $css, 'the tile: 44 px to tap');
        self::assertStringContainsString('  .appbar .icon-btn { width: 44px; height: 44px;', $css, 'Find and Menu: 44 px');
        self::assertStringContainsString('  .appbar-title { flex: 1 1 auto; min-width: 0; color: var(--ink); font: 600 16px/22px var(--font);', $css);
        self::assertStringContainsString('  .tabbar a[aria-current="page"] { color: var(--accent); font-weight: 600; }', $css, 'the bottom bar: the open one in the accent');
        self::assertStringContainsString('  .tabbar a .ico { width: 22px; height: 22px; }', $css);
    }

    /**
     * The Codex review of f4d1126 (docs/decisions.md DC31): a search that takes the free width puts Filter or Show at the toolbar's right edge,
     * and a panel opened from its left edge (300 px wide) ran past the screen (Apply out of reach at 1,280 px on Mapping, at tablet widths on
     * All Products). A toolbar's panel is placed against the toolbar, right-aligned and never wider than it, at every width.
     */
    public function testAToolbarsPanelStaysInsideTheToolbar(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, preg_match('/^\.tb-pop \{([^}]*)\}/m', $css, $pop));
        self::assertStringContainsString('position: static', $pop[1], 'the toolbar (position: relative) is the panel\'s box, not its button');
        self::assertSame(1, preg_match('/^\.pop \{([^}]*)\}/m', $css, $panel));
        foreach (['position: absolute', 'left: auto', 'right: 0', 'max-width: min(400px, 100%)'] as $want) {
            self::assertStringContainsString($want, $panel[1], ".pop: {$want}");
        }
        self::assertStringNotContainsString('left: 0', $panel[1]);
        self::assertSame(1, preg_match('/^\.toolbar \{[^}]*position: relative/m', $css), 'the toolbar is positioned');
        self::assertSame(1, preg_match('/^\.pop-form \{[^}]*min-width: min\(300px, 100%\)/m', $css), 'its form never wider than the toolbar');
    }

    public function testTheAssetsNeedNothingFromOutsideAndNoEval(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        self::assertDoesNotMatchRegularExpression('#(?:@import|url\(\s*["\']?(?:https?:)?//)#i', $css, 'the CSS fetches nothing from elsewhere');
        self::assertDoesNotMatchRegularExpression('/\b(eval|Function)\s*\(|new\s+Function|document\.write|innerHTML|outerHTML|insertAdjacentHTML|setTimeout\s*\(\s*["\']|setInterval\s*\(\s*["\']/', $js, 'nothing the CSP would have to allow, nothing that builds markup from strings');
        self::assertDoesNotMatchRegularExpression('#https?://#', $js, 'no third-party host');
        // The script enhances forms; the one thing it reads from the network is a read-only fragment of this site's own matching
        // routes: By Item's quick match (the owner's request of 20 Oct 2026; data-options, a path under /ui/review/products/) and the
        // lists' Check & match fold (docs/decisions.md CM1; data-check, a path of /ui/review/listing/…/check). One fetch for both, sent
        // with the session's cookie only to this site, parsed inert (DOMParser: nothing in it runs) and shown only when its root
        // carries the marker of the route it was asked of. Nothing else talks to the network, and nothing is sent but the GET.
        self::assertDoesNotMatchRegularExpression('/\b(XMLHttpRequest|WebSocket|EventSource)\b/', $js, 'no other way to the network');
        // Who is here (live drafts step 3b, docs/decisions.md LV18): the draft's poll is the second fetch and the one beacon (the page left), both
        // in the block "live" only, both to the page's own poll address (testWhoIsHereIsOneBlockWithItsWordsFromThePage).
        self::assertSame(3, preg_match_all('/\bfetch\s*\(/', $js), 'three fetches: the fragments\', the poll of who is here and the staff chat\'s (CW-1271)');
        // The staff chat (CW-1271, PLAN 7.2): its one fetch is in its own block, only to the chat's own routes listed there (a whole-address check
        // before every request); no beacon of its own.
        $cfrom = (int) strpos($js, '  // chat: the staff chat');
        $chat = substr($js, $cfrom, (int) strpos($js, '  // (chat ends here)') - $cfrom);
        self::assertGreaterThan(1000, strlen($chat));
        self::assertSame(1, preg_match_all('/\bfetch\s*\(/', $chat), 'the chat\'s one fetch');
        self::assertSame(0, preg_match_all('/\bsendBeacon\s*\(/', $chat));
        self::assertStringContainsString("var CHAT_URL = { poll: '/ui/chat/poll', people: '/ui/chat/people', history: '/ui/chat/history', send: '/ui/chat/send', edit: '/ui/chat/edit',\n"
            . "    del: '/ui/chat/delete', read: '/ui/chat/read', ticket: '/ui/chat/ticket', file: '/ui/chat/file', go: '/ui/chat/go' };", $chat);
        self::assertStringContainsString("if (stopped || !(url === CHAT_URL.poll || url === CHAT_URL.people || url === CHAT_URL.history || url === CHAT_URL.send || url === CHAT_URL.edit\n"
            . "        || url === CHAT_URL.del || url === CHAT_URL.read || url === CHAT_URL.ticket || url === CHAT_URL.go)) {", $chat, 'only the chat\'s own routes');
        self::assertStringContainsString("var CHAT_FILE = /^\\/ui\\/chat\\/file\\?t=[0-9a-f]{32}$/;", $chat, 'a file only by a single-use ticket (H5)');
        self::assertStringContainsString("redirect: 'manual', cache: 'no-store' })", $chat, 'a redirect (the session ended) is never followed');
        self::assertSame(1, preg_match_all('/\bsendBeacon\s*\(/', $js), 'one beacon: the poll\'s goodbye');
        $from = (int) strpos($js, '  // live drafts');
        $live = substr($js, $from, (int) strpos($js, '  // (live ends here)') - $from);
        self::assertSame(1, preg_match_all('/\bfetch\s*\(/', $live), 'the second fetch is the poll\'s');
        self::assertSame(1, preg_match_all('/\bsendBeacon\s*\(/', $live));
        self::assertStringContainsString("var FRAGMENTS = { '[data-qp-fragment]': '/ui/review/products/', '[data-lc-fragment]': '/ui/review/listing/', "
            . "'[data-sm-fragment]': '/ui/match/options?', '[data-po-fragment]': '/ui/purchasing/orders/products?', '[data-lq-fragment]': '/ui/queues/suspense/items?', '[data-aj-fragment]': '/ui/stock/adjustments/products?', "
            . "'[data-fp-fragment]': '/ui/items/families/', '[data-gi-fragment]': '/ui/receiving/', '[data-bond-fragment]': '/ui/bond/choices/', '[data-fetch-fragment]': '/ui/purchasing/orders/fetch?' };", $js,
            'each marker with the path of its own route, nothing else (the last two: the Bond forms\' dropdowns, CW-1306, docs/decisions.md BE1; Fetch items, CW-1303, RF10)');
        self::assertStringContainsString("if ((!sent && (!path || url.indexOf(path) !== 0 || body !== undefined)) || !window.fetch || !window.DOMParser) {", $js, 'a path of that route, or no request');
        // Two kinds are SENT (docs/decisions.md KG21, KG24): the lines' grid's "+ Add new item" and the editor's Save, each only to its own
        // routes (a whole-address pattern), with the form's body (its CSRF token and FormOnce key); everything else is the GET of a fragment.
        // A delivery's one form too (docs/decisions.md GW7): its own /lines address, nothing else of Goods in. A quick adjustment's form
        // (docs/decisions.md AJ): a new one's /new and a draft's /grid, nothing else of Stock records.
        self::assertStringContainsString("var SENT = { '[data-ni-fragment]': /^\\/ui\\/purchasing\\/(orders|invoices)\\/new-item$/, "
            . "'[data-kg-editor]': /^\\/ui\\/(purchasing\\/(orders|invoices)(\\/[1-9][0-9]{0,17}\\/lines)?|receiving\\/[1-9][0-9]{0,17}\\/lines"
            . "|stock\\/adjustments\\/(new|[1-9][0-9]{0,17}\\/grid))$/,\n    '[data-live-fragment]': /^\\/ui\\/purchasing\\/orders\\/[1-9][0-9]{0,17}\\/live\\/(line|header)$/ };",
            $js, 'what is sent, and only where');
        // Each box saved by itself (docs/decisions.md LS10, LS12): the third kind sent, one line or one head box to the order's own /live/line and
        // /live/header; the draft's own fragment read only from its /live/doc (since, tab); a redirect or a 401 never followed (the session ended).
        self::assertStringContainsString("var LIVE_DOC = /^\\/ui\\/purchasing\\/orders\\/[1-9][0-9]{0,17}\\/live\\/doc\\?since=[0-9]{1,18}&tab=[0-9a-f]{16}$/;", $js);
        self::assertStringContainsString("redirect: live ? 'manual' : 'follow'", $js);
        self::assertStringContainsString("if (live && (r.type === 'opaqueredirect' || r.status === 401 || Math.floor(r.status / 100) === 3)) {", $js);
        self::assertStringContainsString("var sent = body !== undefined && SENT[marker] !== undefined && SENT[marker].test(url);", $js);
        self::assertStringContainsString("credentials: 'same-origin', method: 'POST'", $js);
        self::assertMatchesRegularExpression("#var base = box\\.getAttribute\\('data-options'\\) \\|\\| '';#", $js, 'the quick match\'s address is the page\'s');
        self::assertStringContainsString("base.indexOf('/ui/review/products/') !== 0", $js, 'a path of this site\'s own route, nothing else');
        self::assertStringContainsString("fragment(base + key, '[data-qp-fragment]')", $js);
        self::assertMatchesRegularExpression("#var url = box\\.getAttribute\\('data-check'\\) \\|\\| '';#", $js, 'the fold\'s address is the page\'s');
        self::assertStringContainsString("url.indexOf('/ui/review/listing/') !== 0 || url.indexOf('/check?') < 0", $js);
        self::assertStringContainsString("fragment(url, '[data-lc-fragment]')", $js);
        self::assertStringContainsString("{ credentials: 'same-origin', method: 'GET'", $js);
        self::assertStringContainsString("new window.DOMParser().parseFromString(html, 'text/html')", $js);
        self::assertStringContainsString("var part = doc.querySelector(editor ? 'form[data-kg-editor]' : marker);", $js, 'shown only when it is the fragment asked for');
        self::assertStringContainsString("if (!nf || kind(mark) !== kind(editor) || (editor.split(':')[1] !== 'new' && mark !== editor)) {", $js,
            'the editor\'s answer only when it is this page\'s editor (the same document; a new one: its first save)');
        // Codex's review: a box the person emptied is their search (every waiting variant, as the picker's `q=`), not the opening.
        self::assertStringContainsString('return touched ? input.value.trim() : null;', $js);
    }

    /**
     * The final fixes of w12 (docs/decisions.md W12.18; the Codex review of da7c620): a store product's bar has its menus placed against the
     * bar, inside its width (at 800 px with the sidebar the More menu began after Skip and ran off the screen): the More is not their box,
     * the bar is; the menu starts at the bar's gutter and is never wider than the bar inside it.
     */
    public function testTheMatchingBarsMenusStayInsideTheBar(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $rule = static function (string $selector) use ($css): string {
            self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $m), "the rule {$selector}");
            return $m[1];
        };
        self::assertStringContainsString('position: static;', $rule('.mt-bar > details.more'), 'the bar, not its More, places the menu');
        $menu = $rule('.mt-bar details.more > .more-menu');
        foreach (['left: var(--gutter);', 'right: auto;', 'width: min(36rem, calc(100% - 2 * var(--gutter)));', 'max-width: calc(100% - 2 * var(--gutter));'] as $part) {
            self::assertStringContainsString($part, $menu, 'never wider than the bar, from its gutter');
        }
        self::assertStringContainsString('left: auto; right: var(--gutter);', $rule('.mt-bar > details.mt-step > .more-menu'), 'Not the same\'s step from the right');
        self::assertStringNotContainsString('100vw', $rule('.mt-bar details.more > .more-menu'), 'the bar\'s width, not the window\'s');
    }

    /**
     * Product matching's By item (the coordinator's Chrome check of 30 Oct 2026; docs/decisions.md RD-F10): the search, the match status and its
     * Show button on one row, as the other lists' toolbars, wrapping on a phone; never a full-width stack under the search.
     */
    public function testByItemsSearchAndFilterShareOneRow(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $rule = static function (string $selector) use ($css): string {
            self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $m), "the rule {$selector}");
            return $m[1];
        };
        self::assertStringContainsString('display: flex; flex-direction: row; flex-wrap: wrap; align-items: center;', $rule('form.bi-find'));
        self::assertStringContainsString('flex: 1 1 280px;', $rule('form.bi-find > input[type="search"]'));
        self::assertStringContainsString('flex: 0 1 auto; max-width: 100%;', $rule('form.bi-find > .bi-filters'), 'its own width, never wider than the row (CW-1313)');
        self::assertSame(0, preg_match('/form\.bi-find \{[^}]*flex-direction: column/', $css), 'not stacked');
    }

    /**
     * The lines as a standard grid on the order's and the supplier invoice's page (the owner, 6 Nov 2026: "need to standard feel, need also
     * key shortcut: item new and delete, field switching"; docs/decisions.md KG1-KG11): ONE engine for both pages, built on the product box's
     * combo() (no second dropdown); the keys of the brief and none the browser keeps; the new lines in one field; the hints on a computer
     * only; the rows one line high on a computer and the phone's cards as before.
     */
    public function testTheDocumentLinesAreOneKeyboardGridOnTheOneDropdown(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, substr_count($js, 'var docGrid = function (table, box) {'), 'one engine');
        self::assertSame(1, substr_count($js, 'docGrid(grid, '), 'started by the product box, with its own combo');
        self::assertSame(8, substr_count($js, ' = combo('), 'no second dropdown engine: the grid line\'s item box (KG22), a delivery\'s scan box (GW3) and a count sheet\'s product box (CP1) are uses of combo()');
        $from = (int) strpos($js, 'var docGrid = function (table, box) {');
        $grid = substr($js, $from, (int) strpos($js, '// (the lines\' grid ends here)') - $from);
        self::assertGreaterThan(2000, strlen($grid), 'the engine, to its end marker');
        // The site's keys (KG13-KG20): ONE layer, one table of keys (KEYS) and one keydown listener for them; the drawer's focus trap and the
        // menus' Escape are those widgets' own (as before). Letters by ev.code (any keyboard layout); a Mac's Cmd for Ctrl; never a key the
        // browser keeps (Ctrl+N, T, W, Tab; Ctrl+Shift+N, T, Delete; Alt+D, E, F; the F keys; a letter by ev.key).
        self::assertSame(1, substr_count($js, 'var KEYS = ['), 'one table of keys');
        self::assertSame(3, substr_count($js, "document.addEventListener('keydown'"), 'the layer\'s, the drawer\'s focus trap, the menus\' Escape: no other');
        $from = (int) strpos($js, 'var kb = { grid: null');
        $layer = substr($js, $from, (int) strpos($js, "document.addEventListener('keydown'", $from) + 600 - $from);
        foreach (["ev.key === 'Tab'", "ev.key === 'Enter'", "ev.key === 'ArrowUp'", "ev.key === 'ArrowDown'", "ev.key === 'Insert'", "ev.key === 'Delete'",
            "ev.key === 'Backspace'", "ev.key === 'Escape'", "ev.code === 'KeyN' && kbIs(ev, false, true, false)", "ev.code === 'KeyR' && kbIs(ev, false, true, false)",
            "ev.code === 'KeyU' && kbIs(ev, false, true, false)", "ev.code === 'KeyZ' && kbIs(ev, true, false, false) && !kbTyping(t)", "ev.code === 'KeyD' && kbIs(ev, true, false, false)",
            "ev.code === 'KeyC' && kbIs(ev, false, true, false)", "ev.code === 'KeyS' && kbIs(ev, true, false, false)", "ev.code === 'KeyB' && kbIs(ev, true, false, false)",
            "ev.code === 'KeyG' && kbIs(ev, true, false, false)", "ev.code === 'KeyP' && kbIs(ev, true, false, false)", "ev.code === 'Slash' && kbIs(ev, true, false, false)",
            "ev.key === '?'", "ev.key === '/'", '(ev.ctrlKey || (kbMac && ev.metaKey)) === ctrl', 'navigator', 'userAgentData', "kbNav.platform"] as $key) {
            self::assertStringContainsString($key, $layer, $key);
        }
        self::assertSame(0, preg_match("/ev\\.key === '[A-Za-z]'/", $layer . $grid), 'a letter by its place (ev.code), never by ev.key');
        foreach (["'KeyT'", "'KeyW'", "'KeyE'", "'KeyF'", "ev.key === 'F", "'KeyN' && kbIs(ev, true", "'KeyD' && kbIs(ev, false, true", "kbIs(ev, true, false, true)", "kbIs(ev, true, true"] as $never) {
            self::assertStringNotContainsString($never, $layer . $grid, 'a browser key is never taken: ' . $never);
        }
        self::assertStringContainsString('button[name="action"][value="save"]', $grid, 'Ctrl+S is the page\'s Save, never Confirm or make final');
        self::assertStringContainsString("form.querySelector('input[data-kg-field]')", $grid, 'the new lines in one field');
        self::assertStringContainsString('JSON.stringify(', $grid);
        // The hints: a computer only; the rows: one line high on a computer, the phone's cards as before.
        self::assertSame(1, preg_match('/@media \(max-width: 700px\) \{[^@]*\.kg-keys \{ display: none; \}/s', $css), 'no hints on a phone');
        self::assertSame(1, preg_match('/^\.kg-keys kbd \{/m', $css), 'kbd chips');
        self::assertSame(1, preg_match('/@container \(min-width: 641px\) \{[^@]*table\.kg-grid input\[data-kg-cell\] \{[^}]*min-height: 32px/s', $css), 'compact rows on a computer');
        self::assertSame(1, preg_match('/^table\.kg-grid tr\.kg-bad /m', $css), 'the line a refusal is about');
        self::assertSame(1, preg_match('/table\.stack\.doc-lines (?:tr > )?td\.c-no \{ display: none; \}/', $css), 'no number column in a phone\'s card');
    }

    /**
     * An order's line without a price (CW-1301, docs/decisions.md SP7, SP8, SP10; driven in node outside the repo): the grid marks it by the same
     * rule as the server (DocGrid::noPrice), another product never keeps the old one's price, on an order only (a supplier invoice's lines as
     * before), the live save sends the box as it is, empty too, and the live Confirm sends the tick of "These products are free".
     */
    public function testAnOrdersLineWithoutAPriceInTheScript(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $from = (int) strpos($js, 'var docGrid = function (table, box) {');
        $grid = substr($js, $from, (int) strpos($js, '// (the lines\' grid ends here)') - $from);
        foreach (["var orders = (form.getAttribute('data-kg-editor') || '').indexOf('po:') === 0;", "return /^0*\\.?0*$/.test(", "querySelector('[data-kg-need]')",
            "classList.toggle('kg-noprice', none)", "price && orders && (!tr.hasAttribute('data-kg-new')",
            // What CW put in a new line's price box: the exact price of one unit and the box's text, as DocGrid::rows() draws them again (SP8).
            "tr.setAttribute('data-kg-offer', ", "tr.setAttribute('data-kg-offer-put', price)", "Math.floor((2 * num * to + den) / (2 * den))",
            "offer(tr, given, a('data-upp'), a('data-unit'))", "offer(tr, it.price, it.upp, it.unit)"] as $pin) {
            self::assertStringContainsString($pin, $grid, $pin);
        }
        // Both lists that copy a choice of the products route copy its unit price.
        self::assertSame(2, substr_count($js, "'data-price', 'data-unit', 'data-stock', 'data-coming'"));
        foreach (['po_products', 'po_new_item'] as $view) {
            $html = (string) file_get_contents(dirname(__DIR__, 2) . "/src/Ui/views/{$view}.php");
            self::assertSame(substr_count($html, ' data-price="'), substr_count($html, ' data-unit="'), $view);
        }
        $live = substr($js, (int) strpos($js, '  // live drafts'), (int) strpos($js, '  // (live ends here)') - (int) strpos($js, '  // live drafts'));
        self::assertStringContainsString("document.querySelector('input[data-po-free]')", $live);
        self::assertStringContainsString("values.push(['free', free.value])", $live, 'only when it is ticked');
        self::assertStringContainsString('f.price = price.value.trim();', $live);
        self::assertStringNotContainsString("if (price && price.value.trim() !== '') {\n            f.price", $live, 'an empty box is sent too');
        self::assertStringContainsString('table.kg-grid td.kg-noprice input[data-kg-cell="price"]', $css);
    }

    /**
     * One look for a purchase order (docs/decisions.md LP1-LP8): the paper's boxes (input.kg-flat) are plain text until the mouse is on one or
     * the cursor is in it, and every rule of that look is scoped to .kg-paper, so the supplier invoice (the same grid engine, its own
     * form.kg-doc) is drawn as before; the focus ring always shows; a touch screen (no hover) shows the boxes; no movement when reduced motion is
     * asked for. One grid engine still: app.js draws the paper's VAT rows and its pack figures, and shows Print again after a save.
     */
    /**
     * Who is here on a draft order, on the screen (the live drafts plan, step 3b; docs/decisions.md LV18-LV25): ONE block of app.js ("live",
     * from "// live drafts" to "// (live ends here)") draws it, with ONE timer chain (setTimeout, never setInterval), one poll in flight, the
     * poll only to the page's own address, a 303 never followed, the beacon only when the page is left, active=1 only after a real key or
     * mouse; every word it shows comes from the page (dev.md rule 17: none of Words::LIVE is in the script, no sentence in a string) and every
     * name goes in as text (no markup is built: the assets test). The colours are eight classes (the CSP: no inline style), each readable as a
     * tag behind white text (WCAG AA, 4.5:1), and never the only sign: the name tag is drawn with every outline.
     */
    public function testWhoIsHereIsOneBlockWithItsWordsFromThePage(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertSame(1, substr_count($js, '  // live drafts'), 'the block starts once');
        self::assertSame(1, substr_count($js, '  // (live ends here)'), 'and ends once');
        $from = (int) strpos($js, '  // live drafts');
        $to = (int) strpos($js, '  // (live ends here)');
        self::assertGreaterThan($from, $to);
        $live = substr($js, $from, $to - $from);
        $code = (string) preg_replace('#^\s*//.*$#m', '', $live); // the block without its comments
        self::assertStringNotContainsString('setInterval', $code, 'never setInterval');
        // Two timers, each set in one place and cleared before it is set again: the poll's chain, and a box's save tried again after no answer
        // (each box saved by itself, docs/decisions.md LS12).
        self::assertSame(2, preg_match_all('/\bsetTimeout\s*\(/', $code), 'two places set a timer: the poll\'s chain and the save\'s retry');
        self::assertStringContainsString("later = window.setTimeout(function () {", $code, 'the retry\'s one timer');
        self::assertStringContainsString("getAttribute('data-live-retry-ms')", $code, 'its rhythm is the page\'s');
        self::assertGreaterThanOrEqual(1, preg_match_all('/\bclearTimeout\s*\(/', $code), 'the timer is cleared before it is set again');
        self::assertStringContainsString("var LIVE_PATH = /^\\/ui\\/purchasing\\/orders\\/[1-9][0-9]{0,17}\\/live$/;", $code, 'the poll goes only to an order\'s own poll');
        self::assertStringContainsString("redirect: 'manual'", $code, 'a 303 (signed out) is never followed');
        self::assertStringContainsString('isTrusted === false', $code, 'active only after a real key or mouse');
        self::assertStringContainsString("getAttribute('data-live-active-ms')", $code, 'at most once in that time');
        self::assertStringContainsString("addEventListener('pagehide'", $code, 'goodbye when the page is left');
        self::assertStringContainsString("addEventListener('visibilitychange'", $code, 'a hidden page stops');
        self::assertDoesNotMatchRegularExpression('/innerHTML|outerHTML|insertAdjacentHTML|\.style\b|setAttribute\(\s*[\'"]style/', $code, 'text only, no inline style');
        self::assertStringContainsString("getAttribute('data-live-' + ", $code, 'the words from the page');
        // Started once, also when a new order's first save without leaving the page made it a draft (the Codex review of c62e742, b2: swapIn
        // takes the draft's data-live* onto the form; a page that shows it already keeps its own tab).
        self::assertStringContainsString("document.addEventListener('kg-swapped', liveFind);", $code);
        self::assertStringContainsString("if (!form.hasAttribute('data-live') && nf.hasAttribute('data-live')) {", $js);
        // A 401 is signed out too (a passive route never redirects: LV26); a poll out when the page is left is given up (b1).
        self::assertStringContainsString('r.status === 401', $code);
        self::assertStringContainsString('ctl.abort();', $code);
        foreach (Words::LIVE as $k => $text) {
            self::assertStringNotContainsString($text, $js, "the word {$k} is the page's, never the script's");
        }
        // No sentence or name in a string of the block: a literal holds a selector, an attribute, a class, an event or a value sent.
        preg_match_all("/'(?:[^'\\\\\n]|\\\\.)*'/", $code, $m);
        self::assertGreaterThan(50, count($m[0]), 'the strings were read');
        $words = array_values(array_filter($m[0], static fn (string $lit): bool => preg_match('/[A-Za-z]{2,} [A-Za-z]{2,}/', $lit) === 1));
        self::assertSame([], $words, 'no words in the script');
        // No time of its own: the rhythm is the page's (data-live-*-ms: the settings and Presence's numbers).
        self::assertSame(0, preg_match_all('/\b(?:300|1000|2000|3000|5000|10000|25000|30000|60000|120000|600000)\b/', $code, $n), 'times: ' . implode(' ', $n[0] ?? []));

        // The colours: eight classes, each a colour readable behind white text; used by the chips, the line's edge, the outline and the tag.
        $plain = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $lum = static function (string $hex): float {
            $c = array_map(static fn (string $h): float => hexdec($h) / 255, str_split($hex, 2));
            $c = array_map(static fn (float $v): float => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        $seen = [];
        for ($i = 1; $i <= 8; $i++) {
            self::assertSame(1, preg_match('/\.who-c' . $i . ' \{ --who: #([0-9a-f]{6}); \}/', $plain, $c), "who-c{$i}");
            self::assertGreaterThanOrEqual(4.5, 1.05 / ($lum($c[1]) + 0.05), "who-c{$i}: white text on it passes AA");
            $seen[$c[1]] = true;
        }
        self::assertCount(8, $seen, 'eight different colours');
        foreach (['.live-dot', 'tr.live-row > :first-child', '.live-at', '.live-tag'] as $sel) {
            self::assertSame(1, preg_match('/' . preg_quote($sel, '/') . ' \{[^}]*var\(--who\)/', $plain), "{$sel} is drawn in the person's colour");
        }
        self::assertSame(1, preg_match('/\.live-tag \{[^}]*color: #fff;/', $plain), 'the tag: white words on the colour');
        self::assertSame(1, preg_match('/\.live-at \{[^}]*outline: 2px solid var\(--who\)/', $plain), 'the outline on the box');
        self::assertSame(1, preg_match('/\.live-chip\.live-away \{[^}]*opacity:/', $plain), 'away: faded');
        // A phone (rule 14): the 4th chip on folds into "+N", the names of many into their initials; the tag sits in the card.
        self::assertSame(1, preg_match('/@media \(max-width: 640px\) \{[^@]*\.live-many \.live-chip:nth-of-type\(n\+4\) \{ display: none; \}/s', $plain));
        self::assertSame(1, preg_match('/@media \(max-width: 640px\) \{[^@]*\.live-more \{ display: inline-flex; \}/s', $plain));
        self::assertStringNotContainsString('who-c', (string) preg_replace('/\.who-c[1-8]\b/', '', $plain), 'only as classes');
    }

    /**
     * What the server could not see the page stops or says (docs/decisions.md KG25, LS12; CW-1301): words in an item box that are no item stop Confirm
     * both ways and make final before its question; items per pack that is no whole number never goes as another pack; and a line's change of product
     * goes alone, never made one with another save. (What each does is run on the real script in run_fix.js, outside the repo.)
     */
    public function testTheGridNeverSendsWhatThePersonDoesNotSee(): void
    {
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        self::assertStringContainsString('var MAX_UPP = ' . \CW\PurchaseOrders\PoMath::MAX_UNITS_PER_PACK . ';', $js, 'the server\'s own limit');
        self::assertSame(1, substr_count($js, 'if ((isSave && !validate()) || (isFinal && !chosen())) {'), 'the whole form: Save its checks, Confirm and make final only this one');
        self::assertSame(1, substr_count($js, 'if (g.chosen && !g.chosen()) {'), 'saved box by box: Confirm');
        self::assertSame(1, substr_count($js, 'if (kb.grid && kb.grid.chosen && !kb.grid.chosen()) {'), 'make final: before its question');
        self::assertStringContainsString("it.f.u = upp.value.trim() || '0';", $js, 'an emptied pack is refused, never a pack of 1');
        self::assertStringContainsString("f.u = vals.upp !== undefined ? vals.upp || '0' : ", $js);
        self::assertStringContainsString("if ((it.op === 'set' && !it.product) || it.op === 'header') {", $js, 'waiting saves made one: figures only, never a change of product');
    }

    public function testThePapersBoxesAreScopedToThePaperAndTheEngineIsStillOne(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        $js = (string) file_get_contents(Assets::dir() . '/app.js');
        $plain = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $plain, $rules, PREG_SET_ORDER);
        $scoped = 0;
        foreach ($rules as [, $selector, $body]) {
            if (!str_contains($selector, 'kg-flat') && !str_contains($selector, 'kg-paper') && !str_contains($selector, 'po-edit-bar')) {
                continue;
            }
            foreach (explode(',', $selector) as $one) {
                $scoped++;
                self::assertMatchesRegularExpression('/(?:^|\s)(?:form)?\.(?:kg-paper|po-edit-bar)\b/', trim($one), 'scoped to the order\'s paper: ' . trim($one));
            }
        }
        self::assertGreaterThan(15, $scoped, 'the paper\'s rules were read');
        self::assertSame(1, preg_match('/\.kg-paper input\.kg-flat \{[^}]*border-color: transparent;[^}]*background-color: transparent;/', $plain), 'plain text at rest');
        self::assertSame(1, preg_match('/\.kg-paper input\.kg-flat:hover[^{]*\{[^}]*background-color: var\(--ui-bg\)/', $plain), 'the grey box on hover');
        self::assertSame(1, preg_match('/\.kg-paper input\.kg-flat:focus[^{]*\{[^}]*border-color: var\(--accent\)[^}]*outline: 2px solid var\(--accent\)/', $plain), 'a 2 px focus ring, the accent');
        self::assertSame(1, preg_match('/@media \(hover: none\) \{[^@]*\.kg-paper input\.kg-flat[^{]*\{[^}]*background-color: var\(--ui-bg\)/s', $plain), 'a touch screen shows its boxes');
        // A phone: 16 px (no zoom on focus) and 44 px boxes, in rules at least as specific as form.kg-doc's 13 px one (the Codex review, round 1).
        self::assertSame(1, preg_match('/@media \(max-width: 700px\) \{[^@]*form\.kg-paper table\.kg-grid input\.kg-flat,[^{]*form\.kg-paper \.doc-facts dd\.kg-in input\.kg-flat[^{]*\{ min-height: 44px; font-size: 16px; \}/s', $plain),
            'a phone: 16 px and 44 px');
        self::assertStringContainsString('form.kg-doc :is(input, select):not([type="checkbox"]):not([type="radio"]) { font-size: 13px; }', $plain, 'the rule they must beat (0,3,2)');
        self::assertStringNotContainsString('kg-paper', (string) preg_replace('/\.kg-paper\b/', '', $plain), 'only as a class');
        // One engine, and its two small parts for the paper.
        self::assertSame(1, substr_count($js, 'var docGrid = function (table, box) {'), 'one engine');
        $from = (int) strpos($js, 'var docGrid = function (table, box) {');
        $grid = substr($js, $from, (int) strpos($js, '// (the lines\' grid ends here)') - $from);
        self::assertStringContainsString("rows.tagName === 'DL'", $grid, 'the paper\'s VAT rows: a dt and a dd a code');
        self::assertStringContainsString("querySelector('[data-kg-vat-end]')", $grid);
        self::assertStringContainsString("querySelector('[data-kg-units]')", $grid, 'the pack figures under the packs, as typed');
        self::assertStringContainsString("document.addEventListener('kg-swapped', showPrint)", $js, 'Print shown again after a save draws the head');
        // The head a save draws again keeps working (the Codex review, round 1): Keys (?) and the unsaved guard of Copy are wired again, once.
        self::assertStringContainsString("document.addEventListener('kg-swapped', kbWire)", $js);
        self::assertStringContainsString("if (form.hasAttribute('data-leaves-on')) {", $js);
        self::assertStringContainsString("document.addEventListener('kg-swapped', function () { each(document.querySelectorAll('form[data-leaves]'), leaving); });", $js);
        self::assertStringContainsString("querySelector('[data-kg-per]')", $grid, 'the pack\'s price says its pack as the item changes');
        // An item changed in place (the Codex review, round 2): its own pack (not the old item's items-per-pack box, put out of sight), the
        // VAT words of the code it is worked out with; a long figure wraps in a phone's card; the boxes of Fetch items 16 px on a phone (RF10).
        self::assertStringContainsString("var uppBox = tr.hasAttribute('data-kg-swap') ? null : cellIn(tr, 'upp');", $grid);
        self::assertStringContainsString("(oldUpp.closest('label') || oldUpp).hidden = true;", $grid);
        self::assertStringContainsString("oldUpp.removeAttribute('data-kg-cell');", $grid, 'and out of the keys\' boxes (round 3)');
        self::assertStringContainsString("var vatEl = tr.querySelector('[data-kg-vat-code]');", $grid);
        self::assertSame(1, preg_match('/form\.kg-paper table\.kg-grid td\.num \.o-sub \{[^}]*white-space: normal; overflow-wrap: anywhere;/', $plain));
        self::assertSame(1, preg_match('/@media \(max-width: 700px\) \{[^@]*form\.kg-doc \.kg-fetch \.kg-fetch-filters label select, form\.kg-doc \.kg-fetch \.kg-fetch-table input\.packs \{ min-height: 44px; font-size: 16px; \}/s', $plain));
        // The line at the bottom of Fetch items stands on a phone's tab bar, not behind it, and the chat bubble above it (CW-1303, seen by hand on 24 Dec 2026).
        self::assertSame(1, preg_match('/@media \(max-width: 699\.98px\) \{\s*body:has\(\.tabbar\):not\(:has\(\.doc-bar, \.decide-bar, \.item-bar\)\) \.kg-fetch-bar \{ bottom: calc\(var\(--tabbar-h\)/', $plain));
        self::assertSame(1, preg_match("/var BARS = '[^']*\\.kg-fetch-bar'/", $js));
        // The alignment pass (docs/decisions.md LP9; the owner, 18 Nov 2026: "just make sure all aligned"). The head's blocks of a row share
        // their top line and height (the labels' row 22 px; a block a column whose last part grows; a label as high as a fact's words); the
        // head's and foot's labels read as the paper's words; a fact's box is 36 px like a fact; the item's name on its own line (a long one
        // ends with "…"), its ONE sub-line under it (a dot before each part after the first, no part broken inside); a box's words stand
        // where the paper's words stand (the box reaches 8 px into the cell's padding: the name under Item, the figures under their headings).
        foreach (['@container (min-width: 641px) { .doc-view .po-paper-head { grid-template-rows: 22px auto; } }',
            '.doc-view .po-paper-head > .doc-party { display: flex; flex-direction: column; }',
            '.doc-view .po-paper-head > .doc-party > * { flex: 0 0 auto; }',
            '.doc-view .po-paper-head > .doc-party > :last-child { flex: 1 1 auto; }',
            '.doc-view .po-paper-head > .doc-party > .doc-label { line-height: 18px; }',
            'form.kg-paper .po-paper-head .doc-label > label, form.kg-paper .po-paper-head dt > label, form.kg-paper .doc-foot .doc-label > label, form.kg-paper .doc-foot dt > label {',
            'form.kg-paper .po-paper-head > dl.doc-facts > dd.kg-in { display: flex; padding: 0; background: none; }',
            'form.kg-paper table.kg-grid .kg-sub > :not(:empty) ~ :not(:empty)::before {',
            'form.kg-paper table.kg-grid .kg-sub > * { white-space: nowrap; }',
            // The confirmed (read-only) order draws the same sub-line with the same dots, under the name (the coordinator's third look).
            '.po-paper table.kg-view .kg-sub > :not(:empty) ~ :not(:empty)::before {',
            '.po-paper table.kg-view .kg-sub > * { white-space: nowrap; }',
            '.po-paper table.kg-view .kg-sub { display: block; margin: 2px 0 0; }',
            'form.kg-paper table.kg-grid input.kg-item { font-weight: 600; text-overflow: ellipsis; }',
            '  form.kg-paper table.kg-grid th.c-item > input.kg-item { display: block; width: calc(100% + 8px); max-width: none; min-width: 0; margin: 0 0 0 -8px; padding: 2px 7px; }',
            '  form.kg-paper table.kg-grid td.num input.kg-flat { margin-right: -8px; padding: 2px 7px; }',
            '  form.kg-paper .doc-totals dd.kg-in input.kg-flat { margin-right: -8px; }'] as $rule) {
            self::assertStringContainsString($rule, $plain, $rule);
        }
        self::assertSame(1, preg_match('/form\.kg-paper \.doc-facts dd\.kg-in input\.kg-flat \{[^}]*min-height: 36px; padding: 7px;/', $plain), 'a fact\'s box: 7 + 20 + 7 + 2 = 36 px');
        // The head's boxes are only as tall as their content (the coordinator's second look: 270 px boxes, the supplier field's old flex-basis
        // of 18rem from the one-page form): every part of a block keeps its own height but the last; the paper's head rules set no height of
        // their own above a box's (44 px), no flex-basis and no min-height in rem or %.
        self::assertStringContainsString('form.po-editor .po-box-field { display: grid; gap: 4px; flex: 1 1 18rem; min-width: 0; }', $plain, 'the rule that stretched it');
        preg_match_all('/([^{}@]+)\{([^{}]*)\}/', $plain, $headRules, PREG_SET_ORDER);
        $seenHead = 0;
        foreach ($headRules as [, $sel, $body]) {
            if (!str_contains($sel, 'po-paper-head')) {
                continue;
            }
            $seenHead++;
            self::assertDoesNotMatchRegularExpression('/(?:^|;)\s*flex(?:-basis)?: (?!0 0 auto|1 1 auto)/', $body, trim($sel) . ': no flex-basis of its own');
            if (preg_match_all('/(?:min-)?height: (\d+)px/', $body, $hm) > 0) {
                foreach ($hm[1] as $px) {
                    self::assertLessThanOrEqual(44, (int) $px, trim($sel) . ': a head box is never taller than 44 px by a rule');
                }
            }
            self::assertDoesNotMatchRegularExpression('/(?:min-)?height: [0-9.]+(?:rem|%|vh)/', $body, trim($sel));
        }
        self::assertGreaterThan(10, $seenHead, 'the head\'s rules were read');
        self::assertStringContainsString("item.title = it.name;", $grid, 'the whole name on hover');
        // A new line of an item not set up with the supplier: its items per pack shown at once and sent as its `u` (LP11); an empty box of the
        // lines shows a faint edge at rest, its placeholder said.
        self::assertStringContainsString("var uppLine = tr.querySelector('[data-kg-upp-line]');", $grid);
        self::assertStringContainsString("if (!packed(tr)) {", $grid, 'items per pack checked, on a new line and a saved one');
        self::assertStringContainsString('form.kg-paper table.kg-grid td.num input.kg-flat:placeholder-shown, form.kg-paper table.kg-grid label.kg-upp input.kg-flat:placeholder-shown { border-color: var(--hairline); }', $plain);
        // The open "I have sent it…" form is a card under the head, never beside the title (LP11).
        self::assertStringContainsString('.po-send { margin: 0 0 20px; }', $plain);
    }

    /**
     * The owner, 6 Nov 2026, on the invoice screens: "this all shape more oval shape dont need this" (docs/decisions.md KG12): every corner of
     * every page small and square-ish. The radius tokens are small, and no rule keeps an oval of its own; a true circle (50%) stays.
     */
    public function testEveryCornerIsSmallAndNoneIsOval(): void
    {
        $css = (string) file_get_contents(Assets::dir() . '/app.css');
        self::assertStringContainsString('--r-8: 4px; --r-10: 4px; --r-12: 6px; --r-14: 6px; --r-16: 8px; --r-pill: 4px;', $css);
        preg_match_all('/border(?:-[a-z]+)*-radius: ([^;]+);/', $css, $m);
        foreach ($m[1] as $v) {
            foreach (preg_split('/\s+/', trim($v)) ?: [] as $part) {
                if (str_starts_with($part, 'var(--r-') || str_starts_with($part, 'var(--radius') || $part === '50%' || $part === '0') {
                    continue;
                }
                self::assertMatchesRegularExpression('/^[0-4]px$/', $part, 'a corner of its own is at most 4px: ' . $v);
            }
        }
        // Every form field (the owner, 6 Nov 2026: "dont make all field like oval shape, i need this make standard"): the one field rule has a
        // 1 px edge and the 4 px token; no rule of a field (a box, a select, a text area, the dropdown and its list, the find boxes, the grid's
        // cells) has a corner above 4 px (--r-8 and --r-10 are 4 px; none, or a true circle).
        self::assertStringContainsString('--r-8: 4px; --r-10: 4px;', $css);
        self::assertSame(1, preg_match('/^input\[type="text"\], input\[type="email"\][^{]*select, textarea \{[^}]*border: 1px solid var\(--field\); border-radius: var\(--r-10\);/m', $css),
            'the field rule: a 1 px edge and the 4 px token');
        $plain = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $plain, $rules, PREG_SET_ORDER);
        $fields = 0;
        foreach ($rules as [, $selector, $body]) {
            if (preg_match('/\b(input|select|textarea)\b|side-find|tb-search|sm-list|po-box|aj-cell|show-select/', $selector) !== 1
                || preg_match_all('/border(?:-[a-z]+)*-radius: ([^;]+);/', $body, $r) === 0) {
                continue;
            }
            foreach ($r[1] as $v) {
                $fields++;
                foreach (preg_split('/\s+/', trim($v)) ?: [] as $part) {
                    self::assertContains($part, ['0', '50%', 'var(--r-8)', 'var(--r-10)', 'var(--r-pill)'], 'a field\'s corner at most 4 px: ' . trim($selector) . ' ' . $v);
                }
            }
        }
        self::assertGreaterThan(10, $fields, 'the field rules were found');
    }

    /**
     * The saved order's More (PV19): the order PDF, then right after it the same order without prices (the owner, 18 Nov 2026: "I can
     * choose which I need from the drop down"; docs/decisions.md PL4), for everyone who sees the order; neither is ever the main step.
     */
    public function testTheOrderPdfWithoutPricesIsUnderMoreRightAfterTheOrderPdf(): void
    {
        $none = ['approve' => false, 'withdraw' => false, 'send' => false, 'copy' => false, 'amend' => false, 'close' => false, 'reopen' => false, 'cancel' => false];
        self::assertSame([null, ['pdf', 'pdf_items']], \CW\Ui\Controller\PurchaseOrdersController::actions($none, 'draft', false, false), 'who only looks');
        [$main, $more] = \CW\Ui\Controller\PurchaseOrdersController::actions(['send' => true, 'copy' => true, 'amend' => true, 'cancel' => true] + $none, 'approved', true, true);
        self::assertSame('send', $main);
        self::assertSame(['receive', 'invoice', 'pdf', 'pdf_items', 'copy', 'amend', 'cancel'], $more);
        foreach (['pdf_items', 'pdf_items_hold', 'pdf_items_draft'] as $key) {
            self::assertStringContainsString('items only, no prices', Words::ORDER[$key], $key);
        }
        $action = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Ui/views/po_action.php');
        self::assertStringContainsString("/ui/purchasing/orders/' . \$doc->id . '/items.pdf'", $action);
        self::assertSame(1, substr_count($action, 'data-key-print'), 'Ctrl+P stays the order PDF\'s');
    }

    /**
     * The words a block of the script reads off its page (bond_words.php, bond_scan.php) are attributes of one element that shows nothing itself: none
     * of their names may be one the script looks for on any page ("[data-ticked]" is the count sheet's "N ticked": it wrote a 0 over the Allow items list).
     */
    public function testNoWordOfTheBondPagesIsAnAttributeTheScriptLooksForAnywhere(): void
    {
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/public/ui/assets/app.js');
        preg_match_all("/querySelector(?:All)?\\('\\[(data-[a-z-]+)\\]/", $js, $m);
        $looked = array_diff(array_unique($m[1]), ['data-bond-words', 'data-bond-scan']); // the two elements themselves
        self::assertContains('data-ticked', $looked, 'the count sheet\'s own');
        foreach (['bond_words.php', 'bond_scan.php'] as $view) {
            preg_match_all('/\s(data-[a-z-]+)(?==|\s|>|<)/', (string) file_get_contents($root . '/src/Ui/views/' . $view), $m);
            self::assertGreaterThan(5, count($m[1]), $view);
            self::assertSame([], array_values(array_intersect($m[1], $looked)), $view);
        }
    }

    /**
     * The labels of many places (CW-1329; docs/decisions.md BW74): the block "bond-labels" of the script sends the ticks as the one short field `places`
     * (tests/Integration/Bond/BondLabelsManyTest.php writes the same rule and reads the answers), and ticks many boxes with one update at the end.
     */
    public function testTheTicksOfManyLabelsTravelAsOneShortField(): void
    {
        $root = dirname(__DIR__, 2);
        $js = (string) file_get_contents($root . '/public/ui/assets/app.js');
        self::assertSame(1, preg_match('/\/\/ ==== bond-labels .*?\/\/ ==== end bond-labels/s', $js, $m), 'one block');
        $block = $m[0];
        // on sending only, from the form's own data: the boxes stay as they are (still ticked after the download); whatever button is pressed, so that a
        // bay's labels refused (a wrong first sticker) come back with the ticks too
        self::assertStringContainsString("form.addEventListener('formdata', function (ev) {", $block);
        self::assertStringContainsString("ev.formData.delete('place[]');", $block);
        self::assertStringContainsString("if (ids.length > 0) {\n        ev.formData.append('places', ranges(ids));", $block);
        self::assertStringNotContainsString('preventDefault', $block, 'the form is sent by the browser, as without the script');
        // a browser that does not know that event (it would send every tick as place[]): the page as it is without the script, no box that ticks hundreds
        self::assertStringContainsString("if (!print || !window.FormDataEvent) {\n      return;", $block);
        // rising numbers (10 after 9), and only neighbours are joined
        self::assertStringContainsString(".map(Number).sort(function (a, b) { return a - b; })", $block);
        self::assertStringContainsString('if (last && id === last[1] + 1) {', $block);
        // many at once: a split level is left to a hand, the count once after the last box; asked for again when the browser puts ticks back (Back, a reload)
        self::assertSame(1, preg_match("/var set = function \\(list, on\\) \\{\\n      each\\(list, function \\(b\\) \\{([^\\n]*)\\}\\);\\n      update\\(\\);\\n    \\};/", $block, $set));
        self::assertSame("if (!on || !b.hasAttribute('data-hand')) { b.checked = on; }", trim($set[1]));
        self::assertStringContainsString("window.addEventListener('pageshow', update);", $block);
        self::assertStringContainsString('.indeterminate = ', $block);
        // its words are the page's, under names no other block looks for ("[data-ticked]" is the count sheet's)
        $view = (string) file_get_contents($root . '/src/Ui/views/bond_places.php');
        preg_match_all("/querySelector(?:All)?\\('\\[(data-[a-z-]+)\\]/", str_replace($block, '', $js), $looked);
        foreach (['data-tick-all', 'data-untick-all', 'data-ticked-n', 'data-tick-bay', 'data-hand', 'data-tick-note'] as $name) {
            self::assertMatchesRegularExpression('/\s' . $name . '(?=[=<\s])/', $view, $name);
            self::assertStringContainsString("'" . $name . "'", $block, $name);
            self::assertNotContains($name, $looked[1], $name);
        }
        // a finger's height on a phone and a touch screen; on the cards the bay's box has its words in sight
        $css = (string) file_get_contents($root . '/public/ui/assets/app.css');
        self::assertStringContainsString('@media (max-width: 699.98px), (pointer: coarse) { table.bond-places-table .bond-tick-bay { min-height: 44px; } }', $css);
        self::assertStringContainsString('table.stack.bond-places-table .bond-tick-bay > span { position: static;', $css);
    }
}
