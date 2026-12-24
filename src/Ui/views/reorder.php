<?php
// Purchasing › Reorder › What to buy, a report with the suggestion list first (the owner's approved TP_Report; docs/decisions.md W9.11):
// More at the head's right (the download, the sales data and its upkeep, the brands, the days left out, the sales history), what the last
// "Create draft orders" made, the figures strip (products to buy, will run out, cost, when the figures were worked out), one search box
// and the Show row; then the suggestions grouped will run out, to buy, enough for now, each group a coloured heading with its count over a
// card with its colour on the left edge, and ONE "Create draft orders" in the bar at the bottom of the list (doc.PO.post). The draft form
// carries what it did (row_count first, FormOnce, the filters). "Buy for" (docs/decisions.md BF8): beside the search, the usual order cycles, the
// presets and a typed number of days (it wins); the figures strip says the days chosen, and the draft form carries them (BF6).
// CW-1303 (RF1-RF8): the figures and the groups' counts are the whole list's; a row says who it was last bought from, what is on its way, since when it
// is out, why it cannot be ordered (its box is shut), and "Supplier has none" (buttons of the draft form with an address of their own). Its first button is
// a shut one: Enter in a box never sends the page. "Tick all", what is ticked in £ and Enter to the next amount: app.js, "reorder-list".
$bar = $partial('reorder_bar', ['rows' => $rows, 'query' => $query, 'history' => $history, 'channelNames' => $channelNames, 'canManage' => $canManage,
    'figures' => $figures, 'stockCw' => $filters['stock'] === 'cw', 'page' => $page]);
$latest = null;
$stale = $figures['failed'] || $history['demand_stale'] || $history['failed'] !== null;
foreach ($history['channels'] as $c) {
    $latest = $latest === null || (string) $c['to'] > $latest ? (string) $c['to'] : $latest;
    $stale = $stale || $c['stale'];
}
?>
<div class="doc-head">
<?= $head(\CW\Ui\Words::MENU['reorder'], intro: 'reorder', look: $lookOnly, side: $bar) ?>
</div>
<?php if ($error !== null): ?>
<p class="error" role="alert"><?= $e($error) ?></p>
<?php endif; ?>
<?php if ($created !== null): ?>
<section class="card box" aria-labelledby="created-h">
  <h2 id="created-h"><?= $word('REORDER', 'made') ?></h2>
<?php if ($created['drafts'] === []): ?>
  <p class="note"><?= $word('REORDER', 'made_none') ?></p>
<?php else: ?>
  <ul class="plain">
<?php foreach ($created['drafts'] as $d): ?>
    <li><a href="<?= $u('/ui/purchasing/orders/' . $d['id']) ?>"><?= $e($d['line']) ?></a><?php if ($d['no_price_text'] !== null): ?> <span class="tag needs"><?= $e($d['no_price_text']) ?></span><?php endif; ?><?php if ($d['below_minimum']): ?> <span class="tag needs"><?= $say('REORDER', 'below_minimum', \CW\Ui\Html::money($d['min_order_value'])) ?></span><?php endif; ?></li>
<?php endforeach; ?>
  </ul>
<?php endif; ?>
<?php if ($created['skipped'] !== []): ?>
  <h3><?= $word('REORDER', 'not_ordered') ?></h3>
  <ul class="plain">
<?php foreach ($created['skipped'] as $s): ?>
    <li><a href="<?= $u('/ui/purchasing/reorder/items/' . $s['sku_id']) ?>"><?= $e($s['name']) ?></a> <span class="muted"><?= $e($s['code']) ?></span> – <?= $e($s['reason']) ?></li>
<?php endforeach; ?>
<?php if ($created['more'] > 0): ?>
    <li class="muted"><?= $say('REORDER', 'and_more', $created['more']) ?></li>
<?php endif; ?>
  </ul>
<?php endif; ?>
</section>
<?php endif; ?>

