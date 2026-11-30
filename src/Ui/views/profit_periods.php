<?php
// Profit › Profit by day (docs/decisions.md PR25): the days chosen, day by day, week by week (from Monday) or month by month, newest
// first, each with its margin, and their total. On a phone each row is a card.
// CW-1197 (DE10): the delivery not billed yet (estimated) column, only while the estimate is on
$estOn = ($total['est_on'] ?? false) === true;
$groupWords = ['day' => \CW\Ui\Words::PROFIT['group_day'], 'week' => \CW\Ui\Words::PROFIT['group_week'], 'month' => \CW\Ui\Words::PROFIT['group_month']];
?>
<?= $head(\CW\Ui\Words::MENU['profit_periods'], intro: 'profit_periods', aside: $explain('profit', \CW\Ui\Words::PROFIT['profit'])) ?>
<?= $partial('profit_options', ['period' => $period, 'periods' => $periods, 'from' => $from, 'to' => $to, 'stores' => $stores, 'storeId' => $storeId, 'warn' => $warn,
    'extra' => ['by' => [\CW\Ui\Words::PROFIT['by'], $groupWords, $by]]]) ?>
<?php if (($fileQuery ?? null) !== null): ?>
<p class="muted rp-files"><?= $word('DASH', 'download') ?>: <a href="<?= $u('/ui/profit/periods.csv', $fileQuery) ?>"><?= $word('DASH', 'csv') ?></a> · <a href="<?= $u('/ui/profit/periods.xlsx', $fileQuery) ?>"><?= $word('DASH', 'xlsx') ?></a></p>
<?php endif; ?>
<?php if ($total['pending'] > 0): ?>
<p class="note" role="status"><?= $word('PROFIT', 'pending_note') ?></p>
<?php endif; ?>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::PROFIT['nothing'], \CW\Ui\Words::PROFIT['nothing_text']) ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack rp-table profit-periods">
  <thead>
    <tr>
      <th scope="col"><?= $e($groupWords[$by]) ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'orders') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'units') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'goods') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'cost') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'profit') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'margin') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'delivery') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'no_cost_short') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'delivery_cost') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'delivery_other') ?></th>
<?php if ($estOn): ?>
      <th scope="col" class="num"><?= $word('PROFIT', 'est_column') ?></th>
<?php endif; ?>
      <th scope="col" class="num"><?= $word('PROFIT', 'delivery_result') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr>
      <th scope="row"><?php if ($by === 'month'): ?><?= $e((new \DateTimeImmutable($r['from']))->format('F Y')) ?><?php else: ?><?= $day($r['from']) ?><?php endif; ?></th>
      <td class="num" data-label="<?= $word('PROFIT', 'orders') ?>"><?= $n($r['f']['orders']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'units') ?>"><?= $n($r['f']['units']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'goods') ?>"><?= $money($r['f']['goods'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'cost') ?>"><?= $money($r['f']['cost'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'profit') ?>"><?= $money($r['f']['profit'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'margin') ?>"><?= $e(\CW\Profit\ProfitViews::pct($r['f']['margin_bp'])) ?><?php if ($r['f']['incomplete']): ?> <span class="muted" title="<?= $word('PROFIT', 'incomplete_note') ?>"><?= $word('PROFIT', 'incomplete') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery') ?>"><?= $money($r['f']['delivery'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'no_cost_short') ?>"><?= $n($r['f']['no_cost']) ?><?php if ($r['f']['pending'] > 0): ?> <span class="muted"><?= $say('PROFIT', 'waiting_count', (string) $r['f']['pending']) ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery_cost') ?>"><?= $money($r['f']['delivery_cost'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery_other') ?>"><?= $money($r['f']['delivery_other'] / 100) ?></td>
<?php if ($estOn): ?>
      <td class="num" data-label="<?= $word('PROFIT', 'est_column') ?>"><?= $money($r['f']['delivery_est'] / 100) ?></td>
<?php endif; ?>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery_result') ?>"><?= $money($r['f']['delivery_result'] / 100) ?></td>
    </tr>
<?php endforeach; ?>
    <tr class="rp-total">
      <th scope="row"><?= $word('PROFIT', 'total') ?></th>
      <td class="num" data-label="<?= $word('PROFIT', 'orders') ?>"><?= $n($total['orders']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'units') ?>"><?= $n($total['units']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'goods') ?>"><?= $money($total['goods'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'cost') ?>"><?= $money($total['cost'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'profit') ?>"><?= $money($total['profit'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'margin') ?>"><?= $e(\CW\Profit\ProfitViews::pct($total['margin_bp'])) ?><?php if ($total['incomplete']): ?> <span class="muted" title="<?= $word('PROFIT', 'incomplete_note') ?>"><?= $word('PROFIT', 'incomplete') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery') ?>"><?= $money($total['delivery'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'no_cost_short') ?>"><?= $n($total['no_cost']) ?><?php if ($total['pending'] > 0): ?> <span class="muted"><?= $say('PROFIT', 'waiting_count', (string) $total['pending']) ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery_cost') ?>"><?= $money($total['delivery_cost'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery_other') ?>"><?= $money($total['delivery_other'] / 100) ?></td>
<?php if ($estOn): ?>
      <td class="num" data-label="<?= $word('PROFIT', 'est_column') ?>"><?= $money($total['delivery_est'] / 100) ?></td>
<?php endif; ?>
      <td class="num" data-label="<?= $word('PROFIT', 'delivery_result') ?>"><?= $money($total['delivery_result'] / 100) ?></td>
    </tr>
  </tbody>
</table>
</div>
<?php endif; ?>
