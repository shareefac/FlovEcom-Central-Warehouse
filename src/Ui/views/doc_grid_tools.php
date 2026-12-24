<?php
// Under a document's lines grid (ERPNext's: docs/decisions.md KG23, KG26, KG31): on the left the small grey buttons "Add row", "Fetch items",
// "+ New item" ($newItem: the id of that form, for who may add an item; none: no button) and "Delete" (shown while lines are ticked);
// on the right "Download" ($download: the lines file) and "Upload" ($upload: where the import is). The buttons need the script: drawn
// hidden, app.js shows them (data-kg-js).
// Then the panel of Fetch items (docs/decisions.md RF10; the owner's words of 23 Dec 2026: filter by brand and supplier, tick, add), in place of "Add
// multiple": $fetch: order (a purchase order's, else a supplier invoice's), url (its list), need ("Only what we need to
// buy" is there), open (at once). Its boxes have no name: they are not the document's, never sent with it and never "not saved yet". app.js fills
// the filters and the list from fetch_items.php and holds every word of its own from here (data-*).
$own = static fn (string $k): string => \CW\Ui\Words::FETCH[$k . ($fetch['order'] ? '' : '_i')] ?? \CW\Ui\Words::FETCH[$k];
?>
    <div class="kg-tools">
      <span class="kg-tools-left">
        <button type="button" class="btn sm" data-kg-add-row data-kg-js hidden aria-keyshortcuts="Control+Enter Alt+N Insert"><?= $word('DOC_GRID', 'add_row') ?></button>
        <button type="button" class="btn sm" data-kg-fetch-open data-kg-js hidden aria-controls="kg-fetch" aria-expanded="false"><?= $word('FETCH', 'button') ?></button>
<?php if ($newItem !== null): ?>
        <button type="button" class="btn sm" data-kg-new-item data-kg-js hidden aria-controls="<?= $e($newItem) ?>" aria-keyshortcuts="Alt+C"><?= $word('DOC_GRID', 'new_item') ?></button>
<?php endif; ?>
        <button type="button" class="btn sm risky" data-kg-delete hidden></button>
      </span>
      <span class="kg-tools-right">
<?php if ($download !== null): ?>
        <a class="btn sm" href="<?= $u($download) ?>" download><?= $word('DOC_GRID', 'download') ?></a>
<?php endif; ?>
<?php if ($upload !== null): ?>
        <a class="btn sm" href="<?= $e($upload) ?>"><?= $word('DOC_GRID', 'upload') ?></a>
<?php endif; ?>
      </span>
    </div>
    <section class="kg-fetch card" id="kg-fetch" aria-labelledby="kg-fetch-h" data-kg-fetch="<?= $e($fetch['url']) ?>"<?php if ($fetch['order']): ?> data-order<?php endif; ?><?php if ($fetch['open']): ?> data-open<?php endif; ?><?php if (isset($fetch['newest'])): ?> data-newest="<?= $e($fetch['newest']) ?>"<?php endif; ?> hidden<?php foreach (['for', 'choose', 'loading', 'failed', 'again', 'none-all' => 'none_all', 'more', 'tick' => 'tick_all', 'untick', 'left-one' => 'left_one', 'left-many' => 'left_many', 'by-hand' => 'by_hand', 'all-on' => 'all_on', 'changed', 'picked-none' => 'picked_none', 'picked', 'no-price-one' => 'no_price_one', 'no-price-many' => 'no_price_many', 'bare-one' => $fetch['order'] ? 'no_amount_one' : 'no_qty_one', 'bare-many' => $fetch['order'] ? 'no_amount_many' : 'no_qty_many', 'add-none' => 'add_none', 'add-one' => 'add_one', 'add-many' => 'add_many', 'added-one' => 'added_one', 'added-many' => 'added_many', 'keep', 'adding', 'stopped', 'not-added' => 'not_added', 'refused-one' => 'refused_one', 'refused-many' => 'refused_many', 'locked', 'unsure', 'room-none' => 'room_none', 'room-one' => 'room_one', 'room-many' => 'room_many', 'moved', 'waits-one' => 'waits_one', 'waits-many' => 'waits_many', 'other-pack' => 'other_pack', 'restarted', 'kept', 'taken', 'taken-one' => 'taken_one', 'taken-many' => 'taken_many', 'taken-item' => 'taken_item', 'and-more' => 'and_more', 'amount', 'amount-none' => 'amount_none'] as $k => $w): ?> data-w-<?= $e(is_int($k) ? $w : $k) ?>="<?= $e($own($w)) ?>"<?php endforeach; ?> data-w-each="<?= $word('SUPPLIER_ITEMS', 'each') ?>">
      <div class="kg-fetch-head"><h3 id="kg-fetch-h"><?= $word('FETCH', 'button') ?></h3> <button type="button" class="btn ghost sm" data-kg-fetch-close aria-keyshortcuts="Escape"><?= $word('FETCH', 'close') ?></button></div>
      <p class="kg-fetch-for" data-kg-fetch-for hidden></p>
<?php if (!$fetch['order']): ?>
      <p class="kg-fetch-for"><?= $word('FETCH', 'from') ?></p>
<?php endif; ?>
      <div class="filters kg-fetch-filters">
        <label><?= $word('FETCH', 'supplier') ?> <select data-kg-fetch-by><option value=""><?= $word('FETCH', 'all_suppliers') ?></option></select></label>
        <label><?= $word('FETCH', 'brand') ?> <select data-kg-fetch-brand><option value=""><?= $word('FETCH', 'all_brands') ?></option></select></label>
        <label><?= $word('FETCH', 'search') ?> <input type="search" maxlength="100" autocomplete="off" enterkeyhint="search" data-kg-fetch-q></label>
<?php if ($fetch['need']): ?>
        <label class="choice"><input type="checkbox" checked data-kg-fetch-need> <?= $word('FETCH', 'need') ?></label>
<?php endif; ?>
      </div>
      <div class="kg-fetch-ticks"><button type="button" class="btn sm" data-kg-fetch-all hidden></button> <button type="button" class="btn sm" data-kg-fetch-none hidden><?= $word('FETCH', 'untick') ?></button> <span class="kg-fetch-state" data-kg-fetch-state role="status"></span></div>
      <div class="kg-fetch-list" data-kg-fetch-list></div>
      <div class="kg-fetch-bar">
        <span class="kg-fetch-said" data-kg-fetch-said role="status" hidden></span>
        <span class="kg-fetch-sum" data-kg-fetch-sum aria-live="polite"><?= $word('FETCH', 'picked_none') ?></span>
        <button type="button" class="btn" data-kg-fetch-stop hidden><?= $word('FETCH', 'stop') ?></button>
        <button type="button" class="btn soft" data-kg-fetch-add disabled><?= $word('FETCH', 'add_none') ?></button>
      </div>
    </section>
