<?php
// The scan bar of New take-out (CW-1308; docs/decisions.md SC1-SC15; the owner, 23 Dec 2026: "when i scan the code ... it load the product then staff just
// have to enter in the qunity taken"): one big box over the lines. A handheld types what the label's barcode says (the place's code, BW29) and sends Enter: the
// product and the place come into the next empty line, the cursor into its units (app.js, scan-take-out). Hidden until the script shows it (without it the form is
// as it was) and outside the form: nothing of it is ever sent. $start: the cursor begins here (a new, empty form). What the script says comes from its data-*.
?>
<div class="sc-bar" data-bond-scan data-url="<?= $u('/ui/bond/choices/scan') ?>" data-products="<?= $u('/ui/bond/choices/products', ['kind' => 'take_out']) ?>"
  data-looking="<?= $word('BOND_SCAN', 'looking') ?>" data-found="<?= $word('BOND_SCAN', 'found') ?>" data-again="<?= $word('BOND_SCAN', 'again') ?>"
  data-units="<?= $word('BOND_SCAN', 'units') ?>" data-several="<?= $word('BOND_SCAN', 'several') ?>" data-which="<?= $word('BOND_SCAN', 'which') ?>" data-where="<?= $word('BOND_SCAN', 'where') ?>" data-given="<?= $word('BOND_SCAN', 'given') ?>" data-gone="<?= $word('BOND_SCAN', 'gone') ?>" data-full="<?= $word('BOND_SCAN', 'full') ?>"
  data-retype="<?= $word('BOND_SCAN', 'retype') ?>" data-typed="<?= $word('BOND_SCAN', 'typed') ?>" data-refused="<?= $word('BOND_SCAN', 'refused') ?>"
  data-failed="<?= $word('BOND_SCAN', 'failed') ?>" data-out="<?= $word('BOND_SCAN', 'out') ?>" data-wait="<?= $word('BOND_SCAN', 'wait') ?>"<?php if ($start): ?> data-start<?php endif; ?> hidden>
  <div class="sc-box">
    <label class="visually-hidden" for="bond-scan"><?= $word('BOND_SCAN', 'label') ?></label>
    <span class="sc-mark" aria-hidden="true"></span>
    <input type="text" id="bond-scan" maxlength="100" placeholder="<?= $word('BOND_SCAN', 'label') ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" enterkeyhint="go" aria-describedby="bond-scan-hint">
  </div>
  <p class="sc-hint" id="bond-scan-hint"><?= $word('BOND_SCAN', 'hint') ?></p>
  <p class="sc-said" id="bond-scan-said" role="status"></p>
</div>
