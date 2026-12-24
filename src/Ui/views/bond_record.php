<?php
// One bond record (CW-1279; PLAN s4, s9; docs/decisions.md BW27): its number, kind and state, who and when; its lines as posted (the
// snapshot: ml, duty, trial) and, for a put-in, take-out or move line, what was put right since (its corrections, each a record of its own).
// The stock controller (bond.correct) puts a line right from here: the right number and a reason (CW-1306, BE22; one record per form). A count: open, the sheet to fill
// in (each item the place holds, and lines for items found; a difference needs a reason); posted, what was there, what was counted, the
// difference and its reason, who decided; abandoned, why. Nothing is ever edited or deleted.
// The look round (LOOK-1, LOOK-3; docs/decisions.md BW65): a line's ml and duty are one cell style: the figure, or the muted word in its place
// ("Not known", the ml's alike); the duty's state is the small line under a figure only; "Put line N right" is the house fold.
// CW-1306 (docs/decisions.md BE10, BE15): beside a put-in, take-out or move just saved "Another ..." (the next box); a line is put right from the
// small "Correct" at its own end (the house's drawer: the same form), not from a bar under every line.
$kind = $rec['kind'];
$open = $kind === 'count' && $rec['status'] === 'open';
$takeOut = $kind === 'take_out';
$isCount = $kind === 'count';
$state = $isCount && $rec['status'] === 'posted' ? 'final' : $rec['status']; // CW-1306/1308 (BE27): the word of the warehouse's own counts
$back = [$listPath, $kind === 'correction' ? \CW\Ui\Words::SEGMENT['bond_journal'] : \CW\Ui\Words::MENU[\CW\Ui\Controller\BondController::entry($kind)]];
$mistakes = in_array($kind, ['put_in', 'take_out', 'move'], true) && $rec['status'] === 'posted';
$correct = $canCorrect && $mistakes;
$ask = $canRecord && !$canCorrect && $mistakes; // CW-1306 (BE22): who records but may not put a line right is told who can
$side = $another === null ? null : $partial('bond_new', ['href' => $another, 'label' => \CW\Ui\Words::BOND['another_' . $kind], 'plus' => true]);
?>
<?= $head($rec['number'], side: $side, back: $back, chips: $chip(\CW\Ui\Words::tone('BOND_STATUS', $state), \CW\Ui\Words::of('BOND_STATUS', $state))) ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<section class="card bond-facts" aria-label="<?= $word('BOND', 'facts') ?>">
  <dl class="kv">
    <div><dt><?= $word('BOND', 'kind') ?></dt><dd><?= $word('BOND_KIND', $kind) ?><?php if ($rec['release_list']): ?> &middot; <?= $word('BOND', 'from_release') ?><?php endif; ?></dd></div>
<?php if ($rec['place'] !== null): ?>
    <div><dt><?= $word('BOND', 'col_place') ?></dt><dd><code><?= $e($rec['place']) ?></code><?php if ($rec['place_name'] !== $rec['place']): ?> <?= $e((string) $rec['place_name']) ?><?php endif; ?></dd></div>
<?php endif; ?>
    <div><dt><?= $word('BOND', $isCount ? 'opened' : 'made') ?></dt><dd><?= $when($rec['created_at']) ?> &middot; <?= $e($rec['created_by']) ?></dd></div>
<?php if ($rec['posted_at'] !== null && $isCount): ?>
    <div><dt><?= $word('BOND', 'decided') ?></dt><dd><?= $when($rec['posted_at']) ?> &middot; <?= $e((string) $rec['posted_by']) ?></dd></div>
<?php endif; ?>
<?php if ($rec['abandoned_at'] !== null): ?>
    <div><dt><?= $word('BOND', 'abandoned') ?></dt><dd><?= $when($rec['abandoned_at']) ?> &middot; <?= $e((string) $rec['abandoned_by']) ?><span class="o-sub"><?= $e((string) $rec['abandon_reason']) ?></span></dd></div>
