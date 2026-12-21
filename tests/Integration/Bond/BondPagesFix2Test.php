<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondService;
use CW\Caller;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\BondController;
use CW\Ui\Words;

/**
 * CW-1279 fix round 2 through the real /ui kernel (the Codex final review, review/codex_final2.txt; docs/decisions.md BW43-): a count sheet is
 * blind until a COMPLETE count differs, keeps every typed line and is refused whole when longer than a count takes (#3, #16); a sheet posted
 * meanwhile with other figures is a conflict, the same sheet sent twice its result (#15); a level whose lines are all off is a place to count and
 * to put stock on (#17); the switch's form must say which way and the version it showed (#22); Admitted items has a search and pages (#26).
 */
final class BondPagesFix2Test extends KernelUiTestCase
{
    private BondService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
    }

    protected function tearDown(): void
    {
        BondController::$switchService = null;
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

    /** The bond and bay A (three levels: A1, A2, A3; CW-1283, was row A of one shelf of three levels A1-01 .. A1-03). */
    private function makeBond(): void
    {
        $this->svc->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $this->svc->addBay(self::sys(), 'A', 3, 0, 'the first bay');
    }

    /** An admitted item with $here units here. @return array{id: int, text: string} */
    private function admitted(int $here, string $name): array
    {
        $sku = $this->item('strict', $here, $name . ' ' . bin2hex(random_bytes(2)));
        $this->svc->admit(self::sys(), $sku);
        return ['id' => $sku, 'text' => BondController::names(self::$db, [$sku])[$sku]];
    }

    private function putIn(int $sku, string $code, int $qty): void
    {
        $this->svc->putIn(self::sys(), bin2hex(random_bytes(16)), [['sku_id' => $sku, 'place_id' => self::place($code), 'qty' => $qty]]);
    }

    private function openCount(KernelBrowser $web, string $t, string $code): int
    {
        $cf = $web->get('/ui/bond/counts')->form('/ui/bond/counts');
        $r = $web->post('/ui/bond/counts', ['csrf' => $t, 'form_key' => $cf['form_key'] ?? '', 'place' => $code]);
        self::assertSame(303, $r->status, $r->describe());
        return (int) basename((string) parse_url((string) $r->location(), PHP_URL_PATH));
    }

    /** @return list<string> the texts of the sheet's "Was there" cells, in order */
    private static function was(UiResponse $r): array
    {
        $out = [];
        foreach ((new \DOMXPath($r->dom()))->query("//table[contains(@class, 'bond-count-table')]//td[@data-label='" . Words::BOND['col_was'] . "']") ?: [] as $td) {
            $out[] = trim((string) $td->textContent);
        }
        return $out;
    }

    /** @return list<string> the places the count form offers, as their options read */
    private static function countPlaces(UiResponse $r): array
    {
        $out = [];
        foreach ((new \DOMXPath($r->dom()))->query("//select[@name='place']/option[@value != '']") ?: [] as $o) {
            $out[] = trim((string) $o->textContent);
        }
        return $out;
    }

    public function testACountIsBlindUntilAWholeCountDiffersKeepsWhatWasTypedAndIsNeverCut(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $this->makeBond();
        $a = $this->admitted(20, 'Elux Mr Blue');
        $b = $this->admitted(20, 'Elux Cola Ice');
        $found = $this->admitted(20, 'Hayati Pro Max');
        $this->putIn($a['id'], 'A1', 10);
        $this->putIn($b['id'], 'A1', 4);
        // #16: the place list says no figure of what a place holds
        self::assertSame(['A1', 'A2', 'A3'], self::countPlaces($web->get('/ui/bond/counts')));
        $id = $this->openCount($web, $t, 'A1');
        $path = '/ui/bond/counts/' . $id . '/post';
        $sf = $web->get('/ui/bond/counts/' . $id)->form($path);
        self::assertSame([$a['text'], $b['text']], [$sf['item_1'] ?? null, $sf['item_2'] ?? null]);
        // A sheet sent with its first count blank: refused, no expected figure shown, every typed line kept.
        $blank = $web->post($path, ['counted_2' => '4'] + $sf + ['csrf' => $t]);
        self::assertSame(422, $blank->status, $blank->describe());
        self::assertStringNotContainsString(Words::BOND['col_was'], $blank->text());
        self::assertSame('4', $blank->form($path)['counted_2'] ?? null, 'the second line as typed');
        // A whole count that differs on line 1 only: what was there shows on that line only.
        $diff = $web->post($path, ['counted_1' => '9', 'counted_2' => '4'] + $sf + ['csrf' => $t]);
        self::assertSame(422, $diff->status);
        self::assertStringContainsString(Words::BOND_ERROR['reason_required'], $diff->text());
        self::assertSame(['10', '', '', '', ''], self::was($diff));
        // #3: a sheet longer than a count takes is refused whole (never cut, its line 201 dropped and the rest posted).
        $long = $web->post($path, ['rows' => '201', 'item_201' => $found['text'], 'counted_201' => '5', 'reason_201' => 'found a box', 'counted_1' => '10',
            'counted_2' => '4'] + $sf + ['csrf' => $t]);
        self::assertSame(422, $long->status, $long->describe());
        self::assertStringContainsString(Words::BOND_ERROR['count_too_long'], $long->text());
        self::assertSame('open', (string) self::$db->value('SELECT status FROM bond_doc WHERE id = ?', [$id]));
        $ok = $web->post($path, ['counted_1' => '10', 'counted_2' => '4', 'item_3' => $found['text'], 'counted_3' => '5', 'reason_3' => 'found a box'] + $sf + ['csrf' => $t]);
        self::assertSame(303, $ok->status, $ok->describe());
        self::assertSame(5, (int) self::$db->value('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ?', [self::place('A1'), $found['id']]));
    }

    public function testASheetPostedMeanwhileWithOtherFiguresIsAConflictTheSameSheetTwiceItsResult(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $this->makeBond();
        $a = $this->admitted(20, 'Elux Mr Blue');
        $this->putIn($a['id'], 'A2', 6);
        $id = $this->openCount($web, $t, 'A2');
        $path = '/ui/bond/counts/' . $id . '/post';
        $sf = $web->get('/ui/bond/counts/' . $id)->form($path);
        $mine = ['counted_1' => '6'] + $sf + ['csrf' => $t];
        $first = $web->post($path, $mine);
        self::assertStringContainsString('notice=count_posted', (string) $first->location());
        self::assertStringContainsString('notice=count_posted', (string) $web->post($path, $mine)->location(), 'the same sheet twice: its result');
        // Someone else's sheet of the same version, with other figures: their 5 was not kept, and they are told.
        $theirs = $web->post($path, ['counted_1' => '5', 'reason_1' => 'one box broken'] + $sf + ['csrf' => $t]);
        self::assertSame(409, $theirs->status, $theirs->describe());
        self::assertStringContainsString(Words::BOND_ERROR['count_conflict'], $theirs->text());
        self::assertSame(6, (int) self::$db->value('SELECT qty FROM bond_stock WHERE place_id = ? AND sku_id = ?', [self::place('A2'), $a['id']]));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM bond_journal WHERE doc_id = ?', [$id]));
    }

    public function testALevelWithItsSpotsOffIsAPlaceToCountAndToPutStockOn(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $this->makeBond();
        $this->admitted(5, 'Elux Mr Blue'); // the record forms list places once an item is admitted
        $this->svc->splitLevel(self::sys(), self::place('A3'), 2, 'two boxes side by side');
        self::assertNotContains('A3', self::countPlaces($web->get('/ui/bond/counts')), 'its lines on: they are counted, not it');
        $this->svc->setPlaceActive(self::sys(), self::place('A3-1'), false, 'not used');
        $this->svc->setPlaceActive(self::sys(), self::place('A3-2'), false, 'not used');
        self::assertContains('A3', self::countPlaces($web->get('/ui/bond/counts')));
        self::assertStringContainsString('<option value="A3">', $web->get('/ui/bond/put-ins/new')->body);
    }

    public function testTheSwitchsFormMustSayWhichWayAndTheVersionItShowed(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $t = $this->token($web);
        $this->makeBond();
        $calls = [];
        BondController::$switchService = static function ($db, $caller, bool $on, string $reason, ?int $seen) use (&$calls): array {
            $calls[] = [$on, $seen];
            return ['changed' => true, 'on' => $on, 'version' => 2, 'channels' => [], 'shortages' => []];
        };
        $sw = $web->get('/ui/bond/shops')->form('/ui/bond/shops');
        $seen = (string) ($sw['seen'] ?? '');
        self::assertMatchesRegularExpression('/^\d+$/', $seen);
        foreach ([['seen' => $seen], ['on' => '1'], ['on' => '1', 'seen' => ''], ['on' => '1', 'seen' => 'x'], ['on' => '2', 'seen' => $seen], ['on' => '', 'seen' => $seen]] as $bad) {
            $r = $web->post('/ui/bond/shops', $bad + ['csrf' => $t, 'reason' => 'a stale tab']);
            self::assertSame(400, $r->status, json_encode($bad) . ' ' . $r->describe());
            self::assertStringContainsString(Words::BOND_ERROR['bad_switch_form'], $r->text());
        }
        self::assertSame([], $calls, 'never read as off, never as "no check"');
        $r = $web->post('/ui/bond/shops', ['csrf' => $t, 'on' => '0', 'seen' => $seen, 'reason' => 'the trial ends']);
        self::assertSame(303, $r->status, $r->describe());
        self::assertSame([[false, (int) $seen]], $calls);
    }

    public function testAdmittedItemsHasASearchAndPagesTheOpenOnesFirst(): void
    {
        $web = $this->signIn($this->uiUser('stock_controller'));
        $this->makeBond();
        $ended = self::makeSku('Bond item 000 ended');
        $this->svc->admit(self::sys(), $ended);
        $this->svc->withdraw(self::sys(), $ended, 'not in the trial');
        for ($i = 1; $i <= 101; $i++) {
            $this->svc->admit(self::sys(), self::makeSku(sprintf('Bond item %03d', $i)));
        }
        $first = $web->get('/ui/bond/items');
        self::assertSame(200, $first->status, $first->describe());
        self::assertStringContainsString('Bond item 001', $first->text());
        self::assertStringNotContainsString('Bond item 101', $first->text(), 'a page holds 100');
        self::assertStringNotContainsString('Bond item 000 ended', $first->text(), 'the ended ones after every open one');
        $next = array_values(array_filter($first->hrefs(), static fn (string $h): bool => str_starts_with($h, '/ui/bond/items') && str_contains($h, 'page=1')));
        self::assertNotSame([], $next, 'a link to the next page');
        $second = $web->get((string) parse_url($next[0], PHP_URL_PATH), (static function (string $q): array {
            parse_str($q, $out);
            return $out;
        })((string) parse_url($next[0], PHP_URL_QUERY)));
        self::assertStringContainsString('Bond item 101', $second->text());
        self::assertStringContainsString('Bond item 000 ended', $second->text());
        $found = $web->get('/ui/bond/items', ['q' => 'item 101']);
        self::assertStringContainsString('Bond item 101', $found->text());
        self::assertStringNotContainsString('Bond item 001', $found->text());
    }
}
