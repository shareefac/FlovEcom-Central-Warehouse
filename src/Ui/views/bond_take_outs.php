<?php
// Bond > Take-outs, the HMRC page (CW-1279; PLAN s9; the owner, 18 Dec 2026: every take-out "as we owe tham money"; docs/decisions.md BW28):
// the standard report layout: the period (UK days) and a search, Run report; the file (CSV) at the right. Its head: the period's units, ml,
// the duty owed (only lines on or after bond.duty_from) and the trial's duty apart ("trial - no duty owed"). Then every take-out line (a
// correction of one is a line of its own: units back into the bond, its duty given back): date, number, who, item, units, ml, place, duty.
// The duty is the line's own, kept when it was posted (rounded once on the line). No prices, no costs.
// The look round (LOOK-3, LOOK-8; docs/decisions.md BW65): the paper is the house report's: its own head (the company, the report's name, the
// period, the duty's date), its figures as the report's tiles in one row inside it (.rp-figs, kept on this list page: the figures ARE this
// report), the warning under them; a line's ml and duty are one cell style (the figure, or the muted word in its place).
$line = $from !== null || $to !== null ? \CW\Ui\Words::say('RD_REPORTS', 'period_line', $from !== null ? \CW\Ui\Html::day($from) : '…', \CW\Ui\Html::day($to ?? date('Y-m-d')))
    : \CW\Ui\Words::BOND['all_time'];
$more = [\CW\Ui\Words::say('BOND', 'duty_from_line', \CW\Ui\Html::day($dutyFrom))];
// CW-1306 (D1, docs/decisions.md BE10): the head is the page's own (its side given), so "+ New take-out" is drawn here, FIRST: the daily job.
$bar = $bond !== null ? $partial('bond_new', ['href' => $canRecord ? '/ui/bond/take-outs/new' : null, 'label' => \CW\Ui\Words::NEW['bond_take_outs'], 'plus' => true])
    . $partial('report_bar', ['href' => $csv, 'xlsx' => null, 'pdf' => null]) : null;
?>
<?= $head(\CW\Ui\Words::MENU['bond_take_outs'], side: $bar) ?>
<?php if ($bond === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<form class="card rp-options" method="get" aria-label="<?= $word('RD_REPORTS', 'options') ?>">
  <div class="rp-opt rp-find"><label for="rp-q"><?= $word('RD_REPORTS', 'find') ?></label><input id="rp-q" type="search" name="q" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= $word('BOND', 'search_records') ?>"></div>
  <div class="rp-opt"><label for="rp-from"><?= $word('BOND', 'from') ?></label><input id="rp-from" type="date" name="from" value="<?= $e($from ?? '') ?>"></div>
  <div class="rp-opt"><label for="rp-to"><?= $word('BOND', 'to') ?></label><input id="rp-to" type="date" name="to" value="<?= $e($to ?? '') ?>"></div>
  <button type="submit" class="btn primary"><?= $word('RD_REPORTS', 'run') ?></button>
</form>
<article class="card rp-paper bond-hmrc" aria-label="<?= $word('RD_REPORTS', 'paper') ?>">
<?= $partial('report_paper_head', ['company' => $company, 'name' => \CW\Ui\Words::BOND['hmrc_title'], 'line' => $line, 'more' => $more]) ?>
  <section class="doc-progress rp-figs rp-keep" aria-label="<?= $word('BOND', 'figures') ?>">
    <div class="doc-step"><p class="doc-step-label"><?= $word('BOND', 'fig_lines') ?></p><p class="doc-step-big"><?= $n($totals['lines']) ?></p></div>
    <div class="doc-step"><p class="doc-step-label"><?= $word('BOND', 'fig_units') ?></p><p class="doc-step-big"><?= $n($totals['units']) ?></p></div>
    <div class="doc-step"><p class="doc-step-label"><?= $word('BOND', 'fig_ml') ?></p><p class="doc-step-big"><?= $e(\CW\Bond\BondViews::tenths($totals['ml_tenths'])) ?></p></div>
    <div class="doc-step"><p class="doc-step-label"><?= $word('BOND', 'fig_owed') ?></p><p class="doc-step-big"><?= $money($totals['duty_owed'] / 100) ?></p></div>
    <div class="doc-step"><p class="doc-step-label"><?= $word('BOND', 'fig_trial') ?></p><p class="doc-step-big"><?= $money($totals['duty_trial'] / 100) ?></p><p class="step-sub"><?= $word('BOND', 'trial_no_duty') ?></p></div>
  </section>
<?php if ($totals['unknown'] > 0): ?>
  <p class="error" role="alert"><?= $say('BOND', 'duty_unknown_lines', $totals['unknown']) ?></p>
<?php endif; ?>
<?php if ($lines === []): ?>
<?= $empty(\CW\Ui\Words::BOND['none_take_out'], '') ?>
<?php else: ?>
  <div class="table-wrap">
  <table class="stack rp-table bond-take-outs">
    <thead>
      <tr>
        <th scope="col"><?= $word('BOND', 'col_date') ?></th>
        <th scope="col"><?= $word('BOND', 'col_item') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_units') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_ml') ?></th>
        <th scope="col"><?= $word('BOND', 'col_place') ?></th>
        <th scope="col" class="num"><?= $word('BOND', 'col_duty') ?></th>
        <th scope="col"><?= $word('BOND', 'col_who') ?></th>
      </tr>
    </thead>
    <tbody>
