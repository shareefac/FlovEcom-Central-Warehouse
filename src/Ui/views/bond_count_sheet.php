<?php
// An open count sheet of one place (CW-1279; PLAN s4, R3-7; docs/decisions.md BW30): the place is frozen until this sheet is posted or
// abandoned. Each item the place holds is a line (type what is there, 0 if none); the empty lines below are for an admitted item found there.
// What the place should hold is NOT shown while counting; a line that differs comes back with what was there and a box for its reason (a
// difference needs one). Posting sets the place to what was counted; the difference is booked at the bond only. Abandon: with a reason.
// Fix round 2 (#16, BW57): "was there" shows only when the service judged a COMPLETE count and found a difference with no reason ($reveal),
// and only on the lines whose count differs; a sheet sent back for anything else keeps every typed line and shows no expected figure.
// The look round (LOOK-5, docs/decisions.md BW65): the house's lines form, as the record forms: as wide as the page, a doc-lines table, the
// counted boxes short numbers under their right heading, each Reason box the rest of its line (its hint whole, inside the table).
// CW-1306 (docs/decisions.md BE1, BE9): an item found there is picked from the dropdown with the search bar (the allowed items, NO figure: a blind
// count); Enter in a counted box goes to the next one and never posts the sheet (data-bond-next).
$typedLines = $typed['lines'] ?? [];
$products = \CW\Ui\Html::url('/ui/bond/choices/products', ['kind' => 'count']);
$reveal = (bool) ($reveal ?? false);
$held = [];
foreach ($heldNow as $h) {
    $held[(string) ($names[$h['sku_id']] ?? '')] = $h['qty'];
}
$rows = [];
$i = 0;
foreach ($heldNow as $h) {
    $i++;
    $rows[$i] = ['item' => (string) ($names[$h['sku_id']] ?? ''), 'fixed' => true];
}
$extra = max(3, count($typedLines) - $i);
for ($k = 0; $k < $extra; $k++) {
    $i++;
    $rows[$i] = ['item' => '', 'fixed' => false];
}
$differs = static function (string $item, string $counted) use ($held): bool {
    return $item !== '' && preg_match('/^\d{1,7}$/D', $counted) === 1 && (int) $counted !== ($held[$item] ?? 0);
};
// CW-1306 (BE23): a fresh sheet starts in its first Counted box; a place that should hold nothing, on the first item found. BE28: a sheet that came back starts
// where the answer is needed ($focus, the box's name; an item the sheet names itself has no box: its count).
$start = $typedLines === [] ? 'item_1' : (string) ($focus ?? '');
$checked = false;
if ($reveal) {
    foreach ($rows as $n2 => $r) {
        $t = $typedLines[$n2] ?? null;
        if ($t !== null && $differs($r['fixed'] ? $r['item'] : (string) $t['item'], (string) $t['counted'])) {
            $checked = true;
        }
    }
}
?>
<?php if ($canRecord): ?>
<section class="doc-lines-box" aria-label="<?= $word('BOND', 'lines') ?>">
<?= $partial('bond_words') ?>
<form class="record stock-lines bond-count-sheet" method="post" action="<?= $u('/ui/bond/counts/' . $rec['id'] . '/post') ?>" data-unsaved="1" data-unsaved-text="<?= $word('DOC', 'unsaved') ?>">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="version" value="<?= $e($rec['version']) ?>">
  <input type="hidden" name="rows" value="<?= $e($i) ?>">
  <datalist id="bond-items">
<?php foreach ($admitted as $a): ?>
    <option value="<?= $e(trim($a['code'] . ' ' . $a['name'])) ?>"></option>
<?php endforeach; ?>
  </datalist>
  <p class="note"><?= $word('BOND', 'count_sheet_hint') ?></p>
  <div class="table-wrap">
  <table class="stack doc-lines kg-view bond-lines bond-count-table">
    <thead>
      <tr>
        <th scope="col"><?= $word('BOND', 'col_item') ?></th>
<?php if ($checked): ?>
        <th scope="col" class="num"><?= $word('BOND', 'col_was') ?></th>
<?php endif; ?>
        <th scope="col" class="num"><?= $word('BOND', 'col_counted') ?></th>
        <th scope="col"><?= $word('BOND', 'reason') ?></th>
      </tr>
    </thead>
    <tbody>
<?php foreach ($rows as $n2 => $r): ?>
<?php $t = $typedLines[$n2] ?? ['item' => $r['item'], 'counted' => '', 'reason' => '']; $item = $r['fixed'] ? $r['item'] : (string) $t['item']; $was = $held[$item] ?? 0; $show = $checked && $differs($item, (string) $t['counted']); ?>
      <tr>
        <th scope="row"><?php if ($r['fixed']): ?><?= $e($item) ?><input type="hidden" name="item_<?= $e($n2) ?>" value="<?= $e($item) ?>"><?php else: ?><input type="text" name="item_<?= $e($n2) ?>" list="bond-items" value="<?= $e($item) ?>" maxlength="160" autocomplete="off" placeholder="<?= $word('BOND', 'found_item') ?>" aria-label="<?= $say('BOND', 'item_line', $n2) ?>" data-bond-pick="product" data-url="<?= $e($products) ?>"<?php if ($start === 'item_' . $n2): ?> autofocus<?php endif; ?>><?php endif; ?></th>
<?php if ($checked): ?>
        <td class="num" data-label="<?= $word('BOND', 'col_was') ?>"><?php if ($show): ?><?= $n($was) ?><?php endif; ?></td>
<?php endif; ?>
        <td class="num" data-label="<?= $word('BOND', 'col_counted') ?>"><input type="text" name="counted_<?= $e($n2) ?>" value="<?= $e((string) $t['counted']) ?>" class="short" inputmode="numeric" maxlength="20" autocomplete="off" aria-label="<?= $say('BOND', 'counted_line', $n2) ?>" data-bond-next<?php if ($start === 'counted_' . $n2 || ($r['fixed'] && $start === 'item_' . $n2)): ?> autofocus<?php endif; ?>></td>
        <td data-label="<?= $word('BOND', 'reason') ?>"><input type="text" name="reason_<?= $e($n2) ?>" value="<?= $e((string) $t['reason']) ?>" maxlength="500" autocomplete="off" placeholder="<?= $word('BOND', 'reason_if_different') ?>" aria-label="<?= $say('BOND', 'reason_line', $n2) ?>"<?php if ($start === 'reason_' . $n2): ?> autofocus<?php endif; ?>></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'count_post') ?></button></p>
</form>
</section>
<details class="fold bond-abandon"<?php if (isset($typed['abandon_reason'])): ?> open<?php endif; ?>>
  <summary><?= $word('BOND', 'count_abandon') ?></summary>
  <form class="record" method="post" action="<?= $u('/ui/bond/counts/' . $rec['id'] . '/abandon') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="version" value="<?= $e($rec['version']) ?>">
    <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e((string) ($typed['abandon_reason'] ?? '')) ?></textarea></label>
    <p class="actions"><button type="submit" class="btn"><?= $word('BOND', 'count_abandon_button') ?></button></p>
  </form>
</details>
<?php else: ?>
<p class="note"><?= $word('BOND', 'count_open_look') ?></p>
<?php endif; ?>
