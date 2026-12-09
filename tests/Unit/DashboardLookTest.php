<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Ui\Controller\ProfitController;
use CW\Ui\Words;
use PHPUnit\Framework\TestCase;

/**
 * CW-1198 follow-up (the owner on live, 1 Dec 2026: "there are some alignment issues ... on the graph below where you select each to show or
 * hide" and "the global pay is that not estimated the fees"): app.css draws a chart's legend as one row of items, each its key and its words on
 * one line, the key the drawn series' shape and colour; the Dashboard's legend never uses the shared .key (the segments' 14 x 10 px swatch,
 * which squeezed every item to 14 px: the cause); the waterfall's chips take the page's amber tone; and the Real profit tile and the waterfall's
 * Real profit row take their chips from ONE list. Each test was seen failing on 6e8b7dda on its assertion.
 */
final class DashboardLookTest extends TestCase
{
    private const CSS = __DIR__ . '/../../public/ui/assets/app.css';
    private const VIEW = __DIR__ . '/../../src/Ui/views/profit_dashboard.php';

    /** The declarations of app.css's rule whose selector is exactly $selector (on its own line). */
    private static function rule(string $selector): string
    {
        $css = (string) file_get_contents(self::CSS);
        self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', $css, $m), "app.css has the rule {$selector}");
        return $m[1];
    }

    public function testTheLegendIsOneRowOfOneLineItemsWithTheSeriesKeys(): void
    {
        $box = self::rule('.chart-legend');
        foreach (['display: flex;', 'flex-flow: row wrap;', 'align-items: center;'] as $want) {
            self::assertStringContainsString($want, $box, 'the legend: one row, a new row only when it is full');
        }
        self::assertMatchesRegularExpression('/gap: \d+px \d+px;/', $box, 'a clear gap between the items and between the rows');
        $item = self::rule('.legend-item');
        foreach (['display: inline-flex;', 'flex: none;', 'white-space: nowrap;'] as $want) {
            self::assertStringContainsString($want, $item, 'an item: its key and its words on one line, never squeezed');
        }
        self::assertStringContainsString('flex: none;', self::rule('.legend-key'), 'the key keeps its size');
        // the three keys: the bars' tint and green edge, the real profit line with its dot, the days before's dashes (Ui\Charts' series, app.css'
        // svg.chart .bar / .line.main + .dot / .line.faint: the same tokens and the same 4-3 dash)
        $bar = self::rule('.legend-key.bar');
        self::assertStringContainsString('background: var(--sec-tint, #d8efe6);', $bar);
        self::assertStringContainsString('border: 1px solid var(--st-green);', $bar);
        $line = self::rule('.legend-key.line');
        self::assertMatchesRegularExpression('/radial-gradient\(circle, var\(--accent\) 0 3px, transparent 3\.5px\)[^,]*no-repeat, linear-gradient\(var\(--accent\), var\(--accent\)\) center \/ 100% 2px no-repeat/', $line,
            'a solid line with a dot');
        self::assertStringContainsString('repeating-linear-gradient(90deg, var(--ink-muted) 0 4px, transparent 4px 7px) center / 100% 2px no-repeat', self::rule('.legend-key.faint'),
            'a dashed line, the days before\'s dash');
        // a switched-off series looks off: its words crossed out at FULL contrast (LOOK3, Codex #8: the faded label was ~2.3:1), only its key faded
        self::assertStringContainsString('text-decoration: line-through;', self::rule('.chart-legend button.legend-item[aria-pressed="false"] .legend-label'));
        self::assertStringContainsString('opacity:', self::rule('.chart-legend button.legend-item[aria-pressed="false"] .legend-key'));
        self::assertDoesNotMatchRegularExpression('/^\.chart-legend button\.legend-item\[aria-pressed="false"\](?: \.legend-label)? \{[^}]*(?:opacity|color)/m',
            (string) file_get_contents(self::CSS), 'the switch and its words keep their contrast');
        // the payment ways' list under its bar: its items side by side on one line each (no item pushed down by the list's row spacing)
        $ways = self::rule('.dash-list.ways li');
        self::assertStringContainsString('margin: 0;', $ways);
        self::assertStringContainsString('white-space: nowrap;', $ways);
        // the cause: the Dashboard never puts the shared .key on a legend item
        $view = (string) file_get_contents(self::VIEW);
        self::assertDoesNotMatchRegularExpression('/class="(?:[^"]*\s)?key(?:\s[^"]*)?"/', $view, 'no element of the Dashboard has the shared class key');
        self::assertStringContainsString('<figcaption class="chart-legend">', $view);
    }

