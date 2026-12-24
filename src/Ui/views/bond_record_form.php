<?php
// A new put-in, take-out or move (CW-1279; PLAN s4; docs/decisions.md BW31): ONE page, the house's quick form: the lines in one table, each a
// product, a place (A1 or A1-3, CW-1283) and units. One record per form (its key: a double click or the back button makes no second one). From the
// release list a take-out carries its mark: it is capped by the paid orders short here when it is posted.
// CW-1306 (docs/decisions.md BE1-BE11): with the script a product and a place are dropdowns with a search bar (data-bond-pick; app.js, bond-easy): the
// same text boxes underneath post the same fields, and without the script they work as before (type the name or CW number, or scan; the datalists).
// Beside Units: how many there are to take ("of 3,600 there"; "of 383 here" for who may see the stock here). 3 lines; the script adds an empty one
// when the last one is used, "More lines" is for a page without it. The reason only when the server asked for one (a second put-in of an item on a
// level: the stock controller's), the note alone otherwise.
// Fix round (BE23): data-bond-one: the form was started from a page with its product: Enter in its units goes on to the button, not to a second line.
// The joined release's fix round (BE28): a form whose record is there already ($made) gives the way to it and to a new form, and never makes another one; the
// Units box takes a whole barcode (refused in words: cut to 7 figures it looked like a number of units).
// The look round (LOOK-2, LOOK-4; docs/decisions.md BW65, BW66): the house's lines form (.doc-lines-box > form.stock-lines: as wide as the page,
// the lines the house's document lines); the head draws no "+ New ..." (this IS the new form, also when it comes back refused).
$move = $kind === 'move';
$putIn = $kind === 'put_in';
$lines = $typed['lines'] ?? [];
$why = $putIn && (in_array($errorCode, ['reason_required', 'bad_reason'], true) || trim((string) ($typed['reason'] ?? '')) !== '');
$products = \CW\Ui\Html::url('/ui/bond/choices/products', ['kind' => $kind]);
$from = \CW\Ui\Html::url('/ui/bond/choices/places', ['side' => 'from']);
$into = \CW\Ui\Html::url('/ui/bond/choices/places', ['side' => 'into']);
?>
<?= $head(\CW\Ui\Words::BOND['new_' . $kind], side: '', back: [$listPath, \CW\Ui\Words::MENU[\CW\Ui\Controller\BondController::entry($kind)]]) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<?php if ($made !== null): ?>
<p class="actions bond-saved"><a class="btn" href="<?= $u($listPath . '/' . $made['id']) ?>"><?= $e($made['number']) ?></a><a class="btn" href="<?= $u($listPath . '/new') ?>"><?= $word('BOND', 'another_' . $kind) ?></a></p>
<?php endif; ?>
<?php if ($putIn): ?>
<p class="note"><?= $say('BOND', 'put_in_until', \CW\Ui\Html::day($settings['until'])) ?></p>
<?php elseif ($kind === 'take_out'): ?>
<p class="note"><?= $word('BOND', $release ? 'take_out_release_hint' : 'take_out_hint') ?></p>
<?php endif; ?>
<?php if ($items === []): ?>
<?= $empty(\CW\Ui\Words::BOND['no_items'], \CW\Ui\Words::BOND['no_items_text'], '/ui/bond/items', \CW\Ui\Words::SEGMENT['bond_items']) ?>
<?php else: ?>
<section class="doc-lines-box" aria-label="<?= $word('BOND', 'lines') ?>">
<?= $partial('bond_words') ?>
<?php if ($kind === 'take_out'): ?>
<?= $partial('bond_scan', ['start' => $error === null && ($lines[1]['item'] ?? '') === '']) ?>
<?php endif; ?>
<form class="record stock-lines bond-form" method="post" action="<?= $u($action) ?>" data-bond-form="<?= $e($kind) ?>" data-max="<?= $e(\CW\Ui\Controller\BondController::FORM_LINES_MAX) ?>"<?php if ($one): ?> data-bond-one<?php endif; ?> data-unsaved="1" data-unsaved-text="<?= $word('DOC', 'unsaved') ?>">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
  <input type="hidden" name="rows" value="<?= $e($rows) ?>" data-bond-rows>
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
<?php if ($p['active_lines'] === 0): ?>
    <option value="<?= $e($p['code'] . ($p['name'] !== $p['code'] ? ' ' . $p['name'] : '')) ?>"></option>
<?php endif; ?>
<?php endforeach; ?>
  </datalist>
  <div class="table-wrap">
  <table class="stack doc-lines kg-view bond-lines bond-form-lines<?php if ($move): ?> bond-move-lines<?php endif; ?>">
    <thead>
      <tr>
        <th scope="col" class="c-no"><?= $word('BOND', 'col_no') ?></th>
        <th scope="col" class="c-product"><?= $word('BOND', 'col_product') ?></th>
<?php if ($move): ?>
        <th scope="col" class="c-place"><?= $word('BOND', 'col_from') ?></th>
        <th scope="col" class="c-place"><?= $word('BOND', 'col_to') ?></th>
