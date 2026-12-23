<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Suppliers;

use CW\Suppliers\SupplierPrices;
use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Support\HookStatement;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1301 (docs/decisions.md SP1-SP6): the supplier's price in force read from real records: what is on file, the final supplier invoices, the
 * final deliveries no invoice bills yet, the last order. Reading it writes nothing: every table it reads is byte for byte the same afterwards.
 */
final class SupplierPricesTest extends ArrivalsTestCase
{
    use SupplierPriceFixtures;

    /** Read (and never written) by the prices; the buying prices' own tables with them. */
    private const TABLES = ['supplier_item', 'supplier_item_price', 'item_cost', 'item_cost_event', 'item_cost_document', 'receipt_cost_fix', 'document', 'document_line',
        'grn_line', 'goods_receipt', 'sinv_line', 'supplier_invoice', 'goods_receipt_invoice', 'item_owner', 'audit_log'];

    private function prices(): SupplierPrices
    {
        return new SupplierPrices(self::$db);
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} price, where from, its day, its number: of a supplier's product for a pack */
    private function price(int $supplier, int $sku, int $upp = 1): array
    {
        $r = $this->prices()->one($supplier, $sku, $upp);
        return [$r['pack_price'] ?? null, $r['source'] ?? null, $r['on'] ?? null, $r['ref'] ?? null];
    }

    /** @return array<string, string> */
    private static function sums(): array
    {
        $out = [];
        foreach (self::$db->all('CHECKSUM TABLE ' . implode(', ', self::TABLES)) as $r) {
            $out[(string) $r['Table']] = (string) $r['Checksum'];
        }
        return $out;
    }

    public function testANewerDeliverySetsThePriceAndANewerTypedOneWinsAgain(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Newest Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Newest price item');
        $si = $this->supply($buyer, $sid, $sku, 1, '2.0000', '-20 days');
        self::assertSame(['2.0000', 'typed', self::day('-20 days'), null], $this->price($sid, $sku));
        $g = $this->came($desk, $sid, [self::row($sku, '2.1000')], 5);
        self::assertSame(['2.1000', 'delivery', self::day('-5 days'), $g->number], $this->price($sid, $sku));
        self::assertSame($g->id, $this->prices()->one($sid, $sku, 1)['document_id'] ?? null);
        // Typed on the same day: the typed one. A later delivery: the delivery's again.
        $this->items->recordPrice($buyer, (int) $si['id'], '1.9000', self::day('-5 days'), null);
        self::assertSame(['1.9000', 'typed'], array_slice($this->price($sid, $sku), 0, 2));
        $this->came($desk, $sid, [self::row($sku, '2.2000')], 4);
        self::assertSame(['2.2000', 'delivery'], array_slice($this->price($sid, $sku), 0, 2));
        // Two deliveries of one day: the later one.
        $this->came($desk, $sid, [self::row($sku, '2.4000')], 3, [], '15:00');
        $this->came($desk, $sid, [self::row($sku, '2.3000')], 3, [], '09:00');
        self::assertSame('2.4000', $this->price($sid, $sku)[0]);
        // Another supplier's delivery is not this supplier's price.
        $other = $this->activeSupplier($buyer, ['name' => 'Somebody Else Ltd']);
        $this->came($desk, (int) $other['id'], [self::row($sku, '9.9900')], 1);
        self::assertSame(['2.4000', '9.9900'], [$this->price($sid, $sku)[0], $this->price((int) $other['id'], $sku)[0]], 'one each, also for a supplier without a supplier item');
        // The delivery cancelled (reversed): as before it.
        $last = $this->came($desk, $sid, [self::row($sku, '3.0000')], 1);
        self::assertSame('3.0000', $this->price($sid, $sku)[0]);
        $this->docs->reverse($desk, $last->id, 'entered_in_error', null);
        self::assertSame('2.4000', $this->price($sid, $sku)[0]);
    }

