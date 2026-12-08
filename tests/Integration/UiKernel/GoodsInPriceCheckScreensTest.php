<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\CwException;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Receiving\GoodsReceipts;
use CW\Settings;
use CW\Suppliers\Suppliers;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\ReceivingController;
use CW\Ui\Words;

/**
 * CW-1237 (docs/decisions.md GIP1-GIP5; the owner, 8 Dec 2026: "Yes, build it"): a Goods in line received against its order, the item not set up
 * with the supplier, keyed as 25 x each at £2.75, then changed on the paper to 5 packs of 5 kept £2.75 as the price of a pack of 5 (GRN-000034,
 * and 115 lines of 26 deliveries). Now the price a pack follows the items a pack (the price an item stays £2.75: £13.75 a pack), with or
 * without the script and for goods in, who never sees a price; a price the person types stands. A line whose price an item is more than 10%
 * away from its order line's is said on its line (the figures only to the buying desk) and booking in asks once ("the prices are right"),
 * checked again by the posting under its lock and recorded in the audit; within 10%, or without an order, nothing changes.
 */
final class GoodsInPriceCheckScreensTest extends KernelUiTestCase
{
    private string $dir;
    private string|false $prevStore = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/cw_gp_ui_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/store', 0700);
        $this->prevStore = getenv('CW_FILE_STORE_DIR');
        putenv('CW_FILE_STORE_DIR=' . $this->dir . '/store');
    }

    protected function tearDown(): void
    {
        putenv($this->prevStore === false ? 'CW_FILE_STORE_DIR' : 'CW_FILE_STORE_DIR=' . $this->prevStore);
        exec('chmod -R u+w ' . escapeshellarg($this->dir) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------------------------------

    /** @return array<string, mixed> an active supplier created by $buyerId and approved by a reviewer */
    private function supplier(int $buyerId, string $name): array
    {
        $sup = new Suppliers(self::$db);
        $s = $sup->create(Caller::staff($buyerId), ['name' => $name, 'address_line1' => '3 Mill Lane', 'postcode' => 'M1 1AA',
            'email' => 'sales@' . strtolower(str_replace(' ', '', $name)) . '.example', 'payment_terms' => '30 days', 'dd_checked_on' => gmdate('Y-m-d', time() - 7 * 86400),
            'dd_checked_by' => (string) $buyerId, 'dd_next_review_on' => gmdate('Y-m-d', time() + 365 * 86400)]);
        $s = $sup->requestActivation(Caller::staff($buyerId), (int) $s['id'], (int) $s['version']);
        $task = (int) self::$db->value("SELECT id FROM review_task WHERE subject_type = 'supplier' AND subject_id = ? AND state = 'open'", [(int) $s['id']]);
        return $sup->approve(Caller::staff($this->uiUser('reviewer')['id']), $task, null);
    }

    private function receipts(): GoodsReceipts
    {
        return new GoodsReceipts(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
    }

    private static function docVersion(int $id): int
    {
        return (int) self::$db->value('SELECT version FROM document WHERE id = ?', [$id]);
    }

    private function pdf(): string
    {
        $p = new \CW\Output\PdfWriter('Invoice ' . bin2hex(random_bytes(4)), 'test', true);
        $path = $this->dir . '/invoice-' . bin2hex(random_bytes(3)) . '.pdf';
        file_put_contents($path, $p->output());
        return $path;
    }

    /**
     * GRN-000034's shape: an approved order of 25 x each at £2.75 of a coil NOT set up with the supplier (no supplier item), and a delivery
     * made from it by the purchasing desk (its lines copied: 25 x each at £2.75, against order line 1).
     *
     * @return array{s: array<string, mixed>, sku: int, code: string, po: int, grn: int, desk: array<string, mixed>}
     */
    private function fromTheOrder(string $name, string $orderPrice = '2.75'): array
    {
        $buyer = $this->uiUser('buyer');
        $s = $this->supplier($buyer['id'], $name);
        $sku = self::makeSku($name . ' coil');
        (new ItemCards(self::$db))->save(Caller::staff($this->uiUser('stock_controller')['id']), $sku, 0, ['product_type' => 'coil', 'duty_liable' => 'no']);
        $pos = new PurchaseOrders(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
        $po = $pos->createDraft(Caller::staff($buyer['id']), (int) $s['id'], []);
        $po = $pos->saveDraft(Caller::staff($buyer['id']), $po->id, $po->version, [], [['sku_id' => $sku, 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => $orderPrice]]);
        $po = $pos->approve(Caller::staff($buyer['id']), $po->id, $po->version);
        self::assertNull(self::$db->value('SELECT supplier_item_id FROM po_line WHERE document_id = ? AND line_no = 1', [$po->id]), 'not set up with the supplier');
        $desk = $this->uiUser('purchasing_desk');
        $grn = $this->receipts()->createDraft(Caller::staff($desk['id']), (int) $s['id'], ['invoice_number' => strtoupper(substr($name, 0, 3)) . '-' . $sku], $po->id, true);
        self::assertSame([[null, 1, 25, '2.7500', 1]], array_map(static fn (array $r): array => [$r['supplier_item_id'] === null ? null : (int) $r['supplier_item_id'],
            (int) $r['units_per_pack'], (int) $r['packs'], (string) $r['pack_price'], (int) $r['po_line_no']],
            self::$db->all('SELECT supplier_item_id, units_per_pack, packs, pack_price, po_line_no FROM grn_line WHERE document_id = ?', [$grn->id])), 'the order\'s line copied');
        return ['s' => $s, 'sku' => $sku, 'code' => (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]), 'po' => $po->id, 'grn' => $grn->id, 'desk' => $desk];
    }

    /** @return array<string, string> the one page's form */
    private static function onePage(UiResponse $page, int $id): array
    {
        $f = $page->form("/ui/receiving/{$id}/lines", true);
        self::assertNotSame([], $f, 'the one page: ' . $page->describe() . ' ' . implode(' | ', array_slice(self::$log, -2)));
        return $f;
    }

    private static function textOf(UiResponse $page, string $xpath): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) (new \DOMXPath($page->dom()))->evaluate('string(' . $xpath . ')')));
    }

    /** @return array{0: string, 1: int} the line's pack price and items a pack as saved */
    private static function saved(int $id, int $no = 1): array
    {
        $r = self::$db->one('SELECT pack_price, units_per_pack FROM grn_line WHERE document_id = ? AND line_no = ?', [$id, $no]) ?? [];
        return [(string) ($r['pack_price'] ?? ''), (int) ($r['units_per_pack'] ?? 0)];
    }

    /** The delivery made ready to book in on its page (Paperwork, the line checked "All fine", the invoice copy): one save. */
    private function ready(KernelBrowser $web, int $id): UiResponse
    {
        $saved = $web->postMultipart("/ui/receiving/{$id}/lines", ['paperwork_ok' => '1', 'fine' => '1', 'file_role' => 'supplier_invoice']
            + self::onePage($web->get("/ui/receiving/{$id}"), $id), ['file' => ['path' => $this->pdf(), 'name' => 'invoice.pdf']]);
        self::assertSame(303, $saved->status, $saved->describe());
        $page = $web->follow($saved);
        self::assertSame(Words::RECEIPT['ready_tag'], self::textOf($page, '//details[@id="ready"]/summary'), 'nothing else stops it');
        return $page;
    }

    private static function confirmed(int $id): int
    {
        return (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'grn.prices_confirmed' AND entity_type = 'document' AND entity_id = ?", [(string) $id]);
    }

    // ------------------------------------------------------------------------------------------
    // GIP1: the price a pack follows the items a pack
    // ------------------------------------------------------------------------------------------

    /**
     * GRN-000034 again: 25 x each at £2.75 changed to 5 packs of 5. Without the script (the price box as drawn, for packs of 1) the price a
     * pack becomes £13.75 (still £2.75 an item), and the page says "= £2.75 each" beside it; back to single items: £2.75 again. A price the
     * person typed with the change is theirs; the script's moved price (its line_N_price_upp says the pack) is never moved twice.
     */
    public function testThePackPriceFollowsTheItemsAPack(): void
    {
        $o = $this->fromTheOrder('Pack Follows Ltd');
        $id = $o['grn'];
        $desk = $this->signIn($o['desk']);
        $page = $desk->get("/ui/receiving/{$id}");
        $f = self::onePage($page, $id);
        self::assertSame(['1', '2.75', '1'], [$f['line_1_upp'], $f['line_1_price'], $f['line_1_price_upp'] ?? null], 'the price box, and the pack its price is for');

        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '5', 'line_1_packs' => '5', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['13.7500', 5], self::saved($id), 'packs of 5 at £2.75 an item: £13.75 a pack');
        $page = $desk->follow($r);
        self::assertSame(Words::say('GI', 'each', '2.75'), self::textOf($page, '//tr[@data-gi-price="1"]//*[@data-gi-each]'), 'the price an item beside the pack\'s');
        self::assertSame(0, (new \DOMXPath($page->dom()))->query('//*[@data-gi-price-gap]')->length, 'the same price an item as the order: no warning');
        self::assertSame(0, (new \DOMXPath($page->dom()))->query('//input[@name="prices_ok"]')->length, 'nothing to ask');
        $f = self::onePage($page, $id);
        self::assertSame(['5', '13.75', '5'], [$f['line_1_upp'], $f['line_1_price'], $f['line_1_price_upp']]);

        // Back to single items: £2.75 a pack again.
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '1', 'line_1_packs' => '25', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['2.7500', 1], self::saved($id));

        // A price typed with the change (no script): the person's, for the pack as it is now.
        $f = self::onePage($desk->follow($r), $id);
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '5', 'line_1_packs' => '5', 'line_1_price' => '13.50', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['13.5000', 5], self::saved($id), 'typed: it stands');

        // The script moved the price as the items a pack changed and says which pack it is for: taken as it is (never moved twice).
        $f = self::onePage($desk->follow($r), $id);
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '10', 'line_1_packs' => '2', 'line_1_price' => '27.00', 'line_1_price_upp' => '10', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['27.0000', 10], self::saved($id));
        // ... and a price the person typed back to the old figure after the script moved it (the script says it is for packs of 2): theirs too.
        $f = self::onePage($desk->follow($r), $id);
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '2', 'line_1_packs' => '10', 'line_1_price' => '27.00', 'line_1_price_upp' => '2', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['27.0000', 2], self::saved($id), 'typed back on purpose: it stands');
    }

    /** Goods in never sees a price (GV6): its page has no price box, and its change of the items a pack keeps the price an item too. */
    public function testGoodsInChangesTheItemsAPackAndThePriceAnItemStays(): void
    {
        $o = $this->fromTheOrder('Goods In Packs Ltd');
        $id = $o['grn'];
        $gi = $this->signIn($this->uiUser('goods_in'));
        $page = $gi->get("/ui/receiving/{$id}");
        $f = self::onePage($page, $id);
        self::assertArrayNotHasKey('line_1_price', $f, 'no price box for goods in');
        self::assertArrayNotHasKey('line_1_price_upp', $f);
        self::assertStringNotContainsString('£', $page->text(), 'no price on its page');
        $r = $gi->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '5', 'line_1_packs' => '5', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['13.7500', 5], self::saved($id), 'the price an item kept: £13.75 a pack of 5');
        self::assertStringNotContainsString('£', $gi->follow($r)->text());
    }

    /** The rule itself (ReceivingController::pricePerPackKept): what is moved, what stands, half-up to 4 decimals, what is left to the save. */
    public function testThePriceKeptRule(): void
    {
        $k = static fn (?string $sent, string $stored, int $was, int $now, ?string $for): ?string => ReceivingController::pricePerPackKept($sent, $stored, $was, $now, $for);
        self::assertSame('13.7500', $k(null, '2.7500', 1, 5, null), 'no price box: the line\'s own price, moved');
        self::assertSame('13.7500', $k('2.75', '2.7500', 1, 5, '1'), 'the box as drawn, unmoved: moved');
        self::assertSame('13.7500', $k('2.75', '2.7500', 1, 5, null), 'an older page without the pack it is for: as drawn');
        self::assertSame('13.75', $k('13.75', '2.7500', 1, 5, '5'), 'the script moved it: as sent');
        self::assertSame('2.75', $k('2.75', '2.7500', 1, 5, '5'), 'typed back for packs of 5: theirs');
        self::assertSame('12.00', $k('12.00', '2.7500', 1, 5, '1'), 'typed (another figure): theirs');
        self::assertSame('3.3333', $k(null, '10.0000', 3, 1, null), '10.00 for 3 is 3.3333 each, half-up');
        self::assertSame('6.6667', $k(null, '10.0000', 3, 2, null));
        self::assertSame('0.0000', $k(null, '0.0000', 1, 5, null), 'a free line stays free');
        self::assertNull($k('', '2.7500', 1, 5, '1'), 'an empty box: the save\'s own price, as before');
        self::assertSame('abc', $k('abc', '2.7500', 1, 5, '1'), 'not a price: left to the save to refuse');
        self::assertSame('2.75', $k('2.75', '2.7500', 5, 5, '5'), 'the items a pack unchanged: as sent');
        self::assertSame('£2.75', '£' . ReceivingController::eachPrice(137500, 5));
        self::assertSame('3.3333', ReceivingController::eachPrice(100000, 3));
    }

    // ------------------------------------------------------------------------------------------
    // GIP2: a price far from the order's: said on its line, asked once before booking in
    // ------------------------------------------------------------------------------------------

    /**
     * The slip as it happened: 5 packs of 5 at £2.75 a pack (£0.55 an item, the order says £2.75). Its line says so in plain words, and the
     * page asks once over the bar. "Book in" without the tick (the one page's, and the other route's) is refused in those words, the delivery
     * a draft and nothing booked; with it, booked in, and the audit keeps who confirmed which prices.
     */
    public function testAPriceFarFromTheOrderIsSaidAndAskedOnceBeforeBookingIn(): void
    {
        $o = $this->fromTheOrder('Far Price Ltd');
        $id = $o['grn'];
        $svc = $this->receipts();
        $svc->saveDraft(Caller::staff($o['desk']['id']), $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 5, 'units_per_pack' => 5,
            'pack_price' => '2.75', 'po_line_no' => 1]]);
        $desk = $this->signIn($o['desk']);
        $page = $this->ready($desk, $id);
        $said = Words::say('GI', 'price_gap', '0.55', '2.75');
        self::assertSame('£0.55 each here, the order says £2.75 each.', $said, 'the owner\'s example, in plain words');
        self::assertSame($said, self::textOf($page, '//tr[@id="line-1"]//*[@data-gi-price-gap]'), 'said on its line');
        self::assertSame(Words::say('GI', 'price_gap_line', 1, $o['code'], $said), self::textOf($page, '//section[@id="gi-price-ask"]//ul/li'));
        $stamp = (string) (new \DOMXPath($page->dom()))->evaluate('string(//input[@name="prices_ok"]/@value)');
        self::assertSame(GoodsReceipts::priceGapsStamp($svc->priceGaps($id)), $stamp, 'the question\'s answer is the stamp of the prices shown');
        self::assertArrayNotHasKey('prices_ok', self::onePage($page, $id), 'not ticked before the person ticks it');

        // Book in without the tick: refused in the line's words, nothing booked.
        $no = $desk->post("/ui/receiving/{$id}/lines", ['action' => 'post'] + self::onePage($page, $id));
        self::assertSame(422, $no->status, $no->describe());
        $refusal = self::textOf($no, '//div[contains(@class, "gi-refused")]/p');
        self::assertSame(Words::RECEIPT_ERROR['saved_not_booked_lead'] . ' ' . Words::say('GI', 'price_gap_line', 1, $o['code'], $said) . ' '
            . Words::say('RECEIPT_ERROR', 'prices_unconfirmed', Words::GI['prices_ok']), $refusal);
        self::assertSame('draft', self::$db->value('SELECT status FROM document WHERE id = ?', [$id]));
        self::assertSame(0, self::confirmed($id));
        // The other "Book in" route: the same check, the same words.
        $no2 = $desk->post("/ui/receiving/{$id}/post", ['version' => (string) self::docVersion($id), 'csrf' => self::onePage($no, $id)['csrf']]);
        self::assertSame(422, $no2->status, $no2->describe());
        self::assertStringContainsString(Words::RECEIPT_ERROR['not_booked_lead'] . ' ' . Words::say('GI', 'price_gap_line', 1, $o['code'], $said), $no2->text());
        self::assertSame('draft', self::$db->value('SELECT status FROM document WHERE id = ?', [$id]));
        // A tick of other prices (an older page's): refused too.
        $no3 = $desk->post("/ui/receiving/{$id}/lines", ['action' => 'post', 'prices_ok' => str_repeat('0', 20)] + self::onePage($no2, $id));
        self::assertSame(422, $no3->status, $no3->describe());
        self::assertSame('draft', self::$db->value('SELECT status FROM document WHERE id = ?', [$id]));

        // Ticked: booked in, and recorded.
        $yes = $desk->post("/ui/receiving/{$id}/lines", ['action' => 'post', 'prices_ok' => $stamp] + self::onePage($no3, $id));
        self::assertSame("/ui/receiving/{$id}?notice=posted", $yes->location(), $yes->describe());
        self::assertSame('posted', self::$db->value('SELECT status FROM document WHERE id = ?', [$id]));
        self::assertSame(1, self::confirmed($id));
        $detail = (array) json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = 'grn.prices_confirmed' AND entity_id = ?", [(string) $id]), true);
        self::assertEquals(['pct' => 10, 'lines' => [['line' => 1, 'sku' => $o['code'], 'each' => '0.550000', 'order_each' => '2.750000']]], $detail);
        self::assertSame((int) $o['desk']['id'], (int) self::$db->value("SELECT staff_user_id FROM audit_log WHERE action = 'grn.prices_confirmed' AND entity_id = ?", [(string) $id]));
    }

    /**
     * Goods in is asked too, without a figure (GV6): its line and the question say the price is more than 10% away from the order's; its
     * "Book in" without the tick is refused in those words; with it, booked in.
     */
    public function testGoodsInIsAskedWithoutAFigure(): void
    {
        $o = $this->fromTheOrder('Hidden Price Ltd');
        $id = $o['grn'];
        $this->receipts()->saveDraft(Caller::staff($o['desk']['id']), $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1,
            'pack_price' => '3.10', 'po_line_no' => 1]]);
        $gi = $this->signIn($this->uiUser('goods_in'));
        $page = $this->ready($gi, $id);
        $hidden = Words::say('GI', 'price_gap_hidden', 10);
        self::assertSame($hidden, self::textOf($page, '//tr[@id="line-1"]//*[@data-gi-price-gap]'));
        self::assertStringNotContainsString('£', $page->text(), 'no figure for goods in');
        $stamp = (string) (new \DOMXPath($page->dom()))->evaluate('string(//input[@name="prices_ok"]/@value)');
        self::assertNotSame('', $stamp);
        $no = $gi->post("/ui/receiving/{$id}/lines", ['action' => 'post'] + self::onePage($page, $id));
        self::assertSame(422, $no->status, $no->describe());
        self::assertStringContainsString(Words::say('GI', 'price_gap_line', 1, $o['code'], $hidden), $no->text());
        self::assertStringNotContainsString('£', $no->text());
        $yes = $gi->post("/ui/receiving/{$id}/lines", ['action' => 'post', 'prices_ok' => $stamp] + self::onePage($no, $id));
        self::assertSame("/ui/receiving/{$id}?notice=posted", $yes->location(), $yes->describe());
        self::assertSame(1, self::confirmed($id));
    }

    /**
     * Nothing changes within 10% (exactly 10% is not more than 10%), for a line not against the order, or for a delivery without an order:
     * no warning, no question, booked in as before. The posting's own check: the stamp of the prices as they are NOW (another price changed
     * after the page was drawn: asked again); every other caller of post() (no answer given) posts as before.
     */
    public function testNoQuestionWithinTenPercentOrWithoutAnOrder(): void
    {
        $o = $this->fromTheOrder('Near Price Ltd');
        $id = $o['grn'];
        $svc = $this->receipts();
        $c = Caller::staff($o['desk']['id']);
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '2.475', 'po_line_no' => 1]]);
        self::assertSame([], $svc->priceGaps($id), 'exactly 10% under: not more than 10%');
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '3.025', 'po_line_no' => 1]]);
        self::assertSame([], $svc->priceGaps($id), 'exactly 10% over');
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '3.0251', 'po_line_no' => 1]]);
        self::assertSame([1], array_keys($svc->priceGaps($id)), 'a hair over 10%');
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '9.99', 'po_line_no' => 0]]);
        self::assertSame([], $svc->priceGaps($id), 'not against the order: nothing to compare');
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 5, 'units_per_pack' => 5, 'pack_price' => '14.00', 'po_line_no' => 1]]);
        self::assertSame([], $svc->priceGaps($id), '£2.80 an item in packs of 5 against £2.75: within 10%');
        $desk = $this->signIn($o['desk']);
        $page = $this->ready($desk, $id);
        self::assertSame(0, (new \DOMXPath($page->dom()))->query('//*[@data-gi-price-gap] | //input[@name="prices_ok"]')->length, 'no warning, no question');
        $r = $desk->post("/ui/receiving/{$id}/lines", ['action' => 'post'] + self::onePage($page, $id));
        self::assertSame("/ui/receiving/{$id}?notice=posted", $r->location(), $r->describe());
        self::assertSame(0, self::confirmed($id), 'nothing to confirm, nothing recorded');

        // A delivery without an order, any price: as before.
        $s2 = $this->supplier($this->uiUser('buyer')['id'], 'No Order Price Ltd');
        $d = $svc->createDraft($c, (int) $s2['id'], ['invoice_number' => 'NOP-1']);
        $svc->saveDraft($c, $d->id, $d->version, [], [['sku_id' => $o['sku'], 'packs' => 2, 'units_per_pack' => 1, 'pack_price' => '0.01']]);
        self::assertSame([], $svc->priceGaps($d->id));
        $r = $desk->post("/ui/receiving/{$d->id}/lines", ['action' => 'post'] + self::onePage($this->ready($desk, $d->id), $d->id));
        self::assertSame("/ui/receiving/{$d->id}?notice=posted", $r->location(), $r->describe());

        // The posting's own check, under its lock: the stamp of the gaps as they are now.
        $o2 = $this->fromTheOrder('Stale Price Ltd');
        $id2 = $o2['grn'];
        $c2 = Caller::staff($o2['desk']['id']);
        $svc->saveDraft($c2, $id2, self::docVersion($id2), [], [['sku_id' => $o2['sku'], 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '0.55', 'po_line_no' => 1]]);
        $this->ready($this->signIn($o2['desk']), $id2);
        $seen = GoodsReceipts::priceGapsStamp($svc->priceGaps($id2));
        $svc->saveDraft($c2, $id2, self::docVersion($id2), [], [['line_no' => 1, 'sku_id' => $o2['sku'], 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '0.50',
            'po_line_no' => 1]]); // the line keeps its check (the same item and quantity)
        try {
            $svc->post($c2, $id2, self::docVersion($id2), $seen);
            self::fail('another price than the one confirmed');
        } catch (CwException $e) {
            self::assertSame(['prices_unconfirmed', 422], [$e->errorCode, $e->httpStatus]);
            self::assertSame([1], array_column($e->detail['price_gaps'], 'line_no'));
        }
        self::assertSame('draft', self::$db->value('SELECT status FROM document WHERE id = ?', [$id2]));
        self::assertSame(0, self::confirmed($id2));
        // Every other caller (an invoice's "book as received", ...): no answer given, posted as before, nothing recorded.
        $svc->post($c2, $id2, self::docVersion($id2));
        self::assertSame('posted', self::$db->value('SELECT status FROM document WHERE id = ?', [$id2]));
        self::assertSame(0, self::confirmed($id2));
    }

    // ------------------------------------------------------------------------------------------
    // GIP4: the 10% is a CW setting; GIP5: no price from someone who does not read money
    // ------------------------------------------------------------------------------------------

    /**
     * The owner's 10% is the setting receiving.price_gap_pct (0099): changed on the Settings page's way (a reason, its history), the delivery's
     * line and question follow it and so does the posting's own check; its rule takes a whole percent from 0 to 100.
     */
    public function testThePriceGapIsACwSetting(): void
    {
        $settings = new Settings(self::$db);
        self::assertSame(10, $settings->get(GoodsReceipts::PRICE_GAP_SETTING), 'seeded at the owner\'s 10');
        self::assertSame('Price far from the order (%)', Words::SETTING[GoodsReceipts::PRICE_GAP_SETTING]);
        self::assertSame(Words::SETTING_TOPIC['receiving'], Words::settingTopic(GoodsReceipts::PRICE_GAP_SETTING), 'listed under the deliveries\' settings');
        foreach (['101', '-1', '7.5', 'ten', ''] as $bad) {
            try {
                $settings->set(Caller::system('kernel_test'), GoodsReceipts::PRICE_GAP_SETTING, $bad, 'the test: a value it refuses');
                self::fail("{$bad} is not a whole percent from 0 to 100");
            } catch (CwException $e) {
                self::assertSame(400, $e->httpStatus, $bad);
            }
        }
        $o = $this->fromTheOrder('Setting Gap Ltd');
        $id = $o['grn'];
        // £3.10 against £2.75: 12.7% away.
        $this->receipts()->saveDraft(Caller::staff($o['desk']['id']), $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1,
            'pack_price' => '3.10', 'po_line_no' => 1]]);
        $gi = $this->signIn($this->uiUser('goods_in'));
        $page = $this->ready($gi, $id);
        self::assertSame(Words::say('GI', 'price_gap_hidden', 10), self::textOf($page, '//tr[@id="line-1"]//*[@data-gi-price-gap]'));
        self::assertSame(Words::say('GI', 'prices_ask', 10), self::textOf($page, '//section[@id="gi-price-ask"]/p'));
        // Set to 20 (the Settings page's way: a reason, a new version of its history): 12.7% is no longer asked, on the page or at the posting.
        $r = (new Settings(self::$db))->set(Caller::system('kernel_test'), GoodsReceipts::PRICE_GAP_SETTING, '20', 'the test: a wider gap');
        self::assertTrue($r['changed']);
        self::assertSame([[1, 'baseline'], [2, 'change']], array_map(static fn (array $h): array => [(int) $h['version'], (string) $h['action']],
            self::$db->all("SELECT version, action FROM config_change WHERE subject_type = 'setting' AND subject_key = ? ORDER BY version", [GoodsReceipts::PRICE_GAP_SETTING])),
            'its history: the baseline, then this change');
        $page = $gi->get("/ui/receiving/{$id}");
        self::assertSame(0, (new \DOMXPath($page->dom()))->query('//*[@data-gi-price-gap] | //input[@name="prices_ok"]')->length, '12.7% is within 20%');
        // Set to 5: asked again, in its words.
        (new Settings(self::$db))->set(Caller::system('kernel_test'), GoodsReceipts::PRICE_GAP_SETTING, '5', 'the test: a narrower gap');
        $page = $gi->get("/ui/receiving/{$id}");
        self::assertSame(Words::say('GI', 'price_gap_hidden', 5), self::textOf($page, '//tr[@id="line-1"]//*[@data-gi-price-gap]'));
        $no = $gi->post("/ui/receiving/{$id}/lines", ['action' => 'post'] + self::onePage($page, $id));
        self::assertSame(422, $no->status, $no->describe());
        self::assertStringContainsString(Words::say('GI', 'price_gap_line', 1, $o['code'], Words::say('GI', 'price_gap_hidden', 5)), $no->text());
        // Within the setting at the posting (20 again): booked in with no question, nothing recorded.
        (new Settings(self::$db))->set(Caller::system('kernel_test'), GoodsReceipts::PRICE_GAP_SETTING, '20', 'the test: a wider gap again');
        $r = $gi->post("/ui/receiving/{$id}/lines", ['action' => 'post'] + self::onePage($gi->get("/ui/receiving/{$id}"), $id));
        self::assertSame("/ui/receiving/{$id}?notice=posted", $r->location(), $r->describe());
        self::assertSame(0, self::confirmed($id));
        (new Settings(self::$db))->set(Caller::system('kernel_test'), GoodsReceipts::PRICE_GAP_SETTING, '10', 'the test: back to the owner\'s 10');
    }

    /**
     * GV6 (GIP5): a price is taken only from someone who reads money, whose page draws its boxes. Goods in's form made by hand with a line's price
     * (and the pack it is for), the scan box's price with an Add, or a new line's price: none of them is read, the line keeps its price (an
     * items-a-pack change still moves the line's own price an item, GIP1).
     */
    public function testSomeoneWhoDoesNotReadMoneySetsNoPrice(): void
    {
        $o = $this->fromTheOrder('Hand Price Ltd');
        $id = $o['grn'];
        $gi = $this->signIn($this->uiUser('goods_in'));
        $f = self::onePage($gi->get("/ui/receiving/{$id}"), $id);
        self::assertArrayNotHasKey('line_1_price', $f, 'its page draws no price box');
        $r = $gi->post("/ui/receiving/{$id}/lines", ['line_1_price' => '0.01', 'line_1_price_upp' => '1', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['2.7500', 1], self::saved($id), 'a line\'s price sent by hand: not read');
        $f = self::onePage($gi->follow($r), $id);
        $r = $gi->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '5', 'line_1_packs' => '5', 'line_1_price' => '0.05', 'line_1_price_upp' => '5', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['13.7500', 5], self::saved($id), 'packs of 5: the line\'s own £2.75 an item moved; the price sent by hand not read');
        // The scan box's price with an Add (the same item and pack: added to line 1, as Add does).
        $f = self::onePage($gi->follow($r), $id);
        $r = $gi->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '1', 'line_1_packs' => '25', 'action' => 'save'] + $f);
        self::assertSame(['2.7500', 1], self::saved($id));
        $f = self::onePage($gi->follow($r), $id);
        $r = $gi->post("/ui/receiving/{$id}/lines", ['add_sku' => (string) $o['sku'], 'packs' => '1', 'price' => '0.01'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame([26, '2.7500'], [(int) self::$db->value('SELECT packs FROM grn_line WHERE document_id = ? AND line_no = 1', [$id]), self::saved($id)[0]],
            'one more pack; the scan box\'s price sent by hand: not read');
        // A new line's price (the grid's one field), the same item and pack: added to line 1, its price not read.
        $f = self::onePage($gi->follow($r), $id);
        $r = $gi->post("/ui/receiving/{$id}/lines", ['new_lines' => json_encode([['sku' => $o['sku'], 'q' => '1', 'p' => '0.01']], JSON_THROW_ON_ERROR), 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame([27, '2.7500'], [(int) self::$db->value('SELECT packs FROM grn_line WHERE document_id = ? AND line_no = 1', [$id]), self::saved($id)[0]],
            'a new line\'s price sent by hand: not read');
        // The buying desk's own price box is read as before.
        $desk = $this->signIn($o['desk']);
        $f = self::onePage($desk->get("/ui/receiving/{$id}"), $id);
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_price' => '2.60', 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['2.6000', 1], self::saved($id), 'someone who reads money: their price');
    }
}
