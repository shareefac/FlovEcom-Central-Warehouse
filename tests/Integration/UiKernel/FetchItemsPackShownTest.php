<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Documents\DocumentHandlers;
use CW\Documents\Documents;
use CW\Invoices\SupplierInvoices;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Tests\Integration\Reorder\ReorderFixtures;
use CW\Tests\Support\HookStatement;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\TestDb;
use CW\Tests\Support\UiResponse;
use CW\Ui\Controller\PurchaseOrdersController;
use CW\Ui\DocGrid;
use CW\Ui\Words;

/**
 * A line of Fetch items is saved in the pack its list showed, or not at all (CW-1303, docs/decisions.md RF11; the final Codex review, findings 1, 2 and
 * 11): on a purchase order and on a supplier invoice, new or a draft, of the document's supplier or moved to another one, whatever another person changes
 * at whatever moment of the save. And the room its page has is asked of the lines as they are stored.
 */
final class FetchItemsPackShownTest extends KernelUiTestCase
{
    use ReorderFixtures;

    protected function tearDown(): void
    {
        HookStatement::$hook = null;
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    /**
     * The same press again and again, and each time another person gives a supplier item other units a pack at the next moment: after the first statement
     * that names supplier items, after the second, ... until the save holds the row (a line of it is stored: the change waits for the save) or is over.
     *
     * @param \Closure(): UiResponse $press
     * @param \Closure(UiResponse, string): void $check
     */
    private function atEveryMoment(int $supplierItem, int $units, \Closure $press, \Closure $check): void
    {
        $other = TestDb::connect();
        $other->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $was = self::num('SELECT units_per_pack FROM supplier_item WHERE id = ?', [$supplierItem]);
        for ($k = 1; $k < 80; $k++) {
            $n = 0;
            $state = '';
            HookStatement::$hook = static function (string $sql) use (&$n, &$state, $k, $other, $supplierItem, $units): void {
                if ($state !== '' || !str_contains($sql, 'supplier_item') || ++$n < $k) {
                    return;
                }
                $state = 'changed';
                try {
                    $other->exec('UPDATE supplier_item SET units_per_pack = ? WHERE id = ?', [$units, $supplierItem]);
                } catch (\PDOException $e) {
                    $state = str_contains($e->getMessage(), 'Lock wait timeout') ? 'waited' : throw $e;
                }
            };
            try {
                $r = $press();
            } finally {
                HookStatement::$hook = null;
            }
            $check($r, "changed after statement {$k} that names supplier items ({$state})");
            self::$db->exec('UPDATE supplier_item SET units_per_pack = ? WHERE id = ?', [$was, $supplierItem]);
            if ($state !== 'changed') {
                self::assertGreaterThan(1, $k, 'the change came at one moment at least');
                return;
            }
        }
        self::fail('the save never ended');
    }

    private static function num(string $sql, array $p = []): int
    {
        return (int) self::$db->value($sql, $p);
    }

    private static function docs(): Documents
    {
        return new Documents(self::$db, DocumentHandlers::all(self::$db));
    }

    private static function nodes(UiResponse $r, string $xpath): int
    {
        return (new \DOMXPath($r->dom()))->query($xpath)->length;
    }

    /** @return list<array{0: int, 1: int}> packs and units a pack of the lines of the newest document */
    private static function saved(string $table): array
    {
        return array_map(static fn (array $l): array => [(int) $l['packs'], (int) $l['units_per_pack']],
            self::$db->all("SELECT packs, units_per_pack FROM {$table} WHERE document_id = (SELECT MAX(id) FROM document) ORDER BY line_no"));
    }

    /** Refused as a whole: the words, the row marked, no document more and the drafts as they were. @param array{0: int, 1: int, 2: int} $before */
    private static function assertRefused(UiResponse $r, array $words, array $before, string $row, string $when): void
    {
        self::assertSame(409, $r->status, $when . ': ' . $r->describe());
        self::assertStringContainsString($words['pack_changed'], $r->text(), $when);
        self::assertSame(1, self::nodes($r, "//tr[@data-kg-new][{$row}][contains(@class, \"kg-bad\")]"), $when);
        self::assertSame($before, self::counted(), $when . ': nothing is saved');
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function counted(): array
    {
        return [self::num('SELECT COUNT(*) FROM document'), self::num('SELECT COUNT(*) FROM document_line'), self::num('SELECT COALESCE(SUM(version), 0) FROM document')];
    }

    // ---- a product alone, set up with the supplier meanwhile (finding 1) --------------------------------------------------------------------

    public function testAnInvoiceLineOfAProductAloneIsNeverSavedInAPackMadeMeanwhile(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $web = $this->signIn($this->uiUser('purchasing_desk'));
        $post = fn (array $new, int $supplier): UiResponse => $web->post('/ui/purchasing/invoices', ['supplier_id' => (string) $supplier, 'action' => 'save', DocGrid::FIELD => json_encode($new)]
            + $web->get('/ui/purchasing/invoices/new')->form('/ui/purchasing/invoices', true));
        // The list showed D as single items: nothing on file with this supplier. Then the buyer sets it up there, in cases of 12.
        $line = ['sku' => $s['d'], 'q' => '7', 'p' => '1.10', 'f' => 1, 's' => 0];
        self::assertSame(303, $post([$line], $s1)->status);
        self::assertSame([[7, 1]], self::saved('sinv_line'));
        $this->reorderSupplierItem($s['buyer'], $s1, $s['d'], 12, '13.20', ['is_preferred' => '1']);
        self::assertRefused($post([$line], $s1), Words::INVOICE_ERROR, self::counted(), '@data-sku="' . $s['d'] . '"', 'a case of 12 made meanwhile');
        // On a draft of ours too, after its own lines.
        $si = new SupplierInvoices(self::$db, self::docs());
        $desk = $this->staffUser('purchasing_desk');
        $d = $si->createDraft($desk, 'invoice', $s1, []);
        $si->saveLines($desk, $d->id, $d->version, [$si->goodsLine($s1, 1, '45.00', null, (int) $s['si']['a']['id'])]);
        // The saved line says its pack alone, as the lists do, never with the amount in front ("1 pack of 24"): the page puts the amount before it.
        $saved = (new \DOMXPath($web->get("/ui/purchasing/invoices/{$d->id}")->dom()))->query('//tr[@data-kg-line="1"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $saved);
        $of = self::$db->one('SELECT purchase_unit AS unit, units_per_pack AS upp FROM supplier_item WHERE id = ?', [(int) $s['si']['a']['id']]);
        self::assertSame(PurchaseOrdersController::pack((string) $of['unit'], (int) $of['upp']), $saved->getAttribute('data-pack'));
        $before = self::counted();
        $r = $web->post("/ui/purchasing/invoices/{$d->id}/lines", [DocGrid::FIELD => json_encode([$line]), 'action' => 'save'] + $web->get("/ui/purchasing/invoices/{$d->id}")->form('/lines', true));
        self::assertRefused($r, Words::INVOICE_ERROR, $before, '@data-sku="' . $s['d'] . '"', 'on a draft');
        // In the pack the list showed it is saved: another pack than the preferred one, and single items while those are on file.
        self::assertSame(303, $post([['u' => 24, 'f' => 24, 'p' => '26.40'] + $line], $s1)->status);
        self::assertSame([[7, 24]], self::saved('sinv_line'), 'the case the list showed');
        self::assertSame(303, $post([$line], $s2)->status);
        self::assertSame([[7, 1]], self::saved('sinv_line'), 'this supplier has none');
        // A line of the product box says no pack: this supplier's own, as before.
        self::assertSame(303, $post([array_diff_key($line, ['f' => 1, 's' => 1])], $s1)->status);
        self::assertSame([[7, 12]], self::saved('sinv_line'));
        // On a draft of a supplier that has none, moved to one that sells it by the 12: refused, and the words name that reason too.
        $d = $si->createDraft($desk, 'invoice', $s2, []);
        $before = self::counted();
        $r = $web->post("/ui/purchasing/invoices/{$d->id}/lines", [DocGrid::FIELD => json_encode([$line]), 'supplier_id' => (string) $s1, 'action' => 'save']
            + $web->get("/ui/purchasing/invoices/{$d->id}")->form('/lines', true));
        self::assertRefused($r, Words::INVOICE_ERROR, $before, '@data-sku="' . $s['d'] . '"', 'the supplier changed');
        $said = (new \DOMXPath($r->dom()))->query('//tr[@data-kg-new]//*[contains(@class, "kg-error")]');
        self::assertStringContainsString('the supplier changed', (string) $said->item(0)?->textContent);
    }

    // ---- items per pack typed by the person ------------------------------------------------------------------------------------------------

    /** On an order a product not set up with the supplier has its items per pack in a box of its own (LP11): the pack typed there is the one shown. */
    public function testAPackThePersonTypedOnAnOrdersLineOfTheListIsTheirs(): void
    {
        $s = $this->listScenario();
        [$s1, $s2, $d] = [(int) $s['s1']['id'], (int) $s['s2']['id'], (int) $s['d']];
        $web = $this->signIn($this->uiUser('buyer'));
        $pos = new PurchaseOrders(self::$db, self::docs());
        $line = ['sku' => $d, 'u' => 10, 'q' => '3', 'p' => '12.00', 'f' => 1, 's' => 30];
        $stored = static fn (?int $id = null): array => array_map(static fn (array $l): string => "{$l['sku_id']}: {$l['packs']}x{$l['units_per_pack']}@{$l['pack_price']} of {$l['suggested_units']}"
            . ($l['supplier_item_id'] === null ? '' : ', set up'), self::$db->all('SELECT dl.sku_id, pl.packs, pl.units_per_pack, pl.pack_price, pl.suggested_units, pl.supplier_item_id FROM po_line pl '
            . 'JOIN document_line dl ON dl.document_id = pl.document_id AND dl.line_no = pl.line_no WHERE pl.document_id = ? ORDER BY pl.line_no', [$id ?? self::num('SELECT MAX(document_id) FROM po_line')]));
        $new = fn (array $over = []): UiResponse => $web->post('/ui/purchasing/orders', $over + ['supplier_id' => (string) $s1, 'action' => 'save', DocGrid::FIELD => json_encode([$line])]
            + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
        $draft = function (array $lines) use ($pos, $s, $s1): int {
            $made = $pos->createDraft($s['buyer'], $s1, []);
            return $pos->saveDraft($s['buyer'], $made->id, $made->version, [], $lines)->id;
        };
        $save = fn (int $id, array $over): UiResponse => $web->post("/ui/purchasing/orders/{$id}/lines", $over + ['action' => 'save'] + $web->get("/ui/purchasing/orders/{$id}")->form('/lines'));
        $grid = [DocGrid::FIELD => json_encode([$line])];
        $typed = "{$d}: 3x10@12.0000 of 30";
        // A new order, saved and confirmed at once: nothing on it is new to the person.
        $r = $new();
        self::assertSame([303, [$typed]], [$r->status, $r->status === 303 ? $stored() : []], $r->describe());
        $r = $new(['action' => 'approve']);
        self::assertSame([303, [$typed]], [$r->status, $r->status === 303 ? $stored() : []], $r->describe());
        self::assertStringContainsString('notice=approved', (string) $r->location());
        // A draft, saved together with a line whose typed pack is kept for the supplier; then the listed line's own pack is kept so too.
        $id = $draft([['sku_id' => $s['e'], 'units_per_pack' => 1, 'packs' => 2, 'pack_price' => '1.50']]);
        $r = $save($id, $grid + ['line_1_upp' => '6', 'line_1_price' => '9.00', 'line_1_save' => '1']);
        self::assertSame([303, ["{$s['e']}: 2x6@9.0000 of , set up", $typed]], [$r->status, $stored($id)], $r->describe());
        $r = $save($id, ['line_2_save' => '1']);
        self::assertSame([303, "{$typed}, set up"], [$r->status, $stored($id)[1] ?? null], $r->describe());
        self::assertSame(1, self::num('SELECT COUNT(*) FROM supplier_item WHERE supplier_id = ? AND sku_id = ? AND units_per_pack = 10', [$s1, $d]));
        // Moved to a supplier that sells it by the 6: the 30 pieces typed, in its packs.
        $this->reorderSupplierItem($s['buyer'], $s2, $d, 6, '7.00');
        $id = $draft([]);
        $r = $save($id, $grid + ['supplier_id' => (string) $s2]);
        self::assertSame([303, 1, 1], [$r->status, count($stored($id)), preg_match("/^{$d}: 5x6@.*, set up$/", $stored($id)[0] ?? '')], $r->describe());
        // Set up meanwhile in another pack: still what the person typed. The pack typed back to 1: as the list showed it.
        self::$db->exec('UPDATE supplier_item SET units_per_pack = 24 WHERE supplier_id = ? AND sku_id = ?', [$s1, $d]);
        self::assertSame([303, [$typed]], [$new()->status, $stored()]);
        self::assertSame([303, ["{$d}: 3x1@12.0000 of 30"]], [$new([DocGrid::FIELD => json_encode([array_diff_key($line, ['u' => 1])])])->status, $stored()]);
        // It is a line of the list all the same: the page's room is asked for it.
        $n = self::counted();
        $r = $new([DocGrid::FIELD => json_encode(array_fill(0, 170, $line))]);
        self::assertSame([422, $n], [$r->status, self::counted()], $r->describe());
        self::assertStringContainsString(Words::BUY_ERROR['no_room'], $r->text());
    }

    // ---- at every moment of the save (finding 2) --------------------------------------------------------------------------------------------

    public function testANewOrdersLineIsInThePackShownWheneverItChanges(): void
    {
        $s = $this->listScenario();
        [$s1, $s2, $a] = [(int) $s['s1']['id'], (int) $s['s2']['id'], (int) $s['si']['a']['id']];
        $there = (int) $this->reorderSupplierItem($s['buyer'], $s2, $s['a'], 6, '12.00')['id'];
        $web = $this->watched('buyer');
        $new = [['si' => (int) $s['si']['b']['id'], 'q' => '1', 'p' => '8.00', 'f' => 10, 's' => 30], ['si' => $a, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 120]];
        $press = fn (int $supplier): \Closure => fn (): UiResponse => $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $supplier, 'action' => 'save', DocGrid::FIELD => json_encode($new)]
            + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
        $this->bothWays($press, $a, $there, $s1, $s2, 'po_line', Words::BUY_ERROR);
    }

    public function testANewInvoicesLineIsInThePackShownWheneverItChanges(): void
    {
        $s = $this->listScenario();
        [$s1, $s2, $a] = [(int) $s['s1']['id'], (int) $s['s2']['id'], (int) $s['si']['a']['id']];
        $there = (int) $this->reorderSupplierItem($s['buyer'], $s2, $s['a'], 6, '12.00')['id'];
        $web = $this->watched('purchasing_desk');
        $new = [['si' => (int) $s['si']['b']['id'], 'q' => '1', 'p' => '8.00', 'f' => 10, 's' => 0], ['si' => $a, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 0]];
        $press = fn (int $supplier): \Closure => fn (): UiResponse => $web->post('/ui/purchasing/invoices', ['supplier_id' => (string) $supplier, 'action' => 'save', DocGrid::FIELD => json_encode($new)]
            + $web->get('/ui/purchasing/invoices/new')->form('/ui/purchasing/invoices', true));
        $this->bothWays($press, $a, $there, $s1, $s2, 'sinv_line', Words::INVOICE_ERROR);
    }

    /** A draft moved to another supplier with a line of the list on it: the line moves from the pack shown, never from another one. */
    public function testADraftMovedToAnotherSupplierWithALineOfTheList(): void
    {
        $s = $this->listScenario();
        [$s1, $s2, $a] = [(int) $s['s1']['id'], (int) $s['s2']['id'], (int) $s['si']['a']['id']];
        $there = (int) $this->reorderSupplierItem($s['buyer'], $s2, $s['a'], 6, '12.00')['id'];
        $new = json_encode([['si' => $a, 'q' => '4', 'p' => '45.00', 'f' => 24, 's' => 0]]);
        $pos = new PurchaseOrders(self::$db, self::docs());
        $inv = new SupplierInvoices(self::$db, self::docs());
        $desk = $this->staffUser('purchasing_desk');
        foreach (['po_line' => ['buyer', '/ui/purchasing/orders/', Words::BUY_ERROR, fn (): int => $pos->createDraft($s['buyer'], $s1, [])->id],
            'sinv_line' => ['purchasing_desk', '/ui/purchasing/invoices/', Words::INVOICE_ERROR, fn (): int => $inv->createDraft($desk, 'invoice', $s1, [])->id]] as $table => [$role, $url, $words, $make]) {
            $web = $this->watched($role);
            $press = function () use ($web, $url, $make, $new, $s2, &$before): UiResponse {
                $id = $make();
                $form = $web->get($url . $id)->form('/lines', true);
                $before = self::counted();
                return $web->post("{$url}{$id}/lines", [DocGrid::FIELD => $new, 'supplier_id' => (string) $s2, 'action' => 'save'] + $form);
            };
            foreach ([[$a, 30], [$there, 5]] as [$item, $units]) {
                $this->atEveryMoment($item, $units, $press, function (UiResponse $r, string $when) use ($table, $words, $a, &$before): void {
                    $when = "{$table}: {$when}";
                    if ($r->status !== 303) {
                        self::assertRefused($r, $words, $before, "@data-si=\"{$a}\"", $when);
                        return;
                    }
                    [[$packs, $upp]] = self::saved($table);
                    self::assertContains($upp, [5, 6], $when);
                    self::assertSame(intdiv(96 + $upp - 1, $upp), $packs, $when . ': the 96 pieces shown, in whole packs of the new supplier');
                });
            }
        }
    }

    /** @param \Closure(int): (\Closure(): UiResponse) $press @param array<string, mixed> $words */
    private function bothWays(\Closure $press, int $a, int $there, int $s1, int $s2, string $table, array $words): void
    {
        $before = self::counted();
        // Its own supplier's pack: as shown, or refused.
        $this->atEveryMoment($a, 30, $press($s1), function (UiResponse $r, string $when) use ($table, $words, $a, &$before): void {
            if ($r->status === 303) {
                self::assertSame([[1, 10], [4, 24]], self::saved($table), $when);
            } else {
                self::assertRefused($r, $words, $before, "@data-si=\"{$a}\"", $when);
            }
            $before = self::counted();
        });
        // The supplier box changed since the line was added: moved from the pack shown to the other supplier's pack, each of them read once.
        foreach ([[$a, 30], [$there, 5]] as [$item, $units]) {
            $this->atEveryMoment($item, $units, $press($s2), function (UiResponse $r, string $when) use ($table, $words, $a, &$before): void {
                if ($r->status === 303) {
                    [$b, [$packs, $upp]] = self::saved($table);
                    self::assertSame([1, 10], $b, $when);
                    self::assertContains($upp, [5, 6], $when);
                    self::assertSame(intdiv(96 + $upp - 1, $upp), $packs, $when . ': the 96 pieces shown, in whole packs of the new supplier');
                } else {
                    self::assertRefused($r, $words, $before, "@data-si=\"{$a}\"", $when);
                }
                $before = self::counted();
            });
        }
    }

    /** What a Confirm compares the saved lines with is the pack the page showed, whatever the supplier item says by then (SP9). */
    public function testAConfirmCountsALineAgainstThePackShown(): void
    {
        $s = $this->listScenario();
        [$s2, $a] = [(int) $s['s2']['id'], (int) $s['si']['a']['id']];
        $there = (int) $this->reorderSupplierItem($s['buyer'], $s2, $s['a'], 30, '45.00')['id'];
        $pos = new PurchaseOrders(self::$db, self::docs());
        $d = $pos->createDraft($s['buyer'], $s2, []);
        $pos->saveDraft($s['buyer'], $d->id, $d->version, [], [['supplier_item_id' => $there, 'packs' => 4, 'pack_price' => '45.00']]);
        $given = ['kind' => 'item', 'supplier_item_id' => $a, 'packs' => 4, 'pack_price' => '45.00'];
        self::assertSame(1, $pos->linesNotGiven($d->id, [$given]), 'the page showed packs of 24, 30 are stored');
        self::$db->exec('UPDATE supplier_item SET units_per_pack = 30 WHERE id = ?', [$a]); // since the save, by another person
        self::assertSame(1, $pos->linesNotGiven($d->id, [$given + ['pack_shown' => 24]]), 'still 24 on the page');
        self::assertSame(0, $pos->linesNotGiven($d->id, [$given + ['pack_shown' => 30]]));
        self::$db->exec('UPDATE supplier_item SET units_per_pack = 24 WHERE id = ?', [$a]);
    }

    // ---- room for the lines as they are stored (finding 11) ---------------------------------------------------------------------------------

    public function testTheRoomIsAskedOfTheLinesAsTheyAreStored(): void
    {
        $s = $this->listScenario();
        [$s1, $s2, $b] = [(int) $s['s1']['id'], (int) $s['s2']['id'], (int) $s['si']['b']['id']];
        $web = $this->signIn($this->uiUser('buyer'));
        $line = ['si' => $b, 'q' => '1', 'p' => '8.00', 'f' => 10, 's' => 0];
        $typed = array_diff_key($line, ['f' => 1, 's' => 1]);
        $post = fn (array $new, int $supplier): UiResponse => $web->post('/ui/purchasing/orders', ['supplier_id' => (string) $supplier, 'action' => 'save', DocGrid::FIELD => json_encode($new)]
            + $web->get('/ui/purchasing/orders/new')->form('/ui/purchasing/orders'));
        // 170 lines of the first supplier's packs: 28 + 4 each = 708. The second one has none of it on file: 6 each = 1,048, no page opens that.
        $before = self::counted();
        $r = $post(array_fill(0, 170, $line), $s2);
        self::assertSame([422, $before], [$r->status, self::counted()], $r->describe());
        self::assertStringContainsString(Words::BUY_ERROR['no_room'], $r->text());
        self::assertSame(303, $post(array_fill(0, 170, $line), $s1)->status, 'its own supplier: they fit');
        self::assertSame(303, $post(array_fill(0, 161, $line), $s2)->status, 'the last one that fits: 28 + 6 * 161 = 994');
        self::assertSame(303, $post(array_fill(0, 170, $typed), $s2)->status, 'typed lines as before');
        // A draft of 169 lines and one more of the list, moved to the second supplier, or to a new one.
        $pos = new PurchaseOrders(self::$db, self::docs());
        $d = $pos->createDraft($s['buyer'], $s1, []);
        $pos->saveDraft($s['buyer'], $d->id, $d->version, [], array_fill(0, 169, ['supplier_item_id' => $b, 'packs' => 1, 'pack_price' => '8.00']));
        $send = fn (array $new, array $over): UiResponse => $web->post("/ui/purchasing/orders/{$d->id}/lines", $over + [DocGrid::FIELD => json_encode($new)]
            + $web->get("/ui/purchasing/orders/{$d->id}")->form('/lines'));
        $before = self::counted();
        foreach ([['supplier_id' => (string) $s2, 'action' => 'save'], ['action' => 'new_supplier', 'new_supplier_name' => 'Quite New Ltd']] as $over) {
            $r = $send([$line], $over);
            self::assertSame([422, $before, 0], [$r->status, self::counted(), self::num("SELECT COUNT(*) FROM supplier WHERE name = 'Quite New Ltd'")], $over['action'] . ': ' . $r->describe());
            self::assertStringContainsString(Words::BUY_ERROR['no_room'], $r->text(), $over['action']);
        }
        self::assertSame(303, $send([$typed], ['supplier_id' => (string) $s2, 'action' => 'save'])->status, 'a typed line: as before');
    }
}
