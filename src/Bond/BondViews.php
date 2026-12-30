<?php

declare(strict_types=1);

namespace CW\Bond;

use CW\Clock;
use CW\Db;
use CW\Matching\Gtin;
use CW\Receiving\ReceiptMath;
use CW\Settings;

/**
 * What the Bond pages show (CW-1279; PLAN s9, docs/decisions.md BW27-): read only, no lock, never a price, a cost or a customer. Every list is
 * bounded (LIMIT) and every figure comes from the bond's own tables: the places (bond_place), what they hold (bond_stock), the records
 * (bond_doc, bond_line with their posting snapshot) and the journal (bond_journal). The pages call BondService for every change.
 *
 * ml of a line = its units x the ml per unit kept on the line when it was posted (the snapshot, never today's card); the duty = the line's own
 * duty_pence (rounded once on the line at posting). A take-out posted before bond.duty_from is a trial: its duty is shown, "no duty owed".
 */
final class BondViews
{
    /** The most rows a list page draws (its CSV holds them all, in pages of EXPORT_CHUNK, all read in ONE snapshot: export*()). */
    public const PAGE_ROWS = 500;
    public const EXPORT_CHUNK = 2000;
    /**
     * A take-out line whose duty is not known (fix round 2, #19, BW54; the HMRC page's line and its totals, one rule): the duty status not said, or
     * duty-liable with no ml or no duty worked out (a device kit with ml: ReceiptMath gives none). A line not liable is "no duty", known.
     */
    public const UNKNOWN_SQL = '(t.duty_liable IS NULL OR (t.duty_liable = 1 AND (t.liquid_ml IS NULL OR t.duty_pence IS NULL)))';
    /** The admitted items a page of Allowed items lists (#26; "Admitted items" until CW-1306, BE19). */
    public const ITEMS_PAGE = 100;
    /** The item names a record's row on its list says (then "and 2 more"). */
    public const ITEMS_SHOWN = 2;
    /** By item: the places named in a row (CW-1306, BE26); then "and N more". */
    public const PLACES_SHOWN = 6;
    /** The kinds of the records' list pages and their paths under /ui/bond. */
    public const KIND_PATH = ['put_in' => 'put-ins', 'take_out' => 'take-outs', 'move' => 'moves', 'count' => 'counts', 'correction' => 'corrections'];

    /** @param int $exportChunk rows per read of a file (EXPORT_CHUNK; tests make it small) */
    public function __construct(private readonly Db $db, private readonly int $exportChunk = self::EXPORT_CHUNK)
    {
    }

    /** @return array{id: int, code: string, name: string, is_active: bool}|null */
    public function bond(): ?array
    {
        return BondService::bondWarehouse($this->db);
    }

