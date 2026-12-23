<?php

declare(strict_types=1);

namespace CW\Ui\Controller;

use CW\CwException;
use CW\Db;
use CW\OpResult;
use CW\Output\CsvWriter;
use CW\Suppliers\SupplierItems;
use CW\Suppliers\SupplierPrices;
use CW\Ui\Context;
use CW\Ui\FormOnce;
use CW\Ui\Html;
use CW\Ui\HtmlResponse;
use CW\Ui\PriceFrom;
use CW\Ui\UiRequest;
use CW\Ui\Words;

/**
 * Supplier items (IM4; docs/decisions.md I43-I44): a supplier's items (and their CSV), adding an item found by a search
 * (CW code, barcode or name words: Queries::searchSkus), one supplier item with its price history, its changes (version;
 * the preferred toggle) and a manual price. Every change goes through CW\Suppliers\SupplierItems (suppliers.manage); a new
 * supplier item and a manual price carry a FormOnce key (one effect however often the form is sent).
 */
final class SupplierItemsController
{
    /** The notices named in a redirect (their words: Words::SI_NOTICE). */
    public const NOTICES = Words::SI_NOTICE;

    public function index(Context $ctx): HtmlResponse
    {
        $s = $ctx->suppliers()->find($ctx->id());
        if ($s === null) {
            return self::noSupplier($ctx);
        }
        $canManage = $ctx->me()->can('suppliers.manage');
        $title = Words::say('SUPPLIER_ITEMS', 'title', (string) $s['name']);
        return $ctx->page('supplier_items', [
            's' => $s,
            'title' => $title,
            'rows' => self::rowsOf($ctx->db, (int) $s['id'], true, null, $ctx->me()->can('invoices.view')),
            'canManage' => $canManage,
            'lookOnly' => $canManage ? null : Words::whoCan('suppliers.manage'),
            'notice' => null,
        ], 200, ['title' => $title, 'active' => 'suppliers']);
    }

    public function csv(Context $ctx): HtmlResponse
    {
        $s = $ctx->suppliers()->find($ctx->id());
        if ($s === null) {
            return self::noSupplier($ctx);
        }
        $csv = new CsvWriter([['supplier', 'text'], ['cw_code', 'text'], ['item_name', 'text'], ['brand', 'text'], ['supplier_code', 'text'],
            ['supplier_description', 'text'], ['purchase_unit', 'text'], ['units_per_pack', 'number'], ['moq_packs', 'number'], ['order_multiple_packs', 'number'],
            ['lead_days', 'number'], ['preferred', 'text'], ['active', 'text'], ['last_pack_price', 'number'], ['last_price_on', 'text'], ['last_price_source', 'text'],
            ['unit_price', 'number'], ['last_po_pack_price', 'number'], ['last_po_on', 'text'], ['merged_into', 'text']]);
        foreach ($this->rows($ctx, (int) $s['id']) as $r) {
            $csv->add([$s['code'], $r['sku_code'], $r['sku_name'], $r['brand'], $r['supplier_code'], $r['supplier_description'], $r['purchase_unit'],
                (int) $r['units_per_pack'], (int) $r['moq_packs'], (int) $r['order_multiple_packs'], $r['lead_days'], (int) $r['is_preferred'] === 1,
                (int) $r['is_active'] === 1, $r['last_pack_price'], $r['last_price_on'], $r['last_price_source'],
                $r['last_pack_price'] === null ? null : SupplierItems::unitPrice((string) $r['last_pack_price'], (int) $r['units_per_pack']),
                $r['last_po_pack_price'], $r['last_po_on'], $r['merged_code']]);
        }
        return FilesController::download($csv->output(), 'text/csv; charset=utf-8', $s['code'] . '-items.csv');
    }

    public function newForm(Context $ctx): HtmlResponse
    {
        return $this->form($ctx, $ctx->id(), [], FormOnce::newKey(), 200, null);
    }

