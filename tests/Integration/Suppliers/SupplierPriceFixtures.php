<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Suppliers;

use CW\Caller;
use CW\Documents\Document;

/**
 * Records the supplier's price in force is read from (CW-1301, docs/decisions.md SP1-SP6): a price typed for a day, a final delivery that came some
 * days ago, its final invoice, a correction of its price. The using class extends ArrivalsTestCase.
 */
trait SupplierPriceFixtures
{
    /** A supplier item with a price typed for a day (none: no price). @param array<string, mixed> $fields @return array<string, mixed> */
    private function supply(Caller $buyer, int $supplier, int $sku, int $upp = 1, ?string $price = null, string $on = '-20 days', array $fields = []): array
    {
        return $this->items->create($buyer, $supplier, $sku, $fields + ['units_per_pack' => (string) $upp], $price === null ? null : ['pack_price' => $price, 'effective_on' => self::day($on)]);
    }

    /**
     * A final delivery that came $daysAgo days ago at 09:15 (UK).
     *
     * @param list<array<string, mixed>> $lines
     * @param array<int, array<string, mixed>> $bench
     */
    private function came(Caller $desk, int $supplier, array $lines, int $daysAgo = 0, array $bench = [], string $at = '09:15'): Document
    {
        return $this->delivered($desk, $supplier, $lines, null, $bench, $daysAgo === 0 ? [] : ['received_at' => self::day("-{$daysAgo} days") . ' ' . $at, 'paper_sheet' => '1',
            'backdate_reason' => 'Keyed later from the sheet']);
    }

    /** @return array<string, mixed> */
    private static function row(int $sku, string $price, int $packs = 2, int $upp = 1): array
    {
        return ['sku_id' => $sku, 'packs' => $packs, 'units_per_pack' => $upp, 'pack_price' => $price];
    }

    /** The final invoice of a delivery, its goods at $price a pack, dated $on. */
    private function billed(Caller $desk, Document $grn, string $price, string $on = '-1 day'): Document
    {
        $d = $this->invoices->createFromReceipt($desk, $grn->id)['document'];
        $lines = array_map(static fn (array $l): array => ['kind' => 'goods', 'sku_id' => $l['sku_id'], 'packs' => (int) $l['packs'], 'units_per_pack' => (int) $l['units_per_pack'],
            'pack_price' => $price, 'grn_document_id' => $l['grn_document_id'], 'grn_line_no' => $l['grn_line_no']], $this->invoices->lines($d->id));
        $d = $this->invoices->saveLines($desk, $d->id, $d->version, $lines);
        return $this->postWithTotals($desk, $d, null, '0.00', ['invoice_date' => self::day($on)]);
    }

    private function fix(int $grn, int $line, int $sku, string $kind, string $booked, ?string $cost, ?int $undoes = null, ?int $sinv = null): int
    {
        return self::$db->insert('INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, undoes_id, sinv_document_id, sinv_line_no, run_id, '
            . "reason, actor) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'test', 'test', 'system:test')", [$grn, $line, $sku, $kind, $booked, $cost, $undoes, $sinv, $sinv === null ? null : 1]);
    }
}
