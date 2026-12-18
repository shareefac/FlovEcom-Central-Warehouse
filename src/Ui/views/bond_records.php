<?php
// Bond > Put-ins and Moves (CW-1279; PLAN s9; docs/decisions.md BW27): the records of one kind, newest first: the number (it opens the record)
// and its date, who, the items (the first three), the lines and units. One search and the period (UK days). The create button ("+ New ...")
// sits in the page head, for whoever records (bond.record). Read only here.
?>
<?= $head(\CW\Ui\Words::MENU[\CW\Ui\Controller\BondController::entry($kind)]) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<form class="toolbar" method="get" aria-label="<?= $word('UI', 'filter') ?>">
  <div class="tb-search"><span class="ico ico-search" aria-hidden="true"></span><label class="visually-hidden" for="tb-q"><?= $word('BOND', 'search_records') ?></label><input id="tb-q" type="search" name="q" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= $word('BOND', 'search_records') ?>"></div>
  <label class="tb-date"><?= $word('BOND', 'from') ?> <input type="date" name="from" value="<?= $e($from ?? '') ?>"></label>
  <label class="tb-date"><?= $word('BOND', 'to') ?> <input type="date" name="to" value="<?= $e($to ?? '') ?>"></label>
  <button type="submit" class="btn"><?= $word('BOND', 'show') ?></button>
</form>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::BOND['none_' . $kind], '', $canRecord ? $path . '/new' : null, $canRecord ? \CW\Ui\Words::BOND['new_' . $kind] : null) ?>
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
      <td data-label="<?= $word('BOND', 'col_items') ?>"><?= $e(implode(', ', $r['items'])) ?><?php if ($r['more_items'] > 0): ?> <span class="muted"><?= $say('BOND', 'more_items', $r['more_items']) ?></span><?php endif; ?><?php if ($r['reason'] !== null): ?><span class="o-sub"><?= $e($r['reason']) ?></span><?php endif; ?></td>
      <td data-label="<?= $word('BOND', 'col_who') ?>"><?= $e($r['who']) ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $n($r['units']) ?><span class="o-sub"><?= $say('BOND', 'lines_n', $r['lines']) ?></span></td>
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
