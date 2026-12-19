<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * The nightly checks of PayPal's rows (0080; docs/decisions.md PPF18; called by CW\Invariants::check, so bin/invariants.php and every stock
 * test run them). Read-only; at most MAX_PER_CHECK findings per check. The day figures they feed are held to their rows by the rebuild check
 * (bin/rebuild_profit_days.php: ProfitDays::compute works fee_cost and fee_other out from scratch with PaypalFees::dayFigures).
 *
 *  PP1. a decided row (not due) counts its whole cost in exactly one place, or nowhere: counts with a cost not 0 = one place holding exactly
 *       it (an order, or the shop's "not on an order" line); a chargeback whose MONEY is held for a look (its order's refunds not on PayPal, its
 *       number of two orders: PaypalFees::HELD) = one place holding exactly its FEE, its money nowhere (H4, H5, round 4: both parts reconciled
 *       on their own); anything else = no place and 0 (every penny once, none twice); no refund offset on any row (PPF43: none is ever made;
 *       M4, round 4).
 *  PP2. a decided row counts only in its own shop (the shop of its invoice's form; with no shop's form, the account's main shop: never another
 *       shop's line, PPF21); on an order: one of that shop's orders that carries its number (never another number's), a sale's fee on the
 *       order's paid day (no day of its own), every other kind on its own UK day; on the shop's line: on its own day.
 *  PP3. kind and cost are what the event code and the amounts say (PaypalCodes): a stored row never disagrees with the rules it was read by.
 *  PP4. no row is due for more than STALE hours since it became due (due_since: a run that stopped half-way is finished by the next one).
 *  PP5. no run is still "running" STALE hours after it started (one that died: its rows stay due for the next one).
 *  PP6. no order queued for its PayPal chargebacks (paypal_order_due: a snapshot changed its refunds or payment) waits STALE hours (the
 *       next PayPal run takes the queue first: PPF59).
 *  PP7. a person's live choice (CW-1177, PPF82): its row is not counted and counts nowhere (no alloc), of the choice's account, and (once
 *       decided: not due) has the money it was closed on (PaypalFees::moneySig) and facts a person may close by the shared rule: they give the
 *       choice's own reason (PaypalFees::factsLook), money out, no fee, no doubt (PaypalFees::closable; round 1, R8); it is the only live choice
 *       of its row; so no row that needs a look has one. Both reads go by the unique key of the live choices (round 1, R9): never the void history.
 */
final class PaypalInvariants
{
    private const MAX_PER_CHECK = 50;
    /** PP7's walk over the live choices (round 1, R9: by their unique key, 5,000 a read), with only what it checks of each row. */
    public const PP7_LIVE = 'SELECT c.id AS choice_id, c.account AS choice_account, c.money_sig, c.look_reason_at, c.live_row, t.id, t.account, t.count_state, t.look_reason, '
        . 't.alloc_dest, t.alloc_pence, t.due, t.kind, t.status, t.pp_conflict, t.event_code, t.currency, t.amount_pence, t.fee_currency, t.fee_pence, t.ref_txn_id, t.ref_type '
        . 'FROM paypal_txn_choice c JOIN paypal_txn t ON t.id = c.txn_row WHERE c.live_row > ? ORDER BY c.live_row LIMIT 5000';
    /** A row with two live choices (none while the unique key stands: the check holds without it too). */
    public const PP7_TWICE = 'SELECT live_row AS txn_row, COUNT(*) AS n FROM paypal_txn_choice WHERE live_row IS NOT NULL GROUP BY live_row HAVING COUNT(*) > 1 '
        . 'ORDER BY live_row LIMIT ' . self::MAX_PER_CHECK;

    /** @return list<string> */
    public static function check(Db $db): array
    {
        $v = [];
        // decided rows only (a row due keeps its old place against its new facts until decided: PP4 times it; final review c4)
        // the part of a row that counts: its cost when it counts; its fee alone when it is a chargeback whose money is held; else nothing
        $part = "(CASE WHEN count_state = 'counts' THEN cost_pence WHEN count_state = 'look' AND kind = 'chargeback' AND look_reason IN ('"
            . implode("', '", PaypalFees::HELD) . "') THEN -fee_pence ELSE 0 END)";
        foreach ($db->all("SELECT id, count_state, cost_pence, alloc_dest, alloc_pence FROM paypal_txn WHERE due = 0 AND (NOT ("
            . "({$part} <> 0 AND alloc_dest IS NOT NULL AND alloc_pence = {$part}) OR ({$part} = 0 AND alloc_dest IS NULL AND alloc_pence = 0)) "
            . "OR refund_offset_pence <> 0) ORDER BY id LIMIT " . self::MAX_PER_CHECK) as $r) {
            $v[] = "PP1 PayPal row {$r['id']}: {$r['count_state']} costing {$r['cost_pence']}p, counted " . ($r['alloc_dest'] === null ? 'nowhere' : "on its {$r['alloc_dest']}")
                . " as {$r['alloc_pence']}p";
        }
        foreach ($db->all("SELECT t.id, t.kind, t.alloc_dest FROM paypal_txn t LEFT JOIN sale_order o ON o.channel_id = t.alloc_channel AND o.order_ref = t.alloc_order_ref "
            . "WHERE t.due = 0 AND ((t.alloc_dest IS NOT NULL AND (t.shop_channel IS NULL OR t.alloc_channel <> t.shop_channel OR (t.form_shop IS NULL AND t.shop_channel <> t.channel_id))) "
            . "OR (t.alloc_dest = 'order' AND (o.order_ref IS NULL OR o.order_no <> t.order_no OR t.order_no IS NULL OR t.alloc_order_ref <> t.match_order_ref "
            . "OR (t.kind = 'sale') <> (t.alloc_day IS NULL) OR (t.alloc_day IS NOT NULL AND t.alloc_day <> t.day))) "
            . "OR (t.alloc_dest = 'shop' AND t.alloc_day <> t.day)) ORDER BY t.id LIMIT " . self::MAX_PER_CHECK) as $r) {
            $v[] = "PP2 PayPal row {$r['id']} ({$r['kind']}): counted on {$r['alloc_dest']} it does not belong to, or on another day than its own";
        }
        // 5,000 rows a read (about 100,000 a year: the memory stays small at any size, checklist 26)
        $n = 0;
        for ($after = 0; $n < self::MAX_PER_CHECK; ) {
            $rows = $db->all('SELECT id, event_code, amount_pence, fee_pence, kind, cost_pence, count_state, look_reason, alloc_pence FROM paypal_txn '
                . 'WHERE id > ? ORDER BY id LIMIT 5000', [$after]);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $r) {
                $after = (int) $r['id'];
                $kind = PaypalCodes::kind((string) $r['event_code'], (int) $r['amount_pence']);
                $cost = PaypalCodes::cost($kind, (int) $r['amount_pence'], (int) $r['fee_pence']);
                // CW-1274: a row of a code CW learned later (PaypalCodes::LEARNED) read while it was unknown, still waiting for a look and
                // counting nothing, is decided by the rules of now when its day is read again (the nightly's window, or the go-live kit's
                // re-read); till then it counts nothing and the health alert shows it ("needs a look"). Any other code stored as unknown, and
                // every row that counts, is checked as before (Codex re-read: never a known code's cost left out unseen).
                $learned = in_array((string) $r['event_code'], PaypalCodes::LEARNED, true) && $r['kind'] === 'unknown' && (int) $r['cost_pence'] === 0
                    && $r['count_state'] === 'look' && $r['look_reason'] === 'unknown_code' && (int) ($r['alloc_pence'] ?? 0) === 0;
                if (($kind !== $r['kind'] || $cost !== (int) $r['cost_pence']) && !$learned) {
                    $v[] = "PP3 PayPal row {$r['id']} ({$r['event_code']}): stored as {$r['kind']} costing {$r['cost_pence']}p, its rules say {$kind} costing {$cost}p";
                    if (++$n >= self::MAX_PER_CHECK) {
                        break;
                    }
                }
            }
        }
        foreach ($db->all('SELECT id FROM paypal_txn WHERE due = 1 AND due_since < UTC_TIMESTAMP(6) - INTERVAL ' . PaypalFees::STALE_HOURS . ' HOUR ORDER BY id LIMIT '
            . self::MAX_PER_CHECK) as $r) {
            $v[] = "PP4 PayPal row {$r['id']}: still due " . PaypalFees::STALE_HOURS . ' hours after it was read (the next run decides it)';
        }
        foreach ($db->all("SELECT id, account FROM paypal_run WHERE state = 'running' AND started_at < UTC_TIMESTAMP(6) - INTERVAL " . PaypalFees::STALE_HOURS . ' HOUR '
            . 'ORDER BY id LIMIT ' . self::MAX_PER_CHECK) as $r) {
            $v[] = "PP5 PayPal run {$r['id']} ({$r['account']}): still running " . PaypalFees::STALE_HOURS . ' hours after it started';
        }
        foreach ($db->all('SELECT id, channel_id FROM paypal_order_due WHERE queued_at < UTC_TIMESTAMP(6) - INTERVAL ' . PaypalFees::STALE_HOURS . ' HOUR ORDER BY id LIMIT '
            . self::MAX_PER_CHECK) as $r) {
            $v[] = "PP6 queued order {$r['id']} (shop {$r['channel_id']}): its PayPal chargebacks still wait " . PaypalFees::STALE_HOURS
                . ' hours after its snapshot (the next PayPal run takes them first)';
        }
        // PP7: the live choices with their rows, 5,000 a read (the memory stays small at any size, checklist 26)
        $n = 0;
        for ($after = 0; $n < self::MAX_PER_CHECK; ) {
            $rows = $db->all(self::PP7_LIVE, [$after]);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $r) {
                $after = (int) $r['live_row'];
                $decided = (int) $r['due'] === 0;
                $bad = match (true) {
                    $r['count_state'] !== 'not_counted' => "is {$r['count_state']}" . ($r['look_reason'] === null ? '' : " ({$r['look_reason']})"),
                    $r['alloc_dest'] !== null || (int) $r['alloc_pence'] !== 0 => 'counts somewhere',
                    $r['choice_account'] !== $r['account'] => 'is of another account',
                    !in_array($r['look_reason_at'], PaypalFees::CLOSABLE, true) => "was closed for a reason a person never closes ({$r['look_reason_at']})",
                    $decided && !hash_equals((string) $r['money_sig'], PaypalFees::moneySig($r)) => 'has other money than it was closed on',
                    // its facts: the choice's own reason, and a row a person may close by the shared rule (money out, no fee, no doubt)
                    $decided && (PaypalFees::factsLook($r) !== $r['look_reason_at']
                        || !PaypalFees::closable(['count_state' => 'look', 'look_reason' => $r['look_reason_at']] + $r)) => 'has facts no person may close',
                    default => null,
                };
                if ($bad !== null) {
                    $v[] = "PP7 PayPal row {$r['id']}: closed by a person (choice {$r['choice_id']}) but {$bad}";
                    if (++$n >= self::MAX_PER_CHECK) {
                        break;
                    }
                }
            }
        }
        foreach ($db->all(self::PP7_TWICE) as $r) {
            $v[] = "PP7 PayPal row {$r['txn_row']}: {$r['n']} live choices of a person (one at most)";
        }
        return $v;
    }
}
