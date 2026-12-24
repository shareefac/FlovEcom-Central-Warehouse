<?php
// The list of Fetch items (CW\Ui\FetchItems, docs/decisions.md RF10), which app.js draws in the panel under a document's lines (doc_grid_tools). Not a
// page: no layout. Its root says what it is (data-fetch-fragment: app.js takes nothing else), for which supplier the lines would be (data-supplier,
// data-name), how many there are and how many the next page holds (data-total, data-more), which page this is (data-page; data-again: the first, because the
// pages before the one asked for hold other products now) and what the pages up to it hold (data-seen, sent back with the next one). Each row carries what a
// line of the grid is filled with (the fields of the product box, po_products) and: its product (data-id), every pack the supplier has of it (data-packs),
// the units suggested (data-suggested), its price for the sum (data-e4, 1/10,000 £) and whether "Tick all" leaves it for a person (data-hand). Its boxes
// have no name (never sent with the document).
$order = $order ?? true;
$own = static fn (string $k): string => \CW\Ui\Words::FETCH[$k . ($order ? '' : '_i')] ?? \CW\Ui\Words::FETCH[$k];
?>
<div data-fetch-fragment<?php if ($supplier !== null): ?> data-supplier="<?= $e($supplier['id']) ?>" data-name="<?= $e($supplier['name']) ?>" data-total="<?= $e($total) ?>" data-more="<?= $e($more) ?>" data-page="<?= $e($page) ?>" data-seen="<?= $e($seen) ?>"<?php if ($again): ?> data-again<?php endif; ?><?php endif; ?>>
<?php if ($options !== null): ?>
<select data-fetch-suppliers hidden><option value=""><?= $word('FETCH', 'all_suppliers') ?></option><?php foreach ($options['suppliers'] as $s): ?><option value="<?= $e($s['id']) ?>"><?= $e($s['name']) ?></option><?php endforeach; ?></select>
<select data-fetch-brands hidden><option value=""><?= $word('FETCH', 'all_brands') ?></option><?php foreach ($options['brands'] as $b): ?><option value="<?= $e($b) ?>"><?= $e($b) ?></option><?php endforeach; ?></select>
<?php endif; ?>
<?php if ($supplier === null): ?>
<p class="kg-fetch-none"><?= $e($own('choose')) ?></p>
<?php elseif ($total === 0): ?>
<p class="kg-fetch-none"><?php if ($need): ?><?= $word('FETCH', 'none_need') ?><?php else: ?><?= $word('FETCH', 'none') ?><?php endif; ?><?php if ($filtered): ?> <button type="button" class="btn sm" data-kg-fetch-everyone><?= $word('FETCH', 'none_all') ?></button><?php endif; ?></p>
<?php else: ?>
<div class="table-wrap">
<table class="stack list board reorder-list kg-fetch-table">
  <thead>
    <tr>
      <th scope="col" class="c-item"><?= $word('FETCH', 'product') ?></th>
<?php if (!$order): ?>
      <th scope="col"><?= $word('FETCH', 'their_code') ?></th>
<?php endif; ?>
      <th scope="col" class="num"><?= $word('FETCH', 'in_stock') ?></th>
      <th scope="col" class="num"><?= $word('FETCH', 'way') ?></th>
<?php if ($figures): ?>
      <th scope="col" class="num"><?= $word('FETCH', 'per_day') ?></th>
      <th scope="col" class="num"><?= $word('FETCH', 'days_left') ?></th>
<?php endif; ?>
      <th scope="col" class="num"><?php if ($order): ?><?= $word('FETCH', 'to_order') ?><?php else: ?><?= $word('FETCH', 'qty') ?><?php endif; ?></th>
      <th scope="col" class="num"><?= $word('FETCH', 'price') ?></th>
<?php if ($order): ?>
      <th scope="col"><?= $word('FETCH', 'last_from') ?></th>
