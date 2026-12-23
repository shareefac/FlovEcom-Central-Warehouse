<?php

declare(strict_types=1);

namespace CW\Tests\Integration\PurchaseOrders;

use CW\Caller;
use CW\CwException;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Integration\Suppliers\SupplierPriceFixtures;
use CW\Ui\DocGrid;

/**
 * CW-1301 (docs/decisions.md SP7-SP10): the prices of a draft order, both ways it is saved (box by box: setLine; the whole form: saveDraft), and
 * its confirmation.
 *  - a price left empty stays £0.00, whatever price the supplier has by now: only a line added, or its product changed, gets a first price;
 *  - another product never keeps the old product's price; another number of items per pack takes the supplier's price for that pack only while the
 *    line still has a price CW filled in;
 *  - another supplier: a typed price goes with the line, any other becomes the new supplier's, or £0.00;
 *  - an order is not confirmed while a product has no price, unless exactly those lines were said to be free (the stamp of their content).
 */
final class PoDraftPriceTest extends ArrivalsTestCase
{
    use SupplierPriceFixtures;

    /** What a price on an order must never change by itself. */
    private const PRICES = ['supplier_item', 'supplier_item_price', 'item_cost', 'item_cost_event', 'item_cost_document', 'receipt_cost_fix'];

    /** @return list<string> the order's prices a pack, by line */
    private function linePrices(int $id): array
    {
        return array_map('strval', self::$db->column('SELECT pack_price FROM po_line WHERE document_id = ? ORDER BY line_no', [$id]));
    }

    private static function rev(int $id, int $uid): int
    {
        return (int) self::$db->value('SELECT rev FROM document_line WHERE document_id = ? AND uid = ?', [$id, $uid]);
    }

    /** One line's boxes saved by themselves. @param array<string, mixed> $fields */
    private function box(Caller $who, int $id, int $uid, array $fields): string
    {
        return $this->pos->setLine($who, $id, $uid, self::rev($id, $uid), $fields)['status'];
    }

    /** The whole form saved: the draft's lines with these fields changed (line number => fields). @param array<int, array<string, mixed>> $changes */
    private function whole(Caller $who, int $id, array $changes, array $header = []): void
    {
        $lines = $this->pos->lines($id);
        foreach ($changes as $no => $f) {
            $lines[$no - 1] = $f + $lines[$no - 1];
        }
        $this->pos->saveDraft($who, $id, $this->docs->get($id)->version, $header, $lines);
    }

    /** @return array<string, string> */
    private static function sums(): array
    {
        $out = [];
        foreach (self::$db->all('CHECKSUM TABLE ' . implode(', ', self::PRICES)) as $r) {
            $out[(string) $r['Table']] = (string) $r['Checksum'];
        }
        return $out;
    }

    private static function refusal(callable $fn): CwException
    {
        try {
            $fn();
        } catch (CwException $e) {
            return $e;
        }
        self::fail('expected a refusal');
    }

    public function testAnEmptyPriceStaysEmptyWhateverPriceTheSupplierHasByNow(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Blank Stays Ltd');
        $sid = (int) $s['id'];
        $new = self::makeSku('Blank item');
        $priced = self::makeSku('Blank priced item');
        $si = $this->supply($buyer, $sid, $new, 1);
        $siPriced = $this->supply($buyer, $sid, $priced, 1, '3.0000');
        $d = $this->draftPo($buyer, $sid, [['supplier_item_id' => (int) $si['id'], 'packs' => 2], ['supplier_item_id' => (int) $siPriced['id'], 'packs' => 1]]);
        self::assertSame(['0.0000', '3.0000'], $this->linePrices($d->id));
        // The supplier's price is known now.
        $this->came($desk, $sid, [self::row($new, '1.1500')], 1);
        $before = self::sums();
        // Box by box: the packs changed, then the empty price sent.
        self::assertSame('saved', $this->box($buyer, $d->id, 1, ['packs' => '5']));
        self::assertSame('unchanged', $this->box($buyer, $d->id, 1, ['pack_price' => '']));
        self::assertSame('unchanged', $this->box($buyer, $d->id, 1, ['pack_price' => null]));
        self::assertSame(['0.0000', '3.0000'], $this->linePrices($d->id));
        // A price emptied is no price, not the supplier's again.
        self::assertSame('saved', $this->box($buyer, $d->id, 2, ['pack_price' => ' ']));
        self::assertSame(['0.0000', '0.0000'], $this->linePrices($d->id));
        $this->whole($buyer, $d->id, [1 => ['packs' => 6]]);
        self::assertSame(['0.0000', '0.0000'], $this->linePrices($d->id), 'the whole form the same');
        // A line added has its first price.
        $this->pos->addLineLive($buyer, $d->id, ['sku_id' => $new, 'units_per_pack' => 12], 1, null, str_repeat('a', 16));
        self::assertSame(['0.0000', '0.0000', '13.8000'], $this->linePrices($d->id));
        self::assertSame($before, self::sums(), 'an order\'s prices change nothing on file, no buying price');
    }

