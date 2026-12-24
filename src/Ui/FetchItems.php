<?php

declare(strict_types=1);

namespace CW\Ui;

use CW\Db;
use CW\PurchaseOrders\PoMath;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Reorder\LastBought;
use CW\Reorder\OnTheWay;
use CW\Reorder\ReorderLater;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Suppliers\SupplierPrices;
use CW\Ui\Controller\PurchaseOrdersController;
use CW\Ui\Controller\ReorderController;

/**
 * "Fetch items" on a purchase order and on a supplier invoice (the owner's wish of 23 Dec 2026, as he had it in ERPNext: filter by brand and supplier,
 * tick, add; docs/decisions.md RF10): one page of its list, read only.
 *
 * Whose products: `by` (a supplier; none: all), a brand, words. What the lines get never depends on that filter: they are the DOCUMENT's supplier's
 * (`supplier`), in its pack and at its price. On an order, for who sees Reorder: what to buy only (`need`, as Reorder's own list), and an amount to order
 * worked out for the document's supplier's pack (ReorderList::forPack(); E4). On an invoice, or without Reorder's right: no suggestion and none of its
 * figures.
 *
 * `hand`: a row that "Tick all" leaves alone, because a person should look first: on another draft, hidden on Reorder, on its way, never suggested, blocked
 * by its card, nothing to order, or never bought from the document's supplier. It can still be ticked. One read of each kind for the page's products.
 */
final class FetchItems
{
    public const SIZE = 100;

    /** @param bool $order a purchase order's list; false: a supplier invoice's */
    public function __construct(private readonly Context $ctx, private readonly bool $order)
    {
    }

    /**
     * The newest document there is, said by the page of one not made yet (data-newest): the one its form makes has a higher number, so the ticks kept over
     * that press never come back on an older document (docs/decisions.md RF10).
     */
    public static function newest(Db $db): int
    {
        return (int) $db->value('SELECT MAX(id) FROM document');
    }

    /**
     * A page after the first belongs under the ones the person has: it is read with `seen`, what those held (find()). They hold other products now (the
     * list was worked out again meanwhile, someone added a product): the first page is answered in its place (`again`), so no product is left out unseen.
     *
     * @return array<string, mixed> the fragment's data (views/fetch_items.php): supplier (null: none chosen), rows, total, page, again, seen, more, figures,
     *   need, at, filtered, options (the filters' choices, only when asked: `open`)
     */
    public function read(): array
    {
        $req = $this->ctx->req;
        $db = $this->ctx->db;
        $sid = UiRequest::id($req->param('supplier'));
        $supplier = $sid === null ? null : $db->one('SELECT id, name FROM supplier WHERE id = ?', [$sid]);
        $figures = $this->order && $this->ctx->me()->can('reorder.view');
        $out = ['order' => $this->order, 'supplier' => null, 'rows' => [], 'total' => 0, 'page' => 1, 'again' => false, 'seen' => '', 'more' => 0, 'figures' => $figures, 'need' => false, 'at' => null,
            'filtered' => false, 'options' => null];
        if ($supplier === null) {
            return $out;
        }
        $sid = (int) $supplier['id'];
        $f = ['by' => UiRequest::id($req->param('by')), 'brand' => mb_substr(trim((string) $req->param('brand')), 0, 128), 'q' => mb_substr(trim((string) $req->param('q')), 0, 100),
            'need' => $figures && $req->param('need') === '1'];
        // A barcode, this supplier's code or a CW number is that product, whatever the filters say; a barcode of a case or a code names its pack too.
        $exact = $f['q'] === '' ? null : (new PurchaseOrders($db, $this->ctx->documents(), $this->ctx->settings()))->resolveCode($sid, $f['q']);
        $asked = min(UiRequest::id($req->param('page')) ?? 1, 10_000);
        [$listed, $total, $page, $seen] = $exact === null ? $this->find($sid, $f, $figures, $asked, $req->param('seen'))
            : [...$this->found([(int) ($exact['sku_id'] ?? $exact['choices'][0]['sku_id'])]), 1, ''];
        return array_merge($out, [
            'supplier' => ['id' => $sid, 'name' => (string) $supplier['name']],
            'rows' => $this->rows($sid, (string) $supplier['name'], $listed, $figures, $exact, UiRequest::id($req->param('doc'))),
            'total' => $total,
            'page' => $page,
            'again' => $exact === null && $page !== $asked,
            'seen' => $seen,
            'more' => max(0, min(self::SIZE, $total - $page * self::SIZE)),
            'need' => $f['need'],
            'filtered' => $f['by'] !== null,
            'at' => $figures ? ReorderController::figures($this->ctx)['at'] : null,
            'options' => $req->param('open') === '1' ? $this->options($sid) : null,
        ]);
    }