    public function create(Context $ctx): HtmlResponse
    {
        $supplierId = $ctx->id();
        $req = $ctx->req;
        $fields = [];
        foreach (['supplier_code', 'supplier_description', 'purchase_unit', 'units_per_pack', 'moq_packs', 'order_multiple_packs', 'lead_days'] as $k) {
            $fields[$k] = $req->field($k) ?? '';
        }
        $pref = $req->field('is_preferred');
        $fields['is_preferred'] = in_array($pref, ['1', '0'], true) ? $pref : SupplierItems::PREFERRED_AUTO;
        $sku = UiRequest::id($req->field('sku_id'));
        $price = trim($req->field('pack_price') ?? '');
        $priceOn = trim($req->field('effective_on') ?? '');
        $request = $fields + ['sku_id' => $sku, 'pack_price' => $price, 'effective_on' => $priceOn];
        try {
            if ($sku === null) {
                throw new CwException('choose_item', Words::SUPPLIER_ITEMS['choose_first'], 422, ['field' => 'sku_id']);
            }
            $r = FormOnce::run($ctx, 'ui.supplier_item.create', $request, static function (Db $db) use ($ctx, $supplierId, $sku, $fields, $price, $priceOn): OpResult {
                $i = $ctx->supplierItems()->create($ctx->caller(), $supplierId, $sku, $fields,
                    $price === '' ? null : ['pack_price' => $price, 'effective_on' => $priceOn === '' ? null : $priceOn]);
                return OpResult::of(303, ['result' => 'created', 'supplier_item_id' => (int) $i['id'],
                    'redirect' => Html::url('/ui/purchasing/supplier-items/' . (int) $i['id'], ['notice' => 'created'])]);
            });
        } catch (CwException $e) {
            return $this->form($ctx, $supplierId, $request + ['q' => $req->field('q') ?? ''], $req->field(FormOnce::FIELD) ?? FormOnce::newKey(), $e->httpStatus, $e);
        }
        return FormOnce::redirect($r);
    }

    public function show(Context $ctx): HtmlResponse
    {
        return $this->page($ctx, $ctx->id(), 200, null, self::NOTICES[$ctx->req->param('notice') ?? ''] ?? null);
    }

    public function update(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $req = $ctx->req;
        $version = UiRequest::id($req->field('version'));
        if ($version === null) {
            return $ctx->error(400, 'bad_version', Words::ERROR['bad_version']);
        }
        $svc = $ctx->supplierItems();
        try {
            $before = $svc->get($id);
            $toggle = $req->field('preferred');
            if ($toggle === '1' || $toggle === '0') {
                $after = $svc->setPreferred($ctx->caller(), $id, $toggle === '1', $version);
                $notice = (int) $after['version'] === (int) $before['version'] ? 'unchanged' : ($toggle === '1' ? 'preferred' : 'not_preferred');
            } else {
                $fields = [];
                foreach (['supplier_code', 'supplier_description', 'purchase_unit', 'units_per_pack', 'moq_packs', 'order_multiple_packs', 'lead_days'] as $k) {
                    $v = $req->field($k);
                    if ($v !== null) {
                        $fields[$k] = $v;
                    }
                }
                $fields['is_preferred'] = $req->field('is_preferred') === '1' ? '1' : '0';
                $fields['is_active'] = $req->field('is_active') === '1' ? '1' : '0';
                $after = $svc->update($ctx->caller(), $id, $version, $fields);
                $notice = (int) $after['version'] === (int) $before['version'] ? 'unchanged'
                    : ((int) $after['units_per_pack'] !== (int) $before['units_per_pack'] ? 'pack_changed' : 'saved');
            }
        } catch (CwException $e) {
            if ($e->errorCode === 'version_conflict') {
                return $this->page($ctx, $id, 409, new CwException('version_conflict', Words::BUY_ERROR['version_conflict'], 409));
            }
            return $this->page($ctx, $id, $e->httpStatus, $e);
        }
        return HtmlResponse::redirect(Html::url('/ui/purchasing/supplier-items/' . $id, ['notice' => $notice]));
    }

