<?php
// Bond > Release list (CW-1279; PLAN s7, R3-8, R3-9; the selling side's list, docs/decisions.md BW32): the websites show the bond's stock,
// orders are packed only here, so an order the bond covers waits until stock is taken out. Per item: the units of PAID orders short here (the
// take-out it suggests), the checkout holds and the unexplained shortfall here apart (never suggested), the bond's units and its places, how
// long the oldest paid order has waited. "Take out" (bond.record) opens a take-out of the suggestion; posting it is capped again by the paid
// shortage under the lock. No customer, no order's details, no prices.
// CW-1306 (docs/decisions.md BE18): only an item with something to do is a row of the list: a paid order waits, or it stands below 0 here, in plain words
// (what is only in a basket not paid yet is said beside them, never a row: nothing to do for it). The other items the bond holds are said once, in one
// line under it, not as rows of 0.
$items = array_values(array_filter($list['items'] ?? [], static fn (array $i): bool => (int) $i['paid_short'] > 0 || (int) $i['deficit'] > 0));
$quiet = count($list['items'] ?? []) - count($items);
?>
<?= $head(\CW\Ui\Words::MENU['bond_release']) ?>
<?php if ($list === null): ?>
<p class="note"><?= $word('BOND', 'release_not_ready') ?></p>
<?php elseif (($list['bond'] ?? null) === null): ?>
<?= $partial('bond_none') ?>
<?php else: ?>
<p class="muted"><?= $word('BOND', $list['shown'] ? 'release_shown' : 'release_hidden') ?></p>
<?php if ($items === []): ?>
<?= $empty(\CW\Ui\Words::BOND['release_none'], $quiet === 0 ? '' : ($quiet === 1 ? \CW\Ui\Words::BOND['release_quiet_one'] : \CW\Ui\Words::say('BOND', 'release_quiet', $quiet))) ?>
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
      <th scope="col" class="bond-do"><span class="visually-hidden"><?= $word('BOND', 'take_out') ?></span></th>
    </tr>
  </thead>
  <tbody>
<?php foreach ($items as $it): ?>
    <tr<?php if ((int) $it['paid_short'] > 0): ?> class="warn"<?php endif; ?>>
      <th scope="row"><?= $e((string) $it['name']) ?><span class="o-sub"><?= $e((string) $it['code']) ?><?php if (($it['oldest_waiting_at'] ?? null) !== null): ?> &middot; <?= $say('BOND', 'waiting_since', \CW\Ui\Html::when(\CW\Clock::db(new \DateTimeImmutable((string) $it['oldest_waiting_at'])))) ?><?php endif; ?></span></th>
      <td class="num" data-label="<?= $word('BOND', 'col_paid_short') ?>"><?= $n((int) $it['paid_short']) ?><?php if ((int) ($it['packs_waiting'] ?? 0) > 0): ?><span class="o-sub"><?= $say('BOND', 'packs_waiting', (int) $it['packs_waiting']) ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_apart') ?>"><?php if ((int) $it['holds_short'] > 0): ?><?= $n((int) $it['holds_short']) ?><span class="o-sub"><?= $word('BOND', 'holds_short') ?></span><?php endif; ?><?php if ((int) $it['deficit'] > 0): ?><?= $n((int) $it['deficit']) ?><span class="o-sub"><?= $word('BOND', 'deficit') ?></span><?php endif; ?></td>
      <td class="num" data-label="<?= $word('BOND', 'col_in_bond') ?>"><?= $n((int) $it['bond_on_hand']) ?></td>
      <td data-label="<?= $word('BOND', 'col_places') ?>"><?= $e(implode(', ', array_map(static fn (array $p): string => $p['code'] . ' (' . \CW\Ui\Html::int((int) $p['qty']) . ')', $it['places'] ?? []))) ?></td>
      <td class="bond-do"><?php if ($canRecord && (int) $it['suggest'] > 0): ?><a class="btn sm" href="<?= $u('/ui/bond/take-outs/new', ['release' => '1', 'sku' => (string) $it['sku_id'], 'qty' => (string) $it['suggest']]) ?>"><?= $say('BOND', 'take_out_n', (int) $it['suggest']) ?></a><?php endif; ?></td>
    </tr>
<?php endforeach; ?>
  </tbody>
</table>
</div>
<?php if ($quiet > 0): ?>
<p class="muted bond-quiet"><?php if ($quiet === 1): ?><?= $word('BOND', 'release_quiet_one') ?><?php else: ?><?= $say('BOND', 'release_quiet', $quiet) ?><?php endif; ?></p>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
