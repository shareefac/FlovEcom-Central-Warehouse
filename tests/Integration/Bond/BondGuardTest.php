<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Clock;
use CW\Counts\CountPosting;
use CW\Counts\CountSheets;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Ops\OpeningGuard;
use CW\Queues\Corrections;
use CW\StockOps\StockOpHandler;
use CW\Tests\Support\BondTestCase;

/**
 * CW-1279 (PLAN s5, R3-2, R3-5, R3-6, R3-11; docs/decisions.md BW5, BW9-BW11): nothing but the bond's own records writes the bond, and the
 * paths here that do not know the bond refuse its items: one check in Stock, each entry point up front, counts crossing a move between the
 * buildings, ERPNext corrections, openings, merges.
 */
final class BondGuardTest extends BondTestCase
{
    public function testStockRefusesEveryWriteToTheBondButTheBondsOwn(): void
    {
        $bondId = $this->makeBond();
        $sku = $this->bondItem(5);
        self::refused(409, 'bond_warehouse', fn () => self::$db->transaction(function () use ($bondId, $sku): void {
            $this->stock->lock([[$bondId, $sku]]);
            $this->stock->apply($bondId, $sku, 'on_hand', 1, ['type' => 'adjustment', 'actor' => 'staff:1']);
        }));
        $this->putIn($sku, 'B1-01', 2);
        self::refused(409, 'bond_warehouse', fn () => self::$db->transaction(function () use ($bondId, $sku): void {
            $this->stock->lock([[$bondId, $sku]]);
            $this->stock->setCountedAt($bondId, $sku, $this->now);
        }));
        $this->assertBal(2, 0, 0, $sku, 'BOND');
        // The pass is drawn by the bond's service only, and the guarded method called by it only (the source tree, read).
        $root = dirname(__DIR__, 3) . '/src';
        $hits = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $text = (string) file_get_contents($f->getPathname());
            foreach (['BondPass::issue(', '->applyBond('] as $needle) {
                if (str_contains($text, $needle)) {
                    $hits[$needle][] = substr($f->getPathname(), strlen($root) + 1);
                }
            }
        }
        self::assertSame(['Bond/BondService.php'], $hits['BondPass::issue('] ?? []);
        self::assertSame(['Bond/BondService.php'], $hits['->applyBond('] ?? []);
    }

    public function testEveryEntryPointThatNamesAWarehouseRefusesTheBond(): void
    {
        $bondId = $this->makeBond();
        $sku = $this->item('strict', 5);
        $controller = $this->staffUser('stock_controller');
        // The movement route (the API, the stores' queues, the opening tools).
        self::refused(422, 'bond_warehouse', fn () => $this->moves->record(self::staff(), ['type' => 'adjustment', 'warehouse' => 'BOND',
            'lines' => [['sku_id' => $sku, 'qty' => 1]]], $this->key()));
        self::refused(422, 'bond_warehouse', fn () => $this->moves->record(self::staff(), ['type' => 'adjustment',
            'lines' => [['sku_id' => $sku, 'qty' => 1, 'warehouse' => 'BOND']]], $this->key()));
        // A site names only a warehouse the websites sell from (Codex #7): production has no relayed row of another one.
        $site = $this->site('vpg', 'live');
        $this->grant($site, 'goods_in');
        self::refused(403, 'warehouse_not_allowed', fn () => $this->moves->record($site, ['type' => 'goods_in', 'doc_ref' => 'PI-1', 'warehouse' => 'VERIFY',
            'lines' => [['sku_id' => $sku, 'qty' => 1]]], $this->key()));
        $this->ok($this->moves->record($site, ['type' => 'goods_in', 'doc_ref' => 'PI-2', 'warehouse' => 'MAIN', 'lines' => [['sku_id' => $sku, 'qty' => 1]]], $this->key()));
        // Every record of the documents (header or line), a transfer's destination, a count sheet.
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db, fn () => $this->now), fn () => $this->now);
        self::refused(422, 'bond_warehouse', fn () => $docs->createDraft($controller, 'SIN', ['warehouse' => 'BOND']));
        self::refused(422, 'bond_warehouse', fn () => StockOpHandler::checkPlacesOf(self::$db, 'transfer', self::warehouseId('MAIN'), null, $bondId, null, true));
        self::refused(422, 'bond_warehouse', fn () => (new CountSheets(self::$db, $docs, fn () => $this->now))->open($controller, ['warehouse' => $bondId], [$sku]));
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM stock_ledger WHERE warehouse_id = ?', [$bondId]));
    }

    public function testACountHereAtOrBeforeTheItemsLatestMoveBetweenTheBuildingsIsRefused(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(50);
        $controller = $this->staffUser('stock_controller');
        $docs = new Documents(self::$db, DocumentHandlers::all(self::$db, fn () => $this->now), fn () => $this->now);
        $sheets = new CountSheets(self::$db, $docs, fn () => $this->now);
        $sheet = $sheets->open($controller, ['warehouse' => self::warehouseId('MAIN')], [$sku]);
        $counted = $this->now->modify('+5 minutes');
        $this->now = $this->now->modify('+10 minutes');
        $this->putIn($sku, 'B1-01', 20); // the shelf was counted before 20 went to the bond
        // The movement route (the engine's own check, Movements::count).
        self::refused(409, 'count_crosses_bond', fn () => $this->book('count', $sku, 50, 'MAIN', Clock::iso(Clock::db($counted))));
        // The sheet's preview says it, and the posting refuses it whatever the person chose.
        $sheets->setQuantities($controller, $sheet->id, [1 => 50], $counted);
        $plan = CountPosting::plan(self::$db, $sheet->id, $this->now);
        self::assertTrue($plan['lines'][0]['crosses_bond']);
        $version = (int) self::$db->value('SELECT version FROM document WHERE id = ?', [$sheet->id]);
        self::refused(409, 'count_crosses_bond', fn () => $sheets->post($controller, $sheet->id, $version));
        // A count made after the move is fine.
        $this->now = $this->now->modify('+1 minute');
        $this->book('count', $sku, 30, 'MAIN', Clock::iso(Clock::db($this->now)));
        $this->assertBal(30, 0, 0, $sku);
    }

    public function testErpCorrectionsAndOpeningsRefuseAnItemWithBondHistory(): void
    {
        $this->makeBond();
        $sku = $this->bondItem(10);
        $main = self::warehouseId('MAIN');
        $id = self::$db->insert("INSERT INTO count_review (warehouse_id, sku_id, source, proposed_qty, ref, detail) VALUES (?, ?, 'erp_reconciliation', 5, 'MAT-RECO-1', ?)",
            [$main, $sku, json_encode(['line_index' => 0])]);
        self::refused(409, 'bond_item', fn () => (new Corrections(self::$db))->confirm($this->staffUser('stock_controller'), $id, 'checked'));
        self::refused(409, 'bond_item', fn () => self::$db->transaction(fn () => OpeningGuard::closure(self::$db, ['OPEN-1'], $main)([$sku])));
        // Withdrawn: the history stays.
        $this->bond->withdraw(self::sys(), $sku, 'not in the trial');
        self::refused(409, 'bond_item', fn () => self::$db->transaction(fn () => OpeningGuard::closure(self::$db, ['OPEN-1'], $main)([$sku])));
    }

    public function testAnItemInTheBondIsNeverJoinedOrSplit(): void
    {
        $this->makeBond();
        $vpg = $this->site('vpg', 'live');
        $lead = $this->staffUser('mapping_lead');
        [$keep, $dup] = [$this->item('legacy', 3), $this->item('legacy', 2)];
        [$v1, $v2] = [$this->listing($vpg, 'V1', null), $this->listing($vpg, 'V2', null)];
        $this->decide($lead, 'link', $v1, ['sku_id' => $keep]);
        $this->decide($lead, 'link', $v2, ['sku_id' => $dup]);
        $this->bond->admit(self::sys(), $dup);
        self::refused(409, 'bond_item_merge', fn () => $this->decide($this->staffUser('mapper'), 'merge_skus', $v2, ['sku_id' => $keep, 'merge_from_sku_id' => $dup]));
        $this->bond->withdraw(self::sys(), $dup, 'not in the trial');
        $this->bond->admit(self::sys(), $keep);
        self::refused(409, 'bond_item_merge', fn () => $this->decide($this->staffUser('mapper'), 'merge_skus', $v2, ['sku_id' => $keep, 'merge_from_sku_id' => $dup]));
        self::assertNull(self::$db->value('SELECT merged_into_sku_id FROM sku WHERE id = ?', [$dup]));
        unset($v1);
    }

    public function testTheDatabaseKeepsTheBondsRules(): void
    {
        $bondId = $this->makeBond();
        // The app login may add a warehouse's kind and never change it (R3-11), add bond rows and never rewrite its journal (Grants).
        self::assertContains('kind', \CW\Schema\Grants::INSERT_COLUMNS['warehouse']);
        self::assertNotContains('kind', \CW\Schema\Grants::UPDATE_COLUMNS['warehouse']);
        foreach (['bond_line', 'bond_journal', 'bond_opening'] as $t) {
            self::assertSame(['Select', 'Insert'], \CW\Schema\Grants::desired($t), $t);
            self::assertSame([], \CW\Schema\Grants::desiredColumns($t), $t);
        }
        self::assertSame(['Select', 'Insert', 'Update'], \CW\Schema\Grants::desired('bond_stock'));
        self::assertSame(['Select', 'Insert'], \CW\Schema\Grants::desired('bond_doc'));
        self::assertSame(['status', 'version', 'posted_by', 'posted_actor', 'posted_at', 'abandoned_by', 'abandoned_actor', 'abandoned_at', 'abandon_reason'],
            array_keys(\CW\Schema\Grants::desiredColumns('bond_doc')));
        self::assertSame(['name', 'is_active', 'open_count_doc_id'], array_keys(\CW\Schema\Grants::desiredColumns('bond_place')));
        self::assertSame(1, (int) self::$db->value("SELECT COUNT(*) FROM warehouse WHERE kind = 'bond' AND id = ?", [$bondId]));
    }
}
