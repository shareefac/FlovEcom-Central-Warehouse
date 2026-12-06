<?php
// Profit › Real profit (CW-1150; docs/decisions.md EX15; the approved drawing ProfitMonth of 24 Nov 2026): the days chosen (this month unless
// asked) and a column per shop: sales less refunds, what the goods cost, delivery charged, the carriers' bills, payment fees (PayPal's for
// a shop switched on, 0080 PPF17; in grey while no shop is), the expenses added, the regular costs, and the real profit. A line opens what is in it. On a phone each row is a card. Each
// shop counts from its own first day (EX39): a shop not started on these days shows "not started (from <day>)" in its column, never a figure;
// one that starts inside them is counted from its day, and the page says so.
$P = \CW\Ui\Words::PROFIT;
$gbp = static fn (int $p): string => \CW\Expenses\ExpenseMoney::gbp($p);
$lines = [
    ['real_sales', 'goods', 'goods'],
    ['real_cost', 'cost', 'goods'],
    ['real_delivery_charged', 'delivery', 'delivery'],
    ['real_delivery', 'delivery_cost', 'delivery'],
    ['real_fees', 'fees', null], // PayPal's (0080, PPF17) for a shop switched on; 0 for the others (the note says which)
    ['real_fees_other', 'fees_other', null], // of which on no CW order (fix round 1, the lead's decision 8): a part of the line above, not taken off again
    ['real_gp', 'gp', 'gp'], // Global Payments' card fees (CW-1174, GPF11): estimated until the month's invoice is in, then the invoice's real charge
    ['real_expenses', 'expenses', 'expenses'],
    ['real_regular', 'regular', 'regular'],
    ['real_profit', 'real', null],
];
// CW-1197 (docs/decisions.md DE10): the delivery not billed yet (estimated), its own line under the carriers' bills, only while the estimate is on
// (off and preview: the page as before)
if (array_filter($shops, static fn (array $s): bool => $s['started'] && ($s['est_on'] ?? false)) !== []) {
    array_splice($lines, 4, 0, [['real_delivery_est', 'delivery_est', 'est']]);
}
if (!$canExpenses) {
    // Without expenses.view (profit.view given on the Roles page to a job that does not see the expenses: the Codex check r1, H10) the lines
    // of the expenses, the regular costs and the real profit are not drawn.
    $lines = array_values(array_filter($lines, static fn (array $l): bool => !in_array($l[0], ['real_expenses', 'real_regular', 'real_profit'], true)));
}
$incomplete = array_filter($shops, static fn (array $s): bool => $s['incomplete']) !== [];
$notStarted = static fn (?string $first): string => $first === null ? \CW\Ui\Words::PROFIT['real_not_set'] : \CW\Ui\Words::say('PROFIT', 'real_not_started', \CW\Ui\Html::day($first));
$later = array_values(array_filter($shops, static fn (array $s): bool => $s['counted_from'] !== null));
// The shops whose PayPal fees are read (0080, PPF17: their first fee day set and reached in these days): their fees line is a figure; the others
// keep the "not built yet" note.
$feesOn = array_values(array_filter($shops, static fn (array $s): bool => $s['started'] && ($s['fees_from'] ?? null) !== null));
// The shops whose Global Payments account is switched on (CW-1174, GPF11): their card fees line is a figure; "estimated" while any part is.
$gpOn = array_values(array_filter($shops, static fn (array $s): bool => $s['started'] && ($s['gp_on'] ?? false)));
?>
<?= $head(\CW\Ui\Words::MENU['profit_real'], intro: 'profit_real', aside: $explain('expenses', \CW\Ui\Words::MENU['profit_real'], [$vatPct])) ?>
<?= $partial('profit_options', ['period' => $period, 'periods' => $periods, 'from' => $from, 'to' => $to, 'stores' => $stores, 'storeId' => $storeId, 'warn' => $warn]) ?>
<p class="muted real-days"><?= $say('PROFIT', 'real_days', \CW\Ui\Html::day($from), \CW\Ui\Html::day($to)) ?> <?= $word('PROFIT', 'real_note') ?></p>
<?php if (!$canExpenses): ?>
<p class="note" role="status"><?= $word('PROFIT', 'real_no_expenses') ?></p>
<?php endif; ?>
<?php foreach ($later as $s): ?>
<p class="note" role="status"><?= $say('PROFIT', 'real_counted_from', (string) $s['shop'], \CW\Ui\Html::day((string) $s['counted_from'])) ?></p>
<?php endforeach; ?>
<?php if ($incomplete): ?>
<p class="note" role="status"><?= $word('PROFIT', 'real_incomplete') ?> <?= $say('PROFIT', 'real_incomplete_units', (string) array_sum(array_column($shops, 'no_cost'))) ?></p>
<?php endif; ?>
<div class="table-wrap">
<table class="stack rp-table real-profit">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'real_line') ?></th>
<?php foreach ($shops as $s): ?>
      <th scope="col" class="num"><?= $e($s['shop']) ?></th>
<?php endforeach; ?>
    </tr>
  </thead>
  <tbody>
<?php foreach ($lines as [$key, $field, $link]): ?>
    <tr<?php if ($key === 'real_profit'): ?> class="rp-total"<?php elseif ((($key === 'real_fees' || $key === 'real_fees_other') && $feesOn === []) || ($key === 'real_gp' && $gpOn === [])): ?> class="off"<?php elseif ($key === 'real_fees_other'): ?> class="muted"<?php endif; ?>>
      <th scope="row"><?= $word('PROFIT', $key === 'real_gp' && array_filter($shops, static fn (array $s): bool => ($s['pay'] ?? false)) !== [] ? 'real_pay' : $key) ?></th>
