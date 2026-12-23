<?php
// Bond > Put-ins and Moves (CW-1279; PLAN s9; docs/decisions.md BW27): the records of one kind, newest first: the number (it opens the record)
// and its date, who, the items (the first three), the lines and units. One search and the period (UK days). The create button ("+ New ...")
// sits in the page head, for whoever records (bond.record): the one way in (LOOK-4, BW66: the empty list repeats no button). Read only here.
// CW-1306 (docs/decisions.md BE13, BE14): the filter line of every Bond list (bond_find); the names in full, one under the other (the first two, then
// "and 2 more"); the number and its date keep their own room, a date never breaks over two lines.
?>
<?= $head(\CW\Ui\Words::MENU[\CW\Ui\Controller\BondController::entry($kind)]) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<?= $partial('bond_find', ['q' => $q, 'from' => $from, 'to' => $to, 'hint' => \CW\Ui\Words::BOND['search_records']]) ?>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::BOND['none_' . $kind], '') ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list board bond-records">
  <thead>
    <tr>
      <th scope="col"><?= $word('BOND', 'col_record') ?></th>
      <th scope="col"><?= $word('BOND', 'col_items') ?></th>
      <th scope="col"><?= $word('BOND', 'col_who') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_units') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr>
      <th scope="row" class="c-head"><a class="o-name row-link" href="<?= $u($path . '/' . $r['id']) ?>"><?= $e($r['number']) ?></a><span class="o-sub"><?= $when($r['at']) ?></span></th>
      <td data-label="<?= $word('BOND', 'col_items') ?>"><ul class="plain bond-names-list"><?php foreach ($r['items'] as $name): ?><li><?= $e($name) ?></li><?php endforeach; ?><?php if ($r['more_items'] > 0): ?><li class="muted"><?= $say('BOND', 'more_items', $r['more_items']) ?></li><?php endif; ?></ul><?php if ($r['reason'] !== null): ?><span class="o-sub"><?= $e($r['reason']) ?></span><?php endif; ?></td>
      <td data-label="<?= $word('BOND', 'col_who') ?>"><?= $e($r['who']) ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $n($r['units']) ?><span class="o-sub"><?php if ($r['lines'] === 1): ?><?= $word('BOND', 'line_one') ?><?php else: ?><?= $say('BOND', 'lines_n', $r['lines']) ?><?php endif; ?></span></td>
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
