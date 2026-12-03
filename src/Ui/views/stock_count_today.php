<?php
// Inventory › Counts › Count today (the swap release, docs/decisions.md SW18-SW20; DESIGN D4): the owner's count list. (1) Not found on the
// shelf: the open not_on_shelf marks, newest first: the item (its page), the warehouse, CW's shelf figure and what is on its way there now, how
// many times packers reported it, the first and the last report (when, the shop, the order: its Profit page for those who see profit); for the
// people who count, "Count it" (a count sheet: booking a count of the item at that warehouse takes its line off by itself) and, under More,
// "Clear" with a note. (2) Below zero now: the items CW holds below zero at a selling warehouse, the lowest first. A phone gets cards (.stack).
// No script; a refusal comes back with the words under the box and what was typed in it.
?>
<?= $head(\CW\Ui\Words::title('count_today'), intro: 'count_today', look: $lookOnly) ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<div class="grp-block doc-group needs">
  <h3 class="grp-title"><?= $word('COUNT_TODAY', 'marks') ?> <span class="grp-count"><?= $n($total) ?></span></h3>
<?php if ($rows === []): ?>
  <?= $empty(\CW\Ui\Words::COUNT_TODAY['none'], \CW\Ui\Words::COUNT_TODAY['none_text']) ?>
<?php else: ?>
  <p class="muted"><?= $word('COUNT_TODAY', 'marks_text') ?></p>
<?php if ($shown !== null): ?>
  <p class="muted"><?= $e($shown) ?></p>
<?php endif; ?>
  <div class="table-wrap doc-board">
  <table class="stack list board doc-list count-today-list">
    <thead>
      <tr>
        <th scope="col" class="c-item"><?= $word('COUNT_TODAY', 'col_item') ?></th>
        <th scope="col"><?= $word('COUNT_TODAY', 'col_where') ?></th>
        <th scope="col" class="num"><?= $word('COUNT_TODAY', 'col_shelf') ?></th>
        <th scope="col" class="num"><?= $word('COUNT_TODAY', 'col_way') ?></th>
        <th scope="col" class="num"><?= $word('COUNT_TODAY', 'col_times') ?></th>
        <th scope="col"><?= $word('COUNT_TODAY', 'col_first') ?></th>
        <th scope="col"><?= $word('COUNT_TODAY', 'col_last') ?></th>
        <th scope="col"><?= $word('COUNT_TODAY', 'col_answer') ?></th>
      </tr>
    </thead>
    <tbody>
<?php foreach ($rows as $r): ?>
      <tr id="mark-<?= $e($r['id']) ?>">
        <th scope="row" class="c-head c-item"><a class="o-name" href="<?= $u('/ui/items/' . $r['sku_id']) ?>"><?= $e($r['name']) ?></a><span class="o-sub"><?= $e($r['code']) ?></span></th>
        <td data-label="<?= $word('COUNT_TODAY', 'col_where') ?>"><?= $e($r['warehouse']) ?></td>
        <td class="num" data-label="<?= $word('COUNT_TODAY', 'col_shelf') ?>"><?= $n($r['on_hand']) ?></td>
        <td class="num" data-label="<?= $word('COUNT_TODAY', 'col_way') ?>"><?= $n($r['incoming']) ?></td>
        <td class="num" data-label="<?= $word('COUNT_TODAY', 'col_times') ?>"><?= $n($r['times']) ?></td>
<?php foreach (['first' => 'col_first', 'last' => 'col_last'] as $k => $col): ?>
        <td data-label="<?= $word('COUNT_TODAY', $col) ?>"><?php if ($r[$k] !== null): ?><?= $when($r[$k]['at']) ?><span class="o-sub"><?= $e((string) ($r[$k]['store'] ?? '')) ?><?php if ($r[$k]['order_ref'] !== null): ?>, <?php if ($r[$k]['href'] !== null): ?><a href="<?= $e($r[$k]['href']) ?>"><?= $e($r[$k]['order_ref']) ?></a><?php else: ?><?= $e($r[$k]['order_ref']) ?><?php endif; ?><?php endif; ?></span><?php endif; ?></td>
<?php endforeach; ?>
        <td class="c-next" data-label="">
<?php if ($canCount): ?>
          <a class="btn" href="<?= $u($countHref) ?>"><?= $word('COUNT_TODAY', 'count_it') ?></a>
          <details class="more"<?php if ($r['clear_error'] !== null): ?> open<?php endif; ?>>
            <summary class="btn"><?= $word('UI', 'more') ?></summary>
            <div class="more-menu">
              <form class="record" method="post" action="<?= $u($r['clear_action']) ?>">
                <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                <label><?= $word('COUNT_TODAY', 'note') ?> <input type="text" name="note" value="<?= $e($r['typed_note']) ?>" minlength="<?= $e($noteMin) ?>" maxlength="<?= $e($noteMax) ?>" required<?php if ($r['clear_error'] !== null): ?> aria-invalid="true" aria-describedby="note-<?= $e($r['id']) ?>-error"<?php endif; ?>></label>
<?php if ($r['clear_error'] !== null): ?>
                <p class="error" id="note-<?= $e($r['id']) ?>-error" role="alert" data-code="<?= $e($r['error_code']) ?>"><?= $e($r['clear_error']) ?></p>
<?php endif; ?>
                <p class="actions"><button class="btn risky" type="submit"><?= $word('COUNT_TODAY', 'clear') ?></button></p>
              </form>
            </div>
          </details>
<?php endif; ?>
        </td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>
</div>
<div class="grp-block doc-group">
  <h3 class="grp-title"><?= $word('COUNT_TODAY', 'below') ?> <span class="grp-count"><?= $n(count($below)) ?></span></h3>
<?php if ($below === []): ?>
  <p class="muted"><?= $word('COUNT_TODAY', 'below_none') ?></p>
<?php else: ?>
  <p class="muted"><?= $word('COUNT_TODAY', 'below_text') ?></p>
<?php if ($belowShown !== null): ?>
  <p class="muted"><?= $e($belowShown) ?></p>
<?php endif; ?>
  <div class="table-wrap doc-board">
  <table class="stack list board doc-list count-below-list">
    <thead>
      <tr>
        <th scope="col" class="c-item"><?= $word('COUNT_TODAY', 'col_item') ?></th>
        <th scope="col"><?= $word('COUNT_TODAY', 'col_where') ?></th>
        <th scope="col" class="num"><?= $word('COUNT_TODAY', 'col_shelf') ?></th>
        <th scope="col" class="num"><?= $word('COUNT_TODAY', 'col_way') ?></th>
      </tr>
    </thead>
    <tbody>
<?php foreach ($below as $b): ?>
      <tr>
        <th scope="row" class="c-head c-item"><a class="o-name" href="<?= $u('/ui/items/' . $b['sku_id']) ?>"><?= $e($b['name']) ?></a><span class="o-sub"><?= $e($b['code']) ?></span></th>
        <td data-label="<?= $word('COUNT_TODAY', 'col_where') ?>"><?= $e($b['warehouse']) ?></td>
        <td class="num" data-label="<?= $word('COUNT_TODAY', 'col_shelf') ?>"><?= $n($b['on_hand']) ?></td>
        <td class="num" data-label="<?= $word('COUNT_TODAY', 'col_way') ?>"><?= $n($b['incoming']) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>
</div>
