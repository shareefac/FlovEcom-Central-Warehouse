<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Handovers;

use CW\CwException;
use CW\Handovers\HandoverInvariants;
use CW\Handovers\HandoverPdf;
use CW\Handovers\Handovers;
use CW\Reports\ReportRefresh;
use CW\Reports\ReportViews;

/**
 * CW-1259 round 1 (Codex M2-M5, the tester's F3 and F5; the lead's E4-E7, E10, E12; docs/decisions.md PH31-PH37): a take-back comes only from
 * one of our shop units (picker and posting); a cancellation is refused when its warehouse is another account's now (both kinds); taken-back
 * units of an item with a buying price and no priced delivery are worth that buying price in Stock value, every other figure unchanged;
 * H4 checks both sides and H6 every channel; the credit note prints no invoice terms; a total that does not fit is refused in words.
 */
final class TakebacksReviewR1Test extends HandoversTestCase
{
    private Handovers $takebacks;

    protected function setUp(): void
    {
        parent::setUp();
        $this->takebacks = Handovers::takebacks(self::$db, $this->docs);
    }

    /** @param list<array<string, mixed>> $lines @param array<string, mixed> $header */
    private function takenBack(\CW\Caller $who, int $cp, array $lines, array $header = []): \CW\Documents\Document
    {
        $d = $this->takebacks->createDraft($who, $header + ['counterparty' => $cp]);
        $d = $this->takebacks->saveLines($who, $d->id, $d->version, $lines);
        return $this->takebacks->post($who, $d->id, $d->version);
    }

