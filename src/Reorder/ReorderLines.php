<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Db;
use CW\PurchaseOrders\PoMath;

/**
 * The stored reorder list (pack G; docs/decisions.md PG3): what the list, its download and Low-stock warnings read, so a page view
 * reads one page of lines and never works the list out (ReorderRefresh writes it).
 *
 *  page()   one page in list order (urgent, then the fastest seller, then the fewest days left, then the item: RF1), and the total. Two reads:
 *           the ids of the page from the compact rows (reorder_line, sorted as they are read), then their whole lines
 *           (reorder_line_detail, by primary key). With the total the sums of the WHOLE list (RF6), by exactly the same condition as its rows.
 *  ids()    every id in list order (the download, read in chunks with lines()).
 *  lines()  the whole lines of some ids, in the order given.
 * Filters (ReorderList::filters plus `low`): brand (the column ignores case), main supplier, words of the name, brand or code, or a CW
 * code, urgent only, below the safety stock only (whatever there is to buy), show need (something to buy) or all, and low (Low-stock
 * warnings: any, set (CW keeps a figure), own (each website keeps its own)); and two lists of ids the page gives (RF5: "Supplier has none"): `hide`, left
 * out, and `only`, nothing but those.
 *
 * "Buy for N days" (filter `buy_for`; docs/decisions.md BF1-BF3, BF9): every listed line bought for N days in place of its order cycle.
 * The compact rows hold the inputs of a line's need (INPUTS, written by ReorderRefresh with the line), so a read of the compact rows works
 * out, in SQL, each line's packs and cost for N exactly as ReorderMath::line() does (buyForSql()): "Products to buy", the count and the
 * order follow N without reading a JSON line, the ledger or an order line. The lines of the page (or of a chunk of the download) are then
 * read as always and worked out for N in PHP (ReorderList::forDays()), so what is shown is ReorderMath's own figures; the SQL only chooses,
 * counts and orders them (tests hold SQL = PHP). A page bought for N is two reads of the compact rows (the counts, then the page's ids),
 * each one pass over the listed rows (about 20,000), then the 200 lines by primary key.
 */
