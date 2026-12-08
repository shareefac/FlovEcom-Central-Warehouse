<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Profit;

use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDayFacts;
use CW\Profit\ProfitDays;
use CW\Tests\Support\StockTestCase;

/**
 * CW-1198 (0088, docs/decisions.md OV17; the lead, 1 Dec 2026): the Dashboard's daily facts are kept by every order snapshot under its day
 * guards (the paid day, the parcels' LABEL days before and now, the chain's first order's day) and by ProfitDays::rebuild in the same
 * transaction: after each step the stored rows are exactly what the orders and parcels say (differences() = []), a follow-up labelled days
 * after the order is paid counts on its label day, and a rebuild of any day changes nothing.
 */
final class OwnerDayFactsTest extends StockTestCase
{
    private const DAYS = ['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-05', '2026-11-10'];

    protected function setUp(): void
    {
        parent::setUp();
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** @return array<string, mixed> */
    private static function sl(string $id, int $price, array $over = []): array
    {
        return $over + ['line_id' => $id, 'variant_id' => '9300009', 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => false, 'refund_inc' => 0,
            'free' => false];
    }

    /** @return array<string, mixed> */
    private static function parcel(string $ref, string $label, bool $partial = false): array
    {
        return ['parcel_ref' => $ref, 'tracking_no' => null, 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV', 'service' => 'Royal Mail Tracked 48 (2-4 Working Days)',
            'status' => 'generated', 'label_at' => $label, 'shipped_at' => null, 'manual' => false, 'partial' => $partial];
    }

    /** @return array<string, mixed> */
    private static function body(array $lines, array $over = []): array
    {
        return $over + ['v' => 1, 'version' => 1000, 'order_no' => 'VPG9300001', 'status' => 'completed', 'placed_at' => '2026-11-01T09:59:00Z', 'paid_at' => '2026-11-01T10:00:00Z',
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0,
            'grand_inc' => 0, 'parcels' => []];
    }

    private function assertWhole(int $ch, string $when): void
    {
        foreach (self::DAYS as $d) {
            self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, $d), "{$when}: {$d}");
        }
    }

    private static function fact(int $ch, string $day, string $field): int
    {
        return (int) (self::$db->value("SELECT {$field} FROM owner_day_fact WHERE channel_id = ? AND day = ?", [$ch, $day]) ?? 0);
    }

    public function testTheDailyFactsFollowEverySnapshotAndARebuildChangesNothing(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $a = $this->item('legacy');
        $this->listing($site, '9300009', $a);
        $s = new OrderSnapshots(self::$db);
        $p1 = self::parcel('odl:1', '2026-11-02T10:00:00Z');
        // 1. paid 1 Nov (UK), one parcel labelled 2 Nov
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200)], ['parcels' => [$p1]]), 'api');
        $this->assertWhole($ch, 'the first snapshot');
        self::assertSame([1, 1, 0], [self::fact($ch, '2026-11-01', 'paid'), self::fact($ch, '2026-11-01', 'counted'), self::fact($ch, '2026-11-01', 'multi_orders')]);
        // 2. a second parcel labelled 10 Nov: the order is in two parcels (its paid day) and the 10 Nov parcel a follow-up (its LABEL day)
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200)], ['version' => 1001, 'parcels' => [$p1, self::parcel('odl:2', '2026-11-10T10:00:00Z')]]), 'api');
        $this->assertWhole($ch, 'a parcel labelled nine days later');
        self::assertSame([1, 1, 0], [self::fact($ch, '2026-11-01', 'multi_orders'), self::fact($ch, '2026-11-10', 'follow_parcels'), self::fact($ch, '2026-11-02', 'follow_parcels')]);
        // 3. another order: paid 3 Nov by PayPal with a discount, sent in part
        $s->store($ch, '9300002', self::body([self::sl('9300102', 1000, ['discount_inc' => 200])], ['order_no' => 'VPG9300002', 'paid_at' => '2026-11-03T09:00:00Z',
            'gateway' => 'paypal', 'parcels' => [self::parcel('odl:3', '2026-11-03T12:00:00Z', true)]]), 'api');
        $this->assertWhole($ch, 'a part parcel and a discount');
        self::assertSame([1, 1, 200], [self::fact($ch, '2026-11-03', 'part_orders'), self::fact($ch, '2026-11-03', 'with_discount'), self::fact($ch, '2026-11-03', 'discount_inc')]);
        self::assertSame(1, (int) self::$db->value("SELECT orders FROM owner_day_way WHERE channel_id = ? AND day = '2026-11-03' AND gateway = 'paypal'", [$ch]));
        // 4. a re-send of the first order: its first order's re-send figures on ITS paid day (1 Nov); the re-send itself counts nowhere
        $s->store($ch, '9300003', self::body([self::sl('9300103', 0)], ['order_no' => 'VPG9300003', 'paid_at' => '2026-11-05T09:00:00Z', 'parent_ref' => '9300001']), 'api');
        $this->assertWhole($ch, 'a re-send');
        self::assertSame([1, 1, 0], [self::fact($ch, '2026-11-01', 'resends'), self::fact($ch, '2026-11-01', 'resent_orders'), self::fact($ch, '2026-11-05', 'paid')]);
        // 5. the first order refunded whole, its 10 Nov parcel gone
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200, ['refund_inc' => 1200])], ['version' => 1002, 'parcels' => [$p1]]), 'api');
        $this->assertWhole($ch, 'a refund and a parcel removed');
        self::assertSame([1, 0, 0], [self::fact($ch, '2026-11-01', 'refunded'), self::fact($ch, '2026-11-10', 'follow_parcels'), self::fact($ch, '2026-11-01', 'multi_orders')]);
        // 6. each day rebuilt: the same rows (the snapshots and the rebuild keep the same figures)
        $rows = static fn (): array => [self::$db->all('SELECT * FROM owner_day_fact WHERE channel_id = ? ORDER BY day', [$ch]),
            self::$db->all('SELECT * FROM owner_day_way WHERE channel_id = ? AND orders <> 0 ORDER BY day, gateway', [$ch])];
        $before = $rows();
        foreach (self::DAYS as $d) {
            ProfitDays::rebuild(self::$db, $ch, $d);
        }
        $after = $rows();
        $nonZero = static fn (array $list): array => array_values(array_filter($list, static fn (array $r): bool => array_filter(array_intersect_key($r, array_flip(OwnerDayFacts::FIELDS))) !== []));
        self::assertSame($nonZero($before[0]), $nonZero($after[0]), 'a rebuild changes no figure');
        self::assertSame($before[1], $after[1]);
        $this->assertWhole($ch, 'after the rebuild');
    }

    /** @return array{code: int, out: string} bin/rebuild_profit_days.php on the test schema (its output and error together) */
    private static function cli(string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/rebuild_profit_days.php", '--db=' . \CW\Tests\Support\TestDb::name(), ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($p);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'out' => $out];
    }

    private static function ukToday(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d');
    }

    /**
     * The final review of f2b4b0c3, Codex 6 / Fable L6 (the lead's D1): a parcel labelled on a day the shop has no trading row locks that day
     * for the facts (owner_day_lock) but never makes a profit_day row: Profit by day and its day check stay as they were.
     */
    public function testALabelDayWithNoTradingMakesNoProfitDayRow(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $a = $this->item('legacy');
        $this->listing($site, '9300009', $a);
        $s = new OrderSnapshots(self::$db);
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200)], ['parcels' => [self::parcel('odl:1', '2026-11-02T10:00:00Z'),
            self::parcel('odl:2', '2026-11-10T10:00:00Z')]]), 'api');
        self::assertSame(['2026-11-01'], array_map('strval', self::$db->column('SELECT day FROM profit_day WHERE channel_id = ? ORDER BY day', [$ch])),
            'the label days (2 and 10 Nov) have no trading row of their own');
        self::assertSame(1, self::fact($ch, '2026-11-10', 'follow_parcels'), 'the follow-up still counts on its label day');
        $this->assertWhole($ch, 'label days without trading');
        self::assertSame(['2026-11-01', '2026-11-02', '2026-11-10'], array_map('strval', self::$db->column('SELECT day FROM owner_day_lock WHERE channel_id = ? ORDER BY day', [$ch])),
            'the facts lock rows of the paid and label days');
    }

    /**
     * Codex 5 (D1): the backfill of a day takes the facts lock first; a snapshot that moves that day's facts waits for it, so it can never commit
     * between the backfill's read and its replace (here: the day has no profit_day row, the case the old FOR UPDATE left unlocked).
     */
    public function testASnapshotWaitsForTheBackfillOfItsDay(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $a = $this->item('legacy');
        $this->listing($site, '9300009', $a);
        $s = new OrderSnapshots(self::$db);
        $p1 = self::parcel('odl:1', '2026-11-02T10:00:00Z');
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200)], ['parcels' => [$p1]]), 'api');
        $other = \CW\Tests\Support\TestDb::connect();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $relabel = self::body([self::sl('9300101', 1200)], ['version' => 1001, 'parcels' => [$p1, self::parcel('odl:2', '2026-11-10T10:00:00Z')]]);
        $waited = null;
        OwnerDayFacts::$afterLock = static function () use ($other, $ch, $relabel, &$waited): void {
            try {
                (new OrderSnapshots($other))->store($ch, '9300001', $relabel, 'api');
                $waited = false;
            } catch (\Throwable $e) {
                $waited = OrderSnapshots::isBusy($e) ? true : get_class($e) . ': ' . $e->getMessage();
                if ($other->pdo()->inTransaction()) {
                    $other->pdo()->rollBack();
                }
            }
        };
        try {
            OwnerDayFacts::backfillDay(self::$db, $ch, '2026-11-10');
        } finally {
            OwnerDayFacts::$afterLock = null;
        }
        self::assertSame(true, $waited, 'the follow-up labelled 10 Nov waited for the backfill of 10 Nov (no profit_day row that day)');
        (new OrderSnapshots($other))->store($ch, '9300001', $relabel, 'api');
        self::assertSame(1, self::fact($ch, '2026-11-10', 'follow_parcels'), 'written after the backfill: nothing lost');
        $this->assertWhole($ch, 'after the backfill and the snapshot');
    }

    /**
     * Codex 9: "sold at a loss" is the loss Profit by order shows (ours, the selling shop's own goods apart), in the snapshot's delta and in the
     * rebuild alike: £5 lost on our goods and £90 made on the shop's own counts.
     */
    public function testSoldAtALossIsOursAsProfitByOrderShowsIt(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, gateway, vat_bp, units, sale_ex, cost, margin_bp, own_units, own_sale_ex, own_cost, "
            . "snapshot_version, first_at, updated_at) VALUES (?, 'L9', 'L9', '2026-11-01 10:00:00', '2026-11-01', 'globalpay', 2000, 2, 10000, 1500, 8500, 1, 9500, 500, 1, "
            . 'UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch]);
        $row = self::$db->one("SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = 'L9'", [$ch]);
        self::assertSame(1, OwnerDayFacts::ofOrder($row, [], [])['days']['2026-11-01']['at_loss'], 'the snapshot\'s delta: ours lost £5');
        self::assertSame(1, OwnerDayFacts::compute(self::$db, $ch, '2026-11-01')['day']['at_loss'], 'the rebuild: the same');
        // (a row with no lines of its own: taken away again, so the invariants after the test read the orders as they are)
        self::$db->exec("DELETE FROM sale_order WHERE channel_id = ? AND order_ref = 'L9'", [$ch]);
    }

    /**
     * Codex 11 and 24, D3: the backfill starts at the first day the facts hold anything (a follow-up's label day before any paid day); --days is
     * honoured (and then never marks whole); --check and --apply never together; --check fails on a day that differs; --unmark ends "whole".
     */
    public function testTheBackfillOptions(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        // the history as the release before wrote it: an order not paid (yet) with two parcels labelled 1 and 2 Oct (the second a follow-up on
        // 2 Oct; no trading row those days), and the first paid order on 1 Nov with its trading row
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, units, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'U1', 'U1', NULL, NULL, 2000, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)), (?, 'P1', 'P1', '2026-11-01 10:00:00', '2026-11-01', 2000, 1, 1, "
            . 'UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch, $ch]);
        foreach ([['odl:5', '2026-10-01 10:00:00'], ['odl:6', '2026-10-02 10:00:00']] as [$ref, $at]) {
            self::$db->exec("INSERT INTO sale_parcel (channel_id, order_ref, parcel_ref, carrier, label_at, first_at, updated_at) VALUES (?, 'U1', ?, 'royal_mail', ?, "
                . 'UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch, $ref, $at]);
        }
        self::$db->exec("INSERT INTO profit_day (channel_id, day, orders, units) VALUES (?, '2026-11-01', 1, 1)", [$ch]);
        $dry = self::cli('--owner-facts', '--channel=vapeandgo');
        self::assertSame(0, $dry['code'], $dry['out']);
        self::assertStringContainsString('from 2026-10-01 to ', $dry['out'], 'the history starts at the first label day');
        $today = self::ukToday();
        $three = self::cli('--owner-facts', '--days=1', '--apply');
        self::assertSame(0, $three['code'], $three['out']);
        self::assertStringContainsString("from {$today} to {$today}", $three['out'], '--days honoured');
        self::assertNull(OwnerDayFacts::ready(self::$db), 'a part of the history never marks the facts whole');
        $both = self::cli('--owner-facts', '--check', '--apply');
        self::assertNotSame(0, $both['code'], '--check with --apply is refused: ' . $both['out']);
        self::$db->exec("UPDATE owner_day_fact SET paid = paid + 5 WHERE channel_id = ? AND day = '2026-11-01'", [$ch]);
        $check = self::cli('--owner-facts', '--check', '--from=2026-11-01', '--to=2026-11-01');
        self::assertSame(1, $check['code'], 'a check that finds a day that differs fails: ' . $check['out']);
        self::assertStringContainsString('paid', $check['out'], 'and names what differs');
        $whole = self::cli('--owner-facts', '--apply');
        self::assertSame(0, $whole['code'], $whole['out']);
        self::assertNotNull(OwnerDayFacts::ready(self::$db), 'the whole history: marked whole');
        self::assertSame(1, self::fact($ch, '2026-10-02', 'follow_parcels'), 'the follow-up before the first paid day is in it');
        $un = self::cli('--owner-facts', '--unmark');
        self::assertSame(0, $un['code'], $un['out']);
        self::assertNull(OwnerDayFacts::ready(self::$db), '--unmark: no longer whole');
    }

    /**
     * The re-check of F1, point 9: "sold at a loss" deducts only CW's share of a re-send, as Profit by order: a first order with £5 of CW profit
     * whose paid re-send sent £10 of the selling shop's own goods is no loss (the stored whole-order margin is).
     */
    public function testALossCountsOnlyCwsShareOfAReSend(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, gateway, vat_bp, units, sale_ex, cost, resends, resend_cost, margin_bp, "
            . "snapshot_version, first_at, updated_at) VALUES (?, 'R9', 'R9', '2026-11-01 10:00:00', '2026-11-01', 'paypal', 2000, 1, 1000, 500, 1, 1000, -5000, 1, "
            . 'UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch]);
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, gateway, vat_bp, units, sale_ex, cost, own_units, own_cost, parent_ref, "
            . "snapshot_version, first_at, updated_at) VALUES (?, 'R9S', 'R9S', '2026-11-03 10:00:00', '2026-11-03', 'paypal', 2000, 1, 0, 1000, 1, 1000, 'R9', 1, "
            . 'UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))', [$ch]);
        try {
            self::assertSame(0, OwnerDayFacts::compute(self::$db, $ch, '2026-11-01')['day']['at_loss'], 'only CW\'s share of the re-send: £5 profit, no loss');
        } finally {
            // (rows with own figures and no lines of their own: taken away again before the invariants after the test)
            self::$db->exec("DELETE FROM sale_order WHERE channel_id = ? AND order_ref IN ('R9S', 'R9')", [$ch]);
        }
    }

    /**
     * The re-check of F1, points 12 and 24, Fable M2 (E2): --unmark changes the mark only under the backfill's own job lock (a run holding it is
     * waited for: here past the wait, so BUSY and the mark unchanged), and refuses a --channel it cannot honour (the mark is one for every shop).
     */
    public function testUnmarkTakesTheJobLockAndRefusesAShop(): void
    {
        OwnerDayFacts::markReady(self::$db, '2026-11-01', '2026-11-30', '2026-11-30 12:00:00');
        try {
            $other = \CW\Tests\Support\TestDb::connect();
            self::assertSame(1, (int) $other->value('SELECT GET_LOCK(?, 5)', ['cw_job:rebuild_profit_days:' . \CW\Tests\Support\TestDb::name()]), 'a backfill holds the job lock');
            $busy = self::cli('--owner-facts', '--unmark', '--wait=1');
            self::assertSame(4, $busy['code'], 'a running backfill: --unmark waits, then says busy: ' . $busy['out']);
            self::assertNotNull(OwnerDayFacts::ready(self::$db), 'the mark unchanged while the backfill holds the job lock');
            $other->value('SELECT RELEASE_LOCK(?)', ['cw_job:rebuild_profit_days:' . \CW\Tests\Support\TestDb::name()]);
            $shop = self::cli('--owner-facts', '--unmark', '--channel=vapeandgo');
            self::assertNotSame(0, $shop['code'], 'a shop cannot be unmarked alone: refused: ' . $shop['out']);
            self::assertNotNull(OwnerDayFacts::ready(self::$db), 'the mark unchanged');
            $ok = self::cli('--owner-facts', '--unmark', '--wait=5');
            self::assertSame(0, $ok['code'], $ok['out']);
            self::assertNull(OwnerDayFacts::ready(self::$db));
        } finally {
            self::$db->exec("DELETE FROM profit_job WHERE job = 'owner_day_fact'");
        }
    }

    /**
     * The re-check of F1 (new Medium, the rebuild bound): a figure the facts already hold on a day no order counts on now (an order paid before the
     * backfill, then unpaid) is inside the backfill's range, so the backfill puts it right before it marks the facts whole.
     */
    public function testTheBackfillReachesADayOnlyTheFactsHold(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, vat_bp, units, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'P1', 'P1', '2026-11-01 10:00:00', '2026-11-01', 2000, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch]);
        self::$db->exec("INSERT INTO owner_day_fact (channel_id, day, paid) VALUES (?, '2026-09-01', -1)", [$ch]);
        $dry = self::cli('--owner-facts', '--channel=vapeandgo');
        self::assertStringContainsString('from 2026-09-01 to ', $dry['out'], 'the range starts at the first day the facts hold anything');
    }

    /**
     * The re-check of F1 (new Medium, the lock order; E4): every writer takes the daily facts' locks FIRST, then the day guards. A re-send paid
     * today of an order paid on an old day waits for the old day's facts lock (a backfill holds it) holding NOTHING of today, so an unrelated
     * snapshot paid today goes on at once instead of queuing behind it.
     */
    public function testASnapshotWaitingForAnOldDayHoldsNothingOfToday(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $a = $this->item('legacy');
        $this->listing($site, '9300009', $a);
        $s = new OrderSnapshots(self::$db);
        $s->store($ch, '9300001', self::body([self::sl('9300101', 1200)], ['gateway' => 'paypal', 'paid_at' => '2026-11-05T10:00:00Z']), 'api');
        // a backfill of 5 Nov holds that day's facts lock
        $hold = \CW\Tests\Support\TestDb::connect();
        $hold->pdo()->beginTransaction();
        $hold->all('SELECT day FROM owner_day_lock WHERE channel_id = ? AND day = ? FOR UPDATE', [$ch, '2026-11-05']);
        // a re-send of it, paid 20 Nov, stored in another process: it waits for 5 Nov's lock
        $w = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', __DIR__ . '/facts_snapshot_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($w);
        fwrite($pipes[0], json_encode(['channel' => $ch, 'ref' => '9300002', 'body' => self::body([self::sl('9300102', 0)], ['order_no' => 'VPG9300002',
            'gateway' => 'paypal', 'paid_at' => '2026-11-20T09:00:00Z', 'parent_ref' => '9300001'])], JSON_THROW_ON_ERROR) . "\n");
        fclose($pipes[0]);
        self::assertSame("started\n", fgets($pipes[1]));
        usleep(1_500_000);
        // an unrelated order paid 20 Nov: never held behind the old day (a short lock wait proves it)
        $other = \CW\Tests\Support\TestDb::connect();
        $other->exec('SET SESSION innodb_lock_wait_timeout = 2');
        $t = microtime(true);
        $err = null;
        try {
            (new OrderSnapshots($other))->store($ch, '9300003', self::body([self::sl('9300103', 900)], ['order_no' => 'VPG9300003', 'gateway' => 'paypal',
                'paid_at' => '2026-11-20T11:00:00Z']), 'api');
        } catch (\Throwable $e) {
            $err = get_class($e) . ': ' . $e->getMessage();
        }
        $took = microtime(true) - $t;
        $hold->pdo()->rollBack();
        $res = json_decode((string) fgets($pipes[1]), true);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($w);
        self::assertNull($err, 'the unrelated snapshot of 20 Nov was held behind the old day: ' . (string) $err);
        self::assertLessThan(2.0, $took, 'and went on at once');
        self::assertSame('stored', $res['result'] ?? ($res['error'] ?? 'no answer'), 'the re-send was stored after the old day was let go');
        foreach (['2026-11-05', '2026-11-20'] as $d) {
            self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, $d), $d);
        }
    }

    public function testTheBackfillRebuildsTheHistoryAndMarksItWholeOnlyWhenWhole(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        self::$db->exec("INSERT INTO sale_order (channel_id, order_ref, order_no, paid_at, day, gateway, vat_bp, units, snapshot_version, first_at, updated_at) "
            . "VALUES (?, 'BF1', 'BF1', '2026-11-01 10:00:00', '2026-11-01', 'globalpay', 2000, 1, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))", [$ch]);
        self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units) VALUES (?, ?, 1, 1)', [$ch, '2026-11-01']);
        self::assertNull(OwnerDayFacts::ready(self::$db));
        self::assertSame(1, OwnerDayFacts::compute(self::$db, $ch, '2026-11-01')['day']['paid']);
        self::$db->exec('DELETE FROM owner_day_fact');
        self::$db->exec('DELETE FROM owner_day_way');
        self::assertNotSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-01'), 'not backfilled yet: the day differs');
        foreach (['2026-11-01', '2026-11-02'] as $d) {
            self::$db->transaction(static function (\CW\Db $db) use ($ch, $d): void {
                OwnerDayFacts::rebuild($db, $ch, $d);
            });
        }
        self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-01'));
        OwnerDayFacts::markReady(self::$db, '2026-11-01', '2026-11-02', '2026-11-02 12:00:00');
        self::assertNotNull(OwnerDayFacts::ready(self::$db));
        self::$db->exec("DELETE FROM profit_job WHERE job = 'owner_day_fact'");
    }
}