<?php endif; ?>
<?php if ($rec['corrects'] !== null): ?>
    <div><dt><?= $word('BOND', 'corrects_label') ?></dt><dd><a href="<?= $u('/ui/bond/' . \CW\Bond\BondViews::KIND_PATH[$rec['corrects']['kind']] . '/' . $rec['corrects']['id']) ?>"><?= $e($rec['corrects']['number']) ?></a> &middot; <?= $say('BOND', 'line_n', $rec['corrects']['line_no']) ?></dd></div>
<?php endif; ?>
<?php if ($rec['reason'] !== null): ?>
    <div><dt><?= $word('BOND', 'reason') ?></dt><dd><?= $e($rec['reason']) ?></dd></div>
<?php endif; ?>
<?php if ($rec['note'] !== null): ?>
    <div><dt><?= $word('BOND', 'note') ?></dt><dd><?= $e($rec['note']) ?></dd></div>
<?php endif; ?>
  </dl>
</section>

<?php if ($open): ?>
<?= $partial('bond_count_sheet', ['rec' => $rec, 'heldNow' => $heldNow, 'names' => $names, 'admitted' => $admitted, 'typed' => $typed, 'canRecord' => $canRecord, 'csrf' => $csrf, 'reveal' => $reveal ?? false, 'focus' => $focus ?? '']) ?>
<?php elseif ($rec['lines'] !== []): ?>
<section class="card bond-lines" aria-label="<?= $word('BOND', 'lines') ?>">
  <div class="table-wrap">
  <table class="stack bond-lines-table">
    <thead>
      <tr>
        <th scope="col"><?= $word('BOND', 'col_no') ?></th>
        <th scope="col"><?= $word('BOND', 'col_item') ?></th>
<?php if ($isCount): ?>
        <th scope="col" class="num"><?= $word('BOND', 'col_was') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_counted') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_difference') ?></th>
        <th scope="col"><?= $word('BOND', 'reason') ?></th>
<?php else: ?>
        <th scope="col"><?= $word('BOND', 'col_from') ?></th>
        <th scope="col"><?= $word('BOND', 'col_to') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_units') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_ml') ?></th>
<?php if ($takeOut || $kind === 'correction'): ?>
        <th scope="col" class="num"><?= $word('BOND', 'col_duty') ?></th>
<?php endif; ?>
<?php if ($correct): ?>
        <th scope="col" class="bond-do"><span class="visually-hidden"><?= $word('BOND', 'correct') ?></span></th>
<?php endif; ?>
<?php endif; ?>
      </tr>
    </thead>
    <tbody>
<?php foreach ($rec['lines'] as $l): ?>
      <tr id="line-<?= $e($l['id']) ?>">
        <th scope="row"><?= $n($l['line_no']) ?></th>
        <td data-label="<?= $word('BOND', 'col_item') ?>"><?= $e($l['name']) ?><span class="o-sub"><?= $e($l['code']) ?><?php if ($l['ml'] !== null): ?> &middot; <?= $say('BOND', 'ml_each', $l['ml']) ?><?php endif; ?></span></td>
<?php if ($isCount): ?>
        <td class="num" data-label="<?= $word('BOND', 'col_was') ?>"><?= $n((int) $l['expected']) ?></td>
        <td class="num" data-label="<?= $word('BOND', 'col_counted') ?>"><?= $n((int) $l['counted']) ?></td>
        <td class="num chg<?php if ($l['qty'] !== 0): ?> <?php if ($l['qty'] > 0): ?>up<?php else: ?>down<?php endif; ?><?php endif; ?>" data-label="<?= $word('BOND', 'col_difference') ?>"><?= $e(($l['qty'] > 0 ? '+' : '') . \CW\Ui\Html::int($l['qty'])) ?></td>
        <td data-label="<?= $word('BOND', 'reason') ?>"><?= $e((string) ($l['reason'] ?? '')) ?></td>
