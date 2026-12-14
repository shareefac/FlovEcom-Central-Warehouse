<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1145 A2 (the lead, 1 Dec 2026; docs/decisions.md HY5, HY8, HY14): the screens through the real /ui kernel as cw_app. The EXISTING
 * Dispatch list shows Hayati Vapes' paid order, Late after the setting's hours (the owner's Q3); Store listings > Shop items not linked
 * lists the item codes its orders named that CW could not link, with a Close form (a reason) for a matching lead or a manager only, a
 * look for everyone else with linking.view; the Websites page says its feed is not used; Stock by Store leaves it out. The wording added
 * by the release is written here as literals (the file runs on the base and fails there on its assertions).
 */
final class OrdersOnlyScreensTest extends KernelUiTestCase
{
    private const ITEMS = '/ui/review/shop-items';
    private const CLOSE = '/ui/shop-items';

    private function hayati(): Caller
    {
        $c = $this->site('hayativapes', 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = 'Hayati Vapes' WHERE id = ?", [$c->channelId]);
        return $c;
    }

    private static function skuCode(int $sku): string
    {
        return (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
    }

    private static function squash(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** The text of the row of table $class whose text contains $needle ('' when none). */
    private static function row(UiResponse $r, string $class, string $needle): string
    {
        foreach ((new \DOMXPath($r->dom()))->query('//table[contains(@class, "' . $class . '")]/tbody/tr') ?: [] as $tr) {
            $t = self::squash((string) $tr->textContent);
            if (str_contains($t, $needle)) {
                return $t;
            }
        }
        return '';
    }

    private function page(KernelBrowser $web, string $path, array $query = []): UiResponse
    {
        $r = $web->get($path, $query);
        self::assertSame(200, $r->status, $path . ' ' . $r->describe());
        return $r;
    }

    public function testDispatchListsHayatisPaidOrderLateAndStockByStoreAndTheWebsitesPageTreatItAsOrdersOnly(): void
    {
        $vpg = $this->site('vapeandgo', 'live');
        $hy = $this->hayati();
        $a = $this->item('strict', 10, 'Alpha liquid 10ml');
        $this->listing($vpg, 'A1', $a);
        // paid at the stock tests' clock (26 Sep 2026): far longer ago than sales.late_hours
        $this->ok($this->commit($hy, 'W800.1', [self::line(self::skuCode($a), 'W800.1.1', 'W800.1.2')], 'unreserved'));
        $web = $this->signIn($this->uiUser('warehouse'));
        $dispatch = $this->page($web, '/ui/stock/sales/dispatch');
        $row = self::row($dispatch, 'dispatch-waiting', 'W800.1');
        self::assertStringContainsString('Hayati Vapes', $row, 'on the existing "paid, not sent" list, named by its channel');
        self::assertStringContainsString(Words::DISPATCH_CHIP['late'], $row);
        self::assertStringNotContainsString(Words::DISPATCH['unlinked_one'], $row, 'its units are linked');
        $boss = $this->signIn($this->uiUser('manager'));
        $stores = self::squash((string) (new \DOMXPath($this->page($boss, '/ui/reports/stock-by-store')->dom()))->evaluate('string(//main)'));
        self::assertStringContainsString('VAPEANDGO test site', $stores);
        self::assertStringNotContainsString('Hayati Vapes', $stores, 'Stock by Store leaves an orders_only shop out (its store choice and its figures)');
        $sites = $this->page($boss, '/ui/system/sites');
        self::assertStringContainsString('Hayati Vapes', $sites->text());
        self::assertStringContainsString('not used: this shop only sends its paid orders', $sites->text(), 'its feed is not used (no lag)');
    }

    /**
     * CW-1145 F4 (the final review's Low): the Websites page's technical details offer an orders_only shop no "next mode" (it never goes
     * live: shadow -> live only changed its oversell kinds), and no stock writer or ERPNext relay command (both refused for the kind, HY7);
     * a website keeps all three. Red before F4: "--mode=live" was offered for Hayati Vapes.
     */
    public function testTheWebsitesPageOffersNoModeWriterOrRelayCommandForAnOrdersOnlyShop(): void
    {
        $this->site('vapeandgo', 'shadow');
        $this->hayati();
        $boss = $this->signIn($this->uiUser('manager'));
        $text = $this->page($boss, '/ui/system/sites')->text();
        self::assertStringContainsString('--code=vapeandgo --mode=live', $text, 'a website in shadow: its next mode is offered');
        self::assertStringContainsString('--code=vapeandgo --writer=', $text);
        self::assertStringContainsString('--code=vapeandgo --relay=', $text);
        foreach (['--code=hayativapes --mode=', '--code=hayativapes --writer=', '--code=hayativapes --relay='] as $cmd) {
            self::assertStringNotContainsString($cmd, $text, "an orders_only shop is offered no {$cmd}");
        }
        self::assertStringContainsString('rotate_key.php --code=hayativapes', $text, 'its other commands stay');
        $commands = array_column(\CW\Admin\Sites::commands(['code' => 'hayativapes', 'mode' => 'off', 'writer' => false, 'kind' => \CW\ChannelKind::ORDERS_ONLY]), 'what');
        self::assertSame(['ips', 'warehouse', 'key', 'health'], $commands);
    }

    /**
     * CW-1266 (the owner, 14 Dec 2026: "Yes, rename it"): on the Websites page an orders_only shop in shadow (CW takes its paid orders and their
     * stock; its checkout does not ask CW first) is "Live (orders only)": its group (green, after Live), its row's chip, its part's chip and
     * "In CW", and what the website says when it reports shadow; a website in shadow is still "Watching only"; the "?" says what the new word
     * means. Nothing else moves: no mismatch for the shop (the codes are compared, not the words). Red before CW-1266: under "Watching only".
     */
    public function testTheWebsitesPageSaysLiveOrdersOnlyOfAnOrdersOnlyShopInShadow(): void
    {
        $this->site('vapeandgo', 'shadow');
        $this->site('vpg', 'live');
        $hy = $this->hayati();
        self::$db->exec('INSERT INTO channel_health (channel_id, received_at, site_mode) VALUES (?, NOW(6), ?)', [$hy->channelId, 'shadow']);
        $boss = $this->signIn($this->uiUser('manager'));
        $page = $this->page($boss, '/ui/system/sites');
        $xp = new \DOMXPath($page->dom());
        $groups = [];
        foreach ($xp->query('//main//div[contains(concat(" ", @class, " "), " grp-block ")]') ?: [] as $g) {
            /** @var \DOMElement $g */
            $names = [];
            foreach ($xp->query('.//tbody/tr/th//a[contains(@class, "o-name")]', $g) ?: [] as $a) {
                $names[] = self::squash((string) $a->textContent);
            }
            $groups[] = [self::squash((string) $xp->evaluate('string(.//button[contains(@class, "grp-toggle")])', $g)), $g->getAttribute('class'), $names];
        }
        self::assertSame([['Live', 'grp-block doc-group done', ['VPG test site']], ['Live (orders only)', 'grp-block doc-group done', ['Hayati Vapes']],
            ['Watching only', 'grp-block doc-group waiting', ['VAPEANDGO test site']]], $groups, 'live, orders only, watching only, off: each store in its own');
        $cells = static fn (string $name): array => array_map(static fn (\DOMNode $n): string => self::squash((string) $n->textContent),
            iterator_to_array($xp->query('//main//table[contains(@class, "sites")]/tbody/tr[th//a[normalize-space(.) = "' . $name . '"]]/td') ?: []));
        self::assertSame(['Live (orders only)', 'Live (orders only)'], array_slice($cells('Hayati Vapes'), 0, 2), 'its chip, and what the website says');
        self::assertStringContainsString('done', (string) $xp->evaluate('string(//main//table[contains(@class, "sites")]/tbody/tr[th//a[normalize-space(.) = "Hayati Vapes"]]/td[1]/@class)'));
        self::assertSame(['Watching only', Words::SITES['not_reported']], array_slice($cells('VAPEANDGO test site'), 0, 2));
        self::assertSame(0, $xp->query('//main//table[contains(@class, "sites")]/tbody/tr[th//a[normalize-space(.) = "Hayati Vapes"]]//span[contains(@class, "tag")]')->length,
            'no "look" tag: the website and CW say the same mode');
        $part = static fn (string $code): array => [self::squash((string) $xp->evaluate('string(//section[@id="site-' . $code . '"]//div[@class="board-head"]//span[contains(@class, "chip")])')),
            self::squash((string) $xp->evaluate('string(//section[@id="site-' . $code . '"]//dl[@class="doc-facts"]/dd[1])')),
            self::squash((string) $xp->evaluate('string(//section[@id="site-' . $code . '"]//dl[@class="doc-facts"]/dd[2])'))];
        self::assertSame(['Live (orders only)', 'Live (orders only)', 'Live (orders only)'], $part('hayativapes'), 'its part: the chip, In CW, the website says');
        self::assertSame(['Watching only', 'Watching only', Words::SITES['not_reported']], $part('vapeandgo'), 'a website in shadow: still Watching only');
        self::assertStringContainsString('Live (orders only): CW takes the shop\'s paid orders and their stock, but the shop\'s checkout does not ask CW first '
            . '(Hayati Vapes, Elux Salt).', self::squash($page->text()), 'the "?" says what it means');
        self::assertSame('shadow', (string) self::$db->value('SELECT CAST(mode AS CHAR) FROM channel WHERE id = ?', [$hy->channelId]), 'its mode is not changed');
    }

    public function testShopItemsListsWhatCwCouldNotLinkAndOnlyAMatchingLeadOrAManagerClosesOne(): void
    {
        $hy = $this->hayati();
        $this->ok($this->commit($hy, 'W900.1', [self::line('CW-999999', 'W900.1.1'), self::line('CW-999998', 'W900.2.1', 'W900.2.2')], 'unreserved'));
        $ids = array_map('intval', self::$db->column("SELECT id FROM orders_only_exception ORDER BY item_code DESC"));
        self::assertCount(2, $ids, 'two codes CW could not link');

        // a matcher looks: the list, no Close; a close sent anyway is refused by the service
        $mapper = $this->signIn($this->uiUser('mapper'));
        $look = $this->page($mapper, self::ITEMS);
        self::assertSame('Shop items not linked', self::squash((string) (new \DOMXPath($look->dom()))->evaluate('string(//main//h1)')));
        $row = self::row($look, 'shop-items', 'CW-999999');
        foreach (['Hayati Vapes', 'W900.1', 'not a warehouse item number'] as $part) {
            self::assertStringContainsString($part, $row);
        }
        self::assertSame('2', self::squash((string) (new \DOMXPath($look->dom()))->evaluate('string(//table[contains(@class, "shop-items")]/tbody/tr[th="CW-999998"]/td[contains(@class, "num")])')),
            'its units');
        self::assertSame([], $look->form(self::CLOSE . '/' . $ids[0] . '/close'), 'no Close form for a matcher');
        $refused = $mapper->post(self::CLOSE . '/' . $ids[0] . '/close', ['csrf' => $this->token($mapper), 'reason' => 'I think it is fine to close']);
        self::assertSame(403, $refused->status, $refused->describe());
        self::assertSame('open', self::$db->value('SELECT status FROM orders_only_exception WHERE id = ?', [$ids[0]]));

        // a matching lead closes one with a reason: too short is refused on the page; then closed, listed under Closed with who and why
        $leadUser = $this->uiUser('mapping_lead');
        $lead = $this->signIn($leadUser);
        $page = $this->page($lead, self::ITEMS);
        $form = $page->form(self::CLOSE . '/' . $ids[0] . '/close');
        self::assertNotSame([], $form, 'a Close form for a matching lead');
        $short = $lead->post(self::CLOSE . '/' . $ids[0] . '/close', ['csrf' => $form['csrf'], 'reason' => 'short']);
        self::assertSame(400, $short->status);
        self::assertSame('bad_reason', (string) (new \DOMXPath($short->dom()))->evaluate('string(//p[@role="alert"]/@data-code)'));
        $done = $lead->post(self::CLOSE . '/' . $ids[0] . '/close', ['csrf' => $form['csrf'], 'reason' => 'the shop fixed the number on the order']);
        self::assertSame(303, $done->status, $done->describe());
        self::assertSame(self::ITEMS . '?notice=closed', $done->location());
        self::assertSame('', self::row($this->page($lead, self::ITEMS), 'shop-items', 'CW-999999'), 'no longer open');
        $closed = self::row($this->page($lead, self::ITEMS, ['show' => 'closed']), 'shop-items', 'CW-999999');
        $name = (string) self::$db->value('SELECT display_name FROM staff_user WHERE id = ?', [$leadUser['id']]);
        self::assertStringContainsString("by {$name}: the shop fixed the number on the order", $closed);
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'orders_only_exception.close' AND entity_id = ?", [(string) $ids[0]]));

        // a manager may close too (the form is there)
        $boss = $this->signIn($this->uiUser('manager'));
        self::assertNotSame([], $this->page($boss, self::ITEMS)->form(self::CLOSE . '/' . $ids[1] . '/close'));
    }
}
