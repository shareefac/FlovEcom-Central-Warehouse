<?php
// Bond > Stock (CW-1279; PLAN s9; docs/decisions.md BW27): what the bond holds now, by place (/ui/bond) or by item (/ui/bond/by-item), its
// Show choices; one search; units and ml (ml = units x the item card's ml per unit); the file of every place and item (CSV). Read only: no
// prices, no costs. Its figures: units, places in use, items.
// CW-1306 (docs/decisions.md BE10): "Take out" on every row (bond.record): a new take-out with that product and that place (By item: its place when
// only one holds it) filled in, the cursor in Units. A place being counted says so instead: nothing leaves it meanwhile.
$byPlace = $by === 'place';
$bar = $bond !== null && $rows !== [] ? $partial('report_bar', ['href' => $csv, 'xlsx' => null, 'pdf' => null]) : null;
?>
<?= $head(\CW\Ui\Words::MENU['bond_stock'], side: $bar) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<form class="toolbar" method="get" aria-label="<?= $word('UI', 'filter') ?>">
  <div class="tb-search"><span class="ico ico-search" aria-hidden="true"></span><label class="visually-hidden" for="tb-q"><?= $word('BOND', 'search_stock') ?></label><input id="tb-q" type="search" name="q" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= $word('BOND', 'search_stock') ?>"></div>
</form>
<p class="muted bond-totals"><?= $say('BOND', 'totals', $totals['units'], $totals['places'], $totals['items']) ?></p>
<?php if ($rows === []): ?>
<?php if ($q !== ''): ?>
<?= $empty(\CW\Ui\Words::BOND['none_found'], '', $byPlace ? '/ui/bond' : '/ui/bond/by-item', \CW\Ui\Words::BOND['clear']) ?>
<?php else: ?>
<?= $empty(\CW\Ui\Words::BOND['empty'], \CW\Ui\Words::BOND['empty_text']) ?>
<?php endif; ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list bond-stock">
  <thead>
    <tr>
<?php if ($byPlace): ?>
      <th scope="col"><?= $word('BOND', 'col_place') ?></th>
<?php endif; ?>
      <th scope="col"><?= $word('BOND', 'col_item') ?></th>
<?php if (!$byPlace): ?>
      <th scope="col"><?= $word('BOND', 'col_places') ?></th>
<?php endif; ?>
      <th scope="col" class="num"><?= $word('BOND', 'col_units') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_ml') ?></th>
<?php if ($canRecord): ?>
      <th scope="col" class="bond-do"><span class="visually-hidden"><?= $word('BOND', 'take_out') ?></span></th>
<?php endif; ?>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr>
<?php if ($byPlace): ?>
      <th scope="row"><code><?= $e($r['place']) ?></code><?php if ($r['place_name'] !== $r['place']): ?><span class="o-sub"><?= $e($r['place_name']) ?></span><?php endif; ?></th>
      <td data-label="<?= $word('BOND', 'col_item') ?>"><?= $e($r['name']) ?><span class="o-sub"><?= $e($r['code']) ?><?php if ($r['barcode'] !== null): ?> &middot; <?= $e($r['barcode']) ?><?php endif; ?></span></td>
      <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $n($r['qty']) ?></td>
<?php else: ?>
      <th scope="row"><?= $e($r['name']) ?><span class="o-sub"><?= $e($r['code']) ?><?php if ($r['barcode'] !== null): ?> &middot; <?= $e($r['barcode']) ?><?php endif; ?><?php if (!$r['admitted']): ?> &middot; <?= $word('BOND', 'not_admitted_now') ?><?php endif; ?></span></th>
      <td class="bond-at-places" data-label="<?= $word('BOND', 'col_places') ?>"><?= $e(implode(', ', array_map(static fn (array $p): string => $p['code'] . ' (' . \CW\Ui\Html::int($p['units']) . ')', $r['at']))) ?><?php if ($r['places'] > count($r['at'])): ?> <span class="muted"><?= $say('BOND', 'more_items', $r['places'] - count($r['at'])) ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $n($r['units']) ?></td>
<?php endif; ?>
      <td class="num" data-label="<?= $word('BOND', 'col_ml') ?>"><?php if ($r['ml_total'] === null): ?><span class="muted"><?= $word('BOND', 'ml_unknown') ?></span><?php else: ?><?= $e($r['ml_total']) ?><?php endif; ?></td>
<?php if ($canRecord): ?>
      <td class="bond-do"><?php if ($byPlace && $r['counting'] !== null): ?><a href="<?= $u('/ui/bond/counts/' . $r['counting']) ?>"><?= $word('BOND', 'being_counted') ?></a><?php elseif (($byPlace ? $r['qty'] : $r['units']) > 0): ?><a class="btn sm" href="<?= $u('/ui/bond/take-outs/new', ['sku' => (string) $r['sku_id']] + ($byPlace ? ['place' => $r['place']] : [])) ?>"><?= $word('BOND', 'take_out') ?><span class="visually-hidden">: <?= $e($r['name']) ?><?php if ($byPlace): ?>, <?= $e($r['place']) ?><?php endif; ?></span></a><?php endif; ?></td>
<?php endif; ?>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (count($rows) >= \CW\Bond\BondViews::PAGE_ROWS): ?>
<p class="muted"><?= $say('BOND', 'limit', \CW\Bond\BondViews::PAGE_ROWS) ?></p>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