final class ReorderLines
{
    public const LOW = ['any', 'set', 'own'];
    /** What the supplier filter means (`from`, RF3): the product's main supplier, the one it was last bought from while another is its main one, either. */
    public const FROM = ['main', 'last', 'any'];
    /** ReorderMath::compare() in SQL (RF1); idsN() the same for "Buy for N days": sales a day do not depend on N, so both lists stand in one order. */
    private const ORDER = 'ORDER BY rl.urgent DESC, rl.d_e6 DESC, rl.cover_now_e1, rl.sku_id';
    /**
     * A line's packs bought for N days from its packs before the smallest order and steps (`packs0` of buyForSql()'s table `k`): 0 when
     * never suggested or nothing to buy, else ⌈max(p, moq) / mult⌉·mult, where p = max(s, ⌊(2·packs0 + s) / 2s⌋·s): single items in steps of s (RF2;
     * ReorderMath::line()), which is packs0 itself where the step is 1.
     */
    private const PACKS_N = 'IF(k.never_suggested = 1 OR k.packs0 = 0, 0, ((GREATEST(k.step, ((2 * k.packs0 + k.step) DIV (2 * k.step)) * k.step, k.moq_packs) + k.multiple_packs - 1) '
        . 'DIV k.multiple_packs) * k.multiple_packs)';
    /** The step single items are bought in, from the stored inputs: ReorderMath::step() in SQL (RF2, E4: the row holds the setting, whether it applies is worked out here). */
    private const STEP = 'IF(rl.units_per_pack = 1 AND rl.moq_packs = 1 AND rl.multiple_packs = 1 AND rl.min_stock IS NULL AND rl.max_stock IS NULL, GREATEST(1, COALESCE(rl.round_to, 1)), 1)';
    /**
     * The reads of buyForSql()'s table (BF9): `k` is worked out once into a table of its own (NO_MERGE), and no condition is pushed into it
     * (NO_DERIVED_CONDITION_PUSHDOWN), so each row's need is worked out once, not again for "to buy", the count and the order.
     */
    private const HINT_N = '/*+ NO_MERGE(k) NO_DERIVED_CONDITION_PUSHDOWN(k) */';
    /**
     * The compact inputs of a line's need (0061; BF3), in the order inputs() gives them: sales a day × the factor (e6), delivery days, spare
     * days, available + on order, the smallest and largest stock, the pack, its smallest order and steps (packs), nearest rounding, the pack
     * price (e4). NULL d_e6: not stored yet. And (0110; RF2) the step of single items as it was set when the line was worked out (NULL: none, 1).
     */
    public const INPUTS = ['d_e6', 'lead_days', 'safety_days', 'stock_position', 'min_stock', 'max_stock', 'units_per_pack', 'moq_packs', 'multiple_packs',
        'round_nearest', 'pack_price_e4', 'round_to'];

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * One page and the total. Bought for N days (`buy_for`) also `waiting`: how many lines of the filters have no inputs for N yet (BF4:
     * written by the refresh since 0061; until then such a line is never "to buy" for N, and the page says so); 0 for the usual list.
     *
     * `sums` is the whole list, not the page (RF6): how many are urgent, how many are not but have something to buy, what all of it costs (held at
     * ReorderMath::VALUE_MAX_E4), how many of those to buy have no price and so are not in that cost, and how many sell 1 or more a day.
     *
     * @param array<string, mixed> $f ReorderList::filters() (+ `low`, `hide`, `only`)
     * @return array{lines: list<array<string, mixed>>, total: int, waiting: int, sums: array{urgent: int, buy: int, value_e4: int, no_price: int, fast: int}}
     */
    public function page(array $f, int $page, int $size): array
    {
        $days = self::days($f);
        $limit = ' LIMIT ' . max(1, $size) . ' OFFSET ' . max(0, ($page - 1) * $size);
        if ($days !== null) {
            [$sql, $params, $need] = self::buyForSql($f, $days);
            $c = (array) $this->db->one('SELECT ' . self::HINT_N . ' COALESCE(SUM(k.ready = 0), 0) AS waiting, '
                . self::sumsSql('k', $need ? '(' . self::PACKS_N . ' > 0)' : '1', '(' . self::PACKS_N . ' > 0)',
                    'LEAST(CAST(' . self::PACKS_N . ' AS DECIMAL(40, 0)) * k.pack_price_e4, ' . ReorderMath::VALUE_MAX_E4 . ')') . ' FROM ' . $sql, $params);
            $ids = array_map('intval', $this->db->column(self::idsN($sql, $need) . $limit, $params));
            return ['lines' => $this->lines($ids, $days), 'total' => (int) $c['n'], 'waiting' => (int) $c['waiting'], 'sums' => self::sums($c)];
        }
        [$where, $params, $join] = self::where($f);
        // A shop's own product now is on the list of every product, never to buy there (lines()): not counted either.
        $c = (array) $this->db->one('SELECT ' . self::sumsSql('rl', '1', '(rl.need = 1 AND op.sku_id IS NULL)', 'rl.value_e4', 'op.sku_id IS NULL')
            . " FROM reorder_line rl{$join} LEFT JOIN item_owner op ON op.open_sku = rl.sku_id WHERE {$where}", $params);
        $ids = array_map('intval', $this->db->column("SELECT rl.sku_id FROM reorder_line rl{$join} WHERE {$where} " . self::ORDER . $limit, $params));
        return ['lines' => $this->lines($ids), 'total' => (int) $c['n'], 'waiting' => 0, 'sums' => self::sums($c)];
    }

    /**
     * The count and the sums of a list (RF6): $keep which rows are on it, $buy which have something to buy, $value what a row costs (e4), $ours which may be urgent.
     */
    private static function sumsSql(string $t, string $keep, string $buy, string $value, string $ours = '1'): string
    {
        $urgent = "({$t}.urgent = 1 AND {$ours})";
        return "COALESCE(SUM({$keep}), 0) AS n, COALESCE(SUM({$keep} AND {$urgent}), 0) AS urgent, COALESCE(SUM({$buy} AND NOT {$urgent}), 0) AS buy, "
            . "LEAST(COALESCE(SUM(IF({$buy}, COALESCE({$value}, 0), 0)), 0), " . ReorderMath::VALUE_MAX_E4 . ') AS value_e4, '
            . "COALESCE(SUM({$buy} AND {$t}.pack_price_e4 IS NULL), 0) AS no_price, COALESCE(SUM({$keep} AND {$t}.d_e6 >= 1000000), 0) AS fast";
    }

