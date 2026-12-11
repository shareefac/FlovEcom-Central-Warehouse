<?php

declare(strict_types=1);

namespace CW\Handovers;

use CW\Db;

/**
 * The nightly checks of the hand-overs (pack H; docs/decisions.md PH14), called by CW\Invariants::check, so bin/invariants.php, the
 * hammer and every stock test run them. Read only; at most MAX_PER_CHECK problems per check.
 *
 *  H1. every TRD document has a `handover` header; every final hand-over (posted or reversed, not itself a cancellation) has its sums,
 *      and exactly one `handover` entry on what its customer owes, of its gross, on its customer; every posted cancellation has the
 *      header of its original with the sums negated, and exactly one `handover_reversal` entry, the negation of the original's.
 *  H2. every entry that names a record names a final hand-over (a `handover` entry) or a posted cancellation of one (a
 *      `handover_reversal` entry).
 *  H3. a final hand-over's sums: net = the sum of its lines' units x price to the penny; VAT = net x its rate to the penny (none
 *      without a VAT code); gross = net + VAT.
 *  H4. a final hand-over (and its cancellation) books only `trade_sale` on hand at its warehouse, and per item the negation of its
 *      lines' units.
 *  H5. a payment reversal mirrors a payment of the same customer (the amount negated); a remembered price names an existing item, and
 *      one remembered from a hand-over names a final one of the same customer.
 *
 * CW-1259 (0101; docs/decisions.md PH30): H1-H4 hold for take-backs (TRB) too, the other way round: a final take-back has exactly one
 * `takeback` entry of MINUS its gross on its customer, its posted cancellation one `takeback_reversal` entry of plus it; its sums are its
 * lines'; it books only `trade_buyback` on hand at its warehouse, per item its lines' units (plus; its cancellation the negation). H2 names
 * an entry whose kind is not its record's (a take-back entry on a hand-over, or the other way round). And
 *  H6. every `trade_buyback` row of the ledger belongs to a take-back (no other record and no website books that word).
 */
final class HandoverInvariants
{
    private const MAX_PER_CHECK = 50;
    /**
     * The kinds checked, each: its entry and its cancellation's entry kinds, the sign of its entry (+1: the customer owes more; -1: less),
     * its movement word and the sign of its stock (-1: out; +1: in), its name in a message.
     */
    private const KINDS = [
        'TRD' => ['entry' => 'handover', 'reversal' => 'handover_reversal', 'sign' => 1, 'move' => 'trade_sale', 'stock' => -1, 'name' => 'hand-over'],
        'TRB' => ['entry' => 'takeback', 'reversal' => 'takeback_reversal', 'sign' => -1, 'move' => 'trade_buyback', 'stock' => 1, 'name' => 'take-back'],
    ];

    /** @return list<string> */
    public static function check(Db $db): array
    {
        $v = [];
        foreach (array_keys(self::KINDS) as $type) {
            array_push($v, ...self::headers($db, $type));
        }
        array_push($v, ...self::entries($db));
        foreach (array_keys(self::KINDS) as $type) {
            array_push($v, ...self::sums($db, $type), ...self::ledger($db, $type));
        }
        return [...$v, ...self::payments($db), ...self::buybacks($db)];
    }

