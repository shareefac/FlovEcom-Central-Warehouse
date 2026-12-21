<?php

declare(strict_types=1);

namespace CW\Bond;

use CW\Db;

/**
 * The nightly checks of the bonded warehouse (CW-1279, 0107; PLAN s12; docs/decisions.md BW14), called by CW\Invariants::check (so
 * bin/invariants.php, the Safety checks page and every stock test run them). Read only; at most MAX_PER_CHECK problems per check; nothing
 * when the schema has no bond tables or there is no bond warehouse.
 *
 *  BI1. every (place, item): bond_stock.qty = the sum of its journal's deltas = its newest journal row's qty_after (a row with no journal is 0).
 *  BI2. every item: its places in the bond add up to the bond's on hand; the bond's allocated, held and incoming are 0, its on hand never below 0.
 *  BI3. no level with switched-on lines holds stock; a line's level is a level of the same warehouse whose code starts its own (A1-3 of A1;
 *       CW-1283, 0108); every place is the bond's.
 *  BI4. every stock_ledger row of the bond has exactly one journal row (ledger_id) of the same item and delta, and every journal ledger_id names
 *       such a row; every main_ledger_id names a row of the warehouse here of the same item and the opposite delta; a ledger row of the bond is
 *       a transfer or an adjustment, under its record's number, never a document's.
 *  BI5. each posted line's journal rows are exactly its legs, each of the line's item, place and signed units (out of its from place, into its
 *       to place; fix round 2, #21): a put-in, take-out and a correction of one a leg with both ledger rows, a move (a split, a move's
 *       correction) two legs and no ledger row, a count line one adjustment of its difference (none when it is 0); a correction is the inverse
 *       of its line (its item, its places swapped).
 *  BI6. every posted line's hash is what its columns say (BondService::lineHash): a posted line is never edited.
 *  BI7. a frozen place names an open count of that place, and every open count freezes its place; nothing but a count is open; a record with
 *       its number's kind; the corrections of a line never add up to more than the line.
 *  BI8. the references the bond's tables keep without a key (I21): places, items, records and lines exist; an opening is on a level.
 *  BI9. (CW-1279 B2, PLAN s12, R3-3; docs/decisions.md BWS4) every shows_stock row names the bond and belongs to a channel selling from the
 *       warehouse here (MAIN); and the rows are what the switch says: bond.shown_on_shops on = every channel selling from MAIN shows the bond,
 *       off = no channel shows anything (Bond\BondSwitch derives them; checked even before a bond exists).
 */
final class BondInvariants
{
    private const MAX_PER_CHECK = 50;

    /** @return list<string> */
    public static function check(Db $db): array
    {
        if ($db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bond_journal'") === null) {
            return [];
        }
        $shows = self::shows($db);
        $bond = $db->value("SELECT id FROM warehouse WHERE kind = 'bond'");
        $places = (int) $db->value('SELECT COUNT(*) FROM bond_place');
        if ($bond === null && $places === 0) {
            return $shows;
        }
        $bond = $bond === null ? 0 : (int) $bond;
        $here = (int) ($db->value('SELECT id FROM warehouse WHERE code = ?', [BondGuard::HERE]) ?? 0);
        return [...self::places($db), ...self::items($db, $bond), ...self::levels($db, $bond), ...self::ledger($db, $bond, $here), ...self::legs($db, $bond, $here),
            ...self::hashes($db), ...self::records($db), ...self::references($db), ...$shows];
    }

