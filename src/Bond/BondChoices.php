<?php

declare(strict_types=1);

namespace CW\Bond;

use CW\Db;
use CW\Ui\SearchText;

/**
 * What the Bond pages' dropdowns offer (CW-1306; docs/decisions.md BE1-BE5): the products of a new put-in, take-out, move or count sheet, the items
 * that may be allowed in the bond, and the places a line may use, each with the figure that matters. Read only: no lock, no price, no cost. Every
 * list is ONE statement of at most SHOWN rows (one more is read to know whether there are more), whatever is typed.
 *
 * The search is the house's (SearchText): every word of the name, brand, line and flavour in any order, a CW number however it is written, a
 * barcode as the scanner sends it. What was named exactly (a barcode, a CW number written whole, a place's code) comes first and says so (`exact`):
 * a scan and Enter picks it.
 */
final class BondChoices
{
    /** The rows a list shows at most. */
    public const SHOWN = 50;
    /** The kinds of product lists. */
    public const KINDS = ['put_in', 'take_out', 'move', 'count'];

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * The products of a line. put_in: the items allowed in the bond, `units` what the warehouse here holds of each, only with $showHere (a job that sees
     * only the bond sees no stock figure of the warehouse here: null), the ones with stock here first. take_out, move: what the bond holds now, `units`
     * all its places together, `one` the place when only ONE holds it and it is not being counted. count: the allowed items, no figure (a blind count).
     *
     * @return array{rows: list<array{sku_id: int, code: string, name: string, units: ?int, one: ?string, exact: bool}>, more: bool}
     */
    public function products(int $bondId, string $kind, string $q = '', bool $showHere = false): array
    {
        [$where, $args, $exact, $exactArgs] = self::find($q);
        if ($kind === 'take_out' || $kind === 'move') {
            $rows = $this->db->all("SELECT k.id, k.code, k.name, SUM(s.qty) AS units, COUNT(*) AS places, MAX(p.open_count_doc_id IS NOT NULL) AS counting, MIN(p.code) AS place, "
                . "MIN(p.name) AS place_name, {$exact} AS hit FROM bond_stock s JOIN bond_place p ON p.id = s.place_id AND p.warehouse_id = ? JOIN sku k ON k.id = s.sku_id "
                . "WHERE s.qty > 0{$where} GROUP BY k.id, k.code, k.name ORDER BY hit DESC, k.name, k.id LIMIT " . (self::SHOWN + 1), [...$exactArgs, $bondId, ...$args]);
        } elseif ($kind === 'put_in' && $showHere) {
            $rows = $this->db->all("SELECT k.id, k.code, k.name, COALESCE(h.on_hand, 0) AS units, {$exact} AS hit FROM bond_item i JOIN sku k ON k.id = i.active_sku_id "
                . 'LEFT JOIN stock_balance h ON h.sku_id = k.id AND h.warehouse_id = (SELECT w.id FROM warehouse w WHERE w.code = ?) '
                . "WHERE i.active_sku_id IS NOT NULL{$where} ORDER BY hit DESC, COALESCE(h.on_hand, 0) > 0 DESC, k.name, k.id LIMIT " . (self::SHOWN + 1),
                [...$exactArgs, BondGuard::HERE, ...$args]);
        } else {
            $rows = $this->db->all("SELECT k.id, k.code, k.name, NULL AS units, {$exact} AS hit FROM bond_item i JOIN sku k ON k.id = i.active_sku_id "
                . "WHERE i.active_sku_id IS NOT NULL{$where} ORDER BY hit DESC, k.name, k.id LIMIT " . (self::SHOWN + 1), [...$exactArgs, ...$args]);
        }
        return self::shown($rows, static fn (array $r): array => ['sku_id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => self::flat((string) $r['name']),
            'units' => $r['units'] === null ? null : (int) $r['units'],
            'one' => (int) ($r['places'] ?? 0) === 1 && (int) $r['counting'] === 0 ? self::placeText((string) $r['place'], (string) $r['place_name']) : null,
            'exact' => (int) $r['hit'] === 1]);
    }