    /**
     * The products of the filters, a page of them, and how many there are. With `need` the ones Reorder has to buy, in its order; else every product that is
     * not joined into another and not a shop's own: on an order Reorder's order first, then those it does not list, by name; on an invoice by brand and name.
     *
     * @param array{by: ?int, brand: string, q: string, need: bool} $f
     * @param string|null $seen what the pages before this one held, as they were answered (the fourth below); null: not asked (the first page)
     * @return array{0: array<int, bool>, 1: int, 2: int, 3: string} sku id => whether Reorder lists it; how many in all; the page it is (1 when the pages before
     *   it hold other products now, in any order of them); what the pages up to this one hold
     */
    private function find(int $sid, array $f, bool $figures, int $page, ?string $seen): array
    {
        $where = ['s.merged_into_sku_id IS NULL', 'NOT EXISTS (SELECT 1 FROM item_owner op WHERE op.open_sku = s.id)'];
        $params = [];
        if ($f['need']) {
            $where[] = 'rl.need = 1';
        }
        if ($f['by'] !== null) {
            // Its main products and those last bought there; every product also: those on file with it, and the ones Reorder does not list.
            $by = ['rl.supplier_id = ?', 'rl.last_supplier_id = ?'];
            array_push($params, $f['by'], $f['by']);
            if (!$f['need']) {
                $by[] = 'EXISTS (SELECT 1 FROM supplier_item f WHERE f.sku_id = s.id AND f.supplier_id = ? AND f.is_active = 1)';
                $params[] = $f['by'];
                $late = $this->lastBoughtUnlisted($f['by']);
                if ($late !== []) {
                    $by[] = 's.id IN (' . self::marks($late) . ')';
                    array_push($params, ...$late);
                }
            }
            $where[] = '(' . implode(' OR ', $by) . ')';
        }
        if ($f['brand'] !== '') {
            $where[] = 's.brand = ?';
            $params[] = $f['brand'];
        }
        if ($f['q'] !== '') {
            $s = SearchText::parse($f['q']);
            [$words, $values] = $s->allWords("CONCAT_WS(' ', s.name, s.brand, s.line, s.flavour)", 's.brand');
            $cw = $s->cwId();
            $any = array_values(array_filter([$words, $cw === null ? '' : 's.id = ?'], static fn (string $v): bool => $v !== ''));
            $where[] = $any === [] ? '1 = 0' : '(' . implode(' OR ', $any) . ')';
            array_push($params, ...$values, ...($cw === null ? [] : [$cw]));
        }
        $from = ($f['need'] ? 'FROM reorder_line rl JOIN sku s ON s.id = rl.sku_id AND rl.listed = 1' : 'FROM sku s LEFT JOIN reorder_line rl ON rl.sku_id = s.id AND rl.listed = 1')
            . ' WHERE ' . implode(' AND ', $where);
        $order = $figures ? str_replace('ORDER BY ', 'ORDER BY rl.sku_id IS NULL, ', ReorderLines::ORDER) . ', s.name, s.id' : 'ORDER BY s.brand IS NULL, s.brand, s.name, s.id';
        $db = $this->ctx->db;
        $listed = [];
        foreach ($db->all("SELECT s.id, rl.sku_id IS NOT NULL AS listed {$from} {$order} LIMIT " . $page * self::SIZE, $params) as $r) { // from the top: to know the pages before
            $listed[(int) $r['id']] = (int) $r['listed'] === 1;
        }
        $held = static function (int $pages) use ($listed): string {
            $ids = array_slice(array_keys($listed), 0, $pages * self::SIZE);
            sort($ids);
            return substr(hash('sha256', implode(',', $ids)), 0, 16);
        };
        if ($page > 1 && $seen !== null && !hash_equals($held($page - 1), $seen)) {
            $page = 1;
        }
        return [array_slice($listed, ($page - 1) * self::SIZE, self::SIZE, true), (int) $db->value("SELECT COUNT(*) {$from}", $params), $page, $held($page)];
    }

