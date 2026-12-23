<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Live\Presence;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Suppliers\SupplierItems;
use CW\Suppliers\Suppliers;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\DocGrid;
use CW\Ui\Words;

/**
 * A draft order's product without a price, on the screen (CW-1301, docs/decisions.md SP7-SP10), as cw_app through the real kernel, both ways an
 * order is saved and confirmed: each box by itself (live.mode on, as in use) and the whole form (a new order, live.mode presence, the old form):
 *  - its price box is empty, marked, "Type the price" under it; an empty box saves as no price, whatever price the supplier has by now;
 *  - Confirm is refused naming the products, the cursor in the first empty price, one tick "These products are free (£0.00)"; without the tick
 *    refused again; the tick is good for exactly these lines (another free line, other packs: asked again); what was typed stays;
 *  - a new order never saved: nothing is made by the refusal, everything typed comes back, the second press with the tick confirms it.
 */
final class PoNoPriceScreensTest extends KernelUiTestCase
{
    private const TAB = '0123456789abcdef';
    private const NEED = '//span[@data-kg-need][not(@hidden)]';
    /** @var array<string, string> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([...array_keys(Presence::SETTINGS), 'po.draft_look'] as $key) {
            $this->saved[$key] = (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key]);
        }
        self::setTo('live.mode', 'on');
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, $key]);
        }
        parent::tearDown();
    }

    private static function setTo(string $key, string $value): void
    {
        self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [json_encode($value), $key]);
    }

    private function pos(): PurchaseOrders
    {
        return new PurchaseOrders(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
    }

    private function supplier(int $buyer, string $name): int
    {
        $sup = new Suppliers(self::$db);
        $s = $sup->create(Caller::staff($buyer), ['name' => $name, 'address_line1' => '4 Bridge Street', 'city' => 'Birmingham', 'postcode' => 'B1 1AA',
            'email' => 'sales@' . strtolower(str_replace(' ', '', $name)) . '.example', 'payment_terms' => '30 days', 'dd_checked_on' => gmdate('Y-m-d', time() - 7 * 86400),
            'dd_checked_by' => (string) $buyer, 'dd_next_review_on' => gmdate('Y-m-d', time() + 365 * 86400)]);
        $s = $sup->requestActivation(Caller::staff($buyer), (int) $s['id'], (int) $s['version']);
        $task = (int) self::$db->value("SELECT id FROM review_task WHERE subject_type = 'supplier' AND subject_id = ? AND state = 'open'", [(int) $s['id']]);
        $sup->approve(Caller::staff($this->uiUser('reviewer')['id']), $task, null);
        return (int) $s['id'];
    }

    /** One of the supplier's packs (one item a pack), its price or none. */
    private function pack(int $buyer, int $supplier, string $name, ?string $price): int
    {
        return (int) (new SupplierItems(self::$db))->create(Caller::staff($buyer), $supplier, self::makeSku($name), ['units_per_pack' => '1'],
            $price === null ? null : ['pack_price' => $price])['id'];
    }

    /** A price for a pack, typed on the supplier's page today. */
    private function priceNow(int $buyer, int $si, string $price): void
    {
        (new SupplierItems(self::$db))->recordPrice(Caller::staff($buyer), $si, $price, null, null);
    }

    /** @param list<array<string, mixed>> $lines */
    private function draft(int $buyer, int $supplier, array $lines): int
    {
        $d = $this->pos()->createDraft(Caller::staff($buyer), $supplier, []);
        $this->pos()->saveDraft(Caller::staff($buyer), $d->id, $d->version, [], $lines);
        return $d->id;
    }

    /** @return list<string> */
    private static function prices(int $id): array
    {
        return array_map('strval', self::$db->column('SELECT pack_price FROM po_line WHERE document_id = ? ORDER BY line_no', [$id]));
    }

    private static function docStatus(int $id): string
    {
        return (string) self::$db->value('SELECT status FROM document WHERE id = ?', [$id]);
    }

    private static function docVersion(int $id): string
    {
        return (string) self::$db->value('SELECT version FROM document WHERE id = ?', [$id]);
    }

    /** @return list<\DOMElement> */
    private static function els(UiResponse $r, string $xpath): array
    {
        return iterator_to_array((new \DOMXPath($r->dom()))->query($xpath));
    }

    /** @return list<string> */
    private static function attrs(UiResponse $r, string $xpath, string $attr): array
    {
        return array_map(static fn (\DOMElement $n): string => $n->getAttribute($attr), self::els($r, $xpath));
    }

    /** @return list<string> */
    private static function texts(UiResponse $r, string $xpath): array
    {
        return array_map(static fn (\DOMElement $n): string => trim((string) preg_replace('/\s+/u', ' ', $n->textContent)), self::els($r, $xpath));
    }

    private static function why(UiResponse $r): string
    {
        return $r->describe() . "\n" . implode("\n", array_slice(self::$log, -3));
    }

    /** @param array<string, string> $fields */
    private function box(KernelBrowser $web, int $id, int $uid, array $fields, ?int $rev = null): UiResponse
    {
        return $web->post("/ui/purchasing/orders/{$id}/live/line", $fields + ['csrf' => $this->token($web), 'tab' => self::TAB, 'op' => 'set', 'uid' => (string) $uid,
            'rev' => (string) ($rev ?? self::$db->value('SELECT rev FROM document_line WHERE document_id = ? AND uid = ?', [$id, $uid]))]);
    }

    /** The live Confirm, as app.js sends it. */
    private function confirm(KernelBrowser $web, int $id, ?string $free = null): UiResponse
    {
        return $web->post("/ui/purchasing/orders/{$id}/approve", ['csrf' => $this->token($web), 'version' => self::docVersion($id), 'live' => '1'] + ($free === null ? [] : ['free' => $free]));
    }

    /** What Confirm asks: the products named, one tick, never ticked, of the order's form. @param list<string> $named @return string the tick's value */
    private static function asked(UiResponse $r, array $named): string
    {
        self::assertSame(422, $r->status, self::why($r));
        self::assertSame([count($named) === 1 ? Words::BUY_ERROR['lines_without_price_one'] : Words::say('BUY_ERROR', 'lines_without_price', (string) count($named))],
            self::texts($r, '//p[contains(@class, "error")][@role="alert"]'));
        self::assertSame($named, self::texts($r, '//section[@id="po-free"]//li'));
        $tick = '//section[@id="po-free"]//label[contains(@class, "choice")]/input[@type="checkbox"][@name="free"][@form="po-form"][@data-po-free]';
        self::assertCount(1, self::els($r, $tick));
        self::assertCount(0, self::els($r, $tick . '[@checked]'), 'never ticked by itself');
        self::assertSame([Words::PO_ONE[count($named) === 1 ? 'free_tick_one' : 'free_tick']], self::texts($r, '//section[@id="po-free"]//label'));
        self::assertCount(1, self::els($r, '//*[@autofocus]'), 'the cursor in one place');
        self::assertCount(1, self::els($r, '//input[@autofocus][@data-kg-cell="price"][@value=""]'), 'the first price to type');
        return self::attrs($r, $tick, 'value')[0];
    }

    private static function named(int $line, string $name): string
    {
        return Words::say('PO_ONE', 'free_line', (string) $line, $name, (string) self::$db->value('SELECT code FROM sku WHERE name = ?', [$name]));
    }

