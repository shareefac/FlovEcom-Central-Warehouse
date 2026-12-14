<?php

declare(strict_types=1);

namespace CW\Tests\Integration\UiKernel;

use CW\Reorder\DemandMath;
use CW\Tests\Integration\Reorder\ReorderFixtures;
use CW\Tests\Support\KernelUiTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Html;
use CW\Ui\Words;

/**
 * CW-1211 (docs/decisions.md PG21; the owner, CW chat 11 Dec 2026): the warning "Sales data is N days old" on Home, What to buy's sales data
 * and the Sales history page judge the days Reorder uses. A store whose days come from CW's own record is judged on the record's newest day
 * (an old import is no longer "38 days old, ask Fazil to load the new sales"); when the nightly count stops, the warning says so and what to
 * do (tell the CW team), never "load the new sales". Dates are relative to today in the UK: the pages read the real clock.
 */
final class OwnSalesScreensTest extends KernelUiTestCase
{
    use ReorderFixtures;

    protected function tearDown(): void
    {
        $this->cleanReorderFixtures();
        parent::tearDown();
    }

    private static function today(): int
    {
        return DemandMath::day((new \DateTimeImmutable('now', new \DateTimeZone('Europe/London')))->format('Y-m-d'));
    }

    /** The note card of Home with that key (its words), null when Home has none. @return array{title: string, text: string, href: string}|null */
    private static function note(UiResponse $home, string $key): ?array
    {
        $xp = new \DOMXPath($home->dom());
        $li = $xp->query('//main//*[@data-card="' . $key . '"]')->item(0);
        if (!$li instanceof \DOMElement) {
            return null;
        }
        $norm = static fn (string $s): string => trim((string) preg_replace('/\s+/u', ' ', $s));
        $a = $xp->query('.//a[contains(concat(" ", @class, " "), " hm-go ")]', $li)->item(0);
        return ['title' => $norm((string) $xp->evaluate('string(.//h3)', $li)), 'text' => $norm($li->textContent),
            'href' => $a instanceof \DOMElement ? $a->getAttribute('href') : ''];
    }

    /**
     * Vape and Go: sales loaded up to 40 days ago, connected 30 days ago (T0), named for CW's own record, folded to yesterday. Home has no
     * warning; What to buy says its sales run to yesterday. Then the nightly count stops (nothing folded for the last 6 days): Home says the
     * data is 7 days old and to tell the CW team, and so do What to buy and Sales history.
     */
    public function testTheWarningFollowsTheRecordAndSaysWhatToDoWhenItStops(): void
    {
        $today = self::today();
        $vpg = $this->channelOf('vapeandgo');
        $name = (string) self::$db->value('SELECT name FROM channel WHERE id = ?', [$vpg]);
        $x = $this->brandItem('Own record screen item', 'Elux');
        $this->listingOf($vpg, '901', $x);
        $this->history($vpg, DemandMath::date($today - 120), DemandMath::date($today - 40), self::daily('901', DemandMath::date($today - 120), DemandMath::date($today - 40), 5));
        self::$db->exec("INSERT INTO channel_opening (channel_id, t0_at, t0_last_order_id) VALUES (?, ?, 1)", [$vpg, DemandMath::date($today - 30) . ' 09:00:00']);
        for ($d = $today - 30; $d <= $today - 1; $d++) {
            self::$db->exec('INSERT INTO reorder_fold_day (fold_date, folded_at, fold_rule) VALUES (?, NOW(6), 2)', [DemandMath::date($d)]);
            self::$db->exec("INSERT INTO reorder_sales_day (channel_id, external_variant_id, sale_date, units, central, folded_at) VALUES (?, '901', ?, 6, 6, NOW(6))",
                [$vpg, DemandMath::date($d)]);
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '""'); // round 2 (G3): this screen test has no stock days to wait for
        $this->builder()->rebuild(); // the demand worked out after the load (else What to buy says "new sales were loaded since")
        $buyer = $this->signIn($this->uiUser('buyer'));

        $home = $buyer->get('/ui/');
        self::assertSame(200, $home->status, $home->describe());
        self::assertNull(self::note($home, 'old_sales'), 'the import is 40 days old, but Reorder uses the record, folded to yesterday: no warning');
        $list = $buyer->get('/ui/purchasing/reorder');
        self::assertSame(200, $list->status, $list->describe());
        self::assertStringContainsString(Words::say('REORDER', 'data_from', $name, Html::day(DemandMath::date($today - 120)), Html::day(DemandMath::date($today - 1))), $list->text(),
            'What to buy: Vape and Go\'s sales run to yesterday (the import, then the record)');
        self::assertStringContainsString(Words::say('REORDER', 'fig_sales_to', Html::day(DemandMath::date($today - 1))), $list->text());
        self::assertStringNotContainsString(Words::REORDER['fig_old'], $list->text());
        self::assertStringNotContainsString(Words::REORDER['no_data'], $list->text());

        // The nightly count stops: nothing folded for the last 6 days.
        self::$db->exec('DELETE FROM reorder_sales_day WHERE sale_date > ?', [DemandMath::date($today - 7)]);
        self::$db->exec('DELETE FROM reorder_fold_day WHERE fold_date > ?', [DemandMath::date($today - 7)]);
        // round 2 (G7): the build above published its coverage (to yesterday); in this test it stands for a good build made before the stop
        self::$db->exec("DELETE FROM reorder_job WHERE job = 'demand'");
        $home = $buyer->get('/ui/');
        $note = self::note($home, 'old_sales');
        self::assertNotNull($note, 'the record is 7 days old: the warning');
        self::assertSame(sprintf(Words::TASK['old_sales']['title'], '7'), $note['title']);
        self::assertStringContainsString(Words::TASK['old_sales']['text_own'], $note['text'], 'it says the nightly count stopped and to tell the CW team');
        self::assertStringNotContainsString('load the new sales', $note['text'], 'never "ask Fazil to load the new sales": there is no file');
        self::assertSame('/ui/purchasing/sales-history', $note['href']);
        $list = $buyer->get('/ui/purchasing/reorder');
        self::assertStringContainsString(Words::say('REORDER', 'data_old_own', 7), $list->text());
        self::assertStringContainsString(Words::REORDER['fig_old'], $list->text());
        $sales = $buyer->get('/ui/purchasing/sales-history');
        self::assertSame(200, $sales->status, $sales->describe());
        self::assertStringContainsString(Words::say('REORDER_ENGINE', 'own_to', $name, Html::day(DemandMath::date($today - 29)), Html::day(DemandMath::date($today - 7))), $sales->text(),
            'Sales history names the record\'s days');
        self::assertStringContainsString(Words::say('REORDER', 'data_old_own', 7), $sales->text());
    }

