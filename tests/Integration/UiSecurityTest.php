<?php

declare(strict_types=1);

namespace CW\Tests\Integration;

use CW\Tests\Support\UiTestCase;
use CW\Ui\Words;

/**
 * What keeps the staff screens safe (plan §11): every route needs a session and its role, every POST
 * needs a same-origin request and the CSRF token, every answer carries the hard headers, the two
 * assets are the only files served, and hostile text (product titles come from the internet) can
 * only ever appear as text.
 */
final class UiSecurityTest extends UiTestCase
{
    private const GETS = ['/ui', '/ui/', '/ui/review?queue=Key', '/ui/review?queue=pending', '/ui/review/listing/1', '/ui/items/1', '/ui/search', '/ui/search?q=abc', '/ui/password',
        '/ui/reference/company', '/ui/reference/company/edit', '/ui/reference/company/sample.pdf', '/ui/review/duplicates', '/ui/review/duplicates/1',
        '/ui/items/cards', '/ui/items/cards.csv', '/ui/items/cards/import', '/ui/items/1/card', '/ui/items/barcodes',
        '/ui/receiving', '/ui/receiving/template.csv', '/ui/receiving/1', '/ui/receiving/1/bench', '/ui/receiving/bench', '/ui/receiving/incidents',
        '/ui/stock/in', '/ui/stock/out/1', '/ui/stock/adjustments', '/ui/stock/transfers/1', '/ui/stock/releases', '/ui/stock/accounts',
        '/ui/stock/counts', '/ui/stock/counts/sheets', '/ui/stock/counts/sheets.csv', '/ui/stock/counts/differences', '/ui/stock/counts/1', '/ui/stock/counts/1/sheet.csv',
        '/ui/stock/counts/1/differences',
        '/ui/review/products', '/ui/review/products.csv', '/ui/review/products/1/map?channel=vpg', '/ui/review/new-variants', '/ui/review/new-variants.csv',
        '/ui/review/store', '/ui/review/batches/1',
        '/ui/stock/sales', '/ui/stock/sales.csv', '/ui/stock/sales/1', '/ui/stock/sales/dispatch', '/ui/stock/sales/returns', '/ui/stock/sales/returns.csv', // the last six: pack D
        // Pack F (PF5): Approvals › From the stores
        '/ui/queues/suspense', '/ui/queues/corrections', '/ui/queues/modes', '/ui/queues/oversold?status=all',
        '/ui/queues/suspense/items?q=mango', // Lines to place's item box (docs/decisions.md LQ5)
        '/ui/queues/corrections/confirm-all', '/ui/queues/corrections/confirm-all/1', // Confirm all ready: the check and done pages (docs/decisions.md CA4, CA8)
        // --- Pack G
        '/ui/purchasing/reorder/suppliers', '/ui/purchasing/reorder/low-stock',
        // --- end of Pack G
        '/ui/purchasing/orders/new', '/ui/purchasing/orders/products?q=pod', // PO on one page (docs/decisions.md PX1, PX8)
        '/ui/purchasing/orders/fetch?supplier=1', '/ui/purchasing/invoices/fetch?supplier=1', // Fetch items (docs/decisions.md RF10)
        '/ui/items/families/1/find?q=pod', // a family's picker (docs/decisions.md FP3)
        '/ui/receiving/1/products?q=pod', // a delivery's scan box (docs/decisions.md GW3)
        ];
    private const POSTS = ['/ui/logout', '/ui/password', '/ui/review/listing/1/decide', '/ui/review/decision/1/approve', '/ui/review/decision/1/withdraw', '/ui/review/bulk',
        '/ui/reference/company', '/ui/reference/company/confirm', '/ui/reference/company/reviews/1/approve', '/ui/reference/company/reviews/1/reject',
        '/ui/review/duplicates/1/decide', '/ui/review/duplicates/1/split', '/ui/items/1/card', '/ui/items/1/card/accept', '/ui/items/1/card/confirm',
        '/ui/items/1/barcodes', '/ui/items/1/barcodes/remove', '/ui/items/1/barcodes/units', '/ui/items/cards/import', '/ui/items/barcodes/1/decide',
        '/ui/receiving', '/ui/receiving/1/lines', '/ui/receiving/1/copy', '/ui/receiving/1/import', '/ui/receiving/1/files', '/ui/receiving/1/bench', '/ui/receiving/1/post',
        '/ui/receiving/1/cancel', '/ui/receiving/1/reverse', '/ui/receiving/1/invoice', '/ui/receiving/incidents/1', '/ui/items/1/selling-mode',
        '/ui/stock/in', '/ui/stock/in/1/add', '/ui/stock/out/1/post', '/ui/stock/adjustments/1/lines', '/ui/stock/transfers/1/reverse', '/ui/stock/releases/1/details',
        '/ui/stock/accounts/1/payments', '/ui/stock/accounts/payments/1/reverse', '/ui/review/products/bulk', '/ui/review/products/bulk/apply',
        '/ui/stock/counts', '/ui/stock/counts/1/lines', '/ui/stock/counts/1/scan', '/ui/stock/counts/1/add', '/ui/stock/counts/1/upload', '/ui/stock/counts/1/recount',
        '/ui/stock/counts/1/as-counted', '/ui/stock/counts/1/post', '/ui/stock/counts/1/cancel', '/ui/stock/counts/1/reverse',
        '/ui/stock/counts/differences/line/1/1', '/ui/stock/counts/differences/review/1',
        // Pack F (PF5)
        '/ui/queues/suspense/1/pick', '/ui/queues/suspense/1/dismiss', '/ui/queues/corrections/1/confirm', '/ui/queues/corrections/1/dismiss',
        '/ui/queues/modes/1/accept', '/ui/queues/modes/1/dismiss', '/ui/queues/oversold/1/handle', '/ui/queues/oversold/1/note',
        '/ui/queues/corrections/confirm-all', // Confirm all ready: the press (docs/decisions.md CA5)
        // --- Pack G
        '/ui/purchasing/reorder/suppliers', '/ui/purchasing/reorder/low-stock', '/ui/purchasing/reorder/refresh', '/ui/purchasing/reorder/later',
        // --- end of Pack G
        '/ui/purchasing/orders', '/ui/purchasing/orders/1/lines', // PO on one page (docs/decisions.md PX2)
        '/ui/items/families/1/pick', // a family's picker (docs/decisions.md FP4)
        '/ui/purchasing/orders/1/live', // who is here on a draft order: the poll (docs/decisions.md LV3)
        '/ui/purchasing/orders/1/live/line', '/ui/purchasing/orders/1/live/header', // each box saved by itself (docs/decisions.md LS10)
        ];

    public function testEveryScreenNeedsASignIn(): void
    {
        $web = $this->browser();
        // The sign-in page leads back to the page asked for (behaviour item 1): not Home (the default), the sign-in pages or a download.
        $noBack = ['/ui', '/ui/', '/ui/password', '/ui/reference/company/sample.pdf', '/ui/items/cards.csv', '/ui/receiving/template.csv', '/ui/review/products.csv',
            '/ui/review/new-variants.csv', '/ui/stock/counts/sheets.csv', '/ui/stock/counts/1/sheet.csv', '/ui/stock/sales.csv', '/ui/stock/sales/returns.csv'];
        foreach (self::GETS as $path) {
            $r = $web->get($path);
            self::assertSame(303, $r->status, $path);
            self::assertSame(in_array($path, $noBack, true) ? '/ui/login' : '/ui/login?back=' . rawurlencode($path), $r->location(), $path);
            self::assertHardened($r, $path);
            self::assertStringNotContainsString('Dashboard', $r->body, $path);
        }
        foreach (self::POSTS as $path) {
            $r = $web->post($path, ['csrf' => 'x', 'action' => 'link']);
            if (str_ends_with($path, '/live')) { // the poll of the page's script: told in JSON, never a redirect (docs/decisions.md LV3)
                self::assertSame(401, $r->status, "POST {$path}");
                self::assertSame('{"signed_out":true}', trim($r->body), "POST {$path}");
                continue;
            }
            self::assertSame(303, $r->status, "POST {$path}");
            // A form sent without a session is lost, and the sign-in page says so; signing out without one loses nothing.
            self::assertSame($path === '/ui/logout' ? '/ui/login' : '/ui/login?why=lost', $r->location(), "POST {$path}");
        }

        // A cookie nobody issued (or one that is not even a token) is the same as none, and is cleared.
        foreach (['A' . str_repeat('b', 42), 'short', str_repeat('x', 5000), '../../etc/passwd', "a\tb"] as $junk) {
            $stranger = $this->browser();
            $stranger->cookies['cw_session'] = $junk;
            $r = $stranger->get('/ui/');
            self::assertSame(303, $r->status, substr($junk, 0, 20));
            self::assertSame('/ui/login', $r->location());
            self::assertStringContainsString('cw_session=;', (string) $r->setCookie('cw_session'));
        }
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM staff_session'));
    }

