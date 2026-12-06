<?php
// Profit › one order (docs/decisions.md PR27): its money (goods sold ex VAT, buying cost, profit and margin, with its re-sends' cost when
// it has re-sends; delivery charged and refunded; the refunds not on a line; the shop's order total: what it asked for, PR147; no profit or
// margin while it is not paid), its lines as one row per product,
// cost of one unit, where the cost came from and state (PR84: their units counted; sale ex VAT, cost, profit and margin added up; cancelled,
// free, back in stock, refunded or no longer on the order said in words), its parcels and its re-sends. Read only.
// Delivery on its own table, never in the goods margin (0077, docs/decisions.md DL23): delivery charged (no VAT, less refunded), what its
// parcels' carrier bill lines and the collections on it cost, its re-sends' when it is a first order, and delivery after its cost; each
// parcel with its bill lines or "not billed yet".
// Its PayPal money (0080, docs/decisions.md PPF16): each PayPal row on it (a sale's fee, a refund's fee back, a chargeback's money and fees),
// the day it counts on and what it costs; none: no table. Its Global Payments card fee (0084, GPF11): estimated at the rate of the amount the
// card was charged, or its share of the month's invoice; none: nothing shown.
// CW-1153 (the Codex review of bd9104d, M7 and M8): the goods, cost, re-send cost and profits above are OURS (ProfitViews::split(), the same
// calculation as Profit by order's rows); the selling shop's own goods on the order (and its own goods re-sent) are in a table of their own.
// CW-1204 (0090, docs/decisions.md PC6): its points and coupons as its shop sent them (connector 0.4.21): one row per entry (points spent
// with their value, each coupon by its code; one given back on a refund says so), their total; when they differ from the discount on the order's
// lines by more than a few pence, a note says both; a list kept from an earlier snapshot (the newest had none) says so; none: "none used"; no
// list from its shop: "not sent by this shop yet".
// The swap release (docs/decisions.md SW7): an original's swaps' cost and its profit with them; a swap-only sub order says it is a swap; the links
// of the order (its lines "Swapped for <item> (sent on order <link>) - not on the shelf", or what each line of a sub order was sent in place
// of), a link not counted yet with what is missing. Nothing customer-facing.
$o = $order;
$ours = $split['ours'];
$shopOwn = $split['own'];
$sale = (int) $ours['goods'];
$cost = (int) $ours['cost'];
$resendCost = (int) $ours['resend_cost'];
$sourceWords = ['erp_at_sale' => \CW\Ui\Words::PROFIT['source_erp_at_sale'], 'cw_cost' => \CW\Ui\Words::PROFIT['source_cw_cost'],
    'estimate' => \CW\Ui\Words::PROFIT['source_estimate'], 'none' => \CW\Ui\Words::PROFIT['source_none']];
?>
<?= $head(\CW\Ui\Words::say('PROFIT', 'order_title', $o['order_no'] !== '' ? (string) $o['order_no'] : (string) $o['order_ref']), intro: 'profit_order',
    aside: $explain('profit_cost', \CW\Ui\Words::PROFIT['cost_from']), back: ['/ui/profit/orders', \CW\Ui\Words::PROFIT['back']]) ?>
<?php if ($o['paid_at'] === null): ?>
<p class="note" role="status"><?= $word('PROFIT', 'unpaid') ?></p>
<?php elseif ($ours['no_cost'] > 0 || $ours['resend_unknown']): ?>
<p class="note" role="status"><?= $word('PROFIT', 'incomplete_note') ?></p>
<?php elseif ($ours['pending'] > 0): ?>
<p class="note" role="status"><?= $word('PROFIT', 'pending_note') ?></p>
<?php endif; ?>
<?php if ($split['any_own']): ?>
<p class="muted"><?= $word('PROFIT', 'own_order_note') ?></p>
<?php endif; ?>
<?php if ((int) ($o['swap_only'] ?? 0) === 1): ?>
<p class="note swap-only" role="status"><?= $word('PROFIT', 'swap_only_note') ?></p>
<?php endif; ?>
<?php if ($o['parent_ref'] !== null && ((int) $clone_goods_inc !== 0 || (int) $o['delivery_charged_inc'] !== 0)): ?>
<p class="note" role="status"><?= $say('PROFIT', 'resend_not_counted', \CW\Ui\Html::money((int) $clone_goods_inc / 100),
    \CW\Ui\Html::money((int) $o['delivery_charged_inc'] / 100)) ?></p>
