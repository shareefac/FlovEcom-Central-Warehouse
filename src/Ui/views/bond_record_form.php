<?php
// A new put-in, take-out or move (CW-1279; PLAN s4; docs/decisions.md BW31): ONE page, the house's quick form: the lines in one table, each an
// item (type its name or CW number, or scan its barcode: the list offers the admitted items), a place by its code (B3-02 or B3-02-01: the
// list offers the bond's places), units. Tab moves on; no reload per line; More lines adds empty ones. One record per form (its key: a double
// click or the back button makes no second one). A put-in also takes a reason (a second put-in on a level is the stock controller's, with
// one). From the release list a take-out carries its mark: it is capped by the paid orders short here when it is posted.
$move = $kind === 'move';
$putIn = $kind === 'put_in';
$lines = $typed['lines'] ?? [];
?>
<?= $head(\CW\Ui\Words::BOND['new_' . $kind], back: [$listPath, \CW\Ui\Words::MENU[\CW\Ui\Controller\BondController::entry($kind)]]) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<?php if ($putIn): ?>
<p class="note"><?= $say('BOND', 'put_in_until', \CW\Ui\Html::day($settings['until'])) ?></p>
<?php elseif ($kind === 'take_out'): ?>
<p class="note"><?= $release ? $word('BOND', 'take_out_release_hint') : $word('BOND', 'take_out_hint') ?></p>
<?php endif; ?>
<?php if ($items === []): ?>
<?= $empty(\CW\Ui\Words::BOND['no_items'], \CW\Ui\Words::BOND['no_items_text'], '/ui/bond/items', \CW\Ui\Words::SEGMENT['bond_items']) ?>
<?php else: ?>
<form class="record bond-form" method="post" action="<?= $u($action) ?>" data-unsaved="1" data-unsaved-text="<?= $word('DOC', 'unsaved') ?>">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
  <input type="hidden" name="rows" value="<?= $e($rows) ?>">
<?php if ($release): ?>
  <input type="hidden" name="release" value="1">
<?php endif; ?>
  <datalist id="bond-items">
<?php foreach ($items as $it): ?>
    <option value="<?= $e(trim($it['code'] . ' ' . $it['name'])) ?>"></option>
<?php endforeach; ?>
  </datalist>
  <datalist id="bond-places">
<?php foreach ($places as $p): ?>
<?php if ($p['spots'] === 0): ?>
    <option value="<?= $e($p['code'] . ($p['name'] !== $p['code'] ? ' ' . $p['name'] : '')) ?>"></option>
<?php endif; ?>
<?php endforeach; ?>
  </datalist>
  <div class="table-wrap">
  <table class="stack bond-form-lines">
    <thead>
      <tr>
        <th scope="col"><?= $word('BOND', 'col_no') ?></th>
        <th scope="col"><?= $word('BOND', 'col_item') ?></th>
<?php if ($move): ?>
        <th scope="col"><?= $word('BOND', 'col_from') ?></th>
        <th scope="col"><?= $word('BOND', 'col_to') ?></th>
<?php else: ?>
        <th scope="col"><?= $word('BOND', 'col_place') ?></th>
<?php endif; ?>
        <th scope="col" class="num"><?= $word('BOND', 'col_units') ?></th>
      </tr>
    </thead>
    <tbody>
<?php for ($i = 1; $i <= $rows; $i++): ?>
<?php $l = $lines[$i] ?? ['item' => '', 'qty' => '', 'place' => '', 'from' => '', 'to' => '']; ?>
      <tr>
        <th scope="row"><?= $n($i) ?></th>
        <td data-label="<?= $word('BOND', 'col_item') ?>"><input type="text" name="item_<?= $e($i) ?>" list="bond-items" value="<?= $e($l['item']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'item_line', $i) ?>"<?php if ($i === 1): ?> autofocus<?php endif; ?>></td>
<?php if ($move): ?>
        <td data-label="<?= $word('BOND', 'col_from') ?>"><input type="text" name="from_<?= $e($i) ?>" list="bond-places" value="<?= $e($l['from']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'from_line', $i) ?>"></td>
        <td data-label="<?= $word('BOND', 'col_to') ?>"><input type="text" name="to_<?= $e($i) ?>" list="bond-places" value="<?= $e($l['to']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'to_line', $i) ?>"></td>
<?php else: ?>
        <td data-label="<?= $word('BOND', 'col_place') ?>"><input type="text" name="place_<?= $e($i) ?>" list="bond-places" value="<?= $e($l['place']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'place_line', $i) ?>"></td>
<?php endif; ?>
        <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><input type="text" name="qty_<?= $e($i) ?>" value="<?= $e($l['qty']) ?>" inputmode="numeric" maxlength="7" autocomplete="off" aria-label="<?= $say('BOND', 'units_line', $i) ?>"></td>
      </tr>
<?php endfor; ?>
    </tbody>
  </table>
  </div>
<?php if ($rows < \CW\Ui\Controller\BondController::FORM_LINES_MAX): ?>
  <p><button type="submit" class="btn ghost sm" name="action" value="more" formnovalidate><?= $word('BOND', 'more_lines') ?></button> <span class="muted"><?= $word('BOND', 'more_lines_hint') ?></span></p>
<?php endif; ?>
<?php if ($putIn): ?>
  <label><?= $word('BOND', 'reason') ?> <span class="hint"><?= $canCorrect ? $word('BOND', 'second_put_in_hint') : $word('BOND', 'second_put_in_theirs') ?></span>
    <input type="text" name="reason" value="<?= $e($typed['reason'] ?? '') ?>" maxlength="500" autocomplete="off">
  </label>
<?php endif; ?>
  <label><?= $word('BOND', 'note') ?> <input type="text" name="note" value="<?= $e($typed['note'] ?? '') ?>" maxlength="255" autocomplete="off" placeholder="<?= $word('BOND', 'optional') ?>"></label>
  <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'save_' . $kind) ?></button></p>
</form>
<?php endif; ?>
<?php endif; ?>