<section class="doc-progress rp-figs rp-keep" aria-label="<?= $word('REORDER', 'figures') ?>">
  <div class="doc-step"><p class="doc-step-label"><?php if ($filters['show'] === 'need'): ?><?= $word('REORDER', 'fig_to_buy') ?><?php else: ?><?= $word('REORDER', 'fig_listed') ?><?php endif; ?></p><p class="doc-step-big"><?= $n($total) ?></p><?php if ($buyFor['days'] !== null): ?><p class="step-sub"><?= $say('REORDER_BUY_FOR', 'chosen', $buyFor['words']) ?> <?= $e($buyFor['made_of']) ?></p><?php endif; ?></div>
  <div class="doc-step"><p class="doc-step-label"><?= $word('REORDER', 'fig_urgent') ?></p><p class="doc-step-big"><?= $n($strip['urgent']) ?></p><?php if ($pages > 1): ?><p class="step-sub"><?= $word('REORDER_ROW', 'whole') ?></p><?php endif; ?></div>
  <div class="doc-step"><p class="doc-step-label"><?= $word('REORDER', 'fig_value') ?></p><p class="doc-step-big"><?= $e($strip['value']) ?></p><?php if ($pages > 1): ?><p class="step-sub"><?= $word('REORDER_ROW', 'whole') ?></p><?php endif; ?><?php if ($strip['no_price'] === 1): ?><p class="step-sub"><?= $word('REORDER_ROW', 'no_price_one') ?></p><?php elseif ($strip['no_price'] > 1): ?><p class="step-sub"><?= $say('REORDER_ROW', 'no_price_many', $strip['no_price']) ?></p><?php endif; ?></div>
  <div class="doc-step"><p class="doc-step-label"><?= $word('REORDER', 'fig_worked') ?></p><p class="doc-step-big"><?php if ($filters['stock'] === 'cw' && $figures['at'] !== null): ?><?= $when($figures['at']) ?><?php elseif ($history['computed_at'] !== null): ?><?= $when($history['computed_at']) ?><?php else: ?><?= $word('REORDER', 'fig_never') ?><?php endif; ?></p><?php if ($latest !== null): ?><p class="step-sub"><?= $say('REORDER', 'fig_sales_to', \CW\Ui\Html::day($latest)) ?></p><?php endif; ?><?php if ($stale): ?><p><?= $chip('needs', \CW\Ui\Words::REORDER['fig_old']) ?></p><?php endif; ?></div>
</section>

<?php if ($history['channels'] === [] && $history['own_waiting']): ?>
<p class="note"><?= $word('REORDER', 'own_waiting') ?></p>
<?php elseif ($history['channels'] === []): ?>
<p class="note"><?= $word('REORDER', 'no_data') ?> <?= $word('REORDER', 'no_data_text') ?></p>
<?php endif; ?>
<?php if ($history['failed'] !== null): ?>
<p class="note"><?= $e(\CW\Ui\Words::say('REORDER', 'build_failed', \CW\Ui\Html::day($history['failed']))) ?></p>
<?php endif; ?>
<?php if ($buyFor['waiting'] > 0): ?>
<p class="note"><?= $say('REORDER_BUY_FOR', 'waiting', $figures['minutes']) ?></p>
<?php endif; ?>
<?php // Its own address: a refused press draws this page at the press's address, which takes no GET. ?>
<form class="toolbar" method="get" action="/ui/purchasing/reorder" aria-label="<?= $word('UI', 'filter') ?>" data-leaves="1">
  <div class="tb-search"><span class="ico ico-search" aria-hidden="true"></span><label class="visually-hidden" for="tb-q"><?= $word('REORDER', 'product') ?></label><input id="tb-q" type="search" name="q" value="<?= $e($filters['q']) ?>" maxlength="100" placeholder="<?= $word('REORDER', 'product_hint') ?>"></div>
  <div class="tb-state tb-buyfor">
    <label for="tb-buyfor"><?= $word('REORDER_BUY_FOR', 'label') ?></label>
    <select id="tb-buyfor" name="buy_for">
<?php foreach ($buyFor['options'] as $o): ?>
      <option value="<?= $e($o['value']) ?>"<?php if ($o['selected']): ?> selected<?php endif; ?>><?= $e($o['words']) ?></option>
