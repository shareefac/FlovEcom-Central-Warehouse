<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;
use CW\Tests\Support\EstTestCase;
use CW\Tests\Support\RmBill;
use CW\Tests\Support\RmFixtures;

/**
 * The production timing of 94d9e0b (kits/estdelivery_cw1197/logs/perf_prod_94d9e0b.log: PERF STOP; 47,518 candidates; the Royal Mail read
 * widened to the age cap by the days before the reports began; 206-253 MB): each fix shown failing on 94d9e0b on an ASSERTION first
 * (logs/r5_red.log), then green. SYNTHETIC data only.
 */
final class DeliveryEstimatesPerfTest extends EstTestCase
{
    /**
     * P1: the reports begin 3 Nov (after the CW start of 28 Oct): a day before the first report was never in one, so it is no missing report.
     * The bills to 23 Nov give the read scope from 10 Nov; a parcel of 30 Oct with no label is not read. A report really missing (8 Nov) still
     * widens it.
     */
    public function test_p1_no_missing_report_before_the_reports_began(): void
    {
        self::$db->exec("DELETE FROM carrier_day_cover WHERE account_id = ? AND day < '2026-11-03'", [$this->rmAcct]);
        self::rmOrder($this->vpg, '30', '4300030', '2026-10-30', 'JV960000030GB');
        self::rmOrder($this->vpg, '23', '4300023', '2026-11-23', 'JV960000023GB');
        $this->labels([RmFixtures::label('JV960000023GB', 'TPL48HV', '2026-11-23', '4300023')]);
        $this->rmBill([RmBill::line('2026-11-23', 'TPL', 1, 254, '901')], '9070001000', 'Nov 24, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-23', $ev['accounts'][$this->rmAcct]['through']);
        self::assertSame('2026-11-10', $ev['scope']['royal_mail|' . $this->vpg], 'never widened by the days before the first report');
        self::assertSame('not read', self::st($ev, $this->vpg, '30'));
        self::assertSame(0, self::sum('2026-10-30', '2026-10-30', $this->vpg)['est']);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-08');
        self::assertSame('2026-11-05', self::ev()['scope']['royal_mail|' . $this->vpg], 'a report missing after they began widens it');
    }

