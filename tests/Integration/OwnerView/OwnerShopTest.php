<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Caller;
use CW\Staff\StaffAdmin;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\StoreChoice;

/**
 * CW-1198 (0088; docs/decisions.md OV8; PLAN 3.2, 7.3 T8; the owner's Q2): the shop a Profit page shows. A person with a shop shown first:
 * that shop; `all`; a drill link's shop for that page only; a switch (a valid pick of THIS session) kept, answered 303 to the address without
 * it; a pick of another session, or carried through the sign-in, never kept; the kept shop ends by the server's clock after 30 minutes without
 * a Profit page (each view moves it on); sign-out, a new sign-in and a tampered cookie all go back to the shop shown first; Expenses and
 * Regular costs (their own `shop`) follow the same rule; the shared pages say so. A person with none: no cookie ever, "All shops" as before.
 */
final class OwnerShopTest extends OwnerViewTestCase
{
    /** The shop the options form shows as chosen ('' all shops). */
    private static function chosen(UiResponse $r, string $name = 'store'): string
    {
        $xp = new \DOMXPath($r->dom());
        $opt = $xp->query("//select[@name='{$name}']/option[@selected]")->item(0);
        return $opt instanceof \DOMElement ? $opt->getAttribute('value') : '';
    }

    /** The Dashboard's switch link for $name (with its pick). */
    private static function switchLink(UiResponse $r, string $name): string
    {
        $xp = new \DOMXPath($r->dom());
        // the switch: "Keep this shop" with the shop chosen (the options form's own button and its pick). The shops side by side open a shop for
        // the page only (the Codex review of stage B, #13: OwnerStageBFixesTest::testF13)
        $pick = $xp->query("//form//button[@name='pick']")->item(0);
        \assert($pick instanceof \DOMElement, 'no Keep this shop button');
        foreach ($xp->query("//form//select[@name='store']/option") ?: [] as $o) {
            \assert($o instanceof \DOMElement);
            if (trim($o->textContent) === $name) {
                return '/ui/profit/dashboard?' . http_build_query(['store' => $o->getAttribute('value'), 'pick' => $pick->getAttribute('value')]);
            }
        }
        self::fail("no shop {$name} to keep");
    }

    private static function go(KernelBrowser $web, string $href): UiResponse
    {
        parse_str((string) parse_url($href, PHP_URL_QUERY), $q);
        /** @var array<string, string> $q */
        return $web->get((string) parse_url($href, PHP_URL_PATH), $q);
    }

