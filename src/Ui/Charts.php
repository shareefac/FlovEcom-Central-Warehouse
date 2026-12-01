<?php

declare(strict_types=1);

namespace CW\Ui;

/**
 * The Dashboard's charts (CW-1198; PLAN 5.2; docs/decisions.md OV13): drawn on the server (CSP: nothing from another site, no inline style, no
 * script needed to see them). Pure: numbers in, markup out. The MARKS are inline <svg> (geometry in attributes, colours by CSS classes of
 * app.css); every WORD (amounts, days, hours, a waterfall row's name, chips and amount) is HTML around the picture, so it keeps the page's text
 * size at any width (LOOK2, the lead, 1 Dec 2026: inside a picture scaled to a 375 px phone the words were ~5-7 px). Every mark carries a <title>
 * and its figures in data-tip (app.js's tooltip: one line per "|"); a bar chart's bars sit inside an <a> to the page behind them when they have
 * one, a waterfall row's name is that link. Amounts are pence; labels whole pounds.
 */
final class Charts
{
    /** A bar chart's picture: its marks only, from its top (the highest amount) to its foot (the lowest), edge to edge. */
    private const W = 720;
    private const H = 240;
    /** A waterfall bar's picture (stretched to its column: one scale for every row). */
    private const WF_W = 1000;
    private const WF_H = 20;

    /** Whole pounds with the sign: "£1,234" / "-£56". */
    public static function pounds(int $pence): string
    {
        $p = (int) round($pence / 100);
        return ($p < 0 ? '-' : '') . '£' . number_format(abs($p));
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A round step for an axis of $max (1, 2, 2.5, 5 x 10^n), so the ticks read well. */
    private static function step(int $max): int
    {
        if ($max <= 0) {
            return 1;
        }
        $raw = $max / 4;
        $mag = 10 ** (int) floor(log10($raw));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($raw <= $m * $mag) {
                return max(1, (int) ceil($m * $mag));
            }
        }
        return (int) (10 * $mag);
    }

