<?php

declare(strict_types=1);

namespace CW\Suppliers;

use CW\Clock;
use CW\Db;
use CW\PurchaseOrders\PoMath;

/**
 * The supplier's price in force (CW-1301; docs/decisions.md SP1-SP6): what a supplier asked last for a product, worked out when it is needed
 * from the records CW has. READ ONLY: nothing is stored, no price on file, buying price or booking is changed by it.
 *
 * Per supplier and product, the newest of
 *   - the price on file (supplier_item.last_pack_price: typed, or from ERPNext), not when it is 0, nor a price of ERPNext's of at most a
 *     penny a unit (its way of writing "free");
 *   - a goods line of a final supplier invoice made in CW, on the date of the paper: not a shop's own bill, never a credit note, never a
 *     charge. A correction in force that names the line (receipt_cost_fix `fix_invoice`) gives its price instead;
 *   - a line of a final delivery with goods kept, on the UK day they came, while no final invoice bills it (billed: the invoice's price, on
 *     the invoice's date, stands for it): not when the product was a shop's own at that moment. A correction in force gives its price.
 * A price of 0 and a day after today never count (an order's neither). On one day: typed, then invoice, then delivery, then ERPNext's; then the later delivery, the
 * higher document, its later line. Only when none of these is known: the last order's price (supplier_item.last_po_pack_price).
 *
 * Each price keeps its own pack; for the pack asked for it is price x that pack / its own pack, rounded once, half up, to 4 decimals. The price
 * on file of the pack asked for comes before that of another pack of the same product (a case has its own price: never ten times the piece's);
 * only a pack with none takes another pack's.
 *
 * Who asks: the buying suggestions and what a person reads (Reorder, a new line of a purchase order, the supplier's prices on the screens). NOT
 * the defaults of a delivery, a supplier invoice or a return, nor the cost engine: a wrong price must never become a stock cost by itself.
 *
 * A candidate (candidates(); PurchaseOrders reads them to tell a price CW filled in from one a person typed):
 *   source (typed | import | copied | invoice | delivery | order), on (Y-m-d), at (a delivery's time, UTC), document_id, line_no, ref (its
 *   number), upp (its own pack), num / den (GBP x 10,000 of ONE unit, as a fraction), active (the supplier item is still bought).
 */
