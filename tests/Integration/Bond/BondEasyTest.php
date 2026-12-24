<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondChoices;
use CW\Bond\BondService;
use CW\Caller;
use CW\CwException;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\BondController;
use CW\Ui\Words;

/**
 * CW-1306 (docs/decisions.md BE1-BE19; the owner after his first real use, 23 Dec 2026: "show the drop down list as normal drop down with search bar so
 * easy to search the product with product name and all ... make sure alignment and see how can we make things easier to use"): the Bond pages easier
 * for the daily job, as served through the real /ui kernel. What the dropdowns are answered (products, places, items to allow), the forms they stand
 * in, taking a box from the stock page, several items allowed at once (all of them or none), and the tidy pages. The script itself is driven for real
 * by the change's own end-to-end run; what a record posts, its guards and its locks are the other Bond tests' and did not change.
 */
final class BondEasyTest extends KernelUiTestCase
{
    private BondService $svc;
    private int $bondId = 0;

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

    private static function cwNo(int|string $sku): string
    {
        return sprintf('CW-%06d', (int) $sku);
    }

    /** The bond with bay A: the levels A1 (split into A1-1 .. A1-3), A2 and A3. */
    private function makeBond(): void
    {
        $this->bondId = $this->svc->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $this->svc->addBay(self::sys(), 'A', 3, 0, 'the first bay');
        $this->svc->splitLevel(self::sys(), self::place('A1'), 3, 'three flavours');
    }

    private function allowed(string $name, int $here): int
    {
        $sku = $this->item('strict', $here, $name);
        $this->svc->admit(self::sys(), $sku);
        return $sku;
    }