    /** The declarations of $selector's rule inside the Dashboard's phone block (@media (max-width: 719.98px)). */
    private static function phoneRule(string $selector): string
    {
        $css = (string) file_get_contents(self::CSS);
        $found = null;
        foreach (preg_split('/^@media \(max-width: 719\.98px\) \{$/m', $css) ?: [] as $i => $part) {
            if ($i > 0 && preg_match('/^  ' . preg_quote($selector, '/') . ' \{([^}]*)\}/m', (string) strstr($part . "\n}\n", "\n}\n", true) . "\n", $m) === 1) {
                $found = $m[1];
            }
        }
        self::assertNotNull($found, "app.css' phone block (max-width 719.98px) has the rule {$selector}");
        return (string) $found;
    }

    /**
     * LOOK2 (the lead, 1 Dec 2026): the waterfall's rows are a grid, name | bar | amount on one line, stacked on a phone (name and amount, the
     * bar under them), the words at the card's own text size (no size set: the page's 14 px); the bar charts' words are HTML beside and under the
     * picture (a grid: the amounts up the side, evenly from the foot to the top, the days or hours centred under their bars) at 12 px, the days
     * hidden on a phone as before; no rule for words inside a picture is left. Seen failing on 3b565853 on its assertion.
     */
    public function testTheWaterfallAndTheChartsWordsAreHtmlInAGrid(): void
    {
        // LOOK3 (Codex #2): a row's cells (name | bar | amount) are ONE link when the row has a page: the grid is on them
        $row = self::rule('.wf-cells');
        foreach (['display: grid;', 'grid-template-columns: minmax(0, 2fr) minmax(0, 3fr) 6rem;', 'grid-template-areas: "label bar amount";', 'align-items: center;'] as $want) {
            self::assertStringContainsString($want, $row, 'a waterfall row: name | bar | amount on one line');
        }
        $link = self::rule('a.wf-cells');
        self::assertStringContainsString('color: inherit;', $link);
        self::assertStringContainsString('text-decoration: none;', $link);
        $phone = self::phoneRule('.wf-cells');
        self::assertStringContainsString('grid-template-columns: minmax(0, 1fr) auto;', $phone);
        self::assertStringContainsString('grid-template-areas: "label amount" "bar bar";', $phone, 'on a phone: the name and the amount, the bar under them');
        // LOOK3 (Codex #4): stacked by the CARD's width too (a container query; the phone rule above stays the fallback); a chip never spills
        self::assertStringContainsString('container: wf / inline-size;', self::rule('.wf-chart'));
        $css = (string) file_get_contents(self::CSS);
        self::assertMatchesRegularExpression('/^@container wf \(max-width: 479\.98px\) \{\n  \.wf-cells \{ grid-template-columns: minmax\(0, 1fr\) auto; grid-template-areas: "label amount" "bar bar"; \}\n\}/m', $css,
            'a narrow card stacks its rows');
        self::assertStringContainsString('max-width: 100%;', self::rule('.wf-label .chip'), 'a chip never wider than its column');
        self::assertStringContainsString('flex-wrap: wrap;', self::rule('.wf-label'), 'the name and its chips wrap as whole pieces');
        foreach (['.wf-chart', '.wf-label', '.wf-amount'] as $sel) {
            self::assertDoesNotMatchRegularExpression('/font-size:|font: /', self::rule($sel), "{$sel}: the card's own text size");
        }
        self::assertStringContainsString('white-space: nowrap;', self::rule('.wf-amount'));
        self::assertStringContainsString('font-weight: 600;', self::rule('.wf-amount'));
        self::assertStringContainsString('overflow-wrap: anywhere;', self::rule('.wf-label'), 'a long name wraps inside its column, never past the page');
        // the tooltip on the row link's focus and hover (app.js binds it with the bars')
        self::assertStringContainsString("document.querySelectorAll('svg [data-tip], .wf-cells[data-tip]')", (string) file_get_contents(dirname(self::CSS) . '/app.js'));
        // LOOK3 (Codex #3): the picture is never shorter than its amounts need (18 px each between the end lines): one rule per count (2..9)
        for ($n = 2; $n <= 9; $n++) {
            self::assertMatchesRegularExpression('/min-height: (\d+)px;/', self::rule('.chart-box[data-ticks="' . $n . '"] > svg.chart'), "{$n} amounts");
            preg_match('/min-height: (\d+)px;/', self::rule('.chart-box[data-ticks="' . $n . '"] > svg.chart'), $m);
            self::assertGreaterThanOrEqual(($n - 1) * 18, (int) $m[1], "{$n} amounts need at least " . (($n - 1) * 18) . ' px');
        }
        $bar = self::rule('svg.wf-bar');
        self::assertStringContainsString('grid-area: bar;', $bar);
        self::assertStringContainsString('width: 100%;', $bar);
        self::assertStringContainsString('vector-effect: non-scaling-stroke;', self::rule('svg.wf-bar .wf-zero'), 'the zero line stays a hairline when the bar stretches');
        $box = self::rule('.chart-box');
        foreach (['display: grid;', 'grid-template-columns: max-content minmax(0, 1fr);', 'grid-template-areas: "y plot" ". x";'] as $want) {
            self::assertStringContainsString($want, $box, 'a bar chart: its amounts beside the picture, its days under it');
        }
        $y = self::rule('.chart-y');
        foreach (['flex-direction: column-reverse;', 'justify-content: space-between;', 'margin: -9px 0;', 'font: 400 12px/18px var(--font);'] as $want) {
            self::assertStringContainsString($want, $y, 'the amounts: lowest at the foot, each centred on its grid line, 12 px');
        }
        $x = self::rule('.chart-x > span');
        foreach (['flex: 1 1 0;', 'display: flex;', 'justify-content: center;', 'white-space: nowrap;', 'font: 400 12px/18px var(--font);'] as $want) {
            self::assertStringContainsString($want, $x, 'a day: centred under its bar, 12 px');
        }
        self::assertStringContainsString('display: none;', self::phoneRule('.chart-x'), 'the days hidden on a phone, as before');
        $css = (string) file_get_contents(self::CSS);
        foreach (['svg.wf-chart', 'svg.chart .tick', 'svg.chart .xlab'] as $gone) {
            self::assertStringNotContainsString($gone, $css, "no rule for words inside a picture ({$gone})");
        }
    }

