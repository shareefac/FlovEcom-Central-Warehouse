<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\CwException;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\PurchaseOrders\PoMath;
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
     * made from it by the purchasing desk (its lines copied: 25 x each at £2.75, against order line 1). Another price, or packs of
     * $orderUpp items (25 packs of them), when given.
     *
     * @return array{s: array<string, mixed>, sku: int, code: string, po: int, grn: int, desk: array<string, mixed>}
     */
    private function fromTheOrder(string $name, string $orderPrice = '2.75', int $orderUpp = 1): array
    {
        $buyer = $this->uiUser('buyer');
        $s = $this->supplier($buyer['id'], $name);
        $sku = self::makeSku($name . ' coil');
        (new ItemCards(self::$db))->save(Caller::staff($this->uiUser('stock_controller')['id']), $sku, 0, ['product_type' => 'coil', 'duty_liable' => 'no']);
        $pos = new PurchaseOrders(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
        $po = $pos->createDraft(Caller::staff($buyer['id']), (int) $s['id'], []);
        $po = $pos->saveDraft(Caller::staff($buyer['id']), $po->id, $po->version, [], [['sku_id' => $sku, 'packs' => 25, 'units_per_pack' => $orderUpp, 'pack_price' => $orderPrice]]);
        // An order line at £0 is confirmed as free (CW-1301, SP10).
        $po = $pos->approve(Caller::staff($buyer['id']), $po->id, $po->version, PurchaseOrders::freeStamp((int) $s['id'], $pos->linesWithoutPrice($po->id)));
        self::assertNull(self::$db->value('SELECT supplier_item_id FROM po_line WHERE document_id = ? AND line_no = 1', [$po->id]), 'not set up with the supplier');
        $desk = $this->uiUser('purchasing_desk');
        $grn = $this->receipts()->createDraft(Caller::staff($desk['id']), (int) $s['id'], ['invoice_number' => strtoupper(substr($name, 0, 3)) . '-' . $sku], $po->id, true);
        self::assertSame([[null, $orderUpp, 25, PoMath::fromE4(PoMath::e4($orderPrice)), 1]], array_map(static fn (array $r): array => [$r['supplier_item_id'] === null ? null : (int) $r['supplier_item_id'],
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

    /** The delivery made ready to book in on its page (Paperwork, the line checked "All fine" (its $lines lines), the invoice copy): one save. */
    private function ready(KernelBrowser $web, int $id, int $lines = 1): UiResponse
    {
        $fine = [];
        for ($n = 2; $n <= $lines; $n++) {
            $fine["b_{$n}_fine"] = '1'; // the script's "All fine" of line n
        }
        $saved = $web->postMultipart("/ui/receiving/{$id}/lines", ['paperwork_ok' => '1', 'fine' => '1', 'file_role' => 'supplier_invoice'] + $fine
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

    // ------------------------------------------------------------------------------------------
    // The final review of 4cc9ae48 (round 4): the script's word, the stamp's item, the bounds, the rounding base, the exact gap, the setting's range
    // ------------------------------------------------------------------------------------------

    /**
     * Review #1 and #2 (GIP1): with the script (`gi_script` 1, set as it wires the page) the pack a price sent is for (`line_N_price_upp`) is the
     * truth, and the price is moved to the line's FINAL items a pack. Ctrl+D filled 5 into a line the script had at £5.50 for 2 without moving
     * its price box: £13.75 a pack of 5, not £5.50. The "Items a pack" box cleared after the script moved £2.75 to £13.75 for 5: the line keeps
     * its single items at £2.75, not £13.75 each. "5.0" in the box is 5, as the server reads it. Without the script, the rule as before.
     */
    public function testTheScriptsWordIsThePackItsPriceIsFor(): void
    {
        $o = $this->fromTheOrder('Script Word Ltd');
        $id = $o['grn'];
        $desk = $this->signIn($o['desk']);
        $post = function (array $fields) use ($desk, $id): void {
            $r = $desk->post("/ui/receiving/{$id}/lines", $fields + ['action' => 'save'] + self::onePage($desk->get("/ui/receiving/{$id}"), $id));
            self::assertSame(303, $r->status, $r->describe());
        };
        // Ctrl+D: 5 in the box, the price box still the script's £5.50 for 2.
        $post(['line_1_upp' => '5', 'line_1_packs' => '5', 'line_1_price' => '5.50', 'line_1_price_upp' => '2', 'gi_script' => '1']);
        self::assertSame(['13.7500', 5], self::saved($id), '£5.50 for 2 is £2.75 an item: £13.75 a pack of 5');
        $post(['line_1_upp' => '1', 'line_1_packs' => '25', 'line_1_price' => '2.75', 'line_1_price_upp' => '1', 'gi_script' => '1']);
        self::assertSame(['2.7500', 1], self::saved($id), 'the same pack: as sent');
        // The box cleared after the script moved the price to £13.75 for 5: the line keeps its stored single items, at £2.75.
        $post(['line_1_upp' => '', 'line_1_packs' => '25', 'line_1_price' => '13.75', 'line_1_price_upp' => '5', 'gi_script' => '1']);
        self::assertSame(['2.7500', 1], self::saved($id), '£13.75 for 5 on a line of single items: £2.75, never £13.75 each');
        // "5.0" pasted after the script had £5.50 for 2: packs of 5, £13.75.
        $post(['line_1_upp' => '5.0', 'line_1_packs' => '5', 'line_1_price' => '5.50', 'line_1_price_upp' => '2', 'gi_script' => '1']);
        self::assertSame(['13.7500', 5], self::saved($id), '"5.0" is 5');
        // A price the person typed for the pack as it is now (the script says so): as sent.
        $post(['line_1_upp' => '10', 'line_1_packs' => '2', 'line_1_price' => '26.00', 'line_1_price_upp' => '10', 'gi_script' => '1']);
        self::assertSame(['26.0000', 10], self::saved($id));
        // Without the script: as before (GIP1): another figure than the line's own is the person's, for the pack as it is now.
        $post(['line_1_upp' => '1', 'line_1_packs' => '25', 'line_1_price' => '2.75', 'line_1_price_upp' => '1', 'gi_script' => '1']);
        $post(['line_1_upp' => '5', 'line_1_packs' => '5', 'line_1_price' => '5.50', 'line_1_price_upp' => '2']);
        self::assertSame(['5.5000', 5], self::saved($id), 'no script: the figure typed is for the pack as it is now');
        $f = self::onePage($desk->get("/ui/receiving/{$id}"), $id);
        self::assertSame('', $f['gi_script'] ?? null, 'drawn empty: the script sets it as it wires the page');
    }

    /** The rule itself with the script's word and its bounds (review #1, #2, #5). */
    public function testThePriceKeptRuleWithTheScriptsWordAndItsBounds(): void
    {
        $k = static fn (?string $sent, string $stored, int $was, int $now, ?string $for, bool $script): ?string
            => ReceivingController::pricePerPackKept($sent, $stored, $was, $now, $for, $script);
        self::assertSame('13.7500', $k('5.50', '2.7500', 1, 5, '2', true), 'the script: £5.50 is for 2, moved to 5');
        self::assertSame('2.7500', $k('13.75', '2.7500', 1, 1, '5', true), 'the script: £13.75 is for 5, moved to the line\'s 1');
        self::assertSame('2.75', $k('2.75', '2.7500', 1, 5, '5', true), 'the script: for 5, the pack is 5: as sent');
        self::assertSame('3.3333', $k('10.00', '1.0000', 1, 1, '3', true), 'half-up to 4 decimals');
        self::assertSame('13.7500', $k('2.75', '2.7500', 1, 5, null, true), 'no pack said: as drawn, the line\'s own figure moved');
        self::assertSame('12.00', $k('12.00', '2.7500', 1, 5, null, true), 'no pack said: another figure is the person\'s');
        self::assertSame('5.50', $k('5.50', '2.7500', 1, 5, '2', false), 'no script: another figure is the person\'s (GIP1, as before)');
        // No arithmetic past the bounds (review #5): the figures as sent, the save refuses them in its words.
        self::assertSame('5000.00', $k('5000.00', '5000.0000', 1, 501234567890, '1', false), 'a barcode as items a pack');
        self::assertSame('5000.0000', $k(null, '5000.0000', 1, 501234567890, null, false));
        self::assertSame('5000.00', $k('5000.00', '5000.0000', 1, 5, '501234567890', true), 'a pack said past the largest');
        self::assertSame('5000.00', $k('5000.00', '5000.0000', 1, 0, '1', true), 'no items a pack');
        self::assertSame('9999999999.00', $k('9999999999.00', '2.7500', 1, 5, '1', true), 'a price past the largest');
        self::assertSame('100.0000', $k(null, '9999999.9999', 100000, 1, null, false), 'the largest price, a pack of 100,000 to singles');
        self::assertSame('999999999990.0000', $k(null, '9999999.9999', 1, 100000, null, false), '... and singles to 100,000: whole numbers all the way (the save refuses it)');
    }

    /**
     * Review #4 (GIP2): the tick is for the items shown. Line 1 (item A) is £0.55 an item against the order's £2.75 and ticked; one Book in
     * removes line 1 and gives line 2 (item B, its own order line at £2.75 too) the same £0.55: line 2 is line 1 now, with the same two prices
     * an item, and the tick given for item A does not book it in. Its own tick does.
     */
    public function testATickForOneItemNeverBooksAnother(): void
    {
        $buyer = $this->uiUser('buyer');
        $s = $this->supplier($buyer['id'], 'Two Items Ltd');
        $a = self::makeSku('Two Items coil A');
        $b = self::makeSku('Two Items coil B');
        foreach ([$a, $b] as $sku) {
            (new ItemCards(self::$db))->save(Caller::staff($this->uiUser('stock_controller')['id']), $sku, 0, ['product_type' => 'coil', 'duty_liable' => 'no']);
        }
        $pos = new PurchaseOrders(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
        $po = $pos->createDraft(Caller::staff($buyer['id']), (int) $s['id'], []);
        $po = $pos->saveDraft(Caller::staff($buyer['id']), $po->id, $po->version, [], [['sku_id' => $a, 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '2.75'],
            ['sku_id' => $b, 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '2.75']]);
        $po = $pos->approve(Caller::staff($buyer['id']), $po->id, $po->version);
        $deskUser = $this->uiUser('purchasing_desk');
        $c = Caller::staff($deskUser['id']);
        $svc = $this->receipts();
        $id = $svc->createDraft($c, (int) $s['id'], ['invoice_number' => 'TWO-' . $a], $po->id, true)->id;
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['line_no' => 1, 'sku_id' => $a, 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '0.55', 'po_line_no' => 1],
            ['line_no' => 2, 'sku_id' => $b, 'packs' => 25, 'units_per_pack' => 1, 'pack_price' => '2.75', 'po_line_no' => 2]]);
        $codeA = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$a]);
        $codeB = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$b]);
        $desk = $this->signIn($deskUser);
        $page = $this->ready($desk, $id, 2);
        $said = Words::say('GI', 'price_gap', '0.55', '2.75');
        self::assertSame(Words::say('GI', 'price_gap_line', 1, $codeA, $said), self::textOf($page, '//section[@id="gi-price-ask"]//ul/li'), 'item A asked');
        $stamp = (string) (new \DOMXPath($page->dom()))->evaluate('string(//input[@name="prices_ok"]/@value)');
        self::assertNotSame('', $stamp);

        // One Book in: line 1 removed, line 2 given £0.55, the tick of item A's line sent.
        $no = $desk->post("/ui/receiving/{$id}/lines", ['action' => 'post', 'prices_ok' => $stamp, 'line_1_packs' => '0', 'line_2_price' => '0.55'] + self::onePage($page, $id));
        self::assertSame(422, $no->status, $no->describe());
        self::assertSame('draft', self::$db->value('SELECT status FROM document WHERE id = ?', [$id]));
        self::assertSame(0, self::confirmed($id));
        self::assertStringContainsString(Words::say('GI', 'price_gap_line', 1, $codeB, $said), $no->text(), 'asked again, for item B');
        $gaps = $svc->priceGaps($id);
        self::assertSame([[1, $codeB, 2, 550000, 2750000]], array_map(static fn (array $g): array => [$g['line_no'], $g['sku_code'], $g['po_line_no'], $g['here_e6'],
            $g['order_e6']], array_values($gaps)), 'item B is line 1 now (order line 2), at the same two prices an item');
        self::assertNotSame($stamp, GoodsReceipts::priceGapsStamp($gaps), 'the stamp names the item and its order line');

        // Item B's own tick books it in.
        $yes = $desk->post("/ui/receiving/{$id}/lines", ['action' => 'post', 'prices_ok' => GoodsReceipts::priceGapsStamp($gaps)] + self::onePage($no, $id));
        self::assertSame("/ui/receiving/{$id}?notice=posted", $yes->location(), $yes->describe());
        self::assertSame(1, self::confirmed($id));
    }

    /**
     * Review #5: a scanner's 12-digit code in the "Items a pack" box of a £5,000 line, then Save or Add: refused in the save's own words (422),
     * never a 500 (no arithmetic with an items a pack past 100,000, in the save nor in the page drawn again with it); nothing changed.
     */
    public function testAnItemsAPackPastTheLargestIsRefusedInWords(): void
    {
        $o = $this->fromTheOrder('Barcode Pack Ltd');
        $id = $o['grn'];
        $this->receipts()->saveDraft(Caller::staff($o['desk']['id']), $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1,
            'pack_price' => '5000.00', 'po_line_no' => 1]]);
        $desk = $this->signIn($o['desk']);
        $f = self::onePage($desk->get("/ui/receiving/{$id}"), $id);
        self::assertSame('5000.00', $f['line_1_price']);
        foreach ([['action' => 'save'], ['action' => 'save', 'gi_script' => '1'], ['action' => 'save', 'gi_script' => '1', 'line_1_price_upp' => '501234567890'],
            ['action' => 'add', 'q' => $o['code']]] as $how) {
            $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '501234567890'] + $how + $f);
            self::assertSame(422, $r->status, json_encode($how) . ' ' . $r->describe());
            self::assertStringContainsString('units per pack: a whole number from 1 to 100,000', $r->text(), json_encode($how));
            self::assertSame('', self::textOf($r, '//tr[@data-gi-price="1"]//*[@data-gi-each]'), 'no "each" worked out from it');
            self::assertSame(['5000.0000', 1], self::saved($id), 'nothing changed');
            $f = self::onePage($r, $id);
        }
    }

    /**
     * Review #6 (GIP1): a refused save keeps the rounding base. £1.00 a pack of 3 moved by the script to singles (£0.3333 for 1), the save
     * refused (the packs not a number): drawn again with the typed figures, the price box's base is still the STORED £1.00 for 3, so the
     * script going back to 3 gives £1.00, not £0.9999. A price the person typed (not the stored one moved) is its own base, as before.
     */
    public function testARefusedSaveKeepsTheRoundingBase(): void
    {
        $o = $this->fromTheOrder('Rounding Base Ltd', '1.00', 3);
        $id = $o['grn'];
        $desk = $this->signIn($o['desk']);
        $f = self::onePage($desk->get("/ui/receiving/{$id}"), $id);
        self::assertSame(['3', '1.00', '3'], [$f['line_1_upp'], $f['line_1_price'], $f['line_1_price_upp']]);
        $drawn = static function (UiResponse $r): array {
            $x = new \DOMXPath($r->dom());
            return [(string) $x->evaluate('string(//input[@name="line_1_price"]/@value)'), (string) $x->evaluate('string(//input[@name="line_1_price_upp"]/@value)'),
                (string) $x->evaluate('string(//input[@name="line_1_price"]/@data-gi-base)'), (string) $x->evaluate('string(//input[@name="line_1_price"]/@data-gi-base-upp)')];
        };
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '1', 'line_1_packs' => 'seventy-five', 'line_1_price' => '0.3333', 'line_1_price_upp' => '1',
            'gi_script' => '1', 'action' => 'save'] + $f);
        self::assertSame(422, $r->status, $r->describe());
        self::assertSame(['0.3333', '1', '1.00', '3'], $drawn($r), 'the typed figures shown, the stored £1.00 for 3 their base');
        self::assertSame(['1.0000', 3], self::saved($id));
        // Typed by the person: its own base.
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '1', 'line_1_packs' => 'seventy-five', 'line_1_price' => '0.40', 'line_1_price_upp' => '1',
            'gi_script' => '1', 'action' => 'save'] + self::onePage($r, $id));
        self::assertSame(422, $r->status, $r->describe());
        self::assertSame(['0.40', '1', '0.40', '1'], $drawn($r));
        // Back to 3 from the stored base, as the script sends it: £1.00 for 3, exactly.
        $r = $desk->post("/ui/receiving/{$id}/lines", ['line_1_upp' => '3', 'line_1_packs' => '25', 'line_1_price' => '1.00', 'line_1_price_upp' => '3', 'gi_script' => '1',
            'action' => 'save'] + self::onePage($r, $id));
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame(['1.0000', 3], self::saved($id));
    }

    /**
     * Review #10 (GIP2): the gap is compared exactly (the pack prices and items a pack cross-multiplied, no rounded price an item): £1.10
     * against £1.00, both a pack of 3, is exactly 10% (not more); a hair over is; a positive price under £0.000001 an item against an order
     * line at £0 is a gap (its prices an item still kept for the words and the audit).
     */
    public function testThePriceGapIsComparedExactly(): void
    {
        $o = $this->fromTheOrder('Exact Gap Ltd', '1.00', 3);
        $id = $o['grn'];
        $svc = $this->receipts();
        $c = Caller::staff($o['desk']['id']);
        $at = function (string $price, int $upp, int $packs) use ($svc, $c, $id, $o): array {
            $svc->saveDraft($c, $id, self::docVersion($id), [], [['sku_id' => $o['sku'], 'packs' => $packs, 'units_per_pack' => $upp, 'pack_price' => $price, 'po_line_no' => 1]]);
            return array_keys($svc->priceGaps($id, 10));
        };
        self::assertSame([], $at('1.10', 3, 25), '£1.10 against £1.00, both per 3: exactly 10%');
        self::assertSame([1], $at('1.1001', 3, 25), 'a hair over 10%');
        self::assertSame([], $at('0.90', 3, 25), 'exactly 10% under');
        self::assertSame([1], $at('0.8999', 3, 25), 'a hair under 10% under');
        self::assertSame([], $at('0.3666', 1, 75), '£0.3666 each against £1.00 for 3: 9.98%');
        self::assertSame([1], $at('0.3667', 1, 75), '£0.3667 each: 10.01%');

        $o2 = $this->fromTheOrder('Free Order Ltd', '0.00', 1000);
        $id2 = $o2['grn'];
        $svc->saveDraft($c, $id2, self::docVersion($id2), [], [['sku_id' => $o2['sku'], 'packs' => 25, 'units_per_pack' => 1000, 'pack_price' => '0.0001', 'po_line_no' => 1]]);
        $gaps = $svc->priceGaps($id2, 10);
        self::assertSame([1], array_keys($gaps), '£0.0001 for 1,000 items against an order line at £0: a gap');
        self::assertSame([0, 0, 1, 1000, 0, 1000], [$gaps[1]['here_e6'], $gaps[1]['order_e6'], $gaps[1]['here_e4'], $gaps[1]['here_upp'], $gaps[1]['order_e4'],
            $gaps[1]['order_upp']], 'the prices an item kept for the words and the audit');
        self::assertSame([1], array_keys($svc->priceGaps($id2, 100)), 'even at 100%');
        $svc->saveDraft($c, $id2, self::docVersion($id2), [], [['sku_id' => $o2['sku'], 'packs' => 25, 'units_per_pack' => 1000, 'pack_price' => '0.00', 'po_line_no' => 1]]);
        self::assertSame([], $svc->priceGaps($id2, 0), '£0 against £0: none, at 0% too');
        self::assertLessThan(PHP_INT_MAX, PoMath::MAX_PACK_PRICE_E4 * PoMath::MAX_UNITS_PER_PACK * 100, 'the products at the maxima stay whole numbers');
        self::assertIsInt(PoMath::MAX_PACK_PRICE_E4 * PoMath::MAX_UNITS_PER_PACK * 100);
    }

    /**
     * Review #11 (GIP4): what the setting holds is read within 0 to 100 (the way back's Settings page takes any whole number): a stored 1000 is
     * 100, below 0 is 0, a figure with decimals its whole part; not a number is the default 10.
     */
    public function testTheGapSettingIsReadWithinItsRange(): void
    {
        $svc = $this->receipts();
        $set = static function (string $json): void {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, GoodsReceipts::PRICE_GAP_SETTING]);
        };
        try {
            foreach ([['1000', 100], ['100', 100], ['101', 100], ['-5', 0], ['0', 0], ['25', 25], ['7.5', 7], ['"40"', 40], ['"1000"', 100], ['"ten"', 10], ['""', 10],
                ['null', 10], ['true', 10], ['[5]', 10], ['99999999999999999999999', 100]] as [$json, $want]) {
                $set($json);
                self::assertSame($want, $svc->priceGapPct(), $json);
            }
        } finally {
            $set('10');
        }
        self::assertSame(10, $svc->priceGapPct());
    }

    // ------------------------------------------------------------------------------------------
    // Round 5 (Codex's re-check of 0e88438e): back on the stored pack, no round trip; the stamp of the exact figures
    // ------------------------------------------------------------------------------------------

    /**
     * Round 5, R5-1 (GIP1): £1.00 a pack of 3, the box changed to 1 (the script: £0.3333 for 1), then the box CLEARED and saved: the line is back
     * on its stored pack of 3 and the price sent is just its stored price moved to 1, so it keeps £1.00 (never £0.9999 by the round trip). A price
     * the person typed for 1 (£0.40) is still moved to the pack of 3 (£1.20), as before.
     */
    public function testBackOnItsStoredPackKeepsTheStoredPrice(): void
    {
        $k = static fn (?string $sent, string $stored, int $was, int $now, ?string $for, bool $script): ?string
            => ReceivingController::pricePerPackKept($sent, $stored, $was, $now, $for, $script);
        self::assertSame('1.0000', $k('0.3333', '1.0000', 3, 3, '1', true), 'the stored price moved to 1, back on 3: the stored price');
        self::assertSame('1.0000', $k('0.3333', '1.0000', 3, 3, '1', false), 'without the script too');
        self::assertSame('1.2000', $k('0.40', '1.0000', 3, 3, '1', true), 'another figure: moved, as before');
        self::assertSame('0.6666', $k('0.3333', '1.0000', 3, 2, '1', true), 'another pack than the stored one: moved, as before');

        $o = $this->fromTheOrder('Stored Pack Ltd', '1.00', 3);
        $id = $o['grn'];
        $desk = $this->signIn($o['desk']);
        $post = function (array $fields) use ($desk, $id): void {
            $r = $desk->post("/ui/receiving/{$id}/lines", $fields + ['action' => 'save'] + self::onePage($desk->get("/ui/receiving/{$id}"), $id));
            self::assertSame(303, $r->status, $r->describe());
        };
        $post(['line_1_upp' => '', 'line_1_price' => '0.3333', 'line_1_price_upp' => '1', 'gi_script' => '1']);
        self::assertSame(['1.0000', 3], self::saved($id), '£1.00 per 3 -> singles -> the box cleared: £1.00 per 3, not £0.9999');
        $post(['line_1_upp' => '', 'line_1_price' => '0.40', 'line_1_price_upp' => '1', 'gi_script' => '1']);
        self::assertSame(['1.2000', 3], self::saved($id), '£0.40 typed for 1, the box cleared: £1.20 per 3');
    }

    /**
     * Round 5, R5-2 (GIP2): the stamp is of the exact figures (the pack prices and items a pack), never of the rounded prices an item. Against an
     * order line at £0, £0.0001 a pack of 1,000 changed to £0.0004 (both £0.000000 an item when rounded) is another stamp: the tick given for the
     * first price does not book the second.
     */
    public function testTheStampIsOfTheExactFigures(): void
    {
        $o = $this->fromTheOrder('Free Stamp Ltd', '0.00', 1000);
        $id = $o['grn'];
        $svc = $this->receipts();
        $c = Caller::staff($o['desk']['id']);
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['line_no' => 1, 'sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1000, 'pack_price' => '0.0001',
            'po_line_no' => 1]]);
        $first = $svc->priceGaps($id);
        $seen = GoodsReceipts::priceGapsStamp($first);
        $svc->saveDraft($c, $id, self::docVersion($id), [], [['line_no' => 1, 'sku_id' => $o['sku'], 'packs' => 25, 'units_per_pack' => 1000, 'pack_price' => '0.0004',
            'po_line_no' => 1]]);
        $now = $svc->priceGaps($id);
        self::assertSame([[0, 0], [0, 0]], [[$first[1]['here_e6'], $first[1]['order_e6']], [$now[1]['here_e6'], $now[1]['order_e6']]], 'both round to £0 an item');
        self::assertNotSame($seen, GoodsReceipts::priceGapsStamp($now), 'another pack price: another stamp');
        try {
            $svc->post($c, $id, self::docVersion($id), $seen);
            self::fail('the tick of £0.0001 does not book £0.0004');
        } catch (CwException $e) {
            self::assertSame(['prices_unconfirmed', 422], [$e->errorCode, $e->httpStatus]);
        }
        self::assertSame('draft', self::$db->value('SELECT status FROM document WHERE id = ?', [$id]));
        self::assertSame(0, self::confirmed($id));
    }
}
