<?php
// Bond > Release list (CW-1279; PLAN s7, R3-8, R3-9; the selling side's list, docs/decisions.md BW32): the websites show the bond's stock,
// orders are packed only here, so an order the bond covers waits until stock is taken out. Per item: the units of PAID orders short here (the
// take-out it suggests), the checkout holds and the unexplained shortfall here apart (never suggested), the bond's units and its places, how
// long the oldest paid order has waited. "Take out" (bond.record) opens a take-out of the suggestion; posting it is capped again by the paid
// shortage under the lock. No customer, no order's details, no prices.
$items = $list['items'] ?? [];
?>
<?= $head(\CW\Ui\Words::MENU['bond_release']) ?>
<?php if ($list === null): ?>
<p class="note"><?= $word('BOND', 'release_not_ready') ?></p>
<?php elseif (($list['bond'] ?? null) === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<p class="muted"><?= $list['shown'] ? $word('BOND', 'release_shown') : $word('BOND', 'release_hidden') ?></p>
<?php if ($items === []): ?>
<?= $empty(\CW\Ui\Words::BOND['release_none'], '') ?>
<?php else: ?>
<div class="table-wrap">
<table class="stack list bond-release">
  <thead>
    <tr>
      <th scope="col"><?= $word('BOND', 'col_item') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_paid_short') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_apart') ?></th>
      <th scope="col" class="num"><?= $word('BOND', 'col_in_bond') ?></th>
      <th scope="col"><?= $word('BOND', 'col_places') ?></th>
      <th scope="col"><span class="visually-hidden"><?= $word('BOND', 'take_out') ?></span></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($items as $it): ?>
    <tr<?php if ((int) $it['paid_short'] > 0): ?> class="warn"<?php endif; ?>>
      <th scope="row"><?= $e((string) $it['name']) ?><span class="o-sub"><?= $e((string) $it['code']) ?><?php if (($it['oldest_waiting_at'] ?? null) !== null): ?> &middot; <?= $say('BOND', 'waiting_since', \CW\Ui\Html::when(\CW\Clock::db(new \DateTimeImmutable((string) $it['oldest_waiting_at'])))) ?><?php endif; ?></span></th>
      <td class="num" data-label="<?= $word('BOND', 'col_paid_short') ?>"><?= $n((int) $it['paid_short']) ?><?php if ((int) ($it['packs_waiting'] ?? 0) > 0): ?><span class="o-sub"><?= $say('BOND', 'packs_waiting', (int) $it['packs_waiting']) ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_apart') ?>"><?php if ((int) $it['holds_short'] > 0): ?><?= $say('BOND', 'holds_short', (int) $it['holds_short']) ?><?php endif; ?><?php if ((int) $it['deficit'] > 0): ?><span class="o-sub"><?= $say('BOND', 'deficit', (int) $it['deficit']) ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_in_bond') ?>"><?= $n((int) $it['bond_on_hand']) ?></td>
      <td data-label="<?= $word('BOND', 'col_places') ?>"><?= $e(implode(', ', array_map(static fn (array $p): string => $p['code'] . ' (' . $p['qty'] . ')', $it['places'] ?? []))) ?></td>
      <td><?php if ($canRecord && (int) $it['suggest'] > 0): ?><a class="btn sm primary" href="<?= $u('/ui/bond/take-outs/new', ['release' => '1', 'sku' => (string) $it['sku_id'], 'qty' => (string) $it['suggest']]) ?>"><?= $say('BOND', 'take_out_n', (int) $it['suggest']) ?></a><?php endif; ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>