    public function testTheShopRuleForAPersonWithAShopShownFirst(): void
    {
        $shops = self::threeShops();
        $owner = $this->ownerUser();
        $mgr = $this->uiUser('people_manager');
        (new StaffAdmin(self::$db))->setDefaultShop(Caller::staff($mgr['id']), $owner['id'], $shops['vapeandgo'], '');
        $web = $this->signIn($owner);
        // His shop shown first on every Profit page; the line names it.
        $real = $web->get('/ui/profit/real');
        self::assertSame(200, $real->status, $real->describe() . ' ' . implode(' | ', self::$log));
        self::assertSame((string) $shops['vapeandgo'], self::chosen($real));
        self::assertSame('all', (new \DOMXPath($real->dom()))->query("//select[@name='store']/option[1]")->item(0)?->getAttribute('value'), '"All shops" is spelt all');
        $dash = $web->get('/ui/profit/dashboard');
        self::assertStringContainsString('Vape and Go', (string) (new \DOMXPath($dash->dom()))->evaluate("string(//p[contains(@class, 'dash-shown')])"));
        self::assertArrayNotHasKey(StoreChoice::COOKIE, $web->cookies, 'nothing kept yet');

        // A switch: kept, 303 to the same address without pick.
        $sw = self::go($web, self::switchLink($dash, 'Electrofag'));
        self::assertSame(303, $sw->status, $sw->describe());
        self::assertStringNotContainsString('pick=', (string) $sw->location());
        self::assertArrayHasKey(StoreChoice::COOKIE, $web->cookies);
        foreach (['/ui/profit/real', '/ui/profit/periods', '/ui/profit/orders'] as $path) {
            self::assertSame((string) $shops['electrofag'], self::chosen($web->get($path)), "{$path} follows the switch");
        }
        self::assertSame((string) $shops['electrofag'], self::chosen($web->get('/ui/profit/expenses'), 'shop'), 'Expenses follows it (its own shop)');
        $reg = $web->get('/ui/profit/regular');
        self::assertSame((string) $shops['electrofag'], self::chosen($reg, 'shop'), 'Regular costs follows it, on an ordinary visit too');

        // A drill link is not a switch: Vape Big for that page only.
        self::assertSame((string) $shops['vapebig'], self::chosen($web->get('/ui/profit/orders', ['store' => (string) $shops['vapebig']])));
        self::assertSame((string) $shops['electrofag'], self::chosen($web->get('/ui/profit/real')), 'the kept shop did not move');
        // all, for this page only
        self::assertSame('', self::chosen($web->get('/ui/profit/real', ['store' => 'all'])), 'all shops for this page');
        self::assertSame((string) $shops['electrofag'], self::chosen($web->get('/ui/profit/real')));

        // 30 minutes of use: moved on by a page view, ended by the server's clock.
        $now = time();
        StoreChoice::$clock = static fn (): int => $now + 29 * 60;
        self::assertSame((string) $shops['electrofag'], self::chosen($web->get('/ui/profit/real')), '29 minutes later: still kept (and moved on)');
        StoreChoice::$clock = static fn (): int => $now + 29 * 60 + 31 * 60;
        self::assertSame((string) $shops['vapeandgo'], self::chosen($web->get('/ui/profit/real')), '31 minutes after the last page: the shop shown first again');
        StoreChoice::$clock = null;

        // A pick of another session (an old tab after a new sign-in) keeps nothing.
        $old = self::switchLink($web->get('/ui/profit/dashboard'), 'Vape Big');
        $logout = $web->post('/ui/logout', ['csrf' => $web->get('/ui/password')->form('/ui/logout')['csrf']]);
        self::assertArrayNotHasKey(StoreChoice::COOKIE, $web->cookies, 'sign-out clears it');
        self::assertSame(303, $logout->status);
        $web = $this->signIn($owner, $web);
        $r = self::go($web, $old);
        self::assertSame(200, $r->status, 'an old tab\'s switch opens that shop for that page only: ' . $r->describe());
        self::assertArrayNotHasKey(StoreChoice::COOKIE, $web->cookies, 'and keeps nothing');
        self::assertSame((string) $shops['vapeandgo'], self::chosen($web->get('/ui/profit/real')));
        // A tampered cookie (another session's, a later end) is ignored and cleared.
        $web->cookies[StoreChoice::COOKIE] = 'all.' . (time() + 600) . '.' . str_repeat('ab', 32);
        self::assertSame((string) $shops['vapeandgo'], self::chosen($web->get('/ui/profit/real')));
        self::assertArrayNotHasKey(StoreChoice::COOKIE, $web->cookies);
        // The sign-in's return address never carries a pick.
        $anon = $this->browser();
        $to = $anon->get('/ui/profit/real', ['store' => (string) $shops['vapebig'], 'pick' => str_repeat('a', 32)]);
        self::assertStringNotContainsString('pick', urldecode((string) $to->location()));
        // The shared pages say so.
        self::assertStringContainsString(\CW\Ui\Words::PROFIT['shared_bills'], $web->get('/ui/profit/delivery')->text());
        self::assertStringContainsString(\CW\Ui\Words::PROFIT['shared_fees'], $web->get('/ui/profit/card-fees')->text());
    }