<?php else: ?>
        <th scope="col" class="c-place"><?= $word('BOND', 'col_place') ?></th>
<?php endif; ?>
        <th scope="col" class="num c-units"><?= $word('BOND', 'col_units') ?></th>
      </tr>
    </thead>
    <tbody>
<?php for ($i = 1; $i <= $rows; $i++): ?>
<?php $l = ($lines[$i] ?? []) + ['item' => '', 'qty' => '', 'place' => '', 'from' => '', 'to' => '', 'units' => null, 'holds' => null]; ?>
      <tr data-bond-line<?php if ($badLine === $i): ?> class="bond-bad"<?php endif; ?>>
        <td class="c-no" data-label="<?= $word('BOND', 'col_no') ?>"><?= $n($i) ?></td>
        <td class="c-field" data-label="<?= $word('BOND', 'col_product') ?>"><input type="text" name="item_<?= $e($i) ?>" list="bond-items" value="<?= $e($l['item']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'item_line', $i) ?>" data-bond-pick="product" data-url="<?= $e($products) ?>"<?php if ($l['units'] !== null): ?> data-units="<?= $e($l['units']) ?>"<?php endif; ?><?php if ($focus === 'item_' . $i): ?> autofocus<?php endif; ?>></td>
<?php if ($move): ?>
        <td class="c-field" data-label="<?= $word('BOND', 'col_from') ?>"><input type="text" name="from_<?= $e($i) ?>" list="bond-places" value="<?= $e($l['from']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'from_line', $i) ?>" data-bond-pick="from" data-url="<?= $e($from) ?>"<?php if ($l['holds'] !== null): ?> data-units="<?= $e($l['holds']) ?>"<?php endif; ?><?php if ($focus === 'from_' . $i): ?> autofocus<?php endif; ?>></td>
        <td class="c-field" data-label="<?= $word('BOND', 'col_to') ?>"><input type="text" name="to_<?= $e($i) ?>" list="bond-places" value="<?= $e($l['to']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'to_line', $i) ?>" data-bond-pick="into" data-url="<?= $e($into) ?>"<?php if ($focus === 'to_' . $i): ?> autofocus<?php endif; ?>></td>
<?php else: ?>
        <td class="c-field" data-label="<?= $word('BOND', 'col_place') ?>"><input type="text" name="place_<?= $e($i) ?>" list="bond-places" value="<?= $e($l['place']) ?>" maxlength="160" autocomplete="off" aria-label="<?= $say('BOND', 'place_line', $i) ?>" data-bond-pick="<?= $e($putIn ? 'into' : 'from') ?>" data-url="<?= $e($putIn ? $into : $from) ?>"<?php if (!$putIn && $l['holds'] !== null): ?> data-units="<?= $e($l['holds']) ?>"<?php endif; ?><?php if ($focus === 'place_' . $i): ?> autofocus<?php endif; ?>></td>
<?php endif; ?>
        <td class="num c-field c-units" data-label="<?= $word('BOND', 'col_units') ?>"><input type="text" name="qty_<?= $e($i) ?>" value="<?= $e($l['qty']) ?>" class="short" inputmode="numeric" maxlength="20" autocomplete="off" aria-label="<?= $say('BOND', 'units_line', $i) ?>"<?php if ($focus === 'qty_' . $i): ?> autofocus<?php endif; ?>><span class="bond-of" data-bond-of><?php if ($l['holds'] !== null): ?><?= $say('BOND', $putIn ? 'of_here' : 'of_there', $l['holds']) ?><?php endif; ?></span><span class="bond-over" data-bond-over role="status"></span></td>
      </tr>
<?php endfor; ?>
    </tbody>
  </table>
  </div>
  <p class="bond-total" data-bond-total role="status" hidden></p>
<?php if ($rows < \CW\Ui\Controller\BondController::FORM_LINES_MAX): ?>
  <p class="bond-more" data-bond-more><button type="submit" class="btn ghost sm" name="action" value="more" formnovalidate><?= $word('BOND', 'more_lines') ?></button> <span class="muted"><?= $word('BOND', 'more_lines_hint') ?></span></p>
<?php endif; ?>
  <fieldset class="doc-grid bond-words-two">
    <legend class="visually-hidden"><?= $word('BOND', 'facts') ?></legend>
<?php if ($why): ?>
    <label><?= $word('BOND', 'reason') ?> <input type="text" name="reason" value="<?= $e($typed['reason'] ?? '') ?>" maxlength="500" autocomplete="off"<?php if ($focus === 'reason'): ?> autofocus<?php endif; ?>>
      <span class="hint"><?= $word('BOND', $canCorrect ? 'second_put_in_hint' : 'second_put_in_theirs') ?></span>
    </label>
<?php endif; ?>
    <label><?= $word('BOND', 'note') ?> <input type="text" name="note" value="<?= $e($typed['note'] ?? '') ?>" maxlength="255" autocomplete="off" placeholder="<?= $word('BOND', 'optional') ?>"></label>
  </fieldset>
  <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'save_' . $kind) ?></button></p>
</form>
</section>
<?php endif; ?>
<?php endif; ?>