    /** @param list<int> $ids @return array{0: array<int, bool>, 1: int} the products, whether Reorder lists each; how many */
    private function found(array $ids): array
    {
        $listed = array_fill_keys($ids, false);
        foreach ($this->ctx->db->column('SELECT sku_id FROM reorder_line WHERE listed = 1 AND sku_id IN (' . self::marks($ids) . ')', $ids) as $id) {
            $listed[(int) $id] = true;
        }
        return [$listed, count($listed)];
    }

    /**
     * Products Reorder does not list (never sold, no smallest stock) that were last bought from a supplier: those it delivered, asked by the one rule of
     * "last bought". On the list the stored line says it (last_supplier_id).
     *
     * @return list<int>
     */
    private function lastBoughtUnlisted(int $supplier): array
    {
        $db = $this->ctx->db;
        $came = array_map('intval', $db->column('SELECT DISTINCT dl.sku_id FROM goods_receipt gr JOIN document_line dl ON dl.document_id = gr.document_id '
            . 'LEFT JOIN reorder_line rl ON rl.sku_id = dl.sku_id AND rl.listed = 1 WHERE gr.supplier_id = ? AND dl.sku_id IS NOT NULL AND rl.sku_id IS NULL', [$supplier]));
        return $came === [] ? [] : array_keys(array_filter((new LastBought($db))->of($came), static fn (array $b): bool => $b['supplier_id'] === $supplier));
    }