    public function testUnknownPagesAreNotFoundAndWrongMethodsAreRefused(): void
    {
        $web = $this->signIn($this->uiUser('mapper'));
        foreach (['/ui/nope', '/ui/review/listing/abc', '/ui/review/listing/0', '/ui/review/listing/-1', '/ui/review/listing/1.5', '/ui/items/0', '/ui/items/1/x',
            '/ui/review/listing/99999', '/ui/items/99999', '/ui/review/listing/99999999999999999999999', '/ui/loginx',
            '/ui/review/products/0/map', '/ui/review/products/abc/map', '/ui/review/products/99999/map', '/ui/review/products/1', '/ui/review/productsx',
            '/ui/review/new-variantsx', '/ui/review/new-variants/1', '/ui/review/new-variants.csvx'] as $path) {
            $r = $web->get($path);
            self::assertSame(404, $r->status, $path);
            self::assertHardened($r, $path);
        }
        self::assertSame(404, $web->get('/ui/review', ['queue' => 'Nonsense'])->status);
        $overview = $web->get('/ui/review');
        self::assertSame([200, null], [$overview->status, $overview->location()], 'no queue named: the "By store" overview (U107)');
        self::assertHardened($overview, '/ui/review');

        $r = $web->post('/ui/search', ['csrf' => $this->token($web)]);
        self::assertSame(405, $r->status);
        self::assertSame('GET', $r->header('allow'));
        $r = $web->get('/ui/review/listing/1/decide');
        self::assertSame(405, $r->status);
        self::assertSame('POST', $r->header('allow'));
        self::assertSame(405, $web->send('PUT', '/ui/', 'x=1', ['Content-Type' => 'application/x-www-form-urlencoded'])->status);
        // By Item's bulk forms (U123-U130) are forms: a GET of either is not a page.
        foreach (['/ui/review/products/bulk', '/ui/review/products/bulk/apply'] as $path) {
            $r = $web->get($path);
            self::assertSame([405, 'POST'], [$r->status, $r->header('allow')], $path);
        }
        self::assertSame(405, $web->send('DELETE', '/ui/items/1', null)->status);

        // Odd shapes of parameters are answered, never a 500.
        foreach ([['/ui/review', ['queue' => ['Key']]], ['/ui/search', ['q' => ['a', 'b']]], ['/ui/review', ['queue' => 'Key', 'page' => '-3', 'min' => 'x', 'channel' => ['x']]],
            ['/ui/review', ['queue' => 'Key', 'page' => '999999999999999999999']], ['/ui/search', ['q' => str_repeat('é', 2000)]],
            // By Item (U113-U122): its filter, search, page and "came back from" marker, and the picker's store.
            ['/ui/review/products', ['cov' => ['every'], 'q' => ['a', 'b'], 'page' => ['2'], 'at' => ['1']]],
            ['/ui/review/products', ['cov' => 'missing-nosuchstore', 'page' => '-3']], ['/ui/review/products', ['page' => '999999999999999999', 'at' => '-1']],
            ['/ui/review/products.csv', ['cov' => ['x'], 'q' => str_repeat('é', 2000)]],
            ['/ui/review/products/1/map', ['channel' => ['vpg'], 'q' => ['x'], 'page' => '-1']], ['/ui/review/products/1/map', ['channel' => 'nosuchstore']],
            ['/ui/review/listing/1', ['via' => ['product'], 'product' => ['1'], 'channel' => ['x'], 'cov' => ['y'], 'lq' => ['z']]],
            // A search with no usable word (white space that is not ASCII, bytes that are not UTF-8): it finds nothing.
            ['/ui/review/products', ['q' => "\u{00A0}"]], ['/ui/review/products', ['q' => "\u{3000}", 'cov' => 'suggested']], ['/ui/review/products', ['q' => "\x0C", 'at' => '1']],
            ['/ui/review/products', ['q' => "\xFF", 'cov' => 'every']], ['/ui/review/products', ['q' => "caf\xE9", 'page' => '2']],
            ['/ui/review/products.csv', ['q' => "\u{00A0}"]], ['/ui/review/products.csv', ['q' => "\xFF"]], ['/ui/review/products.csv', ['q' => "caf\xE9", 'cov' => 'suggested']],
            ['/ui/review/products/1/map', ['channel' => 'vpg', 'q' => "\u{3000}", 'lq' => "\xFF"]], ['/ui/review/products/1/map', ['channel' => 'vpg', 'q' => "caf\xE9", 'page' => '2']],
            ['/ui/review/listing/1', ['via' => 'product', 'product' => '1', 'channel' => 'vpg', 'lq' => "\xFF", 'pq' => "\u{00A0}", 'pp' => '-1']],
            ['/ui/review/listing/1', ['via' => 'product', 'product' => '1', 'channel' => 'vpg', 'pq' => ['a'], 'pp' => ['2']]],
            // New Variants (U131-U138): its store, period, state, search and page, and its CSV.
            ['/ui/review/new-variants', ['channel' => ['x'], 'period' => ['7'], 'state' => ['all'], 'q' => ['a', 'b'], 'page' => ['2'], 'all' => ['1']]],
            ['/ui/review/new-variants', ['channel' => 'nosuchstore', 'period' => 'all']], ['/ui/review/new-variants', ['period' => '-3', 'page' => '999999999999999999']],
            ['/ui/review/new-variants', ['q' => "\xFF", 'state' => 'all']], ['/ui/review/new-variants', ['q' => "caf\xE9", 'period' => "\xFF", 'state' => "\xFF"]],
            ['/ui/review/new-variants', ['q' => "\u{00A0}", 'page' => '-1']], ['/ui/review/new-variants.csv', ['channel' => ['x'], 'q' => str_repeat('é', 2000)]],
            ['/ui/review/new-variants.csv', ['q' => "\xFF", 'period' => 'all', 'state' => 'all']]] as [$path, $query]) {
            $r = $web->get($path, $query);
            self::assertLessThan(500, $r->status, $path . ' ' . json_encode($query) . ' ' . $r->describe());
        }
        // By Item's bulk forms (U123-U130), with the person's own token: lists where one value is expected, bytes that are not
        // UTF-8, huge values and numbers that name nothing are refused in words (4xx), and nothing is written.
        $token = 'csrf=' . rawurlencode($this->token($web));
        foreach ([
            ['/ui/review/products/bulk', 'action[]=link&on[]=x&pick_1[]=1&cells_1[]=1.1.1'],
            ['/ui/review/products/bulk', 'action=link&on=%FF%FE&pick_1=1&cells_1=1.1.1'],
            ['/ui/review/products/bulk', 'action=link&pick_1=1&cells_1=%FF'],
            ['/ui/review/products/bulk', 'action=link&pick_1=1&cells_1=' . str_repeat('9', 5000) . '&q=%C2%A0&cov[]=x&page=-1&n[]=5'],
            ['/ui/review/products/bulk', 'action=link&pick_99999=1&cells_99999=99999.1.0&on=nosuchstore'],
            ['/ui/review/products/bulk', 'action=unlink&pick_1=1&cells_1=1.1.1'],
            ['/ui/review/products/bulk/apply', 'action=link&row_1[]=x&on[]=y&ticked[]=1'],
            ['/ui/review/products/bulk/apply', 'action=reject&row_1=%FF&ticked=%FF&q=%FF'],
            ['/ui/review/products/bulk/apply', 'action=link&row_1=' . str_repeat('1', 5000)],
            ['/ui/review/products/bulk/apply', 'action=link&row_99999=1.1.1.1&on=nosuchstore'],
            ['/ui/review/products/bulk/apply', 'action=ignore&row_1=1.1.1.1&reason=x'],
            // Numbers beyond their column (INT UNSIGNED): refused before anything is written, on By Item's forms and on the lists'.
            ['/ui/review/products/bulk', 'action=link&pick_1=1&cells_1=4294967296.1.0'],
            ['/ui/review/products/bulk', 'action=link&pick_1=1&cells_1=1.1.4294967296'],
            ['/ui/review/products/bulk/apply', 'action=link&row_4294967296=1.1.0.1'],
            ['/ui/review/products/bulk/apply', 'action=link&row_1=1.1.9999999999.1'],
            ['/ui/review/bulk', 'source=review&queue=Key&action=link&pick_4294967296=1&ver_4294967296=0&prop_4294967296='],
            ['/ui/review/bulk', 'source=store&action=unignore&pick_1=1&ver_1=4294967296&prop_1='],
        ] as [$path, $body]) {
            $r = $web->send('POST', $path, $token . '&' . $body, ['Content-Type' => 'application/x-www-form-urlencoded']);
            self::assertGreaterThanOrEqual(400, $r->status, $path . ' ' . substr($body, 0, 80) . ' ' . $r->describe());
            self::assertLessThan(500, $r->status, $path . ' ' . substr($body, 0, 80) . ' ' . $r->describe());
            self::assertHardened($r, $path);
        }
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM mapping_batch'));
    }

