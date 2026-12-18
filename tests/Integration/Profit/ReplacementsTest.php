<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\ProfitDays;
use CW\Profit\Replacements;
use CW\Tests\Support\EstTestCase;

/**
 * CW-1147 part 1 (docs/decisions.md RPL3-RPL7): Profit > Replacements' figures, read in ONE snapshot. A replacement is a re-send (parent_ref:
 * the shop's free clone) or an order whose snapshot says it is one (repl_kind: the shop's paid kind names the order it replaces, repl_of), on
 * its paid day. Per replacement: its units, OUR goods cost, its postage (the carriers' bills on it, else the estimate of its parcels while the
 * estimate is on, marked), what the customer paid (ex VAT: goods and delivery) and the net cost to us; grouped by the courier of the ORIGINAL
 * order (its outgoing parcels; a hand-marked one only when it has nothing else; several couriers: "several"; none: the original's delivery
 * method; not in CW: said so), by reason ("not recorded yet" until the shop sends one) and by free / paid (sent, else worked out: paid > 0).
 * Every group adds up to the total, penny for penny. SYNTHETIC data only.
 */
final class ReplacementsTest extends EstTestCase
{
    private const FROM = '2026-11-21';
    private const TO = '2026-11-30';

    /** @param array<string, int|string|null> $set */
    private static function money(int $ch, string $ref, array $set): void
    {
        $cols = implode(', ', array_map(static fn (string $c): string => "{$c} = ?", array_keys($set)));
        self::$db->exec("UPDATE sale_order SET {$cols} WHERE channel_id = ? AND order_ref = ?", [...array_values($set), $ch, $ref]);
    }

    /** @return array<string, mixed> Replacements::read() in a fresh snapshot */
    private static function read(?int $store, string $from = self::FROM, string $to = self::TO): array
    {
        return ProfitDays::snapshot(self::$db, static fn (): array => Replacements::read(self::$db, $from, $to, $store));
    }

    private function fixtures(): void
    {
        $vpg = $this->vpg;
        // the originals (paid 20 Nov): a DPD parcel; a Royal Mail parcel; a hand-marked row and a DPD parcel (DPD); two couriers (several);
        // no parcel, Royal Mail by its delivery method (Electrofag)
        self::dpdOrder($vpg, '501', '3500501', '2026-11-20', '6600000501');
        self::rmOrder($vpg, '502', '3500502', '2026-11-20', 'JV640000502GB');
        self::order($vpg, '503', '3500503', '2026-11-20', [['odl:5031', null, 'manual', '2026-11-20 10:00:00'], ['odl:5032', '6600005032', 'dpd', '2026-11-20 11:00:00']]);
        self::order($vpg, '504', '3500504', '2026-11-20', [['odl:5041', 'JV640005041GB', 'royal_mail', '2026-11-20 10:00:00'], ['odl:5042', '6600005042', 'dpd', '2026-11-20 11:00:00'],
            ['orl:5043', 'JV640005043GB', 'royal_mail', '2026-11-22 10:00:00']]);
        self::order($this->ef, '601', '5457601', '2026-11-20', []);
        self::money($this->ef, '601', ['delivery_method' => 'Royal Mail Tracked 48 (2-4 Working Days)']);
        // the replacements, paid 24 Nov
        self::dpdOrder($vpg, '701', '3500701', '2026-11-24', '6600000701'); // R1: re-send of 501, its DPD bill 3.76
        self::dpdOrder($vpg, '702', '3500702', '2026-11-24', '6600000702'); // R2: re-send of 502, no bill: estimated at the bill's 3.76
        self::order($vpg, '703', '3500703', '2026-11-24', []); // R3: re-send of an order CW does not hold; a unit with no buying price
        self::order($vpg, '704', '3500704', '2026-11-24', [['odl:704', null, 'manual', '2026-11-24 10:00:00']]); // R4: re-send of 503, hand-marked
        self::order($vpg, '705', '3500705', '2026-11-24', []); // P1: the shop's PAID kind: no parent_ref, names 504
        self::order($this->ef, '706', '5457706', '2026-11-24', []); // R8: Electrofag's re-send of 601
        // not listed: a re-send paid before the days, one not paid, an ordinary order
        self::order($vpg, '707', '3500707', '2026-11-10', [], '501');
        self::order($vpg, '708', '3500708', null, [], '501');
        self::order($vpg, '709', '3500709', '2026-11-24', []);
        self::money($vpg, '709', ['units' => 3, 'cost' => 999, 'sale_ex' => 5000]);
        self::money($vpg, '701', ['parent_ref' => '501', 'units' => 1, 'cost' => 842]);
        self::money($vpg, '702', ['parent_ref' => '502', 'units' => 2, 'cost' => 500, 'repl_kind' => 'free', 'repl_reason' => 'lost', 'repl_of' => '502']);
        self::money($vpg, '703', ['parent_ref' => '9999', 'units' => 1, 'cost' => 300, 'units_no_cost' => 1]);
        self::money($vpg, '704', ['parent_ref' => '503', 'units' => 1, 'cost' => 100, 'repl_kind' => 'free', 'repl_reason' => 'other']);
        self::money($vpg, '705', ['units' => 1, 'cost' => 400, 'sale_ex' => 1000, 'delivery_ex' => 250, 'repl_kind' => 'paid', 'repl_reason' => 'damaged', 'repl_of' => '504']);
        self::money($this->ef, '706', ['parent_ref' => '601', 'units' => 1, 'cost' => 200]);
        self::money($vpg, '707', ['units' => 1, 'cost' => 50]);
        self::money($vpg, '708', ['units' => 1, 'cost' => 60]);
        $this->dpdBill([self::dpdLine('2026-11-24', '6600000701', 376)], '62400701');
    }

