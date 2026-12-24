<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\Clock;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Files\FileStore;
use CW\Files\LocalFileStorage;
use CW\Invoices\SupplierInvoices;
use CW\Output\PdfWriter;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Receiving\GoodsReceipts;
use CW\Reorder\Explain;
use CW\Reorder\ReorderLater;
use CW\Reorder\ReorderList;
use CW\Suppliers\SupplierItems;
use CW\Tests\Integration\Reorder\ReorderFixtures;
use CW\Tests\Support\HookStatement;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\TestDb;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * Reorder's screens of CW-1303 (docs/decisions.md RF3-RF8) through the real kernel: who a product was last bought from and what is on its way; since when it
 * is out; "Supplier has none" with its refusals; the totals of the whole list; what starts ticked and what cannot be ordered; the filters, the page, the
 * ticks and the amounts kept; what "Buy for" comes to.
 */
final class ReorderFiveScreensTest extends KernelUiTestCase
{
    use ReorderFixtures;

    private string $dir = '';

    protected function tearDown(): void
    {
        HookStatement::$hook = null;
        $this->cleanReorderFixtures();
        if ($this->dir !== '') {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
        parent::tearDown();
    }

    private function store(): FileStore
    {
        if ($this->dir === '') {
            $this->dir = sys_get_temp_dir() . '/cw_rf_' . bin2hex(random_bytes(5));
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

    /** A day as a row says it: "19 Dec", with its year when that is not this one. */
    private static function short(string $modify): string
    {
        $d = self::ukDay($modify);
        return Explain::date($d, substr($d, 0, 4) !== substr(self::ukDay('now'), 0, 4));
    }

    private static function squeeze(?\DOMNode $n): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $n?->textContent));
    }

    /** A product's row on the list, or null. */
    private static function row(UiResponse $page, int $sku): ?\DOMElement
    {
        $tr = (new \DOMXPath($page->dom()))->query('//table[contains(@class, "reorder-list")]/tbody/tr[th/a[@href="/ui/purchasing/reorder/items/' . $sku . '"]]')->item(0);
        return $tr instanceof \DOMElement ? $tr : null;
    }

    /** @return list<int> the products of the page's rows, in order */
    private static function skus(UiResponse $page): array
    {
        $out = [];
        foreach ((new \DOMXPath($page->dom()))->query('//table[contains(@class, "reorder-list")]/tbody/tr/th/a[contains(@class, "o-name")]') ?: [] as $a) {
            $out[] = $a instanceof \DOMElement ? (int) substr((string) strrchr($a->getAttribute('href'), '/'), 1) : 0;
        }
        return $out;
    }

    private static function box(UiResponse $page, int $sku): \DOMElement
    {
        $b = (new \DOMXPath($page->dom()))->query('//input[@name="pick_' . $sku . '"]')->item(0);
        \assert($b instanceof \DOMElement);
        return $b;
    }

    /** @return list<string> the products that start ticked */
    private static function ticked(UiResponse $page): array
    {
        return array_values(array_filter(array_keys($page->form('/ui/purchasing/reorder/draft')), static fn (string $k): bool => str_starts_with($k, 'pick_')));
    }

    /** The value of a row's "Supplier has none" button for $days days. */
    private static function button(UiResponse $page, int $sku, int $days): string
    {
        $all = array_map(static fn (\DOMNode $a): string => (string) $a->nodeValue, iterator_to_array((new \DOMXPath($page->dom()))->query('//button[@name="later"]/@value') ?: []));
        $v = array_values(preg_grep('/^' . $sku . ':[0-9]+:' . $days . ':/', $all) ?: []); // the days by their place: a supplier's number may be 7 too
        self::assertCount(1, $v, "the button of {$sku} for {$days} days");
        return $v[0];
    }

    /** The value of a row's "Show it again now" or "Take this note off". */
    private static function again(UiResponse $page, int $sku): string
    {
        $tr = self::row($page, $sku);
        return $tr === null ? '' : (string) (new \DOMXPath($tr->ownerDocument ?? new \DOMDocument()))->evaluate('string(.//button[@name="again"]/@value)', $tr);
    }

    private function pos(): PurchaseOrders
    {
        return new PurchaseOrders(self::$db, new Documents(self::$db, DocumentHandlers::all(self::$db)));
    }

    /** @return array<int, array{0: int, 1: int, 2: ?int}> product => packs, units a pack, units suggested, on every draft Reorder made */
    private static function ordered(): array
    {
        $out = [];
        foreach (self::$db->all("SELECT dl.sku_id, pl.packs, pl.units_per_pack, pl.suggested_units FROM purchase_order po JOIN po_line pl ON pl.document_id = po.document_id JOIN document_line dl "
            . "ON dl.document_id = pl.document_id AND dl.line_no = pl.line_no WHERE po.source = 'reorder' ORDER BY dl.sku_id, pl.document_id") as $l) {
            $out[(int) $l['sku_id']] = [(int) $l['packs'], (int) $l['units_per_pack'], $l['suggested_units'] === null ? null : (int) $l['suggested_units']];
        }
        return $out;
    }

    private function press(KernelBrowser $web, UiResponse $page, array $over, array $form = []): UiResponse
    {
        return $web->post('/ui/purchasing/reorder/later', $over + $form + $page->form('/ui/purchasing/reorder/draft'));
    }

    // ---- last bought (RF3) --------------------------------------------------------------------------------------------------------------

