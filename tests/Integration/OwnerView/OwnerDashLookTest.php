<?php

declare(strict_types=1);

namespace CW\Tests\Integration\OwnerView;

use CW\Tests\Support\KernelBrowser;
use CW\Tests\Support\OwnerViewTestCase;
use CW\Tests\Support\UiResponse;
use CW\Ui\Words;

/**
 * CW-1198 follow-up, the two things the owner saw on the live Dashboard (1 Dec 2026, ~14:10 UK: "there are some alignment issues also the
 * global pay is that not estimated the fees. the alignment issue is on the graph below where you select each to show or hide"):
 *  - the day chart's legend: one element per item holding its key (the series' shape) and its words, the item one line (.legend-item), the
 *    legend one row that wraps (.chart-legend; app.css: tests/Unit/DashboardLookTest); the switches keep their aria-pressed and their series;
 *  - "Where the money went": the card fees row carries the "estimated" chip while the month's card fees are estimated, not once its invoice is
 *    entered; the Real profit row carries exactly the Real profit tile's chips.
 * Synthetic profit days only. Each test was seen failing on 6e8b7dda on its assertion.
 */
final class OwnerDashLookTest extends OwnerViewTestCase
{
    /** @var array<string, string> */
    private array $savedReal = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['vapeandgo', 'electrofag', 'vapebig'] as $c) {
            $this->savedReal[$c] = (string) self::$db->value('SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ?', ['profit.real_from_' . $c]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedReal as $c => $json) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', [$json, 'profit.real_from_' . $c]);
        }
        parent::tearDown();
    }

    /**
     * The card fees here are the page's figures only (profit days with no card order behind them): taken off before the after-test invariants,
     * whose GP2 would rightly say no order holds them; every other invariant is checked as for any test.
     */
    protected function assertPostConditions(): void
    {
        self::$db->exec('UPDATE profit_day SET gp_fee = 0, gp_fee_est = 0 WHERE gp_fee <> 0 OR gp_fee_est <> 0');
        parent::assertPostConditions();
    }

    /**
     * Vape and Go with Real profit from 1 Nov and three November days (each £120 of card fees, $gpEst pence of them still estimated, $noCost units
     * without a buying price), and one October day (so November is compared with the days before). @return int its shop id
     */
    private static function vapeAndGo(int $gpEst, int $noCost): int
    {
        $shops = self::threeShops();
        foreach (array_keys($shops) as $c) {
            self::$db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON) WHERE setting_key = ?', ['"2026-11-01"', 'profit.real_from_' . $c]);
        }
        $vg = $shops['vapeandgo'];
        self::$db->exec("INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost) VALUES (?, '2026-10-01', 2, 4, 6000, 4000)", [$vg]);
        foreach (['2026-11-03', '2026-11-04', '2026-11-10'] as $d) {
            self::$db->exec('INSERT INTO profit_day (channel_id, day, orders, units, sale_ex, cost, delivery_ex, delivery_cost, fee_cost, gp_fee, gp_fee_est, units_no_cost) '
                . 'VALUES (?, ?, 3, 7, 9000, 6000, 600, 500, 40, 12000, ?, ?)', [$vg, $d, $gpEst, $noCost]);
        }
        return $vg;
    }

    private function november(KernelBrowser $web, int $shop, array $more = []): UiResponse
    {
        $page = $web->get('/ui/profit/dashboard', ['store' => (string) $shop, 'period' => 'choose', 'from' => '2026-11-01', 'to' => '2026-11-30'] + $more);
        self::assertSame(200, $page->status, $page->describe() . ' ' . implode(' | ', self::$log));
        return $page;
    }

    private static function has(\DOMNode $n, string $class): bool
    {
        return $n instanceof \DOMElement && in_array($class, preg_split('/\s+/', trim($n->getAttribute('class'))) ?: [], true);
    }

    /** @return list<\DOMElement> the element children of $n */
    private static function children(\DOMNode $n): array
    {
        return array_values(array_filter(iterator_to_array($n->childNodes), static fn (\DOMNode $c): bool => $c instanceof \DOMElement));
    }

    /** The words of the chips (chip needs) inside $n, in order. @return list<string> */
    private static function chips(\DOMXPath $x, \DOMNode $n): array
    {
        $out = [];
        foreach ($x->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' chip ') and contains(concat(' ', normalize-space(@class), ' '), ' needs ')]", $n) ?: [] as $c) {
            $out[] = trim((string) $c->textContent);
        }
        return $out;
    }

    /** The chips of the waterfall row labelled $label (its row: the row's group, or on the code before, its link); null: no such row. @return ?list<string> */
    private static function rowChips(UiResponse $page, string $label): ?array
    {
        $x = new \DOMXPath($page->dom());
        // LOOK2: the row's name is its own element (.wf-name, beside its chips); before it, the picture's .wf-label text
        $names = $x->query("//*[contains(@class, 'wf-chart')]//*[contains(concat(' ', normalize-space(@class), ' '), ' wf-name ')]");
        if ($names === false || $names->length === 0) {
            $names = $x->query("//*[contains(@class, 'wf-chart')]//*[contains(concat(' ', normalize-space(@class), ' '), ' wf-label ')]");
        }
        foreach ($names ?: [] as $l) {
            if (trim((string) $l->textContent) !== $label) {
                continue;
            }
            $row = $x->query("ancestor::*[contains(concat(' ', normalize-space(@class), ' '), ' wf-row ') or local-name() = 'a'][1]", $l)->item(0);
            return $row === null ? [] : self::chips($x, $row);
        }
        return null;
    }

    /** The Real profit tile's chips. @return list<string> */
    private static function tileChips(UiResponse $page): array
    {
        $x = new \DOMXPath($page->dom());
        $tile = $x->query("//li[@data-tile='real']")->item(0);
        self::assertNotNull($tile, 'the Real profit tile');
        return self::chips($x, $tile);
    }

    public function testTheDayChartsLegendIsOneRowOfKeyAndWordsItems(): void
    {
        $vg = self::vapeAndGo(0, 0);
        $web = $this->signIn($this->uiUser('finance'));
        $page = $this->november($web, $vg);
        $x = new \DOMXPath($page->dom());
        $legends = $x->query("//section[contains(@class, 'dash-days')]//figure/figcaption");
        self::assertSame(1, $legends->length, 'the day chart\'s legend');
        $legend = $legends->item(0);
        self::assertTrue(self::has($legend, 'chart-legend'), 'the legend: the row that wraps');
        $want = [['bar', Words::DASH['bars_sales'], null], ['line', Words::DASH['line_real'], 'line'], ['faint', Words::DASH['faint_before'], 'faint']];
        $items = self::children($legend);
        self::assertSame(count($want), count($items), 'Sales, Real profit, Sales the days before: one element each');
        foreach ($items as $i => $it) {
            [$key, $words, $series] = $want[$i];
            self::assertTrue(self::has($it, 'legend-item'), "item {$i} ({$words}): one element, the class that keeps it on one line");
            self::assertFalse(self::has($it, 'key'), "item {$i}: never the shared .key (the 14 x 10 px swatch that squeezed it)");
            $parts = self::children($it);
            self::assertCount(2, $parts, "item {$i}: its key, then its words");
            self::assertTrue(self::has($parts[0], 'legend-key') && self::has($parts[0], $key), "item {$i}: the {$key} key");
            self::assertSame('true', $parts[0]->getAttribute('aria-hidden'), "item {$i}: the key is a picture only");
            self::assertSame('', trim((string) $parts[0]->textContent));
            self::assertTrue(self::has($parts[1], 'legend-label'), "item {$i}: its words");
            self::assertSame($words, trim((string) $parts[1]->textContent));
            if ($series === null) {
                self::assertSame('span', $it->nodeName, 'the bars are no switch');
            } else {
                self::assertSame(['button', 'button', $series, 'true'], [$it->nodeName, $it->getAttribute('type'), $it->getAttribute('data-toggle-series'), $it->getAttribute('aria-pressed')],
                    "item {$i}: the switch as before (its series, pressed)");
            }
        }
        // the orders choice: the bars alone, the same item
        $orders = new \DOMXPath($this->november($web, $vg, ['line' => 'orders'])->dom());
        $one = $orders->query("//section[contains(@class, 'dash-days')]//figcaption[contains(@class, 'chart-legend')]/*");
        self::assertSame(1, $one->length);
        self::assertTrue(self::has($one->item(0), 'legend-item'));
        self::assertSame(Words::DASH['line_orders'], trim((string) $orders->query(".//*[contains(@class, 'legend-label')]", $one->item(0))->item(0)?->textContent));
    }

    public function testTheCardFeesRowSaysEstimatedOnlyWhileTheMonthIsEstimated(): void
    {
        $vg = self::vapeAndGo(12000, 0);
        $web = $this->signIn($this->uiUser('finance'));
        $page = $this->november($web, $vg);
        self::assertSame([Words::DASH['estimated']], self::rowChips($page, Words::DASH['wf_gp']), 'estimated: the chip on the card fees row');
        // the month's invoice entered and spread: none of the fees is estimated any more
        self::$db->exec('UPDATE profit_day SET gp_fee_est = 0 WHERE channel_id = ?', [$vg]);
        self::assertSame([], self::rowChips($this->november($web, $vg), Words::DASH['wf_gp']), 'the invoice entered: no chip');
        // a part still estimated (one day): estimated again
        self::$db->exec("UPDATE profit_day SET gp_fee_est = 300 WHERE channel_id = ? AND day = '2026-11-10'", [$vg]);
        self::assertSame([Words::DASH['estimated']], self::rowChips($this->november($web, $vg), Words::DASH['wf_gp']), 'a part estimated: the chip');
    }

    public function testTheRealProfitRowCarriesTheTilesChips(): void
    {
        $vg = self::vapeAndGo(12000, 2);
        $web = $this->signIn($this->uiUser('finance'));
        $est = Words::DASH['estimated'];
        $inc = Words::DASH['incomplete'];
        foreach ([[12000, 2, [$est, $inc]], [0, 2, [$inc]], [500, 0, [$est]], [0, 0, []]] as [$gpEst, $noCost, $want]) {
            self::$db->exec("UPDATE profit_day SET gp_fee_est = ?, units_no_cost = ? WHERE channel_id = ? AND day >= '2026-11-01'", [$gpEst, $noCost, $vg]);
            $page = $this->november($web, $vg);
            $tile = self::tileChips($page);
            self::assertSame($want, $tile, "card fees {$gpEst} estimated, {$noCost} units without a price: the tile");
            self::assertSame($tile, self::rowChips($page, Words::DASH['wf_real']), "card fees {$gpEst} estimated, {$noCost} units without a price: the waterfall's Real profit row = the tile");
        }
    }

    /**
     * LOOK2 (the lead, 1 Dec 2026: "the waterfall must stay readable on a phone and on desktop"): on the page the waterfall's names and amounts
     * are HTML text (the card's size), its rows in Real profit's order with Real profit's figures, each bar a picture with no word in it; the day
     * chart's and the hour chart's words (amounts up the side, days or hours under the bars) are HTML around their pictures. LOOK3: each row
     * one link (name, bar, amount). Seen failing on 3b565853 (LOOK2) and 3bd7cc80 (LOOK3) on its assertion.
     */
    public function testTheChartsWordsAreHtmlText(): void
    {
        $vg = self::vapeAndGo(12000, 2);
        $web = $this->signIn($this->uiUser('finance'));
        $x = new \DOMXPath($this->november($web, $vg)->dom());
        $cls = static fn (string $c): string => "contains(concat(' ', normalize-space(@class), ' '), ' {$c} ')";
        $wf = $x->query("//section[contains(@class, 'dash-wf')]//*[{$cls('wf-chart')}]")->item(0);
        self::assertInstanceOf(\DOMElement::class, $wf, 'the waterfall');
        self::assertSame('div', $wf->nodeName, 'the waterfall is HTML rows, not one scaled picture');
        self::assertSame(0, $x->query(".//*[local-name()='text']", $wf)->length, 'no word of the waterfall drawn inside a picture');
        $texts = static fn (string $q, ?\DOMNode $in = null): array => array_map(static fn (\DOMNode $n): string => trim((string) $n->textContent), iterator_to_array($x->query($q, $in) ?: []));
        $D = Words::DASH;
        self::assertSame([$D['wf_goods'], $D['wf_cost'], $D['wf_delivery'], $D['wf_delivery_cost'], $D['wf_fees'], $D['wf_gp'], $D['wf_expenses'], $D['wf_regular'], $D['wf_real']],
            $texts(".//*[{$cls('wf-row')}]/*[{$cls('wf-cells')}]/*[{$cls('wf-label')}]/*[{$cls('wf-name')}]", $wf), 'the names, Real profit\'s order, the total last');
        // three days of £90 sales, £60 cost, £6 delivery charged, £5 billed, 40p PayPal, £120 card fees
        $p = static fn (int $pence): string => \CW\Ui\Charts::pounds($pence);
        self::assertSame([$p(27000), $p(-18000), $p(1800), $p(-1500), $p(-120), $p(-36000), $p(0), $p(0), $p(27000 - 18000 + 1800 - 1500 - 120 - 36000)],
            $texts(".//*[{$cls('wf-row')}]/*[{$cls('wf-cells')}]/*[{$cls('wf-amount')}]", $wf), 'the amounts as HTML text, the signs as before');
        // LOOK3 (Codex #2): every row here has a page: ONE link holding name | bar | amount, the tooltip on it, no link inside it
        foreach ($x->query(".//*[{$cls('wf-row')}]", $wf) ?: [] as $i => $row) {
            $links = $x->query(".//a", $row);
            self::assertSame(1, $links->length, "row {$i}: one link");
            $cell = $links->item(0);
            self::assertTrue(self::has($cell, 'wf-cells') && $cell->getAttribute('href') !== '' && $cell->getAttribute('data-tip') !== '', "row {$i}: the link is the row's cells, with the tooltip");
            $kids = self::children($cell);
            self::assertSame(['span', 'svg', 'span'], array_map(static fn (\DOMElement $k): string => $k->nodeName, $kids), "row {$i}: name | bar | amount inside the link");
            self::assertSame(1, $x->query(".//*[local-name()='rect']", $kids[1])->length, "row {$i}: one bar");
        }
        foreach (['dash-days' => '/^-?£[\d,]+$/', 'dash-today' => '/^\d[\d,]*$/'] as $card => $number) {
            $box = $x->query("//section[contains(@class, '{$card}')]//*[{$cls('chart-box')}]")->item(0);
            self::assertInstanceOf(\DOMElement::class, $box, "{$card}: the chart with its words around it");
            self::assertSame(0, $x->query(".//*[local-name()='text']", $box)->length, "{$card}: no word drawn inside the picture");
            $side = $texts("./*[{$cls('chart-y')}]/span", $box);
            self::assertGreaterThanOrEqual(2, count($side), "{$card}: the amounts up the side");
            foreach ($side as $s) {
                self::assertMatchesRegularExpression($number, $s, "{$card}: an amount up the side");
            }
            self::assertSame($x->query(".//*[local-name()='rect']", $box)->length, $x->query("./*[{$cls('chart-x')}]/span", $box)->length, "{$card}: a slot under each bar");
        }
    }
}