    /** @param array<string, mixed> $f a figure set @return list<int> n, units, cost, postage, est, paid, net */
    private static function f(array $f): array
    {
        return [$f['n'], $f['units'], $f['cost'], $f['postage'], $f['est'], $f['paid'], $f['net']];
    }

    public function testTheFiguresByCourierReasonAndKindAddUpToTheTotal(): void
    {
        $this->fixtures();
        $r = self::read(null);
        self::assertTrue($r['est_on']);
        $rows = array_column($r['rows'], null, 'ref');
        // newest first (paid time, then the shop, then the order, each newest first); refs compared as strings (numeric keys turn into ints)
        self::assertSame(['706', '705', '704', '703', '702', '701'], array_column($r['rows'], 'ref'), 'the six replacements of the days only: not the one paid before '
            . 'them, the unpaid one or the ordinary order');
        // each row
        self::assertSame([1, 842, 376, 0, 0, 1218, 'dpd', 'dpd', null, 'free', false], self::row($rows['701']), 'R1: its bill');
        self::assertSame([2, 500, 376, 376, 0, 876, 'royal_mail', 'dpd', 'lost', 'free', true], self::row($rows['702']), 'R2: estimated');
        self::assertSame([1, 300, 0, 0, 0, 300, 'not_in_cw', 'none', null, 'free', false], self::row($rows['703']), 'R3: its original not in CW');
        self::assertSame([1, 100, 0, 0, 0, 100, 'dpd', 'manual', 'other', 'free', true], self::row($rows['704']), 'R4: a hand-marked row only when nothing else');
        self::assertSame([1, 400, 0, 0, 1250, -850, 'several', 'none', 'damaged', 'paid', true], self::row($rows['705']), 'P1: the customer paid goods and delivery');
        self::assertSame([1, 200, 0, 0, 0, 200, 'royal_mail', 'none', null, 'free', false], self::row($rows['706']), 'R8: its original\'s delivery method');
        self::assertSame(['501', true, '3500501'], [$rows['701']['orig_ref'], $rows['701']['orig_in_cw'], $rows['701']['orig_no']]);
        self::assertSame(['9999', false], [$rows['703']['orig_ref'], $rows['703']['orig_in_cw']]);
        self::assertSame(['504', true], [$rows['705']['orig_ref'], $rows['705']['orig_in_cw']], 'the paid kind: the order it names');
        self::assertTrue($rows['703']['incomplete'], 'a unit with no buying price');
        self::assertFalse($rows['701']['incomplete']);
        self::assertSame('2026-11-24', $rows['701']['day']);
        // the total and every grouping add up to it
        self::assertSame([6, 7, 2342, 752, 376, 1250, 1844], self::f($r['total']));
        self::assertTrue($r['total']['incomplete']);
        self::assertSame(['dpd' => [2, 2, 942, 376, 0, 0, 1318], 'royal_mail' => [2, 3, 700, 376, 376, 0, 1076], 'several' => [1, 1, 400, 0, 0, 1250, -850],
            'not_in_cw' => [1, 1, 300, 0, 0, 0, 300]], array_map(self::f(...), $r['by_courier']));
        self::assertSame(['lost' => [1, 2, 500, 376, 376, 0, 876], 'damaged' => [1, 1, 400, 0, 0, 1250, -850], 'other' => [1, 1, 100, 0, 0, 0, 100],
            'none' => [3, 3, 1342, 376, 0, 0, 1718]], array_map(self::f(...), $r['by_reason']));
        self::assertSame(['free' => [5, 6, 1942, 752, 376, 0, 2694], 'paid' => [1, 1, 400, 0, 0, 1250, -850]], array_map(self::f(...), $r['by_kind']));
        foreach (['by_courier', 'by_reason', 'by_kind'] as $g) {
            foreach (['n', 'units', 'cost', 'postage', 'est', 'paid', 'net'] as $k) {
                self::assertSame($r['total'][$k], array_sum(array_column($r[$g], $k)), "{$g}: {$k} adds up to the total");
            }
        }
        self::assertSame(3, $r['no_reason'], 'three have no reason yet');
        // one shop: its own only; other days: none
        self::assertSame([5, 6, 2142, 752, 376, 1250, 1644], self::f(self::read($this->vpg)['total']));
        self::assertSame([1, 1, 200, 0, 0, 0, 200], self::f(self::read($this->ef)['total']));
        self::assertSame([], self::read(null, '2026-11-25', '2026-11-30')['rows']);
        self::assertSame(['707'], array_map('strval', array_column(self::read($this->vpg, '2026-11-10', '2026-11-10')['rows'], 'ref')), 'on its own paid day');
    }