    public function price(Context $ctx): HtmlResponse
    {
        $id = $ctx->id();
        $req = $ctx->req;
        $request = ['pack_price' => trim($req->field('pack_price') ?? ''), 'effective_on' => trim($req->field('effective_on') ?? ''),
            'note' => trim($req->field('note') ?? '')];
        try {
            $r = FormOnce::run($ctx, 'ui.supplier_item.price', $request, static function (Db $db) use ($ctx, $id, $request): OpResult {
                $ctx->supplierItems()->recordPrice($ctx->caller(), $id, $request['pack_price'], $request['effective_on'] === '' ? null : $request['effective_on'],
                    $request['note'] === '' ? null : $request['note']);
                return OpResult::of(303, ['result' => 'price', 'redirect' => Html::url('/ui/purchasing/supplier-items/' . $id, ['notice' => 'price'])]);
            });
        } catch (CwException $e) {
            return $this->page($ctx, $id, $e->httpStatus, $e, null, $request, $req->field(FormOnce::FIELD));
        }
        return FormOnce::redirect($r);
    }

    // ------------------------------------------------------------------------------------------

    /**
     * One supplier item: details, the edit form, the preferred toggle, the price form and the history.
     *
     * @param array<string, string>|null $priceValues what the price form shows after a refusal
     */
    private function page(Context $ctx, int $id, int $status, ?CwException $error, ?string $notice = null, ?array $priceValues = null,
        ?string $priceKey = null): HtmlResponse
    {
        $svc = $ctx->supplierItems();
        $i = $svc->find($id);
        if ($i === null) {
            return $ctx->error(404, 'unknown_supplier_item', Words::BUY_ERROR['unknown_supplier_item'], ['/ui/purchasing/suppliers', Words::MENU['suppliers']]);
        }
        $s = $ctx->suppliers()->get((int) $i['supplier_id']);
        $sku = $ctx->db->one('SELECT s.id, s.code, s.name, s.brand, s.merged_into_sku_id, m.code AS merged_code FROM sku s LEFT JOIN sku m ON m.id = s.merged_into_sku_id '
            . 'WHERE s.id = ?', [(int) $i['sku_id']]);
        $others = $ctx->db->all(
            'SELECT i.id, i.sku_id, i.units_per_pack, i.purchase_unit, i.is_preferred, i.is_active, i.last_po_pack_price, s.id AS supplier_id, s.code AS supplier_code, s.name AS supplier_name, s.status '
            . 'FROM supplier_item i JOIN supplier s ON s.id = i.supplier_id WHERE i.sku_id = ? AND i.id <> ? ORDER BY i.is_preferred DESC, s.name',
            [(int) $i['sku_id'], $id],
        );
        $history = array_map(static fn (array $h): array => $h + ['pack_text' => Html::money($h['pack_price']), 'unit_text' => Html::money($h['unit_price']),
            'source_text' => match ((string) $h['source']) {
                'po' => Words::say('SUPPLIER_ITEMS', 'source_po', (string) ($h['document_number'] ?? $h['source_ref'] ?? '')),
                'import' => Words::SUPPLIER_ITEMS['source_import'],
                'invoice' => Words::SUPPLIER_ITEMS['source_invoice'],
                default => Words::SUPPLIER_ITEMS['source_manual'],
            }], $svc->history($id));
        $invoices = $ctx->me()->can('invoices.view');
        return $ctx->page('supplier_item', [
            'i' => self::shown($ctx->db, [$i + ['sku_code' => $sku['code'] ?? null, 'sku_name' => $sku['name'] ?? null, 'brand' => $sku['brand'] ?? null,
                'merged_into_sku_id' => $sku['merged_into_sku_id'] ?? null, 'merged_code' => $sku['merged_code'] ?? null]], $invoices)[0],
            's' => $s,
            'others' => self::shown($ctx->db, $others, $invoices),
            'history' => $history,
            'canManage' => $ctx->me()->can('suppliers.manage'),
            'priceKey' => $priceKey ?? FormOnce::newKey(),
            'priceValues' => $priceValues ?? ['pack_price' => '', 'effective_on' => '', 'note' => ''],
            'today' => $ctx->suppliers()->today(),
            'error' => $error === null ? null : self::plain($error),
            'title' => Words::say('SUPPLIER_ITEMS', 'one_title', (string) ($sku['name'] ?? ''), (string) $s['name']),
            'canSeeOrders' => $ctx->me()->can('purchasing.view'),
        ], $status, ['title' => Words::say('SUPPLIER_ITEMS', 'one_title', (string) ($sku['name'] ?? ''), (string) $s['name']), 'active' => 'suppliers', 'notice' => $notice]);
    }

