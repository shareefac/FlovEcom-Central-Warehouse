<?php
// The one line over a Bond list (CW-1306; docs/decisions.md BE13): its search, the period (UK days) and Show, every box and the button of one height with
// their feet on one line (the words From and To stand above their boxes). $hint: what the search finds.
?>
<form class="toolbar bond-find" method="get" aria-label="<?= $word('UI', 'filter') ?>">
  <div class="tb-search"><span class="ico ico-search" aria-hidden="true"></span><label class="visually-hidden" for="tb-q"><?= $e($hint) ?></label><input id="tb-q" type="search" name="q" value="<?= $e($q) ?>" maxlength="100" placeholder="<?= $e($hint) ?>"></div>
  <label class="bond-date"><?= $word('BOND', 'from') ?> <input type="date" name="from" value="<?= $e($from ?? '') ?>"></label>
  <label class="bond-date"><?= $word('BOND', 'to') ?> <input type="date" name="to" value="<?= $e($to ?? '') ?>"></label>
  <button type="submit" class="btn"><?= $word('BOND', 'show') ?></button>
</form>