<?php endif; ?>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr data-fetch-row data-id="<?= $e($r['id']) ?>" data-si="<?= $e($r['si']) ?>" data-packs="<?= $e($r['packs']) ?>" data-sku="<?= $e($r['sku']) ?>" data-name="<?= $e($r['name']) ?>" data-code="<?= $e($r['code']) ?>" data-pack="<?= $e($r['pack']) ?>" data-upp="<?= $e($r['upp']) ?>" data-their="<?= $e($r['their']) ?>" data-price="<?= $e($r['price']) ?>" data-unit="<?= $e($r['unit']) ?>" data-stock="<?= $e($r['stock']) ?>" data-coming="<?= $e($r['coming']) ?>" data-e4="<?= $e($r['e4'] ?? '') ?>" data-suggested="<?= $e($r['suggested']) ?>"<?php if ($r['hand']): ?> data-hand<?php endif; ?>>
      <th scope="row" class="c-head c-item"><label class="kg-fetch-pick"><input type="checkbox" data-fetch-tick> <span class="o-name"><?= $e($r['name']) ?></span></label><span class="o-sub kg-fetch-what"><?= $e($r['code']) ?><?php if ($r['brand'] !== ''): ?> · <?= $e($r['brand']) ?><?php endif; ?><?php if ($order && $r['their'] !== ''): ?> · <?= $e($r['their']) ?><?php endif; ?> · <?= $e($r['pack']) ?></span>
        <span class="tag" data-fetch-on hidden><?= $e($own('on_this')) ?></span>
<?php foreach ($r['notes'] as $note): ?>
        <span class="o-line"><?= $e($note) ?></span>
<?php endforeach; ?>
        <span class="o-line kg-fetch-why" data-fetch-why role="status" hidden></span></th>
<?php if (!$order): ?>
      <td data-label="<?= $word('FETCH', 'their_code') ?>"><?= $e($r['their'] === '' ? '–' : $r['their']) ?></td>
<?php endif; ?>
      <td class="num" data-label="<?= $word('FETCH', 'in_stock') ?>"><?= $e($r['stock'] === '' ? '–' : \CW\Ui\Html::int($r['stock'])) ?></td>
      <td class="num" data-label="<?= $word('FETCH', 'way') ?>"><?= $e($r['way'] === 0 ? '–' : \CW\Ui\Html::int($r['way'])) ?></td>
<?php if ($figures): ?>
      <td class="num" data-label="<?= $word('FETCH', 'per_day') ?>"><?= $e($r['per_day'] ?? '–') ?></td>
      <td class="num" data-label="<?= $word('FETCH', 'days_left') ?>"><?= $e($r['days_left'] ?? '–') ?></td>
<?php endif; ?>
      <td class="num" data-label="<?php if ($order): ?><?= $word('FETCH', 'to_order') ?><?php else: ?><?= $word('FETCH', 'qty') ?><?php endif; ?>"><input class="packs" type="text" inputmode="numeric" maxlength="7" autocomplete="off" enterkeyhint="next" value="<?= $e($r['amount']) ?>" data-fetch-amount aria-label="<?php if ($order): ?><?= $say('FETCH', 'to_order_of', $r['name']) ?><?php else: ?><?= $say('FETCH', 'qty_of', $r['name']) ?><?php endif; ?>"><?php if ((int) $r['upp'] > 1): ?><span class="o-sub"><?= $say('REORDER', 'pack_of', $r['upp']) ?></span><?php endif; ?></td>
      <td class="num c-cost" data-label="<?= $word('FETCH', 'price') ?>"><?php if ($r['price_now'] === ''): ?><span class="o-sub"><?= $word('FETCH', 'no_price') ?></span><?php else: ?>£<?= $e($r['price_now']) ?><?php if ($r['price_words'] !== null): ?> <span class="o-sub"><?= $e($r['price_words']) ?></span><?php endif; ?><?php if ($r['price_was'] !== null): ?> <span class="tag needs"><?= $e($r['price_was']) ?></span><?php endif; ?><?php endif; ?><?php if ($r['on_file']): ?> <span class="o-sub"><?= $say('FETCH', 'on_line', '£' . $r['price']) ?></span><?php endif; ?></td>
<?php if ($order): ?>
      <td class="kg-fetch-last" data-label="<?= $word('FETCH', 'last_from') ?>"><?php if ($r['last'] === null): ?>–<?php else: ?><?= $e($r['last']['line']) ?><?php if ($r['last']['now'] !== null): ?> <span class="o-sub"><?= $e($r['last']['now']) ?></span><?php endif; ?><?php endif; ?></td>
<?php endif; ?>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<p class="kg-fetch-count" data-fetch-count><?= $say('FETCH', 'showing', \CW\Ui\Html::int(min($total, ($page - 1) * \CW\Ui\FetchItems::SIZE + count($rows))), \CW\Ui\Html::int($total)) ?><?php if ($at !== null): ?> <?= $say('FETCH', 'figures_at', \CW\Ui\Html::when($at)) ?><?php endif; ?></p>
<?php if ($more > 0): ?>
<p class="kg-fetch-more"><button type="button" class="btn sm" data-kg-fetch-more><?= $say('FETCH', 'more', $more) ?></button></p>
<?php endif; ?>
<?php endif; ?>
</div>
