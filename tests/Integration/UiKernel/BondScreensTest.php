<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Auth\Permissions;
use CW\Bond\BondService;
use CW\Bond\BondSwitch;
use CW\Caller;
use CW\Db;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Mapping\ItemSuggestions;
use CW\Receiving\GoodsReceipts;
use CW\Reports\ReportViews;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\StockViews;
use CW\Ui\Words;

/**
 * CW-1279 B2 round 2 (PLAN s6.7; docs/decisions.md BWS11): the screens that say "what we can sell" use the shops' figure (here + the bond while
 * the shops show it: Availability::FIGURE_ROWS / shopWarehouses), and where a person needs to know WHERE the stock is they see the bond's units
 * beside the figure ("<the bond's name>: N"). Stock by product, the Stock tiles, Home's units tile, the item page (one row per warehouse + the
 * total; the shelf is only here, the bond in a cell of its own: BE20), Reports > Stock by store and Low stock, the store's "Existing item" free figure, the Goods in stock hint.
 */
final class BondScreensTest extends KernelUiTestCase
{
    protected function handlers(Db $db): array
    {
        return DocumentHandlers::all($db);
    }

    private static function sys(): Caller
    {
        return Caller::system('bond_test');
    }

    private static function xp(UiResponse $r): \DOMXPath
    {
        return new \DOMXPath($r->dom());
    }