    /**
     * Bars (one series) with up to two lines over them (PLAN 4.3 W3, W2): $points list of ['bar' => int, 'line' => ?int, 'faint' => ?int, 'label'
     * => string (x), 'tip' => list<string>, 'href' => ?string, 'part' => bool]. Negative values draw below the zero line. $kind names the chart
     * (its class) and $legend the series' words [bar, line, faint]. The markup (LOOK2): <div class="chart-box {kind}-box"> holding the amounts up
     * the side (.chart-y, lowest first, one per grid line: app.css spreads them evenly over the picture's height, each centred on its line), the
     * picture (<svg class="{kind} chart">: grid lines, bars, lines; no word) and one slot under each bar (.chart-x) holding its day or hour when
     * it is one shown (every bar up to 12, else the first, the last and every n/6th, but none closer to the last than that gap). The box's
     * data-ticks (the number of amounts) lets app.css keep the picture as tall as its amounts need (LOOK3).
     *
     * @param list<array<string, mixed>> $points
     * @param array{0: string, 1: ?string, 2: ?string} $legend
     */
    public static function bars(array $points, array $legend, string $kind, bool $money = true): Svg
    {
        $n = count($points);
        $w = self::W;
        $h = self::H;
        $vals = [0];
        foreach ($points as $p) {
            foreach (['bar', 'line', 'faint'] as $k) {
                if (isset($p[$k]) && $p[$k] !== null) {
                    $vals[] = (int) $p[$k];
                }
            }
        }
        $hi = max($vals);
        $lo = min($vals);
        $step = self::step(max($hi, -$lo, 1));
        $top = (int) (ceil(max($hi, 1) / $step) * $step);
        $bottom = $lo < 0 ? (int) (floor($lo / $step) * $step) : 0;
        $range = max(1, $top - $bottom);
        $y = static fn (int $v): float => round(($top - $v) * $h / $range, 1);
        $fmt = static fn (int $v): string => $money ? self::pounds($v) : number_format($v);
        $out = '<svg class="' . self::e($kind) . ' chart" viewBox="0 0 ' . self::W . ' ' . self::H . '" role="img" aria-label="' . self::e($legend[0]) . '" preserveAspectRatio="none">';
        $side = '';
        $ticks = 0;
        for ($v = $bottom; $v <= $top; $v += $step) {
            $ticks++;
            $out .= '<line class="grid' . ($v === 0 ? ' zero' : '') . '" x1="0" x2="' . self::W . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/>';
            $side .= '<span>' . self::e($fmt($v)) . '</span>';
        }
        $slot = $n > 0 ? $w / $n : $w;
        $bw = max(1.0, round($slot * 0.7, 1));
        $line = [];
        $faint = [];
        $under = '';
        foreach ($points as $i => $p) {
            $x = round($i * $slot + ($slot - $bw) / 2, 1);
            $cx = round($i * $slot + $slot / 2, 1);
            $v = (int) $p['bar'];
            $y0 = $y(0);
            $y1 = $y($v);
            $tip = implode('|', array_map('strval', $p['tip'] ?? []));
            $rect = '<rect class="bar' . (($p['part'] ?? false) ? ' part' : '') . ($v < 0 ? ' neg' : '') . '" x="' . $x . '" y="' . min($y0, $y1) . '" width="' . $bw
                . '" height="' . max(0.5, abs($y0 - $y1)) . '" data-tip="' . self::e($tip) . '" tabindex="0"><title>' . self::e(str_replace('|', ' - ', $tip)) . '</title></rect>';
            $out .= ($p['href'] ?? null) !== null ? '<a href="' . self::e((string) $p['href']) . '">' . $rect . '</a>' : $rect;
            if (isset($p['line']) && $p['line'] !== null) {
                $line[] = $cx . ',' . $y((int) $p['line']);
            }
            if (isset($p['faint']) && $p['faint'] !== null) {
                $faint[] = $cx . ',' . $y((int) $p['faint']);
            }
            // LOOK3 (Codex #5): the last is always shown, so a word closer to it than the usual gap is left out (31 Oct beside 1 Nov overlapped)
            $gap = (int) ceil($n / 6);
            $shown = $n <= 12 || $i === 0 || $i === $n - 1 || ($i % $gap === 0 && $n - 1 - $i >= $gap);
            $under .= '<span>' . ($shown ? self::e((string) ($p['label'] ?? '')) : '') . '</span>';
        }
        if ($faint !== [] && $legend[2] !== null) {
            $out .= '<polyline class="line faint" data-series="faint" points="' . implode(' ', $faint) . '"/>';
        }
        if ($line !== [] && $legend[1] !== null) {
            $out .= '<polyline class="line main" data-series="line" points="' . implode(' ', $line) . '"/>';
            foreach ($line as $pt) {
                [$px, $py] = explode(',', $pt);
                $out .= '<circle class="dot" data-series="line" cx="' . $px . '" cy="' . $py . '" r="2.5"/>';
            }
        }
        return new Svg('<div class="chart-box ' . self::e($kind) . '-box" data-ticks="' . $ticks . '"><div class="chart-y" aria-hidden="true">' . $side . '</div>' . $out . '</svg>'
            . '<div class="chart-x" aria-hidden="true">' . $under . '</div></div>');
    }