    /**
     * CW-1278 (RPL14; the owner, CW chat 18 Dec 2026: "Yes, build it"): a replacement sent with the reason returned_undelivered (the parcel came
     * back to the shop not delivered) is its own row by reason, "Came back to us (not delivered)", shown after the shops' other reasons and before
     * "Other"; the page's list of reasons is the snapshot's list (every word once) and the two of its own.
     */
    public function testACameBackReplacementIsItsOwnReasonBeforeOther(): void
    {
        $this->fixtures();
        self::money($this->vpg, '705', ['repl_reason' => 'returned_undelivered']);
        $r = self::read(null);
        $rows = array_column($r['rows'], null, 'ref');
        self::assertSame('returned_undelivered', $rows['705']['reason']);
        self::assertSame('Came back to us (not delivered)', \CW\Ui\Controller\ProfitController::replacementWords('reason', 'returned_undelivered'));
        self::assertSame(['lost' => [1, 2, 500, 376, 376, 0, 876], 'returned_undelivered' => [1, 1, 400, 0, 0, 1250, -850], 'other' => [1, 1, 100, 0, 0, 0, 100],
            'none' => [3, 3, 1342, 376, 0, 0, 1718]], array_map(self::f(...), $r['by_reason']), 'after the shops\' other reasons, before "Other"');
        foreach (['n', 'units', 'cost', 'postage', 'est', 'paid', 'net'] as $k) {
            self::assertSame($r['total'][$k], array_sum(array_column($r['by_reason'], $k)), "by_reason: {$k} adds up to the total");
        }
        self::assertSame(3, $r['no_reason']);
        self::assertSame(['lost', 'damaged', 'faulty', 'wrong_item', 'missing', 'goodwill', 'returned_undelivered', 'other', 'customer_paid', 'none'],
            \CW\Profit\Replacements::REASONS, 'the page\'s order: the named reasons, then "Other", then its own two');
        $shop = array_slice(\CW\Profit\Replacements::REASONS, 0, -2);
        $stored = \CW\Profit\SnapshotBody::REPLACEMENT_REASONS;
        sort($shop);
        sort($stored);
        self::assertSame($stored, $shop, 'every word of the snapshot\'s list, once');
    }

