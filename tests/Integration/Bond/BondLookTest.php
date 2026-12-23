<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondService;
use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\BondController;
use CW\Ui\Words;

/**
 * CW-1279 look + duty round (the lead's Chrome check on the practice site, 18 Dec 2026; docs/decisions.md BW64-): the Bond pages on the house's
 * own parts, as served through the real /ui kernel.
 *
 *   LOOK-1 (the owner)  every fold of the bond is the house fold, one frame: its summary fills its box (Change, Correct, Abandon, Add to row)
 *   LOOK-2              a record form is the house's lines form: as wide as the page, the lines a doc-lines table, units right under a right heading
 *   LOOK-3              "Not known" is one cell style: the ml's and the duty's alike
 *   LOOK-4              one way in: Bond counts' form opens only for a refused form; a refused new record draws no "+ New" on the form itself
 *   LOOK-5              the count sheet is the same lines form: its Reason boxes in a table as wide as the page
 *   LOOK-8              the HMRC page's totals are the report's figure tiles inside its paper, the warning under them
 *   UX-1                the stock records' forms never offer the bonded warehouse (the Bond pages are its only way in)
 *   DUTY-1              an admitted item with ml owes duty on what leaves the bond, whatever its card's duty answer; no ml: not known
 */
final class BondLookTest extends KernelUiTestCase
{
    private BondService $svc;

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

    private static function xp(UiResponse $r): \DOMXPath
    {
        return new \DOMXPath($r->dom());
    }

    /** @return list<string> the trimmed texts of what $query finds */
    private static function texts(UiResponse $r, string $query): array
    {
        $out = [];
        foreach (self::xp($r)->query($query) ?: [] as $n) {
            $text = trim((string) preg_replace('/\s+/u', ' ', (string) $n->textContent));
            if ($text !== '') {
                $out[] = $text;
            }
        }
        return $out;
    }

    /** The bond and bay A (three levels: A1, A2, A3; CW-1283, was row A of one shelf of three levels A1-01 .. A1-03). @return int the bond's warehouse id */
    private function makeBond(): int
    {
        $id = $this->svc->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $this->svc->addBay(self::sys(), 'A', 3, 0, 'the first bay');
        return $id;
    }

    /** An admitted item with $here units here, and its card when one is given. */
    private function admitted(int $here, string $name, ?array $card = null): int
    {
        $sku = $this->item('strict', $here, $name . ' ' . bin2hex(random_bytes(2)));
        if ($card !== null) {
            (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $sku, 0, $card);
        }
        $this->svc->admit(self::sys(), $sku);
        return $sku;
    }