    /** @return list<string> BI9 */
    private static function shows(Db $db): array
    {
        $v = [];
        foreach ($db->all("SELECT s.channel_id, w.code, w.kind, h.code AS sells FROM channel_warehouse s JOIN warehouse w ON w.id = s.warehouse_id "
            . 'LEFT JOIN channel_warehouse c ON c.channel_id = s.channel_id AND c.is_sellable = 1 LEFT JOIN warehouse h ON h.id = c.warehouse_id '
            . "WHERE s.shows_stock = 1 AND (w.kind <> 'bond' OR h.code IS NULL OR h.code <> ?) ORDER BY s.channel_id LIMIT " . self::MAX_PER_CHECK, [BondGuard::HERE]) as $r) {
            $v[] = "BI9 channel {$r['channel_id']} shows {$r['code']} ({$r['kind']}) but sells from " . ($r['sells'] ?? 'nowhere') . ': only the bond, on a channel selling from '
                . BondGuard::HERE;
        }
        if (BondSwitch::isOn($db)) {
            foreach ($db->column('SELECT c.channel_id FROM channel_warehouse c JOIN warehouse h ON h.id = c.warehouse_id AND h.code = ? WHERE c.is_sellable = 1 '
                . "AND NOT EXISTS (SELECT 1 FROM channel_warehouse s JOIN warehouse w ON w.id = s.warehouse_id AND w.kind = 'bond' WHERE s.channel_id = c.channel_id "
                . 'AND s.shows_stock = 1) ORDER BY c.channel_id LIMIT ' . self::MAX_PER_CHECK, [BondGuard::HERE]) as $id) {
                $v[] = "BI9 the bond is shown on the shops but channel {$id} (selling from " . BondGuard::HERE . ') does not show it';
            }
        } else {
            foreach ($db->column('SELECT DISTINCT channel_id FROM channel_warehouse WHERE shows_stock = 1 ORDER BY channel_id LIMIT ' . self::MAX_PER_CHECK) as $id) {
                $v[] = "BI9 the bond is off the shops but channel {$id} shows a warehouse on top";
            }
        }
        return $v;
    }