    /**
     * RPL12 (the owner, CW chat 16 Dec 2026: "Yes, build both"): a replacement the shop sends as PAID with no reason is "Customer paid", its own
     * row by reason, not "Not recorded yet"; a FREE one with no reason and a re-send with no replacement object stay "Not recorded yet", and only
     * they count as having no reason.
     */
    public function testAPaidReplacementWithNoReasonIsCustomerPaid(): void
    {
        $this->fixtures();
        self::money($this->vpg, '705', ['repl_reason' => null]); // P1: paid, no reason
        self::money($this->vpg, '704', ['repl_reason' => null]); // R4: free, no reason
        $r = self::read(null);
        $rows = array_column($r['rows'], null, 'ref');
        self::assertSame('customer_paid', $rows['705']['reason'], 'paid with no reason: customer paid');
        self::assertNull($rows['704']['reason'], 'free with no reason: not recorded yet');
        self::assertNull($rows['701']['reason'], 'a re-send with no replacement object: not recorded yet');
        self::assertSame('Customer paid', \CW\Ui\Controller\ProfitController::replacementWords('reason', 'customer_paid'));
        self::assertSame('Not recorded yet', \CW\Ui\Controller\ProfitController::replacementWords('reason', 'none'));
        self::assertSame(['lost' => [1, 2, 500, 376, 376, 0, 876], 'customer_paid' => [1, 1, 400, 0, 0, 1250, -850], 'none' => [4, 4, 1442, 376, 0, 0, 1818]],
            array_map(self::f(...), $r['by_reason']), 'its own row, before "Not recorded yet"');
        foreach (['n', 'units', 'cost', 'postage', 'est', 'paid', 'net'] as $k) {
            self::assertSame($r['total'][$k], array_sum(array_column($r['by_reason'], $k)), "by_reason: {$k} adds up to the total");
        }
        self::assertSame(4, $r['no_reason'], 'only those still not recorded count as having no reason');
    }

    public function testWithTheEstimateOffAParcelNotBilledSaysSoAndCountsNothing(): void
    {
        $this->fixtures();
        self::setting('delivery.est_mode', 'off');
        $r = self::read($this->vpg);
        self::assertFalse($r['est_on']);
        $rows = array_column($r['rows'], null, 'ref');
        self::assertSame([0, 0, true], [$rows['702']['postage'], $rows['702']['est'], $rows['702']['waiting']], 'not billed yet, no estimate');
        self::assertSame([376, false], [$rows['701']['postage'], $rows['701']['waiting']], 'billed');
        self::assertFalse($rows['704']['waiting'], 'a hand-marked parcel never waits for a bill');
        self::assertSame([5, 6, 2142, 376, 0, 1250, 1268], self::f($r['total']));
    }