    public function testEachBoxByItself(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $sid = $this->supplier($bid, 'No Price Live');
        $a = $this->pack($bid, $sid, 'No price live a', null);
        $b = $this->pack($bid, $sid, 'No price live b', '2.5000');
        $c = $this->pack($bid, $sid, 'No price live c', null);
        $id = $this->draft($bid, $sid, [['supplier_item_id' => $b, 'packs' => 1], ['supplier_item_id' => $a, 'packs' => 2]]);
        $web = $this->signIn($me);
        $page = $web->get("/ui/purchasing/orders/{$id}");
        self::assertSame(200, $page->status, self::why($page));
        self::assertSame(['2.50', ''], self::attrs($page, '//form[@id="po-form"]//table//tr[@data-uid]//input[@data-kg-cell="price"]', 'value'), 'an empty box, not £0.00');
        self::assertSame([Words::PO_ONE['type_price']], self::texts($page, '//tr[@data-uid="2"]//td[contains(@class, "kg-noprice")]' . self::NEED));
        self::assertCount(1, self::els($page, '//tr[@data-uid]' . self::NEED), 'only the one without a price');
        self::assertSame(['£2.50', ''], self::texts($page, '//tr[@data-uid]//td[@data-kg-amount]'));
        self::assertStringContainsString(Words::say('PO_WARN', 'no_price', '2', 'No price live a'), $page->text(), 'the warning at the top stays');
        self::assertCount(0, self::els($page, '//*[@data-po-free]'), 'nothing is asked before Confirm');

        // The supplier's price is known by now: the line keeps none until one is typed, however its other boxes are saved.
        $this->priceNow($bid, $a, '1.1000');
        foreach ([['packs' => '3'], ['price' => ''], ['packs' => '2', 'price' => '']] as $f) {
            $r = $this->box($web, $id, 2, $f);
            self::assertSame(200, $r->status, self::why($r));
            self::assertSame(['2.5000', '0.0000'], self::prices($id));
        }
        self::assertSame([''], self::attrs($r, '//*[@data-live-part="lines"]//tr[@data-uid="2"]//input[@data-kg-cell="price"]', 'value'), 'the answer draws it so too');
        self::assertCount(1, self::els($r, '//*[@data-live-part="lines"]//tr[@data-uid="2"]' . self::NEED));
        // Another product, its box emptied by the page: no price of the old one; a priced one emptied: no price.
        self::assertSame(200, $this->box($web, $id, 1, ['si' => (string) $c, 'price' => ''])->status);
        self::assertSame(['0.0000', '0.0000'], self::prices($id));

        // Confirm: refused, naming both; nothing changed; the page still saves each box by itself; the warning is not said twice.
        $named = [self::named(1, 'No price live c'), self::named(2, 'No price live a')];
        $r = $this->confirm($web, $id);
        $stamp = self::asked($r, $named);
        self::assertCount(1, self::els($r, '//form[@id="po-form"][@data-live-save]'));
        self::assertStringNotContainsString(Words::say('PO_WARN', 'no_price', '2', 'No price live a'), $r->text());
        self::assertSame($stamp, self::asked($this->confirm($web, $id), $named), 'without the tick: asked again');
        self::assertSame($stamp, self::asked($this->confirm($web, $id, 'x' . substr($stamp, 1)), $named), 'the tick of something else');
        // Another number of packs after the tick: asked again, a new question.
        self::assertSame(200, $this->box($web, $id, 2, ['packs' => '7'])->status);
        $again = self::asked($this->confirm($web, $id, $stamp), $named);
        self::assertNotSame($stamp, $again);
        self::assertSame('draft', self::docStatus($id));
        // One price typed after the tick: the other was among the products ticked, so the order is confirmed, asked once (the lead's hand test).
        self::assertSame(200, $this->box($web, $id, 2, ['price' => '1.05'])->status);
        $ok = $this->confirm($web, $id, $again);
        self::assertSame(303, $ok->status, self::why($ok));
        self::assertSame(['posted', ['0.0000', '1.0500']], [self::docStatus($id), self::prices($id)]);
        self::assertStringContainsString('£0.00', $web->get("/ui/purchasing/orders/{$id}")->text(), 'the confirmed order says £0.00');

        // An order whose products all have a price: no question, as before.
        $id = $this->draft($bid, $sid, [['supplier_item_id' => $b, 'packs' => 1]]);
        self::assertSame(303, $this->confirm($web, $id)->status);
    }

    public function testAPriceClearedWhileSomeoneElseChangedTheLineIsSaidInWords(): void
    {
        $me = $this->uiUser('buyer');
        $sid = $this->supplier($me['id'], 'No Price Clash');
        $id = $this->draft($me['id'], $sid, [['supplier_item_id' => $this->pack($me['id'], $sid, 'Clash item', '2.5000'), 'packs' => 1]]);
        $web = $this->signIn($me);
        self::assertSame(200, $this->box($web, $id, 1, ['price' => '2.60'])->status);
        foreach (['' => Words::LIVE_SAVE['no_price'], '£3.10' => '£3.10', 'abc' => null] as $typed => $says) {
            $r = $this->box($web, $id, 1, ['price' => (string) $typed], 1);
            if ($says === null) {
                self::assertSame(422, $r->status, self::why($r));
                continue;
            }
            self::assertSame(409, $r->status, self::why($r));
            self::assertStringContainsString(Words::say('LIVE_SAVE', 'yours', $says), self::texts($r, '//*[@data-live-part="conflict"]')[0]);
        }
        self::assertSame(['2.6000'], self::prices($id));
    }