<?php endforeach; ?>
    </select>
    <label class="visually-hidden" for="tb-days"><?= $word('REORDER_BUY_FOR', 'typed') ?></label>
    <input id="tb-days" class="tb-days" type="number" name="buy_days" value="" min="<?= $e($buyFor['min']) ?>" max="<?= $e($buyFor['max']) ?>" step="1" inputmode="numeric" placeholder="<?= $say('REORDER_BUY_FOR', 'typed_hint', $buyFor['min'], $buyFor['max']) ?>">
    <button type="submit" class="btn sm"><?= $word('REORDER_BUY_FOR', 'go') ?></button>
  </div>
<?php if ($filters['later']): ?>
  <input type="hidden" name="later" value="1">
<?php endif; ?>
  <?= $showStart() ?>
  <div class="tb-state">
    <label for="tb-show"><?= $word('REORDER', 'show') ?></label>
    <select id="tb-show" name="show">
      <option value="need"<?php if ($filters['show'] === 'need'): ?> selected<?php endif; ?>><?= $word('REORDER', 'show_need') ?></option>
      <option value="all"<?php if ($filters['show'] === 'all'): ?> selected<?php endif; ?>><?= $word('REORDER', 'show_all') ?></option>
    </select>
    <label class="choice tb-check"><input type="checkbox" name="urgent" value="1"<?php if ($filters['urgent']): ?> checked<?php endif; ?>> <?= $word('REORDER', 'urgent') ?></label>
    <label class="choice tb-check"><input type="checkbox" name="below" value="1"<?php if ($filters['below']): ?> checked<?php endif; ?>> <?= $word('REORDER_ENGINE', 'below') ?></label>
  </div>
  <div class="tb-state">
    <label class="visually-hidden" for="tb-brand"><?= $word('REORDER', 'brand') ?></label>
    <select id="tb-brand" name="brand">
      <option value=""><?= $word('REORDER', 'any_brand') ?></option>
<?php foreach ($brands as $b): ?>
      <option value="<?= $e($b) ?>"<?php if ($filters['brand'] !== null && mb_strtolower($filters['brand']) === mb_strtolower($b)): ?> selected<?php endif; ?>><?= $e($b) ?></option>
<?php endforeach; ?>
    </select>
    <label class="visually-hidden" for="tb-supplier"><?= $word('REORDER', 'supplier') ?></label>
    <select id="tb-supplier" name="supplier">
      <option value=""><?= $word('REORDER', 'any_supplier') ?></option>
<?php foreach ($suppliers as $s): ?>
      <option value="<?= $e($s['id']) ?>"<?php if ($filters['supplier'] === $s['id']): ?> selected<?php endif; ?>><?= $e($s['name']) ?></option>
<?php endforeach; ?>
    </select>
    <label class="visually-hidden" for="tb-stock"><?= $word('REORDER', 'stock') ?></label>
    <select id="tb-stock" name="stock">
      <option value="cw"<?php if ($filters['stock'] === 'cw'): ?> selected<?php endif; ?>><?= $word('REORDER', 'stock_cw') ?></option>
      <option value="site"<?php if ($filters['stock'] === 'site'): ?> selected<?php endif; ?>><?= $word('REORDER', 'stock_site') ?></option>
    </select>
    <button type="submit" class="btn sm"><?= $word('DOC_LIST', 'show') ?></button>
  </div>
  <?= $showEnd() ?>
<?php if ($filtered): ?>
  <div class="tb-end"><a class="btn ghost sm" href="/ui/purchasing/reorder"><?= $word('REORDER', 'clear') ?></a></div>
