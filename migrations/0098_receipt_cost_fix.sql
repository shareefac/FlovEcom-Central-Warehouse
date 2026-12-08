-- 0098_receipt_cost_fix.sql — the corrected unit price of a posted receipt line, for the buying prices only (docs/decisions.md RCF1-RCF6;
-- the owner, CW chat 8 Dec 2026 ~19:25 UK: "The order prices"). 115 lines of 26 receipts (23 Nov - 7 Dec) were keyed with ONE item's price as
-- the price of a pack of N; CW's buying prices (CostEngine) took the receipt's price. A posted receipt and its stock rows are never changed
-- (stock_ledger append-only, D23; the write-once grn_posting anchor, G3; G4), so the correction is a row of its own that the cost engine
-- reads instead of the line's posted unit cost (CostEngine::receiptUnitCost), and nothing else reads.
--
--  * receipt_cost_fix: one row per correction of a receipt line (kind fix: unit_cost is the price the cost engine takes) and per undo of one
--    (kind undo: the posted price again; undoes_id names the fix). Append-only; the NEWEST row of a line (by id) is the one in force. Each row
--    keeps the price the line was posted with (booked_unit_cost), the run that wrote it (run_id), why (reason) and who (actor).
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, writers stopped, as every migration): ONE statement,
--   CREATE TABLE IF NOT EXISTS receipt_cost_fix: a new, empty table; no existing table, column, key, rule or row is touched, nothing is
--   deleted, no setting is added. A second run does nothing. Its grants (src/Schema/Grants.php: APPEND_ONLY, SELECT and INSERT) are converged
--   by the same install run (Grants::apply), as for every new table.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the table and its rows. The release before never reads it: an item whose history it writes
--   again (a late event) goes back to the receipts' posted prices; switching the code forward again and rebuilding those items
--   (tools/grn_price_fix) brings the corrections back.

CREATE TABLE IF NOT EXISTS receipt_cost_fix (
  id                BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
  document_id       BIGINT UNSIGNED  NOT NULL COMMENT 'the posted goods receipt (GRN) whose line it corrects',
  document_line     INT UNSIGNED     NOT NULL COMMENT 'that receipt''s line',
  sku_id            INT UNSIGNED     NOT NULL COMMENT 'the line''s item',
  kind              ENUM('fix','undo') NOT NULL COMMENT 'fix: the cost engine takes unit_cost; undo: the posted price again',
  booked_unit_cost  DECIMAL(14,6)    NOT NULL COMMENT 'GBP per CW unit the line was posted with (its document_line and stock rows; never changed)',
  unit_cost         DECIMAL(14,6)    NULL COMMENT 'fix: GBP per CW unit the cost engine takes instead (the order line''s); undo: NULL',
  undoes_id         BIGINT UNSIGNED  NULL COMMENT 'undo: the fix it undoes',
  po_document_id    BIGINT UNSIGNED  NULL COMMENT 'fix: the purchase order whose line gave the price',
  po_line_no        INT UNSIGNED     NULL,
  run_id            VARCHAR(100)     NOT NULL COMMENT 'the tool run that wrote it (its log and audit rows name it too)',
  reason            VARCHAR(300)     NOT NULL,
  actor             VARCHAR(64)      NOT NULL,
  created_at        DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  KEY ix_receipt_cost_fix_line (document_id, document_line, sku_id, id) COMMENT 'the row in force of a line: one read',
  KEY ix_receipt_cost_fix_run (run_id),
  CONSTRAINT ck_receipt_cost_fix_kind CHECK ((kind = 'fix' AND unit_cost IS NOT NULL AND unit_cost >= 0 AND undoes_id IS NULL)
    OR (kind = 'undo' AND unit_cost IS NULL AND undoes_id IS NOT NULL)),
  CONSTRAINT ck_receipt_cost_fix_booked CHECK (booked_unit_cost >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='a posted receipt line''s unit price corrected for the buying prices only (CostEngine); append-only: the newest row of a line is in force';
