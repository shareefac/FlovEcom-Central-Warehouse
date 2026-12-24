<?php

declare(strict_types=1);

namespace CW\Ui;

use CW\CwException;
use CW\Db;
use CW\PurchaseOrders\PoLinesFile;
use CW\PurchaseOrders\PoMath;
use CW\Suppliers\SupplierItems;
use CW\Suppliers\SupplierPrices;
use CW\Ui\Controller\PurchaseOrdersController;

/**
 * A document's lines as a standard grid (the owner, 6 Nov 2026: "purchase invoice and sales invoice, purchase order view style need to
 * standard feel, need also key shortcut: item new and delete, field switching, all need"; docs/decisions.md KG1-KG11): the server's half,
 * shared by the purchase order's and the supplier invoice's page (and, later, the sales invoice's). With the script, a line is filled in
 * place and every POST of the page sends ALL lines at once: the saved lines as before (each page's own fields), and the NEW lines in one
 * field, `new_lines`: JSON, a list of {si: one of the supplier's packs | sku: an item, q: the packs or qty as typed, p: the price as typed}.
 * One field however many lines (PHP's max_input_vars cannot cut them off, as the quick adjustment's `lines`, AG3); the server trusts none
 * of it: each page turns the lines into its service's lines and the service checks every rule, in the save's own transaction.
 * Without the script the field stays empty and the page works as before.
 */
final class DocGrid
{
    public const FIELD = 'new_lines';
    /** A typed figure is at most this long (a price box's maxlength). */
    private const TEXT_MAX = 16;
    /** The most units a suggestion may be (po_line.suggested_units, as PurchaseOrders takes it). */
    private const SUGGESTED_MAX = 2_000_000_000;

    /**
     * The new lines the form sent ($sent: the field as sent), in order. '' or none: no line. $strict (a save): anything but the script's shape is 400 bad_form, so a
     * line is never half read; more than twice the document's limit too (the service refuses past its limit in words; a page never sends
     * that many). Not $strict (a page drawn again): what can be read, at most twice the limit.
     *
     * @return list<array{si: ?int, sku: ?int, u: ?int, line: ?int, q: string, p: string}>
     */
    public static function read(mixed $sent, int $max, bool $strict = true): array
    {
        $raw = is_string($sent) ? trim($sent) : '';
        if ($raw === '') {
            return [];
        }
        $bad = static fn (): CwException => new CwException('bad_form', Words::ERROR['bad_form'], 400, ['field' => self::FIELD]);
        try {
            $list = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            if ($strict) {
                throw $bad();
            }
            return [];
        }
        if (!is_array($list) || !array_is_list($list) || ($strict && count($list) > 2 * $max)) {
            if ($strict) {
                throw $bad();
            }
            return [];
        }
        $out = [];
        foreach (array_slice($list, 0, 2 * $max) as $l) {
            $line = is_array($l) ? self::line($l) : null;
            if ($line === null) {
                if ($strict) {
                    throw $bad();
                }
                continue;
            }
            $out[] = $line;
        }
        return $out;
    }

