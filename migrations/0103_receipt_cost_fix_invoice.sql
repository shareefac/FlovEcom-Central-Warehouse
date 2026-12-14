-- 0103_receipt_cost_fix_invoice.sql — CW-1267: a Goods In unit-price correction that wins over its supplier invoice's price (docs/decisions.md
-- RCF8; tools/grn_price_fix/DESIGN.md). The owner, CW chat 14 Dec 2026 ~23:3x UK: "Fix them", then "Yes, build it". The case: invoice SINV-000616
-- (final 18 Nov, before the goods) and its receipt GRN-000008 (made from it) were BOTH keyed with one item's price as the price of a pack of 5
-- (10 packs x 5 at £2.90 = 50 units at 58p for 2 boxes of 5 = 10 pods at £2.90): the money is right, the unit price 1/5. The cost engine takes
-- such a receipt line's price from its invoice ("invoice price wins"), so 0098's `fix` cannot correct it.
--
--  * receipt_cost_fix.kind gains `fix_invoice` (at the END of the list: the stored values of `fix` and `undo` do not change): unit_cost is the
--    price the cost engine takes for that receipt line's units EVERYWHERE it would take the named invoice line's price for them
--    (CostEngine::receiptBasis for an invoice final before the goods, documentEvents for an invoice of the goods after them), and the line's
--    own price as a `fix` gives it; the invoice's money (its lines, totals, what is owed) is never changed. `undo` undoes it like a `fix`.
--  * two columns, NULL for the old kinds: sinv_document_id and sinv_line_no, the invoice line it overrides. In columns of their own (not in
--    the reason) so the rule below can require them for `fix_invoice` and forbid them for `fix` and `undo`, and so the cost engine overrides
--    exactly that invoice line's price for that receipt line (another invoice billing the same delivery later still wins on top, as today).
--  * the CHECK ck_receipt_cost_fix_kind is made again with the new kind (fix_invoice: unit_cost NOT NULL >= 0, undoes_id NULL, both invoice
--    columns set; fix and undo: both invoice columns NULL, otherwise as 0098 said).
-- No new table, no grant change (receipt_cost_fix stays append-only: SELECT, INSERT, table-wide), no setting, no row written or changed.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): ONE ALTER TABLE, only while the column has no
-- `fix_invoice` (a prepared statement, as 0101). ALGORITHM = COPY, LOCK = SHARED: MySQL 8.4 refuses INSTANT and INPLACE for a change of a column a
-- CHECK names and for adding a CHECK (measured on the CW test box, MySQL 8.4.8: "ALGORITHM=INSTANT is not supported for this operation. Try
-- ALGORITHM=COPY"; the two columns alone would be INSTANT); the table is tiny (production: 115 rows on 14 Dec 2026; the copy took 36 ms on the
-- test box at 115 rows) and reads go on during the copy. One statement: it is done whole or not at all (atomic DDL), and a second run does
-- nothing. The migrator's short metadata-lock wait applies (Migrator::LOCK_WAIT_SEC).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the kind, the two columns and the CHECK. The release before (84f2dc2d) reads the newest row of a
-- line and takes it only when it is a `fix` (CostEngine::receiptUnitCost), so a `fix_invoice` row is IGNORED there: the line goes back to the
-- invoice's price whenever that code writes the item's history again (a late event). Its own tools write `fix` and `undo` rows without the new
-- columns (NULL: allowed). It refuses a schema with a migration it has no file for, so the way back is (docs/decisions.md RCF8): (1) undo the
-- `fix_invoice` rows with tools/grn_price_fix/undo_grn_prices.php (then the re-cost and the check of the undo run), THEN (2) install the
-- ROLLBACK build (branch cw1267-rollback: the release before + this file byte for byte; no grant change), never the release before itself.

SET @cw_0103_kind = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE receipt_cost_fix DROP CHECK ck_receipt_cost_fix_kind, MODIFY COLUMN kind ENUM(''fix'',''undo'',''fix_invoice'') NOT NULL COMMENT ''fix: the cost engine takes unit_cost; undo: the posted price again; fix_invoice: unit_cost also over the price of the invoice line it names (0103)'', ADD COLUMN sinv_document_id BIGINT UNSIGNED NULL COMMENT ''fix_invoice: the supplier invoice (SINV) whose line''''s price it overrides for this receipt line''''s units; NULL for fix and undo'' AFTER po_line_no, ADD COLUMN sinv_line_no INT UNSIGNED NULL COMMENT ''fix_invoice: that invoice''''s line'' AFTER sinv_document_id, ADD CONSTRAINT ck_receipt_cost_fix_kind CHECK ((kind = ''fix'' AND unit_cost IS NOT NULL AND unit_cost >= 0 AND undoes_id IS NULL AND sinv_document_id IS NULL AND sinv_line_no IS NULL) OR (kind = ''undo'' AND unit_cost IS NULL AND undoes_id IS NOT NULL AND sinv_document_id IS NULL AND sinv_line_no IS NULL) OR (kind = ''fix_invoice'' AND unit_cost IS NOT NULL AND unit_cost >= 0 AND undoes_id IS NULL AND sinv_document_id IS NOT NULL AND sinv_line_no IS NOT NULL)), ALGORITHM = COPY, LOCK = SHARED',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'receipt_cost_fix' AND COLUMN_NAME = 'kind'
    AND COLUMN_TYPE LIKE '%''fix\_invoice''%');
PREPARE cw_0103 FROM @cw_0103_kind;
EXECUTE cw_0103;
DEALLOCATE PREPARE cw_0103;
