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
        self::assertStringContainsString('<svg class="day-chart chart"', $svg, 'the picture (LOOK2: its words are HTML around it)');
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
        self::assertStringContainsString('<a class="wf-cells" href="/real" data-tip="Real profit|£300">', $svg, 'the total row links to Real profit (LOOK3: the whole row is the link)');
        self::assertStringNotContainsString('style=', $svg);
        self::assertSame('-£1,235', Charts::pounds(-123456));
        self::assertSame('£0', Charts::pounds(49));
    }

    /**
     * CW-1198 follow-up, LOOK2 + LOOK3 (the lead and the final Codex review, 1 Dec 2026): the waterfall is HTML rows; each row's words (its name,
     * its chips: the page's own chip needs, and its amount) are HTML text, only its bar is a picture (no word in it, every row's bar on ONE
     * scale: a step starts where the one before ended); a row with a page is ONE link holding its name, bar and amount (Codex #2: clicking the
     * amount or the bar opens the page again, the tooltip on the link's focus and hover: its data-tip), never a link inside a link; a row
     * without a page is not focusable. LOOK2 seen failing on 3b565853, LOOK3 on 3bd7cc80, each on its assertion.
     */
    public function testTheWaterfallIsHtmlRowsWithOnlyTheBarsDrawn(): void
    {
        $html = Charts::waterfall([['label' => 'Sales', 'amount' => 100000, 'href' => '/a'],
            ['label' => 'Card fees', 'amount' => -2000, 'href' => '/gp', 'mark' => 'estimated', 'chips' => [['text' => 'estimated', 'tip' => 'Card fees tip']]],
            ['label' => 'Cost & co', 'amount' => -60000, 'href' => null]],
            ['label' => 'Real profit', 'amount' => 38000, 'href' => '/real', 'mark' => 'estimated, <not> complete',
                'chips' => [['text' => 'estimated', 'tip' => 'why 1'], ['text' => '<not> complete', 'tip' => 'why 2']]])->markup;
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($html), 'well-formed markup');
        $x = new \DOMXPath($doc);
        self::assertSame(0, $x->query('//*[local-name()="text"]')->length, 'no word drawn inside a picture');
        $rows = $x->query('/div[@class="wf-chart"]/div[contains(concat(" ", @class, " "), " wf-row ")]');
        self::assertSame(4, $rows->length, 'HTML rows, one per step and the total last');
        // a row with a page: ONE link (a.wf-cells) holding name | bar | amount, the tooltip's figures on it; no link inside it
        $cells = [];
        foreach ($rows as $i => $row) {
            $c = $x->query('./*[contains(concat(" ", @class, " "), " wf-cells ")]', $row);
            self::assertSame(1, $c->length, "row {$i}: its cells");
            $cells[] = $c->item(0);
            $kids = array_values(array_filter(iterator_to_array($c->item(0)->childNodes), static fn (\DOMNode $k): bool => $k instanceof \DOMElement));
            self::assertSame(['span', 'svg', 'span'], array_map(static fn (\DOMElement $k): string => $k->localName, $kids), "row {$i}: name | bar | amount inside its cells");
            self::assertSame(0, $x->query('.//*[local-name()="a"]', $c->item(0))->length, "row {$i}: no link inside");
            self::assertSame(0, $x->query('.//*[@data-tip]', $c->item(0))->length, "row {$i}: the bar carries no tooltip of its own");
        }
        self::assertSame([['a', '/a'], ['a', '/gp'], ['div', ''], ['a', '/real']], array_map(static fn (\DOMElement $c): array => [$c->localName, $c->getAttribute('href')], $cells),
            'a row with a page is one link; a row without one is no link');
        self::assertSame(['Sales|£1,000', 'Card fees|-£20|estimated', 'Cost &amp; co|-£600', 'Real profit|£380|estimated, &lt;not&gt; complete'],
            array_map(static fn (\DOMElement $c): string => htmlspecialchars($c->getAttribute('data-tip'), ENT_NOQUOTES), $cells), 'the tooltip\'s figures on the row (app.js: focus and hover)');
        self::assertSame('', $cells[2]->getAttribute('tabindex'), 'a row without a page is not a tab stop');
        $texts = static fn (string $q, \DOMNode $in): array => array_map(static fn (\DOMNode $n): string => trim($n->textContent), iterator_to_array($x->query($q, $in) ?: []));
        $got = [];
        foreach ($cells as $c) {
            $got[] = [$texts('./*[@class="wf-label"]/*[@class="wf-name"]', $c), $texts('./*[contains(concat(" ", @class, " "), " wf-amount ")]', $c),
                $texts('./*[@class="wf-label"]/span[@class="chip needs"]', $c)];
        }
        self::assertSame([[['Sales'], ['£1,000'], []], [['Card fees'], ['-£20'], ['estimated']], [['Cost & co'], ['-£600'], []],
            [['Real profit'], ['£380'], ['estimated', '<not> complete']]], $got, 'each row: its name, its amount, its chips, as HTML text');
        self::assertSame(['Card fees tip', 'why 1', 'why 2'], array_map(static fn (\DOMElement $n): string => $n->getAttribute('title'), iterator_to_array($x->query('//span[@class="chip needs"]'))),
            'each chip says why');
        // the bar: the row's only picture, one rect, no word; the bars on one scale (0..1000): the card fees start where the sales ended, the total from 0
        $bar = static function (int $i) use ($x, $cells): array {
            $svg = $x->query('./*[local-name()="svg"]', $cells[$i]);
            self::assertSame(1, $svg->length, "row {$i}: one picture");
            $r = $x->query('./*[local-name()="rect"]', $svg->item(0));
            self::assertSame(1, $r->length, "row {$i}: one bar");
            $e = $r->item(0);
            return [$e->getAttribute('class'), (float) $e->getAttribute('x'), (float) $e->getAttribute('x') + (float) $e->getAttribute('width')];
        };
        [$c0, $l0, $r0] = $bar(0);
        [$c1, $l1, $r1] = $bar(1);
        [$c2, , $r2] = $bar(2);
        [$c3, $l3] = $bar(3);
        self::assertSame(['wf-up', 'wf-down', 'wf-down', 'wf-total'], [$c0, $c1, $c2, $c3], 'green up, red down, the total solid');
        self::assertEqualsWithDelta($r0, $r1, 0.11, 'the card fees start where the sales ended');
        self::assertEqualsWithDelta($l1, $r2, 0.11, 'the cost starts where the card fees ended');
        self::assertEqualsWithDelta($l0, $l3, 0.11, 'the total from 0, as the sales');
        self::assertSame('0 0 1000 20', $x->query('//*[local-name()="svg"]')->item(0)->getAttribute('viewBox'));
        self::assertStringContainsString('<title>Card fees - -£20 - estimated</title>', $html, 'the bar\'s title keeps the mark');
        self::assertStringContainsString('Cost &amp; co', $html, 'escaped');
        self::assertStringNotContainsString('style=', $html);
    }

    /**
     * LOOK2: the bar charts' words (the amounts up the side, the days or hours under the bars) are HTML around the picture, at the page's
     * text size whatever the width (inside the picture, scaled to a 375 px phone, they were ~7 px and squeezed); the picture holds only the
     * marks, its grid lines from its top (the highest amount) to its foot (the lowest), evenly as the amounts. Seen failing on 3b565853.
     */
    public function testTheBarChartsWordsAreHtmlAroundThePicture(): void
    {
        $html = Charts::bars(self::points([12000, 34000, -5000], [3000, 9000, -8000]), ['Sales', 'Real profit', null], 'day-chart')->markup;
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($html), 'well-formed markup');
        $x = new \DOMXPath($doc);
        self::assertSame(0, $x->query('//*[local-name()="text"]')->length, 'no word drawn inside the picture');
        $words = static fn (string $q): array => array_map(static fn (\DOMNode $n): string => $n->textContent, iterator_to_array($x->query($q) ?: []));
        self::assertSame(['-£100', '£0', '£100', '£200', '£300', '£400'], $words('/div[@class="chart-box day-chart-box"]/div[@class="chart-y"]/span'),
            'the amounts up the side, lowest first');
        self::assertSame(['1', '2', '3'], $words('/div[@class="chart-box day-chart-box"]/div[@class="chart-x"]/span'), 'one slot under each bar');
        $lines = $x->query('//*[local-name()="line"][contains(@class, "grid")]');
        self::assertSame(6, $lines->length, 'one grid line per amount');
        self::assertSame(['240', '0'], [$lines->item(0)->getAttribute('y1'), $lines->item(5)->getAttribute('y1')], 'from the foot to the top of the picture');
        self::assertSame(1, $x->query('/div/*[local-name()="svg"][@class="day-chart chart"]')->length, 'the picture keeps its classes (app.js: svg.chart)');
        // LOOK3 (Codex #3): the box names its number of amounts, so app.css gives the picture the height they need (never less)
        self::assertSame(1, $x->query('/div[@class="chart-box day-chart-box"][@data-ticks="6"]')->length, 'the box says: 6 amounts up the side');
        $many = new \DOMDocument();
        self::assertTrue($many->loadXML(Charts::bars(self::points(array_fill(0, 20, 100)), ['Sales', null, null], 'day-chart')->markup));
        $slots = array_map(static fn (\DOMNode $n): string => $n->textContent, iterator_to_array((new \DOMXPath($many))->query('//div[@class="chart-x"]/span')));
        self::assertCount(20, $slots, 'a slot under each bar');
        self::assertSame(['1', '5', '9', '13', '20'], array_values(array_filter($slots, static fn (string $t): bool => $t !== '')),
            'the words in every 4th and the last; LOOK3: one closer to the last than that gap (17) left out');
        // LOOK3 (Codex #5): 1 Oct - 1 Nov (32 bars): the last is always shown, so a word closer to it than the others' gap (6 slots) is left
        // out (31 Oct and 1 Nov overlapped on a 600 px picture)
        $month = new \DOMDocument();
        self::assertTrue($month->loadXML(Charts::bars(self::points(array_fill(0, 32, 100)), ['Sales', null, null], 'day-chart')->markup));
        $slots = array_map(static fn (\DOMNode $n): string => $n->textContent, iterator_to_array((new \DOMXPath($month))->query('//div[@class="chart-x"]/span')));
        self::assertCount(32, $slots);
        self::assertSame(['1', '7', '13', '19', '25', '32'], array_values(array_filter($slots, static fn (string $t): bool => $t !== '')), 'no word one slot before the last');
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