<?php endif; ?>
</form>
<?php if ($moreFrom !== null): ?>
<p class="note rl-note"><?= $e($moreFrom['text']) ?><?php if ($moreFrom['href'] !== null): ?> <a href="<?= $e($moreFrom['href']) ?>"><?= $word('REORDER_ROW', 'more_from_go') ?></a><?php endif; ?></p>
<?php endif; ?>
<?php if ($filters['later']): ?>
<p class="note rl-note"><?= $word('REORDER_ROW', 'away_list') ?> <a href="<?= $u('/ui/purchasing/reorder', ['later' => null] + $query) ?>"><?= $word('REORDER_ROW', 'away_back') ?></a></p>
<?php elseif ($away['n'] > 0): ?>
<p class="note rl-note"><?php if ($away['n'] === 1): ?><?= $word('REORDER_ROW', 'away_one') ?><?php else: ?><?= $say('REORDER_ROW', 'away_many', $away['n']) ?><?php endif; ?><?php if ($away['fast'] === 1): ?> <?= $word('REORDER_ROW', $away['n'] === 1 ? 'away_fast_only' : 'away_fast_one') ?><?php elseif ($away['fast'] > 1): ?> <?= $say('REORDER_ROW', 'away_fast_many', $away['fast']) ?><?php endif; ?> <a href="<?= $u('/ui/purchasing/reorder', ['later' => '1'] + $query) ?>"><?= $word('REORDER_ROW', 'away_show') ?></a></p>
<?php endif; ?>
<?php if ($canDraft): // ticked, and not on the page the press came back to (RF7): a refused press names them here, app.js after any other ?>
<p class="note rl-note" data-rl-gone role="status" data-one="<?= $word('REORDER_ROW', 'gone_one') ?>" data-many="<?= $word('REORDER_ROW', 'gone_many') ?>" data-had="<?= $word('REORDER_ROW', 'gone_had') ?>" data-more="<?= $word('REORDER', 'and_more') ?>"<?php if ($gone === null): ?> hidden<?php endif; ?>><?= $e($gone) ?></p>
<?php endif; ?>

<?php if ($rows === [] && $filters['later']): ?>
<?= $empty(\CW\Ui\Words::REORDER_ROW['away_none'], '', '/ui/purchasing/reorder', \CW\Ui\Words::REORDER_ROW['away_back']) ?>
<?php elseif ($rows === [] && $filtered): ?>
<?= $empty(\CW\Ui\Words::REORDER['none_filter'], \CW\Ui\Words::REORDER['none_filter_text'], '/ui/purchasing/reorder', \CW\Ui\Words::REORDER['clear']) ?>
<?php elseif ($rows === []): ?>
<?= $empty(\CW\Ui\Words::REORDER['none'], $filters['show'] === 'need' ? \CW\Ui\Words::REORDER['none_text'] : '') ?>
<?php else: ?>
<p class="muted rl-order"><?= $word('REORDER_ROW', 'fastest') ?></p>
<?php if ($canDraft): ?>
<form class="reorder" method="post" action="/ui/purchasing/reorder/draft" data-unsaved="1" data-unsaved-text="<?= $word('DOC', 'unsaved') ?>" data-leaves="1" data-rl="1" data-changed="<?= $word('REORDER_ROW', 'kept_changed') ?>">
  <button type="submit" disabled hidden><?= $word('REORDER_ROW', 'no_enter') ?></button>
  <input type="hidden" name="row_count" value="<?= $e(count($rows)) ?>">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="form_key" value="<?= $e($formKey) ?>">
  <input type="hidden" name="stock" value="<?= $e($filters['stock']) ?>">
  <input type="hidden" name="brand" value="<?= $e($filters['brand']) ?>">
  <input type="hidden" name="supplier" value="<?= $e($filters['supplier']) ?>">
  <input type="hidden" name="q" value="<?= $e($filters['q']) ?>">
  <input type="hidden" name="show" value="<?= $e($filters['show']) ?>">
  <input type="hidden" name="urgent" value="<?= $e($filters['urgent'] ? '1' : '') ?>">
  <input type="hidden" name="below" value="<?= $e($filters['below'] ? '1' : '') ?>">
  <input type="hidden" name="buy_for" value="<?= $e($buyFor['days'] ?? '') ?>">
  <input type="hidden" name="later" value="<?= $e($filters['later'] ? '1' : '') ?>">
  <input type="hidden" name="page" value="<?= $e($page) ?>">
  <input type="hidden" name="hidden_seen" value="<?= $e(implode(',', array_column(array_filter($rows, static fn (array $r): bool => $r['later'] !== null && $r['later']['hides']), 'sku_id'))) ?>">
  <input type="hidden" name="hand_seen" value="<?= $e(implode(',', array_column(array_filter($rows, static fn (array $r): bool => $r['hand']), 'sku_id'))) ?>">
  <input type="hidden" name="suggested_seen" value="<?= $e(implode(',', array_map(static fn (array $r): string => $r['sku_id'] . ':' . (int) $r['packs'], $rows))) ?>">
