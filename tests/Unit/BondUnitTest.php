<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\Permissions;
use CW\Bond\BondService;
use CW\Output\Code128;
use CW\Output\Fpdf;
use CW\Output\PdfWriter;
use CW\Ui\Controller\BondController;
use CW\Ui\Kernel;
use CW\Ui\Sections;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * CW-1279 B3 (docs/decisions.md BW21-BW33), pure: every refusal of the bond's service and pages has its words, every bond audit action its
 * words, the record kinds and states theirs; the labels' PDF; the bond keeper's bits, routes and menu; the HMRC page's duty states and money.
 */
final class BondUnitTest extends TestCase
{
    protected function tearDown(): void
    {
        Permissions::useLimited(false);
        parent::tearDown();
    }

    /** @return list<string> the error codes a source file throws (new CwException('code', ...)) */
    private static function codes(string $file): array
    {
        preg_match_all("/new CwException\\('([a-z_]+)'/", (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file), $m);
        return array_values(array_unique($m[1]));
    }

    public function testEveryRefusalAndAuditActionHasItsWords(): void
    {
        $codes = array_unique([...self::codes('src/Bond/BondService.php'), ...self::codes('src/Ui/Controller/BondController.php')]);
        self::assertGreaterThan(40, count($codes));
        foreach ($codes as $code) {
            self::assertTrue(isset(Words::BOND_ERROR[$code]) || isset(Words::ERROR[$code]), "{$code}: its words on the Bond pages");
        }
        preg_match_all("/Audit::write\\(\\\$db, \\\$caller, '(bond\\.[a-z_]+)'/", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bond/BondService.php'), $m);
        self::assertGreaterThan(15, count($m[1]));
        foreach ([...$m[1], 'bond.shops_switch', 'staff.bond_keeper_end'] as $action) {
            self::assertTrue(Words::has('AUDIT_ACTION', $action), $action);
        }
        foreach (array_keys(BondService::PREFIX) as $kind) {
            self::assertTrue(Words::has('BOND_KIND', $kind), $kind);
        }
        foreach (['draft', 'open', 'posted', 'abandoned'] as $status) {
            self::assertTrue(Words::has('BOND_STATUS', $status), $status);
        }
        foreach (['owed', 'trial', 'not_liable', 'unknown'] as $state) {
            self::assertTrue(Words::has('BOND_DUTY', $state), $state);
            self::assertArrayHasKey('csv_' . $state, Words::BOND);
        }
        self::assertSame('Bond keeper', Words::ROLE['bond_keeper']);
        foreach (['bond_keeper_off', 'keeper_conflict', 'keeper_mixed'] as $k) {
            self::assertArrayHasKey($k, Words::STAFF, $k);
        }
        self::assertArrayHasKey('bond_keeper_job', Words::ROLES_ERROR);
        // CW-1283 (0108): bays, levels and lines; no row, shelf or spot left in the words of the places
        foreach (['bay_added', 'level_added', 'line_added', 'split'] as $k) {
            self::assertArrayHasKey($k, Words::BOND_NOTICE, $k);
        }
        foreach (['row_added', 'shelf_added', 'spot_added'] as $k) {
            self::assertArrayNotHasKey($k, Words::BOND_NOTICE, $k);
        }
        foreach (['bond.row_add', 'bond.shelf_add', 'bond.spot_add'] as $k) {
            self::assertFalse(Words::has('AUDIT_ACTION', $k), $k);
        }
        self::assertSame('Bays A, B, C... from the door on the left (after Z: AA, AB...); level 1 = floor; lines -1, -2... left to right.', Words::BOND['names_hint']);
        // round 2 (Codex M5, M8): the most places the bond may have, in its words and as the places list's limit; a bay taken meanwhile
        self::assertSame(5000, BondService::PLACES_MAX);
        self::assertStringContainsString(number_format(BondService::PLACES_MAX), Words::BOND_ERROR['places_full']);
        self::assertStringContainsString("LIMIT ' . BondService::PLACES_MAX", (string) file_get_contents(dirname(__DIR__, 2) . '/src/Bond/BondViews.php'));
        self::assertSame('B is taken: choose a bay', Words::say('BOND', 'bay_taken', 'B'));
        foreach ([...array_values(Words::BOND_ERROR), Words::BOND['add_bay_hint'], Words::BOND['change_hint'], Words::SETTING['bond.bays_max'],
            Words::SETTING_HELP['bond.bays_max']] as $text) {
            self::assertDoesNotMatchRegularExpression('/\b(row|rows|shelf|shelves|spot|spots)\b|B3-02/i', $text, $text);
        }
        self::assertArrayHasKey('keeper_never', Words::ROLES_EDIT);
    }

    public function testTheLabelsPdf(): void
    {
        // CW-1283 (0108): the codes of bays, levels and lines (A1, A1-3, ZZ9-99, the longest)
        $labels = [['code' => 'B3', 'name' => 'Elux Mr Blue'], ['code' => 'B3-1', 'name' => 'B3-1'], ['code' => 'ZZ9-99', 'name' => str_repeat('A very long place name ', 6)]];
        $pdf = (new PdfWriter('Bond place labels', '', false, false))->labels($labels, 2)->output();
        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertSame(2, preg_match_all('#/Type\s*/Page\b#', $pdf), 'two a page: three labels on two pages');
        self::assertStringContainsString('(B3-1)', $pdf, 'the code itself');
        self::assertStringContainsString('(Elux Mr Blue)', $pdf, 'the name under it');
        self::assertSame(1, substr_count($pdf, '(B3-1)'), 'a name the same as the code is not printed twice');
        foreach (array_keys(PdfWriter::LABELS_PER_PAGE) as $per) {
            self::assertStringStartsWith('%PDF-', (new PdfWriter('x', '', true, false))->labels($labels, $per)->output(), "{$per} a page");
        }
        $this->expectException(\InvalidArgumentException::class);
        (new PdfWriter('x', '', true, false))->labels($labels, 3);
    }

    /**
     * CW-1308 (the owner, 23 Dec 2026: "why cant wee switch ours to barcode"; was a QR code, CW-1288): every place label carries the place's own
     * code as a line barcode (Code 128), readable back from what the page draws: the bars and gaps are Code128::widths(code) exactly, dark on
     * white, level, under the big code and the name, inside its label with its light border kept, at every number of labels a page.
     */
    public function testEachPlaceLabelCarriesItsCodeAsABarcode(): void
    {
        $labels = [['code' => 'A1-1', 'name' => 'Elux Mr Blue'], ['code' => 'A1', 'name' => 'A1'], ['code' => 'ZZ9-99', 'name' => str_repeat('A very long place name ', 12)],
            ['code' => 'AA1-10', 'name' => ''], ['code' => 'B2', 'name' => 'Top of bay B, by the door'],
            ['code' => 'C1-3', 'name' => 'Hayati Pro Max Plus 6K Fresh Mint 20mg'], ['code' => 'C1-4', 'name' => 'STRAWBERRY-WATERMELON-20MG'],
            ['code' => 'C1-5', 'name' => 'STRAWBERRYWATERMELONLEMONADE']];
        foreach (array_keys(PdfWriter::LABELS_PER_PAGE) as $per) {
            $pdf = (new PdfWriter('Bond place labels', '', false, false))->labels($labels, $per)->output();
            $got = self::drawnLabels($pdf);
            self::assertCount(count($labels), $got, "{$per} a page: a frame for each label");
            foreach ($labels as $i => $l) {
                $what = "{$per} a page, {$l['code']}";
                [$fx, $fy, $fw, $fh] = $got[$i]['frame'];
                self::assertNotSame([], $got[$i]['boxes'], "{$what}: a scan code is drawn");
                $boxes = $got[$i]['boxes'];
                $widths = Code128::widths($l['code']);
                [$x0, $y0, , $high] = $boxes[0]; // the left edge, the top edge
                $last = $boxes[count($boxes) - 1];
                $side = $last[0] + $last[2] - $x0;
                $m = $side / array_sum($widths);
                $drawn = [];
                foreach ($boxes as $k => [$x, $y, $w, $h]) {
                    self::assertEqualsWithDelta([$y0, $high], [$y, $h], 0.02, "{$what}: every bar starts and ends level");
                    if ($k > 0) {
                        $drawn[] = (int) round(($x - $boxes[$k - 1][0] - $boxes[$k - 1][2]) / $m);
                    }
                    $drawn[] = (int) round($w / $m);
                }
                self::assertSame($widths, $drawn, "{$what}: the barcode says the place's code and nothing else");
                $mm = 25.4 / 72;
                self::assertTrue($m * $mm >= 0.5 && $m * $mm <= 1.01, "{$what}: a narrow bar of " . round($m * $mm, 2) . ' mm (half to one), for a cheap scanner and an office printer');
                self::assertGreaterThanOrEqual(15.0, $high * $mm, "{$what}: bars at least 15 mm high, to hit at an angle");
                $quiet = Code128::QUIET * $m - 0.2;
                self::assertTrue($x0 - $quiet >= $fx && $x0 + $side + $quiet <= $fx + $fw && $y0 - $high - 2 / $mm >= $fy - $fh && $y0 <= $fy,
                    "{$what}: inside its label, its light border kept");
                self::assertSame($l['code'], $got[$i]['texts'][0][2] ?? null, "{$what}: the big code people read stays, first");
                $sizes = array_column($got[$i]['texts'], 3);
                self::assertGreaterThan(2 * max([10.0, ...array_slice($sizes, 1)]), $sizes[0], "{$what}: the code is the big text, more than twice the name");
                $name = implode(str_contains($l['name'], ' ') ? ' ' : '', array_column(array_slice($got[$i]['texts'], 1), 2)); // a word split over two lines
                if (strlen($l['name']) > 100) {
                    self::assertStringEndsWith("\x85", $name, "{$what}: a name too long for two lines is cut with an ellipsis");
                } else {
                    self::assertSame($l['name'] === $l['code'] ? '' : $l['name'], $name, "{$what}: the whole name, on one line or two");
                }
                foreach ($got[$i]['texts'] as [$tx, $ty, $text, $size, $width]) {
                    self::assertGreaterThanOrEqual($y0 + 1.0 / $mm, $ty - 0.25 * $size, "{$what}: \"{$text}\" above the barcode, clear of it");
                    self::assertTrue($tx >= $fx && $tx + $width <= $fx + $fw + 0.1, "{$what}: \"{$text}\" inside its label");
                    self::assertTrue($ty + 0.75 * $size <= $fy && $ty - 0.25 * $size >= $fy - $fh, "{$what}: \"{$text}\" inside its label, top to bottom");
                }
            }
        }
    }

    /**
     * The labels of an uncompressed labels PDF, in its order: each frame (x, top, w, h in points), the filled boxes and the texts drawn after it
     * (x, baseline, text, font size, a width from Helvetica's own numbers).
     *
     * @return list<array{frame: array{float, float, float, float}, boxes: list<array{float, float, float, float}>, texts: list<array{float, float, string, float, float}>}>
     */
    private static function drawnLabels(string $pdf): array
    {
        $n = '(-?[\d.]+)';
        preg_match_all("#{$n} {$n} {$n} {$n} re ([fS])\b|BT /F(\d+) {$n} Tf ET|BT {$n} {$n} Td \((.*?)\) Tj ET#", $pdf, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $out = [];
        $size = 0.0;
        $fonts = [];
        $ruler = new Fpdf();
        foreach ($all as $a) {
            if ($a[5] === 'S') {
                $out[] = ['frame' => [(float) $a[1], (float) $a[2], (float) $a[3], abs((float) $a[4])], 'boxes' => [], 'texts' => []];
            } elseif ($a[5] === 'f') {
                $out[array_key_last($out)]['boxes'][] = [(float) $a[1], (float) $a[2], (float) $a[3], abs((float) $a[4])];
            } elseif ($a[7] !== null) {
                $size = (float) $a[7];
                $fonts[$a[6]] ??= count($fonts) === 0 ? 'B' : '';
                $ruler->SetFont('Helvetica', $fonts[$a[6]], $size);
            } elseif ($a[10] !== null && $out !== []) {
                $text = stripslashes($a[10]);
                if (str_starts_with($text, 'Central Warehouse')) {
                    continue; // the page's footer, not a label's
                }
                $out[array_key_last($out)]['texts'][] = [(float) $a[8], (float) $a[9], $text, $size, $ruler->GetStringWidth($text) * 72 / 25.4];
            }
        }
        return $out;
    }

    /**
     * CW-1312 (the owner, 24 Dec 2026: "i will be priinting in a4 sheet the sticker wew can peal off. 3 columns and 9 rows"): the sheets of stickers.
     * Where each sticker lies is written here by hand from the makers' measurements (Label Planet LP27/63 = Avery L4737: 63.5 x 29.6 mm, 7.25 from the
     * left, 15.3 from the top, 66 across, 29.6 down; LP27/70S: 70 x 31.95 mm, 0 from the left, 4.725 from the top, no gaps), never from PdfWriter's own list.
     */
    private const STICKER_SHEETS = [
        '27-63' => ['w' => 63.5, 'h' => 29.6, 'left' => 7.25, 'top' => 15.3, 'across' => 66.0, 'down' => 29.6],
        '27-70' => ['w' => 70.0, 'h' => 31.95, 'left' => 0.0, 'top' => 4.725, 'across' => 70.0, 'down' => 31.95],
    ];

    public function testTheStickersLieOnTheSheetTheyPeelFrom(): void
    {
        self::assertSame(array_keys(self::STICKER_SHEETS), array_keys(PdfWriter::STICKERS));
        $labels = [['code' => 'A1', 'name' => 'A1'], ['code' => 'A1-1', 'name' => 'A1-1'], ['code' => 'A1-2', 'name' => 'Elux Mr Blue'], ['code' => 'AA1-10', 'name' => ''],
            ['code' => 'WW9-99', 'name' => str_repeat('A very long place name ', 6)], ['code' => 'ZZ9-99', 'name' => 'STRAWBERRYWATERMELONLEMONADEANDBANANAICECREAM'],
            ['code' => 'C1', 'name' => 'Shelf {nb}']]; // {nb}: what FPDF turns into the number of pages
        for ($i = 1; $i <= 50; $i++) {
            $labels[] = ['code' => 'B1-' . $i, 'name' => $i % 2 === 0 ? 'Hayati Pro Max Plus 6K' : 'B1-' . $i];
        }
        $mm = 25.4 / 72;
        foreach (self::STICKER_SHEETS as $sheet => $s) {
            foreach ([1, 15, 27] as $first) {
                $pdf = (new PdfWriter('Bond place labels', '', false, false))->stickers($labels, $sheet, $first)->output();
                $pages = self::drawnPages($pdf);
                self::assertCount((int) ceil(($first - 1 + count($labels)) / 27), $pages, "{$sheet} from {$first}: 27 a sheet");
                self::assertSame(1, preg_match('#/MediaBox \[0 0 595\.28 841\.89\]#', $pdf), 'A4');
                self::assertStringNotContainsString('generated ', $pdf, "{$sheet}: no foot line, it would stand on the last stickers");
                self::assertSame(1, preg_match('#^%PDF-1\.7\b.*/ViewerPreferences <</PrintScaling /None /Duplex /Simplex>>#s', $pdf), "{$sheet}: a print window starts at the actual size and one side");
                self::assertSame(0, preg_match('# re S\b| l S\b#', $pdf), "{$sheet}: no frame, a sheet a little off would show it on the next sticker");
                // every bar and every text belongs to the sticker its middle lies on
                $on = [];
                foreach ($pages as $p => $drawn) {
                    foreach ($drawn as $d) {
                        [$x, $y, $w, $h] = [$d['x'] * $mm, 297.0 - $d['top'] * $mm, $d['w'] * $mm, $d['h'] * $mm]; // mm from the left and the top
                        $col = (int) floor(($x + $w / 2 - $s['left']) / $s['across']);
                        $row = (int) floor(($y + $h / 2 - $s['top']) / $s['down']);
                        self::assertTrue($col >= 0 && $col < 3 && $row >= 0 && $row < 9, "{$sheet}: nothing off the stickers");
                        $on[$p * 27 + $row * 3 + $col][] = ['x' => $x - $s['left'] - $col * $s['across'], 'y' => $y - $s['top'] - $row * $s['down'], 'w' => $w, 'h' => $h] + $d;
                    }
                }
                ksort($on);
                self::assertSame(range($first - 1, $first - 2 + count($labels)), array_keys($on), "{$sheet} from {$first}: the stickers used before stay empty, then each in turn");
                foreach (array_values($on) as $i => $drawn) {
                    $l = $labels[$i];
                    $what = "{$sheet} from {$first}, {$l['code']}";
                    $bars = array_values(array_filter($drawn, static fn (array $d): bool => $d['text'] === null));
                    $texts = array_values(array_filter($drawn, static fn (array $d): bool => $d['text'] !== null));
                    foreach ($drawn as $d) {
                        self::assertTrue($d['x'] >= 3.0 && $d['x'] + $d['w'] <= $s['w'] - 3.0 && $d['y'] >= 2.9 && $d['y'] + $d['h'] <= $s['h'] - 2.9,
                            "{$what}: 3 mm clear of the sticker's edge all round (a printer is a little off): " . json_encode($d));
                    }
                    // the barcode: read back from what is drawn
                    $side = end($bars)['x'] + end($bars)['w'] - $bars[0]['x'];
                    $widths = Code128::widths($l['code']);
                    $m = $side / array_sum($widths);
                    $read = [];
                    foreach ($bars as $k => $b) {
                        self::assertEqualsWithDelta([$bars[0]['y'], $bars[0]['h']], [$b['y'], $b['h']], 0.02, "{$what}: every bar starts and ends level");
                        if ($k > 0) {
                            $read[] = (int) round(($b['x'] - $bars[$k - 1]['x'] - $bars[$k - 1]['w']) / $m);
                        }
                        $read[] = (int) round($b['w'] / $m);
                    }
                    self::assertSame($widths, $read, "{$what}: the barcode says the place's code and nothing else");
                    self::assertTrue($m >= 0.42 && $m <= 0.71, "{$what}: a narrow bar of " . round($m, 3) . ' mm');
                    self::assertGreaterThanOrEqual(11.0, $bars[0]['h'], "{$what}: bars at least 11 mm high");
                    self::assertTrue($bars[0]['x'] >= Code128::QUIET * $m - 0.01 && $bars[0]['x'] + $side + Code128::QUIET * $m <= $s['w'] + 0.01, "{$what}: its light ends on its own sticker");
                    self::assertEqualsWithDelta($s['w'] / 2, $bars[0]['x'] + $side / 2, 0.05, "{$what}: in the middle");
                    // the words: the code first, big; the name once, on one line, cut when it is too long
                    self::assertSame($l['code'], $texts[0]['text'], $what);
                    self::assertGreaterThanOrEqual(26.0, $texts[0]['size'], "{$what}: the code is read from the aisle");
                    $named = $l['name'] !== '' && $l['name'] !== $l['code'];
                    self::assertCount($named ? 2 : 1, $texts, "{$what}: a name the same as the code is not printed twice");
                    if ($named) {
                        self::assertTrue($texts[1]['text'] === $l['name'] || str_ends_with($texts[1]['text'], "\x85") && str_starts_with($l['name'], substr($texts[1]['text'], 0, -1)), "{$what}: the name, or its start");
                        self::assertSame(strlen($l['name']) > 40, $texts[1]['text'] !== $l['name'], "{$what}: only a long name is cut");
                        self::assertGreaterThanOrEqual(8.0, $texts[1]['size'], $what);
                        self::assertGreaterThanOrEqual($texts[0]['y'] + $texts[0]['h'], $texts[1]['y'], "{$what}: the name under the code, clear of it");
                    }
                    $last = end($texts);
                    self::assertGreaterThanOrEqual($last['y'] + $last['h'] + 0.8, $bars[0]['y'], "{$what}: the words above the bars, clear of them");
                }
            }
        }
        foreach ([['27-64', 1], ['27', 1], ['27-63', 0], ['27-63', 28]] as [$sheet, $first]) {
            try {
                (new PdfWriter('x', '', true, false))->stickers($labels, $sheet, $first);
                self::fail("refused: {$sheet} from {$first}");
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * What each page of an uncompressed PDF draws, in points: its filled boxes and its texts (`top` from the foot of the page; a text's box runs from the top
     * of its capitals, 0.72 of its size, to its lowest letters, 0.22 under its line; its width from Helvetica's own numbers).
     *
     * @return list<list<array{x: float, top: float, w: float, h: float, text: ?string, size: float}>>
     */
    private static function drawnPages(string $pdf): array
    {
        $n = '(-?[\d.]+)';
        $ruler = new Fpdf();
        $out = [];
        preg_match_all('#stream\n(.*?)\nendstream#s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            if (str_starts_with($stream, '/CIDInit')) {
                continue; // a font's table of letters, no page
            }
            preg_match_all("#{$n} {$n} {$n} {$n} re f\b|BT /F(\d+) {$n} Tf ET|BT {$n} {$n} Td \((.*?)\) Tj ET#", $stream, $all, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            $page = [];
            $size = 0.0;
            foreach ($all as $a) {
                if ($a[1] !== null) {
                    $page[] = ['x' => (float) $a[1], 'top' => (float) $a[2], 'w' => (float) $a[3], 'h' => abs((float) $a[4]), 'text' => null, 'size' => 0.0];
                } elseif ($a[6] !== null) {
                    $size = (float) $a[6];
                    $ruler->SetFont('Helvetica', $size >= 20 ? 'B' : '', $size);
                } else {
                    $text = stripslashes((string) $a[9]);
                    // a code has capitals and figures only: nothing of it goes under its line
                    $page[] = ['x' => (float) $a[7], 'top' => (float) $a[8] + 0.72 * $size, 'w' => $ruler->GetStringWidth($text) * 72 / 25.4,
                        'h' => ($size >= 20 ? 0.72 : 0.94) * $size, 'text' => $text, 'size' => $size];
                }
            }
            $out[] = $page;
        }
        return $out;
    }

    /** Code 128 itself: a label worked out by hand from the standard's table, the shape of every sign, and what it refuses. */
    public function testABarcodeIsCode128(): void
    {
        // start B (104), A (33), 1 (17), - (13), 1 (17), the check sign (104 + 33 + 2 x 17 + 3 x 13 + 4 x 17 = 278, 72 over 2 x 103), stop
        self::assertSame(array_map(intval(...), str_split('211214' . '111323' . '123221' . '122132' . '123221' . '122411' . '2331112')), Code128::widths('A1-1'));
        $seen = [];
        for ($c = 32; $c < 127; $c++) {
            $w = Code128::widths(chr($c));
            self::assertCount(6 * 3 + 7, $w);
            $sign = array_slice($w, 6, 6);
            self::assertSame(11, array_sum($sign), 'a sign is 11 wide');
            self::assertSame(0, ($sign[0] + $sign[2] + $sign[4]) % 2, 'its bars are an even number wide');
            $seen[implode('', $sign)] = true;
        }
        self::assertCount(95, $seen, 'every sign has its own bars');
        foreach (['', "A1\n", 'Ä1', str_repeat('A', Code128::MAX_TEXT + 1)] as $bad) {
            try {
                Code128::widths($bad);
                self::fail('refused: ' . $bad);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTheKeepersBitsRoutesAndMenu(): void
    {
        self::assertSame(0, Permissions::limitedMask(['stock_controller']));
        self::assertSame(1, Permissions::limitedMask(['owner_view']));
        self::assertSame(2, Permissions::limitedMask(['bond_keeper']));
        self::assertSame(3, Permissions::limitedMask(['bond_keeper', 'owner_view']));
        self::assertSame(['owner_view', 'bond_keeper'], Permissions::limitedJobs(['bond_keeper', 'viewer', 'owner_view']));
        self::assertTrue(Permissions::mixedLimited(['bond_keeper', 'stock_controller']));
        self::assertSame([], Kernel::limitedAny(['stock_controller']));
        foreach (['GET /ui/chat/people', 'POST /ui/chat/poll', 'GET /ui/profit/not-billed'] as $route) {
            self::assertContains($route, Kernel::LIMITED_ANY, $route);
            self::assertNotContains($route, Kernel::limitedAny(['bond_keeper']), $route);
        }
        // off: the keeper has no menu at all; on: the Bond only, without the shops' switch; the stock controller has all of it
        Permissions::useLimited(false);
        self::assertSame([], Sections::menu(['bond_keeper']));
        Permissions::useLimitedSwitches(['bond_keeper' => true]);
        self::assertSame(['bond'], array_column(Sections::menu(['bond_keeper']), 'key'));
        $pages = static fn (array $roles): array => array_merge(...array_values(array_map(static fn (array $t): array => array_column($t['pages'], 'key'),
            Sections::visible($roles)['bond'])));
        self::assertSame(['bond_by_place', 'bond_by_item', 'bond_journal', 'bond_put_ins', 'bond_take_outs', 'bond_moves', 'bond_counts', 'bond_release', 'bond_places',
            'bond_items'], $pages(['bond_keeper']));
        self::assertContains('bond_shops', $pages(['stock_controller']));
        self::assertNotContains('bond', array_column(Sections::menu(['reviewer']), 'key'), 'the reviewer does not hold the bond');
        self::assertNotContains('bond', array_column(Sections::menu(['admin']), 'key'), 'nor Admin');
        // the create buttons are bond.record's: the keeper's, never on a person who only looks
        $f = Sections::frame(['bond_keeper'], [], '/ui/bond/put-ins');
        self::assertSame([Words::NEW['bond_put_ins']], array_column($f['actions'], 'label'));
        self::assertTrue($f['nav'][0]['open'], 'its one section always open');
    }

    public function testTheDutyOfALineInWordsAndMoney(): void
    {
        $l = static fn (?bool $liable, ?string $ml, ?int $duty, bool $trial): array => ['duty_liable' => $liable, 'ml' => $ml, 'duty_pence' => $duty, 'trial' => $trial];
        self::assertSame('owed', BondController::dutyState($l(true, '1.2', 264, false)));
        self::assertSame('trial', BondController::dutyState($l(true, '1.2', 264, true)));
        self::assertSame('not_liable', BondController::dutyState($l(false, '1.2', null, true)));
        self::assertSame('unknown', BondController::dutyState($l(null, '1.2', null, false)));
        self::assertSame('unknown', BondController::dutyState($l(true, null, null, false)));
        // fix round 2 (#19, BW54): liable, ml known, no duty worked out (a device kit with ml): not known, never "no duty"; not liable: no duty
        self::assertSame('unknown', BondController::dutyState($l(true, '2.0', null, false)));
        self::assertSame('not_liable', BondController::dutyState($l(false, null, null, false)));
        self::assertSame(['2.64', '-0.52', '0.00', '1234.05'], [BondController::gbp(264), BondController::gbp(-52), BondController::gbp(0), BondController::gbp(123405)]);
        self::assertSame(['12.0', '-1,234.5'], [\CW\Bond\BondViews::tenths(120), \CW\Bond\BondViews::tenths(-12345)]);
        self::assertSame('12.0', \CW\Bond\BondViews::mlTotal(10, '1.2'));
        self::assertNull(\CW\Bond\BondViews::mlTotal(10, null));
    }
}
