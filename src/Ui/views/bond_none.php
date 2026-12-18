<?php
// CW-1279 (BW27): a Bond page while there is no bond warehouse yet: says so; the stock controller (bond.setup) adds it on Places.
?>
<?= $empty(\CW\Ui\Words::BOND['no_bond'], \CW\Ui\Words::BOND['no_bond_text'], '/ui/bond/places', \CW\Ui\Words::BOND['no_bond_link']) ?>
