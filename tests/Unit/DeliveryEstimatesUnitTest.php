<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Profit\DeliveryEstimates;
use CW\Profit\PooledPlanner;
use PHPUnit\Framework\TestCase;

/**
 * The pure parts of the delivery estimate (CW-1197, docs/decisions.md DE1-DE12): the status rules and their order (DE5), the bill chain (DE6),
 * the booked excess taken by count (rule 7), Part B against PooledPlanner's own split (DE8), the flat groups, the unread setting (DE7), the UK
 * day of a label. No database.
 */
final class DeliveryEstimatesUnitTest extends TestCase
{
    /** @param array<string, mixed> $over */
    private static function facts(array $over = []): array
    {
        return $over + ['real' => false, 'p2g' => false, 'dpd_other' => false, 'label' => null];
    }

    public function testEachRuleOfStatusOfAndTheirOrder(): void
    {
        self::assertSame('real', DeliveryEstimates::statusOf(self::facts(['real' => true, 'p2g' => true, 'dpd_other' => true,
            'label' => ['priced' => true, 'dest' => 'held']])), 'rule 1 first: its own base charge');
        self::assertSame('covered_p2g', DeliveryEstimates::statusOf(self::facts(['p2g' => true, 'dpd_other' => true])), 'rule 2 before 3');
        self::assertSame('covered_dpd', DeliveryEstimates::statusOf(self::facts(['dpd_other' => true, 'label' => ['priced' => true, 'dest' => 'held']])));
        self::assertSame('covered_elsewhere', DeliveryEstimates::statusOf(self::facts(['label' => ['priced' => true, 'dest' => 'order']])), 'rule 4: another order');
        self::assertSame('covered_elsewhere', DeliveryEstimates::statusOf(self::facts(['label' => ['priced' => true, 'dest' => 'shop']])), 'rule 4: the shop\'s line');
        self::assertSame('outside', DeliveryEstimates::statusOf(self::facts(['label' => ['priced' => true, 'dest' => 'party']])), 'rule 5');
        self::assertSame('outside', DeliveryEstimates::statusOf(self::facts(['label' => ['priced' => true, 'dest' => 'before_start']])), 'rule 5');
        self::assertSame('estimated_held', DeliveryEstimates::statusOf(self::facts(['label' => ['priced' => true, 'dest' => 'held']])), 'rule 6');
        self::assertNull(DeliveryEstimates::statusOf(self::facts(['label' => ['priced' => false, 'dest' => null]])), 'an unpriced label: rules 7-11 decide');
        self::assertNull(DeliveryEstimates::statusOf(self::facts()), 'no evidence: rules 7-11 decide');
    }

    public function testTheBillChainStopsAtAMissingWeek(): void
    {
        self::assertSame(['through' => null, 'gap_after' => null, 'gap_next' => null, 'newest' => null], DeliveryEstimates::chain([], 10));
        // weekly bills, uploaded out of order: the chain is by their last day
        self::assertSame(['through' => '2026-11-28', 'gap_after' => null, 'gap_next' => null, 'newest' => '2026-11-28'],
            DeliveryEstimates::chain(['2026-11-21', '2026-11-28', '2026-11-14'], 10));
        // the 21 Nov week's bill missing (undone, or never loaded): billed through stays at 14 Nov, the gap is named
        self::assertSame(['through' => '2026-11-14', 'gap_after' => '2026-11-14', 'gap_next' => '2026-11-28', 'newest' => '2026-11-28'],
            DeliveryEstimates::chain(['2026-11-14', '2026-11-28'], 10));
        // overlapping periods (a corrected file live beside another bill of the same days) and a step of exactly the gap
        self::assertSame('2026-11-24', DeliveryEstimates::chain(['2026-11-14', '2026-11-14', '2026-11-17', '2026-11-24'], 10)['through']);
        self::assertSame('2026-11-24', DeliveryEstimates::chain(['2026-11-14', '2026-11-24'], 10)['through'], 'a step of 10 days is a chain');
        self::assertSame('2026-11-14', DeliveryEstimates::chain(['2026-11-14', '2026-11-25'], 10)['through'], 'a step of 11 days is a gap');
    }

    public function testTheBookedExcessTakesParcelsByCountInOrder(): void
    {
        $acc = [2 => ['no' => '0706703000'], 5 => ['no' => '0706703999']];
        $excess = ['0706703000|2026-11-25|TPL' => 1, '0706703000|2026-11-26|TPL' => 1];
        // three parcels with no priced label: the earliest label time takes the first unit of its earliest possible day
        $parcels = [
            ['2026-11-25 12:00:00.000000', 'k3', 'TPL', ['2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28'], [2]],
            ['2026-11-25 09:00:00.000000', 'k1', 'TPL', ['2026-11-28', '2026-11-27', '2026-11-26', '2026-11-25'], [2]],
            ['2026-11-25 09:00:00.000000', 'k2', 'TPL', ['2026-11-25'], [2]],
        ];
        self::assertSame(['k1' => '0706703000|2026-11-25|TPL', 'k3' => '0706703000|2026-11-26|TPL'], DeliveryEstimates::reconcile($excess, $parcels, $acc),
            'k1 (earliest, key order) takes 25 Nov; k2 finds no unit left on its only day; k3 takes 26 Nov');
        self::assertSame([], DeliveryEstimates::reconcile([], $parcels, $acc), 'no unit billed above the labels: nothing covered');
        self::assertSame([], DeliveryEstimates::reconcile($excess, [['2026-11-25 09:00:00', 'k9', 'TPM', ['2026-11-25'], [2]]], $acc), 'another product\'s unit never');
        self::assertSame([], DeliveryEstimates::reconcile($excess, [['2026-11-25 09:00:00', 'k9', 'TPL', ['2026-11-25'], [5]]], $acc), 'another account\'s unit never');
        $same = DeliveryEstimates::reconcile($excess, array_reverse($parcels), $acc);
        self::assertSame(DeliveryEstimates::reconcile($excess, $parcels, $acc), $same, 'the same whatever the rows\' order (H6)');
    }

