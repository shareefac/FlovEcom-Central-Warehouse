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
        self::assertStringNotContainsString(htmlspecialchars(Words::DASH['part_split_note'], ENT_QUOTES), $page->body);
        // ... its check marks it whole (every day already right: the writers kept it), then the two columns and the note in plain words
        $c = self::cli('--part-refunded', '--check', '--max-days=400');
        self::assertSame(0, $c['code'], $c['out']);
        self::assertStringContainsString('PART CHECK MARKED', $c['out']);
        $page = $web->get('/ui/profit/dashboard', $q);
        [$head, $row3, $foot] = self::table($page, \CW\Ui\Html::day('2026-11-03'));
        self::assertSame([Words::DASH['day_col'], Words::DASH['part_refunded'], Words::DASH['part_to_follow'], Words::DASH['multi_orders'],
            Words::DASH['follow_parcels'], Words::DASH['resent_orders']], $head);
        self::assertSame(['2', '3'], array_slice($row3, 1, 2), '3 Nov: rest refunded 2 (A, D), rest to follow 3 (B, C, H)');
        self::assertSame([Words::DASH['total'], '3', '3'], array_slice($foot, 0, 3));
        self::assertStringContainsString(htmlspecialchars(Words::DASH['part_split_note'], ENT_QUOTES), $page->body);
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
        $c = self::cli('--part-refunded', '--check', '--max-days=400');
        self::assertSame(0, $c['code'], $c['out']);
        self::assertStringContainsString('PART CHECK MARKED', $c['out']);
        self::assertNotNull(OwnerDayFacts::partReady(self::$db));
        // marked: OV17 compares it now
        self::$db->exec("UPDATE owner_day_fact SET part_refunded = 0 WHERE channel_id = ? AND day = '2026-11-03'", [$ch]);
        self::assertNotSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-03'));
        self::$db->exec("UPDATE owner_day_fact SET part_refunded = 1 WHERE channel_id = ? AND day = '2026-11-03'", [$ch]);
        // the undo's / every apply's unmark: no mark, no progress
        $u = self::cli('--part-refunded', '--unmark');
        self::assertSame(0, $u['code'], $u['out']);
        self::assertNull(OwnerDayFacts::partReady(self::$db));
        self::assertSame(['from' => null, 'applied_to' => null, 'checked_to' => null], OwnerDayFacts::partProgress(self::$db));
        // options it refuses
        foreach ([['--part-refunded', '--apply', '--check'], ['--part-refunded', '--from=2026-11-01'], ['--part-refunded', '--channel=vapeandgo', '--apply'],
            ['--part-refunded', '--unmark', '--apply'], ['--part-refunded', '--owner-facts'], ['--restart']] as $bad) {
            self::assertSame(2, self::cli(...$bad)['code'], implode(' ', $bad));
        }
    }
}