<?php endif; ?>
<div class="table-wrap">
<table class="stack rp-table profit-order-money">
  <tbody>
    <tr><th scope="row"><?= $word('PROFIT', 'store') ?></th><td><?= $e($o['store']) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'status') ?></th><td><?= $e($o['status']) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'placed') ?></th><td><?= $when($o['placed_at']) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'paid') ?></th><td><?= $when($o['paid_at']) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'gateway') ?></th><td><?= $e($gateway_words) ?></td></tr>
<?php if ($parent_href !== null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'resends') ?></th><td><a href="<?= $e($parent_href) ?>"><?= $say('PROFIT', 'resend_of', (string) $o['parent_ref']) ?></a></td></tr>
<?php endif; ?>
<?php if ($sub_href !== null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'order') ?></th><td><a href="<?= $e($sub_href) ?>"><?= $say('PROFIT', 'sub_of', (string) $o['sub_of']) ?></a></td></tr>
<?php endif; ?>
    <tr><th scope="row"><?= $word('PROFIT', 'goods') ?></th><td class="num"><?= $money($sale / 100) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'cost') ?></th><td class="num"><?= $money($cost / 100) ?></td></tr>
<?php if ($o['paid_at'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'profit') ?></th><td class="num"><?= $word('PROFIT', 'unpaid_profit') ?></td></tr>
<?php elseif ($ours['profit'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'profit') ?></th><td class="num"><?= $word('PROFIT', 'unknown') ?> <span class="muted"><?= $word('PROFIT', 'incomplete') ?></span></td></tr>
<?php else: ?>
    <tr><th scope="row"><?= $word('PROFIT', 'profit') ?></th><td class="num"><?= $money($ours['profit'] / 100) ?> (<?= $e(\CW\Profit\ProfitViews::pct((int) ($o['swap_only'] ?? 0) === 1 ? null : \CW\Profit\ProfitMath::marginBp($ours['profit'] + (int) $ours['swap_out'], $sale))) ?>)</td></tr>
<?php endif; ?>
<?php if ((int) $o['resends'] > 0 || (int) $o['resend_cost'] !== 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'resend_cost') ?></th><td class="num"><?= $money($resendCost / 100) ?></td></tr>
<?php if ($o['paid_at'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'with_resends') ?></th><td class="num"><?= $word('PROFIT', 'unpaid_profit') ?></td></tr>
<?php elseif ($ours['with_resends'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'with_resends') ?></th><td class="num"><?= $word('PROFIT', 'unknown') ?> <span class="muted"><?= $word('PROFIT', 'incomplete') ?></span></td></tr>
<?php else: ?>
    <tr><th scope="row"><?= $word('PROFIT', 'with_resends') ?></th><td class="num"><?= $money($ours['with_resends'] / 100) ?> (<?= $e(\CW\Profit\ProfitViews::pct(\CW\Profit\ProfitMath::marginBp($ours['with_resends'], $sale))) ?>)</td></tr>
<?php endif; ?>
<?php endif; ?>
<?php if ((int) ($o['swaps'] ?? 0) > 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'swap_cost') ?></th><td class="num"><?= $money($ours['swap_cost'] / 100) ?></td></tr>
<?php if ($o['paid_at'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'with_swaps') ?></th><td class="num"><?= $word('PROFIT', 'unpaid_profit') ?></td></tr>
<?php elseif ($ours['with_swaps'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'with_swaps') ?></th><td class="num"><?= $word('PROFIT', 'unknown') ?> <span class="muted"><?= $word('PROFIT', 'incomplete') ?></span></td></tr>
<?php else: ?>
    <tr><th scope="row"><?= $word('PROFIT', 'with_swaps') ?></th><td class="num"><?= $money($ours['with_swaps'] / 100) ?> (<?= $e(\CW\Profit\ProfitViews::pct(\CW\Profit\ProfitMath::marginBp($ours['with_swaps'], $sale))) ?>)</td></tr>
<?php endif; ?>
<?php endif; ?>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery_method') ?></th><td><?= $e((string) ($o['delivery_method'] ?? '')) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery') ?></th><td class="num"><?= $money((int) $o['delivery_ex'] / 100) ?></td></tr>
<?php if ((int) $o['delivery_refund_inc'] > 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery_refund') ?></th><td class="num"><?= $money((int) $o['delivery_refund_inc'] / 100) ?></td></tr>
<?php endif; ?>
<?php if ((int) $o['order_refund_inc'] > 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'order_refund') ?></th><td class="num"><?= $money((int) $o['order_refund_inc'] / 100) ?></td></tr>
<?php endif; ?>
    <tr><th scope="row"><?= $word('PROFIT', 'grand') ?></th><td class="num"><?= $money((int) $o['grand_inc'] / 100) ?></td></tr>
  </tbody>
</table>
</div>
<?php if ($split['any_own']): ?>

<h2><?= $say('PROFIT', 'own_order_table', (string) $o['store']) ?></h2>
<div class="table-wrap">
<table class="stack rp-table profit-order-own">
  <tbody>
    <tr><th scope="row"><?= $word('PROFIT', 'own_units') ?></th><td class="num"><?= $n($shopOwn['units']) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'goods') ?></th><td class="num"><?= $money($shopOwn['goods'] / 100) ?></td></tr>
<?php if ($shopOwn['refund'] !== 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'own_refund_share') ?></th><td class="num"><?= $money($shopOwn['refund'] / 100) ?></td></tr>
<?php endif; ?>
    <tr><th scope="row"><?= $word('PROFIT', 'cost') ?></th><td class="num"><?= $money($shopOwn['cost'] / 100) ?></td></tr>
<?php if ($o['paid_at'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'profit') ?></th><td class="num"><?= $word('PROFIT', 'unpaid_profit') ?></td></tr>
<?php elseif ($shopOwn['profit'] === null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'profit') ?></th><td class="num"><?= $word('PROFIT', 'unknown') ?> <span class="muted"><?= $word('PROFIT', 'incomplete') ?></span></td></tr>
<?php else: ?>
    <tr><th scope="row"><?= $word('PROFIT', 'profit') ?></th><td class="num"><?= $money($shopOwn['profit'] / 100) ?> (<?= $e(\CW\Profit\ProfitViews::pct(\CW\Profit\ProfitMath::marginBp($shopOwn['profit'], $shopOwn['goods']))) ?>)</td></tr>
<?php endif; ?>
<?php if ((int) ($o['swaps'] ?? 0) > 0 && (int) $shopOwn['swap_cost'] !== 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'swap_cost') ?></th><td class="num"><?= $money($shopOwn['swap_cost'] / 100) ?></td></tr>
<?php endif; ?>
<?php if ((int) $o['resends'] > 0 || (int) $o['resend_cost'] !== 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'resend_cost') ?></th><td class="num"><?= $money($shopOwn['resend_cost'] / 100) ?></td></tr>
<?php if ($o['paid_at'] !== null): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'with_resends') ?></th><td class="num"><?php if ($shopOwn['with_resends'] === null): ?><?= $word('PROFIT', 'unknown') ?> <span class="muted"><?= $word('PROFIT', 'incomplete') ?></span><?php else: ?><?= $money($shopOwn['with_resends'] / 100) ?><?php endif; ?></td></tr>
<?php endif; ?>
<?php endif; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($swap_links !== []): ?>

<h2><?= $word('PROFIT', 'swap_table') ?></h2>
<ul class="swap-links">
<?php foreach ($swap_links as $sw): ?>
  <li class="<?= $e($sw['resolved'] === 1 ? 'swap-counted' : 'swap-not-counted') ?>"><?php if ($sw['mine_is_original']): ?><?= $say('PROFIT', 'swapped_for', (string) ($sw['b_name'] ?? \CW\Ui\Words::say('PROFIT', 'swap_line', (string) $sw['b_line_id']))) ?> <a href="<?= $e($sw['sub_href']) ?>"><?= $e($sw['sub_ref']) ?></a><?php else: ?><?= $say('PROFIT', 'sent_for', (string) ($sw['a_name'] ?? \CW\Ui\Words::say('PROFIT', 'swap_line', (string) $sw['a_line_id']))) ?> <?php if ($sw['orig_href'] !== null): ?><a href="<?= $e($sw['orig_href']) ?>"><?= $e($sw['orig_ref']) ?></a><?php else: ?>-<?php endif; ?><?php endif; ?><?php if ($sw['reason'] !== null): ?> - <?= $e(\CW\Ui\Words::SWAP_REASON[$sw['reason']] ?? $sw['reason']) ?><?php endif; ?><?php if ($sw['resolved'] !== 1 && $sw['why'] !== null): ?> <span class="muted"><?= $say('PROFIT', 'swap_not_counted', \CW\Ui\Words::SWAP_WHY[$sw['why']] ?? $sw['why']) ?></span><?php endif; ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>

<h2><?= $word('PROFIT', 'disc_table') ?></h2>
<?php if ($discounts === null): ?>
<p class="muted"><?= $word('PROFIT', 'disc_not_sent') ?></p>
<?php elseif ($discounts['entries'] === []): ?>
<p class="muted"><?= $word('PROFIT', 'disc_none') ?></p>
<?php else: ?>
<div class="table-wrap">
<table class="stack rp-table profit-order-discounts">
  <tbody>
<?php foreach ($discounts['entries'] as $dx): ?>
    <tr><th scope="row"><?php if ($dx['kind'] === 'points'): ?><?= $say('PROFIT', 'disc_points', (int) $dx['points']) ?><?php elseif ($dx['code'] !== null): ?><?= $say('PROFIT', 'disc_coupon', (string) $dx['code']) ?><?php else: ?><?= $word('PROFIT', 'disc_coupon_nocode') ?><?php endif; ?><?php if ($dx['refunded']): ?> <span class="muted"><?= $word('PROFIT', 'disc_refunded') ?></span><?php endif; ?></th><td class="num"><?= $money($dx['amount_inc'] / 100) ?></td></tr>
<?php endforeach; ?>
    <tr class="rp-total"><th scope="row"><?= $word('PROFIT', 'disc_total') ?></th><td class="num"><?= $money($discounts['total'] / 100) ?></td></tr>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php if ($discounts !== null && $discounts['older']): ?>
<p class="muted"><?= $word('PROFIT', 'disc_older') ?></p>
<?php endif; ?>
<?php if ($discounts !== null && $discounts['differs']): ?>
<p class="note disc-differs" role="status"><?= $say('PROFIT', 'disc_differs', \CW\Ui\Html::money($discounts['order_discount'] / 100), \CW\Ui\Html::money($discounts['total'] / 100)) ?></p>
<?php endif; ?>

<h2><?= $word('PROFIT', 'delivery_table') ?></h2>
<?php if ($o['parent_ref'] !== null): ?>
<p class="note"><?= $word('PROFIT', 'delivery_resend_note') ?></p>
<?php endif; ?>
<?php if (\CW\Profit\DeliveryEstimates::updating()): ?>
<p class="note est-updating" role="status"><?= $word('PROFIT', 'est_updating') ?></p>
<?php endif; ?>
<?php if ($delivery['not_billed'] > 0): ?>
<p class="note"><?= $say('PROFIT', array_filter($delivery['parcels'], static fn (array $p): bool => ($p['estimate'] ?? null) !== null) !== [] ? 'not_billed_note_est' : 'not_billed_note', (string) $delivery['not_billed']) ?></p>
<?php endif; ?>
<div class="table-wrap">
<table class="stack rp-table profit-order-delivery">
  <tbody>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery_charged_ex') ?></th><td class="num"><?= $money((int) $o['delivery_ex'] / 100) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery_cost_own') ?></th><td class="num"><?= $money($delivery['cost'] / 100) ?></td></tr>
<?php if ((int) $o['resends'] > 0 || $delivery['resend_lines'] > 0): ?>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery_cost_resends') ?></th><td class="num"><?= $money($delivery['resend_cost'] / 100) ?></td></tr>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery_after_resends') ?></th><td class="num"><?= $money(((int) $o['delivery_ex'] - $delivery['cost'] - $delivery['resend_cost']) / 100) ?></td></tr>
<?php else: ?>
    <tr><th scope="row"><?= $word('PROFIT', 'delivery_after') ?></th><td class="num"><?= $money(((int) $o['delivery_ex'] - $delivery['cost']) / 100) ?></td></tr>
<?php endif; ?>
  </tbody>
</table>
</div>
<?php if ($paypal !== []): ?>

<h2><?= $word('PROFIT', 'paypal_table') ?></h2>
<p class="muted"><?= $word('PROFIT', 'paypal_table_note') ?></p>
<div class="table-wrap">
<table class="stack rp-table profit-order-paypal">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'paypal_day') ?></th>
      <th scope="col"><?= $word('PROFIT', 'paypal_what') ?></th>
      <th scope="col"><?= $word('PROFIT', 'paypal_counts_on') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'paypal_cost') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($paypal as $pp): ?>
    <tr>
      <td data-label="<?= $word('PROFIT', 'paypal_day') ?>"><?= $e(\CW\Ui\Html::day($pp['day'])) ?></td>
      <td data-label="<?= $word('PROFIT', 'paypal_what') ?>"><?= $e(\CW\Ui\Words::PROFIT['paypal_kind_' . $pp['kind']] ?? $pp['code']) ?> <span class="muted">(<?= $e($pp['code']) ?>)</span></td>
<?php if ($pp['counts_on'] === null): ?>
      <td data-label="<?= $word('PROFIT', 'paypal_counts_on') ?>"><?= $word('PROFIT', 'paypal_order_day') ?></td>
<?php else: ?>
      <td data-label="<?= $word('PROFIT', 'paypal_counts_on') ?>"><?= $e(\CW\Ui\Html::day($pp['counts_on'])) ?></td>
<?php endif; ?>
      <td class="num" data-label="<?= $word('PROFIT', 'paypal_cost') ?>"><?= $money($pp['pence'] / 100) ?></td>
    </tr>
<?php endforeach; ?>
    <tr class="rp-total">
      <th scope="row" colspan="3"><?= $word('PROFIT', 'paypal_total') ?></th>
      <td class="num" data-label="<?= $word('PROFIT', 'paypal_total') ?>"><?= $money(array_sum(array_column($paypal, 'pence')) / 100) ?></td>
    </tr>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php if (($gp ?? null) !== null): ?>

<h2><?= $word('PROFIT', $gp['month'] === null ? 'pay_table' : 'gp_table') ?></h2>
<?php if ($gp['state'] === 'unknown'): ?>
<p class="gp-order-fee"><?= $chip('needs', \CW\Ui\Words::PROFIT['pay_order_unknown']) ?></p>
<?php else: ?>
<p class="gp-order-fee"><?= $money($gp['fee'] / 100) ?> <?php if ($gp['state'] === 'estimate'): ?><?= $chip('waiting', \CW\Ui\Words::PROFIT['real_gp_estimated']) ?> <span class="muted"><?= $e(\CW\Ui\Words::say('PROFIT', 'gp_order_estimate', (string) $gp['rate'], \CW\Expenses\ExpenseMoney::gbp($gp['base']))) ?></span><?php elseif ($gp['month'] === null): ?><span class="muted"><?= $e(\CW\Ui\Words::PROFIT['pay_order_actual']) ?></span><?php else: ?><span class="muted"><?= $e(\CW\Ui\Words::say('PROFIT', 'gp_order_actual', (string) $gp['month'], \CW\Expenses\ExpenseMoney::gbp($gp['base']))) ?></span><?php endif; ?></p>
<?php endif; ?>
<?php endif; ?>

<h2><?= $word('PROFIT', 'lines') ?></h2>
<div class="table-wrap">
<table class="stack rp-table profit-order-lines">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'item') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'units') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'goods') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'unit_cost') ?></th>
      <th scope="col"><?= $word('PROFIT', 'cost_from') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'cost') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'profit') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'margin') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($lines as $l): ?>
    <tr>
      <th scope="row"><?php if ($l['sku_id'] !== null): ?><?php if (($itemLinks ?? true) === true): ?><a href="<?= $u('/ui/items/' . (int) $l['sku_id']) ?>"><?= $e((string) ($l['sku_name'] ?? '')) ?></a><?php else: ?><?= $e((string) ($l['sku_name'] ?? '')) ?><?php endif; ?> <span class="muted"><?= $e((string) ($l['sku_code'] ?? '')) ?></span><?php else: ?><?= $say('PROFIT', 'variant', (string) $l['variant_id']) ?><?php endif; ?><?php if ((int) $l['cancelled'] === 1): ?> <span class="muted"><?= $word('PROFIT', 'cancelled') ?></span><?php endif; ?><?php if ((int) $l['is_free'] === 1): ?> <span class="muted"><?= $word('PROFIT', 'free') ?></span><?php endif; ?><?php if ((int) $l['restocked'] === 1): ?> <span class="muted"><?= $word('PROFIT', 'restocked') ?></span><?php endif; ?><?php if ((int) $l['refund_inc'] > 0): ?> <span class="muted"><?= $word('PROFIT', 'refunded') ?></span><?php endif; ?><?php if ($l['removed_at'] !== null): ?> <span class="muted"><?= $word('PROFIT', 'removed') ?></span><?php endif; ?><?php if (($l['item_owner'] ?? null) !== null): ?> <?= $chip('info', \CW\Ui\Words::PROFIT['own_line']) ?><?php endif; ?></th>
      <td class="num" data-label="<?= $word('PROFIT', 'units') ?>"><?= $n($l['units']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'goods') ?>"><?= $money((int) $l['sale_ex'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'unit_cost') ?>"><?php if ($l['unit_cost_e4'] !== null): ?><?= $e(\CW\Profit\ProfitViews::price((int) $l['unit_cost_e4'])) ?><?php endif; ?></td>
      <td data-label="<?= $word('PROFIT', 'cost_from') ?>"><?= $e($l['cost_source'] === null ? \CW\Ui\Words::PROFIT['source_open'] : $sourceWords[(string) $l['cost_source']]) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'cost') ?>"><?= $money((int) $l['cost'] / 100) ?></td>
