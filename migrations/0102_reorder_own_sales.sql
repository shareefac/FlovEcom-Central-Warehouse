-- 0102_reorder_own_sales.sql — CW-1211: Reorder works from CW's own record of the sales of all five stores, every night, with no file to load
-- (docs/decisions.md PG18-PG30; the owner, CW chat 11 Dec 2026 ~16:1x UK: "So Reorder should read CW's own records for all 5 every night, with no
-- file to load and no waiting on any shop ... you can start on this."; the lead's decisions of round 1, D1-D14).
--
--  * reorder_stock_day (new, D1 / PG25): CW's own out-of-stock days. One row per (warehouse, item, UK day) whose END-OF-DAY available
--    (on_hand + incoming - allocated - held, the figure the stores sell from) was 0 or below, written by the nightly fold (SalesFold::foldStock)
--    from the stock ledger; a day worked out again whose figure is above 0 sets its row's oos to 0 (nothing is deleted). The demand leaves those
--    days out for a named store, as it leaves out the imported sold-out days (listing_stock_day).
--  * reorder_stock_fold (new): the UK days whose stock was worked out (the demand's "snapshot" days of CW's own stock), how often, how much.
--  * reorder_sales_day.central (new column, D7 / PG28): the day's units in WAREHOUSE units as sold (each sold unit's own units per sale), so a
--    pack size changed later never changes an old day; reorder_fold_day.fold_rule (new column, PG27): the rule a day was folded with (1: 0037;
--    2: CW-1211, the warehouse units and the order-day boundary of D4). Every day of rule 1 is folded once more by the next runs (the demand waits
--    for them, PG4 finding 3). Both columns are added INSTANT, only while missing.
--  * settings reorder.own_store_silent_days (2, D2 / PG24: a named store with no sale for more than this many days is "silent": its days after
--    its last sale are no data, and the warning names it) and reorder.own_stock_from (2026-11-16, D1: the first day CW's stock is the stores'
--    stock; its out-of-stock days start there), each with its baseline.
--  * app_setting `reorder.own_sales_stores` (0037, PG2: empty = the imported sales history only) names the five stores, `vapeandgo,electrofag,
--    vapebig,hayativapes,eluxsalt`, marked agreed (provisional 0: the owner's words above), with its version 2 (`change`, before and after,
--    the reason quoting him) and one audit row `setting.change`, as bin/settings.php writes a change that is also agreed (ConfigInvariants K1-K4
--    then find the row equal to its latest version). ONLY from the exact starting state (D10): the value empty and its history exactly 0037's
--    baseline (version 1, `baseline`, by system:migrate, state {"value": "\"\"", "provisional": 1}, nothing after it); anything else is left as
--    it is and the go-live kit's before-gate reads the setting. The three writes are ONE transaction that starts with the setting row's update
--    (its row lock): a stop anywhere inside leaves the starting state, and a run again does all three.
--  * No connect moment is seeded: each store's is read from the data (PG18: its T0, else its first order in CW), so channel_opening (the
--    opening-orders protocol's row) is not written.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): the two tables (IF NOT EXISTS), the two columns
--   (prepared, only while missing, INSTANT), the two settings and their baselines (once), then the transaction. Every statement can run again
--   and ends in the same state; nothing is deleted. The fold then works out the stock days from reorder.own_stock_from and folds the days of
--   rule 1 again (about 3.6 s a day) before the demand takes the five stores (the nightly at reorder.demand_hour, or
--   `php bin/reorder_refresh.php --force`); Home reads the last good demand build (PG26).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the two tables, the two columns (the code before ignores them: its inserts name their columns
--   and the new ones have defaults), the two settings, the setting naming the five stores, its version 2 and its audit row. The code before READS
--   that setting too (PG2: it would take Vape and Go's days from the record and leave the four others uncovered), and it refuses a schema with a
--   migration it has no file for, so the undo is (D3, docs/ops.md): (1) the setting back to empty through the code (a version 3; an empty value
--   is given as an empty file, getopt drops `--value=`): `php bin/settings.php --set=reorder.own_sales_stores --value-file=<an empty file>
--   --reason="CW-1211 undo ..." --admin --db=<schema>`, then (2) `php bin/reorder_refresh.php --force --db=<schema>`, then (3) install the
--   ROLLBACK build (branch cw1211-rollback: the release before + this file byte for byte + the Grants of the two tables), never the release
--   before itself.

CREATE TABLE IF NOT EXISTS reorder_stock_day (
  warehouse_id  SMALLINT UNSIGNED NOT NULL,
  sku_id        INT UNSIGNED      NOT NULL,
  stock_date    DATE              NOT NULL COMMENT 'the UK day',
  oos           TINYINT(1)        NOT NULL DEFAULT 1 COMMENT '1: the end-of-day available was 0 or below; 0: a later fold of the day found it above 0',
  available     INT               NOT NULL COMMENT 'on_hand + incoming - allocated - held at the end of the UK day (warehouse units)',
  folded_at     DATETIME(6)       NOT NULL,
  PRIMARY KEY (warehouse_id, sku_id, stock_date),
  KEY ix_reorder_stock_day_date (stock_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1211 (D1): the items out of stock at the end of each UK day in each warehouse, from the stock ledger (SalesFold::foldStock)';

CREATE TABLE IF NOT EXISTS reorder_stock_fold (
  stock_date    DATE              NOT NULL COMMENT 'the UK day whose end-of-day stock was worked out',
  folded_at     DATETIME(6)       NOT NULL,
  times         SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'how many times (the last days are worked out again)',
  balances      INT UNSIGNED      NOT NULL DEFAULT 0 COMMENT 'balances of the stores'' warehouses read',
  oos_rows      INT UNSIGNED      NOT NULL DEFAULT 0 COMMENT 'of them out of stock at the day''s end',
  rows_read     INT UNSIGNED      NOT NULL DEFAULT 0 COMMENT 'ledger rows after the day''s end read to work it out',
  ms            INT UNSIGNED      NOT NULL DEFAULT 0,
  PRIMARY KEY (stock_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1211 (D1): the UK days whose stock SalesFold::foldStock worked out (the demand''s days of CW''s own stock)';

SET @cw_0102_central = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE reorder_sales_day ADD COLUMN central INT NOT NULL DEFAULT 0 COMMENT ''the day''''s units in warehouse units as sold (each unit''''s own units per sale); 0102, D7'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reorder_sales_day' AND COLUMN_NAME = 'central');
PREPARE cw_0102_a FROM @cw_0102_central;
EXECUTE cw_0102_a;
DEALLOCATE PREPARE cw_0102_a;

SET @cw_0102_rule = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE reorder_fold_day ADD COLUMN fold_rule TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''the rule the day was folded with: 1 (0037), 2 (CW-1211: warehouse units, the order-day boundary)'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reorder_fold_day' AND COLUMN_NAME = 'fold_rule');
PREPARE cw_0102_b FROM @cw_0102_rule;
EXECUTE cw_0102_b;
DEALLOCATE PREPARE cw_0102_b;

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('reorder.own_store_silent_days','int','2',1,'PG24','A store named for CW''s own sales record with no sale for more than this many days is silent: its days after its last sale are left out (no data) and the warning names it'),
 ('reorder.own_stock_from','date','"2026-11-16"',1,'PG25','The first UK day CW''s stock is the stores'' stock: from it, the days an item was out of stock in CW at the day''s end are left out of the named stores'' sales')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key IN ('reorder.own_store_silent_days', 'reorder.own_stock_from')
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);

START TRANSACTION;

UPDATE app_setting SET value_json = CAST('"vapeandgo,electrofag,vapebig,hayativapes,eluxsalt"' AS JSON), provisional = 0, updated_actor = 'system:migrate',
    updated_at = NOW(6)
  WHERE setting_key = 'reorder.own_sales_stores' AND CAST(value_json AS CHAR) = '""' AND provisional = 1
    AND (SELECT COUNT(*) FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = 'reorder.own_sales_stores') = 1
    AND EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = 'reorder.own_sales_stores' AND c.version = 1
      AND c.action = 'baseline' AND c.actor = 'system:migrate' AND c.staff_user_id IS NULL AND c.before_state IS NULL AND c.reason IS NULL
      AND JSON_LENGTH(c.state) = 2 AND JSON_UNQUOTE(JSON_EXTRACT(c.state, '$.value')) = '""' AND JSON_EXTRACT(c.state, '$.provisional') = 1);

INSERT INTO config_change (subject_type, subject_key, version, action, state, before_state, reason, actor)
  SELECT 'setting', s.setting_key, 2, 'change',
    JSON_OBJECT('value', '"vapeandgo,electrofag,vapebig,hayativapes,eluxsalt"', 'provisional', 0),
    JSON_OBJECT('value', '""', 'provisional', 1),
    'CW-1211: the owner, CW chat 11 Dec 2026: "So Reorder should read CW''s own records for all 5 every night, with no file to load and no waiting on any shop"',
    'system:migrate'
  FROM app_setting s
  WHERE s.setting_key = 'reorder.own_sales_stores' AND CAST(s.value_json AS CHAR) = '"vapeandgo,electrofag,vapebig,hayativapes,eluxsalt"'
    AND s.provisional = 0 AND s.updated_actor = 'system:migrate'
    AND (SELECT COUNT(*) FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key) = 1
    AND EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key AND c.version = 1
      AND c.action = 'baseline' AND c.actor = 'system:migrate' AND c.staff_user_id IS NULL AND c.before_state IS NULL AND c.reason IS NULL
      AND JSON_LENGTH(c.state) = 2 AND JSON_UNQUOTE(JSON_EXTRACT(c.state, '$.value')) = '""' AND JSON_EXTRACT(c.state, '$.provisional') = 1);

INSERT INTO audit_log (actor, action, entity_type, entity_id, detail)
  SELECT 'system:migrate', 'setting.change', 'app_setting', 'reorder.own_sales_stores',
    JSON_OBJECT('key', 'reorder.own_sales_stores', 'before', '', 'after', 'vapeandgo,electrofag,vapebig,hayativapes,eluxsalt', 'reason', c.reason,
      'version', 2, 'confirmed', TRUE, 'migration', '0102_reorder_own_sales.sql')
  FROM config_change c
  WHERE c.subject_type = 'setting' AND c.subject_key = 'reorder.own_sales_stores' AND c.version = 2 AND c.action = 'change' AND c.actor = 'system:migrate'
    AND c.reason LIKE 'CW-1211:%'
    AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.entity_type = 'app_setting' AND a.entity_id = 'reorder.own_sales_stores' AND a.action = 'setting.change'
      AND a.actor = 'system:migrate');

COMMIT;
