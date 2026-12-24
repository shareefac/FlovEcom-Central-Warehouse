<?php
// The one main button of a Bond page's head whose right side is its own (CW-1306; docs/decisions.md BE10): "+ New take-out" on Take-outs, "Another
// take-out" beside a record just saved. $href null: nothing (the person does not record in the bond).
?>
<?php if ($href !== null): ?>
<a class="btn primary" href="<?= $u($href) ?>"><?php if ($plus): ?><span class="ico ico-plus" aria-hidden="true"></span><?php endif; ?><span><?= $e($label) ?></span></a>
<?php endif; ?>
