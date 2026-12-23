<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondChoices;
use CW\Bond\BondService;
use CW\Caller;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1308 (docs/decisions.md SC1-SC13; the owner, 23 Dec 2026: "when i scan the code ... it load the product then staff just have to enter in the qunity
 * taken"): what a scan on New take-out is answered (GET /ui/bond/choices/scan: a place's label, a product's barcode or CW number), and the bar on the
 * form, as served through the real /ui kernel. NOTHING here runs app.js: the script (the queue, the cursor, Units, the lists, the note) is driven key by key by
 * tools/bond/js/scan.js, a required step after a change of its two blocks (docs/dev.md). What a take-out posts, its guards and its rights are the other Bond
 * tests' and did not change.
 */
final class BondScanTest extends KernelUiTestCase
{
    private const SCAN = '/ui/bond/choices/scan';
    private BondService $svc;
    private int $bondId = 0;
    private int $blue = 0;
    private int $ice = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
    }

    private static function sys(): Caller
    {
        return Caller::system('bond_test');
    }

    private static function place(string $code): int
    {
        return (int) (self::$db->value('SELECT id FROM bond_place WHERE code = ?', [$code]) ?? self::fail("no place {$code}"));
    }

    private static function cwNo(int $sku): string
    {
        return sprintf('CW-%06d', $sku);
    }

    /** Bay A: A1 split into A1-1 .. A1-3, A2, A3. Blue on A1-1 only (3,600; 1,777 stay here), Ice on A2 (100) and A3 (20), Cola with it on A3 (7). */
    private function makeBond(): void
    {
        $this->bondId = $this->svc->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $this->svc->addBay(self::sys(), 'A', 3, 0, 'the first bay');
        $this->svc->splitLevel(self::sys(), self::place('A1'), 3, 'three flavours');
        $this->blue = $this->allowed('Blue Razz Gummy Bear 5mg', 5377);
        $this->ice = $this->allowed('Banana Ice 20mg', 500);
        $this->putIn($this->blue, 'A1-1', 3600);
        $this->putIn($this->ice, 'A2', 100);
        $this->putIn($this->ice, 'A3', 20);
    }

    private function allowed(string $name, int $here): int
    {
        $sku = $this->item('strict', $here, $name);
        $this->svc->admit(self::sys(), $sku);
        return $sku;
    }

    private function putIn(int $sku, string $code, int $qty): void
    {
        $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $sku, 'place_id' => self::place($code), 'qty' => $qty]]);
    }

    private static function barcode(string $code, int $sku, int $usable = 1): void
    {
        self::$db->exec("INSERT INTO sku_barcode (barcode, sku_id, is_usable, source) VALUES (?, ?, ?, 'test')", [$code, $sku, $usable]);
    }

    private static function flat(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** @return array{0: list<array{0: string, 1: ?string, 2: ?string}>, 1: string} each row: what its product box posts, its place, its units; and the sentence */
    private static function read(UiResponse $r): array
    {
        self::assertSame(200, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        $xp = new \DOMXPath($r->dom());
        self::assertSame(1, $xp->query('//*[@data-bond-fragment]')->length, 'the fragment the script takes');
        $rows = [];
        foreach ($xp->query('//*[@data-bond-fragment]/ul[@data-bond-choices]/li') ?: [] as $li) {
            self::assertInstanceOf(\DOMElement::class, $li);
            $rows[] = [$li->getAttribute('data-value'), $li->hasAttribute('data-one') ? $li->getAttribute('data-one') : null, $li->hasAttribute('data-units') ? $li->getAttribute('data-units') : null];
        }
        return [$rows, self::flat((string) $xp->evaluate('string(//*[@data-bond-says])'))];
    }

    private static function says(string $why, string ...$args): array
    {
        return [[], Words::say('BOND_SCAN', $why, ...$args)];
    }

    public function testAPlacesLabelBringsItsProductItsPlaceAndWhatIsThere(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $scan = static fn (string $q): array => self::read($web->get(self::SCAN, ['q' => $q]));
        $blue = [[[self::cwNo($this->blue) . ' Blue Razz Gummy Bear 5mg', 'A1-1', '3600']], ''];
        foreach (['A1-1', 'a1-1', '  A1-1 ', 'A1 - 1', 'a 1-1', 'A1-1 a1-1'] as $q) {
            self::assertSame($blue, $scan($q), json_encode($q) . ': case and spaces forgiven');
        }
        // Read as the form reads a place (BW53): its own name may follow its code; never from the front of a longer code, never padded
        $this->svc->renamePlace(self::sys(), self::place('A2'), 'Top shelf', 'its name');
        $ice = [[[self::cwNo($this->ice) . ' Banana Ice 20mg', 'A2 Top shelf', '100']], ''];
        self::assertSame([$ice, $ice], [$scan('A2'), $scan('a2  top SHELF')], 'the box posts the code and the place\'s own name');
        foreach (['A1-11', 'A1-01', 'A1-1-1', 'A12', 'A1-1 Top shelf', 'A1-1A2', 'A 1 1', 'B1', 'nonsense', '0', 'CW-0', '<b>x</b>'] as $q) {
            self::assertSame(self::says('unknown', $q), $scan($q), json_encode($q) . ' is no place and no product');
        }
        self::assertStringNotContainsString('<b>', $web->get(self::SCAN, ['q' => '<b>x</b>'])->body, 'what was scanned is text');
        self::assertSame([[], Words::BOND_SCAN['nothing']], $scan('   '));
        // No figure of the warehouse here (1,777 left here), no money
        $r = $web->get(self::SCAN, ['q' => 'A1-1']);
        self::assertDoesNotMatchRegularExpression('/1,?777|5,?377|£/u', $r->body);
    }

    public function testAPlaceNothingCanBeTakenFromSaysWhyInOneSentence(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $scan = static fn (string $q): array => self::read($web->get(self::SCAN, ['q' => $q]));
        self::assertSame(self::says('empty', 'A1-2'), $scan('a1-2'));
        self::assertSame(self::says('split', 'A1', 'A1-1'), $scan('A1'), 'a level with lines: the line\'s label');
        $this->svc->setPlaceActive(self::sys(), self::place('A1-3'), false, 'not used');
        self::assertSame(self::says('off', 'A1-3'), $scan('A1-3'));
        $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'));
        self::assertSame(self::says('counting', 'A2'), $scan('A2'), 'nothing leaves a place being counted');
        // its product: it is on A3 too, so the places are asked; the only place of Blue being counted: said, nothing filled
        self::barcode('5056168833443', $this->blue);
        $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A1-1'));
        self::assertSame(self::says('counting', 'A1-1'), $scan('5056168833443'));
    }

    public function testAPlaceWithSeveralProductsOffersOnlyThose(): void
    {
        $this->makeBond();
        $cola = $this->allowed('Cola Ice 20mg', 50);
        $this->putIn($cola, 'A3', 7);
        $web = $this->signIn($this->uiUser('stock_controller'));
        $both = [[self::cwNo($this->ice) . ' Banana Ice 20mg', 'A3', '20'], [self::cwNo($cola) . ' Cola Ice 20mg', 'A3', '7']];
        self::assertSame([$both, ''], self::read($web->get(self::SCAN, ['q' => 'A3'])));
        // The choice itself is the products' own list (BE1), kept to that place: its units there, the place filled in with the product, the search inside it
        $list = static fn (array $q): UiResponse => $web->get('/ui/bond/choices/products', ['kind' => 'take_out', 'place' => 'A3'] + $q);
        self::assertSame([$both, ''], self::read($list([])));
        self::assertSame(['20 there', '7 there'], array_map(self::flat(...), array_map(static fn (\DOMNode $n): string => (string) $n->textContent,
            iterator_to_array((new \DOMXPath($list([])->dom()))->query('//li/span[contains(@class, "bp-right")]') ?: []))), 'what is on that place, not all the bond holds');
        self::assertSame([[$both[1]], ''], self::read($list(['q' => 'cola'])));
        self::assertSame([[], Words::BOND['pick_no_held']], self::read($list(['q' => 'blue'])), 'held, but not on that place');
        foreach (['x', 'A1-01', 'a3'] as $bad) {
            self::assertSame(404, $web->get('/ui/bond/choices/products', ['kind' => 'take_out', 'place' => $bad])->status, "{$bad}: the script names a place by its code");
        }
        self::assertSame(404, $web->get('/ui/bond/choices/products', ['kind' => 'put_in', 'place' => 'A3'])->status, 'only for what leaves a place');
    }

    public function testAProductsBarcodeOrCwNumberWorksToo(): void
    {
        $this->makeBond();
        self::barcode('5056168833443', $this->blue);
        self::barcode('5056168811111', $this->ice);
        self::barcode('5056168822222', $this->blue, 0);
        $web = $this->signIn($this->uiUser('stock_controller'));
        $scan = static fn (string $q): array => self::read($web->get(self::SCAN, ['q' => $q]));
        $no = self::cwNo($this->blue);
        foreach (['5056168833443', '05056168833443', $no, strtolower($no), '#' . $this->blue, substr($no, 3)] as $q) {
            self::assertSame([[[$no . ' Blue Razz Gummy Bear 5mg', 'A1-1', '3600']], ''], $scan($q), "{$q}: on one place, both filled in");
        }
        self::assertSame([[[self::cwNo($this->ice) . ' Banana Ice 20mg', null, '120']], ''], $scan('5056168811111'), 'on two places: the product, the place is asked');
        self::assertSame(self::says('unknown', '5056168822222'), $scan('5056168822222'), 'a barcode found on two items names none');
        self::assertSame(self::says('unknown', 'blue razz'), $scan('blue razz'), 'a scan names one thing exactly: words are the dropdown\'s');
        $none = $this->allowed('Cola Ice 20mg', 50);
        self::barcode('5056168800073', $none);
        self::assertSame(self::says('none_held', '5056168800073'), $scan('5056168800073'));
        // An item that was never in the bond: what was scanned is said again, never its name (a bond keeper sees the bond's items only)
        $other = $this->item('strict', 50, 'Never In The Bond 10mg');
        self::barcode('5056168877771', $other);
        foreach (['5056168877771', self::cwNo($other), '#' . $other] as $q) {
            $r = $web->get(self::SCAN, ['q' => $q]);
            self::assertSame(self::says('none_held', $q), self::read($r), $q);
            self::assertStringNotContainsString('Never In The Bond', $r->body);
        }
        // A number that is one item's barcode and another's CW number: the barcode, as the form's box reads it
        self::barcode(substr(self::cwNo($none), 3), $this->blue);
        self::assertSame($no . ' Blue Razz Gummy Bear 5mg', $scan(substr(self::cwNo($none), 3))[0][0][0] ?? null);
    }

    /** The outside review, 4 (BE29): "00001236", a barcode nobody has, named CW-001236 and its product went on the line. */
    public function testANumberOfEightFiguresIsABarcodeNeverACwNumber(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $scan = static fn (string $q): array => self::read($web->get(self::SCAN, ['q' => $q]));
        $list = static function (string $q, string $kind = 'take_out') use ($web): array {
            $r = $web->get('/ui/bond/choices/' . ($kind === 'admit' ? 'admit' : 'products'), ['kind' => $kind, 'q' => $q]);
            self::assertSame(200, $r->status, $r->describe());
            $xp = new \DOMXPath($r->dom());
            return [$xp->query('//li')->length, $xp->query('//li[@data-exact]')->length];
        };
        $no = $this->blue;
        foreach (['%08d', '%09d', '%010d'] as $as) {
            $q = sprintf($as, $no);
            self::assertSame(self::says('unknown', $q), $scan($q), "{$q}: a barcode nobody has");
            foreach (['put_in', 'take_out', 'move', 'count', 'admit'] as $kind) {
                self::assertSame([0, 0], $list($q, $kind), "{$q} in the list of {$kind}: not even a row");
            }
            foreach (['/ui/bond', '/ui/bond/by-item', '/ui/bond/put-ins', '/ui/bond/items'] as $path) {
                self::assertSame(0, (new \DOMXPath($web->get($path, ['q' => $q])->dom()))->query('//main//table/tbody/tr')->length, "{$path}, {$q}");
            }
        }
        // seven figures are no CW label either: a scan names nothing, a list may show it, never as named exactly
        $seven = sprintf('%07d', $no);
        self::assertSame(self::says('unknown', $seven), $scan($seven));
        self::assertSame([1, 0], $list($seven));
        self::assertSame(0, $list((string) $no)[1], 'a short number is a row of a search, not exact, as before');
        // the six figures of a CW label, and a number with its mark: that item, as before
        foreach ([sprintf('%06d', $no), '#' . $no, 'CW-' . $no, 'cw' . sprintf('%06d', $no), self::cwNo($no)] as $q) {
            self::assertSame([[[self::cwNo($no) . ' Blue Razz Gummy Bear 5mg', 'A1-1', '3600']], ''], $scan($q), $q);
            self::assertSame(1, $list($q)[1], "{$q}: named exactly");
        }
        // and a barcode of eight figures is its own item's
        self::barcode(sprintf('%08d', $no), $this->ice);
        self::assertSame(self::cwNo($this->ice) . ' Banana Ice 20mg', $scan(sprintf('%08d', $no))[0][0][0] ?? null);
        self::assertSame([1, 1], $list(sprintf('%08d', $no)));
    }

    public function testTheAnswerIsOneReadForWhoRecordsInTheBond(): void
    {
        $this->makeBond();
        self::barcode('5056168833443', $this->blue);
        $c = new BondChoices(self::$db);
        $asked = static fn (): int => (int) self::$db->one("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
        foreach (['A1-1', 'A2', 'A1', '5056168833443', self::cwNo($this->ice), 'B7', 'nonsense', ''] as $q) {
            $before = $asked();
            $c->scan($this->bondId, $q);
            self::assertLessThanOrEqual(1, $asked() - $before, json_encode($q) . ': one statement at most');
        }
        // Its right is the record's (bond.record), not the look's (bond.view): today both belong to the same jobs, so the route itself is read
        $access = [];
        foreach ($this->kernel()->router()->routes() as $route) {
            $access["{$route->method} {$route->pattern}"] = $route->access;
        }
        self::assertSame(['bond.record', 'bond.record'], [$access['GET ' . self::SCAN] ?? null, $access['POST /ui/bond/take-outs'] ?? null]);
        foreach (['stock_controller' => 200, 'buyer' => 403, 'viewer' => 403] as $job => $status) {
            self::assertSame($status, $this->signIn($this->uiUser($job))->get(self::SCAN, ['q' => 'A1-1'])->status, $job);
        }
        $web = $this->signIn($this->uiUser('stock_controller'));
        $rows = static fn (): array => [(int) self::$db->value('SELECT COUNT(*) FROM audit_log'), (int) self::$db->value('SELECT COUNT(*) FROM bond_doc'), (int) self::$db->value('SELECT SUM(qty) FROM bond_stock')];
        $before = $rows();
        $web->get(self::SCAN, ['q' => 'A1-1']);
        self::assertSame($before, $rows(), 'read only');
        self::assertContains($web->post(self::SCAN, ['csrf' => $this->token($web), 'q' => 'A1-1'])->status, [404, 405], 'never sent');
    }

    public function testTheBarStandsOnNewTakeOutOnly(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $xp = static fn (UiResponse $r): \DOMXPath => new \DOMXPath($r->dom());
        $bar = '//section[contains(@class, "doc-lines-box")]/div[@data-bond-scan]';
        foreach (['/ui/bond/put-ins/new', '/ui/bond/moves/new'] as $path) {
            self::assertSame(0, $xp($web->get($path))->query('//*[@data-bond-scan]')->length, $path);
        }
        $names = static fn (UiResponse $r): array => array_map(static fn (\DOMNode $n): string => $n instanceof \DOMElement ? $n->getAttribute('name') : '?',
            iterator_to_array($xp($r)->query('//form[@data-bond-form]//*[@name]') ?: []));
        foreach ([[], ['release' => '1']] as $q) {
            $new = $web->get('/ui/bond/take-outs/new', $q);
            self::assertSame(200, $new->status, $new->describe());
            $x = $xp($new);
            self::assertSame(1, $x->query($bar . '[@hidden]')->length, 'not drawn without the script');
            self::assertSame(1, $x->query($bar . '/following-sibling::form[@data-bond-form="take_out"]')->length, 'above the lines, outside the form: nothing of it is sent');
            self::assertSame(1, $x->query($bar . '[@data-start][@data-url="' . self::SCAN . '"]')->length, 'an empty form: the cursor starts in it');
            self::assertSame(1, $x->query($bar . '//label[@for="bond-scan"]')->length);
            $box = $x->query($bar . '//input[@id="bond-scan"][@type="text"]')->item(0);
            self::assertInstanceOf(\DOMElement::class, $box);
            self::assertFalse($box->hasAttribute('name'));
            self::assertSame(1, $x->query($bar . '//p[@role="status"][@id="bond-scan-said"]')->length, 'a units box without its units points to the sentence');
            foreach ($x->query($bar)->item(0)->attributes ?? [] as $a) {
                self::assertTrue(in_array($a->nodeName, ['hidden', 'data-bond-scan', 'data-start'], true) || trim((string) $a->nodeValue) !== '', $a->nodeName);
            }
            self::assertSame('item_1', (string) $x->evaluate('string(//input[@autofocus]/@name)'), 'without the script the cursor is where it was');
            self::assertSame(['csrf', 'form_key', 'rows', ...($q === [] ? [] : ['release']), 'item_1', 'place_1', 'qty_1', 'item_2', 'place_2', 'qty_2', 'item_3', 'place_3', 'qty_3', 'action', 'note'],
                $names($new), 'what is posted did not change');
        }
        // Started from Bond stock, or refused: the bar is there, the cursor stays where the server put it
        $box = $web->get('/ui/bond/take-outs/new', ['sku' => (string) $this->ice, 'place' => 'A3']);
        self::assertSame([1, 0], [$xp($box)->query($bar)->length, $xp($box)->query($bar . '[@data-start]')->length]);
        $bad = $web->post('/ui/bond/take-outs', ['csrf' => $this->token($web), 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_1' => self::cwNo($this->ice), 'place_1' => 'A3', 'qty_1' => '21']);
        self::assertSame(409, $bad->status, $bad->describe());
        self::assertSame([1, 0, 'qty_1'], [$xp($bad)->query($bar)->length, $xp($bad)->query($bar . '[@data-start]')->length, (string) $xp($bad)->evaluate('string(//input[@autofocus]/@name)')]);
    }
}
