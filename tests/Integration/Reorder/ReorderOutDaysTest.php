<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Reorder\DemandMath;
use CW\Reorder\ReorderList;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * "Out for N days" (CW-1303; docs/decisions.md RF4): how long a product that sells has had nothing left, from CW's own nightly stock record
 * (reorder_stock_day, 0102), for the products with nothing left now. The line keeps the FIRST day, never the number.
 */
final class ReorderOutDaysTest extends ReorderTestCase
{
    private const TODAY = '2026-12-24';

    /** @return \Closure(): \DateTimeImmutable */
    private static function at(string $utc): \Closure
    {
        return static fn (): \DateTimeImmutable => new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    /** The nightly record: every day of [$from, $to] worked out, $sku out on $out days (day => what was left, 0 or below; above 0: a low figure, not out). */
    private function record(string $from, string $to, int $sku = 0, array $out = []): void
    {
        for ($d = DemandMath::day($from); $d <= DemandMath::day($to); $d++) {
            self::$db->exec("INSERT IGNORE INTO reorder_stock_fold (stock_date, folded_at) VALUES (?, NOW(6))", [DemandMath::date($d)]);
        }
        foreach ($out as $day => $left) {
            self::$db->exec('INSERT INTO reorder_stock_day (warehouse_id, sku_id, stock_date, oos, available, folded_at) VALUES (?, ?, ?, 1, ?, NOW(6))',
                [self::warehouseId('MAIN'), $sku, $day, $left]);
        }
    }

    /** @return array<string, int> each day of [$from, $to] => $left */
    private static function days(string $from, string $to, int $left = 0): array
    {
        $out = [];
        for ($d = DemandMath::day($from); $d <= DemandMath::day($to); $d++) {
            $out[DemandMath::date($d)] = $left;
        }
        return $out;
    }

    /** What the lines say, by product. @return array<int, mixed> */
    private function said(array $skus, string $at = self::TODAY . ' 09:00:00', string $stock = 'cw'): array
    {
        $out = [];
        foreach ((new ReorderList(self::$db, $this->pos, null, self::at($at)))->lines(ReorderList::filters(['show' => 'all', 'stock' => $stock]), $skus) as $l) {
            $out[(int) $l['sku_id']] = $l['out'];
        }
        ksort($out);
        return $out;
    }

    public function testHowLongAProductHasBeenOut(): void
    {
        $s = $this->listScenario(); // A has 60; B, C, D, E have nothing
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '"2026-11-16"');
        $this->record('2026-11-16', '2026-12-23');
        $this->record('2026-12-23', '2026-12-23', $s['b'], self::days('2026-12-12', '2026-12-23')); // 12 days
        $this->record('2026-12-23', '2026-12-23', $s['c'], self::days('2026-11-16', '2026-12-23', -3)); // since the first day of the record
        $this->record('2026-12-23', '2026-12-23', $s['d'], self::days('2026-12-01', '2026-12-10') + ['2026-12-11' => 2] + self::days('2026-12-12', '2026-12-23')); // 2 left on the 11th
        $this->record('2026-12-23', '2026-12-23', $s['a'], self::days('2026-12-20', '2026-12-23')); // came back today
        self::assertSame([$s['a'] => null, $s['b'] => ['since' => '2026-12-12', 'open' => false], $s['c'] => ['since' => '2026-11-16', 'open' => true],
            $s['d'] => ['since' => '2026-12-12', 'open' => false]], $this->said([$s['a'], $s['b'], $s['c'], $s['d']]));
        // The same line tomorrow: the first day stays, so the stored line is not written again each night.
        $this->record('2026-12-24', '2026-12-24', $s['b'], ['2026-12-24' => 0]);
        self::assertSame(['since' => '2026-12-12', 'open' => false], $this->said([$s['b']], '2026-12-25 09:00:00')[$s['b']]);
        // The website-stock view says nothing about CW's own stock.
        self::assertSame([$s['b'] => null], $this->said([$s['b']], self::TODAY . ' 09:00:00', 'site'));
    }

