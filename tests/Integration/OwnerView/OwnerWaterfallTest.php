<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Profit\OwnerDashboard;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Ui\Words;

/**
 * CW-1198, the Codex review of the plan, round 1 HIGH 3 and round 2 M5 (PLAN 4.2, 7.3): the Dashboard's waterfall is Real profit's own row,
 * its signed steps add up to `real` per shop and for the started shops together; and each of the two checks guards ITS OWN picture: a
 * waterfall step that does not add up withholds the waterfall only ("this picture is being checked"; the Real profit tile stays), a day set
 * that does not add up to the row withholds the day line only ("day figures are being checked"); each failure is logged with the request id.
 */
final class OwnerWaterfallTest extends OwnerViewTestCase
{
    public function testTheSignedStepsAddUpToRealAndTheCardIsWithheldWhenTheyDoNot(): void
    {
        self::assertTrue(class_exists(OwnerDashboard::class), 'the Dashboard\'s reads exist (Profit\\OwnerDashboard)');
        $shops = self::threeShops();
        foreach (['2026-11-03' => [40000, 26000, 3000, 2500], '2026-11-04' => [12000, 9000, 800, 950]] as $day => [$sale, $cost, $del, $delCost]) {
            self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost, delivery_ex, delivery_cost, fee_cost) VALUES (?, ?, 4, 9, ?, ?, ?, ?, 90)',
                [$shops['vapeandgo'], $day, $sale, $cost, $del, $delCost]);
        }
        $owner = $this->ownerUser();
        $web = $this->signIn($owner);
        $q = ['store' => (string) $shops['vapeandgo'], 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'];
        $page = $web->get('/ui/profit/dashboard', $q);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        $wf = OwnerDashboard::waterfall((new \CW\Expenses\ExpenseViews(self::$db))->realProfit('2026-11-01', '2026-11-30', $shops['vapeandgo']));
        self::assertSame($wf['real'], array_sum(array_map(static fn (array $s): int => $s['amount'], $wf['steps'])), 'the signed steps add up to real');
        self::assertTrue($wf['ok']);
        self::assertStringContainsString('class="wf-chart"', $page->body, 'the waterfall is drawn');
        self::assertStringContainsString('class="day-chart', $page->body, 'the day chart is drawn');
        self::assertStringNotContainsString(Words::DASH['wf_checking'], $page->text());

        // A wrong sign on one step: the waterfall alone is withheld, the Real profit tile stays, the day line stays; logged.
        OwnerDashboard::$tamper = static fn (string $what, array $data): array => $what === 'waterfall' ? (static function (array $d): array {
            $d['steps'][1]['amount'] = -$d['steps'][1]['amount'];
            return $d;
        })($data) : $data;
        self::$log = [];
        $bad = $web->get('/ui/profit/dashboard', $q);
        self::assertSame(200, $bad->status);
        self::assertStringContainsString(Words::DASH['wf_checking'], $bad->text());
        self::assertStringNotContainsString('class="wf-chart"', $bad->body);
        self::assertStringContainsString('data-tile="real"', $bad->body, 'the Real profit tile stays');
        self::assertStringNotContainsString(Words::DASH['days_checking'], $bad->text(), 'the day line is not touched');
        self::assertNotSame([], array_filter(self::$log, static fn (string $l): bool => str_contains($l, 'waterfall check')), 'logged with the request id');

        // A wrong day: the day line alone is withheld.
        OwnerDashboard::$tamper = static fn (string $what, array $data): array => $what === 'days' ? (static function (array $d): array {
            foreach ($d as $sid => $days) {
                $first = array_key_first($days);
                $d[$sid][$first]['real'] += 1;
            }
            return $d;
        })($data) : $data;
        self::$log = [];
        $bad2 = $web->get('/ui/profit/dashboard', $q);
        self::assertStringContainsString(Words::DASH['days_checking'], $bad2->text());
        self::assertStringNotContainsString(Words::DASH['wf_checking'], $bad2->text(), 'the waterfall is not touched');
        self::assertStringContainsString('class="wf-chart"', $bad2->body);
        self::assertNotSame([], array_filter(self::$log, static fn (string $l): bool => str_contains($l, 'day set check')));
        OwnerDashboard::$tamper = null;
    }

    protected function tearDown(): void
    {
        if (class_exists(OwnerDashboard::class)) {
            OwnerDashboard::$tamper = null;
        }
        parent::tearDown();
    }
}
