<?php

declare(strict_types=1);

namespace CW\Tests\Integration\Reorder;

use CW\Caller;
use CW\Clock;
use CW\Reorder\DraftPos;
use CW\Reorder\Explain;
use CW\Reorder\ReorderLater;
use CW\Reorder\ReorderLines;
use CW\Reorder\ReorderList;
use CW\Reorder\ReorderRefresh;
use CW\Suppliers\SupplierItems;
use CW\Tests\Integration\Arrivals\ArrivalsTestCase;
use CW\Tests\Integration\Suppliers\SupplierPriceFixtures;

/**
 * "Supplier has none" (CW-1303; docs/decisions.md RF5): a product left off what to buy for 3, 7 or 14 days, for one supplier; back by itself on the day,
 * at once when goods of it are booked or are on their way, when another supplier is its main one, or when a person says so; never hidden while another
 * supplier brought it lately. Worked out at every read: nothing has to be cleaned up.
 */
final class ReorderLaterTest extends ArrivalsTestCase
{
    use ReorderFixtures;
    use SupplierPriceFixtures;

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    /** The receiving tests' own setting() (it also rebuilds the services), not the reorder fixtures'. */
    protected function setting(string $key, string $json): void
    {
        parent::setting($key, $json);
    }

    private function later(?string $utc = null): ReorderLater
    {
        return new ReorderLater(self::$db, $utc === null ? null : static fn (): \DateTimeImmutable => new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
    }

    /** The moment now, as a row's read time. */
    private static function seen(string $modify = 'now'): string
    {
        return Clock::db(Clock::now()->modify($modify));
    }

    /** @return array<int, bool> sku => hidden (true) or only marked (false) */
    private function hides(?string $utc = null): array
    {
        $out = array_map(static fn (array $h): bool => $h['hides'], $this->later($utc)->now());
        ksort($out);
        return $out;
    }

    private static function auditRows(string $action): int
    {
        return (int) self::$db->value('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$action]);
    }

    public function testHiddenForSomeDaysAndBackByItselfAtMidnightInTheUk(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        $r = $this->later('2026-12-23 23:30:00')->hide($s['buyer'], $s['b'], $s1, 3, '2026-12-23 23:20:00.000000');
        self::assertSame([$s['b'], 'Elux Legend Cola', '2026-12-26'], [$r['sku_id'], $r['name'], $r['until']]);
        $h = $this->later('2026-12-24 12:00:00')->now()[$s['b']];
        self::assertSame([$s1, 'Elux Wholesale', '2026-12-26', '2026-12-23', true, null], [$h['supplier_id'], $h['supplier'], $h['until'], $h['on'], $h['hides'], $h['instead']]);
        self::assertSame((string) self::$db->value('SELECT display_name FROM staff_user WHERE id = ?', [$s['buyer']->staffUserId]), $h['by']);
        self::assertSame([[$s['b'] => true], []], [$this->hides('2026-12-25 23:59:59'), $this->hides('2026-12-26 00:00:00')]);
        // Summer time: the day turns at 23:00 UTC.
        self::assertSame('2026-07-09', $this->later('2026-07-01 23:30:00')->hide($s['buyer'], $s['c'], (int) $s['s2']['id'], 7, '2026-07-01 23:00:00.000000')['until'], 'half past midnight on 2 July');
        self::assertSame([true, false], [isset($this->hides('2026-07-08 22:59:59')[$s['c']]), isset($this->hides('2026-07-08 23:00:00')[$s['c']])]);
        // Only some products asked for.
        self::assertSame([$s['b']], array_keys($this->later('2026-12-24 12:00:00')->now([$s['b'], $s['a']])));
        self::assertSame([], $this->later('2026-12-24 12:00:00')->now([$s['a']]));
        self::assertSame([], $this->later('2026-12-24 12:00:00')->now([]));
        self::assertSame(2, self::auditRows('reorder.later'));
    }

    public function testGoodsBookedOrOnTheirWaySinceBringItBack(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        $desk = $this->staffUser('purchasing_desk');
        $first = $this->came($desk, $s1, [self::row($s['b'], '0.8000', 1, 10)], 5); // before it was hidden: it is hidden all the same
        $seen = self::seen('+31 seconds'); // read well after that delivery was booked
        $this->later(self::seen('+32 seconds'))->hide($s['buyer'], $s['b'], $s1, 7, $seen);
        self::assertSame([$s['b'] => true], $this->hides());
        // A delivery booked after: back at once. (The list was read 30 seconds after the first one was booked: that one was known, a later one was not.)
        self::$db->exec('UPDATE reorder_later SET seen_at = DATE_ADD((SELECT posted_at FROM document WHERE id = ?), INTERVAL 30 SECOND) WHERE sku_id = ?', [$first->id, $s['b']]);
        self::assertSame([$s['b'] => true], $this->hides(), 'the first delivery was known');
        $g = $this->came($desk, $s1, [self::row($s['b'], '0.8000', 1, 10)], 1); // it came yesterday, booked now
        self::assertSame([], $this->hides());
        $this->docs->reverse($desk, $g->id, 'entered_in_error', null);
        self::assertSame([$s['b'] => true], $this->hides(), 'taken back: it did not come after all');
        // Of this product, not of another; kept goods only.
        $this->came($desk, $s1, [self::row($s['a'], '1.9000', 1, 24), self::row($s['b'], '0.8000', 1, 10)], 0, [2 => ['short_units' => '10']]);
        self::assertSame([$s['b'] => true], $this->hides());
        // On its way on a supplier's final invoice since: back; that invoice cancelled: hidden again.
        ['desk' => $d2, 'buyer' => $b2, 'supplier' => $sup] = $this->people('Sends it Ltd');
        $x = $this->invoiceOfOrder($d2, $b2, (int) $sup['id'], 4);
        self::$db->exec('UPDATE supplier_item SET is_preferred = 1 WHERE sku_id = ?', [$x['sku']]);
        $this->later()->hide($b2, $x['sku'], (int) $sup['id'], 14, self::seen('-1 minute'));
        self::assertTrue($this->hides()[$x['sku']]);
        $p = $this->invoices->submit($d2, $x['doc']->id, $x['doc']->version);
        self::assertArrayNotHasKey($x['sku'], $this->hides());
        $this->invoices->reverse($d2, $p->id, 'entered_in_error', null);
        self::assertTrue($this->hides()[$x['sku']]);
    }

    public function testNotHiddenWhileAnotherSupplierBroughtItLately(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $desk = $this->staffUser('purchasing_desk');
        $this->came($desk, $s2, [self::row($s['b'], '0.7000')], 5);
        $this->later(self::seen('+41 seconds'))->hide($s['buyer'], $s['b'], $s1, 7, self::seen('+40 seconds')); // read well after that delivery was booked
        $h = $this->later()->now()[$s['b']];
        self::assertSame([false, ['supplier_id' => $s2, 'supplier' => 'Mary Distribution', 'on' => self::day('-5 days')]], [$h['hides'], $h['instead']]);
        // We do not order there (yet, or any more): then it is hidden. Longer than 90 days ago: hidden too.
        self::$db->exec("UPDATE supplier SET status = 'pending_approval' WHERE id = ?", [$s2]);
        self::assertSame([true, null], [$this->later()->now()[$s['b']]['hides'], $this->later()->now()[$s['b']]['instead']]);
        self::$db->exec("UPDATE supplier SET status = 'active' WHERE id = ?", [$s2]);
        self::assertSame([$s['b'] => false], $this->hides());
        $far = self::seen('+86 days'); // hidden again 91 days after it came
        $this->later($far)->hide($s['buyer'], $s['b'], $s1, 7, $far);
        self::assertSame([$s['b'] => true], $this->hides($far));
        // Its main supplier is another one now: that one may well have it.
        $of2 = $this->supply($s['buyer'], $s2, $s['b'], 5, '3.0000', '-1 day');
        self::$db->exec('UPDATE supplier_item SET is_preferred = 0 WHERE sku_id = ?', [$s['b']]);
        self::$db->exec('UPDATE supplier_item SET is_preferred = 1 WHERE id = ?', [$of2['id']]);
        self::assertSame([], $this->hides());
    }

    public function testWhoMayAndWhatIsRefused(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $desk = $this->staffUser('purchasing_desk');
        foreach (['reviewer', 'purchasing_desk', 'admin'] as $role) {
            $this->refusedCode('role_not_allowed', fn () => $this->later()->hide($this->staffUser($role), $s['b'], $s1, 7, self::seen('-1 minute')));
            $this->refusedCode('role_not_allowed', fn () => $this->later()->again($this->staffUser($role), $s['b'], $s1));
        }
        $this->refusedCode('staff_required', fn () => $this->later()->hide(Caller::system('test'), $s['b'], $s1, 7, self::seen('-1 minute')));
        foreach ([0, 5, 30] as $days) {
            $this->refusedCode('bad_later', fn () => $this->later()->hide($s['buyer'], $s['b'], $s1, $days, self::seen('-1 minute')));
        }
        $this->refusedCode('bad_later', fn () => $this->later()->hide($s['buyer'], $s['b'], $s1, 7, 'yesterday'));
        $this->refusedCode('bad_later', fn () => $this->later()->hide($s['buyer'], $s['b'], $s1, 7, self::seen('+1 hour')), 'a page is never read in the future');
        $this->refusedCode('unknown_item', fn () => $this->later()->hide($s['buyer'], 999_999, $s1, 7, self::seen('-1 minute')));
        $this->refusedCode('later_changed', fn () => $this->later()->hide($s['buyer'], $s['b'], $s2, 7, self::seen('-1 minute')), 'not its main supplier (any more)');
        $this->refusedCode('later_changed', fn () => $this->later()->hide($s['buyer'], $s['d'], $s1, 7, self::seen('-1 minute')), 'it has none');
        // Delivered since the person looked.
        $this->came($desk, $s1, [self::row($s['b'], '0.8000', 1, 10)], 0);
        $this->refusedCode('later_delivered', fn () => $this->later()->hide($s['buyer'], $s['b'], $s1, 7, self::seen('-5 minutes')));
        self::assertSame([[], 0, 0], [$this->hides(), (int) self::$db->value('SELECT COUNT(*) FROM reorder_later'), self::auditRows('reorder.later')], 'nothing was written');
    }

    public function testTwoPeopleAndShowItAgain(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        $seen = self::seen('-1 minute');
        $this->later()->hide($s['buyer'], $s['b'], $s1, 3, $seen);
        $this->later()->hide($s['buyer'], $s['b'], $s1, 3, $seen); // the same press twice
        self::assertSame(1, self::auditRows('reorder.later'));
        $manager = $this->staffUser('purchasing_manager');
        $r = $this->later()->hide($manager, $s['b'], $s1, 14, self::seen('-30 seconds'));
        self::assertSame(self::day('+14 days'), $r['until'], 'the last press counts, and the row says whose it is');
        self::assertSame([(string) self::$db->value('SELECT display_name FROM staff_user WHERE id = ?', [$manager->staffUserId]), 14],
            [$this->later()->now()[$s['b']]['by'], $this->later()->now()[$s['b']]['days']]);
        self::assertSame([1, 2], [(int) self::$db->value('SELECT COUNT(*) FROM reorder_later'), self::auditRows('reorder.later')]);
        self::assertSame('Elux Legend Cola', $this->later()->again($s['buyer'], $s['b'], $s1)['name'] ?? null);
        self::assertSame([], $this->hides());
        self::assertSame([self::day('today'), 1], [(string) self::$db->value('SELECT until_on FROM reorder_later'), self::auditRows('reorder.later_end')], 'kept, ended today');
        self::assertNotNull($this->later()->again($s['buyer'], $s['b'], $s1), 'already back: nothing to do, no error');
        self::assertSame(1, self::auditRows('reorder.later_end'));
        $this->later()->hide($s['buyer'], $s['b'], $s1, 7, self::seen('-1 second'));
        self::assertSame([$s['b'] => true], $this->hides(), 'hidden again the same day');
    }

    /** The final Codex review, finding 14: "Show it again now" ends the hiding the person saw, never one said since of another main supplier. */
    public function testShowItAgainEndsOnlyTheHidingOfTheSupplierSeen(): void
    {
        $s = $this->listScenario();
        [$s1, $s2] = [(int) $s['s1']['id'], (int) $s['s2']['id']];
        $this->later()->hide($s['buyer'], $s['b'], $s1, 7, self::seen('-1 minute'));
        // Another main supplier since, and somebody was told that this one has none either.
        (new SupplierItems(self::$db))->create($s['buyer'], $s2, $s['b'], ['units_per_pack' => '6', 'is_preferred' => '1'], ['pack_price' => '5.00']);
        $manager = $this->staffUser('purchasing_manager');
        $this->later()->hide($manager, $s['b'], $s2, 14, self::seen('-30 seconds'));
        $rows = fn (): array => self::$db->all('SELECT supplier_id, until_on FROM reorder_later WHERE sku_id = ? ORDER BY supplier_id', [$s['b']]);
        $was = $rows();
        $e = $this->refusedCode('again_changed', fn () => $this->later()->again($s['buyer'], $s['b'], $s1));
        self::assertSame([409, $s['b'], $was, [$s['b'] => true], 0], [$e->httpStatus, $e->detail['sku_id'] ?? null, $rows(), $this->hides(), self::auditRows('reorder.later_end')], 'nothing changed');
        // The one on the page now: ended, and only it; pressed twice it is one.
        self::assertSame('Elux Legend Cola', $this->later()->again($s['buyer'], $s['b'], $s2)['name'] ?? null);
        self::assertSame([[], 1], [$this->hides(), self::auditRows('reorder.later_end')]);
        self::assertSame([(string) $was[0]['until_on'], self::day('today')], array_map('strval', array_column($rows(), 'until_on')), 'the other supplier\'s stays as it was');
        $this->later()->again($s['buyer'], $s['b'], $s2);
        self::assertSame(1, self::auditRows('reorder.later_end'));
    }

    /** The list leaves the hidden ones out, with the same condition for the rows, the count and the sums; the totals of the whole list. */
    public function testTheListTheHiddenOnesAndTheTotals(): void
    {
        $s = $this->listScenario(); // A 12 a day, C 5, B 2, D 1 (no supplier: no price), all to buy; E 3 never
        $this->refreshLines();
        $lines = new ReorderLines(self::$db);
        $f = ReorderList::filters([]);
        $p = $lines->page($f, 1, 2);
        // A 5 × £45 + C 20 × £12 + B 3 × £8 = £489.00; D has no price.
        self::assertSame([4, ['urgent' => 4, 'buy' => 0, 'value_e4' => 489 * 10_000, 'no_price' => 1, 'fast' => 4]], [$p['total'], $p['sums']], 'the whole list, not the two lines of the page');
        self::assertCount(2, $p['lines']);
        $hidden = [$s['c'], $s['e']];
        $p = $lines->page($f + ['hide' => $hidden], 1, 200);
        self::assertSame([[$s['a'], $s['b'], $s['d']], 3, 249 * 10_000, 3], [array_column($p['lines'], 'sku_id'), $p['total'], $p['sums']['value_e4'], $p['sums']['urgent']]);
        self::assertSame([$s['a'], $s['b'], $s['d']], $lines->ids($f + ['hide' => $hidden]), 'the download too');
        $p = $lines->page($f + ['only' => $hidden], 1, 200);
        self::assertSame([[$s['c']], 1, 1], [array_column($p['lines'], 'sku_id'), $p['total'], $p['sums']['fast']], 'E is not to buy anyway');
        self::assertSame(0, $lines->page($f + ['only' => []], 1, 200)['total'], 'none of none');
        // Every product: the sums count what is shown; with A not urgent any more.
        self::$db->exec('UPDATE reorder_line SET urgent = 0 WHERE sku_id = ?', [$s['a']]);
        $all = $lines->page(ReorderList::filters(['show' => 'all']), 1, 200);
        self::assertSame([5, 4, 1, 1], [$all['total'], $all['sums']['urgent'], $all['sums']['buy'], $all['sums']['no_price']], 'E is urgent and never bought; D has no price');
        // Bought for 14 days: A 9 × £45 + C 20 × £12 + B 5 × £8 = £685.00.
        $n = $lines->page(ReorderList::filters(['buy_for' => '14']), 1, 1);
        self::assertSame([4, ['urgent' => 3, 'buy' => 1, 'value_e4' => 685 * 10_000, 'no_price' => 1, 'fast' => 4]], [$n['total'], $n['sums']]);
        $n = $lines->page(ReorderList::filters(['buy_for' => '14']) + ['hide' => $hidden], 1, 1);
        self::assertSame([3, 445 * 10_000], [$n['total'], $n['sums']['value_e4']]);
        // For every filter: the sums are those of the lines themselves.
        foreach ([[], ['show' => 'all'], ['below' => '1'], ['urgent' => '1'], ['brand' => 'elux'], ['q' => 'elux legend'], ['supplier' => (string) $s['s1']['id']]] as $q) {
            foreach ([null, '1', '30'] as $days) {
                $g = ReorderList::filters($q + ['buy_for' => $days]);
                $x = $lines->page($g, 1, 200);
                $l = $x['lines'];
                // The stored flag was changed by hand above (the compact row only): read it back for the comparison.
                $urgent = array_map('intval', self::$db->column('SELECT sku_id FROM reorder_line WHERE urgent = 1'));
                $is = static fn (array $r): bool => in_array((int) $r['sku_id'], $urgent, true);
                self::assertSame([count($l), count(array_filter($l, $is)), count(array_filter($l, static fn (array $r): bool => !$is($r) && $r['packs'] > 0)),
                    array_sum(array_map(static fn (array $r): int => (int) ($r['value_e4'] ?? 0), $l)), count(array_filter($l, static fn (array $r): bool => $r['packs'] > 0 && $r['pack_price'] === null))],
                    [$x['total'], $x['sums']['urgent'], $x['sums']['buy'], $x['sums']['value_e4'], $x['sums']['no_price']], json_encode($q) . " {$days}");
            }
        }
    }

    /** A line hidden by somebody after the page was drawn is not ordered; one the page showed as hidden is. */
    public function testADraftLeavesOutWhatWasHiddenMeanwhile(): void
    {
        $s = $this->listScenario();
        $s1 = (int) $s['s1']['id'];
        $drafts = new DraftPos(self::$db, $this->pos, new ReorderList(self::$db, $this->pos), new ReorderRefresh(self::$db, $this->pos));
        $this->later()->hide($s['buyer'], $s['b'], $s1, 7, self::seen('-1 minute'));
        $by = (string) self::$db->value('SELECT display_name FROM staff_user WHERE id = ?', [$s['buyer']->staffUserId]);
        $picks = [['sku_id' => $s['a'], 'packs' => 2], ['sku_id' => $s['b'], 'packs' => 1]];
        $r = $drafts->create($s['buyer'], $picks, 'cw', null, null, []);
        self::assertSame([[1], [[$s['b'], 'later', 'hidden until ' . Explain::date(self::day('+7 days')) . " by {$by}: Elux Wholesale has none"]]],
            [array_column($r['drafts'], 'lines'), array_map(static fn (array $x): array => [$x['sku_id'], $x['why'], $x['reason']], $r['skipped'])]);
        $r = $drafts->create($s['buyer'], $picks, 'cw', null, null, [$s['b']]);
        self::assertSame([[2], []], [array_column($r['drafts'], 'lines'), $r['skipped']], 'the page said it is hidden and it was ticked all the same');
        $r = $drafts->create($s['buyer'], $picks);
        self::assertSame([[2], []], [array_column($r['drafts'], 'lines'), $r['skipped']], 'a caller that says nothing of it: as before');
    }
}
