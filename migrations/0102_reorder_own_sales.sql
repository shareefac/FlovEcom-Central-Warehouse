-- 0102_reorder_own_sales.sql — CW-1211: Reorder works from CW's own record of the sales of all five stores, every night, with no file to load
-- (docs/decisions.md PG18-PG23; the owner, CW chat 11 Dec 2026 ~16:1x UK: "So Reorder should read CW's own records for all 5 every night, with no
-- file to load and no waiting on any shop ... you can start on this.").
--
--  * app_setting `reorder.own_sales_stores` (0037, PG2: empty = the imported sales history only) names the five stores, `vapeandgo,electrofag,
--    vapebig,hayativapes,eluxsalt`, and is marked agreed (provisional 0: the owner's words above), with its version 2 (`change`, before and after,
--    the reason quoting him) in config_change after 0037's baseline and one audit row `setting.change`, as bin/settings.php --admin writes a change
--    that is also agreed, so the nightly configuration check (ConfigInvariants K1-K4) finds the row equal to its latest version.
--  * ONLY from the exact starting state: the value still empty and its history only 0037's baseline (version 1). Anything else (a person named
--    stores already, or changed it and back) is left as it is, and the go-live kit's before-gate reads the setting.
--  * No connect moment is seeded: each store's is read from the data (PG18: its T0, else its first order in CW), so channel_opening (the
--    opening-orders protocol's row) is not written, and the same file is right on production, the practice site and every test schema. A
--    code that names no store of a schema (a test schema without Hayati) is simply not there (SalesFold::starts reads the stores by code).
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): three statements, each guarded so that a second
--   run, or a run stopped after any statement and started again, ends in the same state (the version first, then the value it records, then
--   the audit row once). No table, column or key changes; no row is deleted; nothing else is touched. The demand uses the stores from its next
--   build (the nightly one at reorder.demand_hour, or `php bin/reorder_refresh.php --force` at once); Home's warning reads it at once.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the setting naming the five stores, its version 2 and its audit row. The release before reads
--   the setting too (PG2): it would take Vape and Go's days from the record (it has a T0) and leave the four others uncovered, and its warning
--   would judge the imports again. So the undo ALSO sets it back to empty, through the code (a version 3 with a reason; an empty value is given
--   as an empty file, getopt drops `--value=`): `php bin/settings.php --set=reorder.own_sales_stores --value-file=<an empty file>
--   --reason="CW-1211 undo ..." --admin --db=<schema>`, then `php bin/reorder_refresh.php --force --db=<schema>`.

INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor)
  SELECT 'setting', s.setting_key, 2, 'change',
    JSON_OBJECT('value', '"vapeandgo,electrofag,vapebig,hayativapes,eluxsalt"', 'provisional', 0),
    JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional),
    'CW-1211: the owner, CW chat 11 Dec 2026: "So Reorder should read CW''s own records for all 5 every night, with no file to load and no waiting on any shop"',
    'system:migrate'
  FROM app_setting s
  WHERE s.setting_key = 'reorder.own_sales_stores' AND CAST(s.value_json AS CHAR) = '""'
    AND (SELECT MAX(c.version) FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key) = 1;

UPDATE app_setting SET value_json = CAST('"vapeandgo,electrofag,vapebig,hayativapes,eluxsalt"' AS JSON), provisional = 0, updated_actor = 'system:migrate',
    updated_at = NOW(6)
  WHERE setting_key = 'reorder.own_sales_stores' AND CAST(value_json AS CHAR) = '""'
    AND EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = 'reorder.own_sales_stores' AND c.version = 2
      AND c.action = 'change' AND c.actor = 'system:migrate' AND c.reason LIKE 'CW-1211:%')
    AND (SELECT MAX(c2.version) FROM config_change c2 WHERE c2.subject_type = 'setting' AND c2.subject_key = 'reorder.own_sales_stores') = 2;

INSERT INTO audit_log (actor, action, entity_type, entity_id, detail)
  SELECT 'system:migrate', 'setting.change', 'app_setting', 'reorder.own_sales_stores',
    JSON_OBJECT('key', 'reorder.own_sales_stores', 'before', '', 'after', 'vapeandgo,electrofag,vapebig,hayativapes,eluxsalt', 'reason', c.reason,
      'version', 2, 'confirmed', TRUE, 'migration', '0102_reorder_own_sales.sql')
  FROM config_change c JOIN app_setting s ON s.setting_key = c.subject_key
  WHERE c.subject_type = 'setting' AND c.subject_key = 'reorder.own_sales_stores' AND c.version = 2 AND c.action = 'change' AND c.actor = 'system:migrate'
    AND c.reason LIKE 'CW-1211:%' AND CAST(s.value_json AS CHAR) = '"vapeandgo,electrofag,vapebig,hayativapes,eluxsalt"'
    AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.entity_type = 'app_setting' AND a.entity_id = 'reorder.own_sales_stores' AND a.action = 'setting.change'
      AND a.actor = 'system:migrate');