    /** A planner fixture: one Tracked 48 day of 10 labels (6 Vape and Go, 2 Electrofag, 1 Hayati, 1 held), the first bill charging $qty of them. */
    private static function plannerDay(int $qty, array $more = []): array
    {
        $dest = static fn (string $d, ?int $ch = null, ?int $party = null, ?string $reason = null, ?string $ref = null): array => ['dest' => $d, 'channel_id' => $ch,
            'order_ref' => $ref, 'parcel_ref' => $ref === null ? null : 'odl:' . $ref, 'party_id' => $party, 'held_reason' => $reason];
        $labels = [];
        $ds = [...array_fill(0, 6, ['order', 1]), ...array_fill(0, 2, ['order', 2]), ['party', null, 9], ['held', null, null, 'shop_unknown']];
        foreach ($ds as $i => $d) {
            $labels[$i + 1] = ['id' => $i + 1, 'tracking_no' => sprintf('JV%09dGB', $i + 1), 'service_code' => 'TPL48HV', 'manifest_day' => '2026-11-25', 'manifest_no' => 2288,
                'weight_g' => 300, 'sales_order' => null, 'dest' => $dest($d[0], $d[1] ?? null, $d[2] ?? null, $d[3] ?? null, $d[0] === 'order' ? (string) (100 + $i) : null)];
        }
        $rows = [['invoice_id' => 7, 'row_no' => 1, 'rank' => '2026-11-30|00000000009070000001', 'service_date' => '2026-11-25', 'product_code' => 'TPL', 'qty' => $qty,
            'net' => $qty * 254, 'ref_kind' => 'none', 'ref_no' => null, 'sales_order' => null], ...$more];
        $ctx = ['main' => 1, 'main_start' => '2026-10-28', 'products' => ['TPL' => ['kind' => 'flat', 'service_code' => 'TPL48HV']], 'bands' => []];
        return [$rows, $labels, $ctx, PooledPlanner::plan($rows, $labels, $ctx)];
    }

    /** The planner's allocations as DeliveryEstimates reads them (rmAllocations): the flat label prices by row. */
    private static function flatOf(array $alloc): array
    {
        $flat = [];
        foreach ($alloc as $a) {
            if ($a['kind'] === 'label' && $a['how'] === 'flat') {
                $flat[$a['invoice_id'] . ':' . $a['row_no']][] = ['label_id' => $a['label_id'], 'dest' => $a['dest'], 'channel_id' => $a['channel_id'], 'party_id' => $a['party_id'],
                    'held_reason' => $a['held_reason'], 'how' => 'flat'];
            }
        }
        return $flat;
    }

    /** @return list<array<string, mixed>> the rows in rmRows()' shape */
    private static function asRead(array $rows): array
    {
        return array_map(static fn (array $r): array => ['invoice_id' => $r['invoice_id'], 'row_no' => $r['row_no'], 'account' => '0706703000', 'day' => $r['service_date'],
            'product' => $r['product_code'], 'qty' => $r['qty'], 'net' => $r['net'], 'rank' => $r['rank']], $rows);
    }

    public function testPartBEqualsWhatThePlannersDayLineTakesBackPerHolder(): void
    {
        foreach ([1, 4, 6, 7, 9] as $qty) {
            [$rows, , , $alloc] = self::plannerDay($qty);
            $g = DeliveryEstimates::groups(self::asRead($rows), self::flatOf($alloc), [])['0706703000|2026-11-25|TPL'];
            self::assertSame([10, $qty, 254], [$g['n'], $g['q'], $g['price']], "the group of {$qty} units");
            $b = DeliveryEstimates::partB($g, 1, '2026-10-28', '2026-11-25');
            // the planner's day line per shop holder (negative: labels priced above the units charged)
            $line = [];
            foreach ($alloc as $a) {
                if ($a['kind'] === 'day_line' && $a['dest'] === 'shop') {
                    $line[(int) $a['channel_id']] = ($line[(int) $a['channel_id']] ?? 0) - $a['pence'];
                }
            }
            ksort($line);
            self::assertSame((10 - $qty) * 254, $b['outstanding']);
            self::assertSame($line, $b['shops'], "{$qty} units: Part B per shop = what the planner's day line takes back (the split and its rounding)");
        }
    }

