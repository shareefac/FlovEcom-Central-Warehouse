<?php
// Store listings > More > Shop items not linked (CW-1145, docs/decisions.md HY5): the item codes a paid order of a shop whose orders only
// hold and take stock (Hayati Vapes) named that CW could not link. A table of the open ones (oldest first) or the closed ones (newest
// first); for a matching lead or a manager, a "Close" form with a reason under each open row.
?>
<?= $head(\CW\Ui\Words::MENU['shop_items'], intro: 'shop_items', look: $lookOnly) ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<p class="actions shop-items-show">
  <?php if ($show === 'open'): ?><strong><?= $word('SHOP_ITEMS', 'show_open') ?></strong> · <a href="<?= $u($action, ['show' => 'closed']) ?>"><?= $word('SHOP_ITEMS', 'show_closed') ?></a>
  <?php else: ?><a href="<?= $u($action) ?>"><?= $word('SHOP_ITEMS', 'show_open') ?></a> · <strong><?= $word('SHOP_ITEMS', 'show_closed') ?></strong><?php endif; ?>
</p>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::SHOP_ITEMS[$show === 'open' ? 'none_open' : 'none_closed'], \CW\Ui\Words::SHOP_ITEMS['none_text']) ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list shop-items">
  <thead>
    <tr>
      <th scope="col"><?= $word('SHOP_ITEMS', 'code') ?></th>
      <th scope="col"><?= $word('SHOP_ITEMS', 'shop') ?></th>
      <th scope="col"><?= $word('SHOP_ITEMS', 'order') ?></th>
      <th scope="col" class="num"><?= $word('SHOP_ITEMS', 'units') ?></th>
      <th scope="col"><?= $word('SHOP_ITEMS', 'why') ?></th>
      <th scope="col"><?= $word('SHOP_ITEMS', 'since') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr id="shop-item-<?= $e($r['id']) ?>">
      <th scope="row"><?= $e($r['item_code']) ?></th>
      <td data-label="<?= $word('SHOP_ITEMS', 'shop') ?>"><?= $e($r['channel']) ?></td>
      <td data-label="<?= $word('SHOP_ITEMS', 'order') ?>"><?= $e($r['order_key']) ?> <span class="hint"><?= $say('SHOP_ITEMS', 'last_ref', $r['order_ref'], $r['seen']) ?></span></td>
      <td class="num" data-label="<?= $word('SHOP_ITEMS', 'units') ?>"><?= $n($r['units']) ?></td>
      <td data-label="<?= $word('SHOP_ITEMS', 'why') ?>"><?= $e($r['why']) ?></td>
      <td data-label="<?= $word('SHOP_ITEMS', 'since') ?>"><?= $e($r['since']) ?><?php if ($r['closed'] !== null): ?><br><span class="hint"><?= $e($r['closed']) ?></span><?php endif; ?>
<?php if ($canClose && $r['status'] === 'open'): ?>
        <form class="record shop-item-close" method="post" action="<?= $u($closeAction . '/' . $r['id'] . '/close') ?>">
          <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
          <label><?= $word('SHOP_ITEMS', 'reason') ?> <input type="text" name="reason" minlength="<?= $e($reasonMin) ?>" maxlength="<?= $e($reasonMax) ?>" required></label>
          <button class="btn" type="submit"><?= $word('SHOP_ITEMS', 'close') ?></button>
        </form>
<?php endif; ?>
      </td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
