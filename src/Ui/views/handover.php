<?php
// One hand-over (pack H) on the approved patterns (docs/decisions.md W8). A draft is the one-page form (pattern 3, PI_New) for anyone who keeps hand-overs (DA1): the
// customer, warehouse, VAT code, their reference, date and note in two columns (their own form, as before), the items as a board under the
// add box, the totals on the right under them, and the bar at the bottom of the lines form: Leave without saving, what it holds, Save, then
// "Make it final" (the one form of OV1-OV12, kept as it is). Any other hand-over is the record page (pattern 2, PO_View): the status block in
// the head with the actions at its right (handover_bar), the figures strip, the paper card (the customer beside the facts, the items, the
// totals on the right), then the history. An invoice not ready yet says why beside the company details' link. CW-1259: a take-back's page too
// ($wg TAKEBACK: the take-back's words over the hand-over's; $base its list; $segment its Show choice; a line shows our buying price).
$bar = $partial('handover_bar', ['doc' => $doc, 'version' => $version, 'pdf' => $pdf, 'pdfBlocked' => $pdfBlocked, 'canCopy' => $canCopy, 'reverse' => $reverse,
    'editable' => $editable, 'typedCancel' => $typedCancel, 'typedStop' => $typedStop, 'wg' => $wg, 'base' => $base]);
?>
<p class="crumbs"><a href="<?= $u($base) ?>"><?= $word('SEGMENT', $segment) ?></a></p>
<div class="doc-head">
<?= $head($title, intro: $wg === 'TAKEBACK' ? 'takeback' : 'handover', look: $lookOnly, chips: $stateChip('DOC_STATUS', $doc->status), side: $bar) ?>
</div>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?><?php if ($errorCode === 'company_not_confirmed' || $errorCode === 'vat_code_missing'): ?> <a href="<?= $e($companyHref) ?>"><?= $word($wg, 'company_link') ?></a><?php endif; ?></p>
<?php endif; ?>
<?php if ($decide !== null): ?>
<?= $partial('decide_box', ['decide' => $decide]) ?>
<?php endif; ?>
<?php if ($pdf !== null && $pdfBlocked !== null): ?>
<p class="note"><?= $e($pdfBlocked) ?> <a href="<?= $e($companyHref) ?>"><?= $word($wg, 'company_link') ?></a></p>
<?php endif; ?>

<?php if ($editable): ?>
<form class="doc-details" method="post" action="<?= $u($base . '/' . $doc->id . '/details') ?>" data-unsaved="1" data-unsaved-text="<?= $word('OP_FINAL', 'unsaved') ?>" data-leaves="1"<?php if ($headerTyped): ?> data-dirty="1"<?php endif; ?>>
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="version" value="<?= $e($version) ?>">
  <fieldset class="doc-grid">
    <legend class="visually-hidden"><?= $word($wg, 'facts') ?></legend>
<?= $partial('handover_fields', ['form' => $form, 'wg' => $wg]) ?>
    <p class="actions doc-wide"><button class="btn" type="submit"><?= $word($wg, 'save_details') ?></button></p>
  </fieldset>
</form>

<section class="doc-lines-box" id="lines" aria-labelledby="lines-h">
  <div class="board-head"><h2 id="lines-h" class="board-sub"><?= $word($wg, 'lines') ?></h2></div>
  <form class="inline stock-add" method="post" data-leaves="1" action="<?= $u($base . '/' . $doc->id . '/add') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="version" value="<?= $e($version) ?>">
    <label><?= $word($wg, 'add_q') ?> <input type="search" name="q" value="<?= $e($typedAdd['q']) ?>" maxlength="100" autocomplete="off" autofocus required></label>
    <label><?= $word($wg, 'add_qty') ?> <input type="text" name="qty" value="<?= $e($typedAdd['qty']) ?>" inputmode="numeric" maxlength="9" required></label>
    <label><?= $word($wg, 'add_price') ?> <input type="text" name="price" value="<?= $e($typedAdd['price']) ?>" inputmode="decimal" maxlength="16"></label>
    <button type="submit" class="btn"><?= $word($wg, 'add_button') ?></button>
  </form>
  <p class="hint"><?= $word($wg, 'add_price_hint') ?></p>
