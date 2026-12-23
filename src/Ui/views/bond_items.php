<?php
// Bond > Set-up > Allowed items (CW-1279; PLAN s4, R3-6, BW7, BW8; the owner: "only lines he chooses", Elux first; "Admitted items" until CW-1306,
// docs/decisions.md BE19: the service's word stays admit): the items the bond may hold, open admissions first: the item, who admitted it and
// when, what the bond holds of it, its opening (closed with the count here, BW8). The stock controller (bond.setup) admits an item (its CW number
// or barcode), ends an admission (only when the bond holds none of it) and closes an item's opening (the units counted here must be what CW holds
// here); each with its note or reason.
// Fix round 2 (#26, BW55): a search (CW number, name, barcode) and pages of BondViews::ITEMS_PAGE, the open admissions first, so every one of
// them is reachable however many there are.
// CW-1306 (docs/decisions.md BE12): with the script "Allow items" is the dropdown with the search bar over every CW item, with ticks: several are
// allowed at once, all of them or none (`items`: the ids ticked); without it, one item by its CW number or barcode as before.
$page = (int) ($list['page'] ?? 0);
$prevHref = $page > 0 ? \CW\Ui\Html::url('/ui/bond/items', array_filter(['q' => $q === '' ? null : $q, 'page' => $page > 1 ? (string) ($page - 1) : null])) : null;
$nextHref = ($list['more'] ?? false) ? \CW\Ui\Html::url('/ui/bond/items', array_filter(['q' => $q === '' ? null : $q, 'page' => (string) ($page + 1)])) : null;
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
    <?= $partial('bond_words') ?>
    <input type="hidden" name="items" value="<?= $e(implode(',', array_keys($ticked))) ?>" data-bond-items data-max="<?= $e($admitMax) ?>" data-too-many="<?= $e(\CW\Ui\Words::BOND_ERROR['admit_too_many']) ?>">
    <div class="field"><label for="bond-admit-item"><?= $word('BOND', 'admit_item') ?></label><input type="text" id="bond-admit-item" name="item" value="<?= $e($typed['item'] ?? '') ?>" maxlength="160"<?php if ($ticked === []): ?> required<?php endif; ?> autocomplete="off" placeholder="<?= $word('BOND', 'admit_item_hint') ?>" data-bond-pick="tick" data-url="/ui/bond/choices/admit"></div>
    <ul class="fp-ticked" data-bond-ticked aria-label="<?= $word('BOND', 'ticked') ?>" data-untick="<?= $word('BOND', 'untick') ?>" data-untick-label="<?= $word('BOND', 'untick_n') ?>"><?php foreach ($ticked as $id => $name): ?><li data-sku="<?= $e($id) ?>"><span class="fp-t-name"><?= $e($name) ?></span></li><?php endforeach; ?></ul>
    <label><?= $word('BOND', 'note') ?> <input type="text" name="note" value="<?= $e($typed['note'] ?? '') ?>" maxlength="255" autocomplete="off" placeholder="<?= $word('BOND', 'optional') ?>"></label>
    <p class="actions"><button type="submit" class="btn primary" data-bond-go data-none="<?= $word('BOND', 'admit_button') ?>" data-one="<?= $word('BOND', 'admit_one') ?>" data-many="<?= $word('BOND', 'admit_n') ?>"><?= $word('BOND', 'admit_button') ?></button></p>
  </form>
</details>
<?php endif; ?>
<form class="toolbar" method="get" aria-label="<?= $word('UI', 'filter') ?>">
  <div class="tb-search"><span class="ico ico-search" aria-hidden="true"></span><label class="visually-hidden" for="tb-q"><?= $word('BOND', 'search_items') ?></label><input id="tb-q" type="search" name="q" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= $word('BOND', 'search_items_short') ?>"></div>
</form>
<p class="muted bond-items-count"><?= $say('BOND', 'items_count', (int) ($list['active'] ?? 0), (int) ($list['ended'] ?? 0)) ?></p>
<?php if ($rows === [] && $q !== ''): ?>
<?= $empty(\CW\Ui\Words::BOND['none_found'], '', '/ui/bond/items', \CW\Ui\Words::BOND['clear']) ?>
<?php elseif ($rows === []): ?>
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
      <th scope="col" class="bond-do"><span class="visually-hidden"><?= $word('BOND', 'change') ?></span></th>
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
      <td class="bond-do">
<?php if ($r['active']): ?>
        <details class="fold drawer bond-fix"<?php if ($mine): ?> open<?php endif; ?>>
          <summary><?= $word('BOND', 'change') ?><span class="visually-hidden">: <?= $e($r['code']) ?></span></summary>
          <form class="record" method="post" action="<?= $u('/ui/bond/items') ?>">
            <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="sku" value="<?= $e($r['sku_id']) ?>">
            <h2><?= $e($r['name']) ?><span class="o-sub"><?= $e($r['code']) ?></span></h2>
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
<?php if ($prevHref !== null || $nextHref !== null): ?>
<nav class="pager" aria-label="<?= $say('BOND', 'items_page', $page + 1) ?>">
<?php if ($prevHref !== null): ?><a href="<?= $e($prevHref) ?>" rel="prev"><?= $word('QUEUE', 'previous') ?></a><?php endif; ?>
  <span><?= $say('BOND', 'items_page', $page + 1) ?></span>
<?php if ($nextHref !== null): ?><a href="<?= $e($nextHref) ?>" rel="next"><?= $word('QUEUE', 'next') ?></a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
