<?php

declare(strict_types=1);

namespace CW;

/**
 * The nightly invariant check (plan §14): the cached buckets must equal what the journals say.
 *
 *  1. held / allocated of every balance = SUM(units_per_item) of its reservation_unit rows in
 *     state held / allocated (linked units only; the sale-time snapshot's warehouse+sku).
 *  2. on_hand / allocated / held / incoming (pack J) of every balance = SUM(qty_delta) of its stock_ledger rows
 *     (bucket by bucket: every change is journalled, movements included).
 *  3. the newest ledger row of each (balance, bucket) has balance_after = the bucket.
 *  4. per unit, the net held / allocated ledger deltas match the unit's state (held -> u held,
 *     allocated -> u allocated, anything else -> 0), under the unit's snapshot warehouse+sku.
 *  5. unit states agree with their reservation (held units only under held reservations,
 *     allocated/shipped/returned units only under committed ones) and channel.
 *  6. every linked unit has a balance row.
 *  7. every on_hand ledger row has exactly one stock_value_seq row (I3), and every seq row points at
 *     an existing on_hand row of the same item.
 *  8. per item the value seqs are exactly 1..N, and its stock_value_clock row says N (no clock row,
 *     no seq rows: an item without on_hand rows may have a clock at 0 or none).
 *  9. within one balance (warehouse, item) the value seq grows with the ledger id: the balance lock
 *     serialises whole transactions on a balance. Across warehouses seq order is commit order and may
 *     differ from id order (I3); that is intended and not checked.
 * 10. the VERIFY moves of one unit in one operation (cancel with restockable = false, noted
 *     cancel_not_restockable; uncancel back from VERIFY, noted uncancel_from_verify, D46) are one
 *     transfer_out and one transfer_in of one item that net to zero, with VERIFY on the right side.
 * 11. per unit and item, those VERIFY rows never net below zero (an uncancel takes back from VERIFY
 *     only what a cancel parked there), and a unit whose newest such row is a move back has no open
 *     verify_recount under its key (the uncancel dismissed it and retired the key).
 * 12. CW-1180 (NR6): each write-off of a unit by a not-restockable cancel (write_off noted cancel_not_restockable) and each
 *     take-back of one by an uncancel (write_off noted uncancel_from_write_off) is ONE on_hand row of the unit's own item at its
 *     own warehouse (its sale-time snapshot), -u for the cancel and +u for the take-back, under the key of that same cancel /
 *     uncancel of the unit, which has exactly ONE allocated row, on the same item and warehouse, of -u / +u; a take-back carries no cost.
 * 13. per unit and item, those write-off rows, summed in ledger order, never run above 0: an uncancel takes back only what a cancel
 *     wrote off before it. (Below -u is possible and right: an uncancel after a count since the write-off takes nothing back, NR5, and a
 *     later cancel writes off again.)
 * D1-D7. the document base (0008): gapless numbers, reversal pairs, ledger rows naming posted documents by their
 *     number, review tasks on the right documents and never decided by their own people, line items, posted_hash
 *     (CW\Documents\DocumentInvariants, I17-I21).
 * S1-S5. suppliers and supplier items (0009): a pending supplier has exactly its one open activation task, an active one
 *     was approved by a second person, an approved import route has its approval, the last price mirrors the newest
 *     non-PO price, supplier items name existing items (CW\Suppliers\SupplierInvariants, I38-I47).
 * P1-P6. purchase orders (0010): every PO has its header and the state agrees with the document, an approved PO's content
 *     still matches its write-once po_posting anchor, the line formulas, line pairs, receipts vs state, totals
 *     (CW\PurchaseOrders\PurchaseInvariants, I48-I59).
 * C1-C4. the company details (0013): versions 1..n, a confirmation changes nothing, one audit row per version by the actor
 *     that saved it, saved and confirmed by people who held company.edit / company.confirm then, checks decided by nobody
 *     involved (CW\Company\CompanyInvariants, I91, I94).
 * IC1-IC3. the item cards (0016): history versions 1..n per card, each card equal to its latest history snapshot, a barcode with an
 *     open review unusable (CW\Catalogue\CatalogueInvariants, I101, I107).
 * G1-G8. goods receipts (0017): headers and invoice keys, line pairs, the write-once posting anchor, the stock booked per line and
 *     warehouse at the line's cost, incidents for every exception, selling modes equal to their log, PO receipts equal to what the
 *     posted receipts applied, reviews never decided by a bench checker (CW\Receiving\ReceivingInvariants, I142).
 *   - the per-site selling modes (0018, IM10): each row is its newest log row, the log's versions 1..n, every id names something
 *     (CW\SiteWriter\SiteWriterInvariants W1-W2, I163).
 *   - the stock records (0022, pack A1): a release's amount on the balance owed and its cancellation's, payment reversals that
 *     mirror their payment, transfers and releases that net to zero per item, every stock record's header of its kind
 *     (CW\StockOps\StockOpsInvariants O1-O6, SO14).
 *   - stock counting (0029, pack A2a): a final count sheet's record lines are its counted lines and booked what its lines say, the
 *     checks of its differences, the records that put one line back (CW\Counts\CountInvariants C1-C5, CT16).
 *   - pack B: every repack has its header and booked exactly its lines; every item made by hand has its record (CW\Items\ItemsInvariants B1-B3).
 *   - goods on their way (0041, pack J): incoming against the final invoices still on their way, arrival rows against their documents,
 *     invoices booked as received against their receipts (CW\Arrivals\ArrivalInvariants J1-J3, PJ13).
 *   - supplier invoices, credit notes and returns (0032, pack C): headers of their kind, the write-once posting anchor, invoice keys,
 *     every posted invoice's stored 3-way match equal to the match now, value events netting to zero with their reversal, a return's
 *     claim (CW\Invoices\InvoiceInvariants V1-V7, PC11).
 *   - the carriers' bills (0077): one state per line pointing at what CW holds, each live bill adding up to its net, one live bill per key,
 *     one shop per account, a replaced bill replaced once (CW\Profit\DeliveryInvariants DB1-DB6, DL20).
 *   - the expenses and regular costs (0079): each row with its whole history, the row what its latest version says, a new amount's line
 *     continuing one of its own shop (CW\Expenses\ExpenseInvariants EX-I1-EX-I3, EX18).
 *   - CW-1279 (0107, docs/decisions.md BW14): the bonded warehouse: each place's figure is its journal, the places add up to the bond's on hand,
 *     every ledger row of the bond is one journal row and its legs, posted lines unchanged, open counts freeze their place (CW\Bond\BondInvariants
 *     BI1-BI8).
 *   - CW-1145 (0089, docs/decisions.md HY12): an orders_only channel (Hayati Vapes) has none of a website's rows: no sale_order, no order
 *     snapshot (stored or queued), no selling-mode row, no site writer, no ERPNext relay, no delivery bill, no card-fee or PayPal row, no
 *     delivery party linked to it, no held unit or held reservation; every listing of it mapped with 1 unit per item, every unit linked
 *     (ordersOnly(), OO1-OO8).
 *
 * Returns human-readable violations; an empty list means consistent. Read-only.
 *
 * nightly() (bin/invariants.php, the Safety checks page) adds the configuration checks K1-K4 (Admin\ConfigInvariants, 0019, Y2, Y53):
 * the settings, reason codes, document rules, warehouses and places the screens change, each against its latest history version.
 * They are not part of check(): tests set a setting or a rule with the admin login for the length of one test.
 */
