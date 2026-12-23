<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Admin\Warehouses;
use CW\Bond\BondInvariants;
use CW\Bond\BondService;
use CW\Bond\BondSwitch;
use CW\Bond\BondViews;
use CW\Bond\ReleaseList;
use CW\Caller;
use CW\Catalogue\ItemCards;
use CW\Clock;
use CW\Items\ItemOwners;
use CW\Queues\Corrections;
use CW\Reservations;
use CW\Stock;
use CW\Tests\Support\BondTestCase;
use CW\Tests\Support\HookStatement;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;
use CW\Ui\Controller\BondController;

/**
 * CW-1279 fix round 2 (the Codex final review, review/codex_final2.txt; docs/decisions.md BW43-): a reservation pairs the bond only with the
 * warehouse its channel sells from as read in its own transaction (#1); the release list never releases the same paid shortage twice over a
 * deficit here (#2); a place holds at most PLACE_ITEMS_MAX items and a count sheet is refused whole, never cut (#3); a duty-paid take-out stays so
 * (#4); a line (was a spot; CW-1283) is added only as one is switched on (#5); an item's opening stays closed across admissions (#6); one instant
 * per posting (#10); the bond switched off under its lock, an open count keeps it on (#11); shop-owned items and the bond exclude each other (#12);
 * an ERPNext correction of a bond item is never ready (#13); withdraw takes the balance before the item (#14); active lines (#17); a place's whole
 * code (#18);
 * a liable line with no duty is not known (#19); the files in one snapshot (#20); BI5 compares each leg with its line (#21).
 */
final class BondFinalReview2Test extends BondTestCase
{
    protected function tearDown(): void
    {
        HookStatement::$hook = null;
        RecordingStatement::$sql = [];
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2027-04-01') WHERE setting_key = 'bond.duty_from'");
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2027-03-31') WHERE setting_key = 'bond.put_in_from_main_until'");
        parent::tearDown();
    }