    public function testTheWholeFormOfADraft(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $sid = $this->supplier($bid, 'No Price Whole');
        $b = $this->pack($bid, $sid, 'No price whole b', '2.5000');
        $c = $this->pack($bid, $sid, 'No price whole c', null);
        $web = $this->signIn($me);
        foreach ([['presence', 'paper'], ['presence', 'form']] as [$mode, $look]) {
            self::setTo('live.mode', $mode);
            self::setTo('po.draft_look', $look);
            $a = $this->pack($bid, $sid, "No price whole {$look}", null);
            $id = $this->draft($bid, $sid, [['supplier_item_id' => $a, 'packs' => 2], ['supplier_item_id' => $b, 'packs' => 1]]);
            $page = $web->get("/ui/purchasing/orders/{$id}");
            self::assertSame(200, $page->status, self::why($page));
            self::assertSame(['', '2.50'], self::attrs($page, '//tr[@data-uid]//input[@data-kg-cell="price"]', 'value'), $look);
            self::assertCount(1, self::els($page, '//tr[@data-uid]//td[contains(@class, "kg-noprice")]' . self::NEED), $look);
            // The supplier has a price by now: the save leaves the line without one.
            $this->priceNow($bid, $a, '1.1000');
            $f = $page->form('/lines');
            $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['line_1_packs' => '5', 'action' => 'save'] + $f);
            self::assertSame(303, $r->status, self::why($r));
            self::assertSame(['0.0000', '2.5000'], self::prices($id), $look);
            // Confirm with an edit typed: refused, nothing saved, what was typed is on the page.
            $f = $web->get("/ui/purchasing/orders/{$id}")->form('/lines');
            $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['line_1_packs' => '6', 'line_2_price' => '2.70', 'note' => 'Ring first', 'action' => 'approve'] + $f);
            $stamp = self::asked($r, [self::named(1, "No price whole {$look}")]);
            self::assertSame([5, ['0.0000', '2.5000'], 'draft'], [(int) self::$db->value('SELECT packs FROM po_line WHERE document_id = ? AND line_no = 1', [$id]), self::prices($id),
                self::docStatus($id)], 'nothing saved, as every refusal');
            $f = $r->form('/lines');
            self::assertSame(['6', '', '2.70', 'Ring first'], [$f['line_1_packs'], $f['line_1_price'], $f['line_2_price'], $f['note']]);
            self::assertArrayNotHasKey('free', $f, 'not ticked');
            // A second product without a price after the tick: asked again about both.
            $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['free' => $stamp, 'action' => 'approve',
                DocGrid::FIELD => json_encode([['si' => $c, 'q' => '4', 'p' => '']], JSON_THROW_ON_ERROR)] + $f);
            $both = self::asked($r, [self::named(1, "No price whole {$look}"), self::named(3, 'No price whole c')]);
            $f = $r->form('/lines');
            self::assertNotSame('', $f[DocGrid::FIELD], 'the new line is still there');
            $ok = $web->post("/ui/purchasing/orders/{$id}/lines", ['free' => $both, 'action' => 'approve'] + $f);
            self::assertSame(303, $ok->status, self::why($ok));
            self::assertSame(['posted', ['0.0000', '2.7000', '0.0000']], [self::docStatus($id), self::prices($id)], $look);
        }
    }

    public function testANewOrderNeverSaved(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $sid = $this->supplier($bid, 'No Price New');
        $a = $this->pack($bid, $sid, 'No price new a', null);
        $b = $this->pack($bid, $sid, 'No price new b', '2.5000');
        $web = $this->signIn($me);
        foreach (['paper', 'form'] as $look) {
            self::setTo('po.draft_look', $look);
            $before = (int) self::$db->value('SELECT COUNT(*) FROM document');
            $send = ['supplier_id' => (string) $sid, 'note' => 'Ring first', 'action' => 'approve',
                DocGrid::FIELD => json_encode([['si' => $b, 'q' => '1', 'p' => '2.50'], ['si' => $a, 'q' => '3', 'p' => '']], JSON_THROW_ON_ERROR)]
                + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders');
            $r = $web->post('/ui/purchasing/orders', $send);
            $stamp = self::asked($r, [self::named(2, 'No price new a')]);
            self::assertSame($before, (int) self::$db->value('SELECT COUNT(*) FROM document'), 'nothing is made by a refusal');
            self::assertSame(['2.50', ''], self::attrs($r, '//table//tr[@data-kg-new][@data-si!=""]//input[@data-kg-cell="price"]', 'value'), $look);
            $f = $r->form('/ui/purchasing/orders');
            self::assertSame([(string) $sid, 'Ring first'], [$f['supplier_id'], $f['note']], 'everything typed is there');
            // Pressed again without the tick, then with the tick of another order: asked again.
            $r = $web->post('/ui/purchasing/orders', ['action' => 'approve'] + $f);
            self::assertSame($stamp, self::asked($r, [self::named(2, 'No price new a')]));
            $f = $r->form('/ui/purchasing/orders');
            $other = PurchaseOrders::freeStamp($sid + 1, [['sku_id' => (int) self::$db->value('SELECT sku_id FROM supplier_item WHERE id = ?', [$a]), 'units_per_pack' => 1, 'packs' => 3]]);
            $r = $web->post('/ui/purchasing/orders', ['action' => 'approve', 'free' => $other] + $f);
            self::asked($r, [self::named(2, 'No price new a')]);
            $ok = $web->post('/ui/purchasing/orders', ['action' => 'approve', 'free' => $stamp] + $r->form('/ui/purchasing/orders'));
            self::assertSame(303, $ok->status, self::why($ok));
            self::assertSame(1, preg_match('#/orders/(\d+)#', (string) $ok->location(), $m));
            self::assertSame(['posted', ['2.5000', '0.0000']], [self::docStatus((int) $m[1]), self::prices((int) $m[1])]);
            self::assertSame($before + 1, (int) self::$db->value('SELECT COUNT(*) FROM document'), 'one order');
        }
    }

    /**
     * SP9, SP10: Confirm sent together with another supplier for a saved draft is never taken: the new supplier's packs and prices are saved, as Save does,
     * and shown, and the page says the order is not confirmed; then Confirm goes as ever. (The page stops it before that: KG25.) So nobody confirms
     * packs or prices nobody saw, and a price typed for the new supplier is never read as the old one's.
     */
    public function testConfirmWithAnotherSupplierSavesAndShowsButNeverConfirms(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $from = $this->supplier($bid, 'Asked From');
        $to = $this->supplier($bid, 'Asked To');
        $web = $this->signIn($me);
        $boxes = '//table//tr[@data-kg-row][@data-name!=""]//input[@data-kg-cell="price"]';
        $items = new SupplierItems(self::$db);
        foreach ([['on', 'paper'], ['presence', 'paper'], ['presence', 'form']] as [$mode, $look]) {
            self::setTo('live.mode', $mode);
            self::setTo('po.draft_look', $look);
            // The re-read's own case: the old supplier's packs of 6 at 9.00, the new one's of 12 at 20.00.
            $six = self::makeSku("Asked six {$mode} {$look}");
            $a = (int) $items->create(Caller::staff($bid), $from, $six, ['units_per_pack' => '6'], ['pack_price' => '9.0000'])['id'];
            $items->create(Caller::staff($bid), $to, $six, ['units_per_pack' => '12'], ['pack_price' => '20.0000']);
            $b = $this->pack($bid, $from, "Asked b {$mode} {$look}", '1.0000');
            $c = $this->pack($bid, $from, "Asked c {$mode} {$look}", '4.0000');
            foreach ([[], [DocGrid::FIELD => json_encode([['si' => $c, 'q' => '3', 'p' => '4.00']], JSON_THROW_ON_ERROR)]] as $n => $grid) {
                $id = $this->draft($bid, $from, [['supplier_item_id' => $b, 'packs' => 1, 'pack_price' => '1.3000'], ['supplier_item_id' => $a, 'packs' => 4]]);
                $f = $web->get("/ui/purchasing/orders/{$id}")->form('/lines');
                self::assertSame(['1.30', '9.00'], [$f['line_1_price'], $f['line_2_price']]);
                $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['supplier_id' => (string) $to, 'action' => 'approve', 'free' => 'x'] + $grid + $f);
                $what = "{$mode} {$look} {$n}";
                self::assertSame(303, $r->status, $what . ': ' . self::why($r));
                self::assertSame(['draft', $to], [self::docStatus($id), (int) self::$db->value('SELECT supplier_id FROM purchase_order WHERE document_id = ?', [$id])], $what);
                self::assertSame([['1', '1', '1.3000'], ['12', '2', '20.0000'], ...($n === 0 ? [] : [['1', '3', '0.0000']])], array_map(
                    static fn (array $l): array => [(string) $l['units_per_pack'], (string) $l['packs'], (string) $l['pack_price']],
                    self::$db->all('SELECT units_per_pack, packs, pack_price FROM po_line WHERE document_id = ? ORDER BY line_no', [$id])), "{$what}: as Save has it");
                $page = $web->follow($r);
                self::assertSame([(string) $from, (string) $to], [$f['prices_from'], $page->form('/lines')['prices_from']], "{$what}: whose prices the page shows");
                self::assertStringContainsString('Saved, but not confirmed', $page->text(), $what);
                self::assertStringNotContainsString(Words::PO_NOTICE['supplier_changed'], $page->text());
                self::assertStringContainsString($n === 0 ? Words::say('DOC_GRID', 'unpriced_one', 'Asked To') : Words::say('DOC_GRID', 'unpriced_many', '2', 'Asked To'), $page->text(),
                    "{$what}: how many have no price there");
                self::assertSame(['1.30', '20.00', ...($n === 0 ? [] : [''])], self::attrs($page, $boxes, 'value'), "{$what}: the new supplier's prices, to look at");
                // Now Confirm, in the way of that page.
                $ok = $n === 0 ? $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve'] + $page->form('/lines')) : null;
                if ($ok !== null) {
                    self::assertSame(303, $ok->status, self::why($ok));
                    self::assertSame(['posted', ['1.3000', '20.0000']], [self::docStatus($id), self::prices($id)]);
                }
            }
        }
    }

    /**
     * SP10: what was said free is free, never at the price CW would fill in: a product that costs £8.00 with a 0 typed on purpose is asked about; with the
     * tick it goes in at £0.00. A new order; a new line of a draft; a line whose product was changed in place; each box by itself. Changed after the
     * tick (other packs): asked again, never filled in without a word. Without the tick an empty box takes the supplier's price, as when it is added.
     */
    public function testAProductSaidFreeGoesInAtNothingNotAtTheSuppliersPrice(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $sid = $this->supplier($bid, 'Said Free');
        $a = $this->pack($bid, $sid, 'Said free a', '8.0000');
        $loose = self::makeSku('Said free loose');
        (new SupplierItems(self::$db))->create(Caller::staff($bid), $sid, $loose, ['units_per_pack' => '6'], ['pack_price' => '12.0000']); // so £2.00 for one
        $own = $this->pack($bid, $sid, 'Said free own', '2.5000');
        $web = $this->signIn($me);
        $new = static fn (array $rows): array => [DocGrid::FIELD => json_encode($rows, JSON_THROW_ON_ERROR)];
        $rows = [['si' => $a, 'q' => '2', 'p' => '0'], ['sku' => $loose, 'u' => 3, 'q' => '1', 'p' => '0.00'], ['si' => $own, 'q' => '1', 'p' => '2.50']];
        $named = [self::named(1, 'Said free a'), self::named(2, 'Said free loose')];
        self::setTo('live.mode', 'presence');
        foreach (['paper', 'form'] as $look) {
            self::setTo('po.draft_look', $look);
            // A new order.
            $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $sid, 'action' => 'approve'] + $new($rows) + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
            $stamp = self::asked($r, $named);
            $f = $r->form('/ui/purchasing/orders');
            self::assertSame(['', '', '2.50'], array_column(json_decode($f[DocGrid::FIELD], true), 'p'), 'the boxes asked about are empty');
            // Other packs after the tick: asked again.
            $more = json_decode($f[DocGrid::FIELD], true);
            $more[0]['q'] = '5';
            $r2 = $web->post('/ui/purchasing/orders', ['action' => 'approve', 'free' => $stamp] + $new($more) + $f);
            $stamp5 = self::asked($r2, $named);
            self::assertNotSame($stamp, $stamp5, $look);
            $ok = $web->post('/ui/purchasing/orders', ['action' => 'approve', 'free' => $stamp5] + $r2->form('/ui/purchasing/orders'));
            self::assertSame(303, $ok->status, self::why($ok));
            self::assertSame(1, preg_match('#/orders/(\d+)#', (string) $ok->location(), $m));
            self::assertSame(['posted', ['0.0000', '0.0000', '2.5000']], [self::docStatus((int) $m[1]), self::prices((int) $m[1])], $look);
            // A saved draft: a new line, and a line whose product was changed in place.
            $id = $this->draft($bid, $sid, [['supplier_item_id' => $own, 'packs' => 1], ['supplier_item_id' => $own, 'packs' => 9]]);
            $f = $web->get("/ui/purchasing/orders/{$id}")->form('/lines');
            unset($f['line_1_packs'], $f['line_1_price']);
            $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve', 'line_1_remove' => '1']
                + $new([['si' => $a, 'q' => '2', 'p' => '0', 'line' => 1], ['sku' => $loose, 'u' => 3, 'q' => '1', 'p' => '0']]) + $f);
            $stamp = self::asked($r, [self::named(1, 'Said free a'), self::named(3, 'Said free loose')]);
            $ok = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve', 'free' => $stamp] + $r->form('/lines'));
            self::assertSame(303, $ok->status, self::why($ok));
            self::assertSame(['posted', ['0.0000', '2.5000', '0.0000']], [self::docStatus($id), self::prices($id)], $look);
        }
        // Without the tick, a new line's empty box takes the supplier's price, as before (KG4).
        $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $sid, 'action' => 'save'] + $new([['si' => $a, 'q' => '2', 'p' => '']])
            + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
        self::assertSame(1, preg_match('#/orders/(\d+)#', (string) $r->location(), $m));
        self::assertSame(['8.0000'], self::prices((int) $m[1]));
        // Each box by itself: added at 0, asked, ticked: 0.
        self::setTo('live.mode', 'on');
        self::setTo('po.draft_look', 'paper');
        $id = $this->draft($bid, $sid, [['supplier_item_id' => $own, 'packs' => 1]]);
        $r = $web->post("/ui/purchasing/orders/{$id}/live/line", ['csrf' => $this->token($web), 'tab' => self::TAB, 'op' => 'add', 'si' => (string) $a, 'packs' => '2', 'price' => '0',
            'k' => 'aabbccdd00112244']);
        self::assertSame(200, $r->status, self::why($r));
        self::assertSame(200, $this->box($web, $id, 1, ['si' => (string) $a, 'price' => '0', 'packs' => '4'])->status);
        self::assertSame(['0.0000', '0.0000'], self::prices($id));
        $stamp = self::asked($this->confirm($web, $id), [self::named(1, 'Said free a'), self::named(2, 'Said free a')]);
        $ok = $this->confirm($web, $id, $stamp);
        self::assertSame(303, $ok->status, self::why($ok));
        self::assertSame(['posted', ['0.0000', '0.0000']], [self::docStatus($id), self::prices($id)]);
    }

    /** The notice of a Confirm that saved and did not confirm: how many lines CW filled in or changed. */
    private static function filled(int $lines): string
    {
        return $lines === 1 ? Words::PO_NOTICE['prices_not_confirmed_one'] : Words::say('PO_NOTICE', 'prices_not_confirmed', (string) $lines);
    }

    /**
     * SP9: an order is never confirmed at a price its page did not show. Confirm sent with the whole form, and that save filled in a price for an empty
     * box, or worked one out again for other items per pack: saved, not confirmed, said with the number of lines; the page shows the prices, and the next
     * Confirm goes. A price the page did send is never asked about: the ordinary order is one press.
     */
    public function testConfirmNeverOrdersAtAPriceTheFormDidNotShow(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $sid = $this->supplier($bid, 'Never Shown');
        $a = $this->pack($bid, $sid, 'Never shown a', '8.0000');
        $b = $this->pack($bid, $sid, 'Never shown b', '2.5000');
        $none = $this->pack($bid, $sid, 'Never shown none', null);
        $loose = self::makeSku('Never shown loose');
        (new SupplierItems(self::$db))->create(Caller::staff($bid), $sid, $loose, ['units_per_pack' => '6'], ['pack_price' => '12.0000']); // so £2.00 for one
        $web = $this->signIn($me);
        $new = static fn (array $rows): array => [DocGrid::FIELD => json_encode($rows, JSON_THROW_ON_ERROR)];
        $idOf = static fn (UiResponse $r): int => preg_match('#/orders/(\d+)#', (string) $r->location(), $m) === 1 ? (int) $m[1] : 0;
        $boxes = '//table//tr[@data-kg-row][@data-name!=""]//input[@data-kg-cell="price"]';
        self::setTo('live.mode', 'presence');
        foreach (['paper', 'form'] as $look) {
            self::setTo('po.draft_look', $look);
            $post = fn (array $rows, string $action = 'approve'): array => ['supplier_id' => (string) $sid, 'action' => $action] + $new($rows)
                + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders');
            // The ordinary new order: products picked, their prices put in by the page, one typed: one press.
            $ok = $web->post('/ui/purchasing/orders', $post([['si' => $a, 'q' => '1', 'p' => '8.00'], ['si' => $b, 'q' => '2', 'p' => '£2.5'], ['sku' => $loose, 'u' => 4, 'q' => '1', 'p' => '7.1']]));
            self::assertSame([303, 'posted'], [$ok->status, self::docStatus($idOf($ok))], "{$look}: " . self::why($ok));
            self::assertSame(['8.0000', '2.5000', '7.1000'], self::prices($idOf($ok)));
            // A new order with empty boxes CW fills in (supplier A, then B, then A again: the boxes were emptied): a draft, not confirmed.
            foreach ([1 => [['si' => $a, 'q' => '1', 'p' => ''], ['si' => $b, 'q' => '2', 'p' => '2.50']], 2 => [['si' => $a, 'q' => '1', 'p' => ''], ['sku' => $loose, 'u' => 4, 'q' => '1', 'p' => ' ']]] as $n => $rows) {
                $f = $post($rows);
                $r = $web->post('/ui/purchasing/orders', $f);
                $id = $idOf($r);
                self::assertSame([303, 'draft'], [$r->status, self::docStatus($id)], "{$look} {$n}: " . self::why($r));
                self::assertSame($id, $idOf($web->post('/ui/purchasing/orders', $f)), 'the same form again: the same answer');
                $page = $web->follow($r);
                self::assertStringContainsString(self::filled($n), $page->text(), "{$look} {$n}");
                self::assertSame($n === 1 ? ['8.00', '2.50'] : ['8.00', '8.00'], self::attrs($page, $boxes, 'value'), 'the prices filled in, to look at');
                $ok = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve'] + $page->form('/lines'));
                self::assertSame([303, 'posted', $n === 1 ? ['8.0000', '2.5000'] : ['8.0000', '8.0000']], [$ok->status, self::docStatus($id), self::prices($id)], "{$look} {$n}: the next Confirm goes");
            }
            // Confirm's question (a 0 typed), then Confirm again without its tick and without a price: the box asked about was empty.
            $r = $web->post('/ui/purchasing/orders', $post([['si' => $a, 'q' => '2', 'p' => '0']]));
            self::asked($r, [self::named(1, 'Never shown a')]);
            $r = $web->post('/ui/purchasing/orders', ['action' => 'approve'] + $r->form('/ui/purchasing/orders'));
            self::assertSame([303, 'draft', ['8.0000']], [$r->status, self::docStatus($idOf($r)), self::prices($idOf($r))], $look);
            self::assertStringContainsString(self::filled(1), $web->follow($r)->text());
            // A saved draft: nothing filled in, one press; a new line with an empty box, not confirmed; one the supplier has no price for: the question, as ever.
            $id = $this->draft($bid, $sid, [['supplier_item_id' => $b, 'packs' => 1], ['sku_id' => $loose, 'units_per_pack' => 4, 'packs' => 3]]);
            self::assertSame(['2.5000', '8.0000'], self::prices($id));
            $f = $web->get("/ui/purchasing/orders/{$id}")->form('/lines');
            $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve'] + $new([['si' => $a, 'q' => '1', 'p' => ''], ['si' => $a, 'q' => '0', 'p' => '']]) + $f);
            self::assertSame([303, 'draft', ['2.5000', '8.0000', '8.0000']], [$r->status, self::docStatus($id), self::prices($id)], "{$look}: " . self::why($r));
            $page = $web->follow($r);
            self::assertStringContainsString(self::filled(1), $page->text());
            $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve'] + $new([['si' => $none, 'q' => '1', 'p' => '']]) + $page->form('/lines'));
            self::asked($r, [self::named(4, 'Never shown none')]);
            // Its items per pack changed, its price left as it was: worked out again by the save, so not confirmed; then Confirm goes.
            $f = $web->get("/ui/purchasing/orders/{$id}")->form('/lines');
            self::assertSame(['4', '8.00'], [$f['line_2_upp'], $f['line_2_price']]);
            $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve', 'line_2_upp' => '12'] + $f);
            self::assertSame([303, 'draft', ['2.5000', '24.0000', '8.0000']], [$r->status, self::docStatus($id), self::prices($id)], "{$look}: " . self::why($r));
            $page = $web->follow($r);
            self::assertStringContainsString(self::filled(1), $page->text());
            self::assertSame(['2.50', '24.00', '8.00'], self::attrs($page, $boxes, 'value'));
            // Other items per pack and a price typed with them: that price, one press.
            $ok = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve', 'line_2_upp' => '6', 'line_2_price' => '11.50'] + $page->form('/lines'));
            self::assertSame([303, 'posted', ['2.5000', '11.5000', '8.0000']], [$ok->status, self::docStatus($id), self::prices($id)], "{$look}: " . self::why($ok));
        }
        // A new order's line picked before the supplier box changed, sent all the same (the page stops it: KG25): the new supplier's price is not the one shown.
        $to = $this->supplier($bid, 'Never Shown To');
        $sku = (int) self::$db->value('SELECT sku_id FROM supplier_item WHERE id = ?', [$a]);
        (new SupplierItems(self::$db))->create(Caller::staff($bid), $to, $sku, ['units_per_pack' => '1'], ['pack_price' => '9.0000']);
        $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $to] + $post([['si' => $a, 'q' => '1', 'p' => '8.00']]));
        self::assertSame([303, 'draft', ['9.0000']], [$r->status, self::docStatus($idOf($r)), self::prices($idOf($r))], self::why($r));
        self::assertStringContainsString(self::filled(1), $web->follow($r)->text());
        // Each box saved by itself: the price is filled in and drawn when the line is added, so Confirm is one press.
        self::setTo('live.mode', 'on');
        self::setTo('po.draft_look', 'paper');
        $id = $this->draft($bid, $sid, [['supplier_item_id' => $b, 'packs' => 1]]);
        $r = $web->post("/ui/purchasing/orders/{$id}/live/line", ['csrf' => $this->token($web), 'tab' => self::TAB, 'op' => 'add', 'si' => (string) $a, 'packs' => '2', 'price' => '',
            'k' => 'aabbccdd00112255']);
        self::assertSame(200, $r->status, self::why($r));
        self::assertSame(['2.50', '8.00'], self::attrs($r, '//*[@data-live-part="lines"]//tr[@data-uid]//input[@data-kg-cell="price"]', 'value'));
        $ok = $this->confirm($web, $id);
        self::assertSame([303, 'posted', ['2.5000', '8.0000']], [$ok->status, self::docStatus($id), self::prices($id)], self::why($ok));
    }

    /**
     * SP9: nor at items per pack or packs its page did not show. A product chosen while the supplier box held another supplier, which sells it in another pack at
     * the same price, and the box put back since: a new order and a saved draft take this supplier's pack of it (never refused as "not set up"), saved, not
     * confirmed, said; the page shows it and the next Confirm goes. The same pack at the same price is one press: nothing the page showed is different.
     */
    public function testConfirmNeverOrdersPacksTheFormDidNotShow(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $sid = $this->supplier($bid, 'Pack Shown');
        $other = $this->supplier($bid, 'Pack Shown Other');
        $items = new SupplierItems(self::$db);
        $half = self::makeSku('Pack shown half');
        $items->create(Caller::staff($bid), $sid, $half, ['units_per_pack' => '6'], ['pack_price' => '12.0000']);
        $of12 = (int) $items->create(Caller::staff($bid), $other, $half, ['units_per_pack' => '12'], ['pack_price' => '12.0000'])['id'];
        $same = self::makeSku('Pack shown same');
        $items->create(Caller::staff($bid), $sid, $same, ['units_per_pack' => '1'], ['pack_price' => '6.0000']);
        $same2 = (int) $items->create(Caller::staff($bid), $other, $same, ['units_per_pack' => '1'], ['pack_price' => '6.0000'])['id'];
        $dear = self::makeSku('Pack shown dear');
        $items->create(Caller::staff($bid), $sid, $dear, ['units_per_pack' => '1'], ['pack_price' => '5.0000']);
        $dear2 = (int) $items->create(Caller::staff($bid), $other, $dear, ['units_per_pack' => '1'], ['pack_price' => '6.5000'])['id'];
        $only = $this->pack($bid, $other, 'Pack shown only', '7.0000'); // this supplier does not sell it
        $loose = self::makeSku('Pack shown loose');
        $own = $this->pack($bid, $sid, 'Pack shown own', '2.5000');
        $web = $this->signIn($me);
        $new = static fn (array $rows): array => [DocGrid::FIELD => json_encode($rows, JSON_THROW_ON_ERROR)];
        $idOf = static fn (UiResponse $r): int => preg_match('#/orders/(\d+)#', (string) $r->location(), $m) === 1 ? (int) $m[1] : 0;
        $lines = static fn (int $id): array => array_map(static fn (array $l): string => "{$l['units_per_pack']}x{$l['packs']}@{$l['pack_price']}",
            self::$db->all("SELECT units_per_pack, packs, pack_price FROM po_line WHERE document_id = ? AND kind = 'item' ORDER BY line_no", [$id]));
        self::setTo('live.mode', 'presence');
        foreach (['paper', 'form'] as $look) {
            self::setTo('po.draft_look', $look);
            $order = fn (array $rows): UiResponse => $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $sid, 'action' => 'approve', 'charge_amount' => '5.00'] + $new($rows)
                + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
            // A new order: 12 x 1 at £12.00 on the page, 6 x 2 at £12.00 in the order.
            $r = $order([['si' => $own, 'q' => '2', 'p' => '2.50'], ['si' => $of12, 'q' => '1', 'p' => '12.00']]);
            $id = $idOf($r);
            self::assertSame([303, 'draft', ['1x2@2.5000', '6x2@12.0000']], [$r->status, self::docStatus($id), $lines($id)], "{$look}: " . self::why($r));
            $page = $web->follow($r);
            self::assertStringContainsString(self::filled(1), $page->text(), $look);
            $ok = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve'] + $page->form('/lines'));
            self::assertSame([303, 'posted', ['1x2@2.5000', '6x2@12.0000']], [$ok->status, self::docStatus($id), $lines($id)], "{$look}: the next Confirm goes");
            // The same pack at the same price; items per pack typed by hand; a line of 0 packs before them: one press.
            $ok = $order([['si' => $own, 'q' => '0', 'p' => '2.50'], ['si' => $same2, 'q' => '3', 'p' => '6.00'], ['sku' => $loose, 'u' => 8, 'q' => '1', 'p' => '7.10'], ['sku' => $loose, 'q' => '2', 'p' => '1']]);
            self::assertSame([303, 'posted', ['1x3@6.0000', '8x1@7.1000', '1x2@1.0000']], [$ok->status, self::docStatus($idOf($ok)), $lines($idOf($ok))], "{$look}: " . self::why($ok));
            // A saved draft, the box put back before the send: a line added, a line whose product was changed in place, one this supplier does not sell.
            foreach ([
                [[['si' => $of12, 'q' => '1', 'p' => '12.00']], ['1x1@2.5000', '1x3@2.5000', '6x2@12.0000'], 1],
                [[['si' => $dear2, 'q' => '1', 'p' => '6.50', 'line' => 1]], ['1x1@5.0000', '1x3@2.5000'], 1],
                [[['si' => $dear2, 'q' => '1', 'p' => '6.50', 'line' => 1], ['si' => $of12, 'q' => '1', 'p' => '12.00']], ['1x1@5.0000', '1x3@2.5000', '6x2@12.0000'], 2],
                [[['si' => $same2, 'q' => '4', 'p' => '6.00', 'line' => 1]], ['1x4@6.0000', '1x3@2.5000'], 0],
                [[['si' => $only, 'q' => '4', 'p' => '7.70']], ['1x1@2.5000', '1x3@2.5000', '1x4@7.7000'], 0],
            ] as $n => [$rows, $want, $said]) {
                $id = $this->draft($bid, $sid, [['supplier_item_id' => $own, 'packs' => 1], ['supplier_item_id' => $own, 'packs' => 3]]);
                $f = $web->get("/ui/purchasing/orders/{$id}")->form('/lines');
                $gone = isset($rows[0]['line']) ? ['line_1_remove' => '1'] : [];
                if ($gone !== []) {
                    unset($f['line_1_packs'], $f['line_1_price']);
                }
                $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve'] + $gone + $new($rows) + $f);
                self::assertSame([303, $said === 0 ? 'posted' : 'draft', $want], [$r->status, self::docStatus($id), $lines($id)], "{$look} {$n}: " . self::why($r));
                if ($said > 0) {
                    $page = $web->follow($r);
                    self::assertStringContainsString(self::filled($said), $page->text(), "{$look} {$n}");
                    $ok = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'approve'] + $page->form('/lines'));
                    self::assertSame([303, 'posted', $want], [$ok->status, self::docStatus($id), $lines($id)], "{$look} {$n}: the next Confirm goes");
                }
            }
        }
    }

    /** The same on a new order never saved: lines picked before its supplier box changed. */
    public function testANewOrdersLinesOfAnotherSupplierAreAskedInEmptyBoxes(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $from = $this->supplier($bid, 'New Asked From');
        $to = $this->supplier($bid, 'New Asked To');
        $a = $this->pack($bid, $from, 'New asked a', '2.5000');
        $b = $this->pack($bid, $from, 'New asked b', '1.0000');
        $web = $this->signIn($me);
        foreach (['paper', 'form'] as $look) {
            self::setTo('po.draft_look', $look);
            $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $to, 'action' => 'approve', 'prices_from' => (string) $from,
                DocGrid::FIELD => json_encode([['si' => $a, 'q' => '0', 'p' => '2.50'], ['si' => $a, 'q' => '2', 'p' => '2.50'], ['si' => $b, 'q' => '1', 'p' => '1.30']], JSON_THROW_ON_ERROR)]
                + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
            $stamp = self::asked($r, [self::named(1, 'New asked a')]);
            self::assertSame([(string) $from], self::attrs($r, '//form[@id="po-form"]/input[@name="prices_from"]', 'value'), 'whose prices the lines hold: the page asks for a Save first (KG25)');
            $rows = '//table//tr[@data-kg-new][@data-name!=""]';
            self::assertSame(['2.50', '', '1.30'], self::attrs($r, $rows . '//input[@data-kg-cell="price"]', 'value'), "{$look}: the line asked about, not the one of 0 packs before it");
            self::assertCount(1, self::els($r, $rows . '//td[contains(@class, "kg-noprice")]' . self::NEED), $look);
            self::assertSame(['', '£1.30'], array_slice(self::texts($r, $rows . '//td[@data-kg-amount]'), 1), $look);
            $ok = $web->post('/ui/purchasing/orders', ['action' => 'approve', 'free' => $stamp] + $r->form('/ui/purchasing/orders'));
            self::assertSame(303, $ok->status, self::why($ok));
            self::assertSame(1, preg_match('#/orders/(\d+)#', (string) $ok->location(), $m));
            self::assertSame(['posted', ['0.0000', '1.3000']], [self::docStatus((int) $m[1]), self::prices((int) $m[1])]);
        }
    }

    /**
     * An order that waits for a reviewer's OK (above the limit) is not typed on any more: a product at £0.00 the buyer said is free says so; one nobody
     * said it of (an order from before CW-1301, or since the request was taken back) says how it gets its price. A confirmed order says nothing.
     */
    public function testAnOrderWaitingForApprovalSaysWhatWasSaidOfAProductAtNothing(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $sid = $this->supplier($bid, 'Waiting Free');
        $a = $this->pack($bid, $sid, 'Waiting free a', null);
        $big = $this->pack($bid, $sid, 'Waiting big b', '10000.0100');
        $id = $this->draft($bid, $sid, [['supplier_item_id' => $big, 'packs' => 1], ['supplier_item_id' => $a, 'packs' => 2]]);
        $path = "/ui/purchasing/orders/{$id}";
        $web = $this->signIn($me);
        $reviewer = $this->signIn($this->uiUser('reviewer'));
        $type = Words::say('PO_WARN', 'no_price', '2', 'Waiting free a');
        $free = 'Line 2 (Waiting free a) is at £0.00: the buyer said it is free.';
        $none = 'Line 2 (Waiting free a) has no price.';
        self::assertStringContainsString($type, $web->get($path)->text());
        self::assertSame(303, $this->confirm($web, $id, self::asked($this->confirm($web, $id), [self::named(2, 'Waiting free a')]))->status);
        self::assertSame('awaiting_approval', self::docStatus($id));
        foreach ([$web, $reviewer] as $who) {
            $text = $who->get($path)->text();
            self::assertStringContainsString($free, $text);
            self::assertStringNotContainsString($none, $text);
        }
        // Taken back: a draft again, its price can be typed; asked again when it is confirmed.
        $r = $web->post($path . '/withdraw', ['csrf' => $this->token($web), 'version' => self::docVersion($id)]);
        self::assertSame([303, 'draft'], [$r->status, self::docStatus($id)], self::why($r));
        $text = $web->get($path)->text();
        self::assertStringContainsString($type, $text);
        self::assertStringNotContainsString($free, $text);
        // Waiting again without a word about it (the price it had then is taken off here, as in an order from before CW-1301).
        self::assertSame(200, $this->box($web, $id, 2, ['price' => '1.00'])->status);
        self::assertSame([303, 'awaiting_approval'], [$this->confirm($web, $id)->status, self::docStatus($id)]);
        self::$db->exec('UPDATE po_line SET pack_price = 0 WHERE document_id = ? AND line_no = 2', [$id]);
        $text = $reviewer->get($path)->text();
        self::assertStringContainsString($none . ' If it should have one, ', $text);
        self::assertStringContainsString(Words::ORDER['withdraw'], $text);
        self::assertStringNotContainsString($free, $text);
        self::assertStringNotContainsString('Type the price per pack', $text);
        self::$db->exec('UPDATE po_line SET pack_price = 1 WHERE document_id = ? AND line_no = 2', [$id]); // its amounts agree again
        // Confirmed: nothing is said, as before.
        $id = $this->draft($bid, $sid, [['supplier_item_id' => $big, 'packs' => 1], ['supplier_item_id' => $a, 'packs' => 2]]);
        self::assertSame(303, $this->confirm($web, $id, self::asked($this->confirm($web, $id), [self::named(2, 'Waiting free a')]))->status);
        $task = (int) self::$db->value("SELECT id FROM review_task WHERE subject_type = 'document' AND subject_id = ? AND kind = 'approval' AND state = 'open'", [$id]);
        (new Documents(self::$db, DocumentHandlers::all(self::$db)))->approve(Caller::staff($this->uiUser('reviewer')['id']), $task, null);
        self::assertSame('posted', self::docStatus($id));
        $text = $web->get("/ui/purchasing/orders/{$id}")->text();
        self::assertStringNotContainsString($none, $text);
        self::assertStringNotContainsString($free, $text);
    }

    /**
     * What app.js sends for a new line whose items per pack is no whole number (docs/decisions.md KG25): its packs as no figure ("2 × ?"), never
     * another pack. Save and Confirm are refused on that line, nothing is made, and the line is drawn again with the others; saved by itself: "0".
     */
    public function testItemsPerPackThatIsNoFigureIsRefusedOnItsLineAndTheLineStays(): void
    {
        $me = $this->uiUser('buyer');
        $sid = $this->supplier($me['id'], 'No Pack Figure');
        $loose = self::makeSku('No pack figure a');
        $own = $this->pack($me['id'], $sid, 'No pack figure b', '2.5000');
        $new = json_encode([['sku' => $loose, 'q' => '2 × ?', 'p' => ''], ['si' => $own, 'q' => '1', 'p' => '2.50']], JSON_THROW_ON_ERROR);
        $web = $this->signIn($me);
        $before = (int) self::$db->value('SELECT COUNT(*) FROM document');
        foreach (['paper', 'form'] as $look) {
            self::setTo('po.draft_look', $look);
            foreach (['save', 'approve'] as $action) {
                $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $sid, 'action' => $action, DocGrid::FIELD => $new]
                    + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
                self::assertSame(422, $r->status, "{$look} {$action}: " . self::why($r));
                $row = '//table//tr[@data-kg-new][@data-name!=""]';
                self::assertSame(['No pack figure a', 'No pack figure b'], self::attrs($r, $row, 'data-name'), "{$look} {$action}: no line is lost");
                self::assertSame(['2 × ?', '1'], self::attrs($r, $row . '//input[@data-kg-cell="qty"]', 'value'));
                self::assertSame(['true', ''], self::attrs($r, $row . '//input[@data-kg-cell="qty"]', 'aria-invalid'), "{$look} {$action}: said on that line");
            }
        }
        self::assertSame($before, (int) self::$db->value('SELECT COUNT(*) FROM document'), 'nothing is made');
        // Each box by itself: the new line's add says 0 for an emptied box.
        self::setTo('po.draft_look', 'paper');
        $id = $this->draft($me['id'], $sid, [['supplier_item_id' => $own, 'packs' => 1]]);
        $r = $web->post("/ui/purchasing/orders/{$id}/live/line", ['csrf' => $this->token($web), 'tab' => self::TAB, 'op' => 'add', 'sku' => (string) $loose, 'u' => '0', 'packs' => '2',
            'price' => '12.00', 'k' => 'aabbccdd00112233']);
        self::assertSame(422, $r->status, self::why($r));
        self::assertSame(['2.5000'], self::prices($id), 'and not added as a pack of 1 at the price of six');
    }

    /** SP9: a new order's supplier changed: app.js empties the prices CW put in for the supplier before, and the save fills in the new one's. */
    public function testANewOrdersLineSentWithoutAPriceTakesItsSuppliersOwn(): void
    {
        $me = $this->uiUser('buyer');
        $items = new SupplierItems(self::$db);
        [$a, $b] = [$this->supplier($me['id'], 'Changed From'), $this->supplier($me['id'], 'Changed To')];
        [$both, $onlyA] = [self::makeSku('Changed both have it'), self::makeSku('Changed only a has it')];
        $items->create(Caller::staff($me['id']), $a, $both, ['units_per_pack' => '3'], ['pack_price' => '10.0000']);
        $items->create(Caller::staff($me['id']), $b, $both, ['units_per_pack' => '3'], ['pack_price' => '6.0000']);
        $items->create(Caller::staff($me['id']), $a, $onlyA, ['units_per_pack' => '3'], ['pack_price' => '10.0000']);
        $web = $this->signIn($me);
        $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $b, 'action' => 'save', DocGrid::FIELD => json_encode([['sku' => $both, 'q' => '1', 'p' => ''],
            ['sku' => $both, 'u' => 6, 'q' => '1', 'p' => ''], ['sku' => $onlyA, 'q' => '1', 'p' => '']], JSON_THROW_ON_ERROR)]
            + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
        self::assertSame(303, $r->status, self::why($r));
        self::assertSame(1, preg_match('#/orders/(\d+)#', (string) $r->location(), $m));
        self::assertSame(['2.0000', '12.0000', '0.0000'], self::prices((int) $m[1]));
    }

    /**
     * SP8: a new line drawn again after a refusal still says what CW put in its price box (data-kg-offer: the price of one unit, exactly;
     * data-kg-offer-put: the box's text), as app.js says it of a line just added; so its items per pack and its product still move that price, and
     * never one the person typed. By the server's own records, whatever the page sent.
     */
    public function testANewLineDrawnAgainStillKnowsThePriceCwPutInIt(): void
    {
        $me = $this->uiUser('buyer');
        $buyer = Caller::staff($me['id']);
        $sid = $this->supplier($me['id'], 'Drawn Again');
        $other = $this->supplier($me['id'], 'Drawn Elsewhere');
        $items = new SupplierItems(self::$db);
        $case = [self::makeSku('Drawn case a'), self::makeSku('Drawn case b'), self::makeSku('Drawn case c'), self::makeSku('Drawn case d')];
        foreach ($case as $sku) {
            $items->create($buyer, $sid, $sku, ['units_per_pack' => '3'], ['pack_price' => '10.0000']);
        }
        $own = $this->pack($me['id'], $sid, 'Drawn own pack', '2.5000');
        $theirs = $this->pack($me['id'], $other, 'Drawn other pack', '4.0000');
        $none = self::makeSku('Drawn without a price');
        $new = [
            [['sku' => $case[0], 'q' => '1', 'p' => '3.3333'], '100000/3', '3.3333'],             // as CW put it in
            [['sku' => $case[1], 'u' => 12, 'q' => '1', 'p' => '40.00'], '100000/3', '40.00'],    // moved to 12 a pack by the page
            [['sku' => $case[2], 'q' => '1', 'p' => '5.00'], '100000/3', '3.3333'],               // typed: not what CW puts in
            [['sku' => $case[3], 'q' => '1', 'p' => ''], '100000/3', '3.3333'],                   // emptied: the same
            [['si' => $own, 'q' => '1', 'p' => '2.50'], '25000/1', '2.50'],
            [['si' => $theirs, 'q' => '1', 'p' => '4.00'], '40000/1', '4.00'],                    // picked before the supplier box changed
            [['sku' => $none, 'q' => 'x', 'p' => ''], '', ''],                                    // what refuses it: an empty box alone is filled in and saved (SP9)
        ];
        $web = $this->signIn($me);
        $offers = static fn (UiResponse $r): array => array_map(null, self::attrs($r, '//table//tr[@data-kg-new][@data-name!=""]', 'data-kg-offer'),
            self::attrs($r, '//table//tr[@data-kg-new][@data-name!=""]', 'data-kg-offer-put'));
        $want = array_map(static fn (array $n): array => [$n[1], $n[2]], $new);
        foreach (['paper', 'form'] as $look) {
            self::setTo('po.draft_look', $look);
            $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $sid, 'action' => 'approve', DocGrid::FIELD => json_encode(array_column($new, 0), JSON_THROW_ON_ERROR)]
                + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
            self::assertSame(422, $r->status, self::why($r));
            self::assertSame($want, $offers($r), $look);
            // The empty row the script copies says nothing: app.js writes it when a line is added.
            self::assertCount(0, self::els($r, '//template//tr[@data-kg-offer]'), $look);
        }
        // No price in force now (typed 0 since), but this one was CW's once: still CW's, never the person's; there is nothing to work another pack out
        // from. One that never was CW's: typed.
        $gone = [self::makeSku('Drawn price gone a'), self::makeSku('Drawn price gone b')];
        foreach ($gone as $sku) {
            $this->priceNow($me['id'], (int) $items->create($buyer, $sid, $sku, ['units_per_pack' => '1'], ['pack_price' => '7.0000'])['id'], '0');
        }
        $r = $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $sid, 'action' => 'approve', DocGrid::FIELD => json_encode([['sku' => $gone[0], 'q' => '1', 'p' => '7.00'],
            ['sku' => $gone[0], 'q' => '1', 'p' => '7.50'], ['sku' => $gone[1], 'q' => '1', 'p' => '']], JSON_THROW_ON_ERROR)]
            + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
        self::assertSame(422, $r->status, self::why($r));
        self::assertSame([['', '7.00'], ['', ''], ['', '']], $offers($r));
        // A saved draft's page drawn again the same (its whole form).
        self::setTo('live.mode', 'presence');
        self::setTo('po.draft_look', 'paper');
        $id = $this->draft($me['id'], $sid, [['supplier_item_id' => $own, 'packs' => 1]]);
        $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['action' => 'save', DocGrid::FIELD => json_encode([['q' => 'x'] + $new[0][0], $new[2][0]], JSON_THROW_ON_ERROR)]
            + $web->get("/ui/purchasing/orders/{$id}")->form("/ui/purchasing/orders/{$id}/lines"));
        self::assertSame(422, $r->status, self::why($r));
        self::assertSame([$want[0], $want[2]], $offers($r));
    }

    public function testAnotherSupplierSaysHowManyHaveNoPriceThere(): void
    {
        $me = $this->uiUser('buyer');
        $bid = $me['id'];
        $from = $this->supplier($bid, 'Price From');
        $to = $this->supplier($bid, 'Price To');
        $a = $this->pack($bid, $from, 'Moving a', '1.0000');
        $b = $this->pack($bid, $from, 'Moving b', '2.0000');
        $sku = (int) self::$db->value('SELECT sku_id FROM supplier_item WHERE id = ?', [$a]);
        (new SupplierItems(self::$db))->create(Caller::staff($bid), $to, $sku, ['units_per_pack' => '1'], null); // set up there, without a price
        $id = $this->draft($bid, $from, [['supplier_item_id' => $a, 'packs' => 1], ['supplier_item_id' => $b, 'packs' => 1, 'pack_price' => '2.40']]);
        $web = $this->signIn($me);
        $f = $web->get("/ui/purchasing/orders/{$id}")->form('/lines');
        $r = $web->post("/ui/purchasing/orders/{$id}/lines", ['supplier_id' => (string) $to, 'action' => 'save'] + $f);
        self::assertSame(303, $r->status, self::why($r));
        self::assertSame(['0.0000', '2.4000'], self::prices($id), 'the old supplier\'s price does not go along, the typed one does');
        $page = $web->follow($r);
        self::assertStringContainsString(Words::say('DOC_GRID', 'unpriced_many', '2', 'Price To'), $page->text());
        self::assertCount(1, self::els($page, '//tr[@data-uid]' . self::NEED));
    }
}