    /**
     * The rows as the page shows them, and what app.js fills a line with (the product box's own fields: PurchaseOrdersController::productChoice).
     *
     * @param array<int, bool> $listed find()
     * @param array<string, mixed>|null $exact PurchaseOrders::resolveCode()
     * @param int|null $doc the order the page is of (its own lines are not "another draft"; the page itself says what it holds already)
     * @return list<array<string, mixed>>
     */
    private function rows(int $sid, string $name, array $listed, bool $figures, ?array $exact, ?int $doc): array
    {
        if ($listed === []) {
            return [];
        }
        $db = $this->ctx->db;
        $ids = array_keys($listed);
        $marks = self::marks($ids);
        $products = [];
        foreach ($db->all('SELECT s.id, s.code, s.name, s.brand, c.discontinued, r.do_not_reorder FROM sku s LEFT JOIN item_card c ON c.sku_id = s.id '
            . "LEFT JOIN item_reorder r ON r.sku_id = s.id WHERE s.id IN ({$marks})", $ids) as $r) {
            $products[(int) $r['id']] = $r;
        }
        $lines = $figures ? array_column((new ReorderLines($db))->lines(array_keys(array_filter($listed))), null, 'sku_id') : [];
        [$packs, $every] = $this->packs($sid, $ids, $exact);
        $prices = new SupplierPrices($db);
        $bought = new LastBought($db);
        // An order says who a product was last bought from, whoever that is: the stored line's own (RF3), else asked now.
        $ask = $this->order ? array_values(array_filter($ids, static fn (int $id): bool => !isset($lines[$id]))) : [];
        $last = array_map(static fn (array $l): ?array => $l['last_bought'] ?? null, $lines) + ($ask === [] ? [] : $bought->priced($ask, $prices));
        // What this supplier has nothing on file for: the pack it brought itself last, though another one brought the product since.
        $its = $bought->packsFrom($sid, array_values(array_filter($ids, static fn (int $id): bool => !isset($packs[$id]))));
        $rows = [];
        foreach ($ids as $id) {
            // The supplier's own pack; else the one it brought last, else a case's as its barcode says, else single items.
            $rows[$id] = ['sku_id' => $id, 'sku_code' => $products[$id]['code'], 'name' => $products[$id]['name'], 'brand' => $products[$id]['brand']]
                + ($packs[$id] ?? ['supplier_item_id' => null, 'supplier_code' => null, 'purchase_unit' => null, 'last_pack_price' => null, 'moq' => 1, 'mult' => 1,
                    'units_per_pack' => ($exact['units_per_pack'] ?? 1) > 1 ? (int) $exact['units_per_pack'] : $its[$id] ?? 1]);
        }
        $now = $prices->of(array_map(static fn (array $r): array => ['supplier_id' => $sid] + $r, $rows));
        $stock = DocGrid::stock($db, $ids);
        $way = (new OnTheWay($db))->of($ids);
        $later = $this->order ? (new ReorderLater($db))->now($ids) : [];
        $drafts = $this->order ? $this->drafts($ids, $doc) : [];
        $invoices = $this->ctx->me()->can('invoices.view');
        $out = [];
        foreach ($rows as $id => $r) {
            $price = $now[$id] ?? null;
            $c = PurchaseOrdersController::productChoice($this->order ? $r + ['price_now' => $price['pack_price'] ?? null, 'unit_now' => $price['unit'] ?? null] : $r);
            $c['stock'] = (string) ($stock[$id]['on_hand'] ?? '');
            $c['coming'] = (string) ($stock[$id]['coming'] ?? '');
            $line = isset($lines[$id]) ? ReorderList::forPack($lines[$id], ['upp' => (int) $c['upp'], 'moq' => (int) $r['moq'], 'mult' => (int) $r['mult'],
                'pack_price' => $price['pack_price'] ?? null]) : null;
            $notes = $this->notes($name, $products[$id], $line, $drafts[$id] ?? null, $later[$id] ?? null, $way[$id] ?? null, $invoices,
                $r['supplier_item_id'] === null && !isset($its[$id]));
            $amount = (int) ($line['packs'] ?? 0);
            // The price of the line, and of now: on an order the same; an invoice's line takes the price on file, as its product box does.
            $on = $c['price'] === '' ? null : PoMath::e4($c['price']);
            $new = $price === null ? '' : PoMath::price((string) $price['pack_price']);
            $out[] = $c + [
                'id' => $id,
                'packs' => implode(' ', $every[$id] ?? []),
                'brand' => (string) $r['brand'],
                'amount' => $amount > 0 ? (string) $amount : '',
                'suggested' => $amount * (int) $c['upp'],
                'e4' => $on,
                'hand' => $notes !== [] || ($figures && $amount === 0),
                'notes' => $notes,
                'way' => (int) ($way[$id]['units'] ?? 0),
                'per_day' => $line === null ? null : ReorderList::perDay((int) $line['d_e6']),
                'days_left' => $line === null ? null : ReorderWhy::daysLeft($line['cover_now_e1']),
                'price_now' => $new,
                'price_words' => $price === null ? null : PriceFrom::words($price, $invoices),
                'price_was' => $price === null ? null : PriceFrom::was($price),
                'on_file' => !$this->order && $c['price'] !== '' && $c['price'] !== $new,
                // "Price now" is left out when it is the price of this list already.
                'last' => !$this->order || !isset($last[$id]) ? null : ReorderController::lastWords(['last_bought' => $last[$id], 'supplier_id' => $sid, 'upp' => (int) $c['upp']], $invoices),
            ];
        }
        return $out;
    }

    /**
     * What a person should know before ticking, the most important first; any of them keeps the row out of "Tick all".
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed>|null $line the Reorder line for this pack
     * @param array{supplier: string, units: int, more: int}|null $draft
     * @param array<string, mixed>|null $later
     * @param array<string, mixed>|null $way
     * @return list<string>
     */
    private function notes(string $name, array $product, ?array $line, ?array $draft, ?array $later, ?array $way, bool $invoices, bool $notBefore): array
    {
        $out = [];
        if ($draft !== null) {
            $out[] = $draft['more'] === 0 ? Words::say('FETCH', 'on_draft', $draft['supplier'], $draft['units']) : Words::say('FETCH', 'on_drafts', $draft['more'] + 1, $draft['units']);
        }
        if ($this->order && $way !== null) {
            // Reorder's own words (E1); its advice only where there is a suggestion to compare with.
            $on = Words::say('REORDER_ROW', 'way', ReorderController::wayLine($way, $invoices)) . '.';
            $out[] = $line === null || (int) $line['units'] === 0 ? $on : $on . ' ' . Words::REORDER_ROW[$way['units'] >= (int) $line['units'] ? 'way_covers' : 'way_tick'];
        }
        if ($later !== null) {
            $out[] = ReorderController::laterWords($later);
        }
        if ($this->order) {
            if ((int) ($product['discontinued'] ?? 0) === 1) {
                $out[] = Words::FETCH['discontinued'];
            } elseif ((int) ($product['do_not_reorder'] ?? 0) === 1) {
                $out[] = Words::FETCH['do_not_reorder'];
            } elseif (($line['never'] ?? null) !== null) {
                $out[] = Words::FETCH['blocked'];
            }
        }
        if ($notBefore) {
            $out[] = Words::say('FETCH', 'not_before', $name);
        }
        return $out;
    }

