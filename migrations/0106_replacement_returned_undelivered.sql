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
--   so the table is copied once. CW is paused for it, as for every `--migrate` install (install_cron.sh: public vhost off, php-fpm stopped,
--   cron paused, running jobs waited for): the shops keep selling and their connectors resend what CW could not take (outbox backoff); the
--   copy itself is seconds (Migration0106Test: 80,000 orders; production 76,339 on 18 Dec 2026, 31 MB of rows + 21 MB of keys).
--   Exactly one of three, by the column's list, character set and collation now (prepared statements): 0104's seven words in utf8mb4 /
--   utf8mb4_0900_ai_ci -> the ALTER (naming both, so nothing but the list changes); the eight words already -> nothing (a second run); anything
--   else -> the file STOPS (a select of a column that does not exist, named cw_0106_stops_...), nothing changed and 0106 NOT recorded. The kit
--   reads production's column before the install (it must be 0104's exactly). A stop or a failure leaves the writers paused (install_cron.sh
--   says so): 0106 not recorded, so the release before ITSELF runs on the schema (`install_cron.sh --migrate` of it), or put the column back
--   to 0104's definition and run this release's again. The migrator's metadata-lock wait applies (Migrator::LOCK_WAIT_SEC).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND (once 0106 is recorded): the eighth word in the column's list. The release before refuses a schema with a migration it
-- has no file for, so the way back is the ROLLBACK build (branch cw1278-rollback: the release before + this file byte for byte + this release's
-- SnapshotBody::REPLACEMENT_REASONS line and its Words label, so a shop's resend of an order holding the word keeps it, never turns it into
-- `other`; no grant change), never the release before itself.

SET @cw_0106_type = (SELECT CONCAT(column_type, ' ', IFNULL(character_set_name, '-'), ' ', IFNULL(collation_name, '-')) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'sale_order' AND column_name = 'repl_reason');
SET @cw_0106_reason = CASE
  WHEN @cw_0106_type = 'enum(''lost'',''damaged'',''faulty'',''wrong_item'',''missing'',''goodwill'',''other'') utf8mb4 utf8mb4_0900_ai_ci'
    THEN 'ALTER TABLE sale_order MODIFY COLUMN repl_reason ENUM(''lost'',''damaged'',''faulty'',''wrong_item'',''missing'',''goodwill'',''other'',''returned_undelivered'') CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NULL COMMENT ''CW-1147: why, as the shop sent it (any other word = other); NULL: none sent'', ALGORITHM = COPY, LOCK = SHARED'
  WHEN @cw_0106_type = 'enum(''lost'',''damaged'',''faulty'',''wrong_item'',''missing'',''goodwill'',''other'',''returned_undelivered'') utf8mb4 utf8mb4_0900_ai_ci'
    THEN 'DO 0'
  ELSE 'SELECT cw_0106_stops_sale_order_repl_reason_is_not_0104s_list FROM sale_order LIMIT 0'
END;
PREPARE cw_0106_reason FROM @cw_0106_reason;
EXECUTE cw_0106_reason;
DEALLOCATE PREPARE cw_0106_reason;