    /**
     * Every CW item (joined ones left out) for "Allow items in the bond": `off` = 'allowed' (in the bond's list already) or 'own' (a shop's own goods: the
     * bond holds our own stock only), null for one that may be ticked.
     *
     * @return array{rows: list<array{sku_id: int, code: string, name: string, off: ?string, exact: bool}>, more: bool}
     */
    public function toAllow(string $q = ''): array
    {
        [$where, $args, $exact, $exactArgs] = self::find($q);
        $rows = $this->db->all("SELECT k.id, k.code, k.name, {$exact} AS hit, EXISTS (SELECT 1 FROM bond_item i WHERE i.active_sku_id = k.id) AS allowed, "
            . 'EXISTS (SELECT 1 FROM item_owner o WHERE o.open_sku = k.id) AS own FROM sku k '
            . "WHERE k.merged_into_sku_id IS NULL{$where} ORDER BY hit DESC, k.name, k.id LIMIT " . (self::SHOWN + 1), [...$exactArgs, ...$args]);
        return self::shown($rows, static fn (array $r): array => ['sku_id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => self::flat((string) $r['name']),
            'off' => (int) $r['allowed'] === 1 ? 'allowed' : ((int) $r['own'] === 1 ? 'own' : null), 'exact' => (int) $r['hit'] === 1]);
    }

    /**
     * The places stock may go ONTO (BondService::checkInto: on, not being counted, a level only while none of its lines is on): the empty ones first,
     * then in the walking order, each with what is on it now: `items` how many different ones, the one with the most units (`first`, `first_units`). A
     * place named by its whole code that can take none is listed too, `off` saying why (counting | split | off | full): a scanned label is never "not found".
     * $skuId: the line's product, when it has one: a place that holds PLACE_ITEMS_MAX other items already can take no more of it (BE25; BondService's rule).
     *
     * @return array{rows: list<array{place_id: int, code: string, name: string, items: int, first: ?string, first_units: int, off: ?string, exact: bool}>, more: bool}
     */
    public function placesInto(int $bondId, string $q = '', ?int $skuId = null): array
    {
        [$where, $args, $code] = self::findPlace($q);
        $rows = $this->db->all('SELECT t.*, (SELECT k.name FROM bond_stock s JOIN sku k ON k.id = s.sku_id WHERE s.place_id = t.id AND s.qty > 0 ORDER BY s.qty DESC, s.sku_id LIMIT 1) AS first_name, '
            . '(SELECT MAX(s.qty) FROM bond_stock s WHERE s.place_id = t.id) AS first_units '
            . 'FROM (SELECT u.* FROM (SELECT p.id, p.code, p.name, p.sort_key, p.code = ? AS hit, '
            . "CASE WHEN p.is_active = 0 THEN 'off' WHEN p.open_count_doc_id IS NOT NULL THEN 'counting' "
            . "WHEN p.parent_id IS NULL AND EXISTS (SELECT 1 FROM bond_place c WHERE c.parent_id = p.id AND c.is_active = 1) THEN 'split' "
            . ($skuId === null ? '' : 'WHEN (SELECT COUNT(*) FROM bond_stock o WHERE o.place_id = p.id AND o.qty > 0 AND o.sku_id <> ?) >= ' . BondService::PLACE_ITEMS_MAX . " THEN 'full' ") . 'END AS off, '
            . '(SELECT COUNT(*) FROM bond_stock s WHERE s.place_id = p.id AND s.qty > 0) AS items '
            . "FROM bond_place p WHERE p.warehouse_id = ?{$where}) u WHERE u.off IS NULL OR u.hit = 1 "
            . 'ORDER BY u.hit DESC, u.items > 0, u.sort_key, u.id LIMIT ' . (self::SHOWN + 1) . ') t ORDER BY t.hit DESC, t.items > 0, t.sort_key, t.id', [$code, ...($skuId === null ? [] : [$skuId]), $bondId, ...$args]);
        return self::shown($rows, static fn (array $r): array => ['place_id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => self::flat((string) $r['name']),
            'items' => (int) $r['items'], 'first' => $r['first_name'] === null ? null : self::flat((string) $r['first_name']), 'first_units' => (int) $r['first_units'],
            'off' => $r['off'] === null ? null : (string) $r['off'], 'exact' => (int) $r['hit'] === 1]);
    }