<?php foreach ($shops as $s): ?>
<?php if (!$s['started']): ?>
      <td class="num muted" data-label="<?= $e($s['shop']) ?>"><?= $e($notStarted($s['from'])) ?></td>
<?php else: ?>
<?php $href = $link === null ? null : ($links[$s['shop_id']][$link] ?? null); ?>
<?php if ($key === 'real_gp' && ($s['fee_all_unknown'] ?? false)): ?>
      <td class="num" data-label="<?= $e($s['shop']) ?>"><?= $chip('needs', \CW\Ui\Words::PROFIT['real_fee_all_unknown']) ?></td>
<?php continue; endif; ?>
      <td class="num" data-label="<?= $e($s['shop']) ?>"><?php if ($href !== null): ?><a href="<?= $e($href) ?>"><?php endif; ?><?= $e($gbp((int) $s[$field])) ?><?php if ($href !== null): ?></a><?php endif; ?><?php if ($key === 'real_profit' && $s['incomplete']): ?> <?= $chip('needs', \CW\Ui\Words::PROFIT['real_cell_incomplete']) ?><?php endif; ?><?php if ($key === 'real_gp' && ($s['gp_on'] ?? false) && ((int) ($s['gp_est'] ?? 0) > 0 || ($s['gp_due'] ?? false))): ?> <?= $chip('waiting', \CW\Ui\Words::PROFIT['real_gp_estimated']) ?><?php endif; ?><?php if ($key === 'real_delivery_est' && (int) ($s['delivery_est'] ?? 0) > 0): ?> <?= $chip('waiting', \CW\Ui\Words::PROFIT['est_chip']) ?><?php endif; ?><?php if ($key === 'real_gp' && (int) ($s['fee_unknown'] ?? 0) > 0): ?> <?= $chip('needs', \CW\Ui\Words::say('PROFIT', 'real_fee_unknown', (string) $s['fee_unknown'])) ?><?php endif; ?><?php if ($key === 'real_gp' && (int) ($s['gp_other'] ?? 0) !== 0): ?> <span class="muted"><?= $e(\CW\Ui\Words::say('PROFIT', 'real_gp_other', $gbp((int) $s['gp_other']))) ?></span><?php endif; ?></td>
<?php endif; ?>
<?php endforeach; ?>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (in_array('real_delivery_est', array_column($lines, 0), true) && ($estAt ?? null) !== null): ?>
<p class="muted est-worked-out"><?= $e(\CW\Ui\Words::say('PROFIT', 'est_as_of', \CW\Clock::fromDb((string) $estAt)->setTimezone(new \DateTimeZone('Europe/London'))->format('H:i'))) ?></p>
<?php endif; ?>
<?php foreach (array_filter($shops, static fn (array $s): bool => $s['started'] && ($s['own'] ?? null) !== null) as $s): ?>
<?php if ($s['own']['incomplete']): ?>
<p class="own-goods-line" role="note"><?= $e(\CW\Ui\Words::say('PROFIT', 'own_goods_line_unknown', (string) $s['shop'], $gbp((int) $s['own']['goods']), $gbp((int) $s['own']['cost']),
    \CW\Ui\Html::int((int) $s['own']['units']), \CW\Ui\Html::int((int) $s['own']['no_cost'] + (int) $s['own']['pending']))) ?></p>
<?php else: ?>
<p class="own-goods-line" role="note"><?= $e(\CW\Ui\Words::say('PROFIT', 'own_goods_line', (string) $s['shop'], $gbp((int) $s['own']['goods']), $gbp((int) $s['own']['cost']),
    $gbp((int) $s['own']['profit']), \CW\Ui\Html::int((int) $s['own']['units']))) ?></p>
<?php endif; ?>
<?php endforeach; ?>
<?php foreach ($feesOn as $s): ?>
<p class="muted"><?= $say('PROFIT', 'real_fees_paypal', (string) $s['shop'], \CW\Ui\Html::day((string) $s['fees_from'])) ?></p>
<?php endforeach; ?>
<?php if (count($feesOn) < count(array_filter($shops, static fn (array $s): bool => $s['started']))): ?>
<p class="muted"><?= $word('PROFIT', 'real_fees_not_built') ?></p>
<?php endif; ?>
<?php foreach ($gpOn as $s): ?>
<p class="muted"><?= $say('PROFIT', in_array($s['code'] ?? '', \CW\Expenses\ExpenseViews::SHOP_CODES, true) ? 'real_gp_note' : 'real_pay_note', (string) $s['shop'], \CW\Ui\Html::day((string) $s['gp_from'])) ?></p>
<?php endforeach; ?>
<?php foreach ($gpDoubt ?? [] as $d): ?>
<p class="note" role="status"><?= $say('PROFIT', 'real_gp_doubt', $gbp((int) $d['net']), \CW\Ui\Html::day((string) $d['date']), (string) $d['month']) ?> <a href="<?= $e('/ui/profit/expenses/' . (int) $d['id']) ?>"><?= $word('PROFIT', 'real_gp_doubt_open') ?></a></p>
<?php endforeach; ?>
<?php if (array_filter($shops, static fn (array $s): bool => $s['started'] && ($s['own'] ?? null) !== null) !== []): ?>
<p class="muted"><?= $word('PROFIT', 'real_hayati') ?></p>
<?php endif; ?>