    /**
     * The document's supplier's pack of each product: in use, the main one first, else the smallest pack; for a code or a case's barcode the pack it names.
     * And every pack in use of each ("id:units"): a tick for one of them stays right while the list shows the product in another one.
     *
     * @param list<int> $ids
     * @param array<string, mixed>|null $exact
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, list<string>>}
     */
    private function packs(int $sid, array $ids, ?array $exact): array
    {
        $out = [];
        $every = [];
        $rows = $this->ctx->db->all('SELECT * FROM supplier_item WHERE supplier_id = ? AND is_active = 1 '
            . 'AND sku_id IN (' . self::marks($ids) . ') ORDER BY is_preferred DESC, units_per_pack, id', [$sid, ...$ids]);
        foreach ($rows as $r) {
            $every[(int) $r['sku_id']][] = $r['id'] . ':' . (int) $r['units_per_pack'];
        }
        foreach (($exact['supplier_item'] ?? null) !== null ? [$exact['supplier_item']] : $rows as $r) {
            $out[(int) $r['sku_id']] ??= ['supplier_item_id' => (int) $r['id'], 'units_per_pack' => (int) $r['units_per_pack'], 'supplier_code' => $r['supplier_code'],
                'purchase_unit' => (string) $r['purchase_unit'], 'last_pack_price' => $r['last_pack_price'], 'moq' => (int) $r['moq_packs'], 'mult' => (int) $r['order_multiple_packs']];
        }
        return [$out, $every];
    }

    /**
     * The other orders not confirmed yet that hold these products: the first one's supplier, how many more, the units on all of them.
     *
     * @param list<int> $ids
     * @return array<int, array{supplier: string, units: int, more: int}>
     */
    private function drafts(array $ids, ?int $doc): array
    {
        $out = [];
        foreach ($this->ctx->db->all("SELECT dl.sku_id, d.id, sup.name, SUM(dl.qty) AS units FROM document_line dl JOIN document d ON d.id = dl.document_id AND d.doc_type = 'PO' "
            . "AND d.status IN ('draft', 'awaiting_approval') JOIN purchase_order po ON po.document_id = d.id JOIN supplier sup ON sup.id = po.supplier_id "
            . 'WHERE dl.sku_id IN (' . self::marks($ids) . ') AND d.id <> ? GROUP BY dl.sku_id, d.id, sup.name ORDER BY d.id', [...$ids, $doc ?? 0]) as $r) {
            $had = $out[(int) $r['sku_id']] ?? null;
            $out[(int) $r['sku_id']] = $had === null ? ['supplier' => (string) $r['name'], 'units' => (int) $r['units'], 'more' => 0]
                : ['units' => $had['units'] + (int) $r['units'], 'more' => $had['more'] + 1] + $had;
        }
        return $out;
    }

    /** The filters' choices: the suppliers (this document's, and all we order from), the brands of our products. @return array{suppliers: list<array{id: int, name: string}>, brands: list<string>} */
    private function options(int $sid): array
    {
        $db = $this->ctx->db;
        return ['suppliers' => array_map(static fn (array $s): array => ['id' => (int) $s['id'], 'name' => (string) $s['name']],
            $db->all("SELECT id, name FROM supplier WHERE status <> 'inactive' OR id = ? ORDER BY name, id", [$sid])),
            'brands' => array_map('strval', $db->column("SELECT DISTINCT brand FROM sku WHERE merged_into_sku_id IS NULL AND brand <> '' ORDER BY brand"))];
    }

    /** @param list<mixed> $ids */
    private static function marks(array $ids): string
    {
        return implode(', ', array_fill(0, count($ids), '?'));
    }
}
