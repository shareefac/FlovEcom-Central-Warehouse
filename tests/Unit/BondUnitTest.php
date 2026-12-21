<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Auth\Permissions;
use CW\Bond\BondService;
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