    /** @param array<string, mixed> $c @return array{urgent: int, buy: int, value_e4: int, no_price: int, fast: int} */
    private static function sums(array $c): array
    {
        return ['urgent' => (int) $c['urgent'], 'buy' => (int) $c['buy'], 'value_e4' => (int) $c['value_e4'], 'no_price' => (int) $c['no_price'], 'fast' => (int) $c['fast']];
    }

    /**
     * The same sums of lines already in hand (the website stock's list, which is worked out whole on the page).
     *
     * @param list<array<string, mixed>> $lines
     * @return array{urgent: int, buy: int, value_e4: int, no_price: int, fast: int}
     */
    public static function sumsOf(array $lines): array
    {
        $s = ['urgent' => 0, 'buy' => 0, 'value_e4' => 0, 'no_price' => 0, 'fast' => 0];
        foreach ($lines as $l) {
            $buy = (int) $l['packs'] > 0;
            $s['urgent'] += $l['urgent'] ? 1 : 0;
            $s['buy'] += $buy && !$l['urgent'] ? 1 : 0;
            $value = (int) ($l['value_e4'] ?? 0);
            $s['value_e4'] = $s['value_e4'] > ReorderMath::VALUE_MAX_E4 - $value ? ReorderMath::VALUE_MAX_E4 : $s['value_e4'] + $value;
            $s['no_price'] += $buy && $l['pack_price'] === null ? 1 : 0;
            $s['fast'] += (int) $l['d_e6'] >= 1_000_000 ? 1 : 0;
        }
        return $s;
    }

    /**
     * When the figures of some products were read (UTC, Clock::DB): what "Supplier has none" compares a delivery with (RF5).
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function readAt(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($this->db->all('SELECT sku_id, read_at FROM reorder_line WHERE sku_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $out[(int) $r['sku_id']] = (string) $r['read_at'];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $f
     * @return list<int>
     */
    public function ids(array $f): array
    {
        $days = self::days($f);
        if ($days !== null) {
            [$sql, $params, $need] = self::buyForSql($f, $days);
            return array_map('intval', $this->db->column(self::idsN($sql, $need), $params));
        }
        [$where, $params, $join] = self::where($f);
        return array_map('intval', $this->db->column("SELECT rl.sku_id FROM reorder_line rl{$join} WHERE {$where} " . self::ORDER, $params));
    }

    /**
     * The whole lines of some ids, in the order given; with $days, each bought for those days (ReorderList::forDays(), BF2).
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function lines(array $ids, ?int $days = null): array
    {
        if ($ids === []) {
            return [];
        }
        $by = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            // By primary key whatever the statistics say (a freshly filled table read "one row" and was scanned whole: PG12).
            foreach ($this->db->all('SELECT sku_id, CAST(line AS CHAR) AS line FROM reorder_line_detail FORCE INDEX (PRIMARY) WHERE sku_id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                $chunk) as $r) {
                $by[(int) $r['sku_id']] = (array) json_decode((string) $r['line'], true, 64, JSON_THROW_ON_ERROR);
            }
        }
        // CW-1153 (the final review of 2d13f32, M20): an item that is a shop's own NOW is never suggested on any line (the All view, its export,
        // Buy for N days), whatever its stored line says (its refresh after the mark may have failed): read from the open marks at every read.
        $own = [];
        foreach (array_chunk(array_keys($by), 1000) as $chunk) {
            foreach ($this->db->all('SELECT p.sku_id, c.name FROM item_owner p JOIN channel c ON c.id = p.channel_id WHERE p.open_sku IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $own[(int) $r['sku_id']] = (string) $r['name'];
            }
        }
        $out = [];
        foreach ($ids as $id) {
            if (isset($by[$id])) {
                $line = $days === null ? $by[$id] : ReorderList::forDays($by[$id], $days);
                $out[] = isset($own[$id]) ? self::ownNow($line, $own[$id]) : $line;
            }
        }
        return $out;
    }

    /**
     * A stored line of an item that is a shop's own now: nothing to buy, never urgent, "never suggested" in the words ReorderList gives it.
     *
     * @param array<string, mixed> $l
     * @return array<string, mixed>
     */
    private static function ownNow(array $l, string $shop): array
    {
        $flags = array_values(array_filter((array) ($l['flags'] ?? []), static fn ($f): bool => $f !== 'urgent'));
        if (!in_array('own_item', $flags, true)) {
            $flags[] = 'own_item';
        }
        return array_merge($l, ['never' => $l['never'] ?? ($shop . '\'s own item (its own purchases, not ours)'), 'packs' => 0, 'units' => 0,
            'value_e4' => ($l['value_e4'] ?? null) === null ? null : 0, 'urgent' => false, 'below_safety' => false, 'flags' => $flags]);
    }

