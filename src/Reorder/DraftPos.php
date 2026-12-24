<?php

declare(strict_types=1);

namespace CW\Reorder;

use CW\Audit;
use CW\Caller;
use CW\Catalogue\ItemRules;
use CW\CwException;
use CW\Db;
use CW\PurchaseOrders\PoMath;
use CW\PurchaseOrders\PurchaseOrders;
use CW\Settings;

/**
 * "Create draft PO" from the reorder list (spec §7.4; docs/decisions.md I67): the picked items, grouped by their PREFERRED
 * supplier, become one draft PO per supplier (source 'reorder'), each line the preferred supplier item with the packs the
 * buyer kept or typed and the list's suggestion in `suggested_units`; the price is the supplier's price in force (CW-1301, SP3) and the
 * VAT code the supplier's (PurchaseOrders::saveDraft defaults). Items without a preferred supplier, with an inactive
 * supplier, merged or blocked by their item card (IM3, I103) are skipped and listed. Everything runs in ONE transaction (the caller's FormOnce transaction: the
 * same form sent twice replays the same drafts). A draft whose net is below the supplier's minimum order is warned about.
 *
 * Pack G (docs/decisions.md PG8; the owner's rule "skip anything doubtful, finish the rest, show the skipped ones with the reason"):
 * also skipped and listed: an item never suggested (discontinued on its item card, marked "do not reorder"; amends I105: a buyer who
 * means it adds it to an order in the order editor), a shop's own product (it buys that itself: CW-1301, SP4), a main supplier not approved yet
 * (draft, waiting for its OK), and, while reorder.draft_skip_no_price is on, a product with no price. Since 0109 that setting is off (the owner,
 * 23 Dec 2026): the product goes on the draft at 0, its price is typed on the order, and each draft says how many of its lines wait for one
 * (`no_price`). A line already on a draft is not skipped: the list does not
 * tick it, so a tick is the buyer's own (I79). After the drafts the lines of the picked items are worked out again (ReorderRefresh),
 * so the list shows them on their drafts at once. A draft's lines stand in the list's order (CW-1303, RF1), not by code.
 *
 * What a line cannot be ordered for is one rule, refusal(): the list shuts the tick box of such a line and says why, and it is asked again here (RF6). And
 * a line somebody hid after the page was drawn ("Supplier has none", RF5; `why` later) is left out and listed, unless the page had shown it as hidden.
 *
 * "Buy for N days" (docs/decisions.md BF6): the list shown for N sends N with the form; each line's suggestion stored with the draft
 * (`suggested_units`) is then the suggestion for N, the quantity the buyer saw. N must be within ReorderSettings::buyFor() (422 bad_buy_for).
 */
final class DraftPos
{
    public const MAX_PICKS = 2000;
    /** The most units a suggestion may be (po_line.suggested_units, as PurchaseOrders takes it). */
    public const MAX_SUGGESTED = 2_000_000_000;
    /** How many products on an order have no price yet (SP4): asked by the order's id. */
    public const NO_PRICE = "SELECT COUNT(*) FROM po_line WHERE document_id = ? AND kind = 'item' AND pack_price = 0";

    public function __construct(private readonly Db $db, private readonly PurchaseOrders $pos, private readonly ReorderList $list,
        private readonly ?ReorderRefresh $refresh = null, private readonly ?Settings $settings = null)
    {
    }

    /**
     * Why a line cannot go on a draft order at all, whatever its amount; null: it can. One rule for the list's tick boxes and for create().
     *
     * @param array<string, mixed> $l a ReorderList::lines() line
     * @return 'merged'|'own_item'|'card_blocked'|'never'|'no_supplier'|'supplier_inactive'|'supplier_waiting'|'no_price'|null
     */
    public static function refusal(array $l, bool $skipNoPrice): ?string
    {
        $has = static fn (string $flag): bool => in_array($flag, (array) $l['flags'], true);
        return match (true) {
            $has('merged') => 'merged',
            $has('own_item') => 'own_item', // a shop's own now, whatever the list showed (SP4)
            $has('card_blocked') => 'card_blocked', // a confirmed item card that breaks a TRPR or the single-use rule (IM3, I103)
            // Pack G (PG8): an item the list never suggests is doubtful when ticked; the order editor takes it on purpose.
            $has('discontinued') || $has('do_not_reorder') => 'never',
            $l['supplier_item_id'] === null => 'no_supplier',
            $l['supplier_status'] === 'inactive' => 'supplier_inactive',
            $l['supplier_status'] !== 'active' => 'supplier_waiting',
            $skipNoPrice && $l['pack_price'] === null => 'no_price',
            default => null,
        };
    }

