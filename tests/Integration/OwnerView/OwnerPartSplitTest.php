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
                self::assertSame([], OwnerDayFacts::differences(self::$db, $ch, $d), "{$when}: {$d} is what a rebuild works out");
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
        // G: paid the next day, as A: rest refunded on ITS paid day
        self::order($s, $ch, '9410007', '2026-11-04T09:00:00Z', [self::sl('9410701', 500), self::sl('9410702', 500, true)], [self::parcel('odl:19', '2026-11-04T12:00:00Z', true)]);
        $whole('every order');
        self::assertSame([4, 2], [self::fact($ch, '2026-11-03', 'part_orders'), self::fact($ch, '2026-11-03', 'part_refunded')], 'A, B, C, D sent in part; A and D rest refunded');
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
        $r = OwnerDayFacts::read(self::$db, '2026-11-01', '2026-11-30', [$ch]);
        self::assertSame(['part' => 4, 'refunded' => 2, 'to_follow' => 2], array_intersect_key($r['partial']['days']['2026-11-03'] ?? [], ['part' => 0, 'refunded' => 0, 'to_follow' => 0]));
        self::assertSame(['part' => 1, 'refunded' => 1, 'to_follow' => 0], array_intersect_key($r['partial']['days']['2026-11-04'] ?? [], ['part' => 0, 'refunded' => 0, 'to_follow' => 0]));
        self::assertSame(['part' => 5, 'refunded' => 3, 'to_follow' => 2], array_intersect_key($r['partial']['total'], ['part' => 0, 'refunded' => 0, 'to_follow' => 0]), 'the two add up');

        // the page: the two columns (no "Orders sent in part" column) and the note in plain words
        $web = $this->signIn($this->uiUser('finance'));
        $page = $web->get('/ui/profit/dashboard', ['store' => (string) $ch, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30']);
        self::assertSame(200, $page->status, $page->describe());
        [$head, $row3, $foot] = self::table($page, \CW\Ui\Html::day('2026-11-03'));
        self::assertSame([Words::DASH['day_col'], Words::DASH['part_refunded'], Words::DASH['part_to_follow'], Words::DASH['multi_orders'],
            Words::DASH['follow_parcels'], Words::DASH['resent_orders']], $head);
        self::assertSame(['2', '2'], array_slice($row3, 1, 2), '3 Nov: rest refunded 2, rest to follow 2');
        self::assertSame([Words::DASH['total'], '3', '2'], array_slice($foot, 0, 3));
        self::assertStringContainsString(htmlspecialchars(Words::DASH['part_split_note'], ENT_QUOTES), $page->body);
    }
}
