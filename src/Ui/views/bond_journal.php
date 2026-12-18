<?php
// Bond > Stock > Journal (CW-1279; PLAN s9, #25; docs/decisions.md BW27): every change of a bond place, newest first (at most the page's
// limit; the file holds the whole period): when, the record, the place, the item, the units and what the place held after, who. The file
// adds the barcode, the ml, the duty snapshot of the line and the stock ledger rows. Read only.
$bar = $bond !== null ? $partial('report_bar', ['href' => $csv, 'xlsx' => null, 'pdf' => null]) : null;
?>
<?= $head(\CW\Ui\Words::SEGMENT['bond_journal'], side: $bar) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<form class="card rp-options" method="get" aria-label="<?= $word('RD_REPORTS', 'options') ?>">
  <div class="rp-opt rp-find"><label for="rp-q"><?= $word('RD_REPORTS', 'find') ?></label><input id="rp-q" type="search" name="q" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= $word('BOND', 'search_journal') ?>"></div>
  <div class="rp-opt"><label for="rp-from"><?= $word('BOND', 'from') ?></label><input id="rp-from" type="date" name="from" value="<?= $e($from ?? '') ?>"></div>
  <div class="rp-opt"><label for="rp-to"><?= $word('BOND', 'to') ?></label><input id="rp-to" type="date" name="to" value="<?= $e($to ?? '') ?>"></div>
  <button type="submit" class="btn primary"><?= $word('RD_REPORTS', 'run') ?></button>
</form>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::BOND['journal_none'], '') ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list bond-journal">
  <thead>
    <tr>
      <th scope="col"><?= $word('BOND', 'col_when') ?></th>
      <th scope="col"><?= $word('BOND', 'col_place') ?></th>
      <th scope="col"><?= $word('BOND', 'col_item') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_change') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_after') ?></th>
      <th scope="col"><?= $word('BOND', 'col_who') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr>
      <th scope="row"><?= $when($r['at']) ?><span class="o-sub"><a href="<?= $u('/ui/bond/' . \CW\Bond\BondViews::KIND_PATH[$r['kind']] . '/' . $r['doc_id']) ?>"><?= $e($r['number']) ?></a> &middot; <?= $word('BOND_KIND', $r['kind']) ?></span></th>
      <td data-label="<?= $word('BOND', 'col_place') ?>"><code><?= $e($r['place']) ?></code></td>
      <td data-label="<?= $word('BOND', 'col_item') ?>"><?= $e($r['name']) ?><span class="o-sub"><?= $e($r['code']) ?></span></td>
      <td class="num chg <?php if ($r['delta'] > 0): ?>up<?php else: ?>down<?php endif; ?>" data-label="<?= $word('BOND', 'col_change') ?>"><?= $e(($r['delta'] > 0 ? '+' : '') . \CW\Ui\Html::int($r['delta'])) ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_after') ?>"><?= $n($r['qty_after']) ?></td>
      <td data-label="<?= $word('BOND', 'col_who') ?>"><?= $e($r['who']) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if (count($rows) >= $max): ?>
<p class="muted"><?= $say('BOND', 'limit_file', $max) ?></p>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
