<?php
// Profit › Delivery not billed yet (CW-1197; docs/decisions.md DE10, DE12): the days chosen and a shop or all, from THE evaluation of the page's
// one snapshot: the total beside Real profit's own line (same days, same shop, same moment), by day and carrier, the Royal Mail labels priced
// whose units are still to be charged, the prices in use and their basis, the bills loaded per account (a missing week said), each bucket of
// parcels with no estimate (or an estimate of their own) and the parcels themselves, and how close the estimate was (CW's nightly note).
// On a phone each row is a card. Preview: the page for settings.manage only, and it says so.
$P = \CW\Ui\Words::PROFIT;
$gbp = static fn (int $p): string => \CW\Expenses\ExpenseMoney::gbp($p);
$carrierName = static fn (string $c): string => $c === 'dpd' ? 'DPD' : 'Royal Mail';
$products = ['TPL' => 'Royal Mail Tracked 48', 'TPM' => 'Royal Mail Tracked 24', 'TRN' => 'Royal Mail Tracked 24 letterbox', 'SD1' => 'Royal Mail Special Delivery'];
$rateName = static function (string $key) use ($products): string {
    $k = explode('|', $key);
    return $k[0] === 'dpd' ? 'DPD ' . trim(($k[3] ?? '') . ' (' . ($k[2] ?? '') . ')') : ($products[$k[2] ?? ''] ?? 'Royal Mail ' . ($k[2] ?? ''));
};
?>
<?= $head($P['est_title']) ?>
<?= $partial('profit_options', ['period' => $period, 'periods' => $periods, 'from' => $from, 'to' => $to, 'stores' => $stores, 'storeId' => $storeId, 'warn' => $warn]) ?>
<?php if ($mode === 'preview'): ?>
<p class="note" role="status"><?= $word('PROFIT', 'est_preview') ?></p>
<?php endif; ?>
<?php if (!($updating ?? false)): ?>
<p class="muted"><?= $word('PROFIT', 'est_intro') ?> <?= $say('PROFIT', 'est_as_of', \CW\Clock::fromDb((string) $ev['as_of'])->setTimezone(new \DateTimeZone('Europe/London'))->format('H:i')) ?></p>
<p class="est-total"><strong><?= $e(\CW\Ui\Words::say('PROFIT', 'est_total', $gbp((int) $total['total']), (string) $total['parcels'], $gbp((int) $total['pence']), $gbp((int) $total['part_b']))) ?></strong></p>
<p class="muted"><?= $e(\CW\Ui\Words::say('PROFIT', 'est_real_line', $gbp((int) $realLine))) ?> <?= $word('PROFIT', 'est_moves') ?></p>

<h2><?= $word('PROFIT', 'est_days') ?></h2>
<div class="table-wrap">
<table class="stack rp-table est-days">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'est_day') ?></th>
      <th scope="col"><?= $word('PROFIT', 'real_line') ?></th>
      <th scope="col"><?= $word('PROFIT', 'est_carrier') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'est_parcels') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'est_amount') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($days as $d): ?>
    <tr>
      <th scope="row"><?= $e(\CW\Ui\Html::day($d['day'])) ?></th>
      <td data-label="<?= $word('PROFIT', 'real_line') ?>"><?= $e($d['shop']) ?></td>
      <td data-label="<?= $word('PROFIT', 'est_carrier') ?>"><?= $e($carrierName($d['carrier'])) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'est_parcels') ?>"><?= $e(\CW\Ui\Html::int($d['parcels'])) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'est_amount') ?>"><?= $e($gbp($d['pence'])) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>

<h2><?= $word('PROFIT', 'est_part_b') ?></h2>
<?php if ($partB === []): ?>
<p class="muted"><?= $word('PROFIT', 'est_part_b_none') ?></p>
<?php else: ?>
<div class="table-wrap">
<table class="stack rp-table est-part-b">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'est_day') ?></th>
      <th scope="col"><?= $word('PROFIT', 'est_carrier') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'est_labels') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'est_units') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'est_price') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'est_shops_share') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($partB as $g): ?>
    <tr>
      <th scope="row"><?= $e(\CW\Ui\Html::day((string) $g['day'])) ?></th>
      <td data-label="<?= $word('PROFIT', 'est_carrier') ?>"><?= $e($products[$g['product']] ?? (string) $g['product']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'est_labels') ?>"><?= $e(\CW\Ui\Html::int((int) $g['labels'])) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'est_units') ?>"><?= $e(\CW\Ui\Html::int((int) $g['units'])) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'est_price') ?>"><?= $e($gbp((int) $g['price'])) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'est_shops_share') ?>"><?= $e($gbp((int) $g['share'])) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<h2><?= $word('PROFIT', 'est_rates') ?></h2>
<ul class="est-rates">
<?php foreach ($ev['rates'] as $k => $r): ?>
<?php if ($r['basis'] === 'day'): ?>
  <li><?= $e(\CW\Ui\Words::say('PROFIT', 'est_rate_day', $rateName($k), $gbp((int) $r['pence']), \CW\Ui\Html::day((string) $r['day']), (string) $r['parcels'])) ?></li>
