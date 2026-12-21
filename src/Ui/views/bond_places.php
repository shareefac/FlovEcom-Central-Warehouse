<?php
// Bond > Set-up > Places (CW-1279; PLAN s8; the owner, 18 Dec 2026: "B3-02 or B3-02-01 if thre iss spot", rows A..H, "adding another row would
// be a single add another row button"; docs/decisions.md BW3, BW29): every place by row: its code, name, what it holds, on or off, being
// counted. The stock controller (bond.setup) adds a row (its shelves and levels in one go), a shelf, a level, renames a place, switches it
// off (only when empty) or on, splits a level into spots (its stock moves to spot 01) and adds a spot; each change with its reason. Labels:
// tick places (or take a whole row), choose how many a page, and get the PDF (big code, the name under it).
$byRow = [];
foreach ($places as $p) {
    $byRow[$p['code'][0]][] = $p;
}
$free = array_values(array_filter($letters, static fn (array $l): bool => !$l['used']));
?>
<?= $head(\CW\Ui\Words::SEGMENT['bond_places']) ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<?php if ($bond === null): ?>
<?php if ($canSetup): ?>
<section class="card bond-make" aria-label="<?= $word('BOND', 'make_bond') ?>">
  <h2><?= $word('BOND', 'make_bond') ?></h2>
  <form class="record" method="post" action="<?= $u('/ui/bond/places') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
    <input type="hidden" name="do" value="warehouse">
    <p class="hint"><?= $word('BOND', 'make_bond_hint') ?></p>
    <label><?= $word('BOND', 'bond_code') ?> <input type="text" name="code" value="<?= $e($typed['code'] ?? 'BOND') ?>" maxlength="32" required autocomplete="off"></label>
    <label><?= $word('BOND', 'bond_name') ?> <input type="text" name="name" value="<?= $e($typed['name'] ?? '') ?>" maxlength="100" required autocomplete="off"></label>
    <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e(($typed['do'] ?? '') === 'warehouse' ? $typed['reason'] : '') ?></textarea></label>
    <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'make_bond_button') ?></button></p>
  </form>
</section>
<?php else: ?>
<?= $partial('bond_none') ?>
<?php endif; ?>
<?php else: ?>
<?php if ($canSetup && $free !== []): ?>
<details class="fold new-order drawer" id="new"<?php if (($typed['do'] ?? '') === 'row' || $places === []): ?> open<?php endif; ?>>
  <summary><?= $word('BOND', 'add_row') ?></summary>
  <form class="record bond-row-new" method="post" action="<?= $u('/ui/bond/places') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
    <input type="hidden" name="do" value="row">
    <p class="hint"><?= $word('BOND', 'add_row_hint') ?></p>
    <label><?= $word('BOND', 'row') ?>
      <select name="letter">
<?php foreach ($free as $l): ?>
        <option value="<?= $e($l['letter']) ?>"<?php if (($typed['letter'] ?? '') === $l['letter']): ?> selected<?php endif; ?>><?= $e($l['letter']) ?></option>
<?php endforeach; ?>
      </select>
    </label>
    <label><?= $word('BOND', 'shelves') ?> <input type="number" name="shelves" min="1" max="<?= $e(\CW\Bond\BondService::SHELVES_MAX) ?>" value="<?= $e($typed['shelves'] ?? '3') ?>" required></label>
    <label><?= $word('BOND', 'levels') ?> <input type="number" name="levels" min="1" max="<?= $e(\CW\Bond\BondService::LEVELS_MAX) ?>" value="<?= $e($typed['levels'] ?? '2') ?>" required></label>
    <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e(($typed['do'] ?? '') === 'row' ? $typed['reason'] : '') ?></textarea></label>
    <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'add_row_button') ?></button></p>
  </form>
</details>
<?php endif; ?>
<?php if ($places === []): ?>
<?= $empty(\CW\Ui\Words::BOND['no_places'], $canSetup ? \CW\Ui\Words::BOND['no_places_text'] : '') ?>
<?php else: ?>
<form class="toolbar bond-labels" id="labels-form" method="get" action="<?= $u('/ui/bond/places/labels.pdf') ?>" aria-label="<?= $word('BOND', 'labels') ?>">
  <label><?= $word('BOND', 'labels_per_page') ?>
    <select name="per">
<?php foreach ($perPage as $pp): ?>
      <option value="<?= $e($pp) ?>"<?php if ($pp === 4): ?> selected<?php endif; ?>><?= $e($pp) ?></option>
<?php endforeach; ?>
    </select>
  </label>
  <button type="submit" class="btn"><?= $word('BOND', 'labels_ticked') ?></button>
</form>
<?php foreach ($byRow as $letter => $list): ?>
<section class="card bond-row" aria-label="<?= $say('BOND', 'row_n', (string) $letter) ?>">
  <h2><?= $say('BOND', 'row_n', (string) $letter) ?> <a class="btn ghost sm" href="<?= $u('/ui/bond/places/labels.pdf', ['row' => (string) $letter, 'per' => '4']) ?>"><?= $word('BOND', 'labels_row') ?></a></h2>
  <div class="table-wrap">
  <table class="stack list bond-places-table">
    <thead>
      <tr>
        <th scope="col"><span class="visually-hidden"><?= $word('BOND', 'labels') ?></span></th>
        <th scope="col"><?= $word('BOND', 'col_place') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_units') ?></th>
        <th scope="col"><?= $word('BOND', 'col_state') ?></th>
