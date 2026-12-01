<?php

declare(strict_types=1);

namespace CW\Ui;

/**
 * The Dashboard's charts (CW-1198; PLAN 5.2; docs/decisions.md OV13): drawn on the server as inline <svg> text (CSP: nothing from another site,
 * no inline style, no script needed to see them). Pure: numbers in, markup out. Geometry in attributes, colours by CSS classes of app.css; every
 * mark carries a <title> (what a screen reader and a long press say) and its figures in data-tip (app.js's tooltip: one line per "|"), and sits
 * inside an <a> to the page behind it when it has one. Amounts are pence; labels whole pounds.
 */
final class Charts
{
    private const W = 720;
    private const H = 240;
    private const PAD_L = 64;
    private const PAD_B = 28;
    private const PAD_T = 12;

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
     * (its class) and $legend the series' words [bar, line, faint].
     *
     * @param list<array<string, mixed>> $points
     * @param array{0: string, 1: ?string, 2: ?string} $legend
     */
    public static function bars(array $points, array $legend, string $kind, bool $money = true): Svg
    {
        $n = count($points);
        $w = self::W - self::PAD_L - 8;
        $h = self::H - self::PAD_B - self::PAD_T;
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
        $y = static fn (int $v): float => round(self::PAD_T + ($top - $v) * $h / $range, 1);
        $fmt = static fn (int $v): string => $money ? self::pounds($v) : number_format($v);
        $out = '<svg class="' . self::e($kind) . ' chart" viewBox="0 0 ' . self::W . ' ' . self::H . '" role="img" aria-label="' . self::e($legend[0]) . '" preserveAspectRatio="none">';
        for ($v = $bottom; $v <= $top; $v += $step) {
            $out .= '<line class="grid' . ($v === 0 ? ' zero' : '') . '" x1="' . self::PAD_L . '" x2="' . self::W . '" y1="' . $y($v) . '" y2="' . $y($v) . '"/>'
                . '<text class="tick" x="' . (self::PAD_L - 6) . '" y="' . ($y($v) + 4) . '" text-anchor="end">' . self::e($fmt($v)) . '</text>';
        }
        $slot = $n > 0 ? $w / $n : $w;
        $bw = max(1.0, round($slot * 0.7, 1));
        $line = [];
        $faint = [];
        foreach ($points as $i => $p) {
            $x = round(self::PAD_L + $i * $slot + ($slot - $bw) / 2, 1);
            $cx = round(self::PAD_L + $i * $slot + $slot / 2, 1);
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
            if ($n <= 12 || $i === 0 || $i === $n - 1 || $i % (int) ceil($n / 6) === 0) {
                $out .= '<text class="xlab" x="' . $cx . '" y="' . (self::H - 8) . '" text-anchor="middle">' . self::e((string) ($p['label'] ?? '')) . '</text>';
            }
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
        return new Svg($out . '</svg>');
    }

    /**
     * The waterfall (PLAN 4.3 W4): each step a row (its own group) whose bar starts where the one before ended (green up, red down, the last
     * solid), a link to its page. $steps list of ['label' => string, 'amount' => int, 'href' => ?string, 'mark' => ?string, 'chips' => list<string>];
     * $total ['label', 'amount', 'href', 'mark', 'chips']. A row's mark is in its tip and title; its chips (the owner, 1 Dec 2026: the card fees
     * row said nothing of its estimate) are drawn ON the row, under its label: the page's amber pill (chip needs: the tone's tint and words,
     * app.css), the row one line taller. A pill is as wide as its words need in the page's font, the words centred in it.
     *
     * @param list<array<string, mixed>> $steps
     * @param array{label: string, amount: int, href: ?string, mark?: ?string, chips?: list<string>} $total
     */
    public static function waterfall(array $steps, array $total): Svg
    {
        $all = [...$steps, ['label' => $total['label'], 'amount' => (int) $total['amount'], 'href' => $total['href'], 'mark' => $total['mark'] ?? null,
            'chips' => $total['chips'] ?? [], 'total' => true]];
        $rh = 30;
        $chipLine = 22;
        $h = 8;
        foreach ($all as $s) {
            $h += $rh + (($s['chips'] ?? []) !== [] ? $chipLine : 0);
        }
        $lab = 250;
        $w = self::W - $lab - 110;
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
        $x = static fn (int $v): float => round($lab + ($v - $lo) * $w / max(1, $hi - $lo), 1);
        $out = '<svg class="wf-chart" viewBox="0 0 ' . self::W . ' ' . $h . '" role="img" aria-label="' . self::e($total['label']) . '">';
        $out .= '<line class="grid zero" x1="' . $x(0) . '" x2="' . $x(0) . '" y1="0" y2="' . $h . '"/>';
        $run = 0;
        $yy = 4;
        foreach ($all as $s) {
            $a = (int) $s['amount'];
            $isTotal = ($s['total'] ?? false) === true;
            [$from, $to] = $isTotal ? [0, $a] : [$run, $run + $a];
            $run = $isTotal ? $run : $run + $a;
            $cls = $isTotal ? 'wf-total' : ($a >= 0 ? 'wf-up' : 'wf-down');
            $tip = $s['label'] . '|' . self::pounds($a) . (($s['mark'] ?? null) !== null ? '|' . $s['mark'] : '');
            $chips = '';
            $cx = 0.0;
            foreach ($s['chips'] ?? [] as $word) {
                $cw = self::chipWidth((string) $word);
                $chips .= '<g class="wf-chip chip needs"><rect x="' . $cx . '" y="' . ($yy + 27) . '" width="' . $cw . '" height="20" rx="10"/>'
                    . '<text x="' . round($cx + $cw / 2, 1) . '" y="' . ($yy + 41) . '" text-anchor="middle">' . self::e((string) $word) . '</text></g>';
                $cx = round($cx + $cw + 6, 1);
            }
            $mark = '<text class="wf-label" x="0" y="' . ($yy + 18) . '">' . self::e((string) $s['label']) . '</text>'
                . '<rect class="' . $cls . '" x="' . min($x($from), $x($to)) . '" y="' . ($yy + 4) . '" width="' . max(1.0, abs($x($to) - $x($from)))
                . '" height="' . ($rh - 10) . '" data-tip="' . self::e($tip) . '" tabindex="0"><title>' . self::e(str_replace('|', ' - ', $tip)) . '</title></rect>'
                . '<text class="wf-amount" x="' . self::W . '" y="' . ($yy + 18) . '" text-anchor="end">' . self::e(self::pounds($a)) . '</text>' . $chips;
            $out .= '<g class="wf-row">' . (($s['href'] ?? null) !== null ? '<a href="' . self::e((string) $s['href']) . '">' . $mark . '</a>' : $mark) . '</g>';
            $yy += $rh + ($chips !== '' ? $chipLine : 0);
        }
        return new Svg($out . '</svg>');
    }

    /**
     * A waterfall chip's pill width: its words at 12 px semi-bold (the page's .chip) in its font (Poppins, ~7 px a letter, generous for the narrower
     * fallbacks) and 8 px either side. The words are centred in it (text-anchor middle), so a font a little wider or narrower only moves the
     * padding.
     */
    private static function chipWidth(string $word): float
    {
        return round(mb_strlen($word, 'UTF-8') * 7 + 16, 1);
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
