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
    }

    /** @param array<string, mixed> $r @return list<mixed> units, cost, postage, est, paid, net, original courier, own courier, reason, kind, kind sent */
    private static function row(array $r): array
    {
        return [$r['units'], $r['cost'], $r['postage'], $r['est'], $r['paid'], $r['net'], $r['orig_courier'], $r['own_courier'], $r['reason'], $r['kind'], $r['kind_sent']];
    }
}
