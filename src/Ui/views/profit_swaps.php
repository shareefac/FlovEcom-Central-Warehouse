<?php
// Profit › Swap links to look at (the swap release, docs/decisions.md SW7): the links a shop sent (an item sent on a sub order in place of one not
// found on the shelf) that CW does not count yet, newest first: the shop, the sub order and the item sent (its line), the order and line it
// replaces, why, what is missing, when it last changed. No figure moves for these; most settle by themselves when the shop sends the order again.
// Read only. A phone gets cards (.stack).
?>
<?= $head(\CW\Ui\Words::MENU['profit_swaps'], intro: 'profit_swaps') ?>
<?= $partial('profit_options', ['period' => null, 'periods' => [], 'from' => null, 'to' => null, 'stores' => $stores, 'storeId' => $storeId, 'warn' => null, 'extra' => []]) ?>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::PROFIT['swap_links_none'], \CW\Ui\Words::PROFIT['swap_links_none_text']) ?>
<?php else: ?>
<?php if ($more !== null): ?>
<p class="muted"><?= $e($more) ?></p>
<?php endif; ?>
<div class="table-wrap">
<table class="stack rp-table profit-swaps">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'swap_col_store') ?></th>
      <th scope="col"><?= $word('PROFIT', 'swap_col_sub') ?></th>
      <th scope="col"><?= $word('PROFIT', 'swap_col_sent') ?></th>
      <th scope="col"><?= $word('PROFIT', 'swap_col_replaces') ?></th>
      <th scope="col"><?= $word('PROFIT', 'swap_col_why') ?></th>
      <th scope="col"><?= $word('PROFIT', 'swap_col_when') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr>
      <th scope="row"><?= $e($r['store']) ?></th>
      <td data-label="<?= $word('PROFIT', 'swap_col_sub') ?>"><a href="<?= $e($r['sub_href']) ?>"><?= $e($r['sub_ref']) ?></a></td>
      <td data-label="<?= $word('PROFIT', 'swap_col_sent') ?>"><?= $e($r['b_line_id']) ?><?php if ($r['reason_words'] !== null): ?><span class="o-sub"><?= $e($r['reason_words']) ?></span><?php endif; ?></td>
      <td data-label="<?= $word('PROFIT', 'swap_col_replaces') ?>"><?php if ($r['orig_href'] !== null): ?><a href="<?= $e($r['orig_href']) ?>"><?= $e($r['orig_ref']) ?></a> <?php endif; ?><?= $e($r['a_line_id']) ?></td>
      <td data-label="<?= $word('PROFIT', 'swap_col_why') ?>"><?= $e($r['why_words']) ?></td>
      <td data-label="<?= $word('PROFIT', 'swap_col_when') ?>"><?= $when($r['updated_at']) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