    /** CW-1198, the Codex review of stage A, L6-L8: renewal on every Profit page, an ordinary Show never keeps, the cookie cleared only when held. */
    public function testRenewedOnEveryProfitPageAndOnlyItsOwnButtonKeepsAShop(): void
    {
        $shops = self::threeShops();
        $owner = $this->ownerUser();
        $mgr = $this->uiUser('people_manager');
        (new StaffAdmin(self::$db))->setDefaultShop(Caller::staff($mgr['id']), $owner['id'], $shops['vapeandgo'], '');
        $web = $this->signIn($owner);
        $now = time();
        StoreChoice::$clock = static fn (): int => $now;
        self::go($web, self::switchLink($web->get('/ui/profit/dashboard'), 'Electrofag'));
        // L6: 25 minutes later a page with no shop filter (the delivery bills) is use too; 31 minutes after the switch the shop is still kept.
        StoreChoice::$clock = static fn (): int => $now + 25 * 60;
        self::assertSame(200, $web->get('/ui/profit/delivery')->status);
        StoreChoice::$clock = static fn (): int => $now + 31 * 60;
        self::assertSame((string) $shops['electrofag'], self::chosen($web->get('/ui/profit/real')), 'renewed by the page without a filter');
        // L7: a drill link's shop, then only the dates changed and Show pressed: page-local; the next page is the kept shop.
        $drill = $web->get('/ui/profit/orders', ['store' => (string) $shops['vapebig']]);
        $xp = new \DOMXPath($drill->dom());
        $fields = [];
        foreach ($xp->query('//form[contains(@class, "rp-options")]//select | //form[contains(@class, "rp-options")]//input') ?: [] as $f) {
            \assert($f instanceof \DOMElement);
            $v = $f->tagName === 'select' ? ($xp->query('option[@selected]', $f)->item(0)?->getAttribute('value') ?? '') : $f->getAttribute('value');
            $fields[$f->getAttribute('name')] = $v;
        }
        self::assertSame((string) $shops['vapebig'], $fields['store']);
        self::assertArrayNotHasKey('pick', $fields, 'the switch is a button of its own, not a hidden field');
        $fields['period'] = 'last_7';
        $shown = $web->get('/ui/profit/orders', $fields);
        self::assertSame(200, $shown->status, 'Show is page-local: ' . $shown->describe());
        self::assertSame((string) $shops['electrofag'], self::chosen($web->get('/ui/profit/real')), 'an ordinary Show never keeps a shop');
        $keep = $xp->query('//form[contains(@class, "rp-options")]//button[@name="pick"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $keep, 'the "Keep this shop" button');
        $kept = $web->get('/ui/profit/orders', $fields + ['pick' => $keep->getAttribute('value')]);
        self::assertSame(303, $kept->status, 'its own button keeps the shop');
        self::assertSame((string) $shops['vapebig'], self::chosen($web->get('/ui/profit/real')));
        StoreChoice::$clock = null;
        // L8: a person who never held the cookie gets no extra header at sign-in or sign-out.
        $fin = $this->uiUser('finance');
        $b = $this->browser();
        $form = $b->get('/ui/login')->form('/ui/login');
        self::$db->exec('UPDATE staff_user SET totp_last_step = NULL WHERE id = ?', [$fin['id']]);
        $in = $b->post('/ui/login', ['csrf' => $form['csrf'], 'email' => $fin['email'], 'password' => $fin['password'], 'code' => self::code($fin['secret'])]);
        self::assertNull($in->setCookie(StoreChoice::COOKIE), 'no cookie header for someone who holds none');
        $out = $b->post('/ui/logout', ['csrf' => $b->get('/ui/password')->form('/ui/logout')['csrf']]);
        self::assertNull($out->setCookie(StoreChoice::COOKIE));
    }

    public function testAPersonWithNoShopShownFirstSeesThePagesAsBefore(): void
    {
        $shops = self::threeShops();
        $fin = $this->signIn($this->uiUser('finance'));
        $real = $fin->get('/ui/profit/real');
        self::assertSame(200, $real->status, $real->describe());
        self::assertSame('', self::chosen($real), 'all shops, as before');
        self::assertSame('', (new \DOMXPath($real->dom()))->query("//select[@name='store']/option[1]")->item(0)?->getAttribute('value'), '"All shops" is the empty value');
        self::assertStringNotContainsString('name="pick"', $real->body, 'no switch token');
        $one = $fin->get('/ui/profit/real', ['store' => (string) $shops['electrofag'], 'pick' => str_repeat('a', 32)]);
        self::assertSame(200, $one->status, 'a pick means nothing to them');
        self::assertSame((string) $shops['electrofag'], self::chosen($one));
        self::assertSame('', self::chosen($fin->get('/ui/profit/real')), 'and keeps nothing');
        self::assertArrayNotHasKey(StoreChoice::COOKIE, $fin->cookies, 'no cookie ever set');
        self::assertStringNotContainsString(\CW\Ui\Words::PROFIT['shared_bills'], $fin->get('/ui/profit/delivery')->text());
        $exp = $fin->get('/ui/profit/expenses');
        self::assertSame('', (new \DOMXPath($exp->dom()))->query("//select[@name='shop']/option[1]")->item(0)?->getAttribute('value'));
        self::assertStringNotContainsString('regular-shop', $fin->get('/ui/profit/regular')->body, 'no new filter on Regular costs');
    }
}
