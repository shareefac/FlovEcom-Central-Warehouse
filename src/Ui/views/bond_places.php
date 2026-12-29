<?php
// Bond > Set-up > Places (CW-1279; PLAN s8; docs/decisions.md BW3, BW29; CW-1283, BW68-BW72: the owner's names of 20-21 Dec 2026, "Yes change
// it"): every place by BAY, in the walking order (bay A first on the left inside the door, along the left side and back down the right: A, B ...
// Z, then AA, AB ...; in each bay its levels from the floor, A1, A2 ..., each followed by its lines A1-1, A1-2 ... left to right): its code,
// what it is (level, floor, line), its name, what it holds, on or off, being counted. The stock controller (bond.setup) adds a bay (its levels,
// and the lines on each when known, in one go), the next level of a bay, splits a level into lines (its stock moves to line 1) or adds a line,
// renames a place, switches it off (only when empty) or on; each change with its reason. Labels: tick places (or take a whole bay), choose how
// many a page, and get the PDF (big code, the name under it), in the walking order. Round 2 (the Codex final review): each form that adds has its
// own key (L1: two adds from one page both add); a bay taken meanwhile comes back with no bay chosen (M8); a refused change of a place comes
// back with that change chosen (L2).
// CW-1306 (docs/decisions.md BE16): the labels' choice and its button on one line; the tick box right beside its place; each place says what is on it
// (the two items with the most units, then "and 2 more"); a level split into lines shows the sum of its lines, not its own 0.
// CW-1306/1308 (BE27): a place that can be counted leads to the new count with it chosen (bond.record).
// Fix round (BE26): a bay's labels are a button of the labels' form: on the sheet chosen there (CW-1312); whatever is ticked, only the bay.
// CW-1329 (BW74): many labels at once. app.js makes a box in each bay's head, "Tick all places" and "Untick all", from the words here, and sends the
// ticks as one short field; "tick all" leaves a level split into lines to a hand (data-hand). Without the script the page is as it was.
$levelWord = static fn (array $p): string => $p['parent_id'] === null
    ? \CW\Ui\Words::say('BOND', $p['level_no'] === 1 ? 'level_floor' : 'level_name', $p['code'])
    : \CW\Ui\Words::say('BOND', 'line_name', $p['code']);
$typedDo = (string) ($typed['do'] ?? '');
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
    <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e($typedDo === 'warehouse' ? $typed['reason'] : '') ?></textarea></label>
    <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'make_bond_button') ?></button></p>
  </form>
</section>
<?php else: ?>
<?= $partial('bond_none') ?>
<?php endif; ?>
<?php else: ?>
<p class="hint bond-names"><?= $word('BOND', 'names_hint') ?></p>
<?php if ($canSetup && $free !== []): ?>
<details class="fold new-order drawer" id="new"<?php if ($typedDo === 'bay' || $places === []): ?> open<?php endif; ?>>
  <summary><?= $word('BOND', 'add_bay') ?></summary>
  <form class="record bond-bay-new" method="post" action="<?= $u('/ui/bond/places') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="form_key" value="<?= $e(\CW\Ui\FormOnce::newKey()) ?>">
    <input type="hidden" name="do" value="bay">
    <p class="hint"><?= $word('BOND', 'add_bay_hint') ?></p>
    <label><?= $word('BOND', 'bay') ?>
      <select name="bay" required>
<?php if ($nextBay === null): ?>
        <option value="" selected disabled><?= $e((string) ($askedNote ?? \CW\Ui\Words::BOND['bay_choose'])) ?></option>
<?php endif; ?>
<?php foreach ($free as $b): ?>
        <option value="<?= $e($b) ?>"<?php if ($b === $nextBay): ?> selected<?php endif; ?>><?= $e($b) ?></option>
<?php endforeach; ?>
      </select>
    </label>
    <label><?= $word('BOND', 'levels') ?> <input type="number" name="levels" min="1" max="<?= $e(\CW\Bond\BondService::LEVELS_MAX) ?>" value="<?= $e($typedDo === 'bay' ? (string) ($typed['levels'] ?? '') : '2') ?>" required></label>
    <label><?= $word('BOND', 'lines_each') ?> <input type="number" name="lines" min="0" max="<?= $e(\CW\Bond\BondService::LINES_MAX) ?>" value="<?= $e($typedDo === 'bay' ? (string) ($typed['lines'] ?? '') : '0') ?>" required></label>
    <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e($typedDo === 'bay' ? (string) ($typed['reason'] ?? '') : '') ?></textarea></label>
    <p class="actions"><button type="submit" class="btn primary"><?= $word('BOND', 'add_bay_button') ?></button></p>
  </form>
