<?php
// The answer of a Bond dropdown (BondController::choicesProducts, choicesPlaces, choicesAdmit; CW-1306, docs/decisions.md BE1-BE5), which app.js draws in
// the list under its search bar. Not a page: no statement, no layout. Its root says what it is (data-bond-fragment: app.js takes nothing else). Each choice
// carries the text its box posts (data-value: "CW-000123 Name", "A1-3"), its code, and what the line needs to know (its units; the one place that holds
// it), and shows its name in full, its CW number (a place: what is on it) and, at the right, the units that matter. One that cannot be chosen says why.
// Fix round (BE24, BE25): a place with nothing on it is marked (data-empty: the script puts one the form uses already after them); nothing found of the allowed
// items, for who may allow one: the page that does it, in a tab of its own.
?>
<div class="bp-answer" data-bond-fragment>
<ul data-bond-choices>
<?php foreach ($rows as $r): ?>
  <li data-value="<?= $e($r['value']) ?>" data-code="<?= $e($r['code']) ?>"<?php if ($r['sku'] !== null): ?> data-sku="<?= $e($r['sku']) ?>"<?php endif; ?><?php if ($r['units'] !== null): ?> data-units="<?= $e($r['units']) ?>"<?php endif; ?><?php if ($r['one'] !== null): ?> data-one="<?= $e($r['one']) ?>"<?php endif; ?><?php if ($r['exact']): ?> data-exact="1"<?php endif; ?><?php if ($r['empty'] ?? false): ?> data-empty="1"<?php endif; ?><?php if ($r['off'] !== null): ?> data-off="1"<?php endif; ?>>
<?php if ($what === 'place'): ?>
    <span class="bp-name"><?= $e($r['code']) ?><?php if ($r['name'] !== ''): ?> <span class="bp-own"><?= $e($r['name']) ?></span><?php endif; ?></span>
<?php if ($r['has'] !== null): ?>
    <span class="bp-code"><?= $e($r['has']) ?></span>
<?php endif; ?>
<?php else: ?>
    <span class="bp-name"><?= $e($r['name']) ?></span>
    <span class="bp-code"><?= $e($r['code']) ?></span>
<?php endif; ?>
<?php if ($r['off'] !== null): ?>
    <span class="bp-right bp-why"><?= $e($r['off']) ?></span>
<?php elseif ($r['right'] !== null): ?>
    <span class="bp-right"><?= $e($r['right']) ?></span>
<?php endif; ?>
  </li>
<?php endforeach; ?>
</ul>
<p data-bond-says><?= $e($says) ?><?php if (($link ?? null) !== null): ?> <a href="<?= $u($link[0]) ?>" target="_blank" rel="noopener"><?= $e($link[1]) ?></a><?php endif; ?></p>
</div>