<?php elseif ($r['basis'] === 'bill'): ?>
  <li><?= $e(\CW\Ui\Words::say('PROFIT', 'est_rate_bill', $rateName($k), $gbp((int) $r['pence']), (string) $r['invoice_no'], (string) $r['parcels'])) ?></li>
<?php else: ?>
  <li><?= $e(\CW\Ui\Words::say('PROFIT', 'est_rate_manifests', $rateName($k), $gbp((int) $r['pence']), (string) $r['manifests'], (string) $r['parcels'])) ?></li>
<?php endif; ?>
<?php endforeach; ?>
</ul>

<h2><?= $word('PROFIT', 'est_accounts') ?></h2>
<ul class="est-accounts">
<?php foreach ($ev['accounts'] as $a): ?>
<?php if ($a['state'] !== 'active') { continue; } ?>
<?php $label = ($a['carrier'] === 'dpd' ? 'DPD ' : 'Royal Mail ') . $a['no']; ?>
  <li><?php if ($a['through'] === null): ?><?= $e(\CW\Ui\Words::say('PROFIT', 'est_through_none', $label)) ?><?php else: ?><?= $e(\CW\Ui\Words::say('PROFIT', 'est_through', $label, \CW\Ui\Html::day((string) $a['through']))) ?><?php endif; ?>
<?php if ($a['gap_after'] !== null): ?> <?= $chip('needs', \CW\Ui\Words::say('PROFIT', 'est_missing', $label, \CW\Ui\Html::day((string) $a['gap_after']), \CW\Ui\Html::day((string) $a['gap_next']))) ?><?php endif; ?></li>
<?php endforeach; ?>
<?php foreach ($ev['unread'] as $unr): ?>
  <li><?= $e(\CW\Ui\Words::say('PROFIT', 'est_unread', (string) ($names[$unr['ch']] ?? $unr['shop']), (string) ($ev['accounts'][$unr['rate_acct']]['no'] ?? ''), \CW\Ui\Html::day((string) $unr['from']))) ?></li>
<?php endforeach; ?>
</ul>

<h2><?= $word('PROFIT', 'est_buckets') ?></h2>
<div class="table-wrap">
<table class="stack rp-table est-buckets">
  <tbody>
<?php foreach ($buckets as $k => $count): ?>
<?php if (!isset($P['est_bucket_' . $k])) { continue; } ?>
    <tr><th scope="row"><?= $word('PROFIT', 'est_bucket_' . $k) ?></th><td class="num"><?= $e(\CW\Ui\Html::int((int) $count)) ?></td></tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>

<?php if ($exitsPending ?? false): ?>
<p class="muted est-ended-pending"><?= $word('PROFIT', 'est_ended_pending') ?></p>
<?php endif; ?>
<?php if ($listed !== []): ?>
<h2><?= $e(\CW\Ui\Words::say('PROFIT', 'est_listed', (string) \CW\Profit\ProfitViews::ROW_LIMIT)) ?></h2>
<div class="table-wrap">
<table class="stack rp-table est-listed">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'est_order_col') ?></th>
      <th scope="col"><?= $word('PROFIT', 'real_line') ?></th>
      <th scope="col"><?= $word('PROFIT', 'est_carrier') ?></th>
      <th scope="col"><?= $word('PROFIT', 'est_label_day') ?></th>
      <th scope="col"><?= $word('PROFIT', 'est_why') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($listed as $p): ?>
    <tr>
      <th scope="row"><a href="<?= $e($p['href']) ?>"><?= $e((string) $p['order_ref']) ?></a></th>
      <td data-label="<?= $word('PROFIT', 'real_line') ?>"><?= $e($p['shop']) ?></td>
      <td data-label="<?= $word('PROFIT', 'est_carrier') ?>"><?= $e($carrierName((string) $p['carrier'])) ?></td>
      <td data-label="<?= $word('PROFIT', 'est_label_day') ?>"><?= $e(\CW\Ui\Html::day((string) $p['label_day'])) ?></td>
      <td data-label="<?= $word('PROFIT', 'est_why') ?>"><?= $e(\CW\Ui\Controller\ProfitController::estWords($p)) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<h2><?= $word('PROFIT', 'est_close') ?></h2>
<?php if ($panel === null): ?>
<p class="muted est-close-unavailable"><?= $word('PROFIT', 'est_close_unavailable') ?></p>
<?php elseif ($panel === []): ?>
<p class="muted"><?= $word('PROFIT', 'est_close_none') ?></p>
<?php else: ?>
<ul class="est-close">
<?php foreach ($panel as $w): ?>
  <li><?= $e(\CW\Ui\Words::say('PROFIT', 'est_close_row', (string) ($names[$w['shop']] ?? $w['shop']), $carrierName($w['carrier']), \CW\Ui\Html::day($w['week']),
      \CW\Ui\Html::day($w['night']), $gbp($w['expected']), $gbp($w['billed']))) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<?php endif; ?>
