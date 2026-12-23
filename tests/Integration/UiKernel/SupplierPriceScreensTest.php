<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Files\FileStore;
use CW\Files\LocalFileStorage;
use CW\Receiving\GoodsReceipts;
use CW\Suppliers\SupplierItems;
use CW\Tests\Integration\Reorder\ReorderFixtures;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Html;
use CW\Ui\Words;

/**
 * CW-1301 on the screens (docs/decisions.md SP3-SP5): the supplier's price in force with where it comes from on Reorder, the item's page, the
 * supplier's products and page, read only (nothing that is typed or loaded back is filled with it); the order's product box offers it and the
 * supplier invoice's keeps the price on file; "Create draft orders" says how many products still need a price.
 */
final class SupplierPriceScreensTest extends KernelUiTestCase
{
    use ReorderFixtures;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/cw_sp_ui_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/store', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        exec('chmod -R u+w ' . escapeshellarg($this->dir) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    private static function ago(int $days): string
    {
        return (new \DateTimeImmutable("-{$days} days", new \DateTimeZone('Europe/London')))->format('Y-m-d');
    }

    /** A final delivery of 2 packs of each, that came 2 days ago. @param array<int, string> $prices product => price a piece @return string its number */
    private function came(int $supplierId, array $prices): string
    {
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db));
        $grns = new GoodsReceipts(self::$db, $docs, null, fn (): FileStore => new FileStore(self::$db, new LocalFileStorage($this->dir . '/store')));
        $desk = Caller::staff($this->uiUser('purchasing_desk')['id']);
        $lines = [];
        foreach ($prices as $sku => $price) {
            (new ItemCards(self::$db))->save(Caller::staff($this->uiUser('stock_controller')['id']), $sku, 0, ['product_type' => 'coil', 'duty_liable' => 'no']);
            $lines[] = ['sku_id' => $sku, 'packs' => 2, 'units_per_pack' => 1, 'pack_price' => $price];
        }
        $d = $grns->createDraft($desk, $supplierId, ['invoice_number' => 'SP-' . bin2hex(random_bytes(3)), 'received_at' => self::ago(2) . ' 09:15', 'paper_sheet' => '1',
            'backdate_reason' => 'Keyed later from the sheet']);
        $d = $grns->saveDraft($desk, $d->id, $d->version, [], $lines);
        $pdf = $this->dir . '/invoice-' . bin2hex(random_bytes(3)) . '.pdf';
        file_put_contents($pdf, (new \CW\Output\PdfWriter('Invoice ' . bin2hex(random_bytes(4)), 'test', true))->output());
        $grns->attach($desk, $d->id, $pdf, 'invoice.pdf', 'supplier_invoice');
        $d = $grns->bench(Caller::staff($this->uiUser('goods_in')['id']), $d->id, $docs->get($d->id)->version, ['paperwork_ok' => '1'],
            array_fill_keys(range(1, count($lines)), ['stamp_on_pack' => '1', 'stamp_type' => 'digital']));
        return (string) $grns->post($desk, $d->id, $docs->get($d->id)->version)->number;
    }

    /** A product on the Reorder list (a smallest stock of 50), bought from $supplierId, its price typed 20 days ago (none: no price). @return array{0: int, 1: int} */
    private function wanted(Caller $buyer, int $supplierId, string $name, int $upp, ?string $price): array
    {
        $sku = $this->brandItem($name, 'Elux');
        $si = (new SupplierItems(self::$db))->create($buyer, $supplierId, $sku, ['units_per_pack' => (string) $upp, 'is_preferred' => '1'],
            $price === null ? null : ['pack_price' => $price, 'effective_on' => self::ago(20)]);
        self::$db->exec("INSERT INTO item_reorder (sku_id, min_stock, updated_actor) VALUES (?, 50, 'system:test')", [$sku]);
        return [$sku, (int) $si['id']];
    }

    private static function squash(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** The text of what $xpath finds first ('' none). */
    private static function text(UiResponse $r, string $xpath): string
    {
        return self::squash((string) (new \DOMXPath($r->dom()))->evaluate("string({$xpath})"));
    }

    public function testThePriceInForceAndWhereItComesFromOnThePages(): void
    {
        $buyer = $this->staffUser('buyer');
        $s = $this->reorderSupplier($buyer, 'Pages Wholesale');
        $sid = (int) $s['id'];
        [$jump, $siJump] = $this->wanted($buyer, $sid, 'Elux jumped price', 1, '0.45');
        [$typed] = $this->wanted($buyer, $sid, 'Elux typed price', 10, '8.00');
        [$none] = $this->wanted($buyer, $sid, 'Elux no price at all', 1, null);
        [$filled] = $this->wanted($buyer, $sid, 'Elux priced by a delivery', 5, null);
        $loose = $this->brandItem('Elux not set up here', 'Elux');
        $grn = $this->came($sid, [$jump => '0.95', $filled => '1.20', $loose => '1.75']);
        $this->refreshLines();
        $from = "from delivery {$grn}, " . Html::day(self::ago(2));
        $was = 'was £0.45 on ' . Html::day(self::ago(20));
        $web = $this->signIn($this->uiUser('buyer'));

        // Reorder: the price a pack, where it comes from, what it was when it jumped; "No price yet".
        $page = $web->get('/ui/purchasing/reorder', ['show' => 'all']);
        self::assertSame(200, $page->status, $page->describe());
        $cost = static fn (int $sku): string => self::text($page, '//table[contains(@class, "reorder")]/tbody/tr[th/a[normalize-space(.)="' . sprintf('CW-%06d', $sku)
            . '"]]/td[@data-label="' . Words::REORDER['value_label'] . '"]');
        self::assertStringContainsString("£0.95 a pack {$from} {$was}", $cost($jump));
        self::assertStringContainsString('£8.00 a pack typed ' . Html::day(self::ago(20)), $cost($typed));
        self::assertStringContainsString("£6.00 a pack {$from}", $cost($filled));
        self::assertStringNotContainsString('was', $cost($filled));
        self::assertSame('–', $cost($none), 'no price: a dash (RL1), and its chip');
        self::assertStringContainsString(Words::REORDER_FLAG['no_price'], self::text($page, '//table[contains(@class, "reorder")]/tbody/tr/th[a[normalize-space(.)="'
            . sprintf('CW-%06d', $none) . '"]]'));
        self::assertStringContainsString(',0.9500,', $web->get('/ui/purchasing/reorder.csv', ['show' => 'all'])->body);

        // The item's page, Suppliers.
        $item = $web->get("/ui/items/{$jump}");
        self::assertSame(200, $item->status, $item->describe());
        self::assertStringContainsString("price £0.95, {$from}", self::squash($item->text()));
        self::assertStringContainsString($was, $item->text());
        // The supplier's products: shown; the file (it can be loaded back) keeps what is on file.
        $list = $web->get("/ui/purchasing/suppliers/{$sid}/items");
        $row = static fn (int $sku): string => self::text($list, '//table[contains(@class, "supplier-items")]/tbody/tr[contains(th, "' . sprintf('CW-%06d', $sku)
            . '")]/td[@data-label="' . Words::SUPPLIER_ITEMS['per_pack'] . '"]');
        self::assertSame("£0.95 {$from} {$was}", $row($jump));
        self::assertSame("£6.00 {$from}", $row($filled));
        self::assertSame('', $row($none));
        $csv = $web->get("/ui/purchasing/suppliers/{$sid}/items.csv")->body;
        self::assertStringContainsString(',0.4500,', $csv);
        self::assertStringNotContainsString('0.9500', $csv);
        self::assertStringContainsString($from, self::squash($web->get("/ui/purchasing/suppliers/{$sid}", ['tab' => 'items'])->text()), 'the supplier\'s Items and packs tab');
        // One of them: the price now, and the form to type a new one empty as before.
        $one = $web->get("/ui/purchasing/supplier-items/{$siJump}");
        self::assertStringContainsString("£0.95 a pack (£0.95 an item), {$from}", self::squash($one->text()));
        self::assertStringContainsString($was, $one->text());
        self::assertSame('', $one->form('/price')['pack_price'] ?? null);
        // The supplier's page: how many have no price at all (not the one a delivery gave a price).
        $sup = $web->get("/ui/purchasing/suppliers/{$sid}");
        self::assertSame('1', self::text($sup, '//div[@class="doc-step"][p[normalize-space(.)="' . Words::SUPPLIER['fig_no_price'] . '"]]/p[@class="doc-step-big"]'));

        // The order's product box: the price in force, also for a product not set up here; the supplier invoice's: the price on file.
        $box = static fn (UiResponse $r): array => array_map(static fn (\DOMElement $li): string => $li->getAttribute('data-price'),
            iterator_to_array((new \DOMXPath($r->dom()))->query('//ul[@data-po-choices]/li')));
        $ask = static fn (int $sku): array => ['supplier' => (string) $sid, 'q' => sprintf('CW-%06d', $sku)];
        self::assertSame([['0.95'], ['6.00'], ['1.75'], ['']], array_map(static fn (int $sku): array => $box($web->get('/ui/purchasing/orders/products', $ask($sku))),
            [$jump, $filled, $loose, $none]));
        self::assertSame(['0.95'], $box($web->get('/ui/purchasing/orders/products', ['supplier' => (string) $sid, 'q' => 'elux jumped'])), 'found by its name');
        $desk = $this->signIn($this->uiUser('purchasing_desk'));
        self::assertSame([['0.45'], ['']], array_map(static fn (int $sku): array => $box($desk->get('/ui/purchasing/invoices/products', $ask($sku))), [$jump, $loose]));
    }

    public function testCreateDraftOrdersSaysHowManyNeedAPrice(): void
    {
        $s = $this->listScenario();
        [$none] = $this->wanted($s['buyer'], (int) $s['s1']['id'], 'Elux no price here', 10, null);
        [$none2] = $this->wanted($s['buyer'], (int) $s['s1']['id'], 'Elux no price here either', 10, null);
        [$own] = $this->wanted($s['buyer'], (int) $s['s1']['id'], 'Elux of the shop', 10, null);
        $this->refreshLines();
        $web = $this->signIn($this->uiUser('buyer'));
        // Drawn before the product became the shop's own: it stays ticked on the page.
        $form = $web->get('/ui/purchasing/reorder', ['show' => 'all'])->form('/ui/purchasing/reorder/draft');
        self::assertArrayHasKey("packs_{$own}", $form);
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, NOW(6), 'the shop own', 'system:test', NOW(6))", [$own, $s['vpg']]);
        $shop = (string) self::$db->value('SELECT name FROM channel WHERE id = ?', [$s['vpg']]);
        foreach ([$s['d'], $s['e']] as $sku) {
            unset($form["pick_{$sku}"]);
        }
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertSame(303, $r->status, $r->describe());
        $done = $web->follow($r);
        $made = array_map(static fn (\DOMNode $li): string => self::squash((string) $li->textContent), iterator_to_array((new \DOMXPath($done->dom()))->query(
            '//section[@aria-labelledby="created-h"]/ul[1]/li')));
        self::assertCount(2, $made);
        self::assertStringContainsString(Words::say('REORDER_ENGINE', 'made_no_price_many', 2), $made[0]);
        self::assertSame('2 products have no price yet: type it on the order', Words::say('REORDER_ENGINE', 'made_no_price_many', 2));
        self::assertStringNotContainsString('no price', $made[1]);
        self::assertStringContainsString('Elux of the shop ' . sprintf('CW-%06d', $own) . ' – ' . Words::say('REORDER_ENGINE', 'skip_own_item', $shop), self::squash($done->text()));

        // One draft and nothing left out: straight to the order, which says it once.
        self::$db->exec('UPDATE item_reorder SET min_stock = 500 WHERE sku_id = ?', [$none]);
        $this->refreshLines();
        $form = $web->get('/ui/purchasing/reorder', ['q' => sprintf('CW-%06d', $none), 'show' => 'all'])->form('/ui/purchasing/reorder/draft');
        $form["pick_{$none}"] = '1';
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertMatchesRegularExpression('#^/ui/purchasing/orders/\d+\?notice=created&unpriced=1$#', (string) $r->location(), $r->describe());
        self::assertStringContainsString(Words::say('DOC_GRID', 'unpriced_one', (string) $s['s1']['name']), $web->follow($r)->text());
        self::assertGreaterThan($none, $none2);
    }
}