    public function testABilledDeliveryGivesTheInvoicesPriceOnTheInvoicesDay(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Billed Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Billed item');
        $this->supply($buyer, $sid, $sku, 1, '2.0000', '-25 days');
        $g = $this->came($desk, $sid, [self::row($sku, '2.1000')], 2);
        $p = $this->billed($desk, $g, '2.3000', '-6 days');
        self::assertSame(['2.3000', 'invoice', self::day('-6 days'), $p->number], $this->price($sid, $sku), 'the paper\'s price on the paper\'s day, not the delivery\'s');
        // An older paper that comes in later does not beat a newer one.
        $older = $this->billed($desk, $this->came($desk, $sid, [self::row($sku, '1.5000')]), '1.5000', '-12 days');
        self::assertSame('posted', $older->status);
        self::assertSame(['2.3000', $p->number], [$this->price($sid, $sku)[0], $this->price($sid, $sku)[3]]);
        // A carriage charge on an invoice is in no price.
        $g3 = $this->came($desk, $sid, [self::row($sku, '2.5000', 10)], 1);
        $d = $this->invoices->createFromReceipt($desk, $g3->id)['document'];
        $d = $this->invoices->addCharge($desk, $d->id, $d->version, 'freight', '50.00', 'Carriage');
        $d = $this->postWithTotals($desk, $d, null, '0.00', ['invoice_date' => self::day('-1 day')]);
        self::assertSame(['2.5000', 'invoice', self::day('-1 day'), $d->number], $this->price($sid, $sku));
        // Its credit note says another price: never one of ours.
        $cn = $this->invoices->createDraft($desk, 'credit_note', $sid, ['invoice_number' => 'CN-1', 'invoice_date' => self::day('-1 day'), 'credits_id' => $d->id]);
        $cn = $this->invoices->addCredit($desk, $cn->id, $cn->version, 1, 2, '0.7000');
        self::assertSame('posted', $this->postWithTotals($desk, $cn)->status);
        self::assertSame('2.5000', $this->price($sid, $sku)[0]);
    }

    public function testACancelledInvoiceLeavesTheDeliverysOwnPrice(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Cancelled Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Cancelled invoice item');
        $g = $this->came($desk, $sid, [self::row($sku, '2.1000')], 2);
        $p = $this->billed($desk, $g, '4.4000');
        self::assertSame('4.4000', $this->price($sid, $sku)[0]);
        $this->invoices->reverse($desk, $p->id, 'entered_in_error', null);
        self::assertSame(['2.1000', 'delivery', self::day('-2 days'), $g->number], $this->price($sid, $sku));
        // Goods sent back do not change it either.
        $dn = $this->returns->createDraft($desk, $sid, ['reason_code' => 'faulty']);
        $dn = $this->returns->saveLines($desk, $dn->id, $dn->version, [['sku_id' => $sku, 'qty' => 1, 'unit_cost' => '0.90', 'warehouse_id' => self::warehouseId('MAIN'),
            'grn_document_id' => $g->id, 'grn_line_no' => 1]]);
        self::assertSame('posted', $this->returns->post($desk, $dn->id, $dn->version)->status);
        self::assertSame('2.1000', $this->price($sid, $sku)[0]);
    }