<?php if ($canSetup): ?>
        <th scope="col"><span class="visually-hidden"><?= $word('BOND', 'change') ?></span></th>
<?php endif; ?>
      </tr>
    </thead>
    <tbody>
<?php foreach ($list as $p): ?>
<?php $level = $p['parent_id'] === null; $mine = (int) ($typed['place'] ?? 0) === $p['id']; ?>
      <tr id="place-<?= $e($p['id']) ?>"<?php if (!$p['is_active']): ?> class="off"<?php endif; ?>>
        <td><input type="checkbox" name="place[]" value="<?= $e($p['id']) ?>" form="labels-form" aria-label="<?= $say('BOND', 'label_for', $p['code']) ?>"></td>
        <th scope="row"><?php if (!$level): ?><span class="muted" aria-hidden="true">&#8627; </span><?php endif; ?><code><?= $e($p['code']) ?></code><?php if ($p['name'] !== $p['code']): ?><span class="o-sub"><?= $e($p['name']) ?></span><?php endif; ?></th>
        <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $n($p['units']) ?><?php if ($p['spots'] > 0): ?><span class="o-sub"><?= $say('BOND', 'spots_n', $p['spots']) ?></span><?php endif; ?></td>
        <td data-label="<?= $word('BOND', 'col_state') ?>"><?php if ($p['counting'] !== null): ?><a href="<?= $u('/ui/bond/counts/' . $p['counting']) ?>"><?= $word('BOND', 'being_counted') ?></a><?php elseif ($p['is_active']): ?><?= $word('BOND', 'place_on') ?><?php else: ?><?= $word('BOND', 'place_off') ?><?php endif; ?></td>
<?php if ($canSetup): ?>
        <td>
          <details class="fold"<?php if ($mine): ?> open<?php endif; ?>>
            <summary><?= $word('BOND', 'change') ?><span class="visually-hidden">: <?= $e($p['code']) ?></span></summary>
            <form class="record" method="post" action="<?= $u('/ui/bond/places') ?>">
              <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
              <input type="hidden" name="place" value="<?= $e($p['id']) ?>">
              <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
              <label><?= $word('BOND', 'what') ?>
                <select name="do">
                  <option value="rename"><?= $word('BOND', 'do_rename') ?></option>
<?php if ($p['is_active']): ?>
                  <option value="off"><?= $word('BOND', 'do_off') ?></option>
<?php else: ?>
                  <option value="on"><?= $word('BOND', 'do_on') ?></option>
<?php endif; ?>
<?php if ($level && $p['spots'] === 0): ?>
                  <option value="split"><?= $word('BOND', 'do_split') ?></option>
<?php elseif ($level): ?>
                  <option value="spot"><?= $word('BOND', 'do_spot') ?></option>
<?php endif; ?>
                </select>
              </label>
              <label><?= $word('BOND', 'new_name') ?> <input type="text" name="name" value="<?= $e($mine ? (string) ($typed['name'] ?? '') : $p['name']) ?>" maxlength="100" autocomplete="off"></label>
<?php if ($level && $p['spots'] === 0): ?>
              <label><?= $word('BOND', 'spots') ?> <input type="number" name="spots" min="2" max="<?= $e(\CW\Bond\BondService::LEVELS_MAX) ?>" value="<?= $e($mine ? (string) ($typed['spots'] ?? '') : '') ?>"></label>
<?php endif; ?>
              <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e($mine ? (string) ($typed['reason'] ?? '') : '') ?></textarea></label>
              <p class="hint"><?= $word('BOND', 'change_hint') ?></p>
              <p class="actions"><button type="submit" class="btn"><?= $word('BOND', 'change_button') ?></button></p>
            </form>
          </details>
        </td>
<?php endif; ?>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php if ($canSetup): ?>
  <details class="fold">
    <summary><?= $say('BOND', 'grow_row', (string) $letter) ?></summary>
    <form class="record" method="post" action="<?= $u('/ui/bond/places') ?>">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
      <input type="hidden" name="letter" value="<?= $e($letter) ?>">
      <label><?= $word('BOND', 'what') ?>
        <select name="do">
          <option value="shelf"><?= $word('BOND', 'do_shelf') ?></option>
          <option value="level"><?= $word('BOND', 'do_level') ?></option>
        </select>
      </label>
      <label><?= $word('BOND', 'levels') ?> <input type="number" name="levels" min="1" max="<?= $e(\CW\Bond\BondService::LEVELS_MAX) ?>" value="2"></label>
      <label><?= $word('BOND', 'shelf') ?> <input type="number" name="shelf" min="1" max="<?= $e(\CW\Bond\BondService::SHELVES_MAX) ?>" value="1"></label>
      <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required></textarea></label>
      <p class="hint"><?= $word('BOND', 'grow_hint') ?></p>
      <p class="actions"><button type="submit" class="btn"><?= $word('BOND', 'change_button') ?></button></p>
    </form>
  </details>
<?php endif; ?>
</section>
<?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>
