-- 0104_replacement_info.sql — CW-1147 part 1 (docs/decisions.md RPL1-RPL10): Profit > Replacements, and the order snapshot's optional
-- `replacement` object kept now, so the shop connector can send it later (part 2) with no CW release. The owner, CW chat 15 Dec 2026 ~15:3x UK,
-- asked whether to build "a CW profit page showing replacement cost by reason and by courier" now or in January: "Build it now".
--
--  * sale_order.repl_kind, repl_reason, repl_of: what the NEWEST worked-out snapshot of the order says in its `replacement` object (the kind,
--    free or paid; why, one word of the shops' list, any other word `other`; the order it replaces, the shop's order number). NULL: the snapshot
--    has no `replacement` (every order today: no shop sends it yet). Written only by Profit\OrderSnapshots::apply with the rest of the order's
--    row; never money: no figure, day summary, margin or re-send cost reads them. Profit > Replacements lists them.
--  * ix_sale_order_repl (repl_kind, day): the page's read of the replacements a shop sends as paid office orders (no parent_ref: the shop's
--    PAID kind is an ordinary order that names the order it replaces), one range read; the free ones (re-sends) are read by parent_ref as today.
-- No new table, no grant change (sale_order stays select, insert, update: Grants::NO_DELETE, table-wide), no setting, no row written or changed.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration), statement by statement on MySQL 8.4:
--   1. ALTER TABLE sale_order ADD the three columns in ONE statement, ALGORITHM = INSTANT (metadata only: the table is never copied or rebuilt;
--      if the server cannot do it instantly the statement FAILS instead of copying; sale_order had one instant ALTER each in 0083, 0092 and
--      0094 before this one, far from InnoDB's 64 row versions). Every existing row reads NULL in them.
--   2. ALTER TABLE sale_order ADD INDEX ix_sale_order_repl, ALGORITHM = INPLACE, LOCK = NONE (reads and writes go on while it builds; production
--      holds 70,710 orders on 15 Dec 2026: a short build). The migrator's metadata-lock wait applies (Migrator::LOCK_WAIT_SEC).
--   Each runs only while its column / index is not there (a prepared statement), so a second run does nothing.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the columns and the index (the release before never reads them; its snapshot writes name its
-- own columns only, so a row it writes keeps what these hold). It refuses a schema with a migration it has no file for, so the way back is the
-- ROLLBACK build (branch cw1147-rollback: the release before + this file byte for byte; no grant change), never the release before itself.

SET @cw_0104_cols = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sale_order'
  AND column_name = 'repl_kind') = 0,
  'ALTER TABLE sale_order ADD COLUMN repl_kind ENUM(''free'',''paid'') NULL COMMENT ''CW-1147: the snapshot''''s replacement.kind (free or paid); NULL: no replacement object sent'', ADD COLUMN repl_reason ENUM(''lost'',''damaged'',''faulty'',''wrong_item'',''missing'',''goodwill'',''other'') NULL COMMENT ''CW-1147: why, as the shop sent it (any other word = other); NULL: none sent'', ADD COLUMN repl_of VARCHAR(64) NULL COMMENT ''CW-1147: the order it replaces, as the shop sent it (replacement.of); NULL: none sent'', ALGORITHM = INSTANT',
  'DO 0');
PREPARE cw_0104_cols FROM @cw_0104_cols;
EXECUTE cw_0104_cols;
DEALLOCATE PREPARE cw_0104_cols;

SET @cw_0104_ix = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'sale_order'
  AND index_name = 'ix_sale_order_repl') = 0,
  'ALTER TABLE sale_order ADD INDEX ix_sale_order_repl (repl_kind, day), ALGORITHM = INPLACE, LOCK = NONE',
  'DO 0');
PREPARE cw_0104_ix FROM @cw_0104_ix;
EXECUTE cw_0104_ix;
DEALLOCATE PREPARE cw_0104_ix;