    /**
     * The deliveries and the invoices are read in ONE statement, so both at one moment (docs/decisions.md SP1): an invoice made final, or taken back, while
     * the prices are read never hides both the delivery it bills and itself, so an older price is never shown as the newest. Whatever another process
     * does right after that statement, the answer is the one of its moment.
     */
    public function testAnInvoiceMadeFinalOrTakenBackDuringTheReadsNeverHidesBoth(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Between Reads Ltd');
        $sid = (int) $s['id'];
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookStatement::class, []]);
        $during = function (int $sku, callable $what) use ($rec, $sid): array {
            $seen = [];
            HookStatement::$hook = static function (string $sql) use (&$seen, $what): void {
                $kinds = array_values(array_filter(['grn_line gl', 'sinv_line sl'], static fn (string $t): bool => str_contains($sql, 'JOIN ' . $t)));
                if ($kinds !== []) {
                    $seen[] = $kinds;
                    if (count($seen) === 1) {
                        $hook = HookStatement::$hook;
                        HookStatement::$hook = null;
                        $what();
                        HookStatement::$hook = $hook;
                    }
                }
            };
            try {
                $r = (new SupplierPrices($rec))->one($sid, $sku, 1);
            } finally {
                HookStatement::$hook = null;
            }
            return [$seen, $r['pack_price'] ?? null, $r['source'] ?? null, $r['ref'] ?? null];
        };
        $both = [['grn_line gl', 'sinv_line sl']];
        // Made final right after they are read: the delivery, as it was at that moment.
        $sku = self::makeSku('Between reads made final');
        $this->supply($buyer, $sid, $sku, 1, '1.0000', '-25 days');
        $g = $this->came($desk, $sid, [self::row($sku, '2.1000')], 3);
        $bill = null;
        $got = $during($sku, function () use (&$bill, $desk, $g): void { $bill = $this->billed($desk, $g, '2.3000'); });
        self::assertSame('posted', $bill?->status);
        self::assertSame(['2.1000', 'delivery', $g->number], array_slice($got, 1), 'made final meanwhile: never the older price on file');
        self::assertSame($both, $got[0], 'one statement for both');
        self::assertSame(['2.3000', 'invoice'], array_slice($this->price($sid, $sku), 0, 2), 'the next read');
        // Taken back right after they are read: the invoice's price, as it was at that moment.
        $sku = self::makeSku('Between reads taken back');
        $this->supply($buyer, $sid, $sku, 1, '1.0000', '-25 days');
        $g = $this->came($desk, $sid, [self::row($sku, '2.1000')], 3);
        $bill = $this->billed($desk, $g, '2.3000');
        $got = $during($sku, function () use ($desk, $bill): void { $this->invoices->reverse($desk, $bill->id, 'entered_in_error', null); });
        self::assertSame(['2.3000', 'invoice', $bill->number], array_slice($got, 1), 'taken back meanwhile: never the older price on file');
        self::assertSame($both, $got[0]);
        self::assertSame(['2.1000', 'delivery'], array_slice($this->price($sid, $sku), 0, 2), 'the next read');
    }

    /** An invoice of goods on their way, then the delivery made from it: the delivery is billed by it (goods_receipt_invoice). */
    public function testADeliveryMadeFromAnInvoiceIsBilledByIt(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('On Its Way Ltd');
        $sid = (int) $s['id'];
        $x = $this->invoiceOfOrder($desk, $buyer, $sid, 10, 1, '4.0000');
        $p = $this->invoices->submit($desk, $x['doc']->id, $x['doc']->version);
        $extra = self::makeSku('Extra in the box');
        self::assertSame(['4.0000', 'typed'], array_slice($this->price($sid, $x['sku']), 0, 2), 'typed today, after the paper of yesterday');
        self::$db->exec('UPDATE supplier_item SET last_price_on = ? WHERE sku_id = ?', [self::day('-3 days'), $x['sku']]);
        self::$db->exec('UPDATE supplier_item_price SET effective_on = ? WHERE supplier_item_id = (SELECT id FROM supplier_item WHERE sku_id = ?)', [self::day('-3 days'), $x['sku']]);
        self::assertSame(['4.0000', 'invoice', self::day('-1 day'), $p->number], $this->price($sid, $x['sku']), 'before the goods come');
        $g = $this->arrivals->receive($desk, $p->id);
        $lines = $this->grns->lines($g->id);
        $lines[0]['pack_price'] = '5.5500';
        $this->grns->saveDraft($desk, $g->id, $this->docs->get($g->id)->version, [], [$lines[0], self::row($extra, '7.7000', 1)]);
        $this->ready($desk, $g->id);
        $g = $this->post($desk, $g->id);
        self::assertSame(['4.0000', 'invoice', self::day('-1 day'), $p->number], $this->price($sid, $x['sku']), 'the invoice\'s price and day, not the delivery\'s of today');
        self::assertSame(['7.7000', 'delivery', self::day('today'), $g->number], $this->price($sid, $extra), 'a product the invoice does not name is not billed by it');
    }

    public function testAShopsOwnGoodsNeverSetOurPrice(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Shop Goods Ltd');
        $sid = (int) $s['id'];
        $shop = (int) $this->site('vapebig')->channelId;
        $sku = self::makeSku('Once the shop\'s own');
        $this->supply($buyer, $sid, $sku, 1, '2.0000', '-25 days');
        $this->came($desk, $sid, [self::row($sku, '6.0000')], 5);
        $billed = $this->billed($desk, $this->came($desk, $sid, [self::row($sku, '6.5000')], 4), '6.5000', '-4 days');
        self::assertSame('6.5000', $this->price($sid, $sku)[0]);
        // The product was the shop's own when both came (the period is that of the delivery, not of today); its bill is the shop's.
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, to_at, add_reason, added_actor, added_at, remove_reason, removed_actor) VALUES (?, ?, ?, ?, 'the shop own', "
            . "'system:test', NOW(6), 'ours again', 'system:test')", [$sku, $shop, self::day('-6 days') . ' 00:00:00', self::day('-3 days') . ' 00:00:00']);
        self::$db->exec('UPDATE supplier_invoice SET item_owner = ? WHERE document_id = ?', [$shop, $billed->id]);
        try {
            self::assertSame(['2.0000', 'typed'], array_slice($this->price($sid, $sku), 0, 2));
            $this->came($desk, $sid, [self::row($sku, '2.2000')], 1);
            self::assertSame(['2.2000', 'delivery'], array_slice($this->price($sid, $sku), 0, 2), 'ours again: a delivery after the period counts');
        } finally {
            self::$db->exec('UPDATE supplier_invoice SET item_owner = NULL WHERE document_id = ?', [$billed->id]);
            self::$db->exec('DELETE FROM item_owner WHERE sku_id = ?', [$sku]);
        }
    }

    public function testACorrectedDeliveryPriceIsTheOneInForceAndItsUndoPutsTheBookedOneBack(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Corrected Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Corrected item');
        $this->supply($buyer, $sid, $sku, 5, '14.0000', '-25 days');
        $g = $this->came($desk, $sid, [self::row($sku, '2.9000', 10, 5)], 3); // the price of a piece typed for a pack of 5
        self::assertSame(['2.9000', 'delivery'], array_slice($this->price($sid, $sku, 5), 0, 2));
        $f = $this->fix($g->id, 1, $sku, 'fix', '0.580000', '2.900000');
        self::assertSame(['14.5000', 'delivery', self::day('-3 days'), $g->number], $this->price($sid, $sku, 5));
        self::assertSame('2.9000', $this->price($sid, $sku, 1)[0]);
        $u = $this->fix($g->id, 1, $sku, 'undo', '0.580000', null, $f);
        self::assertSame('2.9000', $this->price($sid, $sku, 5)[0], 'undone: as booked');
        $this->fix($g->id, 1, $sku, 'fix', '0.580000', '2.800000');
        self::assertSame('14.0000', $this->price($sid, $sku, 5)[0], 'the newest correction');
        self::assertGreaterThan($f, $u);
        // A free delivery put right gives the right price; a correction to nothing gives none.
        $free = self::makeSku('Came at nothing');
        $g2 = $this->came($desk, $sid, [self::row($free, '0.0000', 10)], 2);
        self::assertNull($this->price($sid, $free)[0], 'a 0.00 delivery is no price');
        $this->fix($g2->id, 1, $free, 'fix', '0.000000', '3.450000');
        self::assertSame('3.4500', $this->price($sid, $free)[0]);
        $this->fix($g2->id, 1, $free, 'fix', '0.000000', '0.000000');
        self::assertNull($this->price($sid, $free)[0]);
    }

    public function testACorrectedInvoicePriceCountsOnTheInvoicesLine(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Corrected Bills Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Corrected bill item');
        $g = $this->came($desk, $sid, [self::row($sku, '2.9000', 10, 5)], 3);
        $p = $this->billed($desk, $g, '2.9000', '-4 days');
        self::assertSame(['2.9000', 'invoice'], array_slice($this->price($sid, $sku, 5), 0, 2));
        $f = $this->fix($g->id, 1, $sku, 'fix_invoice', '0.580000', '2.900000', null, $p->id);
        self::assertSame(['14.5000', 'invoice', self::day('-4 days'), $p->number], $this->price($sid, $sku, 5));
        // A plain correction of the delivery is not the invoice's (the invoice wins over it, as for the buying prices).
        $f2 = $this->fix($g->id, 1, $sku, 'fix', '0.580000', '9.000000');
        self::assertSame('2.9000', $this->price($sid, $sku, 5)[0]);
        $f3 = $this->fix($g->id, 1, $sku, 'fix_invoice', '0.580000', '2.900000', null, $p->id);
        self::assertSame('14.5000', $this->price($sid, $sku, 5)[0]);
        $this->fix($g->id, 1, $sku, 'undo', '0.580000', null, $f3);
        self::assertSame('2.9000', $this->price($sid, $sku, 5)[0], 'undone: the paper\'s own price');
        self::assertLessThan($f2, $f);
    }

    public function testPacksWithoutASupplierItemAndTheLastOrder(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Packs Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Loose item');
        $this->came($desk, $sid, [self::row($sku, '2.0000')], 2);
        self::assertSame(['2.0000', '24.0000'], [$this->price($sid, $sku, 1)[0], $this->price($sid, $sku, 12)[0]], 'no supplier item: 12 x the piece price for a case of 12');
        // Only ordered so far: the last order's price, until something is known.
        $only = self::makeSku('Only ordered');
        $si = $this->supply($buyer, $sid, $only, 6);
        self::assertNull($this->price($sid, $only, 6)[0]);
        $d = $this->draftPo($buyer, $sid, [['supplier_item_id' => (int) $si['id'], 'packs' => 1, 'pack_price' => '9.0000']]);
        $this->pos->approve($buyer, $d->id, $d->version);
        self::assertSame(['9.0000', 'order'], array_slice($this->price($sid, $only, 6), 0, 2));
        $this->came($desk, $sid, [self::row($only, '8.4000', 1, 6)], 1);
        self::assertSame(['8.4000', 'delivery'], array_slice($this->price($sid, $only, 6), 0, 2));
        // Everything sent away at the door set no price.
        $refused = self::makeSku('Refused at the door');
        $this->came($desk, $sid, [self::row($refused, '5.0000', 4)], 0, [1 => ['wrong_item_units' => '4']]);
        self::assertSame(0, (int) self::$db->value('SELECT accepted_units FROM grn_line gl JOIN document_line dl USING (document_id, line_no) WHERE dl.sku_id = ?', [$refused]));
    }

    public function testManyAtOnceEqualsOneByOneInFewStatementsAndWritesNothing(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Many Ltd');
        $sid = (int) $s['id'];
        $rows = [];
        $lines = [];
        for ($i = 0; $i < 12; $i++) {
            $sku = self::makeSku("Many {$i}");
            $rows["k{$i}"] = $this->supply($buyer, $sid, $sku, 1 + $i % 3, $i % 4 === 0 ? null : '3.0000', '-10 days');
            if ($i % 2 === 0) {
                $lines[] = self::row($sku, '1.' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . '00');
            }
        }
        $g = $this->came($desk, $sid, $lines, 2);
        $this->fix($g->id, 1, (int) $rows['k0']['sku_id'], 'fix', '1.000000', '1.250000');
        $before = self::sums();
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        RecordingStatement::$sql = [];
        $all = (new SupplierPrices($rec))->of($rows);
        $n = count(RecordingStatement::$sql);
        self::assertLessThanOrEqual(3, $n, 'the prices on file, the corrections, then the deliveries with the invoices: for up to 500 products');
        self::assertSame(array_keys($rows), array_keys($all), 'the caller\'s own keys, every one');
        foreach ($rows as $k => $r) {
            self::assertSame($this->prices()->one($sid, (int) $r['sku_id'], (int) $r['units_per_pack']), $all[$k], $k);
        }
        self::assertSame(['1.2500', null, '2.0800'], [$all['k0']['pack_price'], $this->price($sid, self::makeSku('Never bought'))[0], $all['k4']['pack_price']]);
        self::assertSame([], $this->prices()->of([]));
        self::assertSame($before, array_intersect_key(self::sums(), $before), 'reading the prices writes nothing');
        // The candidates, for a line whose supplier changes: every price this supplier would have offered.
        $sku = (int) $rows['k2']['sku_id'];
        $c = $this->prices()->candidates($sid, [$sku]);
        self::assertSame([$sku], array_keys($c));
        self::assertSame(['3.0000', '3.0600'], self::sorted(SupplierPrices::offered($c[$sku], 3)));
    }

    /** @param list<string> $v @return list<string> */
    private static function sorted(array $v): array
    {
        sort($v);
        return $v;
    }
}