<?php if ($o['paid_at'] === null): ?>
      <td class="num" data-label="<?= $word('PROFIT', 'profit') ?>"><?= $word('PROFIT', 'unpaid_profit') ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'margin') ?>"><?= $word('PROFIT', 'unpaid_profit') ?></td>
<?php elseif ((int) $l['units'] > 0 && (int) $l['restocked'] === 0 && ($l['cost_source'] === null || $l['cost_source'] === 'none')): ?>
      <td class="num" data-label="<?= $word('PROFIT', 'profit') ?>"><?= $word('PROFIT', 'unknown') ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'margin') ?>"><?= $word('PROFIT', 'unknown') ?></td>
<?php else: ?>
      <td class="num" data-label="<?= $word('PROFIT', 'profit') ?>"><?= $money($l['profit'] / 100) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'margin') ?>"><?= $e(\CW\Profit\ProfitViews::pct($l['margin_bp'])) ?></td>
<?php endif; ?>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>

<h2><?= $word('PROFIT', 'parcels') ?></h2>
<?php if ($parcels === []): ?>
<p class="muted"><?= $word('PROFIT', 'no_parcels') ?></p>
<?php else: ?>
<div class="table-wrap">
<table class="stack rp-table profit-order-parcels">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'tracking') ?></th>
      <th scope="col"><?= $word('PROFIT', 'carrier') ?></th>
      <th scope="col"><?= $word('PROFIT', 'service') ?></th>
      <th scope="col"><?= $word('PROFIT', 'status') ?></th>
      <th scope="col"><?= $word('PROFIT', 'label_at') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'bill') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($parcels as $p): ?>
    <tr>
      <th scope="row"><?= $e((string) ($p['tracking_no'] ?? '')) ?><?php if ($p['removed_at'] !== null): ?> <span class="muted"><?= $word('PROFIT', 'removed') ?></span><?php endif; ?></th>
      <td data-label="<?= $word('PROFIT', 'carrier') ?>"><?= $e($p['carrier']) ?></td>
      <td data-label="<?= $word('PROFIT', 'service') ?>"><?= $e($p['service']) ?></td>
      <td data-label="<?= $word('PROFIT', 'status') ?>"><?= $e($p['status']) ?></td>
      <td data-label="<?= $word('PROFIT', 'label_at') ?>"><?= $when($p['label_at']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'bill') ?>"><?php if (($p['estimate'] ?? null) !== null): ?><?php if ($p['bill_lines'] !== [] || ($p['pooled'] ?? null) !== null): ?><?= $say('PROFIT', 'bill_line', \CW\Ui\Html::money($p['bill_cost'] / 100), implode(', ', $p['bills'])) ?> <?php endif; ?><span class="muted"><?= $e(\CW\Ui\Controller\ProfitController::estWords($p['estimate'])) ?></span><?php elseif ($p['not_billed']): ?><span class="muted"><?= $word('PROFIT', 'not_billed') ?></span><?php elseif ($p['bill_lines'] === [] && ($p['pooled'] ?? null) === null): ?><span class="muted">-</span><?php else: ?><?= $say('PROFIT', 'bill_line', \CW\Ui\Html::money($p['bill_cost'] / 100), implode(', ', $p['bills'])) ?><?php endif; ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if (($delivery['by_reference'] ?? null) !== null): ?>
