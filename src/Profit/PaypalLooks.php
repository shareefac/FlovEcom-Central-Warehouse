<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\CwException;
use CW\Db;

/**
 * Profit › PayPal to look at (CW-1177; docs/decisions.md PPF82), read only, one moment of the database (ProfitDays::snapshot):
 *  - the rows the health alert counts: needing a look, from each account's PaypalFees::lookFloor() on (the earliest first fee day of its shops
 *    switched on): the rows a person can close FIRST (PaypalFees::CLOSABLE_SQL, the SQL form of closable()), then the others, each group the
 *    newest first, PAGE at most (the final review, row 15: a closable payment is never hidden behind newer ones only the CW team looks at);
 *  - how many rows needing a look are older than that (one line on the page, no list);
 *  - the rows closed by a person (their live choices), the newest close first, PAGE at most.
 * Nothing personal: PayPal's id, code, status, money and fee only; the person's own note and the staff member's name.
 */
final class PaypalLooks
{
    public const PAGE = 200;
    /**
     * The rows closed by a person: the live choices, the newest close first, read by (state, made_at, id) (round 1, R9: never the void history),
     * one more than PAGE (whether there are more). The person's name by its key for each row listed (a join to staff_user, a table of a few
     * rows, is made a hash join by MySQL, which loses the index's order and sorts: PaypalChoiceSizeTest).
     */
    public const CLOSED_SQL = 'SELECT c.id AS choice_id, c.choice, c.note, c.made_at, c.look_reason_at, (SELECT u.display_name FROM staff_user u WHERE u.id = c.made_by) '
        . 'AS made_by_name, t.id, t.account, t.txn_id, t.event_code, t.status, t.initiated_at, t.day, t.currency, t.amount_pence, t.fee_currency, t.fee_pence, t.version '
        . "FROM paypal_txn_choice c JOIN paypal_txn t ON t.id = c.txn_row WHERE c.state = 'live' ORDER BY c.made_at DESC, c.id DESC LIMIT " . (self::PAGE + 1);

    /**
     * @return array{look: list<array<string, mixed>>, more: bool, older: int, closed: list<array<string, mixed>>, closed_more: bool}
     */
    public static function page(Db $db, string $today): array
    {
        return ProfitDays::snapshot($db, static function (Db $db) use ($today): array {
            $can = [];
            $rest = [];
            $older = 0;
            foreach (PaypalFees::accounts($db) as $account) {
                try {
                    $floor = PaypalFees::lookFloor($db, PaypalFees::accountShops($db, $account), $today);
                } catch (CwException) {
                    $floor = null; // its shops' settings are refused: the health alert says so; none of its rows is watched
                }
                if ($floor !== null) {
                    $sql = 'SELECT id, account, txn_id, event_code, status, initiated_at, day, currency, amount_pence, fee_currency, fee_pence, kind, pp_conflict, count_state, '
                        . "look_reason, due, version FROM paypal_txn WHERE account = ? AND count_state = 'look' AND day >= ? AND %s (" . PaypalFees::CLOSABLE_SQL . ') '
                        . 'ORDER BY initiated_at DESC, id DESC LIMIT ' . (self::PAGE + 1);
                    array_push($can, ...$db->all(sprintf($sql, ''), [$account, $floor]));
                    array_push($rest, ...$db->all(sprintf($sql, 'NOT'), [$account, $floor]));
                }
                $older += (int) ($floor === null ? $db->value("SELECT COUNT(*) FROM paypal_txn WHERE account = ? AND count_state = 'look'", [$account])
                    : $db->value("SELECT COUNT(*) FROM paypal_txn WHERE account = ? AND count_state = 'look' AND day < ?", [$account, $floor]));
            }
            $newest = static fn (array $a, array $b): int => [(string) $b['initiated_at'], (int) $b['id']] <=> [(string) $a['initiated_at'], (int) $a['id']];
            usort($can, $newest);
            usort($rest, $newest);
            $look = [...$can, ...$rest];
            $closed = $db->all(self::CLOSED_SQL);
            return ['look' => array_slice($look, 0, self::PAGE), 'more' => count($look) > self::PAGE, 'older' => $older, 'closed' => array_slice($closed, 0, self::PAGE),
                'closed_more' => count($closed) > self::PAGE];
        });
    }
}