<?php endif; ?>
<?php foreach ($groups as $g): ?>
<div class="grp-block doc-group <?= $e($g['tone']) ?>">
  <h3 class="grp-title"><button class="grp-toggle" type="button" aria-expanded="true" aria-controls="g-<?= $e($g['key']) ?>"><?= $e($g['name']) ?></button> <span class="grp-count"><?php if (count($g['rows']) < $g['total']): ?><?= $say('REORDER_ROW', 'group_of', count($g['rows']), $g['total']) ?><?php elseif (count($g['rows']) === 1): ?><?= $word('REORDER', 'group_one') ?><?php else: ?><?= $say('REORDER', 'group_many', count($g['rows'])) ?><?php endif; ?></span></h3>
<?php if ($canDraft): ?>
  <p class="rl-ticks" data-rl-ticks hidden><button type="button" class="btn sm" data-rl-all="1" aria-label="<?= $say('REORDER_ROW', 'tick_label', $g['name']) ?>"><?= $word('REORDER_ROW', 'tick') ?></button> <button type="button" class="btn sm" data-rl-all="0" aria-label="<?= $say('REORDER_ROW', 'untick_label', $g['name']) ?>"><?= $word('REORDER_ROW', 'untick') ?></button></p>
<?php endif; ?>
  <div class="table-wrap doc-board" id="g-<?= $e($g['key']) ?>">
  <table class="stack list board doc-list reorder reorder-list">
    <thead>
      <tr>
        <th scope="col" class="c-item"><?= $word('REORDER', 'product') ?></th>
        <th scope="col" class="num"><?= $word('REORDER', 'sells_a_day') ?></th>
        <th scope="col" class="num"><?php if ($filters['stock'] === 'site'): ?><?= $word('REORDER', 'have_site') ?><?php else: ?><?= $word('REORDER', 'have') ?><?php endif; ?></th>
<?php if ($canDraft): ?>
        <th scope="col"><?= $word('REORDER', 'buy') ?></th>
<?php endif; ?>
        <th scope="col" class="num"><?= $word('REORDER', 'suggest') ?></th>
        <th scope="col" class="num c-cost"><?= $word('REORDER', 'value_label') ?></th>
      </tr>
    </thead>
    <tbody>
<?php foreach ($g['rows'] as $r): ?>
      <tr>
        <th scope="row" class="c-head c-item"><a class="o-name" href="<?= $u('/ui/purchasing/reorder/items/' . $r['sku_id']) ?>"><?= $e($r['code']) ?></a><span class="o-sub"><?= $e($r['name']) ?><?php if ($r['brand'] !== null): ?> · <?= $e($r['brand']) ?><?php endif; ?></span><span class="o-sub"><?php if ($r['supplier'] !== null): ?><?= $e($r['supplier_name'] ?? $r['supplier']) ?><?php else: ?><?= $word('REORDER', 'no_supplier') ?><?php endif; ?></span>
<?php if ($r['last_words'] !== null): ?>
          <span class="o-sub"><?= $e($r['last_words']['last']) ?></span>
<?php if ($r['last_words']['now'] !== null): ?>
          <span class="o-sub"><?= $e($r['last_words']['now']) ?></span>
<?php endif; ?>
<?php endif; ?>
<?php foreach ($r['flag_list'] as $fl): ?>
<?php if ($fl['word'] !== $g['name'] && !($canDraft && in_array($r['cannot'], ['no_supplier', 'supplier_inactive', 'supplier_waiting'], true) && in_array($fl['flag'], ['no_supplier', 'supplier_draft', 'supplier_pending_approval', 'supplier_inactive'], true))): ?>
          <?= $chip($fl['tone'], $fl['word']) ?>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($r['draft'] !== null): ?>
          <span class="o-line"><?= $say('REORDER', 'on_draft', $r['in_drafts']) ?> – <a href="<?= $u('/ui/purchasing/orders/' . $r['draft']) ?>"><?= $word('REORDER', 'open_draft') ?></a>. <?= $e($r['draft_note']) ?></span>
