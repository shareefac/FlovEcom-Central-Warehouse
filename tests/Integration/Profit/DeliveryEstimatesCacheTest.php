<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\DeliveryBills;
use CW\Profit\DeliveryEstimateCache;
use CW\Profit\DeliveryEstimates;
use CW\Profit\OrderSnapshots;
use CW\Profit\ProfitDays;
use CW\Profit\RoyalMailBills;
use CW\Tests\Support\DpdCsv;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;
use CW\Tests\Support\TestDb;

/**
 * The stamp-checked cache (docs/decisions.md DE16; PLAN 6.4's fallback, the lead's decision after the production timing of a6ade73): a page
 * reuses the last evaluation only while its own stamp (read in its own snapshot) is the same; a bill load, undo, replace, re-plan, report import,
 * new label, payment, setting or day moves the stamp and the next page works it out again; a row of another stamp is never served; one
 * evaluation at a time. Each shown failing on a6ade73 on an ASSERTION first (logs/r6_red.log), then green. SYNTHETIC data only.
 */
final class DeliveryEstimatesCacheTest extends EstTestCase
{
    protected function tearDown(): void
    {
        if (class_exists(DeliveryEstimateCache::class)) {
            DeliveryEstimateCache::$enabled = true;
            DeliveryEstimateCache::$lockWait = 15;
        }
        parent::tearDown();
    }

    /** The cache's counts (none before the cache: the deltas then stay 0, and the assertions say so). @return array<string, int> */
    private static function counts(): array
    {
        return class_exists(DeliveryEstimateCache::class) ? DeliveryEstimateCache::$counts : ['hit' => 0, 'computed' => 0, 'stored' => 0, 'waited' => 0, 'unread' => 0];
    }

    /** @return array{0: array<string, mixed>, 1: int, 2: int} the next page's evaluation, worked out (1) or reused (hit) */
    private static function next(): array
    {
        $c0 = self::counts();
        $ev = self::ev();
        $c1 = self::counts();
        return [$ev, $c1['computed'] - $c0['computed'], $c1['hit'] - $c0['hit']];
    }

    /** What a page is served is exactly what the evaluation works out right now with no cache (the figures, the statuses, the lists). */
    private static function assertTruth(array $served, string $what): void
    {
        DeliveryEstimateCache::$enabled = false;
        $truth = self::ev();
        DeliveryEstimateCache::$enabled = true;
        foreach (['days', 'parcels', 'real', 'buckets', 'part_b', 'rates', 'scope', 'accounts'] as $k) {
            self::assertSame($truth[$k], $served[$k], "{$what}: {$k} as worked out now");
        }
    }

    /**
     * A DPD order the snapshot writer stores (unpaid: paid_at null), its parcel labelled at 10:00 UTC on $day. The writer on the real clock, as in
     * production (its updated_at moves with every write: the stamp reads it); the evaluation keeps the tests' day.
     */
    private function snapshot(string $ref, string $day, ?string $paidDay, int $version): void
    {
        $at = $day . 'T10:00:00Z';
        (new OrderSnapshots(self::$db))->store($this->vpg, $ref, ['v' => 1, 'version' => $version, 'order_no' => '77' . $ref, 'status' => $paidDay === null ? 'pending' : 'completed',
            'placed_at' => $at, 'paid_at' => $paidDay === null ? null : $paidDay . 'T09:00:00Z', 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
            'lines' => [['line_id' => '9' . $ref, 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0, 'free' => false]],
            'delivery' => ['method_id' => '5', 'method' => 'Delivery', 'charged_inc' => 499, 'refund_inc' => 0], 'order_refund_inc' => 0, 'grand_inc' => 1699,
            'parcels' => [['parcel_ref' => 'odl:' . $ref, 'tracking_no' => '659' . $ref, 'carrier' => 'dpd', 'service_code' => '12', 'service' => 'DPD', 'status' => 'generated',
            'label_at' => $day . 'T10:30:00Z', 'shipped_at' => null, 'manual' => false, 'partial' => false]]], 'api');
    }