    /**
     * P1: a day at or before the main shop's CW start (28 Oct) waits for no report (RoyalMailBills::waits): 26 and 28 Oct covered by no report
     * after the reports began (20 Oct) widen nothing; the first missing day after the CW start (2 Nov) does.
     */
    public function test_p1_no_missing_report_at_or_before_the_cw_start(): void
    {
        self::$db->exec("DELETE FROM carrier_day_cover WHERE account_id = ? AND day < '2026-10-20'", [$this->rmAcct]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-10-26', '2026-10-28');
        self::rmOrder($this->vpg, '23', '4310023', '2026-11-23', 'JV961000023GB');
        $this->labels([RmFixtures::label('JV961000023GB', 'TPL48HV', '2026-11-23', '4310023')]);
        $this->rmBill([RmBill::line('2026-11-23', 'TPL', 1, 254, '901')], '9070001010', 'Nov 24, 2026');
        self::assertSame('2026-11-10', self::ev()['scope']['royal_mail|' . $this->vpg]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-02');
        self::assertSame('2026-10-30', self::ev()['scope']['royal_mail|' . $this->vpg]);
    }

    /**
     * P1, the same rule where the bills end an estimate: the reports begin 6 Nov; a row of 15 Nov waits for its report and widens the read to
     * 5 Nov; a parcel of 5 Nov with no label (its days 5-8 Nov, the 5th before the first report) is ended by the bills, never estimated.
     */
    public function test_p1_a_day_before_the_reports_began_never_keeps_an_estimate(): void
    {
        self::$db->exec("DELETE FROM carrier_day_cover WHERE account_id = ? AND day < '2026-11-06'", [$this->rmAcct]);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-15');
        self::rmOrder($this->vpg, '5', '4320005', '2026-11-05', 'JV962000005GB');
        self::rmOrder($this->vpg, '23', '4320023', '2026-11-23', 'JV962000023GB');
        $this->labels([RmFixtures::label('JV962000023GB', 'TPL48HV', '2026-11-23', '4320023')]);
        $this->rmBill([RmBill::line('2026-11-15', 'TPL', 1, 254, '901'), RmBill::line('2026-11-23', 'TPL', 1, 254, '902')], '9070001020', 'Nov 24, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-05', $ev['scope']['royal_mail|' . $this->vpg], 'the waiting row of 15 Nov widens the read (15 Nov less 10 days)');
        self::assertSame('ended:no_label', self::st($ev, $this->vpg, '5'));
        self::assertSame(0, self::sum('2026-11-05', '2026-11-05', $this->vpg)['est']);
    }

    /**
     * P3: the booked excess is reached back only through parcels that can take a unit: one unit above the labels on 14 Nov (the scope starts
     * 14 Nov) and a Tracked 48 parcel with no label on every day from 20 Oct to 13 Nov: only those of 11-13 Nov can take it (the others' days
     * hold no unit), so only they join; the 11 Nov parcel takes it, the 14 Nov one keeps its estimate.
     */
    public function test_p3_the_reach_back_joins_only_parcels_that_can_take_a_unit(): void
    {
        for ($d = '2026-10-20'; $d <= '2026-11-13'; $d = DeliveryEstimates::addDays($d, 1)) {
            $n = (int) str_replace('-', '', substr($d, 5));
            self::rmOrder($this->vpg, 'b' . $n, (string) (4400000 + $n), $d, sprintf('JV97%07dGB', $n));
        }
        self::rmOrder($this->vpg, '14', '4401114', '2026-11-14', 'JV970001114GB');
        $this->labels([RmFixtures::label('JV980000001GB', 'TPL48HV', '2026-11-14', null, ['channel_code' => 'manual']),
            RmFixtures::label('JV980000002GB', 'TPL48HV', '2026-11-27', null, ['channel_code' => 'manual'])]);
        $this->rmBill([RmBill::line('2026-11-14', 'TPL', 2, 508, '901'), RmBill::line('2026-11-27', 'TPL', 1, 254, '902')], '9070001030', 'Nov 30, 2026');
        $ev = self::ev();
        self::assertSame('2026-11-14', $ev['scope']['royal_mail|' . $this->vpg]);
        self::assertSame(3, $ev['reached_back'] ?? null, 'the parcels of 11, 12 and 13 Nov only');
        self::assertSame('estimated', self::st($ev, $this->vpg, '14'), 'the 14 Nov unit is the 11 Nov parcel\'s');
        self::assertSame(254, self::sum('2026-11-14', '2026-11-14', $this->vpg)['est']);
    }

    /**
     * P2: the evaluation keeps no whole candidate set: a real parcel leaves only its key. 3,600 more real DPD parcels (billed, on their orders)
     * add well under 800 bytes each to the evaluation's peak (94d9e0b kept every candidate's row and a full entry for each).
     */
    public function test_p2_memory_does_not_grow_with_the_real_parcels(): void
    {
        self::$db->exec("UPDATE carrier_account SET state = 'off' WHERE id = ?", [$this->rmAcct]);
        $inv = self::$db->insert("INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, "
            . "gross_pence, line_count, file_sha256, uploaded_actor, uploaded_at) VALUES ('dpd', '3012002', '62990001', '2026-11-27', '2026-11-25', '2026-11-27', ?, 0, 0, 0, 0, ?, "
            . "'system:est_test', UTC_TIMESTAMP(6))", [$this->vpg, str_repeat('a', 64)]);
        $add = function (int $from, int $to) use ($inv): void {
            foreach (array_chunk(range($from, $to - 1), 400) as $chunk) {
                $o = [];
                $p = [];
                $l = [];
                foreach ($chunk as $i) {
                    $day = '2026-11-' . (25 + $i % 3);
                    $ref = (string) (700000 + $i);
                    $t = sprintf('65%08d', $i);
                    array_push($o, $this->vpg, $ref, (string) (5000000 + $i), $day . ' 09:00:00', $day);
                    array_push($p, $this->vpg, $ref, 'odl:' . $ref, $t, $day . ' 10:00:00');
                    array_push($l, $inv, $i + 1, $day, $t, $this->vpg, $ref, 'odl:' . $ref);
                }
                $n = count($chunk);
                self::$db->exec('INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, snapshot_version, first_at, updated_at) VALUES '
                    . implode(', ', array_fill(0, $n, '(?, ?, ?, ?, ?, 2000, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))')), $o);
                self::$db->exec("INSERT INTO sale_parcel (channel_id, order_ref, parcel_ref, tracking_no, carrier, service_code, service, label_at, first_at, updated_at) VALUES "
                    . implode(', ', array_fill(0, $n, "(?, ?, ?, ?, 'dpd', '12', 'DPD', ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))")), $p);
                self::$db->exec("INSERT INTO carrier_invoice_line (invoice_id, line_no, line_date, consignment, vat_code, money, cost, match_state, channel_id, order_ref, parcel_ref, "
                    . 'matched_at) VALUES ' . implode(', ', array_fill(0, $n, "(?, ?, ?, ?, 'S', JSON_OBJECT('Revenue', 376), 376, 'matched', ?, ?, ?, UTC_TIMESTAMP(6))")), $l);
            }
            // the bill's top as its lines add up (DB3)
            self::$db->exec('UPDATE carrier_invoice SET line_count = ?, net_pence = ?, gross_pence = ? WHERE id = ?', [$to, 376 * $to, 376 * $to, $inv]);
        };
        $add(0, 400);
        $m1 = self::peakOf(400);
        $add(400, 4000);
        $m2 = self::peakOf(4000);
        $per = ($m2 - $m1) / 3600;
        self::assertLessThan(800, $per, sprintf('bytes per real parcel at the peak (%d then %d bytes): only its key is kept', $m1, $m2));
    }

    /**
     * P3: the groups of the days before the scope's rows counted by the database (groupsLite(): the rates' lookback, the booked excess reached
     * back to) are exactly what groups() works out from the rows and allocations read one by one, holders apart: a fully charged day, a day
     * charged in part by two bills, another product, a credit, a row waiting for its report.
     */
    public function test_p3_groups_counted_by_the_database_are_the_same(): void
    {
        $labels = [];
        $i = 0;
        foreach ([['2026-11-20', 'TPL48HV', 3], ['2026-11-21', 'TPL48HV', 3], ['2026-11-21', 'TPM24HV', 1], ['2026-11-22', 'TPL48HV', 1]] as [$day, $svc, $n]) {
            for ($j = 0; $j < $n; $j++, $i++) {
                $t = sprintf('JV99%07dGB', $i);
                self::rmOrder($this->vpg, (string) (9900 + $i), (string) (4900000 + $i), $day, $t, $svc);
                $labels[] = RmFixtures::label($t, $svc, $day, (string) (4900000 + $i));
            }
        }
        $this->labels($labels);
        RmFixtures::uncover(self::$db, $this->rmAcct, '2026-11-22');
        $this->rmBill([RmBill::line('2026-11-20', 'TPL', 3, 762, '901'), RmBill::line('2026-11-21', 'TPL', 2, 508, '902'), RmBill::line('2026-11-21', 'TPM', 1, 338, '903'),
            RmBill::line('2026-11-22', 'TPL', 1, 254, '904'), RmBill::line('2026-11-20', 'TPL', 1, -254, '905')], '9070001040', 'Nov 23, 2026');
        $this->rmBill([RmBill::line('2026-11-21', 'TPL', 1, 254, '906')], '9070001041', 'Nov 30, 2026');
        $call = static fn (string $m, mixed ...$a): mixed => (new \ReflectionMethod(DeliveryEstimates::class, $m))->invoke(null, ...$a);
        $flat = ['TPL', 'TPM', 'TRN'];
        $read = $call('rmAllocations', self::$db, '2026-11-20', '2026-11-22');
        $full = DeliveryEstimates::groups($call('rmRows', self::$db, $flat, '2026-11-20', '2026-11-22'), $read['flat'], $read['waiting']);
        $lite = $call('groupsLite', self::$db, $flat, '2026-11-20', '2026-11-22');
        $noHolders = static fn (array $gs): array => array_map(static fn (array $g): array => array_diff_key($g, ['h' => true]), $gs);
        self::assertCount(4, $full);
        self::assertSame(1, $full['0706703000|2026-11-22|TPL']['wait'], 'the row waiting for its report');
        self::assertSame([3, 3, -254], [$full['0706703000|2026-11-20|TPL']['n'], $full['0706703000|2026-11-20|TPL']['q'], $full['0706703000|2026-11-20|TPL']['credit']]);
        self::assertSame([3, 3], [$full['0706703000|2026-11-21|TPL']['n'], $full['0706703000|2026-11-21|TPL']['q']], 'two bills charge the 21st');
        self::assertSame($noHolders($full), $noHolders($lite));
    }

    /** The evaluation's own peak (bytes above what was in use before it), its real parcels counted. */
    private static function peakOf(int $real): int
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $ev = ProfitDays::snapshot(self::$db, static fn (): array => DeliveryEstimates::evaluate(self::$db));
        $peak = memory_get_peak_usage() - $base;
        self::assertSame($real, $ev['buckets'][array_key_first($ev['buckets'])]['real'] ?? 0);
        unset($ev);
        return $peak;
    }
}