    /**
     * DL9 (the owner, 9 Dec 2026, a screenshot of "Sent in part and follow-ups": "make it full width"): a card whose day table has 5 or more
     * columns takes the dashboard grid's full row. In half a row the table scrolls sideways and its sticky Day column sits over the scrolled
     * headings, and a day wraps onto three lines (the 8 Dec split gave "Sent in part" its 6th column; the Discounts card had the full row
     * since CW-1204, leaving it alone in half a row).
     */
    public function testTheCardsWithAWideDayTableTakeTheFullRow(): void
    {
        foreach (['.dash-grid > .dash-days', '.dash-grid > .dash-discounts', '.dash-grid > .dash-partial'] as $card) {
            self::assertStringContainsString('grid-column: 1 / -1;', self::rule($card), "{$card}: the full row of the dashboard grid");
        }
    }

    /**
     * DL10 (CW-1245; the owner, 9 Dec 2026, the same screenshot: the headings ran into each other): a report table that scrolls sideways
     * keeps its first column in place (tr > :first-child is sticky), but 'table.rp-table th, td { background: none }' made that column
     * see-through, so the other columns slid through it ("resDayfunded"). In a table's box the first column gets the box's colour again (the
     * heading row's and a group row's own grey), at the rp-table rule's own weight (0,1,2) and AFTER it, so the row hover (0,1,3) and
     * every stronger row colour still win.
     */
    public function testAReportTablesStickyFirstColumnIsNotSeeThrough(): void
    {
        $css = (string) file_get_contents(self::CSS);
        $wants = [
            ':where(.table-wrap, .scroll) > table.rp-table tr > :where(:first-child)' => 'background: var(--card);',
            ':where(.table-wrap, .scroll) > table.rp-table tr:where(.rp-group) > :where(:first-child)' => 'background: var(--page-alt);',
            ':where(.table-wrap, .scroll) > table.rp-table thead tr > :where(:first-child)' => 'background: var(--page-alt);',
        ];
        $none = strpos($css, "\ntable.rp-table th, table.rp-table td {");
        self::assertNotFalse($none, 'the rp-table rule that clears the cells\' background');
        $at = $none;
        foreach ($wants as $selector => $bg) {
            self::assertStringContainsString($bg, self::rule($selector), "{$selector}: {$bg}");
            $p = strpos($css, "\n{$selector} {");
            self::assertGreaterThan($at, $p, "{$selector} comes after the rule before it (the same weight: the later one wins)");
            $at = $p;
        }
        // the Codex review of DL10 (Medium): a Royal Mail bill's red "Needs a look" row was class="error" (the alert box's class: a grid box in
        // the Day column, the Detail column empty); now class="rp-red", the red tint on every cell (the first one too), a red card on a phone
        self::assertStringContainsString('background: var(--sf-red);', self::rule('table.rp-table tr.rp-red > *'));
        self::assertGreaterThan($at, strpos($css, "\ntable.rp-table tr.rp-red > * {"), 'after the first-column rules');
        foreach (['profit_delivery_rm', 'profit_delivery_rm_check'] as $v) {
            $html = (string) file_get_contents(__DIR__ . "/../../src/Ui/views/{$v}.php");
            self::assertSame(1, substr_count($html, "<tr<?php if (\$i['red']): ?> class=\"rp-red\"<?php endif; ?>>"), "{$v}: the red row's class");
            self::assertStringNotContainsString('<tr<?php if ($i[\'red\']): ?> class="error"', $html, "{$v}: no row with the alert box's class");
        }
    }