    public function testAnotherProductNeverKeepsTheOldOnesPrice(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Product Change Ltd');
        $sid = (int) $s['id'];
        $a = self::makeSku('Swap item a');
        $none = self::makeSku('Swap item without a price');
        $loose = self::makeSku('Swap item delivered only');
        $siA = $this->supply($buyer, $sid, $a, 1, '12.5000');
        $siNone = $this->supply($buyer, $sid, $none, 1);
        $this->came($desk, $sid, [self::row($loose, '0.9000')], 1);
        $d = $this->draftPo($buyer, $sid, [['supplier_item_id' => (int) $siA['id'], 'packs' => 4]]);
        $this->box($buyer, $d->id, 1, ['pack_price' => '11.0000']);
        // The page empties the price box and sends it empty: no price, never the old one.
        $this->box($buyer, $d->id, 1, ['supplier_item_id' => (int) $siNone['id'], 'pack_price' => '']);
        self::assertSame(['0.0000'], $this->linePrices($d->id));
        $this->box($buyer, $d->id, 1, ['sku_id' => $loose, 'units_per_pack' => '10', 'pack_price' => '']);
        self::assertSame(['9.0000'], $this->linePrices($d->id), 'a price known for it: that one, for its pack');
        $this->box($buyer, $d->id, 1, ['supplier_item_id' => (int) $siA['id'], 'pack_price' => '10.00']);
        self::assertSame(['10.0000'], $this->linePrices($d->id), 'the price sent with it');
    }

    public function testAnotherItemsPerPackMovesOnlyAPriceCwFilledIn(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Case Size Ltd');
        $sid = (int) $s['id'];
        $sku = self::makeSku('Case size item');
        $free = self::makeSku('Case size item without a price');
        $this->came($desk, $sid, [self::row($sku, '1.1500')], 1);
        $lines = [['sku_id' => $sku, 'packs' => 2], ['sku_id' => $free, 'packs' => 1]];
        foreach (['box', 'whole'] as $way) {
            $d = $this->draftPo($buyer, $sid, $lines);
            $set = function (int $no, array $f) use ($way, $buyer, $d): void {
                $way === 'box' ? $this->box($buyer, $d->id, $no, array_map('strval', $f)) : $this->whole($buyer, $d->id, [$no => $f]);
            };
            self::assertSame(['1.1500', '0.0000'], $this->linePrices($d->id), $way);
            $set(1, ['units_per_pack' => 12]);
            self::assertSame(['13.8000', '0.0000'], $this->linePrices($d->id), "{$way}: the price for 12");
            $set(1, ['units_per_pack' => 6]);
            self::assertSame(['6.9000', '0.0000'], $this->linePrices($d->id), "{$way}: and for 6");
            $set(1, ['pack_price' => '7.0000']);
            $set(1, ['units_per_pack' => 12]);
            self::assertSame(['7.0000', '0.0000'], $this->linePrices($d->id), "{$way}: a typed price stays as typed");
            $set(1, ['units_per_pack' => 24, 'pack_price' => '25.0000']);
            self::assertSame(['25.0000', '0.0000'], $this->linePrices($d->id), "{$way}: both typed");
            $this->came($desk, $sid, [self::row($free, '0.5000')], 1);
            $set(2, ['units_per_pack' => 10]);
            self::assertSame(['25.0000', '0.0000'], $this->linePrices($d->id), "{$way}: no price stays no price");
            $free = self::makeSku('Case size item without a price 2');
            $lines[1]['sku_id'] = $free;
        }
    }

    public function testACaseBarcodeOfAProductNotSetUpTakesThePriceForTheCase(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Case Scan Ltd');
        $sku = $this->itemWithBarcode('Case scan item', '5099999000147', '15099999000144', 12);
        $this->came($desk, (int) $s['id'], [self::row($sku, '1.1500')], 1);
        $d = $this->draftPo($buyer, (int) $s['id'], []);
        $r = $this->pos->addLine($buyer, $d->id, $d->version, '15099999000144');
        self::assertSame('added', $r['status']);
        self::assertSame([[null, 12, '13.8000']], array_map(static fn (array $l): array => [$l['supplier_item_id'], $l['units_per_pack'], $l['pack_price']], $this->pos->lines($d->id)));
    }

