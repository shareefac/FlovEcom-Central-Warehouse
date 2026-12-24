<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Caller;
use CW\Reorder\DemandBuilder;
use CW\Reorder\DemandMath;
use CW\Reorder\SalesFold;
use CW\Reorder\ReorderJobs;
use CW\Tests\Support\HookStatement;
use CW\Tests\Support\RecordingStatement;
use CW\Tests\Support\TestDb;

/**
 * CW-1211 + CW-1266, the final review (Codex astra 6.3 on a4566df9, 14 Dec 2026; the lead's decisions C1-C7 in
 * final_review_14dec/FINAL_DECISIONS.md), each a test that fails on a4566df9:
 *   C1  a build checks the folds and covers the record up to ONE cutoff: a day the fold commits during the build is never used
 *   C2  reorder.own_store_silent_days can never be saved blank (every refresh would stop); reorder.own_stock_from still can (its off-switch)
 *   C3  with no store named (the undo's import-only refresh) nothing reads CW's own stock tables
 *   C4  a day of a pack mix on one variant (own units 0, warehouse units 9) keeps its 9 warehouse units in the demand
 *   C5  a store's last sale is its last day with a sale in total (as the days the demand uses), not any row above 0
 *   C6  the item page during the rollout (the last good build kept no plan): the import alone until the first complete build, never the
 *       record part-folded again
 *   C7  a named store's capped day says what it was lowered to (its warehouse units after the cap), never "lowered to 0"
 *   C8  every reorder number setting that the builds and pages read (params, engine, buyFor) can never be saved blank
 */
final class OwnSalesFinalReviewTest extends ReorderTestCase
{
    private const CLOCK = '2026-10-14 05:00:00'; // 06:00 UK (summer time): yesterday is 13 Oct

    protected function tearDown(): void
    {
        HookStatement::$hook = null;
        parent::tearDown();
    }

