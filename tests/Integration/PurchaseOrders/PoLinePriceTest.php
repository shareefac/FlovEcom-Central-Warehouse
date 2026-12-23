<?php

declare(strict_types=1);

namespace CW\Tests\Integration\PurchaseOrders;

use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Integration\Suppliers\SupplierPriceFixtures;

/**
 * CW-1301 (docs/decisions.md SP3): the price of a line ADDED to a purchase order without one is the supplier's price in force, for the line's own
 * pack, also for a product not set up with the supplier. A typed price stands, 0 included; with nothing known the line has £0. A delivery, a supplier
 * invoice and a return keep the price on file as their first price: a wrong price never becomes a stock cost by itself.
 */
final class PoLinePriceTest extends ArrivalsTestCase
{
    use SupplierPriceFixtures;

    /** @return list<string> the order's prices a pack, by line */
    private function linePrices(int $id): array
    {
        return array_map('strval', self::$db->column('SELECT pack_price FROM po_line WHERE document_id = ? ORDER BY line_no', [$id]));
    }

    public function testANewLineTakesThePriceInForceForItsPack(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Order Prices Ltd');
        $sid = (int) $s['id'];
        $case = self::makeSku('Order case item');
        $loose = self::makeSku('Order loose item');
        $file = self::makeSku('Order item priced on file');
        $new = self::makeSku('Order item never bought');
        $siCase = $this->supply($buyer, $sid, $case, 5, '12.0000');
        $siFile = $this->supply($buyer, $sid, $file, 1, '3.3000');
        $siNew = $this->supply($buyer, $sid, $new, 1);
        $g = $this->came($desk, $sid, [self::row($case, '2.3333'), self::row($loose, '1.1500')], 2);
        $d = $this->draftPo($buyer, $sid, [
            ['supplier_item_id' => (int) $siCase['id'], 'packs' => 1],
            ['sku_id' => $loose, 'packs' => 1],
            ['sku_id' => $loose, 'packs' => 1, 'units_per_pack' => 12],
            ['supplier_item_id' => (int) $siFile['id'], 'packs' => 1, 'pack_price' => ''],
            ['supplier_item_id' => (int) $siNew['id'], 'packs' => 1],
            ['sku_id' => $case, 'packs' => 1, 'units_per_pack' => 5, 'pack_price' => '11.5'],
            ['sku_id' => $case, 'packs' => 1, 'units_per_pack' => 1, 'pack_price' => '0'],
        ]);
        self::assertSame(['11.6665', '1.1500', '13.8000', '3.3000', '0.0000', '11.5000', '0.0000'], $this->linePrices($d->id),
            'by the piece x 5; not set up with the supplier: 1 and 12 pieces; on file; nothing known; typed; typed as 0');
        // "Choose" and the scan box, then the page's own add: the same first price.
        $e = $this->draftPo($buyer, $sid, []);
        $r = $this->pos->addSupplierItem($buyer, $e->id, $e->version, (int) $siCase['id']);
        $r = $this->pos->addLine($buyer, $e->id, $r['document']->version, sprintf('CW-%06d', $loose));
        self::assertSame('added', $r['status']);
        $r = $this->pos->addLineLive($buyer, $e->id, ['sku_id' => $loose, 'units_per_pack' => 6], 1, null, str_repeat('c', 16));
        self::assertSame(['11.6665', '1.1500', '6.9000'], $this->linePrices($e->id));
        // Reading them wrote nothing on file.
        self::assertSame(['12.0000', '3.3000', null], self::$db->column('SELECT last_pack_price FROM supplier_item WHERE supplier_id = ? ORDER BY id', [$sid]));
        self::assertSame('GRN', self::$db->value('SELECT doc_type FROM document WHERE id = ?', [$g->id]));
    }

    public function testALinesFileWithoutAPriceTakesItToo(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('File Prices Ltd');
        $sid = (int) $s['id'];
        $a = self::makeSku('File item a');
        $b = self::makeSku('File item b');
        $this->supply($buyer, $sid, $a, 5, '12.0000');
        $this->came($desk, $sid, [self::row($a, '2.0000'), self::row($b, '0.7500')], 2);
        $d = $this->draftPo($buyer, $sid, []);
        $path = $this->file(sprintf("cw_code,packs,units_per_pack,pack_price\nCW-%06d,2,5,\nCW-%06d,3,,\nCW-%06d,1,10,7.77\n", $a, $b, $b), 'order.csv');
        $r = $this->pos->importLines($buyer, $d->id, $this->docs->get($d->id)->version, $path, 'order.csv', 'append');
        self::assertSame([3, []], [$r['lines'], $r['errors']]);
        self::assertSame(['10.0000', '0.7500', '7.7700'], $this->linePrices($d->id));
    }

    /** SP3: what becomes a stock cost keeps its own first price (the price on file), whatever was delivered since. */
    public function testADeliveryAnInvoiceAndAReturnKeepThePriceOnFile(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Costs Stay Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Cost stays item');
        $si = $this->supply($buyer, $sid, $sku, 1, '2.0000');
        $this->came($desk, $sid, [self::row($sku, '2.5000', 5)], 2);
        self::assertSame('2.5000', $this->linePrices($this->draftPo($buyer, $sid, [['supplier_item_id' => (int) $si['id'], 'packs' => 1]])->id)[0]);
        $g = $this->receipt($desk, $sid, [['sku_id' => $sku, 'packs' => 1, 'units_per_pack' => 1]]);
        self::assertSame('2.0000', (string) self::$db->value('SELECT pack_price FROM grn_line WHERE document_id = ?', [$g->id]));
        $found = $this->pos->resolve($sid, sprintf('CW-%06d', $sku));
        self::assertSame('2.0000', (string) $found['supplier_item']['last_pack_price'], 'what the finder gives the other papers');
    }
}