    public function testAnotherSupplierKeepsOnlyATypedPrice(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Moved From Ltd');
        $from = (int) $s['id'];
        $to = (int) $this->activeSupplier($buyer, ['name' => 'Moved To Ltd'])['id'];
        $k = [];
        foreach (['file', 'came', 'typed', 'loose', 'nowhere', 'blank', 'kept', 'only'] as $n) {
            $k[$n] = self::makeSku("Moved item {$n}");
        }
        $file = $this->supply($buyer, $from, $k['file'], 1, '2.0000');
        $came = $this->supply($buyer, $from, $k['came'], 1, '3.0000');
        $typed = $this->supply($buyer, $from, $k['typed'], 1, '4.0000');
        $blank = $this->supply($buyer, $from, $k['blank'], 1);
        $only = $this->supply($buyer, $from, $k['only'], 1, '9.0000');
        $this->came($desk, $from, [self::row($k['came'], '3.5000'), self::row($k['loose'], '0.5000'), self::row($k['nowhere'], '7.0000')], 2);
        foreach (['file' => '2.2000', 'came' => '3.3000', 'typed' => '4.4000', 'blank' => '6.6000'] as $n => $p) {
            $this->supply($buyer, $to, $k[$n], $n === 'typed' ? 10 : 1, $p);
        }
        $this->came($desk, $to, [self::row($k['loose'], '0.6000')], 2);
        $lines = [
            ['supplier_item_id' => (int) $file['id'], 'packs' => 1],
            ['supplier_item_id' => (int) $came['id'], 'packs' => 1],               // £3.50, the delivery's: CW's, though not the price on file
            ['supplier_item_id' => (int) $typed['id'], 'packs' => 10, 'pack_price' => '3.9000'],
            ['sku_id' => $k['loose'], 'packs' => 1, 'units_per_pack' => 12],         // £6.00
            ['sku_id' => $k['nowhere'], 'packs' => 1],
            ['supplier_item_id' => (int) $blank['id'], 'packs' => 1],
            ['sku_id' => $k['kept'], 'packs' => 1, 'pack_price' => '8.0000'],
        ];
        $d = $this->draftPo($buyer, $from, $lines);
        self::assertSame(['2.0000', '3.5000', '3.9000', '6.0000', '7.0000', '0.0000', '8.0000'], $this->linePrices($d->id));
        $before = self::sums();
        $this->whole($buyer, $d->id, [], ['supplier_id' => $to]);
        self::assertSame(['2.2000', '3.3000', '39.0000', '7.2000', '0.0000', '6.6000', '8.0000'], $this->linePrices($d->id),
            'the new supplier\'s, for its pack; the typed one kept, per unit; what the new one never sold: no price, unless typed');
        self::assertSame(2, $this->pos->withoutSupplierPrice($d->id), 'the two the new supplier has no price for');
        self::assertSame(2, (int) (json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = 'po.save' AND entity_id = ? ORDER BY id DESC LIMIT 1",
            [(string) $d->id]), true)['unpriced'] ?? -1));
        self::assertSame($before, self::sums());
        // A line whose items per pack changed in the same save: its price was CW's, so it is the new supplier's for the new pack.
        $d = $this->draftPo($buyer, $from, [['sku_id' => $k['loose'], 'packs' => 1, 'units_per_pack' => 12]]);
        $this->whole($buyer, $d->id, [1 => ['units_per_pack' => 6]], ['supplier_id' => $to]);
        self::assertSame(['3.6000'], $this->linePrices($d->id));
        // A new order's page (no old supplier yet), the same rule: a line of the item alone is as it was typed; another supplier's pack moves, CW's price of
        // it (the delivery's £3.50 it was offered with) becomes the chosen supplier's. One the chosen supplier has not set up: only a typed price goes
        // along, never the old supplier's own (untouched in its box, or the box emptied).
        self::assertSame([['sku_id' => $k['loose'], 'packs' => 1, 'pack_price' => '0.50']], $this->pos->moveLines(0, $to, [['sku_id' => $k['loose'], 'packs' => 1, 'pack_price' => '0.50']]));
        $line = static fn (array $si, ?string $price = null): array => ['supplier_item_id' => (int) $si['id'], 'packs' => 1] + ($price === null ? [] : ['pack_price' => $price]);
        $moved = $this->pos->moveLines(0, $to, [$line($came, '3.50'), $line($came, '3.10'), $line($only, '9.00'), $line($only), $line($only, ''), $line($only, '9.50'), $line($only, '0')]);
        self::assertSame([null, '3.1000', null, null, null, '9.5000', '0.0000'], array_column($moved, 'pack_price'));
        self::assertSame([$k['only']], array_values(array_unique(array_column($moved, 'sku_id'))), 'still a line of the product alone');
        // The chosen supplier's price in force is filled in for a product it has not set up, as for any line without a price; none known: none.
        $this->came($desk, $to, [self::row($k['only'], '8.7000')], 1);
        $d = $this->draftPo($buyer, $to, $this->pos->moveLines(0, $to, [$line($only, '9.00'), $line($only, '9.50')]));
        self::assertSame(['8.7000', '9.5000'], $this->linePrices($d->id));
    }

    /**
     * SP9, SP8: a price CW filled in is known as CW's also when the record it came from says another by now: the delivery billed at another price,
     * corrected, corrected again or taken back; its invoice corrected; another price typed on file since. A price the person typed stays theirs.
     */
    public function testAPriceCwFilledInEarlierIsStillCws(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Earlier Price Ltd');
        $from = (int) $s['id'];
        $to = (int) $this->activeSupplier($buyer, ['name' => 'Earlier Price To Ltd'])['id'];
        $k = [];
        foreach (['billed', 'typed', 'fixed', 'again', 'back', 'bill', 'file'] as $i => $n) {
            $k[$n] = self::makeSku("Earlier {$n}");
            $this->supply($buyer, $to, $k[$n], 1, '7.0' . $i . '00');
        }
        $gBilled = $this->came($desk, $from, [self::row($k['billed'], '10.0000'), self::row($k['typed'], '10.0000')], 5);
        $gFixed = $this->came($desk, $from, [self::row($k['fixed'], '2.9000'), self::row($k['again'], '3.0000')], 5);
        $this->fix($gFixed->id, 2, $k['again'], 'fix', '3.000000', '3.100000');
        $gBack = $this->came($desk, $from, [self::row($k['back'], '5.0000')], 5);
        $gBill = $this->came($desk, $from, [self::row($k['bill'], '6.0000')], 6);
        $bill = $this->billed($desk, $gBill, '6.1000', '-5 days');
        $file = $this->supply($buyer, $from, $k['file'], 1, '2.0000');
        $line = static fn (int $sku, ?string $price = null): array => ['sku_id' => $sku, 'packs' => 2] + ($price === null ? [] : ['pack_price' => $price]);
        $d = $this->draftPo($buyer, $from, [$line($k['billed']), $line($k['typed'], '11.0000'), $line($k['fixed']), $line($k['again']), $line($k['back']), $line($k['bill']),
            ['supplier_item_id' => (int) $file['id'], 'packs' => 2]]);
        $was = ['10.0000', '11.0000', '2.9000', '3.1000', '5.0000', '6.1000', '2.0000'];
        self::assertSame($was, $this->linePrices($d->id), 'as CW filled them in, one typed');
        // The records say something else by now.
        $this->billed($desk, $gBilled, '12.0000');
        $this->fix($gFixed->id, 1, $k['fixed'], 'fix', '2.900000', '2.500000');
        $this->fix($gFixed->id, 2, $k['again'], 'fix', '3.000000', '3.200000');
        $this->docs->reverse($desk, $gBack->id, 'entered_in_error', null);
        $this->fix($gBill->id, 1, $k['bill'], 'fix_invoice', '6.100000', '6.200000', null, $bill->id);
        $this->items->recordPrice($buyer, (int) $file['id'], '2.2000', null, null);
        self::assertSame($was, $this->linePrices($d->id));
        $before = self::sums();
        $this->whole($buyer, $d->id, [], ['supplier_id' => $to]);
        self::assertSame(['7.0000', '11.0000', '7.0200', '7.0300', '7.0400', '7.0500', '7.0600'], $this->linePrices($d->id), 'the new supplier\'s; the typed one kept');
        self::assertSame($before, self::sums());
    }

    /** SP8: the same for another number of items per pack, both ways a draft is saved, and for a new line drawn again. */
    public function testAnotherPackMovesAPriceCwFilledInEarlier(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Earlier Pack Ltd');
        $sid = (int) $s['id'];
        foreach (['box', 'whole'] as $way) {
            $sku = self::makeSku("Earlier pack {$way}");
            $typed = self::makeSku("Earlier pack typed {$way}");
            $g = $this->came($desk, $sid, [self::row($sku, '1.0000'), self::row($typed, '1.0000')], 5);
            $d = $this->draftPo($buyer, $sid, [['sku_id' => $sku, 'packs' => 1, 'units_per_pack' => 6], ['sku_id' => $typed, 'packs' => 1, 'units_per_pack' => 6, 'pack_price' => '6.5000']]);
            self::assertSame(['6.0000', '6.5000'], $this->linePrices($d->id));
            $this->billed($desk, $g, '1.1000');
            foreach ([1, 2] as $no) {
                $way === 'box' ? $this->box($buyer, $d->id, $no, ['units_per_pack' => '12']) : $this->whole($buyer, $d->id, [$no => ['units_per_pack' => 12]]);
            }
            self::assertSame(['13.2000', '6.5000'], $this->linePrices($d->id), "{$way}: the price for 12 as it is now; the typed one stays");
            // A new line drawn again with what CW had put in its box, before the invoice came in: still CW's (`put`: what the box holds); a typed one is not.
            $rows = DocGrid::rows(self::$db, DocGrid::read(json_encode([['sku' => $sku, 'u' => 6, 'q' => '1', 'p' => '6.00'], ['sku' => $sku, 'u' => 6, 'q' => '1', 'p' => '6.20']],
                JSON_THROW_ON_ERROR), 10), $sid);
            self::assertSame([['11000/1', '6.00'], ['11000/1', '6.60']], array_map(static fn (array $r): array => [$r['offer'] ?? null, $r['put'] ?? null], $rows), $way);
        }
    }

    /**
     * A box saved with the product and pack the line has already (its own supplier item; or, of an item alone, the same item and items per pack): not
     * another product, so its price stays when none is sent with it. A price sent with it is taken, an EMPTY one too: the page's box is empty (another
     * product was chosen in between), so the line has no price and Confirm asks; never the old one behind an empty box. Another pack of the item is
     * another product, as before.
     */
    public function testTheSameProductChosenAgainKeepsItsPriceUnlessOneIsSent(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Same Again Ltd');
        $sid = (int) $s['id'];
        $a = self::makeSku('Same again a');
        $loose = self::makeSku('Same again loose');
        $si = $this->supply($buyer, $sid, $a, 1, '12.5000');
        $case = $this->supply($buyer, $sid, $a, 10, '99.0000');
        $this->came($desk, $sid, [self::row($loose, '0.9000')], 1);
        $d = $this->draftPo($buyer, $sid, [['supplier_item_id' => (int) $si['id'], 'packs' => 4, 'pack_price' => '11.0000'],
            ['sku_id' => $loose, 'packs' => 2, 'units_per_pack' => 12, 'pack_price' => '9.5000']]);
        $id = $d->id;
        $same = [1 => ['supplier_item_id' => (int) $si['id']], 2 => ['sku_id' => $loose, 'units_per_pack' => '12']];
        foreach ($same as $uid => $f) {
            self::assertSame('unchanged', $this->box($buyer, $id, $uid, $f), "line {$uid}");
            self::assertSame('saved', $this->box($buyer, $id, $uid, $f + ['packs' => '7']), "line {$uid}");
        }
        self::assertSame(['11.0000', '9.5000'], $this->linePrices($id));
        self::assertSame([7, 7], array_map('intval', self::$db->column('SELECT packs FROM po_line WHERE document_id = ? ORDER BY line_no', [$id])));
        // An empty price sent with it: no price, though the supplier has one (£12.50; £0.90 a unit).
        foreach ($same as $uid => $f) {
            foreach (['', ' ', null] as $n => $empty) {
                self::assertSame($n === 0 ? 'saved' : 'unchanged', $this->box($buyer, $id, $uid, $f + ['pack_price' => $empty]), "line {$uid}");
            }
        }
        self::assertSame(['0.0000', '0.0000'], $this->linePrices($id));
        self::assertSame('lines_without_price', self::refusal(fn () => $this->pos->approve($buyer, $id, $this->docs->get($id)->version))->errorCode);
        // A price sent with it is taken; a price emptied by itself is no price, and stays none when the product is chosen again.
        $this->box($buyer, $id, 1, $same[1] + ['pack_price' => '10.7500']);
        $this->box($buyer, $id, 2, ['pack_price' => '']);
        self::assertSame('unchanged', $this->box($buyer, $id, 2, $same[2]));
        self::assertSame(['10.7500', '0.0000'], $this->linePrices($id));
        // Another pack of the same item: its own price, never the old pack's.
        $this->box($buyer, $id, 1, ['supplier_item_id' => (int) $case['id'], 'pack_price' => '']);
        $this->box($buyer, $id, 2, ['sku_id' => $loose, 'units_per_pack' => '10', 'pack_price' => '']);
        self::assertSame(['99.0000', '9.0000'], $this->linePrices($id));
        // The item typed with the items per pack the supplier has set up is that pack of its (as before); the price sent with it is taken.
        $this->box($buyer, $id, 1, ['sku_id' => $a, 'units_per_pack' => '10', 'pack_price' => '95.0000']);
        self::assertSame([[(int) $case['id'], '95.0000']], array_map(static fn (array $r): array => [(int) $r['supplier_item_id'], (string) $r['pack_price']],
            self::$db->all('SELECT supplier_item_id, pack_price FROM po_line WHERE document_id = ? AND line_no = 1', [$id])));
    }

    /** SP9: £0.00 on a stored line is no price, so never a typed one, whatever the old supplier's records say by now; nor is ERPNext's penny. */
    public function testALineWithoutAPriceTakesTheNewSuppliersPrice(): void
    {
        ['desk' => $desk, 'buyer' => $buyer, 'supplier' => $s] = $this->people('Blank From Ltd');
        $from = (int) $s['id'];
        $to = (int) $this->activeSupplier($buyer, ['name' => 'Blank To Ltd'])['id'];
        $si = [];
        $k = [];
        foreach (['never' => 1, 'later' => 1, 'loose' => 1, 'nowhere' => 1, 'penny' => 10] as $n => $upp) {
            $k[$n] = self::makeSku("Blank moved {$n}");
            if ($n !== 'loose') {
                $si[$n] = (int) $this->supply($buyer, $from, $k[$n], $upp, $n === 'penny' ? '0.1000' : null)['id'];
            }
            if ($n !== 'nowhere') {
                $this->supply($buyer, $to, $k[$n], $upp, '3.0000');
            }
        }
        // ERPNext's way of writing "free": a penny a unit, from its price list (a draft made before the release has it on its line).
        self::$db->exec("UPDATE supplier_item SET last_price_source = 'import' WHERE id = ?", [$si['penny']]);
        self::$db->exec("UPDATE supplier_item_price SET source = 'import' WHERE supplier_item_id = ?", [$si['penny']]);
        $lines = [['supplier_item_id' => $si['never'], 'packs' => 2], ['supplier_item_id' => $si['later'], 'packs' => 2], ['sku_id' => $k['loose'], 'packs' => 2],
            ['supplier_item_id' => $si['nowhere'], 'packs' => 1], ['supplier_item_id' => $si['penny'], 'packs' => 1, 'pack_price' => '0.1000']];
        $d = $this->draftPo($buyer, $from, $lines);
        self::assertSame(['0.0000', '0.0000', '0.0000', '0.0000', '0.1000'], $this->linePrices($d->id));
        // The old supplier has a price of three of them by now: a delivery came in between.
        $this->came($desk, $from, [self::row($k['later'], '2.9000'), self::row($k['loose'], '2.8000'), self::row($k['nowhere'], '2.7000')], 1);
        $this->whole($buyer, $d->id, [], ['supplier_id' => $to]);
        self::assertSame(['3.0000', '3.0000', '3.0000', '0.0000', '3.0000'], $this->linePrices($d->id), 'the new supplier\'s in force, or none');
        self::assertSame(1, $this->pos->withoutSupplierPrice($d->id), 'the page says how many wait: the same one Confirm asks about');
        $e = self::refusal(fn () => $this->pos->approve($buyer, $d->id, $this->docs->get($d->id)->version));
        self::assertSame(['lines_without_price', [4]], [$e->errorCode, array_column($e->detail['lines'], 'line')]);
        // A new order's page (no old supplier yet) sends an empty box as nothing: a 0 there was typed, and stands (SP3).
        $moved = $this->pos->moveLines(0, $to, [['supplier_item_id' => $si['later'], 'packs' => 1, 'pack_price' => '0'], ['supplier_item_id' => $si['later'], 'packs' => 1],
            ['supplier_item_id' => $si['never'], 'packs' => 1, 'pack_price' => '0.00']]);
        self::assertSame(['0.0000', null, '0.0000'], array_column($moved, 'pack_price'));
    }

    public function testAnOrderIsNotConfirmedWhileAProductHasNoPrice(): void
    {
        ['buyer' => $buyer, 'supplier' => $s] = $this->people('No Price Ltd');
        $sid = (int) $s['id'];
        $a = self::makeSku('No price item a');
        $b = self::makeSku('No price item b');
        $c = self::makeSku('No price item c');
        $siC = $this->supply($buyer, $sid, $c, 1, '5.0000');
        $line = static fn (int $sku, int $packs = 1, int $upp = 1): array => ['sku_id' => $sku, 'packs' => $packs, 'units_per_pack' => $upp];
        // A normal order: as before.
        $ok = $this->draftPo($buyer, $sid, [['supplier_item_id' => (int) $siC['id'], 'packs' => 1]]);
        self::assertSame('posted', $this->pos->approve($buyer, $ok->id, $ok->version)->status);
        self::assertNotContains('po.free_confirmed', $this->audits($ok->id));

        $d = $this->draftPo($buyer, $sid, [$line($b, 3, 10), ['supplier_item_id' => (int) $siC['id'], 'packs' => 1], $line($a, 2)]);
        $row = self::$db->one('SELECT * FROM document WHERE id = ?', [$d->id]);
        $before = self::sums();
        foreach ([null, '', '1', str_repeat('0', 20)] as $free) {
            $e = self::refusal(fn () => $this->pos->approve($buyer, $d->id, $d->version, $free));
            self::assertSame(['lines_without_price', 422], [$e->errorCode, $e->httpStatus]);
        }
        self::assertSame([[1, $b, 'No price item b', 10, 3], [3, $a, 'No price item a', 1, 2]],
            array_map(static fn (array $l): array => [$l['line'], $l['sku_id'], $l['name'], $l['units_per_pack'], $l['packs']], $e->detail['lines']), 'the lines named');
        self::assertSame(sprintf('CW-%06d', $b), $e->detail['lines'][0]['code']);
        self::assertStringContainsString(sprintf('CW-%06d', $a), $e->getMessage());
        self::assertSame($row, self::$db->one('SELECT * FROM document WHERE id = ?', [$d->id]), 'nothing changed');
        self::assertSame($before, self::sums());
        $stamp = $e->detail['stamp'];
        self::assertSame($stamp, PurchaseOrders::freeStamp($sid, $this->pos->linesWithoutPrice($d->id)));

        // Another free line, or more packs of one: not what was said to be free.
        $v = $this->docs->get($d->id)->version;
        $this->box($buyer, $d->id, 1, ['packs' => '4']);
        self::assertSame('lines_without_price', self::refusal(fn () => $this->pos->approve($buyer, $d->id, $v + 1, $stamp))->errorCode, 'more packs');
        $this->box($buyer, $d->id, 1, ['packs' => '3']);
        $this->pos->addLineLive($buyer, $d->id, $line(self::makeSku('No price item d')), 1, null, str_repeat('b', 16));
        self::assertSame('lines_without_price', self::refusal(fn () => $this->pos->approve($buyer, $d->id, $this->docs->get($d->id)->version, $stamp))->errorCode, 'a second free line');
        $this->pos->removeLine($buyer, $d->id, 4, self::rev($d->id, 4));
        // Changed since the page was drawn: that is said first, whatever was ticked.
        self::assertSame('version_conflict', self::refusal(fn () => $this->pos->approve($buyer, $d->id, $d->version, $stamp))->errorCode);
        // Exactly those lines again (their order and their ids do not matter): confirmed, and written down.
        $p = $this->pos->approve($buyer, $d->id, $this->docs->get($d->id)->version, $stamp);
        self::assertSame('posted', $p->status);
        self::assertSame(['0.0000', '5.0000', '0.0000'], $this->linePrices($d->id));
        $said = json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = 'po.free_confirmed' AND entity_id = ?", [(string) $d->id]), true);
        self::assertSame([[1, sprintf('CW-%06d', $b), 3], [3, sprintf('CW-%06d', $a), 2]], array_map(static fn (array $l): array => [$l['line'], $l['sku'], $l['packs']], $said['lines'] ?? []));
        self::assertSame('not_draft', self::refusal(fn () => $this->pos->approve($buyer, $d->id, $p->version, $stamp))->errorCode);
    }

    /** SP10: a price typed after the tick for one of the products leaves the others said to be free (the lead's hand test): asked once. */
    public function testATickStandsForTheLinesThatAreStillFree(): void
    {
        ['buyer' => $buyer, 'supplier' => $s] = $this->people('Still Free Ltd');
        $sid = (int) $s['id'];
        $a = self::makeSku('Still free a');
        $b = self::makeSku('Still free b');
        $line = static fn (int $sku, int $packs = 1, int $upp = 1): array => ['sku_id' => $sku, 'packs' => $packs, 'units_per_pack' => $upp];
        $try = fn (int $id, string $free): string => $this->tried(fn () => $this->pos->approve($buyer, $id, $this->docs->get($id)->version, $free));
        $d = $this->draftPo($buyer, $sid, [$line($a), $line($b, 2), $line($a)]);
        $stamp = PurchaseOrders::freeStamp($sid, $this->pos->linesWithoutPrice($d->id));
        $this->box($buyer, $d->id, 2, ['pack_price' => '1.00']);
        self::assertSame('posted', $try($d->id, $stamp), 'the two still free were among the ticked');
        $said = json_decode((string) self::$db->value("SELECT detail FROM audit_log WHERE action = 'po.free_confirmed' AND entity_id = ?", [(string) $d->id]), true);
        self::assertSame([1, 3], array_column($said['lines'] ?? [], 'line'), 'what is written down: the lines that are free');
        // Two identical lines need two ticks; a tick of one is for one.
        $two = $this->draftPo($buyer, $sid, [$line($a), $line($a)]);
        $free = $this->pos->linesWithoutPrice($two->id);
        self::assertSame('lines_without_price', $try($two->id, PurchaseOrders::freeStamp($sid, [$free[0]])));
        // Another number of packs, another pack, another product, another supplier: not among them.
        foreach ([$line($a, 2), $line($a, 1, 6), $line($b)] as $other) {
            $x = $this->draftPo($buyer, $sid, [$line($a), $other]);
            self::assertSame('lines_without_price', $try($x->id, PurchaseOrders::freeStamp($sid, $free)));
        }
        self::assertSame('lines_without_price', $try($two->id, PurchaseOrders::freeStamp($sid + 1, $free)));
        self::assertSame('posted', $try($two->id, PurchaseOrders::freeStamp($sid, $free)));
    }

    /** "posted" (or the order's status), else the refusal's code. */
    private function tried(callable $approve): string
    {
        try {
            return (string) $approve()->status;
        } catch (CwException $e) {
            return $e->errorCode;
        }
    }

    public function testTheStampSaysEachFreeLine(): void
    {
        $l = static fn (int $sku, int $upp, int $packs, int $no): array => ['line' => $no, 'sku_id' => $sku, 'units_per_pack' => $upp, 'packs' => $packs, 'code' => '', 'name' => ''];
        $one = PurchaseOrders::freeStamp(7, [$l(10, 1, 2, 1), $l(9, 6, 1, 2)]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}-[0-9a-f]{12}$/', $one, 'one short hash a line');
        self::assertSame($one, PurchaseOrders::freeStamp(7, [$l(9, 6, 1, 5), $l(10, 1, 2, 8)]), 'the same lines in another place');
        foreach ([[8, [$l(10, 1, 2, 1), $l(9, 6, 1, 2)]], [7, [$l(10, 1, 2, 1)]], [7, [$l(10, 2, 1, 1), $l(9, 6, 1, 2)]], [7, [$l(10, 1, 3, 1), $l(9, 6, 1, 2)]],
            [7, [$l(11, 1, 2, 1), $l(9, 6, 1, 2)]], [7, [$l(10, 1, 2, 1), $l(9, 6, 1, 2), $l(9, 6, 1, 3)]]] as [$sid, $lines]) {
            self::assertNotSame($one, PurchaseOrders::freeStamp($sid, $lines));
        }
        self::assertSame('', PurchaseOrders::freeStamp(7, []), 'none: nothing to say');
        // It fits the form: 500 lines, and the most an order may have.
        $many = static fn (int $n): string => PurchaseOrders::freeStamp(7, array_map(static fn (int $i): array => $l($i, 1, 1, $i), range(1, $n)));
        self::assertSame([6_499, 13 * PurchaseOrders::MAX_LINES - 1], [strlen($many(500)), strlen($many(PurchaseOrders::MAX_LINES))]);
        self::assertCount(500, array_unique(explode('-', $many(500))));
    }
}
