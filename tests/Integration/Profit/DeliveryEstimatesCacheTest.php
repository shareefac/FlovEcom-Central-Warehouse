<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Expenses\ExpenseViews;
use CW\Profit\DeliveryBills;
use CW\Profit\DeliveryEstimateCache;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Profit\ProfitViews;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\DpdCsv;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\TestDb;

/**
 * The kept evaluation (docs/decisions.md DE16, DE17; the lead's decisions after the production timings of a6ade73 and 5f2fd602). The stamp holds
 * only the MUST-MATCH inputs (the bill side, the reports, the settings, the day): a change of one after a row is never served; the LAG-ALLOWED
 * writes of the order flow (orders, payments, parcels, labels from the API) keep the row serving until the refresh (at most 15 minutes); a row
 * older than that is never served and health() says the refresh is late; a warm page works out NO evaluation; the refresh runs under its job lock
 * and one at a time with the pages; the stamp reads indexes only. Each shown failing on 5f2fd602 on an ASSERTION first (logs/r7_red.log), then
 * green. SYNTHETIC data only.
 */
final class DeliveryEstimatesCacheTest extends EstTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DeliveryEstimateCache::$enabled = true;
    }

    protected function tearDown(): void
    {
        DeliveryEstimateCache::$lockWait = 15;
        parent::tearDown();
    }

    /** @return array<string, int> the kept evaluation's counts */
    private static function counts(): array
    {
        return DeliveryEstimateCache::$counts + ['hit' => 0, 'computed' => 0, 'stored' => 0, 'waited' => 0, 'stale' => 0];
    }

    /**
     * The next page's evaluation, the evaluations worked out for it, and 1 when it was served the kept row at once (DE18: a page that finds none
     * has it worked out under the lock in a snapshot of its own, then reads it: that is no kept row served).
     *
     * @return array{0: array<string, mixed>, 1: int, 2: int}
     */
    private static function next(): array
    {
        $n = DeliveryEstimates::$evaluations;
        $c = self::counts();
        $ev = self::ev();
        $d = self::counts();
        return [$ev, DeliveryEstimates::$evaluations - $n, ($d['missed'] ?? 0) === ($c['missed'] ?? 0) && $d['hit'] > $c['hit'] && DeliveryEstimates::$evaluations === $n ? 1 : 0];
    }

    /** What a page is served is exactly what the evaluation works out right now with nothing kept. */
    private static function assertTruth(array $served, string $what): void
    {
        DeliveryEstimateCache::$enabled = false;
        $truth = self::ev();
        DeliveryEstimateCache::$enabled = true;
        foreach (['days', 'parcels', 'real', 'buckets', 'part_b', 'rates', 'scope', 'accounts'] as $k) {
            self::assertSame($truth[$k], $served[$k], "{$what}: {$k} as worked out now");
        }
    }

    private static function hasRefresh(): void
    {
        self::assertTrue(method_exists(DeliveryEstimates::class, 'refresh'), 'the refresh (DE17 3, DE18: every minute)');
    }

    /** @return list<string> the kinds health() says now */
    private function health(): array
    {
        return array_column(DeliveryEstimates::health(self::$db, new \DateTimeImmutable($this->at, new \DateTimeZone('UTC'))), 'kind');
    }

    private function someData(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-27', '6530000002');
        self::dpdOrder($this->vpg, '7003', '2000003', '2026-11-10', '6530000003');
        self::rmOrder($this->vpg, '7101', '2000101', '2026-11-24', 'JV970007101GB');
        self::rmOrder($this->ef, '7102', '5502', '2026-11-25', 'JV970007102GB');
        $this->labels([RmFixtures::label('JV970007101GB', 'TPL48HV', '2026-11-24', '2000101')]);
        $this->dpdBill([self::dpdLine('2026-11-26', '6530000001', 376)], '62400001');
    }

    /**
     * D1 (DE17 6): a warm page works out NO evaluation: Real profit (all shops, a shop; this month, 30, 93 days), the Summary, by day, by shop, the
     * drill-down with its ended list, one order's estimate: each reads the kept rows ($evaluations unchanged, a row used).
     */
    public function test_d1_every_page_warm_works_out_nothing(): void
    {
        $this->someData();
        $today = '2026-11-30';
        $pages = [];
        foreach (['2026-11-01', '2026-11-01', '2026-08-30'] as $i => $from) {
            foreach ([null, $this->vpg] as $s) {
                $pages["real profit {$i} " . ($s ?? 'all')] = static fn (): mixed => (new ExpenseViews(self::$db))->realProfit($from, $today, $s, true, 'on');
            }
        }
        $pages['summary'] = static fn (): mixed => (new ProfitViews(self::$db, 'on'))->summary($today, null);
        $pages['by day'] = static fn (): mixed => ProfitDays::snapshot(self::$db, static fn (): array => [(new ProfitViews(self::$db, 'on'))->periods('2026-08-30', $today, null,
            'day'), (new ProfitViews(self::$db, 'on'))->totals('2026-08-30', $today, null)]);
        $pages['by shop'] = static fn (): mixed => (new ProfitViews(self::$db, 'on'))->breakdown('2026-11-01', $today, null, 'shop', 'profit');
        $pages['drill-down'] = static fn (): mixed => ProfitDays::snapshot(self::$db, static function () use ($today): array {
            $e = DeliveryEstimates::evaluate(self::$db);
            return [DeliveryEstimates::sum($e, '2026-11-01', $today, null), (new ExpenseViews(self::$db))->realProfit('2026-11-01', $today, null, false, 'on'),
                DeliveryEstimates::exits(self::$db, $e, null)];
        });
        $pages['one order'] = fn (): mixed => DeliveryEstimates::ofOrder(self::$db, $this->vpg, '7002');
        foreach ($pages as $fn) {
            $fn(); // the first worked out once and kept (the drill-down's ended list too)
        }
        foreach ($pages as $page => $fn) {
            $n = DeliveryEstimates::$evaluations;
            $h = self::counts()['hit'];
            $fn();
            self::assertSame(0, DeliveryEstimates::$evaluations - $n, "{$page}: no evaluation worked out");
            self::assertGreaterThanOrEqual(1, self::counts()['hit'] - $h, "{$page}: the kept row read");
        }
        self::assertSame('estimated', self::parcel(self::ev(), $this->vpg, '7002')['status'] ?? null);
        self::assertNotNull(DeliveryEstimates::workedOut(), 'when it was worked out (the pages say it)');
    }

    /**
     * D2 (DE17 1): a MUST-MATCH change after a row is never served: a DPD bill stored, replaced, undone; a DPD line matched again; a Royal Mail
     * bill; a report imported (a day taken in) and a report day taken out; a re-plan; a setting of the estimate; the next UK day: the next page
     * works the evaluation out (once) and is served exactly what it gives now. The r1 High 1 cases at once, with no job run.
     */
    public function test_d2_a_must_match_change_is_never_served(): void
    {
        $this->someData();
        self::rmOrder($this->vpg, '7103', '2000103', '2026-11-26', 'JV970007103GB');
        $this->labels([RmFixtures::label('JV970007104GB', 'TPL48HV', '2026-11-24', '2000104')]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-26');
        self::next();
        [, $evals, $hit] = self::next();
        self::assertSame([0, 1], [$evals, $hit], 'the same data: the kept one, no evaluation');
        $bill = 0;
        $steps = [
            'a DPD bill stored' => function () use (&$bill): void {
                $bill = $this->dpdBill([self::dpdLine('2026-11-27', '6530000002', 376)], '62400002');
            },
            'the bill replaced by a corrected file' => function () use (&$bill): void {
                $bill = (int) (new DeliveryBills(self::$db, $this->clock()))->replace(self::system(), $bill, DpdCsv::file([self::dpdLine('2026-11-27', '6530000002', 380)],
                    ['invoice' => '62400002']))['invoice_id'];
            },
            'the bill undone' => function () use (&$bill): void {
                (new DeliveryBills(self::$db, $this->clock()))->undo(self::system(), $bill);
            },
            'a DPD bill whose parcel is not in CW yet' => function (): void {
                $this->dpdBill([self::dpdLine('2026-11-28', '6530000009', 376)], '62400003');
            },
            'its line matched again (the parcel came after its bill)' => function (): void {
                self::dpdOrder($this->vpg, '7009', '2000009', '2026-11-28', '6530000009'); // the order alone: lag-allowed
                (new DeliveryBills(self::$db, $this->clock()))->rematch(self::system());
            },
            'a Royal Mail bill and its plan' => function (): void {
                $this->rmBill([RmBill::line('2026-11-24', 'TPL', 2, 508, '901'), RmBill::line('2026-11-26', 'TPL', 1, 254, '902')], '9070002001', 'Nov 26, 2026');
            },
            'a report imported (a day taken in)' => function (): void {
                RmFixtures::report(new RoyalMailBills(self::$db, $this->clock()), self::system(), $this->rmAcct, [RmFixtures::label('JV970007103GB', 'TPL48HV', '2026-11-26',
                    '2000103')], '2026-11-26', '2026-11-26');
            },
            'a re-plan (the order of the 24 Nov label came)' => function (): void {
                self::rmOrder($this->vpg, '7104', '2000104', '2026-11-24', 'JV970007104GB'); // the order: lag-allowed
                (new RoyalMailBills(self::$db, $this->clock()))->replan(self::system(), $this->rmAcct);
            },
            'a report day taken out' => function (): void {
                RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-20');
            },
            'a setting of the estimate' => function (): void {
                self::setting('delivery.est_close_days_dpd', 3);
            },
            'the next UK day' => function (): void {
                $this->at = '2026-12-01 00:30:00';
            },
        ];
        foreach ($steps as $what => $change) {
            $change();
            [$ev, $evals, $hit] = self::next();
            self::assertSame([1, 0], [$evals, $hit], "{$what}: never the kept one; worked out once");
            self::assertTruth($ev, $what);
        }
        [, $evals, $hit] = self::next();
        self::assertSame([0, 1], [$evals, $hit], 'then kept again');
    }

    /**
     * D3 (DE17 2): a LAG-ALLOWED change (a new order and parcel, a payment, a label from the API, a parcel removed) keeps the row serving: no
     * evaluation, the figures as they were; the refresh picks them up (the row 5 minutes old), and the pages read its row.
     */
    public function test_d3_a_lag_allowed_change_is_served_until_the_refresh(): void
    {
        $this->someData();
        [$first] = self::next();
        $changes = [
            'a new order and parcel' => fn () => self::dpdOrder($this->vpg, '7201', '2000201', '2026-11-29', '6530000201'),
            'a payment (its day moved)' => static fn () => self::$db->exec("UPDATE sale_order SET day = '2026-11-28', paid_at = '2026-11-28 09:00:00', updated_at = UTC_TIMESTAMP(6) "
                . "WHERE order_ref = '7002'"),
            'a label from the API (no report)' => fn () => $this->labels([RmFixtures::label('JV970007102GB', 'TPL48HV', '2026-11-25', '5502')]),
            'a parcel removed' => static fn () => self::$db->exec("UPDATE sale_parcel SET removed_at = UTC_TIMESTAMP(6), updated_at = UTC_TIMESTAMP(6) WHERE order_ref = '7001'"),
        ];
        foreach ($changes as $what => $change) {
            $change();
            [$ev, $evals, $hit] = self::next();
            self::assertSame([0, 1], [$evals, $hit], "{$what}: the kept one served (no evaluation)");
            self::assertSame($first['days'], $ev['days'], "{$what}: the figures as they were until the refresh");
        }
        self::hasRefresh();
        $this->at = '2026-11-30 12:05:00';
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done'], 'the refresh: the row 5 minutes old, worked out again');
        [$ev, $evals, $hit] = self::next();
        self::assertSame([0, 1], [$evals, $hit], 'the pages read the refresh\'s row');
        self::assertSame('2026-11-28', self::parcel($ev, $this->vpg, '7002')['day'], 'the payment\'s day picked up');
        self::assertSame('not read', self::st($ev, $this->vpg, '7001'), 'the parcel removed picked up');
        self::assertNotNull(self::parcel($ev, $this->ef, '7102')['label'], 'the label picked up');
        self::assertTruth($ev, 'after the refresh');
        self::assertSame('kept', DeliveryEstimates::refresh(self::$db)['done'], 'the next run within 4 minutes, nothing changed: kept');
    }

    /**
     * D4 (DE17 4): a row more than 15 minutes old (the refresh stopped) is never served: the page works it out and keeps it; health() says the
     * refresh is late (never run; then over 15 minutes since its last run), and is quiet while it runs.
     */
    public function test_d4_a_row_older_than_15_minutes_is_never_served_and_health_says_so(): void
    {
        $this->someData();
        self::next();
        self::assertContains('est_refresh_late', $this->health(), 'the refresh never ran: late');
        self::hasRefresh();
        $this->at = '2026-11-30 12:05:00';
        DeliveryEstimates::refresh(self::$db);
        self::assertNotContains('est_refresh_late', $this->health(), 'it ran');
        $this->at = '2026-11-30 12:21:00';
        $s0 = self::counts()['stale'];
        [$ev, $evals, $hit] = self::next();
        self::assertSame([1, 0], [$evals, $hit], '16 minutes old: never served, worked out');
        self::assertGreaterThanOrEqual(1, self::counts()['stale'] - $s0, 'the row found too old');
        self::assertTruth($ev, 'the stale row');
        self::assertContains('est_refresh_late', $this->health(), 'its last run over 15 minutes ago');
        [, $evals, $hit] = self::next();
        self::assertSame([0, 1], [$evals, $hit], 'the page\'s own row served meanwhile');
    }

    /**
     * D5 (DE17 3, DE18): the refresh runs under its own job's lock (another refresh holding it: skipped) and one at a time with the pages: while a page holds
     * the evaluation's lock the refresh writes nothing ("busy"); free, it writes both rows in one statement and a page reads them.
     */
    public function test_d5_the_refresh_under_its_job_lock_and_one_at_a_time_with_a_page(): void
    {
        self::hasRefresh();
        $this->someData();
        $cli = static function (): array {
            $root = dirname(__DIR__, 3);
            $p = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', "{$root}/bin/delivery_estimates.php", '--db=' . TestDb::name(), '--admin', '--refresh'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($p);
            $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($p), $out];
        };
        $job = TestDb::connect();
        self::assertSame(1, (int) $job->value('SELECT GET_LOCK(?, 0)', ['cw_job:delivery_estimates_refresh:' . TestDb::name()]));
        [$code, $out] = $cli();
        self::assertSame(0, $code);
        self::assertStringContainsString('another run of this job holds its lock', $out);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache'), 'nothing written');
        $job->value('SELECT RELEASE_LOCK(?)', ['cw_job:delivery_estimates_refresh:' . TestDb::name()]);
        [$code, $out] = $cli();
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('refresh: written', $out);
        self::assertSame(['refresh', 'refresh'], array_map('strval', self::$db->column('SELECT made_by FROM delivery_est_cache ORDER BY id')), 'both rows, by the refresh');
        // one at a time with a page: a page holds the evaluation's lock
        $holder = TestDb::connect();
        self::assertSame(1, (int) $holder->value('SELECT GET_LOCK(?, 0)', [DeliveryEstimateCache::lockName(self::$db)]));
        DeliveryEstimateCache::$lockWait = 1;
        self::setting('delivery.est_close_days_dpd', 5); // a must-match change: the rows no longer serve
        $before = self::$db->column('SELECT CONCAT(id, stamp) FROM delivery_est_cache ORDER BY id');
        self::assertSame('busy', DeliveryEstimates::refresh(self::$db)['done'], 'the refresh waits, then writes nothing');
        self::assertSame($before, self::$db->column('SELECT CONCAT(id, stamp) FROM delivery_est_cache ORDER BY id'));
        $holder->value('SELECT RELEASE_LOCK(?)', [DeliveryEstimateCache::lockName(self::$db)]);
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done']);
        [, $evals, $hit] = self::next();
        self::assertSame([0, 1], [$evals, $hit], 'a page reads the refresh\'s row');
    }

    /** D6 (DE17 1): the must-match stamp reads indexes only (the PRIMARY key's end, a unique or covering index); the config tables, a few rows. */
    public function test_d6_the_stamp_reads_indexes_only(): void
    {
        self::assertTrue(method_exists(DeliveryEstimateCache::class, 'parts'), 'the stamp read part by part');
        $this->someData();
        $this->rmBill([RmBill::line('2026-11-24', 'TPL', 1, 254, '901')], '9070002002', 'Nov 26, 2026');
        RmFixtures::report(new RoyalMailBills(self::$db, $this->clock()), self::system(), $this->rmAcct, [RmFixtures::label('JV970009101GB', 'TPL48HV', '2026-11-25', null,
            ['channel_code' => 'manual'])], '2026-11-25', '2026-11-25');
        $config = ['carrier_account', 'carrier_account_party', 'delivery_party', 'channel', 'carrier_product', 'app_setting', 'delivery_est_revision'];
        foreach (DeliveryEstimateCache::parts() as $part => $sql) {
            foreach (self::$db->all('EXPLAIN ' . $sql) as $r) {
                $table = (string) ($r['table'] ?? '');
                $extra = (string) ($r['Extra'] ?? '');
                if (str_starts_with($table, '<')) {
                    continue; // the derived table of an index read checked on its own row
                }
                if ($table === '') {
                    self::assertMatchesRegularExpression('/optimized away|No tables used/', $extra, "{$part}: {$extra}");
                    continue;
                }
                if (in_array($table, $config, true)) {
                    self::assertLessThan(100, (int) $r['rows'], "{$part}: {$table} is a few rows");
                    continue;
                }
                self::assertNotSame('ALL', $r['type'], "{$part}: {$table} read through an index");
                self::assertStringContainsString('Using index', $extra, "{$part}: {$table} from the index alone ({$r['key']})");
            }
        }
    }

    /** R6 C3, the same meaning: a row of another stamp, a body naming another stamp, a body that cannot be read: never served. */
    public function test_d7_a_row_of_another_stamp_is_never_served(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        [$ev, $evals] = self::next();
        self::assertSame(1, $evals);
        $stamp = (string) $ev['stamp'];
        $fake = $ev;
        $fake['days'] = [$this->vpg => ['2026-11-26' => ['dpd' => [99, 999999]]]];
        foreach (['another stamp' => [str_repeat('0', 64), DeliveryEstimateCache::encode($fake, str_repeat('0', 64))],
            'this stamp, a body of another' => [$stamp, DeliveryEstimateCache::encode($fake, str_repeat('1', 64))],
            'this stamp, a body not readable' => [$stamp, 'not a body']] as $what => [$s, $body]) {
            self::$db->exec('UPDATE delivery_est_cache SET stamp = ?, body = ?, bytes = ? WHERE id = 1', [$s, $body, strlen($body)]);
            [$served, $evals, $hit] = self::next();
            self::assertSame([1, 0], [$evals, $hit], "{$what}: worked out again");
            self::assertNotSame($fake['days'], $served['days'], "{$what}: never the row's figures");
            self::assertTruth($served, $what);
        }
    }

    /**
     * R6 C4 (DE18): a page that began before another wrote the row reuses it; past the lock's wait, the page is drawn without the estimate
     * ("updating"): nothing worked out outside the lock, nothing written.
     */
    public function test_d8_one_evaluation_at_a_time_between_pages(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        $a = TestDb::connect();
        $b = TestDb::connect();
        $n = DeliveryEstimates::$evaluations;
        $c0 = self::counts();
        [$ea, $eb] = ProfitDays::snapshot($a, static function () use ($a, $b): array {
            $eb = ProfitDays::snapshot($b, static fn (): array => DeliveryEstimates::evaluate($b));
            return [DeliveryEstimates::evaluate($a), $eb];
        });
        // b worked it out once (under the lock, in a snapshot of its own) and read it; a, whose snapshot began before, reads it as it is now
        self::assertSame([1, 2, 1], [DeliveryEstimates::$evaluations - $n, self::counts()['hit'] - $c0['hit'], self::counts()['stored'] - $c0['stored']]);
        self::assertSame($eb['days'], $ea['days']);
        self::setting('delivery.est_close_days_dpd', 6);
        $holder = TestDb::connect();
        self::assertSame(1, (int) $holder->value('SELECT GET_LOCK(?, 0)', [DeliveryEstimateCache::lockName(self::$db)]));
        DeliveryEstimateCache::$lockWait = 1;
        $before = (string) self::$db->value('SELECT stamp FROM delivery_est_cache WHERE id = 1');
        $c0 = self::counts();
        $n = DeliveryEstimates::$evaluations;
        $real = (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', $this->vpg, false, 'on');
        self::assertSame([0, 1, 0], [DeliveryEstimates::$evaluations - $n, self::counts()['waited'] - $c0['waited'], self::counts()['stored'] - $c0['stored']]);
        self::assertTrue(DeliveryEstimates::updating(), 'the page says it is updating');
        self::assertSame([false, 0], [$real[0]['est_on'], $real[0]['delivery_est']], 'drawn without the estimate');
        self::assertSame($before, (string) self::$db->value('SELECT stamp FROM delivery_est_cache WHERE id = 1'), 'nothing written without the lock');
        $holder->value('SELECT RELEASE_LOCK(?)', [DeliveryEstimateCache::lockName(self::$db)]);
    }

    /**
     * R6 C5 (DE18): the 60-day ended list is read once for every shop by the refresh and kept with the evaluation (one generation); a shop's list
     * is its part; the pages read it (nothing worked out).
     */
    public function test_d9_the_ended_list_is_kept_with_the_stamp(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-10', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-26', '6530000002');
        $this->dpdBill([self::dpdLine('2026-11-26', '6530000002', 376)], '62400001');
        $list = static fn (?int $s): array => ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::exits(self::$db, DeliveryEstimates::evaluate(self::$db), $s));
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done']);
        $c0 = self::counts();
        $n = DeliveryEstimates::$evaluations;
        $all = $list(null);
        $mine = $list($this->vpg);
        self::assertSame([0, 0, 4], [DeliveryEstimates::$evaluations - $n, self::counts()['computed'] - $c0['computed'], self::counts()['hit'] - $c0['hit']],
            'the evaluation and its list read, twice: nothing worked out');
        self::assertSame(['7001'], array_column($mine, 'order_ref'));
        self::assertSame($all, $mine);
        DeliveryEstimateCache::$enabled = false;
        self::assertSame($mine, $list($this->vpg), 'what the list reads with nothing kept');
    }

    /** DE17 8, DE18: the release's crons have the nightly note and the every-minute refresh (its own log), one line each, in production's and staging's files alike. */
    public function test_d10_the_two_cron_lines(): void
    {
        foreach (['production/cw-prod.cron' => ['/opt/cw-prod', 'cw_prod'], 'staging/cw-staging.cron' => ['/opt/cw-staging', 'cw_staging']] as $file => [$root, $db]) {
            $cron = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/' . $file);
            self::assertSame(2, preg_match_all('#^[^\#\n]*bin/delivery_estimates\.php#m', $cron), "{$file}: two lines");
            self::assertStringContainsString("\n* * * * *  root  cd {$root} && timeout 50 nice -n 10 php -d memory_limit=256M bin/delivery_estimates.php --db={$db} --refresh "
                . ">> /var/log/cw/delivery_estimates_refresh.log 2>&1\n", $cron);
            self::assertStringContainsString("\n50 3 * * *  root  cd {$root} && timeout 900 php -d memory_limit=512M bin/delivery_estimates.php --db={$db} --snapshot ", $cron);
        }
    }
}
