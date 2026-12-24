<?php
// What app.js says on the Bond pages (CW-1306; docs/decisions.md BE1, BE8): every word of the dropdowns and of the lines' figures, once a page, in data
// attributes (the script holds no words of its own). Nothing to see.
?>
<div hidden data-bond-words data-product="<?= $word('BOND', 'pick_product') ?>" data-products="<?= $word('BOND', 'pick_products') ?>" data-place="<?= $word('BOND', 'pick_place') ?>"
  data-find-product="<?= $word('BOND', 'pick_find_product') ?>" data-find-place="<?= $word('BOND', 'pick_find_place') ?>" data-loading="<?= $word('BOND', 'pick_loading') ?>"
  data-failed="<?= $word('BOND', 'pick_failed') ?>" data-clear="<?= $word('BOND', 'pick_clear') ?>" data-close="<?= $word('BOND', 'pick_close') ?>" data-done="<?= $word('BOND', 'pick_done') ?>"
  data-same="<?= $word('BOND', 'pick_same') ?>" data-item-first="<?= $word('BOND', 'pick_item_first') ?>" data-of-here="<?= $word('BOND', 'of_here') ?>" data-of-there="<?= $word('BOND', 'of_there') ?>"
  data-over-here="<?= $word('BOND', 'over_here') ?>" data-over-there="<?= $word('BOND', 'over_there') ?>" data-total="<?= $word('BOND', 'total_n') ?>" data-total-one="<?= $word('BOND', 'total_one') ?>"
  data-total-unit="<?= $word('BOND', 'total_unit') ?>" data-choose="<?= $word('BOND', 'choose') ?>" data-not-chosen="<?= $word('BOND', 'pick_not_chosen') ?>" data-on-line="<?= $word('BOND', 'pick_on_line') ?>"
  data-ticked-already="<?= $word('BOND', 'pick_ticked') ?>" data-no-from="<?= $word('BOND', 'pick_no_from') ?>" data-no-place="<?= $word('BOND', 'pick_no_place') ?>"
  data-no-barcode="<?= $word('BOND', 'pick_no_barcode') ?>" data-label="<?= $word('BOND', 'pick_label') ?>" data-behind="<?= $word('BOND', 'pick_behind') ?>"></div>