    /**
     * The waterfall (PLAN 4.3 W4; LOOK2, the lead, 1 Dec 2026: readable on a phone and on a desktop): HTML rows (<div class="wf-chart">, a row
     * each, the total last), each row's cells (.wf-cells: ONE link to its page when it has one, LOOK3) holding its name (.wf-name) with its chips
     * (the page's own <span class="chip needs">, its tip as the title), its bar (a small <svg class="wf-bar">, no word in it: the step starts
     * where the one before ended, green up, red down, the total solid from 0; every row on one scale, 0..1000 over the column) and its amount
     * (.wf-amount); app.css lays them out name | bar | amount, and in a narrow card or on a phone the name and the amount with the bar under
     * them. $steps list of ['label' => string, 'amount' => int, 'href' => ?string, 'mark' => ?string, 'chips' => list<array{text: string, tip:
     * string}>]; $total the same keys. A row's mark is in its tooltip (the cells' data-tip) and its bar's title.
     *
     * @param list<array<string, mixed>> $steps
     * @param array{label: string, amount: int, href: ?string, mark?: ?string, chips?: list<array{text: string, tip: string}>} $total
     */
    public static function waterfall(array $steps, array $total): Svg
    {
        $all = [...$steps, ['label' => $total['label'], 'amount' => (int) $total['amount'], 'href' => $total['href'], 'mark' => $total['mark'] ?? null,
            'chips' => $total['chips'] ?? [], 'total' => true]];
        $run = 0;
        $hi = 0;
        $lo = 0;
        foreach ($steps as $s) {
            $run += (int) $s['amount'];
            $hi = max($hi, $run, $run - (int) $s['amount']);
            $lo = min($lo, $run, $run - (int) $s['amount']);
        }
        $hi = max($hi, (int) $total['amount'], 1);
        $lo = min($lo, (int) $total['amount']);
        $x = static fn (int $v): float => round(($v - $lo) * self::WF_W / max(1, $hi - $lo), 1);
        $out = '<div class="wf-chart" role="list" aria-label="' . self::e($total['label']) . '">';
        $run = 0;
        foreach ($all as $s) {
            $a = (int) $s['amount'];
            $isTotal = ($s['total'] ?? false) === true;
            [$from, $to] = $isTotal ? [0, $a] : [$run, $run + $a];
            $run = $isTotal ? $run : $run + $a;
            $cls = $isTotal ? 'wf-total' : ($a >= 0 ? 'wf-up' : 'wf-down');
            $tip = $s['label'] . '|' . self::pounds($a) . (($s['mark'] ?? null) !== null ? '|' . $s['mark'] : '');
            $name = '<span class="wf-name">' . self::e((string) $s['label']) . '</span>';
            $chips = '';
            foreach ($s['chips'] ?? [] as $c) {
                $chips .= ' <span class="chip needs" title="' . self::e((string) $c['tip']) . '">' . self::e((string) $c['text']) . '</span>';
            }
            $bar = '<svg class="wf-bar" viewBox="0 0 ' . self::WF_W . ' ' . self::WF_H . '" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
                . '<line class="wf-zero" x1="' . $x(0) . '" x2="' . $x(0) . '" y1="0" y2="' . self::WF_H . '"/>'
                . '<rect class="' . $cls . '" x="' . min($x($from), $x($to)) . '" y="3" width="' . max(2.0, round(abs($x($to) - $x($from)), 1)) . '" height="' . (self::WF_H - 6)
                . '"><title>' . self::e(str_replace('|', ' - ', $tip)) . '</title></rect></svg>';
            // LOOK3 (Codex #2): a row with a page is ONE link holding its name, bar and amount (a click anywhere on it, a second tap on its bar),
            // its tooltip on the link's focus and hover (app.js: data-tip); a row without one is no link and no tab stop
            $cells = '<span class="wf-label">' . $name . $chips . '</span>' . $bar . '<span class="wf-amount num">' . self::e(self::pounds($a)) . '</span>';
            $out .= '<div class="wf-row' . ($isTotal ? ' wf-row-total' : '') . '" role="listitem">' . (($s['href'] ?? null) !== null
                ? '<a class="wf-cells" href="' . self::e((string) $s['href']) . '" data-tip="' . self::e($tip) . '">' . $cells . '</a>'
                : '<div class="wf-cells" data-tip="' . self::e($tip) . '">' . $cells . '</div>') . '</div>';
        }
        return new Svg($out . '</div>');
    }

    /**
     * One bar split by share (PLAN 4.3 W8: the orders by payment way): $parts list of ['label', 'value' (count)]; each part's class way-<n>.
     *
     * @param list<array{label: string, value: int}> $parts
     */
    public static function share(array $parts, string $aria): Svg
    {
        $sum = max(1, array_sum(array_column($parts, 'value')));
        $out = '<svg class="share-bar" viewBox="0 0 ' . self::W . ' 28" role="img" aria-label="' . self::e($aria) . '" preserveAspectRatio="none">';
        $x = 0.0;
        foreach ($parts as $i => $p) {
            $pw = round(self::W * $p['value'] / $sum, 1);
            $pct = number_format(100 * $p['value'] / $sum, 1) . '%';
            $tip = $p['label'] . '|' . number_format($p['value']) . ' (' . $pct . ')';
            $out .= '<rect class="way-' . min($i, 5) . '" x="' . $x . '" y="2" width="' . max(0.5, $pw) . '" height="24" data-tip="' . self::e($tip) . '" tabindex="0"><title>'
                . self::e(str_replace('|', ' - ', $tip)) . '</title></rect>';
            $x += $pw;
        }
        return new Svg($out . '</svg>');
    }
}