    /** @return list<string> H1 */
    private static function headers(Db $db, string $type): array
    {
        $k = self::KINDS[$type];
        $v = [];
        foreach ($db->all("SELECT d.id, d.number, d.status, d.reverses_id, h.document_id AS h_id, h.counterparty_id, h.gross_amount, h.net_amount, "
            . "oh.gross_amount AS o_gross, oh.counterparty_id AS o_cp, "
            . "(SELECT COUNT(*) FROM counterparty_entry e WHERE e.document_id = d.id) AS n, "
            . "(SELECT MIN(e.kind) FROM counterparty_entry e WHERE e.document_id = d.id) AS kind, "
            . "(SELECT SUM(e.amount) FROM counterparty_entry e WHERE e.document_id = d.id) AS amount, "
            . "(SELECT MIN(e.counterparty_id) FROM counterparty_entry e WHERE e.document_id = d.id) AS e_cp "
            . 'FROM document d LEFT JOIN handover h ON h.document_id = d.id LEFT JOIN handover oh ON oh.document_id = d.reverses_id WHERE d.doc_type = ? '
            . 'ORDER BY d.id', [$type]) as $r) {
            if (count($v) >= self::MAX_PER_CHECK) {
                break;
            }
            $label = $r['number'] ?? ('draft #' . $r['id']);
            $name = $k['name'];
            if ($r['reverses_id'] !== null && $r['status'] !== 'posted') {
                continue; // a cancellation waiting for an OK (or refused one) has no header yet: its handler runs when it is posted
            }
            if ($r['h_id'] === null) {
                $v[] = "{$name} {$label}: no header (customer)";
                continue;
            }
            $final = in_array($r['status'], ['posted', 'reversed'], true);
            if (!$final) {
                if ($r['gross_amount'] !== null || (int) $r['n'] !== 0) {
                    $v[] = "{$name} {$label} is {$r['status']} but has sums or entries on what its customer owes";
                }
                continue;
            }
            if ($r['gross_amount'] === null || $r['net_amount'] === null) {
                $v[] = "{$name} {$label} is final without its sums";
                continue;
            }
            // A hand-over's entry is its gross; a take-back's its gross negated (the customer owes less).
            $own = $k['sign'] === 1 ? HandoverMath::money((string) $r['gross_amount']) : HandoverMath::negate((string) $r['gross_amount']);
            if ($r['reverses_id'] === null) {
                if ((int) $r['n'] !== 1 || $r['kind'] !== $k['entry'] || (int) $r['e_cp'] !== (int) $r['counterparty_id'] || bccomp((string) $r['amount'], $own, 2) !== 0) {
                    $v[] = "{$name} {$label}: " . (int) $r['n'] . ' entries on what its customer owes (' . ($r['kind'] ?? 'none') . ', ' . ($r['amount'] ?? '0')
                        . "), expected one {$name} entry of {$own} on its customer";
                }
                continue;
            }
            $headWant = $r['o_gross'] === null ? null : HandoverMath::negate((string) $r['o_gross']);
            if ($headWant === null || bccomp((string) $r['gross_amount'], $headWant, 2) !== 0 || (int) $r['o_cp'] !== (int) $r['counterparty_id']) {
                $v[] = "cancellation {$label}: its header is not its {$name}'s negated";
            }
            // The cancellation's entry: the original's entry negated (a hand-over's: minus its gross; a take-back's: plus its gross).
            $want = $headWant === null ? null : ($k['sign'] === 1 ? $headWant : HandoverMath::money((string) $r['o_gross']));
            if ((int) $r['n'] !== 1 || $r['kind'] !== $k['reversal'] || (int) $r['e_cp'] !== (int) $r['counterparty_id']
                || $want === null || bccomp((string) $r['amount'], $want, 2) !== 0) {
                $v[] = "cancellation {$label}: " . (int) $r['n'] . ' entries on what its customer owes (' . ($r['kind'] ?? 'none') . ', ' . ($r['amount'] ?? '0')
                    . '), expected one cancellation entry of ' . ($want ?? '?');
            }
        }
        return $v;
    }

    /** @return list<string> H2 (a hand-over's entries name hand-overs, a take-back's take-backs: CW-1259) */
    private static function entries(Db $db): array
    {
        $v = [];
        foreach ($db->all("SELECT e.id, e.kind, d.number, d.doc_type, d.status, d.reverses_id FROM counterparty_entry e LEFT JOIN document d ON d.id = e.document_id "
            . "WHERE e.document_id IS NOT NULL AND (d.id IS NULL OR d.doc_type NOT IN ('TRD', 'TRB') "
            . "OR (e.kind IN ('handover', 'handover_reversal') AND d.doc_type <> 'TRD') OR (e.kind IN ('takeback', 'takeback_reversal') AND d.doc_type <> 'TRB') "
            . "OR (e.kind IN ('handover', 'takeback') AND (d.reverses_id IS NOT NULL OR d.status NOT IN ('posted', 'reversed'))) "
            . "OR (e.kind IN ('handover_reversal', 'takeback_reversal') AND (d.reverses_id IS NULL OR d.status <> 'posted')) "
            . "OR e.kind NOT IN ('handover', 'handover_reversal', 'takeback', 'takeback_reversal')) ORDER BY e.id LIMIT " . self::MAX_PER_CHECK) as $r) {
            $name = in_array($r['kind'], ['takeback', 'takeback_reversal'], true) ? 'take-back' : 'hand-over';
            $v[] = "customer entry {$r['id']} ({$r['kind']}) names " . ($r['number'] ?? 'no final record') . ', not a final '
                . (in_array($r['kind'], ['handover', 'takeback'], true) ? $name : 'cancellation of a ' . $name);
        }
        return $v;
    }

