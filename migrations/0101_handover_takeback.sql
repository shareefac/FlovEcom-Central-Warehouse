-- 0101_handover_takeback.sql — CW-1259: take stock back from a shop (a buy-back on Sales › Trade sales; docs/decisions.md PH22-PH37). The
-- owner, 11 Dec 2026 (CW chat): "it shouldnt be only the products they given back i need to take anything back. it doesnt matter which product
-- it is"; "i dont even want to log it ass returns. we just have to take it as we took from shop. as we bought it from them back"; the price
-- starts at our buying price and "who ever does it should be able to change the price if they want to"; no approval step ("no need my staff
-- will make sure that does not happen"); it must not change the online shops' sales or profit. Numbered 0101: CW-1247's 0100 goes live first.
-- A take-back is a hand-over the other way round: a TRB document on the document base (draft -> make it final -> cancelled by a new record
-- that puts everything back; never deleted) whose header is a `handover` row (the customer, the VAT code chosen, the sums and the details as
-- printed: the same table, read by document type), whose handler books `trade_buyback` (on hand + units, no cost: the stock comes in at the
-- buying price of the moment, so the take-back itself moves no buying price and no profit) and takes its total off what the customer owes.
-- The taken-back units are real stock at that buying price, so a LATER delivery averages with them like any units on hand (the lead's
-- decision, round 1): 10 on hand at £2.00, 10 taken back (still £2.00), then 10 delivered at £5.00 = (20 x 2.00 + 10 x 5.00) / 30 = £3.00 for
-- the 30 units really there (leaving the 10 out would say £3.50 for units of which 20 cost £2.00).
--
--  * document_type TRB "Take-back from a shop" (number series TRB-000001): no reviewer check and no blocking approval (the owner: no approval
--    step); the reviewer's check is the one rule the Approval Rules page can switch on for it (there is no "OK first for a big record" for
--    take-backs, as for hand-overs: the sizes stored here, 500 units / 2,000 pounds, are unused); version 1 of its rule in config_change.
--  * counterparty_entry.kind gains `takeback` (minus the take-back's total: the customer owes less, below nothing = we owe the shop) and
--    `takeback_reversal` (its cancellation: the total back on). The two CHECKs that name the kinds (the sign of each kind; a hand-over's
--    or take-back's entry names its record) are dropped and made again with the new kinds in them, in the same statement. The table is
--    tiny (production: 0 rows on 11 Dec 2026; nothing writes it until hand-overs are used): one ALTER, ALGORITHM = COPY (MySQL 8.4 refuses
--    INPLACE for a column a CHECK names, 0041).
--  * role_permission doc.TRB.post (makes, finishes, cancels and copies take-backs: Permissions::MAP) with the roles doc.TRD.post holds in
--    the stored map now (the same jobs as hand-overs: the purchasing desk and manager by default; staff 1 and 2 hold purchasing_manager
--    on production), and its baseline.
-- No setting, no table, no index, no column. The stock core is unchanged: `trade_buyback` is a document-only movement word of the code
-- (Movements: plus, no cost; stock_ledger.movement_type is a VARCHAR(32)).
--
-- HOW IT IS APPLIED: install_cron.sh --migrate, together with the code of the same commit (the release before has no TRB handler and no
-- doc.TRB.post: nothing can write a take-back until the new code runs). The ALTER only while the column has no `takeback` (a prepared
-- statement, as 0088, 0089, 0091 and 0097); every row only while missing (WHERE NOT EXISTS / ON DUPLICATE KEY): a second run and a run stopped
-- after any statement and started again end the same. The migrator's short metadata-lock wait applies (Migrator::LOCK_WAIT_SEC).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the TRB kind of record and its number series, the two new entry kinds and their CHECKs, the
-- doc.TRB.post row. The release before runs on them unchanged while no take-back was made: it never offers TRB (no handler: 409 type_not_built),
-- its Permissions code ignores a stored permission it does not know, and its entry reads add every amount whatever the kind. Once take-backs
-- were made, the plain release before still shows and adds them, but its nightly H2 names each take-back entry ("not a final hand-over");
-- so the rollback build is the release before with this file AND a read-only change that accepts take-back entries in H2 and links them to
-- the plain record page (docs/ops.md, "Take-backs (CW-1259, 0101): the code rollback build"). Fix forward, never delete the records.

SET @cw_0101_kinds = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE counterparty_entry DROP CHECK ck_counterparty_entry_sign, DROP CHECK ck_counterparty_entry_links, MODIFY COLUMN kind ENUM(''handover'',''handover_reversal'',''payment'',''payment_reversal'',''takeback'',''takeback_reversal'') NOT NULL, ADD CONSTRAINT ck_counterparty_entry_sign CHECK ((kind IN (''handover'', ''payment_reversal'', ''takeback_reversal'') AND amount >= 0) OR (kind IN (''handover_reversal'', ''payment'', ''takeback'') AND amount <= 0)), ADD CONSTRAINT ck_counterparty_entry_links CHECK ((kind IN (''handover'', ''handover_reversal'', ''takeback'', ''takeback_reversal'')) = (document_id IS NOT NULL) AND (kind = ''payment_reversal'') = (reverses_id IS NOT NULL)), ALGORITHM = COPY',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'counterparty_entry' AND COLUMN_NAME = 'kind'
    AND COLUMN_TYPE LIKE '%''takeback''%');
PREPARE cw_0101 FROM @cw_0101_kinds;
EXECUTE cw_0101;
DEALLOCATE PREPARE cw_0101;

-- The kind of record, its number series and the baseline of its rule.
INSERT INTO document_type (code, prefix, name, phase, review_rule, review_limit_units, approval_rule, approval_limit_units, review_due_days, reject_action,
    size_approval, size_units, size_value)
  SELECT 'TRB', 'TRB', 'Take-back from a shop', 'H', 'none', NULL, 'none', NULL, 3, 'reverse', 0, 500, 2000 FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM document_type WHERE code = 'TRB');
INSERT INTO number_series (prefix) SELECT 'TRB' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM number_series WHERE prefix = 'TRB');

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'document_rule', t.code, 1, 'baseline', JSON_OBJECT('review_rule', CAST(t.review_rule AS CHAR), 'review_limit_units', t.review_limit_units,
      'review_due_days', t.review_due_days, 'approval_rule', CAST(t.approval_rule AS CHAR), 'approval_limit_units', t.approval_limit_units,
      'reject_action', CAST(t.reject_action AS CHAR), 'size_approval', t.size_approval, 'size_units', t.size_units, 'size_value', t.size_value), 'system:migrate'
  FROM document_type t WHERE t.code = 'TRB'
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'document_rule' AND c.subject_key = 'TRB');

-- Who keeps take-backs: the jobs that keep hand-overs now (the stored row of doc.TRD.post; its code default when there is none), and the baseline.
INSERT INTO role_permission (permission, roles, updated_actor)
  SELECT 'doc.TRB.post', COALESCE((SELECT p.roles FROM role_permission p WHERE p.permission = 'doc.TRD.post'), 'purchasing_manager,purchasing_desk'), 'system:migrate'
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM role_permission WHERE permission = 'doc.TRB.post');

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'permission', p.permission, 1, 'baseline', JSON_OBJECT('roles', p.roles), 'system:migrate'
  FROM role_permission p WHERE p.permission = 'doc.TRB.post'
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'permission' AND c.subject_key = p.permission);