    /**
     * The compact inputs of a line (INPUTS order; BF3): what ReorderRefresh stores with the line, and compares with what is stored.
     *
     * @param array<string, mixed> $l a ReorderList::lines() line (usual)
     * @return list<?int>
     */
    public static function inputs(array $l): array
    {
        return [(int) $l['d_e6'], (int) $l['lead'], (int) $l['safety'], (int) $l['position'], $l['min_stock'] === null ? null : (int) $l['min_stock'],
            $l['max_stock'] === null ? null : (int) $l['max_stock'], (int) $l['upp'], (int) $l['moq'], (int) $l['mult'], $l['rounding'] === 'nearest' ? 1 : 0,
            $l['pack_price'] === null ? null : PoMath::e4((string) $l['pack_price']), isset($l['round_to']) ? (int) $l['round_to'] : null];
    }

    /** The days of "Buy for N days" in the filters, or null (the usual order cycles). @param array<string, mixed> $f */
    private static function days(array $f): ?int
    {
        $d = $f['buy_for'] ?? null;
        return is_int($d) && $d > 0 ? $d : null;
    }

    /** The ids of buyForSql()'s table in list order: those with packs for N ($need, "Products to buy") or all. */
    private static function idsN(string $sql, bool $need): string
    {
        return 'SELECT ' . self::HINT_N . ' k.sku_id FROM ' . $sql . ($need ? ' WHERE ' . self::PACKS_N . ' > 0' : '')
            . ' ORDER BY k.urgent DESC, k.d_e6 DESC, k.cover_now_e1, k.sku_id'; // self::ORDER on k (RF1)
    }

    /**
     * The listed lines matching the filters, each with its packs before the smallest order and steps bought for $days days, worked out in
     * SQL from the compact inputs exactly as ReorderMath::line() does with $days in place of R (BF3; every quantity is a whole number and
     * never below 0, so DIV is PHP's intdiv and (a + b - 1) DIV b its ceilDiv):
     *   raw = ⌈d·(L + days + S) / 10^6⌉;  target = min(max(raw, min_stock ?? 0), max_stock ?? ∞);  need = max(0, target - P)
     *   packs0 = ⌈need / upp⌉, or ⌊(2·need + upp) / (2·upp)⌋ rounded to the nearest: both are (need·(1+r) + upp - 1 + r) DIV (upp·(1+r))
     *            with r = 1 for nearest, else 0 (packs0 = 0 whenever need = 0)
     * then PACKS_N (single items in steps, the smallest order, the steps, never suggested) in the reads (idsN(), page()).
     * A row without inputs (d_e6 NULL, BF4) has no packs (`ready` 0): never "to buy", and last in its group.
     * Returns the FROM part (a derived table `k`: sku_id, urgent, d_e6, cover_now_e1, never_suggested, moq_packs, multiple_packs,
     * pack_price_e4, step, ready, packs0), its parameters, and whether only lines with packs are kept ("Products to buy"; every product and below
     * the safety stock: whatever there is to buy, as the usual list).
     * BF9 (EXPLAIN on 20,000 lines): the inner read names no index of the list's order (they start with `listed`, true of nearly every row:
     * read through one, every row was a second look-up by primary key, 100 ms of a 146 ms count); a brand or a supplier still takes its own.
     *
     * @param array<string, mixed> $f
     * @return array{0: string, 1: list<mixed>, 2: bool}
     */
    private static function buyForSql(array $f, int $days): array
    {
        [$where, $params, $join] = self::where($f, false);
        $sql = '(SELECT rl.sku_id, rl.urgent, rl.d_e6, rl.cover_now_e1, rl.never_suggested, rl.moq_packs, rl.multiple_packs, rl.pack_price_e4, '
            . self::STEP . ' AS step, rl.d_e6 IS NOT NULL AS ready, '
            . '(GREATEST(0, LEAST(GREATEST((rl.d_e6 * (rl.lead_days + ? + rl.safety_days) + 999999) DIV 1000000, COALESCE(rl.min_stock, 0)), '
            . 'COALESCE(rl.max_stock, 9223372036854775807)) - rl.stock_position) * (1 + rl.round_nearest) + rl.units_per_pack - 1 + rl.round_nearest) '
            . 'DIV (rl.units_per_pack * (1 + rl.round_nearest)) AS packs0 '
            . "FROM reorder_line rl IGNORE INDEX (ix_reorder_line_need, ix_reorder_line_all, ix_reorder_line_below){$join} WHERE {$where}) k";
        return [$sql, [$days, ...$params], !(bool) ($f['below'] ?? false) && ($f['show'] ?? 'need') === 'need'];
    }

