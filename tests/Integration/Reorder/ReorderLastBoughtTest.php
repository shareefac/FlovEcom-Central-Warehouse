<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Caller;
use CW\Reorder\LastBought;
use CW\Reorder\OnTheWay;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Suppliers\SupplierPrices;
use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Integration\Suppliers\SupplierPriceFixtures;

/**
 * CW-1303 on what the records say about buying a product (docs/decisions.md RF3, RF4): who it was last bought from (the newest standing delivery), when
 * and at what price, stored with the line; and what is on its way on a supplier's invoice, read when it is shown, never counted in the amount.
 */
final class ReorderLastBoughtTest extends ArrivalsTestCase
{
    use ReorderFixtures;
    use SupplierPriceFixtures;

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    /** The receiving tests' own setting() (it also rebuilds the services), not the reorder fixtures'. */
    protected function setting(string $key, string $json): void
    {
        parent::setting($key, $json);
    }

    /** The line worked out now, which the stored one is after a refresh. @return array<string, mixed> */
    private function listed(int $sku): array
    {
        $now = (new ReorderList(self::$db, $this->pos))->lines(ReorderList::filters(['show' => 'all']), [$sku])[0];
        $this->refreshLines();
        self::assertEquals($now, array_diff_key((new ReorderLines(self::$db))->lines([$sku])[0], ['read_at' => 1]), 'the stored line is the line worked out now');
        $last = self::$db->value('SELECT last_supplier_id FROM reorder_line WHERE sku_id = ?', [$sku]);
        self::assertSame($now['last_bought']['supplier_id'] ?? null, $last === null ? null : (int) $last, 'its supplier beside the line');
        return $now;
    }

    /** A product on the list bought from $supplier (its main one) in packs of $upp. */
    private function wanted(Caller $buyer, int $supplier, string $name, int $upp = 1, ?string $price = '0.8000'): int
    {
        $sku = $this->brandItem($name, 'Elux');
        $this->supply($buyer, $supplier, $sku, $upp, $price, '-20 days', ['is_preferred' => '1']);
        self::$db->exec("INSERT INTO item_reorder (sku_id, min_stock, updated_actor) VALUES (?, 50, 'system:test')", [$sku]);
        return $sku;
    }

    public function testTheNewestStandingDeliveryItsSupplierItsDayAndItsPrice(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $desk = $this->staffUser('purchasing_desk');
        $sku = $this->wanted($s['buyer'], $s1, 'Elux bought about');
        self::assertNull($this->listed($sku)['last_bought'], 'nothing when no delivery is known');
        self::assertNull(self::$db->value('SELECT last_supplier_id FROM reorder_line WHERE sku_id = ?', [$sku]));

        $this->came($desk, $s1, [self::row($sku, '0.9000')], 5);
        $l = $this->listed($sku);
        self::assertSame(['supplier_id' => $s1, 'supplier' => 'Elux Wholesale', 'on' => self::day('-5 days'), 'upp' => 1, 'price' => '0.9000', 'own' => true],
            array_diff_key($l['last_bought'], ['from' => 1]));
        // Another supplier's, two days ago in packs of 10: that one, with its own pack and price; the main supplier, the amount and the cost stay the main one's.
        $g = $this->came($desk, $s2, [self::row($sku, '9.5000', 2, 10)], 2);
        $l = $this->listed($sku);
        self::assertSame([$s2, 'Mary Distribution', self::day('-2 days'), 10, '9.5000', true], [$l['last_bought']['supplier_id'], $l['last_bought']['supplier'], $l['last_bought']['on'],
            $l['last_bought']['upp'], $l['last_bought']['price'], $l['last_bought']['own']]);
        self::assertSame([$s1, '0.9000', 1], [$l['supplier_id'], $l['pack_price'], $l['upp']], 'which supplier gets the order does not change');
        // Its final invoice asks another price: that is the price it was bought at, and it is still that delivery's own.
        $inv = $this->billed($desk, $g, '9.2000');
        $l = $this->listed($sku);
        self::assertSame(['9.2000', true, 'invoice', $inv->number], [$l['last_bought']['price'], $l['last_bought']['own'], $l['last_bought']['from']['source'], $l['last_bought']['from']['ref']]);
        // A price typed after it is not what it was bought at.
        $this->supply($s['buyer'], $s2, $sku, 10, '8.0000', '-0 days');
        $l = $this->listed($sku);
        self::assertSame(['8.0000', false, 'typed', self::day('-2 days')], [$l['last_bought']['price'], $l['last_bought']['own'], $l['last_bought']['from']['source'], $l['last_bought']['on']]);
        // "Buy for N days" keeps it as it is.
        self::assertEquals($l['last_bought'], (new ReorderLines(self::$db))->lines([$sku], 30)[0]['last_bought']);
    }