    /** A store that is not named keeps the loaded sales and their warning, word for word as before ("ask Fazil to load the new sales"). */
    public function testAStoreNotNamedKeepsTheLoadedSalesWarning(): void
    {
        $today = self::today();
        $ef = $this->channelOf('electrofag');
        $x = $this->brandItem('Loaded sales item', 'Elux');
        $this->listingOf($ef, 'E1', $x);
        $this->history($ef, DemandMath::date($today - 60), DemandMath::date($today - 10), self::daily('E1', DemandMath::date($today - 60), DemandMath::date($today - 10), 2));
        for ($d = $today - 30; $d <= $today - 1; $d++) {
            self::$db->exec('INSERT INTO reorder_fold_day (fold_date, folded_at) VALUES (?, NOW(6))', [DemandMath::date($d)]);
        }
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $buyer = $this->signIn($this->uiUser('buyer'));
        $note = self::note($buyer->get('/ui/'), 'old_sales');
        self::assertNotNull($note);
        self::assertSame(sprintf(Words::TASK['old_sales']['title'], '10'), $note['title']);
        self::assertStringContainsString(Words::TASK['old_sales']['text'], $note['text']);
        $list = $buyer->get('/ui/purchasing/reorder');
        self::assertStringContainsString(Words::say('REORDER', 'data_old', 10), $list->text());
        self::assertStringNotContainsString(Words::say('REORDER', 'data_old_own', 10), $list->text());
    }

    /**
     * CW-1211 final review C7 (Codex L1): ten five-packs sold on one day of a store named for CW's own record (50 warehouse units), capped in the
     * listing's own units to 5 (G6): the item page's day says "Yes, lowered to 25" (warehouse units), and its summary that one very high day was
     * lowered, never "lowered to 0" (a named store's line has no single cap: each listing has its own).
     */
    public function testACappedDayOfANamedStoreSaysWhatItWasLoweredTo(): void
    {
        $today = self::today();
        $vpg = $this->channelOf('vapeandgo');
        $x = $this->brandItem('Ten packs screen item', null);
        $f = $this->brandItem('Filler screen item', null);
        $this->listingOf($vpg, 'P5', $x, 5);
        $this->listingOf($vpg, 'F1', $f);
        self::$db->exec("INSERT INTO channel_opening (channel_id, t0_at, t0_last_order_id) VALUES (?, ?, 1)", [$vpg, DemandMath::date($today - 29) . ' 09:00:00']);
        for ($d = $today - 29; $d <= $today - 1; $d++) {
            self::$db->exec('INSERT INTO reorder_fold_day (fold_date, folded_at, fold_rule) VALUES (?, NOW(6), 2)', [DemandMath::date($d)]);
            if ($d >= $today - 28) {
                self::$db->exec("INSERT INTO reorder_sales_day (channel_id, external_variant_id, sale_date, units, central, folded_at) VALUES (?, 'F1', ?, 1, 1, NOW(6))",
                    [$vpg, DemandMath::date($d)]);
            }
        }
        self::$db->exec("INSERT INTO reorder_sales_day (channel_id, external_variant_id, sale_date, units, central, folded_at) VALUES (?, 'P5', ?, 10, 50, NOW(6))",
            [$vpg, DemandMath::date($today - 28)]);
        $this->setting('reorder.own_sales_stores', '"vapeandgo"');
        $this->setting('reorder.own_stock_from', '""');
        $this->builder()->rebuild();
        $page = $this->signIn($this->uiUser('buyer'))->get('/ui/purchasing/reorder/items/' . $x);
        self::assertSame(200, $page->status, $page->describe());
        $text = $page->text();
        self::assertStringContainsString(Words::say('REORDER_ITEM', 'yes_lowered', 25), $text, 'the day: lowered to its 25 warehouse units');
        self::assertStringNotContainsString(Words::say('REORDER_ITEM', 'yes_lowered', 0), $text);
        self::assertStringContainsString(Words::say('REORDER_ITEM', 'days_capped_own', 1), $text, 'the summary: one very high day lowered');
        self::assertStringNotContainsString(Words::say('REORDER_ITEM', 'days_capped', 1, 0), $text);
    }
}