    /**
     * The places that hold one item, in the walking order, each with its units of it; one being counted is listed `off` (nothing leaves it meanwhile).
     *
     * @return array{rows: list<array{place_id: int, code: string, name: string, units: int, off: ?string, exact: bool}>, more: bool}
     */
    public function placesFrom(int $bondId, int $skuId, string $q = ''): array
    {
        [$where, $args, $code] = self::findPlace($q);
        $rows = $this->db->all("SELECT p.id, p.code, p.name, s.qty, p.open_count_doc_id, p.code = ? AS hit FROM bond_stock s JOIN bond_place p ON p.id = s.place_id "
            . "WHERE s.sku_id = ? AND s.qty > 0 AND p.warehouse_id = ?{$where} ORDER BY hit DESC, p.sort_key, p.id LIMIT " . (self::SHOWN + 1), [$code, $skuId, $bondId, ...$args]);
        return self::shown($rows, static fn (array $r): array => ['place_id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => self::flat((string) $r['name']),
            'units' => (int) $r['qty'], 'off' => $r['open_count_doc_id'] === null ? null : 'counting', 'exact' => (int) $r['hit'] === 1]);
    }

    /**
     * The figures beside the lines a form is drawn with (a take-out started from the stock page, a refused form): by item id, what the warehouse here
     * holds (only with $showHere) and what each place of the bond holds of it. Two statements at most, however many lines.
     *
     * @param list<int> $skuIds
     * @return array{here: array<int, int>, places: array<int, array<string, array{units: int, name: string, counting: bool}>>} places: item id => code => what it holds
     */
    public function figures(int $bondId, array $skuIds, bool $showHere): array
    {
        $ids = array_values(array_unique(array_filter($skuIds, static fn (int $i): bool => $i > 0)));
        $out = ['here' => [], 'places' => []];
        if ($ids === []) {
            return $out;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        if ($showHere) {
            foreach ($this->db->all("SELECT k.id, COALESCE(h.on_hand, 0) AS units FROM sku k LEFT JOIN stock_balance h ON h.sku_id = k.id "
                . "AND h.warehouse_id = (SELECT w.id FROM warehouse w WHERE w.code = ?) WHERE k.id IN ({$in})", [BondGuard::HERE, ...$ids]) as $r) {
                $out['here'][(int) $r['id']] = (int) $r['units'];
            }
        }
        foreach ($this->db->all('SELECT s.sku_id, p.code, p.name, s.qty, p.open_count_doc_id FROM bond_stock s JOIN bond_place p ON p.id = s.place_id '
            . "WHERE p.warehouse_id = ? AND s.qty > 0 AND s.sku_id IN ({$in}) ORDER BY s.sku_id, p.sort_key, p.id", [$bondId, ...$ids]) as $r) {
            $out['places'][(int) $r['sku_id']][(string) $r['code']] = ['units' => (int) $r['qty'], 'name' => (string) $r['name'], 'counting' => $r['open_count_doc_id'] !== null];
        }
        return $out;
    }

    /** A place as the forms write it: its code, then its own name when it has one ("A1-3 Blue shelf"). */
    public static function placeText(string $code, string $name): string
    {
        $name = self::flat($name);
        return $name === '' || $name === $code ? $code : $code . ' ' . $name;
    }

    /** An item as the forms write it: "CW-000123 Name". */
    public static function itemText(string $code, string $name): string
    {
        return trim($code . ' ' . self::flat($name));
    }

    /**
     * What was typed as a condition on the item k, as the dropdowns read it, for the Bond lists' own searches (BE26): the condition and its values, null
     * for nothing typed.
     *
     * @return array{0: string, 1: list<int|string>}|null
     */
    public static function matches(string $q): ?array
    {
        [$where, $args] = self::find($q);
        return $where === '' ? null : [substr($where, strlen(' AND ')), $args];
    }

    /**
     * What was typed as a condition on the item k (' AND (...)', '' for nothing typed) and "it was named exactly" (1 or 0) for the order.
     *
     * @return array{0: string, 1: list<int|string>, 2: string, 3: list<int|string>}
     */
    private static function find(string $q): array
    {
        // an item pasted as CW writes it everywhere ("CW-000123 Name"): its number names it, as in the form's box (BondViews::skuFromText)
        $s = SearchText::parse(preg_match('/^\s*(CW-\d{6,})\s+\S/i', $q, $m) === 1 ? $m[1] : $q);
        if ($s->isEmpty()) {
            return ['', [], '0', []];
        }
        $or = [];
        $args = [];
        $exact = [];
        $exactArgs = [];
        if ($s->codes !== []) {
            $code = 'EXISTS (SELECT 1 FROM sku_barcode b WHERE b.sku_id = k.id AND b.is_usable = 1 AND b.barcode IN (' . implode(',', array_fill(0, count($s->codes), '?')) . '))';
            $or[] = $code;
            $exact[] = $code;
            array_push($args, ...$s->codes);
            array_push($exactArgs, ...$s->codes);
        }
        $cw = $s->cwId();
        if ($cw !== null) {
            $or[] = 'k.id = ?';
            $args[] = $cw;
            // "CW-000123", "#123", or the six digits of a label: named exactly; a short bare number may be a strength or a puff count
            if ($s->explicitCw() || strlen($s->text) >= 6) {
                $exact[] = 'k.id = ?';
                $exactArgs[] = $cw;
            }
        }
        if (!$s->explicitCw()) {
            [$words, $params] = $s->allWords("CONCAT_WS(' ', k.name, k.brand, k.line, k.flavour)", 'k.brand');
            if ($words !== '') {
                $or[] = $words;
                array_push($args, ...$params);
            }
        }
        return [$or === [] ? ' AND 0' : ' AND (' . implode(' OR ', $or) . ')', $args, $exact === [] ? '0' : '(' . implode(' OR ', $exact) . ')', $exactArgs];
    }

    /**
     * What was typed as a condition on the place p: the start of its code, or words of its name; or both as the form's box writes it ("A2 Top shelf");
     * and its whole code as a label's QR gives it.
     *
     * @return array{0: string, 1: list<string>, 2: string}
     */
    private static function findPlace(string $q): array
    {
        $q = trim((string) preg_replace('/\s+/u', ' ', $q));
        if ($q === '') {
            return ['', [], ''];
        }
        $code = strtoupper(str_replace(' ', '', $q));
        $like = [addcslashes($code, '%_\\') . '%', '%' . addcslashes($q, '%_\\') . '%'];
        if (PlaceCode::parse($code) === null && preg_match('/^([A-Za-z]{1,2}[1-9](?:-[1-9]\d?)?) (.+)$/Du', $q, $m) === 1) {
            return [' AND (p.code LIKE ? OR p.name LIKE ? OR (p.code = ? AND p.name = ?))', [...$like, strtoupper($m[1]), $m[2]], strtoupper($m[1])];
        }
        return [' AND (p.code LIKE ? OR p.name LIKE ?)', $like, $code];
    }

    /**
     * @param list<array<string, mixed>> $rows at most SHOWN + 1 of them
     * @param \Closure(array<string, mixed>): array<string, mixed> $as
     * @return array{rows: list<array<string, mixed>>, more: bool}
     */
    private static function shown(array $rows, \Closure $as): array
    {
        return ['rows' => array_map($as, array_slice($rows, 0, self::SHOWN)), 'more' => count($rows) > self::SHOWN];
    }

    private static function flat(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }
}