<?php endif; ?>
<?php if ($r['way'] !== null): ?>
          <span class="o-line"><?= $e($r['way']['words']) ?>. <?= $e($r['way']['note']) ?><?php if ($r['way']['links']): ?><?php foreach ($r['way']['invoices'] as $i): ?> <a href="<?= $u('/ui/purchasing/invoices/' . $i['id']) ?>"><?= $say('REORDER_ROW', 'way_open', $i['number']) ?></a><?php endforeach; ?><?php endif; ?></span>
<?php endif; ?>
<?php if ($r['later'] !== null): ?>
          <span class="o-line"><?= $e($r['later']['words']) ?><?php if ($canDraft && $canManage): ?> <button class="btn sm" type="submit" formaction="/ui/purchasing/reorder/later" formnovalidate name="again" value="<?= $e($r['sku_id'] . ':' . $r['later']['supplier_id']) ?>" aria-label="<?= $say('REORDER_ROW', $r['later']['hides'] ? 'again_label' : 'again_note_label', $r['name']) ?>" data-keep="1"><?php if ($r['later']['hides']): ?><?= $word('REORDER_ROW', 'again') ?><?php else: ?><?= $word('REORDER_ROW', 'again_note') ?><?php endif; ?></button><?php endif; ?></span>
<?php endif; ?>
<?php if ($canDraft && $r['cannot'] !== null): ?>
          <span class="o-line rl-cannot" id="no-<?= $e($r['sku_id']) ?>"><?= $say('REORDER_ROW', 'cannot', \CW\Ui\Words::of('REORDER_ROW', 'no_' . $r['cannot'])) ?><?php if ($r['cannot'] === 'no_supplier'): ?> <a href="<?= $u('/ui/items/' . $r['sku_id']) ?>"><?= $word('REORDER_ROW', 'set_one') ?></a><?php endif; ?></span>
<?php endif; ?>
<?php if ($r['kept_changed']): ?>
          <span class="inline-alert" role="alert"><?= $word('REORDER_ROW', 'kept_changed') ?></span>
<?php endif; ?>
          <div class="rl-more">
          <details class="why">
            <summary><?= $word('REORDER', 'why') ?></summary>
            <p><?php foreach ($r['why'] as $sentence): ?><?= $e($sentence) ?> <?php endforeach; ?></p>
            <details class="why maths">
              <summary><?= $word('REORDER', 'maths') ?></summary>
              <p><?= $e($r['explain']) ?></p>
            </details>
          </details>
<?php if ($canDraft && $canManage && $r['later'] === null && $r['packs'] > 0 && $r['supplier_id'] !== null): ?>
          <details class="rl-later">
            <summary><?= $word('REORDER_ROW', 'later') ?></summary>
            <p><?= $word('REORDER_ROW', 'later_ask') ?><?php foreach ($laterDays as $d): ?> <button class="btn sm" type="submit" formaction="/ui/purchasing/reorder/later" formnovalidate name="later" value="<?= $e($r['sku_id'] . ':' . $r['supplier_id'] . ':' . $d . ':' . $r['read_at']) ?>" aria-label="<?= $say('REORDER_ROW', 'later_label', $r['name'], $d) ?>" data-keep="1"><?= $say('REORDER_ROW', 'later_days', $d) ?></button><?php endforeach; ?></p>
          </details>
<?php endif; ?>
          </div>
        </th>
        <td class="num" data-label="<?= $word('REORDER', 'sells_a_day') ?>"><?= $e($r['per_day']) ?></td>
        <td class="num" data-label="<?php if ($filters['stock'] === 'site'): ?><?= $word('REORDER', 'have_site') ?><?php else: ?><?= $word('REORDER', 'have') ?><?php endif; ?>"><?= $say('REORDER', 'have_line', $r['available'], $r['on_order']) ?> <span class="o-sub"><?= $say('REORDER', 'days_left', $r['days_left']) ?></span><?php if ((int) ($r['safety_stock'] ?? 0) > 0): ?> <span class="o-sub"><?= $say('REORDER_ENGINE', 'safety_stock', (int) $r['safety_stock']) ?></span><?php endif; ?></td>
