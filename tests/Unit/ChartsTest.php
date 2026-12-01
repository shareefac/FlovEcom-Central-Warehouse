<?php

declare(strict_types=1);

namespace CW\Tests\Unit;

use CW\Ui\Charts;
use PHPUnit\Framework\TestCase;

/**
 * CW-1198 (PLAN 5.2, 7.3 T15; docs/decisions.md OV13): the Dashboard's charts are pure server-drawn <svg>: one mark per point, negative values
 * below the zero line, all zero and one point drawn, every text escaped, no inline style, no script, each mark with a <title> and its data-tip,
 * inside its link.
 */
final class ChartsTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function points(array $bars, ?array $lines = null): array
    {
        $out = [];
        foreach ($bars as $i => $b) {
            $out[] = ['bar' => $b, 'line' => $lines[$i] ?? null, 'faint' => null, 'label' => (string) ($i + 1), 'tip' => ['Day ' . ($i + 1), 'Sales £' . $b],
                'href' => '/ui/profit/periods?from=2026-11-0' . ($i + 1), 'part' => false];
        }
        return $out;
    }

    public function testBarsLinesAndTheirTitles(): void
    {
        $svg = Charts::bars(self::points([12000, 34000, -5000], [3000, 9000, -8000]), ['Sales', 'Real profit', null], 'day-chart')->markup;
        self::assertStringStartsWith('<svg class="day-chart chart"', $svg);
        self::assertSame(3, substr_count($svg, '<rect class="bar'), 'one bar per point');
        self::assertSame(1, substr_count($svg, 'class="bar neg"'), 'a negative bar is marked');
        self::assertSame(3, substr_count($svg, '<a href="/ui/profit/periods?from=2026-11-0'), 'each bar inside its link');
        self::assertSame(3, substr_count($svg, '<title>'), 'each bar has its title');
        self::assertStringContainsString('data-tip="Day 1|Sales £12000"', $svg);
        self::assertSame(1, substr_count($svg, '<polyline class="line main"'), 'the line');
        self::assertStringContainsString('class="grid zero"', $svg, 'the zero line, with values below it');
        self::assertStringNotContainsString('style=', $svg);
        self::assertStringNotContainsString('<script', $svg);
    }

    public function testAllZeroOnePointAndEscapedText(): void
    {
        $zero = Charts::bars(self::points([0, 0]), ['Sales', null, null], 'day-chart')->markup;
        self::assertSame(2, substr_count($zero, '<rect class="bar'));
        $one = Charts::bars([['bar' => 5, 'line' => null, 'faint' => null, 'label' => '<b>x</b>', 'tip' => ['"quoted" & <tag>'], 'href' => null, 'part' => true]],
            ['Orders', null, null], 'hour-chart', false)->markup;
        self::assertSame(1, substr_count($one, 'class="bar part"'), 'a part (today\'s running hour) is marked');
        self::assertStringNotContainsString('<b>', $one, 'labels escaped');
        self::assertStringContainsString('&quot;quoted&quot; &amp; &lt;tag&gt;', $one, 'tips escaped');
        self::assertStringNotContainsString('<a ', $one, 'no link when none');
    }

    public function testTheWaterfallStartsEachStepWhereTheLastEnded(): void
    {
        $svg = Charts::waterfall([['label' => 'Sales', 'amount' => 100000, 'href' => '/a'], ['label' => 'Cost', 'amount' => -60000, 'href' => '/b'],
            ['label' => 'Expenses & co', 'amount' => -10000, 'href' => null, 'mark' => 'estimated']], ['label' => 'Real profit', 'amount' => 30000, 'href' => '/real'])->markup;
        self::assertSame(1, substr_count($svg, 'class="wf-up"'));
        self::assertSame(2, substr_count($svg, 'class="wf-down"'));
        self::assertSame(1, substr_count($svg, 'class="wf-total"'));
        self::assertStringContainsString('Expenses &amp; co', $svg);
        self::assertStringContainsString('data-tip="Expenses &amp; co|-£100|estimated"', $svg);
        self::assertStringContainsString('<a href="/real">', $svg);
        self::assertStringNotContainsString('style=', $svg);
        self::assertSame('-£1,235', Charts::pounds(-123456));
        self::assertSame('£0', Charts::pounds(49));
    }

    /**
     * CW-1198 follow-up (the owner on live, 1 Dec 2026: "the global pay is that not estimated the fees"): a row's chips are drawn ON that row,
     * the page's amber pill (chip needs) under its label, the row one line taller; a row without chips is drawn as before; the words are escaped
     * and in the row's tip. Seen failing on 6e8b7dda on its assertion (no row holds a chip).
     */
    public function testTheWaterfallDrawsARowsChipsOnThatRow(): void
    {
        $svg = Charts::waterfall([['label' => 'Sales', 'amount' => 100000, 'href' => '/a'],
            ['label' => 'Card fees', 'amount' => -2000, 'href' => '/gp', 'mark' => 'estimated', 'chips' => ['estimated']],
            ['label' => 'Cost', 'amount' => -60000, 'href' => null]],
            ['label' => 'Real profit', 'amount' => 38000, 'href' => '/real', 'mark' => 'estimated, <not> complete', 'chips' => ['estimated', '<not> complete']])->markup;
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($svg), 'well-formed markup');
        $x = new \DOMXPath($doc);
        $rows = $x->query('/svg/g[@class="wf-row"]');
        self::assertNotFalse($rows);
        $chips = static function (int $i) use ($x, $rows): array {
            $row = $rows->item($i);
            if ($row === null) {
                return ['no row ' . $i];
            }
            return array_map(static fn (\DOMNode $n): string => $n->textContent, iterator_to_array($x->query('.//*[@class="wf-chip chip needs"]/*[local-name()="text"]', $row) ?: []));
        };
        self::assertSame(['estimated'], $chips(1), 'the card fees row: its chip');
        self::assertSame(['estimated', '<not> complete'], $chips(3), 'the Real profit row: both chips, in order');
        self::assertSame([[], []], [$chips(0), $chips(2)], 'a row without chips has none');
        self::assertSame(4, $rows->length, 'one group per row, the total last');
        // under the label (its x, below its line) and the next row below the pill: the rows hold 30 each, 22 more with chips, 8 at the foot
        $pill = $x->query('.//*[@class="wf-chip chip needs"]/*[local-name()="rect"]', $rows->item(1));
        self::assertSame(1, $pill->length);
        $label = $x->query('.//*[@class="wf-label"]', $rows->item(1))->item(0);
        self::assertInstanceOf(\DOMElement::class, $label);
        $r = $pill->item(0);
        self::assertSame('0', $r->getAttribute('x'), 'the pill starts where the label starts');
        self::assertGreaterThan((float) $label->getAttribute('y'), (float) $r->getAttribute('y'), 'below the label\'s line');
        $next = $x->query('.//*[@class="wf-label"]', $rows->item(2))->item(0);
        self::assertGreaterThanOrEqual((float) $r->getAttribute('y') + (float) $r->getAttribute('height'), (float) $next->getAttribute('y') - 18, 'the next row starts below the pill');
        self::assertSame('0 0 720 172', $doc->documentElement->getAttribute('viewBox'), '4 rows x 30, 2 with chips + 22, 8 at the foot');
        // two chips side by side, each pill wider than its words need
        $two = $x->query('.//*[@class="wf-chip chip needs"]/*[local-name()="rect"]', $rows->item(3));
        self::assertSame(2, $two->length);
        self::assertGreaterThan((float) $two->item(0)->getAttribute('x') + (float) $two->item(0)->getAttribute('width'), (float) $two->item(1)->getAttribute('x'), 'a gap between them');
        self::assertGreaterThanOrEqual(9 * 6, (float) $two->item(0)->getAttribute('width') - 16, '"estimated" fits its pill');
        self::assertStringContainsString('&lt;not&gt; complete', $svg, 'escaped');
        self::assertStringContainsString('data-tip="Real profit|£380|estimated, &lt;not&gt; complete"', $svg, 'the total\'s mark in its tip');
        self::assertStringContainsString('data-tip="Card fees|-£20|estimated"', $svg);
        self::assertStringNotContainsString('style=', $svg);
    }

    public function testTheShareBarAddsUpToTheWhole(): void
    {
        $svg = Charts::share([['label' => 'Card', 'value' => 3], ['label' => 'PayPal', 'value' => 1]], 'Orders by payment way')->markup;
        self::assertStringContainsString('class="way-0"', $svg);
        self::assertStringContainsString('class="way-1"', $svg);
        self::assertStringContainsString('Card|3 (75.0%)', $svg);
        self::assertStringContainsString('PayPal|1 (25.0%)', $svg);
    }
}
