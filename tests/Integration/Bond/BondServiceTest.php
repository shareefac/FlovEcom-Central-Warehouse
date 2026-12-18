<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondService;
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
        $r = $this->bond->putIn(self::sys(), self::form(), [['sku_id' => $sku, 'place_id' => self::place('B1-01'), 'qty' => 40],
            ['sku_id' => $sku, 'place_id' => self::place('B1-02'), 'qty' => 10]]);
        self::assertSame(['BPI-000001', 2, 2], [$r['number'], $r['lines'], $r['openings']]);
        $this->assertBal(50, 0, 0, $sku);
        $this->assertBal(40 + 10, 0, 0, $sku, 'BOND');
        self::assertSame([40, 10], [self::held('B1-01', $sku), self::held('B1-02', $sku)]);
        // The ledger: no document id, the bond's number, transfers both ways, one journal row per bond leg with both ledger ids.
        $rows = self::$db->all("SELECT warehouse_id, qty_delta, movement_type, document_id, doc_ref FROM stock_ledger WHERE sku_id = ? AND doc_ref = 'BPI-000001' ORDER BY id", [$sku]);
        self::assertSame([[1, -40, 'transfer_out'], [$bondId, 40, 'transfer_in'], [1, -10, 'transfer_out'], [$bondId, 10, 'transfer_in']],
            array_map(static fn (array $l): array => [(int) $l['warehouse_id'], (int) $l['qty_delta'], $l['movement_type']], $rows));
        self::assertSame([null], array_values(array_unique(array_column($rows, 'document_id'))));
        self::assertSame(2, (int) self::$db->value('SELECT COUNT(*) FROM bond_journal WHERE ledger_id IS NOT NULL AND main_ledger_id IS NOT NULL'));
        self::assertNull(self::$db->value('SELECT counted_at FROM stock_balance WHERE warehouse_id = ? AND sku_id = ?', [$bondId, $sku]));

        // Take-out: the snapshot of the line (10 ml, duty-liable, 22p per ml: 5 x 10 x 22 = 1,100p, rounded once), a trial before 1 Apr 2027.
        $t = $this->takeOut($sku, 'B1-01', 5);
        self::assertSame('BTO-000001', $t['number']);
        $this->assertBal(55, 0, 0, $sku);
        $this->assertBal(45, 0, 0, $sku, 'BOND');
        $line = self::$db->one('SELECT l.*, d.number FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.number = ?', ['BTO-000001']);
        self::assertSame(['10.0', 1, 22, 1100, 1], [(string) $line['liquid_ml'], (int) $line['duty_liable'], (int) $line['pence_per_ml'], (int) $line['duty_pence'], (int) $line['trial']]);
        self::assertSame($line['line_hash'], BondService::lineHash('BTO-000001', $line));

        // Move: no ledger row, two journal rows.
        $ledger = (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger');
        $m = $this->bond->move(self::sys(), self::form(), [['sku_id' => $sku, 'from_place_id' => self::place('B1-02'), 'to_place_id' => self::place('B2-01'), 'qty' => 3]]);
        self::assertSame('BMV-000001', $m['number']);
        self::assertSame($ledger, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger'));
        self::assertSame([7, 3], [self::held('B1-02', $sku), self::held('B2-01', $sku)]);
        $this->assertBal(45, 0, 0, $sku, 'BOND');
        // Duty for a put-in or a move is none (no unit leaves duty suspension).
        self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.kind IN ('put_in', 'move') AND l.duty_pence IS NOT NULL"));
    }

    public function testPutInRules(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(20);
        $other = $this->item('strict', 20);
        self::refused(409, 'not_admitted', fn () => $this->putIn($other, 'B1-01', 1));
        self::refused(409, 'short_here', fn () => $this->putIn($sku, 'B1-01', 21));
        $keeper = $this->staffUser('bond_keeper');
        $controller = $this->staffUser('stock_controller');
        $this->putIn($sku, 'B1-01', 5, $keeper);
        // A second put-in on the same level (a spot of it too: R3-1) is the stock controller's, with a reason.
        self::refused(403, 'second_put_in', fn () => $this->putIn($sku, 'B1-01', 1, $keeper));
        self::refused(422, 'reason_required', fn () => $this->putIn($sku, 'B1-01', 1, $controller));
        $this->putIn($sku, 'B1-01', 1, $controller, 'found two more boxes on that level');
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM bond_opening WHERE sku_id = ?', [$sku]), 'one opening per level, kept');
        // The same form twice makes one record.
        $form = self::form();
        $this->bond->putIn(self::sys(), $form, [['sku_id' => $sku, 'place_id' => self::place('B1-02'), 'qty' => 1]]);
        self::refused(409, 'form_used', fn () => $this->bond->putIn(self::sys(), $form, [['sku_id' => $sku, 'place_id' => self::place('B1-03'), 'qty' => 1]]));
        // Nobody else: a buyer, a site.
        self::refused(403, 'role_not_allowed', fn () => $this->putIn($sku, 'B1-03', 1, $this->staffUser('buyer')));
        self::refused(403, 'staff_required', fn () => $this->putIn($sku, 'B1-03', 1, \CW\Caller::channel($this->makeChannel(), 'vpg')));
        // After bond.put_in_from_main_until (a UK day): closed.
        $this->now = new DateTimeImmutable('2027-04-01 00:30:00', Clock::utc()); // 01:30 UK on 1 Apr (BST)
        self::refused(409, 'put_in_closed', fn () => $this->putIn($sku, 'B1-03', 1));
        $this->assertBal(13, 0, 0, $sku);
        $this->assertBal(7, 0, 0, $sku, 'BOND');
    }

    public function testACountFreezesItsPlaceAndBooksTheDifferenceAtTheBondOnly(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(50);
        $this->putIn($sku, 'B1-01', 20);
        $c = $this->bond->openCount(self::sys(), self::form(), self::place('B1-01'));
        self::assertSame(['BCN-000001', [['sku_id' => $sku, 'qty' => 20]]], [$c['number'], $c['held']]);
        // Frozen: nothing goes in or out of it until the count is posted or abandoned (R3-7).
        self::refused(409, 'place_counting', fn () => $this->putIn($sku, 'B1-01', 1));
        self::refused(409, 'place_counting', fn () => $this->takeOut($sku, 'B1-01', 1));
        self::refused(409, 'place_counting', fn () => $this->bond->openCount(self::sys(), self::form(), self::place('B1-01')));
        // Every item held is on the sheet; a gain only for an admitted item; a difference has a reason.
        $stranger = $this->item('strict', 0);
        self::refused(422, 'count_missing_item', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $stranger, 'counted' => 0]]));
        self::refused(409, 'not_admitted', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 20],
            ['sku_id' => $stranger, 'counted' => 2, 'reason' => 'found on the shelf']]));
        self::refused(422, 'reason_required', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 18]]));
        self::refused(409, 'version_conflict', fn () => $this->bond->postCount(self::sys(), $c['doc_id'], 2, [['sku_id' => $sku, 'counted' => 18, 'reason' => 'two broken']]));
        $r = $this->bond->postCount(self::sys(), $c['doc_id'], 1, [['sku_id' => $sku, 'counted' => 18, 'reason' => 'two broken bottles']]);
        self::assertSame([1, 1], [$r['lines'], $r['differences']]);
        self::assertSame(18, self::held('B1-01', $sku));
        $this->assertBal(18, 0, 0, $sku, 'BOND');
        $this->assertBal(30, 0, 0, $sku);
        self::assertNull(self::$db->value("SELECT counted_at FROM stock_balance WHERE sku_id = ? AND warehouse_id <> 1", [$sku]), 'never the warehouse\'s count time (R3-11)');
        $line = self::$db->one("SELECT l.expected, l.counted, l.qty, l.reason, l.duty_pence FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE d.kind = 'count'");
        self::assertSame([20, 18, -2, 'two broken bottles', 440], [(int) $line['expected'], (int) $line['counted'], (int) $line['qty'], $line['reason'], (int) $line['duty_pence']],
            'the duty of the missing units (2 x 10 ml x 22p)');
        self::assertSame(['adjustment', -2], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v,
            self::$db->one("SELECT movement_type, qty_delta FROM stock_ledger WHERE doc_ref = 'BCN-000001'"))));
        self::assertNull(self::$db->value('SELECT open_count_doc_id FROM bond_place WHERE id = ?', [self::place('B1-01')]));
        $this->takeOut($sku, 'B1-01', 1); // free again

        // An unchanged count books nothing but is recorded; an abandon frees the place with its reason.
        $c2 = $this->bond->openCount(self::sys(), self::form(), self::place('B1-01'));
        self::assertSame(0, $this->bond->postCount(self::sys(), $c2['doc_id'], 1, [['sku_id' => $sku, 'counted' => 17]])['differences']);
        $c3 = $this->bond->openCount(self::sys(), self::form(), self::place('B1-02'));
        $this->bond->abandonCount(self::sys(), $c3['doc_id'], 1, 'opened the wrong place');
        self::assertSame(['abandoned', 'opened the wrong place'], array_values(self::$db->one('SELECT CAST(status AS CHAR), abandon_reason FROM bond_doc WHERE id = ?', [$c3['doc_id']])));
        $this->putIn($sku, 'B1-02', 1);
    }

    public function testACorrectionIsTheInverseOfPartOfALineOnce(): void
    {
        $bondId = $this->makeBond();
        $sku = $this->bondItem(50);
        $this->putIn($sku, 'B1-01', 30);
        $t = $this->takeOut($sku, 'B1-01', 10);
        $lineId = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$t['doc_id']]);
        self::refused(403, 'role_not_allowed', fn () => $this->bond->correct($this->staffUser('bond_keeper'), self::form(), $lineId, 4, 'typed ten, took six'));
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
        $p = $this->putIn($sku, 'B1-02', 5);
        $pLine = (int) self::$db->value('SELECT id FROM bond_line WHERE doc_id = ?', [$p['doc_id']]);
        $this->bond->correct(self::sys(), self::form(), $pLine, 2, 'three went in, not five');
        self::assertSame(3, self::held('B1-02', $sku));
        $c = $this->bond->openCount(self::sys(), self::form(), self::place('B1-02'));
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
        $this->putIn($sku, 'B1-01', 10);
        self::$db->exec("UPDATE app_setting SET value_json = JSON_QUOTE('2026-09-26') WHERE setting_key = 'bond.duty_from'");
        $t = $this->takeOut($sku, 'B1-01', 2);
        $line = self::$db->one('SELECT id, trial, duty_pence FROM bond_line WHERE doc_id = ?', [$t['doc_id']]);
        self::assertSame([0, 440], [(int) $line['trial'], (int) $line['duty_pence']], 'duty owed from bond.duty_from');
        self::refused(409, 'duty_paid', fn () => $this->bond->correct(self::sys(), self::form(), (int) $line['id'], 1, 'sent back'));
    }

    public function testSplittingALevelMovesItsStockToSpotOneAndKeepsItsOpening(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(40);
        $this->putIn($sku, 'B1-01', 15);
        $r = $this->bond->splitLevel(self::sys(), self::place('B1-01'), 3, 'three boxes side by side', self::form());
        self::assertSame(['BMV-000001', 3], [$r['move']['number'], count($r['spots'])]);
        self::assertSame([0, 15, 0], [self::held('B1-01', $sku), self::held('B1-01-01', $sku), self::held('B1-01-02', $sku)]);
        self::refused(409, 'level_has_spots', fn () => $this->putIn($sku, 'B1-01', 1));
        self::refused(409, 'level_has_spots', fn () => $this->bond->openCount(self::sys(), self::form(), self::place('B1-01')));
        self::refused(409, 'already_split', fn () => $this->bond->splitLevel(self::sys(), self::place('B1-01'), 2, 'again'));
        // The level's opening covers its spots (R3-1): a put-in on spot 02 is a second one.
        self::refused(422, 'reason_required', fn () => $this->putIn($sku, 'B1-01-02', 1, $this->staffUser('stock_controller')));
        $this->putIn($sku, 'B1-01-02', 1, null, 'a box found behind');
        $spot = $this->bond->addSpot(self::sys(), self::place('B1-01'), 'a fourth box');
        self::assertSame(self::place('B1-01-04'), $spot);
        // An empty level splits with no record.
        self::assertNull($this->bond->splitLevel(self::sys(), self::place('B1-02'), 2, 'two boxes')['move']);
    }

    public function testPlaces(): void
    {
        $this->makeBond(1, 2);
        self::refused(409, 'row_exists', fn () => $this->bond->addRow(self::sys(), 'B', 1, 1, 'again'));
        self::$db->exec("UPDATE app_setting SET value_json = CAST('3' AS JSON) WHERE setting_key = 'bond.rows_max'");
        self::refused(400, 'bad_row', fn () => $this->bond->addRow(self::sys(), 'D', 1, 1, 'a fourth row'));
        $this->bond->addRow(self::sys(), 'c', 1, 1, 'a third row');
        self::assertCount(3, $this->bond->addShelf(self::sys(), 'B', 3, 'a second shelf'));
        $this->bond->addLevel(self::sys(), 'B', 2, 'a fourth level');
        self::assertSame(['B1-01', 'B1-02', 'B2-01', 'B2-02', 'B2-03', 'B2-04', 'C1-01'], array_map('strval', self::$db->column('SELECT code FROM bond_place ORDER BY code')));
        self::$db->exec("UPDATE app_setting SET value_json = CAST('8' AS JSON) WHERE setting_key = 'bond.rows_max'");
        $sku = $this->bondItem(5);
        $this->putIn($sku, 'B2-04', 2);
        self::refused(409, 'place_not_empty', fn () => $this->bond->setPlaceActive(self::sys(), self::place('B2-04'), false, 'not used'));
        $this->bond->splitLevel(self::sys(), self::place('B1-01'), 2, 'two boxes');
        $this->bond->setPlaceActive(self::sys(), self::place('B1-01'), false, 'not used any more');
        self::assertSame([0, 0, 0], array_map('intval', self::$db->column("SELECT is_active FROM bond_place WHERE code LIKE 'B1-01%' ORDER BY code")), 'with its spots');
        self::refused(409, 'place_off', fn () => $this->putIn($sku, 'B1-01-01', 1));
        self::refused(409, 'level_off', fn () => $this->bond->setPlaceActive(self::sys(), self::place('B1-01-01'), true, 'back'));
        $this->bond->renamePlace(self::sys(), self::place('B2-04'), 'Top of shelf two', 'labels');
        self::assertSame('Top of shelf two', self::$db->value("SELECT name FROM bond_place WHERE code = 'B2-04'"));
        // The code rule of the table itself: no 00, capitals, A-H, a spot only under a level.
        $bondId = (int) self::$db->value("SELECT id FROM warehouse WHERE code = 'BOND'");
        foreach (['B3-00', 'b3-02', 'I1-01', 'B0-01', 'B1-02-00'] as $bad) {
            self::assertSame(3819, self::mysqlError(fn () => self::$db->exec("INSERT INTO bond_place (warehouse_id, code, name, created_actor) VALUES (?, ?, 'x x', 'test')",
                [$bondId, $bad])), $bad);
        }
    }

    public function testAdmissionWithdrawalAndClosingAnOpening(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(30);
        self::refused(409, 'already_admitted', fn () => $this->bond->admit(self::sys(), $sku));
        $merged = $this->item('strict', 0);
        self::$db->exec('UPDATE sku SET merged_into_sku_id = ? WHERE id = ?', [$sku, $merged]);
        self::refused(409, 'merged_item', fn () => $this->bond->admit(self::sys(), $merged));
        $this->putIn($sku, 'B1-01', 10);
        self::refused(409, 'item_in_bond', fn () => $this->bond->withdraw(self::sys(), $sku, 'not in the trial'));
        // Closing the opening: what is counted here must be what CW holds here (20 here, 10 in the bond).
        $e = self::refused(409, 'reconcile_differs', fn () => $this->bond->closeOpening(self::sys(), $sku, 19, 'Elux done'));
        self::assertSame([19, 20, 10, 10, 30], [$e->detail['main_counted'], $e->detail['main_on_hand'], $e->detail['bond_on_hand'], $e->detail['bond_places'], $e->detail['total']]);
        self::assertSame(30, $this->bond->closeOpening(self::sys(), $sku, 20, 'Elux done')['total']);
        self::refused(409, 'opening_closed', fn () => $this->bond->closeOpening(self::sys(), $sku, 20, 'again'));
        // After it, any put-in of the item is a second one.
        self::refused(422, 'reason_required', fn () => $this->putIn($sku, 'B1-02', 1));
        $this->putIn($sku, 'B1-02', 1, null, 'late box');
        $this->takeOut($sku, 'B1-01', 10);
        $this->takeOut($sku, 'B1-02', 1);
        $this->bond->withdraw(self::sys(), $sku, 'not in the trial');
        self::refused(409, 'not_admitted', fn () => $this->putIn($sku, 'B1-02', 1, null, 'again'));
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
        $this->putIn($sku, 'B1-01', 10);
        self::refused(409, 'over_shortage', fn () => $this->takeOut($sku, 'B1-01', 4, true));
        $this->takeOut($sku, 'B1-01', 3, true);
        self::refused(409, 'over_shortage', fn () => $this->takeOut($sku, 'B1-01', 1, true));
        $this->takeOut($sku, 'B1-01', 1); // a plain take-out for top-up: not capped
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