    /**
     * The "add an item" form: a search (GET q), the items found, and the fields.
     *
     * @param array<string, mixed> $values
     */
    private function form(Context $ctx, int $supplierId, array $values, string $formKey, int $status, ?CwException $error): HtmlResponse
    {
        $s = $ctx->suppliers()->find($supplierId);
        if ($s === null) {
            return self::noSupplier($ctx);
        }
        $q = mb_substr(trim($ctx->req->param('q') ?? (string) ($values['q'] ?? '')), 0, 100);
        $chosen = UiRequest::id($ctx->req->param('sku_id')) ?? (isset($values['sku_id']) && is_int($values['sku_id']) ? $values['sku_id'] : null);
        $found = $q === '' ? [] : $ctx->queries()->searchSkus($q, 20);
        if ($chosen !== null && !in_array($chosen, array_map(static fn (array $r): int => (int) $r['id'], $found), true)) {
            $c = $ctx->queries()->skus([$chosen])[$chosen] ?? null;
            if ($c !== null) {
                array_unshift($found, $c);
            }
        }
        $have = [];
        if ($found !== []) {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $found);
            foreach ($ctx->db->all('SELECT sku_id, units_per_pack, purchase_unit FROM supplier_item WHERE supplier_id = ? AND sku_id IN ('
                . implode(', ', array_fill(0, count($ids), '?')) . ')', [$supplierId, ...$ids]) as $r) {
                $have[(int) $r['sku_id']][] = PurchaseOrdersController::pack((string) $r['purchase_unit'], (int) $r['units_per_pack']);
            }
        }
        $items = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'],
            'brand' => $r['brand'], 'merged' => $r['merged_into_sku_id'] !== null, 'have' => implode(', ', $have[(int) $r['id']] ?? [])], $found);
        $v = [];
        foreach (['supplier_code', 'supplier_description', 'purchase_unit', 'units_per_pack', 'moq_packs', 'order_multiple_packs', 'lead_days', 'pack_price',
            'effective_on'] as $k) {
            $v[$k] = isset($values[$k]) ? (string) $values[$k] : '';
        }
        $v['is_preferred'] = in_array($values['is_preferred'] ?? null, ['1', '0'], true) ? (string) $values['is_preferred'] : SupplierItems::PREFERRED_AUTO;
        return $ctx->page('supplier_item_form', [
            's' => $s,
            'q' => $q,
            'items' => $items,
            'chosen' => $chosen ?? (count($items) === 1 ? $items[0]['id'] : null),
            'v' => $v,
            'formKey' => $formKey,
            'today' => $ctx->suppliers()->today(),
            'error' => $error === null ? null : self::plain($error),
            'title' => Words::say('SUPPLIER_ITEMS', 'add_title', (string) $s['name']),
        ], $status, ['title' => Words::say('SUPPLIER_ITEMS', 'add_title', (string) $s['name']), 'active' => 'suppliers']);
    }

    /** @return list<array<string, mixed>> */
    private function rows(Context $ctx, int $supplierId): array
    {
        return self::rowsOf($ctx->db, $supplierId);
    }

    /**
     * A supplier's items, raw (the CSV) or with their display texts (`shown`: the items page and the supplier's "Items and packs" tab,
     * docs/decisions.md W9.3). Every one (the items page, the CSV), or the first $limit in the board's group order (the tab, W9.16: main
     * supplier, a backup supplier, no longer bought here; within a group by name and pack, as the board draws them), so only the last
     * group drawn can be cut. $invoices: who reads them may open the suppliers' invoices (PriceFrom::words).
     *
     * @return list<array<string, mixed>>
     */
    public static function rowsOf(Db $db, int $supplierId, bool $shown = false, ?int $limit = null, bool $invoices = false): array
    {
        $rows = $db->all(
            'SELECT i.*, k.code AS sku_code, k.name AS sku_name, k.brand, k.merged_into_sku_id, m.code AS merged_code FROM supplier_item i '
            . 'JOIN sku k ON k.id = i.sku_id LEFT JOIN sku m ON m.id = k.merged_into_sku_id WHERE i.supplier_id = ? '
            . ($limit === null ? 'ORDER BY i.is_active DESC, k.name, i.units_per_pack'
                : 'ORDER BY CASE WHEN i.is_active <> 1 THEN 2 WHEN i.is_preferred = 1 THEN 0 ELSE 1 END, k.name, i.units_per_pack, i.id LIMIT ' . max(1, $limit)),
            [$supplierId],
        );
        return $shown ? self::shown($db, $rows, $invoices) : $rows;
    }

    /**
     * The board of a supplier's products (docs/decisions.md W9.3): main supplier, a backup supplier, no longer bought here.
     *
     * @param list<array<string, mixed>> $rows rowsOf() rows
     * @return list<array{key: string, tone: string, name: string, rows: list<array<string, mixed>>}>
     */
    public static function board(array $rows): array
    {
        foreach ($rows as &$r) {
            $r['group'] = (int) $r['is_active'] !== 1 ? 'off' : ((int) $r['is_preferred'] === 1 ? 'main' : 'other');
        }
        unset($r);
        return Html::groups($rows, ['main' => ['done', Words::SUPPLIER_ITEMS['group_main']], 'other' => ['info', Words::SUPPLIER_ITEMS['group_other']],
            'off' => ['off', Words::SUPPLIER_ITEMS['group_off']]]);
    }

    /**
     * Supplier item rows with their display texts (money as £1,234.56, F397). The price shown is the supplier's price in force and where it comes
     * from (CW-1301, docs/decisions.md SP5), read for all of them at once; what is on file stays in the rows' own columns (the CSV, the history).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function shown(Db $db, array $rows, bool $invoices): array
    {
        $now = (new SupplierPrices($db))->of($rows);
        return array_map(static fn (array $r, int $i): array => $r + [
            'pack' => PurchaseOrdersController::pack((string) $r['purchase_unit'], (int) $r['units_per_pack']),
            'price_text' => $now[$i] === null ? null : Html::money($now[$i]['pack_price']),
            'unit_text' => $now[$i] === null ? null : Html::money(SupplierItems::unitPrice($now[$i]['pack_price'], (int) $r['units_per_pack'])),
            'po_text' => $r['last_po_pack_price'] === null ? null : Html::money($r['last_po_pack_price']),
            'price_words' => PriceFrom::words($now[$i], $invoices),
            'price_was' => PriceFrom::was($now[$i]),
        ], $rows, array_keys($rows));
    }

    private static function noSupplier(Context $ctx): HtmlResponse
    {
        return $ctx->error(404, 'unknown_supplier', Words::BUY_ERROR['unknown_supplier'], ['/ui/purchasing/suppliers', Words::MENU['suppliers']]);
    }

    /**
     * A refusal of SupplierItems in the page's words, by its error code (plan rule 18: the service's message stays the API's).
     * A code without words: the service's message, then "Nothing was saved."
     */
    public static function plain(CwException $e): string
    {
        $code = $e->errorCode;
        return match (true) {
            in_array($code, ['version_conflict', 'choose_item'], true) => $e->getMessage(),
            isset(Words::ERROR[$code]) && !str_contains(Words::ERROR[$code], '%') => Words::ERROR[$code],
            isset(Words::BUY_ERROR[$code]) && $code !== 'other' => Words::BUY_ERROR[$code],
            default => Words::say('BUY_ERROR', 'other', PurchaseOrdersController::sentence($e->getMessage())),
        };
    }

    /** "box ×24", "each" (one central unit), "case ×6". */
    public static function pack(string $unit, int $upp): string
    {
        return $upp === 1 && $unit === 'each' ? 'each' : "{$unit} ×{$upp}";
    }

    /** £1.50, £0.1234 (at least 2 decimals, trailing zeros beyond them dropped); null for null. */
    public static function gbp(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = (string) $v;
        if (str_contains($s, '.')) {
            [$i, $f] = explode('.', $s, 2);
            $f = rtrim($f, '0');
            $s = $i . '.' . str_pad($f, 2, '0');
        } else {
            $s .= '.00';
        }
        return '£' . $s;
    }
}
