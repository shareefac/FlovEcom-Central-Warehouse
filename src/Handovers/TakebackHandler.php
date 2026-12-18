<?php

declare(strict_types=1);

namespace CW\Handovers;

use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Documents\Document;
use CW\Documents\DocumentHandler;
use CW\Documents\SizeApproval;
use CW\Movements;

/**
 * What a take-back (TRB) does when it is made final or cancelled (CW-1259; docs/decisions.md PH22-PH37): stock we buy back from a
 * customer (one of our shops), any item, at a price per unit that starts at our buying price and that the person may change. The owner,
 * 11 Dec 2026: "we just have to take it as we took from shop. as we bought it from them back": a hand-over the other way round, never a
 * return of a particular hand-over. Stock.php stays the only writer: the stock comes INTO our warehouse as `trade_buyback` (a
 * document-only movement, plus, no cost: it comes in at the buying price of the moment, so no buying price moves, CostEngine reads only
 * deliveries; and nothing is a sale, so no shop's sales or profit change) in ONE Movements::bookForDocument call, booked last (I21).
 *
 * validate() (and post() again, under the posting's locks): the customer exists and is switched on; the warehouse is ours and switched on;
 * every line names an item, a number of units above zero and a price (0 or more: free stock is 0); the VAT code is known when our company is
 * (or may be) VAT registered (the hand-over's rule, PH4). Stock coming in never takes anything below zero: no below-zero check on posting; its
 * cancellation takes the units out again and is checked in reverse() on the balances it locks (PH27).
 *
 * post(), module rows first: the sums, the VAT code and rate, the details as printed (HandoverHandler::fixSums, the hand-over's); what the
 * customer owes goes DOWN by the total (counterparty_entry `takeback`, minus the gross; below nothing the page says we owe the shop); then
 * the stock. No price is remembered for the customer (a price we pay is not a price they pay: counterparty_price stays the hand-overs').
 *
 * reverse() (module rows; Documents books the exact negation of the stock right after): the cancellation gets the same header with the sums
 * negated, the total goes back on what the customer owes (`takeback_reversal`), and last the balances of what leaves again are locked and a
 * protected item that would go below zero refuses it (PH27).
 *
 * No blocking approval (the owner: "no need my staff will make sure that does not happen"): approvalUnits() is 0 and the reviewer's check
 * after it starts off (0101); that check is the one rule the Approval Rules page can switch on for a take-back. There is no "OK first for a
 * big record" for take-backs (as for hand-overs: Admin\DocumentRules::SIZE_TYPES does not list them; the sizes 0101 stores are unused).
 */
final class TakebackHandler implements DocumentHandler, SizeApproval
{
    public const TYPE = 'TRB';
    /** The movement word of a take-back's stock (Movements: document-only, plus, no cost). */
    public const MOVEMENT = 'trade_buyback';
    /** counterparty_entry kinds: the take-back (minus its gross) and its cancellation (plus). */
    public const ENTRY = 'takeback';
    public const ENTRY_REVERSAL = 'takeback_reversal';
    /** The customer kinds a take-back comes from: our shop units (the owner's physical shops; CW-1259 round 1, E4). */
    public const CUSTOMER_KINDS = ['unit'];