    private static function squash(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private function switchTo(bool $on): void
    {
        (new BondSwitch(self::$db, $this->stock))->set(self::sys(), $on, $on ? 'show the bond on the shops' : 'the bond off the shops');
    }

    public function testWhatWeCanSellCountsTheShownBondAndTheBondsUnitsAreShownWhereTheyAre(): void
    {
        $bond = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
        $bondId = $bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $bond->addBay(self::sys(), 'B', 2, 0, 'the first bay');
        $place = static fn (string $code): int => (int) self::$db->value('SELECT id FROM bond_place WHERE code = ?', [$code]);
        $vpg = $this->site('vapeandgo', 'live');
        $main = self::warehouseId('MAIN');
        $sku = $this->item('strict', 100, 'Elux Mr Blue 10mg');
        $only = $this->item('strict', 5, 'Elux Cola 20mg');
        foreach ([$sku, $only] as $s) {
            $bond->admit(self::sys(), $s);
        }
        $this->listing($vpg, 'V1', $sku);
        $this->listing($vpg, 'V2', $only);
        $bond->putIn(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $sku, 'place_id' => $place('B1'), 'qty' => 40],
            ['sku_id' => $only, 'place_id' => $place('B2'), 'qty' => 5]]); // here 60 and 0, the bond 40 and 5
        $code = sprintf('CW-%06d', $sku);
        $views = new StockViews(self::$db);
        $product = static function (int $id) use ($views): array {
            foreach ($views->products(['warehouse' => null, 'q' => '', 'show' => 'all', 'page' => 1], $views->warehouses())['rows'] as $r) {
                if ((int) $r['sku_id'] === $id) {
                    return $r;
                }
            }
            self::fail("no row for item {$id}");
        };
        $grns = new GoodsReceipts(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
        $reports = new ReportViews(self::$db);
        $storeUnits = static fn (): int => $reports->storeFigures([['id' => (int) $vpg->channelId, 'warehouse_id' => $main]])[(int) $vpg->channelId]['units'];
        $storeItem = static function (int $id) use ($reports, $vpg, $main): int {
            foreach ($reports->storeItems((int) $vpg->channelId, $main, '', 'all', 1)['rows'] as $r) {
                if ((int) $r['sku_id'] === $id) {
                    return (int) $r['available'];
                }
            }
            return PHP_INT_MIN;
        };
        $web = $this->signIn($this->uiUser('buyer'));
        $item = function () use ($web, $sku): array {
            $xp = self::xp($web->get("/ui/items/{$sku}"));
            $bondRow = $xp->query('//details[@id="it-wh"]//table/tbody/tr[th[contains(normalize-space(), "Bonded warehouse")]]')->item(0);
            return [
                'shelf' => self::squash((string) $xp->evaluate('string(//section[contains(@class, "item-strip")]/div[1]/p[contains(@class, "doc-step-big")])')),
                'bond' => self::squash((string) $xp->evaluate('string(//section[contains(@class, "item-strip")]/div[2][contains(@class, "item-bond")])')),
                'free' => self::squash((string) $xp->evaluate('string(//section[contains(@class, "item-strip")]//p[contains(@class, "free")])')),
                'total' => self::squash((string) $xp->evaluate('string(//details[@id="it-wh"]//table/tbody/tr[contains(@class, "sub")]/td[1])')),
                'tag' => $bondRow === null ? null : self::squash((string) $xp->evaluate('string(.//span[@class="tag"])', $bondRow)),
            ];
        };
        $units = fn (): string => self::squash((string) self::xp($web->get('/ui/'))->evaluate('string(//main//a[@data-tile="units"]/span[@class="hm-fig-n"])'));
        $low = function () use ($web): array {
            $xp = self::xp($web->get('/ui/reports/low-stock', ['show' => 'out']));
            $rows = [];
            foreach ($xp->query('//table[contains(@class, "report-low")]/tbody/tr[th/a]') ?: [] as $tr) {
                $rows[] = self::squash((string) $xp->evaluate('string(td[@data-label="' . Words::REPORTS['store_units'] . '"])', $tr));
            }
            $low = self::xp($web->get('/ui/reports/low-stock'));
            foreach ($low->query('//table[contains(@class, "report-low")]/tbody/tr[th/a]') ?: [] as $tr) {
                $rows[] = 'low ' . self::squash((string) $low->evaluate('string(td[@data-label="' . Words::REPORTS['store_units'] . '"])', $tr));
            }
            return $rows;
        };

        // Switch off: the shops sell here only; the bond's units are shown where they are
        self::assertSame([60, 40], [(int) $product($sku)['available'], (int) $product($sku)['w_' . $bondId]], 'Stock by product: what sells, and the bond\'s own column');
        $off = $views->figures()['in_stock'];
        self::assertSame(['shelf' => '60', 'bond' => 'Bonded warehouse 40 B1', 'free' => '60', 'total' => '60', 'tag' => Words::ITEM['not_sellable']], $item());
        self::assertSame('60', $units());
        self::assertSame(['0Bonded warehouse: 5'], $low(), 'Low stock: none left to sell, 5 in the bond');
        self::assertSame([60, 60, 0], [$storeUnits(), $storeItem($sku), $storeItem($only)]);
        self::assertSame(60, (new ItemSuggestions(self::$db))->lookup((int) $vpg->channelId, $code)['free']);
        self::assertSame(['on_hand' => 60, 'available' => 60, 'bond' => 40], $grns->stockNow([$sku])[$sku]);

        // Switch on: what we can sell is here + the bond everywhere; the shelf stays here only
        $this->switchTo(true);
        self::assertSame(100, (int) $product($sku)['available']);
        self::assertSame($off + 1, $views->figures()['in_stock'], 'the item only in the bond now counts as in stock');
        self::assertSame(['shelf' => '60', 'bond' => 'Bonded warehouse 40 B1', 'free' => '100', 'total' => '100', 'tag' => ''], $item(),
            'one row per warehouse + the total; the shown bond is not "not for sale"');
        self::assertSame('105', $units());
        self::assertSame(['low 5Bonded warehouse: 5'], $low(), 'Low stock: 5 the shops can sell (all in the bond)');
        self::assertSame([105, 100, 5], [$storeUnits(), $storeItem($sku), $storeItem($only)]);
        self::assertSame(100, (new ItemSuggestions(self::$db))->lookup((int) $vpg->channelId, $code)['free']);
        self::assertSame(['on_hand' => 60, 'available' => 100, 'bond' => 40], $grns->stockNow([$sku])[$sku], 'the delivery lands here: 60 here');
    }

