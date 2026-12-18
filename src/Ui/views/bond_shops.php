<?php
// Bond > Set-up > Shops (CW-1279; PLAN s6, R3-3, R3-4; the owner's Way 1, 18 Dec 2026: "this one. i am ok with the risk"; docs/decisions.md
// BW33): the switch "Show bond stock on the shops": on, the websites that sell from the warehouse here show the bond's stock too (orders are
// still packed only here: stock comes over by a take-out); off, the stock here only. Its state now, who changed it last, when and why; the
// websites it covers; the change (the stock controller, bond.setup) with its reason, through the selling side's service.
$on = (bool) ($state['on'] ?? false);
?>
<?= $head(\CW\Ui\Words::SEGMENT['bond_shops'], chips: $on ? $chip('done', \CW\Ui\Words::BOND['shops_on_chip']) : $chip('off', \CW\Ui\Words::BOND['shops_off_chip'])) ?>
<?php if ($error !== null): ?>
<p class="error" role="alert" data-code="<?= $e($errorCode) ?>"><?= $e($error) ?></p>
<?php endif; ?>
<section class="card bond-shops" aria-label="<?= $word('BOND', 'facts') ?>">
  <p><?= $on ? $word('BOND', 'shops_on_text') : $word('BOND', 'shops_off_text') ?></p>
<?php if ($last['at'] !== null): ?>
  <p class="muted"><?= $say('BOND', 'shops_last', (string) $last['by'], \CW\Ui\Html::when($last['at'])) ?><?php if ($last['reason'] !== null): ?> &middot; <?= $e($last['reason']) ?><?php endif; ?></p>
<?php endif; ?>
<?php if (($state['channels'] ?? []) !== []): ?>
  <ul class="plain">
<?php foreach ($state['channels'] as $c): ?>
    <li><?= $e((string) $c['name']) ?> &middot; <?= $c['shows'] ? $word('BOND', 'shows_yes') : $word('BOND', 'shows_no') ?></li>
<?php endforeach; ?>
  </ul>
<?php endif; ?>
</section>
<?php if (!$ready): ?>
<p class="note"><?= $word('BOND', 'switch_not_ready') ?></p>
<?php else: ?>
<form class="record bond-switch" method="post" action="<?= $u('/ui/bond/shops') ?>">
  <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="seen" value="<?= $e((string) ($state['version'] ?? '')) ?>">
  <input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>">
  <p class="hint"><?= $on ? $word('BOND', 'switch_off_hint') : $word('BOND', 'switch_on_hint') ?></p>
  <label><?= $word('BOND', 'reason') ?> <textarea name="reason" rows="2" minlength="3" maxlength="500" required><?= $e((string) ($typed['reason'] ?? '')) ?></textarea></label>
  <p class="actions"><button type="submit" class="btn<?= $on ? '' : ' primary' ?>"><?= $on ? $word('BOND', 'switch_off') : $word('BOND', 'switch_on') ?></button></p>
</form>
<?php endif; ?>