    private readonly Movements $moves;
    private readonly HandoverHandler $handover;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock CW's clock */
    public function __construct(private readonly Db $db, private readonly ?\Closure $clock = null)
    {
        $this->moves = new Movements($db, null, $clock);
        $this->handover = new HandoverHandler($db, $clock);
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function validate(Db $db, Document $doc, array $lines): void
    {
        $h = HandoverHandler::header($db, $doc->id) ?? throw new CwException('customer_required', 'say who the stock is taken back from', 422, ['field' => 'counterparty']);
        $c = $db->one('SELECT id, name, is_active, CAST(kind AS CHAR) AS kind FROM counterparty WHERE id = ?', [(int) $h['counterparty_id']])
            ?? throw new CwException('unknown_customer', 'there is no such customer', 422, ['field' => 'counterparty']);
        if ((int) $c['is_active'] !== 1) {
            throw new CwException('customer_off', "{$c['name']} is switched off: switch it on again on the Customers page, or choose another", 422, ['field' => 'counterparty']);
        }
        self::checkShop($c);
        HandoverHandler::checkWarehouse($db, $doc->warehouseId);
        foreach ($lines as $l) {
            $no = (int) $l['line_no'];
            if ($l['sku_id'] === null || $l['qty'] === null || (int) $l['qty'] <= 0) {
                throw new CwException('bad_line', "line {$no}: a take-back's line names an item and a number of units above zero", 422, ['line' => $no]);
            }
            if ($l['warehouse_id'] !== null && (int) $l['warehouse_id'] !== $doc->warehouseId) {
                throw new CwException('line_warehouse', "line {$no}: every line comes into the take-back's warehouse", 422, ['line' => $no]);
            }
            if ($l['unit_cost'] === null) {
                throw new CwException('price_required', "line {$no}: say the price of a unit", 422, ['line' => $no]);
            }
        }
        $this->handover->vatFor($db, $h);
    }

    /** No "stock put back without a supplier document" approval: the owner wants no approval step on a take-back (PH28). */
    public function approvalUnits(Db $db, Document $doc, array $lines): int
    {
        return 0;
    }

    /** SizeApproval: the units taken back and their worth at the prices on the lines, in whole pounds rounded up (before VAT). */
    public function size(Db $db, Document $doc, array $lines): array
    {
        return $this->handover->size($db, $doc, $lines);
    }

    public function post(Db $db, Document $doc, array $lines, Caller $caller, string $opKey): int
    {
        $h = HandoverHandler::header($db, $doc->id) ?? throw new \LogicException("take-back {$doc->id} has no header");
        // The customer's row FOR SHARE, as a hand-over's posting: a payment received for it (FOR UPDATE) waits and sees this take-back.
        $c = $db->one('SELECT * FROM counterparty WHERE id = ? FOR SHARE', [(int) $h['counterparty_id']]) ?? throw new \LogicException('no customer');
        if ((int) $c['is_active'] !== 1) {
            throw new CwException('customer_off', "{$c['name']} is switched off", 422, ['field' => 'counterparty']);
        }
        self::checkShop($c); // again on the row this posting holds FOR SHARE: a kind changed since the draft is seen
        // The warehouse again, FOR SHARE (the final review, X4): validate() read it unlocked; given to another account since, the posting is
        // refused. Order: the customer (S), the warehouse (S), then the balances (bookForDocument), as the cancellation's.
        HandoverHandler::lockOwnWarehouse($db, $doc->warehouseId);
        $sums = $this->handover->fixSums($db, $doc->id, $h, $c, $lines, Clock::db($this->now()));
        $db->insert('INSERT INTO counterparty_entry (counterparty_id, kind, amount, document_id, created_by, created_actor) VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $c['id'], self::ENTRY, HandoverMath::negate($sums['gross']), $doc->id, $caller->staffUserId, $caller->actor]);
        $code = (string) $db->value('SELECT code FROM warehouse WHERE id = ?', [$doc->warehouseId]);
        $in = [];
        $units = 0;
        foreach ($lines as $l) {
            $in[] = ['document_line' => (int) $l['line_no'], 'sku_id' => (int) $l['sku_id'], 'qty' => (int) $l['qty']];
            $units += (int) $l['qty'];
        }
        $this->moves->bookForDocument($caller, ['document_id' => $doc->id, 'doc_ref' => (string) $doc->number], $opKey,
            [['type' => self::MOVEMENT, 'warehouse' => $code, 'lines' => $in]]);
        return $units;
    }

    public function reverse(Db $db, Document $original, Document $reversal, array $lines, Caller $caller, string $opKey): void
    {
        HandoverHandler::copyHeaderNegated($db, $original->id, $reversal->id, Clock::db($this->now()));
        $e = $db->one('SELECT counterparty_id, amount FROM counterparty_entry WHERE document_id = ? AND kind = ?', [$original->id, self::ENTRY])
            ?? throw new \LogicException("take-back {$original->id} has no entry on what the customer owes");
        $db->insert('INSERT INTO counterparty_entry (counterparty_id, kind, amount, document_id, created_by, created_actor) VALUES (?, ?, ?, ?, ?, ?)',
            [(int) $e['counterparty_id'], self::ENTRY_REVERSAL, HandoverMath::negate((string) $e['amount']), $reversal->id, $caller->staffUserId, $caller->actor]);
        // Last, after every row with a foreign key (I21): the stock the cancellation takes out again.
        self::checkOut($db, $original, $lines);
    }

    /**
     * CW-1259 round 1 (E4; docs/decisions.md PH32): a take-back comes only from one of our shop units (counterparty kind `unit`, "Our shop
     * unit": the owner's physical shops); a sister shop or a trade customer is refused (422 not_a_shop).
     *
     * @param array<string, mixed> $c the counterparty row (name, kind)
     */
    public static function checkShop(array $c): void
    {
        if (!in_array((string) $c['kind'], self::CUSTOMER_KINDS, true)) {
            throw new CwException('not_a_shop', "{$c['name']} is not one of our shop units: a take-back comes from one of our shops", 422, ['field' => 'counterparty']);
        }
    }

    /**
     * PH27: a take-back's cancellation takes its units out again; a protected item (strict or stopped, the hand-over's rule SO3) never ends
     * with less available (on hand - reserved) than nothing. The balances are locked here FOR UPDATE in Stock::lock's order (the take-back's
     * warehouse, the items in id order), so nothing changes them before Documents books the negation right after (Movements::reverseDocument
     * locks the same rows again, in the same order): whichever way the cancellation comes (its page, the records' page, a reviewer's
     * rejection), a refusal rolls it all back. 422 below_zero (the line, the item, what is free, what would leave).
     *
     * @param list<array<string, mixed>> $lines the cancellation's lines (the original's, negated)
     */
    private static function checkOut(Db $db, Document $original, array $lines): void
    {
        $out = [];
        $first = [];
        foreach ($lines as $l) {
            if ($l['sku_id'] === null || (int) $l['qty'] === 0) {
                continue;
            }
            $sku = (int) $l['sku_id'];
            $out[$sku] = ($out[$sku] ?? 0) + abs((int) $l['qty']);
            $first[$sku] ??= (int) $l['line_no'];
        }
        // E5 (PH33): the warehouse is still ours, read FOR SHARE before its balances (another account's units are never taken out).
        HandoverHandler::lockOwnWarehouse($db, $original->warehouseId);
        if ($out === [] || $original->warehouseId === null) {
            return;
        }
        ksort($out);
        $balances = [];
        foreach (array_keys($out) as $sku) {
            $balances[$sku] = $db->one('SELECT on_hand, allocated, held FROM stock_balance WHERE warehouse_id = ? AND sku_id = ? FOR UPDATE', [$original->warehouseId, $sku]);
        }
        $in = implode(', ', array_fill(0, count($out), '?'));
        foreach ($db->all("SELECT id, code, CAST(sell_policy AS CHAR) AS sell_policy FROM sku WHERE id IN ({$in}) ORDER BY id", array_keys($out)) as $s) {
            $sku = (int) $s['id'];
            if (!in_array((string) $s['sell_policy'], HandoverHandler::PROTECTED, true)) {
                continue;
            }
            $b = $balances[$sku] ?? ['on_hand' => 0, 'allocated' => 0, 'held' => 0];
            $have = (int) $b['on_hand'] - (int) $b['allocated'] - (int) $b['held'];
            // CW-1279 (M2, docs/decisions.md BW35): with the bond shown with the warehouse, the shops' figure; never more units than are here
            if ($have - $out[$sku] < 0 && !\CW\Bond\BondGuard::coveredHere((int) $b['on_hand'] - $out[$sku], $have - $out[$sku],
                \CW\Bond\BondGuard::shownOnTop($db, (int) $original->warehouseId, [$sku])[$sku] ?? 0)) {
                throw new CwException('below_zero', "line {$first[$sku]}: {$s['code']} would go below zero ({$have} available, {$out[$sku]} would leave again)", 422,
                    ['line' => $first[$sku], 'sku_code' => (string) $s['code'], 'have' => $have, 'wanted' => $out[$sku]]);
            }
        }
    }

    private function now(): \DateTimeImmutable
    {
        return ($this->clock ?? static fn (): \DateTimeImmutable => Clock::now())();
    }
}
