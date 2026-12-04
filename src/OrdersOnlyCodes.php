<?php

declare(strict_types=1);

namespace CW;

use CW\Items\ItemOwners;

/**
 * CW-1145 (0089; docs/decisions.md HY4): what a CW item code an orders_only shop's order line names IS, the one rule both the commit
 * (Reservations, under its locks: FOR SHARE) and the read-only check (bin/hayati_check.php, plain reads) use, so the dry run's answer is
 * the commit's:
 *   - `CW-` and 6 or more digits, compared upper case (sku.code), naming an item: that item, or when it was MERGED the item it was folded
 *     into (merged_into_sku_id, followed to the end; `alias_of` = the code asked);
 *   - no such item, a code in another form, a merge chain that does not end: `unknown_item` (never guessed);
 *   - the item (the kept one) is a shop's own item now (CW-1153, item_owner open): `own_item` (a shop's own item is linked on no other
 *     shop, ItemOwnerInvariants O1).
 * There is no "retired" state of an item in CW (sku has none; item_card.discontinued is a card flag, the item still exists and links).
 * CW-1224 (HS4): the orders_only item stock read (POST /v1/items/stock) uses the same rule through resolveMany(): the same rule() over rows read
 * in a fixed number of statements (the codes at once, then one statement per merge level), never one query per code; resolve() reads row by
 * row exactly as before (the commit's statements and lock order are unchanged).
 */
final class OrdersOnlyCodes
{
    public const CODE = '/^CW-[0-9]{6,}$/D';
    public const MAX_HOPS = 100;

    /**
     * @param list<string> $codes as the lines name them
     * @return array<string, array{sku_id: ?int, sku_code: ?string, alias_of: ?string, reason: ?string}> keyed by the code as given
     */
    public static function resolve(Db $db, array $codes, bool $forShare): array
    {
        $lock = $forShare ? ' FOR SHARE' : '';
        return self::rule(
            $db,
            $codes,
            static fn (string $upper): ?array => $db->one('SELECT id, code, merged_into_sku_id FROM sku WHERE code = ?' . $lock, [$upper]),
            static fn (int $id): ?array => $db->one('SELECT id, code, merged_into_sku_id FROM sku WHERE id = ?' . $lock, [$id]),
        );
    }

    /**
     * resolve()'s answers for many codes with plain reads (no lock) in a fixed number of statements: every code's item in ONE statement, then
     * each merge level's items in one statement (none when no code asked is merged; at most MAX_HOPS levels, as resolve() follows at most
     * MAX_HOPS), then the owners (ItemOwners::open, one statement). The same rule() decides; only how the rows are read differs.
     *
     * @param list<string> $codes
     * @return array<string, array{sku_id: ?int, sku_code: ?string, alias_of: ?string, reason: ?string}> keyed by the code as given
     */
    public static function resolveMany(Db $db, array $codes): array
    {
        $uppers = [];
        foreach ($codes as $code) {
            $upper = self::normal((string) $code);
            if ($upper !== null) {
                $uppers[$upper] = true;
            }
        }
        $byCode = [];
        $byId = [];
        $fresh = [];
        foreach (array_chunk(array_map('strval', array_keys($uppers)), 1000) as $chunk) {
            foreach ($db->all('SELECT id, code, merged_into_sku_id FROM sku WHERE code IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                $byCode[strtoupper((string) $r['code'])] = $r;
                $byId[(int) $r['id']] = $r;
                $fresh[] = $r;
            }
        }
        $asked = $byId; // ids read (found or not): never read twice
        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $want = [];
            foreach ($fresh as $r) {
                if ($r['merged_into_sku_id'] !== null && !isset($asked[(int) $r['merged_into_sku_id']])) {
                    $want[(int) $r['merged_into_sku_id']] = true;
                }
            }
            if ($want === []) {
                break;
            }
            $want = array_keys($want);
            $fresh = [];
            foreach (array_chunk($want, 1000) as $chunk) {
                foreach ($db->all('SELECT id, code, merged_into_sku_id FROM sku WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $r) {
                    $byId[(int) $r['id']] = $r;
                    $fresh[] = $r;
                }
            }
            foreach ($want as $id) {
                $asked[$id] = true;
            }
        }
        return self::rule(
            $db,
            $codes,
            static fn (string $upper): ?array => $byCode[$upper] ?? null,
            static fn (int $id): ?array => $byId[$id] ?? null,
        );
    }

    /** A code as the rule compares it: upper case, trimmed, in the CW-nnnnnn form; null for any other form. */
    public static function normal(string $code): ?string
    {
        $upper = strtoupper(trim($code));
        return preg_match(self::CODE, $upper) === 1 ? $upper : null;
    }

    /**
     * THE rule (class docblock), over rows read by $byCode (an upper-case code's item row) and $byId (an item id's row): each row
     * {id, code, merged_into_sku_id}, or null when there is none.
     *
     * @param list<string> $codes
     * @param \Closure(string): ?array<string, mixed> $byCode
     * @param \Closure(int): ?array<string, mixed> $byId
     * @return array<string, array{sku_id: ?int, sku_code: ?string, alias_of: ?string, reason: ?string}>
     */
    private static function rule(Db $db, array $codes, \Closure $byCode, \Closure $byId): array
    {
        $out = [];
        $kept = [];
        foreach ($codes as $code) {
            $upper = self::normal($code);
            $row = $upper === null ? null : $byCode($upper);
            if ($row === null) {
                $out[$code] = ['sku_id' => null, 'sku_code' => null, 'alias_of' => null, 'reason' => 'unknown_item'];
                continue;
            }
            $asked = (string) $row['code'];
            for ($hops = 0; $row !== null && $row['merged_into_sku_id'] !== null && $hops < self::MAX_HOPS; $hops++) {
                $row = $byId((int) $row['merged_into_sku_id']);
            }
            if ($row === null || $row['merged_into_sku_id'] !== null) {
                $out[$code] = ['sku_id' => null, 'sku_code' => null, 'alias_of' => null, 'reason' => 'unknown_item'];
                continue;
            }
            $out[$code] = ['sku_id' => (int) $row['id'], 'sku_code' => (string) $row['code'], 'alias_of' => (string) $row['code'] === $asked ? null : $asked,
                'reason' => null];
            $kept[(int) $row['id']] = true;
        }
        // a plain read of the open periods: the commit holds the items FOR SHARE first (ItemOwners::add locks the item FOR UPDATE)
        $own = $kept === [] ? [] : ItemOwners::open($db, array_keys($kept));
        foreach ($out as $code => $r) {
            if ($r['sku_id'] !== null && isset($own[$r['sku_id']])) {
                $out[$code] = ['sku_id' => null, 'sku_code' => null, 'alias_of' => null, 'reason' => 'own_item'];
            }
        }
        return $out;
    }
}
