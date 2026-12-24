<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1313 (the owner, 24 Dec 2026: "why does it say elux is not linked?", "Yes, fix it"; docs/decisions.md OI1-OI4), through the real /ui kernel as
 * cw_app: a shop linked by CW's own numbers (orders_only: Elux Salt, Hayati Vapes) shows what its own link asks for (orders_only_item), never "Match…":
 * on the item page, on By item (its chips, "on N of M stores", its filters and its file) and on Simple matching; the pickers' addresses say why there is
 * nothing to match. A shop that never asked goes by its listings, as before, also without "Match…". The websites are as they were.
 */
final class ShopsByNumberScreensTest extends KernelUiTestCase
{
    private Caller $vpg;
    private Caller $elux;
    private Caller $hayati;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vpg = $this->site('vapeandgo');
        $this->elux = $this->ordersOnly('eluxsalt', 'Elux Salt');
        $this->hayati = $this->ordersOnly('hayativapes', 'Hayati Vapes');
    }

    private function ordersOnly(string $code, string $name): Caller
    {
        $c = $this->site($code, 'shadow');
        self::$db->exec("UPDATE channel SET kind = 'orders_only', name = ? WHERE id = ?", [$name, $c->channelId]);
        return $c;
    }

    private static function asked(Caller $shop, int $sku, int $minutesAgo = 1): void
    {
        self::$db->exec('INSERT INTO orders_only_item (channel_id, sku_id, first_asked_at, last_asked_at) VALUES (?, ?, DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 9 DAY), DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? MINUTE)) '
            . 'AS new ON DUPLICATE KEY UPDATE last_asked_at = new.last_asked_at', [$shop->channelId, $sku, $minutesAgo]);
    }

    private static function xp(UiResponse $r): \DOMXPath
    {
        return new \DOMXPath($r->dom());
    }

    private static function squash(?string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $s));
    }

    /** The whole text of a store's cell on the item page. */
    private static function cell(UiResponse $r, string $store): string
    {
        self::assertSame(200, $r->status, $r->describe());
        $xp = self::xp($r);
        foreach ($xp->query('//section[contains(@class, "item-stores")]/div[@class="item-stores-list"]/div[contains(@class, "side-row")]') ?: [] as $row) {
            if (self::squash($xp->evaluate('string(p[@class="side-line"]/span[@class="side-name"])', $row)) === $store) {
                return self::squash($row->textContent);
            }
        }
        self::fail("no cell of {$store}");
    }

    /** By item's rows: item id => [the "on N of M stores" line's figure, store => state ("matched", "none", …)[a link or a fold: "*"]]. @return array<int, array{0: string, 1: array<string, string>}> */
    private static function board(UiResponse $r): array
    {
        self::assertSame(200, $r->status, $r->describe());
        $xp = self::xp($r);
        $out = [];
        foreach ($xp->query('//div[contains(concat(" ", @class, " "), " bi-row ")]') ?: [] as $row) {
            $cells = [];
            foreach ($xp->query('.//div[@class="bi-stores"]/*', $row) ?: [] as $chip) {
                /** @var \DOMElement $chip */
                $state = $chip->hasAttribute('data-state') ? $chip->getAttribute('data-state') : (string) $xp->evaluate('string(summary/@data-state)', $chip);
                $cells[$chip->getAttribute('data-label')] = $state . ($chip->nodeName === 'span' ? '' : '*');
            }
            $out[(int) substr($row instanceof \DOMElement ? $row->getAttribute('id') : '', 2)] = [self::squash($xp->evaluate('string(.//span[@class="bi-on"])', $row)), $cells];
        }
        return $out;
    }

    public function testTheItemPageSaysWhatTheShopsOwnLinkAsksFor(): void
    {
        $here = $this->item('strict', 5, 'On its site');
        $never = $this->item('strict', 5, 'Never there');
        $gone = $this->item('strict', 5, 'Taken off its site');
        $sold = $this->item('strict', 5, 'Sold once');
        $this->listing($this->elux, 'CW-SOLD', $sold);
        self::asked($this->elux, $here, 59);
        self::asked($this->elux, $gone, 7 * 60);
        $web = $this->signIn($this->uiUser('mapper'));
        self::assertSame('Elux Salt On sale Linked by its CW number', self::cell($web->get("/ui/items/{$here}"), 'Elux Salt'));
        self::assertSame('Elux Salt Not sold here', self::cell($web->get("/ui/items/{$never}"), 'Elux Salt'));
        self::assertSame('Elux Salt Not on the site now', self::cell($web->get("/ui/items/{$gone}"), 'Elux Salt'), 'the shop asked since, not for this one');
        self::assertSame('Elux Salt Not on the site now', self::cell($web->get("/ui/items/{$sold}"), 'Elux Salt'), 'an order took it, its link does not ask for it');
        // A shop that never asked: by its listings, and nothing to match either
        self::assertSame('Hayati Vapes Not linked', self::cell($web->get("/ui/items/{$here}"), 'Hayati Vapes'));
        $this->listing($this->hayati, 'CW-HERE', $here);
        self::assertSame('Hayati Vapes Matched Linked by its CW number', self::cell($web->get("/ui/items/{$here}"), 'Hayati Vapes'));
        // The website has its picker as before
        self::assertStringContainsString(Words::ITEM_PAGE['match'], self::cell($web->get("/ui/items/{$here}"), 'VAPEANDGO test site'));
        // The head: it sells (on Elux alone)
        $page = $web->get("/ui/items/{$here}");
        self::assertSame(Words::ITEM['st_selling'], self::squash(self::xp($page)->evaluate('string(//div[@class="ph-title"]/span[contains(@class, "tag")])')));
        self::assertSame(Words::ITEM['st_not_selling'], self::squash(self::xp($web->get("/ui/items/{$never}"))->evaluate('string(//div[@class="ph-title"]/span[contains(@class, "tag")])')));
        // Its link stands still for days: the picture stays as it was, measured against its own newest question
        self::$db->exec('UPDATE orders_only_item SET last_asked_at = DATE_SUB(last_asked_at, INTERVAL 5 DAY)');
        self::assertSame('Elux Salt On sale Linked by its CW number', self::cell($web->get("/ui/items/{$here}"), 'Elux Salt'));
        // Stopped in CW: the shop is told so, and so is the page
        self::$db->exec("UPDATE sku SET sell_policy = 'stopped' WHERE id = ?", [$here]);
        self::assertSame('Elux Salt Sale stopped Linked by its CW number', self::cell($web->get("/ui/items/{$here}"), 'Elux Salt'));
    }

    /** The rest of the item page agrees with the card: "Selling on the stores" is the websites' alone; a joined item's page and another shop's own item. */
    public function testNoPartOfTheItemPageSaysOtherwise(): void
    {
        $here = $this->item('strict', 5, 'On its site');
        self::asked($this->elux, $here);
        $web = $this->signIn($this->uiUser('mapper'));
        $xp = self::xp($web->get("/ui/items/{$here}"));
        $modes = self::squash($xp->evaluate('string(//*[@id="selling-mode"])'));
        self::assertStringContainsString('VAPEANDGO test site', $modes);
        self::assertStringNotContainsString('Elux Salt', $modes, 'no selling mode in CW, so nothing about a match either');
        self::assertStringNotContainsString('Hayati Vapes', $modes);
        // Joined into another item: the kept one has the note (the shop's old number leads to it); this page says what it says of the websites
        $kept = $this->item('strict', 5, 'Kept');
        self::asked($this->elux, $kept);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$kept, $here]);
        self::assertSame('Elux Salt Not linked', self::cell($web->get("/ui/items/{$here}"), 'Elux Salt'));
        self::assertSame('Elux Salt On sale Linked by its CW number', self::cell($web->get("/ui/items/{$kept}"), 'Elux Salt'));
        // Some shop's own item now: CW answers its number to no other shop, whatever the link asked for this morning
        self::$db->exec('INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, UTC_TIMESTAMP(6), ?, ?, UTC_TIMESTAMP(6))', [$kept, $this->vpg->channelId, 'test', 'test']);
        self::assertSame('Elux Salt Not on the site now', self::cell($web->get("/ui/items/{$kept}"), 'Elux Salt'));
        self::assertSame([], array_keys(self::board($web->get('/ui/review/products', ['cov' => 'on-eluxsalt']))));
    }

    public function testByItemCountsFiltersAndLinksTheseShopsByWhatTheyAskFor(): void
    {
        $both = $this->item('strict', 5, 'Both');
        $site = $this->item('strict', 5, 'Website only');
        $elux = $this->item('strict', 5, 'Elux only');
        $none = $this->item('strict', 5, 'Nowhere');
        $gone = $this->item('strict', 5, 'Gone from Elux');
        $this->listing($this->vpg, 'V1', $both);
        $this->listing($this->vpg, 'V2', $site);
        $this->listing($this->elux, 'CW-GONE', $gone); // an order took it once
        self::asked($this->elux, $both);
        self::asked($this->elux, $elux);
        self::asked($this->hayati, $both);
        self::asked($this->hayati, $none, 600);
        $web = $this->signIn($this->uiUser('mapper'));
        $v = 'VAPEANDGO test site';
        $board = self::board($web->get('/ui/review/products'));
        $say = static fn (int $n): string => Words::say('RD_MATCH', 'stores_n', $n, 3);
        self::assertSame([$say(3), ['Elux Salt' => 'matched', 'Hayati Vapes' => 'matched', $v => 'matched*']], $board[$both], 'no link on a shop with nothing to open');
        self::assertSame([$say(1), ['Elux Salt' => 'none', 'Hayati Vapes' => 'none', $v => 'matched*']], $board[$site]);
        self::assertSame([$say(1), ['Elux Salt' => 'matched', 'Hayati Vapes' => 'none', $v => 'none*']], $board[$elux], 'only the website offers a match');
        self::assertSame([$say(0), ['Elux Salt' => 'none', 'Hayati Vapes' => 'none', $v => 'none*']], $board[$none]);
        self::assertSame([$say(0), ['Elux Salt' => 'none', 'Hayati Vapes' => 'none', $v => 'none*']], $board[$gone]);
        $ids = fn (array $query): array => array_keys(self::board($web->get('/ui/review/products', $query)));
        self::assertSame([$both], $ids(['cov' => 'every']));
        self::assertSame([$both, $elux], $ids(['cov' => 'on-eluxsalt']));
        self::assertSame([$site, $none, $gone], $ids(['cov' => 'missing-eluxsalt']));
        self::assertSame([$site, $elux, $none, $gone], $ids(['cov' => 'missing-hayativapes']));
        self::assertSame([$elux, $none, $gone], $ids(['cov' => 'missing-vapeandgo']));
        self::assertSame([$site, $elux, $none, $gone], $ids(['cov' => 'missing']));
        self::assertSame([$none, $gone], $ids(['cov' => 'none']));
        // The file says the same: the CW number is the link
        $csv = $web->get('/ui/review/products.csv', ['cov' => 'on-eluxsalt'])->body;
        self::assertStringContainsString(sprintf('Matched: CW-%06d', $elux), $csv);
        self::assertStringContainsString(Words::PRODUCT_STORE['none'], $csv);
    }

    public function testSimpleMatchingSaysItInWordsAndNoAddressMatchesOnSuchAShop(): void
    {
        $sku = $this->item('strict', 5, 'Simple');
        $off = $this->item('strict', 5, 'Simple off');
        $gone = $this->item('strict', 5, 'Simple gone');
        $sold = $this->item('strict', 5, 'Simple sold once');
        self::asked($this->elux, $sku);
        self::asked($this->elux, $gone, 700);
        $this->listing($this->elux, 'CW-SOLD', $sold);
        $web = $this->signIn($this->uiUser('mapper'));
        $page = $web->get('/ui/match');
        self::assertSame(200, $page->status, $page->describe());
        $xp = self::xp($page);
        $cell = static fn (int $id, string $code): string => self::squash($xp->evaluate('string(//tr[@id="m-' . $id . '"]/td[@data-channel="' . $code . '"])'));
        self::assertSame([Words::ITEM_PAGE['by_number'], 'Not sold here', 'Not sold here'], [$cell($sku, 'eluxsalt'), $cell($off, 'eluxsalt'), $cell($sku, 'hayativapes')]);
        self::assertSame(['Not on the site now', 'Not on the site now'], [$cell($gone, 'eluxsalt'), $cell($sold, 'eluxsalt')], 'as the item page says');
        self::assertSame(0, $xp->query('//td[@data-channel="eluxsalt" or @data-channel="hayativapes"]//form')->length, 'no box');
        self::assertSame(4, $xp->query('//td[@data-channel="vapeandgo"]//form')->length, 'the website has its box');
        // Joined into another item after its shop asked for it, found by its CW number: the kept item has the note
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$off, $gone]);
        self::asked($this->elux, $gone);
        $joined = self::xp($web->get('/ui/match', ['q' => sprintf('CW-%06d', $gone)]));
        self::assertSame('Not sold here', self::squash($joined->evaluate('string(//tr[@id="m-' . $gone . '"]/td[@data-channel="eluxsalt"])')));
        $words = Words::error('linked_by_number');
        foreach (["/ui/review/products/{$sku}/map", "/ui/review/products/{$sku}/map/options"] as $path) {
            $r = $web->get($path, ['channel' => 'eluxsalt']);
            self::assertSame([404, 'linked_by_number'], [$r->status, $r->errorCode()], $path);
            self::assertStringContainsString($words, $r->text());
        }
        $r = $web->get('/ui/match/options', ['channel' => 'eluxsalt', 'sku' => (string) $sku]);
        self::assertSame([404, 'linked_by_number'], [$r->status, $r->errorCode()]);
        $r = $web->post('/ui/match/apply', ['csrf' => $this->token($web), 'channel' => 'eluxsalt', 'sku_id' => (string) $sku, 'pick' => sprintf('CW-%06d', $sku)]);
        self::assertSame([404, 'linked_by_number'], [$r->status, $r->errorCode()]);
        self::assertSame(200, $web->get("/ui/review/products/{$sku}/map", ['channel' => 'vapeandgo'])->status);
    }
}
