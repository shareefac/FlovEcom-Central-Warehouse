-- 0109_reorder_draft_no_price.sql — CW-1301: "Create draft orders" puts a product with no price on the draft order too, instead of leaving it out
-- (docs/decisions.md SP4, SP6; the owner, CW chat 23 Dec 2026 11:55 UK: "Yes, build it", to: a product with no price still goes on the draft order,
-- its price typed there).
--
--  * app_setting `reorder.draft_skip_no_price` (0037, PG8: on) is switched off, marked agreed (provisional 0: the owner's words above), with its
--    version 2 (`change`, before and after, the reason quoting him) and one audit row `setting.change`, as bin/settings.php writes a change that is
--    also agreed (ConfigInvariants then finds the row equal to its latest version). ONLY from the exact starting state (as 0102, D10): the value
--    true and its history exactly 0037's baseline (version 1, `baseline`, by system:migrate, state {"value": "true", "provisional": 1}: a JSON
--    string and a JSON integer, nothing after it); anything else is left as it is, and the go-live kit's gate reads the setting. The three writes are
--    ONE transaction that starts with the setting row's update (its row lock): a stop anywhere inside leaves the starting state, and a run again does
--    all three. The version and the audit row are written only when THIS run's update changed the row (@cw1301: its ROW_COUNT(), read by the next
--    statement on the same connection): a setting found off already is not claimed by this file.
--  * Nothing else: no table, no column, no other setting. The supplier's price in force is worked out from the records there are (SP1); nothing is
--    copied, filled in or changed on file.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): the one transaction. Every statement can run again
--   and ends in the same state; nothing is deleted.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the setting switched off, its version 2 and its audit row. The code before READS that setting too:
--   it would put a product with no price on file on the draft at 0.00 without asking about it when the order is confirmed. So the undo is the
--   release back AND the setting back to true through the code (a version 3): `php bin/settings.php --set=reorder.draft_skip_no_price --value=true
--   --reason="CW-1301 undo ..." --admin --db=<schema>`. The code before refuses a schema with a migration it has no file for: the way back is a
--   rollback build (the release before + this file byte for byte), never the release before itself.

START TRANSACTION;

UPDATE app_setting SET value_json = CAST('false' AS JSON), provisional = 0, updated_actor = 'system:migrate', updated_at = NOW(6)
  WHERE setting_key = 'reorder.draft_skip_no_price' AND CAST(value_json AS CHAR) = 'true' AND provisional = 1
    AND (SELECT COUNT(*) FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = 'reorder.draft_skip_no_price') = 1
    AND EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = 'reorder.draft_skip_no_price' AND c.version = 1
      AND c.action = 'baseline' AND c.actor = 'system:migrate' AND c.staff_user_id IS NULL AND c.before_state IS NULL AND c.reason IS NULL
      AND JSON_LENGTH(c.state) = 2 AND JSON_UNQUOTE(JSON_EXTRACT(c.state, '$.value')) = 'true' AND JSON_EXTRACT(c.state, '$.provisional') = 1
      AND JSON_TYPE(JSON_EXTRACT(c.state, '$.value')) = 'STRING' AND JSON_TYPE(JSON_EXTRACT(c.state, '$.provisional')) = 'INTEGER');

SET @cw1301 = ROW_COUNT();

INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor)
  SELECT 'setting', s.setting_key, 2, 'change',
    JSON_OBJECT('value', 'false', 'provisional', 0),
    JSON_OBJECT('value', 'true', 'provisional', 1),
    'CW-1301: the owner, CW chat 23 Dec 2026: "Yes, build it" (a product with no price goes on the draft order too, its price is typed there)',
    'system:migrate'
  FROM app_setting s
  WHERE @cw1301 = 1 AND s.setting_key = 'reorder.draft_skip_no_price' AND CAST(s.value_json AS CHAR) = 'false' AND s.provisional = 0 AND s.updated_actor = 'system:migrate'
    AND (SELECT COUNT(*) FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key) = 1
    AND EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key AND c.version = 1
      AND c.action = 'baseline' AND c.actor = 'system:migrate' AND c.staff_user_id IS NULL AND c.before_state IS NULL AND c.reason IS NULL
      AND JSON_LENGTH(c.state) = 2 AND JSON_UNQUOTE(JSON_EXTRACT(c.state, '$.value')) = 'true' AND JSON_EXTRACT(c.state, '$.provisional') = 1
      AND JSON_TYPE(JSON_EXTRACT(c.state, '$.value')) = 'STRING' AND JSON_TYPE(JSON_EXTRACT(c.state, '$.provisional')) = 'INTEGER');

INSERT INTO audit_log (actor, action, entity_type, entity_id, detail)
  SELECT 'system:migrate', 'setting.change', 'app_setting', 'reorder.draft_skip_no_price',
    JSON_OBJECT('key', 'reorder.draft_skip_no_price', 'before', TRUE, 'after', FALSE, 'reason', c.reason, 'version', 2, 'confirmed', TRUE,
      'migration', '0109_reorder_draft_no_price.sql')
  FROM config_change c
  WHERE @cw1301 = 1 AND c.subject_type = 'setting' AND c.subject_key = 'reorder.draft_skip_no_price' AND c.version = 2 AND c.action = 'change' AND c.actor = 'system:migrate'
    AND c.reason LIKE 'CW-1301:%'
    AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.entity_type = 'app_setting' AND a.entity_id = 'reorder.draft_skip_no_price' AND a.action = 'setting.change'
      AND a.actor = 'system:migrate');

COMMIT;