    private static function hooked(): \CW\Db
    {
        $db = TestDb::connect();
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookStatement::class, []]);
        return $db;
    }

    /** @return array{on_hand: int, allocated: int, held: int} */
    private static function balance(int $sku, string $warehouse): array
    {
        $r = self::$db->one('SELECT b.on_hand, b.allocated, b.held FROM stock_balance b JOIN warehouse w ON w.id = b.warehouse_id WHERE w.code = ? AND b.sku_id = ?',
            [$warehouse, $sku]);
        return ['on_hand' => (int) ($r['on_hand'] ?? 0), 'allocated' => (int) ($r['allocated'] ?? 0), 'held' => (int) ($r['held'] ?? 0)];
    }

    // ---- #1: the reservation's warehouse is read in its own transaction; the bond is added only with it -------------------------------------

    public function testAReserveBooksWhereItsChannelSellsFromInsideItsTransactionWithTheBondOnlyThere(): void
    {
        $this->makeBond();
        self::$db->exec("INSERT INTO warehouse (code, name, is_sellable) VALUES ('MAIN2', 'Second building', 1)");
        $vb = $this->site('vb', 'live', 'MAIN2');
        $sku = $this->bondItem(5);
        $this->putIn($sku, 'B1', 5);
        $this->listing($vb, 'V1', $sku);
        (new BondSwitch(self::$db, $this->stock))->set(self::sys(), true, 'show the bond on the shops');
        // The checkout reads its channel (MAIN2); the channel moves to MAIN (and shows the bond there) before the checkout's transaction.
        $rec = self::hooked();
        $moved = false;
        HookStatement::$hook = function (string $sql) use (&$moved, $vb): void {
            if (!$moved && str_contains($sql, 'sell_warehouse_id')) {
                $moved = true;
                $this->ok($this->stock->assignSellableWarehouse(self::staff(), (int) $vb->channelId, 'MAIN', $this->key('wh')));
            }
        };
        $r = (new Reservations($rec, new Stock($rec), fn (): \DateTimeImmutable => $this->now))->reserve($vb, 'O1', [self::line('V1', 'a', 'b', 'c', 'd', 'e')],
            $this->key('reserve'));
        HookStatement::$hook = null;
        self::assertTrue($moved);
        self::assertSame(201, $r->status, (string) json_encode($r->body));
        // The hold is where the channel sells from now (MAIN, the bond shown with it), never MAIN2 with the bond's units on top.
        self::assertSame(['on_hand' => 0, 'allocated' => 0, 'held' => 5], self::balance($sku, 'MAIN'));
        self::assertSame(['on_hand' => 0, 'allocated' => 0, 'held' => 0], self::balance($sku, 'MAIN2'));
        self::assertSame(0, $this->view($vb, 'V1')['available'], 'the five are promised once');
    }

    public function testAHoldMadeBeforeAChannelsMoveIsExtendedOnItsOwnWarehousesFigure(): void
    {
        $this->makeBond();
        self::$db->exec("INSERT INTO warehouse (code, name, is_sellable) VALUES ('MAIN2', 'Second building', 1)");
        $vb = $this->site('vb', 'live', 'MAIN2');
        $sku = $this->bondItem(10);
        $this->putIn($sku, 'B1', 10);
        $this->book('goods_in', $sku, 7, 'MAIN2');
        $this->listing($vb, 'V1', $sku);
        (new BondSwitch(self::$db, $this->stock))->set(self::sys(), true, 'show the bond on the shops');
        $two = self::line('V1', 'a', 'b');
        $r = $this->reserve($vb, 'O1', [$two]);
        self::assertSame([201, 5], [$r->status, $r->body['lines'][0]['available']]);
        $this->ok($this->stock->assignSellableWarehouse(self::staff(), (int) $vb->channelId, 'MAIN', $this->key('wh')));
        // The hold sits at MAIN2: its extension says MAIN2's figure, never MAIN2's plus the bond (shown with MAIN only).
        $r = $this->reserve($vb, 'O1', [$two]);
        self::assertSame([200, 'extended', 5], [$r->status, $r->body['result'], $r->body['lines'][0]['available']]);
    }

    // ---- #2: the release list over a deficit here --------------------------------------------------------------------------------------------

    public function testTheReleaseListNeverReleasesTheSamePaidShortageTwiceOverADeficitHere(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(20);
        $this->listing($site, 'V1', $sku);
        $this->putIn($sku, 'B1', 20);
        (new BondSwitch(self::$db, $this->stock))->set(self::sys(), true, 'show the bond on the shops');
        $this->ok($this->commit($site, 'O1', [self::line('V1', 'a1', 'a2', 'a3', 'a4', 'a5')], 'unreserved'));
        $this->book('adjustment', $sku, -5);
        // Codex's case: here -5, 5 paid, the bond 20. Nothing is suggested or taken out from the list while here is below 0.
        $i = (new ReleaseList(self::$db))->items($sku)['items'][0];
        self::assertSame([5, 5, 0], [$i['deficit'], $i['paid_short'], $i['suggest']]);
        self::refused(409, 'deficit_here', fn () => $this->takeOut($sku, 'B1', 5, true));
        // Counted here (0 on the shelf): the paid shortage is suggested and released once; a second form of the same list is refused.
        $this->now = $this->now->modify('+1 minute');
        $this->book('count', $sku, 0, 'MAIN', Clock::iso(Clock::db($this->now)));
        $i = (new ReleaseList(self::$db))->items($sku)['items'][0];
        self::assertSame([0, 5, 5], [$i['deficit'], $i['paid_short'], $i['suggest']]);
        $this->takeOut($sku, 'B1', 5, true);
        self::refused(409, 'over_shortage', fn () => $this->takeOut($sku, 'B1', 5, true));
        $this->assertBal(5, 5, 0, $sku);
        $this->assertBal(15, 0, 0, $sku, 'BOND');
    }

    // ---- #3: a place holds at most PLACE_ITEMS_MAX items; a count is refused whole, never cut ------------------------------------------------

    public function testAPlaceHoldsAtMostItsItemsAndACountSheetIsRefusedWholeNeverCut(): void
    {
        $this->makeBond();
        $skus = [];
        for ($i = 0; $i <= BondService::PLACE_ITEMS_MAX; $i++) {
            $skus[] = $sku = $this->item('legacy', 3);
            $this->bond->admit(self::sys(), $sku);
        }
        $full = array_slice($skus, 0, BondService::PLACE_ITEMS_MAX);
        $extra = $skus[BondService::PLACE_ITEMS_MAX];
        $this->bond->putIn(self::sys(), self::form(), array_map(static fn (int $s): array => ['sku_id' => $s, 'place_id' => self::place('B1'), 'qty' => 1], $full));
        // One more item onto the full place: refused (a put-in, a move); more of an item it holds, or onto another place: fine.
        self::refused(409, 'place_full', fn () => $this->putIn($extra, 'B1', 1));
        $this->putIn($extra, 'B2', 2);
        self::refused(409, 'place_full', fn () => $this->bond->move(self::sys(), self::form(), [['sku_id' => $extra, 'from_place_id' => self::place('B2'),
            'to_place_id' => self::place('B1'), 'qty' => 1]]));
        $this->putIn($full[0], 'B1', 1, null, 'more of the same box');
        // The full place counts on one sheet; an item found there beyond the limit is refused, a sheet longer than a count takes is refused whole.
        $sheet = $this->bond->openCount(self::sys(), self::form(), self::place('B1'));
        $lines = array_map(static fn (int $s): array => ['sku_id' => $s, 'counted' => $s === $full[0] ? 2 : 1], $full);
        self::refused(409, 'place_full', fn () => $this->bond->postCount(self::sys(), $sheet['doc_id'], 1, [...$lines, ['sku_id' => $extra, 'counted' => 1,
            'reason' => 'found one more box']]));
        self::refused(422, 'count_too_long', fn () => $this->bond->postCount(self::sys(), $sheet['doc_id'], 1,
            array_map(static fn (int $i): array => ['sku_id' => 1_000_000 + $i, 'counted' => 0], range(1, BondService::COUNT_LINES_MAX + 1))));
        $r = $this->bond->postCount(self::sys(), $sheet['doc_id'], 1, [...$lines, ['sku_id' => $extra, 'counted' => 0]]);
        self::assertSame([BondService::PLACE_ITEMS_MAX + 1, 0], [$r['lines'], $r['differences']], 'every line posted, none cut');
    }

    // ---- #4: a take-out's duty is its line's, whatever bond.duty_from says later --------------------------------------------------------------

    public function testATakeOutPostedWithDutyOwedIsNeverCorrectedAfterTheDutyStartMoves(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(30);
        $this->putIn($sku, 'B1', 20);
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-01') WHERE setting_key = 'bond.duty_from'");
        $t = $this->takeOut($sku, 'B1', 10);
        $line = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$t['doc_id']]);
        self::assertSame(0, (int) self::$db->value('SELECT trial FROM bond_line WHERE id = ?', [$line]), 'duty owed on it');
        // The duty start moved to April afterwards: the line stays duty-paid; its units never go back into the bond.
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2027-04-01') WHERE setting_key = 'bond.duty_from'");
        self::refused(409, 'duty_paid', fn () => $this->bond->correct(self::sys(), self::form(), $line, 10, 'typed it twice'));
        $this->assertBal(10, 0, 0, $sku, 'BOND');
    }

    // ---- #5: a new line only as a line is switched on ----------------------------------------------------------------------------------------

    public function testALineIsAddedOnlyToALevelThatIsOnEmptyAndNotCounted(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(20);
        $level = self::place('B1');
        $this->bond->splitLevel(self::sys(), $level, 2, 'two stacks side by side');
        $this->bond->setPlaceActive(self::sys(), $level, false, 'not used now');
        self::refused(409, 'place_off', fn () => $this->bond->addLine(self::sys(), $level, 'a third stack'));
        // On again with its lines off: it takes stock itself, and then no line is added to it.
        $this->bond->setPlaceActive(self::sys(), $level, true, 'used again');
        $this->putIn($sku, 'B1', 5);
        self::refused(409, 'level_holds_stock', fn () => $this->bond->addLine(self::sys(), $level, 'a third stack'));
        $this->bond->move(self::sys(), self::form(), [['sku_id' => $sku, 'from_place_id' => $level, 'to_place_id' => self::place('B2'), 'qty' => 5]]);
        $c = $this->bond->openCount(self::sys(), self::form(), $level);
        self::refused(409, 'place_counting', fn () => $this->bond->addLine(self::sys(), $level, 'a third stack'));
        $this->bond->abandonCount(self::sys(), $c['doc_id'], 1, 'opened the wrong place');
        $id = $this->bond->addLine(self::sys(), $level, 'a third stack');
        self::assertSame('B1-3', (string) self::$db->value('SELECT code FROM bond_place WHERE id = ?', [$id]));
    }

    // ---- #6: an item's opening, once closed, stays closed -------------------------------------------------------------------------------------

    public function testAnOpeningClosedStaysClosedAcrossAWithdrawalAndANewAdmission(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(20);
        $this->putIn($sku, 'B1', 5);
        $this->bond->closeOpening(self::sys(), $sku, 15, 'Elux counted place by place');
        $this->takeOut($sku, 'B1', 5);
        $this->bond->withdraw(self::sys(), $sku, 'out of the trial');
        $this->bond->admit(self::sys(), $sku, 'back in the trial');
        self::refused(403, 'second_put_in', fn () => $this->putIn($sku, 'B2', 5, $this->keeper()));
        self::refused(409, 'opening_closed', fn () => $this->bond->closeOpening(self::sys(), $sku, 20, 'again'));
        $this->putIn($sku, 'B2', 5, $this->staffUser('stock_controller'), 'a second box after the trial restarted');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM bond_opening WHERE sku_id = ? AND level_id = ?', [$sku, self::place('B2')]));
        $row = array_values(array_filter((new BondViews(self::$db))->admitted((int) BondService::bondWarehouse(self::$db)['id'])['rows'],
            static fn (array $r): bool => $r['active']))[0];
        self::assertNotNull($row['opening_closed_at'], 'the open admission shows its item\'s opening closed');
    }

    // ---- #10: one instant per posting ---------------------------------------------------------------------------------------------------------

    public function testAPostingHasOneInstantTakenAfterItsLocks(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(30);
        $this->putIn($sku, 'B1', 20);
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-27') WHERE setting_key = 'bond.duty_from'");
        // The first read of the clock 23:59:59.5 UK on 26 Sep, every later one past midnight: a posting that waited for a lock across it.
        $calls = 0;
        $svc = new BondService(self::$db, $this->stock, static function () use (&$calls): \DateTimeImmutable {
            return new \DateTimeImmutable($calls++ === 0 ? '2026-09-26 22:59:59.500000' : '2026-09-26 23:00:00.500000', Clock::utc());
        });
        $t = $svc->takeOut(self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place('B1'), 'qty' => 10]]);
        $posted = (string) self::$db->value('SELECT posted_at FROM bond_doc WHERE id = ?', [$t['doc_id']]);
        $times = [...self::$db->column('SELECT created_at FROM bond_line WHERE doc_id = ?', [$t['doc_id']]),
            ...self::$db->column('SELECT at FROM bond_journal WHERE doc_id = ?', [$t['doc_id']]),
            ...self::$db->column('SELECT effective_at FROM stock_ledger WHERE doc_ref = ?', [$t['number']])];
        self::assertSame(['2026-09-26 23:00:00.500000'], array_values(array_unique(array_map('strval', [$posted, ...$times]))), 'one instant, after the locks');
        self::assertSame(0, (int) self::$db->value('SELECT trial FROM bond_line WHERE doc_id = ?', [$t['doc_id']]), 'judged on its UK day: 27 Sep, duty owed');
        // A put-in whose last day ends while it waits: judged on its posting's instant.
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-26') WHERE setting_key = 'bond.put_in_from_main_until'");
        $calls = 0;
        self::refused(409, 'put_in_closed', fn () => $svc->putIn(self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place('B2'), 'qty' => 1]]));
    }

    // ---- #11: switching the bond warehouse off ------------------------------------------------------------------------------------------------

    public function testTheBondIsSwitchedOffOnlyWithNoOpenCountAndNoRecordBooksIntoItAfter(): void
    {
        $bondId = $this->makeBond();
        $sku = $this->bondItem(10);
        $reviewer = $this->staffUser('reviewer');
        $wh = new Warehouses(self::$db);
        // An open count of an empty place keeps it on (switched off, the sheet could be neither posted nor abandoned).
        $c = $this->bond->openCount(self::sys(), self::form(), self::place('B1'));
        $e = self::refused(409, 'warehouse_not_empty', fn () => $wh->setActive($reviewer, $bondId, false, 'the bond is closed for now'));
        self::assertSame(['counts'], $e->detail['why']);
        $this->bond->abandonCount(self::sys(), $c['doc_id'], 1, 'opened by mistake');
        // A put-in that read the bond on, then the bond (empty) switched off before it locks: refused under the lock, nothing booked.
        $rec = self::hooked();
        $off = false;
        HookStatement::$hook = static function (string $sql) use (&$off, $wh, $reviewer, $bondId): void {
            if (!$off && str_contains($sql, "WHERE kind = 'bond'")) {
                $off = true;
                $wh->setActive($reviewer, $bondId, false, 'the bond is closed for now');
            }
        };
        $svc = new BondService($rec, new Stock($rec), fn (): \DateTimeImmutable => $this->now);
        self::refused(409, 'bond_off', fn () => $svc->putIn(self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place('B1'), 'qty' => 4]]));
        HookStatement::$hook = null;
        self::assertTrue($off);
        $this->assertBal(10, 0, 0, $sku);
        $this->assertBal(0, 0, 0, $sku, 'BOND');
    }

    /**
     * CW-1283 round 2 (Codex M7): splitting an EMPTY level (no move record) takes the bond's lock before its places too: a split that read the bond
     * on, then the bond (empty) switched off before it locks, is refused under the lock (409 bond_off) and makes no line.
     */
    public function testSplittingAnEmptyLevelTakesTheBondsLockAndIsRefusedOnceTheBondIsOff(): void
    {
        $bondId = $this->makeBond();
        $reviewer = $this->staffUser('reviewer');
        $wh = new Warehouses(self::$db);
        $level = self::place('B1');
        $rec = self::hooked();
        $off = false;
        HookStatement::$hook = static function (string $sql) use (&$off, $wh, $reviewer, $bondId): void {
            // after the split read whether the level holds anything (before any lock): the bond is switched off by someone else
            if (!$off && str_contains($sql, 'FROM bond_stock WHERE place_id = ? AND qty > 0 LIMIT 1')) {
                $off = true;
                $wh->setActive($reviewer, $bondId, false, 'the bond is closed for now');
            }
        };
        $svc = new BondService($rec, new Stock($rec), fn (): \DateTimeImmutable => $this->now);
        try {
            self::refused(409, 'bond_off', fn () => $svc->splitLevel(self::sys(), $level, 2, 'two stacks side by side'));
        } finally {
            HookStatement::$hook = null;
        }
        self::assertTrue($off);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM bond_place WHERE parent_id = ?', [$level]), 'no line made in a switched-off bond');
    }

    /**
     * CW-1283 round 2 (Codex L3): the nightly place checks report in the walking order (BI3's lines under another level, BI7's frozen places),
     * whatever order the places were made in.
     */
    public function testTheNightlyPlaceChecksReportInTheWalkingOrder(): void
    {
        $this->bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        foreach (['AA', 'Z', 'A'] as $bay) {
            $this->bond->addBay(self::sys(), $bay, 1, 1, 'a bay of one level with one line');
        }
        $moves = ['AA1-1' => 'A1', 'Z1-1' => 'AA1', 'A1-1' => 'Z1'];
        try {
            foreach ($moves as $line => $level) {
                self::$db->exec('UPDATE bond_place SET parent_id = ? WHERE id = ?', [self::place($level), self::place($line)]);
            }
            self::$db->exec("UPDATE bond_place SET open_count_doc_id = 999999 WHERE code IN ('AA1', 'Z1', 'A1')");
            $v = BondInvariants::check(self::$db);
            $codes = static fn (string $pattern): array => array_values(array_filter(array_map(static fn (string $x): ?string => preg_match($pattern, $x, $m) === 1
                ? $m[1] : null, $v)));
            self::assertSame(['A1-1', 'Z1-1', 'AA1-1'], $codes('/^BI3 line (\S+):/'), implode("\n", $v));
            self::assertSame(['A1', 'Z1', 'AA1'], $codes('/^BI7 place (\S+) is frozen/'), implode("\n", $v));
        } finally {
            foreach (array_keys($moves) as $line) {
                self::$db->exec('UPDATE bond_place SET parent_id = ? WHERE id = ?', [self::place(strstr($line, '-', true)), self::place($line)]);
            }
            self::$db->exec('UPDATE bond_place SET open_count_doc_id = NULL');
        }
    }

    // ---- #12: our own stock only ---------------------------------------------------------------------------------------------------------------

    public function testAShopsOwnItemIsNeverAdmittedAndAnAdmittedItemNeverMadeAShopsOwn(): void
    {
        $this->makeBond();
        $this->site('vapebig', 'live');
        $owners = new ItemOwners(self::$db);
        $own = $this->item('strict', 5);
        $owners->add(Caller::system('own_items_kit'), (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$own]), 'Vape Big\'s own goods');
        self::refused(409, 'own_item', fn () => $this->bond->admit(self::sys(), $own));
        $ours = $this->bondItem(5);
        $code = (string) self::$db->value('SELECT code FROM sku WHERE id = ?', [$ours]);
        self::refused(409, 'bond_item', fn () => $owners->add(Caller::system('own_items_kit'), $code, 'by mistake'));
        self::refused(409, 'bond_item', fn () => $owners->markItems(Caller::system('own_items_kit'), [$ours], '2026-09-26 00:00:00', 'by mistake'));
        try {
            $owners->markItems(Caller::system('own_items_kit'), [$ours], '2026-09-26 00:00:00', 'by mistake');
        } catch (\CW\CwException $e) {
            self::assertStringContainsString('allowed in the bonded warehouse', $e->getMessage(), 'the word of the pages (BE19), as add() says it');
        }
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM item_owner WHERE sku_id = ?', [$ours]));
    }

    // ---- #13: an ERPNext correction of a bond item is never ready ----------------------------------------------------------------------------

    public function testAnErpCorrectionOfABondItemHasItsOwnReasonBeforeTheBatchIsChosen(): void
    {
        $this->makeBond();
        $bonded = $this->bondItem(5);
        $plain = $this->item('strict', 5);
        $main = self::warehouseId('MAIN');
        $at = '2026-09-26 10:00:00.000000';
        $facts = Corrections::facts(self::$db, [['id' => 1, 'warehouse_id' => $main, 'sku_id' => $bonded, 'detail' => [], 'at' => $at],
            ['id' => 2, 'warehouse_id' => $main, 'sku_id' => $plain, 'detail' => [], 'at' => $at]]);
        self::assertSame([true, false], [$facts[1]['bond'] ?? null, $facts[2]['bond'] ?? null]);
        self::assertSame(['code' => 'bond'], Corrections::why($at, ['delta' => 1, 'newer' => false], $facts[1], 100));
        self::assertNull(Corrections::why($at, ['delta' => 1, 'newer' => false], $facts[2], 100));
    }

    // ---- #14: withdraw locks the balance before the item ---------------------------------------------------------------------------------------

    public function testWithdrawTakesTheBalanceBeforeTheItemRow(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(5);
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        RecordingStatement::$sql = [];
        (new BondService($rec, new Stock($rec), fn (): \DateTimeImmutable => $this->now))->withdraw(self::sys(), $sku, 'not in the trial');
        $first = static function (string $needle): int {
            foreach (RecordingStatement::$sql as $i => $q) {
                if (str_contains($q, $needle)) {
                    return $i;
                }
            }
            return -1;
        };
        $balance = $first('FROM stock_balance WHERE warehouse_id = ? AND sku_id = ? FOR UPDATE');
        $item = $first('FROM sku WHERE id = ? FOR UPDATE');
        self::assertGreaterThan(-1, $balance);
        self::assertGreaterThan($balance, $item, 'the balance, then the item row (Stock::setPolicy\'s order): ' . implode("\n", RecordingStatement::$sql));
        self::assertNull(self::$db->value('SELECT id FROM bond_item WHERE active_sku_id = ?', [$sku]));
    }

    // ---- #17, #18: places ------------------------------------------------------------------------------------------------------------------------

    public function testALevelWithItsLinesOffCountsActiveLinesAndAPlaceIsReadByItsWholeCode(): void
    {
        $bondId = $this->makeBond();
        $this->bond->splitLevel(self::sys(), self::place('B1'), 2, 'two stacks side by side');
        $this->bond->setPlaceActive(self::sys(), self::place('B1-1'), false, 'not used');
        $this->bond->setPlaceActive(self::sys(), self::place('B1-2'), false, 'not used');
        $this->bond->renamePlace(self::sys(), self::place('B2'), 'Top shelf', 'labels');
        $v = new BondViews(self::$db);
        $level = array_values(array_filter($v->places($bondId), static fn (array $p): bool => $p['code'] === 'B1'))[0];
        self::assertSame([2, 0], [$level['lines'], $level['active_lines'] ?? null]);
        self::assertSame(self::place('B1'), $v->placeFromText($bondId, 'b1'));
        self::assertSame(self::place('B1-2'), $v->placeFromText($bondId, ' B1-2 '));
        self::assertSame(self::place('B2'), $v->placeFromText($bondId, 'B2 Top shelf'));
        // CW-1283: the whole code only; the old naming, a padded line, a longer code and another name are no place
        foreach (['B1-02', 'B1-2-3', 'B1x', 'B1/2', 'B2 Bottom shelf', 'B1-0', 'B1-', 'B12', 'B1-01', 'B1-01-02'] as $bad) {
            self::assertNull($v->placeFromText($bondId, $bad), $bad);
        }
    }

    // ---- #19: a liable line whose duty is not worked out is not known -------------------------------------------------------------------------

    public function testALiableDeviceKitWithMlIsNotKnownNeverNoDuty(): void
    {
        $this->makeBond();
        $kit = $this->item('strict', 10);
        (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $kit, 0,
            ['product_type' => 'device_kit', 'liquid_ml' => '2', 'nicotine_mg' => '20', 'duty_liable' => 'yes']);
        $this->bond->admit(self::sys(), $kit);
        $this->putIn($kit, 'B1', 5);
        $this->takeOut($kit, 'B1', 2);
        $v = new BondViews(self::$db);
        $line = $v->takeOutLines(null, null)[0];
        self::assertSame([true, '2.0', null], [$line['duty_liable'], $line['ml'], $line['duty_pence']]);
        self::assertSame('unknown', BondController::dutyState($line));
        self::assertSame(1, $v->takeOutTotals(null, null)['unknown']);
    }

    // ---- #20: a file is read in one snapshot ------------------------------------------------------------------------------------------------------

    public function testATakeOutFileIsOneSnapshotEvenWhenARecordIsPostedBetweenItsPages(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(30);
        $this->putIn($sku, 'B1', 20);
        foreach ([1, 2, 3] as $q) {
            $this->now = $this->now->modify('+1 minute');
            $this->takeOut($sku, 'B1', $q);
        }
        $rec = self::hooked();
        $posted = false;
        HookStatement::$hook = function (string $sql) use (&$posted, $sku): void {
            if (!$posted && str_contains($sql, 'FROM bond_line l JOIN bond_doc d')) {
                $posted = true;
                $this->now = $this->now->modify('+1 minute');
                $this->takeOut($sku, 'B1', 4);
            }
        };
        $rows = (new BondViews($rec, 2))->exportTakeOutLines(null, null);
        HookStatement::$hook = null;
        self::assertTrue($posted);
        self::assertSame([3, 2, 1], array_column($rows, 'qty'), 'the file as it was when it began: each line once, none twice');
    }

    // ---- #21: BI5 compares each journal leg with its line -------------------------------------------------------------------------------------

    public function testTheNightlyCheckComparesEachJournalLegWithItsLine(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(20);
        $other = $this->bondItem(5);
        $this->putIn($sku, 'B1', 10);
        $m = $this->bond->move(self::sys(), self::form(), [['sku_id' => $sku, 'from_place_id' => self::place('B1'), 'to_place_id' => self::place('B2'), 'qty' => 5]]);
        $rows = self::$db->all('SELECT id, place_id FROM bond_journal WHERE doc_id = ? ORDER BY id', [$m['doc_id']]);
        // The journal says 3 moved and the places follow it: every figure balances, only the line's 5 does not.
        $tamper = static function (int $moved) use ($rows, $sku): void {
            self::$db->exec('UPDATE bond_journal SET delta = ?, qty_after = ? WHERE id = ?', [-$moved, 10 - $moved, (int) $rows[0]['id']]);
            self::$db->exec('UPDATE bond_journal SET delta = ?, qty_after = ? WHERE id = ?', [$moved, $moved, (int) $rows[1]['id']]);
            self::$db->exec('UPDATE bond_stock SET qty = ? WHERE place_id = ? AND sku_id = ?', [10 - $moved, (int) $rows[0]['place_id'], $sku]);
            self::$db->exec('UPDATE bond_stock SET qty = ? WHERE place_id = ? AND sku_id = ?', [$moved, (int) $rows[1]['place_id'], $sku]);
        };
        $bi5 = static fn (): array => array_values(array_filter(BondInvariants::check(self::$db), static fn (string $x): bool => str_starts_with($x, 'BI5')));
        self::assertSame([], $bi5());
        $tamper(3);
        try {
            self::assertCount(1, $bi5(), implode("\n", BondInvariants::check(self::$db)));
        } finally {
            $tamper(5);
        }
        // A leg naming another item of the same figures: found too.
        self::$db->exec('UPDATE bond_journal SET sku_id = ? WHERE id = ?', [$other, (int) $rows[1]['id']]);
        try {
            self::assertNotSame([], $bi5());
        } finally {
            self::$db->exec('UPDATE bond_journal SET sku_id = ? WHERE id = ?', [$sku, (int) $rows[1]['id']]);
        }
        self::assertSame([], $bi5());
    }
}