</details>
<?php endif; ?>
<?php if ($places === []): ?>
<?= $empty(\CW\Ui\Words::BOND['no_places'], $canSetup ? \CW\Ui\Words::BOND['no_places_text'] : '') ?>
<?php else: ?>
<form class="toolbar bond-find bond-labels" id="labels-form" method="get" action="<?= $u('/ui/bond/places/labels.pdf') ?>" aria-label="<?= $word('BOND', 'labels') ?>" data-tick-all="<?= $word('BOND', 'labels_tick_all') ?>" data-untick-all="<?= $word('BOND', 'labels_untick_all') ?>" data-tick-note="<?= $word('BOND', 'labels_tick_note') ?>">
  <label class="bond-date bond-sheet"><?= $word('BOND', 'labels_sheet') ?>
    <select name="per">
      <optgroup label="<?= $word('BOND', 'labels_stickers') ?>">
<?php foreach ($sheets as $sheet): ?>
        <option value="<?= $e($sheet) ?>" data-stickers<?php if ($labels['per'] === $sheet): ?> selected<?php endif; ?>><?= $e(\CW\Ui\Words::BOND_STICKERS[$sheet]) ?></option>
<?php endforeach; ?>
      </optgroup>
      <optgroup label="<?= $word('BOND', 'labels_paper') ?>">
<?php foreach ($perPage as $pp): ?>
        <option value="<?= $e($pp) ?>"<?php if ($labels['per'] === (string) $pp): ?> selected<?php endif; ?>><?= $say('BOND', 'labels_a_page', $pp) ?></option>
<?php endforeach; ?>
      </optgroup>
    </select>
  </label>
  <label class="bond-date bond-first"><?= $word('BOND', 'labels_first') ?> <input type="text" name="first" value="<?= $e($labels['first']) ?>" inputmode="numeric" autocomplete="off" aria-describedby="labels-hint"></label>
<?php if ($labels['bay'] !== ''): // a bay's labels were asked for and refused: the same bay again, first, so that Enter sends it too ?>
  <button type="submit" class="btn" name="bay" value="<?= $e($labels['bay']) ?>"><?= $say('BOND', 'labels_of_bay', $labels['bay']) ?></button>
<?php endif; ?>
  <button type="submit" class="btn<?php if ($labels['bay'] !== ''): ?> ghost<?php endif; ?>" data-ticked-n="<?= $word('BOND', 'labels_ticked_n') ?>"><?= $word('BOND', 'labels_ticked') ?></button>
  <p class="hint bond-first" id="labels-hint"><?= $word('BOND', 'labels_hint') ?></p>
</form>
<?php foreach ($bays as $bay): ?>
<?php $letters = $bay['bay']; ?>
<section class="card bond-bay" id="bay-<?= $e($letters) ?>" aria-label="<?= $say('BOND', 'bay_n', $letters) ?>">
  <h2><?= $say('BOND', 'bay_n', $letters) ?> <button type="submit" class="btn ghost sm" form="labels-form" name="bay" value="<?= $e($letters) ?>"><?= $word('BOND', 'labels_bay') ?></button></h2>
  <div class="table-wrap">
  <table class="stack list bond-places-table">
    <thead>
      <tr>
        <th scope="col" class="c-tick" data-tick-bay="<?= $say('BOND', 'labels_tick_bay', $letters) ?>"><span class="visually-hidden"><?= $word('BOND', 'labels') ?></span></th>
        <th scope="col" class="c-at"><?= $word('BOND', 'col_place') ?></th>
        <th scope="col"><?= $word('BOND', 'col_has') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_units') ?></th>
        <th scope="col" class="c-state"><?= $word('BOND', 'col_state') ?></th>
<?php if ($canSetup): ?>
        <th scope="col" class="bond-do"><span class="visually-hidden"><?= $word('BOND', 'change') ?></span></th>
<?php endif; ?>
      </tr>
    </thead>
    <tbody>
<?php foreach ($bay['places'] as $p): ?>
<?php $level = $p['parent_id'] === null; $mine = (int) ($typed['place'] ?? 0) === $p['id']; $what = $levelWord($p); ?>
      <tr id="place-<?= $e($p['id']) ?>"<?php if (!$p['is_active']): ?> class="off"<?php endif; ?>>
        <td class="c-tick"><input type="checkbox" name="place[]" value="<?= $e($p['id']) ?>" form="labels-form"<?php if ($p['lines'] > 0): ?> data-hand<?php endif; ?><?php if (in_array($p['id'], $labels['ticked'], true)): ?> checked<?php endif; ?> aria-label="<?= $say('BOND', 'label_for', $what) ?>"></td>
        <th scope="row" class="c-at"><?php if (!$level): ?><span class="muted" aria-hidden="true">&#8627; </span><?php endif; ?><code><?= $e($p['code']) ?></code><span class="o-sub"><?= $e($what) ?><?php if ($p['name'] !== $p['code']): ?> &middot; <?= $e($p['name']) ?><?php endif; ?></span></th>
        <td data-label="<?= $word('BOND', 'col_has') ?>"><?php if ($p['has']['items'] !== []): ?><ul class="plain bond-names-list"><?php foreach ($p['has']['items'] as $h): ?><li><?= $e($h['name']) ?><?php if (count($p['has']['items']) + $p['has']['more'] > 1): ?> <span class="muted"><?= $n($h['units']) ?></span><?php endif; ?></li><?php endforeach; ?><?php if ($p['has']['more'] > 0): ?><li class="muted"><?= $say('BOND', 'more_items', $p['has']['more']) ?></li><?php endif; ?></ul><?php elseif ($p['units_all'] === 0): ?><span class="muted"><?= $word('BOND', 'place_empty') ?></span><?php elseif ($p['lines'] > 0): ?><span class="muted"><?= $word('BOND', 'see_lines') ?></span><?php endif; ?></td>
        <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $n($p['units_all']) ?><?php if ($p['lines'] > 0): ?><span class="o-sub"><?= $say('BOND', 'place_lines_n', $p['lines']) ?></span><?php endif; ?></td>
        <td class="c-state" data-label="<?= $word('BOND', 'col_state') ?>"><?php if ($p['counting'] !== null): ?><a href="<?= $u('/ui/bond/counts/' . $p['counting']) ?>"><?= $word('BOND', 'being_counted') ?></a><?php elseif ($p['is_active']): ?><?= $word('BOND', 'place_on') ?><?php else: ?><?= $word('BOND', 'place_off') ?><?php endif; ?><?php if ($canRecord && $p['can_count']): ?><span class="o-sub"><a class="bond-count-it" href="<?= $u('/ui/bond/counts', ['place' => $p['code']]) ?>#new"><?= $word('BOND', 'count_place') ?><span class="visually-hidden">: <?= $e($p['code']) ?></span></a></span><?php endif; ?></td>
