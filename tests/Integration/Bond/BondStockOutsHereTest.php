<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Bond;

use CW\Bond\BondService;
use CW\Bond\BondSwitch;
use CW\Catalogue\ItemCards;
use CW\Caller;
use CW\Documents\Document;
use CW\Handovers\Handovers;
use CW\Invoices\SupplierReturnHandler;
use CW\Items\Packs;
use CW\Items\Repacks;
use CW\Tests\Integration\Handovers\HandoversTestCase;

/**
 * CW-1279 fix round 1, M2 (review/fable_final.md; docs/decisions.md BW35): with the bond shown on the shops, an item's free figure here below 0
 * is the normal state of every item the bond covers (paid orders reserve here until a take-out). The everyday stock-outs here (a write-off,
 * a stock out, a transfer, a repack, a return to the supplier, a hand-over, a take-back's cancellation) judge a strict or stopped item on the
 * shops' figure (here + the shown bond: the set Stock::flagShortfalls nets), and never take more units than this building holds. The lead's
 * example: here 5 on hand and 8 promised, the bond 10 shown: 1 broken unit is written off, 6 are refused (only 5 here).
 */
final class BondStockOutsHereTest extends HandoversTestCase
{
    private BondService $bond;
    private int $sku;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bond = new BondService(self::$db, $this->stock, fn (): \DateTimeImmutable => $this->now);
        $sys = Caller::system('bond_test');
        $this->bond->createWarehouse($sys, 'BOND', 'Bonded warehouse', 'the HMRC trial');
        $this->bond->addRow($sys, 'B', 1, 1, 'the first row');
        $this->sku = $this->item('strict', 15, 'Elux Mr Blue 10mg');
        (new ItemCards(self::$db))->save($this->staffUser('stock_controller'), $this->sku, 0,
            ['product_type' => 'e-liquid', 'liquid_ml' => '10', 'nicotine_mg' => '10', 'duty_liable' => 'yes']);
        $this->bond->admit($sys, $this->sku);
        $this->bond->putIn($sys, bin2hex(random_bytes(16)), [['sku_id' => $this->sku, 'place_id' => (int) self::$db->value("SELECT id FROM bond_place WHERE code = 'B1-01'"),
            'qty' => 10]]);
        $vpg = $this->site('vpg', 'live');
        $this->listing($vpg, 'V1', $this->sku);
        $this->shown(true);
        $this->ok($this->commit($vpg, 'R-1', [self::line('V1', 'u1', 'u2', 'u3', 'u4', 'u5', 'u6', 'u7', 'u8')], 'unreserved'));
        $this->assertBal(5, 8, 0, $this->sku);
        $this->assertBal(10, 0, 0, $this->sku, 'BOND');
        // the reasons used here never allow below zero themselves
        $this->reasonRule('damaged', ['below_zero' => 0]);
    }

    private function shown(bool $on): void
    {
        (new BondSwitch(self::$db, $this->stock))->set(Caller::system('bond_test'), $on, $on ? 'show the bond on the shops' : 'the bond off the shops');
    }

    public function testAWriteOffOrATransferHereIsJudgedOnTheShopsFigureAndNeverTakesMoreThanIsHere(): void
    {
        $sc = $this->staffUser('stock_controller');
        $this->posted('adjust', $sc, [], [['sku_id' => $this->sku, 'qty' => -1, 'reason_code' => 'damaged']]);
        $this->assertBal(4, 8, 0, $this->sku);
        $e = self::refusedWith('below_zero', fn () => $this->posted('adjust', $sc, [], [['sku_id' => $this->sku, 'qty' => -5, 'reason_code' => 'damaged']]));
        self::assertSame([1, -4, 5], [$e->detail['line'], $e->detail['have'], $e->detail['wanted']], 'only 4 here');
        $this->warehouse('SHOP');
        $this->posted('transfer', $sc, ['to_warehouse' => 'SHOP'], [['sku_id' => $this->sku, 'qty' => 1]]);
        $this->assertBal(3, 8, 0, $this->sku);
        // Not shown (the switch off): as before the bond, the free figure here alone.
        $this->shown(false);
        self::refusedWith('below_zero', fn () => $this->posted('adjust', $sc, [], [['sku_id' => $this->sku, 'qty' => -1, 'reason_code' => 'damaged']]));
        $this->assertBal(3, 8, 0, $this->sku);
    }

    public function testARepackHereIsJudgedOnTheShopsFigure(): void
    {
        $single = $this->item('legacy', 0, 'Elux Mr Blue single');
        $def = (new Packs(self::$db))->create($this->staffUser('mapping_lead'), $this->sku, $single, 10)['id'];
        $repacks = new Repacks(self::$db, $this->docs);
        $sc = $this->staffUser('stock_controller');
        $repacks->book($sc, ['warehouse' => self::warehouseId('MAIN'), 'pack' => $def, 'direction' => 'break', 'packs' => 1]);
        $this->assertBal(4, 8, 0, $this->sku);
        self::refusedWith('below_zero', fn () => $repacks->book($sc, ['warehouse' => self::warehouseId('MAIN'), 'pack' => $def, 'direction' => 'break', 'packs' => 5]));
        $this->assertBal(4, 8, 0, $this->sku);
    }

    public function testAHandOverAndATakeBacksCancellationHereAreJudgedOnTheShopsFigure(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $this->postedTo($desk, $cp, [['sku_id' => $this->sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $this->assertBal(4, 8, 0, $this->sku);
        $d = $this->draftTo($desk, $cp, [['sku_id' => $this->sku, 'qty' => 5, 'unit_cost' => '1.00']]);
        self::refusedWith('below_zero', fn () => $this->handovers->post($desk, $d->id, $d->version));
        $takebacks = Handovers::takebacks(self::$db, $this->docs);
        $tb = $takebacks->createDraft($desk, ['counterparty' => $cp]);
        $tb = $takebacks->saveLines($desk, $tb->id, $tb->version, [['sku_id' => $this->sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        $tb = $takebacks->post($desk, $tb->id, $tb->version);
        $this->assertBal(5, 8, 0, $this->sku);
        $takebacks->reverse($desk, $tb->id, 'entered_in_error', null);
        $this->assertBal(4, 8, 0, $this->sku);
    }

    public function testAReturnToTheSupplierHereIsJudgedOnTheShopsFigure(): void
    {
        $doc = Document::fromRow(['id' => 0, 'doc_type' => 'SRT', 'number' => null, 'status' => 'draft', 'version' => 1, 'external_ref' => null, 'doc_date' => null,
            'warehouse_id' => self::warehouseId('MAIN'), 'reason_code' => 'damaged', 'note' => null, 'created_by' => null, 'created_actor' => 'test',
            'created_at' => '2026-09-26 18:00:00', 'updated_at' => '2026-09-26 18:00:00', 'submitted_by' => null, 'submitted_at' => null, 'posted_by' => null,
            'posted_actor' => null, 'posted_at' => null, 'posted_hash' => null, 'reverses_id' => null, 'cancelled_by' => null, 'cancelled_at' => null,
            'cancel_reason' => null, 'review_state' => null]);
        $lines = static fn (int $sku, int $qty): array => [['line_no' => 1, 'sku_id' => $sku, 'qty' => $qty, 'warehouse_id' => null, 'reason_code' => null]];
        self::assertNull(SupplierReturnHandler::shortfall(self::$db, $doc, $lines($this->sku, 1), false), '1 of the 5 here goes back');
        $e = SupplierReturnHandler::shortfall(self::$db, $doc, $lines($this->sku, 6), false);
        self::assertSame('below_zero', $e?->errorCode, 'only 5 here');
        $this->shown(false);
        self::assertSame('below_zero', SupplierReturnHandler::shortfall(self::$db, $doc, $lines($this->sku, 1), false)?->errorCode, 'not shown: here alone, as before');
    }
}