<?php foreach ($lines as $l): ?>
<?php $back = $l['kind'] === 'correction'; $state = \CW\Ui\Controller\BondController::dutyState($l); ?>
      <tr>
        <th scope="row"><span class="bond-at"><?= $when($l['at']) ?></span><span class="o-sub"><a href="<?= $u('/ui/bond/' . ($back ? 'corrections' : 'take-outs') . '/' . $l['doc_id']) ?>"><?= $e($l['number']) ?></a><?php if ($back): ?> &middot; <?= $say('BOND', 'corrects', (string) $l['corrects']) ?><?php endif; ?><?php if ($l['release_list']): ?> &middot; <?= $word('BOND', 'from_release') ?><?php endif; ?></span></th>
        <td data-label="<?= $word('BOND', 'col_item') ?>"><?= $e($l['name']) ?><span class="o-sub"><?= $e($l['code']) ?><?php if ($l['ml'] !== null): ?> &middot; <?= $say('BOND', 'ml_each', $l['ml']) ?><?php endif; ?></span></td>
        <td class="num" data-label="<?= $word('BOND', 'col_units') ?>"><?= $e(($back ? '-' : '') . \CW\Ui\Html::int($l['qty'])) ?></td>
        <td class="num" data-label="<?= $word('BOND', 'col_ml') ?>"><?php if ($l['ml_total'] === null): ?><span class="muted"><?= $word('BOND', 'ml_unknown') ?></span><?php else: ?><?= $e(($back ? '-' : '') . $l['ml_total']) ?><?php endif; ?></td>
        <td data-label="<?= $word('BOND', 'col_place') ?>"><code><?= $e((string) ($back ? $l['to'] : $l['from'])) ?></code></td>
        <td class="num" data-label="<?= $word('BOND', 'col_duty') ?>"><?php if ($l['duty_pence'] !== null): ?><?= $money($l['duty_pence'] / 100) ?><span class="o-sub"><?= $word('BOND_DUTY', $state) ?></span><?php else: ?><span class="muted"><?= $word('BOND_DUTY', $state) ?></span><?php endif; ?></td>
        <td data-label="<?= $word('BOND', 'col_who') ?>"><?= $e($l['who']) ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php if (count($lines) >= $max): ?>
  <p class="muted"><?= $say('BOND', 'limit_file', $max) ?></p>
<?php endif; ?>
<?php endif; ?>
</article>
<?php endif; ?>
