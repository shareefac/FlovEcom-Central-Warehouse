<?php
// Profit › Dashboard (CW-1198, 0088; docs/decisions.md OV9, OV11-OV14; PLAN 4, 5, 6 and 13; the approved design of 30 Nov 2026, Main.dc.html):
// the options (days, From / To, shop, compare; Show page-local, "Keep this shop" the switch), the line that names what is shown, the at-a-glance
// chips, six tiles, today so far, the day chart, where the money went, needs a look, the shops side by side, best sellers and losses, delivery,
// payment fees, refunds, sent in part and follow-ups, discounts (CW-1204: split into points and coupons, with the coupon codes used). Every figure opens the Profit page behind it for the same shop and days. Charts
// are server-drawn <svg> (Ui\Charts); app.js adds the tooltip, the series switches, the sort and the From / To rule. On a phone one column.
$D = \CW\Ui\Words::DASH;
$c = $d['cur'];
$prev = $d['prev'];
$gbp = static fn (int $p): string => \CW\Ui\Charts::pounds($p);
$pence = static fn (int $p): string => \CW\Expenses\ExpenseMoney::gbp($p);
$pctOf = static fn (?int $bp): string => \CW\Profit\ProfitViews::pct($bp);
$change = static function (?int $now, ?int $was) use ($D): ?array {
    if ($now === null || $was === null || $was <= 0) {
        return null;
    }
    $bp = intdiv(($now - $was) * 10000 + ($now >= $was ? intdiv($was, 2) : -intdiv($was, 2)), $was);
    return ['up' => $bp >= 0, 'text' => \CW\Ui\Words::say('DASH', $bp >= 0 ? 'up' : 'down', number_format(abs($bp) / 100, 1) . '%')];
};
$avg = static fn (array $f): ?int => $f['orders'] > 0 ? intdiv($f['goods'] + intdiv($f['orders'], 2), $f['orders']) : null;
$realNow = $d['realNow'];
$tiles = [
    ['key' => 'sales', 'label' => $D['sales'], 'value' => $gbp($c['goods']), 'sub' => null, 'cmp' => $prev === null ? null : $change($c['goods'], $prev['goods']),
        'was' => $prev === null ? null : $gbp($prev['goods']), 'href' => $links['orders']],
    ['key' => 'real', 'label' => $D['real'], 'value' => $realNow === null ? '-' : $gbp($realNow['real']),
        'sub' => $realNow === null ? ($d['withExpenses'] ? null : $D['no_real']) : \CW\Ui\Words::say('DASH', 'real_pct', $pctOf(\CW\Profit\ProfitMath::marginBp($realNow['real'], $realNow['goods']))),
        'cmp' => $d['realPrev'] === null || $realNow === null ? null : $change($realNow['real'], $d['realPrev']['real']),
        'was' => $d['realPrev'] === null ? null : $gbp($d['realPrev']['real']), 'href' => $links['real']],
    ['key' => 'margin', 'label' => $D['margin'], 'value' => $pctOf($c['margin_bp']), 'sub' => \CW\Ui\Words::say('DASH', 'profit_goods', $gbp($c['profit'])),
        'cmp' => $prev === null || $c['margin_bp'] === null || $prev['margin_bp'] === null ? null
            : ['up' => $c['margin_bp'] >= $prev['margin_bp'], 'text' => \CW\Ui\Words::say('DASH', $c['margin_bp'] >= $prev['margin_bp'] ? 'points_up' : 'points_down',
                number_format(abs($c['margin_bp'] - $prev['margin_bp']) / 100, 1))],
        'was' => $prev === null ? null : $pctOf($prev['margin_bp']), 'href' => $links['periods']],
    ['key' => 'orders', 'label' => $D['orders'], 'value' => number_format($c['orders']), 'sub' => null, 'cmp' => $prev === null ? null : $change($c['orders'], $prev['orders']),
        'was' => $prev === null ? null : number_format($prev['orders']), 'href' => $links['orders']],
    ['key' => 'avg', 'label' => $D['avg'], 'value' => $avg($c) === null ? '-' : $pence((int) $avg($c)), 'sub' => null,
        'cmp' => $prev === null ? null : $change($avg($c), $avg($prev)), 'was' => $prev === null || $avg($prev) === null ? null : $pence((int) $avg($prev)), 'href' => $links['orders']],
    ['key' => 'units', 'label' => $D['units'], 'value' => number_format($c['units']),
        'sub' => $c['orders'] > 0 ? \CW\Ui\Words::say('DASH', 'per_order', number_format($c['units'] / $c['orders'], 1)) : null,
        'cmp' => $prev === null ? null : $change($c['units'], $prev['units']), 'was' => $prev === null ? null : number_format($prev['units']), 'href' => $links['products']],
];
$wf = $d['wf'];
// the daily Real profit (the day table's column): with the expenses and while the day check holds (the Codex review of stage B, #3)
$dayReal = $d['withExpenses'] && $d['daysOk'];
// CW-1197 DE18: the delivery estimate could not be read on this request ("updating"): every Real profit picture is without it and says so,
// as Real profit's own page does (the lead, 30 Nov)
$updating = $d['withExpenses'] && ($d['updating'] ?? false);
$tod = $d['today'];
$weekday = (new \DateTimeImmutable($tod['lastDay']))->format('l');
// the order cards: from the daily facts (OwnerDayFacts, OV17) once they are whole; before that (the go-live's backfill) each says so
$loss = $d['orders']['all'] ?? null;
$ordersOver = \CW\Ui\Words::DASH['facts_preparing'];
// the card fees estimated ($gpEst), the units waiting for their buying price ($noCost) and the Real profit tile's chips ($realChips, the
// waterfall's Real profit row draws the same list): ProfitController::realMarks, once, so no two places say different things (1 Dec 2026)
$lookNoCost = $noCost;
$notStarted = [];
foreach ($d['rows'] as $r) {
    if (!$r['started']) {
        $notStarted[] = \CW\Ui\Words::say('DASH', 'look_not_started', (string) $r['shop'], $r['from'] === null ? '-' : \CW\Ui\Html::day((string) $r['from']));
    }
}
$billsText = implode(', ', array_map(static fn (string $carrier, string $billDay): string => (\CW\Ui\Words::DASH['carrier_' . $carrier] ?? $carrier) . ' ' . \CW\Ui\Html::day($billDay),
    array_keys($d['bills']), array_values($d['bills'])));
