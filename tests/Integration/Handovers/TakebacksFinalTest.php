<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Handovers;

use CW\Documents\Documents;
use CW\Handovers\Handovers;
use CW\Ui\Words;

/**
 * CW-1259 final review (Codex astra Low, Fable 2/3/6; the lead's X3-X6; docs/decisions.md PH38): each kind's service reads only its own
 * records' lines; a take-back's posting re-reads its warehouse under a lock (a warehouse given to another account between the checks and the
 * booking refuses it); a line with no buying price and no cost hint says later sales of those units show no cost; the hand-over's
 * not-own-stock words cover a refused cancellation too.
 */
final class TakebacksFinalTest extends HandoversTestCase
{
    private Handovers $takebacks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->takebacks = Handovers::takebacks(self::$db, $this->docs);
    }

    /** X3: the hand-overs' service never reads a take-back's lines (prices included), nor the other way round. */
    public function testEachKindReadsOnlyItsOwnLines(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 5);
        $tb = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $tb = $this->takebacks->saveLines($desk, $tb->id, $tb->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '7.00']]);
        $h = $this->draftTo($desk, $cp, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '3.00']]);
        self::assertSame(404, self::refusedWith('not_handover', fn () => $this->handovers->lines($tb->id))->httpStatus);
        self::refusedWith('not_handover', fn () => $this->takebacks->lines($h->id));
        self::assertSame('7.000000', $this->takebacks->lines($tb->id)[0]['unit_cost']);
        self::assertSame('3.000000', $this->handovers->lines($h->id)[0]['unit_cost']);
    }

    /**
     * X4 (Fable 2): the warehouse is given to another account after validate() read it and before the posting books the stock (another session,
     * between the customer's lock and the booking): the posting's own locked read refuses it; nothing is booked or owed.
     */
    public function testThePostingReReadsItsWarehouseUnderALock(): void
    {
        $this->warehouse('SHOPP');
        $w = self::warehouseId('SHOPP');
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 7', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp, 'warehouse' => $w]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']]);
        $conn = \CW\Tests\Support\TestDb::connect();
        $conn->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [\CW\Tests\Support\HookedStatement::class, []]);
        $svc = Handovers::takebacks($conn, new Documents($conn, \CW\Documents\DocumentHandlers::all($conn)));
        \CW\Tests\Support\HookedStatement::$before = ['SELECT * FROM counterparty WHERE id = ? FOR SHARE' => static function () use ($w): void {
            self::$db->exec("UPDATE warehouse SET stock_owner = 'other', owner_entity = 'VPG Two Ltd' WHERE id = ?", [$w]); // empty: setOwner allows it
        }];
        try {
            $e = self::refusedWith('not_own_stock', fn () => $svc->post($desk, $d->id, $d->version));
        } finally {
            \CW\Tests\Support\HookedStatement::$before = [];
        }
        self::assertSame(422, $e->httpStatus);
        self::assertSame(['draft', 0, []], [$this->docs->get($d->id)->status, $this->onHand($sku, 'SHOPP'), $this->entries($cp)]);
        self::$db->exec("UPDATE warehouse SET stock_owner = 'own', owner_entity = NULL WHERE id = ?", [$w]);
    }

    /** X6 (Fable 3): no buying price and no cost hint: the line says later sales of those units show no cost; a buying price or a hint: it does not. */
    public function testALineWithNoCostKnownSaysSo(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $none = $this->item('legacy', 0);
        $priced = $this->item('legacy', 0);
        $hinted = $this->item('legacy', 0);
        self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, 20000, 'none', '2026-11-16', '2026-11-16')", [$priced]);
        $this->posted('in', $this->staffUser('stock_controller'), ['reason_code' => 'found'], [['sku_id' => $hinted, 'qty' => 2, 'unit_cost' => '1.50']]);
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $none, 'qty' => 1, 'unit_cost' => '4.00'],
            ['sku_id' => $priced, 'qty' => 1, 'unit_cost' => '4.00'], ['sku_id' => $hinted, 'qty' => 1, 'unit_cost' => '4.00']]);
        self::assertSame([true, false, false], array_column($this->takebacks->lines($d->id), 'no_cost'));
        $h = $this->draftTo($desk, $cp, [['sku_id' => $none, 'qty' => 1, 'unit_cost' => '4.00']]);
        self::assertSame([false], array_column($this->handovers->lines($h->id), 'no_cost'), 'a hand-over line never says it');
    }

    /** X5 (Fable 6): the not-own-stock words of a hand-over say a cancellation can be refused too. */
    public function testTheNotOwnStockWordsCoverACancellation(): void
    {
        self::assertStringContainsString('Nothing was saved or cancelled.', Words::HANDOVER_ERROR['not_own_stock']);
        self::assertStringContainsString('Nothing was saved or cancelled.', Words::TAKEBACK_ERROR['not_own_stock']);
    }
}