    /**
     * One new line as sent: exactly one of si / sku (a positive whole number), q and p as typed (text or a number; at most TEXT_MAX
     * characters); an item (sku) may say its items per pack (u: a case's barcode stands for its units, PX8); `line` N: it replaces saved line
     * N, removed in the same post (its item changed in place, KG22), and takes its place. A line of Fetch items (docs/decisions.md RF11) also says `f`, the
     * items per pack its list showed, and `s`, the units CW suggested there (0: none). Null when it is not one.
     *
     * @param array<mixed> $l
     * @return array{si: ?int, sku: ?int, u: ?int, line: ?int, q: string, p: string, f?: int, s?: int}|null
     */
    private static function line(array $l): ?array
    {
        $id = static fn (mixed $v): ?int => is_int($v) ? ($v > 0 ? $v : null) : (is_string($v) ? UiRequest::id($v) : null);
        $si = array_key_exists('si', $l) && $l['si'] !== null ? $id($l['si']) : null;
        $sku = array_key_exists('sku', $l) && $l['sku'] !== null ? $id($l['sku']) : null;
        if (($si === null) === ($sku === null) || (isset($l['si']) && $si === null) || (isset($l['sku']) && $sku === null)) {
            return null;
        }
        $u = null;
        if (($l['u'] ?? null) !== null) {
            $u = $id($l['u']);
            if ($u === null || $si !== null || $u > PoMath::MAX_UNITS_PER_PACK) {
                return null;
            }
        }
        $line = null;
        if (($l['line'] ?? null) !== null) {
            $line = $id($l['line']);
            if ($line === null || $line > 99999) {
                return null;
            }
        }
        $fetched = [];
        if (($l['f'] ?? null) !== null) {
            $f = $id($l['f']);
            $n = $l['s'] ?? 0;
            $n = is_int($n) ? $n : (is_string($n) && preg_match('/^[0-9]{1,10}$/D', $n) === 1 ? (int) $n : -1);
            if ($f === null || $f > PoMath::MAX_UNITS_PER_PACK || $n < 0 || $n > self::SUGGESTED_MAX) {
                return null;
            }
            $fetched = ['f' => $f, 's' => $n];
        }
        $text = static fn (mixed $v): ?string => $v === null ? '' : (is_string($v) || is_int($v) || is_float($v) ? trim((string) $v) : null);
        $q = $text($l['q'] ?? null);
        $p = $text($l['p'] ?? null);
        if ($q === null || $p === null || mb_strlen($q) > self::TEXT_MAX || mb_strlen($p) > self::TEXT_MAX) {
            return null;
        }
        return ['si' => $si, 'sku' => $sku, 'u' => $u === 1 ? null : $u, 'line' => $line, 'q' => $q, 'p' => $p] + $fetched;
    }

    /**
     * The new lines as the field holds them (the script's shape: si, or sku and its items per pack when more than 1, then q and p), to draw
     * them again. @param list<array{si: ?int, sku: ?int, u: ?int, line: ?int, q: string, p: string}> $new
     */
    public static function json(array $new): string
    {
        if ($new === []) {
            return '';
        }
        return (string) json_encode(array_map(static fn (array $l): array => ($l['si'] !== null ? ['si' => $l['si']] : ['sku' => $l['sku']] + ($l['u'] !== null ? ['u' => $l['u']] : []))
            + ($l['line'] !== null ? ['line' => $l['line']] : []) + ['q' => $l['q'], 'p' => $l['p']]
            + array_intersect_key($l, ['f' => 0, 's' => 0]), $new), JSON_THROW_ON_ERROR);
    }

    /** Whether any of the new lines came from Fetch items (`f`): only then is the page's room for lines asked before the save. @param list<array<string, mixed>> $new */
    public static function fetched(array $new): bool
    {
        return array_filter($new, static fn (array $l): bool => isset($l['f'])) !== [];
    }

