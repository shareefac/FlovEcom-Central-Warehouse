<?php
// Profit › Replacements (CW-1147 part 1; docs/decisions.md RPL3-RPL7): the replacements of the days chosen (this month unless asked) and a shop or
// all: the total, by the courier of the original order, by reason, free or paid, each with its replacements, units, goods cost (ours), postage
// (billed, else estimated and marked), what the customer paid without VAT and the net cost to us; then the list, newest first, each order a link
// to its page, and the list as files. Read only. A phone gets cards (.stack).
$P = \CW\Ui\Words::PROFIT;
$t = $r['total'];
$groups = [
    ['by_courier', 'repl-by-courier', 'repl_by_courier', 'repl_col_courier', 'courier'],
    ['by_reason', 'repl-by-reason', 'repl_by_reason', 'repl_col_reason', 'reason'],
    ['by_kind', 'repl-by-kind', 'repl_by_kind', 'repl_col_kind', 'kind'],
];
$kindNotSent = array_filter($r['rows'], static fn (array $w): bool => !$w['kind_sent']) !== [];
?>
<?= $head(\CW\Ui\Words::MENU['profit_replacements'], intro: 'profit_replacements') ?>
<?= $partial('profit_options', ['period' => $period, 'periods' => $periods, 'from' => $from, 'to' => $to, 'stores' => $stores, 'storeId' => $storeId, 'warn' => $warn]) ?>
<p class="muted rp-files"><?= $word('DASH', 'download') ?>: <a href="<?= $u('/ui/profit/replacements.csv', $fileQuery) ?>"><?= $word('DASH', 'csv') ?></a> · <a href="<?= $u('/ui/profit/replacements.xlsx', $fileQuery) ?>"><?= $word('DASH', 'xlsx') ?></a></p>
<p class="muted real-days"><?= $say('PROFIT', 'repl_days', \CW\Ui\Html::day($from), \CW\Ui\Html::day($to)) ?></p>
<?php if ($r['rows'] === []): ?>
<?= $empty($P['repl_none'], $P['repl_none_text']) ?>
<?php else: ?>
<?php if ($r['no_reason'] > 0): ?>
<p class="note" role="status"><?= $say('PROFIT', 'repl_no_reason', $r['no_reason'], $t['n']) ?></p>
<?php endif; ?>
<?php if ($kindNotSent): ?>
<p class="muted"><?= $word('PROFIT', 'repl_kind_note') ?> <?= $word('PROFIT', 'repl_paid_note') ?></p>
<?php endif; ?>
<?php if ($t['est'] > 0): ?>
<p class="muted"><?= $word('PROFIT', 'repl_est_note') ?></p>
<?php endif; ?>
<?php if ($t['waiting'] > 0): ?>
<p class="note" role="status"><?= $say('PROFIT', 'repl_waiting_note', $t['waiting']) ?></p>
<?php endif; ?>
<?php if ($t['incomplete']): ?>
<p class="note" role="status"><?= $word('PROFIT', 'repl_incomplete_note') ?></p>
<?php endif; ?>
<h2><?= $word('PROFIT', 'repl_total') ?></h2>
<div class="table-wrap">
<table class="stack rp-table repl-total">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'repl_total') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_n') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_units') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_cost') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_postage') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_paid') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_net') ?></th>
    </tr>
  </thead>
  <tbody>
    <tr class="rp-total">
      <th scope="row"><?= $word('PROFIT', 'repl_all') ?></th>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_n') ?>"><?= $n($t['n']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_units') ?>"><?= $n($t['units']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_cost') ?>"><?= $money($t['cost'] / 100) ?><?php if ($t['incomplete']): ?> <span class="muted"><?= $word('PROFIT', 'repl_incomplete') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_postage') ?>"><?= $money($t['postage'] / 100) ?><?php if ($t['est'] > 0): ?> <span class="muted"><?= $say('PROFIT', 'repl_est_part', \CW\Ui\Html::money($t['est'] / 100)) ?></span><?php endif; ?><?php if ($t['waiting'] > 0): ?> <span class="muted"><?= $word('PROFIT', 'repl_not_billed') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_paid') ?>"><?= $money($t['paid'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_net') ?>"><?= $money($t['net'] / 100) ?></td>
    </tr>
  </tbody>