    /** @return list<string> H3 */
    private static function sums(Db $db, string $type): array
    {
        $v = [];
        $lines = [];
        foreach ($db->all("SELECT l.document_id, l.sku_id, l.qty, l.unit_cost FROM document_line l JOIN document d ON d.id = l.document_id "
            . "WHERE d.doc_type = ? AND d.status IN ('posted', 'reversed') AND l.sku_id IS NOT NULL ORDER BY l.document_id, l.line_no", [$type]) as $l) {
            $lines[(int) $l['document_id']][] = $l;
        }
        foreach ($db->all("SELECT d.id, d.number, h.vat_code, h.vat_rate, h.net_amount, h.vat_amount, h.gross_amount FROM document d JOIN handover h ON h.document_id = d.id "
            . "WHERE d.doc_type = ? AND d.status IN ('posted', 'reversed') AND h.net_amount IS NOT NULL ORDER BY d.id", [$type]) as $r) {
            if (count($v) >= self::MAX_PER_CHECK) {
                break;
            }
            $net = HandoverMath::net($lines[(int) $r['id']] ?? []);
            $vat = HandoverMath::vat($net, $r['vat_rate'] === null ? null : (string) $r['vat_rate']);
            if (bccomp($net, (string) $r['net_amount'], 2) !== 0 || bccomp($vat, (string) $r['vat_amount'], 2) !== 0
                || bccomp(bcadd($net, $vat, 2), (string) $r['gross_amount'], 2) !== 0 || ($r['vat_rate'] !== null && $r['vat_code'] === null)) {
                $v[] = self::KINDS[$type]['name'] . " {$r['number']}: sums {$r['net_amount']} + {$r['vat_amount']} = {$r['gross_amount']}, its lines give {$net} + {$vat}";
            }
        }
        return $v;
    }

    /** @return list<string> H4 */
    private static function ledger(Db $db, string $type): array
    {
        $k = self::KINDS[$type];
        $v = [];
        foreach ($db->all('SELECT sl.id, d.number FROM stock_ledger sl JOIN document d ON d.id = sl.document_id WHERE d.doc_type = ? '
            . "AND (sl.movement_type <> ? OR sl.warehouse_id <> d.warehouse_id OR sl.bucket <> 'on_hand') ORDER BY sl.id LIMIT " . self::MAX_PER_CHECK, [$type, $k['move']]) as $r) {
            $v[] = "{$k['name']} {$r['number']}: ledger row {$r['id']} is not " . ($type === 'TRD' ? 'a trade sale' : 'a buy-back') . ' on hand at its warehouse';
        }
        // A line's units: a cancellation's lines are the original's negated, so both book (stock sign) x their lines' units.
        foreach ($db->all('SELECT x.document_id, x.sku_id, x.q, y.q AS booked, d.number FROM (SELECT l.document_id, l.sku_id, SUM(l.qty) AS q FROM document_line l '
            . "JOIN document d ON d.id = l.document_id WHERE d.doc_type = ? AND d.status IN ('posted', 'reversed') AND l.sku_id IS NOT NULL GROUP BY l.document_id, l.sku_id) x "
            . 'JOIN document d ON d.id = x.document_id LEFT JOIN (SELECT sl.document_id, sl.sku_id, SUM(sl.qty_delta) AS q FROM stock_ledger sl JOIN document dd ON dd.id = sl.document_id '
            . "WHERE dd.doc_type = ? AND sl.bucket = 'on_hand' GROUP BY sl.document_id, sl.sku_id) y ON y.document_id = x.document_id AND y.sku_id = x.sku_id "
            . 'WHERE y.q IS NULL OR y.q <> ? * x.q ORDER BY x.document_id LIMIT ' . self::MAX_PER_CHECK, [$type, $type, $k['stock']]) as $r) {
            $v[] = "{$k['name']} {$r['number']}: item {$r['sku_id']} booked " . ($r['booked'] ?? 'nothing') . ', its lines say ' . ($k['stock'] * (int) $r['q']);
        }
        // The other side (CW-1259 round 1, E7; PH34): what the ledger booked for an item the record has no line of (or for a record that is not final).
        foreach ($db->all('SELECT y.document_id, y.sku_id, y.q, d.number FROM (SELECT sl.document_id, sl.sku_id, SUM(sl.qty_delta) AS q FROM stock_ledger sl '
            . "JOIN document dd ON dd.id = sl.document_id WHERE dd.doc_type = ? AND sl.bucket = 'on_hand' GROUP BY sl.document_id, sl.sku_id) y "
            . 'JOIN document d ON d.id = y.document_id LEFT JOIN (SELECT l.document_id, l.sku_id FROM document_line l JOIN document d2 ON d2.id = l.document_id '
            . "WHERE d2.doc_type = ? AND d2.status IN ('posted', 'reversed') AND l.sku_id IS NOT NULL GROUP BY l.document_id, l.sku_id) x "
            . 'ON x.document_id = y.document_id AND x.sku_id = y.sku_id WHERE x.document_id IS NULL ORDER BY y.document_id LIMIT ' . self::MAX_PER_CHECK, [$type, $type]) as $r) {
            $v[] = "{$k['name']} " . ($r['number'] ?? '#' . $r['document_id']) . ": item {$r['sku_id']} booked {$r['q']}, it has no line of it";
        }
        return $v;
    }

