<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Profit\OrderSnapshots;
use CW\Profit\OwnerDayFacts;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Ui\Words;

/**
 * OV18 (the owner, 8 Dec 2026, after the Dashboard's "Sent in part and follow-ups" counted Vape and Go order 1406347 as sent in part - 11 of
 * its 12 items went, the 12th was never packed and was cancelled and refunded: "then you have to fix that tab. i need those in seperate
 * coloum"): the orders sent in part in two columns, "rest refunded" (a cancelled line that is no swap, and the part parcel the only live
 * parcel that sends goods) and "rest to follow" (every other); the two add up to the orders sent in part; over SPLIT_MAX_DAYS days the one
 * column as before. Seen failing on 38a1bdc0 (no split).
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
    private static function order(OrderSnapshots $s, int $ch, string $ref, string $paid, array $lines, array $parcels): void
    {
        $s->store($ch, $ref, ['v' => 1, 'version' => 1000, 'order_no' => 'VPG' . $ref, 'status' => 'completed', 'placed_at' => $paid, 'paid_at' => $paid,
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

    public function testTheOrdersSentInPartSplitIntoRestRefundedAndRestToFollow(): void
    {
        $site = $this->site('vapeandgo', 'live');
        $ch = (int) $site->channelId;
        $this->listing($site, '9400009', $this->item('legacy'));
        $s = new OrderSnapshots(self::$db);
        $paid = '2026-11-03T09:00:00Z';
        $label = '2026-11-03T12:00:00Z';
        // A (order 1406347's case): 11 items went in a part parcel, the 12th was cancelled and refunded: rest refunded
        $a = [];
        for ($i = 1; $i <= 12; $i++) {
            $a[] = self::sl((string) (9410100 + $i), 500, $i === 12);
        }
        self::order($s, $ch, '9410001', $paid, $a, [self::parcel('odl:11', $label, true)]);
        // B: a part parcel, nothing cancelled: the rest still waits (rest to follow)
        self::order($s, $ch, '9410002', $paid, [self::sl('9410201', 500), self::sl('9410202', 500)], [self::parcel('odl:12', $label, true)]);
        // C: a part parcel, a line cancelled, and a later parcel that took the rest: rest to follow (it was sent later)
        self::order($s, $ch, '9410003', $paid, [self::sl('9410301', 500), self::sl('9410302', 500, true), self::sl('9410303', 500)],
            [self::parcel('odl:13', $label, true), self::parcel('odl:14', '2026-11-05T12:00:00Z', false)]);
        // D: as A, and the customer's return label (orl:) sends nothing: rest refunded
        self::order($s, $ch, '9410004', $paid, [self::sl('9410401', 500), self::sl('9410402', 500, true)],
            [self::parcel('odl:15', $label, true), self::parcel('orl:16', '2026-11-09T12:00:00Z', false)]);
        // E: a line cancelled but the parcel was whole (no part parcel): not sent in part at all
        self::order($s, $ch, '9410005', $paid, [self::sl('9410501', 500), self::sl('9410502', 500, true)], [self::parcel('odl:17', $label, false)]);
        // F: as A, but its cancelled line is a swap whose replacement was sent (sale_line.swap_kept): rest to follow
        self::order($s, $ch, '9410006', $paid, [self::sl('9410601', 500), self::sl('9410602', 500, true)], [self::parcel('odl:18', $label, true)]);
        // G: paid the next day, as A: rest refunded on ITS paid day
        self::order($s, $ch, '9410007', '2026-11-04T09:00:00Z', [self::sl('9410701', 500), self::sl('9410702', 500, true)], [self::parcel('odl:19', '2026-11-04T12:00:00Z', true)]);
        OwnerDayFacts::markReady(self::$db, '2026-01-01', '2026-11-30', '2026-11-30 12:00:00');
        self::$db->exec("UPDATE sale_line SET swap_kept = 1 WHERE channel_id = ? AND line_id = '9410602'", [$ch]);
        try {
            self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, '2026-11-03'), 'the facts are whole');
            $r = OwnerDayFacts::read(self::$db, '2026-11-01', '2026-11-30', [$ch]);
            self::assertSame(5, $r['partial']['days']['2026-11-03']['part'], 'A, B, C, D, F are sent in part (E is not)');
            self::assertSame(['refunded' => 2, 'to_follow' => 3], $r['partial']['split']['days']['2026-11-03'] ?? null, 'A and D rest refunded; B, C, F rest to follow');
            self::assertSame(['refunded' => 1, 'to_follow' => 0], $r['partial']['split']['days']['2026-11-04'] ?? null, 'G on its own paid day');
            self::assertSame(['refunded' => 3, 'to_follow' => 3], $r['partial']['split']['total']);
            self::assertSame($r['partial']['total']['part'], $r['partial']['split']['total']['refunded'] + $r['partial']['split']['total']['to_follow'], 'the two add up');
            self::assertSame(['2026-11-03' => 2, '2026-11-04' => 1], OwnerDayFacts::partRefunded(self::$db, '2026-11-01', '2026-11-30', [$ch]));
            // over SPLIT_MAX_DAYS days: not split (the one column of all of them)
            $long = OwnerDayFacts::read(self::$db, '2026-08-01', '2026-11-30', [$ch]);
            self::assertGreaterThan(OwnerDayFacts::SPLIT_MAX_DAYS, \CW\Expenses\RegularCostMath::days('2026-08-01', '2026-11-30'));
            self::assertNull($long['partial']['split']);
            self::assertSame(6, $long['partial']['total']['part']);

            // the page: two columns and the note in plain words; over the days, the one column and a note to choose fewer days
            $web = $this->signIn($this->uiUser('finance'));
            $page = $web->get('/ui/profit/dashboard', ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30']);
            self::assertSame(200, $page->status, $page->describe());
            [$head, $row, $foot] = self::table($page, \CW\Ui\Html::day('2026-11-03'));
            self::assertSame([Words::DASH['day_col'], Words::DASH['part_refunded'], Words::DASH['part_to_follow'], Words::DASH['multi_orders'],
                Words::DASH['follow_parcels'], Words::DASH['resent_orders']], $head);
            self::assertSame(['2', '3'], array_slice($row, 1, 2), '3 Nov: rest refunded 2, rest to follow 3');
            self::assertSame([Words::DASH['total'], '3', '3'], array_slice($foot, 0, 3));
            self::assertStringContainsString(Words::DASH['part_split_note'], $page->body);
            $over = $web->get('/ui/profit/dashboard', ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-08-01', 'to' => '2026-11-30']);
            self::assertSame(200, $over->status, $over->describe());
            [$head2, $row2] = self::table($over, \CW\Ui\Html::day('2026-11-03'));
            self::assertSame(Words::DASH['part_orders'], $head2[1] ?? null);
            self::assertSame('5', $row2[1] ?? null);
            self::assertStringContainsString(htmlspecialchars(Words::say('DASH', 'part_split_over', OwnerDayFacts::SPLIT_MAX_DAYS), ENT_QUOTES), $over->body);
        } finally {
            self::$db->exec("UPDATE sale_line SET swap_kept = 0 WHERE channel_id = ? AND line_id = '9410602'", [$ch]);
        }
    }
}