final class Invariants
{
    private const MAX_PER_CHECK = 50;

    /**
     * CW-1190: the units the per-unit ledger check (4.) reads at a time, per shop. Before, it read every unit ever sold and every unit's ledger
     * nets into memory at once (1,522 MB on 19 Dec 2026 with 1,057,446 units, growing with every order, doubling at each power of two); one
     * page of units and their nets stays a few MB. Tests set a small page so a check crosses page edges; never changed elsewhere.
     */
    public static int $unitPage = 20000;

    /** @return list<string> check() and the configuration checks K1-K4: what the nightly run reports. */
    public static function nightly(Db $db): array
    {
        return [...self::check($db), ...Admin\ConfigInvariants::check($db)];
    }

    /** @return list<string> */
    public static function check(Db $db): array
    {
        $v = [];

        foreach (['held', 'allocated'] as $bucket) {
            $rows = $db->all(
                "SELECT b.warehouse_id, b.sku_id, b.`{$bucket}` AS bal, COALESCE(u.s, 0) AS units FROM stock_balance b "
                . 'LEFT JOIN (SELECT warehouse_id, sku_id, SUM(units_per_item) AS s FROM reservation_unit '
                . '           WHERE state = ? AND sku_id IS NOT NULL GROUP BY warehouse_id, sku_id) u '
                . '  ON u.warehouse_id = b.warehouse_id AND u.sku_id = b.sku_id '
                . "WHERE b.`{$bucket}` <> COALESCE(u.s, 0) ORDER BY b.warehouse_id, b.sku_id LIMIT " . self::MAX_PER_CHECK,
                [$bucket],
            );
            foreach ($rows as $r) {
                $v[] = "balance {$r['warehouse_id']}:{$r['sku_id']} {$bucket}={$r['bal']} but its {$bucket} units sum to {$r['units']}";
            }
        }
        foreach ($db->all(
            'SELECT u.channel_id, u.unit_id, u.warehouse_id, u.sku_id FROM reservation_unit u '
            . 'LEFT JOIN stock_balance b ON b.warehouse_id = u.warehouse_id AND b.sku_id = u.sku_id '
            . 'WHERE u.sku_id IS NOT NULL AND b.sku_id IS NULL LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "unit {$r['channel_id']}:{$r['unit_id']} points at balance {$r['warehouse_id']}:{$r['sku_id']}, which does not exist";
        }

        foreach ($db->all(
            'SELECT b.warehouse_id, b.sku_id, b.on_hand, b.allocated, b.held, b.incoming, '
            . 'COALESCE(l.oh, 0) AS l_on_hand, COALESCE(l.al, 0) AS l_allocated, COALESCE(l.he, 0) AS l_held, COALESCE(l.inc, 0) AS l_incoming FROM stock_balance b '
            . "LEFT JOIN (SELECT warehouse_id, sku_id, SUM(IF(bucket = 'on_hand', qty_delta, 0)) AS oh, "
            . "                  SUM(IF(bucket = 'allocated', qty_delta, 0)) AS al, SUM(IF(bucket = 'held', qty_delta, 0)) AS he, "
            . "                  SUM(IF(bucket = 'incoming', qty_delta, 0)) AS inc "
            . '           FROM stock_ledger GROUP BY warehouse_id, sku_id) l ON l.warehouse_id = b.warehouse_id AND l.sku_id = b.sku_id '
            . 'WHERE b.on_hand <> COALESCE(l.oh, 0) OR b.allocated <> COALESCE(l.al, 0) OR b.held <> COALESCE(l.he, 0) OR b.incoming <> COALESCE(l.inc, 0) '
            . 'ORDER BY b.warehouse_id, b.sku_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            foreach (['on_hand', 'allocated', 'held', 'incoming'] as $b) {
                if ((int) $r[$b] !== (int) $r['l_' . $b]) {
                    $v[] = "balance {$r['warehouse_id']}:{$r['sku_id']} {$b}={$r[$b]} but its ledger sums to {$r['l_' . $b]}";
                }
            }
        }

        foreach ($db->all(
            'SELECT l.warehouse_id, l.sku_id, l.bucket, l.balance_after, '
            . "CASE l.bucket WHEN 'on_hand' THEN b.on_hand WHEN 'allocated' THEN b.allocated WHEN 'incoming' THEN b.incoming ELSE b.held END AS cur "
            . 'FROM stock_ledger l JOIN (SELECT MAX(id) AS id FROM stock_ledger GROUP BY warehouse_id, sku_id, bucket) m ON m.id = l.id '
            . 'JOIN stock_balance b ON b.warehouse_id = l.warehouse_id AND b.sku_id = l.sku_id '
            . "HAVING l.balance_after <> cur LIMIT " . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "balance {$r['warehouse_id']}:{$r['sku_id']} {$r['bucket']}={$r['cur']} but its last ledger row says {$r['balance_after']}";
        }

        // 4. per-unit ledger nets (CW-1190: a page of units at a time - unitNets)
        array_push($v, ...self::unitNets($db));

        foreach ($db->all(
            'SELECT u.channel_id, u.unit_id, u.state, r.status, r.channel_id AS r_channel FROM reservation_unit u '
            . 'JOIN reservation r ON r.id = u.reservation_id '
            . "WHERE (u.state = 'held' AND r.status <> 'held') "
            . "   OR (u.state IN ('allocated', 'shipped', 'returned') AND r.status <> 'committed') "
            . '   OR u.channel_id <> r.channel_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "unit {$r['channel_id']}:{$r['unit_id']} is {$r['state']} under a {$r['status']} reservation of channel {$r['r_channel']}";
        }
        foreach ($db->all(
            "SELECT id, channel_id, order_ref FROM reservation WHERE status = 'held' AND expires_at IS NULL LIMIT " . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "reservation {$r['channel_id']}:{$r['order_ref']} is held without expires_at";
        }

        array_push($v, ...self::verifyMoves($db));
        array_push($v, ...self::cancelWriteOffs($db));
        array_push($v, ...self::valueSequence($db));
        array_push($v, ...Documents\DocumentInvariants::check($db));
        array_push($v, ...Suppliers\SupplierInvariants::check($db));
        array_push($v, ...PurchaseOrders\PurchaseInvariants::check($db));
        array_push($v, ...Company\CompanyInvariants::check($db));
        array_push($v, ...Catalogue\CatalogueInvariants::check($db));
        array_push($v, ...Receiving\ReceivingInvariants::check($db));
        array_push($v, ...SiteWriter\SiteWriterInvariants::check($db));
        array_push($v, ...StockOps\StockOpsInvariants::check($db));
        array_push($v, ...Counts\CountInvariants::check($db));
        array_push($v, ...Items\ItemsInvariants::check($db)); // pack B: repacks and items made by hand (B1-B3)
        // --- Pack C (docs/decisions.md PC11): supplier invoices, credit notes and returns V1-V7.
        array_push($v, ...Invoices\InvoiceInvariants::check($db));
        // --- Pack J (docs/decisions.md PJ13): goods on their way (the incoming bucket against the invoices) J1-J3.
        array_push($v, ...Arrivals\ArrivalInvariants::check($db));
        // Pack H (0038): hand-overs, what each customer owes, the remembered prices (H1-H5, docs/decisions.md PH14).
        array_push($v, ...Handovers\HandoverInvariants::check($db));
        // 0077 (docs/decisions.md DL20): the carriers' bills: one state per line, pointing at what CW holds, each live bill adding up to its net
        // (DB1-DB6).
        array_push($v, ...Profit\DeliveryInvariants::check($db));
        // 0079 (docs/decisions.md EX18): the expenses and regular costs: each row with its whole history, the row what its latest version says.
        array_push($v, ...Expenses\ExpenseInvariants::check($db));
        // PayPal's fees (0080, docs/decisions.md PPF18): every decided row counted once in its own place or nowhere, on its own shop's order of
        // its number, kind and cost as its rules say, nothing due or running for long
        array_push($v, ...Profit\PaypalInvariants::check($db));
        // CW-1153 (docs/decisions.md VB6): a shop's own items: linked on no other shop, every sale line and bill marked as the periods say (O1-O6).
        array_push($v, ...Items\ItemOwnerInvariants::check($db));
        // Global Payments' card fees (0084, docs/decisions.md GPF14): each counted row of a paid card order on its day, the days holding exactly the
        // rows, each spread invoice to the penny, nothing waiting long, no card order without its fee (GP1-GP5).
        array_push($v, ...Profit\GpInvariants::check($db));
        // CW-1198 (0088, docs/decisions.md OV3, OV8): the business owner's job is held alone, and a person's shop shown first is a shop.
        array_push($v, ...self::ownerView($db));
        // CW-1145 (0089, docs/decisions.md HY12): an orders_only channel has none of a website's rows (OO1-OO8).
        array_push($v, ...self::ordersOnly($db));
        // CW-1279 (0107, docs/decisions.md BW14): the bonded warehouse's places, journal, legs, snapshots and freezes (BI1-BI8).
        array_push($v, ...Bond\BondInvariants::check($db));
        // CW-1198 (0088, docs/decisions.md OV17): once whole, the Dashboard's daily facts of every shop's last days are what its orders and parcels say.
        array_push($v, ...Profit\OwnerDayFacts::invariants($db, Reports\ReportRefresh::ukDay(Clock::db(Clock::now()))));
        // CW-1204 (0090, docs/decisions.md PC5): the last days' orders' points and coupons are what their entries and their orders say.
        array_push($v, ...Profit\SaleDiscounts::invariants($db, Reports\ReportRefresh::ukDay(Clock::db(Clock::now()))));
        return $v;
    }

    /**
     * HY12 (0089): per orders_only channel, each check one indexed or bounded read that returns at most MAX_PER_CHECK rows (production memory:
     * lesson 26). A schema before 0089 (no channel.kind) has no such channel; a table missing on an older schema is skipped.
     *   OO1 no sale_order; OO2 no order_snapshot / order_snapshot_queue; OO3 no item_channel_mode, site_writer off, no relay grants;
     *   OO4 no carrier_invoice; OO5 no gp_fee_order, no paypal_txn of it (main shop or where a cost counts); OO6 no delivery_party linked;
     *   OO7 every listing mapped, 1 unit per item, linked; OO8 every unit linked (sku_id set), none held, no held reservation.
     *   CW-1230 (MC17): a MONEY channel (its money switch on) instead has no sale_order placed before its money day (OO1) and no delivery party
     *   linked from before it or with no day (OO6); its snapshots are allowed (OO2).
     *
     * @return list<string>
     */
    private static function ordersOnly(Db $db): array
    {
        if (!ChannelKind::hasColumn($db)) {
            return [];
        }
        $channels = $db->all("SELECT id, code, site_writer, CAST(movement_types AS CHAR) AS relay FROM channel WHERE kind = 'orders_only' ORDER BY id");
        if ($channels === []) {
            return [];
        }
        $tables = array_flip(array_map('strval', $db->column('SELECT table_name FROM information_schema.TABLES WHERE table_schema = DATABASE() AND table_name IN '
            . "('sale_order', 'order_snapshot', 'order_snapshot_queue', 'item_channel_mode', 'carrier_invoice', 'gp_fee_order', 'paypal_txn', 'delivery_party')")));
        $checks = [
            'sale_order' => ['OO1', 'SELECT order_ref AS k FROM sale_order WHERE channel_id = ?', 'has a sale order'],
            'order_snapshot' => ['OO2', 'SELECT order_ref AS k FROM order_snapshot WHERE channel_id = ?', 'has an order snapshot'],
            'order_snapshot_queue' => ['OO2', 'SELECT order_ref AS k FROM order_snapshot_queue WHERE channel_id = ?', 'has a queued order snapshot'],
            'item_channel_mode' => ['OO3', 'SELECT sku_id AS k FROM item_channel_mode WHERE channel_id = ?', 'has a selling-mode row of item'],
            'carrier_invoice' => ['OO4', 'SELECT id AS k FROM carrier_invoice WHERE channel_id = ?', 'is billed by delivery bill'],
            'gp_fee_order' => ['OO5', 'SELECT order_ref AS k FROM gp_fee_order WHERE channel_id = ?', 'has a card fee of order'],
            'paypal_txn' => ['OO5', 'SELECT id AS k FROM paypal_txn WHERE channel_id = ? OR alloc_channel = ?', 'has PayPal row'],
            'delivery_party' => ['OO6', 'SELECT code AS k FROM delivery_party WHERE channel_id = ?', 'is the shop of delivery party'],
        ];
        $v = [];
        foreach ($channels as $c) {
            $id = (int) $c['id'];
            $code = (string) $c['code'];
            // CW-1230 (0094, docs/decisions.md MC17): a MONEY channel (its money switch on) has its orders, snapshots and Royal Mail party like a
            // website: OO1, OO2 and OO6 are checked the other way (no order placed before its money day; its party linked from that day at the
            // earliest, never with no day). OO3-OO5, OO7, OO8 stay: no writer, delivery bill, card-fee or PayPal row of it ever (its payment fee
            // is on its order's own row: MC12).
            $money = ChannelKind::moneyDay($db, $code);
            if ($money !== null) {
                if (isset($tables['sale_order'])) {
                    foreach ($db->column('SELECT order_ref FROM sale_order WHERE channel_id = ? AND (placed_at IS NULL OR placed_at < ?) ORDER BY order_ref LIMIT '
                        . self::MAX_PER_CHECK, [$id, ChannelKind::dayStartUtc($money)]) as $k) {
                        $v[] = "OO1: money channel {$code} has a sale order placed before its money day {$money}: {$k}";
                    }
                }
                if (isset($tables['delivery_party'])) {
                    foreach ($db->column('SELECT code FROM delivery_party WHERE channel_id = ? AND (channel_from IS NULL OR channel_from < ?) ORDER BY code LIMIT '
                        . self::MAX_PER_CHECK, [$id, $money]) as $k) {
                        $v[] = "OO6: money channel {$code} is the shop of delivery party {$k} from before its money day {$money}";
                    }
                }
            }
            foreach ($checks as $table => [$no, $sql, $says]) {
                if (!isset($tables[$table])) {
                    continue;
                }
                if ($money !== null && in_array($no, ['OO1', 'OO2', 'OO6'], true)) {
                    continue;
                }
                $params = substr_count($sql, '?') === 2 ? [$id, $id] : [$id];
                foreach ($db->column($sql . ' LIMIT ' . self::MAX_PER_CHECK, $params) as $k) {
                    $v[] = "{$no}: orders_only channel {$code} {$says} {$k}";
                }
            }
            $relay = json_decode((string) $c['relay'], true);
            if ((int) $c['site_writer'] === 1 || (is_array($relay) && $relay !== [])) {
                $v[] = "OO3: orders_only channel {$code} has the site writer on or an ERPNext relay grant";
            }
            foreach ($db->all("SELECT external_variant_id, sku_id, units_per_item, CAST(status AS CHAR) AS status FROM channel_listing WHERE channel_id = ? "
                . "AND (status <> 'mapped' OR units_per_item <> 1 OR sku_id IS NULL) ORDER BY id LIMIT " . self::MAX_PER_CHECK, [$id]) as $r) {
                $v[] = "OO7: orders_only channel {$code}: listing {$r['external_variant_id']} is {$r['status']}, {$r['units_per_item']} per item, item " . ($r['sku_id'] ?? 'none');
            }
            foreach ($db->all("SELECT unit_id, CAST(state AS CHAR) AS state FROM reservation_unit WHERE channel_id = ? AND (sku_id IS NULL OR state = 'held') "
                . 'ORDER BY unit_id LIMIT ' . self::MAX_PER_CHECK, [$id]) as $r) {
                $v[] = "OO8: orders_only channel {$code}: unit {$r['unit_id']} is {$r['state']}" . ($r['state'] === 'held' ? '' : ' with no item');
            }
            foreach ($db->column("SELECT order_ref FROM reservation WHERE channel_id = ? AND status = 'held' LIMIT " . self::MAX_PER_CHECK, [$id]) as $ref) {
                $v[] = "OO8: orders_only channel {$code}: reservation {$ref} is held";
            }
        }
        return $v;
    }

    /**
     * OV1: no person holds a limited job (Auth\Permissions::LIMITED) together with another live job (never written by CW: a restore or SQL; such
     * a set opens nothing). OV2: every staff_user.default_channel_id is one of the Profit pages' shops (the three). A schema before 0088 (no
     * column) checks OV1 only.
     *
     * @return list<string>
     */
    private static function ownerView(Db $db): array
    {
        $v = [];
        $limited = Auth\Permissions::LIMITED;
        $in = implode(', ', array_fill(0, count($limited), '?'));
        foreach ($db->all('SELECT r.staff_user_id, GROUP_CONCAT(CAST(r.role AS CHAR) ORDER BY r.role) AS roles FROM staff_role r WHERE r.revoked_at IS NULL '
            . "AND r.staff_user_id IN (SELECT staff_user_id FROM staff_role WHERE revoked_at IS NULL AND role IN ({$in})) "
            . 'GROUP BY r.staff_user_id HAVING COUNT(*) > 1 LIMIT ' . self::MAX_PER_CHECK, $limited) as $r) {
            $v[] = "staff {$r['staff_user_id']} holds a limited job with other jobs ({$r['roles']}): none of them opens anything until the set is put right";
        }
        $hasColumn = $db->value("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_user' AND COLUMN_NAME = 'default_channel_id'") !== null;
        if ($hasColumn) {
            $shops = array_map(static fn (array $s): int => (int) $s['id'], (new Expenses\ExpenseViews($db))->shops());
            foreach ($db->all('SELECT id, default_channel_id FROM staff_user WHERE default_channel_id IS NOT NULL ORDER BY id LIMIT 1000') as $r) {
                if (!in_array((int) $r['default_channel_id'], $shops, true)) {
                    $v[] = "staff {$r['id']}: the shop shown first ({$r['default_channel_id']}) is not one of the shops";
                }
            }
        }
        return $v;
    }

    /**
     * Invariants 10-11: the per-unit moves into and out of VERIFY of cancel (D37) and uncancel (D46).
     *
     * @return list<string>
     */
    private static function verifyMoves(Db $db): array
    {
        $v = [];
        $notes = "('cancel_not_restockable', 'uncancel_from_verify')";
        // 10. each operation's move of a unit is a balanced pair, VERIFY on the right side
        foreach ($db->all(
            'SELECT l.channel_id, l.unit_id, l.idem_key, l.note, SUM(l.qty_delta) AS net, '
            . "SUM(l.movement_type = 'transfer_out') AS outs, SUM(l.movement_type = 'transfer_in') AS ins, COUNT(DISTINCT l.sku_id) AS items, "
            . 'SUM(l.warehouse_id = v.id) AS at_verify, '
            . "SUM(l.warehouse_id = v.id AND l.movement_type = IF(l.note = 'cancel_not_restockable', 'transfer_in', 'transfer_out')) AS right_side "
            . "FROM stock_ledger l JOIN warehouse v ON v.code = 'VERIFY' "
            . "WHERE l.note IN {$notes} AND l.movement_type IN ('transfer_out', 'transfer_in') AND l.unit_id IS NOT NULL "
            . 'GROUP BY l.channel_id, l.unit_id, l.idem_key, l.note '
            . 'HAVING net <> 0 OR outs <> 1 OR ins <> 1 OR items <> 1 OR at_verify <> 1 OR right_side <> 1 '
            . 'ORDER BY l.channel_id, l.unit_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = sprintf('unit %s:%s: its %s move under key %s is not one balanced pair through VERIFY (net %d, %d out, %d in, %d items, %d at VERIFY)',
                $r['channel_id'], $r['unit_id'], $r['note'], $r['idem_key'] ?? 'NULL', $r['net'], $r['outs'], $r['ins'], $r['items'], $r['at_verify']);
        }
        // 11. never more taken back from VERIFY than parked there; a move back leaves no open recount
        foreach ($db->all(
            'SELECT l.channel_id, l.unit_id, l.sku_id, SUM(l.qty_delta) AS net FROM stock_ledger l '
            . "JOIN warehouse v ON v.id = l.warehouse_id AND v.code = 'VERIFY' "
            . "WHERE l.note IN {$notes} AND l.unit_id IS NOT NULL "
            . 'GROUP BY l.channel_id, l.unit_id, l.sku_id HAVING net < 0 ORDER BY l.channel_id, l.unit_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "unit {$r['channel_id']}:{$r['unit_id']}: its VERIFY moves of item {$r['sku_id']} net {$r['net']} (more taken back than parked)";
        }
        foreach ($db->all(
            'SELECT l.channel_id, l.unit_id, r.id AS review_id FROM stock_ledger l '
            . '  JOIN (SELECT MAX(l2.id) AS id FROM stock_ledger l2 '
            . "        JOIN warehouse v ON v.id = l2.warehouse_id AND v.code = 'VERIFY' "
            . "        WHERE l2.note IN {$notes} AND l2.unit_id IS NOT NULL GROUP BY l2.channel_id, l2.unit_id) m ON m.id = l.id "
            . "  JOIN count_review r ON r.dedupe_key = CONCAT('verify:', l.channel_id, ':', l.unit_id) AND r.status = 'open' "
            . "WHERE l.note = 'uncancel_from_verify' ORDER BY l.channel_id, l.unit_id LIMIT " . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "unit {$r['channel_id']}:{$r['unit_id']} was moved back from VERIFY but its recount {$r['review_id']} is still open under its key";
        }
        return $v;
    }

    /**
     * Invariants 12-13 (CW-1180, NR6): the write-offs of not-restockable cancels and their take-backs by uncancels. Read from the
     * channels' own ledger rows of type write_off (ix_stock_ledger_store_type: a staff write-off has no channel and is never read).
     *
     * @return list<string>
     */
    private static function cancelWriteOffs(Db $db): array
    {
        $v = [];
        $notes = "('" . Reservations::NOTE_NOT_RESTOCKABLE . "', '" . Reservations::NOTE_WRITE_OFF_BACK . "')";
        // 12. one row of the unit's own balance and size, with EXACTLY ONE allocated row of its own cancel / uncancel under the same key, on the
        // write-off's own item and warehouse with the expected signed units (the final review of f3a7ed0, M6: never a sum that matches across
        // warehouses); a take-back without a cost
        foreach ($db->all(
            'SELECT g.*, '
            . "(SELECT COUNT(*) FROM stock_ledger a WHERE a.channel_id = g.channel_id AND a.unit_id = g.unit_id AND a.idem_key <=> g.idem_key "
            . "  AND a.bucket = 'allocated' AND a.movement_type = IF(g.note = ?, 'cancel', 'uncancel')) AS all_moves, "
            . "(SELECT COUNT(*) FROM stock_ledger a WHERE a.channel_id = g.channel_id AND a.unit_id = g.unit_id AND a.idem_key <=> g.idem_key "
            . "  AND a.bucket = 'allocated' AND a.movement_type = IF(g.note = ?, 'cancel', 'uncancel') AND a.warehouse_id = g.wh AND a.sku_id = g.sku "
            . '  AND a.qty_delta = IF(g.note = ?, -g.upi, g.upi)) AS own_moves '
            . 'FROM (SELECT w.channel_id, w.unit_id, w.idem_key, w.note, COUNT(*) AS n, SUM(w.qty_delta) AS net, MIN(w.warehouse_id) AS wh, MIN(w.sku_id) AS sku, '
            . "  SUM(w.bucket <> 'on_hand' OR w.warehouse_id <> u.warehouse_id OR w.sku_id <> u.sku_id) AS elsewhere, "
            . '  SUM(w.unit_cost IS NOT NULL AND w.note = ?) AS costed_back, MAX(u.units_per_item) AS upi '
            . '  FROM channel c JOIN stock_ledger w FORCE INDEX (ix_stock_ledger_store_type) ON w.channel_id = c.id AND w.movement_type = \'write_off\' '
            . '  LEFT JOIN reservation_unit u ON u.channel_id = w.channel_id AND u.unit_id = w.unit_id '
            . "  WHERE w.note IN {$notes} GROUP BY w.channel_id, w.unit_id, w.idem_key, w.note) g "
            . 'HAVING n <> 1 OR upi IS NULL OR elsewhere <> 0 OR costed_back <> 0 OR net <> IF(note = ?, -upi, upi) OR own_moves <> 1 OR all_moves <> 1 '
            . 'ORDER BY channel_id, unit_id LIMIT ' . self::MAX_PER_CHECK,
            [Reservations::NOTE_NOT_RESTOCKABLE, Reservations::NOTE_NOT_RESTOCKABLE, Reservations::NOTE_NOT_RESTOCKABLE, Reservations::NOTE_WRITE_OFF_BACK,
                Reservations::NOTE_NOT_RESTOCKABLE],
        ) as $r) {
            $what = $r['note'] === Reservations::NOTE_NOT_RESTOCKABLE ? 'cancel' : 'uncancel';
            $v[] = sprintf('unit %s:%s: its %s write-off under key %s is not one on_hand row of its own item, warehouse and size with its own %s '
                . '(%d rows, net %d, %d elsewhere, %d take-backs with a cost, its %s %d/%d, u %s)',
                $r['channel_id'], $r['unit_id'], $r['note'], $r['idem_key'] ?? 'NULL', $what, $r['n'], $r['net'], $r['elsewhere'], $r['costed_back'], $what,
                $r['own_moves'], $r['all_moves'], $r['upi'] ?? 'none');
        }
        // 13. an uncancel takes back only what a cancel wrote off BEFORE it: the running balance in ledger order per unit and item never goes
        // above 0 (the final review of f3a7ed0, M7: a take-back before its write-off nets to zero, yet put a unit on sale it never had)
        foreach ($db->all(
            'SELECT channel_id, unit_id, sku_id, MIN(id) AS first_id, SUBSTRING_INDEX(GROUP_CONCAT(run ORDER BY id), \',\', 1) AS first_run FROM ('
            . '  SELECT w.channel_id, w.unit_id, w.sku_id, w.id, SUM(w.qty_delta) OVER (PARTITION BY w.channel_id, w.unit_id, w.sku_id ORDER BY w.id) AS run '
            . '  FROM channel c JOIN stock_ledger w FORCE INDEX (ix_stock_ledger_store_type) ON w.channel_id = c.id AND w.movement_type = \'write_off\' '
            . "  WHERE w.note IN {$notes}) t WHERE run > 0 "
            . 'GROUP BY channel_id, unit_id, sku_id ORDER BY channel_id, unit_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "unit {$r['channel_id']}:{$r['unit_id']}: its write-offs of item {$r['sku_id']} run above 0 (+{$r['first_run']} at ledger row {$r['first_id']}: "
                . 'taken back before it was written off)';
        }
        return $v;
    }

    /**
     * Invariants 7-9: the per-item value sequence (I3) that IM8 values each item's on_hand changes by.
     *
     * @return list<string>
     */
    private static function valueSequence(Db $db): array
    {
        $v = [];
        // 7. one seq row per on_hand row (uq_stock_value_seq_ledger makes "at most one"), pointing back at it
        foreach ($db->all(
            'SELECT l.id, l.warehouse_id, l.sku_id, l.movement_type FROM stock_ledger l '
            . 'LEFT JOIN stock_value_seq s ON s.stock_ledger_id = l.id '
            . "WHERE l.bucket = 'on_hand' AND s.stock_ledger_id IS NULL ORDER BY l.id LIMIT " . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "ledger row {$r['id']} ({$r['movement_type']}, on_hand of {$r['warehouse_id']}:{$r['sku_id']}) has no value seq";
        }
        foreach ($db->all(
            'SELECT s.sku_id, s.seq, s.stock_ledger_id, l.id AS l_id, l.bucket, l.sku_id AS l_sku FROM stock_value_seq s '
            . 'LEFT JOIN stock_ledger l ON l.id = s.stock_ledger_id '
            . "WHERE l.id IS NULL OR l.bucket <> 'on_hand' OR l.sku_id <> s.sku_id ORDER BY s.sku_id, s.seq LIMIT " . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "value seq {$r['sku_id']}#{$r['seq']} points at ledger row {$r['stock_ledger_id']}, "
                . ($r['l_id'] === null ? 'which does not exist' : "which is in bucket {$r['bucket']} of item {$r['l_sku']}");
        }

        // 8. seqs 1..N per item, and the clock agrees
        foreach ($db->all(
            'SELECT sku_id, MIN(seq) AS lo, MAX(seq) AS hi, COUNT(*) AS n FROM stock_value_seq GROUP BY sku_id '
            . 'HAVING MIN(seq) <> 1 OR MAX(seq) <> COUNT(*) ORDER BY sku_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "item {$r['sku_id']}: value seqs {$r['lo']}..{$r['hi']} in {$r['n']} rows (expected 1..{$r['n']}, no gap)";
        }
        foreach ($db->all(
            'SELECT c.sku_id, c.last_seq, COALESCE(m.hi, 0) AS hi FROM stock_value_clock c '
            . 'LEFT JOIN (SELECT sku_id, MAX(seq) AS hi FROM stock_value_seq GROUP BY sku_id) m ON m.sku_id = c.sku_id '
            . 'WHERE c.last_seq <> COALESCE(m.hi, 0) ORDER BY c.sku_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "item {$r['sku_id']}: value clock at {$r['last_seq']} but its highest value seq is {$r['hi']}";
        }
        foreach ($db->all(
            'SELECT s.sku_id, COUNT(*) AS n FROM stock_value_seq s LEFT JOIN stock_value_clock c ON c.sku_id = s.sku_id '
            . 'WHERE c.sku_id IS NULL GROUP BY s.sku_id ORDER BY s.sku_id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "item {$r['sku_id']} has {$r['n']} value seqs but no value clock";
        }

        // 9. within one balance, seq order = ledger id order
        foreach ($db->all(
            'SELECT warehouse_id, sku_id, id, seq, prev FROM ('
            . '  SELECT l.warehouse_id, l.sku_id, l.id, s.seq, LAG(s.seq) OVER (PARTITION BY l.warehouse_id, l.sku_id ORDER BY l.id) AS prev '
            . "  FROM stock_ledger l JOIN stock_value_seq s ON s.stock_ledger_id = l.id WHERE l.bucket = 'on_hand') t "
            . 'WHERE seq <= prev ORDER BY warehouse_id, sku_id, id LIMIT ' . self::MAX_PER_CHECK,
        ) as $r) {
            $v[] = "balance {$r['warehouse_id']}:{$r['sku_id']}: ledger row {$r['id']} has value seq {$r['seq']}, not after the previous row's {$r['prev']}";
        }
        return $v;
    }

    /**
     * 4. per-unit ledger nets: every unit's held / allocated ledger rows net to what its state says at its own warehouse and item (0 anywhere
     * else), and a held or allocated unit has ledger rows there. CW-1190: one shop at a time, a page of $unitPage units at a time in the
     * primary key's order (reservation_unit (channel_id, unit_id)), with the ledger nets of exactly that range (ix_stock_ledger_unit
     * (channel_id, unit_id)): unit_id above the page before's last one and at most this page's last one - the shop's last page has no upper
     * end, so a ledger unit after the last unit is read too. The same comparisons, both sides compared under the column's own collation, so a
     * unit and its ledger rows always fall in the same page; units without an item (sku_id NULL) mark the pages but are not checked (as
     * before: their ledger rows count as "no unit"). Runs inside the caller's snapshot (CW\Ops\Snapshot), so the pages are one consistent view.
     * At most MAX_PER_CHECK findings in all.
     *
     * @return list<string>
     */
    private static function unitNets(Db $db): array
    {
        $v = [];
        $n = 0;
        $page = max(1, self::$unitPage);
        $channels = array_values(array_unique(array_map('intval', [
            ...$db->column('SELECT DISTINCT channel_id FROM reservation_unit'),
            ...$db->column('SELECT DISTINCT channel_id FROM stock_ledger WHERE channel_id IS NOT NULL'),
        ])));
        sort($channels);
        foreach ($channels as $ch) {
            $after = null;
            do {
                $units = $db->all(
                    'SELECT unit_id, warehouse_id, sku_id, units_per_item, state FROM reservation_unit WHERE channel_id = ?'
                    . ($after === null ? '' : ' AND unit_id > ?') . ' ORDER BY unit_id LIMIT ' . $page,
                    $after === null ? [$ch] : [$ch, $after],
                );
                $last = count($units) === $page ? (string) $units[$page - 1]['unit_id'] : null; // null: the shop's last page, no upper end
                $params = [$ch];
                $range = '';
                if ($after !== null) {
                    $range .= ' AND unit_id > ?';
                    $params[] = $after;
                }
                if ($last !== null) {
                    $range .= ' AND unit_id <= ?';
                    $params[] = $last;
                }
                $groups = [];
                foreach ($db->all(
                    "SELECT unit_id, warehouse_id, sku_id, SUM(IF(bucket = 'held', qty_delta, 0)) AS held_net, "
                    . "SUM(IF(bucket = 'allocated', qty_delta, 0)) AS alloc_net FROM stock_ledger "
                    . "WHERE channel_id = ? AND unit_id IS NOT NULL{$range} AND bucket IN ('held', 'allocated') "
                    . 'GROUP BY unit_id, warehouse_id, sku_id',
                    $params,
                ) as $g) {
                    $groups["\0" . $g['unit_id']][] = $g;
                }
                $byKey = [];
                foreach ($units as $u) {
                    if ($u['sku_id'] !== null) {
                        $byKey["\0" . $u['unit_id']] = $u;
                    }
                }
                unset($units);
                foreach ($byKey + array_fill_keys(array_keys($groups), null) as $key => $u) {
                    if ($n >= self::MAX_PER_CHECK) {
                        break;
                    }
                    $u ??= $byKey[$key] ?? null;
                    $name = $ch . ':' . substr((string) $key, 1);
                    $seenOwn = false;
                    foreach ($groups[$key] ?? [] as $g) {
                        $own = $u !== null && (int) $g['warehouse_id'] === (int) $u['warehouse_id'] && (int) $g['sku_id'] === (int) $u['sku_id'];
                        $seenOwn = $seenOwn || $own;
                        [$eh, $ea] = $own ? self::expected((string) $u['state'], (int) $u['units_per_item']) : [0, 0];
                        if ((int) $g['held_net'] !== $eh || (int) $g['alloc_net'] !== $ea) {
                            $v[] = sprintf('unit %s: ledger nets held=%d allocated=%d at %d:%d, expected %d/%d (state %s)',
                                $name, $g['held_net'], $g['alloc_net'], $g['warehouse_id'], $g['sku_id'], $eh, $ea, $u['state'] ?? 'no unit');
                            $n++;
                        }
                    }
                    if ($u !== null && !$seenOwn && in_array($u['state'], ['held', 'allocated'], true)) {
                        $v[] = sprintf('unit %s is %s but has no ledger rows', $name, $u['state']);
                        $n++;
                    }
                }
                $after = $last;
            } while ($last !== null && $n < self::MAX_PER_CHECK);
            if ($n >= self::MAX_PER_CHECK) {
                break;
            }
        }
        return $v;
    }

    /** @return array{0: int, 1: int} expected [held, allocated] of one unit's own ledger rows */
    private static function expected(string $state, int $u): array
    {
        return match ($state) {
            'held' => [$u, 0],
            'allocated' => [0, $u],
            default => [0, 0],
        };
    }
}
