<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondChoices;
use CW\Bond\BondService;
use CW\Bond\BondViews;
use CW\Caller;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\StatementHook;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\BondController;
use CW\Ui\Words;

/**
 * CW-1306, the fix round after two testers (docs/decisions.md BE21-BE26): what the pages and the dropdowns' answers do now, as served through the real /ui
 * kernel. The searches of the Bond lists find what the dropdown finds; a correction asks for the right number; a full place is not offered; the refused
 * line is the one that asks too much; the tidy points of the lists, Places, the count sheet and the release list. The script's own half (words left in a
 * list, "3,6", a double scan, the card layout's lines) is driven in the real app.js by the change's end-to-end run.
 */
final class BondEasyFixTest extends KernelUiTestCase
{
    private BondService $svc;
    private int $bondId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
    }

    protected function tearDown(): void
    {
        BondController::$releaseSource = null;
        parent::tearDown();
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

    private static function held(int $sku, string $code): int
    {
        return (int) (self::$db->value('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ?', [self::place($code), $sku]) ?? 0);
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

    /** @return list<string> the attribute $name of each element $query finds */
    private static function attributes(UiResponse $r, string $query, string $name): array
    {
        $out = [];
        foreach (self::xp($r)->query($query) ?: [] as $n) {
            self::assertInstanceOf(\DOMElement::class, $n);
            $out[] = $n->getAttribute($name);
        }
        return $out;
    }

    /** A PDF's content streams, inflated, page by page. */
    private static function pdfText(string $pdf): string
    {
        $out = '';
        preg_match_all('#/Length (\d+)>>\nstream\n#', $pdf, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as $i => [$head, $at]) {
            $stream = substr($pdf, $at + strlen($head), (int) $m[1][$i][0]);
            $plain = @gzuncompress($stream);
            $out .= ($plain === false ? $stream : $plain) . "\n";
        }
        return $out;
    }

    private static function many(UiResponse $r, string $query): int
    {
        $n = self::xp($r)->query($query);
        return $n === false ? 0 : $n->length;
    }

    private static function attr(UiResponse $r, string $query, string $name): string
    {
        $n = self::xp($r)->query($query);
        $el = $n === false ? null : $n->item(0);
        self::assertInstanceOf(\DOMElement::class, $el, $query);
        return $el->getAttribute($name);
    }

    /** @return list<string> the codes a dropdown's answer offers (the greyed ones left out) */
    private static function offered(UiResponse $r): array
    {
        self::assertSame(200, $r->status, $r->describe() . ' ' . implode(' | ', self::$log));
        $out = [];
        foreach (self::xp($r)->query('//*[@data-bond-fragment]//li[not(@data-off)]') ?: [] as $li) {
            $out[] = $li instanceof \DOMElement ? $li->getAttribute('data-code') : '?';
        }
        return $out;
    }

    // ---- the searches ------------------------------------------------------------------------------------------------------------------------

    /** Tester 2, M1: "elux banana", "banana elux" and the barcode printed on the row gave 0 rows on Bond stock while the dropdown found the item. */
    public function testTheBondListsFindWhatTheDropdownFinds(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $ice = $this->allowed('Elux Legend Banana Ice 20mg', 403);
        $cola = $this->allowed('Gummy Cola 5mg', 90);
        self::$db->exec("INSERT INTO sku_barcode (barcode, sku_id, source) VALUES ('5056168833440', ?, 'test')", [$ice]);
        $this->putIn($cola, 'A2', 9);
        $this->putIn($ice, 'A1-2', 100);
        $this->svc->move(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $ice, 'from_place_id' => self::place('A1-2'), 'to_place_id' => self::place('A3'), 'qty' => 30]]);
        $this->svc->move(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $cola, 'from_place_id' => self::place('A2'), 'to_place_id' => self::place('A3'), 'qty' => 1]]);
        $this->svc->takeOut(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $ice, 'place_id' => self::place('A3'), 'qty' => 5]]);
        $this->svc->takeOut(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $cola, 'place_id' => self::place('A2'), 'qty' => 2]]);
        $pages = ['/ui/bond', '/ui/bond/by-item', '/ui/bond/put-ins', '/ui/bond/take-outs', '/ui/bond/moves', '/ui/bond/journal', '/ui/bond/items'];
        foreach (['elux banana', 'banana elux', '5056168833440', '05056168833440', self::cwNo($ice), 'cw' . $ice, self::cwNo($ice) . ' Elux Legend Banana Ice 20mg', 'anana Ic'] as $q) {
            foreach ($pages as $path) {
                $r = $web->get($path, ['q' => $q]);
                self::assertSame(200, $r->status, "{$path} {$q}: " . $r->describe() . ' ' . implode(' | ', self::$log));
                $names = implode(' | ', self::texts($r, '//main//table/tbody'));
                self::assertStringContainsString('Elux Legend Banana Ice 20mg', $names, "{$path}: \"{$q}\" finds it");
                self::assertStringNotContainsString('Gummy Cola', $names, "{$path}: \"{$q}\" finds nothing else");
            }
            foreach (['/ui/bond/take-outs.csv', '/ui/bond/journal.csv'] as $file) {
                $csv = $web->get($file, ['q' => $q]);
                self::assertSame(200, $csv->status, $csv->describe());
                self::assertStringContainsString('Elux Legend Banana Ice 20mg', $csv->body, "{$file}: the file holds what the page shows");
                self::assertStringNotContainsString('Gummy Cola', $csv->body);
            }
        }
        // what the lists found before, they still do: a place, a record's number; and nothing where there is nothing
        self::assertCount(1, self::texts($web->get('/ui/bond', ['q' => 'A1-2']), '//main//table/tbody/tr'));
        self::assertCount(2, self::texts($web->get('/ui/bond/put-ins'), '//main//table/tbody/tr'));
        $number = (string) self::$db->value("SELECT number FROM bond_doc WHERE kind = 'put_in' ORDER BY id LIMIT 1");
        self::assertCount(1, self::texts($web->get('/ui/bond/put-ins', ['q' => $number]), '//main//table/tbody/tr'));
        foreach ($pages as $path) {
            self::assertSame(0, self::many($web->get($path, ['q' => 'elux cola']), '//main//table/tbody/tr'), $path);
        }
    }

    /** CW-1319 (BE29): with rows AA to AE in the bond, "A1-1" listed AA1-1 too. A typed place is that place, the longer ones that begin with it, no other. */
    public function testAPlaceTypedInASearchIsReadFromItsStart(): void
    {
        $this->makeBond();
        $this->svc->addBay(self::sys(), 'AA', 2, 12, 'the second row');
        $web = $this->signIn($this->uiUser('stock_controller'));
        foreach (['A1-1' => 'Ice', 'A1-2' => 'Split', 'AA1-1' => 'Milk', 'AA1-12' => 'Bread', 'AA2-1' => 'Toffee'] as $code => $word) {
            $this->putIn($this->allowed("Banana {$word} 20mg", 100), $code, 10);
        }
        $places = static fn (string $path, string $q): array => array_values(array_unique(preg_match_all('/\bA{1,2}\d(?:-\d{1,2})?\b/',
            implode(' ', self::texts($web->get($path, ['q' => $q]), '//main//table/tbody')), $m) > 0 ? $m[0] : []));
        foreach (['/ui/bond', '/ui/bond/journal'] as $path) {
            foreach (['A1-1' => ['A1-1'], 'a1' => ['A1-1', 'A1-2'], 'AA1-1' => ['AA1-1', 'AA1-12'], 'aa1-' => ['AA1-1', 'AA1-12'], 'AA2' => ['AA2-1'], 'A3' => []] as $q => $want) {
                $got = $places($path, (string) $q);
                sort($got);
                self::assertSame($want, $got, "{$path}: {$q}");
            }
        }
        // a name given to a place is still found by any part of it; an item's name with the same letters is an item's name
        self::$db->exec("UPDATE bond_place SET name = 'Shelf by door A1' WHERE id = ?", [self::place('AA2-1')]);
        $named = $places('/ui/bond', 'A1');
        self::assertContains('AA2-1', $named, 'the name says A1');
        self::assertNotContains('AA1-1', $named);
        self::assertCount(5, self::texts($web->get('/ui/bond', ['q' => 'banana']), '//main//table/tbody/tr'));
    }

    /** Tester 1, 6: pasting an item (or a place) the way CW writes it found nothing. */
    public function testAnItemOrAPlacePastedAsCwWritesItIsNamedExactly(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $other = $this->item('strict', 1, 'Banana Split 20mg');
        $this->svc->renamePlace(self::sys(), self::place('A2'), 'Top shelf', 'its name');
        $this->putIn($ice, 'A2', 100);
        $exact = static fn (UiResponse $r): array => [self::texts($r, '//li[@data-exact]/@data-code'), self::many($r, '//li')];
        foreach (['put_in', 'take_out', 'move', 'count'] as $kind) {
            self::assertSame([[self::cwNo($ice)], 1], $exact($web->get('/ui/bond/choices/products', ['kind' => $kind, 'q' => self::cwNo($ice) . '  Banana Ice 20mg'])), $kind);
        }
        self::assertSame([[self::cwNo($other)], 1], $exact($web->get('/ui/bond/choices/admit', ['q' => self::cwNo($other) . ' Banana Split 20mg'])));
        self::assertSame([['A2'], 1], $exact($web->get('/ui/bond/choices/places', ['side' => 'into', 'q' => 'a2 top shelf'])));
        self::assertSame([['A2'], 1], $exact($web->get('/ui/bond/choices/places', ['side' => 'from', 'item' => (string) $ice, 'q' => 'A2 Top shelf'])));
        self::assertSame([[], 0], $exact($web->get('/ui/bond/choices/places', ['side' => 'into', 'q' => 'A2 Bottom shelf'])), 'another name is not that place');
    }

    // ---- the places --------------------------------------------------------------------------------------------------------------------------

    /** Tester 1, 8: a place that already holds the most different items a place may was offered, and the put-in then refused (place_full). */
    public function testAFullPlaceIsOfferedOnlyForAnItemItHolds(): void
    {
        $this->makeBond();
        $skus = [];
        for ($i = 0; $i <= BondService::PLACE_ITEMS_MAX; $i++) {
            $skus[] = $this->allowed(sprintf('Flavour %03d', $i), 3);
        }
        $extra = array_pop($skus);
        $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), array_map(static fn (int $s): array => ['sku_id' => $s, 'place_id' => self::place('A2'), 'qty' => 1], $skus));
        $web = $this->signIn($this->uiUser('stock_controller'));
        $into = static fn (array $q): UiResponse => $web->get('/ui/bond/choices/places', ['side' => 'into'] + $q);
        self::assertSame(['A1-1', 'A1-2', 'A1-3', 'A3'], self::offered($into(['item' => (string) $extra])));
        self::assertSame(['A1-1', 'A1-2', 'A1-3', 'A3', 'A2'], self::offered($into(['item' => (string) $skus[0]])), 'more of an item it holds is fine');
        self::assertSame(['A1-1', 'A1-2', 'A1-3', 'A3', 'A2'], self::offered($into([])), 'no product yet: nothing to judge by');
        $named = $into(['item' => (string) $extra, 'q' => 'A2']);
        self::assertSame([], self::offered($named));
        self::assertSame([Words::say('BOND', 'pick_off_full', BondService::PLACE_ITEMS_MAX)], self::texts($named, '//li[@data-exact][@data-off]//span[contains(@class, "bp-why")]'), 'its label scanned says why');
        // the script puts a place another line uses after the empty ones: the answer says which are empty
        self::assertSame(4, self::many($into([]), '//li[@data-empty]'));
        $c = new BondChoices(self::$db);
        $asked = static fn (): int => (int) self::$db->one("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
        $before = $asked();
        $c->placesInto($this->bondId, 'a', $extra);
        self::assertSame(1, $asked() - $before, 'one statement');
    }

    // ---- the form ----------------------------------------------------------------------------------------------------------------------------

    /** Tester 1: two lines of one item that ask too much together: the refusal marks the line where the sum goes over, as the screen does. */
    public function testTheRefusedLineIsTheOneThatAsksTooMuch(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $this->putIn($ice, 'A2', 100);
        $sent = ['csrf' => $t, 'rows' => '5', 'item_1' => self::cwNo($ice), 'place_1' => 'A2', 'qty_1' => '60', 'item_3' => self::cwNo($ice), 'place_3' => 'A2', 'qty_3' => '30',
            'item_4' => self::cwNo($ice), 'place_4' => 'A2', 'qty_4' => '11'];
        $r = $web->post('/ui/bond/take-outs', $sent + ['form_key' => bin2hex(random_bytes(16))]);
        self::assertSame([409, 'short_place'], [$r->status, $r->errorCode()], $r->describe());
        self::assertSame(['item_4'], self::texts($r, '//tr[contains(@class, "bond-bad")]//input[starts-with(@name, "item_")]/@name'));
        self::assertSame(['qty_4'], self::texts($r, '//form[@data-bond-form]//input[@autofocus]/@name'));
        // a put-in asks for more than is here the same way
        $put = $web->post('/ui/bond/put-ins', ['place_1' => 'A1-1', 'place_3' => 'A1-2', 'place_4' => 'A1-3', 'qty_1' => '200', 'qty_3' => '104', 'qty_4' => '1', 'form_key' => bin2hex(random_bytes(16))] + $sent);
        self::assertSame([409, 'short_here'], [$put->status, $put->errorCode()], $put->describe());
        self::assertSame(['item_3'], self::texts($put, '//tr[contains(@class, "bond-bad")]//input[starts-with(@name, "item_")]/@name'));
        // one line alone that asks too much is that line, as before
        $one = $web->post('/ui/bond/take-outs', ['csrf' => $t, 'rows' => '3', 'item_2' => self::cwNo($ice), 'place_2' => 'A2', 'qty_2' => '101', 'form_key' => bin2hex(random_bytes(16))]);
        self::assertSame(['item_2'], self::texts($one, '//tr[contains(@class, "bond-bad")]//input[starts-with(@name, "item_")]/@name'));
    }

    /** Tester 2, M4, M6, L4: what the script needs to know of the page. */
    public function testTheFormTellsTheScriptWhatItWasStartedFromAndWhoMayAllow(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $this->putIn($ice, 'A2', 100);
        $one = '//form[@data-bond-form][@data-bond-one]';
        self::assertSame(1, self::many($web->get('/ui/bond/take-outs/new', ['sku' => (string) $ice, 'place' => 'A2']), $one), 'started from a stock row: one line, then Save');
        self::assertSame(0, self::many($web->get('/ui/bond/take-outs/new'), $one), 'a new form: line after line');
        self::assertSame(0, self::many($web->get('/ui/bond/take-outs/new', ['sku' => '999999']), $one));
        $words = $web->get('/ui/bond/moves/new');
        foreach (['data-choose' => 'choose', 'data-total-unit' => 'total_unit', 'data-on-line' => 'pick_on_line', 'data-not-chosen' => 'pick_not_chosen', 'data-ticked-already' => 'pick_ticked'] as $attr => $word) {
            self::assertSame(Words::BOND[$word], self::attr($words, '//div[@data-bond-words]', $attr), $attr);
        }
        // Nothing found, not allowed yet: who may allow it gets the page in a new tab (the half-filled form stays); anyone else only the words
        $link = '//*[@data-bond-says]//a[@href="/ui/bond/items#new"][@target="_blank"][contains(@rel, "noopener")]';
        foreach (['put_in', 'count'] as $kind) {
            $none = $web->get('/ui/bond/choices/products', ['kind' => $kind, 'q' => 'no such thing']);
            self::assertSame([Words::BOND['pick_allow_link']], self::texts($none, $link), $kind);
            self::assertSame([Words::BOND['pick_not_allowed'] . ' ' . Words::BOND['pick_allow_link']], self::texts($none, '//*[@data-bond-says]'));
        }
        self::assertSame([], self::texts($web->get('/ui/bond/choices/products', ['kind' => 'take_out', 'q' => 'no such thing']), $link), 'the bond holds none: allowing it helps nothing');
        self::assertSame([], self::texts($web->get('/ui/bond/choices/products', ['kind' => 'put_in']), $link), 'something was found');
    }

    // ---- a record --------------------------------------------------------------------------------------------------------------------------

    /** Tester 2, M2: "Units to put back" was the difference: who recorded 3,600 instead of 360 typed 360. The form asks for the right number now. */
    public function testACorrectionAsksForTheRightNumber(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 5000);
        $doc = $this->putIn($ice, 'A2', 3600);
        $line = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$doc]);
        $post = "/ui/bond/lines/{$line}/correct";
        $page = $web->get("/ui/bond/put-ins/{$doc}");
        self::assertSame(1, self::many($page, '//form[@action="' . $post . '"]//label[contains(., "' . Words::BOND['correct_right'] . '")]//input[@name="right"]'));
        self::assertSame(0, self::many($page, '//form[@action="' . $post . '"]//input[@name="qty"]'));
        self::assertStringContainsString(Words::say('BOND', 'correct_recorded', '3,600'), $page->text());
        $f = $page->form($post);
        $r = $web->post($post, ['csrf' => $t, 'right' => '360', 'reason' => 'a 0 too many'] + $f);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame([360, 4640], [self::held($ice, 'A2'), (int) self::$db->value("SELECT b.on_hand FROM stock_balance b JOIN warehouse w ON w.id = b.warehouse_id WHERE w.code <> 'BOND' AND b.sku_id = ?", [$ice])]);
        self::assertSame(3240, (int) self::$db->value("SELECT l.qty FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.kind = 'correction'"), 'the service is asked for the difference, as before');
        // the same form sent again: the same correction, not "it says that already"
        $again = $web->post($post, ['csrf' => $t, 'right' => '360', 'reason' => 'a 0 too many'] + $f);
        self::assertSame([303, $r->location()], [$again->status, $again->location()], $again->describe());
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM bond_doc WHERE kind = 'correction'"));

        // What cannot be put right here says so, what was typed kept, nothing changed
        $new = static fn (): string => $web->get("/ui/bond/put-ins/{$doc}")->form($post)['form_key'] ?? '';
        self::assertStringContainsString(Words::say('BOND', 'correct_recorded', '360'), $web->get("/ui/bond/put-ins/{$doc}")->text(), 'what it stands at now');
        foreach (['400' => [409, 'correct_more'], '360' => [409, 'correct_same'], '' => [422, 'form_right'], '3,6' => [422, 'form_right'], '-1' => [422, 'form_right'], '12345678' => [422, 'form_right']] as $typed => $want) {
            $typed = (string) $typed;
            $bad = $web->post($post, ['csrf' => $t, 'form_key' => $new(), 'right' => $typed, 'reason' => 'try ' . $want[1]]);
            self::assertSame($want, [$bad->status, $bad->errorCode()], "\"{$typed}\" " . $bad->describe());
            self::assertSame(self::flat(Words::BOND_ERROR[$want[1]]), self::texts($bad, '//main//p[@role="alert"]')[0] ?? null);
            self::assertSame([$typed, 'try ' . $want[1]], [$bad->form($post)['right'] ?? null, $bad->form($post, true)['reason'] ?? null], 'kept');
        }
        self::assertSame(360, self::held($ice, 'A2'));
        // 0: it never went in. A page opened before the change sends the units to put back (`qty`), read as before
        $old = $web->post($post, ['csrf' => $t, 'form_key' => $new(), 'qty' => '60', 'reason' => 'the old form']);
        self::assertSame(303, $old->status, $old->describe());
        self::assertSame(300, self::held($ice, 'A2'));
        $none = $web->post($post, ['csrf' => $t, 'form_key' => $new(), 'right' => '0', 'reason' => 'it never went in']);
        self::assertSame(303, $none->status, $none->describe());
        self::assertSame([0, 0], [self::held($ice, 'A2'), self::many($web->get("/ui/bond/put-ins/{$doc}"), '//form[@action="' . $post . '"]')], 'nothing left to correct');
        // one unit is "1 unit"
        $one = $this->putIn($this->allowed('Cola Ice 20mg', 5), 'A3', 1);
        self::assertStringContainsString(Words::say('BOND', 'correct_recorded', '1'), $web->get("/ui/bond/put-ins/{$one}")->text());
        self::assertStringNotContainsString('1 units', $web->get("/ui/bond/put-ins/{$one}")->text());
    }

    /** Another correction of the same line between the reading of its number and the lock (BE22): what would be left is not what was asked for, nothing is changed. */
    public function testACorrectionWithAnotherOneInBetweenChangesNothing(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 5000);
        $doc = $this->putIn($ice, 'A2', 3600);
        $line = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$doc]);
        $post = "/ui/bond/lines/{$line}/correct";
        $f = $web->get("/ui/bond/put-ins/{$doc}")->form($post);
        $times = 0;
        self::$appDb->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [StatementHook::class, [function (string $sql) use (&$times, $line): void {
            if (str_starts_with($sql, 'SELECT CAST(l.qty AS SIGNED) - ') && $times++ === 0) {
                $this->svc->correct(self::sys(), bin2hex(random_bytes(16)), $line, 100, 'someone else, just now');
            }
        }]]);
        try {
            $r = $web->post($post, ['csrf' => $t, 'right' => '360', 'reason' => 'a 0 too many'] + $f);
        } finally {
            self::$appDb->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\PDOStatement::class]);
        }
        self::assertSame(1, $times);
        self::assertSame([409, 'correct_changed'], [$r->status, $r->errorCode()], $r->describe());
        self::assertSame([3500, 1], [self::held($ice, 'A2'), (int) self::$db->value("SELECT COUNT(*) FROM bond_doc WHERE kind = 'correction'")], 'only the other one');
        self::assertStringContainsString(Words::say('BOND', 'correct_recorded', '3,500'), $r->text(), 'what it stands at now');
        $again = $web->post($post, ['csrf' => $t, 'form_key' => $r->form($post)['form_key'] ?? '', 'right' => '360', 'reason' => 'a 0 too many']);
        self::assertSame(303, $again->status, implode(' | ', array_slice(self::$log, -2)) . ' ' . $again->describe());
        self::assertSame(360, self::held($ice, 'A2'));
    }

    /** Tester 2, L12: who records but may not correct is told who can. */
    public function testTheKeeperIsToldWhoPutsAMistakeRight(): void
    {
        $this->makeBond();
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"on\"' AS JSON) WHERE setting_key = 'staff.bond_keeper'");
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $doc = $this->putIn($ice, 'A2', 100);
        $ask = '//main//p[contains(@class, "bond-ask")]';
        self::assertSame([Words::BOND['correct_ask']], self::texts($this->signIn($this->uiUser('bond_keeper'))->get("/ui/bond/put-ins/{$doc}"), $ask));
        $controller = $this->signIn($this->uiUser('stock_controller'));
        self::assertSame([], self::texts($controller->get("/ui/bond/put-ins/{$doc}"), $ask), 'has the button');
        $count = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        self::assertSame([], self::texts($controller->get("/ui/bond/counts/{$count}"), $ask));
    }

    // ---- the pages ---------------------------------------------------------------------------------------------------------------------------

    /** Tester 2, L2, L8, L10: Take-outs has the Bond lists' own filter line; one main button on the page; a hint that fits a phone's box. */
    public function testTakeOutsHasTheFilterLineOfTheOtherLists(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $page = $web->get('/ui/bond/take-outs', ['q' => 'x', 'from' => '2026-12-01', 'to' => '2026-12-23']);
        self::assertSame(200, $page->status, $page->describe());
        $form = '//main//form[contains(@class, "toolbar") and contains(@class, "bond-find")]';
        self::assertSame(['q', 'from', 'to'], self::texts($page, $form . '//input/@name'));
        self::assertSame(['x', '2026-12-01', '2026-12-23'], self::texts($page, $form . '//input/@value'));
        self::assertSame([Words::BOND['show']], self::texts($page, $form . '//button'));
        self::assertSame(0, self::many($page, '//main//form[contains(@class, "rp-options")]'));
        self::assertSame([Words::NEW['bond_take_outs']], self::texts($page, '//main//*[contains(concat(" ", @class, " "), " primary ")]'), 'one main button');
        $items = $web->get('/ui/bond/items');
        self::assertSame([Words::BOND['search_items_short']], self::texts($items, '//input[@id="tb-q"]/@placeholder'));
        self::assertSame([Words::BOND['search_items']], self::texts($items, '//label[@for="tb-q"]'), 'the whole hint for a screen reader');
    }

    /** Tester 2, L13: the cursor stands in the first Counted box of a fresh sheet; on a place that should hold nothing, on the first item found. */
    public function testAFreshCountSheetStartsInItsFirstBox(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $this->putIn($ice, 'A2', 100);
        $auto = '//form[contains(@class, "bond-count-sheet")]//input[@autofocus]/@name';
        $id = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        self::assertSame(['counted_1'], self::texts($web->get("/ui/bond/counts/{$id}"), $auto));
        $empty = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A3'))['doc_id'];
        self::assertSame(['item_1'], self::texts($web->get("/ui/bond/counts/{$empty}"), $auto));
        $bad = $web->post("/ui/bond/counts/{$id}/post", ['csrf' => $t, 'version' => '1', 'rows' => '4', 'item_1' => self::cwNo($ice), 'counted_1' => '99']);
        self::assertSame('reason_required', $bad->errorCode(), $bad->describe());
        self::assertSame(['reason_1'], self::texts($bad, $auto), 'a sheet sent back is not a fresh one: the cursor is where the answer is needed (BE28)');
    }

    /** Tester 2, L15, L17, L18: By item names the places; a split level says where its stock is; a bay's labels take the chosen number a page. */
    public function testThePlacesAreNamedAndABaysLabelsTakeTheChosenNumber(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $ice = $this->allowed('Banana Ice 20mg', 9000);
        $this->putIn($ice, 'A1-2', 4500);
        $this->putIn($ice, 'A2', 1000);
        $cell = '//main//table//td[@data-label="' . Words::BOND['col_places'] . '"]';
        self::assertSame(['A1-2 (4,500), A2 (1,000)'], self::texts($web->get('/ui/bond/by-item'), $cell));
        $this->svc->addBay(self::sys(), 'B', 9, 0, 'the second bay');
        for ($i = 1; $i <= 9; $i++) {
            $this->putIn($ice, 'B' . $i, 10);
        }
        self::assertSame(['A1-2 (4,500), A2 (1,000), B1 (10), B2 (10), B3 (10), B4 (10) ' . Words::say('BOND', 'more_items', 5)], self::texts($web->get('/ui/bond/by-item'), $cell), 'the first six, then how many more');

        $places = $web->get('/ui/bond/places');
        self::assertSame([Words::BOND['see_lines']], self::texts($places, '//tr[@id="place-' . self::place('A1') . '"]/td[@data-label="' . Words::BOND['col_has'] . '"]'));
        $bay = '//section[@id="bay-A"]//h2//button[@type="submit"][@form="labels-form"][@name="bay"][@value="A"]';
        self::assertSame([Words::BOND['labels_bay']], self::texts($places, $bay));
        self::assertSame(0, self::many($places, '//a[contains(@href, "labels.pdf")]'), 'not a link of its own with 4 a page');
        // what the button sends: the chosen number a page, the bay, and whatever is ticked: the bay it is, only the bay
        $pdf = $web->send('GET', '/ui/bond/places/labels.pdf', ['per' => '1', 'bay' => 'A', 'place' => [(string) self::place('B1'), (string) self::place('A2')]], []);
        self::assertSame(200, $pdf->status, $pdf->describe());
        self::assertSame(6, preg_match_all('#/Type\s*/Page\b#', $pdf->body), 'A1, A1-1, A1-2, A1-3, A2, A3: one a page');
    }

    /**
     * CW-1312 (the owner, 24 Dec 2026: "in a4 sheet the sticker wew can peal off. 3 columns and 9 rows"): the Places page prints on stickers unless plain
     * paper is chosen; a part-used sheet starts where its stickers start; a number that is no sticker is asked again with everything chosen kept.
     */
    public function testThePlacesLabelsPrintOnStickers(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $page = $web->get('/ui/bond/places');
        $form = '//form[@id="labels-form"]';
        self::assertSame(['27-63', '1', '2', '4', '6', '8'], self::attributes($page, $form . '//select[@name="per"]//option', 'value'));
        self::assertSame(['27-63'], self::attributes($page, $form . '//select[@name="per"]//option[@selected]', 'value'), 'the stickers, unless something else is chosen');
        self::assertSame(['27-63'], self::attributes($page, $form . '//option[@data-stickers]', 'value'), 'what shows "Start at sticker"');
        self::assertSame(['1'], self::attributes($page, $form . '//input[@name="first"]', 'value'));
        self::assertSame(0, self::many($page, $form . '//input[@name="first"][@maxlength]'), 'a pasted " 27" is never cut to " 2", a sticker already used');
        self::assertSame(1, self::many($page, $form . '//p[@id="labels-hint"]'));
        self::assertSame([Words::BOND['labels_ticked']], self::texts($page, $form . '//button'));

        $a1 = (string) self::place('A1');
        $a3 = (string) self::place('A3');
        $get = static fn (array $q) => $web->send('GET', '/ui/bond/places/labels.pdf', $q, []);
        $at = static function (string $pdf, string $code): array { // where the text stands: x and y in points
            self::assertSame(1, preg_match('#BT ([\d.]+) ([\d.]+) Td \(' . preg_quote($code, '#') . '\) Tj#', self::pdfText($pdf), $m), $code);
            return [(float) $m[1], (float) $m[2]];
        };
        $new = $get(['per' => '27-63', 'first' => '1', 'place' => [$a1, $a3]]);
        self::assertSame(200, $new->status, $new->describe());
        self::assertSame(1, preg_match_all('#/Type\s*/Page\b#', $new->body), 'two stickers: one sheet');
        self::assertStringContainsString('/PrintScaling /None', $new->body);
        [$x1, $y1] = $at($new->body, 'A1');
        [$x3, $y3] = $at($new->body, 'A3');
        self::assertEqualsWithDelta([66.0 * 72 / 25.4, 0.0], [$x3 - $x1, $y3 - $y1], 0.1, 'side by side');
        // a part-used sheet: 5 = the second row, the middle one: one across, one down
        $used = $get(['per' => '27-63', 'first' => '5', 'place' => [$a1, $a3]]);
        [$x5, $y5] = $at($used->body, 'A1');
        self::assertEqualsWithDelta([66.0 * 72 / 25.4, 29.6 * 72 / 25.4], [$x5 - $x1, $y1 - $y5], 0.1);
        $over = $get(['per' => '27-63', 'first' => '27', 'place' => [$a1, $a3]]);
        self::assertSame(2, preg_match_all('#/Type\s*/Page\b#', $over->body), 'the last sticker, then a new sheet');
        // nothing chosen in the address, or a sheet CW does not know: the stickers from the first one
        foreach ([[], ['per' => '3'], ['per' => '27-70']] as $q) { // 27-70: tried on the practice site and taken out (the owner, 24 Dec 2026)
            $plain = $get($q + ['place' => [$a1]]);
            self::assertSame(200, $plain->status, $plain->describe());
            self::assertSame([$x1, $y1], $at($plain->body, 'A1'));
        }
        // no such sticker: asked again, the sheet, the number and the ticks kept
        foreach (['0', '28', '-1', '2.5', 'x', '1 2', '', '007', '"><script>x</script>'] as $bad) { // '' = the box emptied: never read as 1 either
            $asked = $get(['per' => '27-63', 'first' => $bad, 'place' => [$a1, $a3]]);
            self::assertSame(422, $asked->status, $bad);
            self::assertStringContainsString(Words::BOND_ERROR['bad_first_sticker'], $asked->text());
            self::assertSame(['27-63'], self::attributes($asked, $form . '//option[@selected]', 'value'));
            self::assertSame([$bad], self::attributes($asked, $form . '//input[@name="first"]', 'value'));
            self::assertSame([$a1, $a3], self::attributes($asked, '//input[@name="place[]"][@checked]', 'value'));
        }
        // a bay asked for with a wrong number: that bay stays asked for, first in the form (what Enter sends), the ticks kept beside it
        $bay = $get(['per' => '27-63', 'first' => '28', 'bay' => 'a', 'place' => [$a3]]);
        self::assertSame(422, $bay->status);
        self::assertSame([Words::say('BOND', 'labels_of_bay', 'A'), Words::BOND['labels_ticked']], self::texts($bay, $form . '//button'));
        self::assertSame(['A'], self::attributes($bay, $form . '//button[@type="submit"][@name="bay"]', 'value'));
        self::assertSame([$a3], self::attributes($bay, '//input[@name="place[]"][@checked]', 'value'));
        // a place's number is digits only: anything else is no place, neither printed nor ticked again
        $odd = $get(['per' => '27-63', 'first' => '28', 'place' => [$a1, $a3 . 'x', ' ' . $a3, '0']]);
        self::assertSame([$a1], self::attributes($odd, '//input[@name="place[]"][@checked]', 'value'));
        self::assertSame(422, $get(['per' => '27-63', 'place' => [$a3 . 'x']])->status);
        // spaces round a good number are no mistake
        self::assertSame([$x5, $y5], $at($get(['per' => '27-63', 'first' => ' 5 ', 'place' => [$a1, $a3]])->body, 'A1'));
        // plain paper: as before, the sticker's number not looked at
        $paper = $get(['per' => '1', 'first' => 'x', 'place' => [$a1, $a3]]);
        self::assertSame(200, $paper->status, $paper->describe());
        self::assertSame(2, preg_match_all('#/Type\s*/Page\b#', $paper->body));
        self::assertStringNotContainsString('/PrintScaling', $paper->body);
        // nothing ticked: refused in words, the sheet chosen kept
        $none = $get(['per' => '8', 'first' => '1']);
        self::assertSame(422, $none->status);
        self::assertSame(['8'], self::attributes($none, $form . '//option[@selected]', 'value'));
        self::assertSame(['1'], self::attributes($get(['per' => '27-63']), $form . '//input[@name="first"]', 'value'), 'an address without a number: 1 in the box');
    }

    /** Tester 2, L16: an item only in a basket not paid yet is nothing to do: counted in the line under the list, not a row. */
    public function testAnItemOnlyInABasketIsNoRowOfTheReleaseList(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $row = static fn (int $id, string $name, array $more): array => $more + ['sku_id' => $id, 'code' => self::cwNo($id), 'name' => $name, 'here' => ['on_hand' => 0, 'allocated' => 0, 'held' => 0, 'incoming' => 0],
            'bond_on_hand' => 45, 'paid_short' => 0, 'packs_waiting' => 0, 'holds_short' => 0, 'deficit' => 0, 'suggest' => 0, 'oldest_waiting_at' => null, 'orders' => [], 'places' => []];
        $all = [$row(1, 'Waited for', ['paid_short' => 5, 'packs_waiting' => 5, 'suggest' => 5, 'holds_short' => 3]), $row(2, 'In a basket', ['holds_short' => 2]), $row(3, 'Below zero', ['deficit' => 4]), $row(4, 'Quiet one', [])];
        BondController::$releaseSource = static function () use (&$all): array {
            return ['bond' => ['id' => 9, 'code' => 'BOND'], 'shown' => true, 'at' => '2026-12-18T10:00:00+00:00', 'items' => $all];
        };
        $page = $web->get('/ui/bond/release');
        self::assertSame(200, $page->status, $page->describe());
        $rows = implode(' | ', self::texts($page, '//main//table/tbody/tr'));
        self::assertStringContainsString('Waited for', $rows);
        self::assertStringContainsString(Words::BOND['holds_short'], $rows, 'its basket is still said beside it');
        self::assertStringContainsString('Below zero', $rows);
        self::assertStringNotContainsString('In a basket', $rows);
        self::assertStringContainsString(Words::say('BOND', 'release_quiet', 2), $page->text(), 'the basket and the quiet one');
        $all = [$all[1]];
        $none = $web->get('/ui/bond/release')->text();
        self::assertStringContainsString(Words::BOND['release_none'], $none);
        self::assertStringContainsString(Words::BOND['release_quiet_one'], $none);
    }

    // ---- CW-1306 and CW-1308 joined (docs/decisions.md BE27) ------------------------------------------------------------------------------------

    /** A place is counted from its row in Places: the new count opens with it chosen. Only one that holds stock, is on, is not split, not being counted. */
    public function testAPlaceIsCountedFromItsRow(): void
    {
        $this->makeBond();
        self::$db->exec("UPDATE app_setting SET value_json = CAST('\"on\"' AS JSON) WHERE setting_key = 'staff.bond_keeper'");
        $ice = $this->allowed('Banana Ice 20mg', 9000);
        $this->putIn($ice, 'A1-2', 4500);
        $this->putIn($ice, 'A2', 1000);
        $doc = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        $of = static fn (UiResponse $r, string $code): array => self::texts($r, '//tr[@id="place-' . self::place($code) . '"]//a[contains(@href, "/ui/bond/counts")]/@href');
        foreach (['stock_controller', 'bond_keeper'] as $role) {
            $web = $this->signIn($this->uiUser($role));
            $places = $web->get('/ui/bond/places');
            self::assertSame(['/ui/bond/counts?place=A1-2#new'], $of($places, 'A1-2'), $role);
            self::assertSame(['Count this place: A1-2'], self::texts($places, '//tr[@id="place-' . self::place('A1-2') . '"]//a[contains(@href, "/ui/bond/counts")]'));
            self::assertSame(["/ui/bond/counts/{$doc}"], $of($places, 'A2'), 'being counted: its sheet, not a new count');
            self::assertSame([[], [], []], [$of($places, 'A1'), $of($places, 'A1-1'), $of($places, 'A3')], 'split; holds nothing');
            $page = $web->get('/ui/bond/counts', ['place' => 'A1-2']);
            self::assertSame(['A1-2'], self::texts($page, '//details[@id="new"]//select[@name="place"]/option[@selected]/@value'));
            self::assertSame(0, self::many($page, '//p[contains(@class, "error")]'));
            foreach (['A2', 'A1', 'Z9', ''] as $no) {
                self::assertSame([], self::texts($web->get('/ui/bond/counts', ['place' => $no]), '//details[@id="new"]//select[@name="place"]/option[@selected]/@value'), "{$no}: nothing chosen");
            }
            self::assertSame(200, $web->send('GET', '/ui/bond/counts', ['place' => ['A1-2']], [])->status, 'a list in the address is no place');
            // the row of Bond stock that says it is being counted leads to the sheet
            self::assertSame(["/ui/bond/counts/{$doc}"], self::texts($web->get('/ui/bond'), '//table[contains(@class, "bond-stock")]//a[contains(@href, "/ui/bond/counts/")]/@href'));
        }
        $web = $this->signIn($this->uiUser('stock_controller'));
        self::assertSame(1, self::many($web->get('/ui/bond/places'), '//tr[@id="place-' . self::place('A1-2') . '"]//summary'), 'its Change stays');
    }

    /** The phone's Count on a Bond page is the bond's count; everywhere else the warehouse's own. */
    public function testThePhonesCountOnABondPageIsTheBonds(): void
    {
        $this->makeBond();
        $count = static fn (UiResponse $r): array => self::texts($r, '//nav[contains(@class, "tabbar")]//a[contains(@href, "/counts")]/@href');
        $web = $this->signIn($this->uiUser('stock_controller'));
        foreach (['/ui/bond', '/ui/bond/places', '/ui/bond/take-outs/new', '/ui/bond/counts'] as $path) {
            self::assertSame(['/ui/bond/counts'], $count($web->get($path)), $path);
        }
        $main = $count($web->get('/ui/stock'));
        self::assertCount(1, $main);
        self::assertStringStartsNotWith('/ui/bond', $main[0]);
        self::assertSame(Words::NAV['count'], self::texts($web->get('/ui/bond'), '//nav[contains(@class, "tabbar")]//a[@href="/ui/bond/counts"]')[0] ?? '');
    }

    /** The bond's count is made final or stopped, as the warehouse's own; "First stock-in" and "History" for what "opening" and "journal" said. */
    public function testTheBondSaysWhatTheWarehouseSays(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $this->putIn($ice, 'A2', 100);
        $id = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        $sheet = $web->get("/ui/bond/counts/{$id}");
        self::assertSame(['Make the count final'], self::texts($sheet, '//form[contains(@class, "bond-count-sheet")]//p[contains(@class, "actions")]/button'));
        self::assertSame(['Stop this sheet', 'Stop this sheet'], self::texts($sheet, '//details[contains(@class, "bond-abandon")]/summary | //details[contains(@class, "bond-abandon")]//button'));
        $done = $web->post("/ui/bond/counts/{$id}/post", ['csrf' => $t, 'version' => '1', 'rows' => '4', 'item_1' => self::cwNo($ice), 'counted_1' => '100']);
        self::assertSame(303, $done->status, $done->describe());
        $chip = '//h1//*[contains(@class, "chip")]';
        $final = $web->get("/ui/bond/counts/{$id}", ['notice' => 'count_posted']);
        self::assertSame(['Final'], self::texts($final, $chip));
        self::assertSame(1, self::many($final, '//dt[.="Made final"]'));
        self::assertStringContainsString('The count is final.', $final->text());
        $two = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        self::assertSame(303, $web->post("/ui/bond/counts/{$two}/abandon", ['csrf' => $t, 'version' => '1', 'reason' => 'wrong place'])->status);
        $stopped = $web->get("/ui/bond/counts/{$two}");
        self::assertSame(['Stopped'], self::texts($stopped, $chip));
        self::assertSame(1, self::many($stopped, '//dt[.="Stopped"]'));
        self::assertEqualsCanonicalizing(['Stopped', 'Final'], self::texts($web->get('/ui/bond/counts'), '//table[contains(@class, "bond-counts")]//*[contains(@class, "chip")]'));
        $items = $web->get('/ui/bond/items');
        self::assertSame(['First stock-in is finished'], self::texts($items, '//select[@name="do"]/option[@value="close"]'));
        self::assertSame(['Not finished'], self::texts($items, '//td[@data-label="First stock-in"]'));
        self::assertSame(['History'], self::texts($web->get('/ui/bond/journal'), '//h1'));
        // the old words are gone from everything the bond says (a word list, not a page: every hint, notice and refusal)
        foreach (['BOND', 'BOND_KIND', 'BOND_STATUS', 'BOND_NOTICE', 'BOND_ERROR', 'BOND_SCAN'] as $list) {
            foreach (constant(Words::class . '::' . $list) as $k => $words) {
                self::assertDoesNotMatchRegularExpression('/\b(abandon\w*|post(ed)? |posted|opening|journal)\b/i', $words, "{$list}.{$k}");
            }
        }
        foreach (Words::AUDIT_ACTION as $k => $words) {
            if (str_starts_with($k, 'bond.')) {
                self::assertDoesNotMatchRegularExpression('/\b(abandon\w*|posted|opening of|journal)\b/i', $words, $k);
            }
        }
        self::assertDoesNotMatchRegularExpression('/opening/i', Words::SETTING['bond.put_in_from_main_until']);
        self::assertSame('History', Words::SEGMENT['bond_journal']);
    }

    // ---- the joined release's fix round (BE28): two checkers, 23 Dec 2026 ----------------------------------------------------------------------

    /** Checker 2, MEDIUM 1: "A1" also listed "Banana 10mg" on B1 and "E2" "Pineapple Ice 20mg": the names are searched with their spaces taken out. */
    public function testAPlaceTypedInASearchIsThatPlaceOnly(): void
    {
        $this->makeBond();
        $this->svc->addBay(self::sys(), 'B', 3, 0, 'the second bay');
        $web = $this->signIn($this->uiUser('stock_controller'));
        foreach (['A1-1' => 'Blue Razz 5mg', 'A1-2' => 'Mr Blue 20mg', 'B1' => 'Strawberry Banana 10mg', 'B2' => 'Pineapple Ice 20mg', 'B3' => 'Pod V2 5mg'] as $code => $name) {
            $sku[$code] = $this->allowed($name, 500);
            $this->putIn($sku[$code], $code, 100);
            $this->svc->takeOut(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $sku[$code], 'place_id' => self::place($code), 'qty' => 5]]);
        }
        $on = static fn (string $path, string $q): array => self::texts($web->get($path, ['q' => $q]), '//main//table/tbody/tr');
        $names = static function (array $rows): array {
            $out = [];
            foreach ($rows as $row) {
                $out[] = preg_match('/Blue Razz|Mr Blue|Banana|Pineapple|Pod V2/', $row, $m) === 1 ? $m[0] : $row;
            }
            sort($out);
            return $out;
        };
        foreach (['A1', 'a1', 'A1-'] as $q) {
            self::assertSame(['Blue Razz', 'Mr Blue'], $names($on('/ui/bond', $q)), "Bond stock, {$q}");
            self::assertSame(['Blue Razz', 'Blue Razz', 'Mr Blue', 'Mr Blue'], $names($on('/ui/bond/journal', $q)), "History, {$q}");
        }
        self::assertSame(['Mr Blue'], $names($on('/ui/bond', 'A1-2')));
        foreach (['/ui/bond', '/ui/bond/by-item', '/ui/bond/put-ins', '/ui/bond/take-outs', '/ui/bond/journal', '/ui/bond/items'] as $path) {
            self::assertSame([], $on($path, 'E2'), "{$path}: a place that is not there finds no name");
            self::assertNotSame([], $on($path, 'V2'), "{$path}: what stands in a name is found as before");
            self::assertNotSame([], $on($path, '20mg'), "{$path}: a strength is a word");
        }
        foreach (['/ui/bond/take-outs.csv' => 'E2', '/ui/bond/journal.csv' => 'E2'] as $file => $q) {
            self::assertStringNotContainsString('Pineapple', $web->get($file, ['q' => $q])->body, $file);
        }
    }

    /** @return array{0: string, 1: list<string>, 2: list<string>} what a refused form says, where the cursor is, the marked line */
    private static function refusal(UiResponse $r): array
    {
        return [implode(' ', self::texts($r, '(//main//p[@role="alert"])[1]')), self::texts($r, '//form[@data-bond-form]//input[@autofocus]/@name'),
            self::texts($r, '//tr[contains(@class, "bond-bad")]//input[starts-with(@name, "item_")]/@name')];
    }

    /** Checker 2, LOW 1 and 2: a move's wrong To put the cursor in From; a full place marked no line and named none. */
    public function testARefusedPlaceIsNamedAndHasTheCursor(): void
    {
        $this->makeBond();
        $this->svc->addBay(self::sys(), 'B', 3, 0, 'the second bay');
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 900);
        $this->putIn($ice, 'A2', 100);
        $this->putIn($ice, 'B1', 50);
        self::$db->exec('UPDATE bond_place SET is_active = 0 WHERE id = ?', [self::place('A3')]);
        $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('B1'));
        $form = static fn (string $path, array $f): UiResponse => $web->post('/ui/bond/' . $path, ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '4'] + $f);
        // line 2 is left empty: the refused one is the form's third
        $move = static fn (string $from, string $to): array => self::refusal($form('moves', ['item_1' => self::cwNo($ice), 'from_1' => 'A2', 'to_1' => 'B2', 'qty_1' => '1',
            'item_3' => self::cwNo($ice), 'from_3' => $from, 'to_3' => $to, 'qty_3' => '5']));
        $says = static fn (string $code, string $place): string => 'Line 3: ' . Words::BOND_ERROR[$code] . ' (' . $place . ')';
        self::assertSame([$says('place_off', 'A3'), ['to_3'], ['item_3']], $move('A2', 'A3'));
        self::assertSame([$says('place_counting', 'B1'), ['to_3'], ['item_3']], $move('A2', 'B1'));
        self::assertSame([$says('place_counting', 'B1'), ['from_3'], ['item_3']], $move('B1', 'A2'));
        self::assertSame([$says('level_has_spots', 'A1'), ['to_3'], ['item_3']], $move('A2', 'A1'));
        self::assertSame(['Line 3: ' . Words::BOND_ERROR['form_place'], ['to_3'], ['item_3']], $move('A2', 'Z9'));
        self::assertSame(['Line 3: ' . Words::BOND_ERROR['form_place'], ['from_3'], ['item_3']], $move('Z9', 'A2'));
        self::assertSame(['Line 3: ' . Words::BOND_ERROR['same_place'], ['to_3'], ['item_3']], $move('A2', 'A2'));
        // a place with one room left: the line where it goes over, not the first one into it
        $skus = [];
        for ($i = 1; $i < BondService::PLACE_ITEMS_MAX; $i++) {
            $skus[] = $this->allowed(sprintf('Flavour %03d', $i), 9);
        }
        $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), array_map(static fn (int $s): array => ['sku_id' => $s, 'place_id' => self::place('B3'), 'qty' => 1], $skus));
        [$last, $over] = [$this->allowed('The last one', 9), $this->allowed('One too many', 9)];
        $full = static fn (string $path, string $box): array => self::refusal($form($path, ['item_1' => self::cwNo($skus[0]), "{$box}_1" => 'B3', 'qty_1' => '1',
            'item_2' => self::cwNo($last), "{$box}_2" => 'B3', 'qty_2' => '1', 'item_4' => self::cwNo($over), "{$box}_4" => 'B3', 'qty_4' => '1'] + ($box === 'to' ? ['from_1' => 'A2', 'from_2' => 'A2', 'from_4' => 'A2'] : ['reason' => 'more of it'])));
        $text = 'Line 4: ' . Words::BOND_ERROR['place_full'] . ' (' . self::cwNo($over) . ' One too many; B3)';
        self::assertSame([$text, ['place_4'], ['item_4']], $full('put-ins', 'place'));
        foreach ([$skus[0], $last, $over] as $s) {
            $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $s, 'place_id' => self::place('A2'), 'qty' => 2]], 'for the move');
        }
        self::assertSame([$text, ['to_4'], ['item_4']], $full('moves', 'to'));
        self::assertSame(0, self::held($over, 'B3'));
    }

    /** Checker 1, 5: 9,999,999 units said "A line is not complete". Checker 2: a barcode read into Units or Counted was cut to 7 figures by the box. */
    public function testTooManyUnitsAreSaidAsThat(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 900);
        $this->putIn($ice, 'A2', 100);
        self::assertStringContainsString(number_format(BondService::MAX_QTY), Words::BOND_ERROR['form_many'], 'the words name the service\'s own number');
        $docs = static fn (): int => (int) self::$db->value('SELECT COUNT(*) FROM bond_doc');
        $n = $docs();
        foreach (['9999999', '1000001', '5056168833440'] as $units) {
            foreach (['take-outs' => ['place_2' => 'A2'], 'put-ins' => ['place_2' => 'A3'], 'moves' => ['from_2' => 'A2', 'to_2' => 'A3']] as $path => $places) {
                $r = $web->post('/ui/bond/' . $path, ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_2' => self::cwNo($ice), 'qty_2' => $units] + $places);
                self::assertSame([422, 'form_many'], [$r->status, $r->errorCode()], "{$path} {$units}: " . $r->describe());
                self::assertSame(['Line 2: ' . Words::BOND_ERROR['form_many'], ['qty_2'], ['item_2']], self::refusal($r), "{$path} {$units}");
                self::assertSame($units, self::attr($r, '//input[@name="qty_2"]', 'value'), 'as it was typed');
            }
        }
        foreach (['take-outs', 'put-ins', 'moves'] as $path) {
            self::assertGreaterThanOrEqual(14, (int) self::attr($web->get("/ui/bond/{$path}/new"), '//input[@name="qty_1"]', 'maxlength'), "{$path}: a barcode is never cut to a number of units");
        }
        self::assertSame($n, $docs());
        $id = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        self::assertGreaterThanOrEqual(14, (int) self::attr($web->get("/ui/bond/counts/{$id}"), '//input[@name="counted_1"]', 'maxlength'));
        foreach (['9999999', '5056168833440'] as $units) {
            $r = $web->post("/ui/bond/counts/{$id}/post", ['csrf' => $t, 'version' => '1', 'rows' => '4', 'item_1' => self::cwNo($ice), 'counted_1' => $units, 'reason_1' => 'as read']);
            self::assertSame([422, 'form_many'], [$r->status, $r->errorCode()], $r->describe());
            self::assertSame($units, self::attr($r, '//input[@name="counted_1"]', 'value'));
        }
        self::assertSame(100, self::held($ice, 'A2'));
    }

    /** Checker 1, 4: the browser's Back, a line more, Take out: refused; pressed again it booked the first line a second time. */
    public function testAFormThatMadeARecordNeverMakesAnother(): void
    {
        $this->makeBond();
        $this->svc->addBay(self::sys(), 'B', 3, 0, 'the second bay');
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 900);
        $this->putIn($ice, 'A2', 100);
        $this->putIn($ice, 'A1-1', 100);
        foreach (['take-outs' => [['place_1' => 'A2'], ['place_2' => 'A1-1'], 'Another take-out'], 'put-ins' => [['place_1' => 'A3'], ['place_2' => 'B1'], 'Another put-in'],
            'moves' => [['from_1' => 'A2', 'to_1' => 'A1-2'], ['from_2' => 'A1-1', 'to_2' => 'A1-2'], 'Another move']] as $path => [$one, $two, $another]) {
            $key = bin2hex(random_bytes(16));
            $first = ['csrf' => $t, 'form_key' => $key, 'rows' => '3', 'item_1' => self::cwNo($ice), 'qty_1' => '9'] + $one;
            $made = $web->post('/ui/bond/' . $path, $first);
            self::assertSame(303, $made->status, $made->describe());
            $at = strtok((string) $made->location(), '?');
            $docs = (int) self::$db->value('SELECT COUNT(*) FROM bond_doc');
            $number = (string) self::$db->value('SELECT number FROM bond_doc WHERE form_key = ?', [$key]);
            $more = $first + ['item_2' => self::cwNo($ice), 'qty_2' => '4'] + $two;
            for ($press = 1; $press <= 3; $press++) {
                $r = $web->post('/ui/bond/' . $path, $more);
                self::assertSame([422, 'form_used'], [$r->status, $r->errorCode()], "{$path}, press {$press}: " . $r->describe());
                self::assertSame(Words::BOND_ERROR['form_used'], self::refusal($r)[0]);
                self::assertSame([$number, $another], self::texts($r, '//p[contains(@class, "bond-saved")]/a'), 'the record it made, and a new form');
                self::assertSame([$at, "/ui/bond/{$path}/new"], self::texts($r, '//p[contains(@class, "bond-saved")]/a/@href'));
                $more = ['form_key' => $r->form('/ui/bond/' . $path)['form_key'] ?? ''] + $more; // what the page sends when it is pressed again
            }
            self::assertSame($docs, (int) self::$db->value('SELECT COUNT(*) FROM bond_doc'), "{$path}: nothing booked twice");
            self::assertSame($at, strtok((string) $web->post('/ui/bond/' . $path, $first)->location(), '?'), 'the same form as it was: its first answer, as before');
            $new = $web->post('/ui/bond/' . $path, ['form_key' => bin2hex(random_bytes(16)), 'csrf' => $t, 'rows' => '3', 'item_2' => self::cwNo($ice), 'qty_2' => '4'] + $two);
            self::assertSame(303, $new->status, 'a new form books the line that was left: ' . $new->describe());
        }
    }

    /** Checker 1, 6: a count sheet that came back refused had the cursor nowhere. The line is the sheet's, also with an empty one before it. */
    public function testARefusedCountSheetHasTheCursorWhereTheAnswerIsNeeded(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 403);
        $cola = $this->allowed('Cola 5mg', 40);
        $not = $this->item('strict', 5, 'Not allowed 10mg');
        $this->putIn($ice, 'A2', 100);
        $id = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        $send = static function (array $f) use ($web, $t, $id, $ice): array {
            $r = $web->post("/ui/bond/counts/{$id}/post", $f + ['csrf' => $t, 'version' => '1', 'rows' => '4', 'item_1' => self::cwNo($ice), 'counted_1' => '100']);
            return [$r->errorCode(), implode(' ', self::texts($r, '(//main//p[@role="alert"])[1]')), self::texts($r, '//form[contains(@class, "bond-count-sheet")]//input[@autofocus]/@name')];
        };
        $say = static fn (string $code, int $line): string => "Line {$line}: " . Words::BOND_ERROR[$code];
        self::assertSame(['reason_required', $say('reason_required', 1), ['reason_1']], $send(['counted_1' => '99']));
        self::assertSame(['bad_reason', Words::BOND_ERROR['bad_reason']], array_slice($send(['counted_1' => '99', 'reason_1' => 'x']), 0, 2));
        self::assertSame(['form_counted', $say('form_counted', 1), ['counted_1']], $send(['counted_1' => '9x']));
        self::assertSame(['form_counted', $say('form_counted', 3), ['counted_3']], $send(['item_3' => self::cwNo($cola)]));
        self::assertSame(['form_item', $say('form_item', 3), ['item_3']], $send(['item_3' => 'nothing like it', 'counted_3' => '2']));
        self::assertSame(['item_twice', $say('item_twice', 3), ['item_3']], $send(['item_3' => self::cwNo($ice), 'counted_3' => '2']));
        // the service counts the lines it was given (line 2 is empty): the sheet's own number is said, and has the cursor
        self::assertSame(['reason_required', $say('reason_required', 3), ['reason_3']], $send(['item_3' => self::cwNo($cola), 'counted_3' => '2']));
        self::assertSame(['not_admitted', $say('not_admitted', 3), ['item_3']], $send(['item_3' => self::cwNo($not), 'counted_3' => '2', 'reason_3' => 'found here']));
        self::assertSame(100, self::held($ice, 'A2'));
    }

    // ---- the outside review (BE29), 23 Dec 2026 ------------------------------------------------------------------------------------------------

    /** The outside review, 5: "CW-12-34" and More lines (or a refusal) wrote CW-000012 in the box; the next Save booked it. */
    public function testWhatIsNoItemStaysAsItWasTypedAndBooksNothing(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $ice = $this->allowed('Banana Ice 20mg', 900);
        $this->putIn($ice, 'A2', 100);
        $docs = static fn (): int => (int) self::$db->value('SELECT COUNT(*) FROM bond_doc');
        $n = $docs();
        $v = new BondViews(self::$db);
        $no = self::cwNo($ice);
        foreach (["CW-{$ice}-34", "{$no}-34", "{$no}/2", "{$no}.5", "{$no}x", "{$no}9", "CW-{$ice}", 'CW-0' . substr($no, 3), "CW-{$ice} Banana", "{$no},"] as $typed) {
            self::assertNull($v->skuFromText($typed), $typed);
            foreach (['put-ins' => ['place_1' => 'A3'], 'take-outs' => ['place_1' => 'A2'], 'moves' => ['from_1' => 'A2', 'to_1' => 'A3']] as $path => $at) {
                $sent = ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_1' => $typed, 'qty_1' => '5'] + $at;
                $more = $web->post('/ui/bond/' . $path, ['action' => 'more'] + $sent);
                self::assertSame($typed, self::attr($more, '//input[@name="item_1"]', 'value'), "{$path}, More lines: as it was typed");
                self::assertSame('', self::texts($more, '//span[@data-bond-of]')[0] ?? null, 'and no figure of another item');
                $r = $web->post('/ui/bond/' . $path, $sent);
                self::assertSame([422, 'form_item'], [$r->status, $r->errorCode()], "{$path} {$typed}: " . $r->describe());
                self::assertSame($typed, self::attr($r, '//input[@name="item_1"]', 'value'), "{$path}, refused: as it was typed");
            }
        }
        self::assertSame($n, $docs());
        $id = $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place('A2'))['doc_id'];
        self::assertSame('form_item', $web->post("/ui/bond/counts/{$id}/post", ['csrf' => $t, 'version' => '1', 'rows' => '4', 'item_1' => "{$no}-34", 'counted_1' => '100'])->errorCode());
        $new = $this->item('strict', 5, 'Not allowed yet 10mg');
        self::assertSame('form_item', $web->post('/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'item' => self::cwNo($new) . '-34'])->errorCode());
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM bond_item WHERE sku_id = ?', [$new]));
        // written whole it is the item, with or without its name, in small letters too: named in full, as before
        foreach ([$no, strtolower($no), "{$no} Banana Ice 20mg", "{$no}\u{a0}Banana Ice"] as $typed) {
            self::assertSame($ice, $v->skuFromText($typed), $typed);
            $more = $web->post('/ui/bond/put-ins', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'action' => 'more', 'rows' => '3', 'item_1' => $typed, 'place_1' => 'A3', 'qty_1' => '5']);
            self::assertSame("{$no} Banana Ice 20mg", self::attr($more, '//input[@name="item_1"]', 'value'), $typed);
        }
    }

    /** The outside review, 10: more than the paid orders are short of marked line 1 and its product, not the line that goes over it. */
    public function testATakeOutOverThePaidShortageMarksTheLineThatGoesOver(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $ice = $this->allowed('Banana Ice 20mg', 20);
        $this->putIn($ice, 'A2', 10);
        $this->putIn($ice, 'A3', 10);
        $this->listing($site, 'V1', $ice);
        $this->ok($this->commit($site, 'R-1', [self::line('V1', 'u1', 'u2', 'u3', 'u4', 'u5', 'u6', 'u7', 'u8')], 'unreserved'));
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $send = static fn (array $f): UiResponse => $web->post('/ui/bond/take-outs', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'release' => '1', 'rows' => '3'] + $f);
        $two = ['item_1' => self::cwNo($ice), 'place_1' => 'A2', 'qty_1' => '5', 'item_3' => self::cwNo($ice), 'place_3' => 'A3', 'qty_3' => '5'];
        $r = $send($two);
        self::assertSame([409, 'over_shortage'], [$r->status, $r->errorCode()], $r->describe());
        self::assertSame([['qty_3'], ['item_3']], array_slice(self::refusal($r), 1), 'five and five, eight are short: the second five go over it');
        self::assertSame([['qty_1'], ['item_1']], array_slice(self::refusal($send(['qty_1' => '9'] + $two)), 1), 'the first line alone is over');
        self::assertSame(303, $send(['qty_3' => '3'] + $two)->status, 'eight are taken');
    }

    /** The outside review, 11: the places were cut at 200 before they were counted: "and 196 more" for an item on 201 of them. */
    public function testEveryPlaceOfAnItemIsCounted(): void
    {
        $this->makeBond();
        $this->svc->addBay(self::sys(), 'B', 3, 70, 'many places');
        $ice = $this->allowed('Banana Ice 20mg', 500);
        self::$db->exec("INSERT INTO bond_stock (place_id, sku_id, qty) SELECT id, ?, 1 FROM bond_place WHERE parent_id IS NOT NULL AND code LIKE 'B%' ORDER BY sort_key LIMIT 205", [$ice]);
        $page = $this->signIn($this->uiUser('stock_controller'))->get("/ui/items/{$ice}");
        self::assertSame(['B1-1, B1-2, B1-3, B1-4 ' . Words::say('BOND', 'more_items', 201)], self::texts($page, '//div[contains(@class, "item-bond")]/p[@class="step-sub"]'));
        self::$db->exec('DELETE FROM bond_stock WHERE sku_id = ?', [$ice]); // (written past the service: no record behind them)
    }

    /** The outside review, 12: By item offered "Take out" for an item whose only place is being counted: a form with no place to choose. */
    public function testByItemSaysBeingCountedWhenNothingCanLeaveIt(): void
    {
        $this->makeBond();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $ice = $this->allowed('Banana Ice 20mg', 900);
        $cola = $this->allowed('Cola 5mg', 90);
        $this->putIn($ice, 'A2', 100);
        $this->putIn($cola, 'A3', 9);
        $this->putIn($cola, 'A1-1', 9);
        $sheet = fn (string $code): int => $this->svc->openCount(self::sys(), bin2hex(random_bytes(16)), self::place($code))['doc_id'];
        $does = static function () use ($web): array {
            $r = $web->get('/ui/bond/by-item');
            return array_combine(self::texts($r, '//td[contains(@class, "bond-do")]/preceding-sibling::th/text()[1]'), self::texts($r, '//td[contains(@class, "bond-do")]/a/@href'));
        };
        $new = '/ui/bond/take-outs/new?sku=';
        self::assertSame(['Banana Ice 20mg' => $new . $ice, 'Cola 5mg' => $new . $cola], $does());
        $of = [$sheet('A2'), $sheet('A3')];
        self::assertSame(['Banana Ice 20mg' => '/ui/bond/counts/' . $of[0], 'Cola 5mg' => $new . $cola], $does(), 'its only place is being counted; the other one has a place left');
        self::assertSame([Words::BOND['being_counted']], self::texts($web->get('/ui/bond/by-item'), '//td[contains(@class, "bond-do")]/a[starts-with(@href, "/ui/bond/counts/")]'));
        $of[] = $sheet('A1-1');
        self::assertStringStartsWith('/ui/bond/counts/', $does()['Cola 5mg'], 'both its places are being counted');
        self::assertSame(3, count($of));
    }
}
