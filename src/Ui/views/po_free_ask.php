<?php
// What Confirm asks when products of the order have no price (CW-1301, docs/decisions.md SP10), under the refusal's words: the products it is about,
// and one tick "These products are free (£0.00)" (never ticked by itself). The tick sends what it was ticked for (the stamp of these lines, each by
// itself), so an order with another free line, or another number of packs, is asked again; one that got its price since is not. It belongs to the order's form (form="po-form"): the whole
// form's Confirm sends it by itself, the live Confirm (each box saved by itself) by app.js (data-po-free).
// $ask: PurchaseOrdersController::freeAsk() (lines: line, name, code; stamp).
?>
<section class="card po-free" id="po-free" aria-labelledby="po-free-h">
  <h2 id="po-free-h"><?= $word('PO_ONE', 'free_title') ?></h2>
  <ul class="warnings">
<?php foreach ($ask['lines'] as $w): ?>
    <li><?= $say('PO_ONE', 'free_line', (string) $w['line'], (string) $w['name'], (string) $w['code']) ?></li>
<?php endforeach; ?>
  </ul>
  <label class="choice"><input type="checkbox" name="free" value="<?= $e($ask['stamp']) ?>" form="po-form" autocomplete="off" data-po-free> <?= $word('PO_ONE', count($ask['lines']) === 1 ? 'free_tick_one' : 'free_tick') ?></label>
</section>