    /**
     * CW-1306 BE20 (the owner, 23 Dec 2026: "one more cell here to show what on the other warehouse"): the item page's stock strip has a cell of
     * its own for the bond, right after "On the shelf": its units and the places they stand in (a link for who may see the Bond pages). Only for
     * an item the bond holds or may hold; every other item keeps its four cells. An allowed item the bond holds none of shows 0.
     */
    public function testTheItemPageHasACellForTheOtherWarehouse(): void
    {
        $bond = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
        $bondId = $bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $bond->addBay(self::sys(), 'A', 2, 5, 'the first bay');
        $place = fn (string $c): int => (int) self::$db->value('SELECT id FROM bond_place WHERE code = ? AND warehouse_id = ?', [$c, $bondId]);
        $in = $this->item('strict', 1000, 'Elux Banana 5mg');
        $allowed = $this->item('strict', 7, 'Elux Cherry 5mg');
        $other = $this->item('strict', 9, 'Xros pod');
        $bond->admit(self::sys(), $in);
        $bond->admit(self::sys(), $allowed);
        $lines = [];
        foreach (['A2-1' => 20, 'A1-2' => 300, 'A1-1' => 100, 'A1-3' => 5, 'A1-4' => 5] as $code => $qty) {
            $lines[] = ['sku_id' => $in, 'place_id' => $place($code), 'qty' => $qty];
        }
        $bond->putIn(self::sys(), bin2hex(random_bytes(16)), $lines);
        $cells = static function (UiResponse $r): array {
            $xp = self::xp($r);
            $out = [];
            foreach ($xp->query('//section[contains(@class, "item-strip")]/div[contains(@class, "doc-step")]') ?: [] as $d) {
                $out[] = self::squash((string) $xp->evaluate('string(.)', $d));
            }
            return $out;
        };
        $web = $this->signIn($this->uiUser('stock_controller'));
        $page = $web->get("/ui/items/{$in}");
        $got = $cells($page);
        self::assertCount(5, $got);
        self::assertSame('On the shelf 570', $got[0], 'the shelf is only here, and says nothing of the bond any more');
        self::assertSame('Bonded warehouse 430 A1-1, A1-2, A1-3, A1-4 and 1 more', $got[1], 'its places in the walking order, four at most');
        $code = sprintf('CW-%06d', $in);
        self::assertSame('/ui/bond?q=' . $code, (string) self::xp($page)->evaluate('string(//div[contains(@class, "item-bond")]//a/@href)'));
        self::assertStringContainsString('A1-2', $web->get('/ui/bond', ['q' => $code])->body, 'the link shows the item\'s places');

        $got = $cells($web->get("/ui/items/{$allowed}"));
        self::assertCount(5, $got);
        self::assertSame('Bonded warehouse 0', $got[1], 'allowed there, none there now');
        self::assertCount(4, $cells($web->get("/ui/items/{$other}")), 'an item that has nothing to do with the bond keeps its four cells');

        // Every unit taken out again: the cell stays, with 0 and no place.
        foreach ($lines as $l) {
            $bond->takeOut(self::sys(), bin2hex(random_bytes(16)), [$l]);
        }
        self::assertSame(['On the shelf 1,000', 'Bonded warehouse 0'], array_slice($cells($web->get("/ui/items/{$in}")), 0, 2));
    }

    /** Who may not open the Bond pages sees the units and the places too, never a link that refuses them. */
    public function testTheCellHasNoLinkForWhoMayNotSeeTheBondPages(): void
    {
        $bond = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
        $bondId = $bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $bond->addBay(self::sys(), 'A', 1, 2, 'the first bay');
        $in = $this->item('strict', 50, 'Elux Banana 5mg');
        $bond->admit(self::sys(), $in);
        $bond->putIn(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $in, 'place_id' => (int) self::$db->value("SELECT id FROM bond_place WHERE code = 'A1-1'"), 'qty' => 30]]);
        foreach (['stock_controller' => 1, 'warehouse' => 0, 'buyer' => 0] as $role => $links) {
            self::assertSame($links === 1, Permissions::can([$role], 'bond.view'), $role);
            $xp = self::xp($this->signIn($this->uiUser($role))->get("/ui/items/{$in}"));
            self::assertSame('Bonded warehouse 30 A1-1', self::squash((string) $xp->evaluate('string(//div[contains(@class, "item-bond")])')), $role);
            self::assertSame($links, (int) $xp->evaluate('count(//div[contains(@class, "item-bond")]//a)'), $role);
        }
    }
}