    public function testLastBoughtInTheRowOnTheProductsPageInTheDownloadAndUnderTheSupplierFilter(): void
    {
        $s = $this->listScenario(); // C: Mary's, packs of 6 at £12; B: Elux's, packs of 10
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        self::$db->exec('UPDATE supplier_item_price SET effective_on = ? WHERE supplier_item_id = ?', [self::ukDay('-20 days'), $s['si']['a']['id']]); // typed long before
        self::$db->exec('UPDATE supplier_item SET last_price_on = ? WHERE id = ?', [self::ukDay('-20 days'), $s['si']['a']['id']]);
        $this->came($s2, [[$s['b'], '9.5000', 10], [$s['a'], '1.9000', 1]], 3);
        $this->came($s1, [[$s['a'], '46.0000', 24]], 2);
        // B's price of Mary since then is another one, typed: who and when, and apart what it costs there now.
        (new SupplierItems(self::$db))->create($s['buyer'], $s2, $s['b'], ['units_per_pack' => '10'], ['pack_price' => '9.0000', 'effective_on' => self::ukDay('-1 day')]);
        $this->refreshLines();
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder');
        self::assertSame(200, $page->status, $page->describe());
        self::assertStringContainsString('Last bought ' . self::short('-2 days') . ' from Elux Wholesale at £46.00 a pack of 24', self::squeeze(self::row($page, $s['a'])));
        $b = self::squeeze(self::row($page, $s['b']));
        self::assertStringContainsString('Last bought ' . self::short('-3 days') . ' from Mary Distribution Price now £9.00 a pack of 10 (typed ', $b);
        self::assertStringNotContainsString('Last bought', self::squeeze(self::row($page, $s['c'])), 'nothing when no delivery is known');
        self::assertStringContainsString('Elux Wholesale', $b, 'its main supplier is still said, and gets the order');
        // The same on the product's page.
        $item = $web->get('/ui/purchasing/reorder/items/' . $s['b'])->text();
        self::assertStringContainsString(self::short('-3 days') . ' from Mary Distribution. Price now £9.00 a pack of 10 (typed ', $item);
        // The download: at the end, the price only when it is that delivery's own.
        $rows = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), explode("\r\n", trim($web->get('/ui/purchasing/reorder.csv')->body, "\u{FEFF}\r\n")));
        self::assertSame(['why', 'last_bought_on', 'last_bought_from', 'last_bought_price', 'last_bought_units_per_pack', 'out_since'], array_slice($rows[0], 29));
        $by = array_column(array_map(static fn (array $r): array => [$r[1], array_slice($r, 30)], array_slice($rows, 1)), 1, 0);
        self::assertSame([[self::ukDay('-2 days'), 'Elux Wholesale', '46.0000', '24', ''], [self::ukDay('-3 days'), 'Mary Distribution', '', '10', ''], ['', '', '', '', '']],
            [$by['Elux Legend Blue Razz'], $by['Elux Legend Cola'], $by['Lost Mary BM600 Grape']]);
        // On the website's stock the same (the rows shown are asked, not the whole list).
        self::assertStringContainsString('Last bought ' . self::short('-2 days') . ' from Elux Wholesale at £46.00 a pack of 24',
            self::squeeze(self::row($web->get('/ui/purchasing/reorder', ['stock' => 'site', 'show' => 'all']), $s['a'])));
        self::assertStringContainsString(self::ukDay('-2 days') . '","Elux Wholesale",46.0000,24', $web->get('/ui/purchasing/reorder.csv', ['stock' => 'site', 'show' => 'all'])->body);
        // With Mary chosen: its main products, and how many more were last bought there.
        $mary = $web->get('/ui/purchasing/reorder', ['supplier' => (string) $s2]);
        self::assertSame([$s['c']], self::skus($mary));
        self::assertStringContainsString(Words::say('REORDER_ROW', 'more_from_one', 'Mary Distribution'), $mary->text());
        self::assertContains('/ui/purchasing/orders/new?supplier=' . $s2 . '&fetch=1', $mary->hrefs(), 'the order with Fetch items open (RF10)');
        self::assertStringNotContainsString('last bought from', $web->get('/ui/purchasing/reorder', ['supplier' => (string) $s1])->text(), 'none: nothing said');
        self::assertStringNotContainsString('last bought from', $page->text());
    }

    // ---- on the way, out (RF4) ----------------------------------------------------------------------------------------------------------

    public function testOnTheWayIsAFlagAndTheRowStartsUnticked(): void
    {
        $s = $this->listScenario();
        $before = [$s['a'], $s['c'], $s['b'], $s['d']];
        $web = $this->signIn($this->uiUser('buyer'));
        $amount = $web->get('/ui/purchasing/reorder')->form('/ui/purchasing/reorder/draft')['packs_' . $s['c']];
        // 21 packs of C, more than the 20 suggested, on a final invoice of an order that was cancelled since: the list does not count them.
        $i = $this->sent($s['buyer'], (int) $s['s2']['id'], (int) $s['si']['c']['id'], 21);
        self::$db->exec("UPDATE reorder_line SET stock_position = stock_position WHERE sku_id = ?", [$s['c']]); // the stored line is not worked out again: as it was
        foreach ([[], ['stock' => 'site', 'show' => 'all'], ['show' => 'all']] as $q) {
            $page = $web->get('/ui/purchasing/reorder', $q);
            $c = self::squeeze(self::row($page, $s['c']));
            self::assertStringContainsString('On the way: 126 (invoice ' . $i['number'] . ', ' . self::short('-1 day') . '). ', $c, json_encode($q) ?: '');
            self::assertContains('/ui/purchasing/invoices/' . $i['id'], $page->hrefs());
            self::assertNotContains('pick_' . $s['c'], self::ticked($page), 'it starts unticked');
            self::assertTrue(self::box($page, $s['c'])->hasAttribute('data-hand'), 'Tick all leaves it');
            self::assertFalse(self::box($page, $s['c'])->hasAttribute('disabled'), 'a person may tick it');
        }
        $page = $web->get('/ui/purchasing/reorder');
        self::assertStringContainsString(Words::REORDER_ROW['way_covers'], self::squeeze(self::row($page, $s['c'])), '126 is more than the 120 suggested');
        self::assertSame([$before, $amount], [self::skus($page), $page->form('/ui/purchasing/reorder/draft')['packs_' . $s['c']]], 'the order and the amount do not change');
        // Less than suggested: buy more. Who may not open invoices reads no number.
        self::$db->exec('UPDATE invoice_arrival SET units = 60 WHERE sinv_document_id = ?', [$i['id']]);
        self::assertStringContainsString(Words::REORDER_ROW['way_tick'], self::squeeze(self::row($web->get('/ui/purchasing/reorder'), $s['c'])));
        self::assertStringContainsString('60 (invoice ' . $i['number'], $web->get('/ui/purchasing/reorder/items/' . $s['c'])->text());
        self::$db->exec('UPDATE invoice_arrival SET units = 126 WHERE sinv_document_id = ?', [$i['id']]);
        // Ticked by hand it is ordered.
        $form = $page->form('/ui/purchasing/reorder/draft');
        $form = ['pick_' . $s['c'] => '1'] + array_filter($form, static fn (string $k): bool => !str_starts_with($k, 'pick_'), ARRAY_FILTER_USE_KEY);
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertStringStartsWith('/ui/purchasing/orders/', (string) $r->location(), $r->describe());
    }

    public function testOutForSomeDays(): void
    {
        $s = $this->listScenario();
        $put = fn (int $sku, ?array $out) => self::$db->exec("UPDATE reorder_line_detail SET line = JSON_SET(line, '$.out', CAST(? AS JSON)) WHERE sku_id = ?", [json_encode($out), $sku]);
        $put($s['a'], ['since' => self::ukDay('now'), 'open' => false]);
        $put($s['b'], ['since' => self::ukDay('-1 day'), 'open' => false]);
        $put($s['c'], ['since' => self::ukDay('-12 days'), 'open' => false]);
        $put($s['d'], ['since' => self::ukDay('-37 days'), 'open' => true]);
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder');
        foreach ([$s['a'] => 'Sold out today', $s['b'] => 'Out for 1 day', $s['c'] => 'Out for 12 days', $s['d'] => 'Out for 37 days or more'] as $sku => $words) {
            $chips = [];
            foreach (self::row($page, $sku)?->getElementsByTagName('span') ?? [] as $n) {
                if (!str_contains($n->getAttribute('class'), 'chip')) {
                    continue;
                }
                $chips[] = $n->getAttribute('class') . ':' . self::squeeze($n);
            }
            self::assertSame('chip blocked:' . $words, $chips[0] ?? null);
        }
        self::assertStringContainsString(self::ukDay('-12 days'), $web->get('/ui/purchasing/reorder.csv')->body);
    }

    // ---- supplier has none (RF5) --------------------------------------------------------------------------------------------------------

    public function testSupplierHasNoneHidesTheProductAndEverythingComesBackToTheSameList(): void
    {
        $s = $this->listScenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $q = ['q' => 'elux', 'buy_for' => '14'];
        $page = $web->get('/ui/purchasing/reorder', $q);
        self::assertSame([$s['a'], $s['b'], $s['d']], self::skus($page));
        self::assertSame('', (new \DOMXPath($page->dom()))->evaluate('string(//button[@name="later" and starts-with(@value, "' . $s['d'] . ':")]/@value)'), 'no main supplier: nobody has none');
        $r = $this->press($web, $page, ['later' => self::button($page, $s['a'], 7)]);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame('/ui/purchasing/reorder?notice=later&item=' . $s['a'] . '&q=elux&buy_for=14', $r->location(), 'the same filters');
        $after = $web->follow($r);
        self::assertSame(200, $after->status, $after->describe());
        self::assertStringContainsString('Hidden until ' . self::short('+7 days') . ': Elux Legend Blue Razz (' . sprintf('CW-%06d', $s['a']) . '). It comes back by itself, or at once when a delivery is booked.',
            $after->text());
        self::assertSame([$s['b'], $s['d']], self::skus($after));
        self::assertStringContainsString(Words::REORDER_ROW['away_one'] . ' ' . Words::REORDER_ROW['away_fast_only'], $after->text(), 'never out of sight: a count, and how good a seller');
        self::assertContains('/ui/purchasing/reorder?later=1&q=elux&buy_for=14', $after->hrefs());
        self::assertStringNotContainsString('Blue Razz', $web->get('/ui/purchasing/reorder.csv', $q)->body, 'the download is the list shown');
        // Only the hidden ones: who and when, unticked, and back.
        $only = $web->get('/ui/purchasing/reorder', $q + ['later' => '1']);
        self::assertSame([$s['a']], self::skus($only));
        self::assertStringContainsString('Hidden until ' . self::short('+7 days') . ': Elux Wholesale has none (Buyer 1, ' . self::short('now') . ').', self::squeeze(self::row($only, $s['a'])));
        self::assertSame([], self::ticked($only));
        self::assertStringContainsString('Blue Razz', $web->get('/ui/purchasing/reorder.csv', $q + ['later' => '1'])->body);
        // Every product shows it, marked and unticked; ticked there on purpose it is ordered.
        $all = $web->get('/ui/purchasing/reorder', ['show' => 'all']);
        self::assertStringContainsString('Elux Wholesale has none', self::squeeze(self::row($all, $s['a'])));
        self::assertNotContains('pick_' . $s['a'], self::ticked($all));
        $form = $all->form('/ui/purchasing/reorder/draft');
        self::assertSame((string) $s['a'], $form['hidden_seen']);
        // Low-stock warnings are not about buying: it stays there.
        $low = $web->get('/ui/purchasing/reorder/low-stock');
        self::assertStringContainsString('Blue Razz', $low->text());
        $said = fn (int $sku): string => self::squeeze((new \DOMXPath($low->dom()))->query('//table[contains(@class, "low-stock")]/tbody/tr[th/a[@href="/ui/purchasing/reorder/items/' . $sku . '"]]')->item(0));
        self::assertStringContainsString('Hidden until ' . self::short('+7 days') . ': Elux Wholesale has none (Buyer 1, ' . self::short('now') . ').', $said($s['a']), 'the words there too');
        self::assertStringNotContainsString('has none', $said($s['b']));
        self::assertStringContainsString('Elux Wholesale has none', $web->get('/ui/purchasing/reorder/items/' . $s['a'])->text());
        // The website stock's list leaves it out too.
        $site = $web->get('/ui/purchasing/reorder', ['stock' => 'site']);
        self::assertNotContains($s['a'], self::skus($site));
        self::assertStringContainsString(Words::REORDER_ROW['away_one'], $site->text());
        // A page opened before it was hidden: the line is left out, with the reason.
        $old = $page->form('/ui/purchasing/reorder/draft');
        $r = $web->post('/ui/purchasing/reorder/draft', $old);
        self::assertStringContainsString('&q=elux&buy_for=14', (string) $r->location(), $r->describe());
        self::assertStringContainsString('hidden until ' . self::short('+7 days') . ' by Buyer 1: its supplier has none', $web->follow($r)->text());
        // Shown again.
        $r = $this->press($web, $only, ['again' => self::again($only, $s['a'])]);
        self::assertSame('/ui/purchasing/reorder?notice=again&item=' . $s['a'] . '&q=elux&buy_for=14&later=1', $r->location());
        $done = $web->follow($r);
        self::assertStringContainsString('Back on the list: Elux Legend Blue Razz', $done->text());
        self::assertStringContainsString(Words::REORDER_ROW['away_none'], $done->text());
        self::assertContains($s['a'], self::skus($web->get('/ui/purchasing/reorder')));
    }

    public function testAnotherSupplierHasItAndThePageThatIsBehind(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $this->came($s2, [[$s['b'], '9.5000', 10]], 4);
        $this->refreshLines();
        self::$db->exec('UPDATE reorder_line SET read_at = DATE_ADD(read_at, INTERVAL 45 SECOND)'); // the list was read well after that delivery was booked
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder');
        $stays = $web->follow($this->press($web, $page, ['later' => self::button($page, $s['b'], 3)]));
        self::assertStringContainsString('Elux Legend Cola (' . sprintf('CW-%06d', $s['b']) . ') stays on the list, not ticked: Mary Distribution delivered it on ' . self::short('-4 days')
            . ', so buy it there.', $stays->text());
        self::assertStringContainsString('Elux Wholesale has none until ' . self::short('+3 days') . ' (Buyer 1, ' . self::short('now') . '), but Mary Distribution delivered it on '
            . self::short('-4 days') . ': buy it there.', self::squeeze(self::row($stays, $s['b'])));
        self::assertNotContains('pick_' . $s['b'], self::ticked($stays));
        self::assertStringNotContainsString(Words::REORDER_ROW['away_one'], $stays->text(), 'nothing is out of sight');

        // Delivered after the page was drawn: refused in words, the line as it is now, every tick and amount as they were.
        self::$db->exec('UPDATE reorder_line SET read_at = DATE_SUB(read_at, INTERVAL 3 MINUTE)'); // the page was drawn a while ago
        $page = $web->get('/ui/purchasing/reorder');
        $was = self::button($page, $s['a'], 14);
        $this->came($s1, [[$s['a'], '45.0000', 24]], 0);
        $form = ['packs_' . $s['c'] => '33', 'packs_' . $s['a'] => '7'];
        $sent = array_diff_key($page->form('/ui/purchasing/reorder/draft'), ['pick_' . $s['d'] => 1, 'pick_' . $s['a'] => 1]);
        $r = $web->post('/ui/purchasing/reorder/later', ['later' => $was] + $form + $sent);
        self::assertSame(409, $r->status, $r->describe());
        self::assertStringContainsString(Words::REORDER_ENGINE_ERROR['later_delivered'], $r->text());
        self::assertSame(['33', '7'], [$r->form('/ui/purchasing/reorder/draft')['packs_' . $s['c']], $r->form('/ui/purchasing/reorder/draft')['packs_' . $s['a']] ?? null]);
        self::assertSame(['pick_' . $s['c']], self::ticked($r), 'D was unticked and stays so');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM reorder_later WHERE sku_id = ?', [$s['a']]));
        self::assertSame(108, (int) self::$db->value('SELECT available FROM reorder_line WHERE sku_id = ?', [$s['a']]), 'its line was worked out again: 60 + 48');

        // Another main supplier now; a value nobody drew.
        $page = $web->get('/ui/purchasing/reorder');
        $c = self::button($page, $s['c'], 7);
        foreach ([str_replace(':' . $s2 . ':', ':' . $s1 . ':', $c) => [409, 'later_changed'], str_replace(':7:', ':8:', $c) => [422, 'bad_later'], 'x' => [422, 'bad_later'], '' => [422, 'bad_later']]
            as $value => [$status, $code]) {
            $r = $this->press($web, $page, ['later' => (string) $value]);
            self::assertSame([$status, true], [$r->status, str_contains($r->text(), Words::REORDER_ENGINE_ERROR[$code])], "{$value}: " . $r->describe());
        }
    }

    public function testWhoMayHideAndTheToken(): void
    {
        $s = $this->listScenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder');
        $value = self::button($page, $s['b'], 3);
        $r = $web->post('/ui/purchasing/reorder/later', ['later' => $value, 'csrf' => 'no']);
        self::assertSame(403, $r->status);
        $other = $this->signIn($this->uiUser('reviewer'));
        $look = $other->get('/ui/purchasing/reorder');
        self::assertSame(200, $look->status);
        self::assertSame(0, (new \DOMXPath($look->dom()))->query('//button[@name="later"] | //input[starts-with(@name, "pick_")] | //*[contains(@class, "rl-cannot")]')->length);
        self::assertStringContainsString(Words::REORDER_ROW['fastest'], $look->text());
        self::assertSame(403, $other->post('/ui/purchasing/reorder/later', ['later' => $value, 'csrf' => $this->token($other)])->status);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM reorder_later'));
        self::assertSame(405, $web->get('/ui/purchasing/reorder/later')->status);
    }

    // ---- the whole list's figures, the ticks (RF6, RF7) -----------------------------------------------------------------------------------

    public function testTheFiguresAreOfTheWholeList(): void
    {
        $s = $this->listScenario();
        // 230 products more without a price or a supplier, 1 a day each: 234 to buy on two pages.
        $n = 230;
        for ($i = 0; $i < $n; $i++) {
            $sku = self::makeSku(sprintf('Filler %03d', $i));
            self::$db->exec("INSERT INTO reorder_line (sku_id, listed, need, urgent, below_safety, never_suggested, no_demand, cover_now_e1, value_e4, brand, supplier_id, safety_stock, available, "
                . 'low_stock_level, line_hash, read_at, changed_at, d_e6, lead_days, safety_days, stock_position, min_stock, max_stock, units_per_pack, moq_packs, multiple_packs, round_nearest, '
                . "pack_price_e4, round_to) SELECT ?, 1, 1, IF(? < 100, 1, 0), 0, 0, 0, 0, 0, NULL, NULL, safety_stock, available, NULL, REPEAT('0', 40), read_at, changed_at, 500000, lead_days, safety_days, "
                . '0, NULL, NULL, 1, 1, 1, 0, NULL, 5 FROM reorder_line WHERE sku_id = ?', [$sku, $i, $s['d']]);
            self::$db->exec("INSERT INTO reorder_line_detail (sku_id, line, read_at) SELECT ?, JSON_SET(line, '$.sku_id', ?, '$.name', ?, '$.urgent', CAST(? AS JSON), '$.d_e6', 500000), read_at "
                . 'FROM reorder_line_detail WHERE sku_id = ?', [$sku, $sku, sprintf('Filler %03d', $i), $i < 100 ? 'true' : 'false', $s['d']]);
        }
        $web = $this->signIn($this->uiUser('buyer'));
        foreach (['1' => ['104 products', '96 of 130 on this page'], '2' => [null, '34 of 130 on this page']] as $no => [$urgent, $buy]) {
            $page = $web->get('/ui/purchasing/reorder', ['page' => (string) $no]);
            $xp = new \DOMXPath($page->dom());
            $figs = array_map(self::squeeze(...), iterator_to_array($xp->query('//section[contains(@class, "rp-figs")]/div[position() < 4]') ?: []));
            self::assertSame(['Products to buy234', 'Will run out104the whole list', 'Cost£489.00the whole list231 products without a price are not in it'], $figs, "page {$no}");
            $counts = array_map(self::squeeze(...), iterator_to_array($xp->query('//main//h3/span[contains(@class, "grp-count")]') ?: []));
            self::assertSame(array_values(array_filter([$urgent, $buy])), $counts, "page {$no}");
        }
        // Every press comes back to page 2.
        $page = $web->get('/ui/purchasing/reorder', ['page' => '2', 'show' => 'all', 'stock' => 'cw', 'buy_for' => '']);
        $web2 = $web->get('/ui/purchasing/reorder', ['page' => '2']);
        foreach (['refresh', 'recalculate'] as $what) {
            $form = $web2->form('/ui/purchasing/reorder/' . $what);
            self::assertSame('2', $form['page'], $what);
        }
        self::assertSame(200, $page->status);
        self::assertSame('2', $web2->form('/ui/purchasing/reorder/draft')['page']);
        self::assertLessThanOrEqual(1000, count($web2->form('/ui/purchasing/reorder/draft')) + 200, 'every box ticked too: below PHP\'s 1,000 fields');
        $named = (new \DOMXPath($web2->dom()))->query('//table[contains(@class, "reorder-list")]/tbody/tr[1]//input[@name]');
        self::assertSame(4, $named === false ? 0 : $named->length, 'four fields a row, no more');
    }

    public function testRefreshAndRecalculateKeepTheFilters(): void
    {
        $this->listScenario();
        $web = $this->signIn($this->uiUser('purchasing_manager'));
        $page = $web->get('/ui/purchasing/reorder', ['brand' => 'Elux', 'urgent' => '1', 'buy_for' => '14']);
        foreach (['refresh' => 'refreshed', 'recalculate' => 'recalculated'] as $what => $notice) {
            $r = $web->post('/ui/purchasing/reorder/' . $what, $page->form('/ui/purchasing/reorder/' . $what));
            self::assertSame('/ui/purchasing/reorder?notice=' . $notice . '&brand=Elux&urgent=1&buy_for=14', $r->location(), $r->describe());
        }
    }

    public function testWhatStartsTickedAndWhatCannotBeOrdered(): void
    {
        $s = $this->listScenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder', ['show' => 'all']);
        self::assertSame(['pick_' . $s['a'], 'pick_' . $s['c'], 'pick_' . $s['b']], self::ticked($page), 'D has no main supplier, E is never bought');
        $d = self::box($page, $s['d']);
        self::assertSame([true, 'no-' . $s['d']], [$d->hasAttribute('disabled'), $d->getAttribute('aria-describedby')]);
        $why = (new \DOMXPath($page->dom()))->query('//*[@id="no-' . $s['d'] . '"]')->item(0);
        self::assertSame('Cannot be ordered: no main supplier. Set one', self::squeeze($why));
        self::assertContains('/ui/items/' . $s['d'], $page->hrefs());
        self::assertSame(1, substr_count(mb_strtolower(self::squeeze(self::row($page, $s['d']))), 'no main supplier') - 1, 'said by the supplier line and by the reason, not a third time');
        self::assertStringContainsString('Cannot be ordered: it is never suggested.', self::squeeze(self::row($page, $s['e'])));
        self::assertArrayHasKey('packs_' . $s['d'], $page->form('/ui/purchasing/reorder/draft'), 'its amount is still sent: the page counts its rows');
        self::$db->exec("UPDATE reorder_line_detail SET line = JSON_SET(line, '$.supplier_status', 'pending_approval', '$.flags', JSON_ARRAY('supplier_pending_approval')) WHERE sku_id = ?", [$s['b']]);
        $page = $web->get('/ui/purchasing/reorder');
        self::assertStringContainsString('Cannot be ordered: its main supplier is not approved yet.', self::squeeze(self::row($page, $s['b'])));
        self::assertSame(['pick_' . $s['a'], 'pick_' . $s['c']], self::ticked($page));
        // No price: it is ordered at 0 (CW-1301), unless the setting says otherwise.
        self::$db->exec("UPDATE reorder_line_detail SET line = JSON_SET(line, '$.pack_price', NULL, '$.value_e4', NULL) WHERE sku_id = ?", [$s['c']]);
        self::assertFalse(self::box($web->get('/ui/purchasing/reorder'), $s['c'])->hasAttribute('disabled'));
        self::assertSame(['', '24'], [self::box($web->get('/ui/purchasing/reorder'), $s['c'])->getAttribute('data-price'), self::box($page, $s['a'])->getAttribute('data-upp')]);
        self::assertSame('450000', self::box($page, $s['a'])->getAttribute('data-price'));
        $this->setting('reorder.draft_skip_no_price', 'true');
        self::assertStringContainsString('Cannot be ordered: no price yet at its main supplier.', self::squeeze(self::row($web->get('/ui/purchasing/reorder'), $s['c'])));
    }

    public function testARefusalKeepsTheTicksAndTheAmounts(): void
    {
        $s = $this->listScenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder', ['brand' => 'elux']);
        $form = array_filter($page->form('/ui/purchasing/reorder/draft'), static fn (string $k): bool => !str_starts_with($k, 'pick_'), ARRAY_FILTER_USE_KEY);
        $form['packs_' . $s['a']] = '9';
        // "Nothing was ordered": nothing is ticked, and nothing is ticked again (the lead's hand test).
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        self::assertSame(422, $r->status, $r->describe());
        self::assertSame([], self::ticked($r));
        self::assertSame('9', $r->form('/ui/purchasing/reorder/draft')['packs_' . $s['a']]);
        self::assertSame([$s['a'], $s['b'], $s['d']], self::skus($r), 'the same list');
        // A bad amount: refused; the ticks as they were, and what was typed.
        $r = $web->post('/ui/purchasing/reorder/draft', ['pick_' . $s['b'] => '1', 'packs_' . $s['b'] => '2.5'] + $form);
        self::assertSame([422, ['pick_' . $s['b']], '2.5'], [$r->status, self::ticked($r), $r->form('/ui/purchasing/reorder/draft')['packs_' . $s['b']]]);
        // Another main supplier and pack since: the row is not filled in again, and says so; a row that was not on the page starts unticked.
        $two = $web->post('/ui/purchasing/reorder/draft', ['pick_' . $s['b'] => '1', 'packs_' . $s['b'] => 'x', 'upp_' . $s['b'] => '20', 'brand' => ''] + $form);
        self::assertSame(422, $two->status);
        self::assertSame([[], '3'], [self::ticked($two), $two->form('/ui/purchasing/reorder/draft')['packs_' . $s['b']]]);
        self::assertStringContainsString(Words::REORDER_ROW['kept_changed'], self::squeeze(self::row($two, $s['b'])));
        self::assertStringNotContainsString(Words::REORDER_ROW['kept_changed'], self::squeeze(self::row($two, $s['c'])));
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM purchase_order WHERE source = 'reorder'"));
    }

    /**
     * The final Codex review, findings 12 and 13's neighbour: after a refusal a row that needs a person only NOW (hidden, on a draft, on the way since the
     * page was drawn) comes back unticked with its note, so what somebody hid is not ordered with the next press; a row that needed one already and was
     * ticked by hand stays ticked.
     */
    public function testARowThatNeedsAPersonOnlySinceThePageWasDrawnComesBackUnticked(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        $f = $this->brandItem('Elux Legend Kiwi', 'Elux');
        $this->reorderSupplierItem($s['buyer'], $s1, $f, 10, '4.00', ['is_preferred' => '1']);
        self::$db->exec("INSERT INTO item_reorder (sku_id, min_stock, updated_actor) VALUES (?, 20, 'system:test')", [$f]);
        $this->refreshLines();
        $web = $this->signIn($this->uiUser('buyer'));
        $post = fn (array $over, array $form): UiResponse => $web->post('/ui/purchasing/reorder/draft', $over + $form);
        $list = '/ui/purchasing/reorder/draft';
        $page = $web->get('/ui/purchasing/reorder', ['show' => 'all']);
        $form = $page->form($list);
        self::assertSame([], array_diff(['pick_' . $s['a'], 'pick_' . $s['b'], 'pick_' . $s['c'], 'pick_' . $f], self::ticked($page)));
        // Meanwhile: somebody hides A, C goes on a draft, B is sent by its supplier.
        (new ReorderLater(self::$db))->hide($this->staffUser('buyer'), $s['a'], $s1, 7, Clock::db(Clock::now()));
        $d = $this->pos()->createDraft($s['buyer'], (int) $s['s2']['id'], []);
        $this->pos()->saveDraft($s['buyer'], $d->id, $d->version, [], [['supplier_item_id' => (int) $s['si']['c']['id'], 'packs' => 1]]);
        $this->sent($s['buyer'], $s1, (int) $s['si']['b']['id'], 1);
        $this->refreshLines();
        // The press is refused for an amount left empty somewhere else.
        $r = $post(['packs_' . $f => ''], $form);
        self::assertSame(422, $r->status, $r->describe());
        self::assertSame(['pick_' . $f], self::ticked($r), 'nobody ticked the others as they are now');
        self::assertStringContainsString('Elux Wholesale has none', self::squeeze(self::row($r, $s['a'])));
        self::assertStringContainsString('On the way: 10', self::squeeze(self::row($r, $s['b'])));
        self::assertTrue(self::box($r, $s['c'])->hasAttribute('data-hand'));
        // Corrected and sent: only what is ticked, never what somebody hid.
        $r = $post(['packs_' . $f => '2'], $r->form($list));
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame([$f => [2, 10, 20]], self::ordered());
        // Drawn with them hidden, on a draft and on the way, and ticked by hand on purpose: the ticks stay through a refusal, and those are ordered.
        $page = $web->get('/ui/purchasing/reorder', ['show' => 'all']);
        self::assertSame([], self::ticked($page));
        $hand = ['pick_' . $s['a'] => '1', 'pick_' . $s['b'] => '1', 'pick_' . $s['c'] => '1', 'packs_' . $s['a'] => '5', 'packs_' . $s['b'] => '4'];
        $r = $post(['packs_' . $s['c'] => 'x'] + $hand, $form = $page->form($list));
        self::assertSame([422, ['pick_' . $s['a'], 'pick_' . $s['b'], 'pick_' . $s['c']]], [$r->status, self::sorted(self::ticked($r))]);
        self::assertLessThanOrEqual(4, count(preg_grep('/_' . $s['a'] . '$/D', array_keys($r->form($list))) ?: []), 'four fields a row at most');
        // C hidden since as well: it said "on a draft" when it was ticked, not that its supplier has none.
        (new ReorderLater(self::$db))->hide($this->staffUser('buyer'), $s['c'], (int) $s['s2']['id'], 7, Clock::db(Clock::now()));
        $r2 = $post(['packs_' . $s['c'] => 'x'], $r->form($list));
        self::assertSame(['pick_' . $s['a'], 'pick_' . $s['b']], self::sorted(self::ticked($r2)));
        $r = $post(['packs_' . $s['c'] => '1'], $r2->form($list));
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame([$s['a'] => [5, 24], $s['b'] => [4, 10], $f => [2, 10]], array_map(static fn (array $l): array => array_slice($l, 0, 2), self::ordered()));
        // A page that does not say which rows needed a person: they come back for the person to tick.
        self::assertSame([], self::ticked($post(['packs_' . $s['c'] => 'x'] + $hand, array_diff_key($form, ['hand_seen' => 1]))));
    }

    /** @param list<string> $names @return list<string> */
    private static function sorted(array $names): array
    {
        sort($names, SORT_NATURAL);
        return $names;
    }

    /** Finding 3: another person changes a pack while the drafts are being made: the whole press is refused in the words for that, everything typed kept. */
    public function testAPackChangedWhileTheDraftsAreMadeRefusesThePress(): void
    {
        $s = $this->listScenario();
        $a = (int) $s['si']['a']['id'];
        $web = $this->watched('buyer');
        $page = $web->get('/ui/purchasing/reorder');
        $form = ['packs_' . $s['b'] => '7', 'packs_' . $s['a'] => '9'] + array_diff_key($page->form('/ui/purchasing/reorder/draft'), ['pick_' . $s['c'] => 1]);
        $n = (int) self::$db->value('SELECT COUNT(*) FROM document');
        $other = TestDb::connect();
        $done = false;
        HookStatement::$hook = static function (string $sql) use (&$done, $other, $a): void {
            if (!$done && str_starts_with($sql, 'INSERT INTO purchase_order ')) { // checked already, not saved yet
                $done = true;
                $other->exec('UPDATE supplier_item SET units_per_pack = 30 WHERE id = ?', [$a]);
            }
        };
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        HookStatement::$hook = null;
        self::assertTrue($done);
        self::assertSame([409, $n, []], [$r->status, (int) self::$db->value('SELECT COUNT(*) FROM document'), self::ordered()], $r->describe());
        self::assertStringContainsString('No draft order was made: ' . sprintf('CW-%06d', $s['a']) . ': its main supply changed after the list was shown (now ' . $s['s1']['code'] . ', packs of 30): '
            . 'look at the list again.', $r->text());
        // The others as they were left; the one that changed is shown as it is now, to be looked at.
        $now = $r->form('/ui/purchasing/reorder/draft');
        self::assertSame([['pick_' . $s['b']], '7', '30'], [self::ticked($r), $now['packs_' . $s['b']], $now['upp_' . $s['a']]]);
        self::assertStringContainsString(Words::REORDER_ROW['kept_changed'], self::squeeze(self::row($r, $s['a'])));
        self::assertSame(303, $web->post('/ui/purchasing/reorder/draft', ['pick_' . $s['a'] => '1', 'packs_' . $s['a'] => '4'] + $now)->status);
        self::assertSame([$s['a'] => [4, 30], $s['b'] => [7, 10]], array_map(static fn (array $l): array => array_slice($l, 0, 2), self::ordered()));
        self::$db->exec('UPDATE supplier_item SET units_per_pack = 24 WHERE id = ?', [$a]);
    }

    /** The same moment, its supplier item switched off: the same words, naming the product (never "Line 1, supplier_item_id"), and no draft at all. */
    public function testASupplierItemSwitchedOffWhileTheDraftsAreMadeSaysSoInPlainWords(): void
    {
        $s = $this->listScenario();
        $a = (int) $s['si']['a']['id'];
        $web = $this->watched('buyer');
        $form = ['packs_' . $s['b'] => '7', 'packs_' . $s['a'] => '9'] + $web->get('/ui/purchasing/reorder')->form('/ui/purchasing/reorder/draft');
        $n = (int) self::$db->value('SELECT COUNT(*) FROM document');
        $other = TestDb::connect();
        $done = false;
        HookStatement::$hook = static function (string $sql) use (&$done, $other, $a): void {
            if (!$done && str_starts_with($sql, 'INSERT INTO purchase_order ')) { // checked already, not saved yet
                $done = true;
                $other->exec('UPDATE supplier_item SET is_active = 0 WHERE id = ?', [$a]);
            }
        };
        $r = $web->post('/ui/purchasing/reorder/draft', $form);
        HookStatement::$hook = null;
        self::$db->exec('UPDATE supplier_item SET is_active = 1 WHERE id = ?', [$a]);
        self::assertTrue($done);
        self::assertSame([409, $n], [$r->status, (int) self::$db->value('SELECT COUNT(*) FROM document')], $r->describe());
        self::assertStringContainsString('No draft order was made: ' . sprintf('CW-%06d', $s['a']) . ': its main supply changed after the list was shown: look at the list again.', $r->text());
        self::assertStringNotContainsString('supplier_item_id', $r->text());
        self::assertSame('7', $r->form('/ui/purchasing/reorder/draft')['packs_' . $s['b']], 'the other amounts are kept');
    }

    /** Finding 13: the list worked out again while a page is drawn: a row never carries the time of newer figures than the ones it shows. */
    public function testARowsTimeIsTheTimeOfTheFiguresItShows(): void
    {
        $s = $this->listScenario();
        $at = (string) self::$db->value('SELECT read_at FROM reorder_line WHERE sku_id = ?', [$s['a']]);
        $web = $this->watched('buyer');
        $other = TestDb::connect();
        $done = false;
        HookStatement::$hook = static function (string $sql) use (&$done, $other, $s): void {
            if (!$done && str_contains($sql, 'FROM reorder_line_detail')) {
                $done = true;
                $now = Clock::db(Clock::now());
                $other->exec("UPDATE reorder_line_detail SET line = JSON_SET(line, '$.available', 777), read_at = ? WHERE sku_id = ?", [$now, $s['a']]);
                $other->exec('UPDATE reorder_line SET available = 777, read_at = ? WHERE sku_id = ?', [$now, $s['a']]);
            }
        };
        $page = $web->get('/ui/purchasing/reorder');
        HookStatement::$hook = null;
        self::assertTrue($done);
        self::assertStringNotContainsString('777', self::squeeze(self::row($page, $s['a'])), 'the figures of before');
        self::assertStringEndsWith(':' . $at, self::button($page, $s['a'], 7), 'and their time');
        $page = $web->get('/ui/purchasing/reorder');
        self::assertStringContainsString('777', self::squeeze(self::row($page, $s['a'])));
        self::assertStringEndsWith(':' . (string) self::$db->value('SELECT read_at FROM reorder_line WHERE sku_id = ?', [$s['a']]), self::button($page, $s['a'], 7));
        // Bought for some days too; the website stock's list, worked out on the page, has the page's own time.
        self::assertStringEndsWith(':' . (string) self::$db->value('SELECT read_at FROM reorder_line WHERE sku_id = ?', [$s['b']]),
            self::button($web->get('/ui/purchasing/reorder', ['buy_for' => '14']), $s['b'], 7));
        self::assertGreaterThan((string) self::$db->value('SELECT MAX(read_at) FROM reorder_line'), substr(self::button($web->get('/ui/purchasing/reorder', ['stock' => 'site']), $s['c'], 7), -26));
    }

    /** Finding 14: "Show it again now" on a page drawn before the main supplier changed never ends what was said since of the new one. */
    public function testShowItAgainOnAPageThatIsBehind(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $web = $this->signIn($this->uiUser('buyer'));
        (new ReorderLater(self::$db))->hide($s['buyer'], $s['b'], $s1, 7, Clock::db(Clock::now()));
        $only = $web->get('/ui/purchasing/reorder', ['later' => '1']);
        (new SupplierItems(self::$db))->create($s['buyer'], $s2, $s['b'], ['units_per_pack' => '6', 'is_preferred' => '1'], ['pack_price' => '5.00']);
        (new ReorderLater(self::$db))->hide($this->staffUser('purchasing_manager'), $s['b'], $s2, 14, Clock::db(Clock::now()));
        $r = $this->press($web, $only, ['again' => self::again($only, $s['b'])]);
        self::assertSame(409, $r->status, $r->describe());
        self::assertStringContainsString(Words::REORDER_ENGINE_ERROR['again_changed'], $r->text());
        self::assertStringContainsString('Hidden until ' . self::short('+14 days') . ': Mary Distribution has none', self::squeeze(self::row($r, $s['b'])), 'the line as it is now');
        self::assertSame([$s['b']], ReorderLater::hidden((new ReorderLater(self::$db))->now()));
        // From the page of now it is shown again; the same press again is harmless. Nobody's button: refused.
        $done = $this->press($web, $r, ['again' => self::again($r, $s['b'])]);
        self::assertStringContainsString('notice=again', (string) $done->location(), $done->describe());
        self::assertSame([], (new ReorderLater(self::$db))->now());
        self::assertSame(303, $this->press($web, $r, ['again' => self::again($r, $s['b'])])->status);
        foreach ([(string) $s['b'], $s['b'] . ':0', $s['b'] . ':' . $s2 . ':7', 'x'] as $bad) {
            self::assertSame(422, $this->press($web, $r, ['again' => $bad])->status, $bad);
        }
    }

    /** Finding 16: a draft keeps what the page suggested, not what the list would suggest at the press. */
    public function testADraftKeepsWhatThePageSuggested(): void
    {
        $s = $this->listScenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $form = $web->get('/ui/purchasing/reorder')->form('/ui/purchasing/reorder/draft');
        self::assertSame(['5', '3', '20'], [$form['packs_' . $s['a']], $form['packs_' . $s['b']], $form['packs_' . $s['c']]]);
        self::$db->exec("INSERT INTO item_reorder (sku_id, min_stock, updated_actor) VALUES (?, 500, 'system:test')", [$s['b']]); // since the page was drawn
        $r = $web->post('/ui/purchasing/reorder/draft', ['packs_' . $s['a'] => '9'] + $form);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame([$s['a'] => [9, 24, 120], $s['b'] => [3, 10, 30], $s['c'] => [20, 6, 120]], self::ordered());
        // A page that does not say what it suggested, or says it in another shape: as it was worked out at the press.
        $units = (int) (new ReorderList(self::$db, $this->pos()))->lines(ReorderList::filters(['show' => 'all']), [$s['b']])[0]['units'];
        self::assertGreaterThan(30, $units);
        $one = array_filter($form, static fn (string $k): bool => !str_starts_with($k, 'pick_') || $k === 'pick_' . $s['b'], ARRAY_FILTER_USE_KEY);
        foreach ([null, $s['b'] . ':x', $s['b'] . ':9999999999'] as $seen) {
            $fresh = $web->get('/ui/purchasing/reorder')->form('/ui/purchasing/reorder/draft')['form_key'];
            $r = $web->post('/ui/purchasing/reorder/draft', ['form_key' => $fresh] + ($seen === null ? [] : ['suggested_seen' => $seen]) + array_diff_key($one, ['suggested_seen' => 1]));
            self::assertSame(303, $r->status, $r->describe());
            self::assertSame([3, 10, $units], self::ordered()[$s['b']], (string) $seen);
        }
    }

    /** The page a refused press draws has the press's address, which takes no GET: its filter bar goes to the list's own (it answered 405). */
    public function testTheFilterBarWorksAfterARefusedPress(): void
    {
        $this->listScenario();
        $web = $this->signIn($this->uiUser('purchasing_manager'));
        $page = $web->get('/ui/purchasing/reorder', ['brand' => 'elux']);
        $form = array_filter($page->form('/ui/purchasing/reorder/draft'), static fn (string $k): bool => !str_starts_with($k, 'pick_'), ARRAY_FILTER_USE_KEY);
        foreach (['draft' => $web->post('/ui/purchasing/reorder/draft', $form), 'later' => $web->post('/ui/purchasing/reorder/later', ['later' => 'x'] + $form), 'list' => $page] as $what => $r) {
            self::assertSame($what === 'list' ? 200 : 422, $r->status, $r->describe());
            self::assertSame('/ui/purchasing/reorder', (new \DOMXPath($r->dom()))->evaluate('string(//form[contains(@class, "toolbar")]/@action)'), $what);
        }
        self::assertSame(200, $web->get('/ui/purchasing/reorder', ['show' => 'all', 'stock' => 'cw'])->status);
    }

    /** A refused press: a ticked row that is not on the page any more is named, with the amount; an amount nobody typed follows the list (RF7). */
    public function testARefusedPressNamesWhatIsGoneAndKeepsOnlyWhatWasTyped(): void
    {
        $s = $this->listScenario();
        $web = $this->signIn($this->uiUser('buyer'));
        $page = $web->get('/ui/purchasing/reorder');
        $form = $page->form('/ui/purchasing/reorder/draft');
        $was = $form['packs_' . $s['a']];
        self::assertStringContainsString($s['a'] . ':' . $was, $form['suggested_seen']);
        self::assertSame($was, (new \DOMXPath($page->dom()))->evaluate('string(//input[@name="packs_' . $s['a'] . '"]/@data-rl-amount)'), 'the page knows what was suggested');
        self::assertSame(1, (new \DOMXPath($page->dom()))->query('//p[@data-rl-gone][@hidden][. = ""]')->length, 'nothing is gone');
        // Meanwhile: A sells more, and someone hides B.
        self::$db->exec("UPDATE reorder_line_detail SET line = JSON_SET(line, '$.packs', CAST(? AS UNSIGNED)) WHERE sku_id = ?", [(int) $was + 2, $s['a']]);
        (new ReorderLater(self::$db))->hide($this->staffUser('buyer'), $s['b'], (int) $s['s1']['id'], 7, Clock::db(Clock::now()));
        $bad = ['packs_' . $s['c'] => '2.5', 'packs_' . $s['b'] => '12'];
        $r = $web->post('/ui/purchasing/reorder/draft', $bad + $form);
        self::assertSame(422, $r->status, $r->describe());
        $now = $r->form('/ui/purchasing/reorder/draft');
        self::assertSame([(string) ((int) $was + 2), '2.5'], [$now['packs_' . $s['a']], $now['packs_' . $s['c']]], 'nobody typed A\'s; C\'s stays as typed');
        self::assertSame(['pick_' . $s['a'], 'pick_' . $s['c']], self::ticked($r), 'the ticks stay');
        self::assertNotContains($s['b'], self::skus($r));
        $gone = fn (UiResponse $r): string => self::squeeze((new \DOMXPath($r->dom()))->query('//p[@data-rl-gone][not(@hidden)]')->item(0));
        self::assertSame('1 product you ticked is not on this page any more, so it is not ticked: Elux Legend Cola (you had 12).', $gone($r));
        // Typed: kept, also when it is what the list suggested then no more. A page drawn before this release sends no `suggested_seen`: as it was sent.
        $typed = $web->post('/ui/purchasing/reorder/draft', ['packs_' . $s['a'] => '9'] + $bad + $form)->form('/ui/purchasing/reorder/draft');
        self::assertSame('9', $typed['packs_' . $s['a']]);
        $old = $web->post('/ui/purchasing/reorder/draft', $bad + array_diff_key($form, ['suggested_seen' => 1]))->form('/ui/purchasing/reorder/draft');
        self::assertSame($was, $old['packs_' . $s['a']]);
        // An unticked row that is gone is not named; the whole list gone: still said.
        self::assertSame('', $gone($web->post('/ui/purchasing/reorder/draft', $bad + array_diff_key($form, ['pick_' . $s['b'] => 1]))));
        $empty = $web->post('/ui/purchasing/reorder/draft', ['q' => 'nothing like this'] + $bad + $form);
        self::assertSame([], self::skus($empty));
        self::assertStringStartsWith('3 products you ticked are not on this page any more, so they are not ticked: ', $gone($empty));
        self::assertStringContainsString('Lost Mary BM600 Grape (you had 2.5)', $gone($empty));
    }

    /** Without the script: Enter in a box presses the form's first button, which is shut, so nothing is sent; every row button names its own address. */
    public function testWithoutTheScript(): void
    {
        $s = $this->listScenario();
        $page = $this->signIn($this->uiUser('buyer'))->get('/ui/purchasing/reorder');
        $xp = new \DOMXPath($page->dom());
        $first = $xp->query('//form[@action="/ui/purchasing/reorder/draft"]//button[@type="submit" or not(@type)]')->item(0);
        \assert($first instanceof \DOMElement);
        self::assertTrue($first->hasAttribute('disabled') && $first->hasAttribute('hidden') && !$first->hasAttribute('name'));
        self::assertSame($xp->query('//p[@data-rl-ticks]')->length, $xp->query('//p[@data-rl-ticks and @hidden]')->length, 'Tick all needs the script: hidden without it');
        self::assertSame(1, $xp->query('//*[@data-rl-picked and @hidden]')->length);
        foreach ($xp->query('//table[contains(@class, "reorder-list")]//button') ?: [] as $b) {
            self::assertSame('/ui/purchasing/reorder/later', $b instanceof \DOMElement ? $b->getAttribute('formaction') : '');
        }
        self::assertSame(3, $xp->query('//button[@name="later" and starts-with(@value, "' . $s['a'] . ':")]')->length);
        self::assertSame('next', $xp->evaluate('string(//input[@name="packs_' . $s['a'] . '"]/@enterkeyhint)'));
    }

    // ---- "Buy for" (RF8) ----------------------------------------------------------------------------------------------------------------

    public function testBuyForSaysTheDaysOfStock(): void
    {
        $this->listScenario(); // A and C have delivery days of their own, and Mary her own cycle: "about"
        $web = $this->signIn($this->uiUser('buyer'));
        $options = static fn (UiResponse $r): array => array_map(self::squeeze(...), iterator_to_array((new \DOMXPath($r->dom()))->query('//select[@id="tb-buyfor"]/option') ?: []));
        $page = $web->get('/ui/purchasing/reorder', ['buy_for' => '7']);
        self::assertSame([Words::REORDER_BUY_FOR['usual'], '1 week (about 14 days of stock)', '2 weeks (about 21 days of stock)', '4 weeks (about 35 days of stock)'], $options($page));
        self::assertStringContainsString('Bought for 1 week (you chose) plus about 2 days for delivery and 5 spare days: about 14 days of stock', $page->text());
        self::$db->exec('UPDATE supplier SET review_days = NULL');
        self::$db->exec('UPDATE reorder_line SET lead_days = 2, safety_days = 5');
        self::assertSame(['Usual (order every 7 days)', '1 week (14 days of stock)', '2 weeks (21 days of stock)', '4 weeks (35 days of stock)'], $options($web->get('/ui/purchasing/reorder')));
        self::assertStringContainsString('plus 2 days for delivery and 5 spare days: 14 days of stock', $web->get('/ui/purchasing/reorder', ['buy_for' => '7'])->text());
    }

    /** The look-up is worked out at the read, so an old row hides nothing and nothing has to clean it. */
    public function testAHiddenProductWhoseDayHasComeIsBack(): void
    {
        $s = $this->listScenario();
        (new ReorderLater(self::$db, static fn (): \DateTimeImmutable => Clock::now()->modify('-3 days')))->hide($s['buyer'], $s['b'], (int) $s['s1']['id'], 3, Clock::db(Clock::now()->modify('-3 days')));
        $page = $this->signIn($this->uiUser('buyer'))->get('/ui/purchasing/reorder');
        self::assertContains($s['b'], self::skus($page));
        self::assertContains('pick_' . $s['b'], self::ticked($page));
    }
}