<?php if ($canDraft): ?>
        <td data-label="<?= $word('REORDER', 'buy') ?>"><label class="choice"><input type="checkbox" name="pick_<?= $e($r['sku_id']) ?>" value="1" data-rl-tick="1" data-name="<?= $e($r['name']) ?>" data-upp="<?= $e($r['upp']) ?>" data-price="<?= $e($r['price_e4'] ?? '') ?>"<?php if ($r['hand']): ?> data-hand="1"<?php endif; ?><?php if ($r['ticked']): ?> checked<?php endif; ?><?php if ($r['cannot'] !== null): ?> disabled aria-describedby="no-<?= $e($r['sku_id']) ?>"<?php endif; ?>> <span class="visually-hidden"><?= $say('REORDER', 'buy_label', $r['name']) ?></span></label></td>
<?php endif; ?>
        <td class="num" data-label="<?= $word('REORDER', 'suggest') ?>"><?php if ($canDraft): ?><input class="packs" type="number" name="packs_<?= $e($r['sku_id']) ?>" value="<?= $e($r['amount']) ?>" min="0" max="1000000" step="1" enterkeyhint="next" data-rl-amount="<?= $e((int) $r['packs']) ?>" aria-label="<?= $say('REORDER', 'packs_label', $r['name']) ?>"><input type="hidden" name="si_<?= $e($r['sku_id']) ?>" value="<?= $e($r['supplier_item_id'] ?? '') ?>"><input type="hidden" name="upp_<?= $e($r['sku_id']) ?>" value="<?= $e($r['upp']) ?>"><?php else: ?><?= $n($r['packs']) ?><?php endif; ?>
<?php if ($r['upp'] > 1): ?>
          <span class="o-sub"><?= $say('REORDER', 'pack_of', $r['upp']) ?></span>
<?php endif; ?>
        </td>
        <td class="num c-cost" data-label="<?= $word('REORDER', 'value_label') ?>"><span data-rl-cost><?= $e($r['value'] === '' ? '–' : $r['value']) ?></span><?php if ($r['price'] !== ''): ?> <span class="o-sub"><?= $say('REORDER', 'per_pack', $r['price']) ?></span><?php endif; ?><?php if ($r['price_words'] !== null): ?> <span class="o-sub"><?= $e($r['price_words']) ?></span><?php endif; ?><?php if ($r['price_was'] !== null): ?> <span class="tag needs"><?= $e($r['price_was']) ?></span><?php endif; ?></td>
      </tr>
<?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endforeach; ?>
<?php if ($pages > 1): ?>
<nav class="pager" aria-label="<?= $say('REORDER', 'page', $page, $pages) ?>">
<?php if ($page > 1): ?>
  <a href="<?= $u('/ui/purchasing/reorder', ['page' => $page - 1] + $query) ?>" rel="prev"><?= $word('REORDER', 'previous') ?></a>
<?php endif; ?>
  <span><?= $say('REORDER', 'page', $page, $pages) ?></span>
<?php if ($page < $pages): ?>
  <a href="<?= $u('/ui/purchasing/reorder', ['page' => $page + 1] + $query) ?>" rel="next"><?= $word('REORDER', 'next') ?></a>
<?php endif; ?>
</nav>
<?php endif; ?>
<?php if ($canDraft): ?>
  <div class="doc-bar">
    <span class="doc-bar-note"><?= $word('REORDER', 'create_text') ?></span>
    <span class="rl-picked" data-rl-picked hidden aria-live="polite" data-text="<?= $word('REORDER_ROW', 'picked') ?>" data-one="<?= $word('REORDER_ROW', 'items_one') ?>" data-many="<?= $word('REORDER_ROW', 'items_many') ?>" data-no-price="<?= $word('REORDER_ROW', 'picked_no_price') ?>" data-none="<?= $word('REORDER_ROW', 'picked_none') ?>"></span>
    <button type="submit" class="btn primary"><?= $word('REORDER', 'create') ?></button>
  </div>
</form>
<?php endif; ?>
<?php endif; ?>