$byList = $d['products'][$by] ?? null;
$sumRows = static function (array $rows, string $k): int {
    $s = 0;
    foreach ($rows as $r) {
        $s += $r['started'] && $r[$k] !== null ? (int) $r[$k] : 0;
    }
    return $s;
};
?>
<?= $head(\CW\Ui\Words::MENU['profit_dashboard'], intro: 'profit_dashboard', eyebrow: $firstName !== '' ? \CW\Ui\Words::say('DASH', 'greeting', $firstName) : '') ?>
<p class="dash-shown" role="status"><strong><?= $e($shopName) ?></strong> - <?= $e(\CW\Ui\Html::day($from)) ?> <?= $word('PROFIT', 'dash_to') ?> <?= $e(\CW\Ui\Html::day($to)) ?> - <?= $word('PROFIT', 'dash_ex_vat') ?> - <?= $e($asAt) ?> <a href="<?= $e($links['refresh']) ?>"><?= $e($D['refresh']) ?></a></p>

<form class="card rp-options dash-options" method="get" aria-label="<?= $word('PROFIT', 'options') ?>" data-from-to="1">
  <input type="hidden" name="cmp" value="1">
  <div class="rp-opt"><label for="pf-period"><?= $e($D['days']) ?></label>
    <select id="pf-period" name="period">
<?php foreach ($periods as $p): ?>
      <option value="<?= $e($p) ?>"<?php if ($period === $p): ?> selected<?php endif; ?>><?= $e($D[$p]) ?></option>
<?php endforeach; ?>
      <option value="choose"<?php if ($period === 'choose'): ?> selected<?php endif; ?>><?= $e($D['choose']) ?></option>
    </select>
  </div>
  <div class="rp-opt"><label for="pf-from"><?= $word('PROFIT', 'from') ?></label><input id="pf-from" type="date" name="from" value="<?= $e($from) ?>"></div>
  <div class="rp-opt"><label for="pf-to"><?= $word('PROFIT', 'to') ?></label><input id="pf-to" type="date" name="to" value="<?= $e($to) ?>"></div>
  <div class="rp-opt"><label for="pf-store"><?= $word('PROFIT', 'store') ?></label>
    <select id="pf-store" name="store">
      <option value="<?= $e($shopAll ?? '') ?>"><?= $e($D['all_shops']) ?></option>
<?php foreach ($stores as $s): ?>
      <option value="<?= $e((string) $s['id']) ?>"<?php if ($storeId === $s['id']): ?> selected<?php endif; ?>><?= $e($s['name']) ?></option>
<?php endforeach; ?>
    </select>
  </div>
  <label class="rp-check"><input type="checkbox" name="compare" value="1"<?php if ($compare): ?> checked<?php endif; ?>> <span><?= $e($D['compare']) ?></span></label>
  <button type="submit" class="btn"><?= $word('PROFIT', 'run') ?></button>
<?php if (($shopPick ?? null) !== null): ?>
  <button type="submit" class="btn" name="pick" value="<?= $e($shopPick) ?>" title="<?= $word('PROFIT', 'keep_shop_help') ?>"><?= $word('PROFIT', 'keep_shop') ?></button>
<?php endif; ?>
</form>
<?php if ($cut): ?>
<p class="note" role="status"><?= $say('DASH', 'cut', $max) ?></p>
<?php endif; ?>
<?php if ($updating): ?>
<p class="note est-updating" role="status"><?= $word('PROFIT', 'est_updating') ?></p>
<?php endif; ?>
<?php if ($compare && $d['hasBefore']): ?>
<p class="muted dash-cmp"><?= $say('DASH', 'compare_line', \CW\Ui\Html::day($d['cf']), \CW\Ui\Html::day($d['ct'])) ?></p>
<?php elseif ($compare && $d['first'] !== null): ?>
<p class="muted dash-cmp"><?= $say('DASH', 'no_before', \CW\Ui\Html::day($d['first'])) ?></p>
<?php endif; ?>

<section class="hm-tiles dash-glance" aria-label="<?= $e($D['glance']) ?>">
<?php foreach ($d['glance'] as $g): ?>
  <a class="hm-tile<?php if ($g['from'] === $from && $g['to'] === $to): ?> on<?php endif; ?>" href="<?= $u('/ui/profit/dashboard', ['period' => $g['key'], 'store' => $storeParam]) ?>"<?php if ($g['from'] === $from && $g['to'] === $to): ?> aria-current="true"<?php endif; ?>><span class="hm-fig-t"><?= $e($D[$g['key']]) ?></span><span class="hm-fig-n num"><?= $e($gbp($g['sales'])) ?></span><?php if ($d['withExpenses']): ?><span class="hm-tile-sub"><?php if ($g['real'] !== null): ?><?= $say('DASH', 'glance_real', $gbp($g['real']['real'])) ?><?php elseif (!$d['daysOk']): ?><?= $e($D['glance_checking']) ?><?php else: ?><?= $e($D['glance_no_real']) ?><?php endif; ?></span><?php endif; ?></a>
