<?php
// Profit › PayPal to look at (CW-1177, 0094; docs/decisions.md PPF82): the PayPal rows CW flags, the newest first (when, PayPal's name of the
// type, money in or out, the fee, why CW flags it, PayPal's whole transaction id). A row of money going out with no fee: a note box and the two
// buttons, Business cost and Not business, for the Expenses job (both mean not a sale: CW does not count it); every other row: the CW team
// looks at it. The rows a person can close come first (the final review, row 15). Rows from before PayPal fees counted: one line. Then the rows
// closed by a person, with Open again. A phone gets cards (.stack).
$P = \CW\Ui\Words::PROFIT;
?>
<?= $head(\CW\Ui\Words::MENU['profit_paypal'], intro: 'profit_paypal') ?>
<?php if ($notice !== null): ?>
<p class="notice" role="status"><?= $e($P['pp_notice_' . $notice]) ?><?php if ($notice === 'closed_business'): ?> <a href="/ui/profit/expenses"><?= $word('PROFIT', 'pp_expenses_link') ?></a><?php endif; ?></p>
<?php endif; ?>
<?php if ($error !== null): ?>
<p class="error" role="alert"><?= $e($error) ?></p>
<?php endif; ?>

<h2><?= $word('PROFIT', 'pp_to_look') ?></h2>
<?php if ($look === []): ?>
<?= $empty($P['pp_none'], $P['pp_none_text']) ?>
<?php else: ?>
<?php if ($more): ?>
<p class="muted"><?= $say('PROFIT', 'pp_more', (string) $page) ?></p>
<?php endif; ?>
<div class="table-wrap">
<table class="stack rp-table pp-look">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'pp_col_when') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_type') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'pp_col_money') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'pp_col_fee') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_why') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_id') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_do') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($look as $r): ?>
    <tr>
      <th scope="row"><?= $when($r['when']) ?></th>
      <td data-label="<?= $word('PROFIT', 'pp_col_type') ?>"><?= $e($r['type']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'pp_col_money') ?>"><?= $e($r['money']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'pp_col_fee') ?>"><?= $e($r['fee']) ?></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_why') ?>"><?= $e($r['why']) ?></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_id') ?>"><code><?= $e($r['txn_id']) ?></code></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_do') ?>">
<?php if (!$r['closable']): ?>
        <span class="muted"><?= $word('PROFIT', 'pp_team') ?></span>
<?php elseif ($r['due']): ?>
        <span class="muted"><?= $word('PROFIT', 'pp_wait') ?></span>
<?php elseif (!$canEdit): ?>
        <span class="muted"><?= $word('PROFIT', 'pp_job_can') ?></span>
<?php else: ?>
        <form class="record pp-close" method="post" action="<?= $e('/ui/profit/paypal/' . $r['id'] . '/close') ?>">
          <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="<?= $e(\CW\Ui\FormOnce::FIELD) ?>" value="<?= $e(\CW\Ui\FormOnce::newKey()) ?>">
          <input type="hidden" name="seen" value="<?= $e((string) $r['version']) ?>">
          <div class="field"><label for="pp-note-<?= $e((string) $r['id']) ?>"><?= $word('PROFIT', 'pp_note') ?></label><input id="pp-note-<?= $e((string) $r['id']) ?>" type="text" name="note" maxlength="200"></div>
          <p class="actions"><button type="submit" class="btn" name="choice" value="business_cost"><?= $word('PROFIT', 'pp_business') ?></button> <button type="submit" class="btn" name="choice" value="not_business"><?= $word('PROFIT', 'pp_not_business') ?></button></p>
          <p class="muted"><?= $word('PROFIT', 'pp_both_mean') ?></p>
        </form>
<?php endif; ?>
      </td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php if ($older === 1): ?>
<p class="muted"><?= $word('PROFIT', 'pp_older_one') ?></p>
<?php elseif ($older > 1): ?>
<p class="muted"><?= $say('PROFIT', 'pp_older', (string) $older) ?></p>
<?php endif; ?>

<h2><?= $word('PROFIT', 'pp_closed') ?></h2>
<?php if ($closed === []): ?>
<p class="muted"><?= $word('PROFIT', 'pp_closed_none') ?></p>
<?php else: ?>
<?php if ($closedMore): ?>
<p class="muted"><?= $say('PROFIT', 'pp_closed_more', (string) $page) ?></p>
<?php endif; ?>
<div class="table-wrap">
<table class="stack rp-table pp-closed">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'pp_col_when') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_type') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'pp_col_money') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'pp_col_fee') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_why') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_id') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_closed_as') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_note') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_who') ?></th>
      <th scope="col"><?= $word('PROFIT', 'pp_col_closed_at') ?></th>
<?php if ($canEdit): ?>
      <th scope="col"><span class="visually-hidden"><?= $word('PROFIT', 'pp_reopen') ?></span></th>
<?php endif; ?>
    </tr>
  </thead>
  <tbody>
<?php foreach ($closed as $r): ?>
    <tr>
      <th scope="row"><?= $when($r['when']) ?></th>
      <td data-label="<?= $word('PROFIT', 'pp_col_type') ?>"><?= $e($r['type']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'pp_col_money') ?>"><?= $e($r['money']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'pp_col_fee') ?>"><?= $e($r['fee']) ?></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_why') ?>"><?= $e($r['why']) ?></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_id') ?>"><code><?= $e($r['txn_id']) ?></code></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_closed_as') ?>"><?= $e($r['choice']) ?></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_note') ?>"><?= $e($r['note']) ?></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_who') ?>"><?= $e($r['who']) ?></td>
      <td data-label="<?= $word('PROFIT', 'pp_col_closed_at') ?>"><?= $when($r['made_at']) ?></td>
<?php if ($canEdit): ?>
      <td>
        <form class="record pp-reopen" method="post" action="<?= $e('/ui/profit/paypal/' . $r['id'] . '/reopen') ?>">
          <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="<?= $e(\CW\Ui\FormOnce::FIELD) ?>" value="<?= $e(\CW\Ui\FormOnce::newKey()) ?>">
          <input type="hidden" name="seen" value="<?= $e((string) $r['version']) ?>">
          <button type="submit" class="btn"><?= $word('PROFIT', 'pp_reopen') ?></button>
        </form>
      </td>
<?php endif; ?>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