    /** Why a line is not ordered as the list showed it: $supplier (null: none) and its pack are its main supply now. */
    private static function changedReason(?string $supplier, int $upp): string
    {
        return 'its main supply changed after the list was shown (now ' . ($supplier === null ? 'none' : "{$supplier}, packs of {$upp}") . '): look at the list again';
    }

    /**
     * Pack PO (docs/decisions.md PO11, review finding 4): a pick may carry what the list SHOWED, `supplier_item_id` (null: no main
     * supplier) and `units_per_pack`; the screen always sends them. When the item's main supply is no longer that supplier item in
     * that pack (another supplier, another pack, none), the line is skipped (`why` changed) and listed, never ordered in what the
     * buyer did not see. A pick without them (the API, older callers) takes the main supply as it is now. A pack changed, or a supplier item switched off, after that check, while the drafts
     * are being made: 409 supply_changed, nothing made at all (the pack checked goes with the line to the save: PurchaseOrders `pack_shown`).
     *
     * @param list<array{sku_id: int, packs: int, supplier_item_id?: ?int, units_per_pack?: int, suggested_units?: int}> $picks suggested_units: what the list
     *   suggested when it was drawn, kept with the line (po_line); without it, what is worked out now
     * @param string $stock the list's stock source (cw | site) for what is worked out now
     * @param int|null $buyFor the days the list was bought for (BF6), or null: each supplier's order cycle
     * @param list<int>|null $hidden the products the list showed as hidden ("Supplier has none", RF5): those may be ordered all the same; null: a caller
     *   that shows no list (nothing is left out for it)
     * @return array{drafts: list<array{document_id: int, supplier_id: int, supplier: string, lines: int, units: int, net: string, below_minimum: bool,
     *   no_price: int}>,
     *   skipped: list<array{sku_id: int, code: string, reason: string, why?: string}>, warnings: list<string>}
     */
    public function create(Caller $caller, array $picks, string $stock = 'cw', ?string $formKey = null, ?int $buyFor = null, ?array $hidden = null): array
    {
        if (count($picks) > self::MAX_PICKS) {
            throw new CwException('too_many_lines', 'at most ' . self::MAX_PICKS . ' items at once', 422);
        }
        if ($buyFor !== null) {
            $range = ReorderSettings::buyFor($this->settings ?? new Settings($this->db));
            if ($buyFor < $range['min'] || $buyFor > $range['max']) {
                throw new CwException('bad_buy_for', "buy for a number of days from {$range['min']} to {$range['max']}", 422);
            }
        }
        $want = [];
        $shown = [];
        $suggested = [];
        foreach ($picks as $p) {
            if (!is_array($p) || !is_int($p['sku_id'] ?? null) || !is_int($p['packs'] ?? null) || $p['sku_id'] < 1 || $p['packs'] < 0 || $p['packs'] > PoMath::MAX_PACKS) {
                throw new CwException('bad_pick', 'each picked item has an item and a number of packs from 0 to ' . number_format(PoMath::MAX_PACKS), 400);
            }
            if (isset($want[$p['sku_id']])) {
                throw new CwException('bad_pick', 'an item is picked twice', 400);
            }
            if (array_key_exists('supplier_item_id', $p) || array_key_exists('units_per_pack', $p)) {
                $si = $p['supplier_item_id'] ?? null;
                $upp = $p['units_per_pack'] ?? null;
                if (($si !== null && (!is_int($si) || $si < 1)) || ($upp !== null && (!is_int($upp) || $upp < 1))) {
                    throw new CwException('bad_pick', 'what the list showed is a supplier item and a pack size', 400);
                }
                $shown[$p['sku_id']] = ['supplier_item_id' => $si, 'units_per_pack' => $upp];
            }
            if (array_key_exists('suggested_units', $p)) {
                if (!is_int($p['suggested_units']) || $p['suggested_units'] < 0 || $p['suggested_units'] > self::MAX_SUGGESTED) {
                    throw new CwException('bad_pick', 'what the list suggested is a number of units', 400);
                }
                $suggested[$p['sku_id']] = $p['suggested_units'];
            }
            if ($p['packs'] > 0) {
                $want[$p['sku_id']] = $p['packs'];
            }
        }
        if ($want === []) {
            throw new CwException('nothing_picked', 'tick at least one line with more than 0 packs', 422);
        }
        $skipNoPrice = ReorderSettings::engine($this->settings ?? new Settings($this->db))['skip_no_price'];
        return $this->db->transaction(function (Db $db) use ($caller, $want, $shown, $suggested, $stock, $formKey, $skipNoPrice, $buyFor, $hidden): array {
            // The products' rows held to the end, in id order, BEFORE it is read whose they are (SP4): a product being given to a shop (ItemOwners::add
            // holds its row FOR UPDATE) is waited for and then left out with its reason; one given after waits for these drafts. Read committed: the
            // list below reads after the locks. The order of locks: the form's key, the products, then the suppliers, the orders and the list's lines
            // (nothing that holds one of those asks for a product's row FOR UPDATE).
            $ids = array_keys($want);
            sort($ids);
            foreach (array_chunk($ids, 500) as $chunk) {
                $db->all('SELECT id FROM sku WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') ORDER BY id FOR SHARE', $chunk);
            }
            $f = ['buy_for' => $buyFor] + ReorderList::filters(['show' => 'all', 'stock' => $stock]);
            $lines = [];
            foreach ($this->list->lines($f, array_keys($want)) as $l) {
                $lines[(int) $l['sku_id']] = $l;
            }
            $at = array_flip(array_keys($lines)); // the list's order (ReorderMath::compare)
            $later = $hidden === null ? [] : array_diff_key((new ReorderLater($db))->now(array_keys($want)), array_flip($hidden));
            $skipped = [];
            $bySupplier = [];
            foreach ($want as $sku => $packs) {
                $l = $lines[$sku] ?? null;
                $code = $l['code'] ?? (string) ($db->value('SELECT code FROM sku WHERE id = ?', [$sku]) ?? "#{$sku}");
                // Pack PO (PO11): the line as the buyer saw it, or nothing.
                $seen = $shown[$sku] ?? null;
                if ($l !== null && $seen !== null && ($seen['supplier_item_id'] !== ($l['supplier_item_id'] === null ? null : (int) $l['supplier_item_id'])
                    || ($seen['units_per_pack'] !== null && $l['supplier_item_id'] !== null && $seen['units_per_pack'] !== (int) $l['upp']))) {
                    $skipped[] = ['sku_id' => $sku, 'code' => $code, 'why' => 'changed',
                        'reason' => self::changedReason($l['supplier_item_id'] === null ? null : (string) ($l['supplier'] ?? '?'), (int) $l['upp'])];
                    continue;
                }
                $reason = match ($l === null ? 'gone' : self::refusal($l, $skipNoPrice)) {
                    'gone' => 'not on the reorder list',
                    'merged' => (string) $l['never'] . ': order that item instead',
                    'own_item' => (string) $l['never'],
                    'card_blocked' => 'blocked by its item card: ' . ItemRules::labels($l['card_blocked'])
                        . ': it cannot be ordered (correct the item card and confirm it again if it is wrong)',
                    'never' => 'never suggested (' . (string) $l['never'] . '): add it to an order in the order editor if you mean it',
                    'no_supplier' => 'no preferred supplier: mark one of its supplier items as preferred',
                    'supplier_inactive' => "its preferred supplier {$l['supplier']} is inactive",
                    'supplier_waiting' => "its preferred supplier {$l['supplier']} is not approved yet",
                    'no_price' => "no price yet for its supplier item at {$l['supplier']}: record the price first",
                    null => null,
                };
                if ($reason === null && ($later[$sku]['hides'] ?? false)) {
                    $skipped[] = ['sku_id' => $sku, 'code' => $code, 'why' => 'later',
                        'reason' => 'hidden until ' . Explain::date($later[$sku]['until']) . " by {$later[$sku]['by']}: {$later[$sku]['supplier']} has none"];
                    continue;
                }
                if ($reason !== null) {
                    $skipped[] = ['sku_id' => $sku, 'code' => $code, 'reason' => $reason];
                    continue;
                }
                $bySupplier[(int) $l['supplier_id']][] = ['at' => $at[$sku], 'of' => $l, 'line' => ['supplier_item_id' => (int) $l['supplier_item_id'], 'packs' => $packs,
                    'pack_shown' => (int) $l['upp'], 'suggested_units' => $suggested[$sku] ?? (int) $l['units']]];
            }
            ksort($bySupplier);
            $drafts = [];
            $warnings = [];
            foreach ($bySupplier as $supplierId => $items) {
                usort($items, static fn (array $a, array $b): int => $a['at'] <=> $b['at']); // CW-1303 (RF1): the fastest seller first, as the list the buyer saw
                $d = $this->pos->createDraft($caller, $supplierId, [], 'reorder');
                try {
                    $d = $this->pos->saveDraft($caller, $d->id, $d->version, [], array_map(static fn (array $i): array => $i['line'], $items));
                } catch (CwException $e) {
                    // Another pack by now, or a supplier item switched off or no longer this supplier's (the save names it as a field of its line).
                    $upp = $e->errorCode === 'pack_changed' ? (int) $e->detail['units_per_pack'] : null;
                    $l = $upp !== null || ($e->errorCode === 'bad_line' && ($e->detail['field'] ?? null) === 'supplier_item_id') ? $items[(int) ($e->detail['line'] ?? 0) - 1]['of'] ?? null : null;
                    throw $l === null ? $e : new CwException('supply_changed', "{$l['code']}: " . ($upp === null ? 'its main supply changed after the list was shown: look at the list again'
                        : self::changedReason((string) ($l['supplier'] ?? '?'), $upp)), 409, ['sku_id' => (int) $l['sku_id']]);
                }
                $s = (array) $db->one('SELECT s.code, s.min_order_value, po.net_total FROM purchase_order po JOIN supplier s ON s.id = po.supplier_id WHERE po.document_id = ?',
                    [$d->id]);
                $below = $s['min_order_value'] !== null && PoMath::e2((string) $s['net_total']) < PoMath::e2((string) $s['min_order_value']);
                if ($below) {
                    $warnings[] = "The draft for {$s['code']} is " . PoMath::money(PoMath::e2((string) $s['net_total'])) . ' net, below its minimum order of '
                        . PoMath::money(PoMath::e2((string) $s['min_order_value'])) . '.';
                }
                $drafts[] = ['document_id' => $d->id, 'supplier_id' => $supplierId, 'supplier' => (string) $s['code'], 'lines' => count($items),
                    'units' => (int) $db->value('SELECT COALESCE(SUM(qty), 0) FROM document_line WHERE document_id = ?', [$d->id]), 'net' => (string) $s['net_total'],
                    'below_minimum' => $below, 'no_price' => (int) $db->value(self::NO_PRICE, [$d->id])];
            }
            Audit::write($db, $caller, 'reorder.draft_pos', 'document', $drafts === [] ? null : (string) $drafts[0]['document_id'], null,
                ['drafts' => array_column($drafts, 'document_id'), 'items' => count($want), 'skipped' => array_column($skipped, 'sku_id'), 'stock' => $stock]
                + ($buyFor === null ? [] : ['buy_for' => $buyFor]) + ($formKey === null ? [] : ['form_key' => $formKey]));
            if ($drafts !== [] && $this->refresh !== null) {
                $this->refresh->items(array_keys($want)); // in this transaction: the stored lines show the new drafts with the drafts
            }
            return ['drafts' => $drafts, 'skipped' => $skipped, 'warnings' => $warnings];
        });
    }
}