<?php endforeach; ?>
</section>

<div class="kpis-wrap">
  <ul class="kpis" aria-label="<?= $e($D['tiles']) ?>">
<?php foreach ($tiles as $t): ?>
    <li class="kpi" data-tile="<?= $e($t['key']) ?>">
      <p class="kpi-label"><?= $e($t['label']) ?></p>
      <p class="kpi-value num"><?= $e($t['value']) ?></p>
<?php if ($t['sub'] !== null): ?>
      <p class="kpi-sub"><?= $e($t['sub']) ?></p>
<?php endif; ?>
<?php if ($t['key'] === 'real' && $realNow !== null): ?>
      <p class="kpi-sub"><?php foreach ($realChips as $mk): ?><span class="chip needs" title="<?= $e($mk['tip']) ?>"><?= $e($mk['text']) ?></span> <?php endforeach; ?></p>
<?php endif; ?>
<?php if ($t['cmp'] !== null): ?>
      <p class="kpi-sub"><span class="<?= $e($t['cmp']['up'] ? 'up' : 'down') ?>"><?= $e($t['cmp']['text']) ?></span> <?= $say('DASH', 'was', (string) $t['was']) ?></p>
<?php endif; ?>
      <a class="kpi-link" href="<?= $e($t['href']) ?>"><?= $e($D['open']) ?><span aria-hidden="true">&nbsp;›</span></a>
    </li>
<?php endforeach; ?>
  </ul>
</div>
<?php if ($realNow !== null && $realNow['goods'] !== $c['goods']): ?>
<p class="muted dash-real-line"><?= $say('DASH', 'real_line', $pence($realNow['goods']), $pence($c['goods'])) ?></p>
<?php endif; ?>

<div class="dash-grid">
<section class="card dash-card dash-today" aria-labelledby="dash-today-h">
  <div class="board-head"><h2 id="dash-today-h" class="board-title"><?= $e($D['today_card']) ?></h2></div>
  <p class="dash-big num"><?= $say('DASH', 'today_line', $gbp($tod['today']['sales']), number_format($tod['today']['orders']), $pctOf(\CW\Profit\ProfitMath::marginBp($tod['today']['sales'] - $tod['today']['cost'], $tod['today']['sales']))) ?></p>
  <p class="muted"><?= $say('DASH', 'same_time', $weekday, $tod['cut'], $gbp($tod['last']['sales']), number_format($tod['last']['orders'])) ?></p>
  <figure class="dash-fig"><?= $svg($hourChart) ?><figcaption class="muted"><?= $e($D['hours']) ?></figcaption></figure>
</section>

<section class="card dash-card dash-days" aria-labelledby="dash-days-h">
  <div class="board-head"><h2 id="dash-days-h" class="board-title"><?= $e($D[$d['points']['by'] . '_chart']) ?></h2>
    <p class="dash-switch"><?php foreach (['real', 'profit', 'orders'] as $l): ?><?php if ($l === 'real' && !$d['withExpenses']) { continue; } ?><?php if ($l === $line): ?><span class="btn sm" aria-current="true"><strong><?= $e($D['line_' . $l]) ?></strong></span> <?php else: ?><a class="btn sm" href="<?= $u('/ui/profit/dashboard', ['period' => 'choose', 'from' => $from, 'to' => $to, 'store' => $storeParam, 'line' => $l]) ?>"><?= $e($D['line_' . $l]) ?></a> <?php endif; ?><?php endforeach; ?></p>
  </div>
<?php if ($updating): ?>
  <p class="note est-updating" role="status"><?= $word('PROFIT', 'est_updating') ?></p>
<?php endif; ?>
<?php if ($d['withExpenses'] && !$d['daysOk']): ?>
  <p class="note" role="status"><?= $e($D['days_checking']) ?></p>
<?php endif; ?>
  <figure class="dash-fig"><?= $svg($chart) ?>
    <figcaption class="chart-legend"><span class="legend-item"><span class="legend-key bar" aria-hidden="true"></span><span class="legend-label"><?= $e($line === 'orders' ? $D['line_orders'] : $D['bars_sales']) ?></span></span><?php if ($line !== 'orders' && ($d['daysOk'] || $line === 'profit')): ?><button type="button" class="btn sm legend-item" data-toggle-series="line" aria-pressed="true"><span class="legend-key line" aria-hidden="true"></span><span class="legend-label"><?= $e($D['line_' . $line]) ?></span></button><?php endif; ?><?php if ($prev !== null && $line !== 'orders'): ?><button type="button" class="btn sm legend-item" data-toggle-series="faint" aria-pressed="true"><span class="legend-key faint" aria-hidden="true"></span><span class="legend-label"><?= $e($D['faint_before']) ?></span></button><?php endif; ?></figcaption>
  </figure>
  <details class="fold dash-table">
    <summary><?= $e($D['show_figures']) ?></summary>
    <p class="muted"><?= $e($D['download']) ?>: <a href="<?= $e($download('days', 'csv')) ?>"><?= $e($D['csv']) ?></a> · <a href="<?= $e($download('days', 'xlsx')) ?>"><?= $e($D['xlsx']) ?></a></p>
    <div class="table-wrap">
    <table class="stack rp-table dash-days-table" data-sortable="1">
      <thead><tr><th scope="col"><?= $e($D['day_col']) ?></th><th scope="col" class="num"><?= $e($D['orders']) ?></th><th scope="col" class="num"><?= $e($D['sales']) ?></th><th scope="col" class="num"><?= $e($D['profit_goods_col']) ?></th><th scope="col" class="num"><?= $e($D['margin']) ?></th><?php if ($dayReal): ?><th scope="col" class="num"><?= $e($D['real']) ?></th><?php endif; ?></tr></thead>
      <tbody>