    /** @return list<string> BI1 */
    private static function places(Db $db): array
    {
        $v = [];
        foreach ($db->all('SELECT s.place_id, s.sku_id, s.qty, COALESCE(j.total, 0) AS total, j.last_id FROM bond_stock s '
            . 'LEFT JOIN (SELECT place_id, sku_id, SUM(delta) AS total, MAX(id) AS last_id FROM bond_journal GROUP BY place_id, sku_id) j '
            . 'ON j.place_id = s.place_id AND j.sku_id = s.sku_id') as $r) {
            $last = $r['last_id'] === null ? 0 : (int) $db->value('SELECT qty_after FROM bond_journal WHERE id = ?', [(int) $r['last_id']]);
            if ((int) $r['qty'] !== (int) $r['total'] || (int) $r['qty'] !== $last) {
                $v[] = "BI1 bond place {$r['place_id']} item {$r['sku_id']}: holds {$r['qty']}, its journal sums to {$r['total']}, its last row says {$last}";
            }
            if (count($v) >= self::MAX_PER_CHECK) {
                return $v;
            }
        }
        foreach ($db->all('SELECT j.place_id, j.sku_id FROM bond_journal j LEFT JOIN bond_stock s ON s.place_id = j.place_id AND s.sku_id = j.sku_id '
            . 'WHERE s.place_id IS NULL GROUP BY j.place_id, j.sku_id ORDER BY j.place_id, j.sku_id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI1 bond place {$r['place_id']} item {$r['sku_id']}: journal rows but no figure";
        }
        return $v;
    }

    /** @return list<string> BI2 */
    private static function items(Db $db, int $bond): array
    {
        $v = [];
        foreach ($db->all('SELECT x.sku_id, SUM(x.places) AS places, SUM(x.on_hand) AS on_hand FROM ('
            . 'SELECT s.sku_id, s.qty AS places, 0 AS on_hand FROM bond_stock s JOIN bond_place p ON p.id = s.place_id WHERE p.warehouse_id = ? '
            . 'UNION ALL SELECT b.sku_id, 0, b.on_hand FROM stock_balance b WHERE b.warehouse_id = ?) x GROUP BY x.sku_id HAVING SUM(x.places) <> SUM(x.on_hand) '
            . 'ORDER BY x.sku_id LIMIT ' . self::MAX_PER_CHECK, [$bond, $bond]) as $r) {
            $v[] = "BI2 item {$r['sku_id']}: the bond's places hold {$r['places']}, its on hand is {$r['on_hand']}";
        }
        foreach ($db->all('SELECT sku_id, on_hand, allocated, held, incoming FROM stock_balance WHERE warehouse_id = ? AND (allocated <> 0 OR held <> 0 OR incoming <> 0 '
            . 'OR on_hand < 0) ORDER BY sku_id LIMIT ' . self::MAX_PER_CHECK, [$bond]) as $r) {
            $v[] = "BI2 item {$r['sku_id']}: the bond holds on hand {$r['on_hand']}, allocated {$r['allocated']}, held {$r['held']}, incoming {$r['incoming']} "
                . '(only on hand, never below 0)';
        }
        return $v;
    }

    /** @return list<string> BI3 */
    private static function levels(Db $db, int $bond): array
    {
        $v = [];
        foreach ($db->all('SELECT DISTINCT l.sort_key, l.code, s.sku_id, s.qty FROM bond_place l JOIN bond_place c ON c.parent_id = l.id AND c.is_active = 1 '
            . 'JOIN bond_stock s ON s.place_id = l.id AND s.qty <> 0 ORDER BY l.sort_key, s.sku_id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI3 level {$r['code']} has lines and holds {$r['qty']} of item {$r['sku_id']} (its stock belongs on its lines)";
        }
        foreach ($db->all('SELECT c.code, c.warehouse_id, l.id AS level_id, l.parent_id AS level_parent, l.warehouse_id AS level_wh FROM bond_place c '
            . 'LEFT JOIN bond_place l ON l.id = c.parent_id WHERE c.parent_id IS NOT NULL AND (l.id IS NULL OR l.parent_id IS NOT NULL OR l.warehouse_id <> c.warehouse_id '
            . 'OR c.code NOT LIKE CONCAT(l.code, \'-%\')) ORDER BY c.sort_key, c.id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI3 line {$r['code']}: its level " . ($r['level_id'] ?? 'is missing') . ' is not a level of its warehouse with its code';
        }
        foreach ($db->all('SELECT code, warehouse_id FROM bond_place WHERE warehouse_id <> ? ORDER BY sort_key, id LIMIT ' . self::MAX_PER_CHECK, [$bond]) as $r) {
            $v[] = "BI3 place {$r['code']} is in warehouse {$r['warehouse_id']}, not the bond";
        }
        return $v;
    }

    /** @return list<string> BI4 */
    private static function ledger(Db $db, int $bond, int $here): array
    {
        $v = [];
        foreach ($db->all('SELECT l.id, l.sku_id, l.qty_delta, l.movement_type, l.document_id, l.doc_ref, l.bucket, COUNT(j.id) AS n, MIN(j.sku_id) AS j_sku, '
            . 'MIN(j.delta) AS j_delta, MIN(d.number) AS number FROM stock_ledger l LEFT JOIN bond_journal j ON j.ledger_id = l.id LEFT JOIN bond_doc d ON d.id = j.doc_id '
            . 'WHERE l.warehouse_id = ? GROUP BY l.id, l.sku_id, l.qty_delta, l.movement_type, l.document_id, l.doc_ref, l.bucket '
            . "HAVING n <> 1 OR j_sku <> l.sku_id OR j_delta <> l.qty_delta OR l.bucket <> 'on_hand' OR l.document_id IS NOT NULL "
            . "OR l.movement_type NOT IN ('transfer_in', 'transfer_out', 'adjustment') OR NOT (l.doc_ref <=> number) ORDER BY l.id LIMIT " . self::MAX_PER_CHECK, [$bond]) as $r) {
            $v[] = "BI4 stock_ledger row {$r['id']} of the bond ({$r['movement_type']} {$r['qty_delta']} of item {$r['sku_id']}, {$r['doc_ref']}): " . (int) $r['n']
                . ' journal rows, or not a bond record\'s row';
        }
        foreach ($db->all('SELECT j.id, j.ledger_id, j.main_ledger_id, j.sku_id, j.delta, l.warehouse_id AS l_wh, l.sku_id AS l_sku, l.qty_delta AS l_delta, '
            . 'm.id AS m_id, m.warehouse_id AS m_wh, m.sku_id AS m_sku, m.qty_delta AS m_delta, m.document_id AS m_doc FROM bond_journal j '
            . 'LEFT JOIN stock_ledger l ON l.id = j.ledger_id LEFT JOIN stock_ledger m ON m.id = j.main_ledger_id '
            . 'WHERE (j.ledger_id IS NOT NULL AND (l.id IS NULL OR l.warehouse_id <> ? OR l.sku_id <> j.sku_id OR l.qty_delta <> j.delta)) '
            . 'OR (j.main_ledger_id IS NOT NULL AND (m.id IS NULL OR m.warehouse_id <> ? OR m.sku_id <> j.sku_id OR m.qty_delta <> -j.delta OR m.document_id IS NOT NULL)) '
            . 'ORDER BY j.id LIMIT ' . self::MAX_PER_CHECK, [$bond, $here]) as $r) {
            $v[] = "BI4 bond journal row {$r['id']} (item {$r['sku_id']}, {$r['delta']}): its ledger rows " . ($r['ledger_id'] ?? '-') . ' / ' . ($r['main_ledger_id'] ?? '-')
                . ' are not its legs';
        }
        return $v;
    }

    /**
     * BI5 (fix round 2, #21, docs/decisions.md BW62): every posted line's journal rows are EXACTLY its legs, each compared with the line: the
     * item, the place and the signed units. A line's legs follow from its places: units leave from_place_id (-qty) and arrive at to_place_id
     * (+qty), a count's difference at its place (none when it is 0). So a put-in has one leg (+qty, to), a take-out one (-qty, from), a move or a
     * split two, and a correction the legs of its own line, the inverse of the line it corrects (checked: its places are the original's swapped,
     * its item the original's). A leg moving stock between the buildings (exactly one of the line's places is here) carries both ledger rows;
     * a move none; a count's difference the bond's only (BI4 compares those rows' item and units).
     *
     * @return list<string>
     */
    private static function legs(Db $db, int $bond, int $here): array
    {
        $v = [];
        foreach ($db->all('SELECT l.id, l.qty, l.from_place_id, l.to_place_id, d.kind, d.number, COUNT(j.id) AS n, '
            . 'COALESCE(SUM(j.place_id = l.from_place_id AND j.sku_id = l.sku_id AND j.delta = -l.qty), 0) AS outs, '
            . 'COALESCE(SUM(j.place_id = l.to_place_id AND j.sku_id = l.sku_id AND j.delta = l.qty), 0) AS ins, '
            . 'COALESCE(SUM(j.ledger_id IS NOT NULL), 0) AS bond_rows, COALESCE(SUM(j.main_ledger_id IS NOT NULL), 0) AS main_rows '
            . "FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id LEFT JOIN bond_journal j ON j.line_id = l.id WHERE d.status = 'posted' "
            . 'GROUP BY l.id, l.qty, l.from_place_id, l.to_place_id, d.kind, d.number ORDER BY l.id') as $r) {
            $q = (int) $r['qty'];
            $count = $r['kind'] === 'count';
            $from = $r['from_place_id'] !== null && !$count;
            $to = $r['to_place_id'] !== null && (!$count || $q !== 0);
            [$n, $outs, $ins, $bondRows, $mainRows] = [(int) $r['n'], (int) $r['outs'], (int) $r['ins'], (int) $r['bond_rows'], (int) $r['main_rows']];
            $legs = (int) $from + (int) $to;
            $ok = ($count || $q > 0) && $n === $legs && $outs === (int) $from && $ins === (int) $to
                && match (true) {
                    $count => $bondRows === $n && $mainRows === 0,
                    $from && $to => $bondRows === 0 && $mainRows === 0,
                    default => $bondRows === $n && $mainRows === $n,
                };
            if (!$ok) {
                $v[] = "BI5 {$r['kind']} line {$r['id']} of {$r['number']} ({$q} units): {$n} journal rows, {$outs} out of its place and {$ins} into it of its item and "
                    . "units, {$bondRows} rows of the bond, {$mainRows} here";
            }
            if (count($v) >= self::MAX_PER_CHECK) {
                return $v;
            }
        }
        // A correction is the inverse of its line: its item the original's, its places the original's swapped (put-in <-> take-out, move reversed).
        foreach ($db->all("SELECT c.id, d.number FROM bond_doc d JOIN bond_line c ON c.doc_id = d.id JOIN bond_line o ON o.id = d.corrects_line_id "
            . "WHERE d.kind = 'correction' AND d.status = 'posted' AND (c.sku_id <> o.sku_id OR NOT (c.from_place_id <=> o.to_place_id) "
            . 'OR NOT (c.to_place_id <=> o.from_place_id)) ORDER BY c.id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI5 correction line {$r['id']} of {$r['number']} is not the inverse of the line it corrects (item or places)";
        }
        return $v;
    }

    /** @return list<string> BI6 */
    private static function hashes(Db $db): array
    {
        $v = [];
        $after = 0;
        do {
            $rows = $db->all('SELECT l.*, d.number FROM bond_line l JOIN bond_doc d ON d.id = l.doc_id WHERE l.id > ? ORDER BY l.id LIMIT 2000', [$after]);
            foreach ($rows as $r) {
                $after = (int) $r['id'];
                if (!hash_equals((string) $r['line_hash'], BondService::lineHash((string) $r['number'], $r))) {
                    $v[] = "BI6 line {$r['line_no']} of {$r['number']} is not what was posted (its hash differs)";
                    if (count($v) >= self::MAX_PER_CHECK) {
                        return $v;
                    }
                }
            }
        } while (count($rows) === 2000);
        return $v;
    }

    /** @return list<string> BI7 */
    private static function records(Db $db): array
    {
        $v = [];
        foreach ($db->all("SELECT p.code, p.open_count_doc_id, d.id, d.kind, d.status, d.place_id FROM bond_place p LEFT JOIN bond_doc d ON d.id = p.open_count_doc_id "
            . "WHERE p.open_count_doc_id IS NOT NULL AND (d.id IS NULL OR d.kind <> 'count' OR d.status <> 'open' OR d.place_id <> p.id) ORDER BY p.sort_key, p.id LIMIT "
            . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI7 place {$r['code']} is frozen by record {$r['open_count_doc_id']}, which is not its open count";
        }
        foreach ($db->all("SELECT d.number, d.place_id, p.open_count_doc_id FROM bond_doc d LEFT JOIN bond_place p ON p.id = d.place_id WHERE d.status = 'open' "
            . 'AND (p.id IS NULL OR NOT (p.open_count_doc_id <=> d.id)) ORDER BY d.id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI7 open count {$r['number']} does not freeze its place {$r['place_id']}";
        }
        foreach ($db->all("SELECT number, kind, status FROM bond_doc WHERE status = 'draft' OR (status = 'open' AND kind <> 'count') "
            . "OR LEFT(number, 3) <> ELT(FIELD(kind, 'put_in', 'take_out', 'move', 'count', 'correction'), 'BPI', 'BTO', 'BMV', 'BCN', 'BCR') ORDER BY id LIMIT "
            . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI7 record {$r['number']} ({$r['kind']}, {$r['status']}): not a state or number of its kind";
        }
        foreach ($db->all("SELECT o.id, o.qty, SUM(c.qty) AS corrected FROM bond_doc d JOIN bond_line c ON c.doc_id = d.id JOIN bond_line o ON o.id = d.corrects_line_id "
            . "WHERE d.kind = 'correction' AND d.status = 'posted' GROUP BY o.id, o.qty HAVING SUM(c.qty) > o.qty ORDER BY o.id LIMIT " . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI7 line {$r['id']}: corrected {$r['corrected']} of {$r['qty']} units";
        }
        foreach ($db->all("SELECT d.number FROM bond_doc d LEFT JOIN bond_line l ON l.doc_id = d.id WHERE d.status = 'posted' AND d.kind <> 'count' "
            . 'GROUP BY d.id, d.number HAVING COUNT(l.id) = 0 ORDER BY d.id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI7 record {$r['number']} is posted with no line";
        }
        foreach ($db->all("SELECT d.number FROM bond_doc d JOIN bond_line l ON l.doc_id = d.id WHERE d.status IN ('open', 'abandoned') GROUP BY d.id, d.number "
            . 'ORDER BY d.id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "BI7 record {$r['number']} has lines but was never posted";
        }
        return $v;
    }

    /** @return list<string> BI8 */
    private static function references(Db $db): array
    {
        $v = [];
        foreach ([
            'bond_stock place' => 'SELECT s.place_id AS ref FROM bond_stock s LEFT JOIN bond_place p ON p.id = s.place_id WHERE p.id IS NULL',
            'bond_stock item' => 'SELECT s.sku_id AS ref FROM bond_stock s LEFT JOIN sku k ON k.id = s.sku_id WHERE k.id IS NULL',
            'bond_journal place' => 'SELECT j.place_id AS ref FROM bond_journal j LEFT JOIN bond_place p ON p.id = j.place_id WHERE p.id IS NULL',
            'bond_journal item' => 'SELECT j.sku_id AS ref FROM bond_journal j LEFT JOIN sku k ON k.id = j.sku_id WHERE k.id IS NULL',
            'bond_journal line' => 'SELECT j.line_id AS ref FROM bond_journal j LEFT JOIN bond_line l ON l.id = j.line_id WHERE l.id IS NULL OR l.doc_id <> j.doc_id',
            'bond_line item' => 'SELECT l.sku_id AS ref FROM bond_line l LEFT JOIN sku k ON k.id = l.sku_id WHERE k.id IS NULL',
            'bond_line place' => 'SELECT l.id AS ref FROM bond_line l LEFT JOIN bond_place f ON f.id = l.from_place_id LEFT JOIN bond_place t ON t.id = l.to_place_id '
                . 'WHERE (l.from_place_id IS NOT NULL AND f.id IS NULL) OR (l.to_place_id IS NOT NULL AND t.id IS NULL)',
            'bond_opening level' => 'SELECT o.level_id AS ref FROM bond_opening o LEFT JOIN bond_place p ON p.id = o.level_id WHERE p.id IS NULL OR p.parent_id IS NOT NULL',
            'bond_opening line' => 'SELECT o.line_id AS ref FROM bond_opening o LEFT JOIN bond_line l ON l.id = o.line_id WHERE l.id IS NULL OR l.doc_id <> o.doc_id '
                . 'OR l.sku_id <> o.sku_id',
            'bond_doc correction' => "SELECT d.id AS ref FROM bond_doc d LEFT JOIN bond_line l ON l.id = d.corrects_line_id WHERE d.kind = 'correction' AND l.id IS NULL",
        ] as $what => $sql) {
            foreach ($db->column($sql . ' ORDER BY ref LIMIT ' . self::MAX_PER_CHECK) as $ref) {
                $v[] = "BI8 {$what} {$ref} names nothing";
            }
        }
        return $v;
    }
}