    private function putIn(int $sku, string $code, int $qty): int
    {
        return $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $sku, 'place_id' => self::place($code), 'qty' => $qty]])['doc_id'];
    }

    private static function xp(UiResponse $r): \DOMXPath
    {
        return new \DOMXPath($r->dom());
    }

    private static function flat(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** @return list<string> the trimmed texts of what $query finds */
    private static function texts(UiResponse $r, string $query): array
    {
        $out = [];
        foreach (self::xp($r)->query($query) ?: [] as $n) {
            $out[] = self::flat((string) $n->textContent);
        }
        return $out;
    }

    /** @return list<array{0: string, 1: string, 2: string}> each choice: its code, its right side, the text it puts in the box */
    private static function rows(UiResponse $r): array
    {
        $xp = self::xp($r);
        $out = [];
        foreach ($xp->query('//*[@data-bond-fragment]/ul[@data-bond-choices]/li') ?: [] as $li) {
            self::assertInstanceOf(\DOMElement::class, $li);
            $out[] = [$li->getAttribute('data-code'), self::flat((string) $xp->evaluate('string(.//span[contains(@class, "bp-right")])', $li)), $li->getAttribute('data-value')];
        }
        return $out;
    }

    private static function says(UiResponse $r): string
    {
        self::assertSame(200, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        return self::flat((string) self::xp($r)->evaluate('string(//*[@data-bond-says])'));
    }

    private function one(UiResponse $r, string $query): \DOMElement
    {
        $n = self::xp($r)->query($query);
        self::assertSame(1, $n === false ? 0 : $n->length, $query);
        $el = $n->item(0);
        self::assertInstanceOf(\DOMElement::class, $el);
        return $el;
    }

    // ---- A: the products -----------------------------------------------------------------------------------------------------------------

    public function testAPutInsProductsAreTheAllowedOnesWithWhatIsHere(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $get = static fn (array $q): UiResponse => $web->get('/ui/bond/choices/products', $q);
        self::assertSame(Words::BOND['pick_none_allowed'], self::says($get(['kind' => 'put_in'])), 'no item allowed yet: says so and where');

        $elux = $this->allowed('Elux Legend Banana Ice 20mg Nic Salt', 403);
        $none = $this->allowed('Aaa Elux Cola 10mg', 0);
        $blue = $this->allowed("Gummy <b>Bear</b> Blue Razz & Co 5mg", 1383);
        $this->item('strict', 50, 'Elux not allowed yet 20mg');
        self::$db->exec("INSERT INTO sku_barcode (barcode, sku_id, source) VALUES ('5056168833443', ?, 'test')", [$elux]);

        // Nothing typed: every allowed item, the ones with stock here first, each with its units here and the text its box posts
        $all = $get(['kind' => 'put_in']);
        self::assertSame('', self::says($all));
        self::assertSame([[self::cwNo($elux), Words::say('BOND', 'n_here', '403'), self::cwNo($elux) . ' Elux Legend Banana Ice 20mg Nic Salt'],
            [self::cwNo($blue), Words::say('BOND', 'n_here', '1,383'), self::cwNo($blue) . ' Gummy <b>Bear</b> Blue Razz & Co 5mg'],
            [self::cwNo($none), Words::say('BOND', 'n_here', '0'), self::cwNo($none) . ' Aaa Elux Cola 10mg']], self::rows($all));
        self::assertStringNotContainsString('<b>', $all->body, 'a name is text');
        self::assertSame(['Elux Legend Banana Ice 20mg Nic Salt', 'Gummy <b>Bear</b> Blue Razz & Co 5mg', 'Aaa Elux Cola 10mg'], self::texts($all, '//li/span[@class="bp-name"]'),
            'the full name, never cut');
        self::assertStringNotContainsString('£', $all->text());

        // Words of the name in any order; a CW number; a barcode as the scanner sends it (with its zeros in front): that one, named exactly
        self::assertSame([self::cwNo($elux)], array_column(self::rows($get(['kind' => 'put_in', 'q' => 'ice banana legend'])), 0));
        foreach (['CW-' . $elux, (string) self::cwNo($elux), '5056168833443', '05056168833443'] as $q) {
            $r = $get(['kind' => 'put_in', 'q' => $q]);
            self::assertSame(self::cwNo($elux), self::rows($r)[0][0] ?? null, $q);
            self::assertSame('1', $this->one($r, '//li[@data-exact]')->getAttribute('data-exact'), "{$q}: named exactly");
            self::assertSame((string) $elux, $this->one($r, '//li[@data-exact]')->getAttribute('data-sku'));
        }
        self::assertSame(0, self::xp($get(['kind' => 'put_in', 'q' => 'elux']))->query('//li[@data-exact]')->length, 'words name nothing exactly');
        $r = $get(['kind' => 'put_in', 'q' => 'not allowed yet']);
        self::assertSame([], self::rows($r));
        self::assertSame(Words::BOND['pick_not_allowed'] . ' ' . Words::BOND['pick_allow_link'], self::says($r), 'nothing found says why and where to allow it (a link for who may: BE24)');

        // A count's products say no figure (a blind count); a kind that does not exist is no list; only who records reads them
        $count = $get(['kind' => 'count']);
        self::assertSame(['', '', ''], array_column(self::rows($count), 1));
        self::assertSame(0, self::xp($count)->query('//li[@data-units]')->length, 'nor in what the script reads');
        self::assertSame(404, $get(['kind' => 'release'])->status);
        self::assertSame(404, $get([])->status);
        foreach (['buyer', 'viewer'] as $job) {
            $other = $this->signIn($this->uiUser($job));
            foreach (['products', 'places', 'admit'] as $what) {
                self::assertSame(403, $other->get('/ui/bond/choices/' . $what, ['kind' => 'put_in', 'side' => 'into'])->status, "{$job} {$what}");
            }
        }
    }

    public function testATakeOutsAndAMovesProductsAreWhatTheBondHolds(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $get = static fn (string $kind, string $q = ''): UiResponse => $web->get('/ui/bond/choices/products', ['kind' => $kind, 'q' => $q]);
        $blue = $this->allowed('Blue Razz Gummy Bear 5mg', 5000);
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $this->allowed('Cola Ice 20mg', 77);
        self::assertSame(Words::BOND['pick_none_held'], self::says($get('take_out')));
        $this->putIn($blue, 'A1-2', 3600);
        $this->putIn($ice, 'A2', 100);
        $this->putIn($ice, 'A3', 20);
        foreach (['take_out', 'move'] as $kind) {
            $r = $get($kind);
            self::assertSame([[self::cwNo($ice), Words::say('BOND', 'n_in_bond', '120'), self::cwNo($ice) . ' Banana Ice 20mg'],
                [self::cwNo($blue), Words::say('BOND', 'n_in_bond', '3,600'), self::cwNo($blue) . ' Blue Razz Gummy Bear 5mg']], self::rows($r), $kind);
            self::assertSame(['', 'A1-2'], array_map(static fn (\DOMNode $li): string => $li instanceof \DOMElement ? $li->getAttribute('data-one') : '?',
                iterator_to_array(self::xp($r)->query('//li') ?: [])), 'the only place that holds it, for the script to fill in');
            self::assertSame(Words::BOND['pick_no_held'], self::says($get($kind, 'cola')), 'allowed, but the bond holds none');
        }
        // A place being counted is not filled in by itself: nothing leaves it meanwhile
        $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A1-2'));
        self::assertSame(0, self::xp($get('take_out', 'blue'))->query('//li[@data-one]')->length);
    }

    public function testAListIsOneStatementOfFiftyRowsAtMostWhateverIsTyped(): void
    {
        $this->makeBond();
        for ($i = 1; $i <= 53; $i++) {
            $this->svc->admit(self::sys(), self::makeSku(sprintf('Elux flavour %03d 20mg', $i)));
        }
        $web = $this->signIn($this->uiUser('stock_controller'));
        $r = $web->get('/ui/bond/choices/products', ['kind' => 'put_in']);
        self::assertCount(50, self::rows($r));
        self::assertSame(Words::say('BOND', 'pick_first', 50), self::says($r), 'and it says there are more');
        self::assertCount(1, self::rows($web->get('/ui/bond/choices/products', ['kind' => 'put_in', 'q' => 'flavour 053'])));
        self::assertCount(50, self::rows($web->get('/ui/bond/choices/admit')));

        $c = new BondChoices(self::$db);
        $asked = static fn (): int => (int) self::$db->one("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
        $sku = (int) self::$db->value('SELECT MIN(active_sku_id) FROM bond_item');
        foreach (['put_in' => fn () => $c->products($this->bondId, 'put_in', 'elux 20mg', true), 'take_out' => fn () => $c->products($this->bondId, 'take_out', 'elux'),
            'move' => fn () => $c->products($this->bondId, 'move'), 'count' => fn () => $c->products($this->bondId, 'count', self::cwNo($sku)), 'allow' => fn () => $c->toAllow('elux flavour'),
            'into' => fn () => $c->placesInto($this->bondId), 'into a1' => fn () => $c->placesInto($this->bondId, 'a1-1'), 'from' => fn () => $c->placesFrom($this->bondId, $sku)] as $what => $list) {
            $before = $asked();
            $list();
            self::assertSame(1, $asked() - $before, "{$what}: one statement");
        }
        $before = $asked();
        $c->figures($this->bondId, array_map('intval', self::$db->column('SELECT active_sku_id FROM bond_item')), true);
        self::assertSame(2 + 1, $asked() - $before, 'the figures of a form\'s lines: two statements (and the one that read the ids)');
    }

    // ---- B: the places -------------------------------------------------------------------------------------------------------------------

    public function testThePlacesSayWhatIsOnThemTheEmptyOnesFirst(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $get = static fn (array $q): UiResponse => $web->get('/ui/bond/choices/places', $q);
        $blue = $this->allowed('Blue Razz Gummy Bear 5mg', 5000);
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $cola = $this->allowed('Cola Ice 20mg', 77);
        $this->putIn($blue, 'A1-2', 3600);
        $this->putIn($blue, 'A3', 10);
        $this->putIn($ice, 'A3', 20);
        $this->svc->renamePlace(self::sys(), self::place('A2'), 'Top shelf', 'its name');

        // Onto: the empty places first, then in shelf order, each with what is on it; the split level is no place to use
        $into = $get(['side' => 'into']);
        self::assertSame(['A1-1', 'A1-3', 'A2', 'A1-2', 'A3'], array_column(self::rows($into), 0));
        self::assertSame(['A1-1', 'A1-3', 'A2 Top shelf', 'A1-2', 'A3'], array_column(self::rows($into), 2), 'what the box posts: the code, then its own name');
        self::assertSame([Words::BOND['place_empty'], Words::BOND['place_empty'], Words::BOND['place_empty'], 'Blue Razz Gummy Bear 5mg, 3,600',
            'Banana Ice 20mg, 20 ' . Words::say('BOND', 'more_items', 1)], self::texts($into, '//li/span[@class="bp-code"]'));
        // A label's code (A1-2) + Enter: named exactly, however it is written; words of its own name find it too
        foreach (['A1-2', 'a1-2'] as $q) {
            self::assertSame('A1-2', $this->one($get(['side' => 'into', 'q' => $q]), '//li[@data-exact]')->getAttribute('data-code'));
        }
        self::assertSame(['A2'], array_column(self::rows($get(['side' => 'into', 'q' => 'shelf'])), 0));
        self::assertSame(Words::BOND['pick_no_place'], self::says($get(['side' => 'into', 'q' => 'Z9'])));
        // A place that can take none now is not offered; its own label scanned says why instead of "nothing found"
        $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A1-1'));
        $this->svc->setPlaceActive(self::sys(), self::place('A1-3'), false, 'not used');
        self::assertSame(['A2', 'A1-2', 'A3'], array_column(self::rows($get(['side' => 'into'])), 0));
        foreach (['A1-1' => 'pick_off_counting', 'A1-3' => 'pick_off_off', 'A1' => 'pick_off_split'] as $code => $why) {
            $li = $this->one($get(['side' => 'into', 'q' => $code]), '//li[@data-exact]');
            self::assertSame(['1', Words::BOND[$why]], [$li->getAttribute('data-off'), self::flat((string) self::xp($get(['side' => 'into', 'q' => $code]))->evaluate('string(//li[@data-exact]//span[contains(@class, "bp-why")])'))], $code);
        }

        // From: only the places that hold the chosen product, each with its units
        self::assertSame([['A1-2', Words::say('BOND', 'n_there', '3,600'), 'A1-2'], ['A3', Words::say('BOND', 'n_there', '10'), 'A3']], self::rows($get(['side' => 'from', 'item' => (string) $blue])));
        self::assertSame([['A3', Words::say('BOND', 'n_there', '20'), 'A3']], self::rows($get(['side' => 'from', 'item' => (string) $ice])));
        self::assertSame('20', $this->one($get(['side' => 'from', 'item' => (string) $ice]), '//li')->getAttribute('data-units'));
        self::assertSame(Words::BOND['pick_none_from'], self::says($get(['side' => 'from', 'item' => (string) $cola])));
        self::assertSame(Words::BOND['pick_no_from'], self::says($get(['side' => 'from', 'item' => (string) $ice, 'q' => 'A1-2'])));
        foreach (['', '0', 'x', '-1'] as $bad) {
            self::assertSame(Words::BOND['pick_item_first'], self::says($get(['side' => 'from', 'item' => $bad])), "item {$bad}");
        }
        self::assertSame(404, $get(['side' => 'up'])->status);
    }

    // ---- A, C: the form ------------------------------------------------------------------------------------------------------------------

    public function testTheFormStartsShortAndComesBackWithEverythingTyped(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $blue = $this->allowed('Blue Razz Gummy Bear 5mg', 5000);
        $long = 'Elux Legend ' . str_repeat('Very Long Flavour Name ', 9) . '20mg';
        $ice = $this->allowed($long, 403);
        $this->putIn($blue, 'A1-2', 3600);

        foreach (['put-ins' => ['put_in', 'into'], 'take-outs' => ['take_out', 'from'], 'moves' => ['move', 'from']] as $path => [$kind, $side]) {
            $form = $web->get("/ui/bond/{$path}/new");
            self::assertSame(200, $form->status, $form->describe());
            self::assertSame('3', $form->form("/ui/bond/{$path}")['rows'] ?? null, 'three lines: the script adds one when the last is used');
            self::assertSame($kind, $this->one($form, '//form[@data-bond-form]')->getAttribute('data-bond-form'));
            self::assertSame('64', $this->one($form, '//form[@data-bond-form]')->getAttribute('data-max'), 'the server\'s top number of lines');
            $first = $this->one($form, '//input[@name="item_1"]');
            self::assertSame(['product', '/ui/bond/choices/products?kind=' . $kind, 'bond-items'], [$first->getAttribute('data-bond-pick'), $first->getAttribute('data-url'), $first->getAttribute('list')],
                'the text box works without the script too');
            self::assertTrue($first->hasAttribute('autofocus'), 'the cursor starts at the product');
            $place = $this->one($form, '//input[@name="' . ($kind === 'move' ? 'from' : 'place') . '_1"]');
            self::assertSame([$side, '/ui/bond/choices/places?side=' . $side], [$place->getAttribute('data-bond-pick'), $place->getAttribute('data-url')]);
            if ($kind === 'move') {
                self::assertSame('into', $this->one($form, '//input[@name="to_1"]')->getAttribute('data-bond-pick'));
            }
            // The reason is asked only when the server needs one; the note alone otherwise
            self::assertSame(0, self::xp($form)->query('//input[@name="reason"]')->length, "{$path}: no reason yet");
            self::assertSame(1, self::xp($form)->query('//input[@name="note"]')->length);
            // Every word the script says is on the page, none empty
            $words = $this->one($form, '//div[@data-bond-words]');
            self::assertGreaterThan(15, $words->attributes->length);
            foreach ($words->attributes as $a) {
                self::assertTrue($a->nodeName === 'hidden' || trim((string) $a->nodeValue) !== '' || $a->nodeName === 'data-bond-words', $a->nodeName);
            }
        }

        // A refused put-in comes back with every line, the long name whole, the refused line marked, its figure and the cursor in its units
        $text = self::cwNo($ice) . ' ' . $long;
        $sent = ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '4', 'note' => 'from the van', 'item_1' => self::cwNo($blue), 'place_1' => 'a2', 'qty_1' => '10',
            'item_2' => mb_substr($text, 0, 160), 'place_2' => 'A3', 'qty_2' => '404'];
        $r = $web->post('/ui/bond/put-ins', $sent);
        self::assertSame(409, $r->status, $r->describe());
        $f = $r->form('/ui/bond/put-ins');
        self::assertSame(['4', 'from the van', self::cwNo($blue) . ' Blue Razz Gummy Bear 5mg', 'a2', '10', $text, 'A3', '404'],
            [$f['rows'] ?? null, $f['note'] ?? null, $f['item_1'] ?? null, $f['place_1'] ?? null, $f['qty_1'] ?? null, $f['item_2'] ?? null, $f['place_2'] ?? null, $f['qty_2'] ?? null]);
        self::assertSame([Words::say('BOND', 'of_here', '1,400'), Words::say('BOND', 'of_here', '403'), '', ''], self::texts($r, '//span[@data-bond-of]'), 'of 1,400 here, of 403 here');
        self::assertSame('item_2', (string) self::xp($r)->evaluate('string(//tr[contains(@class, "bond-bad")]//input/@name)'), 'the refused line is marked');
        self::assertSame('qty_2', (string) self::xp($r)->evaluate('string(//input[@autofocus]/@name)'));

        // A second put-in of an item on a level: the server asks for the reason, the box comes with the refusal, the cursor in it
        $again = ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_1' => self::cwNo($blue), 'place_1' => 'A1-2', 'qty_1' => '5'];
        $asks = $web->post('/ui/bond/put-ins', $again);
        self::assertSame('reason_required', $asks->errorCode(), $asks->describe());
        self::assertTrue($this->one($asks, '//input[@name="reason"]')->hasAttribute('autofocus'));
        $f = $asks->form('/ui/bond/put-ins');
        $ok = $web->post('/ui/bond/put-ins', ['csrf' => $t, 'reason' => 'the second pallet'] + $f);
        self::assertSame(303, $ok->status, $ok->describe());
        self::assertSame(3605, (int) self::$db->value('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ?', [self::place('A1-2'), $blue]));
        // a barcode with a scanner's zeros in front names the item in a box typed without the script
        self::$db->exec("INSERT INTO sku_barcode (barcode, sku_id, source) VALUES ('5056168833443', ?, 'test')", [$blue]);
        $scan = $web->post('/ui/bond/take-outs', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_1' => '05056168833443', 'place_1' => 'A1-2', 'qty_1' => '5']);
        self::assertSame(303, $scan->status, $scan->describe());
    }

    // ---- D: taking a box -----------------------------------------------------------------------------------------------------------------

    public function testTakingABoxStartsFromTheStockPageAndGoesOnToTheNext(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $blue = $this->allowed('Blue Razz Gummy Bear 5mg', 5000);
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $this->putIn($blue, 'A1-2', 3600);
        $this->putIn($ice, 'A2', 100);
        $this->putIn($ice, 'A3', 20);

        // Take-outs: "+ New take-out" first in the head, then Print and Export
        $head = '//main//header[contains(@class, "page-head")]';
        $list = $web->get('/ui/bond/take-outs');
        self::assertSame([Words::NEW['bond_take_outs']], self::texts($list, $head . '//a[contains(@class, "primary")][@href="/ui/bond/take-outs/new"]'));
        self::assertSame(1, self::xp($list)->query($head . '//a[contains(@class, "primary")]/following::div[contains(@class, "doc-actions")][ancestor::header]')->length, 'before the file buttons');

        // Every row of Bond stock leads to a take-out of it, from its place
        $links = static fn (UiResponse $r): array => array_values(array_filter($r->hrefs(), static fn (string $h): bool => str_starts_with($h, '/ui/bond/take-outs/new?')));
        self::assertSame(['/ui/bond/take-outs/new?sku=' . $blue . '&place=A1-2', '/ui/bond/take-outs/new?sku=' . $ice . '&place=A2', '/ui/bond/take-outs/new?sku=' . $ice . '&place=A3'],
            $links($web->get('/ui/bond')));
        self::assertEqualsCanonicalizing(['/ui/bond/take-outs/new?sku=' . $blue, '/ui/bond/take-outs/new?sku=' . $ice], $links($web->get('/ui/bond/by-item')));
        $box = static fn (array $q): UiResponse => $web->get('/ui/bond/take-outs/new', $q);
        $line = static function (UiResponse $r): array {
            $f = $r->form('/ui/bond/take-outs');
            return [$f['item_1'] ?? null, $f['place_1'] ?? null, $f['qty_1'] ?? null, self::texts($r, '//span[@data-bond-of]')[0] ?? null,
                (string) self::xp($r)->evaluate('string(//input[@autofocus]/@name)')];
        };
        self::assertSame([self::cwNo($ice) . ' Banana Ice 20mg', 'A3', '', Words::say('BOND', 'of_there', '20'), 'qty_1'], $line($box(['sku' => (string) $ice, 'place' => 'A3'])),
            'the product and the place filled in, "of 20 there", the cursor in Units');
        self::assertSame([self::cwNo($blue) . ' Blue Razz Gummy Bear 5mg', 'A1-2', '', Words::say('BOND', 'of_there', '3,600'), 'qty_1'], $line($box(['sku' => (string) $blue])), 'one place only: filled in');
        self::assertSame([self::cwNo($ice) . ' Banana Ice 20mg', '', '', '', 'place_1'], $line($box(['sku' => (string) $ice])), 'two places: asked');
        self::assertSame([self::cwNo($ice) . ' Banana Ice 20mg', '', '', '', 'place_1'], $line($box(['sku' => (string) $ice, 'place' => 'A1-2'])), 'a place that holds none of it is never filled in');
        self::assertSame(['', '', '', '', 'item_1'], $line($box(['sku' => '999999', 'place' => '<b>'])));

        // Saved: its record, with "Another take-out" beside it; the same for the other two kinds
        $f = $box(['sku' => (string) $ice, 'place' => 'A3'])->form('/ui/bond/take-outs');
        $r = $web->post('/ui/bond/take-outs', ['csrf' => $t, 'qty_1' => '20'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        $rec = $web->get((string) parse_url((string) $r->location(), PHP_URL_PATH), ['notice' => 'saved']);
        self::assertSame([Words::BOND['another_take_out']], self::texts($rec, $head . '//a[@href="/ui/bond/take-outs/new"][contains(@class, "primary")]'));
        self::assertSame([Words::BOND['another_put_in']], self::texts($web->get('/ui/bond/put-ins/' . (int) self::$db->value("SELECT MIN(id) FROM bond_doc WHERE kind = 'put_in'")), $head . '//a[@href="/ui/bond/put-ins/new"][contains(@class, "primary")]'));

        // A place being counted offers no take-out: it says so
        $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A1-2'));
        $page = $web->get('/ui/bond');
        self::assertSame(['/ui/bond/take-outs/new?sku=' . $ice . '&place=A2'], $links($page));
        self::assertContains(Words::BOND['being_counted'], self::texts($page, '//td[contains(@class, "bond-do")]'));
        self::assertSame('', $line($box(['sku' => (string) $blue]))[1], 'nor is it filled in by itself');
    }

    // ---- A: several items allowed at once ------------------------------------------------------------------------------------------------

    public function testSeveralItemsAreAllowedAtOnceAllOfThemOrNone(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $a = $this->item('strict', 1, 'Elux Mr Blue 10mg');
        $b = $this->item('strict', 1, 'Elux Cola Ice 10mg');
        $c = $this->item('strict', 1, 'Elux Banana Ice 10mg');
        $old = $this->allowed('Elux Allowed Already 10mg', 1);
        $site = $this->site('vapeandgo', 'live');
        $own = $this->item('strict', 0, 'Elux of a shop 10mg');
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at) VALUES (?, ?, '2026-01-01 00:00:00', 'kit', 'system:kit', NOW(6))",
            [$own, (int) $site->channelId]);

        // The list: every CW item, the allowed one and a shop's own one greyed with the word
        $list = $web->get('/ui/bond/choices/admit', ['q' => 'elux 10mg']);
        $off = [];
        foreach (self::rows($list) as [$code, $right]) {
            $off[$code] = $right;
        }
        self::assertEquals([self::cwNo($a) => '', self::cwNo($b) => '', self::cwNo($c) => '', self::cwNo($old) => Words::BOND['pick_off_allowed'], self::cwNo($own) => Words::BOND['pick_off_own']], $off);
        self::assertSame(2, self::xp($list)->query('//li[@data-off]')->length);
        self::assertSame(Words::BOND['pick_no_item'], self::says($web->get('/ui/bond/choices/admit', ['q' => 'no such thing'])));

        $rows = static fn (): int => (int) self::$db->value('SELECT COUNT(*) FROM bond_item');
        $audit = static fn (): int => (int) self::$db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'bond.admit'");
        [$n, $m] = [$rows(), $audit()];
        // One of them cannot be: none is, the page says which, and the ticks are kept
        $r = $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'items' => "{$a},{$old},{$c}", 'item' => '', 'note' => 'the first lines']);
        self::assertSame(409, $r->status, $r->describe());
        self::assertSame('already_admitted', $r->errorCode());
        self::assertStringContainsString(self::cwNo($old), self::texts($r, '//main//p[@role="alert"]')[0] ?? '', 'names the item');
        self::assertSame([$n, $m], [$rows(), $audit()], 'none of them');
        self::assertSame(["{$a},{$old},{$c}", 'the first lines'], [$r->form('/ui/bond/items')['items'] ?? null, $r->form('/ui/bond/items')['note'] ?? null]);
        self::assertCount(3, self::texts($r, '//ul[@data-bond-ticked]/li[@data-sku]'));
        // All of them, one record and one audit row each, the note on each
        $r = $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'items' => "{$c},{$a},{$b},{$a}", 'item' => '', 'note' => 'the first lines']);
        self::assertSame(303, $r->status, $r->describe());
        self::assertStringContainsString('notice=admitted_all', (string) $r->location());
        self::assertSame([$n + 3, $m + 3], [$rows(), $audit()]);
        self::assertSame(3, (int) self::$db->value("SELECT COUNT(*) FROM bond_item WHERE sku_id IN (?, ?, ?) AND note = 'the first lines' AND withdrawn_at IS NULL", [$a, $b, $c]));
        // Sent twice: refused, nothing doubled. Anything but ids is refused, never read as something else
        self::assertSame(409, $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'items' => "{$c},{$a},{$b}"])->status);
        foreach (['1,', ',1', '1, 2', '0', '-5', '1;2', '1.5', '01', 'x', '1,,2'] as $bad) {
            $r = $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'items' => $bad, 'item' => '']);
            self::assertSame(400, $r->status, json_encode($bad) . ' ' . $r->describe());
        }
        // Longer than any list of that many ids: refused whole, never cut (a number cut short names another item)
        $sent = str_repeat("{$a},", 500) . $a;
        $sent = $sent[999] === ',' ? '1' . $sent : $sent; // its first 1,000 characters are a list too, of other numbers
        $long = $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'items' => $sent, 'item' => '']);
        self::assertSame([400, 'bad_form'], [$long->status, $long->errorCode()], $long->describe());
        $many = $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'items' => implode(',', range(1, BondService::ADMIT_MAX + 1))]);
        self::assertSame([422, 'admit_too_many'], [$many->status, $many->errorCode()]);
        self::assertStringContainsString((string) BondService::ADMIT_MAX, Words::BOND_ERROR['admit_too_many'], 'the words name the real number');
        // an id sent twice is one item (BE12): 50 of them and one again is not too many (these are no items: that is what is said)
        $twice = $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'items' => implode(',', range(900001, 900000 + BondService::ADMIT_MAX)) . ',900001']);
        self::assertSame([404, 'unknown_sku'], [$twice->status, $twice->errorCode()], $twice->describe());
        self::assertSame($n + 3, $rows());
        // The keeper of no such right: refused by the service too, none written
        try {
            $this->svc->admitAll(Caller::staff($this->uiUser('buyer')['id']), [self::makeSku('Elux X 1'), self::makeSku('Elux X 2')]);
            self::fail('a buyer allows nothing');
        } catch (CwException $e) {
            self::assertSame(403, $e->httpStatus);
        }
        self::assertSame($n + 3, $rows());
    }

    // ---- E: the tidy pages ---------------------------------------------------------------------------------------------------------------

    public function testTheListsAndPlacesAreTidy(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $names = ['Blue Razz Gummy Bear 5mg', 'Banana Ice 20mg', 'Cola Ice 20mg', 'Mr Blue 10mg'];
        $skus = array_map(fn (string $n): int => $this->allowed($n, 5000), $names);
        $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), [...array_map(static fn (int $sku, int $i): array => ['sku_id' => $sku, 'place_id' => self::place('A1-1'), 'qty' => 100 * ($i + 1)],
            $skus, array_keys($skus)), ['sku_id' => $skus[0], 'place_id' => self::place('A1-2'), 'qty' => 4500]]);
        $this->putIn($skus[1], 'A2', 40);

        // Put-ins, Moves, Journal, Take-outs: the same line of search, From, To and Show
        foreach (['put-ins', 'moves', 'journal', 'take-outs'] as $path) {
            $page = $web->get('/ui/bond/' . $path);
            $form = $this->one($page, '//main//form[contains(@class, "toolbar") and contains(@class, "bond-find")]');
            self::assertSame('get', strtolower($form->getAttribute('method')));
            self::assertSame(['q', 'from', 'to'], array_map(static fn (\DOMNode $i): string => $i instanceof \DOMElement ? $i->getAttribute('name') : '?',
                iterator_to_array(self::xp($page)->query('//form[contains(@class, "bond-find")]//input') ?: [])), $path);
        }
        // Items: the first two names in full, each on its own line, then how many more
        $list = $web->get('/ui/bond/put-ins');
        self::assertSame([Words::say('BOND', 'more_items', 2)], self::texts($list, '//ul[contains(@class, "bond-names-list")][li[3]]/li[3]'));
        self::assertSame(2, self::xp($list)->query('//ul[contains(@class, "bond-names-list")][li[3]]/li[position() < 3]')->length);

        // Places: a split level shows the sum of its lines; every place says what is on it
        $places = $web->get('/ui/bond/places');
        $units = [];
        $xp = self::xp($places);
        foreach ($xp->query('//table[contains(@class, "bond-places-table")]/tbody/tr') ?: [] as $tr) {
            $units[] = [(int) str_replace(',', '', trim((string) $xp->evaluate('string(td[@data-label="' . Words::BOND['col_units'] . '"]/text()[1])', $tr))),
                self::flat((string) $xp->evaluate('string(td[@data-label="' . Words::BOND['col_has'] . '"])', $tr))];
        }
        self::assertSame([5500, 1000, 4500, 0, 40, 0], array_column($units, 0), 'A1 = A1-1 + A1-2 + A1-3');
        self::assertSame([Words::BOND['see_lines'], 'Mr Blue 10mg 400Cola Ice 20mg 300' . Words::say('BOND', 'more_items', 2), 'Blue Razz Gummy Bear 5mg', Words::BOND['place_empty'], 'Banana Ice 20mg', Words::BOND['place_empty']],
            array_column($units, 1));

        // A record: "Correct" at the end of its line opens the same form; no bar under it
        $rec = $web->get('/ui/bond/put-ins/' . (int) self::$db->value("SELECT MIN(id) FROM bond_doc WHERE kind = 'put_in'"));
        self::assertCount(5, self::texts($rec, '//table//tr/td[last()][contains(@class, "bond-do")]/details/summary'));
        self::assertSame(0, self::xp($rec)->query('//tr[contains(@class, "bond-correct-row")]')->length);
        self::assertSame([Words::BOND['correct_line']], array_values(array_unique(self::texts($rec, '//td[contains(@class, "bond-do")]//form//h2'))));
        $lineId = (int) self::$db->value('SELECT MIN(id) FROM bond_line');
        $t = $this->token($web);
        $f = $rec->form('/ui/bond/lines/' . $lineId . '/correct');
        $bad = $web->post('/ui/bond/lines/' . $lineId . '/correct', ['csrf' => $t, 'form_key' => $f['form_key'] ?? '', 'right' => '101', 'reason' => 'typed too many']); // BE22: 100 recorded, a number above it
        self::assertSame(409, $bad->status, $bad->describe());
        self::assertSame(1, self::xp($bad)->query('//td[contains(@class, "bond-do")]/details[@open]')->length, 'refused: that line\'s form open, as typed');
        self::assertSame(['correct_more', '101'], [$bad->errorCode(), $bad->form('/ui/bond/lines/' . $lineId . '/correct')['right'] ?? null]);

        // Bond counts: one way in. With the script the closed form draws no second bar (its class says so to app.css)
        self::assertSame(1, self::xp($web->get('/ui/bond/counts'))->query('//details[@id="new"][contains(@class, "bond-by-head")]')->length);
    }

    public function testTheReleaseListIsOnlyWhatThereIsToDo(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $row = static fn (int $id, string $name, array $more): array => $more + ['sku_id' => $id, 'code' => self::cwNo($id), 'name' => $name, 'here' => ['on_hand' => 0, 'allocated' => 0, 'held' => 0, 'incoming' => 0],
            'bond_on_hand' => 4500, 'paid_short' => 0, 'packs_waiting' => 0, 'holds_short' => 0, 'deficit' => 0, 'suggest' => 0, 'oldest_waiting_at' => null, 'orders' => [],
            'places' => [['place_id' => 1, 'code' => 'A1-1', 'name' => 'A1-1', 'qty' => 4500], ['place_id' => 2, 'code' => 'A2', 'name' => 'A2', 'qty' => 7]]];
        $all = [$row(1, 'Waited for', ['paid_short' => 5, 'packs_waiting' => 5, 'suggest' => 5, 'oldest_waiting_at' => '2026-12-18T09:00:00+00:00']), $row(2, 'In a basket', ['holds_short' => 2]),
            $row(3, 'Quiet one', []), $row(4, 'Quiet two', []), $row(5, 'Below zero', ['deficit' => 3])];
        BondController::$releaseSource = static function () use (&$all): array {
            return ['bond' => ['id' => 9, 'code' => 'BOND'], 'shown' => true, 'at' => '2026-12-18T10:00:00+00:00', 'items' => $all];
        };
        try {
            $page = $web->get('/ui/bond/release');
            self::assertSame(200, $page->status, $page->describe());
            self::assertStringContainsString('A1-1 (4,500), A2 (7)', $page->text(), 'thousands with their comma');
            self::assertStringContainsString('Waited for', $page->text());
            self::assertStringContainsString(Words::BOND['deficit'], $page->text(), 'in plain words why no take-out is offered');
            self::assertStringNotContainsString('In a basket', $page->text(), 'only in a basket not paid yet: nothing to do (the fix round, BE18)');
            self::assertStringNotContainsString('Quiet', $page->text(), 'nobody waits for them: not rows of 0');
            self::assertStringContainsString(Words::say('BOND', 'release_quiet', 3), $page->text(), 'said once');
            $all = [$all[3]];
            $none = $web->get('/ui/bond/release');
            self::assertStringContainsString(Words::BOND['release_none'], $none->text());
            self::assertStringContainsString(Words::BOND['release_quiet_one'], $none->text());
        } finally {
            BondController::$releaseSource = null;
        }
    }
}