    public function testSoldOutTodayAGapAnOldRecordAndTheLimit(): void
    {
        $s = $this->listScenario();
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '"2026-09-01"');
        $x = $this->item('legacy', 0, 'Sold out today');
        self::$db->exec('INSERT INTO reorder_demand (sku_id, computed_at, rate, rate_short, rate_long, rate_raw_30, valid_days_short, valid_days_long, excluded_anomaly, excluded_promo, excluded_oos, '
            . 'excluded_other, capped_days, units_365, monthly, detail) SELECT ?, computed_at, rate, rate_short, rate_long, rate_raw_30, valid_days_short, valid_days_long, excluded_anomaly, '
            . 'excluded_promo, excluded_oos, excluded_other, capped_days, units_365, monthly, detail FROM reorder_demand WHERE sku_id = ?', [$x, $s['a']]);
        self::$db->exec('INSERT IGNORE INTO stock_balance (warehouse_id, sku_id) VALUES (?, ?)', [self::warehouseId('MAIN'), $x]);
        $this->record('2026-09-01', '2026-12-10');
        $this->record('2026-12-12', '2026-12-23'); // the 11th was never worked out
        $this->record('2026-12-23', '2026-12-23', $s['b'], self::days('2026-12-01', '2026-12-10') + self::days('2026-12-12', '2026-12-23'));
        $this->record('2026-12-23', '2026-12-23', $s['c'], self::days('2026-09-01', '2026-12-10') + self::days('2026-12-12', '2026-12-23'));
        $said = $this->said([$s['b'], $s['d'], $x]);
        self::assertSame(['since' => '2026-12-12', 'open' => true], $said[$s['b']], 'a day that was not worked out: at least since the day after');
        self::assertSame(['since' => '2026-12-24', 'open' => false], $said[$x], 'it had some at the end of yesterday');
        self::assertNull($said[$s['d']], 'no stock record of it at all: nothing is said, never "today"');
        self::$db->exec("INSERT INTO reorder_stock_fold (stock_date, folded_at) VALUES ('2026-12-11', NOW(6))");
        self::$db->exec("INSERT INTO reorder_stock_day (warehouse_id, sku_id, stock_date, oos, available, folded_at) VALUES (?, ?, '2026-12-11', 1, 0, NOW(6))", [self::warehouseId('MAIN'), $s['c']]);
        self::assertSame(['since' => '2026-10-25', 'open' => true], $this->said([$s['c']])[$s['c']], '60 days are read, no more');
        // The record stopped the day before yesterday: nothing is said, not an old number.
        self::assertSame([$s['c'] => null, $x => null], $this->said([$s['c'], $x], '2026-12-25 09:00:00'));
        // Just after midnight in the UK, before the night's record is made: nothing either.
        self::assertSame([$s['c'] => null], $this->said([$s['c']], '2026-12-25 00:00:10'));
        // A day later found not to have been out (the record corrects itself: oos 0).
        self::$db->exec("UPDATE reorder_stock_day SET oos = 0 WHERE sku_id = ? AND stock_date = '2026-12-20'", [$s['c']]);
        self::assertSame(['since' => '2026-12-21', 'open' => false], $this->said([$s['c']])[$s['c']]);
    }

    /** No store named for CW's own record, or its stock days switched off (docs/decisions.md PG25, PG38): the stock tables are not read at all. */
    public function testSwitchedOffNothingIsReadOrSaid(): void
    {
        $s = $this->listScenario();
        $this->record('2026-11-16', '2026-12-23', $s['b'], self::days('2026-12-12', '2026-12-23'));
        foreach ([['""', '"2026-11-16"'], ['"vapeandgo"', '""']] as [$stores, $from]) {
            $this->setting('reorder.own_sales_stores', $stores);
            $this->setting('reorder.own_stock_from', $from);
            $rec = TestDb::connect();
            $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
            RecordingStatement::$sql = [];
            $l = (new ReorderList($rec, $this->pos, null, self::at(self::TODAY . ' 09:00:00')))->lines(ReorderList::filters([]), [$s['b']])[0];
            self::assertNull($l['out']);
            self::assertSame([], array_values(array_filter(RecordingStatement::$sql, static fn (string $q): bool => str_contains($q, 'reorder_stock_'))));
        }
    }
}
