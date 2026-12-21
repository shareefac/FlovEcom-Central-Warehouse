<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondSwitch;
use CW\Bond\BondViews;
use CW\Catalogue\ItemCards;
use CW\Clock;
use CW\Counts\CountPosting;
use CW\Counts\CountSheets;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Movements;
use CW\Stock;
use CW\Tests\Support\BondTestCase;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1279 fix round 1 (the final review, review/fable_final.md; docs/decisions.md BW34-BW41): a correction keeps its original line's snapshot
 * (M1), a spot goes on only while its level holds nothing (M3), a take-out's correction puts units back only under the put-in rules (L1), closing
 * an opening takes the balances before the item (L2), a count sheet reads the bond's journal once (L5), switching the bond off the shops closes
 * the window on a bond record in flight (L7).
 */
final class BondReviewFixesTest extends BondTestCase
{
    /** True when $fn waited for a lock this test holds on another connection (1205 after the 1 s wait), false when it ran through. */
    private static function waits(callable $fn): bool
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            for ($x = $e; $x !== null; $x = $x->getPrevious()) {
                if ($x instanceof \PDOException && \CW\Db::driverCode($x) === 1205) {
                    return true;
                }
            }
            throw $e;
        }
        return false;
    }

    /** Runs $fn while another connection holds what $hold locks (inside its own transaction), with a 1 s lock wait here. */
    private static function whileHeld(callable $hold, callable $fn): mixed
    {
        $was = (int) self::$db->value('SELECT @@SESSION.innodb_lock_wait_timeout');
        $other = TestDb::connect();
        self::$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $other->pdo()->beginTransaction();
            $hold($other);
            return $fn();
        } finally {
            if ($other->pdo()->inTransaction()) {
                $other->pdo()->rollBack();
            }
            self::$db->exec('SET SESSION innodb_lock_wait_timeout = ' . $was);
        }
    }

    // ---- M1: a correction copies the original line's snapshot and gives back its duty exactly -----------------------------------------------

    public function testACorrectionKeepsTheTakeOutsSnapshotAndGivesBackItsDutyToThePenny(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(100, '1.2');
        $this->putIn($sku, 'B1-01', 50);
        // Duty is owed from tomorrow (a UK day): today's take-out is a trial, 10 x 1.2 ml x 22p = 264p, rounded once on the line.
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-27') WHERE setting_key = 'bond.duty_from'");
        $t = $this->takeOut($sku, 'B1-01', 10);
        $line = self::$db->one('SELECT id, trial, pence_per_ml, CAST(liquid_ml AS CHAR) AS ml, duty_pence FROM bond_line WHERE doc_id = ?', [$t['doc_id']]);
        self::assertSame([1, 22, '1.2', 264], [(int) $line['trial'], (int) $line['pence_per_ml'], $line['ml'], (int) $line['duty_pence']]);
        $rate = (string) self::$db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'receiving.duty_pence_per_ml'");
        try {
            // Two days on (duty owed now), the rate 22p -> 24p and the card's ml 1.2 -> 2: a correction is of the take-out as it was posted.
            $this->now = $this->now->modify('+2 days');
            self::$db->exec("UPDATE app_setting SET value_json = CAST('24' AS JSON) WHERE setting_key = 'receiving.duty_pence_per_ml'");
            $v = (int) self::$db->value('SELECT version FROM item_card WHERE sku_id = ?', [$sku]);
            (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $sku, $v,
                ['product_type' => 'e-liquid', 'liquid_ml' => '2', 'nicotine_mg' => '6', 'duty_liable' => 'yes']);
            $sc = $this->staffUser('stock_controller');
            // Three corrections of 1, 2 and the 7 left: their duty adds up to the line's 264p exactly (26 + 53 + 185), each a trial line.
            foreach ([1, 2, 7] as $q) {
                $this->bond->correct($sc, self::form(), (int) $line['id'], $q, 'counted the box again');
            }
            $rows = self::$db->all("SELECT l.qty, l.trial, l.pence_per_ml, CAST(l.liquid_ml AS CHAR) AS ml, l.duty_liable, l.duty_pence FROM bond_line l "
                . "JOIN bond_doc d ON d.id = l.doc_id WHERE d.kind = 'correction' ORDER BY l.id");
            self::assertSame([[1, 1, 22, '1.2', 1, -26], [2, 1, 22, '1.2', 1, -53], [7, 1, 22, '1.2', 1, -185]],
                array_map(static fn (array $r): array => [(int) $r['qty'], (int) $r['trial'], (int) $r['pence_per_ml'], $r['ml'], (int) $r['duty_liable'], (int) $r['duty_pence']], $rows));
            // The HMRC page: nothing owed (the take-out and its corrections are the trial's), the trial's duty given back to 0.
            $tot = (new BondViews(self::$db))->takeOutTotals(null, null);
            self::assertSame([0, 0, 0], [$tot['units'], $tot['duty_owed'], $tot['duty_trial']]);
            $this->assertBal(50, 0, 0, $sku, 'BOND');
        } finally {
            self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'receiving.duty_pence_per_ml'", [$rate]);
        }
    }

    // ---- M3: a spot goes on only while its level holds no stock -------------------------------------------------------------------------------

    public function testASpotIsSwitchedOnOnlyWhileItsLevelHoldsNothing(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(60);
        $this->bond->splitLevel(self::sys(), self::place('B1-01'), 2, 'two boxes side by side');
        $this->bond->setPlaceActive(self::sys(), self::place('B1-01-01'), false, 'not used');
        $this->bond->setPlaceActive(self::sys(), self::place('B1-01-02'), false, 'not used');
        // With no spot switched on the level takes stock again ...
        $this->putIn($sku, 'B1-01', 50);
        // ... and then none of its spots goes on (a level with switched-on spots holds nothing: BI3; its 50 could not be counted).
        self::refused(409, 'level_holds_stock', fn () => $this->bond->setPlaceActive(self::sys(), self::place('B1-01-01'), true, 'use it again'));
        self::assertSame(0, (int) self::$db->value('SELECT is_active FROM bond_place WHERE id = ?', [self::place('B1-01-01')]));
        // Moved off the level, the spot goes on; while the level is being counted it does not.
        $this->bond->move(self::sys(), self::form(), [['sku_id' => $sku, 'from_place_id' => self::place('B1-01'), 'to_place_id' => self::place('B1-02'), 'qty' => 50]]);
        $c = $this->bond->openCount(self::sys(), self::form(), self::place('B1-01'));
        self::refused(409, 'place_counting', fn () => $this->bond->setPlaceActive(self::sys(), self::place('B1-01-01'), true, 'use it again'));
        $this->bond->abandonCount(self::sys(), $c['doc_id'], 1, 'opened the wrong place');
        $this->bond->setPlaceActive(self::sys(), self::place('B1-01-01'), true, 'use it again');
        $this->bond->move(self::sys(), self::form(), [['sku_id' => $sku, 'from_place_id' => self::place('B1-02'), 'to_place_id' => self::place('B1-01-01'), 'qty' => 50]]);
        self::assertSame([0, 50], [self::held('B1-01', $sku), self::held('B1-01-01', $sku)]);
    }

    // ---- L1: a take-out's correction puts units back into the bond only as a put-in could ----------------------------------------------------

    public function testATakeOutsCorrectionPutsUnitsBackOnlyUnderThePutInRules(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(30);
        $this->putIn($sku, 'B1-01', 10);
        $t = $this->takeOut($sku, 'B1-01', 10);
        $lineId = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$t['doc_id']]);
        // Withdrawn (the bond holds none of it): no unit of it goes back in until it is admitted again.
        $this->bond->withdraw(self::sys(), $sku, 'not in the trial');
        self::refused(409, 'not_admitted', fn () => $this->bond->correct(self::sys(), self::form(), $lineId, 2, 'typed ten, took eight'));
        $this->bond->admit(self::sys(), $sku, 'back in the trial');
        // After the last day stock goes into the bond from here (bond.put_in_from_main_until, a UK day): not either.
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-25') WHERE setting_key = 'bond.put_in_from_main_until'");
        self::refused(409, 'put_in_closed', fn () => $this->bond->correct(self::sys(), self::form(), $lineId, 2, 'typed ten, took eight'));
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2027-03-31') WHERE setting_key = 'bond.put_in_from_main_until'");
        $this->bond->correct(self::sys(), self::form(), $lineId, 2, 'typed ten, took eight');
        self::assertSame(2, self::held('B1-01', $sku));
        $this->assertBal(2, 0, 0, $sku, 'BOND');
        $this->assertBal(28, 0, 0, $sku);
    }

    // ---- L2: closing an opening takes the balances, then the item's admission (never the item row first) ----------------------------------

    public function testClosingAnOpeningDoesNotWaitForTheItemRow(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(20);
        $this->putIn($sku, 'B1-01', 5);
        // A merge or an admission of the item in flight holds its row: closing the opening does not take it (no cycle with a reservation, which
        // takes the balances first and the item row after).
        $fig = self::whileHeld(static fn (\CW\Db $o) => $o->one('SELECT id FROM sku WHERE id = ? FOR UPDATE', [$sku]),
            fn () => $this->bond->closeOpening(self::sys(), $sku, 15, 'Elux done'));
        self::assertSame(20, $fig['total']);
        self::assertNotNull(self::$db->value('SELECT opening_closed_at FROM bond_item WHERE active_sku_id = ?', [$sku]));
        // The admission row itself keeps it apart from a withdrawal or a second close.
        $sku2 = $this->bondItem(8);
        self::assertTrue(self::whileHeld(static fn (\CW\Db $o) => $o->one('SELECT id FROM bond_item WHERE active_sku_id = ? FOR UPDATE', [$sku2]),
            fn () => self::waits(fn () => $this->bond->closeOpening(self::sys(), $sku2, 8, 'done'))));
    }

    // ---- L5: a count here reads the bond's journal once per sheet ----------------------------------------------------------------------------

    public function testACountHereReadsTheBondsJournalOncePerSheet(): void
    {
        $this->makeBond();
        $skus = [$this->bondItem(10), $this->item('strict', 10), $this->item('strict', 10), $this->item('legacy', 10), $this->item('strict', 10)];
        $this->putIn($skus[0], 'B1-01', 2);
        $this->now = $this->now->modify('+1 minute');
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        $journal = static fn (): int => count(array_filter(RecordingStatement::$sql, static fn (string $s): bool => str_contains($s, 'FROM bond_journal')));
        // The movement route (Movements::count): five items counted at once.
        $moves = new Movements($rec, new Stock($rec), fn (): \DateTimeImmutable => $this->now);
        RecordingStatement::$sql = [];
        $r = $moves->record(self::staff(), ['type' => 'count', 'warehouse' => 'MAIN', 'doc_ref' => 'CNT-L5', 'counted_at' => Clock::iso(Clock::db($this->now)),
            'lines' => array_map(static fn (int $s): array => ['sku_id' => $s, 'qty' => 9], $skus)], $this->key('count'));
        self::assertTrue($r->ok(), json_encode($r->body));
        self::assertSame(1, $journal(), implode("\n", RecordingStatement::$sql));
        // A count sheet's preview (CountPosting::plan), five lines.
        $controller = $this->staffUser('stock_controller');
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db, fn () => $this->now), fn () => $this->now);
        $sheets = new CountSheets(self::$db, $docs, fn () => $this->now);
        $sheet = $sheets->open($controller, ['warehouse' => self::warehouseId('MAIN')], $skus);
        $this->now = $this->now->modify('+1 minute');
        $sheets->setQuantities($controller, $sheet->id, [1 => 8, 2 => 8, 3 => 8, 4 => 8, 5 => 8], $this->now);
        RecordingStatement::$sql = [];
        $plan = CountPosting::plan($rec, $sheet->id, $this->now);
        self::assertSame([false, false, false, false, false], array_column($plan['lines'], 'crosses_bond'));
        self::assertSame(1, $journal(), implode("\n", RecordingStatement::$sql));
        RecordingStatement::$sql = [];
    }

    // ---- L7: switching the bond off the shops waits for a bond record in flight --------------------------------------------------------------

    public function testSwitchingTheBondOffWaitsForABondRecordInFlight(): void
    {
        $bondId = $this->makeBond();
        $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->putIn($sku, 'B1-01', 4);
        $switch = new BondSwitch(self::$db, $this->stock);
        $switch->set(self::sys(), true, 'show the bond on the shops');
        // A record in flight names the bond (its row FOR SHARE, as a record row's key takes it): the switch-off waits for it, so an item it brings
        // into the bond is read with the others.
        self::assertTrue(self::whileHeld(static fn (\CW\Db $o) => $o->one('SELECT id FROM warehouse WHERE id = ? FOR SHARE', [$bondId]),
            fn () => self::waits(fn () => $switch->set(self::sys(), false, 'the bond off the shops'))));
        self::assertTrue(BondSwitch::isOn(self::$db), 'nothing kept');
        // A count's posting (which makes no record row) takes the same lock: it waits while the switch holds it.
        $c = $this->bond->openCount(self::sys(), self::form(), self::place('B1-01'));
        self::assertTrue(self::whileHeld(static fn (\CW\Db $o) => $o->one('SELECT id FROM warehouse WHERE id = ? FOR UPDATE', [$bondId]),
            fn () => self::waits(fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 5, 'reason' => 'one more found']]))));
        $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 5, 'reason' => 'one more found']]);
        $switch->set(self::sys(), false, 'the bond off the shops');
        self::assertFalse(BondSwitch::isOn(self::$db));
    }
}