    /** E4 (Codex M2): only our shop units (counterparty kind `unit`) are offered and accepted, also when the kind changes after the draft. */
    public function testATakeBackComesOnlyFromOneOfOurShopUnits(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $unit = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $trade = $this->customer('Trade Buyer Ltd', 'trade', ['vat_code' => 'S']);
        $sister = $this->customer('Electrofag Ltd', 'sister', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        foreach ([$trade, $sister] as $cp) {
            $e = self::refusedWith('not_a_shop', fn () => $this->takebacks->createDraft($desk, ['counterparty' => $cp]));
            self::assertSame([422, 'counterparty'], [$e->httpStatus, $e->detail['field']]);
        }
        self::assertSame([$unit], array_column($this->takebacks->formChoices()['customers'], 'id'), 'the picker offers the shop units only');
        self::assertCount(3, $this->handovers->formChoices()['customers'], 'a hand-over goes to any customer, as before');
        $d = $this->takebacks->createDraft($desk, ['counterparty' => $unit]);
        self::refusedWith('not_a_shop', fn () => $this->takebacks->saveHeader($desk, $d->id, $d->version, ['counterparty' => $trade]));
        $d = $this->takebacks->saveLines($desk, $d->id, $d->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        // The customer is made a trade customer after the draft: making it final refuses (read under the posting's lock), nothing moves.
        $c = $this->customers->get($unit);
        $this->customers->save($desk, $unit, (int) $c['version'], ['kind' => 'trade', 'name' => 'Unit 6', 'vat_code' => 'S', 'address' => (string) $c['address']]);
        self::refusedWith('not_a_shop', fn () => $this->takebacks->post($desk, $d->id, $d->version));
        self::assertSame(['draft', 0], [$this->docs->get($d->id)->status, $this->onHand($sku)]);
        // A hand-over to a shop unit or a trade customer is unchanged.
        self::assertSame('posted', $this->postedTo($desk, $trade, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']])->status);
    }

    /**
     * E5 (Codex M3): the take-back's warehouse is emptied, made another account's, and that account's stock comes in: cancelling the old
     * take-back would take the new owner's units. Refused (its warehouse is re-read under the lock of the stock check); so is a hand-over's
     * cancellation into a warehouse that is not ours any more.
     */
    public function testACancellationIsRefusedWhenItsWarehouseIsAnotherAccountsNow(): void
    {
        $this->warehouse('SHOPW');
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 7', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $w = self::warehouseId('SHOPW');
        $tb = $this->takenBack($desk, $cp, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']], ['warehouse' => $w]);
        $out = $this->postedTo($desk, $cp, [['sku_id' => $sku, 'qty' => 5, 'unit_cost' => '1.00']], ['warehouse' => $w]);
        self::assertSame(0, $this->onHand($sku, 'SHOPW'));
        self::$db->exec("UPDATE warehouse SET stock_owner = 'other', owner_entity = 'VPG Two Ltd' WHERE id = ?", [$w]); // empty: Warehouses::setOwner allows it
        $this->book('adjustment', $sku, 5, 'SHOPW'); // the new owner's stock
        $e = self::refusedWith('not_own_stock', fn () => $this->takebacks->reverse($desk, $tb->id, 'entered_in_error', null));
        self::assertSame(422, $e->httpStatus);
        self::refusedWith('not_own_stock', fn () => $this->docs->reverse($desk, $tb->id, 'entered_in_error', null));
        self::refusedWith('not_own_stock', fn () => $this->handovers->reverse($desk, $out->id, 'entered_in_error', null));
        self::assertSame([5, 'posted', 'posted'], [$this->onHand($sku, 'SHOPW'), $this->docs->get($tb->id)->status, $this->docs->get($out->id)->status], 'nothing moved');
        self::$db->exec("UPDATE warehouse SET stock_owner = 'own', owner_entity = NULL WHERE id = ?", [$w]);
        $this->book('adjustment', $sku, -5, 'SHOPW');
    }

    /**
     * E6 (Codex M4): Stock value reads each item's average of what came in with a price (report_item). Taken-back units of an item with a
     * buying price (item_cost) and no priced delivery before them are counted in at that buying price; an item with priced deliveries keeps
     * its figures (the taken-back units are on hand at its average already); an item with no buying price stays without a cost.
     */
    public function testTakenBackUnitsWithoutAPricedDeliveryAreWorthTheBuyingPrice(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $a = $this->item('legacy', 0, 'A delivered only');
        $b = $this->item('legacy', 0, 'B delivered then taken back');
        $c = $this->item('legacy', 0, 'C taken back with a buying price');
        $d = $this->item('legacy', 0, 'D taken back without a buying price');
        $this->book('goods_in', $a, 10, 'MAIN', null, '2.000000');
        $this->book('goods_in', $b, 10, 'MAIN', null, '3.000000');
        foreach ([$b => 25000, $c => 20000] as $sku => $e4) {
            self::$db->exec("INSERT INTO item_cost (sku_id, unit_cost_e4, start_source, started_at, updated_at) VALUES (?, ?, 'none', '2026-11-16', '2026-11-16')", [$sku, $e4]);
        }
        $rr = new ReportRefresh(self::$db);
        $rr->run(true);
        $before = self::$db->all('SELECT sku_id, in_units, in_value FROM report_item WHERE sku_id IN (?, ?) ORDER BY sku_id', [$a, $b]);
        $this->takenBack($desk, $cp, [['sku_id' => $b, 'qty' => 5, 'unit_cost' => '1.00'], ['sku_id' => $c, 'qty' => 10, 'unit_cost' => '1.50'],
            ['sku_id' => $d, 'qty' => 4, 'unit_cost' => '1.00']]);
        $rr->run(true);
        self::assertSame($before, self::$db->all('SELECT sku_id, in_units, in_value FROM report_item WHERE sku_id IN (?, ?) ORDER BY sku_id', [$a, $b]),
            'A and B (priced deliveries) keep their averages to the last digit');
        $r = array_column(self::$db->all('SELECT sku_id, in_units, in_value FROM report_item WHERE sku_id IN (?, ?)', [$c, $d]), null, 'sku_id');
        self::assertSame(['10', '20.000000'], [(string) $r[$c]['in_units'], (string) $r[$c]['in_value']], 'C: 10 at its buying price £2.00, not the £1.50 typed');
        self::assertSame(['0', '0.000000'], [(string) $r[$d]['in_units'], (string) $r[$d]['in_value']], 'D: no buying price, no cost');
        $rows = array_column((new ReportViews(self::$db))->valueByProduct('', false, 1, null)['rows'], null, 'sku_id');
        $m = static fn (mixed $v): string => \CW\Handovers\HandoverMath::money((string) $v);
        self::assertSame(['20.00', '2.000000', '20.00', '45.00', '0.00'], [$m($rows[$a]['value']), (string) $rows[$c]['avg_cost'], $m($rows[$c]['value']),
            $m($rows[$b]['value']), $m($rows[$d]['value'])], 'A 10 x £2; C 10 x £2; B 15 on hand x its £3 average; D no cost');
        self::assertSame([$d], array_map(static fn (array $x): int => (int) $x['sku_id'], (new ReportViews(self::$db))->valueByProduct('', true, 1, null)['rows']),
            'only D waits for a cost');
    }

    /** E7 (Codex M5): H4 finds a ledger row of an item the record has no line for; H6 finds a buy-back row with a channel. */
    public function testTheChecksSeeBothSidesAndEveryChannel(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $x = $this->item('legacy', 0);
        $z = $this->item('legacy', 0);
        $one = $this->takenBack($desk, $cp, [['sku_id' => $x, 'qty' => 2, 'unit_cost' => '1.00']]);
        $two = $this->takenBack($desk, $cp, [['sku_id' => $z, 'qty' => 4, 'unit_cost' => '1.00']]);
        self::assertSame([], HandoverInvariants::check(self::$db));
        // Take-back one gets take-back two's row of item Z: one's own line for X is still right.
        self::$db->exec('UPDATE stock_ledger SET document_id = ? WHERE document_id = ?', [$one->id, $two->id]);
        $found = implode(' | ', HandoverInvariants::check(self::$db));
        self::assertStringContainsString("take-back {$one->number}: item {$z} booked 4, it has no line of it", $found);
        self::$db->exec('UPDATE stock_ledger SET document_id = ? WHERE sku_id = ? AND movement_type = ?', [$two->id, $z, 'trade_buyback']);
        // The same for a hand-over (both kinds share the check).
        $h1 = $this->postedTo($desk, $cp, [['sku_id' => $x, 'qty' => 1, 'unit_cost' => '1.00']]);
        $h2 = $this->postedTo($desk, $cp, [['sku_id' => $z, 'qty' => 1, 'unit_cost' => '1.00']]);
        self::$db->exec('UPDATE stock_ledger SET document_id = ? WHERE document_id = ?', [$h1->id, $h2->id]);
        self::assertStringContainsString("hand-over {$h1->number}: item {$z} booked -1, it has no line of it", implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec('UPDATE stock_ledger SET document_id = ? WHERE sku_id = ? AND movement_type = ?', [$h2->id, $z, 'trade_sale']);
        self::assertSame([], HandoverInvariants::check(self::$db));
        // A buy-back row with a channel (no website can send it; a forged or mis-booked row) is found whatever the channel.
        $site = $this->site('tbsite');
        $row = (int) self::$db->value("SELECT id FROM stock_ledger WHERE document_id = ? AND movement_type = 'trade_sale' LIMIT 1", [$h1->id]);
        self::$db->exec("UPDATE stock_ledger SET movement_type = 'trade_buyback', channel_id = ? WHERE id = ?", [$site->channelId, $row]);
        self::assertStringContainsString("ledger row {$row} ({$h1->number}) books a buy-back outside a take-back", implode(' | ', HandoverInvariants::check(self::$db)));
        self::$db->exec("UPDATE stock_ledger SET movement_type = 'trade_sale', channel_id = NULL WHERE id = ?", [$row]);
        self::assertSame([], HandoverInvariants::check(self::$db));
    }

    /** E10 (the tester's F3): the invoice terms ask the customer to pay; a credit note never prints them. The hand-over's invoice still does. */
    public function testTheCreditNotePrintsNoInvoiceTerms(): void
    {
        $this->company(true, 'S');
        $this->setting('handovers.invoice_terms', json_encode('Payment due within 14 days of the invoice date.'));
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 5);
        $tb = $this->takenBack($desk, $cp, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        self::assertSame('', $this->takebacks->invoice($tb->id, $this->settings())['terms']);
        self::assertStringNotContainsString('Payment due', HandoverPdf::build($this->takebacks->invoice($tb->id, $this->settings())));
        $h = $this->postedTo($desk, $cp, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '1.00']]);
        self::assertSame('Payment due within 14 days of the invoice date.', $this->handovers->invoice($h->id, $this->settings())['terms']);
    }

    /** E12 (the tester's F5): a total that does not fit a record (DECIMAL(14,2): up to £999,999,999,999.99) is refused in words, both kinds. */
    public function testATotalTooBigForARecordIsRefusedInWords(): void
    {
        $desk = $this->staffUser('purchasing_desk');
        $cp = $this->customer('Unit 6', 'unit', ['vat_code' => 'S']);
        $sku = $this->item('legacy', 0);
        $huge = [['sku_id' => $sku, 'qty' => 20_000, 'unit_cost' => '99999999.999999']];
        $t = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $t = $this->takebacks->saveLines($desk, $t->id, $t->version, $huge);
        $e = self::refusedWith('total_too_big', fn () => $this->takebacks->post($desk, $t->id, $t->version));
        self::assertSame(422, $e->httpStatus);
        $h = $this->draftTo($desk, $cp, $huge);
        self::refusedWith('total_too_big', fn () => $this->handovers->post($desk, $h->id, $h->version));
        self::assertSame(['draft', 'draft', 0, []], [$this->docs->get($t->id)->status, $this->docs->get($h->id)->status, $this->onHand($sku), $this->entries($cp)]);
        // A total that fits is made final: 9,999 x £83,333,333.33 = £833,249,999,966.67, + 20% VAT £166,649,999,993.33 = £999,899,999,960.00.
        $max = $this->takebacks->createDraft($desk, ['counterparty' => $cp]);
        $max = $this->takebacks->saveLines($desk, $max->id, $max->version, [['sku_id' => $sku, 'qty' => 9_999, 'unit_cost' => '83333333.33']]);
        self::assertSame('posted', $this->takebacks->post($desk, $max->id, $max->version)->status);
        self::assertSame('999899999960.00', (string) self::$db->value('SELECT gross_amount FROM handover WHERE document_id = ?', [$max->id]));
    }
}