<?php foreach ($d['points']['list'] as $p): ?>
        <tr><td data-label="<?= $e($D['day_col']) ?>"><?= $e($p['from'] === $p['to'] ? \CW\Ui\Html::day($p['from']) : \CW\Ui\Html::day($p['from']) . ' - ' . \CW\Ui\Html::day($p['to'])) ?></td><td class="num" data-label="<?= $e($D['orders']) ?>"><?= $n($p['orders']) ?></td><td class="num" data-label="<?= $e($D['sales']) ?>"><?= $e($pence($p['sales'])) ?></td><td class="num" data-label="<?= $e($D['profit_goods_col']) ?>"><?= $e($pence($p['profit'])) ?></td><td class="num" data-label="<?= $e($D['margin']) ?>"><?= $e($pctOf($p['margin_bp'])) ?></td><?php if ($dayReal): ?><td class="num" data-label="<?= $e($D['real']) ?>"><?= $e($p['real'] === null ? '-' : $pence($p['real'])) ?></td><?php endif; ?></tr>
<?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </details>
</section>

<?php if ($d['withExpenses']): ?>
<section class="card dash-card dash-wf" aria-labelledby="dash-wf-h">
  <div class="board-head"><h2 id="dash-wf-h" class="board-title"><?= $e($D['wf']) ?></h2></div>
<?php if ($updating): ?>
  <p class="note est-updating" role="status"><?= $word('PROFIT', 'est_updating') ?></p>
<?php endif; ?>
<?php if ($wf === null || !$wf['started']): ?>
  <p class="muted"><?= $e($D['wf_none']) ?></p>
<?php elseif (!$wf['ok']): ?>
  <p class="note" role="status"><?= $e($D['wf_checking']) ?></p>
<?php else: ?>
  <figure class="dash-fig"><?= $svg($wfChart) ?></figure>
<?php endif; ?>
</section>
<?php endif; ?>

<section class="card dash-card dash-look" aria-labelledby="dash-look-h">
  <div class="board-head"><h2 id="dash-look-h" class="board-title"><?= $e($D['look']) ?></h2></div>
  <ul class="dash-list">
<?php if ($lookNoCost > 0): ?>
    <li><a href="<?= $e($links['no_cost']) ?>"><?= $say('DASH', 'look_no_cost', number_format($lookNoCost)) ?></a></li>
<?php endif; ?>
<?php if ($gpEst && $links['card_fees'] !== null): ?>
    <li><a href="<?= $e($links['card_fees']) ?>"><?= $e($D['look_gp']) ?></a></li>
<?php endif; ?>
<?php if ($billsText !== '' && $links['bills'] !== null): ?>
    <li><a href="<?= $e($links['bills']) ?>"><?= $say('DASH', 'look_bills', $billsText) ?></a></li>
<?php endif; ?>
<?php if ($loss !== null && (int) $loss['at_loss'] > 0): ?>
    <li><a href="<?= $e($links['loss']) ?>"><?= $say('DASH', 'look_loss', number_format((int) $loss['at_loss']), $c['orders'] > 0 ? number_format(100 * (int) $loss['at_loss'] / $c['orders'], 1) . '%' : '-') ?></a></li>
<?php endif; ?>
<?php if ($byList !== null && $byList['lost_count'] > 0): ?>
    <li><a href="<?= $u('/ui/profit/by', ['by' => 'product', 'sort' => 'margin_low', 'period' => 'choose', 'from' => $from, 'to' => $to, 'store' => $storeParam]) ?>"><?= $say('DASH', 'look_products', number_format($byList['lost_count']), $gbp($byList['lost'])) ?></a></li>
<?php endif; ?>
<?php foreach ($notStarted as $ns): ?>
    <li><?= $e($ns) ?></li>
<?php endforeach; ?>
  </ul>
</section>
</div>

<section class="card dash-card dash-shops" aria-labelledby="dash-shops-h">
  <div class="board-head"><h2 id="dash-shops-h" class="board-title"><?= $e($D['shops']) ?></h2><p class="muted"><?= $e($D['download']) ?>: <a href="<?= $e($download('shops', 'csv')) ?>"><?= $e($D['csv']) ?></a> · <a href="<?= $e($download('shops', 'xlsx')) ?>"><?= $e($D['xlsx']) ?></a></p></div>
<?php if ($updating): ?>
  <p class="note est-updating" role="status"><?= $word('PROFIT', 'est_updating') ?></p>
<?php endif; ?>
  <div class="table-wrap">
  <table class="stack rp-table dash-shops-table" data-sortable="1">
    <thead><tr><th scope="col"><?= $e($D['shop']) ?></th><th scope="col" class="num"><?= $e($D['orders']) ?></th><th scope="col" class="num"><?= $e($D['sales']) ?></th><th scope="col" class="num"><?= $e($D['profit_goods_col']) ?></th><th scope="col" class="num"><?= $e($D['margin']) ?></th><?php if ($d['withExpenses']): ?><th scope="col" class="num"><?= $e($D['real']) ?></th><?php endif; ?></tr></thead>
    <tbody>
