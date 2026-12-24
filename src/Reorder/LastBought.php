<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Clock;
use CW\Db;
use CW\Suppliers\SupplierPrices;

/**
 * Who a product was last bought from, when, and at what price (CW-1303; docs/decisions.md RF3): the supplier of its newest STANDING delivery - a final
 * one, with goods of the product kept, that was not the shop's own at that moment - by the same rule as the deliveries of SupplierPrices. The price is
 * that supplier's price in force for the pack that came (SupplierPrices); `own` says whether it is that delivery's own price, as booked or as billed, or
 * another one since (typed, a later invoice). READ ONLY; it decides nothing: the main supplier still gets the order.
 *
 * ONE look-up for everybody who says "last bought": the Reorder list (stored with its line, ReorderList::lines()) and an order's "Fetch items", which
 * also shows products without a stored line.
 */
final class LastBought
{
    public const CHUNK = 500;
    /** Goods of a delivery's line (dl, gl, its delivery gr) that came to US and were kept, not a shop's own at that moment. Its document (d) must stand: status 'posted'. */
    public const STANDING = 'COALESCE(gl.accepted_units, 0) + COALESCE(gl.verify_units, 0) + COALESCE(gl.quarantine_units, 0) > 0 '
        . 'AND NOT EXISTS (SELECT 1 FROM item_owner o WHERE o.sku_id = dl.sku_id AND o.from_at <= gr.received_at AND (o.to_at IS NULL OR o.to_at > gr.received_at))';

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * The newest standing delivery of each product; no key for a product without one. Two reads per CHUNK products, however many there are.
     *
     * @param list<int> $skus
     * @return array<int, array{supplier_id: int, supplier: string, on: string, document_id: int, units_per_pack: int, billed_by: list<int>}>
     *   on: the UK day it came; billed_by: the supplier invoices of that delivery's line, final or not
     */
    public function of(array $skus): array
    {
        $uk = new \DateTimeZone('Europe/London');
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $skus))), self::CHUNK) as $chunk) {
            $in = implode(', ', array_fill(0, count($chunk), '?'));
            $lines = [];
            foreach ($this->db->all('SELECT t.sku_id, t.document_id, t.line_no, t.received_at, t.units_per_pack, t.supplier_id, sup.name FROM (' . self::newest("dl.sku_id IN ({$in})") . ') t '
                . 'JOIN supplier sup ON sup.id = t.supplier_id WHERE t.n = 1', $chunk) as $r) {
                $sku = (int) $r['sku_id'];
                $lines[(int) $r['document_id'] . ':' . (int) $r['line_no']][] = $sku;
                $lines[(int) $r['document_id'] . ':'][] = $sku;
                $out[$sku] = ['supplier_id' => (int) $r['supplier_id'], 'supplier' => (string) $r['name'],
                    'on' => Clock::fromDb((string) $r['received_at'])->setTimezone($uk)->format('Y-m-d'), 'document_id' => (int) $r['document_id'],
                    'units_per_pack' => max(1, (int) $r['units_per_pack']), 'billed_by' => []];
            }
            if ($lines === []) {
                continue;
            }
            // Its bill: an invoice that names the delivery's line, or the invoice the delivery was made from.
            $docs = array_values(array_unique(array_map(static fn (string $k): int => (int) $k, array_map('strval', array_keys($lines)))));
            $in = implode(', ', array_fill(0, count($docs), '?'));
            foreach ($this->db->all("SELECT grn_document_id, grn_line_no, document_id AS invoice FROM sinv_line WHERE grn_document_id IN ({$in}) "
                . "UNION SELECT grn_document_id, NULL, sinv_document_id FROM goods_receipt_invoice WHERE grn_document_id IN ({$in})", [...$docs, ...$docs]) as $b) {
                foreach ($lines[(int) $b['grn_document_id'] . ':' . ($b['grn_line_no'] === null ? '' : (int) $b['grn_line_no'])] ?? [] as $sku) {
                    $out[$sku]['billed_by'][] = (int) $b['invoice'];
                }
            }
        }
        return $out;
    }

    /**
     * The same for ONE supplier, whoever brought the product since: the units a pack of its own newest standing delivery; no key for a product it never
     * brought. One read per CHUNK products (an order's or an invoice's Fetch items: that document's supplier, RF10).
     *
     * @param list<int> $skus
     * @return array<int, int>
     */
    public function packsFrom(int $supplier, array $skus): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $skus))), self::CHUNK) as $chunk) {
            foreach ($this->db->all('SELECT t.sku_id, t.units_per_pack FROM (' . self::newest('gr.supplier_id = ? AND dl.sku_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')')
                . ') t WHERE t.n = 1', [$supplier, ...$chunk]) as $r) {
                $out[(int) $r['sku_id']] = max(1, (int) $r['units_per_pack']);
            }
        }
        return $out;
    }

    /** The standing deliveries' lines of $which, the newest one of each product numbered 1 (`n`). */
    private static function newest(string $which): string
    {
        return 'SELECT dl.sku_id, gl.document_id, gl.line_no, gr.received_at, gl.units_per_pack, gr.supplier_id, '
            . 'ROW_NUMBER() OVER (PARTITION BY dl.sku_id ORDER BY gr.received_at DESC, gl.document_id DESC, gl.line_no DESC) AS n '
            . 'FROM document_line dl JOIN grn_line gl ON gl.document_id = dl.document_id AND gl.line_no = dl.line_no '
            . "JOIN document d ON d.id = gl.document_id AND d.status = 'posted' JOIN goods_receipt gr ON gr.document_id = d.id WHERE {$which} AND " . self::STANDING;
    }

    /**
     * of() with that supplier's price in force for the pack that came, as a Reorder line keeps it (line()): one batch of SupplierPrices for all.
     *
     * @param list<int> $skus
     * @return array<int, array<string, mixed>>
     */
    public function priced(array $skus, SupplierPrices $prices): array
    {
        $last = $this->of($skus);
        $found = $prices->of(array_map(self::ask(...), array_keys($last), $last));
        $out = [];
        foreach (array_keys($last) as $i => $sku) {
            $out[$sku] = self::line($last[$sku], $found[$i]);
        }
        return $out;
    }

    /** The question for SupplierPrices::of(). @param array<string, mixed> $last a row of of() @return array{supplier_id: int, sku_id: int, units_per_pack: int} */
    public static function ask(int $sku, array $last): array
    {
        return ['supplier_id' => $last['supplier_id'], 'sku_id' => $sku, 'units_per_pack' => $last['units_per_pack']];
    }

    /**
     * What a line keeps of it: who, the day, the pack that came, that supplier's price in force for it (null: none known), whether that is the delivery's own
     * price, and where it comes from (Ui\PriceFrom).
     *
     * @param array<string, mixed> $last a row of of()
     * @param array<string, mixed>|null $price SupplierPrices::of()'s answer to ask()
     * @return array{supplier_id: int, supplier: string, on: string, upp: int, price: ?string, own: bool, from: ?array{source: string, on: ?string, ref: ?string}}
     */
    public static function line(array $last, ?array $price): array
    {
        $own = $price !== null && match ($price['source']) {
            'delivery' => $price['document_id'] === $last['document_id'],
            'invoice' => in_array($price['document_id'], $last['billed_by'], true),
            default => false,
        };
        return ['supplier_id' => $last['supplier_id'], 'supplier' => $last['supplier'], 'on' => $last['on'], 'upp' => $last['units_per_pack'], 'price' => $price['pack_price'] ?? null,
            'own' => $own, 'from' => $price === null ? null : ['source' => $price['source'], 'on' => $price['on'], 'ref' => $price['ref']]];
    }
}