    /** @return list<string> the brands of the listed items (the brand filter) */
    public function brands(): array
    {
        return array_map('strval', $this->db->column('SELECT DISTINCT brand FROM reorder_line WHERE listed = 1 AND brand IS NOT NULL ORDER BY brand'));
    }

    /** @return int how many items are listed */
    public function count(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM reorder_line WHERE listed = 1');
    }

    /**
     * @param array<string, mixed> $f
     * @return array{0: string, 1: list<mixed>, 2: string}
     */
    private static function where(array $f, bool $storedNeed = true): array
    {
        $where = ['rl.listed = 1'];
        $params = [];
        $join = '';
        $below = (bool) ($f['below'] ?? false);
        if ($below) {
            $where[] = 'rl.below_safety = 1';
        } elseif ($storedNeed && ($f['show'] ?? 'need') === 'need') {
            $where[] = 'rl.need = 1'; // the usual list's "to buy"; bought for N days, buyForSql() keeps those with packs for N
        }
        // CW-1153 (VB16; the Codex review of bd9104d, M18): a shop's own item NOW is never on a list of what to buy (to buy, below the safety
        // stock, bought for N days), whatever its stored line still says (its refresh after the mark can fail or wait for the nightly run): read
        // from the open marks (item_owner's unique open_sku) at every read. The list of all lines keeps it, flagged.
        if ($below || ($f['show'] ?? 'need') === 'need' || !$storedNeed) {
            $where[] = 'NOT EXISTS (SELECT 1 FROM item_owner op WHERE op.open_sku = rl.sku_id)';
        }
        if ($f['urgent'] ?? false) {
            $where[] = 'rl.urgent = 1';
        }
        if (($f['brand'] ?? null) !== null) {
            $where[] = 'rl.brand = ?';
            $params[] = (string) $f['brand'];
        }
        if (($f['supplier'] ?? null) !== null) {
            // `from` (RF3): its main products (the list and its drafts), those last bought there though another supplier is their main one or none is, or both.
            $by = in_array($f['from'] ?? null, self::FROM, true) ? (string) $f['from'] : 'main';
            $where[] = match ($by) {
                'last' => 'rl.last_supplier_id = ? AND (rl.supplier_id IS NULL OR rl.supplier_id <> ?)',
                'any' => '(rl.supplier_id = ? OR rl.last_supplier_id = ?)',
                default => 'rl.supplier_id = ?',
            };
            array_push($params, ...array_fill(0, $by === 'main' ? 1 : 2, (int) $f['supplier']));
        }
        foreach (['only' => 'IN', 'hide' => 'NOT IN'] as $k => $in) {
            if (is_array($f[$k] ?? null) && ($f[$k] !== [] || $k === 'only')) {
                $where[] = $f[$k] === [] ? '1 = 0' : "rl.sku_id {$in} (" . implode(', ', array_fill(0, count($f[$k]), '?')) . ')';
                array_push($params, ...array_map('intval', array_values($f[$k])));
            }
        }
        $low = in_array($f['low'] ?? 'any', self::LOW, true) ? (string) ($f['low'] ?? 'any') : 'any';
        if ($low === 'set') {
            $where[] = 'rl.low_stock_level IS NOT NULL';
        } elseif ($low === 'own') {
            $where[] = 'rl.low_stock_level IS NULL';
        }
        $q = (string) ($f['q'] ?? '');
        if ($q !== '') {
            if (preg_match('/^(?:cw-?)?0*([0-9]{1,10})$/iD', $q, $m) === 1) {
                $where[] = 'rl.sku_id = ?';
                $params[] = (int) $m[1];
            } else {
                $join = ' JOIN sku s ON s.id = rl.sku_id';
                foreach (array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $w) {
                    $where[] = "CONCAT_WS(' ', s.name, s.brand, s.code) LIKE ?";
                    $params[] = '%' . addcslashes($w, '\\%_') . '%';
                }
            }
        }
        return [implode(' AND ', $where), $params, $join];
    }
}