<?php foreach ($d['shops'] as $r): ?>
      <tr><th scope="row" data-label="<?= $e($D['shop']) ?>"><a href="<?= $e($shopLinks[$r['id']]) ?>"><?= $e($r['name']) ?></a></th><td class="num" data-label="<?= $e($D['orders']) ?>"><?= $n($r['f']['orders']) ?></td><td class="num" data-label="<?= $e($D['sales']) ?>"><?= $e($pence($r['f']['goods'])) ?></td><td class="num" data-label="<?= $e($D['profit_goods_col']) ?>"><?= $e($pence($r['f']['profit'])) ?></td><td class="num" data-label="<?= $e($D['margin']) ?>"><?= $e($pctOf($r['f']['margin_bp'])) ?></td><?php if ($d['withExpenses']): ?><td class="num" data-label="<?= $e($D['real']) ?>"><?php if ($r['real'] === null || ($r['real']['started'] && $r['real']['real'] === null)): ?>-<?php elseif (!$r['real']['started']): ?><?php if ($r['real']['from'] === null): ?><?= $e($D['no_start']) ?><?php else: ?><?= $say('DASH', 'not_started', \CW\Ui\Html::day((string) $r['real']['from'])) ?><?php endif; ?><?php else: ?><?= $e($pence((int) $r['real']['real'])) ?><?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<section class="card dash-card dash-products" aria-labelledby="dash-products-h">
  <div class="board-head"><h2 id="dash-products-h" class="board-title"><?= $e($D['products']) ?></h2>
    <p class="dash-switch"><?php foreach (['product', 'brand', 'supplier'] as $b): ?><?php if ($b === $by): ?><span class="btn sm" aria-current="true"><strong><?= $e($D['by_' . $b]) ?></strong></span> <?php else: ?><a class="btn sm" href="<?= $u('/ui/profit/dashboard', ['period' => 'choose', 'from' => $from, 'to' => $to, 'store' => $storeParam, 'by' => $b, 'gifts' => $gifts ? null : '1']) ?>"><?= $e($D['by_' . $b]) ?></a> <?php endif; ?><?php endforeach; ?></p>
  </div>
<?php if ($byList === null): ?>
  <p class="muted"><?= $say('DASH', 'products_over', \CW\Profit\OwnerDashboard::PRODUCT_MAX_DAYS) ?> <a href="<?= $e($links['products']) ?>"><?= $e($D['all_products']) ?></a></p>
<?php else: ?>
  <p class="muted"><a href="<?= $u('/ui/profit/dashboard', ['period' => 'choose', 'from' => $from, 'to' => $to, 'store' => $storeParam, 'by' => $by, 'gifts' => $gifts ? '1' : null]) ?>"><?= $e($gifts ? $D['gifts_in'] : $D['gifts_out']) ?></a> · <?= $e($D['download']) ?>: <a href="<?= $e($download('products', 'csv')) ?>"><?= $e($D['csv']) ?></a> · <a href="<?= $e($download('products', 'xlsx')) ?>"><?= $e($D['xlsx']) ?></a> · <a href="<?= $e($links['products']) ?>"><?= $e($D['all_products']) ?></a></p>
  <div class="dash-two">
<?php foreach (['top' => $byList['top'], 'losses' => $gifts ? $byList['losses_no_gifts'] : $byList['losses']] as $list => $items): ?>
  <div class="table-wrap">
  <table class="stack rp-table dash-<?= $e($list) ?>" data-sortable="1">
    <caption><?= $e($D[$list]) ?></caption>
    <thead><tr><th scope="col"><?= $e($D['by_' . $by]) ?></th><th scope="col" class="num"><?= $e($D['units_col']) ?></th><th scope="col" class="num"><?= $e($D['sales']) ?></th><th scope="col" class="num"><?= $e($list === 'top' ? $D['profit_col'] : $D['loss_col']) ?></th><th scope="col" class="num"><?= $e($D['margin']) ?></th></tr></thead>
    <tbody>
<?php if ($items === []): ?>
      <tr><td colspan="5"><?= $e($D['no_rows']) ?></td></tr>
<?php endif; ?>
<?php foreach ($items as $r): ?>
      <tr><th scope="row" data-label="<?= $e($D['by_' . $by]) ?>"><?= $e($r['label'] !== '' ? $r['label'] : '-') ?></th><td class="num" data-label="<?= $e($D['units_col']) ?>"><?= $n($r['f']['units']) ?></td><td class="num" data-label="<?= $e($D['sales']) ?>"><?= $e($pence($r['f']['goods'])) ?></td><td class="num" data-label="<?= $e($list === 'top' ? $D['profit_col'] : $D['loss_col']) ?>"><?= $e($pence($r['f']['profit'])) ?></td><td class="num" data-label="<?= $e($D['margin']) ?>"><?= $e($pctOf($r['f']['margin_bp'])) ?></td></tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endforeach; ?>
  </div>
<?php endif; ?>
</section>

<div class="dash-grid three">
<?php if ($d['withExpenses'] && $wf !== null && $wf['started']): ?>
<section class="card dash-card dash-delivery" aria-labelledby="dash-del-h">
  <div class="board-head"><h2 id="dash-del-h" class="board-title"><?= $e($D['delivery']) ?></h2></div>
<?php if ($updating): ?>
  <p class="note est-updating" role="status"><?= $word('PROFIT', 'est_updating') ?></p>
<?php endif; ?>
  <dl class="dash-dl">
    <div><dt><?= $e($D['charged']) ?></dt><dd class="num"><?= $e($gbp($sumRows($d['rows'], 'delivery'))) ?></dd></div>
    <div><dt><?= $e($D['bills']) ?></dt><dd class="num"><?= $e($gbp($sumRows($d['rows'], 'delivery_cost'))) ?></dd></div>
<?php if ($wf['est_on']): ?>
    <div><dt><?= $e($D['not_billed']) ?></dt><dd class="num"><a href="<?= $e($links['est']) ?>"><?= $e($gbp($sumRows($d['rows'], 'delivery_est'))) ?></a></dd></div>
