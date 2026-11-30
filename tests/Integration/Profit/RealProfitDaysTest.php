<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Caller;
use CW\Expenses\Expenses;
use CW\Expenses\ExpenseViews;
use CW\Expenses\RegularCosts;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * CW-1198, the Codex review of the plan, round 1, HIGH 3 (PLAN 4.2, 7.3): the Dashboard's day line and its waterfall must be Real profit's
 * own figures. The canonical day set ExpenseViews::realProfitDays() holds, per shop and for EVERY calendar day of its counted days, the same
 * signed fields as a realProfit() row; summed per field it equals the row, per shop, with CW-1197's estimate off, in preview and on (both of
 * its parts), across a shop's first day (Electrofag's estimate of 30 Nov counts in no real profit), with a day that holds only an estimate,
 * a day that holds only an expense, a credit note, a negative "not on an order" day, and weekly and monthly regular costs.
 */
final class RealProfitDaysTest extends EstTestCase
{
    private const FIELDS = ['goods', 'cost', 'delivery', 'delivery_cost', 'delivery_est', 'fees', 'gp', 'expenses', 'regular', 'real'];

    private static function day(int $ch, string $day, array $f): void
    {
        self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, order_refund_ex, cost, delivery_ex, delivery_cost, delivery_other, fee_cost, fee_other) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [$ch, $day, $f['orders'] ?? 1, $f['units'] ?? 1, $f['sale_ex'] ?? 0, $f['refund'] ?? 0, $f['cost'] ?? 0,
            $f['delivery_ex'] ?? 0, $f['delivery_cost'] ?? 0, $f['delivery_other'] ?? 0, $f['fee_cost'] ?? 0, $f['fee_other'] ?? 0]);
    }

    private function fixture(): void
    {
        self::day($this->vpg, '2026-11-10', ['sale_ex' => 10000, 'cost' => 6000, 'delivery_ex' => 900, 'delivery_cost' => 700, 'delivery_other' => -150, 'fee_cost' => 120, 'fee_other' => 5]);
        self::day($this->vpg, '2026-11-11', ['sale_ex' => 5000, 'refund' => 300, 'cost' => 3500, 'delivery_ex' => 450, 'delivery_cost' => 400]);
        self::day($this->vpg, '2026-11-30', ['sale_ex' => 2500, 'cost' => 1500, 'delivery_ex' => 200]);
        self::day($this->ef, '2026-11-30', ['sale_ex' => 4000, 'cost' => 2600, 'delivery_ex' => 300]);
        self::day($this->ef, '2026-12-01', ['sale_ex' => 2000, 'cost' => 1200, 'delivery_ex' => 150, 'delivery_cost' => 120]);
        // An estimate on 12 Nov (a day with no summary row) and a billed day that gives the rate; Electrofag's estimate on 30 Nov.
        self::rmOrder($this->vpg, '60', '3500060', '2026-11-12', 'JV650000060GB', 'TPL48HV', '2026-11-13 10:00:00');
        self::rmOrder($this->vpg, '61', '3500061', '2026-11-20', 'JV650000061GB');
        self::rmOrder($this->ef, '70', '3500070', '2026-11-30', 'JV650000070GB');
        $this->labels([RmFixtures::label('JV650000061GB', 'TPL48HV', '2026-11-20', '3500061')]);
        $this->rmBill([RmBill::line('2026-11-20', 'TPL', 1, 254, '901')], '9070000120', 'Nov 23, 2026');
        // An expense on 14 Nov (a day with nothing else), a credit note on 15 Nov, an Electrofag expense on 30 Nov (before its first day).
        $x = new Expenses(self::$db);
        $sys = Caller::system('real_days_test');
        $type = (int) self::$db->value("SELECT id FROM expense_type WHERE kind = 'expense' AND name = 'Stationery and packaging'");
        $x->add($sys, ['shop' => $this->vpg, 'supplier' => 'Viking Direct', 'new_supplier' => true, 'type' => $type, 'invoice_date' => '2026-11-14', 'invoice_no' => 'A1',
            'net' => '64.20', 'vat' => '12.84', 'note' => '']);
        $x->add($sys, ['shop' => $this->vpg, 'supplier' => 'Viking Direct Credit', 'new_supplier' => true, 'type' => $type, 'invoice_date' => '2026-11-15', 'invoice_no' => 'C1',
            'net' => '10.00', 'vat' => '0', 'credit' => true, 'note' => '']);
        $x->add($sys, ['shop' => $this->ef, 'supplier' => 'Electro Paper', 'new_supplier' => true, 'type' => $type, 'invoice_date' => '2026-11-30', 'invoice_no' => 'E1',
            'net' => '20.00', 'vat' => '4.00', 'note' => '']);
        // Weekly and monthly regular costs, and Electrofag's from 1 Nov (it counts from its first day only).
        $rent = (int) self::$db->value("SELECT id FROM expense_type WHERE kind = 'regular' AND name = 'Rent'");
        $rc = new RegularCosts(self::$db);
        $rc->add($sys, ['name' => 'Unit 1 rent', 'shop' => $this->vpg, 'type' => $rent, 'vat' => 'inc', 'every' => 'week', 'amount' => '207.69', 'from' => '2026-11-01']);
        $rc->add($sys, ['name' => 'Lease', 'shop' => $this->vpg, 'type' => $rent, 'vat' => 'none', 'every' => 'month', 'amount' => '1000.00', 'from' => '2026-11-05']);
        $rc->add($sys, ['name' => 'EF unit', 'shop' => $this->ef, 'type' => $rent, 'vat' => 'none', 'every' => 'month', 'amount' => '300.00', 'from' => '2026-11-01']);
    }

    /** @param list<array<string, mixed>> $rows realProfit()'s rows */
    private static function assertDaysEqualRows(array $rows, array $days, string $what): void
    {
        foreach ($rows as $row) {
            $sid = (int) $row['shop_id'];
            if (!$row['started']) {
                self::assertSame([], $days[$sid] ?? [], "{$what}: {$row['shop']} has not started: no day");
                continue;
            }
            foreach (self::FIELDS as $f) {
                $sum = array_sum(array_map(static fn (array $d): int => (int) $d[$f], $days[$sid] ?? []));
                self::assertSame((int) $row[$f], $sum, "{$what}: {$row['shop']} {$f}: the days add up to the row");
            }
            // every calendar day of its counted days is a row (whatever it holds)
            $first = $row['counted_from'] ?? null;
            self::assertSame($first ?? array_key_first($days[$sid]), array_key_first($days[$sid]), "{$what}: from its first counted day");
        }
    }

    /**
     * The Codex review of stage B, #8: both parts of CW-1197's estimate, a day whose estimate is Part B ONLY (labels the bill charged fewer units
     * for, shared over the shops; no parcel of its own estimated): the day set carries it on its day and still adds up to the row.
     */
    public function testAPartBOnlyDayIsInTheDaysAsInTheRow(): void
    {
        $labels = [];
        for ($i = 0; $i < 12; $i++) {
            self::rmOrder($this->vpg, (string) (4100 + $i), (string) (1710000 + $i), '2026-11-25', sprintf('JV2100%05dGB', $i));
            $labels[] = RmFixtures::label(sprintf('JV2100%05dGB', $i), 'TPL48HV', '2026-11-25', (string) (1710000 + $i));
        }
        for ($i = 0; $i < 4; $i++) {
            self::rmOrder($this->ef, (string) (4200 + $i), (string) (6000 + $i), '2026-11-25', sprintf('JV2200%05dGB', $i));
            $labels[] = RmFixtures::label(sprintf('JV2200%05dGB', $i), 'TPL48HV', '2026-11-25', (string) (6000 + $i));
        }
        for ($i = 0; $i < 3; $i++) {
            $labels[] = RmFixtures::label(sprintf('JV2300%05dGB', $i), 'TPL48HV', '2026-11-25', '#' . (900 + $i), ['channel_code' => 'woocommerce']);
        }
        $labels[] = RmFixtures::label('JV240000000GB', 'TPL48HV', '2026-11-25', null, ['channel_code' => 'manual']);
        $this->labels($labels);
        $this->rmBill([RmBill::line('2026-11-25', 'TPL', 12, 3048, '903')], '9070000010', 'Nov 30, 2026');
        $views = new ExpenseViews(self::$db);
        [$rows, $days, $parts] = \CW\Profit\ProfitDays::snapshot(self::$db, fn (): array => [$views->realProfit('2026-11-01', '2026-11-30', null),
            $views->realProfitDays('2026-11-01', '2026-11-30', null), \CW\Profit\DeliveryEstimates::sum(\CW\Profit\DeliveryEstimates::evaluate(self::$db), '2026-11-25', '2026-11-25', $this->vpg)]);
        self::assertGreaterThan(0, $parts['part_b'], 'Part B on 25 Nov');
        self::assertSame(0, $parts['pence'], 'and no parcel of its own estimated: a Part B-only day');
        self::assertSame($parts['part_b'], (int) $days[$this->vpg]['2026-11-25']['delivery_est'], 'the day carries Part B');
        self::assertDaysEqualRows($rows, $days, 'Part B only');
    }

    public function testTheDaysEqualTheRowPerFieldInEveryEstimateMode(): void
    {
        self::assertTrue(method_exists(ExpenseViews::class, 'realProfitDays'), 'the canonical day set exists (ExpenseViews::realProfitDays)');
        $this->fixture();
        $views = new ExpenseViews(self::$db);
        foreach (['off', 'preview', 'on'] as $mode) {
            self::setting('delivery.est_mode', $mode);
            $rows = $views->realProfit('2026-11-01', '2026-11-30', null);
            $days = $views->realProfitDays('2026-11-01', '2026-11-30', null);
            self::assertDaysEqualRows($rows, $days, "November, {$mode}");
            self::assertCount(30, $days[$this->vpg], "{$mode}: every calendar day of November is a row");
            self::assertSame(6420 - 1000, (int) $days[$this->vpg]['2026-11-14']['expenses'] + (int) $days[$this->vpg]['2026-11-15']['expenses'], 'an expense-only day and a credit');
            self::assertSame(0, (int) $days[$this->vpg]['2026-11-14']['goods']);
            $est12 = (int) $days[$this->vpg]['2026-11-12']['delivery_est'];
            if ($mode === 'on') {
                self::assertGreaterThan(0, $est12, 'on: the estimate-only day carries its estimate');
                self::assertGreaterThan(0, (int) $rows[array_search($this->vpg, array_column($rows, 'shop_id'), true)]['delivery_est']);
            } else {
                self::assertSame(0, $est12, "{$mode}: no estimate in the figures");
            }
            self::assertSame(-150, (int) $days[$this->vpg]['2026-11-10']['delivery_cost'] - 700, 'a negative "not on an order" day');
            // Across Electrofag's first day: its 30 Nov (sales, expense, estimate) counts in no real profit.
            $rows2 = $views->realProfit('2026-11-30', '2026-12-01', null);
            $days2 = $views->realProfitDays('2026-11-30', '2026-12-01', null);
            self::assertDaysEqualRows($rows2, $days2, "30 Nov - 1 Dec, {$mode}");
            self::assertSame(['2026-12-01'], array_keys($days2[$this->ef]), 'Electrofag counts from 1 Dec only');
            self::assertSame(['2026-11-30', '2026-12-01'], array_keys($days2[$this->vpg]));
            // One shop asked for: only its days.
            self::assertSame([$this->vpg], array_keys($views->realProfitDays('2026-11-01', '2026-11-30', $this->vpg)));
        }
    }
}