<?php if ($choices !== null): ?>
  <div class="card choices">
    <p><?= $say($wg, 'choices', (string) $typedAdd['q']) ?></p>
    <div class="table-wrap">
    <table class="stack list">
      <tbody>
<?php foreach ($choices as $c): ?>
        <tr>
          <th scope="row" class="c-head"><?= $e($c['name']) ?><span class="o-sub"><?= $e($c['code']) ?><?php if ($c['brand'] !== null): ?> &middot; <?= $e($c['brand']) ?><?php endif; ?></span></th>
          <td class="c-next">
            <form class="inline" method="post" data-leaves="1" action="<?= $u($base . '/' . $doc->id . '/add') ?>">
              <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
              <input type="hidden" name="version" value="<?= $e($version) ?>">
              <input type="hidden" name="sku_id" value="<?= $e($c['sku_id']) ?>">
              <input type="hidden" name="qty" value="<?= $e($typedAdd['qty']) ?>">
              <input type="hidden" name="price" value="<?= $e($typedAdd['price']) ?>">
              <button class="btn" type="submit"><?= $word($wg, 'choose_this') ?></button>
            </form>
          </td>
        </tr>
<?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
<?php endif; ?>

<?php if ($lines === []): ?>
  <p class="muted"><?= $word($wg, 'no_lines') ?></p>
<?php else: ?>
  <form class="record stock-lines" method="post" action="<?= $u($base . '/' . $doc->id . '/lines') ?>" data-unsaved="1" data-unsaved-text="<?= $word('OP_FINAL', 'unsaved') ?>" data-leaves="1"<?php if ($typedLines !== []): ?> data-dirty="1"<?php endif; ?>>
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="version" value="<?= $e($version) ?>">
    <input type="hidden" name="line_count" value="<?= $e(count($lines)) ?>">
<?php if ($linesPager !== null): ?>
    <input type="hidden" name="lines_page" value="<?= $e($linesPager['no']) ?>">
<?php endif; ?>
    <div class="table-wrap">
    <table class="stack list board doc-lines">
      <thead>
        <tr>
          <th scope="col" class="c-item"><?= $word($wg, 'line_item') ?></th>
          <th scope="col" class="num"><?= $word($wg, 'line_units') ?></th>
          <th scope="col" class="num"><?= $word($wg, 'line_price') ?></th>
          <th scope="col" class="num"><?= $word($wg, 'line_amount') ?></th>
          <th scope="col"><?= $word($wg, 'line_stock') ?></th>
          <th scope="col"><?= $word($wg, 'line_remove') ?></th>
        </tr>
      </thead>
      <tbody>
<?php foreach ($editLines as $l): ?>
        <tr>
          <th scope="row" class="c-head c-item"><a href="<?= $u('/ui/items/' . $l['sku_id']) ?>"><?= $e($l['name']) ?></a><span class="o-sub"><?= $e($l['code']) ?></span></th>
          <td data-label="<?= $word($wg, 'line_units') ?>" class="num"><input type="text" name="u_<?= $e($l['line_no']) ?>" value="<?= $e($typedLines[$l['line_no']]['u'] ?? $l['qty']) ?>" inputmode="numeric" maxlength="9" aria-label="<?= $word($wg, 'line_units') ?>"></td>
          <td data-label="<?= $word($wg, 'line_price') ?>" class="num"><input type="text" name="p_<?= $e($l['line_no']) ?>" value="<?php if (isset($typedLines[$l['line_no']]['p'])): ?><?= $e($typedLines[$l['line_no']]['p']) ?><?php else: ?><?= $dec($l['unit_cost']) ?><?php endif; ?>" inputmode="decimal" maxlength="16" aria-label="<?= $word($wg, 'line_price') ?>"><?php if ($l['remembered'] !== null): ?><span class="o-sub"><?= $say($wg, 'line_remembered', \CW\Ui\Html::money($l['remembered'])) ?></span><?php elseif ($l['buying'] !== null): ?><span class="o-sub"><?= $say($wg, 'line_buying', \CW\Ui\Html::money($l['buying'])) ?></span><?php elseif ($l['no_cost']): ?><span class="o-sub"><?= $word($wg, 'line_no_cost') ?></span><?php elseif ($l['unit_cost'] === null): ?><span class="o-sub"><?= $word($wg, 'line_no_price') ?></span><?php endif; ?></td>
          <td data-label="<?= $word($wg, 'line_amount') ?>" class="num"><?php if ($l['amount'] !== null): ?><?= $money($l['amount']) ?><?php endif; ?></td>
          <td data-label="<?= $word($wg, 'line_stock') ?>"><?php if ($l['stock'] !== null): ?><?= $say($wg, 'line_stock_text', number_format($l['stock']['on_hand']), number_format($l['stock']['available'])) ?><?php endif; ?></td>
          <td data-label="<?= $word($wg, 'line_remove') ?>"><label class="choice"><input type="checkbox" name="x_<?= $e($l['line_no']) ?>" value="1"<?php if (($typedLines[$l['line_no']]['x'] ?? '') === '1'): ?> checked<?php endif; ?>> <?= $word($wg, 'line_remove') ?></label></td>
        </tr>