    /**
     * DL11 (the owner, 9 Dec 2026: "Yes do it", to keeping Profit by day's dates on one line): its 13 columns scroll sideways even on a wide
     * screen, and its Day column was squeezed until "9 Dec 2026" wrapped onto three lines. The row headings (the day, a month's name,
     * "Total") stay on one line.
     */
    public function testProfitByDaysDatesStayOnOneLine(): void
    {
        self::assertStringContainsString('white-space: nowrap;', self::rule('table.profit-periods tr > th[scope="row"]'));
        $view = (string) file_get_contents(__DIR__ . '/../../src/Ui/views/profit_periods.php');
        self::assertStringContainsString('<table class="stack rp-table profit-periods">', $view, 'the class the rule names');
        self::assertSame(2, substr_count($view, '<th scope="row">'), 'the day (or month) and the Total are the row headings');
    }

    public function testTheRealProfitChipsAreOneListForTheTileAndTheWaterfall(): void
    {
        self::assertTrue(method_exists(ProfitController::class, 'realMarks'), 'ProfitController::realMarks: the one list of the Real profit chips');
        $row = static fn (array $f = []): array => $f + ['started' => true, 'gp_est' => 0, 'gp_due' => false, 'no_cost' => 0];
        $wf = static fn (bool $estOn, bool $started = true): array => ['steps' => [], 'real' => 0, 'goods' => 0, 'ok' => true, 'est_on' => $estOn, 'started' => $started];
        $words = static fn (array $m): array => array_column($m['chips'], 'text');
        $est = Words::DASH['estimated'];
        $inc = Words::DASH['incomplete'];

        $m = ProfitController::realMarks([$row()], $wf(false));
        self::assertSame([[], false, 0], [$words($m), $m['gp_est'], $m['no_cost']], 'nothing estimated, every unit costed: no chip');
        foreach ([['gp_est' => 5], ['gp_due' => true]] as $why => $f) {
            $m = ProfitController::realMarks([$row($f)], $wf(false));
            self::assertSame([[$est], true], [$words($m), $m['gp_est']], "case {$why}: the card fees estimated (a part estimated, or an invoice being spread)");
            self::assertSame(Words::DASH['gp_tip'], $m['chips'][0]['tip']);
        }
        $m = ProfitController::realMarks([$row()], $wf(true));
        self::assertSame([[$est], false], [$words($m), $m['gp_est']], 'the delivery not billed yet alone: estimated');
        self::assertSame(Words::DASH['est_tip'], $m['chips'][0]['tip'], 'its own reason, not the card fees\'');
        $m = ProfitController::realMarks([$row(['gp_est' => 1, 'no_cost' => 3]), $row(['started' => false, 'gp_est' => 9, 'no_cost' => 9])], $wf(true));
        self::assertSame([$est, $inc], $words($m), 'both estimates and units waiting: estimated, not complete');
        self::assertSame(3, $m['no_cost'], 'a shop not started counts nothing');
        self::assertSame(Words::DASH['est_tip'] . ' ' . Words::DASH['gp_tip'], $m['chips'][0]['tip']);
        self::assertSame(Words::say('DASH', 'incomplete_tip', '3'), $m['chips'][1]['tip']);
        // no Real profit (the waterfall not read, or no shop started): no chip, as the tile shows none; the card and units still counted
        $m = ProfitController::realMarks([$row(['gp_est' => 1, 'no_cost' => 1])], null);
        self::assertSame([[], true, 1], [$words($m), $m['gp_est'], $m['no_cost']]);
        self::assertSame([], $words(ProfitController::realMarks([$row(['gp_est' => 1])], $wf(true, false))));
    }
}
