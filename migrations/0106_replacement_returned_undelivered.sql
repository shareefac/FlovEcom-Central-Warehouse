-- 0106_replacement_returned_undelivered.sql — CW-1278 (docs/decisions.md RPL13-RPL16): one more replacement reason, returned_undelivered ("Came
-- back to us (not delivered)": the parcel came back to the shop not delivered and the shop sends the customer a free replacement). The Vape and Go
-- session asked for it on 18 Dec 2026 for its Send replacement fix (VPG T-930); the owner, CW chat 18 Dec 2026 ~11:19 UK: "Yes, build it".
--
--  * sale_order.repl_reason: the word is added at the END of the column's list (0104's seven words keep their places), so the list stays the
--    snapshot's list in the same order (SnapshotBody::REPLACEMENT_REASONS). Its default (NULL), character set, collation and comment are kept.
-- No new table, column, key or rule, no grant change (sale_order stays select, insert, update), no setting, no row's values changed.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration), on MySQL 8.4:
--   ALTER TABLE sale_order MODIFY COLUMN repl_reason ..., ALGORITHM = COPY, LOCK = SHARED: MySQL 8.4 refuses both ALGORITHM = INSTANT and
--   ALGORITHM = INPLACE for a word added to this column's list (error 1845 on the test box, 18 Dec 2026; the column was added INSTANT by 0104),
--   so the table is copied once: reads go on, writes to sale_order (the order snapshots, the money job) WAIT until it ends, then go on; nothing is
--   refused or lost. Timed at production's size in Migration0106Test (80,000 orders; production 76,339 on 18 Dec 2026, 31 MB of rows + 21 MB of
--   keys); the go-live runs it at a quiet moment. It runs only while the column holds 0104's list exactly (a prepared statement), so a second run
--   does nothing. The migrator's metadata-lock wait applies (Migrator::LOCK_WAIT_SEC).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the eighth word in the column's list (the release before writes only its seven words; a row
-- already holding the eighth keeps it, and its page shows the word's key, returned_undelivered, as that row's reason). It refuses a schema with a
-- migration it has no file for, so the way back is the ROLLBACK build (branch cw1278-rollback: the release before + this file byte for byte; no
-- grant change), never the release before itself.

SET @cw_0106_reason = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sale_order'
  AND column_name = 'repl_reason' AND column_type = 'enum(''lost'',''damaged'',''faulty'',''wrong_item'',''missing'',''goodwill'',''other'')') = 1,
  'ALTER TABLE sale_order MODIFY COLUMN repl_reason ENUM(''lost'',''damaged'',''faulty'',''wrong_item'',''missing'',''goodwill'',''other'',''returned_undelivered'') NULL COMMENT ''CW-1147: why, as the shop sent it (any other word = other); NULL: none sent'', ALGORITHM = COPY, LOCK = SHARED',
  'DO 0');
PREPARE cw_0106_reason FROM @cw_0106_reason;
EXECUTE cw_0106_reason;
DEALLOCATE PREPARE cw_0106_reason;
