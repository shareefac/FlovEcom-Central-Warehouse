<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Profit\OwnerDashboard;
use PHPUnit\Framework\TestCase;

/**
 * CW-1198, the Codex review of stage B, #4: the two checks of the Dashboard (PLAN 4.2) are exact. The day set must hold exactly the started
 * shops of the rows and, for each, exactly its counted calendar days (an unexpected shop, a shop not started, or a day outside the counted days
 * fails); and the waterfall is reconciled for EACH started shop as well as for the shops together (opposite errors in two shops never cancel).
 */
final class OwnerDashboardChecksTest extends TestCase
{
    /** A realProfit() row whose fields add up (real = the signed steps) unless $realOff. @return array<string, mixed> */
    private static function row(int $id, bool $started = true, ?string $countedFrom = null, int $realOff = 0): array
    {
        $f = ['goods' => 10000, 'cost' => 6000, 'delivery' => 500, 'delivery_cost' => 400, 'delivery_est' => 0, 'fees' => 50, 'gp' => 30, 'expenses' => 20, 'regular' => 100];
        $real = $f['goods'] - $f['cost'] + $f['delivery'] - $f['delivery_cost'] - $f['delivery_est'] - $f['fees'] - $f['gp'] - $f['expenses'] - $f['regular'];
        return ['shop_id' => $id, 'shop' => 'Shop ' . $id, 'started' => $started, 'counted_from' => $countedFrom, 'est_on' => false] + ($started
            ? $f + ['real' => $real + $realOff] : array_fill_keys([...array_keys($f), 'real'], null));
    }

    /** The day set of a row: its fields on the first day, zeros after. @return array<string, array<string, int>> */
    private static function days(array $row, string $from, string $to): array
    {
        $out = [];
        $zero = array_fill_keys(['goods', 'cost', 'delivery', 'delivery_cost', 'delivery_est', 'fees', 'gp', 'expenses', 'regular', 'real'], 0);
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $out[$d] = $d === $from ? array_intersect_key($row, $zero) : $zero;
        }
        return $out;
    }

    public function testTheDaySetHoldsExactlyTheStartedShopsAndTheirCountedDays(): void
    {
        $a = self::row(1);
        $b = self::row(2, true, '2026-11-03');
        $c = self::row(3, false);
        $rows = [$a, $b, $c];
        $good = [1 => self::days($a, '2026-11-01', '2026-11-05'), 2 => self::days($b, '2026-11-03', '2026-11-05')];
        self::assertSame([], OwnerDashboard::daysAgree($rows, $good, '2026-11-01', '2026-11-05'), 'the exact day set agrees');
        self::assertNotSame([], OwnerDashboard::daysAgree($rows, $good + [4 => self::days($a, '2026-11-01', '2026-11-05')], '2026-11-01', '2026-11-05'),
            'a shop the rows do not have fails');
        self::assertNotSame([], OwnerDashboard::daysAgree($rows, $good + [3 => ['2026-11-01' => array_fill_keys(['goods', 'cost', 'delivery', 'delivery_cost', 'delivery_est',
            'fees', 'gp', 'expenses', 'regular', 'real'], 0)]], '2026-11-01', '2026-11-05'), 'a shop not started fails');
        $early = $good;
        $early[2] = ['2026-11-02' => $early[2]['2026-11-03']] + $early[2];
        $early[2]['2026-11-03'] = array_map(static fn (int $v): int => 0, $early[2]['2026-11-03']);
        self::assertNotSame([], OwnerDashboard::daysAgree($rows, $early, '2026-11-01', '2026-11-05'), 'a day before the shop\'s counted days fails, even when it adds up');
        $missing = $good;
        unset($missing[1]['2026-11-04']);
        self::assertNotSame([], OwnerDashboard::daysAgree($rows, $missing, '2026-11-01', '2026-11-05'), 'a counted day missing fails');
    }

    public function testTheWaterfallIsReconciledPerShopAndTogether(): void
    {
        self::assertTrue(OwnerDashboard::waterfall([self::row(1), self::row(2)])['ok']);
        $wf = OwnerDashboard::waterfall([self::row(1, true, null, 1), self::row(2, true, null, -1)]);
        self::assertSame(array_sum(array_column($wf['steps'], 'amount')), $wf['real'], 'together the errors cancel');
        self::assertFalse($wf['ok'], 'but each started shop is reconciled on its own');
    }
}