    /**
     * @return list<string> H6 (CW-1259): the buy-back word only on a take-back, whatever the row's channel (round 1, E7: a forged or mis-booked
     * row with a channel too). Read through ix_stock_ledger_store_type (channel_id, movement_type, id), one indexed read per channel and one
     * for the rows without a channel (a document's), never the whole ledger and no new index (production, 11 Dec 2026: 4.3 million rows).
     */
    private static function buybacks(Db $db): array
    {
        $v = [];
        $sql = 'SELECT sl.id, sl.doc_ref, d.doc_type FROM stock_ledger sl FORCE INDEX (ix_stock_ledger_store_type) LEFT JOIN document d ON d.id = sl.document_id '
            . "WHERE %s AND sl.movement_type = 'trade_buyback' AND (d.id IS NULL OR d.doc_type <> 'TRB') ORDER BY sl.id LIMIT " . self::MAX_PER_CHECK;
        $reads = [[sprintf($sql, 'sl.channel_id IS NULL'), []]];
        foreach (array_map('intval', $db->column('SELECT id FROM channel ORDER BY id')) as $channel) {
            $reads[] = [sprintf($sql, 'sl.channel_id = ?'), [$channel]];
        }
        foreach ($reads as [$q, $params]) {
            foreach ($db->all($q, $params) as $r) {
                if (count($v) >= self::MAX_PER_CHECK) {
                    break 2;
                }
                $v[] = "ledger row {$r['id']} (" . ($r['doc_ref'] ?? 'no record') . ') books a buy-back outside a take-back';
            }
        }
        return $v;
    }

    /** @return list<string> H5 */
    private static function payments(Db $db): array
    {
        $v = [];
        foreach ($db->all("SELECT r.id, r.counterparty_id, r.amount, p.kind AS p_kind, p.counterparty_id AS p_cp, p.amount AS p_amount FROM counterparty_entry r "
            . "LEFT JOIN counterparty_entry p ON p.id = r.reverses_id WHERE r.kind = 'payment_reversal' ORDER BY r.id") as $r) {
            if (count($v) >= self::MAX_PER_CHECK) {
                break;
            }
            if ($r['p_kind'] !== 'payment' || (int) $r['p_cp'] !== (int) $r['counterparty_id'] || bccomp((string) $r['amount'], HandoverMath::negate((string) $r['p_amount']), 2) !== 0) {
                $v[] = "customer entry {$r['id']}: a payment reversal that does not mirror a payment of its customer";
            }
        }
        foreach ($db->all('SELECT p.counterparty_id, p.sku_id, p.source, p.document_id FROM counterparty_price p LEFT JOIN sku s ON s.id = p.sku_id '
            . "LEFT JOIN document d ON d.id = p.document_id LEFT JOIN handover h ON h.document_id = p.document_id WHERE s.id IS NULL OR (p.source = 'handover' AND "
            . "(d.id IS NULL OR d.doc_type <> 'TRD' OR d.status NOT IN ('posted', 'reversed') OR d.reverses_id IS NOT NULL OR h.counterparty_id <> p.counterparty_id)) "
            . 'LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "remembered price of customer {$r['counterparty_id']} for item {$r['sku_id']}: no such item, or not from a final hand-over of that customer";
        }
        return $v;
    }
}