<p class="muted by-reference"><?= $say('PROFIT', 'by_reference_line', \CW\Ui\Html::money($delivery['by_reference']['pence'] / 100), implode(', ', $delivery['by_reference']['bills'])) ?></p>
<?php endif; ?>

<?php if ($delivery['collections'] !== []): ?>
<h2><?= $word('PROFIT', 'collections') ?></h2>
<div class="table-wrap">
<table class="stack rp-table profit-order-collections">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'collection_date') ?></th>
      <th scope="col"><?= $word('PROFIT', 'collection_bill') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'collection_cost') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($delivery['collections'] as $c): ?>
    <tr>
      <th scope="row"><?= $day($c['line_date']) ?></th>
      <td data-label="<?= $word('PROFIT', 'collection_bill') ?>"><?= $e(strtoupper((string) $c['carrier']) . ' ' . (string) $c['invoice_no']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'collection_cost') ?>"><?= $money((int) $c['cost'] / 100) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($resends !== []): ?>
<h2><?= $word('PROFIT', 'resends_list') ?></h2>
<div class="table-wrap">
<table class="stack rp-table profit-order-resends">
  <thead>
    <tr>
      <th scope="col"><?= $word('PROFIT', 'order') ?></th>
      <th scope="col"><?= $word('PROFIT', 'paid') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'units') ?></th>
      <th scope="col" class="num"><?= $word('PROFIT', 'cost') ?></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($resends as $i => $r): ?>
    <tr>
      <th scope="row"><a href="<?= $e($resend_href[$i]) ?>"><?= $e((string) ($r['order_no'] !== '' ? $r['order_no'] : $r['order_ref'])) ?></a></th>
      <td data-label="<?= $word('PROFIT', 'paid') ?>"><?= $when($r['paid_at']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'units') ?>"><?= $n($r['units']) ?></td>
      <td class="num" data-label="<?= $word('PROFIT', 'cost') ?>"><?= $money((int) $r['cost'] / 100) ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