    private function putIn(int $sku, string $code, int $qty): void
    {
        $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $sku, 'place_id' => self::place($code), 'qty' => $qty]]);
    }

    /** @return array{doc_id: int} */
    private function takeOut(int $sku, string $code, int $qty): array
    {
        return $this->svc->takeOut(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $sku, 'place_id' => self::place($code), 'qty' => $qty]]);
    }

    /** @return array<string, mixed> the record's one line */
    private static function bondLine(int $docId): array
    {
        return self::$db->one('SELECT CAST(liquid_ml AS CHAR) AS liquid_ml, duty_liable, pence_per_ml, duty_pence, trial FROM bond_line WHERE doc_id = ?', [$docId])
            ?? self::fail("no line of {$docId}");
    }

    /** The head's "+ New ..." buttons (the page's create action, beside its title). @return list<string> */
    private static function headNew(UiResponse $r): array
    {
        return self::texts($r, '//main//header[contains(@class, "page-head")]//a[contains(@class, "btn") and contains(@class, "primary")]');
    }

    public function testAnAdmittedItemOwesDutyOnItsMlWhateverItsCardsDutyAnswer(): void
    {
        $this->makeBond();
        // Every nic salt card on live says "Vaping duty applies: No" (the owner's 16 Dec default for Goods In); in the bond every admitted item is a
        // vaping liquid that owes duty when it leaves: the card's ml decides, not its duty answer (DUTY-1, BW64)
        $salt = $this->admitted(300, 'Elux Nic Salt Mr Blue 10mg', ['product_type' => 'nic salt', 'liquid_ml' => '10', 'nicotine_mg' => '10', 'duty_liable' => 'no']);
        $noMl = $this->admitted(20, 'Elux Nic Salt Cola 10mg', ['product_type' => 'nic salt', 'duty_liable' => 'no']);
        $bare = $this->admitted(20, 'Hayati Pro Max no card');
        $this->putIn($salt, 'A1', 250);
        $this->putIn($noMl, 'A2', 10);
        $this->putIn($bare, 'A3', 10);
        self::assertSame(1, (int) self::bondLine((int) self::$db->value("SELECT id FROM bond_doc WHERE kind = 'put_in' ORDER BY id LIMIT 1"))['duty_liable'],
            'the put-in\'s snapshot says the item is duty-liable too (no duty on a put-in)');

        // Before bond.duty_from (1 Apr 2027): 100 x 10 ml x 22p = £220.00, a trial
        $trial = $this->takeOut($salt, 'A1', 100);
        $l = self::bondLine($trial['doc_id']);
        self::assertSame(['10.0', 1, 22, 22000, 1], [(string) $l['liquid_ml'], (int) $l['duty_liable'], (int) $l['pence_per_ml'], (int) $l['duty_pence'], (int) $l['trial']]);
        // From bond.duty_from: owed
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-26') WHERE setting_key = 'bond.duty_from'");
        $owed = $this->takeOut($salt, 'A1', 100);
        $l = self::bondLine($owed['doc_id']);
        self::assertSame([1, 22000, 0], [(int) $l['duty_liable'], (int) $l['duty_pence'], (int) $l['trial']]);
        // No ml on the card (whatever its answer, or no card at all): its duty is not known, never "no duty"
        foreach ([$noMl => 'A2', $bare => 'A3'] as $sku => $code) {
            $l = self::bondLine($this->takeOut($sku, $code, 1)['doc_id']);
            self::assertNull($l['duty_pence'], 'no ml, no duty worked out');
            self::assertNull($l['liquid_ml']);
            self::assertSame('unknown', BondController::dutyState(['duty_liable' => $l['duty_liable'] === null ? null : (int) $l['duty_liable'] === 1, 'ml' => null,
                'duty_pence' => null, 'trial' => (int) $l['trial'] === 1]));
        }
        // A correction copies its line (BW34): what it gives back is the line's own duty
        $lineId = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$trial['doc_id']]);
        $c = $this->svc->correct(self::sys(), bin2hex(random_bytes(16)), $lineId, 10, 'ten were counted twice');
        $l = self::bondLine($c['doc_id']);
        self::assertSame([1, -2200, 1], [(int) $l['duty_liable'], (int) $l['duty_pence'], (int) $l['trial']]);

        // The pages: the take-out shows 1,000.0 ml and £220.00 (trial), the HMRC page owes £220.00 and keeps £198.00 as the trial's
        $web = $this->signIn($this->uiUser('stock_controller'));
        $rec = $web->get('/ui/bond/take-outs/' . $trial['doc_id']);
        self::assertSame(200, $rec->status, $rec->describe());
        self::assertSame(['1,000.0'], self::texts($rec, '//table[contains(@class, "bond-lines-table")]//td[@data-label="' . Words::BOND['col_ml'] . '"]'));
        $duty = '//table[contains(@class, "bond-lines-table")]//td[@data-label="' . Words::BOND['col_duty'] . '"]';
        self::assertSame(['£220.00'], self::texts($rec, $duty . '/text()'));
        self::assertSame([Words::BOND_DUTY['trial']], self::texts($rec, $duty . '/span[@class="o-sub"]'));
        $hmrc = $web->get('/ui/bond/take-outs');
        $figs = self::texts($hmrc, '//article[contains(@class, "rp-paper")]//section[contains(@class, "rp-figs")]/div[contains(@class, "doc-step")]/p[contains(@class, "doc-step-big")]');
        self::assertSame(['5', '192', '1,900.0', '£220.00', '£198.00'], $figs, 'lines, units out, ml out, duty owed, trial duty');
    }

    public function testTheBondPagesAreTheHousesFoldsFormsAndReport(): void
    {
        $this->makeBond();
        $known = $this->admitted(100, 'Elux Mr Blue 10mg', ['product_type' => 'e-liquid', 'liquid_ml' => '10', 'nicotine_mg' => '10', 'duty_liable' => 'yes']);
        $unknown = $this->admitted(100, 'Elux no card');
        $this->putIn($known, 'A1', 40);
        $this->putIn($unknown, 'A2', 40);
        $out = $this->takeOut($unknown, 'A2', 5);
        $this->takeOut($known, 'A1', 2);
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);

        // LOOK-1: every fold of the bond's pages is the house fold: one frame, its summary fills it (no button drawn inside a second box)
        $places = $web->get('/ui/bond/places');
        $items = $web->get('/ui/bond/items');
        $record = $web->get('/ui/bond/take-outs/' . $out['doc_id']);
        foreach (['places' => $places, 'items' => $items, 'record' => $record] as $what => $page) {
            self::assertSame(200, $page->status, $page->describe());
            self::assertSame(0, self::xp($page)->query('//main//details[contains(concat(" ", normalize-space(@class), " "), " fold ")]/summary[@class]')->length,
                "{$what}: a fold's summary is the fold's own header, not a button inside it");
        }
        self::assertCount(3, self::texts($places, '//table[contains(@class, "bond-places-table")]//details[contains(@class, "fold")]/summary[starts-with(normalize-space(.), "'
            . Words::BOND['change'] . '")]'), 'one Change a place, the fold\'s own header');
        self::assertSame([Words::say('BOND', 'grow_bay', 'A')], self::texts($places, '//section[contains(@class, "bond-bay")]/details[contains(@class, "fold")]/summary'));
        self::assertCount(2, self::texts($items, '//table[contains(@class, "bond-items")]//details[contains(@class, "fold")]/summary'));
        // CW-1306 (BE15): a small "Correct" at the end of the line's own row, no longer a bar of its own under it
        self::assertSame([Words::BOND['correct'] . ' ' . Words::say('BOND', 'line_of', 1, (string) self::$db->value('SELECT name FROM sku WHERE id = ?', [$unknown]))],
            self::texts($record, '//table[contains(@class, "bond-lines-table")]//td[contains(@class, "bond-do")]/details[contains(@class, "fold")]/summary'));

        // LOOK-2: the record forms are the house's lines form: as wide as the page, a doc-lines table, units right under a right heading
        foreach (['put-ins', 'take-outs', 'moves'] as $path) {
            $form = $web->get('/ui/bond/' . $path . '/new');
            $action = '/ui/bond/' . $path;
            $xp = self::xp($form);
            self::assertSame(1, $xp->query('//main//section[contains(@class, "doc-lines-box")]/form[contains(@class, "stock-lines")][@action="' . $action . '"]')->length,
                "{$path}: the lines form as wide as the page");
            self::assertSame(1, $xp->query('//form[@action="' . $action . '"]//table[contains(@class, "stack") and contains(@class, "doc-lines")]')->length, "{$path}: the house's lines table");
            self::assertSame([Words::BOND['col_units']], self::texts($form, '//form[@action="' . $action . '"]//thead//th[contains(@class, "num")]'), "{$path}: Units is the number heading");
            $qty = $xp->query('//form[@action="' . $action . '"]//input[starts-with(@name, "qty_")]');
            self::assertSame(BondController::FORM_LINES, $qty->length);
            foreach ($qty as $in) {
                self::assertInstanceOf(\DOMElement::class, $in);
                self::assertSame('short', $in->getAttribute('class'), "{$path}: a units box is the house's short number box");
                self::assertStringContainsString('num', (string) ($in->parentNode instanceof \DOMElement ? $in->parentNode->getAttribute('class') : ''), "{$path}: in its number cell");
            }
            self::assertSame(1, $xp->query('//form[@action="' . $action . '"]/fieldset[contains(@class, "doc-grid")]//input[@name="note"]')->length,
                "{$path}: the note in the form's fields grid under the lines");
            self::assertSame([], self::headNew($form), "{$path}: the new form draws no create button");
        }
        // CW-1306 (BE11): the reason is asked only when the server needs one: a second put-in of an item on a level brings the box, beside the note
        self::assertSame(0, self::xp($web->get('/ui/bond/put-ins/new'))->query('//input[@name="reason"]')->length);
        $again = $web->post('/ui/bond/put-ins', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '3', 'item_1' => sprintf('CW-%06d', $known), 'place_1' => 'A1', 'qty_1' => '1']);
        self::assertSame('reason_required', $again->errorCode(), $again->describe());
        self::assertSame(1, self::xp($again)->query('//form[@action="/ui/bond/put-ins"]/fieldset[contains(@class, "doc-grid")]//input[@name="reason"]')->length);

        // LOOK-3: "Not known" is one cell style: the ml's and the duty's alike, the page's own size (not the small line under a figure)
        foreach (['record' => $record, 'hmrc' => $web->get('/ui/bond/take-outs')] as $what => $page) {
            self::assertSame(0, self::xp($page)->query('//td//span[contains(@class, "o-sub")][normalize-space(.)="' . Words::BOND_DUTY['unknown'] . '"]')->length,
                "{$what}: no small \"Not known\"");
            self::assertSame([Words::BOND['ml_unknown'], Words::BOND_DUTY['unknown']], self::texts($page, '//tr[td//span[@class="muted"]]/td[@data-label="'
                . Words::BOND['col_ml'] . '" or @data-label="' . Words::BOND['col_duty'] . '"]/span[@class="muted"]'), "{$what}: the ml and the duty alike");
        }

        // LOOK-4: one way in. Bond counts: "+ New bond count" in the head, its form closed (opened only for a refused form)
        $counts = $web->get('/ui/bond/counts');
        self::assertSame([Words::NEW['bond_counts']], self::headNew($counts));
        self::assertSame(0, self::xp($counts)->query('//details[@id="new"][@open]')->length, 'the count form waits for "+ New bond count"');
        $refused = $web->post('/ui/bond/counts', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'place' => 'Z9-99']);
        self::assertSame(422, $refused->status, $refused->describe());
        self::assertSame(1, self::xp($refused)->query('//details[@id="new"][@open]')->length, 'a refused form opens with its error');
        // ... and a refused new take-out is the form again, with no "+ New take-out" on it
        $form = $web->get('/ui/bond/take-outs/new')->form('/ui/bond/take-outs');
        $bad = $web->post('/ui/bond/take-outs', ['csrf' => $t, 'form_key' => $form['form_key'], 'rows' => $form['rows'], 'item_1' => 'CW-999999', 'place_1' => 'A1', 'qty_1' => '1']);
        self::assertSame(422, $bad->status, $bad->describe());
        self::assertTrue($bad->hasForm('/ui/bond/take-outs'));
        self::assertSame([], self::headNew($bad), 'the refused form draws no "+ New take-out"');

        // LOOK-5: the count sheet is the same lines form: as wide as the page, the counted boxes short numbers, the reasons in their own cells
        $cf = $counts->form('/ui/bond/counts');
        $open = $web->post('/ui/bond/counts', ['csrf' => $t, 'form_key' => $cf['form_key'], 'place' => 'A1']);
        self::assertSame(303, $open->status, $open->describe());
        $id = (int) basename((string) parse_url((string) $open->location(), PHP_URL_PATH));
        $sheet = $web->get('/ui/bond/counts/' . $id);
        $sx = self::xp($sheet);
        $post = '/ui/bond/counts/' . $id . '/post';
        self::assertSame(1, $sx->query('//main//section[contains(@class, "doc-lines-box")]/form[contains(@class, "stock-lines")][@action="' . $post . '"]')->length);
        self::assertSame(1, $sx->query('//form[@action="' . $post . '"]//table[contains(@class, "stack") and contains(@class, "doc-lines")]')->length);
        $counted = $sx->query('//form[@action="' . $post . '"]//td[contains(@class, "num")]/input[starts-with(@name, "counted_")][@class="short"]')->length;
        self::assertSame($sx->query('//form[@action="' . $post . '"]//input[starts-with(@name, "counted_")]')->length, $counted, 'every counted box a short number');
        self::assertGreaterThan(0, $counted);
        self::assertSame(0, $sx->query('//form[@action="' . $post . '"]//td[contains(@class, "num")]/input[starts-with(@name, "reason_")]')->length, 'a reason is no number');
        self::assertSame([Words::BOND['count_abandon']], self::texts($sheet, '//details[contains(@class, "fold") and contains(@class, "bond-abandon")]/summary'));
        self::assertSame(0, $sx->query('//main//details[contains(concat(" ", normalize-space(@class), " "), " fold ")]/summary[@class]')->length, 'sheet: the house fold');

        // LOOK-8: the HMRC page's totals are the report's figure tiles inside its paper, in one row under its head, the warning under them
        $hmrc = $web->get('/ui/bond/take-outs');
        $hx = self::xp($hmrc);
        $paper = '//main//article[contains(@class, "rp-paper")]';
        self::assertSame([Words::BOND['hmrc_title']], self::texts($hmrc, $paper . '/div[@class="rp-paper-head"]/p[@class="rp-name"]'), 'the report\'s own head');
        self::assertSame([Words::BOND['fig_lines'], Words::BOND['fig_units'], Words::BOND['fig_ml'], Words::BOND['fig_owed'], Words::BOND['fig_trial']],
            self::texts($hmrc, $paper . '/section[contains(@class, "doc-progress") and contains(@class, "rp-figs") and contains(@class, "rp-keep")]/div[contains(@class, "doc-step")]/p[@class="doc-step-label"]'));
        self::assertSame(1, $hx->query($paper . '/div[@class="rp-paper-head"]/following-sibling::*[1][self::section[contains(@class, "rp-figs")]]')->length, 'the tiles right under the head');
        self::assertSame([Words::say('BOND', 'duty_unknown_lines', 1)], self::texts($hmrc, $paper . '/section[contains(@class, "rp-figs")]/following-sibling::*[1][self::p[contains(@class, "error")]]'),
            'the warning under the tiles');
        self::assertSame(0, $hx->query($paper . '//dl')->length, 'no list of figures of its own');
    }

    public function testTheStockRecordsFormsNeverOfferTheBondedWarehouse(): void
    {
        $bond = $this->makeBond();
        $main = (int) self::$db->value("SELECT id FROM warehouse WHERE code = 'MAIN'");
        // What the hand-overs', take-backs' and repacks' forms need before they draw (a trade customer, a shop unit, a pack)
        self::$db->insert("INSERT INTO counterparty (kind, name, vat_code, created_actor) VALUES ('trade', 'Look Trade Ltd', 'S', 'test')");
        self::$db->insert("INSERT INTO counterparty (kind, name, vat_code, created_actor) VALUES ('unit', 'Look Shop Unit', 'S', 'test')");
        (new \CW\Items\Packs(self::$db))->create($this->staffUser('mapping_lead'), $this->item('legacy', 0, 'Box of 10'), $this->item('legacy', 0, 'Single'), 10);
        $web = $this->signIn($this->uiUser(['stock_controller', 'purchasing_desk']));
        // Stock in, stock out, transfers, releases (their drawers), the quick adjustment, supplier returns, hand-overs and take-backs, repacks and
        // Items to count: posting there refuses the bond (B1, BondGuard), so none offers it (UX-1, BW67)
        foreach (['/ui/stock/in', '/ui/stock/out', '/ui/stock/transfers', '/ui/stock/releases', '/ui/stock/adjustments/new', '/ui/purchasing/returns',
            '/ui/stock/handovers', '/ui/stock/handovers/takeback', '/ui/stock/repack', '/ui/stock/counts'] as $path) {
            $page = $web->get($path);
            self::assertSame(200, $page->status, $path . ' ' . $page->describe());
            $xp = self::xp($page);
            self::assertGreaterThan(0, $xp->query('//select[contains(@name, "warehouse")]/option[@value="' . $main . '"]')->length, "{$path}: the warehouse here is offered");
            self::assertSame(0, $xp->query('//select[contains(@name, "warehouse")]/option[@value="' . $bond . '"]')->length, "{$path}: the bond is not");
        }
    }
}
