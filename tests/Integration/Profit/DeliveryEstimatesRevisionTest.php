<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Db;
use CW\Expenses\ExpenseViews;
use CW\Profit\DeliveryEstimateCache;
use CW\Profit\DeliveryEstimateRevision;
use CW\Profit\DeliveryEstimates;
use CW\Profit\Parcel2Go;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\HookedStatement;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\TestDb;

/**
 * DE18 (the lead's decisions of 30 Nov 2026 after the Codex review of 7ef6aadd and the production timing of it): the must-match REVISION moved
 * on in the write that makes a change effective (High 1: a Royal Mail bill made live after a page filled the row while it was "loading"; High 2:
 * the staff's Parcel2Go import filling a tracking number), the evaluation and its ended list of ONE generation, the lock taken before the
 * evaluation's snapshot (past its wait: the page without the estimate, "updating"), one UTC clock (a time still to come never served or kept),
 * the refresh every minute keeping at once unless the revision moved or the rows are 5 minutes old, distinct job locks for the refresh and the
 * nightly note (the mode read before any lock), the command line's read-only runs, health's missing table. Each shown failing on 7ef6aadd on an
 * ASSERTION first (logs/r8_red.log), then green. SYNTHETIC data only.
 */
final class DeliveryEstimatesRevisionTest extends EstTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DeliveryEstimateCache::$enabled = true;
    }

    protected function tearDown(): void
    {
        HookedStatement::$before = [];
        parent::tearDown();
    }

    /** @return array<string, int> */
    private static function counts(): array
    {
        return DeliveryEstimateCache::$counts + ['hit' => 0, 'computed' => 0, 'stored' => 0, 'waited' => 0, 'stale' => 0, 'missed' => 0];
    }

    /**
     * The next page's evaluation, the evaluations worked out for it, and 1 when it was served the kept row at once (no miss, nothing worked out).
     *
     * @return array{0: array<string, mixed>, 1: int, 2: int}
     */
    private static function next(): array
    {
        $n = DeliveryEstimates::$evaluations;
        $c = self::counts();
        $ev = self::ev();
        $d = self::counts();
        return [$ev, DeliveryEstimates::$evaluations - $n, $d['missed'] === $c['missed'] && $d['hit'] > $c['hit'] && DeliveryEstimates::$evaluations === $n ? 1 : 0];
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

    /** @return list<string> the kinds health() says now */
    private function health(): array
    {
        return array_column(DeliveryEstimates::health(self::$db, new \DateTimeImmutable($this->at, new \DateTimeZone('UTC'))), 'kind');
    }

    private function someData(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-27', '6530000002');
        self::rmOrder($this->vpg, '7101', '2000101', '2026-11-24', 'JV970007101GB');
        $this->labels([RmFixtures::label('JV970007101GB', 'TPL48HV', '2026-11-24', '2000101')]);
        $this->dpdBill([self::dpdLine('2026-11-26', '6530000001', 376)], '62400001');
    }

    /** @return array{0: int, 1: string} bin/delivery_estimates.php run as cron runs it (its own process, the real clock): the exit code and what it said */
    private static function cli(string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', "{$root}/bin/delivery_estimates.php", '--db=' . TestDb::name(), '--admin', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($p), $out];
    }

    private function p2gAccount(): int
    {
        return self::$db->insert("INSERT INTO carrier_account (carrier, account_no, name, bill_format, label_source, key_name, main_party_id, state) "
            . "VALUES ('parcel2go', 'p2g-vapeandgo', 'Parcel2Go (Vape and Go)', 'p2g_api', 'p2g_api', 'p2g_vapeandgo', ?, 'active')", [$this->rmFix['vpg_party']]);
    }

    /** A Parcel2Go label priced and booked to Vape and Go's "not on an order", its tracking number not known yet: the rows as Parcel2Go::store leaves them. */
    private function p2gShare(int $acct, int $line, string $day, int $pence, string $no): void
    {
        $inv = self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, gross_pence, "
            . "line_count, file_sha256, status, uploaded_actor, uploaded_at) VALUES ('parcel2go', 'p2g-vapeandgo', ?, ?, ?, ?, ?, ?, 0, ?, 1, ?, 'live', 'system:est_test', UTC_TIMESTAMP(6))",
            [$no, $day, $day, $day, $this->vpg, $pence, $pence, hash('sha256', $no)]);
        self::$db->exec("INSERT INTO carrier_bill_row (invoice_id, row_no, service_date, product_code, qty, net_pence, gross_pence, vat_code, ref_kind) VALUES (?, 1, ?, 'P2G', 1, ?, ?, 'S', 'none')",
            [$inv, $day, $pence, $pence]);
        self::$db->exec("INSERT INTO p2g_line (account_id, order_line_id, source, kind, parcels, paid_at, paid_day, price_state, invoice_id, first_at, updated_at) "
            . "VALUES (?, ?, 'api', 'parcel', 1, ?, ?, 'priced', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$acct, $line, $day . ' 09:00:00', $day, $inv]);
        self::$db->exec('INSERT INTO p2g_parcel (account_id, order_line_id, parcel_no) VALUES (?, ?, 1)', [$acct, $line]);
        self::$db->exec("INSERT INTO p2g_charge (invoice_id, row_no, account_id, order_line_id, kind) VALUES (?, 1, ?, ?, 'price')", [$inv, $acct, $line]);
        self::$db->exec("INSERT INTO carrier_allocation (invoice_id, row_no, kind, how, label_id, dest, channel_id, day, pence, made_at) VALUES (?, 1, 'row', 'two_parcels', NULL, 'shop', ?, ?, ?, UTC_TIMESTAMP(6))",
            [$inv, $this->vpg, $day, $pence]);
        ProfitDays::bump(self::$db, $this->vpg, $day, ['delivery_other' => $pence]);
    }

    /** Parcel2Go's "My Orders" export (the columns it needs) of these rows: [reference, created, tracking number]. @param list<list<string>> $rows */
    private function csv(array $rows): string
    {
        $dir = sys_get_temp_dir() . '/cw_est_p2g_' . bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $f = $dir . '/export.csv';
        $h = fopen($f, 'wb');
        self::assertIsResource($h);
        fputcsv($h, ['Reference', 'Created', 'Service', 'TrackingNumber'], ',', '"', '');
        foreach ($rows as [$ref, $created, $tracking]) {
            fputcsv($h, [$ref, $created, 'Royal Mail Tracked 48', $tracking], ',', '"', '');
        }
        fclose($h);
        return $f;
    }

    /**
     * E1 (High 1): a Royal Mail bill replaced: staged as "loading" (its rows and allocations written, counting nowhere), then made live. A page
     * between the two fills the kept row with the bill it replaces; the old bill allocates no label, so the stamp's index reads stay as they were.
     * The promotion moves the revision in its own transaction: the next page never gets that row; it is served what the bills say now.
     */
    public function test_e1_a_page_between_a_bill_s_staging_and_its_promotion_is_never_served_after_it(): void
    {
        $this->someData();
        $old = $this->rmBill([RmBill::line('2026-11-20', 'TPL', 1, 254, '911')], '9070004001', 'Nov 26, 2026');
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(live_label) FROM carrier_allocation WHERE invoice_id = ?', [$old]), 'the bill allocates no label');
        self::next();
        $conn = TestDb::connect();
        $conn->pdo()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [HookedStatement::class, []]);
        $between = null;
        HookedStatement::$before = ["UPDATE carrier_invoice SET status = 'live', supersedes_id" => static function () use (&$between): void {
            $between = self::next(); // the corrected file is "loading": the page fills the row with the bill it replaces
        }];
        (new RoyalMailBills($conn, $this->clock()))->replace(self::system(), $old, RmBill::page([RmBill::line('2026-11-20', 'TPL', 1, 254, '911'),
            RmBill::line('2026-11-23', 'TPL', 1, 254, '912')], ['invoice' => '9070004001', 'date' => 'Nov 26, 2026']));
        HookedStatement::$before = [];
        self::assertNotNull($between, 'a page ran between the staging and the promotion');
        self::assertSame('live', (string) self::$db->value("SELECT status FROM carrier_invoice WHERE supersedes_id = ?", [$old]), 'the corrected file made live');
        [$ev, $evals, $kept] = self::next();
        self::assertSame([1, 0], [$evals, $kept], 'the promotion moved the revision: the row filled while it was loading is never served');
        self::assertTruth($ev, 'after the promotion');
    }

    /**
     * E2 (High 2): the staff's Parcel2Go "My Orders" import fills a tracking number of a share priced already: the parcel it names is billed by
     * Parcel2Go at once (the revision moved in the import's transaction); the job's own tracking numbers from Parcel2Go's API stay the order
     * flow's (lag-allowed: served kept until the refresh).
     */
    public function test_e2_the_staff_p2g_import_moves_the_revision_and_the_api_s_tracking_stays_lag_allowed(): void
    {
        $this->someData();
        self::rmOrder($this->vpg, '7401', '2000401', '2026-11-26', 'JV970007401GB');
        self::rmOrder($this->vpg, '7402', '2000402', '2026-11-26', 'JV970007402GB');
        $acct = $this->p2gAccount();
        self::setting('delivery.p2g_from_vapeandgo', '2026-11-01');
        $this->p2gShare($acct, 150000401, '2026-11-26', 289, 'TX-401');
        $this->p2gShare($acct, 150000402, '2026-11-26', 289, 'TX-402');
        [$first] = self::next();
        self::assertNotSame('covered_p2g', self::st($first, $this->vpg, '7401'));
        self::assertNotSame('covered_p2g', self::st($first, $this->vpg, '7402'));
        // the job's tracking read from Parcel2Go's API: lag-allowed
        self::$db->transaction(static fn (Db $db): int => (int) (new \ReflectionMethod(Parcel2Go::class, 'fillTracking'))->invoke(null, $db, $acct, 150000402, ['JV970007402GB'],
            'tracking_api'));
        [$ev, $evals, $kept] = self::next();
        self::assertSame([0, 1], [$evals, $kept], 'a tracking number from the API: the kept one served until the refresh');
        self::assertSame(self::st($first, $this->vpg, '7402'), self::st($ev, $this->vpg, '7402'));
        // the staff's import: must-match
        $r = (new Parcel2Go(self::$db, $this->clock()))->import(self::system(), 'p2g_vapeandgo', $this->csv([['P2G150000401', '26/11/2026 10:00', 'JV970007401GB']]));
        self::assertSame(1, $r['tracking_filled']);
        [$ev, $evals, $kept] = self::next();
        self::assertSame([1, 0], [$evals, $kept], 'the import moved the revision: never the kept one');
        self::assertSame('covered_p2g', self::st($ev, $this->vpg, '7401'), 'its number picked up at once');
        self::assertTruth($ev, 'after the import');
    }

    /**
     * E3 (M, two generations): the refresh publishes the evaluation and its 60-day ended list as ONE generation; the drill-down shows the list
     * only with the evaluation of its generation (a page's own evaluation: the list comes with the next refresh); the refresh keeps the rows
     * only when both are of one generation.
     */
    public function test_e3_the_evaluation_and_its_ended_list_are_one_generation(): void
    {
        self::assertTrue(method_exists(DeliveryEstimates::class, 'endedList'), 'the ended list of the evaluation\'s own generation (DE18)');
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-10', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-26', '6530000002');
        $this->dpdBill([self::dpdLine('2026-11-26', '6530000002', 376)], '62400001');
        $drill = static fn (): array => ProfitDays::snapshot(self::$db, static function (): array {
            $ev = DeliveryEstimates::evaluate(self::$db);
            return [$ev, DeliveryEstimates::endedList(self::$db, $ev, null)];
        });
        [, $list] = $drill();
        self::assertNull($list, 'a page\'s own evaluation: its ended list comes with the next refresh');
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done']);
        [$ev, $list] = $drill();
        self::assertSame(['7001'], array_column($list ?? [], 'order_ref'), 'the refresh\'s list, with the evaluation of its generation');
        self::assertSame((string) $ev['generation'], (string) self::$db->value('SELECT generation FROM delivery_est_cache WHERE id = 2'));
        DeliveryEstimateCache::$enabled = false;
        self::assertSame($list, ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::exits(self::$db, DeliveryEstimates::evaluate(self::$db), null)),
            'the list as read with nothing kept');
        DeliveryEstimateCache::$enabled = true;
        // the list of another generation beside the evaluation: never shown with it; the refresh never keeps the two
        self::$db->exec('UPDATE delivery_est_cache SET generation = ? WHERE id = 2', [str_repeat('f', 32)]);
        [, $list] = $drill();
        self::assertNull($list, 'another generation\'s list: not shown');
        $this->at = '2026-11-30 12:01:00';
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done'], 'two generations: worked out again, never kept');
        [, $list] = $drill();
        self::assertSame(['7001'], array_column($list ?? [], 'order_ref'));
    }

    /**
     * E4 (M, the lock's wait): another worker holds the estimate's lock past the page's wait: Real profit is drawn WITHOUT the estimate and says
     * "updating"; nothing worked out outside the lock, nothing written. Free again, the next page works it out once (under the lock).
     */
    public function test_e4_past_the_lock_s_wait_real_profit_is_drawn_without_the_estimate(): void
    {
        self::assertTrue(method_exists(DeliveryEstimates::class, 'updating'), 'the page says the estimate is updating (DE18)');
        $this->someData();
        self::next();
        self::setting('delivery.est_close_days_dpd', 6); // a must-match change: the row no longer serves
        $holder = TestDb::connect();
        self::assertSame(1, (int) $holder->value('SELECT GET_LOCK(?, 0)', [DeliveryEstimateCache::lockName(self::$db)]));
        DeliveryEstimateCache::$lockWait = 1;
        $before = self::$db->column('SELECT CONCAT(id, stamp, generation) FROM delivery_est_cache ORDER BY id');
        $n = DeliveryEstimates::$evaluations;
        $rows = (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', null);
        self::assertTrue(DeliveryEstimates::updating(), 'the page says it is updating');
        self::assertSame(0, DeliveryEstimates::$evaluations - $n, 'never worked out outside the lock');
        $started = array_values(array_filter($rows, static fn (array $r): bool => $r['started']));
        self::assertNotSame([], $started);
        foreach ($started as $r) {
            self::assertSame([false, 0], [$r['est_on'], $r['delivery_est']], "{$r['shop']}: drawn without the estimate");
        }
        self::assertSame($before, self::$db->column('SELECT CONCAT(id, stamp, generation) FROM delivery_est_cache ORDER BY id'), 'nothing written');
        $holder->value('SELECT RELEASE_LOCK(?)', [DeliveryEstimateCache::lockName(self::$db)]);
        DeliveryEstimates::markUpdating(false); // the next request
        $rows = (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', null);
        self::assertFalse(DeliveryEstimates::updating());
        self::assertSame(1, DeliveryEstimates::$evaluations - $n, 'worked out once, under the lock');
        self::assertTrue((bool) array_values(array_filter($rows, static fn (array $r): bool => $r['started']))[0]['est_on']);
    }

    /**
     * E5 (M, the clock): one UTC clock; a row whose snapshot time is still to come (a clock stepped back) is never served nor kept by the refresh,
     * and health says the refresh is late; a row's time is its snapshot's (what the page says it was worked out at).
     */
    public function test_e5_a_row_of_a_time_still_to_come_is_never_served_or_kept(): void
    {
        $this->someData();
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done']);
        self::assertNotContains('est_refresh_late', $this->health());
        $this->at = '2026-11-30 11:50:00'; // the clock stepped back 10 minutes
        [, $evals, $kept] = self::next();
        self::assertSame([1, 0], [$evals, $kept], 'a row of a time still to come: never served');
        self::assertContains('est_refresh_late', $this->health(), 'its last run at a time still to come: late');
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done'], 'never kept');
        [$ev, $evals, $kept] = self::next();
        self::assertSame([0, 1], [$evals, $kept]);
        self::assertSame('2026-11-30 11:50:00.000000', (string) self::$db->value('SELECT made_at FROM delivery_est_cache WHERE id = 1'), 'the snapshot\'s own time');
        self::assertSame((string) self::$db->value('SELECT made_at FROM delivery_est_cache WHERE id = 1'), (string) $ev['as_of'], 'the page says when its snapshot was');
    }

    /**
     * E6 (M, 03:50): the refresh (every minute) and the nightly note keep DISTINCT job locks: a refresh running never makes the note skip, nor the
     * note the refresh; off, the refresh does nothing before taking any lock.
     */
    public function test_e6_the_refresh_and_the_note_keep_distinct_job_locks_and_off_takes_none(): void
    {
        $this->someData();
        $refresh = 'cw_job:delivery_estimates_refresh:' . TestDb::name();
        $note = 'cw_job:delivery_estimates:' . TestDb::name();
        $job = TestDb::connect();
        self::assertSame(1, (int) $job->value('SELECT GET_LOCK(?, 0)', [$refresh]));
        [, $out] = self::cli('--refresh');
        self::assertStringContainsString('another run of this job holds its lock', $out, 'a refresh running: the next one skipped');
        [, $out] = self::cli('--snapshot');
        self::assertStringContainsString('note of ', $out, 'the nightly note never skipped for a refresh');
        self::setting('delivery.est_mode', 'off');
        [$code, $out] = self::cli('--refresh');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('refresh: off', $out, 'off: nothing, before any lock');
        $job->value('SELECT RELEASE_LOCK(?)', [$refresh]);
        self::setting('delivery.est_mode', 'on');
        self::assertSame(1, (int) $job->value('SELECT GET_LOCK(?, 0)', [$note]));
        [, $out] = self::cli('--refresh');
        self::assertStringContainsString('refresh: written', $out, 'the note running: the refresh runs');
        $job->value('SELECT RELEASE_LOCK(?)', [$note]);
    }

    /**
     * E7 (M, every minute): the refresh keeps the rows at once (nothing worked out, nothing written) while they are of the same revision and
     * day and under 5 minutes old; the revision moved, or 5 minutes old: worked out again.
     */
    public function test_e7_the_every_minute_refresh_keeps_at_once_unless_the_revision_moved_or_5_minutes(): void
    {
        self::assertTrue(class_exists(DeliveryEstimateRevision::class), 'the must-match revision (DE18)');
        $this->someData();
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done']);
        $this->at = '2026-11-30 12:04:30';
        $n = DeliveryEstimates::$evaluations;
        $r = DeliveryEstimates::refresh(self::$db);
        self::assertSame(['kept', 0, 0], [$r['done'], $r['bytes'], DeliveryEstimates::$evaluations - $n], '4 min 30 s, nothing changed: kept at once');
        self::assertNotContains('est_refresh_late', $this->health());
        self::$db->transaction(static function (Db $db): void {
            DeliveryEstimateRevision::bump($db, 'test');
        });
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done'], 'the revision moved: worked out again at once');
        $this->at = '2026-11-30 12:09:29';
        self::assertSame('kept', DeliveryEstimates::refresh(self::$db)['done'], '4 min 59 s after its last write');
        $this->at = '2026-11-30 12:09:30';
        self::assertSame('written', DeliveryEstimates::refresh(self::$db)['done'], '5 minutes old: worked out again');
    }

    /** E8 (Low): --show reads a kept row when it may and never writes one; --time (and a simulated backlog) never reaches the shared rows. */
    public function test_e8_show_and_time_never_write_the_kept_rows(): void
    {
        $this->someData();
        [$code, $out] = self::cli('--show');
        self::assertSame(0, $code, $out);
        [$code, $out] = self::cli('--time', '--backlog=3');
        self::assertSame(0, $code, $out);
        self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache'), 'nothing kept by a read-only run');
        DeliveryEstimates::refresh(self::$db);
        $before = self::$db->column('SELECT CONCAT(id, stamp, generation, made_at) FROM delivery_est_cache ORDER BY id');
        self::cli('--time', '--backlog=3');
        self::cli('--show');
        self::assertSame($before, self::$db->column('SELECT CONCAT(id, stamp, generation, made_at) FROM delivery_est_cache ORDER BY id'), 'the kept rows as they were');
    }

    /**
     * F1 (the lead, after the production timing of d5c5c848 stopped: 1142 on delivery_est_revision): the timing script's memory store keeps the
     * revision in its process (as it keeps the rows): the stamp reads no revision table (one indexed single-row read probed in its place), works on a
     * schema without it, moves with the simulated revision, and writes nothing.
     */
    public function test_f1_the_memory_store_keeps_the_revision_in_its_process(): void
    {
        DeliveryEstimateCache::$memory = [];
        try {
            self::assertStringNotContainsString('delivery_est_revision', implode(' ', DeliveryEstimateCache::parts()), 'memory: no revision table read');
            $this->someData();
            self::$db->exec('RENAME TABLE delivery_est_revision TO delivery_est_revision_gone');
            try {
                $a = self::ev();
                DeliveryEstimateCache::$memoryRevision++;
                $b = self::ev();
            } finally {
                self::$db->exec('RENAME TABLE delivery_est_revision_gone TO delivery_est_revision');
            }
            self::assertFalse(DeliveryEstimates::updating());
            self::assertNotSame($a['stamp'], $b['stamp'], 'the simulated revision moves the stamp');
            self::assertSame($a['days'], $b['days']);
            self::assertSame(0, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache'), 'nothing written');
        } finally {
            DeliveryEstimateCache::$memory = null;
        }
    }

    /**
     * F2 (the lead, graceful failure): the revision unreadable on a live page (here its table missing): Real profit and one order's page are
     * drawn WITHOUT the estimate, say "updating" and log the error, never fail; the refresh fails (the command exits non-zero) and health says so.
     */
    public function test_f2_a_missing_revision_table_never_fails_a_page(): void
    {
        $logged = [];
        if (property_exists(DeliveryEstimates::class, 'log')) {
            DeliveryEstimates::$log = static function (string $m) use (&$logged): void {
                $logged[] = $m;
            };
        }
        $this->someData();
        self::$db->exec('RENAME TABLE delivery_est_revision TO delivery_est_revision_gone');
        try {
            $rows = (new ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', null);
            self::assertTrue(DeliveryEstimates::updating(), 'Real profit says the estimate is updating');
            foreach (array_filter($rows, static fn (array $r): bool => $r['started']) as $r) {
                self::assertSame([false, 0], [$r['est_on'], $r['delivery_est']], "{$r['shop']}: drawn without the estimate");
            }
            self::assertTrue(property_exists(DeliveryEstimates::class, 'log'), 'the estimate logs what it could not read');
            self::assertNotSame([], $logged, 'the error logged');
            DeliveryEstimates::markUpdating(false);
            self::assertSame([], DeliveryEstimates::ofOrder(self::$db, $this->vpg, '7002'), 'one order: no estimate, no failure');
            self::assertSame('failed', DeliveryEstimates::refresh(self::$db)['done'], 'the refresh fails');
            [$code, $out] = self::cli('--refresh');
            self::assertSame(1, $code, $out);
            self::assertStringContainsString('refresh: FAILED', $out);
            self::assertContains('est_cache_missing', $this->health(), 'health says so');
        } finally {
            self::$db->exec('RENAME TABLE delivery_est_revision_gone TO delivery_est_revision');
            if (property_exists(DeliveryEstimates::class, 'log')) {
                DeliveryEstimates::$log = null;
            }
        }
    }

    /**
     * F3 (the tester's check of R8, point 2): the nightly note waits for the estimate another run is working out: the estimate's lock held past one
     * wait (60 s), the note tries again (up to 10 minutes) and is written once the lock is free; it never gives up after one wait.
     */
    public function test_f3_the_nightly_note_waits_for_the_lock_and_is_written(): void
    {
        $this->someData();
        $holder = TestDb::connect();
        self::assertSame(1, (int) $holder->value('SELECT GET_LOCK(?, 0)', [DeliveryEstimateCache::lockName(self::$db)]));
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', "{$root}/bin/delivery_estimates.php", '--db=' . TestDb::name(), '--admin', '--snapshot'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        sleep(65); // longer than one wait of the note for the lock
        $holder->value('SELECT RELEASE_LOCK(?)', [DeliveryEstimateCache::lockName(self::$db)]);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);
        self::assertStringContainsString('note of ', $out, 'written once the lock was free');
        self::assertContains($code, [0, 1], $out);
        self::assertGreaterThan(0, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_snapshot'));
    }

    /** E9 (M, kit 0087): the estimate on and its kept rows' table or the revision's row missing: health says so. */
    public function test_e9_health_says_when_the_kept_rows_or_the_revision_are_missing(): void
    {
        self::assertNotContains('est_cache_missing', $this->health());
        self::$db->exec('RENAME TABLE delivery_est_cache TO delivery_est_cache_gone');
        try {
            self::assertContains('est_cache_missing', $this->health(), 'on, its table missing: said');
        } finally {
            self::$db->exec('RENAME TABLE delivery_est_cache_gone TO delivery_est_cache');
        }
        $rev = (int) self::$db->value('SELECT rev FROM delivery_est_revision WHERE id = 1');
        self::$db->exec('DELETE FROM delivery_est_revision');
        try {
            self::assertContains('est_cache_missing', $this->health(), 'on, the revision\'s row missing: said');
        } finally {
            self::$db->exec("INSERT INTO delivery_est_revision (id, rev, why) VALUES (1, ?, 'seeded')", [$rev]);
        }
        self::assertNotContains('est_cache_missing', $this->health());
    }
}