<?php endif; ?>
    <div><dt><?= $e($D['result']) ?></dt><dd class="num"><strong><?= $e($gbp($sumRows($d['rows'], 'delivery') - $sumRows($d['rows'], 'delivery_cost') - $sumRows($d['rows'], 'delivery_est'))) ?></strong></dd></div>
  </dl>
<?php if ($d['rowOrders'] > 0): ?>
  <p class="muted"><?= $say('DASH', 'per_order_line', $pence(intdiv($sumRows($d['rows'], 'delivery'), max(1, $d['rowOrders']))), $pence(intdiv($sumRows($d['rows'], 'delivery_cost') + $sumRows($d['rows'], 'delivery_est'), max(1, $d['rowOrders'])))) ?></p>
<?php endif; ?>
<?php if ($billsText !== ''): ?>
  <p class="muted"><?= $say('DASH', 'bills_to', $billsText) ?></p>
<?php endif; ?>
  <p class="muted"><a href="<?= $e($links['by_shop']) ?>"><?= $e(\CW\Ui\Words::MENU['profit_breakdown']) ?></a><?php if ($links['bills'] !== null): ?> · <a href="<?= $e($links['bills']) ?>"><?= $e(\CW\Ui\Words::MENU['profit_delivery']) ?></a> <?= $e($D['all_shops_link']) ?><?php endif; ?></p>
</section>

<section class="card dash-card dash-fees" aria-labelledby="dash-fees-h">
  <div class="board-head"><h2 id="dash-fees-h" class="board-title"><?= $e($D['fees']) ?></h2></div>
  <dl class="dash-dl">
    <div><dt><?= $e($D['paypal']) ?></dt><dd class="num"><?= $e($gbp($sumRows($d['rows'], 'fees'))) ?></dd></div>
<?php $payShops = array_filter($d['rows'], static fn (array $r): bool => ($r['pay'] ?? false) && ($r['started'] ?? false)); $feeUnknown = array_sum(array_map(static fn (array $r): int => (int) ($r['fee_unknown'] ?? 0), $payShops)); ?>
    <div><dt><?= $e($payShops === [] ? $D['card'] : $D['card_pay']) ?><?php if ($gpEst): ?> <span class="chip needs"><?= $e($D['estimated']) ?></span><?php endif; ?><?php if ($feeUnknown > 0): ?> <span class="chip needs"><?= $e(\CW\Ui\Words::say('PROFIT', 'real_fee_unknown', (string) $feeUnknown)) ?></span><?php endif; ?></dt><dd class="num"><?= $e($gbp($sumRows($d['rows'], 'gp'))) ?></dd></div>
  </dl>
<?php if ($realNow !== null && $realNow['goods'] > 0): ?>
  <p class="muted"><?= $say('DASH', 'fees_pct', number_format(100 * ($sumRows($d['rows'], 'fees') + $sumRows($d['rows'], 'gp')) / $realNow['goods'], 1) . '%') ?></p>
<?php endif; ?>
<?php if ($waysChart !== null): ?>
  <figure class="dash-fig"><?= $svg($waysChart) ?><figcaption class="muted"><?= $e($D['ways']) ?></figcaption></figure>
  <ul class="dash-list ways"><?php foreach ($ways as $i => $w): ?><li><span class="way-key way-<?= $e((string) min($i, 5)) ?>" aria-hidden="true"></span><?= $e($w['label']) ?>: <?= $n($w['value']) ?></li><?php endforeach; ?></ul>
<?php elseif ($d['orders'] === null): ?>
  <p class="muted"><?= $e($ordersOver) ?></p>
<?php endif; ?>
<?php if ($links['card_fees'] !== null): ?>
  <p class="muted"><a href="<?= $e($links['card_fees']) ?>"><?= $e(\CW\Ui\Words::MENU['profit_card_fees']) ?></a> <?= $e($D['all_shops_link']) ?></p>
<?php endif; ?>
</section>
<?php endif; ?>

<section class="card dash-card dash-refunds" aria-labelledby="dash-ref-h">
  <div class="board-head"><h2 id="dash-ref-h" class="board-title"><?= $e($D['refunds']) ?></h2></div>
<?php if ($loss === null): ?>
  <p class="muted"><?= $e($ordersOver) ?></p>
<?php else: ?>
  <p class="muted"><?= $say('DASH', 'paid_count', number_format((int) $loss['paid']), number_format((int) $loss['nothing_left'])) ?></p>
  <dl class="dash-dl">
    <div><dt><?= $e($D['refunded']) ?></dt><dd class="num"><?= $n((int) $loss['refunded']) ?></dd></div>
    <div><dt><?= $e($D['refund_goods']) ?></dt><dd class="num"><?= $e($pence((int) $loss['goods_refund_inc'])) ?></dd></div>
    <div><dt><?= $e($D['refund_delivery']) ?></dt><dd class="num"><?= $e($pence((int) $loss['delivery_refund_inc'])) ?></dd></div>
    <div><dt><?= $e($D['discounts']) ?></dt><dd class="num"><?= $e($pence((int) $loss['discount_inc'])) ?></dd></div>
    <div><dt><?= $e($D['resends']) ?></dt><dd class="num"><?= $n((int) $loss['resends']) ?></dd></div>
    <div><dt><?= $e($D['resend_cost']) ?></dt><dd class="num"><?= $e($pence((int) $loss['resend_cost'])) ?></dd></div>
  </dl>
  <p class="muted"><?= $e($D['paid_day']) ?> <a href="<?= $e($links['orders']) ?>"><?= $e(\CW\Ui\Words::MENU['profit_orders']) ?></a></p>
