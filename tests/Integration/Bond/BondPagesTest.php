<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Catalogue\ItemCards;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\BondController;
use CW\Ui\Words;

/**
 * CW-1279 B3 (PLAN s8, s9, s18; docs/decisions.md BW27-BW33): the Bond pages through the real /ui kernel, as the stock controller works them:
 * the bond and its places (a bay in one action, rename, split, labels; CW-1283: bays A1 / A1-1), an admitted item, the one-page record forms (one record per form: the
 * same form sent twice makes one), the HMRC page (trial duty on the line, rounded once: 10 x 1.2 ml x 22p = 264p), a correction, the journal,
 * a count (blind; a difference comes back for its reason; posted; another abandoned), the release list and the shops' switch through their
 * sources. No prices or costs on any page.
 */
final class BondPagesTest extends KernelUiTestCase
{
    protected function tearDown(): void
    {
        BondController::$releaseSource = null;
        BondController::$switchService = null;
        parent::tearDown();
    }

    /** An item with $here units here and its card: an e-liquid of $ml ml, duty-liable. @return array{id: int, code: string, text: string} */
    private function bondItem(int $here, string $ml = '1.2'): array
    {
        $sku = $this->item('strict', $here, 'Elux Mr Blue 10mg ' . bin2hex(random_bytes(2)));
        (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $sku, 0,
            ['product_type' => 'e-liquid', 'liquid_ml' => $ml, 'nicotine_mg' => '10', 'duty_liable' => 'yes']);
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$sku]);
        return ['id' => $sku, 'code' => $code, 'text' => $code . ' ' . (string) self::$db->value('SELECT name FROM sku WHERE id = ?', [$sku])];
    }

    private static function place(string $code): int
    {
        return (int) (self::$db->value('SELECT id FROM bond_place WHERE code = ?', [$code]) ?? self::fail("no place {$code}"));
    }

    private static function held(string $code, int $sku): int
    {
        return (int) (self::$db->value('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ?', [self::place($code), $sku]) ?? 0);
    }

    private static function formKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** A PDF's text: its content streams, inflated (the pages' PDF is compressed), in the file's order (page by page). */
    private static function pdfText(string $pdf): string
    {
        self::assertStringStartsWith('%PDF-', $pdf);
        preg_match_all('#/Length (\d+)>>\nstream\n#', $pdf, $m, PREG_OFFSET_CAPTURE);
        $out = '';
        foreach ($m[0] as $i => [$head, $at]) {
            $stream = substr($pdf, $at + strlen($head), (int) $m[1][$i][0]);
            $plain = @gzuncompress($stream);
            $out .= ($plain === false ? $stream : $plain) . "\n";
        }
        self::assertNotSame('', $out, 'the PDF has its content streams');
        return $out;
    }

    private function posted(KernelBrowser $web, string $path, array $fields): UiResponse
    {
        $r = $web->post($path, $fields);
        self::assertSame(303, $r->status, "{$path}: " . $r->describe() . ' ' . implode(' | ', self::$log));
        return $r;
    }

    public function testTheStockControllerSetsUpAndWorksTheBondThroughThePages(): void
    {
        $controller = $this->uiUser('stock_controller');
        $web = $this->signIn($controller);
        $t = $this->token($web);
        self::assertStringContainsString(Words::BOND['no_bond'], $web->get('/ui/bond')->text());

        // The bond and its places: a bay in one action (its levels), the next free bay offered; a bay twice refused in words
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'warehouse', 'code' => 'BOND', 'name' => 'Bonded warehouse', 'reason' => 'the HMRC trial',
            'form_key' => self::formKey()]);
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'bay', 'bay' => 'A', 'levels' => '6', 'lines' => '0', 'reason' => 'the first bay',
            'form_key' => self::formKey()]);
        self::assertSame(['A1', 'A2', 'A3', 'A4', 'A5', 'A6'], array_map('strval', self::$db->column('SELECT code FROM bond_place ORDER BY sort_key')));
        $again = $web->post('/ui/bond/places', ['csrf' => $t, 'do' => 'bay', 'bay' => 'A', 'levels' => '1', 'lines' => '0', 'reason' => 'again', 'form_key' => self::formKey()]);
        self::assertSame(409, $again->status);
        self::assertStringContainsString(Words::BOND_ERROR['bay_exists'], $again->text());
        $places = $web->get('/ui/bond/places');
        self::assertSame(['B', '2', '0'], [$places->form('/ui/bond/places')['bay'] ?? null, $places->form('/ui/bond/places')['levels'] ?? null,
            $places->form('/ui/bond/places')['lines'] ?? null], 'the next free bay is offered, 2 levels, no lines yet');
        self::assertStringContainsString(Words::BOND['names_hint'], $places->text(), 'how the names work, in one sentence');
        self::assertStringContainsString(Words::say('BOND', 'bay_n', 'A'), $places->text());
        self::assertStringContainsString(Words::say('BOND', 'level_floor', 'A1'), $places->text(), 'level 1 is the floor');
        // a name with an apostrophe and markup shows as text; a split moves nothing on an empty level
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'rename', 'place' => (string) self::place('A1'), 'name' => "Mr Blue's <b>shelf</b>", 'reason' => 'its item']);
        $shown = $web->get('/ui/bond/places');
        self::assertStringContainsString('Mr Blue&apos;s &lt;b&gt;shelf&lt;/b&gt;', $shown->body);
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'split', 'place' => (string) self::place('A6'), 'lines' => '3', 'reason' => 'three flavours',
            'form_key' => bin2hex(random_bytes(16))]);
        self::assertSame(['A6-1', 'A6-2', 'A6-3'], array_map('strval', self::$db->column("SELECT code FROM bond_place WHERE code LIKE 'A6-%' ORDER BY sort_key")));
        self::assertStringContainsString(Words::say('BOND', 'line_name', 'A6-2'), $web->get('/ui/bond/places')->text());
        // labels: a whole bay, and the places ticked; PDF
        $pdf = $web->get('/ui/bond/places/labels.pdf', ['bay' => 'A', 'per' => '4']);
        self::assertSame(200, $pdf->status, $pdf->describe());
        self::assertStringStartsWith('%PDF-', $pdf->body);
        self::assertStringContainsString('application/pdf', (string) $pdf->header('content-type'));
        $ticked = $web->send('GET', '/ui/bond/places/labels.pdf', ['place' => [(string) self::place('A1'), (string) self::place('A3')], 'per' => '1'], []);
        self::assertSame(200, $ticked->status);
        self::assertSame(2, preg_match_all('#/Type\s*/Page\b#', $ticked->body), 'one label a page: two pages');
        self::assertSame(422, $web->get('/ui/bond/places/labels.pdf', ['per' => '4'])->status, 'nothing ticked: refused in words');

        // An admitted item (by its CW number); a put-in through the one-page form: one record per form
        $item = $this->bondItem(100);
        $this->posted($web, '/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'item' => $item['code'], 'note' => 'Elux first']);
        self::assertStringContainsString($item['code'], $web->get('/ui/bond/items')->text());
        $form = $web->get('/ui/bond/put-ins/new')->form('/ui/bond/put-ins');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $form['form_key'] ?? '');
        $fields = ['csrf' => $t, 'form_key' => $form['form_key'], 'rows' => $form['rows'], 'item_1' => $item['text'], 'place_1' => 'A1', 'qty_1' => '40'];
        $first = $this->posted($web, '/ui/bond/put-ins', $fields);
        $second = $this->posted($web, '/ui/bond/put-ins', $fields);
        self::assertSame($first->location(), $second->location(), 'the same form sent twice: the same record');
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM bond_doc WHERE kind = 'put_in'"));
        $this->assertBal(60, 0, 0, $item['id']);
        $this->assertBal(40, 0, 0, $item['id'], 'BOND');
        $other = $web->post('/ui/bond/put-ins', ['qty_1' => '41'] + $fields);
        self::assertSame(422, $other->status, 'the same form with other values is refused');
        $rec = $web->get((string) parse_url((string) $first->location(), PHP_URL_PATH));
        self::assertSame(200, $rec->status);
        self::assertStringContainsString('BPI-000001', $rec->text());
        // a half-filled line is refused, naming it; an unknown place too
        $half = $web->post('/ui/bond/put-ins', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '8', 'item_2' => $item['text'], 'qty_2' => '1']);
        self::assertSame(422, $half->status);
        self::assertStringContainsString(Words::say('BOND', 'line_n', 2), $half->text());
        // "More lines" keeps what was typed and saves nothing
        $more = $web->post('/ui/bond/put-ins', ['csrf' => $t, 'form_key' => bin2hex(random_bytes(16)), 'rows' => '8', 'item_1' => $item['text'], 'action' => 'more']);
        self::assertSame(200, $more->status);
        self::assertSame((string) (8 + BondController::FORM_LINES_MORE), $more->form('/ui/bond/put-ins')['rows'] ?? null);
        self::assertSame($item['text'], $more->form('/ui/bond/put-ins')['item_1'] ?? null);

        // A take-out: the HMRC page shows the line, its ml and its duty (trial: before bond.duty_from), rounded once on the line
        $out = $web->get('/ui/bond/take-outs/new')->form('/ui/bond/take-outs');
        $this->posted($web, '/ui/bond/take-outs', ['csrf' => $t, 'form_key' => $out['form_key'], 'rows' => $out['rows'], 'item_1' => $item['code'], 'place_1' => 'a1', 'qty_1' => '10']);
        $hmrc = $web->get('/ui/bond/take-outs');
        self::assertSame(200, $hmrc->status);
        self::assertStringContainsString('BTO-000001', $hmrc->text());
        self::assertStringContainsString('12.0', $hmrc->text(), '10 x 1.2 ml');
        self::assertStringContainsString('£2.64', $hmrc->text(), '10 x 1.2 ml x 22p, once on the line');
        self::assertStringContainsString(Words::BOND_DUTY['trial'], $hmrc->text());
        $lineId = (int) self::$db->value("SELECT l.id FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.kind = 'take_out'");
        // its correction from the record's page (the stock controller), a line of its own on the HMRC page
        $toRec = $web->get('/ui/bond/take-outs/' . (int) self::$db->value("SELECT id FROM bond_doc WHERE kind = 'take_out'"));
        $c = $toRec->form('/ui/bond/lines/' . $lineId . '/correct');
        self::assertArrayHasKey('form_key', $c);
        $this->posted($web, '/ui/bond/lines/' . $lineId . '/correct', ['csrf' => $t, 'form_key' => $c['form_key'], 'qty' => '2', 'reason' => 'typed ten, took eight']);
        $hmrc = $web->get('/ui/bond/take-outs');
        self::assertStringContainsString('BCR-000001', $hmrc->text());
        self::assertStringContainsString('-£0.52', $hmrc->text(), 'the duty of 2 units given back');
        $csv = $web->get('/ui/bond/take-outs.csv');
        self::assertSame(200, $csv->status);
        self::assertStringStartsWith("\xEF\xBB\xBF" . '"date_uk","time_uk","record","kind","corrects","who","cw_number","item","units","ml_per_unit","ml","place","duty_liable",'
            . '"pence_per_ml","duty_gbp","duty"', $csv->body);
        self::assertStringContainsString(',2.64,', $csv->body);
        self::assertStringContainsString(',-0.52,', $csv->body);
        self::assertStringContainsString(Words::BOND['csv_trial'], $csv->body);

        // A move; the stock pages and their file; the journal and its file
        $mv = $web->get('/ui/bond/moves/new')->form('/ui/bond/moves');
        $this->posted($web, '/ui/bond/moves', ['csrf' => $t, 'form_key' => $mv['form_key'], 'rows' => $mv['rows'], 'item_1' => $item['text'], 'from_1' => 'A1', 'to_1' => 'A3',
            'qty_1' => '5']);
        self::assertSame([27, 5], [self::held('A1', $item['id']), self::held('A3', $item['id'])], '40 - 10 + 2 - 5 and 5');
        $stock = $web->get('/ui/bond');
        self::assertStringContainsString(Words::say('BOND', 'totals', 32, 2, 1), $stock->text());
        self::assertStringNotContainsString('£', $stock->text(), 'no money on the stock page');
        self::assertStringNotContainsString('£', $web->get('/ui/bond/by-item')->text());
        $file = $web->get('/ui/bond/stock.csv');
        self::assertStringStartsWith("\xEF\xBB\xBF" . '"place","place_name","cw_number","item","barcode","units","ml_per_unit","ml_total"', $file->body);
        self::assertStringContainsString('"A3","A3","' . $item['code'] . '"', $file->body);
        $journal = $web->get('/ui/bond/journal.csv');
        self::assertSame(200, $journal->status);
        self::assertStringStartsWith("\xEF\xBB\xBF" . '"at_uk","record","kind","line","place","cw_number","item","barcode","units","place_holds_after"', $journal->body);
        self::assertCount(6, explode("\n", trim($journal->body)), 'a header and five journal rows (put-in, take-out, correction, move out, move in)');

        // A count of A3: blind; while open the place is frozen; a difference comes back for its reason; then posted
        $cf = $web->get('/ui/bond/counts')->form('/ui/bond/counts');
        $open = $this->posted($web, '/ui/bond/counts', ['csrf' => $t, 'form_key' => $cf['form_key'], 'place' => 'A3']);
        $countId = (int) basename((string) parse_url((string) $open->location(), PHP_URL_PATH));
        $frozen = $web->get('/ui/bond/moves/new')->form('/ui/bond/moves');
        $r = $web->post('/ui/bond/moves', ['csrf' => $t, 'form_key' => $frozen['form_key'], 'rows' => $frozen['rows'], 'item_1' => $item['text'], 'from_1' => 'A1', 'to_1' => 'A3',
            'qty_1' => '1']);
        self::assertSame(409, $r->status);
        self::assertStringContainsString(Words::BOND_ERROR['place_counting'], $r->text());
        $sheet = $web->get('/ui/bond/counts/' . $countId);
        self::assertStringNotContainsString(Words::BOND['col_was'], $sheet->text(), 'a blind count: what the place should hold is not shown');
        $sf = $sheet->form('/ui/bond/counts/' . $countId . '/post');
        self::assertSame($item['text'], $sf['item_1'] ?? null);
        $back = $web->post('/ui/bond/counts/' . $countId . '/post', ['counted_1' => '4'] + $sf + ['csrf' => $t]);
        self::assertSame(422, $back->status);
        self::assertStringContainsString(Words::BOND_ERROR['reason_required'], $back->text());
        self::assertStringContainsString(Words::BOND['col_was'], $back->text(), 'the difference comes back with what was there');
        $this->posted($web, '/ui/bond/counts/' . $countId . '/post', ['counted_1' => '4', 'reason_1' => 'one box damaged, written off'] + $sf + ['csrf' => $t]);
        $twice = $this->posted($web, '/ui/bond/counts/' . $countId . '/post', ['counted_1' => '4', 'reason_1' => 'one box damaged, written off'] + $sf + ['csrf' => $t]);
        self::assertStringContainsString('notice=count_posted', (string) $twice->location(), 'the same sheet sent twice: its result, booked once');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM bond_journal WHERE doc_id = ?', [$countId]));
        self::assertSame(4, self::held('A3', $item['id']));
        $this->assertBal(31, 0, 0, $item['id'], 'BOND');
        $this->assertBal(68, 0, 0, $item['id']);
        $posted = $web->get('/ui/bond/counts/' . $countId)->text();
        self::assertStringContainsString('one box damaged, written off', $posted);
        self::assertStringContainsString((string) self::$db->value('SELECT display_name FROM staff_user WHERE id = ?', [$controller['id']]), $posted, 'who decided');
        // another sheet, abandoned with its reason: the place is free again
        $cf2 = $web->get('/ui/bond/counts')->form('/ui/bond/counts');
        $open2 = $this->posted($web, '/ui/bond/counts', ['csrf' => $t, 'form_key' => $cf2['form_key'], 'place' => 'A1']);
        $id2 = (int) basename((string) parse_url((string) $open2->location(), PHP_URL_PATH));
        $ab = $web->get('/ui/bond/counts/' . $id2)->form('/ui/bond/counts/' . $id2 . '/abandon');
        $this->posted($web, '/ui/bond/counts/' . $id2 . '/abandon', ['csrf' => $t, 'version' => $ab['version'], 'reason' => 'started on the wrong place']);
        $this->posted($web, '/ui/bond/counts/' . $id2 . '/abandon', ['csrf' => $t, 'version' => $ab['version'], 'reason' => 'started on the wrong place']);
        self::assertNull(self::$db->value('SELECT open_count_doc_id FROM bond_place WHERE id = ?', [self::place('A1')]));
        self::assertStringContainsString('started on the wrong place', $web->get('/ui/bond/counts/' . $id2)->text());
    }

    /** Fix round 1, L6 (docs/decisions.md BW39): the place set-up that adds something is one per form, as the records are. */
    public function testThePlaceSetUpThatAddsIsOnePerForm(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'warehouse', 'code' => 'BOND', 'name' => 'Bonded warehouse', 'reason' => 'the HMRC trial',
            'form_key' => self::formKey()]);
        // the page's forms carry their key
        $page = $web->get('/ui/bond/places');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $page->form('/ui/bond/places')['form_key'] ?? '', 'the add-a-bay form');
        $bay = ['csrf' => $t, 'do' => 'bay', 'bay' => 'A', 'levels' => '1', 'lines' => '0', 'reason' => 'the first bay', 'form_key' => self::formKey()];
        // The same form sent twice (a double click, the browser's retry): added once, the second press lands where the first did.
        $first = $this->posted($web, '/ui/bond/places', $bay);
        self::assertSame($first->location(), $this->posted($web, '/ui/bond/places', $bay)->location());
        foreach ([1, 2] as $n) {
            $f = ['csrf' => $t, 'do' => 'level', 'bay' => 'A', 'reason' => "one more level ({$n})", 'form_key' => self::formKey()];
            $this->posted($web, '/ui/bond/places', $f);
            $this->posted($web, '/ui/bond/places', $f);
        }
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'split', 'place' => (string) self::place('A1'), 'lines' => '2', 'reason' => 'two stacks',
            'form_key' => self::formKey()]);
        $line = ['csrf' => $t, 'do' => 'line', 'place' => (string) self::place('A1'), 'reason' => 'a third stack', 'form_key' => self::formKey()];
        $this->posted($web, '/ui/bond/places', $line);
        $this->posted($web, '/ui/bond/places', $line);
        self::assertSame(['A1', 'A1-1', 'A1-2', 'A1-3', 'A2', 'A3'], array_map('strval', self::$db->column('SELECT code FROM bond_place ORDER BY sort_key')));
        // A form without its key adds nothing (reload the page).
        $bad = $web->post('/ui/bond/places', ['csrf' => $t, 'do' => 'level', 'bay' => 'A', 'reason' => 'no key']);
        self::assertSame(400, $bad->status, $bad->describe());
        self::assertSame(6, (int) self::$db->value('SELECT COUNT(*) FROM bond_place'));
        // A rename or a switch on / off changes nothing twice: it needs no key.
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'rename', 'place' => (string) self::place('A2'), 'name' => 'Top shelf', 'reason' => 'labels']);
    }

    /**
     * CW-1283 (BW68): a form of the old naming (a row, a shelf, a spot) is refused in words (400), what was typed kept, nothing added, never a
     * 500; the labels of a bay and the ticked places print in the walking order (Z before AA, A1-2 before A1-10).
     */
    public function testTheOldChangesAreRefusedCleanlyAndLabelsPrintInWalkingOrder(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'warehouse', 'code' => 'BOND', 'name' => 'Bonded warehouse', 'reason' => 'the HMRC trial',
            'form_key' => self::formKey()]);
        foreach ([['A', '1', '10'], ['AA', '1', '0'], ['Z', '1', '0']] as [$bay, $levels, $lines]) {
            $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'bay', 'bay' => $bay, 'levels' => $levels, 'lines' => $lines, 'reason' => "bay {$bay}",
                'form_key' => self::formKey()]);
        }
        $count = (int) self::$db->value('SELECT COUNT(*) FROM bond_place');
        self::assertSame(13, $count, 'A1 and its ten lines, Z1, AA1');
        $page = $web->get('/ui/bond/places');
        self::assertSame('B', $page->form('/ui/bond/places')['bay'] ?? null, 'the first free bay is offered (B: A, Z and AA are taken)');
        foreach ([['do' => 'row', 'letter' => 'B', 'shelves' => '1', 'levels' => '1'], ['do' => 'shelf', 'letter' => 'A', 'levels' => '2'],
            ['do' => 'level', 'letter' => 'A', 'shelf' => '1'], ['do' => 'spot', 'place' => (string) self::place('A1')], ['do' => 'nothing']] as $old) {
            $r = $web->post('/ui/bond/places', $old + ['csrf' => $t, 'reason' => 'the old form: ' . $old['do'], 'form_key' => self::formKey()]);
            self::assertContains($r->status, [400, 409], $old['do'] . ' ' . $r->describe());
            self::assertNotSame(500, $r->status);
            self::assertSame($count, (int) self::$db->value('SELECT COUNT(*) FROM bond_place'), $old['do'] . ': nothing added');
        }
        $spot = $web->post('/ui/bond/places', ['csrf' => $t, 'do' => 'spot', 'place' => (string) self::place('A1'), 'reason' => 'a stack typed on an old page',
            'form_key' => self::formKey()]);
        self::assertSame(400, $spot->status);
        self::assertStringContainsString(Words::BOND_ERROR['bad_form'], $spot->text());
        self::assertStringContainsString('a stack typed on an old page', $spot->text(), 'what was typed is kept on its place\'s form');
        $row = $web->post('/ui/bond/places', ['csrf' => $t, 'do' => 'row', 'letter' => 'B', 'shelves' => '1', 'levels' => '1', 'reason' => 'an old row form',
            'form_key' => self::formKey()]);
        self::assertSame(400, $row->status);
        self::assertStringContainsString(Words::BOND_ERROR['bad_form'], $row->text());
        $level = $web->post('/ui/bond/places', ['csrf' => $t, 'do' => 'level', 'letter' => 'A', 'shelf' => '1', 'reason' => 'an old level form', 'form_key' => self::formKey()]);
        self::assertSame(400, $level->status, 'the old level form names no bay');
        self::assertStringContainsString(Words::BOND_ERROR['bad_bay'], $level->text());

        // the labels of bay A: its level and lines, in the walking order, nothing of another bay
        $pdf = $web->get('/ui/bond/places/labels.pdf', ['bay' => 'A', 'per' => '8']);
        self::assertSame(200, $pdf->status, $pdf->describe());
        $text = self::pdfText($pdf->body);
        self::assertStringContainsString('(A1-10)', $text);
        self::assertStringNotContainsString('(AA1)', $text);
        self::assertStringNotContainsString('(Z1)', $text);
        $at = static fn (string $code): int => (int) strpos($text, '(' . $code . ')');
        self::assertTrue($at('A1') < $at('A1-1') && $at('A1-1') < $at('A1-2') && $at('A1-2') < $at('A1-9') && $at('A1-9') < $at('A1-10'), 'A1, A1-1, A1-2 ... A1-10');
        $aa = $web->get('/ui/bond/places/labels.pdf', ['bay' => 'aa', 'per' => '1']);
        self::assertSame(1, preg_match_all('#/Type\s*/Page\b#', $aa->body), 'bay AA: its one level');
        self::assertStringContainsString('(AA1)', self::pdfText($aa->body));
        // the ticked places: in the walking order, whatever order they came in
        $ticked = $web->send('GET', '/ui/bond/places/labels.pdf', ['place' => [(string) self::place('AA1'), (string) self::place('A1-10'), (string) self::place('Z1')],
            'per' => '8'], []);
        self::assertSame(200, $ticked->status);
        $tickedText = self::pdfText($ticked->body);
        $p = static fn (string $code): int|false => strpos($tickedText, '(' . $code . ')');
        self::assertNotFalse($p('Z1'));
        self::assertTrue($p('A1-10') < $p('Z1') && $p('Z1') < $p('AA1'), 'A1-10, Z1, AA1');
        self::assertSame(422, $web->get('/ui/bond/places/labels.pdf', ['row' => 'A', 'per' => '4'])->status, 'the old whole-row link: nothing chosen, refused in words');
        self::assertSame(422, $web->get('/ui/bond/places/labels.pdf', ['bay' => 'B', 'per' => '4'])->status, 'a bay with no places');
    }

    /** The place forms of a page (each POST /ui/bond/places form): its fields as a browser sends them, the chosen option of each select. */
    private static function placeForms(UiResponse $r): array
    {
        $xp = new \DOMXPath($r->dom());
        $out = [];
        foreach ($xp->query('//form[@method="post"][contains(@action, "/ui/bond/places")]') ?: [] as $form) {
            $f = [];
            foreach ($xp->query('.//input[@name]', $form) ?: [] as $in) {
                $f[$in->getAttribute('name')] = $in->getAttribute('value');
            }
            foreach ($xp->query('.//select[@name]', $form) ?: [] as $sel) {
                $chosen = null;
                foreach ($xp->query('.//option', $sel) ?: [] as $o) {
                    if ($chosen === null || $o->hasAttribute('selected')) {
                        $chosen = $o->getAttribute('value');
                    }
                }
                $f[$sel->getAttribute('name')] = (string) $chosen;
            }
            $out[] = $f;
        }
        return $out;
    }

    /**
     * CW-1283 round 2 (Codex M8, L1, L2): a bay taken meanwhile comes back with NO bay chosen ("B is taken: choose a bay", the choice required:
     * never another free bay with what was typed for B); every creation form of the page has its own key (two adds from one page both add);
     * a refused change of a place comes back with the change asked chosen again.
     */
    public function testRefusedAndSideBySideFormsOfThePlacesPage(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'warehouse', 'code' => 'BOND', 'name' => 'Bonded warehouse', 'reason' => 'the HMRC trial',
            'form_key' => self::formKey()]);
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'bay', 'bay' => 'A', 'levels' => '1', 'lines' => '0', 'reason' => 'the first bay',
            'form_key' => self::formKey()]);

        // M8: two people add bay B: the second is refused, and its form chooses no other bay for what they typed
        $page = $web->get('/ui/bond/places');
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'bay', 'bay' => 'B', 'levels' => '1', 'lines' => '0', 'reason' => 'the first person',
            'form_key' => self::formKey()]);
        $second = $web->post('/ui/bond/places', ['csrf' => $t, 'do' => 'bay', 'bay' => 'B', 'levels' => '3', 'lines' => '4', 'reason' => 'the second person',
            'form_key' => (string) ($page->form('/ui/bond/places')['form_key'] ?? '')]);
        self::assertSame(409, $second->status, $second->describe());
        self::assertStringContainsString(Words::BOND_ERROR['bay_exists'], $second->text());
        $f = $second->form('/ui/bond/places', true);
        self::assertSame(['', '3', '4', 'the second person'], [$f['bay'] ?? null, $f['levels'] ?? null, $f['lines'] ?? null, $f['reason'] ?? null],
            'no bay chosen; what was typed kept');
        $xp = new \DOMXPath($second->dom());
        $select = $xp->query('//form[contains(@class, "bond-bay-new")]//select[@name="bay"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $select);
        self::assertTrue($select->hasAttribute('required'), 'a bay must be chosen');
        $first = $xp->query('./option', $select)->item(0);
        self::assertInstanceOf(\DOMElement::class, $first);
        self::assertSame(['', true, true, Words::say('BOND', 'bay_taken', 'B')], [$first->getAttribute('value'), $first->hasAttribute('selected'),
            $first->hasAttribute('disabled'), trim($first->textContent)]);
        self::assertNotContains('B', array_map(static fn (\DOMElement $o): string => $o->getAttribute('value'), iterator_to_array($xp->query('./option', $select))),
            'B is no choice any more');
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM bond_place'), 'A1 and B1: nothing else added');

        // L1: every creation form has its own key: a level for bay A and a split of A1 from ONE page both add
        $page = $web->get('/ui/bond/places');
        $forms = self::placeForms($page);
        $keys = array_values(array_filter(array_column($forms, 'form_key')));
        self::assertGreaterThanOrEqual(5, count($keys), 'add a bay, add to bay A and to bay B, change A1 and B1');
        self::assertSame(count($keys), count(array_unique($keys)), 'one key per form');
        $level = array_values(array_filter($forms, static fn (array $f): bool => ($f['do'] ?? '') === 'level' && ($f['bay'] ?? '') === 'A'))[0];
        $change = array_values(array_filter($forms, static fn (array $f): bool => ($f['place'] ?? '') === (string) self::place('A1')))[0];
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'reason' => 'a second level'] + $level);
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'split', 'lines' => '2', 'reason' => 'two stacks'] + $change);
        self::assertSame(['A1', 'A1-1', 'A1-2', 'A2', 'B1'], array_map('strval', self::$db->column('SELECT code FROM bond_place ORDER BY sort_key')), 'both added');

        // L2: a refused change comes back with what was asked chosen: switching line A1-1 on while A1 is off
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'off', 'place' => (string) self::place('A1'), 'reason' => 'not used now']);
        $on = $web->post('/ui/bond/places', ['csrf' => $t, 'do' => 'on', 'place' => (string) self::place('A1-1'), 'reason' => 'use the first stack']);
        self::assertSame(409, $on->status, $on->describe());
        self::assertStringContainsString(Words::BOND_ERROR['level_off'], $on->text());
        $mine = array_values(array_filter(self::placeForms($on), static fn (array $f): bool => ($f['place'] ?? '') === (string) self::place('A1-1')))[0];
        self::assertSame('on', $mine['do'] ?? null, 'Switch on chosen again, not Rename');
        self::assertStringContainsString('use the first stack', $on->text());
    }

    public function testTheReleaseListAndTheShopsSwitchThroughTheSellingSide(): void
    {
        $controller = $this->uiUser('stock_controller');
        $web = $this->signIn($controller);
        $t = $this->token($web);
        if (!class_exists('CW\\Bond\\ReleaseList')) {
            self::assertStringContainsString(Words::BOND['release_not_ready'], $web->get('/ui/bond/release')->text(), 'without the selling side: says so');
        }
        $this->posted($web, '/ui/bond/places', ['csrf' => $t, 'do' => 'warehouse', 'code' => 'BOND', 'name' => 'Bonded warehouse', 'reason' => 'the HMRC trial',
            'form_key' => self::formKey()]);
        $item = $this->bondItem(0);
        $this->posted($web, '/ui/bond/items', ['csrf' => $t, 'do' => 'admit', 'item' => $item['code']]);
        // the selling side's shape (B2_API: ReleaseList::items)
        BondController::$releaseSource = static fn (): array => ['bond' => ['id' => 9, 'code' => 'BOND'], 'shown' => true, 'at' => '2026-12-18T10:00:00+00:00', 'items' => [[
            'sku_id' => $item['id'], 'code' => $item['code'], 'name' => 'Elux Mr Blue', 'here' => ['on_hand' => 0, 'allocated' => 5, 'held' => 2, 'incoming' => 0],
            'bond_on_hand' => 40, 'paid_short' => 5, 'packs_waiting' => 5, 'holds_short' => 2, 'deficit' => 0, 'suggest' => 5, 'oldest_waiting_at' => '2026-12-18T09:00:00+00:00',
            'orders' => [['channel' => 'vapeandgo', 'order_ref' => '100234', 'committed_at' => '2026-12-18T09:00:00+00:00', 'packs' => 5, 'units' => 5]],
            'places' => [['place_id' => 1, 'code' => 'A1', 'name' => 'A1', 'qty' => 40]]]]];
        $list = $web->get('/ui/bond/release');
        self::assertSame(200, $list->status, $list->describe());
        self::assertStringContainsString(Words::say('BOND', 'take_out_n', 5), $list->text());
        self::assertStringNotContainsString('100234', $list->text(), 'no order of a customer on the page');
        $href = '';
        foreach ($list->hrefs() as $h) {
            if (str_starts_with($h, '/ui/bond/take-outs/new')) {
                $href = $h;
            }
        }
        parse_str((string) parse_url($href, PHP_URL_QUERY), $q);
        self::assertSame(['release' => '1', 'sku' => (string) $item['id'], 'qty' => '5'], $q);
        $form = $web->get('/ui/bond/take-outs/new', $q);
        self::assertStringContainsString(Words::BOND['take_out_release_hint'], $form->text());
        $f = $form->form('/ui/bond/take-outs');
        self::assertSame(['1', $item['text'], '5'], [$f['release'] ?? null, $f['item_1'] ?? null, $f['qty_1'] ?? null], 'the item and the paid shortage on line 1; the place is the keeper\'s');

        // the shops' switch: its state, the change through the selling side's service with the reason
        $calls = [];
        BondController::$switchService = static function ($db, $caller, bool $on, string $reason, ?int $seen) use (&$calls): array {
            $calls[] = [$caller->staffUserId, $on, $reason, $seen];
            return ['changed' => true, 'on' => $on, 'version' => 2, 'channels' => [], 'shortages' => []];
        };
        $page = $web->get('/ui/bond/shops');
        self::assertSame(200, $page->status, $page->describe());
        self::assertStringContainsString(Words::BOND['shops_off_text'], $page->text());
        $sw = $page->form('/ui/bond/shops');
        self::assertSame('1', $sw['on'] ?? null);
        $r = $this->posted($web, '/ui/bond/shops', ['csrf' => $t, 'on' => '1', 'seen' => (string) ($sw['seen'] ?? ''), 'reason' => 'the trial starts']);
        self::assertStringContainsString('notice=shops_on', (string) $r->location());
        self::assertSame([[$controller['id'], true, 'the trial starts', 1]], $calls);
        // the generic Settings page shows the switch's setting read only, with the way to its own page (B2's R3-3: it refuses it there)
        $reviewer = $this->signIn($this->uiUser('reviewer'));
        $setting = $reviewer->get('/ui/reference/settings/setting', ['key' => 'bond.shown_on_shops']);
        self::assertSame(200, $setting->status, $setting->describe());
        self::assertFalse($setting->hasForm('/ui/reference/settings/setting'), 'no change form for it there');
        self::assertContains('/ui/bond/shops', $setting->hrefs());
        self::assertStringContainsString(Words::SETTING_EDIT['elsewhere'], $setting->text());
        self::assertTrue($reviewer->get('/ui/reference/settings/setting', ['key' => 'bond.bays_max'])->hasForm('/ui/reference/settings/setting'), 'the bond\'s other settings as before');
        self::assertSame(404, $reviewer->get('/ui/reference/settings/setting', ['key' => 'bond.rows_max'])->status, 'CW-1283: rows are bays now (0108)');
    }
}
