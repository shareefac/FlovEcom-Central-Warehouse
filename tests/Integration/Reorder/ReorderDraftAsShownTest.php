<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\CwException;
use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Reorder\DraftPos;
use CW\Reorder\ReorderList;
use CW\Reorder\ReorderRefresh;
use CW\Suppliers\SupplierItems;
use CW\Tests\Integration\Receiving\ReceivingTestCase;
use CW\Tests\Support\HookStatement;
use CW\Tests\Support\TestDb;

/**
 * Finding 4 of the Codex review of the PO module (pack PO, docs/decisions.md PO11), written first against 552851a and seen failing:
 * "create draft orders" orders what the list SHOWED. Each ticked line carries the supplier item and the pack size the buyer saw; when
 * the item's main supply changed meanwhile (another supplier, another pack) the line is not ordered: it is skipped and listed with the
 * reason (the owner's rule: skip anything doubtful, finish the rest), never silently bought in other packs from another supplier.
 */
final class ReorderDraftAsShownTest extends ReceivingTestCase
{
    use ReorderFixtures;

    protected function tearDown(): void
    {
        HookStatement::$hook = null;
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    protected function setting(string $key, string $json): void
    {
        parent::setting($key, $json);
    }

    public function testALineWhoseSupplyChangedSinceItWasShownIsSkippedNotChanged(): void
    {
        $s = $this->listScenario();
        $list = new ReorderList(self::$db, $this->pos);
        $drafts = new DraftPos(self::$db, $this->pos, $list, new ReorderRefresh(self::$db, $this->pos));
        $shown = [];
        foreach ($list->lines(ReorderList::filters(['show' => 'all']), [$s['a'], $s['b']]) as $l) {
            $shown[(int) $l['sku_id']] = ['supplier_item_id' => (int) $l['supplier_item_id'], 'units_per_pack' => (int) $l['upp']];
        }
        self::assertSame(['supplier_item_id' => (int) $s['si']['a']['id'], 'units_per_pack' => 24], $shown[$s['a']], 'A: 5 boxes of 24 at Elux');

        // Meanwhile A's main supply becomes Mary Distribution's packs of 6.
        (new SupplierItems(self::$db))->create($s['buyer'], (int) $s['s2']['id'], $s['a'], ['units_per_pack' => '6', 'supplier_code' => 'MARY-A6', 'is_preferred' => '1'],
            ['pack_price' => '10.00']);
        $this->refreshLines();

        $r = $drafts->create($s['buyer'], [['sku_id' => $s['a'], 'packs' => 5] + $shown[$s['a']], ['sku_id' => $s['b'], 'packs' => 3] + $shown[$s['b']]]);
        self::assertSame([(int) $s['s1']['id']], array_column($r['drafts'], 'supplier_id'), 'B is ordered; nothing is ordered from Mary');
        self::assertSame(1, $r['drafts'][0]['lines']);
        self::assertSame([$s['a']], array_column($r['skipped'], 'sku_id'));
        self::assertSame('changed', $r['skipped'][0]['why'] ?? null);
        self::assertStringContainsString('changed', $r['skipped'][0]['reason']);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM document_line WHERE sku_id = ?', [$s['a']]), 'A is on no order');

        // The same pack size changed on the same supplier item: skipped too.
        $si = (new SupplierItems(self::$db))->get((int) $s['si']['b']['id']);
        self::$db->exec('UPDATE supplier_item SET units_per_pack = 12 WHERE id = ?', [(int) $si['id']]); // as if changed before any order used it
        $this->refreshLines();
        $r = $drafts->create($s['buyer'], [['sku_id' => $s['b'], 'packs' => 3] + $shown[$s['b']]]);
        self::assertSame([], $r['drafts']);
        self::assertSame(['changed'], array_column($r['skipped'], 'why'));
        self::$db->exec('UPDATE supplier_item SET units_per_pack = ? WHERE id = ?', [(int) $si['units_per_pack'], (int) $si['id']]);
    }

    /**
     * The final Codex review of CW-1303, finding 3: the pack checked is the pack ordered, at whatever moment another person changes it: between the check
     * and the save the press is refused as a whole, never 5 packs of 30 in place of 5 of 24, never the other supplier's draft alone.
     */
    public function testThePackCheckedIsThePackOrderedWheneverItChanges(): void
    {
        $s = $this->listScenario();
        $a = (int) $s['si']['a']['id'];
        $db = TestDb::connect();
        $db->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookStatement::class, []]);
        $pos = new PurchaseOrders($db, new Documents($db, DocumentHandlers::all($db)));
        $drafts = new DraftPos($db, $pos, new ReorderList($db, $pos), new ReorderRefresh($db, $pos));
        $other = TestDb::connect();
        $other->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        // C first: its supplier's draft is made after A's, B is on A's draft.
        $picks = [['sku_id' => $s['c'], 'packs' => 2, 'supplier_item_id' => (int) $s['si']['c']['id'], 'units_per_pack' => 6],
            ['sku_id' => $s['b'], 'packs' => 3, 'supplier_item_id' => (int) $s['si']['b']['id'], 'units_per_pack' => 10],
            ['sku_id' => $s['a'], 'packs' => 5, 'supplier_item_id' => $a, 'units_per_pack' => 24]];
        $count = static fn (): int => (int) self::$db->value('SELECT COUNT(*) FROM document');
        $refused = 0;
        for ($k = 1, $state = 'changed'; $state === 'changed'; $k++) {
            self::assertLessThan(80, $k);
            $n = 0;
            $state = '';
            HookStatement::$hook = static function (string $sql) use (&$n, &$state, $k, $other, $a): void {
                if ($state !== '' || !str_contains($sql, 'supplier_item') || ++$n < $k) {
                    return;
                }
                $state = 'changed';
                try {
                    $other->exec('UPDATE supplier_item SET units_per_pack = 30 WHERE id = ?', [$a]);
                } catch (\PDOException $e) {
                    $state = str_contains($e->getMessage(), 'Lock wait timeout') ? 'waited' : throw $e;
                }
            };
            $before = $count();
            $when = "changed after statement {$k} that names supplier items ({$state})";
            try {
                $r = $drafts->create($s['buyer'], $picks);
                $left = array_column($r['skipped'], 'sku_id'); // changed before it was checked: that one is left out, as always
                self::assertSame($left === [] ? [[$s['a'], 5, 24], [$s['b'], 3, 10], [$s['c'], 2, 6]] : [[$s['b'], 3, 10], [$s['c'], 2, 6]], array_map(static fn (array $l): array =>
                    [(int) $l['sku_id'], (int) $l['packs'], (int) $l['units_per_pack']], self::$db->all('SELECT dl.sku_id, pl.packs, pl.units_per_pack FROM po_line pl JOIN document_line dl '
                    . 'ON dl.document_id = pl.document_id AND dl.line_no = pl.line_no WHERE pl.document_id IN (' . implode(', ', array_column($r['drafts'], 'document_id')) . ') ORDER BY dl.sku_id')), $when);
                self::assertContains($left, [[], [$s['a']]], $when);
            } catch (CwException $e) {
                $refused++;
                self::assertSame(['supply_changed', 409, $s['a']], [$e->errorCode, $e->httpStatus, $e->detail['sku_id'] ?? null], $when . ': ' . $e->getMessage());
                self::assertStringContainsString('its main supply changed after the list was shown (now ' . $s['s1']['code'] . ', packs of 30): look at the list again', $e->getMessage(), $when);
                self::assertSame($before, $count(), $when . ': no draft at all');
            } finally {
                HookStatement::$hook = null;
                self::$db->exec('UPDATE supplier_item SET units_per_pack = 24 WHERE id = ?', [$a]);
            }
        }
        self::assertGreaterThan(0, $refused, 'the moment between the check and the save was among them');
    }

    /** Finding 16: what the list suggested is kept with the line as it is said; a number of units, or nothing is made. */
    public function testWhatTheListSuggestedIsKept(): void
    {
        $s = $this->listScenario();
        $drafts = new DraftPos(self::$db, $this->pos, new ReorderList(self::$db, $this->pos), new ReorderRefresh(self::$db, $this->pos));
        $n = (int) self::$db->value('SELECT COUNT(*) FROM document');
        foreach (['30', -1, DraftPos::MAX_SUGGESTED + 1, null] as $bad) {
            $this->refusedCode('bad_pick', fn () => $drafts->create($s['buyer'], [['sku_id' => $s['b'], 'packs' => 2], ['sku_id' => $s['a'], 'packs' => 5, 'suggested_units' => $bad]]));
        }
        self::assertSame($n, (int) self::$db->value('SELECT COUNT(*) FROM document'));
        $r = $drafts->create($s['buyer'], [['sku_id' => $s['a'], 'packs' => 5, 'suggested_units' => 0], ['sku_id' => $s['b'], 'packs' => 2, 'suggested_units' => 70]]);
        self::assertSame([0, 70], array_map('intval', self::$db->column('SELECT pl.suggested_units FROM po_line pl JOIN document_line dl ON dl.document_id = pl.document_id AND dl.line_no = pl.line_no '
            . 'WHERE pl.document_id = ? ORDER BY dl.sku_id', [$r['drafts'][0]['document_id']])));
    }
}
