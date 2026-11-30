<?php
// Profit › Dashboard (CW-1198, 0088; docs/decisions.md OV9; PLAN 4 and the approved design of 30 Nov 2026). STAGE A of the build: the heading,
// the line that always names the shop and the days shown, and the shop switch (each button a link; for a person with a shop shown first it
// carries this session's switch token, Ui\StoreChoice). The figures come with stage B.
$P = \CW\Ui\Words::PROFIT;
?>
<?= $head(\CW\Ui\Words::MENU['profit_dashboard'], intro: 'profit_dashboard') ?>
<p class="dash-shown" role="status"><strong><?= $e($shopName) ?></strong> - <?= $e(\CW\Ui\Html::day($from)) ?> <?= $word('PROFIT', 'dash_to') ?> <?= $e(\CW\Ui\Html::day($to)) ?> - <?= $word('PROFIT', 'dash_ex_vat') ?></p>
<div class="toolbar dash-switch" role="group" aria-label="<?= $word('PROFIT', 'dash_shop') ?>">
<?php foreach ($switch as $sw): ?>
  <a class="btn sm" href="<?= $e($sw['href']) ?>"<?php if ($sw['current']): ?> aria-current="true"<?php endif; ?>><?php if ($sw['current']): ?><strong><?= $e($sw['name']) ?></strong><?php else: ?><?= $e($sw['name']) ?><?php endif; ?></a>
<?php endforeach; ?>
</div>
<?php if (($warn ?? null) !== null): ?>
<p class="note" role="status"><?= $e($warn) ?></p>
<?php endif; ?>
<p class="muted dash-more"><a href="<?= $u('/ui/profit/real', ['store' => $storeParam]) ?>"><?= $e(\CW\Ui\Words::MENU['profit_real']) ?></a></p>