</table>
</div>
<?php foreach ($groups as [$key, $class, $title, $col, $what]): ?>
<h2><?= $word('PROFIT', $title) ?></h2>
<div class="table-wrap">
<table class="stack rp-table <?= $e($class) ?>">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', $col) ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_n') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_units') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_cost') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_postage') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_paid') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_net') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($r[$key] as $code => $f): ?>
    <tr>
      <th scope="row"><?= $e(\CW\Ui\Controller\ProfitController::replacementWords($what, (string) $code)) ?></th>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_n') ?>"><?= $n($f['n']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_units') ?>"><?= $n($f['units']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_cost') ?>"><?= $money($f['cost'] / 100) ?><?php if ($f['incomplete']): ?> <span class="muted"><?= $word('PROFIT', 'repl_incomplete') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_postage') ?>"><?= $money($f['postage'] / 100) ?><?php if ($f['est'] > 0): ?> <span class="muted"><?= $say('PROFIT', 'repl_est_part', \CW\Ui\Html::money($f['est'] / 100)) ?></span><?php endif; ?><?php if ($f['waiting'] > 0): ?> <span class="muted"><?= $word('PROFIT', 'repl_not_billed') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_paid') ?>"><?= $money($f['paid'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_net') ?>"><?= $money($f['net'] / 100) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endforeach; ?>
<h2><?= $word('PROFIT', 'repl_list') ?></h2>
<?php if ($more !== null): ?>
<p class="muted"><?= $e($more) ?></p>
<?php endif; ?>
<div class="table-wrap">
<table class="stack rp-table repl-list">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'repl_col_day') ?></th>
      <th scope="col"><?= $word('PROFIT', 'repl_col_shop') ?></th>
      <th scope="col"><?= $word('PROFIT', 'repl_col_orig') ?></th>
      <th scope="col"><?= $word('PROFIT', 'repl_col_repl') ?></th>
      <th scope="col"><?= $word('PROFIT', 'repl_col_reason') ?></th>
      <th scope="col"><?= $word('PROFIT', 'repl_col_kind_one') ?></th>
      <th scope="col"><?= $word('PROFIT', 'repl_col_orig_courier') ?></th>
      <th scope="col"><?= $word('PROFIT', 'repl_col_own_courier') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_units') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_cost') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_postage') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_paid') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'repl_col_net') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $w): ?>
    <tr>
      <th scope="row"><?= $day($w['day']) ?></th>
      <td data-label="<?= $word('PROFIT', 'repl_col_shop') ?>"><?= $e($w['store']) ?></td>
      <td data-label="<?= $word('PROFIT', 'repl_col_orig') ?>"><?php if ($w['orig_href'] !== null): ?><a href="<?= $e($w['orig_href']) ?>"><?= $e($w['orig_no'] !== null && $w['orig_no'] !== '' ? $w['orig_no'] : $w['orig_ref']) ?></a><?php elseif ($w['orig_ref'] !== null): ?><?= $e($w['orig_ref']) ?> <span class="muted"><?= $word('PROFIT', 'repl_not_in_cw') ?></span><?php else: ?><span class="muted"><?= $word('PROFIT', 'repl_not_sent') ?></span><?php endif; ?></td>
      <td data-label="<?= $word('PROFIT', 'repl_col_repl') ?>"><a href="<?= $e($w['href']) ?>"><?= $e($w['no'] !== '' ? $w['no'] : $w['ref']) ?></a></td>
      <td data-label="<?= $word('PROFIT', 'repl_col_reason') ?>"><?= $e(\CW\Ui\Controller\ProfitController::replacementWords('reason', $w['reason'] ?? 'none')) ?></td>
      <td data-label="<?= $word('PROFIT', 'repl_col_kind_one') ?>"><?= $e(\CW\Ui\Controller\ProfitController::replacementWords('kind', $w['kind'])) ?><?php if (!$w['kind_sent']): ?> <span class="muted"><?= $word('PROFIT', 'repl_worked_out') ?></span><?php endif; ?></td>
      <td data-label="<?= $word('PROFIT', 'repl_col_orig_courier') ?>"><?= $e(\CW\Ui\Controller\ProfitController::replacementWords('courier', $w['orig_courier'])) ?></td>
      <td data-label="<?= $word('PROFIT', 'repl_col_own_courier') ?>"><?= $e(\CW\Ui\Controller\ProfitController::replacementWords('courier', $w['own_courier'])) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_units') ?>"><?= $n($w['units']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_cost') ?>"><?= $money($w['cost'] / 100) ?><?php if ($w['incomplete']): ?> <span class="muted"><?= $word('PROFIT', 'repl_incomplete') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_postage') ?>"><?= $money($w['postage'] / 100) ?><?php if ($w['est'] > 0): ?> <span class="muted"><?= $word('PROFIT', 'repl_estimated') ?></span><?php endif; ?><?php if ($w['waiting']): ?> <span class="muted"><?= $word('PROFIT', 'repl_not_billed') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_paid') ?>"><?= $money($w['paid'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'repl_col_net') ?>"><?= $money($w['net'] / 100) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