    /** The courier rule itself (pure): outgoing parcels only, a hand-marked row only alone, several couriers, then the delivery method. */
    public function testTheCourierOfAnOrder(): void
    {
        $p = static fn (string $ref, string $carrier, string $status = 'generated', ?string $removed = null): array => ['parcel_ref' => $ref, 'carrier' => $carrier,
            'status' => $status, 'removed_at' => $removed];
        self::assertSame('dpd', Replacements::courier([$p('odl:1', 'dpd'), $p('odl:2', 'manual')], null));
        self::assertSame('dpd', Replacements::courier([$p('odl:1', 'dpd_local')], null));
        self::assertSame('royal_mail', Replacements::courier([$p('odl:1', 'royal_mail'), $p('orl:2', 'dpd')], null), 'a return label is not how it went');
        self::assertSame('royal_mail', Replacements::courier([$p('odl:1', 'royal_mail'), $p('odl:2', 'dpd', 'cancelled')], null), 'a cancelled label neither');
        self::assertSame('royal_mail', Replacements::courier([$p('odl:1', 'royal_mail'), $p('odl:2', 'dpd', 'generated', '2026-11-20 10:00:00')], null), 'nor a removed one');
        self::assertSame('several', Replacements::courier([$p('odl:1', 'royal_mail'), $p('odl:2', 'dpd')], null));
        self::assertSame('manual', Replacements::courier([$p('odl:1', 'manual')], 'DPD'));
        self::assertSame('evri', Replacements::courier([$p('odl:1', 'hermes')], null));
        self::assertSame('in_store', Replacements::courier([$p('odl:1', 'collection')], null));
        self::assertSame('other', Replacements::courier([$p('odl:1', 'ups')], null));
        self::assertSame('dpd', Replacements::courier([], 'DPD Pickup (2 day Service)'));
        self::assertSame('royal_mail', Replacements::courier([], 'Royal Mail Special Next Day Delivery'));
        self::assertSame('evri', Replacements::courier([], 'EVRI International'));
        self::assertSame('in_store', Replacements::courier([], 'In Store Collection Preston'));
        self::assertSame('none', Replacements::courier([], null));
        // the final review C4 (Codex M3): a row with no carrier and the manual flag is a hand-marked dispatch (as DeliveryEstimates, LabelDestinations
        // and RoyalMailLook read it): beside a DPD parcel the order went DPD, never "several"; alone it is "Marked as sent by hand"
        $m = static fn (string $ref, string $carrier, int $manual): array => ['parcel_ref' => $ref, 'carrier' => $carrier, 'status' => 'generated', 'removed_at' => null,
            'is_manual' => $manual];
        self::assertSame('dpd', Replacements::courier([$m('odl:1', 'dpd', 0), $m('odl:2', '', 1)], null));
        self::assertSame('manual', Replacements::courier([$m('odl:2', '', 1)], 'DPD'));
        self::assertSame('other', Replacements::courier([$m('odl:2', '', 0)], null), 'no carrier and no flag: as before');
    }

    /** The final review C4 through the page's read: the manual flag is read with the parcels (an original sent DPD and marked by hand: DPD). */
    public function testTheManualFlagIsReadWithTheParcels(): void
    {
        $vpg = $this->vpg;
        self::order($vpg, '503', '3500503', '2026-11-20', [['odl:5031', null, '', '2026-11-20 10:00:00'], ['odl:5032', '6600005032', 'dpd', '2026-11-20 11:00:00']]);
        self::$db->exec("UPDATE sale_parcel SET is_manual = 1 WHERE channel_id = ? AND parcel_ref = 'odl:5031'", [$vpg]);
        self::order($vpg, '831', '3500831', '2026-11-24', [['odl:831', null, '', '2026-11-24 10:00:00']], '503');
        self::$db->exec("UPDATE sale_parcel SET is_manual = 1 WHERE channel_id = ? AND parcel_ref = 'odl:831'", [$vpg]);
        self::money($vpg, '831', ['units' => 1, 'cost' => 100]);
        $row = self::read($vpg)['rows'][0] ?? [];
        self::assertSame(['831', 'dpd', 'manual'], [$row['ref'] ?? null, $row['orig_courier'] ?? null, $row['own_courier'] ?? null]);
    }

