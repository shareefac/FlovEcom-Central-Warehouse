<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Db;

/**
 * Goods of OURS on a final supplier invoice that have not arrived yet (invoice_arrival, state open), per product (CW-1303; docs/decisions.md RF4). A FLAG
 * beside a product, as "already on a draft" is: it never changes an amount, the stock, the days left or the order of a list (part of it may be on a
 * purchase order Reorder counts already). Read when a page is drawn, one query for the page's products, whether or not the websites sell them before
 * they come (`sellable`), and never cut off by age: an old one shows its date.
 */
final class OnTheWay
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @param list<int> $skus
     * @return array<int, array{units: int, invoices: list<array{id: int, number: string, on: string, units: int}>}> oldest invoice first; no key for a product
     *   with nothing on its way
     */
    public function of(array $skus): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $skus))), 1000) as $chunk) {
            foreach ($this->db->all('SELECT a.sku_id, d.id, d.number, d.doc_date, SUM(a.units) AS units FROM invoice_arrival a FORCE INDEX (ix_invoice_arrival_item) '
                . "JOIN document d ON d.id = a.sinv_document_id AND d.status = 'posted' JOIN supplier_invoice si ON si.document_id = d.id AND si.item_owner IS NULL "
                . 'WHERE a.sku_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ") AND a.state = 'open' "
                . 'GROUP BY a.sku_id, d.id, d.number, d.doc_date ORDER BY d.doc_date, d.id', $chunk) as $r) {
                $sku = (int) $r['sku_id'];
                $out[$sku] ??= ['units' => 0, 'invoices' => []];
                $out[$sku]['units'] += (int) $r['units'];
                $out[$sku]['invoices'][] = ['id' => (int) $r['id'], 'number' => (string) $r['number'], 'on' => (string) $r['doc_date'], 'units' => (int) $r['units']];
            }
        }
        return $out;
    }
}