    public function testADeliveryTakenBackOrAShopsOwnOrOneThatNeverCameIsNotTheLastOne(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $desk = $this->staffUser('purchasing_desk');
        [$back, $own, $short] = [$this->wanted($s['buyer'], $s1, 'Elux taken back'), $this->wanted($s['buyer'], $s1, 'Elux of a shop then'), $this->wanted($s['buyer'], $s1, 'Elux that came short')];
        $this->came($desk, $s1, [self::row($back, '0.9000'), self::row($own, '0.9000'), self::row($short, '0.9000')], 6);
        // The third line of the second one did not come at all (2 short of 2).
        $g = $this->came($desk, $s2, [self::row($back, '0.8500'), self::row($own, '0.8500'), self::row($short, '0.8500')], 3, [3 => ['short_units' => '2']]);
        self::assertSame([$s2, $s2, $s1], [$this->listed($back)['last_bought']['supplier_id'], $this->listed($own)['last_bought']['supplier_id'], $this->listed($short)['last_bought']['supplier_id']],
            'nothing of it came: it was not bought there');
        // It was the shop's own when the second came, and is ours again now.
        self::$db->exec("INSERT INTO item_owner (sku_id, channel_id, from_at, add_reason, added_actor, added_at, to_at, remove_reason, removed_actor) VALUES "
            . "(?, ?, DATE_SUB(NOW(6), INTERVAL 5 DAY), 'the shop own', 'system:test', NOW(6), DATE_SUB(NOW(6), INTERVAL 1 DAY), 'ours again', 'system:test')", [$own, $s['vpg']]);
        self::assertSame($s1, $this->listed($own)['last_bought']['supplier_id'], 'the shop\'s own purchase is not ours');
        $this->docs->reverse($desk, $g->id, 'entered_in_error', null);
        self::assertSame([$s1, self::day('-6 days')], [$this->listed($back)['last_bought']['supplier_id'], $this->listed($back)['last_bought']['on']], 'the one before it stands');
    }

    /** The look-up by itself (the panel of an order uses it for products without a line): one read however many products, the same answer. */
    public function testTheLookUpAloneAndThePriceOfThatSupplier(): void
    {
        $s = $this->listScenario();
        $s2 = (int) $s['s2']['id'];
        $desk = $this->staffUser('purchasing_desk');
        $off = $this->brandItem('Elux not on the list', 'Elux');
        $g1 = $this->came($desk, $s2, [self::row($off, '4.0000', 1, 6), self::row($s['c'], '0.9000')], 9, [], '10:00');
        $g2 = $this->came($desk, $s2, [self::row($off, '4.2000', 1, 6)], 9, [], '15:00');
        $look = new LastBought(self::$db);
        $of = $look->of([$off, $s['c'], $s['d']]);
        ksort($of);
        self::assertSame([$s['c'] => [$s2, $g1->id, 1, self::day('-9 days')], $off => [$s2, $g2->id, 6, self::day('-9 days')]],
            array_map(static fn (array $r): array => [$r['supplier_id'], $r['document_id'], $r['units_per_pack'], $r['on']], $of), 'the later of one day; no key without a delivery');
        $p = $look->priced([$off, $s['d']], new SupplierPrices(self::$db));
        self::assertSame(['4.2000', true, $s2], [$p[$off]['price'], $p[$off]['own'], $p[$off]['supplier_id']]);
        self::assertArrayNotHasKey($s['d'], $p);
        self::assertSame([], $look->of([]));
        // One supplier's own newest delivery (RF10), whoever brought the product since; one taken back is not one.
        $s1 = (int) $s['s1']['id'];
        $g3 = $this->came($desk, $s1, [self::row($off, '4.4000', 1, 12)], 2);
        self::assertSame([[$off => 12], [$off => 6, $s['c'] => 1], $s1], [$look->packsFrom($s1, [$off, $s['c'], $s['d']]), self::byKey($look->packsFrom($s2, [$off, $s['c'], $s['d'], $off])),
            $look->of([$off])[$off]['supplier_id']]);
        $this->docs->reverse($desk, $g3->id, 'entered_in_error', null);
        self::assertSame([[], [], []], [$look->packsFrom($s1, [$off]), $look->packsFrom(999_999, [$off]), $look->packsFrom($s2, [])]);
    }

