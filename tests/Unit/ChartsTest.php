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

    public function testTheShareBarAddsUpToTheWhole(): void
    {
        $svg = Charts::share([['label' => 'Card', 'value' => 3], ['label' => 'PayPal', 'value' => 1]], 'Orders by payment way')->markup;
        self::assertStringContainsString('class="way-0"', $svg);
        self::assertStringContainsString('class="way-1"', $svg);
        self::assertStringContainsString('Card|3 (75.0%)', $svg);
        self::assertStringContainsString('PayPal|1 (25.0%)', $svg);
    }
}
