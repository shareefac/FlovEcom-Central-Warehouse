<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Files\FileStore;
use CW\Files\LocalFileStorage;
use CW\Invoices\SupplierInvoices;
use CW\Output\PdfWriter;
use CW\PurchaseOrders\PoMath;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Receiving\GoodsReceipts;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Suppliers\SupplierItems;
use CW\Tests\Integration\Reorder\ReorderFixtures;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\DocGrid;
use CW\Ui\Html;
use CW\Ui\Words;

/**
 * "Fetch items" (CW-1303, docs/decisions.md RF10-RF12) through the real kernel: the button and its panel on a purchase order and a supplier invoice; the
 * list it reads (what to buy as Reorder has it, in the document's supplier's pack and at its price; every product; an invoice's without a suggestion); what
 * "Tick all" leaves for a person; a line added from it, with a whole save and by itself on a draft with live saving: only as the list showed it.
 */
final class FetchItemsScreensTest extends KernelUiTestCase
{
    use ReorderFixtures;

    private const PO = '/ui/purchasing/orders/fetch';
    private const PI = '/ui/purchasing/invoices/fetch';

    private string $dir = '';

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
        parent::tearDown();
    }

    private function store(): FileStore
    {
        if ($this->dir === '') {
            $this->dir = sys_get_temp_dir() . '/cw_fi_' . bin2hex(random_bytes(5));
            mkdir($this->dir . '/store', 0700, true);
        }
        return new FileStore(self::$db, new LocalFileStorage($this->dir . '/store'));
    }

    /** A delivery booked in, that came $daysAgo days ago. @param list<array{0: int, 1: string, 2: int}> $lines product, pack price, units in a pack */
    private function came(int $supplier, array $lines, int $daysAgo): int
    {
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db));
        $grns = new GoodsReceipts(self::$db, $docs, null, fn (): FileStore => $this->store());
        $desk = $this->staffUser('purchasing_desk');
        $rows = [];
        foreach ($lines as [$sku, $price, $upp]) {
            $v = (int) (self::$db->value('SELECT version FROM item_card WHERE sku_id = ?', [$sku]) ?? 0);
            (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $sku, $v, ['product_type' => 'coil', 'duty_liable' => 'no']);
            $rows[] = ['sku_id' => $sku, 'packs' => 2, 'units_per_pack' => $upp, 'pack_price' => $price];
        }
        $d = $grns->createDraft($desk, $supplier, ['invoice_number' => 'RF-' . bin2hex(random_bytes(3)), 'received_at' => $daysAgo === 0 ? self::ukNow() : self::ukDay("-{$daysAgo} days") . ' 09:15', 'paper_sheet' => '1',
            'backdate_reason' => 'Keyed later from the sheet']);
        $d = $grns->saveDraft($desk, $d->id, $d->version, [], $rows);
        $this->store();
        $pdf = $this->dir . '/i' . bin2hex(random_bytes(3)) . '.pdf';
        file_put_contents($pdf, (new PdfWriter('Invoice ' . bin2hex(random_bytes(4)), 'test', true))->output());
        $grns->attach($desk, $d->id, $pdf, 'invoice.pdf', 'supplier_invoice');
        $grns->bench($this->staffUser('goods_in'), $d->id, $docs->get($d->id)->version, ['paperwork_ok' => '1'],
            array_fill_keys(range(1, count($rows)), ['stamp_on_pack' => '1', 'stamp_type' => 'digital']));
        return $grns->post($desk, $d->id, $docs->get($d->id)->version)->id;
    }

    /** A final invoice of ours whose goods have not come: $packs of a supplier item, from an order. @return array{id: int, number: string} */
    private function sent(Caller $buyer, int $supplier, int $supplierItem, int $packs): array
    {
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db));
        $pos = new PurchaseOrders(self::$db, $docs);
        $inv = new SupplierInvoices(self::$db, $docs, fn (): FileStore => $this->store());
        $desk = $this->staffUser('purchasing_desk');
        $o = $pos->createDraft($buyer, $supplier, []);
        $o = $pos->saveDraft($buyer, $o->id, $o->version, [], [['supplier_item_id' => $supplierItem, 'packs' => $packs]]);
        $o = $pos->approve($buyer, $o->id, $o->version);
        $d = $inv->createDraft($desk, 'invoice', $supplier, ['invoice_number' => 'RF-' . bin2hex(random_bytes(3)), 'invoice_date' => self::ukDay('-1 day')]);
        $d = $inv->addOrder($desk, $d->id, $d->version, $o->id);
        $net = (string) self::$db->value('SELECT CAST(COALESCE(SUM(amount), 0) AS DECIMAL(14,2)) FROM document_line WHERE document_id = ?', [$d->id]);
        $d = $inv->saveHeader($desk, $d->id, $d->version, ['net_total' => $net, 'vat_total' => '0.00']);
        $d = $inv->submit($desk, $d->id, $d->version);
        self::assertSame('posted', $d->status);
        return ['id' => $d->id, 'number' => (string) $d->number];
    }

    private static function ukDay(string $modify): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->modify($modify)->format('Y-m-d');
    }

    private static function ukNow(): string
    {
        return (new \DateTimeImmutable('-1 second', new \DateTimeZone('Europe/London')))->format('Y-m-d H:i');
    }

    private static function squeeze(?\DOMNode $n): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $n?->textContent));
    }

    /** @return array<int, \DOMElement> the list's rows by product, in order */
    private static function rows(UiResponse $r): array
    {
        self::assertSame(200, $r->status, $r->describe());
        $out = [];
        foreach ((new \DOMXPath($r->dom()))->query('//div[@data-fetch-fragment]//tr[@data-fetch-row]') ?: [] as $tr) {
            \assert($tr instanceof \DOMElement);
            $out[(int) $tr->getAttribute('data-id')] = $tr;
        }
        return $out;
    }

    private static function amount(\DOMElement $tr): string
    {
        foreach ($tr->getElementsByTagName('input') as $i) {
            if ($i->hasAttribute('data-fetch-amount')) {
                return $i->getAttribute('value');
            }
        }
        return self::fail('no amount box');
    }

    /** @return list<?string> the cells' words, the product's first */
    private static function cells(\DOMElement $tr): array
    {
        $out = [];
        foreach ($tr->childNodes as $c) {
            if ($c instanceof \DOMElement) {
                $out[] = self::squeeze($c);
            }
        }
        return $out;
    }

    private static function nodes(UiResponse $r, string $xpath): int
    {
        return (new \DOMXPath($r->dom()))->query($xpath)->length;
    }

    private static function num(string $sql, array $p = []): int
    {
        return (int) self::$db->value($sql, $p);
    }

    private function repack(Caller $buyer, int $supplierItem, int $units): void
    {
        (new SupplierItems(self::$db))->update($buyer, $supplierItem, self::num('SELECT version FROM supplier_item WHERE id = ?', [$supplierItem]), ['units_per_pack' => (string) $units]);
    }

    private function pos(): PurchaseOrders
    {
        return new PurchaseOrders(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
    }

    // ---- the button and the panel (RF10) ------------------------------------------------------------------------------------------------

    public function testTheButtonAndItsPanelAreOnTheOrderAndTheInvoiceInPlaceOfAddMultiple(): void
    {
        $s = $this->listScenario();
        $this->setting('po.draft_look', '"paper"');
        $draft = $this->pos()->createDraft($s['buyer'], (int) $s['s1']['id'], []);
        $buyer = $this->signIn($this->uiUser('buyer'));
        $desk = $this->signIn($this->uiUser('purchasing_desk'));
        $pages = [[$buyer, '/ui/purchasing/orders/new', self::PO, true], [$buyer, '/ui/purchasing/orders/' . $draft->id, self::PO, true],
            [$desk, '/ui/purchasing/invoices/new', self::PI, false]];
        foreach ([...$pages, 'form'] as $p) {
            if ($p === 'form') { // the old look of a draft, kept as the way back
                $this->setting('po.draft_look', '"form"');
                $p = $pages[1];
            }
            [$web, $path, $url, $order] = $p;
            $page = $web->get($path);
            self::assertSame(200, $page->status, $page->describe());
            $x = new \DOMXPath($page->dom());
            self::assertSame(Words::FETCH['button'], self::squeeze($x->query('//div[contains(@class, "kg-tools")]//button[@data-kg-fetch-open][@hidden][@aria-controls="kg-fetch"]')->item(0)), $path);
            $panel = $x->query('//form//section[@id="kg-fetch"][@hidden]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $panel);
            self::assertSame([$url . '?', $order], [$panel->getAttribute('data-kg-fetch'), $panel->hasAttribute('data-order')], $path);
            self::assertSame(0, $x->query('.//input[@name] | .//select[@name] | .//button[@name] | .//button[not(@type="button")]', $panel)->length, 'nothing of it is sent with the document');
            self::assertSame($order ? 1 : 0, $x->query('.//input[@data-kg-fetch-need][@checked]', $panel)->length, $path);
            self::assertSame($order ? 0 : 1, substr_count(self::squeeze($panel), Words::FETCH['from']), $path);
            self::assertFalse($panel->hasAttribute('data-open'));
            // A document not made yet says the newest one there is: only a newer one can be the one its form makes (the ticks kept, RF10).
            self::assertSame(str_ends_with($path, '/new') ? (string) $draft->id : null, $panel->hasAttribute('data-newest') ? $panel->getAttribute('data-newest') : null, $path);
            self::assertStringNotContainsString('Add multiple', $page->body);
            // The page's own rule of how many lines it can hold, for the page to work out itself.
            $fit = json_decode((string) $x->evaluate('string(//table[@data-kg-grid]/@data-kg-fit)'), true);
            self::assertSame($order ? ['fixed' => 28, 'charge' => 4, 'si' => 4, 'sku' => 6, 'new' => 0, 'vars' => 1000, 'max' => 300]
                : ['fixed' => 48, 'charge' => 2, 'si' => 2, 'sku' => 2, 'new' => 1, 'vars' => 1000, 'max' => 1000], $fit, $path);
        }
        // Reorder's own link to it opens it at once, with the supplier chosen.
        $open = $buyer->get('/ui/purchasing/orders/new', ['supplier' => (string) $s['s2']['id'], 'fetch' => '1']);
        self::assertSame(1, self::nodes($open, '//section[@id="kg-fetch"][@data-open]'));
        self::assertSame(0, self::nodes($buyer->get('/ui/purchasing/orders/new', ['fetch' => '1']), '//section[@id="kg-fetch"][@data-open]'), 'no supplier: nothing to list yet');
        // Who may not write the document may not read its list.
        self::assertSame([403, 403, 403], [$desk->get(self::PO)->status, $buyer->get(self::PI)->status, $this->signIn($this->uiUser('reviewer'))->get(self::PO)->status]);
    }

    // ---- what to buy (RF10) -------------------------------------------------------------------------------------------------------------

    public function testWhatToBuyIsReordersOwnListForTheOrdersSupplierInItsPack(): void
    {
        $s = $this->listScenario(); // A and B are Elux Wholesale's, C is Mary's, D has no supplier, E is not to be ordered
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $this->came($s2, [[$s['b'], '9.5000', 10]], 3); // B came from Mary last, by tens
        $this->refreshLines();
        $web = $this->signIn($this->uiUser('buyer'));
        $ask = fn (array $q): UiResponse => $web->get(self::PO, $q + ['supplier' => (string) $s1, 'by' => (string) $s1, 'need' => '1']);
        $list = new ReorderLines(self::$db);
        foreach ([['by' => (string) $s1], ['by' => (string) $s2], ['by' => ''], ['by' => '', 'brand' => 'Elux'], ['by' => '', 'q' => 'legend']] as $q) {
            $f = ['supplier' => $q['by'] === '' ? null : (int) $q['by'], 'from' => 'any', 'brand' => $q['brand'] ?? null, 'q' => $q['q'] ?? ''] + ReorderList::filters([]);
            self::assertSame($list->ids($f), array_keys(self::rows($ask($q))), 'as Reorder lists them, in its order: ' . json_encode($q));
        }
        $page = $ask(['by' => (string) $s1, 'open' => '1']);
        $rows = self::rows($page);
        self::assertSame([$s['a'], $s['b']], array_keys($rows));
        self::assertSame(['5', '24', '120', 'Elux Legend Blue Razz', '45.00', '450000', 'ELX-A'], [self::amount($rows[$s['a']]), $rows[$s['a']]->getAttribute('data-upp'),
            $rows[$s['a']]->getAttribute('data-suggested'), $rows[$s['a']]->getAttribute('data-name'), $rows[$s['a']]->getAttribute('data-price'), $rows[$s['a']]->getAttribute('data-e4'),
            $rows[$s['a']]->getAttribute('data-their')]);
        self::assertSame((string) $s['si']['a']['id'], $rows[$s['a']]->getAttribute('data-si'));
        self::assertFalse($rows[$s['a']]->hasAttribute('data-hand'));
        $cells = self::cells($rows[$s['a']]);
        self::assertSame(['60', '–', '12.0', '5.0'], array_slice($cells, 1, 4), 'in stock, on the way, sold a day, days left');
        self::assertStringContainsString('£45.00 typed ', $cells[6]);
        self::assertSame('–', $cells[7]);
        self::assertStringContainsString('from Mary Distribution', self::cells($rows[$s['b']])[7], 'who had it last is said, whoever the order is for');
        self::assertSame(0, self::nodes($page, '//tr[@data-fetch-row]//*[@name]'), 'its boxes are never sent');
        self::assertSame(['Elux', 'Lost Mary'], array_values(array_intersect(array_map(static fn (\DOMElement $o): string => $o->getAttribute('value'),
            iterator_to_array((new \DOMXPath($page->dom()))->query('//select[@data-fetch-brands]/option'))), ['Elux', 'Lost Mary'])));
        self::assertSame(1, self::nodes($page, '//select[@data-fetch-suppliers]/option[@value="' . $s2 . '"]'));
        self::assertSame(0, self::nodes($ask([]), '//select'), 'the choices are read once');
        // An order to Mary: B in the pack it brought, at its price, worked out for that pack; A was never bought there: single items, for a person to tick.
        $mary = self::rows($ask(['supplier' => (string) $s2, 'by' => '']));
        $line = ReorderList::forPack($list->lines([$s['b']])[0], ['upp' => 10, 'moq' => 1, 'mult' => 1, 'pack_price' => '9.5000']);
        self::assertSame([(string) $line['packs'], '10', '9.50', '', (string) $s['b']], [self::amount($mary[$s['b']]), $mary[$s['b']]->getAttribute('data-upp'),
            $mary[$s['b']]->getAttribute('data-price'), $mary[$s['b']]->getAttribute('data-si'), $mary[$s['b']]->getAttribute('data-sku')]);
        self::assertGreaterThan(0, $line['packs']);
        self::assertStringNotContainsString('Not bought', self::squeeze($mary[$s['b']]));
        self::assertSame(['120', '1', '', true], [self::amount($mary[$s['a']]), $mary[$s['a']]->getAttribute('data-upp'), $mary[$s['a']]->getAttribute('data-price'), $mary[$s['a']]->hasAttribute('data-hand')]);
        self::assertStringContainsString(Words::say('FETCH', 'not_before', 'Mary Distribution'), self::squeeze($mary[$s['a']]));
        self::assertStringContainsString(Words::FETCH['no_price'], self::squeeze($mary[$s['a']]));
        // No supplier yet; nothing found.
        self::assertStringContainsString(Words::FETCH['choose'], $web->get(self::PO, ['need' => '1'])->text());
        $none = $ask(['q' => 'grape']);
        self::assertSame([], self::rows($none));
        self::assertStringContainsString(Words::FETCH['none_need'], $none->text());
        self::assertSame(1, self::nodes($none, '//button[@data-kg-fetch-everyone]'));
    }

    public function testWhatAPersonShouldKnowIsSaidAndLeftOutOfTickAll(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $web = $this->signIn($this->uiUser('buyer'));
        $ask = fn (array $q = []): array => self::rows($web->get(self::PO, $q + ['supplier' => (string) $s1, 'by' => '', 'need' => '0']));
        $rows = $ask(['need' => '1']);
        self::assertSame([$s['a'], $s['c'], $s['b'], $s['d']], array_keys($rows));
        self::assertSame([false, true, false, true], array_map(static fn (\DOMElement $r): bool => $r->hasAttribute('data-hand'), array_values($rows)));
        $amount = self::amount($rows[$s['a']]);
        // On another draft; the order's own lines are not another draft.
        $d = $this->pos()->createDraft($s['buyer'], $s2, []);
        $this->pos()->saveDraft($s['buyer'], $d->id, $d->version, [], [['sku_id' => $s['b'], 'units_per_pack' => 10, 'packs' => 2, 'pack_price' => '9.00']]);
        self::assertStringContainsString(Words::say('FETCH', 'on_draft', 'Mary Distribution', 20), self::squeeze($ask()[$s['b']]));
        self::assertTrue($ask()[$s['b']]->hasAttribute('data-hand'));
        self::assertStringNotContainsString('another draft', self::squeeze($ask(['doc' => (string) $d->id])[$s['b']]));
        // On its way: Reorder's words; the amount stays as it was.
        $i = $this->sent($s['buyer'], $s1, (int) $s['si']['a']['id'], 2);
        $a = $ask()[$s['a']];
        self::assertStringContainsString('On the way: 48 (invoice ' . $i['number'], self::squeeze($a));
        self::assertStringContainsString(Words::REORDER_ROW['way_tick'], self::squeeze($a));
        self::assertSame(['48', true], [self::cells($a)[2], $a->hasAttribute('data-hand')]);
        self::assertSame($amount, self::amount($a), 'what is on the way never changes an amount');
        // Hidden on Reorder: here, and marked.
        $page = $web->get('/ui/purchasing/reorder');
        $v = (new \DOMXPath($page->dom()))->evaluate('string(//button[@name="later" and starts-with(@value, "' . $s['b'] . ':' . $s1 . ':7:")]/@value)');
        self::assertSame(303, $web->post('/ui/purchasing/reorder/later', ['later' => $v] + $page->form('/ui/purchasing/reorder/draft'))->status);
        $b = $ask(['need' => '1'])[$s['b']];
        self::assertStringContainsString('Elux Wholesale has none', self::squeeze($b));
        self::assertTrue($b->hasAttribute('data-hand'));
        // Not suggested: only with every product, in the words why, with no amount.
        $e = $ask()[$s['e']];
        self::assertStringContainsString(Words::FETCH['do_not_reorder'], self::squeeze($e));
        self::assertSame(['', true], [self::amount($e), $e->hasAttribute('data-hand')]);
        (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $s['d'], 0, ['discontinued' => 'yes']);
        self::assertStringContainsString(Words::FETCH['discontinued'], self::squeeze($ask()[$s['d']]));
    }

    /** The final Codex review, finding 17: what the document's supplier brought itself, though another one brought the product since. */
    public function testThePackItsOwnSupplierBroughtLastThoughAnotherBroughtItSince(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $z = $this->brandItem('Zeta Pod Plum', 'Zeta'); // never sold: Reorder does not list it
        $this->came($s1, [[$s['d'], '9.0000', 6], [$z, '3.0000', 4]], 30);
        $this->came($s1, [[$s['d'], '14.0000', 12]], 20);
        $this->came($s2, [[$s['d'], '7.0000', 5], [$z, '2.0000', 2]], 3); // the newest of all
        $this->refreshLines();
        $not = Words::say('FETCH', 'not_before', 'Elux Wholesale');
        foreach ([[self::PO, 'buyer'], [self::PI, 'purchasing_desk']] as [$url, $role]) {
            $web = $this->signIn($this->uiUser($role));
            $rows = self::rows($web->get($url, ['supplier' => (string) $s1, 'by' => '', 'need' => '0']));
            self::assertSame(['12', '4'], [$rows[$s['d']]->getAttribute('data-upp'), $rows[$z]->getAttribute('data-upp')], $url . ': its own newest delivery');
            self::assertSame(['', ''], [$rows[$s['d']]->getAttribute('data-si'), $rows[$z]->getAttribute('data-si')], 'no pack on file');
            foreach ([$s['d'], $z] as $id) {
                self::assertStringNotContainsString($not, self::squeeze($rows[$id]), $url);
            }
            self::assertSame('1', $rows[$s['c']]->getAttribute('data-upp'), $url);
            self::assertStringContainsString($not, self::squeeze($rows[$s['c']]), 'Mary\'s only');
            if ($url === self::PO) {
                self::assertStringContainsString('from Mary Distribution', self::cells($rows[$s['d']])[7], 'last bought from: the newest of all');
                self::assertStringContainsString('from Mary Distribution', self::cells($rows[$z])[7]);
            }
        }
    }

    // ---- every product (RF10) -----------------------------------------------------------------------------------------------------------

    public function testEveryProductByWordsBarcodeCodeAndNumberAPageAtATime(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $new = $this->brandItem('Zeta Pod Peach', 'Zeta'); // never sold: Reorder does not list it
        $came = $this->brandItem('Zeta Pod Plum', 'Zeta');
        $this->reorderSupplierItem($s['buyer'], $s1, $new, 5, '3.00', ['supplier_code' => 'ZET-5']);
        $case = $this->reorderSupplierItem($s['buyer'], $s1, $new, 50, '28.00', ['supplier_code' => 'ZET-50']);
        self::$db->exec('INSERT INTO sku_barcode (barcode, sku_id, units_per_scan) VALUES (?, ?, 50)', ['5012345678917', $new]);
        $this->came($s2, [[$came, '4.0000', 1]], 6);
        $web = $this->signIn($this->uiUser('buyer'));
        $ask = fn (array $q = []): array => self::rows($web->get(self::PO, $q + ['supplier' => (string) $s1, 'by' => (string) $s1, 'need' => '0']));
        self::assertSame([$s['a'], $s['b'], $new], array_keys($ask()), 'its main products and those on file with it; Reorder\'s order first');
        self::assertSame(['5', ''], [$ask()[$new]->getAttribute('data-upp'), self::amount($ask()[$new])], 'the smallest pack when none is the main one');
        self::assertSame([$s['c'], $came], array_keys($ask(['by' => (string) $s2])), 'one Reorder does not list, last bought there');
        self::assertStringContainsString('from Mary Distribution', self::squeeze($ask(['by' => (string) $s2])[$came]));
        self::assertSame([$new], array_keys($ask(['by' => '', 'q' => 'peach zeta'])));
        self::assertSame([$new, $came], array_keys($ask(['by' => '', 'brand' => 'Zeta'])));
        // A code and a barcode name the product and its pack; a CW number the product; the filters do not hide it.
        foreach (['ZET-50', '05012345678917'] as $q) {
            $r = $ask(['by' => (string) $s2, 'brand' => 'Elux', 'need' => '1', 'q' => $q]);
            self::assertSame([$new], array_keys($r), $q);
            self::assertSame([(string) $case['id'], '50'], [$r[$new]->getAttribute('data-si'), $r[$new]->getAttribute('data-upp')], $q);
        }
        self::assertSame([$came], array_keys($ask(['q' => sprintf('CW-%06d', $came)])));
        // Not listed: a product joined into another, a shop's own.
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$new, $came]);
        self::assertSame([$new], array_keys($ask(['by' => '', 'brand' => 'Zeta'])));
        // 100 at a time, none twice.
        for ($i = 0; $i < 104; $i++) {
            $this->brandItem(sprintf('Many %03d', $i), 'Many');
        }
        $one = $web->get(self::PO, ['supplier' => (string) $s1, 'brand' => 'Many']);
        $two = $web->get(self::PO, ['supplier' => (string) $s1, 'brand' => 'Many', 'page' => '2']);
        self::assertSame([100, 4], [count(self::rows($one)), count(self::rows($two))]);
        self::assertSame([], array_intersect_key(self::rows($one), self::rows($two)));
        self::assertStringContainsString('Showing 100 of 104.', $one->text());
        self::assertSame(1, self::nodes($one, '//button[@data-kg-fetch-more][. = "' . Words::say('FETCH', 'more', 4) . '"]'));
        self::assertStringContainsString('Showing 104 of 104.', $two->text());
        self::assertSame(0, self::nodes($two, '//button[@data-kg-fetch-more]'));
    }

    /** "Show more" of a list that changed since its first page: it starts from the top again, so no product is left out (RF10). */
    public function testTheNextPageOfAListThatChangedStartsFromTheTop(): void
    {
        $s = $this->listScenario();
        $ids = [];
        for ($i = 0; $i < 204; $i++) {
            $ids[] = $this->brandItem(sprintf('Many %03d', $i), 'Many');
        }
        $web = $this->signIn($this->uiUser('buyer'));
        $q = ['supplier' => (string) $s['s1']['id'], 'brand' => 'Many'];
        $root = static fn (UiResponse $r, string $a): string => (string) (new \DOMXPath($r->dom()))->evaluate('string(//div[@data-fetch-fragment]/@' . $a . ')');
        $one = $web->get(self::PO, $q);
        $seen = $root($one, 'data-seen');
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $seen);
        $two = $web->get(self::PO, $q + ['page' => '2', 'seen' => $seen]);
        self::assertSame(array_slice($ids, 100, 100), array_keys(self::rows($two)));
        self::assertSame(['2', false], [$root($two, 'data-page'), self::nodes($two, '//div[@data-again]') > 0]);
        self::assertSame(array_slice($ids, 200), array_keys(self::rows($web->get(self::PO, $q + ['page' => '3', 'seen' => $root($two, 'data-seen')]))));
        // Another order of the same products on the pages read: nothing is missed, so nothing starts again.
        self::$db->exec("UPDATE sku SET name = 'Many 0005' WHERE id = ?", [$ids[50]]);
        self::assertSame(array_slice($ids, 100, 100), array_keys(self::rows($web->get(self::PO, $q + ['page' => '2', 'seen' => $seen]))));
        // A product of page 2 is on page 1 now: the 100th of page 1 is on page 2, and page 2 alone would leave the one that moved out.
        self::$db->exec("UPDATE sku SET name = 'Many 0006' WHERE id = ?", [$ids[150]]);
        $again = $web->get(self::PO, $q + ['page' => '2', 'seen' => $seen]);
        self::assertSame(['1', 1, 100], [$root($again, 'data-page'), self::nodes($again, '//div[@data-again]'), count(self::rows($again))], 'from the top');
        self::assertStringContainsString('Showing 100 of 204.', $again->text());
        self::assertArrayHasKey($ids[150], self::rows($again));
        self::assertNotSame($seen, $root($again, 'data-seen'));
        // A page left open over this release sends none: as before. Nonsense is another list.
        self::assertCount(100, self::rows($web->get(self::PO, $q + ['page' => '2'])));
        self::assertSame('1', $root($web->get(self::PO, $q + ['page' => '2', 'seen' => 'x']), 'data-page'));
    }

    /** Every pack a product has at the supplier is on its row, so a tick for one of them is known to be right still when another one is shown (RF10). */
    public function testARowNamesEveryPackTheSupplierHasOfIt(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        $b = (int) $s['si']['b']['id'];
        $case = (int) $this->reorderSupplierItem($s['buyer'], $s1, $s['b'], 50, '38.00', ['supplier_code' => 'ELX-B50'])['id'];
        $web = $this->signIn($this->uiUser('buyer'));
        $packs = fn (array $q): array => array_map(static fn (\DOMElement $r): array => [$r->getAttribute('data-si'), $r->getAttribute('data-packs')],
            self::rows($web->get(self::PO, $q + ['supplier' => (string) $s1, 'by' => ''])));
        self::assertSame([$s['b'] => [(string) $b, "{$b}:10 {$case}:50"]], $packs(['q' => 'cola']));
        self::assertSame([$s['b'] => [(string) $case, "{$b}:10 {$case}:50"]], $packs(['q' => 'ELX-B50']), 'the case by its code: the other one is named too');
        self::assertSame([$s['d'] => ['', '']], $packs(['q' => 'mint']), 'none on file');
        self::$db->exec('UPDATE supplier_item SET is_active = 0 WHERE id = ?', [$case]);
        self::assertSame([$s['b'] => [(string) $b, "{$b}:10"]], $packs(['q' => 'cola']));
    }

    // ---- an invoice (RF10) --------------------------------------------------------------------------------------------------------------

    public function testAnInvoicesListSuggestsNothingAndTakesThePriceOnFile(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        $n = $this->brandItem('Elux Legend Apple', 'Elux');
        $si = $this->reorderSupplierItem($s['buyer'], $s1, $n, 24, null, ['supplier_code' => 'ELX-N']);
        (new SupplierItems(self::$db))->recordPrice($s['buyer'], (int) $si['id'], '45.0000', self::ukDay('-5 days'), null);
        $this->came($s1, [[$n, '46.0000', 24]], 2); // a newer price than the one on file
        $this->refreshLines();
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $r = $web->get(self::PI, ['supplier' => (string) $s1, 'by' => (string) $s1, 'need' => '1']);
        $rows = self::rows($r);
        self::assertSame([$n, $s['a'], $s['b']], array_keys($rows), 'by brand, then name');
        self::assertSame(['', '45.00', '', '0', false], [self::amount($rows[$n]), $rows[$n]->getAttribute('data-price'), $rows[$n]->getAttribute('data-unit'),
            $rows[$n]->getAttribute('data-suggested'), $rows[$n]->hasAttribute('data-hand')]);
        self::assertSame(['Product', 'Their code', 'In stock', 'On the way', 'Quantity on the invoice', 'Last price'], array_map(self::squeeze(...),
            iterator_to_array((new \DOMXPath($r->dom()))->query('//thead//th'))));
        self::assertStringContainsString('£46.00 from delivery ', self::squeeze($rows[$n]));
        self::assertStringContainsString(Words::say('FETCH', 'on_line', '£45.00'), self::squeeze($rows[$n]));
        self::assertStringNotContainsString('price on file', self::squeeze($rows[$s['b']]));
        self::assertStringNotContainsString('Figures worked out', $r->text());
        self::assertStringContainsString(Words::FETCH['choose_i'], $web->get(self::PI)->text());
        self::assertSame('', self::amount(self::rows($web->get(self::PI, ['supplier' => (string) $s1, 'by' => '']))[$s['c']]), 'another supplier\'s product: no amount either');
    }

    // ---- lines from the list, with a whole save (RF11) ----------------------------------------------------------------------------------

    public function testALineFromTheListKeepsItsSuggestionAndIsSavedOnlyInThePackShown(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        [$a, $b] = [(int) $s['si']['a']['id'], (int) $s['si']['b']['id']];
        $web = $this->signIn($this->uiUser('buyer'));
        $post = fn (array $new, string $action = 'save'): UiResponse => $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $s1, 'action' => $action, DocGrid::FIELD => json_encode($new)]
            + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
        $r = $post([['si' => $a, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 120], ['si' => $b, 'q' => '1', 'p' => '8.00', 'f' => 10, 's' => 0], ['sku' => $s['d'], 'q' => '7', 'p' => '1.10']]);
        self::assertSame(303, $r->status, $r->describe());
        $id = self::num('SELECT MAX(id) FROM document');
        self::assertSame([['4', '120'], ['1', null], ['7', null]], array_map(static fn (array $l): array => [(string) $l['packs'], $l['suggested_units'] === null ? null : (string) $l['suggested_units']],
            self::$db->all('SELECT packs, suggested_units FROM po_line WHERE document_id = ? ORDER BY line_no', [$id])));
        // The pack changed since the list was read: nothing saved, the line kept and named.
        $n = self::num('SELECT COUNT(*) FROM document');
        $z = (int) $this->reorderSupplierItem($s['buyer'], $s1, $this->brandItem('Elux Legend Kiwi', 'Elux'), 24, '45.00')['id']; // on no order yet: its pack may change
        $this->repack($s['buyer'], $z, 30);
        $r = $post([['si' => $b, 'q' => '1', 'p' => '8.00', 'f' => 10, 's' => 30], ['si' => $z, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 120]]);
        self::assertSame(409, $r->status, $r->describe());
        self::assertSame($n, self::num('SELECT COUNT(*) FROM document'));
        self::assertSame(1, self::nodes($r, '//tr[@data-kg-new][@data-si="' . $z . '"][@data-kg-fetched="24"][@data-kg-suggested="120"][contains(@class, "kg-bad")]'));
        self::assertStringContainsString(Words::BUY_ERROR['pack_changed'], $r->text());
        self::assertSame(1, self::nodes($r, '//form[@id="po-form"][@data-kg-packs]'), 'the page reads its list again by itself');
        self::assertStringContainsString('take its line out, then add it again', Words::BUY_ERROR['pack_changed']);
        $this->setting('po.draft_look', '"form"');
        self::assertSame(1, self::nodes($post([['si' => $z, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 120]]), '//form[@id="po-form"][@data-kg-packs]'), 'the old look too');
        $this->setting('po.draft_look', '"paper"');
        self::assertSame(303, $post([['si' => $z, 'q' => '4', 'p' => '45.00']])->status, 'a line of the product box as before');
        // Never more lines than the page can open again: 28 fields and 4 a line, under 1000.
        $many = static fn (int $k, array $more = ['f' => 10, 's' => 0]): array => array_fill(0, $k, ['si' => $b, 'q' => '1', 'p' => '8.00'] + $more);
        $n = self::num('SELECT COUNT(*) FROM document');
        $r = $post($many(243));
        self::assertSame([422, $n], [$r->status, self::num('SELECT COUNT(*) FROM document')], $r->describe());
        self::assertStringContainsString(Words::BUY_ERROR['no_room'], $r->text());
        self::assertSame(0, self::nodes($r, '//form[@data-kg-packs]'), 'only when a pack changed');
        self::assertSame(303, $post($many(242))->status);
        self::assertSame(303, $post($many(243, []))->status, 'typed lines as before');
        // Not the page's own shape: refused, never read half.
        foreach ([['f' => 0], ['f' => '24x'], ['f' => 24, 's' => -1], ['f' => 24, 's' => 2_000_000_001]] as $bad) {
            self::assertSame(400, $post([['si' => $b, 'q' => '1', 'p' => '8.00'] + $bad])->status, json_encode($bad) ?: '');
        }
    }

    public function testAnInvoicesLineFromTheListTheSame(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        [$a, $b] = [(int) $s['si']['a']['id'], (int) $s['si']['b']['id']];
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $post = fn (array $new): UiResponse => $web->post('/ui/purchasing/invoices', ['supplier_id' => (string) $s1, 'action' => 'save', DocGrid::FIELD => json_encode($new)]
            + $web->get('/ui/purchasing/invoices/new')->form('/ui/purchasing/invoices', true));
        self::assertSame(303, $post([['si' => $a, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 0]])->status);
        $r = $post([['si' => $a, 'q' => '', 'p' => '45.00', 'f' => 24, 's' => 0]]);
        self::assertSame(422, $r->status, 'ticked without a quantity: the page asks for it, as always');
        $this->repack($s['buyer'], $a, 30);
        $n = self::num('SELECT COUNT(*) FROM document');
        $r = $post([['si' => $a, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 0]]);
        self::assertSame([409, $n], [$r->status, self::num('SELECT COUNT(*) FROM document')], $r->describe());
        self::assertStringContainsString(Words::INVOICE_ERROR['pack_changed'], $r->text());
        self::assertSame(1, self::nodes($r, '//form[@id="pi-form"][@data-kg-packs]'));
        self::assertStringContainsString('take its line out, then add it again', Words::INVOICE_ERROR['pack_changed']);
        self::assertSame(1, self::nodes($r, '//tr[@data-kg-new][@data-si="' . $a . '"][@data-kg-fetched="24"][contains(@class, "kg-bad")]'));
        $many = static fn (int $k, array $more = ['f' => 10, 's' => 0]): array => array_fill(0, $k, ['si' => $b, 'q' => '1', 'p' => '8.00'] + $more);
        $r = $post($many(476));
        self::assertSame([422, $n], [$r->status, self::num('SELECT COUNT(*) FROM document')], $r->describe()); // 48 + 2 a line, under 1000
        self::assertStringContainsString(Words::INVOICE_ERROR['no_room'], $r->text());
        self::assertSame(303, $post($many(476, []))->status, 'typed lines as before');
    }

    // ---- one line by itself, on a draft with live saving (RF12) -------------------------------------------------------------------------

    public function testALineAddedByItselfIsOnlyWhatTheListShowed(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        [$a, $b] = [(int) $s['si']['a']['id'], (int) $s['si']['b']['id']];
        $this->setting('live.mode', '"on"');
        $this->setting('po.draft_look', '"paper"');
        $d = $this->pos()->createDraft($s['buyer'], $s1, []);
        $this->pos()->saveDraft($s['buyer'], $d->id, $d->version, [], [['sku_id' => $s['b'], 'units_per_pack' => 3, 'packs' => 2, 'pack_price' => '2.00']]);
        $web = $this->signIn($this->uiUser('buyer'));
        $k = static fn (): string => bin2hex(random_bytes(8));
        $send = fn (array $f): UiResponse => $web->post("/ui/purchasing/orders/{$d->id}/live/line", $f + ['op' => 'add', 'k' => $k(), 'csrf' => $this->token($web), 'tab' => '0123456789abcdef']);
        $lines = fn (): array => self::$db->all('SELECT dl.sku_id, pl.packs, pl.units_per_pack, pl.pack_price, pl.suggested_units FROM po_line pl JOIN document_line dl '
            . 'ON dl.document_id = pl.document_id AND dl.line_no = pl.line_no WHERE pl.document_id = ? ORDER BY pl.line_no', [$d->id]);
        $fetch = ['si' => (string) $a, 'packs' => '4', 'price' => '45.00', 'fetch' => '1', 'supplier' => (string) $s1, 'upp' => '24', 'suggested' => '120'];
        $before = $lines();
        $refused = function (array $f, int $status, string $words) use ($send, $lines, $before): void {
            $now = $lines();
            $r = $send($f);
            self::assertSame($status, $r->status, $r->describe());
            self::assertStringContainsString($words, $r->text());
            self::assertSame($now, $lines(), 'nothing added');
            self::assertSame(0, self::nodes($r, '//*[@data-live-choice]'), 'no question: never added to a line that is there');
        };
        // The supplier or the pack is not the one shown; the product is on a line already, in any pack.
        $refused(['supplier' => (string) $s2] + $fetch, 409, Words::say('BUY_ERROR', 'supplier_changed', 'Elux Wholesale'));
        $refused(['upp' => '12'] + $fetch, 409, Words::FETCH['pack_changed']);
        $refused(['si' => (string) $b, 'upp' => '10', 'price' => '8.00'] + $fetch, 409, Words::say('BUY_ERROR', 'already_on_draft', 1, 2));
        // As shown: added, with the units suggested; sent again with its key: the same line, once.
        $key = $k();
        $r = $send(['k' => $key] + $fetch);
        self::assertSame(200, $r->status, $r->describe());
        self::assertSame([['sku_id' => $s['a'], 'packs' => 4, 'units_per_pack' => 24, 'pack_price' => '45.0000', 'suggested_units' => 120]],
            array_map(static fn (array $l): array => ['sku_id' => (int) $l['sku_id'], 'packs' => (int) $l['packs'], 'units_per_pack' => (int) $l['units_per_pack'],
                'pack_price' => (string) $l['pack_price'], 'suggested_units' => $l['suggested_units'] === null ? null : (int) $l['suggested_units']], array_slice($lines(), 1)));
        self::assertSame(200, $send(['k' => $key] + $fetch)->status);
        self::assertCount(2, $lines());
        $refused($fetch, 409, Words::say('BUY_ERROR', 'already_on_draft', 2, 4)); // another tab's: never 8 packs
        // The product box as before: the same product again adds to its line.
        self::assertSame(200, $send(['si' => (string) $a, 'packs' => '1', 'price' => '45.00', 'more' => '1'])->status);
        self::assertSame(5, (int) $lines()[1]['packs']);
        // Refused as a line: the words are about this product, never a line's number, a line to take out, or "nothing was saved" (the others were).
        $z = (int) $this->reorderSupplierItem($s['buyer'], $s1, $new = $this->brandItem('Elux Legend Kiwi', 'Elux'), 24, '45.00')['id'];
        $said = function (array $f) use ($send, $fetch, $z): string {
            $r = $send($f + ['si' => (string) $z] + $fetch);
            self::assertContains($r->status, [409, 422], $r->describe());
            return self::squeeze((new \DOMXPath($r->dom()))->query('//div[@data-live-part="conflict"]/p')->item(0));
        };
        self::$db->exec('UPDATE supplier_item SET is_active = 0 WHERE id = ?', [$z]);
        self::assertSame(Words::FETCH['no_supply'], $said([]));
        self::assertStringContainsString('Remove the line', $said(['fetch' => '']), 'the product box: as before');
        self::$db->exec('UPDATE supplier_item SET is_active = 1 WHERE id = ?', [$z]);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$s['a'], $new]);
        self::assertSame(Words::FETCH['joined'], $said([]));
        self::$db->exec('UPDATE sku SET merged_into_sku_id = NULL WHERE id = ?', [$new]);
        self::assertSame('Not added: ' . sprintf(Words::LINE_FIELD['pack_price'], Html::money(intdiv(PoMath::MAX_PACK_PRICE_E4, 10_000))), $said(['price' => '9999999999']));
        foreach (['no_supply', 'joined'] as $w) {
            self::assertDoesNotMatchRegularExpression('/line \d|%s|the line|nothing was saved/i', Words::FETCH[$w]);
        }
        // Not the page's shape.
        foreach ([['supplier' => ''], ['upp' => '0'], ['suggested' => '1.5'], ['charge' => '5.00']] as $bad) {
            self::assertSame(400, $send($bad + $fetch)->status, json_encode($bad) ?: '');
        }
        // The page holds no more: 28 fields and 4 a line (6 for the one without a pack on file).
        $full = [['sku_id' => $s['b'], 'units_per_pack' => 3, 'packs' => 2, 'pack_price' => '2.00'], ...array_fill(0, 240, ['supplier_item_id' => $b, 'packs' => 1])];
        $this->pos()->saveDraft($s['buyer'], $d->id, self::num('SELECT version FROM document WHERE id = ?', [$d->id]), [], $full); // 28 + 6 + 240 * 4 = 994
        self::assertSame(200, $send($fetch)->status, 'the last one that fits: 998'); // 998 < 1000
        self::$db->exec('DELETE FROM item_reorder WHERE sku_id = ?', [$s['e']]);
        $refused(['si' => '', 'sku' => (string) $s['e'], 'upp' => '1', 'price' => '1.00'] + $fetch, 422, Words::FETCH['no_room']);
    }
}
