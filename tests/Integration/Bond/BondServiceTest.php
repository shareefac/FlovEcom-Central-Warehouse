<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondService;
use CW\Bond\BondViews;
use CW\Bond\PlaceCode;
use CW\Clock;
use CW\Tests\Support\BondTestCase;
use DateTimeImmutable;

/**
 * CW-1279 (0107; docs/decisions.md BW1-BW14; PLAN s2-s4, s8, s12, s18): the bonded warehouse's own records. Every test ends with the nightly
 * invariants (BI1-BI8 among them).
 */
final class BondServiceTest extends BondTestCase
{
    public function testPutInTakeOutAndMoveBookTheirLegsJournalAndSnapshot(): void
    {
        $bondId = $this->makeBond();
        $sku = $this->bondItem(100);
        $r = $this->bond->putIn(self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place('B1'), 'qty' => 40],
            ['sku_id' => $sku, 'place_id' => self::place('B2'), 'qty' => 10]]);
        self::assertSame(['BPI-000001', 2, 2], [$r['number'], $r['lines'], $r['openings']]);
        $this->assertBal(50, 0, 0, $sku);
        $this->assertBal(40 + 10, 0, 0, $sku, 'BOND');
        self::assertSame([40, 10], [self::held('B1', $sku), self::held('B2', $sku)]);
        // The ledger: no document id, the bond's number, transfers both ways, one journal row per bond leg with both ledger ids.
        $rows = self::$db->all("SELECT warehouse_id, qty_delta, movement_type, document_id, doc_ref FROM stock_ledger WHERE sku_id = ? AND doc_ref = 'BPI-000001' ORDER BY id", [$sku]);
        self::assertSame([[1, -40, 'transfer_out'], [$bondId, 40, 'transfer_in'], [1, -10, 'transfer_out'], [$bondId, 10, 'transfer_in']],
            array_map(static fn (array $l): array => [(int) $l['warehouse_id'], (int) $l['qty_delta'], $l['movement_type']], $rows));
        self::assertSame([null], array_values(array_unique(array_column($rows, 'document_id'))));
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM bond_journal WHERE ledger_id IS NOT NULL AND main_ledger_id IS NOT NULL'));
        self::assertNull(self::$db->value('SELECT counted_at FROM stock_balance WHERE warehouse_id = ? AND sku_id = ?', [$bondId, $sku]));

        // Take-out: the snapshot of the line (10 ml, duty-liable, 22p per ml: 5 x 10 x 22 = 1,100p, rounded once), a trial before 1 Apr 2027.
        $t = $this->takeOut($sku, 'B1', 5);
        self::assertSame('BTO-000001', $t['number']);
        $this->assertBal(55, 0, 0, $sku);
        $this->assertBal(45, 0, 0, $sku, 'BOND');
        $line = self::$db->one('SELECT l.*, d.number FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.number = ?', ['BTO-000001']);
        self::assertSame(['10.0', 1, 22, 1100, 1], [(string) $line['liquid_ml'], (int) $line['duty_liable'], (int) $line['pence_per_ml'], (int) $line['duty_pence'], (int) $line['trial']]);
        self::assertSame($line['line_hash'], BondService::lineHash('BTO-000001', $line));

        // Move: no ledger row, two journal rows.
        $ledger = (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger');
        $m = $this->bond->move(self::sys(), self::form(), [['sku_id' => $sku, 'from_place_id' => self::place('B2'), 'to_place_id' => self::place('B4'), 'qty' => 3]]);
        self::assertSame('BMV-000001', $m['number']);
        self::assertSame($ledger, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger'));
        self::assertSame([7, 3], [self::held('B2', $sku), self::held('B4', $sku)]);
        $this->assertBal(45, 0, 0, $sku, 'BOND');
        // Duty for a put-in or a move is none (no unit leaves duty suspension).
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.kind IN ('put_in', 'move') AND l.duty_pence IS NOT NULL"));
    }

    public function testPutInRules(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(20);
        $other = $this->item('strict', 20);
        self::refused(409, 'not_admitted', fn () => $this->putIn($other, 'B1', 1));
        self::refused(409, 'short_here', fn () => $this->putIn($sku, 'B1', 21));
        $keeper = $this->keeper();
        $controller = $this->staffUser('stock_controller');
        $this->putIn($sku, 'B1', 5, $keeper);
        // A second put-in on the same level (a spot of it too: R3-1) is the stock controller's, with a reason.
        self::refused(403, 'second_put_in', fn () => $this->putIn($sku, 'B1', 1, $keeper));
        self::refused(422, 'reason_required', fn () => $this->putIn($sku, 'B1', 1, $controller));
        $this->putIn($sku, 'B1', 1, $controller, 'found two more boxes on that level');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM bond_opening WHERE sku_id = ?', [$sku]), 'one opening per level, kept');
        // The same form twice makes one record.
        $form = self::form();
        $this->bond->putIn(self::sys(), $form, [['sku_id' => $sku, 'place_id' => self::place('B2'), 'qty' => 1]]);
        self::refused(409, 'form_used', fn () => $this->bond->putIn(self::sys(), $form, [['sku_id' => $sku, 'place_id' => self::place('B3'), 'qty' => 1]]));
        // Nobody else: a buyer, a site.
        self::refused(403, 'role_not_allowed', fn () => $this->putIn($sku, 'B3', 1, $this->staffUser('buyer')));
        self::refused(403, 'staff_required', fn () => $this->putIn($sku, 'B3', 1, \CW\Caller::channel($this->makeChannel(), 'vpg')));
        // After bond.put_in_from_main_until (a UK day): closed.
        $this->now = new DateTimeImmutable('2027-04-01 00:30:00', Clock::utc()); // 01:30 UK on 1 Apr (BST)
        self::refused(409, 'put_in_closed', fn () => $this->putIn($sku, 'B3', 1));
        $this->assertBal(13, 0, 0, $sku);
        $this->assertBal(7, 0, 0, $sku, 'BOND');
    }

    public function testACountFreezesItsPlaceAndBooksTheDifferenceAtTheBondOnly(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(50);
        $this->putIn($sku, 'B1', 20);
        $c = $this->bond->openCount(self::sys(), self::form(), self::place('B1'));
        self::assertSame(['BCN-000001', [['sku_id' => $sku, 'qty' => 20]]], [$c['number'], $c['held']]);
        // Frozen: nothing goes in or out of it until the count is posted or abandoned (R3-7).
        self::refused(409, 'place_counting', fn () => $this->putIn($sku, 'B1', 1));
        self::refused(409, 'place_counting', fn () => $this->takeOut($sku, 'B1', 1));
        self::refused(409, 'place_counting', fn () => $this->bond->openCount(self::sys(), self::form(), self::place('B1')));
        // Every item held is on the sheet; a gain only for an admitted item; a difference has a reason.
        $stranger = $this->item('strict', 0);
        self::refused(422, 'count_missing_item', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $stranger, 'counted' => 0]]));
        self::refused(409, 'not_admitted', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 20],
            ['sku_id' => $stranger, 'counted' => 2, 'reason' => 'found on the shelf']]));
        self::refused(422, 'reason_required', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 18]]));
        self::refused(409, 'version_conflict', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 2, [['sku_id' => $sku, 'counted' => 18, 'reason' => 'two broken']]));
        $r = $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 18, 'reason' => 'two broken bottles']]);
        self::assertSame([1, 1], [$r['lines'], $r['differences']]);
        self::assertSame(18, self::held('B1', $sku));
        $this->assertBal(18, 0, 0, $sku, 'BOND');
        $this->assertBal(30, 0, 0, $sku);
        self::assertNull(self::$db->value("SELECT counted_at FROM stock_balance WHERE sku_id = ? AND warehouse_id <> 1", [$sku]), 'never the warehouse\'s count time (R3-11)');
        $line = self::$db->one("SELECT l.expected, l.counted, l.qty, l.reason, l.duty_pence FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.kind = 'count'");
        self::assertSame([20, 18, -2, 'two broken bottles', 440], [(int) $line['expected'], (int) $line['counted'], (int) $line['qty'], $line['reason'], (int) $line['duty_pence']],
            'the duty of the missing units (2 x 10 ml x 22p)');
        self::assertSame(['adjustment', -2], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v,
            self::$db->one("SELECT movement_type, qty_delta FROM stock_ledger WHERE doc_ref = 'BCN-000001'"))));
        self::assertNull(self::$db->value('SELECT open_count_doc_id FROM bond_place WHERE id = ?', [self::place('B1')]));
        $this->takeOut($sku, 'B1', 1); // free again

        // An unchanged count books nothing but is recorded; an abandon frees the place with its reason.
        $c2 = $this->bond->openCount(self::sys(), self::form(), self::place('B1'));
        self::assertSame(0, $this->bond->postCount(self::sys(), $c2['doc_id'], 1, [['sku_id' => $sku, 'counted' => 17]])['differences']);
        $c3 = $this->bond->openCount(self::sys(), self::form(), self::place('B2'));
        $this->bond->abandonCount(self::sys(), $c3['doc_id'], 1, 'opened the wrong place');
        self::assertSame(['abandoned', 'opened the wrong place'], array_values(self::$db->one('SELECT CAST(status AS CHAR), abandon_reason FROM bond_doc WHERE id = ?', [$c3['doc_id']])));
        $this->putIn($sku, 'B2', 1);
    }

    public function testACorrectionIsTheInverseOfPartOfALineOnce(): void
    {
        $bondId = $this->makeBond();
        $sku = $this->bondItem(50);
        $this->putIn($sku, 'B1', 30);
        $t = $this->takeOut($sku, 'B1', 10);
        $lineId = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$t['doc_id']]);
        self::refused(403, 'role_not_allowed', fn () => $this->bond->correct($this->keeper(), self::form(), $lineId, 4, 'typed ten, took six'));
        $r = $this->bond->correct($this->staffUser('stock_controller'), self::form(), $lineId, 4, 'typed ten, took six');
        self::assertSame(['BCR-000001', 4, 6], [$r['number'], $r['corrected'], $r['left']]);
        $this->assertBal(24, 0, 0, $sku, 'BOND');
        $this->assertBal(26, 0, 0, $sku);
        self::assertSame(-880, (int) self::$db->value('SELECT duty_pence FROM bond_line WHERE doc_id = ?', [$r['doc_id']]), 'the duty of the take-out given back');
        self::refused(409, 'over_correction', fn () => $this->bond->correct(self::sys(), self::form(), $lineId, 7, 'more'));
        // A count of the item here after the original: the count holds what it found (R3-2).
        $this->now = $this->now->modify('+1 hour');
        $this->book('count', $sku, 26, 'MAIN', Clock::iso(Clock::db($this->now)));
        self::refused(409, 'counted_since', fn () => $this->bond->correct(self::sys(), self::form(), $lineId, 1, 'one more'));
        // A put-in's correction takes the units back here; a count of the place after it stops the next one.
        $this->now = $this->now->modify('+1 minute');
        $p = $this->putIn($sku, 'B2', 5);
        $pLine = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$p['doc_id']]);
        $this->bond->correct(self::sys(), self::form(), $pLine, 2, 'three went in, not five');
        self::assertSame(3, self::held('B2', $sku));
        $c = $this->bond->openCount(self::sys(), self::form(), self::place('B2'));
        $this->now = $this->now->modify('+1 second');
        $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 3]]);
        self::refused(409, 'counted_since', fn () => $this->bond->correct(self::sys(), self::form(), $pLine, 1, 'and one more'));
        // A count line is never corrected (count again).
        $cLine = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$c['doc_id']]);
        self::refused(409, 'not_correctable', fn () => $this->bond->correct(self::sys(), self::form(), $cLine, 1, 'count again'));
        unset($bondId);
    }

    public function testATakeOutOnceDutyIsOwedIsNeverPutBackIntoTheBond(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(20);
        $this->putIn($sku, 'B1', 10);
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-26') WHERE setting_key = 'bond.duty_from'");
        $t = $this->takeOut($sku, 'B1', 2);
        $line = self::$db->one('SELECT id, trial, duty_pence FROM bond_line WHERE doc_id = ?', [$t['doc_id']]);
        self::assertSame([0, 440], [(int) $line['trial'], (int) $line['duty_pence']], 'duty owed from bond.duty_from');
        self::refused(409, 'duty_paid', fn () => $this->bond->correct(self::sys(), self::form(), (int) $line['id'], 1, 'sent back'));
    }

    public function testSplittingALevelMovesItsStockToLineOneAndKeepsItsOpening(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(40);
        $this->putIn($sku, 'B1', 15);
        $r = $this->bond->splitLevel(self::sys(), self::place('B1'), 3, 'three stacks side by side', self::form());
        self::assertSame(['BMV-000001', 3], [$r['move']['number'], count($r['lines'])]);
        self::assertSame([self::place('B1-1'), self::place('B1-2'), self::place('B1-3')], $r['lines']);
        self::assertSame([0, 15, 0], [self::held('B1', $sku), self::held('B1-1', $sku), self::held('B1-2', $sku)]);
        self::refused(409, 'level_has_spots', fn () => $this->putIn($sku, 'B1', 1));
        self::refused(409, 'level_has_spots', fn () => $this->bond->openCount(self::sys(), self::form(), self::place('B1')));
        self::refused(409, 'already_split', fn () => $this->bond->splitLevel(self::sys(), self::place('B1'), 2, 'again'));
        // The level's opening covers its lines (R3-1): a put-in on line 2 is a second one.
        self::refused(422, 'reason_required', fn () => $this->putIn($sku, 'B1-2', 1, $this->staffUser('stock_controller')));
        $this->putIn($sku, 'B1-2', 1, null, 'a box found behind');
        $line = $this->bond->addLine(self::sys(), self::place('B1'), 'a fourth stack');
        self::assertSame(self::place('B1-4'), $line);
        self::refused(409, 'not_a_level', fn () => $this->bond->addLine(self::sys(), self::place('B1-4'), 'a line of a line'));
        self::refused(409, 'not_split', fn () => $this->bond->addLine(self::sys(), self::place('B3'), 'not split yet'));
        // An empty level splits with no record; 2 to 99 lines.
        self::assertNull($this->bond->splitLevel(self::sys(), self::place('B2'), 2, 'two stacks')['move']);
        self::refused(400, 'bad_size', fn () => $this->bond->splitLevel(self::sys(), self::place('B3'), 1, 'one stack'));
        self::refused(400, 'bad_size', fn () => $this->bond->splitLevel(self::sys(), self::place('B3'), 100, 'a hundred stacks'));
        self::assertSame(['bond.split', 'bond.line_add'], array_map('strval', self::$db->column("SELECT action FROM audit_log WHERE action IN ('bond.split', "
            . "'bond.line_add') ORDER BY id LIMIT 2")));
    }

    public function testPlaces(): void
    {
        $this->makeBond(2);
        self::assertSame(['B1', 'B2'], array_map('strval', self::$db->column('SELECT code FROM bond_place ORDER BY sort_key')));
        self::refused(409, 'bay_exists', fn () => $this->bond->addBay(self::sys(), 'B', 1, 0, 'again'));
        self::$db->exec("UPDATE app_setting SET value_json = CAST('3' AS JSON) WHERE setting_key = 'bond.bays_max'");
        self::refused(400, 'bad_bay', fn () => $this->bond->addBay(self::sys(), 'D', 1, 0, 'a fourth bay'));
        self::refused(400, 'bad_bay', fn () => $this->bond->addLevel(self::sys(), 'D', 'a level of a fourth bay'));
        $this->bond->addBay(self::sys(), 'c', 1, 0, 'a third bay');
        $id = $this->bond->addLevel(self::sys(), 'B', 'a third level');
        self::assertSame(self::place('B3'), $id);
        self::refused(409, 'no_bay', fn () => $this->bond->addLevel(self::sys(), 'A', 'bay A has no places'));
        self::assertSame(['B1', 'B2', 'B3', 'C1'], array_map('strval', self::$db->column('SELECT code FROM bond_place ORDER BY sort_key')));
        self::$db->exec("UPDATE app_setting SET value_json = CAST('52' AS JSON) WHERE setting_key = 'bond.bays_max'");
        $sku = $this->bondItem(5);
        $this->putIn($sku, 'B3', 2);
        self::refused(409, 'place_not_empty', fn () => $this->bond->setPlaceActive(self::sys(), self::place('B3'), false, 'not used'));
        $this->bond->splitLevel(self::sys(), self::place('B1'), 2, 'two stacks');
        $this->bond->setPlaceActive(self::sys(), self::place('B1'), false, 'not used any more');
        self::assertSame([0, 0, 0], array_map('intval', self::$db->column("SELECT is_active FROM bond_place WHERE code IN ('B1', 'B1-1', 'B1-2') ORDER BY sort_key")),
            'with its lines');
        self::refused(409, 'place_off', fn () => $this->putIn($sku, 'B1-1', 1));
        self::refused(409, 'level_off', fn () => $this->bond->setPlaceActive(self::sys(), self::place('B1-1'), true, 'back'));
        self::refused(409, 'place_off', fn () => $this->bond->addLine(self::sys(), self::place('B1'), 'a third stack'));
        $this->bond->renamePlace(self::sys(), self::place('B3'), 'Top of bay B', 'labels');
        self::assertSame('Top of bay B', self::$db->value("SELECT name FROM bond_place WHERE code = 'B3'"));
        // The code rule of the table itself (0108): bay + level 1-9 [- line 1-99]; capitals, no 0, no leading 0; a line only under a level.
        $bondId = (int) self::$db->value("SELECT id FROM warehouse WHERE code = 'BOND'");
        foreach (['B3-02', 'b3', 'B0', 'B1-0', 'B1-01', 'AAA1', 'B10', 'B1-100', 'B1-1-1'] as $bad) {
            self::assertSame(3819, self::mysqlError(fn () => self::$db->exec("INSERT INTO bond_place (warehouse_id, code, parent_id, name, created_actor) VALUES (?, ?, ?, 'x x', 'test')",
                [$bondId, $bad, str_contains($bad, '-') ? self::place('B2') : null])), $bad);
        }
        self::assertSame(3819, self::mysqlError(fn () => self::$db->exec("INSERT INTO bond_place (warehouse_id, code, name, created_actor) VALUES (?, 'B2-9', 'x x', 'test')",
            [$bondId])), 'a line without its level');
        self::assertSame(['bond.bay_add', 'bond.bay_add', 'bond.level_add'], array_map('strval', self::$db->column("SELECT action FROM audit_log WHERE action LIKE 'bond.%\\_add' "
            . 'ORDER BY id')));
        $d = (array) json_decode((string) self::$db->value("SELECT CAST(detail AS CHAR) FROM audit_log WHERE action = 'bond.bay_add' ORDER BY id DESC LIMIT 1"), true);
        self::assertSame(['C', 1, 0, 1, 'a third bay'], [$d['bay'] ?? null, $d['levels'] ?? null, $d['lines_each'] ?? null, $d['places'] ?? null, $d['reason'] ?? null]);
    }

    /**
     * CW-1283 (BW68): bays A .. Z, then AA .. ZZ (the owner: "no i prefer keep it AA, Ab then ba, bb, bc. aa1 , aa2,etc. aa1-1 like that"), stored in
     * capitals, within bond.bays_max (52: A to AZ; at most 702: ZZ); every list of places in the walking order (bay A first on the left inside the
     * door: "yes start from the door on the left"): Z before AA, A9 before AA1, A1-2 before A1-10.
     */
    public function testBaysFromAToZzWithinTheSettingInWalkingOrder(): void
    {
        $bondId = $this->bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        foreach (['Z', 'aa', 'A', 'AZ'] as $bay) {
            $this->bond->addBay(self::sys(), $bay, 1, 0, 'a bay');
        }
        self::refused(400, 'bad_bay', fn () => $this->bond->addBay(self::sys(), 'BA', 1, 0, 'bay 53'));
        foreach (['', 'AAA', 'A1', '1', 'A-', 'Ä', 'a b'] as $bad) {
            self::refused(400, 'bad_bay', fn () => $this->bond->addBay(self::sys(), $bad, 1, 0, 'no bay'));
        }
        self::$db->exec("UPDATE app_setting SET value_json = CAST('702' AS JSON) WHERE setting_key = 'bond.bays_max'");
        $this->bond->addBay(self::sys(), 'ZZ', 1, 0, 'the last bay');
        $this->bond->addBay(self::sys(), 'BA', 1, 0, 'bay 53');
        foreach ([8, 0, -1] as $max) {
            // a stored value outside 1..702 (only SQL could store one) is read within it
            self::$db->exec("UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = 'bond.bays_max'", [(string) $max]);
            self::refused(400, 'bad_bay', fn () => $this->bond->addBay(self::sys(), 'J', 1, 0, 'bay 10'));
        }
        self::$db->exec("UPDATE app_setting SET value_json = CAST('52' AS JSON) WHERE setting_key = 'bond.bays_max'");
        $this->bond->splitLevel(self::sys(), self::place('A1'), 10, 'ten stacks');
        for ($i = 0; $i < 8; $i++) {
            $this->bond->addLevel(self::sys(), 'A', 'up to nine levels');
        }
        $v = new BondViews(self::$db);
        $walk = ['A1', ...array_map(static fn (int $n): string => 'A1-' . $n, range(1, 10)), 'A2', 'A3', 'A4', 'A5', 'A6', 'A7', 'A8', 'A9', 'Z1', 'AA1', 'AZ1', 'BA1', 'ZZ1'];
        self::assertSame($walk, array_column($v->places($bondId), 'code'), 'the places page, the pickers and the counts list');
        $ids = array_map(self::place(...), ['ZZ1', 'A1-10', 'AA1', 'A1-2', 'A9', 'Z1']);
        self::assertSame(array_map(self::place(...), ['A1-2', 'A1-10', 'A9', 'Z1', 'AA1', 'ZZ1']), $v->placeIds($bondId, $ids), 'ticked places, for their labels');
        // what each place holds, in the walking order on every page of the list
        $sku = $this->bondItem(50);
        foreach (['ZZ1', 'A1-10', 'AA1', 'A1-2', 'A9', 'Z1'] as $code) {
            $this->putIn($sku, $code, 1, null, 'one box on each');
        }
        self::assertSame(['A1-2', 'A1-10', 'A9', 'Z1', 'AA1', 'ZZ1'], array_column($v->stockByPlace($bondId), 'place'));
        self::assertSame(['A9', 'Z1'], array_column($v->stockByPlace($bondId, '', 2, 2), 'place'), 'a page of the list (SQL order)');
        // the place typed on a form: its whole code in any case, alone or with its name; never a code of the old naming or a padded line
        self::assertSame(self::place('A1-2'), $v->placeFromText($bondId, ' a1-2 '));
        self::assertSame(self::place('AA1'), $v->placeFromText($bondId, 'aa1'));
        self::assertSame(self::place('A1-10'), $v->placeFromText($bondId, 'A1-10 A1-10'));
        foreach (['A1-02', 'A1-0', 'A1-1-1', 'A01', 'A10', 'B3-02', 'AAA1', 'A1-', 'A1-2x'] as $bad) {
            self::assertNull($v->placeFromText($bondId, $bad), $bad);
        }
        self::assertSame(52, $v->settings()['bays_max']);
    }

    /** CW-1283 (BW68): a bay with its lines in one action; levels 1 to 9 (bay_full after it), lines 1 to 99 (level_full after it). */
    public function testABayWithLinesOnEachLevelUpToNineLevelsAndNinetyNineLines(): void
    {
        $bondId = $this->bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        foreach ([[0, 0], [10, 0], [1, 100], [1, -1], [-1, 0]] as [$levels, $lines]) {
            self::refused(400, 'bad_size', fn () => $this->bond->addBay(self::sys(), 'A', $levels, $lines, 'wrong size'));
        }
        $ids = $this->bond->addBay(self::sys(), 'A', 3, 4, 'three levels of four stacks');
        $walk = ['A1', 'A1-1', 'A1-2', 'A1-3', 'A1-4', 'A2', 'A2-1', 'A2-2', 'A2-3', 'A2-4', 'A3', 'A3-1', 'A3-2', 'A3-3', 'A3-4'];
        self::assertSame(array_map(self::place(...), $walk), $ids, 'every new place, in the walking order');
        self::assertSame([self::place('A2')], array_map('intval', self::$db->column("SELECT parent_id FROM bond_place WHERE code = 'A2-3'")));
        // a level made with lines holds nothing itself: its lines do
        $sku = $this->bondItem(20);
        self::refused(409, 'level_has_spots', fn () => $this->putIn($sku, 'A1', 1));
        $this->putIn($sku, 'A1-4', 3);
        self::refused(409, 'already_split', fn () => $this->bond->splitLevel(self::sys(), self::place('A2'), 2, 'again'));
        $id = $this->bond->addLine(self::sys(), self::place('A1'), 'a fifth stack');
        self::assertSame(self::place('A1-5'), $id);
        $counts = (new BondViews(self::$db))->places($bondId);
        self::assertSame([5, 5], [$counts[0]['lines'], $counts[0]['active_lines']], 'A1: five lines, all on');
        // up to level 9
        for ($l = 4; $l <= 9; $l++) {
            self::assertSame("A{$l}", (string) self::$db->value('SELECT code FROM bond_place WHERE id = ?', [$this->bond->addLevel(self::sys(), 'a', 'one more level')]));
        }
        self::refused(409, 'bay_full', fn () => $this->bond->addLevel(self::sys(), 'A', 'a tenth level'));
        // up to line 99
        $this->bond->addBay(self::sys(), 'B', 1, 98, 'a long level');
        self::assertSame(98, (int) self::$db->value('SELECT COUNT(*) FROM bond_place WHERE parent_id = ?', [self::place('B1')]));
        $id = $this->bond->addLine(self::sys(), self::place('B1'), 'the 99th stack');
        self::assertSame(self::place('B1-99'), $id);
        self::refused(409, 'level_full', fn () => $this->bond->addLine(self::sys(), self::place('B1'), 'the 100th stack'));
        $this->bond->addBay(self::sys(), 'C', 1, 0, 'a short level');
        self::assertCount(99, $this->bond->splitLevel(self::sys(), self::place('C1'), 99, 'ninety-nine stacks')['lines']);
        self::refused(409, 'level_full', fn () => $this->bond->addLine(self::sys(), self::place('C1'), 'the 100th stack'));
        // the units of the bond are single units, whatever the line: nothing here assumes boxes or packs
        $this->putIn($sku, 'B1-99', 1, null, 'one unit counted by staff');
        self::assertSame([3, 1], [self::held('A1-4', $sku), self::held('B1-99', $sku)]);
        $this->assertBal(4, 0, 0, $sku, 'BOND');
    }

    /**
     * CW-1283 round 2 (Codex M5): the bond holds PLACES_MAX (5,000) places at most, the places list's limit: an add that would pass it (a bay, a
     * level, a line, a split with or without its move) is refused whole under the bond's lock (409 places_full); exactly 5,000 is allowed.
     */
    public function testTheBondHoldsFiveThousandPlacesAtMostAndAnAddPastItIsRefusedWhole(): void
    {
        self::assertSame(5000, BondService::PLACES_MAX);
        $bondId = $this->bond->createWarehouse(self::sys(), 'BOND', 'Bonded warehouse', 'the HMRC trial');
        self::$db->exec("UPDATE app_setting SET value_json = CAST('702' AS JSON) WHERE setting_key = 'bond.bays_max'");
        // bays A .. UH of 9 levels each (4,986 places), written straight into the table
        $codes = [];
        for ($b = 1; $b <= 554; $b++) {
            for ($l = 1; $l <= 9; $l++) {
                $codes[] = PlaceCode::level(PlaceCode::bayLetters($b), $l);
            }
        }
        foreach (array_chunk($codes, 1000) as $chunk) {
            self::$db->exec('INSERT INTO bond_place (warehouse_id, code, name, created_actor) VALUES ' . implode(', ', array_fill(0, count($chunk), "(?, ?, ?, 'test')")),
                array_merge(...array_map(static fn (string $c): array => [$bondId, $c, $c], $chunk)));
        }
        $count = static fn (): int => (int) self::$db->value('SELECT COUNT(*) FROM bond_place WHERE warehouse_id = ?', [$bondId]);
        self::assertSame(4986, $count());
        $this->bond->addBay(self::sys(), 'ZZ', 2, 2, 'two levels of two stacks');
        self::assertSame(4992, $count());
        self::refused(409, 'places_full', fn () => $this->bond->addBay(self::sys(), 'ZY', 9, 0, 'nine levels: 5,001 places'));
        self::assertSame(4992, $count(), 'refused whole, never a part of the bay');
        $this->bond->addBay(self::sys(), 'ZY', 8, 0, 'eight levels: 5,000 places');
        self::assertSame(5000, $count(), 'exactly the most is allowed');
        foreach ([
            'a level' => fn () => $this->bond->addLevel(self::sys(), 'ZZ', 'a third level'),
            'a line' => fn () => $this->bond->addLine(self::sys(), self::place('ZZ1'), 'a third stack'),
            'a split' => fn () => $this->bond->splitLevel(self::sys(), self::place('ZY1'), 2, 'two stacks'),
        ] as $what => $fn) {
            self::refused(409, 'places_full', $fn);
            self::assertSame(5000, $count(), $what);
        }
        // a level holding stock: its split and its move are refused whole (no move record, the stock where it was)
        $sku = $this->bondItem(5);
        $this->putIn($sku, 'ZY2', 3);
        self::refused(409, 'places_full', fn () => $this->bond->splitLevel(self::sys(), self::place('ZY2'), 2, 'two stacks', self::form()));
        self::assertSame([5000, 3, 0], [$count(), self::held('ZY2', $sku), (int) self::$db->value("SELECT COUNT(*) FROM bond_doc WHERE kind = 'move'")]);
        $v = new BondViews(self::$db);
        self::assertCount(5000, $v->places($bondId), 'the places list holds every place');
        $tops = $v->bayLevels($bondId);
        self::assertSame([1 => 9, 554 => 9, 701 => 8, 702 => 2], [1 => $tops['A'], 554 => $tops['UH'], 701 => $tops['ZY'], 702 => $tops['ZZ']]);
        self::assertCount(556, $tops, 'every bay with its top level, from its own read');
    }

    public function testAdmissionWithdrawalAndClosingAnOpening(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(30);
        self::refused(409, 'already_admitted', fn () => $this->bond->admit(self::sys(), $sku));
        $merged = $this->item('strict', 0);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$sku, $merged]);
        self::refused(409, 'merged_item', fn () => $this->bond->admit(self::sys(), $merged));
        $this->putIn($sku, 'B1', 10);
        self::refused(409, 'item_in_bond', fn () => $this->bond->withdraw(self::sys(), $sku, 'not in the trial'));
        // Closing the opening: what is counted here must be what CW holds here (20 here, 10 in the bond).
        $e = self::refused(409, 'reconcile_differs', fn () => $this->bond->closeOpening(self::sys(), $sku, 19, 'Elux done'));
        self::assertSame([19, 20, 10, 10, 30], [$e->detail['main_counted'], $e->detail['main_on_hand'], $e->detail['bond_on_hand'], $e->detail['bond_places'], $e->detail['total']]);
        self::assertSame(30, $this->bond->closeOpening(self::sys(), $sku, 20, 'Elux done')['total']);
        self::refused(409, 'opening_closed', fn () => $this->bond->closeOpening(self::sys(), $sku, 20, 'again'));
        // After it, any put-in of the item is a second one.
        self::refused(422, 'reason_required', fn () => $this->putIn($sku, 'B2', 1));
        $this->putIn($sku, 'B2', 1, null, 'late box');
        $this->takeOut($sku, 'B1', 10);
        $this->takeOut($sku, 'B2', 1);
        $this->bond->withdraw(self::sys(), $sku, 'not in the trial');
        self::refused(409, 'not_admitted', fn () => $this->putIn($sku, 'B2', 1, null, 'again'));
        $this->bond->admit(self::sys(), $sku, 'back in');
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM bond_item WHERE sku_id = ?', [$sku]), 'a period each');
    }

    public function testTheReleaseListTakesOutNoMoreThanThePaidShortageHere(): void
    {
        $this->makeBond();
        $site = $this->site('vpg', 'live');
        $sku = $this->bondItem(10);
        $this->listing($site, 'V1', $sku);
        $this->ok($this->commit($site, 'R-1', [self::line('V1', 'u1', 'u2', 'u3')], 'unreserved'));
        $this->putIn($sku, 'B1', 10);
        self::refused(409, 'over_shortage', fn () => $this->takeOut($sku, 'B1', 4, true));
        $this->takeOut($sku, 'B1', 3, true);
        self::refused(409, 'over_shortage', fn () => $this->takeOut($sku, 'B1', 1, true));
        $this->takeOut($sku, 'B1', 1); // a plain take-out for top-up: not capped
        $this->assertBal(4, 3, 0, $sku);
    }

    public function testOneBondWarehouseNeverSoldFromNorWithPlacesOfTheSettings(): void
    {
        $bondId = $this->makeBond();
        self::refused(409, 'bond_exists', fn () => $this->bond->createWarehouse(self::sys(), 'BOND2', 'Another bond', 'two'));
        self::assertSame(1062, self::mysqlError(fn () => self::$db->exec("INSERT INTO warehouse (code, name, is_sellable, kind) VALUES ('BOND3', 'Third', 0, 'bond')")));
        self::assertSame(3819, self::mysqlError(fn () => self::$db->exec("UPDATE warehouse SET is_sellable = 1 WHERE id = ?", [$bondId])), 'ck_warehouse_bond');
        $w = new \CW\Admin\Warehouses(self::$db);
        self::refused(409, 'bond_places', fn () => $w->addPlace(self::sys(), $bondId, 'A-01', 'A shelf', null, 'a place'));
        self::refused(409, 'bond_warehouse_fixed', fn () => $w->setSellable(self::sys(), $bondId, true, true, 'sell it'));
        self::refused(409, 'bond_warehouse_fixed', fn () => $w->setOwner(self::sys(), $bondId, 'other', 'Someone', true, 'theirs'));
        $site = $this->site('vpg', 'live');
        self::assertSame(3819, self::mysqlError(fn () => self::$db->exec('UPDATE channel_warehouse SET shows_stock = 1 WHERE channel_id = ?', [$site->channelId])),
            'never on a sellable row');
        self::$db->exec('INSERT INTO channel_warehouse (channel_id, warehouse_id, is_sellable, shows_stock) VALUES (?, ?, 0, 1)', [$site->channelId, $bondId]);
        self::$db->exec('DELETE FROM channel_warehouse WHERE warehouse_id = ?', [$bondId]);
    }
}