<?php endif; ?>
</section>
</div>

<div class="dash-grid">
<section class="card dash-card dash-partial" aria-labelledby="dash-part-h">
  <div class="board-head"><h2 id="dash-part-h" class="board-title"><?= $e($D['partial']) ?></h2></div>
<?php if ($d['partial'] === null): ?>
  <p class="muted"><?= $e($ordersOver) ?></p>
<?php else: ?>
  <div class="table-wrap">
  <table class="stack rp-table dash-partial-table" data-sortable="1">
<?php
// OV18 (the owner, 8 Dec 2026: "i need those in seperate coloum"): the orders sent in part in two columns, rest refunded and rest to follow
// (OwnerDayFacts::partRefunded(); the two add up to the orders sent in part); over SPLIT_MAX_DAYS days the one column of all of them, as before
$ps = $d['partial']['split'] ?? null;
$partCols = $ps === null ? ['part_orders' => static fn (array $p, string $k): int => $p['part']]
    : ['part_refunded' => static fn (array $p, string $k): int => $ps['days'][$k]['refunded'] ?? 0, 'part_to_follow' => static fn (array $p, string $k): int => $ps['days'][$k]['to_follow'] ?? 0];
?>
    <thead><tr><th scope="col"><?= $e($D['day_col']) ?></th><?php foreach ($partCols as $w => $_): ?><th scope="col" class="num"><?= $e($D[$w]) ?></th><?php endforeach; ?><th scope="col" class="num"><?= $e($D['multi_orders']) ?></th><th scope="col" class="num"><?= $e($D['follow_parcels']) ?></th><th scope="col" class="num"><?= $e($D['resent_orders']) ?></th></tr></thead>
    <tbody>
<?php foreach ($d['partial']['days'] as $dayKey => $p): ?>
      <tr><td data-label="<?= $e($D['day_col']) ?>"><?= $e(\CW\Ui\Html::day($dayKey)) ?></td><?php foreach ($partCols as $w => $v): ?><td class="num" data-label="<?= $e($D[$w]) ?>"><?= $n($v($p, (string) $dayKey)) ?></td><?php endforeach; ?><td class="num" data-label="<?= $e($D['multi_orders']) ?>"><?= $n($p['multi']) ?></td><td class="num" data-label="<?= $e($D['follow_parcels']) ?>"><?= $n($p['follow']) ?></td><td class="num" data-label="<?= $e($D['resent_orders']) ?>"><?= $n($p['resent']) ?></td></tr>
<?php endforeach; ?>
    </tbody>
    <tfoot><tr><th scope="row"><?= $e($D['total']) ?></th><?php foreach ($ps === null ? ['part_orders' => $d['partial']['total']['part']] : ['part_refunded' => $ps['total']['refunded'], 'part_to_follow' => $ps['total']['to_follow']] as $w => $v): ?><td class="num" data-label="<?= $e($D[$w]) ?>"><?= $n($v) ?></td><?php endforeach; ?><td class="num" data-label="<?= $e($D['multi_orders']) ?>"><?= $n($d['partial']['total']['multi']) ?></td><td class="num" data-label="<?= $e($D['follow_parcels']) ?>"><?= $n($d['partial']['total']['follow']) ?></td><td class="num" data-label="<?= $e($D['resent_orders']) ?>"><?= $n($d['partial']['total']['resent']) ?></td></tr></tfoot>
  </table>
  </div>
<?php if ($ps === null): ?>
  <p class="note"><?= $say('DASH', 'part_split_over', \CW\Profit\OwnerDayFacts::SPLIT_MAX_DAYS) ?></p>
<?php else: ?>
  <p class="muted"><?= $e($D['part_split_note']) ?></p>
<?php endif; ?>
  <p class="muted"><?= $e($D['partial_note']) ?></p>
<?php endif; ?>
</section>

<section class="card dash-card dash-discounts" aria-labelledby="dash-disc-h">
  <div class="board-head"><h2 id="dash-disc-h" class="board-title"><?= $e($D['discount_card']) ?></h2></div>
<?php if ($d['orders'] === null): ?>
  <p class="muted"><?= $e($ordersOver) ?></p>
<?php else: ?>
<?php
// CW-1204 (0090, docs/decisions.md PC7): each day's discounts split into points and coupons as the orders' shops sent them (connector 0.4.21);
// "Not split": the rest of the day's discounts (orders whose shop has not sent the list yet, a staff discount on an office order, pennies)
// (over SaleDiscounts::MAX_DAYS days the split is not read: its cells say "-" and a note says to choose fewer days)
$split = $d['orders']['split'];
$sd = static fn (string $dk): array => $split['days'][$dk] ?? ['points_inc' => 0, 'points_orders' => 0, 'coupons_inc' => 0, 'coupon_orders' => 0];
$pc = static fn (?int $p): string => $split === null || $p === null ? '-' : \CW\Expenses\ExpenseMoney::gbp($p);
$nc = static fn (?int $v): string => $split === null || $v === null ? '-' : number_format($v);
$discTot = ['orders' => 0, 'inc' => 0, 'points_inc' => 0, 'points_orders' => 0, 'coupons_inc' => 0, 'coupon_orders' => 0];
foreach ($d['orders']['discounts'] as $dayKey => $x) {
    $discTot['orders'] += $x['orders'];
    $discTot['inc'] += $x['inc'];
    foreach (['points_inc', 'points_orders', 'coupons_inc', 'coupon_orders'] as $k) {
        $discTot[$k] += $sd((string) $dayKey)[$k];
    }
}
?>
  <div class="table-wrap">
  <table class="stack rp-table dash-discount-table" data-sortable="1">
    <thead><tr><th scope="col"><?= $e($D['day_col']) ?></th><th scope="col" class="num"><?= $e($D['discount_orders']) ?></th><th scope="col" class="num"><?= $e($D['discount_total']) ?></th><th scope="col" class="num"><?= $e($D['disc_points']) ?></th><th scope="col" class="num"><?= $e($D['disc_points_orders']) ?></th><th scope="col" class="num"><?= $e($D['disc_coupons']) ?></th><th scope="col" class="num"><?= $e($D['disc_coupon_orders']) ?></th><th scope="col" class="num"><?= $e($D['disc_other']) ?></th></tr></thead>
    <tbody>
