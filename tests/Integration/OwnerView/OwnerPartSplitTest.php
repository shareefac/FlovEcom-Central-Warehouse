<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDayFacts;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Ui\Words;

/**
 * OV18 (0097; the owner, 8 Dec 2026, after the Dashboard's "Sent in part and follow-ups" counted Vape and Go order 1406347 as sent in part - 11
 * of its 12 items went, the 12th was never packed and was cancelled and refunded: "then you have to fix that tab. i need those in seperate
 * coloum"): the orders sent in part in two columns, "rest refunded" (a cancelled line that is no swap, and the part parcel the only live parcel
 * that sends goods) and "rest to follow" (every other), kept in owner_day_fact.part_refunded by the order snapshots (each step moves it, the
 * rows stay what a rebuild works out) and read by the page; the two add up to the orders sent in part. Seen failing on 38a1bdc0.
 */
final class OwnerPartSplitTest extends OwnerViewTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::$db->exec("INSERT INTO profit_job (job, mark_at) VALUES ('item_cost', '2030-01-01') AS n ON DUPLICATE KEY UPDATE mark_at = n.mark_at");
    }

    /** @return array<string, mixed> */
    private static function sl(string $id, int $price, bool $cancelled = false): array
    {
        return ['line_id' => $id, 'variant_id' => '9400009', 'qty' => 1, 'price_inc' => $price, 'discount_inc' => 0, 'cancelled' => $cancelled,
            'refund_inc' => $cancelled ? $price : 0, 'free' => false];
    }

    /** @return array<string, mixed> */
    private static function parcel(string $ref, string $label, bool $partial): array
    {
        return ['parcel_ref' => $ref, 'tracking_no' => null, 'carrier' => 'royal_mail', 'service_code' => 'TPL48HV', 'service' => 'Royal Mail Tracked 48 (2-4 Working Days)',
            'status' => 'generated', 'label_at' => $label, 'shipped_at' => null, 'manual' => false, 'partial' => $partial];
    }

    /** One paid order of $paid (UTC) with its lines and parcels. */
    private static function order(OrderSnapshots $s, int $ch, string $ref, string $paid, array $lines, array $parcels, int $version = 1000): void
    {
        $s->store($ch, $ref, ['v' => 1, 'version' => $version, 'order_no' => 'VPG' . $ref, 'status' => 'completed', 'placed_at' => $paid, 'paid_at' => $paid,
            'gateway' => 'globalpay', 'currency' => 'GBP', 'parent_ref' => null, 'lines' => $lines,
            'delivery' => ['method_id' => '12', 'method' => 'Royal Mail Tracked 48', 'charged_inc' => 0, 'refund_inc' => 0], 'order_refund_inc' => 0,
            'grand_inc' => 0, 'parcels' => $parcels], 'api');
    }

    /** The texts of the partial table's header cells and of the row whose first cell is $day (as the page shows it). @return array{0: list<string>, 1: list<string>, 2: list<string>} */
    private static function table(\CW\Tests\Support\UiResponse $page, string $day): array
    {
        $x = new \DOMXPath($page->dom());
        $texts = static fn (string $q): array => array_map(static fn (\DOMNode $n): string => trim((string) $n->textContent), iterator_to_array($x->query($q) ?: []));
        $t = "//table[contains(@class, 'dash-partial-table')]";
        $rows = [];
        foreach ($x->query("{$t}/tbody/tr") ?: [] as $tr) {
            $cells = array_map(static fn (\DOMNode $n): string => trim((string) $n->textContent), iterator_to_array($x->query('td', $tr) ?: []));
            if (($cells[0] ?? null) === $day) {
                $rows = $cells;
            }
        }
        return [$texts("{$t}/thead/tr/th"), $rows, $texts("{$t}/tfoot/tr/*")];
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

    /** Today's UK day as the CLI works it out. */
    private static function today(): string
    {
        return \CW\Reports\ReportRefresh::ukDay(\CW\Clock::db(\CW\Clock::now()));
    }

    /**
     * bin/rebuild_profit_days.php started on the test schema, not waited for (its output to two files of $dir).
     *
     * @return array{p: resource, out: string, err: string}
     */
    private static function spawn(string $dir, string $name, string ...$args): array
    {
        $root = dirname(__DIR__, 3);
        $out = "{$dir}/{$name}.out";
        $err = "{$dir}/{$name}.err";
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', "{$root}/bin/rebuild_profit_days.php", '--db=' . \CW\Tests\Support\TestDb::name(), ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, $root);
        self::assertIsResource($p);
        return ['p' => $p, 'out' => $out, 'err' => $err];
    }

    /** @param array{p: resource, out: string, err: string} $run @return array{code: int, out: string} waits for it (at most 120 s) */
    private static function finish(array $run): array
    {
        $deadline = microtime(true) + 120;
        while (($st = proc_get_status($run['p']))['running'] && microtime(true) < $deadline) {
            usleep(50_000);
        }
        if ($st['running']) {
            proc_terminate($run['p']);
            self::fail('the CLI did not end within 120 s');
        }
        proc_close($run['p']);
        return ['code' => (int) $st['exitcode'], 'out' => (string) file_get_contents($run['out']) . (string) file_get_contents($run['err'])];
    }

    /**
     * Waits (at most 60 s) until another connection on the test schema has run a statement holding $sql for at least $sec seconds (the process
     * list), or, with $orEnd, until $run has ended. @param array{p: resource, out: string, err: string} $run
     */
    private static function waitFor(array $run, string $sql, bool $orEnd = false, int $sec = 0): void
    {
        $deadline = microtime(true) + 60;
        while (microtime(true) < $deadline) {
            if ((int) self::$db->value('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = ? AND ID <> CONNECTION_ID() AND INFO LIKE ? AND TIME >= ?',
                [\CW\Tests\Support\TestDb::name(), '%' . $sql . '%', $sec]) > 0) {
                return;
            }
            if (!proc_get_status($run['p'])['running']) {
                if ($orEnd) {
                    return;
                }
                self::fail("the CLI ended without running '{$sql}': " . (string) file_get_contents($run['out']) . (string) file_get_contents($run['err']));
            }
            usleep(50_000);
        }
        self::fail("nothing ran '{$sql}' within 60 s: " . json_encode(self::$db->all('SELECT ID, COMMAND, STATE, INFO FROM information_schema.PROCESSLIST WHERE DB = ?',
            [\CW\Tests\Support\TestDb::name()])));
    }

    /** A folder of this test's own under the system's temporary folder (removed by rmTree()). */
    private static function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/cw_ov18_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700), $dir);
        return $dir;
    }

    /** Removes the files this test made in $dir (by name), then $dir. @param list<string> $names */
    private static function rmTree(string $dir, array $names): void
    {
        foreach ($names as $n) {
            if (is_link("{$dir}/{$n}") || is_file("{$dir}/{$n}")) {
                unlink("{$dir}/{$n}");
            } elseif (is_dir("{$dir}/{$n}")) {
                rmdir("{$dir}/{$n}");
            }
        }
        rmdir($dir);
    }

    private static function fact(int $ch, string $day, string $field): int
    {
        return (int) (self::$db->value("SELECT {$field} FROM owner_day_fact WHERE channel_id = ? AND day = ?", [$ch, $day]) ?? 0);
    }

    public function testTheOrdersSentInPartSplitIntoRestRefundedAndRestToFollow(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $this->listing($site, '9400009', $this->item('legacy'));
        $s = new OrderSnapshots(self::$db);
        $paid = '2026-11-03T09:00:00Z';
        $label = '2026-11-03T12:00:00Z';
        $whole = function (string $when) use ($ch): void {
            foreach (['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-09'] as $d) {
                self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, $d, OwnerDayFacts::FIELDS), "{$when}: {$d} is what a rebuild works out");
            }
        };
        // A (order 1406347's case): 12 items, 11 went in a part parcel, the 12th not yet: rest to follow ...
        $a = [];
        for ($i = 1; $i <= 12; $i++) {
            $a[] = self::sl((string) (9410100 + $i), 500);
        }
        self::order($s, $ch, '9410001', $paid, $a, [self::parcel('odl:11', $label, true)]);
        $whole('A sent in part');
        self::assertSame([1, 0], [self::fact($ch, '2026-11-03', 'part_orders'), self::fact($ch, '2026-11-03', 'part_refunded')]);
        // ... then the 12th cancelled and refunded in the shop: rest refunded (the next snapshot moves it)
        $a[11] = self::sl('9410112', 500, true);
        self::order($s, $ch, '9410001', $paid, $a, [self::parcel('odl:11', $label, true)], 1001);
        $whole('A\'s 12th refunded');
        self::assertSame([1, 1], [self::fact($ch, '2026-11-03', 'part_orders'), self::fact($ch, '2026-11-03', 'part_refunded')]);
        // B: a part parcel, nothing cancelled: the rest still waits (rest to follow)
        self::order($s, $ch, '9410002', $paid, [self::sl('9410201', 500), self::sl('9410202', 500)], [self::parcel('odl:12', $label, true)]);
        // C: a part parcel and a line cancelled (rest refunded) ... then a later parcel took the rest: rest to follow (it was sent later)
        $c = [self::sl('9410301', 500), self::sl('9410302', 500, true), self::sl('9410303', 500)];
        self::order($s, $ch, '9410003', $paid, $c, [self::parcel('odl:13', $label, true)]);
        self::assertSame(2, self::fact($ch, '2026-11-03', 'part_refunded'), 'A and C');
        self::order($s, $ch, '9410003', $paid, $c, [self::parcel('odl:13', $label, true), self::parcel('odl:14', '2026-11-05T12:00:00Z', false)], 1001);
        $whole('C\'s later parcel');
        self::assertSame(1, self::fact($ch, '2026-11-03', 'part_refunded'), 'C moved to rest to follow');
        // D: as A, and the customer's return label (orl:) sends nothing: rest refunded
        self::order($s, $ch, '9410004', $paid, [self::sl('9410401', 500), self::sl('9410402', 500, true)],
            [self::parcel('odl:15', $label, true), self::parcel('orl:16', '2026-11-09T12:00:00Z', false)]);
        // E: a line cancelled but the parcel was whole (no part parcel): not sent in part at all
        self::order($s, $ch, '9410005', $paid, [self::sl('9410501', 500), self::sl('9410502', 500, true)], [self::parcel('odl:17', $label, false)]);
        // H (the final review of the release): a WHOLE parcel, a return label marked part of the order and a cancelled line: sent in part as
        // before (part_orders), but its one parcel that sends goods is not the part one: rest to follow
        self::order($s, $ch, '9410008', $paid, [self::sl('9410801', 500), self::sl('9410802', 500, true)],
            [self::parcel('odl:20', $label, false), self::parcel('orl:21', '2026-11-09T12:00:00Z', true)]);
        // G: paid the next day, as A: rest refunded on ITS paid day
        self::order($s, $ch, '9410007', '2026-11-04T09:00:00Z', [self::sl('9410701', 500), self::sl('9410702', 500, true)], [self::parcel('odl:19', '2026-11-04T12:00:00Z', true)]);
        $whole('every order');
        self::assertSame([5, 2], [self::fact($ch, '2026-11-03', 'part_orders'), self::fact($ch, '2026-11-03', 'part_refunded')], 'A, B, C, D, H sent in part; A and D rest refunded');
        // a rebuild of the day changes nothing
        $row = self::$db->one("SELECT * FROM owner_day_fact WHERE channel_id = ? AND day = '2026-11-03'", [$ch]);
        \CW\Profit\ProfitDays::rebuild(self::$db, $ch, '2026-11-03');
        self::assertSame($row, self::$db->one("SELECT * FROM owner_day_fact WHERE channel_id = ? AND day = '2026-11-03'", [$ch]));
        // F: a cancelled line that is a swap (its replacement was sent on a sub order: sale_line.swap_kept) is no refund of the rest
        $f = [['parcel_ref' => 'odl:18', 'label_at' => '2026-11-03 12:00:00', 'is_partial' => 1, 'removed_at' => null]];
        $o = ['order_ref' => 'F', 'parent_ref' => null, 'swap_only' => 0, 'paid_at' => '2026-11-03 09:00:00', 'day' => '2026-11-03', 'units' => 1, 'swap_kept' => 1,
            'line_refund_inc' => 0, 'order_refund_inc' => 0, 'delivery_refund_inc' => 0, 'discount_inc' => 0, 'goods_inc' => 1000, 'resends' => 0, 'resend_cost' => 0,
            'gateway' => 'globalpay'];
        $line = ['cancelled' => 1, 'swap_kept' => 1, 'removed_at' => null];
        self::assertSame([1, 0], [OwnerDayFacts::ofOrder($o, $f, [$line], false)['days']['2026-11-03']['part_orders'], OwnerDayFacts::ofOrder($o, $f, [$line], false)['days']['2026-11-03']['part_refunded']]);
        self::assertSame(1, OwnerDayFacts::ofOrder($o, $f, [['swap_kept' => 0] + $line], false)['days']['2026-11-03']['part_refunded'], 'the same line, no swap');
        self::assertSame(0, OwnerDayFacts::ofOrder($o, $f, [['removed_at' => '2026-11-04 10:00:00'] + $line], false)['days']['2026-11-03']['part_refunded'], 'a line gone');

        OwnerDayFacts::markReady(self::$db, '2026-01-01', '2026-11-30', '2026-11-30 12:00:00');
        $r = OwnerDayFacts::read(self::$db, '2026-11-01', '2026-11-30', [$ch], true);
        self::assertTrue($r['partial']['split']);
        self::assertSame(['part' => 5, 'refunded' => 2, 'to_follow' => 3], array_intersect_key($r['partial']['days']['2026-11-03'] ?? [], ['part' => 0, 'refunded' => 0, 'to_follow' => 0]));
        self::assertSame(['part' => 1, 'refunded' => 1, 'to_follow' => 0], array_intersect_key($r['partial']['days']['2026-11-04'] ?? [], ['part' => 0, 'refunded' => 0, 'to_follow' => 0]));
        self::assertSame(['part' => 6, 'refunded' => 3, 'to_follow' => 3], array_intersect_key($r['partial']['total'], ['part' => 0, 'refunded' => 0, 'to_follow' => 0]), 'the two add up');

        // the page BEFORE part_refunded's backfill verified it (the final review, High): the one column "Orders sent in part" as before, no note
        $web = $this->signIn($this->uiUser('finance'));
        $q = ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $page = $web->get('/ui/profit/dashboard', $q);
        self::assertSame(200, $page->status, $page->describe());
        [$head, $row3, $foot] = self::table($page, \CW\Ui\Html::day('2026-11-03'));
        self::assertSame([Words::DASH['day_col'], Words::DASH['part_orders'], Words::DASH['multi_orders'], Words::DASH['follow_parcels'], Words::DASH['resent_orders']], $head);
        self::assertSame('5', $row3[1] ?? null);
        self::assertSame([Words::DASH['total'], '6'], array_slice($foot, 0, 2));
        self::assertStringNotContainsString(\CW\Ui\Html::e(Words::DASH['part_split_note']), $page->body);
        // ... its check verifies it (every day already right: the writers kept it) and publishes nothing (round 3: the go-live's gates run
        // between the two): still the one column ...
        $c = self::cli('--part-refunded', '--check', '--max-days=400');
        self::assertSame(0, $c['code'], $c['out']);
        self::assertMatchesRegularExpression('/\] PART CHECK VERIFIED ' . self::today() . '$/m', $c['out']);
        self::assertNull(OwnerDayFacts::partReady(self::$db), 'a check never publishes');
        $page = $web->get('/ui/profit/dashboard', $q);
        self::assertSame(Words::DASH['part_orders'], self::table($page, \CW\Ui\Html::day('2026-11-03'))[0][1] ?? null, 'verified, not published: the one column');
        // ... then --publish sets the readiness mark: the two columns and the note in plain words
        $p = self::cli('--part-refunded', '--publish');
        self::assertSame(0, $p['code'], $p['out']);
        self::assertNotNull(OwnerDayFacts::partReady(self::$db));
        self::assertMatchesRegularExpression('/\] PART PUBLISHED ' . preg_quote((string) OwnerDayFacts::partReady(self::$db), '/') . '$/m', $p['out']);
        $page = $web->get('/ui/profit/dashboard', $q);
        [$head, $row3, $foot] = self::table($page, \CW\Ui\Html::day('2026-11-03'));
        self::assertSame([Words::DASH['day_col'], Words::DASH['part_refunded'], Words::DASH['part_to_follow'], Words::DASH['multi_orders'],
            Words::DASH['follow_parcels'], Words::DASH['resent_orders']], $head);
        self::assertSame(['2', '3'], array_slice($row3, 1, 2), '3 Nov: rest refunded 2 (A, D), rest to follow 3 (B, C, H)');
        self::assertSame([Words::DASH['total'], '3', '3'], array_slice($foot, 0, 3));
        self::assertStringContainsString(\CW\Ui\Html::e(Words::DASH['part_split_note']), $page->body);
        self::assertStringContainsString('not proof', Words::DASH['part_split_note']);
    }

    /**
     * The final review of the release (High + Medium): part_refunded is 0 on the days before the release until its own backfill. Until it is
     * verified, OV17 does not compare it; --part-refunded --apply writes ONLY that column (a day whose other figures are not what its orders say
     * is left alone, named, and the run stops there), in bounded runs that go on where the last stopped, from the first day the facts hold
     * anything; --check marks it whole only when every day to today is right; --unmark takes the mark and the progress away.
     */
    public function testTheBackfillWritesOnlyTheNewColumnInRunsThatGoOnAndItsCheckMarksIt(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $this->listing($site, '9400009', $this->item('legacy'));
        $s = new OrderSnapshots(self::$db);
        // as order 1406347: 3 Nov (and 4 Nov) an order sent in part whose other item was cancelled and refunded
        self::order($s, $ch, '9420001', '2026-11-03T09:00:00Z', [self::sl('9420101', 500), self::sl('9420102', 500, true)], [self::parcel('odl:31', '2026-11-03T12:00:00Z', true)]);
        self::order($s, $ch, '9420002', '2026-11-04T09:00:00Z', [self::sl('9420201', 500), self::sl('9420202', 500, true)], [self::parcel('odl:32', '2026-11-04T12:00:00Z', true)]);
        OwnerDayFacts::markReady(self::$db, '2026-01-01', '2026-11-30', '2026-11-30 12:00:00');
        // the days as the release before left them: part_refunded 0
        self::$db->exec('UPDATE owner_day_fact SET part_refunded = 0 WHERE channel_id = ?', [$ch]);
        self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-03'), 'not compared before the backfill: OV17 holds');
        self::assertNotSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-03', OwnerDayFacts::FIELDS));
        self::assertSame([], OwnerDayFacts::invariants(self::$db, '2026-11-05'), 'the invariant over 3-5 Nov holds');
        $c = self::cli('--part-refunded', '--check', '--max-days=400');
        self::assertSame(1, $c['code'], $c['out']);
        self::assertStringContainsString('PART CHECK FAILED', $c['out']);
        self::assertNull(OwnerDayFacts::partReady(self::$db));
        // 4 Nov's other figures are not what its orders say (OV17's drift): the backfill never repairs them
        self::$db->exec("UPDATE owner_day_fact SET paid = paid + 1 WHERE channel_id = ? AND day = '2026-11-04'", [$ch]);
        $rows = static fn (): array => [self::$db->all('SELECT * FROM owner_day_fact WHERE channel_id = ? ORDER BY day', [$ch]),
            self::$db->all('SELECT * FROM owner_day_way WHERE channel_id = ? ORDER BY day, gateway', [$ch])];
        $before = $rows();
        $strip = static fn (array $r): array => [array_map(static fn (array $x): array => array_diff_key($x, ['part_refunded' => 0]), $r[0]), $r[1]];
        // a bounded run: the first day only (the first day the facts hold anything: 3 Nov), then it says where it goes on
        $a = self::cli('--part-refunded', '--apply', '--max-days=1');
        self::assertSame(0, $a['code'], $a['out']);
        self::assertStringContainsString('PART APPLY MORE 2026-11-04', $a['out']);
        self::assertSame([1, 0], [self::fact($ch, '2026-11-03', 'part_refunded'), self::fact($ch, '2026-11-04', 'part_refunded')]);
        self::assertSame('2026-11-03', OwnerDayFacts::partProgress(self::$db)['applied_to']);
        // it goes on at 4 Nov and stops there: nothing written for it
        $a = self::cli('--part-refunded', '--apply', '--max-days=400');
        self::assertSame(1, $a['code'], $a['out']);
        self::assertStringContainsString('PART APPLY STOPPED 2026-11-04', $a['out']);
        self::assertSame(0, self::fact($ch, '2026-11-04', 'part_refunded'));
        self::assertSame($strip($before), $strip($rows()), 'no other figure, row or payment way written');
        self::assertSame('2026-11-03', OwnerDayFacts::partProgress(self::$db)['applied_to']);
        // the day repaired: it goes on from 4 Nov to today
        self::$db->exec("UPDATE owner_day_fact SET paid = paid - 1 WHERE channel_id = ? AND day = '2026-11-04'", [$ch]);
        $a = self::cli('--part-refunded', '--apply', '--max-days=400');
        self::assertSame(0, $a['code'], $a['out']);
        self::assertStringContainsString('PART APPLY DONE', $a['out']);
        self::assertSame([1, 1], [self::fact($ch, '2026-11-03', 'part_refunded'), self::fact($ch, '2026-11-04', 'part_refunded')]);
        self::$db->exec("UPDATE owner_day_fact SET paid = paid + 1 WHERE channel_id = ? AND day = '2026-11-04'", [$ch]);
        self::assertSame($strip($before), $strip($rows()), 'still no other figure, row or payment way written');
        self::$db->exec("UPDATE owner_day_fact SET paid = paid - 1 WHERE channel_id = ? AND day = '2026-11-04'", [$ch]);
        self::assertNull(OwnerDayFacts::partReady(self::$db), 'the apply alone never marks');
        $today = self::today();
        $job = static fn (): ?array => self::$db->one("SELECT mark_at, ran_at, CAST(summary AS CHAR) AS summary FROM profit_job WHERE job = 'owner_day_fact_part'");
        $refused = static function (string $why) use ($job): void {
            $before = $job();
            $p = self::cli('--part-refunded', '--publish');
            self::assertSame(1, $p['code'], $why . ': ' . $p['out']);
            self::assertMatchesRegularExpression('/ PART PUBLISH REFUSED: \S/', $p['out'], $why);
            self::assertSame($before, $job(), $why . ': nothing written');
        };
        // round 3 (the Codex re-check, Medium: a failed gate of the go-live must not leave the split live): nothing verified yet, no publish
        $refused('not verified');
        // the check VERIFIES (every day to today, none differs) and publishes nothing: the go-live's gates (P4, the payment ways, H4) run
        // between the check and --publish
        $c = self::cli('--part-refunded', '--check', '--max-days=400');
        self::assertSame(0, $c['code'], $c['out']);
        self::assertMatchesRegularExpression('/\] PART CHECK VERIFIED ' . $today . '$/m', $c['out']);
        self::assertNull(OwnerDayFacts::partReady(self::$db), 'a check never publishes');
        $verified = ['from' => '2026-11-03', 'applied_to' => $today, 'checked_to' => $today, 'verified_to' => $today];
        self::assertSame($verified, OwnerDayFacts::partProgress(self::$db));
        $c = self::cli('--part-refunded', '--check', '--max-days=400');
        self::assertMatchesRegularExpression('/\] PART CHECK VERIFIED ' . $today . '$/m', $c['out'], 'a check again: verified again, nothing to compare');
        // publish refuses a verification of an earlier day, or from another first day (an older order stored since), and writes nothing
        $progress = static function (array $p): void {
            self::$db->exec("UPDATE profit_job SET summary = ? WHERE job = 'owner_day_fact_part'", [json_encode($p, JSON_THROW_ON_ERROR)]);
        };
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $progress(['checked_to' => $yesterday, 'verified_to' => $yesterday] + $verified);
        $refused('verified to yesterday');
        $progress(['from' => '2026-11-02'] + $verified);
        $refused('another first day');
        $progress($verified);
        $p = self::cli('--part-refunded', '--publish');
        self::assertSame(0, $p['code'], $p['out']);
        $mark = OwnerDayFacts::partReady(self::$db);
        self::assertNotNull($mark);
        self::assertMatchesRegularExpression('/\] PART PUBLISHED ' . preg_quote((string) $mark, '/') . '$/m', $p['out']);
        self::assertSame($verified, OwnerDayFacts::partProgress(self::$db), 'publish keeps the progress');
        // published: publish, check and apply say so and do nothing
        foreach ([['--publish'], ['--check', '--max-days=400'], ['--apply', '--max-days=400']] as $again) {
            $before = $job();
            $r = self::cli('--part-refunded', ...$again);
            self::assertSame(0, $r['code'], $r['out']);
            self::assertMatchesRegularExpression('/\] PART ALREADY PUBLISHED ' . preg_quote((string) $mark, '/') . '$/m', $r['out'], implode(' ', $again));
            self::assertSame($before, $job(), implode(' ', $again) . ': nothing written');
        }
        // marked: OV17 compares it now
        self::$db->exec("UPDATE owner_day_fact SET part_refunded = 0 WHERE channel_id = ? AND day = '2026-11-03'", [$ch]);
        self::assertNotSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-03'));
        self::$db->exec("UPDATE owner_day_fact SET part_refunded = 1 WHERE channel_id = ? AND day = '2026-11-03'", [$ch]);
        // the undo's / every apply's unmark: no mark, no progress
        $u = self::cli('--part-refunded', '--unmark');
        self::assertSame(0, $u['code'], $u['out']);
        self::assertNull(OwnerDayFacts::partReady(self::$db));
        self::assertSame(['from' => null, 'applied_to' => null, 'checked_to' => null, 'verified_to' => null], OwnerDayFacts::partProgress(self::$db));
        // options it refuses
        foreach ([['--part-refunded', '--apply', '--check'], ['--part-refunded', '--from=2026-11-01'], ['--part-refunded', '--channel=vapeandgo', '--apply'],
            ['--part-refunded', '--unmark', '--apply'], ['--part-refunded', '--owner-facts'], ['--restart'], ['--part-refunded', '--publish', '--check'],
            ['--part-refunded', '--publish', '--apply'], ['--part-refunded', '--publish', '--max-days=3'], ['--part-refunded', '--unmark', '--publish'],
            ['--part-refunded', '--apply', '--save=/tmp/cw_ov18_never'], ['--part-refunded', '--publish', '--save=/tmp/cw_ov18_never'],
            ['--part-refunded', '--unmark', '--save=/tmp/cw_ov18_never'], ['--publish'], ['--save=/tmp/cw_ov18_never', '--check'],
            ['--owner-facts', '--publish']] as $bad) {
            self::assertSame(2, self::cli(...$bad)['code'], implode(' ', $bad));
        }
        self::assertFalse(file_exists('/tmp/cw_ov18_never'), 'a refused --save makes no file');
    }

    /**
     * Round 3 (the Codex re-check, previous #19: the kit saved each shop-day's part_refunded AFTER the check, so a value could move between its
     * check and the save): --check --save=<file> writes, for every store-day it compares, ONE line {"ch":..,"day":..,"pr":..} of the kept value
     * read in the same snapshot as its compare; a run that goes on appends to the same file (and keeps only the days the progress has checked:
     * a check that starts from the first day starts the file again); made 0600; a symlink, a folder or a file others can read is refused.
     */
    public function testTheCheckSavesEachStoreDaysKeptValueFromItsOwnCompare(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $this->listing($site, '9400009', $this->item('legacy'));
        $s = new OrderSnapshots(self::$db);
        self::order($s, $ch, '9440001', '2026-11-03T09:00:00Z', [self::sl('9440101', 500), self::sl('9440102', 500, true)], [self::parcel('odl:51', '2026-11-03T12:00:00Z', true)]);
        self::order($s, $ch, '9440002', '2026-11-05T09:00:00Z', [self::sl('9440201', 500), self::sl('9440202', 500, true)], [self::parcel('odl:52', '2026-11-05T12:00:00Z', true)]);
        $today = self::today();
        $chs = array_map('intval', self::$db->column('SELECT id FROM channel ORDER BY id'));
        // the lines a check of $from..$to writes: every store of every day, the kept value (0 on a day with no row)
        $want = static function (string $from, string $to) use ($chs): string {
            $w = '';
            for ($d = $from; $d <= $to; $d = \CW\Reports\ReportRefresh::nextDay($d)) {
                foreach ($chs as $c) {
                    $w .= json_encode(['ch' => $c, 'day' => $d, 'pr' => self::fact($c, $d, 'part_refunded')], JSON_THROW_ON_ERROR) . "\n";
                }
            }
            return $w;
        };
        self::assertSame([1, 0, 1], [self::fact($ch, '2026-11-03', 'part_refunded'), self::fact($ch, '2026-11-04', 'part_refunded'), self::fact($ch, '2026-11-05', 'part_refunded')]);
        $dir = self::tmpDir();
        $names = ['save.jsonl', 'link.jsonl', 'target.jsonl', 'open.jsonl', 'sub', 'other.jsonl'];
        try {
            $f = "{$dir}/save.jsonl";
            // refused before anything is read or written: a symlink (to a file not there yet), a folder, a file others can read
            symlink("{$dir}/target.jsonl", "{$dir}/link.jsonl");
            mkdir("{$dir}/sub", 0700);
            file_put_contents("{$dir}/open.jsonl", '');
            chmod("{$dir}/open.jsonl", 0644);
            foreach (['link.jsonl' => 'symlink', 'sub' => 'folder', 'open.jsonl' => 'others'] as $bad => $why) {
                $r = self::cli('--part-refunded', '--check', '--max-days=1', "--save={$dir}/{$bad}");
                self::assertSame(2, $r['code'], "{$why}: {$r['out']}");
                self::assertNull(OwnerDayFacts::partProgress(self::$db)['checked_to'], $why);
            }
            self::assertFalse(file_exists("{$dir}/target.jsonl"), 'nothing written through the symlink');
            self::assertSame('', file_get_contents("{$dir}/open.jsonl"));
            // a bounded run: the first day (3 Nov), its lines, the file made 0600
            $r = self::cli('--part-refunded', '--check', '--max-days=1', "--save={$f}");
            self::assertSame(0, $r['code'], $r['out']);
            self::assertStringContainsString('PART CHECK MORE 2026-11-04', $r['out']);
            clearstatcache();
            self::assertSame(0600, fileperms($f) & 0777);
            self::assertSame($want('2026-11-03', '2026-11-03'), file_get_contents($f));
            // a line a crash left after the progress's day (written, the progress not recorded) is dropped when the run goes on
            file_put_contents($f, json_encode(['ch' => $ch, 'day' => '2026-11-04', 'pr' => 7]) . "\n", FILE_APPEND);
            // it goes on to today, appending
            $r = self::cli('--part-refunded', '--check', '--max-days=400', "--save={$f}");
            self::assertSame(0, $r['code'], $r['out']);
            self::assertMatchesRegularExpression('/\] PART CHECK VERIFIED ' . $today . '$/m', $r['out']);
            self::assertSame($want('2026-11-03', $today), file_get_contents($f), 'one line per store-day, the kept values');
            // verified: a check again compares nothing and appends nothing
            $r = self::cli('--part-refunded', '--check', '--max-days=400', "--save={$f}");
            self::assertSame(0, $r['code'], $r['out']);
            self::assertSame($want('2026-11-03', $today), file_get_contents($f));
            // a file holding a line that is not the check's own is refused whole (nothing written to it)
            file_put_contents("{$dir}/other.jsonl", "not a line of ours\n");
            chmod("{$dir}/other.jsonl", 0600);
            $r = self::cli('--part-refunded', '--check', "--save={$dir}/other.jsonl");
            self::assertSame(2, $r['code'], $r['out']);
            self::assertSame("not a line of ours\n", file_get_contents("{$dir}/other.jsonl"));
            // a check from the first day again (after --unmark) starts the file again; a day that differs is FAILED and gets no line
            self::assertSame(0, self::cli('--part-refunded', '--unmark')['code']);
            self::$db->exec("UPDATE owner_day_fact SET part_refunded = 0 WHERE channel_id = ? AND day = '2026-11-05'", [$ch]);
            $r = self::cli('--part-refunded', '--check', '--max-days=400', "--save={$f}");
            self::assertSame(1, $r['code'], $r['out']);
            self::assertStringContainsString('PART CHECK FAILED', $r['out']);
            self::assertSame($want('2026-11-03', '2026-11-04'), file_get_contents($f), 'started again; 5 Nov differs: no line of it');
        } finally {
            self::rmTree($dir, $names);
        }
    }

    /**
     * Round 4 (the second Codex re-check, new Medium "losing the save file can make backfill retries futile"): a --check --save that has to MAKE
     * its file, or finds in it fewer store-days than the progress says were checked, checks again from the first day (checked_to and verified_to
     * forgotten, a NOTE line says so): the file and the progress always agree. And (new Medium "an inactive shop-day"): the file holds a line for
     * EVERY store-day the check compares, "pr":0 on a store-day with no fact row (the kit compares with zero semantics).
     */
    public function testALostOrShortSaveFileStartsTheCheckAgainFromTheFirstDay(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $this->listing($site, '9400009', $this->item('legacy'));
        $s = new OrderSnapshots(self::$db);
        self::order($s, $ch, '9450001', '2026-11-03T09:00:00Z', [self::sl('9450101', 500), self::sl('9450102', 500, true)], [self::parcel('odl:61', '2026-11-03T12:00:00Z', true)]);
        self::order($s, $ch, '9450002', '2026-11-05T09:00:00Z', [self::sl('9450201', 500), self::sl('9450202', 500, true)], [self::parcel('odl:62', '2026-11-05T12:00:00Z', true)]);
        $today = self::today();
        $chs = array_map('intval', self::$db->column('SELECT id FROM channel ORDER BY id'));
        $want = static function (string $from, string $to) use ($chs): string {
            $w = '';
            for ($d = $from; $d <= $to; $d = \CW\Reports\ReportRefresh::nextDay($d)) {
                foreach ($chs as $c) {
                    $w .= json_encode(['ch' => $c, 'day' => $d, 'pr' => self::fact($c, $d, 'part_refunded')], JSON_THROW_ON_ERROR) . "\n";
                }
            }
            return $w;
        };
        $progress = static fn (): array => array_intersect_key(OwnerDayFacts::partProgress(self::$db), ['checked_to' => 0, 'verified_to' => 0]);
        $note = static fn (string $to): string => "PART CHECK NOTE: the --save file does not hold every store-day checked to {$to}: the check starts again from the first day 2026-11-03";
        $dir = self::tmpDir();
        $f = "{$dir}/save.jsonl";
        try {
            // a MORE run: 3 and 4 Nov checked, a line for every store-day; 4 Nov of this shop (no order) has no fact row: "pr":0
            $r = self::cli('--part-refunded', '--check', '--max-days=2', "--save={$f}");
            self::assertSame(0, $r['code'], $r['out']);
            self::assertStringContainsString('PART CHECK MORE 2026-11-05', $r['out']);
            self::assertStringNotContainsString('PART CHECK NOTE', $r['out'], 'a check from the first day makes its file: nothing to say');
            self::assertSame($want('2026-11-03', '2026-11-04'), file_get_contents($f));
            self::assertSame(0, (int) self::$db->value("SELECT COUNT(*) FROM owner_day_fact WHERE channel_id = ? AND day = '2026-11-04'", [$ch]));
            self::assertStringContainsString(json_encode(['ch' => $ch, 'day' => '2026-11-04', 'pr' => 0]) . "\n", (string) file_get_contents($f), 'a store-day with no row: pr 0');
            self::assertSame(2 * count($chs), substr_count((string) file_get_contents($f), "\n"), 'one line per store-day compared');
            // the file lost: the next run checks again from the FIRST day (it went on at 5 Nov, so the file never held 3-4 Nov: the coverage
            // gate failed on every retry)
            unlink($f);
            $r = self::cli('--part-refunded', '--check', '--max-days=1', "--save={$f}");
            self::assertSame(0, $r['code'], $r['out']);
            self::assertStringContainsString($note('2026-11-04'), $r['out']);
            self::assertStringContainsString('PART CHECK MORE 2026-11-04', $r['out']);
            self::assertSame(['checked_to' => '2026-11-03', 'verified_to' => null], $progress());
            self::assertSame($want('2026-11-03', '2026-11-03'), file_get_contents($f));
            clearstatcache();
            self::assertSame(0600, fileperms($f) & 0777);
            // it goes on (the file holds every day checked): no note
            $r = self::cli('--part-refunded', '--check', '--max-days=1', "--save={$f}");
            self::assertStringNotContainsString('PART CHECK NOTE', $r['out']);
            self::assertStringContainsString('PART CHECK MORE 2026-11-05', $r['out']);
            // fewer days than the progress (4 Nov's lines lost): again from the first day, then on to today: verified, the file whole
            file_put_contents($f, $want('2026-11-03', '2026-11-03'));
            $r = self::cli('--part-refunded', '--check', '--max-days=400', "--save={$f}");
            self::assertSame(0, $r['code'], $r['out']);
            self::assertStringContainsString($note('2026-11-04'), $r['out']);
            self::assertMatchesRegularExpression('/\] PART CHECK VERIFIED ' . $today . '$/m', $r['out']);
            self::assertSame($want('2026-11-03', $today), file_get_contents($f));
            // one store's line of one day lost: again from the first day
            file_put_contents($f, str_replace(json_encode(['ch' => $ch, 'day' => '2026-11-04', 'pr' => 0]) . "\n", '', $want('2026-11-03', $today)));
            $r = self::cli('--part-refunded', '--check', '--max-days=1', "--save={$f}");
            self::assertStringContainsString($note($today), $r['out']);
            self::assertSame(['checked_to' => '2026-11-03', 'verified_to' => null], $progress(), 'no longer verified');
            self::assertSame($want('2026-11-03', '2026-11-03'), file_get_contents($f));
            $r = self::cli('--part-refunded', '--check', '--max-days=400', "--save={$f}");
            self::assertMatchesRegularExpression('/\] PART CHECK VERIFIED ' . $today . '$/m', $r['out']);
            // verified and whole: a check again compares nothing, says nothing, appends nothing
            $r = self::cli('--part-refunded', '--check', '--max-days=400', "--save={$f}");
            self::assertSame(0, $r['code'], $r['out']);
            self::assertStringNotContainsString('PART CHECK NOTE', $r['out']);
            self::assertSame($want('2026-11-03', $today), file_get_contents($f));
            // verified, then the file lost: no longer verified until every day is checked again (--publish refuses meanwhile)
            unlink($f);
            $r = self::cli('--part-refunded', '--check', '--max-days=1', "--save={$f}");
            self::assertStringContainsString($note($today), $r['out']);
            self::assertSame(['checked_to' => '2026-11-03', 'verified_to' => null], $progress());
            $p = self::cli('--part-refunded', '--publish');
            self::assertSame(1, $p['code'], $p['out']);
            self::assertStringContainsString('PART PUBLISH REFUSED', $p['out']);
        } finally {
            self::rmTree($dir, ['save.jsonl']);
        }
    }

    /**
     * Round 3 (the Codex re-check, Medium: a concurrent check could restore readiness after unmark): a check (or a publish) takes the job's lock
     * BEFORE it reads the progress, the mark and the range. Here it waits on a read of the shops (the test holds the table) while the undo's
     * --unmark runs: before the fix the check had read "checked to today" first and, the unmark done, marked the stale range whole again.
     */
    public function testAnUnmarkWhileACheckOrAPublishStartsNeverLeavesAMarkOrAVerification(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $this->listing($site, '9400009', $this->item('legacy'));
        $s = new OrderSnapshots(self::$db);
        self::order($s, $ch, '9450001', '2026-11-03T09:00:00Z', [self::sl('9450101', 500), self::sl('9450102', 500, true)], [self::parcel('odl:61', '2026-11-03T12:00:00Z', true)]);
        $today = self::today();
        $dir = self::tmpDir();
        $names = [];
        try {
            foreach (['--check', '--publish'] as $n => $mode) {
                // checked and verified to today, not published: what a check (or a publish) finds just before the undo's unmark
                self::$db->exec("INSERT INTO profit_job (job, mark_at, ran_at, summary) VALUES ('owner_day_fact_part', NULL, UTC_TIMESTAMP(6), ?) AS n "
                    . 'ON DUPLICATE KEY UPDATE mark_at = NULL, summary = n.summary', [json_encode(['from' => '2026-11-03', 'applied_to' => $today, 'checked_to' => $today,
                    'verified_to' => $today], JSON_THROW_ON_ERROR)]);
                $lk = \CW\Tests\Support\TestDb::connect();
                $lk->pdo()->exec('LOCK TABLES channel WRITE');
                array_push($names, "c{$n}.out", "c{$n}.err", "u{$n}.out", "u{$n}.err");
                try {
                    $run = self::spawn($dir, "c{$n}", '--part-refunded', $mode);
                    self::waitFor($run, 'SELECT id FROM channel ORDER BY id');
                    $unmark = self::spawn($dir, "u{$n}", '--part-refunded', '--unmark', '--wait=60');
                    // the unmark ends (the other had not taken the job's lock yet) or waits for that lock (it had: a second or more)
                    self::waitFor($unmark, 'GET_LOCK', true, 1);
                } finally {
                    $lk->pdo()->exec('UNLOCK TABLES');
                }
                $r = self::finish($run);
                $u = self::finish($unmark);
                self::assertSame(0, $u['code'], $u['out']);
                self::assertStringContainsString('PART UNMARKED', $u['out']);
                self::assertNull(OwnerDayFacts::partReady(self::$db), "{$mode}: no mark after the unmark ({$r['out']})");
                self::assertSame(['from' => null, 'applied_to' => null, 'checked_to' => null, 'verified_to' => null], OwnerDayFacts::partProgress(self::$db),
                    "{$mode}: no progress after the unmark ({$r['out']})");
            }
        } finally {
            self::rmTree($dir, $names);
        }
    }

    /**
     * Round 3 (the Codex re-check, High: undo can strand a paused install): 0097 added the column but the install stopped before it was
     * recorded; the undo runs --part-refunded --unmark with this release's code, which refused every job while a migration is pending. Now that
     * ONE command runs when the only pending migration is 0097 and its column is there; everything else still refuses.
     */
    public function testOnlyThePartUnmarkRunsWhile0097IsAppliedButNotRecorded(): void
    {
        $m97 = self::$db->one("SELECT * FROM schema_migrations WHERE version = '0097_part_refunded.sql'");
        $m96 = self::$db->one("SELECT * FROM schema_migrations WHERE version = '0096_paypal_choice.sql'");
        self::assertNotNull($m97);
        self::assertNotNull($m96);
        $put = static function (array $r): void {
            if (self::$db->value('SELECT COUNT(*) FROM schema_migrations WHERE version = ?', [$r['version']]) == 0) {
                self::$db->exec('INSERT INTO schema_migrations (' . implode(', ', array_keys($r)) . ') VALUES (' . implode(', ', array_fill(0, count($r), '?')) . ')', array_values($r));
            }
        };
        $published = static function (): void {
            self::$db->exec("INSERT INTO profit_job (job, mark_at, ran_at, summary) VALUES ('owner_day_fact_part', '2026-12-01 10:00:00', '2026-12-01 10:00:00', ?) AS n "
                . 'ON DUPLICATE KEY UPDATE mark_at = n.mark_at, summary = n.summary', ['{"from": "2026-11-03", "applied_to": "2026-12-01", "checked_to": "2026-12-01", "verified_to": "2026-12-01"}']);
        };
        $published();
        $refuses = static function (string $why, string $pending, array ...$runs): void {
            foreach ($runs as $args) {
                $r = self::cli(...$args);
                self::assertSame(3, $r['code'], "{$why}, " . implode(' ', $args) . ": {$r['out']}");
                self::assertStringContainsString("(pending: {$pending})", $r['out'], $why);
                self::assertNotNull(OwnerDayFacts::partReady(self::$db), "{$why}: the mark untouched");
            }
        };
        self::$db->exec("DELETE FROM schema_migrations WHERE version = '0097_part_refunded.sql'");
        try {
            // the paused install's state (0097 ran, not recorded): the unmark runs, says so, and takes the mark and the progress off
            $u = self::cli('--part-refunded', '--unmark', '--wait=5');
            self::assertSame(0, $u['code'], $u['out']);
            self::assertStringContainsString('PART UNMARKED', $u['out']);
            self::assertStringContainsString('0097_part_refunded.sql', $u['out'], 'it names the pending migration it ran with');
            self::assertNull(OwnerDayFacts::partReady(self::$db));
            self::assertSame(['from' => null, 'applied_to' => null, 'checked_to' => null, 'verified_to' => null], OwnerDayFacts::partProgress(self::$db));
            $published();
            // every other command of the file refuses, the backfill's other modes too
            $refuses('only 0097 pending', '0097_part_refunded.sql', ['--part-refunded', '--check'], ['--part-refunded', '--publish'], ['--part-refunded', '--apply'],
                ['--part-refunded'], ['--owner-facts', '--unmark'], ['--days=1', '--check'], ['--part-refunded', '--unmark', '--max-days=3']);
            // another migration pending too: refused
            self::$db->exec("DELETE FROM schema_migrations WHERE version = '0096_paypal_choice.sql'");
            $refuses('0096 pending too', '0096_paypal_choice.sql, 0097_part_refunded.sql', ['--part-refunded', '--unmark']);
            $put($m96);
            // 0097's column not there (it never ran): refused
            self::$db->exec('ALTER TABLE owner_day_fact DROP COLUMN part_refunded');
            try {
                $refuses('no column', '0097_part_refunded.sql', ['--part-refunded', '--unmark']);
            } finally {
                foreach (\CW\Schema\SqlSplitter::split((string) file_get_contents(dirname(__DIR__, 3) . '/migrations/0097_part_refunded.sql')) as $st) {
                    self::$db->pdo()->exec($st);
                }
            }
            self::assertTrue(OwnerDayFacts::partColumn(self::$db), 'the column back as 0097 makes it');
            $u = self::cli('--part-refunded', '--unmark');
            self::assertSame(0, $u['code'], 'the column back, only 0097 pending: the unmark runs again: ' . $u['out']);
        } finally {
            $put($m96);
            $put($m97);
        }
        self::assertSame(0, self::cli('--part-refunded')['code'], 'recorded again: the dry run runs');
    }
}