    public function testEachRouteChecksTheRoleOfThePerson(): void
    {
        $site = $this->site('vpg');
        $sku = $this->item('legacy', 1, 'Target');
        $listing = $this->queued($site, 'V1', 'Key', $sku, ['product_title' => 'A title', 'units_30d' => 5]);
        $conflict = $this->queued($site, 'V2', 'Conflict', $sku, ['product_title' => 'Conflicting', 'units_30d' => 4]);
        $decider = $this->staffUser('mapper');
        $pending = $this->decide($decider, 'link', $this->profiled($site, 'V3', ['product_title' => 'Two people']), ['sku_id' => $sku, 'units_per_item' => 3])['decision_id'];

        $base = $this->decisions();
        $viewer = $this->signIn($this->uiUser('viewer'));
        $mapper = $this->signIn($this->uiUser('mapper'));
        $lead = $this->signIn($this->uiUser('mapping_lead'));

        // A viewer looks but cannot decide: no form on the page, 403 on the POST.
        $page = $viewer->get('/ui/review/listing/' . $listing);
        self::assertSame(200, $page->status);
        self::assertFalse($page->hasForm('/decide'));
        self::assertStringContainsString(Words::LISTING['look_only'], $page->text(), 'jobs, not role codes (F229)');
        self::assertStringNotContainsString(Words::LISTING['pick_other'], $page->text(), 'no product search for a person who only looks');
        $token = $this->token($viewer);
        $r = $viewer->post("/ui/review/listing/{$listing}/decide", ['csrf' => $token, 'action' => 'link', 'sku_id' => (string) $sku, 'units_per_item' => '1', 'expected_map_version' => '1']);
        self::assertSame(403, $r->status);
        self::assertSame('role_not_allowed', $r->errorCode());
        $r = $viewer->post("/ui/review/decision/{$pending}/withdraw", ['csrf' => $token]);
        self::assertSame(403, $r->status);
        self::assertSame('role_not_allowed', $r->errorCode());
        $r = $viewer->post("/ui/review/decision/{$pending}/approve", ['csrf' => $token]);
        self::assertSame(403, $r->status);
        self::assertSame('lead_required', $r->errorCode());
        self::assertSame(200, $viewer->get('/ui/review', ['queue' => 'pending'])->status, 'a viewer may look at the second-approval list');
        self::assertSame(200, $viewer->get('/ui/search', ['q' => 'title'])->status);

        // A mapper decides but cannot approve.
        $r = $mapper->post("/ui/review/decision/{$pending}/approve", ['csrf' => $this->token($mapper)]);
        self::assertSame(403, $r->status);
        self::assertSame('lead_required', $r->errorCode());
        $list = $mapper->get('/ui/review', ['queue' => 'pending']);
        self::assertStringNotContainsString('>' . Words::PENDING['approve'] . '<', $list->body, 'no approve button for a mapper');
        self::assertStringContainsString(Words::PENDING['wait'], $list->text());

        // A Conflict proposal is for a lead: no form for the mapper, refused if forced, a form for the lead.
        $page = $mapper->get('/ui/review/listing/' . $conflict);
        self::assertFalse($page->hasForm('/decide'));
        self::assertStringContainsString(Words::LISTING['lead_only'], $page->text());
        $r = $mapper->post("/ui/review/listing/{$conflict}/decide", ['csrf' => $this->token($mapper), 'action' => 'link', 'sku_id' => (string) $sku, 'units_per_item' => '1', 'expected_map_version' => (string) $this->version($conflict)]);
        self::assertSame(403, $r->status);
        self::assertStringContainsString(Words::MATCH_ERROR['lead_required'], $r->text(), 'the service\'s refusal in words, by its code');
        self::assertSame('suggested', $this->link($conflict)['status']);
        self::assertTrue($lead->get('/ui/review/listing/' . $conflict)->hasForm('/decide'));
        self::assertStringContainsString('>' . Words::PENDING['approve'] . '<', $lead->get('/ui/review', ['queue' => 'pending'])->body);

        self::assertSame($base, $this->decisions(), 'nothing was decided by any of the refusals');
        self::assertSame('suggested', $this->link($listing)['status']);
    }

    public function testEveryFormNeedsItsOwnSessionsToken(): void
    {
        $site = $this->site('vpg');
        $sku = $this->item('legacy', 1);
        $listing = $this->queued($site, 'V1', 'Key', $sku, ['units_30d' => 5]);
        $mine = $this->signIn($this->uiUser('mapper'));
        $theirs = $this->signIn($this->uiUser('mapper'));
        // The answer is the button pressed (docs/decisions.md W12.1): Same item, as a browser sends it.
        self::assertSame(['link'], $mine->get('/ui/review/listing/' . $listing, ['queue' => 'Key'])->buttons('/decide', 'action', true));
        $form = $this->decideForm($mine, $listing, ['queue' => 'Key']) + ['action' => 'link'];
        $base = $this->decisions();
        self::assertSame('link', $form['action']);
        $theirToken = $this->token($theirs);
        $loginToken = $this->loginFields($this->browser())['csrf'];

        $bad = [
            'no token' => array_diff_key($form, ['csrf' => 1]),
            'empty token' => ['csrf' => ''] + $form,
            'made-up token' => ['csrf' => 'x'] + $form,
            'array token' => ['csrf' => ['a']] + $form,
            "another person's token" => ['csrf' => $theirToken] + $form,
            "the login form's token" => ['csrf' => $loginToken] + $form,
            'token with junk' => ['csrf' => $form['csrf'] . 'x'] + $form,
            'token cut short' => ['csrf' => substr($form['csrf'], 0, -1)] + $form,
        ];
        foreach ($bad as $what => $fields) {
            $r = $mine->send('POST', "/ui/review/listing/{$listing}/decide", http_build_query($fields), ['Content-Type' => 'application/x-www-form-urlencoded']);
            self::assertSame(403, $r->status, $what);
            self::assertSame('csrf', $r->errorCode(), $what);
            self::assertSame($base, $this->decisions(), $what);
            self::assertSame('suggested', $this->link($listing)['status'], $what);
        }
        // The same goes for the other forms.
        self::assertSame(403, $mine->post('/ui/password', ['current' => 'x', 'new' => str_repeat('n', 14), 'again' => str_repeat('n', 14)])->status);
        self::assertSame(403, $mine->post('/ui/logout', ['csrf' => $theirToken])->status);
        self::assertSame(200, $mine->get('/ui/')->status, 'still signed in');

        // The right token works, and the person's token is the same on every page of the session.
        self::assertSame($form['csrf'], $this->token($mine));
        self::assertNotSame($form['csrf'], $theirToken, 'a token belongs to one session');
        $r = $mine->post("/ui/review/listing/{$listing}/decide", $form);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame('mapped', $this->link($listing)['status']);
    }