final class SupplierPrices
{
    public const CHUNK = 500;
    /** The prices on file. */
    private const ON_FILE = ['typed', 'import', 'copied'];
    /** Which kind stands for a day that has several. */
    private const RANK = ['typed' => 4, 'invoice' => 3, 'delivery' => 2, 'import' => 1, 'copied' => 1, 'order' => 0];
    /** ERPNext's "free": at most this a unit (GBP x 10,000), unless a person typed it. */
    private const FREE_E4 = 100;

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
    }

    /**
     * The price in force of each row's supplier, product and pack (a supplier_item row has the three; so may a row without a supplier item),
     * under the rows' own keys; null: none known. One read of each kind per CHUNK products, however many rows.
     *
     * @param array<array-key, array<string, mixed>> $rows supplier_id, sku_id, units_per_pack
     * @return array<array-key, array{pack_price: string, unit: string, source: string, on: ?string, ref: ?string, document_id: ?int,
     *   was: ?array{pack_price: string, on: string, source: string, ref: ?string}}|null>
     */
    public function of(array $rows): array
    {
        $out = [];
        $bySku = [];
        foreach ($rows as $k => $r) {
            $out[$k] = null;
            $bySku[(int) $r['sku_id']][] = $k;
        }
        $today = $this->today();
        foreach (array_chunk(array_keys($bySku), self::CHUNK) as $skus) {
            $suppliers = [];
            foreach ($skus as $sku) {
                foreach ($bySku[$sku] as $k) {
                    $suppliers[(int) $rows[$k]['supplier_id']] = true;
                }
            }
            $found = $this->read(array_keys($suppliers), $skus);
            foreach ($skus as $sku) {
                foreach ($bySku[$sku] as $k) {
                    $out[$k] = self::inForce($found[(int) $rows[$k]['supplier_id'] . ':' . $sku] ?? [], (int) $rows[$k]['units_per_pack'], $today);
                }
            }
        }
        return $out;
    }

    /** The price in force of one supplier, product and pack. @return array<string, mixed>|null as of() */
    public function one(int $supplierId, int $skuId, int $unitsPerPack): ?array
    {
        return $this->of([['supplier_id' => $supplierId, 'sku_id' => $skuId, 'units_per_pack' => $unitsPerPack]])[0];
    }

    /**
     * Everything known about these products at a supplier: product => its candidates (inForce(), offered()). For a caller that learns the pack
     * later, or needs every price the supplier's products could have been filled with.
     *
     * @param list<int> $skuIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function candidates(int $supplierId, array $skuIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $skuIds))), self::CHUNK) as $skus) {
            $found = $this->read([$supplierId], $skus);
            foreach ($skus as $sku) {
                $out[$sku] = $found[$supplierId . ':' . $sku] ?? [];
            }
        }
        return $out;
    }

    /** candidates() and history() together, for offered(). @param list<int> $skuIds @return array<int, list<array<string, mixed>>> */
    public function everOffered(int $supplierId, array $skuIds): array
    {
        $out = $this->candidates($supplierId, $skuIds);
        foreach ($this->history($supplierId, $skuIds) as $sku => $earlier) {
            $out[$sku] = [...($out[$sku] ?? []), ...$earlier];
        }
        return $out;
    }

    /**
     * Prices of these products CW may have filled in on an order EARLIER, that candidates() does not give any more: every price typed or imported on
     * file so far, a last order's price included (supplier_item_price); every goods line of the supplier's final invoices and of its deliveries with
     * goods kept, at the price as booked, billed or corrected since or not, taken back or not; every correction ever in force (receipt_cost_fix).
     * ONLY for offered() (everOffered()): who has to tell a price CW filled in from one a person typed (a draft's supplier or pack changed; a new line
     * drawn again). Never a price in force, and never read by Reorder.
     *
     * @param list<int> $skuIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function history(int $supplierId, array $skuIds): array
    {
        $out = [];
        $put = static function (array $r, string $source, int $num, int $den) use (&$out): void {
            $out[(int) $r['sku_id']][] = self::candidate($source, '', $num, $den, max(1, (int) $r['units_per_pack']));
        };
        $booked = "SELECT DISTINCT dl.sku_id, x.units_per_pack, x.pack_price FROM document_line dl JOIN %s x ON x.document_id = dl.document_id AND x.line_no = dl.line_no "
            . "JOIN document d ON d.id = x.document_id AND d.status IN ('posted', 'reversed') JOIN %s h ON h.document_id = d.id AND h.supplier_id = ? WHERE dl.sku_id IN (%s) AND %s";
        foreach (array_chunk(array_values(array_unique(array_map('intval', $skuIds))), self::CHUNK) as $skus) {
            $in = implode(', ', array_fill(0, count($skus), '?'));
            foreach ($this->db->all('SELECT DISTINCT si.sku_id, p.units_per_pack, p.pack_price FROM supplier_item si JOIN supplier_item_price p ON p.supplier_item_id = si.id '
                . "WHERE si.supplier_id = ? AND si.sku_id IN ({$in})", [$supplierId, ...$skus]) as $r) {
                $put($r, 'typed', PoMath::e4((string) $r['pack_price']), max(1, (int) $r['units_per_pack']));
            }
            foreach ([['invoice', 'sinv_line', 'supplier_invoice', "x.kind = 'goods' AND h.kind = 'invoice' AND h.origin <> 'erpnext' AND h.item_owner IS NULL"],
                ['delivery', 'grn_line', 'goods_receipt', 'COALESCE(x.accepted_units, 0) + COALESCE(x.verify_units, 0) + COALESCE(x.quarantine_units, 0) > 0 '
                    . 'AND NOT EXISTS (SELECT 1 FROM item_owner o WHERE o.sku_id = dl.sku_id AND o.from_at <= h.received_at AND (o.to_at IS NULL OR o.to_at > h.received_at))']]
                as [$source, $line, $head, $only]) {
                foreach ($this->db->all(sprintf($booked, $line, $head, $in, $only), [$supplierId, ...$skus]) as $r) {
                    $put($r, $source, PoMath::e4((string) $r['pack_price']), max(1, (int) $r['units_per_pack']));
                }
            }
            foreach ($this->db->all('SELECT DISTINCT f.sku_id, 1 AS units_per_pack, CAST(f.unit_cost AS CHAR) AS unit_cost FROM receipt_cost_fix f '
                . "JOIN goods_receipt h ON h.document_id = f.document_id AND h.supplier_id = ? WHERE f.sku_id IN ({$in}) AND f.unit_cost IS NOT NULL", [$supplierId, ...$skus]) as $r) {
                $put($r, 'delivery', PoMath::e6((string) $r['unit_cost']), 100); // the price of one unit with 6 decimals, as read()
            }
        }
        return $out;
    }

    /** How many of a supplier's products still bought there have no price at all ("No price yet" on its page). */
    public function withoutPrice(int $supplierId): int
    {
        // Only those with no usable price on file are looked up: the others have one whatever else is known.
        $rows = array_filter($this->db->all('SELECT supplier_id, sku_id, units_per_pack, is_active, last_pack_price, last_price_on, last_price_source FROM supplier_item '
            . 'WHERE supplier_id = ? AND is_active = 1', [$supplierId]), static fn (array $r): bool => self::onFile($r) === null);
        return count(array_filter($this->of($rows), static fn (?array $p): bool => $p === null));
    }

    /** Today in the UK (Y-m-d): inForce()'s last day. */
    public function today(): string
    {
        return ($this->clock)()->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d');
    }

    // ------------------------------------------------------------------------------------------
    // The rule (no database)
    // ------------------------------------------------------------------------------------------

    /**
     * Which of a supplier's prices of a product is in force for a pack of $unitsPerPack on $today, and the one before it when the new one is
     * more than twice or less than half of it (`was`). `unit`: the price of one unit exactly, as a fraction of GBP x 10,000 ("100000/3"), for who
     * works out another pack from it (an order's new line, app.js: never from a price already rounded). Null: none known.
     *
     * @param list<array<string, mixed>> $candidates of one supplier and product
     * @return array{pack_price: string, unit: string, source: string, on: ?string, ref: ?string, document_id: ?int,
     *   was: ?array{pack_price: string, on: string, source: string, ref: ?string}}|null
     */
    public static function inForce(array $candidates, int $unitsPerPack, string $today): ?array
    {
        $paid = [];
        $file = ['own' => [], 'other' => []];
        $order = ['own' => [], 'other' => []];
        foreach ($candidates as $c) {
            $c['e4'] = self::packE4($c, $unitsPerPack);
            if ($c['e4'] === null) {
                continue;
            }
            if ($c['on'] > $today) {
                continue; // a day that has not come: no price yet, an order's neither ('': an order without a day on file)
            }
            $whose = $c['upp'] === $unitsPerPack ? 'own' : 'other';
            if ($c['source'] === 'order') {
                if ($whose === 'own' || $c['active']) {
                    $order[$whose][] = $c;
                }
            } elseif (!in_array($c['source'], self::ON_FILE, true)) {
                $paid[] = $c;
            } elseif ($whose === 'own' || $c['active']) {
                $file[$whose][] = $c;
            }
        }
        // One price on file: this pack's own, else the newest of the supplier's other packs of the product.
        $on = $file['own'] !== [] ? $file['own'] : $file['other'];
        usort($on, self::newestFirst(...));
        $known = [...$paid, ...array_slice($on, 0, 1)];
        usort($known, self::newestFirst(...));
        $last = $known[0] ?? null;
        $before = $known[1] ?? null;
        if ($last === null) {
            $o = $order['own'] !== [] ? $order['own'] : $order['other'];
            usort($o, self::newestFirst(...));
            $last = $o[0] ?? null;
            if ($last === null) {
                return null;
            }
        }
        $jump = $before !== null && ($last['e4'] > 2 * $before['e4'] || 2 * $last['e4'] < $before['e4']);
        return ['pack_price' => PoMath::fromE4($last['e4']), 'unit' => $last['num'] . '/' . $last['den'], 'source' => $last['source'], 'on' => $last['on'] === '' ? null : $last['on'], 'ref' => $last['ref'],
            'document_id' => $last['document_id'],
            'was' => $jump ? ['pack_price' => PoMath::fromE4($before['e4']), 'on' => $before['on'], 'source' => $before['source'], 'ref' => $before['ref']] : null];
    }

    /**
     * Every price these candidates give for a pack, each once: what CW may have filled in by itself (a line whose price is none of them was
     * typed by a person). Asked with everOffered(), the earlier ones too: a line filled in last week holds the price of that day.
     *
     * @param list<array<string, mixed>> $candidates
     * @return list<string> pack prices, 4 decimals
     */
    public static function offered(array $candidates, int $unitsPerPack): array
    {
        $out = [];
        foreach ($candidates as $c) {
            $e4 = self::packE4($c, $unitsPerPack);
            if ($e4 !== null) {
                $out[PoMath::fromE4($e4)] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * The price on file of a supplier_item row as a candidate; null when it has none that counts (0, or ERPNext's penny a unit).
     *
     * @param array<string, mixed> $si
     * @return array<string, mixed>|null
     */
    public static function onFile(array $si): ?array
    {
        if ($si['last_pack_price'] === null) {
            return null;
        }
        $e4 = PoMath::e4((string) $si['last_pack_price']);
        $upp = max(1, (int) $si['units_per_pack']);
        $source = match ((string) $si['last_price_source']) {
            'manual' => 'typed',
            'invoice' => 'copied', // the copy of ERPNext's invoices: CW's own invoices are read themselves
            default => 'import',
        };
        if ($e4 <= 0 || ($source !== 'typed' && $e4 <= self::FREE_E4 * $upp)) {
            return null;
        }
        return self::candidate($source, (string) $si['last_price_on'], $e4, $upp, $upp, ['line_no' => (int) ($si['id'] ?? 0), 'active' => (int) $si['is_active'] === 1]);
    }

    /** The price of a pack of $upp units (GBP x 10,000), rounded once, half up; null: nothing, or more than an order's line can hold. @param array<string, mixed> $c */
    private static function packE4(array $c, int $upp): ?int
    {
        [$num, $den] = [(int) $c['num'], (int) $c['den']];
        if ($num <= 0 || $upp < 1 || $num > intdiv(PHP_INT_MAX - $den, 2 * $upp)) {
            return null;
        }
        $e4 = intdiv(2 * $num * $upp + $den, 2 * $den);
        return $e4 > 0 && $e4 <= PoMath::MAX_PACK_PRICE_E4 ? $e4 : null;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private static function newestFirst(array $a, array $b): int
    {
        return [$b['on'], self::RANK[$b['source']], $b['at'], (int) $b['document_id'], $b['line_no']] <=> [$a['on'], self::RANK[$a['source']], $a['at'], (int) $a['document_id'], $a['line_no']];
    }

    /** @param array<string, mixed> $over @return array<string, mixed> */
    private static function candidate(string $source, string $on, int $num, int $den, int $upp, array $over = []): array
    {
        return $over + ['source' => $source, 'on' => $on, 'at' => '', 'document_id' => null, 'line_no' => 0, 'ref' => null, 'upp' => $upp, 'num' => $num, 'den' => $den, 'active' => true];
    }

    // ------------------------------------------------------------------------------------------
    // The records
    // ------------------------------------------------------------------------------------------

    /**
     * The candidates of these products at these suppliers ("supplier:product" => list): three reads, each by the products' ids (the prices on file, the
     * corrections, the deliveries with the invoices).
     *
     * @param list<int> $suppliers
     * @param list<int> $skus at most CHUNK
     * @return array<string, list<array<string, mixed>>>
     */
    private function read(array $suppliers, array $skus): array
    {
        if ($suppliers === [] || $skus === []) {
            return [];
        }
        $inS = implode(', ', array_fill(0, count($suppliers), '?'));
        $inK = implode(', ', array_fill(0, count($skus), '?'));
        $ids = [...$skus, ...$suppliers];
        $out = [];
        foreach ($this->db->all('SELECT id, supplier_id, sku_id, units_per_pack, is_active, last_pack_price, last_price_on, last_price_source, last_po_pack_price, last_po_on, '
            . "last_po_document_id FROM supplier_item WHERE sku_id IN ({$inK}) AND supplier_id IN ({$inS})", $ids) as $r) {
            $key = (int) $r['supplier_id'] . ':' . (int) $r['sku_id'];
            $file = self::onFile($r);
            if ($file !== null) {
                $out[$key][] = $file;
            }
            if ($r['last_po_pack_price'] !== null) {
                $upp = max(1, (int) $r['units_per_pack']);
                $out[$key][] = self::candidate('order', (string) ($r['last_po_on'] ?? ''), PoMath::e4((string) $r['last_po_pack_price']), $upp, $upp, ['line_no' => (int) $r['id'],
                    'document_id' => $r['last_po_document_id'] === null ? null : (int) $r['last_po_document_id'], 'active' => (int) $r['is_active'] === 1]);
            }
        }
        // The corrections in force: the NEWEST row of a receipt's line, whatever it says (an undo ends the one before), as the cost engine
        // reads them (CostEngine::receiptFix; RCF3, RCF8). The table holds the few lines ever corrected.
        $fixed = [];
        foreach ($this->db->all('SELECT document_id, document_line, sku_id, kind, CAST(unit_cost AS CHAR) AS unit_cost, sinv_document_id, sinv_line_no FROM receipt_cost_fix '
            . "WHERE sku_id IN ({$inK}) ORDER BY id", $skus) as $f) {
            $fixed[(int) $f['document_id'] . ':' . (int) $f['document_line'] . ':' . (int) $f['sku_id']] = $f;
        }
        $billFixed = [];
        foreach ($fixed as $f) {
            if ($f['kind'] === 'fix_invoice' && $f['unit_cost'] !== null) {
                $billFixed[(int) $f['sinv_document_id'] . ':' . (int) $f['sinv_line_no'] . ':' . (int) $f['sku_id']] = (string) $f['unit_cost'];
            }
        }
        $line = static function (string $source, array $r, string $on, ?string $unitCost, string $at = ''): array {
            $upp = max(1, (int) $r['units_per_pack']);
            // A correction is the price of one unit with 6 decimals: e6 / 100 = e4.
            [$num, $den] = $unitCost !== null ? [PoMath::e6($unitCost), 100] : [PoMath::e4((string) $r['pack_price']), $upp];
            return self::candidate($source, $on, $num, $den, $upp, ['at' => $at, 'document_id' => (int) $r['document_id'], 'line_no' => (int) $r['line_no'], 'ref' => $r['number']]);
        };
        // The deliveries and the invoices in ONE statement, so both as they are at one moment: an invoice made final, or taken back, meanwhile is never seen
        // by one of them only (the delivery left out as billed while its invoice is not there: an older price would stand).
        $uk = new \DateTimeZone('Europe/London');
        foreach ($this->db->all("SELECT 'delivery' AS kind, gr.supplier_id, dl.sku_id, gl.document_id, gl.line_no, d.number, gr.received_at, NULL AS doc_date, gl.units_per_pack, "
            . 'gl.pack_price FROM document_line dl '
            . 'JOIN grn_line gl ON gl.document_id = dl.document_id AND gl.line_no = dl.line_no '
            . "JOIN document d ON d.id = gl.document_id AND d.status = 'posted' JOIN goods_receipt gr ON gr.document_id = d.id "
            . "WHERE dl.sku_id IN ({$inK}) AND gr.supplier_id IN ({$inS}) "
            . 'AND COALESCE(gl.accepted_units, 0) + COALESCE(gl.verify_units, 0) + COALESCE(gl.quarantine_units, 0) > 0 '
            . 'AND NOT EXISTS (SELECT 1 FROM item_owner o WHERE o.sku_id = dl.sku_id AND o.from_at <= gr.received_at AND (o.to_at IS NULL OR o.to_at > gr.received_at)) '
            // Billed: a final invoice names the line, or the delivery was made from a final invoice that has the product.
            . "AND NOT EXISTS (SELECT 1 FROM sinv_line b JOIN document bd ON bd.id = b.document_id AND bd.status = 'posted' JOIN supplier_invoice bi ON bi.document_id = bd.id "
            . "AND bi.kind = 'invoice' WHERE b.grn_document_id = gl.document_id AND b.grn_line_no = gl.line_no) "
            . "AND NOT EXISTS (SELECT 1 FROM goods_receipt_invoice gi JOIN document bd ON bd.id = gi.sinv_document_id AND bd.status = 'posted' JOIN document_line bl "
            . "ON bl.document_id = bd.id AND bl.sku_id = dl.sku_id JOIN sinv_line b ON b.document_id = bl.document_id AND b.line_no = bl.line_no AND b.kind = 'goods' "
            . 'WHERE gi.grn_document_id = gl.document_id) '
            . "UNION ALL SELECT 'invoice', si.supplier_id, dl.sku_id, sl.document_id, sl.line_no, d.number, NULL, d.doc_date, sl.units_per_pack, sl.pack_price FROM document_line dl "
            . 'JOIN sinv_line sl ON sl.document_id = dl.document_id AND sl.line_no = dl.line_no '
            . "JOIN document d ON d.id = sl.document_id AND d.status = 'posted' "
            . "JOIN supplier_invoice si ON si.document_id = d.id AND si.kind = 'invoice' AND si.origin <> 'erpnext' AND si.item_owner IS NULL "
            . "WHERE dl.sku_id IN ({$inK}) AND si.supplier_id IN ({$inS}) AND sl.kind = 'goods'", [...$ids, ...$ids]) as $r) {
            $key = (int) $r['supplier_id'] . ':' . (int) $r['sku_id'];
            $at = (int) $r['document_id'] . ':' . (int) $r['line_no'] . ':' . (int) $r['sku_id'];
            if ($r['kind'] === 'invoice') {
                $out[$key][] = $line('invoice', $r, (string) $r['doc_date'], $billFixed[$at] ?? null);
                continue;
            }
            $f = $fixed[$at] ?? null;
            $out[$key][] = $line('delivery', $r, Clock::fromDb((string) $r['received_at'])->setTimezone($uk)->format('Y-m-d'),
                $f !== null && $f['kind'] !== 'undo' && $f['unit_cost'] !== null ? (string) $f['unit_cost'] : null, (string) $r['received_at']);
        }
        return $out;
    }
}