    private static function at(string $utc): \Closure
    {
        return static fn (): \DateTimeImmutable => new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    private function store(string $code): Caller
    {
        return $this->site($code, 'live');
    }

    private function order(Caller $site, string $ref, string $variant, int $units, string $utc): void
    {
        $ids = [];
        for ($i = 1; $i <= $units; $i++) {
            $ids[] = "{$ref}-u{$i}";
        }
        $this->ok($this->commit($site, $ref, [self::line($variant, ...$ids)]));
        self::$db->exec('UPDATE stock_ledger SET created_at = ? WHERE channel_id = ? AND order_ref = ?', [$utc, $site->channelId, $ref]);
        self::$db->exec('UPDATE reservation SET created_at = ? WHERE channel_id = ? AND order_ref = ?', [$utc, $site->channelId, $ref]);
    }

    private function t0(int $channelId, string $utc): void
    {
        self::$db->exec('INSERT INTO channel_opening (channel_id, t0_at, t0_last_order_id) VALUES (?, ?, 1)', [$channelId, $utc]);
    }

    /** The record written as the fold writes it: the days [$from, $to] folded with $rule. */
    private static function folded(string $from, string $to, int $rule = SalesFold::RULE): void
    {
        for ($d = DemandMath::day($from); $d <= DemandMath::day($to); $d++) {
            self::$db->exec('INSERT INTO reorder_fold_day (fold_date, folded_at, fold_rule) VALUES (?, NOW(6), ?) AS new ON DUPLICATE KEY UPDATE fold_rule = new.fold_rule',
                [DemandMath::date($d), $rule]);
        }
    }

    /** A record row: a store's variant on a UK day, its own units and its warehouse units as sold. */
    private static function sold(int $channelId, string $variant, string $date, int $units, int $central): void
    {
        self::$db->exec('INSERT INTO reorder_sales_day (channel_id, external_variant_id, sale_date, units, central, folded_at) VALUES (?, ?, ?, ?, ?, NOW(6))',
            [$channelId, $variant, $date, $units, $central]);
    }

    /** $units of $variant on every day of [$from, $to] (units = central: singles). */
    private static function soldEveryDay(int $channelId, string $variant, string $from, string $to, int $units = 1): void
    {
        for ($d = DemandMath::day($from); $d <= DemandMath::day($to); $d++) {
            self::sold($channelId, $variant, DemandMath::date($d), $units, $units);
        }
    }

    /**
     * C1 (Codex H3): Vape and Go named, its record and stock folded to the 12th (CW's sold-out days from 1 Oct). A build starts; right after it
     * checked the folds complete, the fold commits the 13th's sales (its stock not worked out yet). The build covers the record to the 12th, the
     * day it checked, never the 13th (whose sold-out days it could not leave out); its result says the folds it used.
     */
    public function testC1ABuildUsesTheRecordUpToTheDayItCheckedEvenWhenTheNextDayCommitsMeanwhile(): void
    {
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $x = $this->item('legacy', 1000, 'Cutoff item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->t0($vpg->channelId, '2026-10-01 09:00:00');
        for ($d = 2; $d <= 13; $d++) {
            $this->order($vpg, "v{$d}", '901', 1, sprintf('2026-10-%02d 12:00:00', $d));
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        (new SalesFold(self::$db, null, self::at('2026-10-13 05:00:00')))->run(); // the night of the 13th: the sales and stock to the 12th
        self::assertSame(['2026-10-12', '2026-10-12'], [(string) self::$db->value('SELECT MAX(fold_date) FROM reorder_fold_day'),
            (string) self::$db->value('SELECT MAX(stock_date) FROM reorder_stock_fold')]);
        $fired = false;
        HookStatement::$hook = static function (string $sql) use (&$fired): void {
            if (!$fired && str_contains($sql, 'FROM reorder_stock_fold WHERE stock_date BETWEEN')) {
                $fired = true; // the build has checked the stock days: the fold commits the 13th's sales now (its stock step comes later)
                (new SalesFold(self::$db, null, self::at(self::CLOCK)))->foldDay('2026-10-13');
            }
        };
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookStatement::class, []]);
        $b = (new DemandBuilder($rec, null, self::at(self::CLOCK)))->rebuild();
        HookStatement::$hook = null;
        self::assertTrue($fired, 'the fold committed the 13th during the build');
        self::assertSame('2026-10-13', (string) self::$db->value('SELECT MAX(fold_date) FROM reorder_fold_day'), 'the 13th is folded now, its stock is not');
        self::assertSame(['2026-10-12', '2026-10-12', '2026-10-12'], [$b['coverage']['vapeandgo']['to'], $b['folds']['sales_to'], $b['folds']['stock_to']],
            'the build used the record to the 12th, the day it checked');
        self::assertSame('2026-10-12', $b['channels']['vapeandgo']['to']);
    }

    /**
     * C2 (Codex H4): a blank reorder.own_store_silent_days was saved and then every refresh stopped (ReorderSettings::engine: bad_setting); it is
     * refused now, nothing changed. reorder.own_stock_from stays blankable: blank is its off-switch (round 3, H1), read as no day.
     */
    public function testC2TheSilentDaysCanNeverBeBlankTheStockDayCan(): void
    {
        $this->setting('reorder.own_store_silent_days', '2'); // restored by tearDown whatever happens (a blank saved here would stop the next tests' builds)
        $settings = new \CW\Settings(self::$db);
        $before = (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key = 'reorder.own_store_silent_days'");
        try {
            $settings->set(Caller::system('test'), 'reorder.own_store_silent_days', '', 'C2: a blank value is refused');
            self::fail('a blank reorder.own_store_silent_days is refused');
        } catch (\CW\CwException $e) {
            self::assertSame('bad_value', $e->errorCode);
        }
        self::assertSame($before, (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key = 'reorder.own_store_silent_days'"),
            'nothing written');
        self::assertSame(2, \CW\Reorder\ReorderSettings::engine(new \CW\Settings(self::$db))['silent_days'], 'the refresh still reads it');
        $this->setting('reorder.own_stock_from', '"2026-11-16"'); // restored by tearDown
        $settings->set(Caller::system('test'), 'reorder.own_stock_from', '', 'C2: blank is the off-switch');
        self::assertNull(\CW\Reorder\ReorderSettings::engine(new \CW\Settings(self::$db))['stock_from'], 'blank: CW\'s own sold-out days are off');
    }

    /**
     * C3 (Codex H5, the code part): the undo empties reorder.own_sales_stores and runs the forced refresh (U1): the fold, the import-only build
     * and the lines read neither reorder_stock_fold nor reorder_stock_day (an app login missing its SELECT on them still refreshes).
     */
    public function testC3WithNoStoreNamedTheRefreshReadsNoStockTable(): void
    {
        $x = $this->item('legacy', 1000, 'Import only item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->history($vpg->channelId, '2026-07-01', '2026-09-30', self::daily('901', '2026-07-01', '2026-09-30', 4));
        $this->t0($vpg->channelId, '2026-10-01 09:00:00');
        $this->order($vpg, 'v2', '901', 2, '2026-10-02 12:00:00');
        $this->setting('reorder.own_sales_stores', '""');
        $this->setting('reorder.own_stock_from', '"2026-10-01"');
        $rec = TestDb::connect();
        $rec->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class, []]);
        RecordingStatement::$sql = [];
        $r = (new ReorderJobs($rec, $this->pos, null, self::at(self::CLOCK)))->scheduled(true);
        $sql = RecordingStatement::$sql;
        self::assertTrue(is_array($r['demand']), 'the import-only build ran');
        self::assertSame(['vapeandgo' => ['from' => '2026-07-01', 'to' => '2026-09-30']], $r['demand']['channels']);
        self::assertSame([], array_values(array_filter($sql, static fn (string $s): bool => str_contains($s, 'reorder_stock_'))), 'no read of CW\'s own stock tables');
        self::assertNull($r['demand']['folds']['stock_to']);
    }

    /**
     * C4 (Codex M3): on the 13th a ten-pack of the variant is sold (+1 own unit, +10 warehouse units) and an earlier single of it is cancelled
     * (-1, -1): the day's own units are 0, its warehouse units 9. The demand works in warehouse units as sold (D7), so the 9 count; the day was
     * read away with its 0 own units. Every other day one single.
     */
    public function testC4APackMixDayKeepsItsWarehouseUnits(): void
    {
        $x = $this->item('legacy', 1000, 'Pack mix item');
        $f = $this->item('legacy', 1000, 'Filler item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->listing($vpg, 'F1', $f);
        $this->t0($vpg->channelId, '2026-10-01 09:00:00');
        self::folded('2026-10-01', '2026-10-13');
        self::soldEveryDay($vpg->channelId, '901', '2026-10-02', '2026-10-12');
        self::sold($vpg->channelId, '901', '2026-10-13', 0, 9);
        self::soldEveryDay($vpg->channelId, 'F1', '2026-10-02', '2026-10-13');
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '""');
        $b = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        self::assertSame('2026-10-13', $b['coverage']['vapeandgo']['to']);
        self::assertSame(11 + 9, (int) $this->demandOf($x)['units_365'], 'the 2nd-12th one each, the 13th its 9 warehouse units');
        $days = array_column((new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->item($x)['listings'][0]['days'], null, 'date');
        self::assertSame([9, null], [$days['2026-10-13']['q'], $days['2026-10-13']['reason']], 'the item page shows the 13th with its 9');
    }

    /**
     * C5 (Codex M4): Vape and Go sells every day to the 10th, nothing on the 11th and 12th; on the 13th one sale of A and the cancellation of an
     * earlier B: the 13th's total is 0, so the demand leaves it out as no data (G2), and its last sale is the 10th: more than
     * reorder.own_store_silent_days (2) before the 13th, so it is silent since the 10th (Home names it). It was counted as a sale on the 13th.
     */
    public function testC5TheLastSaleIsTheLastDayWithASaleInTotal(): void
    {
        $x = $this->item('legacy', 1000, 'Last sale item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->t0($vpg->channelId, '2026-10-01 09:00:00');
        self::folded('2026-10-01', '2026-10-13');
        self::soldEveryDay($vpg->channelId, '901', '2026-10-02', '2026-10-10');
        self::sold($vpg->channelId, 'A1', '2026-10-13', 1, 1);
        self::sold($vpg->channelId, 'B1', '2026-10-13', -1, -1);
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '""');
        $fold = new SalesFold(self::$db, null, self::at(self::CLOCK));
        self::assertSame([], $fold->saleDays($vpg->channelId, DemandMath::day('2026-10-11'), DemandMath::day('2026-10-13')), 'no day with a sale in total after the 10th');
        self::assertSame([$vpg->channelId => DemandMath::day('2026-10-10')], $fold->lastSales(DemandMath::day('2026-10-13')), 'the last sale: the 10th');
        $c = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->channels()[$vpg->channelId];
        self::assertSame([true, DemandMath::day('2026-10-10'), DemandMath::day('2026-10-10')], [$c['silent'], $c['silent_since'], $c['end']],
            'silent since the 10th: its days end there');
    }

    /**
     * C6 (Codex M5): the rollout. The last good build is the release before's (its result has no plan) and the record is half folded again
     * (the 2nd-7th with rule 2 and their warehouse units, the 8th-13th still rule 1 with none). The item page shows the import alone, as that
     * build did; once the folds are complete and a build has run, the build's days (the record to the 13th).
     */
    public function testC6TheItemPageShowsTheImportAloneUntilTheFirstCompleteBuild(): void
    {
        $x = $this->item('legacy', 1000, 'Rollout item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, '901', $x);
        $this->history($vpg->channelId, '2026-06-01', '2026-10-01', self::daily('901', '2026-06-01', '2026-10-01', 10));
        $this->t0($vpg->channelId, '2026-10-01 09:00:00');
        self::folded('2026-10-01', '2026-10-07');
        self::folded('2026-10-08', '2026-10-13', 1);
        self::soldEveryDay($vpg->channelId, '901', '2026-10-02', '2026-10-07', 20);
        for ($d = 8; $d <= 13; $d++) {
            self::sold($vpg->channelId, '901', sprintf('2026-10-%02d', $d), 20, 0); // rule 1: no warehouse units yet
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '""');
        self::$db->exec("DELETE FROM reorder_job WHERE job = 'demand'");
        self::$db->exec("INSERT INTO reorder_job (job, started_at, finished_at, ok_at, ms, runs, result) VALUES ('demand', NOW(6), NOW(6), NOW(6), 1, 1, "
            . "CAST('{\"items\": 1, \"channels\": {\"vapeandgo\": {\"from\": \"2026-06-01\", \"to\": \"2026-10-01\"}}}' AS JSON))"); // the release before's build
        $fold = new SalesFold(self::$db, null, self::at(self::CLOCK));
        self::assertSame('sales', $fold->incomplete(), 'the record is still being folded again');
        $item = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->item($x);
        self::assertNotNull($item);
        self::assertSame(['2026-10-01', false], [$item['listings'][0]['window_end'], isset($item['listings'][0]['warehouse_units'])], 'the import alone, as the last good build');
        self::assertSame(1230, $item['units_365'], 'the import\'s 123 days of 10 (1 Jun - 1 Oct), nothing of the record');

        self::folded('2026-10-08', '2026-10-13');
        self::$db->exec("UPDATE reorder_sales_day SET central = units WHERE sale_date BETWEEN '2026-10-08' AND '2026-10-13'");
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $item = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->item($x);
        self::assertSame(['2026-10-13', true], [$item['listings'][0]['window_end'], isset($item['listings'][0]['warehouse_units'])], 'after the first complete build: its days');
    }

    /**
     * C7 (Codex L1): ten five-packs on the 16th (50 warehouse units) of a store named for the record, capped in the listing's own units to 5
     * (G6): the day's capped quantity is 25 warehouse units, and the item page says so (the line has no single cap: its listings each have
     * their own, so it was shown as "lowered to 0").
     */
    public function testC7ACappedDayOfANamedStoreSaysItsCappedQuantity(): void
    {
        $x = $this->item('legacy', 1000, 'Ten packs item');
        $f = $this->item('legacy', 1000, 'Filler item');
        $vpg = $this->store('vapeandgo');
        $this->listing($vpg, 'P5', $x, 5);
        $this->listing($vpg, 'F1', $f);
        $this->t0($vpg->channelId, '2026-09-15 09:00:00');
        self::folded('2026-09-15', '2026-10-13');
        self::soldEveryDay($vpg->channelId, 'F1', '2026-09-16', '2026-10-13');
        self::sold($vpg->channelId, 'P5', '2026-09-16', 10, 50);
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '""');
        (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->rebuild();
        $item = (new DemandBuilder(self::$db, null, self::at(self::CLOCK)))->item($x);
        $l = $item['listings'][0];
        self::assertSame([null, 1], [$l['cap'], $l['capped']], 'a named store\'s line has no single cap; one day capped');
        $days = array_column($l['days'], null, 'date');
        self::assertSame([50, true, 25], [$days['2026-09-16']['q'], $days['2026-09-16']['capped'], $days['2026-09-16']['capped_to']],
            'sold 50 warehouse units, lowered to 25');
        self::assertNull($days['2026-09-17']['capped_to'], 'a day not capped has none');
    }

    /**
     * C8 (the lead, after C2): the same as C2 for every reorder.* number setting: a blank value made ReorderSettings::params() (every list and
     * build), engine() (every refresh) or buyFor() (Suggestions) stop with 500 bad_setting. Each is refused now (400 bad_value), nothing written.
     * Every int and decimal reorder.* setting there is is in the list (a new one must be added here); reorder.own_stock_from (a date) and the
     * store and preset lists stay blankable.
     */
    public function testC8NoReorderNumberSettingCanBeSavedBlank(): void
    {
        $keys = ['reorder.buy_for_max_days', 'reorder.buy_for_min_days', 'reorder.default_lead_days', 'reorder.default_review_days', 'reorder.default_safety_days',
            'reorder.demand_hour', 'reorder.fold_days_per_run', 'reorder.fold_refold_days', 'reorder.long_window_days', 'reorder.low_stock_bulk_max',
            'reorder.min_valid_days_long', 'reorder.min_valid_days_short', 'reorder.own_store_silent_days', 'reorder.promo_min_units', 'reorder.promo_price_drop',
            'reorder.promo_units_uplift', 'reorder.refresh_chunk_items', 'reorder.refresh_inline_max_items', 'reorder.refresh_minutes', 'reorder.round_to',
            'reorder.short_weight',
            'reorder.short_window_days', 'reorder.spike_cap_floor', 'reorder.spike_cap_multiple', 'reorder.stale_history_days'];
        self::assertSame($keys, array_map('strval', self::$db->column("SELECT setting_key FROM app_setting WHERE setting_key LIKE 'reorder.%' "
            . "AND value_type IN ('int', 'decimal') ORDER BY setting_key")), 'every reorder number setting is in the list');
        $settings = new \CW\Settings(self::$db);
        $history = static fn (): int => (int) self::$db->value("SELECT COUNT(*) FROM config_change WHERE subject_type = 'setting' AND subject_key LIKE 'reorder.%'");
        $before = $history();
        $accepted = [];
        foreach ($keys as $key) {
            $this->setting($key, (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', [$key])); // restored by tearDown
            try {
                $settings->set(Caller::system('test'), $key, '', 'C8: a blank value is refused');
                $accepted[] = $key;
            } catch (\CW\CwException $e) {
                self::assertSame('bad_value', $e->errorCode, $key);
            }
        }
        self::assertSame([], $accepted, 'none saved blank');
        self::assertSame($before, $history(), 'nothing written');
        \CW\Reorder\ReorderSettings::params($settings);
        \CW\Reorder\ReorderSettings::engine($settings);
        self::assertNotSame([], \CW\Reorder\ReorderSettings::buyFor($settings)['presets'], 'the builds, the refresh and Suggestions still read them');
    }
}
