<?php
// Bond > Set-up > Admitted items (CW-1279; PLAN s4, R3-6, BW7, BW8; the owner: "only lines he chooses", Elux first): the items the bond may
// hold, open admissions first: the item, who admitted it and when, what the bond holds of it, its opening (closed with the count here, BW8).
// The stock controller (bond.setup) admits an item (its CW number or barcode), ends an admission (only when the bond holds none of it) and
// closes an item's opening (the units counted here must be what CW holds here); each with its note or reason.
?>
<?= $head(\CW\Ui\Words::SEGMENT['bond_items']) ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<?php if ($canSetup): ?>
<details class="fold new-order drawer" id="new"<?php if (($typed['do'] ?? '') === 'admit' || $rows === []): ?> open<?php endif; ?>>
  <summary><?= $word('BOND', 'admit') ?></summary>
  <form class="record bond-admit" method="post" action="<?= $u('/ui/bond/items') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="do" value="admit">
    <label><?= $word('BOND', 'admit_item') ?> <input type="text" name="item" value="<?= $e($typed['item'] ?? '') ?>" maxlength="160" required autocomplete="off" placeholder="<?= $word('BOND', 'admit_item_hint') ?>"></label>
    <label><?= $word('BOND', 'note') ?> <input type="text" name="note" value="<?= $e($typed['note'] ?? '') ?>" maxlength="255" autocomplete="off" placeholder="<?= $word('BOND', 'optional') ?>"></label>
    <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'admit_button') ?></button></p>
  </form>
</details>
<?php endif; ?>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::BOND['no_items'], \CW\Ui\Words::BOND['no_items_text']) ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list bond-items">
  <thead>
    <tr>
      <th scope="col"><?= $word('BOND', 'col_item') ?></th>
      <th scope="col"><?= $word('BOND', 'col_admitted') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_in_bond') ?></th>
      <th scope="col"><?= $word('BOND', 'col_opening') ?></th>
<?php if ($canSetup): ?>
      <th scope="col"><span class="visually-hidden"><?= $word('BOND', 'change') ?></span></th>
<?php endif; ?>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
<?php $mine = (int) ($typed['sku'] ?? 0) === $r['sku_id'] && $r['active']; ?>
    <tr<?php if (!$r['active']): ?> class="off"<?php endif; ?>>
      <th scope="row"><?= $e($r['name']) ?><span class="o-sub"><?= $e($r['code']) ?><?php if ($r['note'] !== null): ?> &middot; <?= $e((string) $r['note']) ?><?php endif; ?></span></th>
      <td data-label="<?= $word('BOND', 'col_admitted') ?>"><?= $when($r['admitted_at']) ?><span class="o-sub"><?= $e($r['admitted_by']) ?><?php if (!$r['active']): ?> &middot; <?= $say('BOND', 'withdrawn_on', \CW\Ui\Html::when((string) $r['withdrawn_at'])) ?><?php endif; ?></span></td>
      <td class="num" data-label="<?= $word('BOND', 'col_in_bond') ?>"><?= $n($r['units']) ?></td>
      <td data-label="<?= $word('BOND', 'col_opening') ?>"><?php if ($r['opening_closed_at'] !== null): ?><?= $say('BOND', 'opening_closed_on', \CW\Ui\Html::when((string) $r['opening_closed_at'])) ?><span class="o-sub"><?= $e($r['opening_closed_by']) ?></span><?php else: ?><?= $word('BOND', 'opening_open') ?><?php endif; ?></td>
<?php if ($canSetup): ?>
      <td>
<?php if ($r['active']): ?>
        <details class="fold"<?php if ($mine): ?> open<?php endif; ?>>
          <summary class="btn sm"><?= $word('BOND', 'change') ?></summary>
          <form class="record" method="post" action="<?= $u('/ui/bond/items') ?>">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="sku" value="<?= $e($r['sku_id']) ?>">
            <label><?= $word('BOND', 'what') ?>
              <select name="do">
<?php if ($r['opening_closed_at'] === null): ?>
                <option value="close"><?= $word('BOND', 'do_close') ?></option>
<?php endif; ?>
                <option value="withdraw"><?= $word('BOND', 'do_withdraw') ?></option>
              </select>
            </label>
<?php if ($r['opening_closed_at'] === null): ?>
            <label><?= $word('BOND', 'counted_here') ?> <input type="text" name="counted" inputmode="numeric" maxlength="7" value="<?= $e($mine ? (string) ($typed['counted'] ?? '') : '') ?>" autocomplete="off"></label>
            <p class="hint"><?= $word('BOND', 'close_hint') ?></p>
<?php endif; ?>
            <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e($mine ? (string) ($typed['reason'] ?? '') : '') ?></textarea></label>
            <p class="actions"><button type="submit" class="btn"><?= $word('BOND', 'change_button') ?></button></p>
          </form>
        </details>
<?php endif; ?>
      </td>
<?php endif; ?>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>
