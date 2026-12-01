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
        // a switched-off series looks off
        self::assertStringContainsString('opacity:', self::rule('.chart-legend button.legend-item[aria-pressed="false"]'));
        self::assertStringContainsString('text-decoration: line-through;', self::rule('.chart-legend button.legend-item[aria-pressed="false"] .legend-label'));
        // the payment ways' list under its bar: its items side by side on one line each (no item pushed down by the list's row spacing)
        $ways = self::rule('.dash-list.ways li');
        self::assertStringContainsString('margin: 0;', $ways);
        self::assertStringContainsString('white-space: nowrap;', $ways);
        // the cause: the Dashboard never puts the shared .key on a legend item
        $view = (string) file_get_contents(self::VIEW);
        self::assertDoesNotMatchRegularExpression('/class="(?:[^"]*\s)?key(?:\s[^"]*)?"/', $view, 'no element of the Dashboard has the shared class key');
        self::assertStringContainsString('<figcaption class="chart-legend">', $view);
    }

    public function testTheWaterfallsChipsTakeThePagesAmberTone(): void
    {
        self::assertStringContainsString('fill: var(--t-soft', self::rule('svg.wf-chart .wf-chip rect'), 'the pill: the tone\'s tint (.needs)');
        $text = self::rule('svg.wf-chart .wf-chip text');
        self::assertStringContainsString('fill: var(--t-ink', $text, 'its words: the tone\'s ink');
        self::assertStringContainsString('font-weight: 600;', $text);
        self::assertStringContainsString('font-size: 12px;', $text, 'the page\'s chip size');
        self::assertStringContainsString('stroke: none;', self::rule('svg.wf-chart .wf-chip rect'), 'a pill is no bar: no hover outline');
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