<?php endforeach; ?>
      </tbody>
    </table>
    </div>
<?php if ($oneForm): ?>
    <div class="doc-foot">
      <div class="doc-notes">
        <p class="hint"><?= $word($wg, 'final_does') ?></p>
<?php if ($ruleWaits): ?>
        <p class="muted"><?= $word($wg, 'final_waits') ?></p>
<?php endif; ?>
<?php if ($missingPrices > 0): ?>
        <p class="note"><?= $say($wg, 'missing_prices', $missingPrices) ?></p>
<?php endif; ?>
      </div>
<?= $partial('doc_totals', ['label' => \CW\Ui\Words::DOC['totals'], 'rows' => $totalRows]) ?>
    </div>
    <div class="actions sticky doc-bar">
      <a class="btn ghost" href="<?= $u($base) ?>" data-leave><?= $word('DOC', 'leave') ?></a>
      <span class="doc-bar-note"><?= $say($wg, 'total_units', number_format($units)) ?> &middot; <?= $say($wg, 'net_so_far', \CW\Ui\Html::money($sums['net'])) ?></span>
      <button class="btn" type="submit" name="action" value="save"><?= $word('OP_FINAL', 'save') ?></button>
      <button type="submit" name="action" value="post" class="btn primary"><?= $word($wg, 'final_button') ?></button>
    </div>
<?php else: ?>
<?php if ($missingPrices > 0): ?>
    <p class="note"><?= $say($wg, 'missing_prices', $missingPrices) ?></p>
<?php endif; ?>
    <p class="actions"><button class="btn" type="submit"><?= $word($wg, 'save_lines') ?></button> <span class="muted"><?= $say($wg, 'total_units', number_format($units)) ?> &middot; <?= $say($wg, 'net_so_far', \CW\Ui\Html::money($sums['net'])) ?></span></p>
<?php endif; ?>
  </form>
<?php if ($linesPager !== null): ?>
  <form class="pager" method="get" action="<?= $u($base . '/' . $doc->id) ?>" data-leaves="1">
    <span><?= $say('OP_FINAL', 'page', $linesPager['from'], $linesPager['to'], $linesPager['n']) ?></span>
<?php if ($linesPager['no'] > 1): ?>
    <button class="btn" type="submit" name="lines_page" value="<?= $e($linesPager['no'] - 1) ?>"><?= $word('OP_FINAL', 'prev') ?></button>
<?php endif; ?>
<?php if ($linesPager['no'] < $linesPager['pages']): ?>
    <button class="btn" type="submit" name="lines_page" value="<?= $e($linesPager['no'] + 1) ?>"><?= $word('OP_FINAL', 'next') ?></button>
<?php endif; ?>
  </form>
<?php endif; ?>
<?php endif; ?>
</section>

<?php if (!$oneForm): ?>
<section class="card final-box" aria-labelledby="final-h">
  <h2 id="final-h"><?= $word($wg, 'final_title') ?></h2>
  <p><?= $word($wg, 'final_does') ?></p>
<?php if ($ruleWaits): ?>
  <p class="muted"><?= $word($wg, 'final_waits') ?></p>
<?php endif; ?>
<?php if ($lines !== []): ?>
  <p class="note"><?= $say('OP_FINAL', 'too_many', \CW\Ui\Words::group($wg)['save_lines']) ?></p>