    /**
     * The final review C1 (Codex H1): what the customer paid is the goods sold ONCE less the order's refund: sale_order.sale_ex is already net of
     * the order-level refund (OrderSnapshots::totals) and own_sale_ex is before it, with own_refund_ex its share; delivery_ex is charged less
     * refunded. Through the real write: a paid replacement of GBP 12.00 goods with VAT refunded GBP 6.00 paid GBP 5.00 (not 0). With the selling
     * shop's own goods (the row as totals() writes it: two GBP 12.00 lines, one its own, GBP 6.00 refunded): ours GBP 7.50 (not 2.50).
     */
    public function testPaidIsTheGoodsSoldOnceLessTheOrdersRefund(): void
    {
        $vpg = $this->vpg;
        self::dpdOrder($vpg, '501', '3500501', '2026-11-20', '6600000501');
        $s = new \CW\Profit\OrderSnapshots(self::$db, fn (): \DateTimeImmutable => new \DateTimeImmutable($this->at, new \DateTimeZone('UTC')));
        $body = ['v' => 1, 'version' => 1000, 'order_no' => '3500801', 'status' => 'completed', 'placed_at' => '2026-11-24T08:59:00Z', 'paid_at' => '2026-11-24T09:00:00Z',
            'gateway' => 'viva', 'currency' => 'GBP', 'parent_ref' => null, 'sub_of' => null,
            'lines' => [['line_id' => '3600801', 'variant_id' => '9900001', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
                'free' => false]],
            'delivery' => ['method_id' => '12', 'method' => 'DPD', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 600, 'grand_inc' => 1200, 'parcels' => [],
            'replacement' => ['kind' => 'paid', 'reason' => null, 'of' => '501']];
        self::assertSame('stored', $s->store($vpg, '801', $body, 'api')['result']);
        self::assertSame(['500', '500'], array_map('strval', array_values((array) self::$db->one("SELECT sale_ex, order_refund_ex FROM sale_order WHERE channel_id = ? "
            . "AND order_ref = '801'", [$vpg]))), 'goods GBP 10.00 ex VAT, GBP 5.00 of it refunded: sale_ex is already net');
        $rows = array_column(self::read($vpg)['rows'], null, 'ref');
        self::assertSame([500, 'paid'], [$rows['801']['paid'], $rows['801']['kind']], 'paid GBP 5.00');
        // the shop's own goods: totals() gives sale_ex 1500 (2000 less the 500 refund), own_sale_ex 1000 (before it), own_refund_ex 250 (its share)
        self::order($vpg, '802', '3500802', '2026-11-24', []);
        self::money($vpg, '802', ['units' => 2, 'own_units' => 1, 'sale_ex' => 1500, 'order_refund_ex' => 500, 'own_sale_ex' => 1000, 'own_refund_ex' => 250,
            'delivery_ex' => 300, 'repl_kind' => 'paid', 'repl_of' => '501']);
        $rows = array_column(self::read($vpg)['rows'], null, 'ref');
        self::assertSame(750 + 300, $rows['802']['paid'], 'ours: GBP 10.00 less our GBP 2.50 of the refund, and the delivery');
        // (the row's own figures are made up here, with no line of the shop's own goods: put back, so the store's checks after the test hold, O5)
        self::money($vpg, '802', ['own_units' => 0, 'own_sale_ex' => 0, 'own_refund_ex' => 0]);
    }

    /**
     * The final review C2 (Codex H4 + the lead): a replacement's goods cost is what the profit counts for it (OrderSnapshots::resendFigures): its
     * own cost and the cost of the items sent in place of its lines (swap_cost), less the selling shop's own goods of both; not complete while one of
     * our swapped items has no known cost (swap_open less swap_own_open).
     */
    public function testTheGoodsCostCountsTheItemsSentInPlaceOfItsLines(): void
    {
        $vpg = $this->vpg;
        self::dpdOrder($vpg, '501', '3500501', '2026-11-20', '6600000501');
        self::order($vpg, '811', '3500811', '2026-11-24', [], '501');
        self::money($vpg, '811', ['units' => 1, 'cost' => 300, 'swap_cost' => 500]);
        self::order($vpg, '812', '3500812', '2026-11-24', [], '501');
        self::money($vpg, '812', ['units' => 2, 'own_units' => 1, 'cost' => 700, 'own_cost' => 200, 'swap_cost' => 500, 'swap_own_cost' => 100, 'swap_open' => 1,
            'swap_own_open' => 1]);
        self::order($vpg, '813', '3500813', '2026-11-24', [], '501');
        self::money($vpg, '813', ['units' => 1, 'cost' => 100, 'swap_cost' => 0, 'swap_open' => 2, 'swap_own_open' => 1]);
        $r = self::read($vpg);
        $rows = array_column($r['rows'], null, 'ref');
        self::assertSame([800, false], [$rows['811']['cost'], $rows['811']['incomplete']], 'GBP 3.00 and the GBP 5.00 item sent in place of its line');
        self::assertSame([900, false], [$rows['812']['cost'], $rows['812']['incomplete']], 'ours: (7.00 + 5.00) - (2.00 + 1.00); the open swap is the shop\'s own');
        self::assertSame([100, true], [$rows['813']['cost'], $rows['813']['incomplete']], 'one of our swapped items has no known cost yet');
        self::assertSame(1800, $r['total']['cost']);
        self::assertTrue($r['total']['incomplete']);
        // (the row's own figures are made up here, with no line of the shop's own goods: put back, so the store's checks after the test hold, O5)
        self::money($vpg, '812', ['own_units' => 0, 'own_cost' => 0]);
    }

    /**
     * The final review C3 (Codex M2 + the lead): a re-send whose every line was cancelled is no re-send in the day summaries (units 0); the page
     * leaves out a replacement with no units AND no cost of its own (goods, swaps or postage billed or estimated), and keeps one that cost us.
     */
    public function testAReplacementWithNoUnitsIsListedOnlyWhenItCostUsSomething(): void
    {
        $vpg = $this->vpg;
        self::dpdOrder($vpg, '501', '3500501', '2026-11-20', '6600000501');
        self::order($vpg, '821', '3500821', '2026-11-24', [], '501'); // every line cancelled, nothing sent: left out
        self::dpdOrder($vpg, '822', '3500822', '2026-11-24', '6600000822'); // every line cancelled but its parcel went: its postage
        self::order($vpg, '823', '3500823', '2026-11-24', [], '501'); // every line cancelled, an item sent in place of one: its swap cost
        self::order($vpg, '824', '3500824', '2026-11-24', [], '501'); // one unit at no cost: listed (a unit counts)
        self::money($vpg, '822', ['parent_ref' => '501']);
        self::money($vpg, '823', ['swap_cost' => 400]);
        self::money($vpg, '824', ['units' => 1]);
        $this->dpdBill([self::dpdLine('2026-11-24', '6600000822', 376)], '62400822');
        $r = self::read($vpg);
        self::assertSame(['824', '823', '822'], array_column($r['rows'], 'ref'), 'the one with no unit and no cost is left out');
        self::assertSame([3, 1, 400, 376, 0, 0, 776], self::f($r['total']));
    }

    /** @param array<string, mixed> $r @return list<mixed> units, cost, postage, est, paid, net, original courier, own courier, reason, kind, kind sent */
    private static function row(array $r): array
    {
        return [$r['units'], $r['cost'], $r['postage'], $r['est'], $r['paid'], $r['net'], $r['orig_courier'], $r['own_courier'], $r['reason'], $r['kind'], $r['kind_sent']];
    }
}