    public function testTheLoginFormIsProtectedByItsOwnCookie(): void
    {
        $user = $this->uiUser('mapper');
        $a = $this->browser();
        $fields = $this->loginFields($a);
        $good = ['email' => $user['email'], 'password' => $user['password'], 'code' => self::code($user['secret'])];

        // No pre-login cookie at all (a form posted from somewhere else).
        $b = $this->browser();
        $r = $b->post('/ui/login', $good + ['csrf' => $fields['csrf']]);
        self::assertSame(403, $r->status);
        // A cookie of its own, but the token of another browser's form.
        $c = $this->browser();
        $this->loginFields($c);
        self::assertSame(403, $c->post('/ui/login', $good + ['csrf' => $fields['csrf']])->status);
        // A session-style token is no login token, and vice versa.
        self::assertSame(403, $a->post('/ui/login', $good + ['csrf' => 'x'])->status);
        self::assertSame(403, $a->post('/ui/login', $good)->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM staff_session'));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM login_attempt'), 'a forged form is not a login attempt');

        // The genuine form, right code: in.
        self::assertSame(303, $a->post('/ui/login', $good + ['csrf' => $fields['csrf']])->status);
        // The token of the pre-login cookie does not work as a session token afterwards.
        $signed = $this->token($a);
        self::assertNotSame($fields['csrf'], $signed);
        self::assertSame(403, $a->post('/ui/logout', ['csrf' => $fields['csrf']])->status);
    }

    public function testAPostFromAnotherSiteIsRefusedEvenWithAValidToken(): void
    {
        $site = $this->site('vpg');
        $sku = $this->item('legacy', 1);
        $listing = $this->queued($site, 'V1', 'Key', $sku, ['units_30d' => 5]);
        $web = $this->signIn($this->uiUser('mapper'));
        $form = $this->decideForm($web, $listing, ['queue' => 'Key']) + ['action' => 'link']; // its Same item (W12.1)
        $base = $this->decisions();
        $path = "/ui/review/listing/{$listing}/decide";

        $foreign = [
            'Origin from another site' => ['Origin' => 'http://evil.example'],
            'Origin with another port' => ['Origin' => 'http://cw-ui.staging.invalid:81'],
            'Origin of a look-alike host' => ['Origin' => 'http://cw-ui.staging.invalid.evil.example'],
            'Origin "null" (sandboxed frame)' => ['Origin' => 'null'],
            'Sec-Fetch-Site cross-site' => ['Sec-Fetch-Site' => 'cross-site'],
            'Sec-Fetch-Site same-site' => ['Sec-Fetch-Site' => 'same-site'],
            'Origin ok but Sec-Fetch-Site cross-site' => ['Origin' => 'http://cw-ui.staging.invalid', 'Sec-Fetch-Site' => 'cross-site'],
        ];
        foreach ($foreign as $what => $headers) {
            $r = $web->post($path, $form, $headers);
            self::assertSame(403, $r->status, $what);
            self::assertSame('csrf', $r->errorCode(), $what);
            self::assertSame($base, $this->decisions(), $what);
        }
        $r = $this->browser();
        $login = $this->loginFields($r);
        self::assertSame(403, $r->post('/ui/login', ['email' => 'a@b.invalid', 'password' => 'x', 'code' => '123456', 'csrf' => $login['csrf']], ['Origin' => 'http://evil.example'])->status);
        self::assertSame(0, self::auditCount('login.fail'), 'a cross-site post is refused before it counts as a failed sign-in');

        // A browser that says "same origin" (or a navigation typed by the person: none) is fine.
        $ok = $web->post($path, $form, ['Origin' => 'http://cw-ui.staging.invalid', 'Sec-Fetch-Site' => 'same-origin']);
        self::assertSame(303, $ok->status, $ok->describe());
        self::assertSame($base + 1, $this->decisions());
    }

    /**
     * PO on one page over Apache + php-fpm (docs/decisions.md PX1-PX4, PX8): the page and the product box's choices carry the hard headers;
     * its one form is refused without the session's token or from another site, and nothing is made; sent right, twice, it makes one draft.
     */
    public function testThePurchaseOrdersOnePageOverHttp(): void
    {
        $buyerUser = $this->uiUser('buyer');
        $sup = new \CW\Suppliers\Suppliers(self::$db);
        $buyer = \CW\Caller::staff($buyerUser['id']);
        $s = $sup->create($buyer, ['name' => 'Http Supplies', 'address_line1' => '2 Mill Lane', 'postcode' => 'M1 1AA', 'email' => 'sales@http.example',
            'payment_terms' => '30 days', 'dd_checked_on' => gmdate('Y-m-d', time() - 7 * 86400), 'dd_checked_by' => (string) $buyerUser['id'],
            'dd_next_review_on' => gmdate('Y-m-d', time() + 365 * 86400)]);
        $sku = (int) self::$db->insert("INSERT INTO sku (name) VALUES ('Http pod 2ml')");
        self::$db->exec('UPDATE sku SET code = ? WHERE id = ?', [sprintf('CW-%06d', $sku), $sku]);
        $web = $this->signIn($buyerUser);
        $page = $web->get('/ui/purchasing/orders/new');
        self::assertSame(200, $page->status, $page->describe());
        self::assertHardened($page, 'the new order\'s page');
        $choices = $web->get('/ui/purchasing/orders/products', ['supplier' => (string) $s['id'], 'q' => 'Http pod']);
        self::assertSame(200, $choices->status, $choices->describe());
        self::assertHardened($choices, 'the product box\'s choices');
        self::assertStringContainsString('data-po-fragment', $choices->body);
        $form = ['supplier_id' => (string) $s['id'], 'q' => sprintf('CW-%06d', $sku), 'action' => 'add'] + $page->form('/ui/purchasing/orders');
        $orders = static fn (): int => (int) self::$db->value("SELECT COUNT(*) FROM document WHERE doc_type = 'PO'");
        foreach (['no token' => array_diff_key($form, ['csrf' => 1]), 'made-up token' => ['csrf' => 'x'] + $form] as $what => $fields) {
            $r = $web->post('/ui/purchasing/orders', $fields);
            self::assertSame([403, 'csrf'], [$r->status, $r->errorCode()], $what);
        }
        $r = $web->post('/ui/purchasing/orders', $form, ['Origin' => 'http://evil.example']);
        self::assertSame([403, 'csrf'], [$r->status, $r->errorCode()], 'from another site');
        self::assertSame(0, $orders());
        $r = $web->post('/ui/purchasing/orders', $form);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame($r->header('location'), $web->post('/ui/purchasing/orders', $form)->header('location'), 'sent twice: one draft');
        self::assertSame(1, $orders());
    }

    /**
     * The poll of a draft order over Apache + php-fpm (the live drafts plan, step 3; docs/decisions.md LV3, LV4): JSON with the hard headers for
     * a person who may look at orders; refused without the session's token, from another site, or to a person who may not look at orders
     * (nothing of the draft in the answer); passive: it leaves the session's last activity as it was unless it says active=1.
     * Tests/Integration/UiKernel/LivePresenceScreensTest drives the same in every slot.
     */
    public function testThePollOfADraftOrderOverHttp(): void
    {
        $key = 'live.mode';
        $was = (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"presence\"' AS JSON) WHERE setting_key = ?", [$key]);
        try {
            $buyerUser = $this->uiUser('buyer');
            $sup = new \CW\Suppliers\Suppliers(self::$db);
            $buyer = \CW\Caller::staff($buyerUser['id']);
            $s = $sup->create($buyer, ['name' => 'Http Live Supplies', 'address_line1' => '2 Mill Lane', 'postcode' => 'M1 1AA', 'email' => 'sales@live.example',
                'payment_terms' => '30 days', 'dd_checked_on' => gmdate('Y-m-d', time() - 7 * 86400), 'dd_checked_by' => (string) $buyerUser['id'],
                'dd_next_review_on' => gmdate('Y-m-d', time() + 365 * 86400)]);
            $s = $sup->requestActivation($buyer, (int) $s['id'], (int) $s['version']);
            $task = (int) self::$db->value("SELECT id FROM review_task WHERE subject_type = 'supplier' AND subject_id = ? AND state = 'open'", [(int) $s['id']]);
            $sup->approve(\CW\Caller::staff($this->uiUser('reviewer')['id']), $task, null);
            $id = (new \CW\PurchaseOrders\PurchaseOrders(self::$db, new \CW\Documents\Documents(self::$db, \CW\Documents\DocumentHandlers::all(self::$db))))
                ->createDraft($buyer, (int) $s['id'], [])->id;
            $web = $this->signIn($buyerUser);
            $csrf = $this->token($web);
            $path = "/ui/purchasing/orders/{$id}/live";
            $fields = ['csrf' => $csrf, 'tab' => 'abcdef0123456789', 'focus' => 'h:note', 'state' => 'active', 'typing' => '0'];
            foreach (['no token' => array_diff_key($fields, ['csrf' => 1]), 'made-up token' => ['csrf' => 'x'] + $fields] as $what => $f) {
                $r = $web->post($path, $f);
                self::assertSame([403, 'csrf'], [$r->status, $r->errorCode()], $what);
            }
            $r = $web->post($path, $fields, ['Origin' => 'http://evil.example']);
            self::assertSame([403, 'csrf'], [$r->status, $r->errorCode()], 'from another site');
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM draft_presence'));
            $session = hash('sha256', (string) $web->cookies['cw_session']);
            self::$db->exec('UPDATE staff_session SET last_seen_at = NOW(6) - INTERVAL 600 SECOND WHERE id = ?', [$session]);
            $seen = (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$session]);
            $r = $web->post($path, $fields);
            self::assertSame(200, $r->status, $r->describe());
            self::assertSame('application/json; charset=utf-8', $r->header('content-type'));
            self::assertHardened($r, 'the poll');
            self::assertSame(['draft', 'presence', []], array_values(array_intersect_key(json_decode($r->body, true, 8, JSON_THROW_ON_ERROR),
                ['status' => 0, 'mode' => 0, 'here' => 0])));
            self::assertSame($seen, (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$session]), 'passive');
            self::assertSame(200, $web->post($path, ['active' => '1'] + $fields)->status);
            self::assertGreaterThan($seen, (string) self::$db->value('SELECT last_seen_at FROM staff_session WHERE id = ?', [$session]), 'active=1');
            $mapper = $this->signIn($this->uiUser('mapper'));
            $r = $mapper->post($path, ['csrf' => $this->token($mapper), 'tab' => '0123456789abcdef']);
            self::assertSame(403, $r->status, $r->describe());
            self::assertStringNotContainsString('"here"', $r->body);
            self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM draft_presence'));
        } finally {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$was, $key]);
        }
    }

    public function testEveryAnswerCarriesTheHardHeaders(): void
    {
        $user = $this->uiUser('mapper');
        $anon = $this->browser();
        $web = $this->signIn($user);
        $site = $this->site('vpg');
        $sku = $this->item('legacy', 1);
        $listing = $this->queued($site, 'V1', 'Key', $sku);

        $answers = [
            'login page' => $anon->get('/ui/login'),
            'failed login' => $this->attemptLogin($this->browser(), $user['email'], 'wrong', '000000'),
            'redirect to login' => $this->browser()->get('/ui/'),
            'dashboard' => $web->get('/ui/'),
            'queue' => $web->get('/ui/review', ['queue' => 'Key']),
            'listing' => $web->get('/ui/review/listing/' . $listing),
            'item' => $web->get('/ui/items/' . $sku),
            'search' => $web->get('/ui/search', ['q' => 'item']),
            '404 page' => $web->get('/ui/nothing'),
            '403 page' => $web->post('/ui/review/decision/1/approve', ['csrf' => $this->token($web)]),
            '405 page' => $web->get('/ui/review/listing/1/decide'),
            'stylesheet' => $anon->get('/ui/assets/app.css'),
            'script' => $anon->get('/ui/assets/app.js'),
            'missing asset' => $anon->get('/ui/assets/nope.css'),
        ];
        foreach ($answers as $what => $r) {
            self::assertHardened($r, $what);
            if (!in_array($what, ['stylesheet', 'script', 'missing asset'], true)) {
                self::assertSame('no-store', $r->header('cache-control'), "{$what}: pages are never cached");
                self::assertSame('same-origin', $r->header('cross-origin-opener-policy'), $what);
                self::assertSame('same-origin', $r->header('cross-origin-resource-policy'), $what);
            }
        }
        self::assertStringContainsString('text/html', (string) $answers['404 page']->header('content-type'));
        // Nothing on a page comes from another origin.
        foreach (['login page', 'dashboard', 'queue', 'listing', 'item', 'search'] as $what) {
            self::assertDoesNotMatchRegularExpression('#(?:src|href|action)\s*=\s*["\']?(?:https?:)?//#i', $answers[$what]->body, $what);
        }
    }

    public function testOnlyTheAssetsAreServedAndTheyRevalidate(): void
    {
        $web = $this->browser();
        $css = $web->get('/ui/assets/app.css');
        self::assertSame(200, $css->status);
        self::assertSame('text/css; charset=utf-8', $css->header('content-type'));
        self::assertSame('nosniff', $css->header('x-content-type-options'));
        self::assertNotSame('', $css->body);
        $js = $web->get('/ui/assets/app.js');
        self::assertSame(200, $js->status);
        self::assertSame('text/javascript; charset=utf-8', $js->header('content-type'));
        self::assertNotSame('', $js->body);
        self::assertStringNotContainsString('http://', $js->body . $css->body, 'no third-party URL in the assets');
        self::assertStringNotContainsString('https://', $js->body . $css->body);
        self::assertDoesNotMatchRegularExpression('/@import|url\(\s*[\'"]?(?:https?:)?\/\//i', $css->body);
        self::assertStringNotContainsString('eval(', $js->body);
        self::assertStringNotContainsString('innerHTML', $js->body, 'the script never builds markup from strings');
        // Design v5's icon sprite: same origin, an image (not a page), its own revalidation like the others.
        $svg = $web->get('/ui/assets/icons.svg');
        self::assertSame(200, $svg->status);
        self::assertSame('image/svg+xml', $svg->header('content-type'));
        self::assertSame('nosniff', $svg->header('x-content-type-options'));
        self::assertStringNotContainsString('<script', $svg->body);
        self::assertStringContainsString('url("icons.svg?v=', $css->body, 'the stylesheet draws the icons from the sprite');

        foreach ([[$css, '/ui/assets/app.css'], [$js, '/ui/assets/app.js'], [$svg, '/ui/assets/icons.svg']] as [$first, $path]) {
            $etag = (string) $first->header('etag');
            self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $etag);
            $again = $web->get($path, [], ['If-None-Match' => $etag]);
            self::assertSame(304, $again->status, $path);
            self::assertSame('', $again->body);
            self::assertSame($etag, $again->header('etag'));
            self::assertSame(200, $web->get($path, [], ['If-None-Match' => '"other"'])->status);
            $post = $web->post($path, []);
            self::assertSame(405, $post->status, $path);
            self::assertSame('GET, HEAD', $post->header('allow'));
        }

        foreach (['/ui/assets/', '/ui/assets', '/ui/assets/APP.CSS', '/ui/assets/app.css.map', '/ui/assets/app.css/', '/ui/assets/app.css/x', '/ui/assets/index.php',
            '/ui/assets/app.php', '/ui/assets/.htaccess', '/ui/assets/nope.js', '/ui/assets/..%2f..%2fcomposer.json', '/ui/assets/%2e%2e/%2e%2e/composer.json',
            '/ui/assets/../../composer.json', '/ui/assets/app.css%00.js', '/ui/assets/sub/app.css', '/ui/assets/app.css%2f..%2f..%2fcomposer.json',
            '/ui/assets/ICONS.SVG', '/ui/assets/other.svg', '/ui/assets/icons.svg/x'] as $path) {
            $r = $web->send('GET', $path, null);
            self::assertContains($r->status, [400, 403, 404], $path . ' -> ' . $r->status);
            self::assertStringNotContainsString('"require"', $r->body, $path);
            self::assertStringNotContainsString('phpunit', $r->body, $path);
            self::assertStringNotContainsString('<?php', $r->body, $path);
        }
        // The self-hosted font of design v5 (Poppins 400-700: font-src 'self' through default-src): only the four files the stylesheet
        // loads, kept for a year (a font never changes under its name); the licence text beside them is not served, nor design v4's
        // Figtree (gone).
        foreach (\CW\Ui\Assets::FONTS as $font) {
            self::assertStringContainsString('url("fonts/' . $font . '")', $css->body, "{$font}: loaded by the stylesheet");
            $r = $web->get('/ui/assets/fonts/' . $font);
            self::assertSame(200, $r->status, $font);
            self::assertSame('font/woff2', $r->header('content-type'), $font);
            self::assertStringStartsWith('wOF2', $r->body, $font);
            self::assertSame('public, max-age=31536000, immutable', $r->header('cache-control'), $font);
            self::assertSame('nosniff', $r->header('x-content-type-options'));
        }
        foreach (['/ui/assets/fonts/OFL-Poppins.txt', '/ui/assets/fonts/other.woff2', '/ui/assets/fonts/', '/ui/assets/fonts/POPPINS-LATIN-400-NORMAL.WOFF2',
            '/ui/assets/fonts/poppins-latin-400-normal.woff2/x', '/ui/assets/fonts/figtree-latin-400-normal.woff2'] as $path) {
            self::assertContains($web->send('GET', $path, null)->status, [400, 403, 404], $path);
        }
        self::assertSame(405, $web->post('/ui/assets/fonts/' . \CW\Ui\Assets::FONTS[0], [])->status);
        // Other files under public/ are not reachable by URL either.
        foreach (['/index.php', '/composer.json', '/src/Ui/Kernel.php', '/ui/index.php', '/ui/assets/../index.php', '/.env'] as $path) {
            $r = $web->send('GET', $path, null);
            self::assertStringNotContainsString('<?php', $r->body, $path);
            self::assertStringNotContainsString('namespace CW', $r->body, $path);
        }
    }

    /**
     * A hand-made bulk form (the matching lists, Store Products, New Variants: one route) with a ticked number no listing can have,
     * or a note that is not UTF-8 text, is refused whole in words: it was an error page, for the number after the rows before it had
     * already been decided. The same note on the one-at-a-time page is refused too. Nothing is written by any of them.
     */
    public function testABulkFormWithANumberOutOfRangeOrANoteThatIsNotTextIsRefusedNotAnError(): void
    {
        $site = $this->site('vpg');
        $sku = $this->item('legacy', 1, 'Target');
        $strong = $this->queued($site, 'V1', 'Key', $sku, ['product_title' => 'A strong match']);
        $found = $this->queued($site, 'V2', 'New item', null, ['product_title' => 'Found new'], ['proposed_new_item' => true]);
        $web = $this->signIn($this->uiUser('mapper'));
        $base = $this->decisions();
        $forms = [
            'review' => ['source' => 'review', 'queue' => 'Key', 'action' => 'link', 'pick_' . $strong => '1'] + $web->get('/ui/review', ['queue' => 'Key'])->form('/ui/review/bulk'),
            'new' => ['action' => 'new_item', 'pick_' . $found => '1'] + $web->get('/ui/review/new-variants', ['state' => 'new'])->form('/ui/review/bulk'),
        ];
        foreach ($forms as $what => $form) {
            self::assertArrayHasKey('csrf', $form, $what);
            foreach ([['pick_4294967296' => '1', 'ver_4294967296' => '0', 'prop_4294967296' => ''], ['pick_9999999999' => '1', 'ver_9999999999' => '1'],
                ['ver_' . ($what === 'review' ? $strong : $found) => '9999999999']] as $crafted) {
                $r = $web->post('/ui/review/bulk', $crafted + $form);
                self::assertSame([400, 'bad_form'], [$r->status, $r->errorCode()], $what . ' ' . json_encode($crafted) . ': ' . $r->describe());
                self::assertHardened($r, $what);
            }
            $r = $web->post('/ui/review/bulk', ['reason' => "\xFF\xFE"] + $form);
            self::assertSame([400, 'bad_reason'], [$r->status, $r->errorCode()], $what . ': ' . $r->describe());
            self::assertStringContainsString(Words::BULK_ERROR['reason_text'], $r->text());
        }
        // Ignore from New Variants: the second step again, with why.
        $step = $web->post('/ui/review/bulk', ['action' => 'ignore'] + $forms['new']);
        self::assertSame(200, $step->status, $step->describe());
        $r = $web->post('/ui/review/bulk', ['reason' => "caf\xE9"] + $step->form('/ui/review/bulk'));
        self::assertSame(400, $r->status, $r->describe());
        self::assertStringContainsString(Words::BULK_ERROR['reason_text'], $r->text());
        self::assertTrue($r->hasForm('/ui/review/bulk'));
        // One at a time.
        $form = $this->decideForm($web, $found);
        $r = $web->post("/ui/review/listing/{$found}/decide", ['action' => 'ignore', 'reason' => "\xFF"] + $form);
        self::assertSame(400, $r->status, $r->describe());
        self::assertStringContainsString(Words::MATCH_ERROR['reason_text'], $r->text());
        self::assertSame([$base, 'suggested', 'suggested', 0], [$this->decisions(), $this->link($strong)['status'], $this->link($found)['status'],
            (int) self::$db->value('SELECT COUNT(*) FROM mapping_batch')], 'nothing was decided or recorded');
    }

    /** A hostile value for one field: markup, quotes and an ampersand, named so a page can be searched for it. */
    private static function hostile(string $field): string
    {
        return "<script>{$field}</script>'\"&";
    }

    /** What the page must contain when it shows that value safely. */
    private static function shown(string $field): string
    {
        return htmlspecialchars(self::hostile($field), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public function testHostileTextIsShownAsTextOnEveryScreen(): void
    {
        $h = self::hostile(...);
        $site = $this->site('vpg');
        $alt = $this->site('alt');
        self::$db->exec('UPDATE channel SET name = ? WHERE id = ?', [$h('chname'), $site->channelId]);
        self::$db->exec('UPDATE channel SET name = ? WHERE id = ?', [$h('chname2'), $alt->channelId]);

        $legacy = $this->item('legacy', 5, $h('sname1'));
        $this->card($legacy, ['brand' => $h('sbrand1'), 'line' => $h('sline1'), 'flavour' => $h('sflav1')]);
        $this->barcode($legacy, $h('tbc1'));
        $strict = $this->item('strict', 2, $h('sname2'));
        $this->card($strict, ['brand' => $h('sbrand2'), 'flavour' => $h('sflav2')]);
        $this->barcode($strict, $h('tbc2'));

        $profile = [
            'product_title' => $h('title'), 'variant_title' => $h('vtitle'), 'brand' => $h('brand'), 'barcodes' => [$h('lbc1'), $h('lbc2')], 'price' => '9.99',
            'attributes' => [['name' => $h('an1'), 'value' => $h('av1')], ['name' => $h('an2'), 'value' => $h('av2')]],
            'perma_link' => 'javascript:alert(document.cookie)', 'units_30d' => 40, 'units_365d' => 400,
        ];
        $evidence = [
            'ai' => ['reason' => $h('reason'), 'fields_not_agree' => [$h('fna')], 'warnings' => [$h('warn')], 'vetoes_on_chosen' => [$h('veto')], 'soft_flags_on_chosen' => [$h('soft')]],
            'band_reasons' => [$h('br1')], 'lane_flags' => [$h('lf')],
            'candidates' => [
                ['sku_id' => $strict, 'cw_id' => $h('cw1'), 'role' => $h('role1'), 'prescore' => $h('pre1'), 'vetoes' => [$h('cveto')], 'soft_flags' => [$h('csoft')]],
                ['sku_id' => 987654, 'cw_id' => $h('cw2'), 'role' => $h('role2'), 'prescore' => $h('pre2'), 'vetoes' => [], 'soft_flags' => []],
            ],
        ];
        $l1 = $this->queued($site, $h('variant'), 'Check', $legacy, $profile, [
            'ai_outcome' => $h('outcome'), 'ai_confidence' => 77, 'ai_model' => $h('model'), 'lane' => $h('lane'), 'flags' => [$h('flag1')],
            'closest_sku_id' => $strict, 'evidence' => $evidence,
        ], 'ui-run');
        $l2 = $this->queued($alt, $h('variant2'), 'Check', null, [
            'product_title' => $h('title2'), 'variant_title' => $h('vtitle2'), 'perma_link' => 'https://shop.example/p?a=1&b=x', 'units_30d' => 3,
        ], ['proposed_new_item' => true, 'flags' => [$h('flag2')]]);

        // History and a waiting decision, written by a person whose name is hostile too.
        $decider = $this->staffUser('mapper');
        self::$db->exec('UPDATE staff_user SET display_name = ? WHERE id = ?', [$h('decider'), $decider->staffUserId]);
        $l3 = $this->profiled($site, 'V3', ['product_title' => $h('title3'), 'variant_title' => $h('vtitle3'), 'units_30d' => 2]);
        $this->decide($decider, 'link', $l3, ['sku_id' => $legacy, 'reason' => $h('reason3')]);
        $l4 = $this->profiled($alt, 'V4', ['product_title' => $h('title4'), 'units_30d' => 1]);
        $this->decide($decider, 'link', $l4, ['sku_id' => $legacy, 'units_per_item' => 3, 'reason' => $h('reason4')]);

        // A duplicate group (M34): listing V3's item and a second page, both with hostile text.
        $dupItem = $this->item('legacy', 1, $h('sname5'));
        $l5 = $this->profiled($site, 'V5', ['product_title' => $h('title5'), 'variant_title' => $h('vtitle5'), 'brand' => $h('brand5'), 'barcodes' => [$h('lbc5')],
            'attributes' => [['name' => $h('an5'), 'value' => $h('av5')]], 'perma_link' => 'javascript:alert(1)',
            'features' => ['flavour_tokens' => [$h('flav5')], 'colour' => $h('colour5')]], $dupItem);
        $dup = $this->propose($l5, 'Manual', $legacy, ['lane' => 'vpg_duplicate', 'evidence' => ['group' => 1, 'kind' => $h('kind'),
            'keeper' => ['vpg_variant_id' => 'V3', 'sku_id' => $legacy], 'members' => [['vpg_variant_id' => 'V3'], ['vpg_variant_id' => 'V5']]]], false, 'dups');

        // New Variants (U131): a variant nobody checked, whose stored features carry what the website said of it.
        $this->profiled($site, 'V6', ['product_title' => $h('title6'), 'features' => ['variant_status' => $h('vstatus6')]]);

        $me = $this->uiUser('mapping_lead');
        self::$db->exec('UPDATE staff_user SET display_name = ? WHERE id = ?', [$h('me'), $me['id']]);
        $web = $this->signIn($me);
        $evil = self::EVIL;
        $attr = self::EVIL_ATTR;

        // page => [path, query, the fields that page must show (escaped)]
        $pages = [
            'dashboard' => ['/ui/', [], []],
            // A list shows only the warnings people act on: an unknown flag and the lane code are Technical details of the product's page (F157, F166).
            'queue' => ['/ui/review', ['queue' => 'Check'], ['title', 'vtitle', 'brand', 'variant', 'variant2', 'title2', 'sname1', 'outcome']],
            'queue, filtered' => ['/ui/review', ['queue' => 'Check', 'channel' => 'vpg', 'min' => '1', 'q' => 'script'], ['title']],
            'queue, hostile filters' => ['/ui/review', ['queue' => 'Check', 'channel' => $attr, 'lane' => $evil, 'min' => $attr, 'q' => $attr, 'page' => $evil], []],
            'listing' => ['/ui/review/listing/' . $l1, ['queue' => 'Check'], [
                'title', 'vtitle', 'brand', 'variant', 'chname', 'lbc1', 'lbc2', 'an1', 'av1', 'an2', 'av2', 'sname1', 'sbrand1', 'sline1', 'sflav1', 'tbc1',
                'outcome', 'model', 'lane', 'flag1', 'reason', 'fna', 'br1', 'warn', 'veto', 'soft', 'sname2', 'role1', 'pre1', 'cveto', 'csoft', 'cw2', 'role2', 'pre2']],
            'listing, picked item' => ['/ui/review/listing/' . $l1, ['queue' => 'Check', 'pick' => (string) $strict], ['sname2', 'sbrand2', 'sflav2', 'tbc2']],
            'listing, hostile context' => ['/ui/review/listing/' . $l1, ['queue' => 'Check', 'fq' => $evil, 'channel' => $attr, 'lane' => $evil, 'min' => $attr, 'pick' => $attr, 's' => $evil, 'notice' => $evil, 'prev' => $evil], ['title']],
            'listing, item search' => ['/ui/review/listing/' . $l1, ['s' => 'script'], ['sname1', 'sname2', 'tbc1']],
            'listing, new item proposal' => ['/ui/review/listing/' . $l2, [], ['title2', 'vtitle2', 'variant2', 'chname2', 'flag2']],
            'listing, linked' => ['/ui/review/listing/' . $l3, [], ['title3', 'vtitle3', 'reason3', 'decider', 'sname1']],
            'listing, waiting' => ['/ui/review/listing/' . $l4, [], ['title4', 'reason4', 'decider', 'sname1']],
            'item' => ['/ui/items/' . $legacy, [], ['sname1', 'sbrand1', 'sline1', 'sflav1', 'tbc1', 'title3', 'vtitle3', 'decider']],
            'protected item' => ['/ui/items/' . $strict, [], ['sname2', 'sbrand2', 'sflav2', 'tbc2']],
            'search by markup' => ['/ui/search', ['q' => $evil], []],
            'search by attribute breakout' => ['/ui/search', ['q' => $attr], []],
            'search by word' => ['/ui/search', ['q' => 'script'], ['sname1', 'sname2', 'title', 'title2']],
            'second approval' => ['/ui/review', ['queue' => 'pending', 'notice' => $evil, 'prev' => $evil], ['title4', 'decider', 'reason4', 'sname1']],
            'password' => ['/ui/password', [], []],
            'duplicates' => ['/ui/review/duplicates', ['notice' => $evil], ['title3', 'vtitle3']],
            'duplicate group' => ['/ui/review/duplicates/' . $dup, ['notice' => $evil, 'keeper' => $attr], ['title3', 'vtitle3', 'title5', 'vtitle5', 'brand5', 'lbc5',
                'an5', 'av5', 'flav5', 'colour5', 'sname1']],
            'duplicate group, other keeper' => ['/ui/review/duplicates/' . $dup, ['keeper' => (string) $l5], ['title5', 'sname5']],
            // By Item (U113-U122): product, store and website product names in the cells; its filters; the picker and its search.
            'by product' => ['/ui/review/products', [], ['sname1', 'sbrand1', 'sname2', 'sname5', 'chname', 'chname2', 'title3', 'vtitle3', 'title4']],
            'by product, hostile filters' => ['/ui/review/products', ['cov' => $evil, 'q' => $attr, 'page' => $evil, 'at' => $attr, 'notice' => $evil, 'prev' => $evil], []],
            'by product, came back' => ['/ui/review/products', ['at' => (string) $legacy, 'notice' => 'decided_link', 'prev' => (string) $l3], ['sname1', 'title3', 'vtitle3']],
            'by product, picker' => ['/ui/review/products/' . $strict . '/map', ['channel' => 'alt', 'q' => 'script', 'cov' => $evil, 'lq' => $attr],
                ['sname2', 'sbrand2', 'sflav2', 'tbc2', 'chname2', 'title2', 'vtitle2', 'variant2']],
            'by product, picker, hostile search' => ['/ui/review/products/' . $strict . '/map', ['channel' => 'vpg', 'q' => $attr, 'page' => $evil], ['sname2', 'chname']],
            'listing, from by product' => ['/ui/review/listing/' . $l2, ['pick' => (string) $strict, 'via' => 'product', 'product' => (string) $strict, 'channel' => 'alt',
                'cov' => $evil, 'lq' => $attr], ['title2', 'sname2', 'chname2']],
            // New Variants (U131-U138): a store's variants with their names, option numbers, barcodes and the item matched or suggested.
            'new variants' => ['/ui/review/new-variants', ['channel' => 'vpg', 'state' => 'all', 'period' => 'all'], ['title', 'vtitle', 'brand', 'variant', 'lbc1', 'lbc2',
                'chname', 'chname2', 'sname1', 'title3', 'vtitle3', 'title5', 'vtitle5', 'brand5', 'lbc5', 'sname5', 'title6', 'vstatus6']],
            'new variants, not checked yet' => ['/ui/review/new-variants', ['channel' => 'vpg', 'state' => 'not_checked'], ['title6', 'vstatus6', 'chname']],
            'new variants, another store' => ['/ui/review/new-variants', ['channel' => 'alt', 'state' => 'all'], ['title2', 'vtitle2', 'variant2', 'title4', 'chname2']],
            'new variants, hostile filters' => ['/ui/review/new-variants', ['channel' => 'vpg', 'period' => $evil, 'state' => $attr, 'q' => $attr, 'page' => $evil, 'all' => $attr], []],
        ];
        foreach ($pages as $what => [$path, $query, $fields]) {
            $r = $web->get($path, $query);
            self::assertInert($r, $what);
            foreach (['me', ...$fields] as $f) {
                self::assertStringContainsString(self::shown($f), $r->body, "{$what}: field {$f} is shown, escaped");
            }
        }

        // Reflected input is escaped where it is put back into a field.
        $escaped = htmlspecialchars($evil, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $escapedAttr = htmlspecialchars($attr, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        self::assertStringContainsString('value="' . $escaped . '"', $web->get('/ui/search', ['q' => $evil])->body);
        self::assertStringContainsString('value="' . $escapedAttr . '"', $web->get('/ui/search', ['q' => $attr])->body);
        self::assertStringContainsString('value="' . $escapedAttr . '"', $web->get('/ui/review', ['queue' => 'Check', 'q' => $attr])->body);
        self::assertStringContainsString('value="' . $escapedAttr . '"', $web->get('/ui/review/new-variants', ['channel' => 'vpg', 'q' => $attr])->body);
        self::assertStringContainsString('value="' . $escaped . '"', $web->get('/ui/review/listing/' . $l1, ['queue' => 'Check', 'fq' => $evil, 's' => $evil])->body);

        // A javascript: link is never a link; a good one is kept, escaped.
        $listing = $web->get('/ui/review/listing/' . $l1, ['queue' => 'Check'])->body;
        self::assertStringNotContainsString('javascript:', $listing);
        self::assertStringContainsString('href="https://shop.example/p?a=1&amp;b=x"', $web->get('/ui/review/listing/' . $l2)->body);
        foreach (['https://shop.example/p?a="x"', "https://shop.example/p?a='x'", 'https://shop.example/<b>', 'https://shop.example/a b', "https://shop.example/a\nb", 'ftp://shop.example/p', 'HTTPS://shop.example/p"onmouseover="x'] as $bad) {
            self::$db->exec('UPDATE listing_profile SET perma_link = ? WHERE listing_id = ?', [$bad, $l2]);
            $r = $web->get('/ui/review/listing/' . $l2);
            self::assertInert($r, 'perma_link ' . $bad);
            foreach ($r->hrefs() as $href) {
                self::assertStringStartsNotWith(strtolower(substr($bad, 0, 12)), strtolower($href), 'not a link: ' . $bad);
            }
        }

        // A notice is one of a fixed set of sentences, never the text of the URL.
        $noticed = $web->get('/ui/review', ['queue' => 'Check', 'notice' => $evil]);
        self::assertStringNotContainsString('role="status"', $noticed->body);
        $known = $web->get('/ui/review', ['queue' => 'Check', 'notice' => 'decided_link', 'prev' => (string) $l3]);
        self::assertStringContainsString(Words::say('MATCH_NOTICE', 'decided_link', Words::quoted($h('title3') . ' ' . $h('vtitle3'), ''), (string) self::$db->value(
            'SELECT code FROM sku WHERE id = ?', [$legacy])), $known->text(), 'the notice names the product, as text');
        $sneaky = $web->get('/ui/review', ['queue' => 'Check', 'notice' => 'decided_link', 'prev' => $evil . '5']);
        self::assertStringContainsString(Words::say('MATCH_NOTICE', 'decided_link_plain', Words::MATCH_NOTICE['the_product']), $sneaky->text());
    }

    public function testASessionCookieGoesNowhereItShouldNot(): void
    {
        $web = $this->signIn($this->uiUser('mapper'));
        $r = $web->get('/ui/');
        self::assertSame([], $r->headerValues('set-cookie'), 'no cookie is re-sent on ordinary pages');
        // The session id is never in the page, a link or a form.
        $id = $web->cookies['cw_session'];
        foreach (['/ui/', '/ui/search', '/ui/password'] as $path) {
            self::assertStringNotContainsString($id, $web->get($path)->body, $path);
            self::assertStringNotContainsString(hash('sha256', $id), $web->get($path)->body, $path);
        }
        // Nor is anything secret in an error page for a database that is not there: see UiUnitTest for the 503 page.
        $r = $web->get('/ui/items/1');
        self::assertSame(404, $r->status);
        self::assertStringNotContainsString('SQLSTATE', $r->body);
    }

    /** A second browser is signed in separately and sees only its own session. */
    public function testSessionsAreIndependent(): void
    {
        $a = $this->uiUser('mapper');
        $b = $this->uiUser('mapper');
        $one = $this->signIn($a);
        $two = $this->signIn($b);
        self::assertNotSame($one->cookies['cw_session'], $two->cookies['cw_session']);
        self::assertStringContainsString('Mapper 1', $one->get('/ui/')->text());
        self::assertStringContainsString('Mapper 2', $two->get('/ui/')->text());
        $out = $one->post('/ui/logout', ['csrf' => $this->token($one)]);
        self::assertSame(303, $out->status);
        self::assertSame(200, $two->get('/ui/')->status, "another person's session is not touched by a sign-out");
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM staff_session WHERE revoked = 0'));
    }
}
