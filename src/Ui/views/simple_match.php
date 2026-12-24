<?php
// Product matching › Simple matching (docs/decisions.md SM1-SM11; the owner's request of 25 Oct 2026; since 31 Oct the second of Product
// matching's tabs, RD-S1: the same title, line, tabs and More as By item): one row per warehouse product (its CW
// number and name), then one column per store in the owner's order (SimpleMatchController::STORE_ORDER; any other store after them).
// A store's cell lists the website products matched to the row there, each with its name on the store, its ID and its status on the
// store after it (SM11), and a match that waits for a second OK says so. For someone who may decide it has ONE box that is a plain
// dropdown and Apply, behind "Match" in an empty cell and "+" in a cell that has a product (a <details>: no script); the folds of the page
// are one group (name="sm-pick"), so ONE picker and ONE Apply are open at a time, the selected cell's (docs/decisions.md W12.12). The box's list is
// the page's own (SM11: a hidden <ul> that app.js fills from the options fragment and draws under the box, each choice on two lines;
// a browser's <datalist> cut long names). Without app.js the box takes the store's ID, and the product it names comes back chosen in
// the box (and in its list), with a line asking to confirm it (one more Apply). On a phone each row is a card, each cell named by its
// store. A product found by its exact CW number that is joined into another one or not sold any more (its product card) says why under
// its name and has no box in any cell (docs/decisions.md HU5).
$bar = $partial('by_product_bar', []);
?>
<?= $head(\CW\Ui\Words::RD_MATCH['title'], intro: 'simple_match', look: $lookOnly, meta: $word('RD_MATCH', 'sub'), side: $bar) ?>
<?= $partial('by_product_tabs', ['tab' => 'simple', 'count' => null]) ?>
<?php if ($stores === []): ?>
<?= $empty(\CW\Ui\Words::SIMPLE_MATCH['no_stores'], \CW\Ui\Words::BY_PRODUCT['no_stores_text']) ?>
<?php else: ?>
<form class="toolbar sm-find" method="get" action="<?= $e($path) ?>" role="search" aria-label="<?= $word('SIMPLE_MATCH', 'search') ?>" data-leaves="1">
  <div class="tb-search"><span class="ico ico-search" aria-hidden="true"></span><label class="visually-hidden" for="sm-q"><?= $word('SIMPLE_MATCH', 'search') ?></label><input id="sm-q" type="search" name="q" value="<?= $e($text) ?>" maxlength="100" placeholder="<?= $word('SIMPLE_MATCH', 'search_hint') ?>" enterkeyhint="search" data-page-search></div>
  <button type="submit" class="btn"><?= $word('UI', 'search') ?></button>
</form>
<?php if ($saidTop !== null): ?>
<p class="error sm-said" role="alert"><?= $e($saidTop['text']) ?><?php if ($saidTop['link'] !== null): ?> <a href="<?= $e($saidTop['link']) ?>"><?= $word('SIMPLE_MATCH', 'open_page') ?></a><?php endif; ?></p>
<?php endif; ?>
<?php if ($rows === []): ?>
<?php if ($text !== ''): ?>
<?= $empty(\CW\Ui\Words::SIMPLE_MATCH['empty_search'], \CW\Ui\Words::FIND['try_items'], $path, \CW\Ui\Words::SIMPLE_MATCH['clear']) ?>
<?php else: ?>
<?= $empty(\CW\Ui\Words::SIMPLE_MATCH['empty'], \CW\Ui\Words::SIMPLE_MATCH['empty_text']) ?>
<?php endif; ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list simple-match">
  <thead>
    <tr>
      <th scope="col" class="c-item"><?= $word('SIMPLE_MATCH', 'item') ?></th>
<?php foreach ($stores as $s): ?>
      <th scope="col" class="c-store"><?= $e($s['name']) ?></th>
<?php endforeach; ?>
    </tr>
  </thead>
  <tbody>
<?php foreach ($rows as $r): ?>
    <tr id="m-<?= $e($r['id']) ?>"<?php if ($r['here']): ?> class="here"<?php endif; ?>>
      <th scope="row" class="c-head"><span class="sm-code"><?= $e($r['code']) ?></span> <span class="sm-name"><?= $e($r['name'] ?? '') ?></span><?php if ($r['stop'] !== null): ?> <span class="o-sub sm-stop"><?= $e($r['stop']) ?></span><?php endif; ?></th>
<?php foreach ($r['cells'] as $c): ?>
      <td class="c-store" data-label="<?= $e($c['store']) ?>" data-channel="<?= $e($c['channel']) ?>">
<?php if ($c['own'] !== null): ?>
        <span class="muted sm-own"><?= $e($c['own']) ?></span>
<?php endif; ?>
<?php if ($c['items'] !== []): ?>
        <ul class="sm-matched">
<?php foreach ($c['items'] as $m): ?>
          <li class="sm-match<?php if ($m['waiting']): ?> waiting<?php endif; ?>" data-listing-id="<?= $e($m['listing_id']) ?>"><a class="sm-title" href="<?= $e($m['link']) ?>"><?= $e($m['name']) ?></a><?php if ($m['id'] !== null): ?> <span class="sm-id"><?= $e($m['id']) ?></span><?php endif; ?> <span class="sm-site">· <?= $e($m['site']) ?></span><?php if ($m['waiting']): ?> <span class="tag sm-wait"><?= $word('SIMPLE_MATCH', 'waiting') ?></span><?php endif; ?><?php foreach ($m['notes'] as $note): ?> <span class="sm-note"><?= $e($note) ?></span><?php endforeach; ?></li>
