<?php
// Bond > Counts (CW-1279; PLAN s4, R3-7; the owner, 18 Dec 2026: "the stock on the other warehouse count never should be worng"; docs/
// decisions.md BW30): ONE place per sheet. "+ New count" (bond.record): pick a place; opening the sheet freezes it (nothing goes in or out of
// it until the sheet is made final or stopped). The sheets, open ones first: the number (it opens the sheet), the place, who, the differences.
// A blind count (BW30, fix round 2 #16): the place list says no figure of what a place holds.
// One way in (LOOK-4, BW66): "+ New bond count" in the head opens the form; it opens by itself only for a refused form (its error above it). CW-1306
// (docs/decisions.md BE17): with the script the closed form draws no bar of its own ("Count a place" under "+ New bond count" were two ways to the
// same form); without it the bar stays, the head's button leads to it.
?>
<?= $head(\CW\Ui\Words::MENU['bond_counts']) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<?php if ($canRecord): ?>
<details class="fold new-order drawer bond-by-head" id="new"<?php if ($error !== null): ?> open<?php endif; ?>>
  <summary><?= $word('BOND', 'new_count') ?></summary>
  <form class="record bond-count-new" method="post" action="<?= $u('/ui/bond/counts') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
    <p class="hint"><?= $word('BOND', 'count_open_hint') ?></p>
    <label><?= $word('BOND', 'col_place') ?>
      <select name="place" required>
        <option value=""><?= $word('BOND', 'choose') ?></option>
<?php foreach ($places as $p): ?>
        <option value="<?= $e($p['code']) ?>"<?php if (($typed['place'] ?? '') === $p['code']): ?> selected<?php endif; ?>><?= $e($p['code'] . ($p['name'] !== $p['code'] ? ' ' . $p['name'] : '')) ?></option>
<?php endforeach; ?>
      </select>
    </label>
    <label><?= $word('BOND', 'note') ?> <input type="text" name="note" value="<?= $e($typed['note'] ?? '') ?>" maxlength="255" autocomplete="off" placeholder="<?= $word('BOND', 'optional') ?>"></label>
    <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'count_open') ?></button></p>
  </form>
</details>
<?php endif; ?>
<?php if ($rows === []): ?>
<?= $empty(\CW\Ui\Words::BOND['none_count'], '') ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list board bond-counts">
  <thead>
    <tr>
      <th scope="col"><?= $word('BOND', 'col_record') ?></th>
      <th scope="col"><?= $word('BOND', 'col_place') ?></th>
      <th scope="col"><?= $word('BOND', 'col_state') ?></th>
      <th scope="col"><?= $word('BOND', 'col_who') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_differences') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr>
      <th scope="row" class="c-head"><a class="o-name row-link" href="<?= $u('/ui/bond/counts/' . $r['id']) ?>"><?= $e($r['number']) ?></a><span class="o-sub"><?= $when($r['at']) ?></span></th>
      <td data-label="<?= $word('BOND', 'col_place') ?>"><code><?= $e((string) $r['place']) ?></code></td>
<?php $state = $r['status'] === 'posted' ? 'final' : $r['status']; ?>
      <td data-label="<?= $word('BOND', 'col_state') ?>"><?= $chip(\CW\Ui\Words::tone('BOND_STATUS', $state), \CW\Ui\Words::of('BOND_STATUS', $state)) ?></td>
      <td data-label="<?= $word('BOND', 'col_who') ?>"><?= $e($r['who']) ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_differences') ?>"><?php if ($r['status'] === 'posted'): ?><?= $n($r['differences']) ?><?php endif; ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>
