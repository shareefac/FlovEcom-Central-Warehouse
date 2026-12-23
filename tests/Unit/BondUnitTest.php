<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\Permissions;
use CW\Bond\BondService;
use CW\Output\Fpdf;
use CW\Output\PdfWriter;
use CW\Output\QrCode;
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
     * CW-1288: every place label carries the place's own code as a scan code (QR), readable back from what the page draws: the grid rebuilt from
     * the filled boxes is QrCode::matrix(code) exactly, dark on white, inside its label with its 4 light modules clear of the frame, the big code
     * and the name, at every number of labels a page.
     */
    public function testEachPlaceLabelCarriesItsCodeAsAScanCode(): void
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
                [$grid, $x0, $y0, $m] = self::gridOf($got[$i]['boxes']);
                self::assertSame(self::darkRows(QrCode::matrix($l['code'])), $grid, "{$what}: the scan code says the place's code and nothing else");
                $side = strlen($grid[0]) * $m;
                self::assertGreaterThan(20.0 * 72 / 25.4, $side, "{$what}: at least 2 cm wide, for a handheld");
                $quiet = QrCode::QUIET * $m - 0.2;
                self::assertTrue($x0 - $quiet >= $fx && $x0 + $side + $quiet <= $fx + $fw && $y0 - $side - $quiet >= $fy - $fh && $y0 + $quiet <= $fy,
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
                    $beside = $tx >= $x0 + $side + $quiet || $tx + $width <= $x0 - $quiet;
                    $above = $ty - 0.25 * $size >= $y0 + $quiet || $ty + 0.75 * $size <= $y0 - $side - $quiet;
                    self::assertTrue($beside || $above, "{$what}: \"{$text}\" keeps clear of the scan code");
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
     * The grid the filled boxes make: rows of 1 (dark) and 0; the top-left corner of a QR code is 7 dark modules wide.
     *
     * @param  list<array{float, float, float, float}> $boxes
     * @return array{list<string>, float, float, float} the rows, the left edge, the top edge, one module (points)
     */
    private static function gridOf(array $boxes): array
    {
        $x0 = min(array_column($boxes, 0));
        $top = max(array_column($boxes, 1));
        $first = array_values(array_filter($boxes, static fn (array $b): bool => abs($b[1] - $top) < 0.05 && abs($b[0] - $x0) < 0.05))[0];
        $m = $first[2] / 7;
        $right = max(array_map(static fn (array $b): float => $b[0] + $b[2], $boxes));
        $size = (int) round(($right - $x0) / $m);
        $grid = array_fill(0, $size, str_repeat('0', $size));
        foreach ($boxes as [$x, $y, $w, $h]) {
            self::assertEqualsWithDelta($m, $h, 0.06, 'a filled box is one module high');
            $row = (int) round(($top - $y) / $m);
            for ($i = 0, $c = (int) round(($x - $x0) / $m), $k = (int) round($w / $m); $i < $k; $i++) {
                $grid[$row][$c + $i] = '1';
            }
        }
        return [$grid, $x0, $top, $m];
    }

    /** @param list<list<bool>> $matrix @return list<string> the code's rows without its light border */
    private static function darkRows(array $matrix): array
    {
        $q = QrCode::QUIET;
        return array_map(static fn (array $r): string => implode('', array_map(static fn (bool $d): string => $d ? '1' : '0', array_slice($r, $q, -$q))), array_slice($matrix, $q, -$q));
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