<?php endforeach; ?>
        </ul>
<?php endif; ?>
<?php if ($c['said'] !== null): ?>
        <p class="error sm-said" role="alert"><?= $e($c['said']['text']) ?><?php if ($c['said']['link'] !== null): ?> <a href="<?= $e($c['said']['link']) ?>"><?= $word('SIMPLE_MATCH', 'open_page') ?></a><?php endif; ?></p>
<?php endif; ?>
<?php if ($c['add'] !== null): ?>
        <details class="sm-more" name="sm-pick"<?php if ($c['add']['open'] || $c['add']['chosen'] !== null): ?> open<?php endif; ?>>
<?php if ($c['add']['plus']): ?>
          <summary class="btn sm" title="<?= $e($c['add']['more']) ?>"><?= $word('SIMPLE_MATCH', 'add_more') ?><span class="visually-hidden"> <?= $e($c['add']['more']) ?></span></summary>
<?php else: ?>
          <summary class="btn sm" title="<?= $e($c['add']['label']) ?>"><?= $word('SIMPLE_MATCH', 'open_pick') ?></summary>
<?php endif; ?>
        <form class="sm-add" method="post" action="<?= $e($apply) ?>" data-unsaved="1" data-unsaved-text="<?= $word('DOC', 'unsaved') ?>" data-leaves="1"<?php if ($c['add']['typed'] !== ''): ?> data-dirty="1"<?php endif; ?> data-sm-add data-options="<?= $e($c['add']['options']) ?>" data-loading="<?= $word('SIMPLE_MATCH', 'loading') ?>" data-failed="<?= $word('SIMPLE_MATCH', 'failed') ?>" data-choose="<?= $word('SIMPLE_MATCH', 'choose') ?>">
          <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="sku_id" value="<?= $e($r['id']) ?>">
          <input type="hidden" name="channel" value="<?= $e($c['channel']) ?>">
<?php foreach ($keep as $key => $value): ?>
          <input type="hidden" name="<?= $e($key) ?>" value="<?= $e($value) ?>">
<?php endforeach; ?>
<?php if ($c['add']['chosen'] !== null): ?>
          <p class="note sm-confirm" role="status"><?= $word('SIMPLE_MATCH', 'confirm') ?></p>
<?php endif; ?>
          <input type="hidden" name="listing_id" value="<?= $e($c['add']['chosen']['listing_id'] ?? '') ?>">
          <input type="hidden" name="expected_map_version" value="<?= $e($c['add']['chosen']['map_version'] ?? '') ?>">
          <input type="hidden" name="proposal_id" value="<?= $e($c['add']['chosen']['proposal_id'] ?? '') ?>">
          <label class="visually-hidden" for="<?= $e($c['add']['id']) ?>"><?= $e($c['add']['label']) ?></label>
          <span class="sm-box"><input id="<?= $e($c['add']['id']) ?>" type="text" name="pick" value="<?= $e($c['add']['typed']) ?>" maxlength="400" autocomplete="off" placeholder="<?= $word('SIMPLE_MATCH', 'pick_hint') ?>" data-sm-pick> <button type="submit" class="btn sm primary" title="<?= $e($c['add']['title']) ?>"><?= $word('SIMPLE_MATCH', 'apply') ?></button></span>
          <ul class="sm-list" id="<?= $e($c['add']['id']) ?>-list" role="listbox" aria-label="<?= $e($c['add']['label']) ?>" data-sm-list hidden><?php if ($c['add']['chosen'] !== null): ?><li role="option" aria-selected="false" data-label="<?= $e($c['add']['chosen']['label']) ?>" data-listing-id="<?= $e($c['add']['chosen']['listing_id']) ?>" data-map-version="<?= $e($c['add']['chosen']['map_version']) ?>" data-proposal-id="<?= $e($c['add']['chosen']['proposal_id'] ?? '') ?>" data-option="<?= $e($c['add']['chosen']['option']) ?>"><span class="sm-opt-name"><?= $e($c['add']['chosen']['name']) ?></span> <span class="sm-opt-meta"><?= $e($c['add']['chosen']['meta']) ?></span></li><?php endif; ?></ul>
          <p class="sm-msg muted" data-sm-note aria-live="polite" hidden></p>
        </form>
        </details>
<?php endif; ?>
      </td>
<?php endforeach; ?>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php if ($pages > 1): ?>
<nav class="pager" aria-label="<?= $say('QUEUE', 'page', $page_no, $pages) ?>">
<?php if ($prev_link !== null): ?><a href="<?= $e($prev_link) ?>" rel="prev"><?= $word('QUEUE', 'previous') ?></a><?php endif; ?>
  <span><?= $say('QUEUE', 'page', $page_no, $pages) ?></span>
<?php if ($next_link !== null): ?><a href="<?= $e($next_link) ?>" rel="next"><?= $word('QUEUE', 'next') ?></a><?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