    /** @param array<int, int> $a @return array<int, int> */
    private static function byKey(array $a): array
    {
        krsort($a);
        return $a;
    }

    public function testTheListOfThoseLastBoughtFromAnotherSupplier(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $desk = $this->staffUser('purchasing_desk');
        $this->came($desk, $s2, [self::row($s['b'], '0.7000'), self::row($s['d'], '0.7000')], 3);
        $this->came($desk, $s1, [self::row($s['a'], '1.9000')], 3);
        $this->refreshLines();
        $ids = fn (array $f): array => (new ReorderLines(self::$db))->ids($f + ReorderList::filters([]));
        self::assertSame([[$s['c']], [$s['b'], $s['d']], [$s['c'], $s['b'], $s['d']]], [$ids(['supplier' => $s2]), $ids(['supplier' => $s2, 'from' => 'last']), $ids(['supplier' => $s2, 'from' => 'any'])],
            'its main products (as before); those bought there last though another is their main one, or none; both');
        self::assertSame([$s['b'], $s['d']], $ids(['supplier' => $s2, 'from' => 'last', 'buy_for' => 14]), 'bought for some days too');
    }

    // ---- on its way -------------------------------------------------------------------------------------------------------------------

    public function testWhatAnInvoiceSaysIsOnItsWay(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $sup] = $this->people('On its way Ltd');
        $x = $this->invoiceOfOrder($desk, $buyer, (int) $sup['id'], 10, 5);
        $this->arrivals->setPrefs($buyer, (int) $sup['id'], false, 'count'); // the websites do not sell this supplier's goods before they come
        $look = new OnTheWay(self::$db);
        self::assertSame([], $look->of([$x['sku']]), 'a draft invoice says nothing');
        $p = $this->invoices->submit($desk, $x['doc']->id, $x['doc']->version);
        $want = [$x['sku'] => ['units' => 50, 'invoices' => [['id' => $p->id, 'number' => $p->number, 'on' => self::day('-1 day'), 'units' => 50]]]];
        self::assertSame($want, $look->of([$x['sku']]), 'not only what the websites sell before it comes');
        self::assertSame(0, $this->incoming($x['sku']));
        // It never changes the list: the order already counts it.
        self::$db->exec("INSERT INTO item_reorder (sku_id, min_stock, updated_actor) VALUES (?, 200, 'system:test')", [$x['sku']]);
        $l = (new ReorderList(self::$db, $this->pos))->lines(ReorderList::filters([]), [$x['sku']])[0];
        self::assertSame([50, 150], [$l['on_order'], $l['need']]);
        // Received, taken back, received: gone, there again, gone.
        $g = $this->arrivals->receive($desk, $p->id);
        $this->invoice($desk, $g->id);
        $this->bench($this->staffUser('goods_in'), $g->id);
        $g = $this->post($desk, $g->id);
        self::assertSame([], $look->of([$x['sku']]));
        $this->docs->reverse($desk, $g->id, 'entered_in_error', null);
        self::assertSame(50, $look->of([$x['sku']])[$x['sku']]['units']);
        // The invoice cancelled: nothing is on its way.
        $this->invoices->reverse($desk, $p->id, 'entered_in_error', null);
        self::assertSame([], $look->of([$x['sku'], 999_999]));
        self::assertSame([], $look->of([]));
    }

    public function testAShopsOwnBillIsNotOurs(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $sup] = $this->people('Their own Ltd');
        $x = $this->invoiceOfOrder($desk, $buyer, (int) $sup['id'], 3);
        $p = $this->invoices->submit($desk, $x['doc']->id, $x['doc']->version);
        $shop = $this->channelOf('vapeandgo');
        self::$db->exec('UPDATE supplier_invoice SET item_owner = ? WHERE document_id = ?', [$shop, $p->id]);
        try {
            self::assertSame([], (new OnTheWay(self::$db))->of([$x['sku']]));
        } finally {
            self::$db->exec('UPDATE supplier_invoice SET item_owner = NULL WHERE document_id = ?', [$p->id]);
        }
    }
}