<?php if ($canSetup): ?>
        <td class="bond-do">
          <details class="fold drawer bond-fix"<?php if ($mine): ?> open<?php endif; ?>>
            <summary><?= $word('BOND', 'change') ?><span class="visually-hidden">: <?= $e($what) ?></span></summary>
            <form class="record" method="post" action="<?= $u('/ui/bond/places') ?>">
              <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
              <input type="hidden" name="place" value="<?= $e($p['id']) ?>">
              <h2><?= $e($what) ?><?php if ($p['name'] !== $p['code']): ?><span class="o-sub"><?= $e($p['name']) ?></span><?php endif; ?></h2>
              <input type="hidden" name="form_key" value="<?= $e(\CW\Ui\FormOnce::newKey()) ?>">
              <label><?= $word('BOND', 'what') ?>
                <select name="do">
                  <option value="rename"><?= $word('BOND', 'do_rename') ?></option>
<?php if ($p['is_active']): ?>
                  <option value="off"<?php if ($mine && $typedDo === 'off'): ?> selected<?php endif; ?>><?= $word('BOND', 'do_off') ?></option>
<?php else: ?>
                  <option value="on"<?php if ($mine && $typedDo === 'on'): ?> selected<?php endif; ?>><?= $word('BOND', 'do_on') ?></option>
<?php endif; ?>
<?php if ($level && $p['lines'] === 0): ?>
                  <option value="split"<?php if ($mine && $typedDo === 'split'): ?> selected<?php endif; ?>><?= $word('BOND', 'do_split') ?></option>
<?php elseif ($level): ?>
                  <option value="line"<?php if ($mine && $typedDo === 'line'): ?> selected<?php endif; ?>><?= $word('BOND', 'do_line') ?></option>
<?php endif; ?>
                </select>
              </label>
              <label><?= $word('BOND', 'new_name') ?> <input type="text" name="name" value="<?= $e($mine ? (string) ($typed['name'] ?? '') : $p['name']) ?>" maxlength="100" autocomplete="off"></label>
<?php if ($level && $p['lines'] === 0): ?>
              <label><?= $word('BOND', 'split_lines') ?> <input type="number" name="lines" min="2" max="<?= $e(\CW\Bond\BondService::LINES_MAX) ?>" value="<?= $e($mine ? (string) ($typed['lines'] ?? '') : '') ?>"></label>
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
<?php if ($canSetup && $bay['next'] !== null): ?>
  <details class="fold"<?php if ($typedDo === 'level' && strtoupper((string) ($typed['bay'] ?? '')) === $letters): ?> open<?php endif; ?>>
    <summary><?= $say('BOND', 'grow_bay', $letters) ?></summary>
    <form class="record" method="post" action="<?= $u('/ui/bond/places') ?>">
      <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
      <input type="hidden" name="form_key" value="<?= $e(\CW\Ui\FormOnce::newKey()) ?>">
      <input type="hidden" name="do" value="level">
      <input type="hidden" name="bay" value="<?= $e($letters) ?>">
      <p class="hint"><?= $say('BOND', 'grow_hint', $bay['next']) ?></p>
      <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e($typedDo === 'level' && strtoupper((string) ($typed['bay'] ?? '')) === $letters ? (string) ($typed['reason'] ?? '') : '') ?></textarea></label>
      <p class="actions"><button type="submit" class="btn"><?= $say('BOND', 'add_level_button', $bay['next']) ?></button></p>
    </form>
  </details>
<?php elseif ($canSetup): ?>
  <p class="hint"><?= $say('BOND', 'bay_full_note', $letters, \CW\Bond\BondService::LEVELS_MAX) ?></p>
<?php endif; ?>
</section>
<?php endforeach; ?>
<?php endif; ?>
<?php endif; ?>