    public function testPartBIsNothingForACreditABilledMoreDayOrNoCharge(): void
    {
        // all charged and a credit row: nothing outstanding (the credit stays a real figure)
        [$rows, , , $alloc] = self::plannerDay(10, [['invoice_id' => 7, 'row_no' => 2, 'rank' => '2026-11-30|00000000009070000001', 'service_date' => '2026-11-25',
            'product_code' => 'TPL', 'qty' => 1, 'net' => -2500, 'ref_kind' => 'none', 'ref_no' => null, 'sales_order' => null]]);
        $g = DeliveryEstimates::groups(self::asRead($rows), self::flatOf($alloc), [])['0706703000|2026-11-25|TPL'];
        self::assertSame([10, 10, -2500], [$g['n'], $g['q'], $g['credit']], 'a credit is no unit');
        self::assertNull(DeliveryEstimates::partB($g, 1, '2026-10-28', '2026-11-25'));
        // billed more units than labels
        [$rows, , , $alloc] = self::plannerDay(12);
        self::assertNull(DeliveryEstimates::partB(DeliveryEstimates::groups(self::asRead($rows), self::flatOf($alloc), [])['0706703000|2026-11-25|TPL'], 1, '2026-10-28',
            '2026-11-25'));
        // a day whose rows wait, a day with only a credit, the main shop before its CW start
        self::assertNull(DeliveryEstimates::partB(['n' => 10, 'q' => 6, 'price' => 254, 'first' => 'x', 'wait' => 1, 'h' => ['shop|1' => 10]], 1, '2026-10-28', '2026-11-25'));
        self::assertNull(DeliveryEstimates::partB(['n' => 10, 'q' => 0, 'price' => 0, 'first' => null, 'wait' => 0, 'h' => ['shop|1' => 10]], 1, '2026-10-28', '2026-11-25'));
        self::assertSame([], DeliveryEstimates::partB(['n' => 10, 'q' => 6, 'price' => 254, 'first' => 'x', 'wait' => 0, 'h' => ['before|1' => 10]], 1, '2026-11-30',
            '2026-11-25')['shops'], 'before CW start: nothing estimated');
    }

    public function testTheFirstChargingBillSetsThePriceAsThePlanner(): void
    {
        $rows = [
            ['invoice_id' => 1, 'row_no' => 1, 'account' => 'A', 'day' => '2026-11-25', 'product' => 'TPL', 'qty' => 1, 'net' => -254, 'rank' => '2026-11-23|01'],
            ['invoice_id' => 2, 'row_no' => 1, 'account' => 'A', 'day' => '2026-11-25', 'product' => 'TPL', 'qty' => 3, 'net' => 763, 'rank' => '2026-11-30|02'],
            ['invoice_id' => 2, 'row_no' => 2, 'account' => 'A', 'day' => '2026-11-25', 'product' => 'TPL', 'qty' => 2, 'net' => 508, 'rank' => '2026-11-30|02'],
            ['invoice_id' => 3, 'row_no' => 1, 'account' => 'A', 'day' => '2026-11-25', 'product' => 'TPL', 'qty' => 4, 'net' => 2000, 'rank' => '2026-12-07|03'],
        ];
        $g = DeliveryEstimates::groups($rows, [], [])['A|2026-11-25|TPL'];
        self::assertSame(PooledPlanner::roundDiv(763 + 508, 5), $g['price'], 'the first bill WITH a charge (a credit bill sets none), its charges together');
        self::assertSame(9, $g['q']);
        self::assertSame(['A|2026-11-25|TPL'], array_keys(DeliveryEstimates::groups(array_reverse($rows), [], [])), 'the same whatever the rows\' order');
        self::assertSame($g, DeliveryEstimates::groups(array_reverse($rows), [], [])['A|2026-11-25|TPL']);
        $w = DeliveryEstimates::groups($rows, [], ['2:1' => true])['A|2026-11-25|TPL'];
        self::assertSame([1, 6], [$w['wait'], $w['q']], 'a waiting row is no unit');
    }

    public function testTheUnreadSettingAndTheUkDayOfALabel(): void
    {
        self::assertSame([['carrier' => 'royal_mail', 'shop' => 'vapebig', 'account' => '0706703000', 'from' => '2026-12-01']],
            DeliveryEstimates::unread('royal_mail:vapebig:0706703000:2026-12-01'));
        self::assertSame([], DeliveryEstimates::unread(''));
        self::assertSame([], DeliveryEstimates::unread('royal_mail:vapebig:0706703000'), 'a part not understood is left out');
        self::assertSame('2026-07-02', DeliveryEstimates::ukDayFast('2026-07-01 23:30:00.000000'), 'a label made 23:30 UTC in summer is the next UK day');
        self::assertSame('2026-12-01', DeliveryEstimates::ukDayFast('2026-12-01 23:30:00.000000'), 'in winter the same day');
        self::assertSame('2026-11-30', DeliveryEstimates::addDays('2026-12-01', -1));
        self::assertSame('2027-01-14', DeliveryEstimates::addDays('2026-12-31', 14));
    }
}
