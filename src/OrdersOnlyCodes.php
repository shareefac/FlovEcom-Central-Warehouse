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
        $out = [];
        $kept = [];
        foreach ($codes as $code) {
            $upper = strtoupper(trim($code));
            $row = preg_match(self::CODE, $upper) === 1 ? $db->one('SELECT id, code, merged_into_sku_id FROM sku WHERE code = ?' . $lock, [$upper]) : null;
            if ($row === null) {
                $out[$code] = ['sku_id' => null, 'sku_code' => null, 'alias_of' => null, 'reason' => 'unknown_item'];
                continue;
            }
            $asked = (string) $row['code'];
            for ($hops = 0; $row !== null && $row['merged_into_sku_id'] !== null && $hops < self::MAX_HOPS; $hops++) {
                $row = $db->one('SELECT id, code, merged_into_sku_id FROM sku WHERE id = ?' . $lock, [(int) $row['merged_into_sku_id']]);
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
