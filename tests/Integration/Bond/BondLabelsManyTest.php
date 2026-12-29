<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondService;
use CW\Bond\PlaceCode;
use CW\Caller;
use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1329 (docs/decisions.md BW74): the labels of many places at once, through the real /ui kernel. Staff ticked up to 453 places one by one, each tick a part
 * of the address: from about 515 on Apache refused it (414) before CW ran and every tick was lost. The page's script sends the ticks as ONE field of number
 * ranges (`places`); the server reads it beside `place[]`. The script itself is not run here (UiUnitTest reads it, the hand cases drive it): sent() writes the
 * address by the same rule.
 */
final class BondLabelsManyTest extends KernelUiTestCase
{
    private const PDF = '/ui/bond/places/labels.pdf';

    /** The longest request line Apache takes (LimitRequestLine, not set on our servers). */
    private const LINE_MAX = 8190;

    private BondService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
        $this->svc->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
    }

    private static function sys(): Caller
    {
        return Caller::system('bond_test');
    }

    /** @return array<string, int> the bond's places in the walking order: code => id */
    private static function places(): array
    {
        $out = [];
        foreach (self::$db->all("SELECT p.id, p.code FROM bond_place p JOIN warehouse w ON w.id = p.warehouse_id WHERE w.kind = 'bond' ORDER BY p.sort_key, p.id") as $r) {
            $out[(string) $r['code']] = (int) $r['id'];
        }
        return $out;
    }

    /** The bond with bay A (A1 split into A1-1 .. A1-3, A2, A3) and bay B (B1, B2). @return array<string, int> code => id */
    private function twoBays(): array
    {
        $this->svc->addBay(self::sys(), 'A', 3, 0, 'the first bay');
        $this->svc->addBay(self::sys(), 'B', 2, 0, 'the second bay');
        $this->svc->splitLevel(self::sys(), self::places()['A1'], 3, 'three flavours');
        return self::places();
    }

    /** What app.js puts in `places`: the ticked ids rising, neighbours joined, never a number that is not ticked. @param list<int> $ids */
    private static function ranges(array $ids): string
    {
        sort($ids);
        $parts = [];
        foreach ($ids as $id) {
            $last = count($parts) - 1;
            if ($last >= 0 && $id === $parts[$last][1] + 1) {
                $parts[$last][1] = $id;
            } else {
                $parts[] = [$id, $id];
            }
        }
        return implode(',', array_map(static fn (array $p): string => $p[0] === $p[1] ? (string) $p[0] : $p[0] . '-' . $p[1], $parts));
    }

    /** The request line a browser sends for these fields (a comma is %2C in a form's address, a hyphen stays). */
    private static function requestLine(array $fields): string
    {
        return 'GET ' . self::PDF . '?' . http_build_query($fields) . ' HTTP/1.1';
    }

    private static function get(KernelBrowser $web, array $query): UiResponse
    {
        return $web->send('GET', self::PDF, $query, []);
    }

    /** @return list<string> the places whose labels the PDF holds, in its order */
    private static function printed(UiResponse $r): array
    {
        self::assertSame(200, $r->status, $r->describe());
        self::assertStringStartsWith('%PDF-', $r->body);
        preg_match_all('#/Length (\d+)>>\nstream\n#', $r->body, $m, PREG_OFFSET_CAPTURE);
        $text = '';
        foreach ($m[0] as $i => [$head, $at]) {
            $stream = substr($r->body, $at + strlen($head), (int) $m[1][$i][0]);
            $plain = @gzuncompress($stream);
            $text .= ($plain === false ? $stream : $plain) . "\n";
        }
        preg_match_all('#\(([A-Z]{1,2}\d(?:-\d+)?)\) Tj#', $text, $codes);
        return $codes[1];
    }

    /** @return list<string> the attribute $name of each element $query finds */
    private static function attributes(UiResponse $r, string $query, string $name): array
    {
        $out = [];
        foreach ((new \DOMXPath($r->dom()))->query($query) ?: [] as $n) {
            self::assertInstanceOf(\DOMElement::class, $n);
            $out[] = $n->getAttribute($name);
        }
        return $out;
    }

    /** @return list<int> the places ticked on the page */
    private static function ticked(UiResponse $r): array
    {
        return array_map(intval(...), self::attributes($r, '//input[@name="place[]"][@checked]', 'value'));
    }

    /** The ranges print what the same ids print as `place[]`: in the walking order, of the bond only, a number of no place passed over. */
    public function testTheRangesPrintWhatTheTicksPrint(): void
    {
        $p = $this->twoBays();
        $web = $this->signIn($this->uiUser('stock_controller'));
        foreach ([['A1-1', 'A1-2', 'A1-3'], ['B1', 'A2'], ['A1-3', 'A1', 'B2', 'A3', 'A1-1'], array_keys($p)] as $codes) {
            $ids = array_map(static fn (string $c): int => $p[$c], $codes);
            $old = self::printed(self::get($web, ['per' => '27-63', 'first' => '1', 'place' => array_map(strval(...), $ids)]));
            $new = self::printed(self::get($web, ['per' => '27-63', 'first' => '1', 'places' => self::ranges($ids)]));
            self::assertCount(count($codes), $old);
            self::assertSame($old, $new, self::ranges($ids));
            self::assertSame(array_values(array_intersect(array_keys($p), $codes)), $new, 'the walking order');
        }
        // both sent: both read; ranges in any order, one over the other; zeros in front
        self::assertSame(['A2', 'A3'], self::printed(self::get($web, ['place' => [(string) $p['A2']], 'places' => (string) $p['A3']])));
        self::assertSame(['A1-1', 'A1-2', 'B1'], self::printed(self::get($web, ['places' => "{$p['B1']},{$p['A1-1']}-{$p['A1-2']},{$p['A1-2']},0{$p['B1']}"])));
        // a bay's button is that bay only, whatever is sent beside it
        self::assertSame(['B1', 'B2'], self::printed(self::get($web, ['bay' => 'B', 'places' => (string) $p['A2']])));

        // a number of no place, and a place of another warehouse: neither printed nor ticked
        $main = (int) self::$db->value("SELECT MIN(id) FROM warehouse WHERE kind <> 'bond'");
        $other = (int) self::$db->insert("INSERT INTO bond_place (warehouse_id, code, name, created_actor) VALUES (?, 'C1', 'C1', 'test')", [$main]);
        self::assertGreaterThan(max($p), $other);
        self::assertSame(['B2'], self::printed(self::get($web, ['places' => "{$p['B2']},{$other}," . ($other + 5) . '-' . ($other + 90)])));
        foreach ([(string) $other, ($other + 5) . '-' . ($other + 90), '0'] as $none) {
            $r = self::get($web, ['places' => $none]);
            self::assertSame([422, 'no_labels', []], [$r->status, $r->errorCode(), self::ticked($r)], $none);
        }
        self::$db->exec('DELETE FROM bond_place WHERE id = ?', [$other]); // a bond never has one: the nightly check would say so (BI3)

        // the widest range there is: every place of the bond, and it is never counted out (ten thousand million numbers)
        $from = hrtime(true);
        self::assertSame(array_keys($p), self::printed(self::get($web, ['places' => '1-9999999999'])));
        self::assertLessThan(5.0, (hrtime(true) - $from) / 1e9, 'seconds');
    }

    /** Anything not written as the page writes it is as if it were not sent: "nothing chosen", and what came as `place[]` is still read. */
    public function testABrokenListIsAsIfNotSent(): void
    {
        $p = $this->twoBays();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $id = (string) $p['A2'];
        $long = str_repeat('0,', 3995) . str_pad($id, 10, '0', STR_PAD_LEFT);
        self::assertSame(8000, strlen($long));
        self::assertSame(['A2'], self::printed(self::get($web, ['places' => $long])), '8,000 characters are read');
        $bad = ['', ',', $id . ',', ',' . $id, $id . ',,' . $id, $id . '-', '-' . $id, $p['A3'] . '-' . $p['A2'], "{$id}-{$id}-{$id}", $id . ';' . $id, $id . ' ', ' ' . $id,
            $id . ', ' . $id, $id . "\n", $id . 'x', $id . '.0', '+' . $id, 'all', '0x1-0xffff', '12345678901', '1-12345678901', "{$id},9-1", '0' . $long];
        foreach ($bad as $v) {
            $r = self::get($web, ['per' => '27-63', 'places' => $v]);
            $what = json_encode(substr($v, 0, 40), JSON_THROW_ON_ERROR);
            self::assertSame([422, 'no_labels', []], [$r->status, $r->errorCode(), self::ticked($r)], $what);
            self::assertStringContainsString(Words::BOND_ERROR['no_labels'], $r->text());
            self::assertSame(['A3'], self::printed(self::get($web, ['places' => $v, 'place' => [(string) $p['A3']]])), $what);
        }
        self::assertSame(422, self::get($web, ['places' => [$id]])->status, 'a list, not a text');
    }

    /** A refusal (a wrong first sticker) shows the page again with the same ticks, also a level that is split and was ticked by hand. */
    public function testARefusalKeepsTheTicks(): void
    {
        $p = $this->twoBays();
        $web = $this->signIn($this->uiUser('stock_controller'));
        $ids = [$p['A1'], $p['A1-2'], $p['A3'], $p['B1']];
        $r = self::get($web, ['per' => '27-63', 'first' => '28', 'places' => self::ranges($ids)]);
        self::assertSame([422, 'bad_first_sticker'], [$r->status, $r->errorCode()], $r->describe());
        self::assertSame($ids, self::ticked($r), 'in the walking order of the page');
        self::assertSame(['28'], self::attributes($r, '//form[@id="labels-form"]//input[@name="first"]', 'value'));
        // sent again with a right number, by the script or without it: the same labels
        self::assertSame(['A1', 'A1-2', 'A3', 'B1'], self::printed(self::get($web, ['per' => '27-63', 'first' => '27', 'places' => self::ranges(self::ticked($r))])));
        self::assertSame(['A1', 'A1-2', 'A3', 'B1'], self::printed(self::get($web, ['per' => '27-63', 'first' => '27', 'place' => array_map(strval(...), self::ticked($r))])));
        // a bay's button refused: that bay again, and the ticks beside it (the script sends them with it, as the page without it does)
        foreach (['28', ''] as $first) {
            $r = self::get($web, ['per' => '27-63', 'first' => $first, 'bay' => 'B', 'places' => self::ranges($ids)]);
            self::assertSame([422, 'bad_first_sticker', $ids], [$r->status, $r->errorCode(), self::ticked($r)], $first);
            self::assertSame(['B', ''], self::attributes($r, '//form[@id="labels-form"]//button', 'value'), 'its button first');
        }
        self::assertSame(['B1', 'B2'], self::printed(self::get($web, ['per' => '27-63', 'first' => '5', 'bay' => 'B', 'places' => self::ranges(self::ticked($r))])));
    }

    /**
     * The bond as it was on 29 Dec 2026: 702 places in 43 bays, 612 single ones and 90 levels split into lines. All 612, and every second place, fit in one
     * address, as do 2,000 places; the page holds what the script needs and, without it, is the page of before.
     */
    public function testSixHundredLabelsFitInOneAddress(): void
    {
        $n = 0;
        foreach ([[30, 3, 6], [7, 6, 0], [6, 5, 0]] as [$bays, $levels, $lines]) {
            for ($i = 0; $i < $bays; $i++) {
                $this->svc->addBay(self::sys(), PlaceCode::bayLetters(++$n), $levels, $lines, 'a bay');
            }
        }
        $p = self::places();
        self::assertCount(702, $p);
        $web = $this->signIn($this->uiUser('stock_controller'));
        $page = $web->get('/ui/bond/places');
        self::assertSame(200, $page->status, $page->describe());

        // what the script needs: which ticks are left to a hand (a split level), the words, a head to put each bay's box in
        $single = array_map(intval(...), self::attributes($page, '//input[@name="place[]"][@form="labels-form"][not(@data-hand)]', 'value'));
        $byHand = array_map(intval(...), self::attributes($page, '//input[@name="place[]"][@form="labels-form"][@data-hand]', 'value'));
        self::assertSame([612, 90], [count($single), count($byHand)]);
        $codes = array_flip($p);
        self::assertSame(['A1', 'A2', 'A3', 'B1'], array_map(static fn (int $id): string => $codes[$id], array_slice($byHand, 0, 4)));
        self::assertSame(array_map(static fn (int $i): string => Words::say('BOND', 'labels_tick_bay', PlaceCode::bayLetters($i)), range(1, 43)),
            self::attributes($page, '//section[contains(@class, "bond-bay")]//thead//th[contains(@class, "c-tick")][@data-tick-bay]', 'data-tick-bay'));
        $form = '//form[@id="labels-form"]';
        self::assertSame([[Words::BOND['labels_tick_all']], [Words::BOND['labels_untick_all']]],
            [self::attributes($page, $form, 'data-tick-all'), self::attributes($page, $form, 'data-untick-all')]);
        self::assertSame([Words::BOND['labels_tick_note']], self::attributes($page, $form, 'data-tick-note'), 'what "tick all" leaves out is said');
        self::assertSame([Words::BOND['labels_ticked_n']], self::attributes($page, $form . '//button', 'data-ticked-n'), 'one button in the form, as before');
        // without the script: the ticks and nothing more
        self::assertSame(['get'], self::attributes($page, $form, 'method'));
        self::assertSame([], self::attributes($page, '//*[@name="places"]', 'name'));
        self::assertCount(702, self::attributes($page, '//section[contains(@class, "bond-bay")]//input[@type="checkbox"]', 'name'), 'no box but the places\' own');

        // all 612: too long as it was, short as the script sends it; every label once, in the walking order, 27 a sheet
        $rest = ['per' => '27-63', 'first' => '1'];
        self::assertGreaterThan(self::LINE_MAX, strlen(self::requestLine($rest + ['place' => $single])), 'what staff ran into');
        self::assertLessThan(self::LINE_MAX, strlen(self::requestLine($rest + ['places' => self::ranges($single)])));
        $all = self::get($web, $rest + ['places' => self::ranges($single)]);
        self::assertSame(array_map(static fn (int $id): string => $codes[$id], $single), self::printed($all));
        self::assertSame(23, preg_match_all('#/Type\s*/Page\b#', $all->body), '612 labels: 22 sheets of 27 and 18 more');

        // every second place: hardly anything to join
        $second = [];
        foreach (array_values($p) as $i => $id) {
            if ($i % 2 === 0) {
                $second[] = $id;
            }
        }
        self::assertCount(351, $second);
        self::assertLessThan(self::LINE_MAX, strlen(self::requestLine($rest + ['places' => self::ranges($second)])));
        $half = self::get($web, $rest + ['places' => self::ranges($second)]);
        self::assertSame(array_map(static fn (int $id): string => $codes[$id], $second), self::printed($half));
    }

    /**
     * 2,000 places, their numbers of four figures: one address, and no longer than the server reads. The longest list there is has two ticked and one not
     * ("1001-1002,": in an address 12 characters for 3 places; one and one 7 for 2, three and one 12 for 4): what "Tick all places" makes of levels split
     * into two lines.
     */
    public function testTwoThousandPlacesFitToo(): void
    {
        $rest = ['per' => '27-63', 'first' => '27', 'bay' => 'ZZ'];
        $all = range(1001, 3000);
        self::assertSame('1001-3000', self::ranges($all));
        $this->svc->addBay(self::sys(), 'A', 2, 0, 'the first bay');
        $web = $this->signIn($this->uiUser('stock_controller'));
        foreach ([[2, 1000, 4999], [3, 1334, 6669], [4, 1500, 4999]] as [$gap, $count, $length]) { // every second, third, fourth place is not ticked
            $ids = array_values(array_filter($all, static fn (int $id): bool => ($id - 1000) % $gap !== 0));
            self::assertSame([$count, $length], [count($ids), strlen(self::ranges($ids))], "gap {$gap}");
            self::assertLessThan(self::LINE_MAX, strlen(self::requestLine($rest + ['places' => self::ranges($ids)])), "gap {$gap}");
            // read in full: its first number and its last
            self::$db->exec("UPDATE bond_place SET id = ? WHERE code = 'A1'", [$ids[0]]);
            self::$db->exec("UPDATE bond_place SET id = ? WHERE code = 'A2'", [$ids[$count - 1]]);
            self::assertSame(['A1', 'A2'], self::printed(self::get($web, ['per' => '27-63', 'first' => '27', 'places' => self::ranges($ids)])), "gap {$gap}");
        }
    }
}