    /**
     * Every place of the bond (levels and their lines), in the walking order (CW-1283: bond_place.sort_key, PlaceCode: bay A first, Z before AA,
     * a level just before its lines, A1-2 before A1-10), with what each holds now. `lines`: every line a level ever had (a level that has lines is
     * never split again: add a line); `active_lines`: its lines switched on now (fix round 2, #17, BW52): a level with none of them on takes stock
     * and is counted as a place of its own (BondService::checkInto, openCount), so the pages offer it by that figure.
     *
     * @return list<array{id: int, code: string, name: string, parent_id: ?int, is_active: bool, counting: ?int, units: int, items: int, lines: int, active_lines: int}>
     */
    public function places(int $bondId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT p.id, p.code, p.name, p.parent_id, p.is_active, p.open_count_doc_id, '
            . '(SELECT COALESCE(SUM(s.qty), 0) FROM bond_stock s WHERE s.place_id = p.id) AS units, '
            . '(SELECT COUNT(*) FROM bond_stock s WHERE s.place_id = p.id AND s.qty > 0) AS items, '
            . '(SELECT COUNT(*) FROM bond_place c WHERE c.parent_id = p.id) AS lines_n, '
            . '(SELECT COUNT(*) FROM bond_place c WHERE c.parent_id = p.id AND c.is_active = 1) AS active_lines '
            . 'FROM bond_place p WHERE p.warehouse_id = ? ORDER BY p.sort_key, p.id LIMIT ' . BondService::PLACES_MAX, [$bondId]) as $r) {
            $out[] = ['id' => (int) $r['id'], 'code' => (string) $r['code'], 'name' => (string) $r['name'], 'parent_id' => $r['parent_id'] === null ? null : (int) $r['parent_id'],
                'is_active' => (int) $r['is_active'] === 1, 'counting' => $r['open_count_doc_id'] === null ? null : (int) $r['open_count_doc_id'],
                'units' => (int) $r['units'], 'items' => (int) $r['items'], 'lines' => (int) $r['lines_n'], 'active_lines' => (int) $r['active_lines']];
        }
        return $out;
    }

    /**
     * What is in every place now (CW-1306, BE16): the $each items with the most units of each place, and how many more it holds. ONE statement for the
     * whole Places page, never one per place.
     *
     * @return array<int, array{items: list<array{name: string, units: int}>, more: int}> place id => what it holds (a place that holds nothing is not in it)
     */
    public function contents(int $bondId, int $each = 2): array
    {
        $out = [];
        foreach ($this->db->all('SELECT t.place_id, t.name, t.qty, t.n FROM (SELECT s.place_id, k.name, s.qty, COUNT(*) OVER (PARTITION BY s.place_id) AS n, '
            . 'ROW_NUMBER() OVER (PARTITION BY s.place_id ORDER BY s.qty DESC, k.name, k.id) AS nth FROM bond_stock s JOIN bond_place p ON p.id = s.place_id JOIN sku k ON k.id = s.sku_id '
            . 'WHERE p.warehouse_id = ? AND s.qty > 0) t WHERE t.nth <= ? ORDER BY t.place_id, t.nth', [$bondId, max(1, $each)]) as $r) {
            $id = (int) $r['place_id'];
            $out[$id] ??= ['items' => [], 'more' => 0];
            $out[$id]['items'][] = ['name' => (string) $r['name'], 'units' => (int) $r['qty']];
            $out[$id]['more'] = max(0, (int) $r['n'] - count($out[$id]['items']));
        }
        return $out;
    }

    /**
     * Each bay the bond has, with its top level (round 2, Codex M5): its own grouped read of the levels (bond_place.sort_key = bay number x 1000
     * + level x 100 + line), never taken from the places list, so the free bays and each bay's next level are right however long the list.
     *
     * @return array<string, int> bay letters => its top level, in the walking order
     */
    public function bayLevels(int $bondId): array
    {
        $out = [];
        foreach ($this->db->all('SELECT sort_key DIV 1000 AS bay_no, MAX((sort_key DIV 100) MOD 10) AS top FROM bond_place WHERE warehouse_id = ? AND parent_id IS NULL '
            . 'GROUP BY bay_no ORDER BY bay_no', [$bondId]) as $r) {
            $n = (int) $r['bay_no'];
            if ($n >= 1 && $n <= PlaceCode::BAYS_ALLOWED) {
                $out[PlaceCode::bayLetters($n)] = (int) $r['top'];
            }
        }
        return $out;
    }

    /** @return list<int> the ids of $ids that are places of the bond (in the walking order) */
    public function placeIds(int $bondId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        return array_map('intval', $this->db->column('SELECT id FROM bond_place WHERE warehouse_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?'))
            . ') ORDER BY sort_key, id', [$bondId, ...$ids]));
    }

    /**
     * What each place holds now (qty > 0), places in the walking order then the items by name; $q finds a place code or name, an item's code or name.
     *
     * @return list<array{place_id: int, place: string, place_name: string, counting: ?int, sku_id: int, code: string, name: string, barcode: ?string, qty: int, ml: ?string, ml_total: ?string}>
     */
    public function stockByPlace(int $bondId, string $q = '', int $limit = self::PAGE_ROWS, int $offset = 0): array
    {
        [$where, $args] = self::find($q, ['p.code', 'p.name', 'k.code', 'k.name'], true);
        $rows = $this->db->all('SELECT p.id AS place_id, p.code AS place, p.name AS place_name, p.open_count_doc_id, k.id AS sku_id, k.code, k.name, s.qty, c.liquid_ml, '
            . '(SELECT MIN(b.barcode) FROM sku_barcode b WHERE b.sku_id = k.id AND b.is_usable = 1) AS barcode '
            . 'FROM bond_stock s JOIN bond_place p ON p.id = s.place_id JOIN sku k ON k.id = s.sku_id LEFT JOIN item_card c ON c.sku_id = k.id '
            . "WHERE p.warehouse_id = ? AND s.qty > 0{$where} ORDER BY p.sort_key, p.id, k.name, k.id LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), [$bondId, ...$args]);
        return array_map(static fn (array $r): array => ['place_id' => (int) $r['place_id'], 'place' => (string) $r['place'], 'place_name' => (string) $r['place_name'],
            'counting' => $r['open_count_doc_id'] === null ? null : (int) $r['open_count_doc_id'], 'sku_id' => (int) $r['sku_id'], 'code' => (string) ($r['code'] ?? ''), 'name' => (string) $r['name'], 'barcode' => $r['barcode'] === null ? null : (string) $r['barcode'],
            'qty' => (int) $r['qty'], 'ml' => self::ml($r['liquid_ml']), 'ml_total' => self::mlTotal((int) $r['qty'], $r['liquid_ml'])], $rows);
    }

    /**
     * Where one item stands in the bond (CW-1306 BE20: the item page's cell): the codes of the first $show places that hold it now, in the walking order,
     * how many hold it in all (BE29), and whether the bond may hold it (an open admission).
     *
     * @return array{places: list<string>, count: int, allowed: bool}
     */
    public function whereIs(int $bondId, int $skuId, int $show): array
    {
        $rows = $this->db->all('SELECT p.code, COUNT(*) OVER () AS n FROM bond_stock s JOIN bond_place p ON p.id = s.place_id '
            . 'WHERE p.warehouse_id = ? AND s.sku_id = ? AND s.qty > 0 ORDER BY p.sort_key, p.id LIMIT ' . max(1, $show), [$bondId, $skuId]);
        return ['places' => array_map('strval', array_column($rows, 'code')), 'count' => (int) ($rows[0]['n'] ?? 0),
            'allowed' => $this->db->value('SELECT 1 FROM bond_item WHERE active_sku_id = ?', [$skuId]) !== null];
    }

    /**
     * Each item the bond holds or ever held while admitted: units now in its places, the places (`places` how many, `at` the first PLACES_SHOWN of them in
     * the walking order: CW-1306, BE26), and its ml (today's card: what is there now). `counting`: the count sheet of its first place when every place that
     * holds it is being counted (nothing can leave it now: BE29), else null.
     *
     * @return list<array{sku_id: int, code: string, name: string, barcode: ?string, units: int, places: int, at: list<array{code: string, units: int}>, counting: ?int, ml: ?string, ml_total: ?string, admitted: bool}>
     */
    public function stockByItem(int $bondId, string $q = ''): array
    {
        [$where, $args] = self::find($q, ['k.code', 'k.name'], true);
        $rows = $this->db->all('SELECT k.id AS sku_id, k.code, k.name, c.liquid_ml, '
            . '(SELECT MIN(b.barcode) FROM sku_barcode b WHERE b.sku_id = k.id AND b.is_usable = 1) AS barcode, '
            . 'COALESCE(SUM(s.qty), 0) AS units, COUNT(DISTINCT IF(s.qty > 0, s.place_id, NULL)) AS places, '
            . "GROUP_CONCAT(IF(s.qty > 0, CONCAT(p.code, ' ', s.qty), NULL) ORDER BY p.sort_key, p.id SEPARATOR ',') AS at_places, "
            . 'IF(SUM(s.qty > 0 AND p.open_count_doc_id IS NULL) = 0, SUBSTRING_INDEX(GROUP_CONCAT(IF(s.qty > 0, p.open_count_doc_id, NULL) ORDER BY p.sort_key, p.id), \',\', 1), NULL) AS counting, '
            . '(SELECT COUNT(*) FROM bond_item i WHERE i.active_sku_id = k.id) AS admitted '
            . 'FROM sku k LEFT JOIN item_card c ON c.sku_id = k.id '
            . 'LEFT JOIN (bond_stock s JOIN bond_place p ON p.id = s.place_id AND p.warehouse_id = ?) ON s.sku_id = k.id '
            . "WHERE (EXISTS (SELECT 1 FROM bond_item i WHERE i.sku_id = k.id) OR EXISTS (SELECT 1 FROM bond_stock s2 JOIN bond_place p2 ON p2.id = s2.place_id "
            . "WHERE p2.warehouse_id = ? AND s2.sku_id = k.id AND s2.qty > 0)){$where} GROUP BY k.id, k.code, k.name, c.liquid_ml ORDER BY COALESCE(SUM(s.qty), 0) > 0 DESC, k.name, k.id LIMIT "
            . self::PAGE_ROWS, [$bondId, $bondId, ...$args]);
        return array_map(static fn (array $r): array => ['sku_id' => (int) $r['sku_id'], 'code' => (string) ($r['code'] ?? ''), 'name' => (string) $r['name'],
            'barcode' => $r['barcode'] === null ? null : (string) $r['barcode'], 'units' => (int) $r['units'], 'places' => (int) $r['places'],
            'at' => self::firstPlaces((string) ($r['at_places'] ?? '')), 'counting' => $r['counting'] === null ? null : (int) $r['counting'], 'ml' => self::ml($r['liquid_ml']),
            'ml_total' => self::mlTotal((int) $r['units'], $r['liquid_ml']), 'admitted' => (int) $r['admitted'] > 0], $rows);
    }

    /** "A1-2 4500,A2 1000,...": the first PLACES_SHOWN of them (the database may cut the end of a very long list, never these). @return list<array{code: string, units: int}> */
    private static function firstPlaces(string $list): array
    {
        return $list === '' ? [] : array_map(static function (string $one): array {
            [$code, $units] = explode(' ', $one);
            return ['code' => $code, 'units' => (int) $units];
        }, array_slice(explode(',', $list), 0, self::PLACES_SHOWN));
    }

    /** @return array{units: int, places: int, items: int} the bond's totals now */
    public function totals(int $bondId): array
    {
        $r = $this->db->one('SELECT COALESCE(SUM(s.qty), 0) AS units, COUNT(DISTINCT s.place_id) AS places, COUNT(DISTINCT s.sku_id) AS items FROM bond_stock s '
            . 'JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? AND s.qty > 0', [$bondId]) ?? ['units' => 0, 'places' => 0, 'items' => 0];
        return ['units' => (int) $r['units'], 'places' => (int) $r['places'], 'items' => (int) $r['items']];
    }

    /**
     * The admitted items (open periods first, then the ended ones), with what the bond holds of each: ITEMS_PAGE a page from $page (0 first),
     * $q finds an item's CW number, name or barcode (fix round 2, #26, BW55: every admission is reachable however many there are, the open ones
     * first). An open admission shows its item's opening closed when ANY of its periods closed it (#6, BW49: closed for good).
     *
     * @return array{rows: list<array<string, mixed>>, page: int, more: bool, active: int, ended: int}
     */
    public function admitted(int $bondId, string $q = '', int $page = 0): array
    {
        $page = max(0, $page);
        [$where, $args] = self::find($q, ['k.code', 'k.name'], true);
        if ($where !== '') {
            $where = substr($where, 0, -1) . ' OR EXISTS (SELECT 1 FROM sku_barcode b WHERE b.sku_id = k.id AND b.barcode = ?))'; // also one no longer in use
            $args[] = trim($q);
        }
        $rows = $this->db->all('SELECT i.id, i.sku_id, k.code, k.name, i.admitted_at, i.admitted_actor, ua.display_name AS admitted_name, i.note, i.withdrawn_at, '
            . 'uw.display_name AS withdrawn_name, i.withdrawn_actor, i.withdraw_reason, '
            . 'COALESCE(i.opening_closed_at, IF(i.withdrawn_at IS NULL, (SELECT MIN(o.opening_closed_at) FROM bond_item o WHERE o.sku_id = i.sku_id), NULL)) AS opening_closed_at, '
            . 'uc.display_name AS closed_name, i.opening_closed_actor, '
            . '(SELECT COALESCE(SUM(s.qty), 0) FROM bond_stock s JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? AND s.sku_id = i.sku_id) AS units '
            . 'FROM bond_item i JOIN sku k ON k.id = i.sku_id LEFT JOIN staff_user ua ON ua.id = i.admitted_by LEFT JOIN staff_user uw ON uw.id = i.withdrawn_by '
            . "LEFT JOIN staff_user uc ON uc.id = i.opening_closed_by WHERE 1 = 1{$where} ORDER BY i.withdrawn_at IS NULL DESC, k.name, k.id, i.id DESC "
            . 'LIMIT ' . (self::ITEMS_PAGE + 1) . ' OFFSET ' . ($page * self::ITEMS_PAGE), [$bondId, ...$args]);
        $more = count($rows) > self::ITEMS_PAGE;
        $counts = $this->db->one("SELECT COALESCE(SUM(i.withdrawn_at IS NULL), 0) AS active, COALESCE(SUM(i.withdrawn_at IS NOT NULL), 0) AS ended FROM bond_item i "
            . "JOIN sku k ON k.id = i.sku_id WHERE 1 = 1{$where}", $args) ?? ['active' => 0, 'ended' => 0];
        return ['rows' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'sku_id' => (int) $r['sku_id'], 'code' => (string) ($r['code'] ?? ''),
            'name' => (string) $r['name'], 'admitted_at' => (string) $r['admitted_at'], 'admitted_by' => self::who($r['admitted_name'], $r['admitted_actor']), 'note' => $r['note'],
            'active' => $r['withdrawn_at'] === null, 'withdrawn_at' => $r['withdrawn_at'], 'withdrawn_by' => self::who($r['withdrawn_name'], $r['withdrawn_actor']),
            'withdraw_reason' => $r['withdraw_reason'], 'opening_closed_at' => $r['opening_closed_at'], 'opening_closed_by' => self::who($r['closed_name'], $r['opening_closed_actor']),
            'units' => (int) $r['units']], array_slice($rows, 0, self::ITEMS_PAGE)), 'page' => $page, 'more' => $more, 'active' => (int) $counts['active'],
            'ended' => (int) $counts['ended']];
    }

    /**
     * The admitted items a record form offers (open admissions), by name.
     *
     * @return list<array{sku_id: int, code: string, name: string}>
     */
    public function admittedChoices(): array
    {
        return array_map(static fn (array $r): array => ['sku_id' => (int) $r['sku_id'], 'code' => (string) ($r['code'] ?? ''), 'name' => (string) $r['name']],
            $this->db->all('SELECT i.sku_id, k.code, k.name FROM bond_item i JOIN sku k ON k.id = i.sku_id WHERE i.withdrawn_at IS NULL ORDER BY k.name, k.id LIMIT 2000'));
    }

    /** What a line stands at: its units less what was put right since (CW-1306, BE22: what a correction starts from); 0 for no such line. */
    public function standing(int $lineId): int
    {
        return (int) ($this->db->value("SELECT CAST(l.qty AS SIGNED) - COALESCE((SELECT SUM(cl.qty) FROM bond_line cl JOIN bond_doc cd ON cd.id = cl.doc_id "
            . "WHERE cd.kind = 'correction' AND cd.status = 'posted' AND cd.corrects_line_id = l.id), 0) FROM bond_line l WHERE l.id = ?", [$lineId]) ?? 0);
    }

    /**
     * The items of $ids the bond may hold (an open admission) or holds now: what a form may name to anyone who opens it (CW-1306, BE24: changing the number
     * in ?sku= named any CW item to the bond keeper).
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function known(int $bondId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return array_map('intval', $this->db->column("SELECT i.active_sku_id FROM bond_item i WHERE i.active_sku_id IN ({$in}) UNION SELECT s.sku_id FROM bond_stock s "
            . "JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? AND s.qty > 0 AND s.sku_id IN ({$in})", [...$ids, $bondId, ...$ids]));
    }

    /**
     * The item a form's text names by its CW number as CW writes it ("CW-000123", then nothing or a space and any words), or null. The one rule for what is
     * booked (skuFromText) and for what a form that comes back shows (BondController; app.js, bond-easy's parts(), reads the same): "CW-12",
     * "CW-12-34" and "CW-000012-34" are no item (BE29).
     */
    public static function cwNumber(string $text): ?int
    {
        return preg_match('/^CW-(?!000000)(\d{6}|[1-9]\d{6,8})(?=\s|$)/iDu', trim($text), $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * An item named on a form: its CW number (cwNumber(): CW-000123, as the form's list writes it, with or without its name after it) or a usable barcode.
     * null when nothing matches.
     */
    public function skuFromText(string $text): ?int
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $no = self::cwNumber($text);
        if ($no !== null) {
            $id = $this->db->value('SELECT id FROM sku WHERE code = ?', [sprintf('CW-%06d', $no)]);
            return $id === null ? null : (int) $id;
        }
        if (preg_match('/^\d{6,20}$/D', $text) === 1) {
            // CW-1306 (BE5): a barcode is kept without the zeros at its front (Gtin::key); a scanner may send them
            $id = $this->db->value('SELECT sku_id FROM sku_barcode WHERE barcode IN (?, ?) AND is_usable = 1 ORDER BY barcode = ? DESC LIMIT 1', [$text, Gtin::key($text) ?? $text, $text]);
            return $id === null ? null : (int) $id;
        }
        return null;
    }

    /**
     * A place named on a form by its WHOLE code (CW-1283: A1 or A1-3, AA1-12; any case), alone or followed by a space and the place's own name
     * (as the form's list writes it); null otherwise. Fix round 2 (#18, BW53): a code is never read from the front of a longer one ("A1-12" is not
     * A1-1, "A1-1-1" and "A12" are no place), a line is never padded ("A1-01" is no place) and text after it must be the place's name.
     */
    public function placeFromText(int $bondId, string $text): ?int
    {
        $named = self::placeNamed($text);
        $p = $named === null ? null : $this->db->one('SELECT id, name FROM bond_place WHERE warehouse_id = ? AND code = ?', [$bondId, $named['code']]);
        return $p === null || !self::isPlaceNamed($named, (string) $p['name']) ? null : (int) $p['id'];
    }

    /** What a text names as a place, by placeFromText's rule: its whole code, and the text after it; null when it is no place's code. @return array{code: string, rest: string}|null */
    public static function placeNamed(string $text): ?array
    {
        if (preg_match('/^\s*([A-Za-z]{1,2}[1-9](?:-[1-9]\d?)?)(?:\s+(.*?))?\s*$/sDu', $text, $m) !== 1) {
            return null;
        }
        return ['code' => strtoupper($m[1]), 'rest' => trim((string) preg_replace('/\s+/u', ' ', $m[2] ?? ''))];
    }

    /** Whether the text after the code is the place's own name (or its code again, or nothing). @param array{code: string, rest: string} $named */
    public static function isPlaceNamed(array $named, string $name): bool
    {
        return $named['rest'] === '' || mb_strtolower($named['rest']) === mb_strtolower(trim($name)) || strtoupper($named['rest']) === $named['code'];
    }

    /**
     * The records of one kind, newest first, with their lines summed: number, when, who, lines, units, the items (the first ITEMS_SHOWN names, in
     * full, one under the other: CW-1306, BE14).
     * $from / $to: UK days (posted, or opened for a count).
     *
     * @return list<array<string, mixed>>
     */
    public function records(string $kind, ?string $from = null, ?string $to = null, string $q = ''): array
    {
        if (!isset(self::KIND_PATH[$kind])) {
            throw new \InvalidArgumentException("no bond record kind {$kind}");
        }
        [$where, $args] = self::period('COALESCE(d.posted_at, d.created_at)', $from, $to);
        if ($q !== '') {
            [$items, $of] = self::find($q, ['k.code', 'k.name'], true);
            $where .= " AND (d.number LIKE ? OR EXISTS (SELECT 1 FROM bond_line l2 JOIN sku k ON k.id = l2.sku_id WHERE l2.doc_id = d.id{$items}))";
            array_push($args, '%' . addcslashes($q, '%_\\') . '%', ...$of);
        }
        $rows = $this->db->all('SELECT d.id, d.number, d.kind, d.status, d.created_at, d.posted_at, d.release_list, d.reason, d.note, d.place_id, d.corrects_line_id, '
            . 'COALESCE(up.display_name, uc.display_name) AS who_name, COALESCE(d.posted_actor, d.created_actor) AS who_actor, pl.code AS place, '
            . '(SELECT COUNT(*) FROM bond_line l WHERE l.doc_id = d.id) AS lines_n, (SELECT COALESCE(SUM(ABS(l.qty)), 0) FROM bond_line l WHERE l.doc_id = d.id) AS units, '
            . "(SELECT GROUP_CONCAT(k.name ORDER BY l.line_no SEPARATOR '\x1f') FROM bond_line l JOIN sku k ON k.id = l.sku_id WHERE l.doc_id = d.id) AS items, "
            . "(SELECT COUNT(*) FROM bond_line l WHERE l.doc_id = d.id AND l.qty <> 0 AND l.counted IS NOT NULL) AS differences "
            . 'FROM bond_doc d LEFT JOIN staff_user up ON up.id = d.posted_by LEFT JOIN staff_user uc ON uc.id = d.created_by LEFT JOIN bond_place pl ON pl.id = d.place_id '
            . "WHERE d.kind = ?{$where} ORDER BY d.status = 'open' DESC, COALESCE(d.posted_at, d.created_at) DESC, d.id DESC LIMIT " . self::PAGE_ROWS, [$kind, ...$args]);
        return array_map(static function (array $r): array {
            $items = $r['items'] === null ? [] : array_values(array_unique(explode("\x1f", (string) $r['items'])));
            return ['id' => (int) $r['id'], 'number' => (string) $r['number'], 'kind' => (string) $r['kind'], 'status' => (string) $r['status'],
                'at' => (string) ($r['posted_at'] ?? $r['created_at']), 'who' => self::who($r['who_name'], $r['who_actor']), 'release_list' => (int) $r['release_list'] === 1,
                'reason' => $r['reason'], 'note' => $r['note'], 'place' => $r['place'], 'lines' => (int) $r['lines_n'], 'units' => (int) $r['units'],
                'items' => array_slice($items, 0, self::ITEMS_SHOWN), 'more_items' => max(0, count($items) - self::ITEMS_SHOWN), 'differences' => (int) $r['differences']];
        }, $rows);
    }

    /**
     * One record with its lines (and, for each line, its corrections so far), or null.
     *
     * @return array<string, mixed>|null
     */
    public function record(int $id): ?array
    {
        $d = $this->db->one('SELECT d.*, uc.display_name AS created_name, up.display_name AS posted_name, ua.display_name AS abandoned_name, pl.code AS place, '
            . 'pl.name AS place_name FROM bond_doc d LEFT JOIN staff_user uc ON uc.id = d.created_by LEFT JOIN staff_user up ON up.id = d.posted_by '
            . 'LEFT JOIN staff_user ua ON ua.id = d.abandoned_by LEFT JOIN bond_place pl ON pl.id = d.place_id WHERE d.id = ?', [$id]);
        if ($d === null) {
            return null;
        }
        $lines = [];
        foreach ($this->db->all('SELECT l.*, k.code, k.name, pf.code AS from_code, pt.code AS to_code, '
            . "(SELECT COALESCE(SUM(cl.qty), 0) FROM bond_line cl JOIN bond_doc cd ON cd.id = cl.doc_id WHERE cd.kind = 'correction' AND cd.status = 'posted' "
            . 'AND cd.corrects_line_id = l.id) AS corrected '
            . 'FROM bond_line l JOIN sku k ON k.id = l.sku_id LEFT JOIN bond_place pf ON pf.id = l.from_place_id LEFT JOIN bond_place pt ON pt.id = l.to_place_id '
            . 'WHERE l.doc_id = ? ORDER BY l.line_no', [$id]) as $l) {
            $lines[] = self::line($l) + ['corrected' => (int) $l['corrected']];
        }
        $corrections = [];
        foreach ($this->db->all("SELECT cd.id, cd.number, cd.posted_at, cd.reason, cd.corrects_line_id, cl.qty, COALESCE(u.display_name, cd.posted_actor) AS who FROM bond_doc cd "
            . 'JOIN bond_line cl ON cl.doc_id = cd.id LEFT JOIN staff_user u ON u.id = cd.posted_by '
            . "WHERE cd.kind = 'correction' AND cd.corrects_line_id IN (SELECT id FROM bond_line WHERE doc_id = ?) ORDER BY cd.id", [$id]) as $c) {
            $corrections[] = ['id' => (int) $c['id'], 'number' => (string) $c['number'], 'at' => (string) $c['posted_at'], 'reason' => (string) $c['reason'],
                'line_id' => (int) $c['corrects_line_id'], 'qty' => (int) $c['qty'], 'who' => (string) $c['who']];
        }
        $corrects = null;
        if ($d['corrects_line_id'] !== null) {
            $o = $this->db->one('SELECT d.id, d.number, d.kind, l.line_no FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE l.id = ?', [(int) $d['corrects_line_id']]);
            $corrects = $o === null ? null : ['id' => (int) $o['id'], 'number' => (string) $o['number'], 'kind' => (string) $o['kind'], 'line_no' => (int) $o['line_no']];
        }
        return ['id' => (int) $d['id'], 'number' => (string) $d['number'], 'kind' => (string) $d['kind'], 'status' => (string) $d['status'], 'version' => (int) $d['version'],
            'created_at' => (string) $d['created_at'], 'created_by' => self::who($d['created_name'], $d['created_actor']),
            'posted_at' => $d['posted_at'], 'posted_by' => $d['posted_at'] === null ? null : self::who($d['posted_name'], $d['posted_actor']),
            'abandoned_at' => $d['abandoned_at'], 'abandoned_by' => $d['abandoned_at'] === null ? null : self::who($d['abandoned_name'], $d['abandoned_actor']),
            'abandon_reason' => $d['abandon_reason'], 'reason' => $d['reason'], 'note' => $d['note'], 'release_list' => (int) $d['release_list'] === 1,
            'place_id' => $d['place_id'] === null ? null : (int) $d['place_id'], 'place' => $d['place'], 'place_name' => $d['place_name'],
            'lines' => $lines, 'corrections' => $corrections, 'corrects' => $corrects];
    }

    /**
     * The HMRC page's lines (PLAN s9): every take-out line, and every correction of a take-out line as a line of its own (units back into the
     * bond, its duty given back), in a period of UK days. Newest first, at most $limit from $offset.
     *
     * @return list<array<string, mixed>>
     */
    public function takeOutLines(?string $from, ?string $to, string $q = '', int $limit = self::PAGE_ROWS, int $offset = 0): array
    {
        [$sql, $args] = $this->takeOutSql($from, $to, $q);
        $rows = $this->db->all($sql . ' ORDER BY d.posted_at DESC, d.id DESC, l.line_no LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset), $args);
        return array_map(static fn (array $r): array => self::line($r) + ['number' => (string) $r['number'], 'kind' => (string) $r['kind'], 'doc_id' => (int) $r['doc_id'],
            'at' => (string) $r['posted_at'], 'who' => self::who($r['who_name'], $r['posted_actor']), 'release_list' => (int) $r['release_list'] === 1,
            'corrects' => $r['corrects'] === null ? null : (string) $r['corrects']], $rows);
    }

    /**
     * The period's totals of the HMRC page: units and ml out (corrections netted), the duty owed (lines on or after bond.duty_from) and the
     * trial's duty (before it: no duty owed), lines whose duty cannot be known (UNKNOWN_SQL: the rule of BondController::dutyState).
     *
     * @return array{lines: int, units: int, ml_tenths: int, duty_owed: int, duty_trial: int, unknown: int}
     */
    public function takeOutTotals(?string $from, ?string $to, string $q = ''): array
    {
        [$sql, $args] = $this->takeOutSql($from, $to, $q);
        $r = $this->db->one('SELECT COUNT(*) AS n, COALESCE(SUM(t.units), 0) AS units, COALESCE(SUM(t.tenths), 0) AS tenths, '
            . 'COALESCE(SUM(IF(t.trial = 0, t.duty_pence, 0)), 0) AS owed, COALESCE(SUM(IF(t.trial = 1, t.duty_pence, 0)), 0) AS trial_duty, '
            . 'COALESCE(SUM(' . self::UNKNOWN_SQL . '), 0) AS unknown FROM (SELECT l.trial, l.duty_pence, l.liquid_ml, l.duty_liable, '
            . "IF(d.kind = 'correction', -l.qty, l.qty) AS units, IF(d.kind = 'correction', -1, 1) * l.qty * ROUND(COALESCE(l.liquid_ml, 0) * 10) AS tenths "
            . substr($sql, strpos($sql, ' FROM bond_line l')) . ') t', $args) ?? [];
        return ['lines' => (int) ($r['n'] ?? 0), 'units' => (int) ($r['units'] ?? 0), 'ml_tenths' => (int) ($r['tenths'] ?? 0), 'duty_owed' => (int) ($r['owed'] ?? 0),
            'duty_trial' => (int) ($r['trial_duty'] ?? 0), 'unknown' => (int) ($r['unknown'] ?? 0)];
    }

    /** @return array{0: string, 1: list<mixed>} the take-out lines' query (SELECT ... FROM ... WHERE ...) and its values */
    private function takeOutSql(?string $from, ?string $to, string $q): array
    {
        [$where, $args] = self::period('d.posted_at', $from, $to);
        [$found, $of] = self::find($q, ['d.number', 'k.code', 'k.name'], true);
        $where .= $found;
        array_push($args, ...$of);
        $sql = 'SELECT l.*, d.number, d.kind, d.posted_at, d.posted_actor, d.release_list, u.display_name AS who_name, k.code, k.name, pf.code AS from_code, '
            . 'pt.code AS to_code, od.number AS corrects '
            . 'FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id JOIN sku k ON k.id = l.sku_id LEFT JOIN staff_user u ON u.id = d.posted_by '
            . 'LEFT JOIN bond_place pf ON pf.id = l.from_place_id LEFT JOIN bond_place pt ON pt.id = l.to_place_id '
            . 'LEFT JOIN bond_line ol ON ol.id = d.corrects_line_id LEFT JOIN bond_doc od ON od.id = ol.doc_id '
            . "WHERE d.status = 'posted' AND (d.kind = 'take_out' OR (d.kind = 'correction' AND od.kind = 'take_out')){$where}";
        return [$sql, $args];
    }

    /**
     * The journal (PLAN s9, #25): every change of a place, newest first: the record, the place, the item (code, name, barcode), the units and
     * what the place held after, the ml and the duty of its line (the snapshot), who and when.
     *
     * @return list<array<string, mixed>>
     */
    public function journal(?string $from, ?string $to, string $q = '', int $limit = self::PAGE_ROWS, int $offset = 0, bool $oldestFirst = false): array
    {
        [$where, $args] = self::period('j.at', $from, $to);
        [$found, $of] = self::find($q, ['d.number', 'p.code', 'k.code', 'k.name'], true);
        $where .= $found;
        array_push($args, ...$of);
        $rows = $this->db->all('SELECT j.id, j.at, j.delta, j.qty_after, j.ledger_id, j.main_ledger_id, j.actor, u.display_name AS who_name, d.id AS doc_id, d.number, d.kind, '
            . 'l.line_no, l.liquid_ml, l.duty_liable, l.pence_per_ml, l.duty_pence, l.trial, p.code AS place, k.id AS sku_id, k.code, k.name, '
            . '(SELECT MIN(b.barcode) FROM sku_barcode b WHERE b.sku_id = k.id AND b.is_usable = 1) AS barcode '
            . 'FROM bond_journal j JOIN bond_doc d ON d.id = j.doc_id JOIN bond_line l ON l.id = j.line_id JOIN bond_place p ON p.id = j.place_id JOIN sku k ON k.id = j.sku_id '
            . "LEFT JOIN staff_user u ON u.id = j.staff_user_id WHERE 1 = 1{$where} ORDER BY j.id " . ($oldestFirst ? 'ASC' : 'DESC') . ' LIMIT ' . max(1, $limit)
            . ' OFFSET ' . max(0, $offset), $args);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'at' => (string) $r['at'], 'doc_id' => (int) $r['doc_id'], 'number' => (string) $r['number'],
            'kind' => (string) $r['kind'], 'line_no' => (int) $r['line_no'], 'place' => (string) $r['place'], 'sku_id' => (int) $r['sku_id'], 'code' => (string) ($r['code'] ?? ''),
            'name' => (string) $r['name'], 'barcode' => $r['barcode'] === null ? null : (string) $r['barcode'], 'delta' => (int) $r['delta'], 'qty_after' => (int) $r['qty_after'],
            'ml' => self::ml($r['liquid_ml']), 'ml_total' => self::mlTotal((int) $r['delta'], $r['liquid_ml']), 'duty_liable' => $r['duty_liable'] === null ? null : (int) $r['duty_liable'] === 1,
            'pence_per_ml' => (int) $r['pence_per_ml'], 'duty_pence' => $r['duty_pence'] === null ? null : (int) $r['duty_pence'], 'trial' => (int) $r['trial'] === 1,
            'who' => self::who($r['who_name'], $r['actor']), 'ledger_id' => $r['ledger_id'] === null ? null : (int) $r['ledger_id'],
            'main_ledger_id' => $r['main_ledger_id'] === null ? null : (int) $r['main_ledger_id']], $rows);
    }

    /**
     * The files (fix round 2, #20, BW56): every row of a list read in pages of exportChunk, ALL the pages in ONE read-only snapshot
     * (Ops\Snapshot::read: REPEATABLE READ, WITH CONSISTENT SNAPSHOT), in an order no two rows share: a record posted or a move made while the
     * file is read is either in it whole or not at all, never a row twice or a row missed at a page's edge.
     *
     * @return list<array<string, mixed>> what stockByPlace() gives, every row
     */
    public function exportStock(int $bondId, string $q = ''): array
    {
        return $this->pages(fn (int $at): array => $this->stockByPlace($bondId, $q, $this->exportChunk, $at));
    }

    /** @return list<array<string, mixed>> what takeOutLines() gives, every row of the period, newest first */
    public function exportTakeOutLines(?string $from, ?string $to, string $q = ''): array
    {
        return $this->pages(fn (int $at): array => $this->takeOutLines($from, $to, $q, $this->exportChunk, $at));
    }

    /** @return list<array<string, mixed>> what journal() gives, every row of the period, oldest first */
    public function exportJournal(?string $from, ?string $to, string $q = ''): array
    {
        return $this->pages(fn (int $at): array => $this->journal($from, $to, $q, $this->exportChunk, $at, true));
    }

    /**
     * @param \Closure(int): list<array<string, mixed>> $page the rows from an offset
     * @return list<array<string, mixed>>
     */
    private function pages(\Closure $page): array
    {
        return \CW\Ops\Snapshot::read($this->db, function () use ($page): array {
            $out = [];
            for ($at = 0; ; $at += $this->exportChunk) {
                $rows = $page($at);
                array_push($out, ...$rows);
                if (count($rows) < $this->exportChunk) {
                    return $out;
                }
            }
        });
    }

    /** @return array{on: bool, by: ?string, at: ?string, reason: ?string} the shops' switch now and its last change (config_change) */
    public function switchState(): array
    {
        $raw = $this->db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'bond.shown_on_shops'");
        $last = $this->db->one("SELECT c.actor, c.created_at, c.reason, u.display_name FROM config_change c LEFT JOIN staff_user u ON u.id = c.staff_user_id "
            . "WHERE c.subject_type = 'setting' AND c.subject_key = 'bond.shown_on_shops' ORDER BY c.version DESC LIMIT 1");
        return ['on' => $raw !== null && json_decode((string) $raw, false, 4) === 'on', 'by' => $last === null ? null : self::who($last['display_name'], $last['actor']),
            'at' => $last === null ? null : (string) $last['created_at'], 'reason' => $last === null || $last['reason'] === null ? null : (string) $last['reason']];
    }

    /** The settings the pages name: the last day of put-ins from here, the first day duty is owed, the bays allowed. @return array{until: string, duty_from: string, bays_max: int} */
    public function settings(): array
    {
        $s = new Settings($this->db);
        return ['until' => (string) $s->get('bond.put_in_from_main_until'), 'duty_from' => (string) $s->get('bond.duty_from'), 'bays_max' => BondService::baysMax($this->db)];
    }

    /** A UK day (Y-m-d) of a database time. */
    public static function ukDay(string $dbTime): string
    {
        return Clock::fromDb($dbTime)->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d');
    }

    /** "12.5" ml per unit, or null (not known). */
    public static function ml(mixed $liquidMl): ?string
    {
        return $liquidMl === null ? null : number_format((float) $liquidMl, 1, '.', '');
    }

    /** units x ml per unit, exact to the tenth (whole tenths, never a float sum), or null. */
    public static function mlTotal(int $units, mixed $liquidMl): ?string
    {
        if ($liquidMl === null) {
            return null;
        }
        return self::tenths($units * ReceiptMath::mlTenths(number_format((float) $liquidMl, 1, '.', '')));
    }

    /** Tenths of a ml as "1,234.5" (sign kept). */
    public static function tenths(int $tenths): string
    {
        $sign = $tenths < 0 ? '-' : '';
        $t = abs($tenths);
        return $sign . number_format(intdiv($t, 10)) . '.' . ($t % 10);
    }

    /**
     * A line as the pages show it (a bond_line row with the item's code and name and its places' codes).
     *
     * @param array<string, mixed> $l
     * @return array<string, mixed>
     */
    private static function line(array $l): array
    {
        return ['id' => (int) $l['id'], 'line_no' => (int) $l['line_no'], 'sku_id' => (int) $l['sku_id'], 'code' => (string) ($l['code'] ?? ''), 'name' => (string) $l['name'],
            'from' => $l['from_code'] ?? null, 'to' => $l['to_code'] ?? null, 'qty' => (int) $l['qty'],
            'expected' => $l['expected'] === null ? null : (int) $l['expected'], 'counted' => $l['counted'] === null ? null : (int) $l['counted'], 'reason' => $l['reason'],
            'ml' => self::ml($l['liquid_ml']), 'ml_total' => self::mlTotal(abs((int) $l['qty']), $l['liquid_ml']),
            'duty_liable' => $l['duty_liable'] === null ? null : (int) $l['duty_liable'] === 1, 'pence_per_ml' => (int) $l['pence_per_ml'],
            'duty_pence' => $l['duty_pence'] === null ? null : (int) $l['duty_pence'], 'trial' => (int) $l['trial'] === 1];
    }

    /** "Name" of a staff member, or the system actor as it is. */
    private static function who(mixed $name, mixed $actor): string
    {
        return $name !== null && (string) $name !== '' ? (string) $name : (string) ($actor ?? '');
    }

    /**
     * A period of UK days on a time column: from the start of $from (UK) to the end of $to (UK). Days that are not Y-m-d are ignored.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function period(string $column, ?string $from, ?string $to): array
    {
        $where = '';
        $args = [];
        $uk = new \DateTimeZone('Europe/London');
        if ($from !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1) {
            $where .= " AND {$column} >= ?";
            $args[] = Clock::db(new \DateTimeImmutable($from . ' 00:00:00', $uk));
        }
        if ($to !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to) === 1) {
            $where .= " AND {$column} < ?";
            $args[] = Clock::db((new \DateTimeImmutable($to . ' 00:00:00', $uk))->modify('+1 day'));
        }
        return [$where, $args];
    }

    /**
     * " AND (a LIKE ? OR b LIKE ?)" for a search box; '' when empty. $items: the statement has the item as `k`, and what the dropdowns find is found here
     * too (CW-1306, BE26: words in any order, a barcode, a CW number however it is written); it only adds to what the columns find. A place's code ("A1",
     * "A1-", "E2") is searched as it is written only (BE28): with the spaces of a name taken out "A1" is found in "Banana 10mg"; and the places' codes are
     * read from their start (BE29, CW-1319): "A1-1" is A1-1 and A1-10, not AA1-1. A name given to a place is still found by any part of it (a place has its
     * code for a name until it gets one). ("CW1" is a CW number, not the bay CW.)
     *
     * @param list<string> $columns fixed column names
     * @return array{0: string, 1: list<int|string>}
     */
    private static function find(string $q, array $columns, bool $items = false): array
    {
        $q = trim($q);
        if ($q === '') {
            return ['', []];
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $or = array_map(static fn (string $c): string => "{$c} LIKE ?", $columns);
        $args = array_fill(0, count($columns), $like);
        $isPlace = preg_match('/^(?!CW)[A-Z]{1,2}\d(-\d{0,2})?$/iD', $q) === 1;
        foreach ($isPlace ? $columns : [] as $i => $c) {
            if ($c === 'p.code') {
                $args[$i] = substr($like, 1);
            } elseif ($c === 'p.name') {
                $or[$i] = '(p.name <> p.code AND p.name LIKE ?)';
            }
        }
        $of = $items && !$isPlace ? BondChoices::matches($q) : null;
        if ($of !== null) {
            $or[] = $of[0];
            array_push($args, ...$of[1]);
        }
        return [' AND (' . implode(' OR ', $or) . ')', $args];
    }
}