<?php endif; ?>
  <form class="inline" method="post" data-leaves="1" action="<?= $u($base . '/' . $doc->id . '/post') ?>">
    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="version" value="<?= $e($version) ?>">
    <button type="submit" class="btn primary"><?= $word($wg, 'final_button') ?></button>
  </form>
</section>
<?php endif; ?>
<?php else: ?>
<section class="doc-progress rp-figs" aria-label="<?= $word($wg, 'facts') ?>">
  <div class="doc-step"><p class="doc-step-label"><?= $word($wg, 'products') ?></p><p class="doc-step-big"><?= $n($products) ?></p></div>
  <div class="doc-step"><p class="doc-step-label"><?= $word($wg, 'units') ?></p><p class="doc-step-big"><?= $n($units) ?></p></div>
  <div class="doc-step"><p class="doc-step-label"><?php if ($posted): ?><?= $word($wg, 'gross') ?><?php else: ?><?= $word($wg, 'net_draft') ?><?php endif; ?></p><p class="doc-step-big"><?php if ($posted): ?><?= $money($sums['gross']) ?><?php else: ?><?= $money($sums['net']) ?><?php endif; ?></p></div>
  <div class="doc-step"><p class="doc-step-label"><?= $word($wg, 'date') ?></p><p class="doc-step-big"><?= $day($doc->docDate) ?></p></div>
</section>

<article class="doc-view" aria-labelledby="lines-h">
<?= $partial('doc_party', ['party' => $party, 'facts' => $docFacts]) ?>
  <h2 id="lines-h" class="doc-label"><?= $word($wg, 'lines') ?></h2>
<?php if ($lines === []): ?>
  <p class="muted"><?= $word($wg, 'no_lines') ?></p>
<?php else: ?>
  <div class="table-wrap">
  <table class="stack list board doc-lines">
    <thead>
      <tr>
        <th scope="col" class="c-item"><?= $word($wg, 'line_item') ?></th>
        <th scope="col" class="num"><?= $word($wg, 'line_units') ?></th>
        <th scope="col" class="num"><?= $word($wg, 'line_price') ?></th>
        <th scope="col" class="num"><?= $word($wg, 'line_amount') ?></th>
      </tr>
    </thead>
    <tbody>
<?php foreach ($lines as $l): ?>
      <tr>
        <th scope="row" class="c-head c-item"><a href="<?= $u('/ui/items/' . $l['sku_id']) ?>"><?= $e($l['name']) ?></a><span class="o-sub"><?= $e($l['code']) ?></span></th>
        <td data-label="<?= $word($wg, 'line_units') ?>" class="num"><?= $n($l['qty']) ?></td>
        <td data-label="<?= $word($wg, 'line_price') ?>" class="num"><?php if ($l['unit_cost'] !== null): ?><?= $money($l['unit_cost']) ?><?php endif; ?></td>
        <td data-label="<?= $word($wg, 'line_amount') ?>" class="num"><?php if ($l['amount'] !== null): ?><?= $money($l['amount']) ?><?php endif; ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
<?php endif; ?>
  <div class="doc-foot">
    <div class="doc-notes">
<?php if ($missingPrices > 0 && $doc->status === 'draft'): ?>
      <p class="note"><?= $say($wg, 'missing_prices', $missingPrices) ?></p>
<?php endif; ?>
    </div>
<?= $partial('doc_totals', ['label' => \CW\Ui\Words::DOC['totals'], 'rows' => $totalRows]) ?>
  </div>
</article>
<?php endif; ?>

<?= $partial('doc_changes', ['changes' => $changes ?? null]) ?>

<?php if ($history !== []): ?>
<section aria-labelledby="history-h">
  <h2 id="history-h"><?= $word('RECORD', 'history') ?></h2>
  <ol class="versions checks-history">
<?php foreach ($history as $h): ?>
    <li>
      <p><?= $e($h['asked']) ?> <span class="muted"><?= $e($h['reason']) ?></span></p>
      <p><?= $chip($h['tone'], $h['outcome']) ?><?php if ($h['note'] !== null): ?> <?= $e($h['note']) ?><?php endif; ?></p>
    </li>
<?php endforeach; ?>
  </ol>
</section>
<?php endif; ?>