<?php foreach ($d['orders']['discounts'] as $dayKey => $x): ?>
<?php $sx = $sd((string) $dayKey); ?>
      <tr><td data-label="<?= $e($D['day_col']) ?>"><?= $e(\CW\Ui\Html::day($dayKey)) ?></td><td class="num" data-label="<?= $e($D['discount_orders']) ?>"><?= $n($x['orders']) ?></td><td class="num" data-label="<?= $e($D['discount_total']) ?>"><?= $e($pence($x['inc'])) ?></td><td class="num" data-label="<?= $e($D['disc_points']) ?>"><?= $e($pc($sx['points_inc'])) ?></td><td class="num" data-label="<?= $e($D['disc_points_orders']) ?>"><?= $e($nc($sx['points_orders'])) ?></td><td class="num" data-label="<?= $e($D['disc_coupons']) ?>"><?= $e($pc($sx['coupons_inc'])) ?></td><td class="num" data-label="<?= $e($D['disc_coupon_orders']) ?>"><?= $e($nc($sx['coupon_orders'])) ?></td><td class="num" data-label="<?= $e($D['disc_other']) ?>"><?= $e($pc($x['inc'] - $sx['points_inc'] - $sx['coupons_inc'])) ?></td></tr>
<?php endforeach; ?>
    </tbody>
    <tfoot><tr><th scope="row"><?= $e($D['total']) ?></th><td class="num" data-label="<?= $e($D['discount_orders']) ?>"><?= $n($discTot['orders']) ?></td><td class="num" data-label="<?= $e($D['discount_total']) ?>"><?= $e($pence($discTot['inc'])) ?></td><td class="num" data-label="<?= $e($D['disc_points']) ?>"><?= $e($pc($discTot['points_inc'])) ?></td><td class="num" data-label="<?= $e($D['disc_points_orders']) ?>"><?= $e($nc($discTot['points_orders'])) ?></td><td class="num" data-label="<?= $e($D['disc_coupons']) ?>"><?= $e($pc($discTot['coupons_inc'])) ?></td><td class="num" data-label="<?= $e($D['disc_coupon_orders']) ?>"><?= $e($nc($discTot['coupon_orders'])) ?></td><td class="num" data-label="<?= $e($D['disc_other']) ?>"><?= $e($pc($discTot['inc'] - $discTot['points_inc'] - $discTot['coupons_inc'])) ?></td></tr></tfoot>
  </table>
  </div>
  <p class="muted"><?= $e($D['discount_split']) ?></p>
<?php if ($split === null): ?>
  <p class="note"><?= $say('DASH', 'disc_max_days', \CW\Profit\SaleDiscounts::MAX_DAYS) ?></p>
<?php else: ?>
<?php if ($split['differs'] > 0): ?>
  <p class="muted"><?= $say('DASH', 'disc_differs', (int) $split['differs']) ?></p>
<?php endif; ?>
  <h3><?= $e($D['codes_title']) ?></h3>
<?php if ($split['codes'] === []): ?>
  <p class="muted"><?= $e($D['code_none']) ?></p>
<?php else: ?>
  <div class="table-wrap">
  <table class="stack rp-table dash-codes-table" data-sortable="1">
    <thead><tr><th scope="col"><?= $e($D['code_col']) ?></th><th scope="col" class="num"><?= $e($D['code_orders']) ?></th><th scope="col" class="num"><?= $e($D['code_total']) ?></th></tr></thead>
    <tbody>
<?php foreach ($split['codes'] as $cx): ?>
      <tr><td data-label="<?= $e($D['code_col']) ?>"><?= $e($cx['code'] ?? $D['code_nocode']) ?></td><td class="num" data-label="<?= $e($D['code_orders']) ?>"><?= $n($cx['orders']) ?></td><td class="num" data-label="<?= $e($D['code_total']) ?>"><?= $e($pence($cx['inc'])) ?></td></tr>
<?php endforeach; ?>
    </tbody>
    <tfoot>
<?php if ($split['rest']['codes'] > 0): ?>
      <tr><th scope="row"><?= $say('DASH', 'code_rest', (int) $split['rest']['codes']) ?></th><td class="num" data-label="<?= $e($D['code_orders']) ?>"><?= $n($split['rest']['orders']) ?></td><td class="num" data-label="<?= $e($D['code_total']) ?>"><?= $e($pence($split['rest']['inc'])) ?></td></tr>
<?php endif; ?>
      <tr><th scope="row"><?= $e($D['total']) ?></th><td class="num" data-label="<?= $e($D['code_orders']) ?>"><?= $n($split['coupons']['orders']) ?></td><td class="num" data-label="<?= $e($D['code_total']) ?>"><?= $e($pence($split['coupons']['inc'])) ?></td></tr>
    </tfoot>
  </table>
  </div>
  <p class="muted"><?= $e($D['codes_note']) ?></p>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
</section>
</div>