<?php else: ?>
        <td data-label="<?= $word('BOND', 'col_from') ?>"><?php if ($l['from'] === null): ?><?= $word('BOND', 'here') ?><?php else: ?><code><?= $e($l['from']) ?></code><?php endif; ?></td>
        <td data-label="<?= $word('BOND', 'col_to') ?>"><?php if ($l['to'] === null): ?><?= $word('BOND', 'here') ?><?php else: ?><code><?= $e($l['to']) ?></code><?php endif; ?></td>
        <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $n($l['qty']) ?><?php if ($l['corrected'] > 0): ?><span class="o-sub"><?= $say('BOND', 'corrected_n', $l['corrected']) ?></span><?php endif; ?></td>
        <td class="num" data-label="<?= $word('BOND', 'col_ml') ?>"><?php if ($l['ml_total'] === null): ?><span class="muted"><?= $word('BOND', 'ml_unknown') ?></span><?php else: ?><?= $e($l['ml_total']) ?><?php endif; ?></td>
<?php if ($takeOut || $kind === 'correction'): ?>
        <td class="num" data-label="<?= $word('BOND', 'col_duty') ?>"><?php if ($l['duty_pence'] !== null): ?><?= $money($l['duty_pence'] / 100) ?><span class="o-sub"><?= $word('BOND_DUTY', \CW\Ui\Controller\BondController::dutyState($l)) ?></span><?php else: ?><span class="muted"><?= $word('BOND_DUTY', \CW\Ui\Controller\BondController::dutyState($l)) ?></span><?php endif; ?></td>
<?php endif; ?>
<?php if ($correct): ?>
<?php $mine = ($typed['line'] ?? null) === $l['id']; ?>
        <td class="bond-do"><?php if ($l['qty'] - $l['corrected'] > 0): ?>
          <details class="fold drawer bond-fix"<?php if ($mine): ?> open<?php endif; ?>>
            <summary><?= $word('BOND', 'correct') ?><span class="visually-hidden"> <?= $say('BOND', 'line_of', $l['line_no'], $l['name']) ?></span></summary>
            <form class="record bond-correct" method="post" action="<?= $u('/ui/bond/lines/' . $l['id'] . '/correct') ?>">
              <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
              <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
              <h2><?= $word('BOND', 'correct_line') ?></h2>
              <p class="bond-fix-what"><?= $e($l['name']) ?><span class="o-sub"><?= $e($l['code']) ?> &middot; <?= $say('BOND', 'correct_recorded', $l['qty'] - $l['corrected']) ?> &middot; <?= $e((string) ($l['from'] ?? \CW\Ui\Words::BOND['here'])) ?> &rarr; <?= $e((string) ($l['to'] ?? \CW\Ui\Words::BOND['here'])) ?></span></p>
              <p class="hint"><?= $word('BOND', 'correct_hint') ?></p>
              <label><?= $word('BOND', 'correct_right') ?> <input type="text" name="right" inputmode="numeric" maxlength="7" autocomplete="off" required value="<?= $e((string) ($mine ? $typed['right'] ?? '' : '')) ?>"></label>
              <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e((string) ($mine ? $typed['reason'] : '')) ?></textarea></label>
              <p class="actions"><button type="submit" class="btn"><?= $word('BOND', 'correct_button') ?></button></p>
            </form>
          </details>
<?php endif; ?></td>
<?php endif; ?>
<?php endif; ?>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php if ($ask): ?>
  <p class="muted bond-ask"><?= $word('BOND', 'correct_ask') ?></p>
<?php endif; ?>
</section>
<?php endif; ?>
<?php if ($rec['corrections'] !== []): ?>
<section class="card bond-corrections" aria-label="<?= $word('BOND', 'corrections') ?>">
  <h2><?= $word('BOND', 'corrections') ?></h2>
  <ul class="plain">
<?php foreach ($rec['corrections'] as $c): ?>
    <li><a href="<?= $u('/ui/bond/corrections/' . $c['id']) ?>"><?= $e($c['number']) ?></a> &middot; <?= $when($c['at']) ?> &middot; <?= $e($c['who']) ?> &middot; <?= $say('BOND', 'corrected_n', $c['qty']) ?> &middot; <?= $e($c['reason']) ?></li>
<?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>