    /**
     * The new lines of Fetch items whose pack changed since their list was drawn: their places in $new. An order or invoice in 3 boxes of 10 is never saved
     * as 3 of 24 (docs/decisions.md RF11). One read.
     *
     * @param list<array<string, mixed>> $new
     * @return array<int, true>
     */
    public static function packsChanged(Db $db, array $new): array
    {
        $ask = array_filter($new, static fn (array $l): bool => isset($l['f']) && $l['si'] !== null);
        $now = [];
        foreach (array_chunk(array_values(array_unique(array_column($ask, 'si'))), 1000) as $chunk) {
            foreach ($db->all('SELECT id, units_per_pack FROM supplier_item WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $now[(int) $r['id']] = (int) $r['units_per_pack'];
            }
        }
        return array_fill_keys(array_keys(array_filter($ask, static fn (array $l): bool => isset($now[$l['si']]) && $now[$l['si']] !== $l['f'])), true);
    }

    /** Packs (or a qty) as typed: a whole number, else null (the service's words refuse it). */
    public static function packs(string $q): ?int
    {
        return PoLinesFile::wholeNumber($q);
    }

    /**
     * The new lines drawn again after a refusal (every typed line kept: the owner's rule, KG4), each as the script draws it: the item's
     * name and CW number, the pack and their code (a pack of any supplier: another supplier's is shown as typed, with its refusal), the
     * figures as typed and the amount when they are figures. Two statements however many lines. $orderOf: a purchase order's lines, its supplier (0:
     * none chosen yet): each also says what CW put in its price box (`offer`, `put`: self::offer), read for all of them at once.
     *
     * @param list<array{si: ?int, sku: ?int, u: ?int, line: ?int, q: string, p: string}> $new
     * @return list<array{key: string, si: string, sku: string, u: string, line: string, q: string, p: string, name: string, code: string, item: ?int, pack: string, their: string, upp: int, amount: string, offer?: string, put?: string, f?: int, s?: int}>
     */
    public static function rows(Db $db, array $new, ?int $orderOf = null): array
    {
        $sis = array_values(array_unique(array_filter(array_column($new, 'si'))));
        $skus = array_values(array_unique(array_filter(array_column($new, 'sku'))));
        $bySi = [];
        foreach (array_chunk($sis, 1000) as $chunk) {
            foreach ($db->all('SELECT si.id, si.supplier_id, si.sku_id, si.supplier_code, si.purchase_unit, si.units_per_pack, s.code, s.name FROM supplier_item si JOIN sku s ON s.id = si.sku_id '
                . 'WHERE si.id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $bySi[(int) $r['id']] = $r;
            }
        }
        $bySku = [];
        foreach (array_chunk($skus, 1000) as $chunk) {
            foreach ($db->all('SELECT id, code, name FROM sku WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $bySku[(int) $r['id']] = $r;
            }
        }
        $items = [];
        foreach ($new as $l) {
            $items[] = $l['si'] !== null ? (isset($bySi[$l['si']]) ? (int) $bySi[$l['si']]['sku_id'] : null) : $l['sku'];
        }
        $stock = self::stock($db, $items); // KG34: one query for all the lines
        // Whose price an order's line was filled with: the supplier of its pack (picked before the supplier box changed, it is still the old one's),
        // else the order's.
        $whose = static fn (array $l): int => $l['si'] !== null ? (int) ($bySi[$l['si']]['supplier_id'] ?? 0) : (int) $orderOf;
        $known = [];
        $ever = [];
        $prices = new SupplierPrices($db);
        $of = [];
        foreach ($orderOf === null ? [] : $new as $j => $l) {
            if ($items[$j] !== null && $whose($l) > 0) {
                $of[$whose($l)][] = (int) $items[$j];
            }
        }
        foreach ($of as $supplier => $ids) {
            $known[$supplier] = $prices->candidates($supplier, $ids);
            $ever[$supplier] = $prices->everOffered($supplier, $ids);
        }
        $today = $prices->today();
        $out = [];
        foreach ($new as $j => $l) {
            $si = $l['si'] !== null ? ($bySi[$l['si']] ?? null) : null;
            $sku = $l['sku'] !== null ? ($bySku[$l['sku']] ?? null) : null;
            $upp = $si === null ? ($l['u'] ?? 1) : (int) $si['units_per_pack'];
            $out[] = ['key' => 'new:' . ($j + 1), 'si' => $l['si'] === null ? '' : (string) $l['si'], 'sku' => $l['sku'] === null ? '' : (string) $l['sku'],
                'u' => $l['u'] === null ? '' : (string) $l['u'], 'line' => $l['line'] === null ? '' : (string) $l['line'], 'q' => $l['q'],
                'p' => $l['p'], 'name' => (string) ($si['name'] ?? $sku['name'] ?? ''), 'code' => (string) ($si['code'] ?? $sku['code'] ?? ''),
                'item' => $si !== null ? (int) $si['sku_id'] : ($sku !== null ? (int) $sku['id'] : null),
                'pack' => $si === null ? PurchaseOrdersController::pack($upp > 1 ? 'case' : 'each', $upp) : PurchaseOrdersController::pack((string) $si['purchase_unit'], $upp),
                'their' => (string) ($si['supplier_code'] ?? ''), 'upp' => $upp, 'amount' => self::amount($l['q'], $l['p']),
                'stock' => $stock[(int) ($items[$j] ?? 0)] ?? null] + array_intersect_key($l, ['f' => 0, 's' => 0])
                + ($orderOf === null ? [] : self::offer($known[$whose($l)][(int) ($items[$j] ?? 0)] ?? [],
                    $ever[$whose($l)][(int) ($items[$j] ?? 0)] ?? [], $upp, $today, $l['p']));
        }
        return $out;
    }

    /**
     * What CW put in the price box of an order's new line, drawn again (docs/decisions.md SP8), as app.js says it of a line just added: `offer`, the
     * exact price of one unit in force (data-kg-offer; '' none), and `put`, the text CW's price has in the box (data-kg-offer-put). The page does
     * not send which it was: a price the supplier's records give or gave for that pack is CW's (as SP9), so `put` is what the box holds; any other, an
     * emptied box too, was the person's, so `put` is the price it stands in place of. No price in force now: one that was CW's once is still CW's
     * (`put` what the box holds), with nothing to work another pack out from.
     *
     * @param list<array<string, mixed>> $candidates SupplierPrices::candidates() of the line's supplier and product
     * @param list<array<string, mixed>> $ever SupplierPrices::everOffered() of them
     * @return array{offer: string, put: string}
     */
    private static function offer(array $candidates, array $ever, int $upp, string $today, string $typed): array
    {
        try {
            $ours = in_array(SupplierItems::packPrice($typed), SupplierPrices::offered($ever, $upp), true);
        } catch (CwException | \RangeException | \InvalidArgumentException) {
            $ours = false; // empty, or no figure
        }
        $now = SupplierPrices::inForce($candidates, $upp, $today);
        if ($now === null) {
            return ['offer' => '', 'put' => $ours ? $typed : ''];
        }
        return ['offer' => $now['unit'], 'put' => $ours ? $typed : PoMath::price($now['pack_price'])];
    }

    /**
     * The current stock of a document's items (the owner, 6 Nov 2026: "in purchase order and purchase invoice need to show current item
     * stock"; docs/decisions.md KG34): per item, on hand in the SELLABLE warehouses and the bond (CW-1279 BWS6: the stock ours to sell, each
     * warehouse once) and what is on its way to them (its "incoming"), by the one existing reader (Purchasing::stockOf: one query for all the
     * page's items, chunks of 1,000).
     *
     * @param list<int|null> $skuIds
     * @return array<int, array{on_hand: int, coming: int}>
     */
    public static function stock(Db $db, array $skuIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($skuIds, static fn (mixed $v): bool => $v !== null)))));
        if ($ids === []) {
            return [];
        }
        return array_map(static fn (array $s): array => ['on_hand' => (int) $s['on_hand'], 'coming' => (int) $s['incoming']], (new \CW\Purchasing($db))->stockOf($ids));
    }

    /** Whether a price box holds no price: empty, or £0 (docs/decisions.md SP7; app.js's noPrice reads it the same). */
    public static function noPrice(string $p): bool
    {
        return preg_match('/^0*\.?0*$/D', str_replace([',', '£', ' ', "\u{00A0}"], '', trim($p))) === 1;
    }

    /** packs x a pack's price, half-up to the penny (PoMath, as both services work a line out), in words; '' when either is not a figure. */
    public static function amount(string $q, string $p): string
    {
        $packs = self::packs($q);
        if ($packs === null || $packs > PoMath::MAX_PACKS || trim($p) === '') {
            return '';
        }
        try {
            return PoMath::money(PoMath::lineAmountE2($packs, PoMath::e4(SupplierItems::packPrice($p))));
        } catch (CwException | \RangeException | \InvalidArgumentException) {
            return '';
        }
    }

    /**
     * The row a refusal of a save is about: the row the page's own check named (detail `row`: 'line:N' a saved line by its number on the
     * page, 'new:J' the J-th new line), else by the place of its line in the list the page sent to the service ($keys: each line's row): a
     * service names the line it refuses by its place (detail `line`).
     *
     * @param list<string> $keys
     */
    public static function rowOf(CwException $e, array $keys): ?string
    {
        $row = $e->detail['row'] ?? null;
        if (is_string($row) && preg_match('/^(line|new):[1-9][0-9]{0,5}$/D', $row) === 1) {
            return $row;
        }
        $at = $e->detail['line'] ?? null;
        return is_int($at) && $at >= 1 && isset($keys[$at - 1]) ? $keys[$at - 1] : null;
    }

    /**
     * What a page draws of the grid besides its saved lines: the new lines typed (drawn again after a refusal, in the form's field too), the
     * lines the person removed (drawn hidden with their remove, $removed: the page's remove field of a saved line, `%d` its number), the row a
     * refusal is about and its words, the document's limit (the script adds no line past it). $orderOf: rows()'s, a purchase order's supplier.
     *
     * @param array<string, mixed> $typed the form as sent (none: the page as saved)
     * @return array{newRows: list<array<string, mixed>>, swapped: array<int, array<string, mixed>>, newJson: string, removed: array<int, true>, bad: ?string, badText: ?string, max: int}
     */
    public static function view(Db $db, array $typed, int $max, string $removed, ?string $bad = null, ?string $badText = null, ?int $orderOf = null): array
    {
        $new = self::read($typed[self::FIELD] ?? null, $max, false);
        $gone = self::removedLines($typed, $removed);
        // A saved line whose item was changed in place (a new line that replaces it, KG22) is drawn as that new line, in its place.
        $swapped = [];
        $rows = [];
        foreach (self::rows($db, $new, $orderOf) as $r) {
            if ($r['line'] !== '' && isset($gone[(int) $r['line']]) && !isset($swapped[(int) $r['line']])) {
                $swapped[(int) $r['line']] = $r;
            } else {
                $rows[] = $r;
            }
        }
        return ['newRows' => $rows, 'swapped' => $swapped, 'newJson' => self::json($new), 'removed' => $gone, 'bad' => $bad, 'badText' => $bad === null ? null : $badText,
            'max' => $max];
    }

    /**
     * The saved lines a form removed: its remove field of a saved line set ($pattern: the page's, `%d` the line's number).
     *
     * @param array<string, mixed> $post
     * @return array<int, true>
     */
    public static function removedLines(array $post, string $pattern): array
    {
        $gone = [];
        foreach ($post as $k => $v) {
            if ($v === '1' && is_string($k) && sscanf($k, $pattern, $n) === 1 && (int) $n > 0 && sprintf($pattern, (int) $n) === $k) {
                $gone[(int) $n] = true;
            }
        }
        return $gone;
    }

    /**
     * The order the lines are saved in (KG22): the saved lines kept ($kept: their rows, 'line:N', in order) and the new lines; a new line that
     * replaces a saved line removed in the same post (`line` N, its item changed in place) takes that line's place, the other new lines follow
     * at the end, as typed.
     *
     * @param list<string> $kept
     * @param list<array{si: ?int, sku: ?int, u: ?int, line: ?int, q: string, p: string}> $new
     * @param array<int, true> $removed
     * @return list<array{0: string, 1: int}> ['kept', index in $kept] or ['new', index in $new], in order
     */
    public static function order(array $kept, array $new, array $removed): array
    {
        $slots = [];
        foreach ($kept as $i => $key) {
            $slots[] = [(int) substr($key, 5) * 2, 0, ['kept', $i]];
        }
        foreach ($new as $j => $l) {
            $slots[] = [$l['line'] !== null && isset($removed[$l['line']]) ? $l['line'] * 2 : PHP_INT_MAX, $j + 1, ['new', $j]];
        }
        usort($slots, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_map(static fn (array $s): array => $s[2], $slots);
    }
}