    /** C1: the same data, the same evaluation: the second page reuses the first's (one evaluation worked out), the row names the snapshot's stamp. */
    public function test_c1_the_same_data_reuses_the_evaluation(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        self::rmOrder($this->vpg, '7101', '2000101', '2026-11-26', 'JV970007101GB');
        $this->dpdBill([self::dpdLine('2026-11-20', '6530000001', 376)], '62400001');
        [$e1, $computed, $hit] = self::next();
        self::assertSame([1, 0], [$computed, $hit], 'the first page works it out');
        [$e2, $computed, $hit] = self::next();
        self::assertSame([0, 1], [$computed, $hit], 'the next page with the same data reuses it');
        foreach (['days', 'parcels', 'real', 'buckets', 'part_b', 'rates', 'scope'] as $k) {
            self::assertSame($e1[$k], $e2[$k], $k);
        }
        self::assertSame($e2['stamp'], (string) self::$db->value('SELECT stamp FROM delivery_est_cache WHERE id = 1'));
        self::assertNotSame($e1['serial'], $e2['serial'], 'each page its own snapshot');
    }

    /**
     * C2: every write the evaluation reads moves the stamp: a bill load, its replacement, its undo, a payment, a parcel removed, a report import,
     * a new label, a re-plan, a setting, the day: each next page works it out again, and what it is served is what the evaluation gives now.
     */
    public function test_c2_every_change_moves_the_stamp_and_the_next_page_works_it_out(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-26', '6530000002');
        self::rmOrder($this->vpg, '7101', '2000101', '2026-11-24', 'JV970007101GB');
        self::rmOrder($this->vpg, '7102', '2000102', '2026-11-25', 'JV970007102GB');
        self::rmOrder($this->vpg, '7103', '2000103', '2026-11-26', 'JV970007103GB');
        // a label of 24 Nov whose CW parcel is not there yet (its order comes later)
        $this->labels([RmFixtures::label('JV970007101GB', 'TPL48HV', '2026-11-24', '2000101'), RmFixtures::label('JV970007104GB', 'TPL48HV', '2026-11-24', '2000104')]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-26');
        [$ev] = self::next();
        $stamps = [$ev['stamp']];
        $step = function (string $what, \Closure $change) use (&$stamps): array {
            $change();
            [$ev, $computed, $hit] = self::next();
            self::assertSame([1, 0], [$computed, $hit], "{$what}: the next page works the evaluation out again");
            self::assertNotContains($ev['stamp'], $stamps, "{$what}: a stamp never seen before");
            $stamps[] = $ev['stamp'];
            self::assertTruth($ev, $what);
            return $ev;
        };
        $bill = 0;
        $ev = $step('a DPD bill loaded', function () use (&$bill): void {
            $bill = $this->dpdBill([self::dpdLine('2026-11-26', '6530000001', 376)], '62400001');
        });
        self::assertSame('real', self::st($ev, $this->vpg, '7001'));
        $ev = $step('the bill replaced by a corrected file', function () use (&$bill): void {
            $bill = (int) (new DeliveryBills(self::$db, $this->clock()))->replace(self::system(), $bill, DpdCsv::file([self::dpdLine('2026-11-26', '6530000002', 376)],
                ['invoice' => '62400001']))['invoice_id'];
        });
        self::assertSame('real', self::st($ev, $this->vpg, '7002'));
        $ev = $step('the bill undone', function () use (&$bill): void {
            (new DeliveryBills(self::$db, $this->clock()))->undo(self::system(), $bill);
        });
        self::assertContains(self::st($ev, $this->vpg, '7002'), [...DeliveryEstimates::ESTIMATED, 'no_rate'], 'its postage left the profit (no DPD price left)');
        $this->snapshot('7201', '2026-11-27', null, 1);
        $ev = $step('an order paid (the snapshot writer)', function (): void {
            $this->snapshot('7201', '2026-11-27', '2026-11-27', 2);
        });
        self::assertContains(self::st($ev, $this->vpg, '7201'), [...DeliveryEstimates::ESTIMATED, 'no_rate'], 'paid: a candidate (no DPD price live: none yet)');
        $ev = $step('its parcel gone from a newer snapshot', function (): void {
            $at = '2026-11-27T10:00:00Z';
            (new OrderSnapshots(self::$db))->store($this->vpg, '7201', ['v' => 1, 'version' => 3, 'order_no' => '777201', 'status' => 'completed',
                'placed_at' => $at, 'paid_at' => '2026-11-27T09:00:00Z', 'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null,
                'lines' => [['line_id' => '97201', 'variant_id' => '40123', 'qty' => 1, 'price_inc' => 1200, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
                'free' => false]], 'delivery' => ['method_id' => '5', 'method' => 'Delivery', 'charged_inc' => 499, 'refund_inc' => 0], 'order_refund_inc' => 0,
                'grand_inc' => 1699, 'parcels' => []], 'api');
        });
        self::assertSame('not read', self::st($ev, $this->vpg, '7201'));
        $ev = $step('a new label of a parcel', function (): void {
            $this->labels([RmFixtures::label('JV970007102GB', 'TPL48HV', '2026-11-25', '2000102')]);
        });
        self::assertNotNull(self::parcel($ev, $this->vpg, '7102')['label'], 'its label read');
        $ev = $step('a Royal Mail bill and its plan', function (): void {
            $this->rmBill([RmBill::line('2026-11-24', 'TPL', 2, 508, '901'), RmBill::line('2026-11-25', 'TPL', 1, 254, '902'), RmBill::line('2026-11-26', 'TPL', 1, 254, '903')],
                '9070002001', 'Nov 26, 2026');
        });
        self::assertSame(['real', 'real'], [self::st($ev, $this->vpg, '7101'), self::st($ev, $this->vpg, '7102')]);
        self::assertTrue(self::parcel($ev, $this->vpg, '7103')['waiting_report'], 'its day waits for its report');
        $step('a report imported (its day planned)', function (): void {
            RmFixtures::report(new RoyalMailBills(self::$db, $this->clock()), self::system(), $this->rmAcct, [RmFixtures::label('JV970007103GB', 'TPL48HV', '2026-11-26',
                '2000103')], '2026-11-26', '2026-11-26');
        });
        $step('the order of the 24 Nov label arrives', function (): void {
            self::rmOrder($this->vpg, '7104', '2000104', '2026-11-24', 'JV970007104GB');
        });
        $step('a re-plan', function (): void {
            (new RoyalMailBills(self::$db, $this->clock()))->replan(self::system(), $this->rmAcct);
        });
        $step('a setting of the estimate', function (): void {
            self::setting('delivery.est_close_days_dpd', 3);
        });
        $step('the next day', function (): void {
            $this->at = '2026-12-01 12:00:00';
        });
        [, $computed, $hit] = self::next();
        self::assertSame([0, 1], [$computed, $hit], 'and nothing changed: reused');
    }

    /** C3: a row of another stamp, a row whose body names another stamp, a body that cannot be read: never served, the evaluation worked out. */
    public function test_c3_a_row_of_another_stamp_is_never_served(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        [$ev, $computed] = self::next();
        self::assertSame(1, $computed, 'the first page works it out and keeps it');
        $stamp = (string) $ev['stamp'];
        $fake = $ev;
        $fake['days'] = [$this->vpg => ['2026-11-26' => ['dpd' => [99, 999999]]]];
        $tamper = [
            'another stamp' => [str_repeat('0', 64), DeliveryEstimateCache::encode($fake, str_repeat('0', 64))],
            'this stamp, a body of another' => [$stamp, DeliveryEstimateCache::encode($fake, str_repeat('1', 64))],
            'this stamp, a body not readable' => [$stamp, 'not a body'],
        ];
        foreach ($tamper as $what => [$s, $body]) {
            self::$db->exec('UPDATE delivery_est_cache SET stamp = ?, body = ?, bytes = ? WHERE id = 1', [$s, $body, strlen($body)]);
            [$served, $computed, $hit] = self::next();
            self::assertSame([1, 0], [$computed, $hit], "{$what}: worked out again");
            self::assertNotSame($fake['days'], $served['days'], "{$what}: never the row's figures");
            self::assertTruth($served, $what);
        }
    }

    /**
     * C4: one evaluation at a time. A page whose snapshot began before another worker wrote the row for the same stamp takes the lock, reads the row
     * as it is now and reuses it (one evaluation worked out for two pages); while another worker holds the lock past the wait, a page works its
     * figure out (the right one) and writes nothing.
     */
    public function test_c4_one_evaluation_at_a_time(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-26', '6530000001');
        $a = TestDb::connect();
        $b = TestDb::connect();
        $c0 = self::counts();
        [$ea, $eb] = ProfitDays::snapshot($a, static function () use ($a, $b): array {
            $eb = ProfitDays::snapshot($b, static fn (): array => DeliveryEstimates::evaluate($b));
            return [DeliveryEstimates::evaluate($a), $eb];
        });
        $c1 = self::counts();
        self::assertSame([1, 1, 1], [$c1['computed'] - $c0['computed'], $c1['hit'] - $c0['hit'], $c1['stored'] - $c0['stored']], 'worked out once, reused once');
        self::assertSame($eb['days'], $ea['days']);
        // another worker holds the lock: the page waits, works it out and writes nothing
        self::setting('delivery.est_close_days_dpd', 6);
        $holder = TestDb::connect();
        self::assertSame(1, (int) $holder->value('SELECT GET_LOCK(?, 0)', ['cw_delivery_est.' . TestDb::name()]));
        DeliveryEstimateCache::$lockWait = 1;
        $before = (string) self::$db->value('SELECT stamp FROM delivery_est_cache WHERE id = 1');
        $c0 = self::counts();
        [$ev] = self::next();
        $c1 = self::counts();
        self::assertSame([1, 1, 0], [$c1['waited'] - $c0['waited'], $c1['computed'] - $c0['computed'], $c1['stored'] - $c0['stored']]);
        self::assertSame($before, (string) self::$db->value('SELECT stamp FROM delivery_est_cache WHERE id = 1'), 'nothing written without the lock');
        self::assertTruth($ev, 'without the lock');
        $holder->value('SELECT RELEASE_LOCK(?)', ['cw_delivery_est.' . TestDb::name()]);
        [, $computed] = self::next();
        self::assertSame(1, $computed);
        self::assertSame(1, (int) self::$db->value('SELECT COUNT(*) FROM delivery_est_cache WHERE id = 1 AND stamp <> ?', [$before]), 'written once the lock is free');
    }

    /**
     * C6: the stamp reads a parcel's row by its key and updated_at: every statement of the code that writes sale_parcel sets updated_at (a new
     * writer that does not would leave the cache's stamp still: this test stops it).
     */
    public function test_c6_every_writer_of_a_parcel_sets_updated_at(): void
    {
        $writes = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS)) as $f) {
            $code = str_ends_with((string) $f, '.php') ? (string) file_get_contents((string) $f) : '';
            if (preg_match_all('/(UPDATE|INSERT INTO|REPLACE INTO) sale_parcel\b[^;]*;|upsert\(\$db, \'sale_parcel\'[^;]*;/', $code, $m) > 0) {
                foreach ($m[0] as $w) {
                    $writes[] = [basename((string) $f), $w, $code];
                }
            }
        }
        self::assertCount(2, $writes, 'the snapshot upsert and the removal: a new writer is checked here first');
        foreach ($writes as [$file, $w, $code]) {
            if (str_starts_with($w, 'upsert(')) {
                // the rows it writes carry updated_at and the upsert leaves only the key and first_at as they were
                self::assertStringNotContainsString("'updated_at'", $w, "{$file}: the upsert keeps updated_at");
                self::assertStringContainsString("'first_at' => \$now, 'updated_at' => \$now", $code, "{$file}: the parcel rows carry updated_at");
            } else {
                self::assertStringContainsString('updated_at = ', $w, "{$file}: {$w}");
            }
        }
    }

    /** C5: the 60-day ended list is read once for every shop and kept with the evaluation's stamp; a shop's list is its part of it. */
    public function test_c5_the_ended_list_is_kept_with_the_stamp(): void
    {
        self::dpdOrder($this->vpg, '7001', '2000001', '2026-11-10', '6530000001');
        self::dpdOrder($this->vpg, '7002', '2000002', '2026-11-26', '6530000002');
        $this->dpdBill([self::dpdLine('2026-11-26', '6530000002', 376)], '62400001');
        $list = static fn (?int $s): array => ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::exits(self::$db, DeliveryEstimates::evaluate(self::$db), $s));
        $c0 = self::counts();
        $all = $list(null);
        $mine = $list($this->vpg);
        $c1 = self::counts();
        self::assertSame([2, 2], [$c1['computed'] - $c0['computed'], $c1['hit'] - $c0['hit']], 'the evaluation and the list worked out once each, then reused');
        self::assertSame(['7001'], array_column($mine, 'order_ref'));
        self::assertSame($all, $mine);
        DeliveryEstimateCache::$enabled = false;
        self::assertSame($mine, $list($this->vpg), 'what the list reads with no cache');
        self::assertSame([], $list($this->ef));
    }
}
