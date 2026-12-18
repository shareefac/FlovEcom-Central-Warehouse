-- 0107_bonded_warehouse.sql — CW-1279 (docs/decisions.md BW1-; PLAN cw_work/cw1279_bond/PLAN.md v3 + section 18): the bonded (excise) warehouse,
-- phase 1. The owner, CW chat 18 Dec 2026: the websites show both buildings ("this one. i am ok with the risk"), and "Yes, build phase 1". The
-- bond is a warehouse of its own (BOND), with its own places, records and journal; the warehouse here (MAIN) keeps working exactly as today.
-- ALL the schema of phase 1 is here (the selling side and the pages come in the same release, on top of this file, with no migration of their own).
--
--  * warehouse.kind        normal | bond: set when the warehouse is added, never changed (the app login may INSERT it, never UPDATE it:
--                          Schema\Grants). A bond is never sold from and is always our own stock (ck_warehouse_bond). At most ONE bond
--                          warehouse (bond_one + uq_warehouse_one_bond, BW2).
--  * channel_warehouse.shows_stock  1: the channel's websites show this (non-sellable) warehouse's stock on top of what they sell from (the
--                          switch "Show bond stock on the shops", bond.shown_on_shops; never on a sellable row: ck_channel_warehouse_shows).
--  * bond_item             the items the owner admitted to the bond (a period: admitted, later withdrawn; one open period per item); only an
--                          admitted item may be put in. The item's opening is closed once, with its reconcile (BW8).
--  * bond_place            the bond's places: a LEVEL "B3-02" (row letter A-H, shelf 1-9, level 01-99; no 00) or a SPOT "B3-02-01" of a
--                          level (parent_id). Codes never change. open_count_doc_id: the count sheet that freezes the place (R3-7).
--  * bond_stock            what each place holds of each item (qty >= 0). No foreign key (I21: written after the stock locks).
--  * bond_series           the numbers of the bond's records per kind (BPI-, BTO-, BMV-, BCN-, BCR- + 6 digits), made on first use.
--  * bond_doc              a bond record: put_in, take_out, move, count, correction; draft | open (a count sheet) | posted | abandoned.
--  * bond_line             a record's lines, written once at posting with their snapshot (ml, duty status, rate, duty, trial) and its hash.
--  * bond_journal          every change of a place (append-only): delta, qty_after, the stock_ledger row of the bond's leg (ledger_id) and of
--                          the leg here (main_ledger_id) when the record moves stock between the two buildings. No foreign key (I21).
--  * bond_opening          the one opening of an item on a LEVEL (a spot's opening is its level's, R3-1), kept for ever.
--  * six settings with their baselines (Settings > Vaping duty, Settings > Staff): bond.shown_on_shops off, bond.put_in_from_main_until
--    2027-03-31, bond.duty_from 2027-04-01, bond.rows_max 8, bond.release_alert_hours 4, staff.bond_keeper off.
--  * four permissions with their baselines: bond.view, bond.record (the stock controller and the bond keeper), bond.setup, bond.correct (the
--    stock controller); never admin or the People manager (Auth\Permissions::sanitise()).
--  * the job bond_keeper at the END of staff_role.role (number 20: every stored grant keeps its number, as 0069 ... 0088 did).
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration), on MySQL 8.4. Every statement can run again and
-- changes nothing the second time, and a run stopped between any two statements runs again to the same end (each ALTER is ONE statement, made
-- only while its column is missing; CREATE TABLE IF NOT EXISTS; the rows ON DUPLICATE KEY, their baselines only when missing):
--   warehouse and channel_warehouse: ONE ALTER each (a column, a check, a key; both tables hold a handful of rows). staff_role: ONE ALTER of the
--   column's list, ALGORITHM = COPY, LOCK = SHARED (as 0088; reads go on), only while the list is 0088's exactly; the list with bond_keeper
--   already: nothing; anything else: the file STOPS at its FIRST statement (a select of a column that does not exist), nothing changed and 0107
--   NOT recorded. channel_warehouse.shows_stock found already: it must be 0107's whole (type, default, its check), else the file STOPS at its
--   SECOND statement the same way (fix round 2, #25).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND (once 0107 is recorded): the columns, tables, settings, permission rows and the job's word. The
-- release before refuses a schema with a migration it has no file for, so the way back is the ROLLBACK build (branch cw1279-bond-rollback: the
-- release before + this file byte for byte + the grants of the new tables, so the old build never gives them UPDATE or DELETE), and ONLY while
-- no bond warehouse exists (PLAN s14). Once one exists: fix forward.

-- FIRST: staff_role.role must be 0088's list (or 0107's: a second run). Anything else STOPS the file here (a select of a column that does not
-- exist), before anything is changed, and 0107 is NOT recorded.
SET @cw_0107_type = (SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'staff_role' AND column_name = 'role');
SET @cw_0107_guard = IF(@cw_0107_type IN ('enum(''viewer'',''mapper'',''mapping_lead'',''warehouse'',''manager'',''admin'',''buyer'',''purchasing_manager'',''goods_in'',''purchasing_desk'',''stock_controller'',''reviewer'',''accountant'',''auditor'',''people_manager'',''finance'',''delivery_bills'',''expenses'',''owner_view'')',
    'enum(''viewer'',''mapper'',''mapping_lead'',''warehouse'',''manager'',''admin'',''buyer'',''purchasing_manager'',''goods_in'',''purchasing_desk'',''stock_controller'',''reviewer'',''accountant'',''auditor'',''people_manager'',''finance'',''delivery_bills'',''expenses'',''owner_view'',''bond_keeper'')'),
  'DO 0', 'SELECT cw_0107_stops_staff_role_role_is_not_0088s_list FROM staff_role LIMIT 0');
PREPARE cw_0107 FROM @cw_0107_guard;
EXECUTE cw_0107;
DEALLOCATE PREPARE cw_0107;

-- SECOND: channel_warehouse.shows_stock, when it is there already (a run again after a stop: its ALTER below runs only while the column is
-- missing), must be exactly 0107's: TINYINT(1) NOT NULL DEFAULT 0 with its enforced check ck_channel_warehouse_shows. Anything else (another
-- default, no check, another check) STOPS the file here, nothing changed and 0107 NOT recorded (fix round 2, the Codex final review #25).
SET @cw_0107_shows = (SELECT IF(COUNT(*) = 0 OR (MAX(c.COLUMN_TYPE) = 'tinyint(1)' AND MAX(c.IS_NULLABLE) = 'NO' AND MAX(c.COLUMN_DEFAULT) = '0' AND MAX(c.EXTRA) = ''
    AND (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS k
           ON k.CONSTRAINT_SCHEMA = t.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = t.CONSTRAINT_NAME
         WHERE t.CONSTRAINT_SCHEMA = DATABASE() AND t.TABLE_NAME = 'channel_warehouse' AND t.CONSTRAINT_TYPE = 'CHECK' AND t.ENFORCED = 'YES'
           AND t.CONSTRAINT_NAME = 'ck_channel_warehouse_shows'
           AND REPLACE(REPLACE(k.CHECK_CLAUSE, '`', ''), ' ', '') = '((shows_stockin(0,1))and((shows_stock=0)or(is_sellable=0)))') = 1),
  'DO 0', 'SELECT cw_0107_stops_channel_warehouse_shows_stock_is_not_0107s FROM channel_warehouse LIMIT 0')
  FROM information_schema.COLUMNS c WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'channel_warehouse' AND c.COLUMN_NAME = 'shows_stock');
PREPARE cw_0107 FROM @cw_0107_shows;
EXECUTE cw_0107;
DEALLOCATE PREPARE cw_0107;

SET @cw_0107_wh = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE warehouse ADD COLUMN kind ENUM(''normal'',''bond'') NOT NULL DEFAULT ''normal'' COMMENT ''CW-1279: bond = the bonded warehouse (0107, BW1); set when added, never changed'', '
  'ADD COLUMN bond_one TINYINT GENERATED ALWAYS AS (IF(kind = ''bond'', 1, NULL)) VIRTUAL COMMENT ''one bond warehouse at most (0107, BW2)'', '
  'ADD UNIQUE KEY uq_warehouse_one_bond (bond_one), '
  'ADD CONSTRAINT ck_warehouse_bond CHECK (kind = ''normal'' OR (is_sellable = 0 AND stock_owner = ''own''))',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'warehouse' AND COLUMN_NAME = 'kind');
PREPARE cw_0107 FROM @cw_0107_wh;
EXECUTE cw_0107;
DEALLOCATE PREPARE cw_0107;

SET @cw_0107_cw = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE channel_warehouse ADD COLUMN shows_stock TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''CW-1279: 1 = the websites show this non-sellable warehouse''''s stock too (0107)'', '
  'ADD CONSTRAINT ck_channel_warehouse_shows CHECK (shows_stock IN (0, 1) AND (shows_stock = 0 OR is_sellable = 0))',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel_warehouse' AND COLUMN_NAME = 'shows_stock');
PREPARE cw_0107 FROM @cw_0107_cw;
EXECUTE cw_0107;
DEALLOCATE PREPARE cw_0107;

CREATE TABLE IF NOT EXISTS bond_item (
  id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  sku_id               INT UNSIGNED NOT NULL,
  admitted_by          INT UNSIGNED NULL COMMENT 'staff id (NULL: a system job)',
  admitted_actor       VARCHAR(64) NOT NULL,
  admitted_at          DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  note                 VARCHAR(255) NULL,
  withdrawn_at         DATETIME(6) NULL,
  withdrawn_by         INT UNSIGNED NULL,
  withdrawn_actor      VARCHAR(64) NULL,
  withdraw_reason      VARCHAR(500) NULL,
  opening_closed_at    DATETIME(6) NULL COMMENT 'the item''s opening closed, with its reconcile (BW8)',
  opening_closed_by    INT UNSIGNED NULL,
  opening_closed_actor VARCHAR(64) NULL,
  opening_reconcile    JSON NULL COMMENT 'the figures the opening was closed on',
  active_sku_id        INT UNSIGNED GENERATED ALWAYS AS (IF(withdrawn_at IS NULL, sku_id, NULL)) STORED,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bond_item_active (active_sku_id),
  KEY ix_bond_item_sku (sku_id),
  CONSTRAINT fk_bond_item_sku FOREIGN KEY (sku_id) REFERENCES sku (id),
  CONSTRAINT ck_bond_item_withdrawn CHECK ((withdrawn_at IS NULL) = (withdrawn_actor IS NULL) AND (withdrawn_at IS NULL) = (withdraw_reason IS NULL)),
  CONSTRAINT ck_bond_item_opening CHECK ((opening_closed_at IS NULL) = (opening_closed_actor IS NULL) AND (opening_closed_at IS NULL) = (opening_reconcile IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: the items admitted to the bond, a period each (0107, BW7)';

CREATE TABLE IF NOT EXISTS bond_place (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  warehouse_id       SMALLINT UNSIGNED NOT NULL,
  code               VARCHAR(8) NOT NULL COMMENT 'B3-02 (a level) or B3-02-01 (a spot of it); never changed',
  parent_id          INT UNSIGNED NULL COMMENT 'a spot: its level',
  name               VARCHAR(100) NOT NULL,
  is_active          TINYINT(1) NOT NULL DEFAULT 1,
  open_count_doc_id  INT UNSIGNED NULL COMMENT 'the open count sheet that freezes this place (R3-7)',
  created_by         INT UNSIGNED NULL,
  created_actor      VARCHAR(64) NOT NULL,
  created_at         DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_bond_place_code (warehouse_id, code),
  KEY ix_bond_place_parent (parent_id),
  CONSTRAINT fk_bond_place_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouse (id),
  CONSTRAINT fk_bond_place_parent FOREIGN KEY (parent_id) REFERENCES bond_place (id),
  CONSTRAINT ck_bond_place_code CHECK (REGEXP_LIKE(code, '^[A-H][1-9]-(0[1-9]|[1-9][0-9])(-(0[1-9]|[1-9][0-9]))?$', 'c')),
  CONSTRAINT ck_bond_place_level CHECK ((parent_id IS NULL) = (CHAR_LENGTH(code) = 5)),
  CONSTRAINT ck_bond_place_active CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: the bond''s places, levels and their spots (0107, BW3)';

CREATE TABLE IF NOT EXISTS bond_stock (
  place_id    INT UNSIGNED NOT NULL,
  sku_id      INT UNSIGNED NOT NULL,
  qty         INT NOT NULL DEFAULT 0,
  updated_at  DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (place_id, sku_id),
  KEY ix_bond_stock_sku (sku_id, place_id),
  CONSTRAINT ck_bond_stock_qty CHECK (qty >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: what each bond place holds of each item (0107); no foreign key (I21), checked nightly';

CREATE TABLE IF NOT EXISTS bond_series (
  prefix   CHAR(3) NOT NULL,
  last_no  INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (prefix),
  CONSTRAINT ck_bond_series_prefix CHECK (prefix IN ('BPI', 'BTO', 'BMV', 'BCN', 'BCR'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: the numbers of the bond''s records per kind (0107)';

CREATE TABLE IF NOT EXISTS bond_doc (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  warehouse_id      SMALLINT UNSIGNED NOT NULL,
  number            VARCHAR(16) NOT NULL,
  kind              ENUM('put_in','take_out','move','count','correction') NOT NULL,
  status            ENUM('draft','open','posted','abandoned') NOT NULL,
  version           INT UNSIGNED NOT NULL DEFAULT 1,
  form_key          CHAR(32) NULL COMMENT 'the form it came from (one effect per form)',
  place_id          INT UNSIGNED NULL COMMENT 'a count sheet: the ONE place it counts (R3-7)',
  corrects_line_id  INT UNSIGNED NULL COMMENT 'a correction: the line it corrects',
  release_list      TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'a take-out started from the release list (capped by the paid shortage, R3-9)',
  reason            VARCHAR(500) NULL,
  note              VARCHAR(255) NULL,
  created_by        INT UNSIGNED NULL,
  created_actor     VARCHAR(64) NOT NULL,
  created_at        DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  posted_by         INT UNSIGNED NULL,
  posted_actor      VARCHAR(64) NULL,
  posted_at         DATETIME(6) NULL,
  abandoned_by      INT UNSIGNED NULL,
  abandoned_actor   VARCHAR(64) NULL,
  abandoned_at      DATETIME(6) NULL,
  abandon_reason    VARCHAR(500) NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bond_doc_number (number),
  UNIQUE KEY uq_bond_doc_form (form_key),
  KEY ix_bond_doc_kind (kind, status, posted_at),
  KEY ix_bond_doc_place (place_id, status),
  KEY ix_bond_doc_corrects (corrects_line_id),
  CONSTRAINT fk_bond_doc_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouse (id),
  CONSTRAINT ck_bond_doc_number CHECK (REGEXP_LIKE(number, '^B(PI|TO|MV|CN|CR)-[0-9]{6,}$', 'c')),
  CONSTRAINT ck_bond_doc_posted CHECK ((status = 'posted') = (posted_at IS NOT NULL) AND (posted_at IS NULL) = (posted_actor IS NULL)),
  CONSTRAINT ck_bond_doc_abandoned CHECK ((status = 'abandoned') = (abandoned_at IS NOT NULL) AND (abandoned_at IS NULL) = (abandoned_actor IS NULL)
    AND (abandoned_at IS NULL) = (abandon_reason IS NULL)),
  CONSTRAINT ck_bond_doc_open CHECK (status <> 'open' OR kind = 'count'),
  CONSTRAINT ck_bond_doc_count CHECK ((kind = 'count') = (place_id IS NOT NULL)),
  CONSTRAINT ck_bond_doc_correction CHECK ((kind = 'correction') = (corrects_line_id IS NOT NULL) AND (kind = 'correction') <= (reason IS NOT NULL)),
  CONSTRAINT ck_bond_doc_release CHECK (release_list = 0 OR kind = 'take_out')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: a record of the bond: put-in, take-out, move, count, correction (0107, BW4)';

CREATE TABLE IF NOT EXISTS bond_line (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  doc_id         INT UNSIGNED NOT NULL,
  line_no        SMALLINT UNSIGNED NOT NULL,
  sku_id         INT UNSIGNED NOT NULL,
  from_place_id  INT UNSIGNED NULL COMMENT 'NULL: the warehouse here (MAIN)',
  to_place_id    INT UNSIGNED NULL COMMENT 'NULL: the warehouse here (MAIN)',
  qty            INT NOT NULL COMMENT 'units moved (> 0); a count line: the difference booked (counted - expected)',
  expected       INT NULL COMMENT 'a count line: what the place held',
  counted        INT NULL COMMENT 'a count line: what was counted',
  reason         VARCHAR(500) NULL COMMENT 'a count line with a difference: why',
  liquid_ml      DECIMAL(6,1) NULL COMMENT 'snapshot at posting: the item card''s ml per unit',
  duty_liable    TINYINT(1) NULL COMMENT 'snapshot at posting: the card''s duty status (NULL: not said)',
  pence_per_ml   INT NOT NULL COMMENT 'snapshot at posting: receiving.duty_pence_per_ml',
  duty_pence     BIGINT NULL COMMENT 'duty of the units leaving duty suspension on this line, rounded once on the line (NULL: none or not knowable)',
  trial          TINYINT(1) NOT NULL COMMENT '1: posted before bond.duty_from (no duty owed)',
  line_hash      CHAR(64) NOT NULL COMMENT 'sha256 of the line as posted (BondService::lineHash)',
  created_at     DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (id),
  UNIQUE KEY uq_bond_line (doc_id, line_no),
  KEY ix_bond_line_sku (sku_id),
  KEY ix_bond_line_from (from_place_id),
  KEY ix_bond_line_to (to_place_id),
  CONSTRAINT fk_bond_line_doc FOREIGN KEY (doc_id) REFERENCES bond_doc (id),
  CONSTRAINT ck_bond_line_count CHECK ((expected IS NULL) = (counted IS NULL) AND (counted IS NULL OR (counted >= 0 AND expected >= 0 AND qty = counted - expected))),
  CONSTRAINT ck_bond_line_qty CHECK (counted IS NOT NULL OR qty > 0),
  CONSTRAINT ck_bond_line_hash CHECK (REGEXP_LIKE(line_hash, '^[0-9a-f]{64}$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: the lines of a bond record, written once at posting with their snapshot (0107)';

CREATE TABLE IF NOT EXISTS bond_journal (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  doc_id          INT UNSIGNED NOT NULL,
  line_id         INT UNSIGNED NOT NULL,
  place_id        INT UNSIGNED NOT NULL,
  sku_id          INT UNSIGNED NOT NULL,
  delta           INT NOT NULL,
  qty_after       INT NOT NULL,
  ledger_id       BIGINT UNSIGNED NULL COMMENT 'the stock_ledger row of the bond''s leg (put-in, take-out, count difference, correction; R3-10)',
  main_ledger_id  BIGINT UNSIGNED NULL COMMENT 'the stock_ledger row of the leg here (put-in, take-out and their corrections)',
  staff_user_id   INT UNSIGNED NULL,
  actor           VARCHAR(64) NOT NULL,
  at              DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bond_journal_ledger (ledger_id),
  UNIQUE KEY uq_bond_journal_main (main_ledger_id),
  KEY ix_bond_journal_place (place_id, sku_id, id),
  KEY ix_bond_journal_sku (sku_id, at),
  KEY ix_bond_journal_doc (doc_id),
  CONSTRAINT ck_bond_journal_delta CHECK (delta <> 0 AND qty_after >= 0),
  CONSTRAINT ck_bond_journal_main CHECK (main_ledger_id IS NULL OR ledger_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: every change of a bond place, append-only (0107, BW5); no foreign key (I21), checked nightly';

CREATE TABLE IF NOT EXISTS bond_opening (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  level_id       INT UNSIGNED NOT NULL COMMENT 'the LEVEL (a spot''s opening is its level''s, R3-1)',
  sku_id         INT UNSIGNED NOT NULL,
  doc_id         INT UNSIGNED NOT NULL,
  line_id        INT UNSIGNED NOT NULL,
  qty            INT NOT NULL,
  staff_user_id  INT UNSIGNED NULL,
  actor          VARCHAR(64) NOT NULL,
  at             DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bond_opening (level_id, sku_id),
  KEY ix_bond_opening_sku (sku_id),
  CONSTRAINT ck_bond_opening_qty CHECK (qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1279: the one opening of an item on a level, kept for ever (0107, R3-1); no foreign key (I21)';

-- The settings (Settings > Vaping duty and Settings > Staff, each change kept with its history). Run again: the rows as they are then.
INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('bond.shown_on_shops','string','"off"',0,'BW1','The websites show the bond''s stock on top of the stock here: off or on (one switch for every website that sells from MAIN)'),
 ('bond.put_in_from_main_until','date','"2027-03-31"',0,'BW1','The last UK day stock may be put into the bond from the warehouse here'),
 ('bond.duty_from','date','"2027-04-01"',0,'BW1','The first UK day a take-out from the bond owes duty; take-outs before it are a trial (no duty owed)'),
 ('bond.rows_max','int','8',0,'BW1','How many rows the bond''s places may have (A, B, ...; at most 8: A to H)'),
 ('bond.release_alert_hours','int','4',0,'BW1','A paid order waiting this many hours for stock to be taken out of the bond raises an alert'),
 ('staff.bond_keeper','string','"off"',0,'BW1','The bond keeper''s job: off (nobody can be given it and it opens nothing) or on')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key IN ('bond.shown_on_shops', 'bond.put_in_from_main_until', 'bond.duty_from', 'bond.rows_max',
    'bond.release_alert_hours', 'staff.bond_keeper')
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);

-- The four permissions (Settings > Users > Roles and permissions), each with its baseline. Run again: the rows as they are then.
INSERT INTO role_permission (permission, roles, updated_actor) VALUES ('bond.view', 'stock_controller,bond_keeper', 'system:migrate'),
  ('bond.record', 'stock_controller,bond_keeper', 'system:migrate'),
  ('bond.setup', 'stock_controller', 'system:migrate'),
  ('bond.correct', 'stock_controller', 'system:migrate')
  ON DUPLICATE KEY UPDATE permission = permission;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'permission', p.permission, 1, 'baseline', JSON_OBJECT('roles', p.roles), 'system:migrate'
  FROM role_permission p WHERE p.permission IN ('bond.view', 'bond.record', 'bond.setup', 'bond.correct')
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'permission' AND c.subject_key = p.permission);

-- The bond keeper's job, at the END of the list (0088's nineteen keep their numbers): only while the list is 0088's (checked at the top).
SET @cw_0107_type = (SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'staff_role' AND column_name = 'role');
SET @cw_0107_role = IF(@cw_0107_type = 'enum(''viewer'',''mapper'',''mapping_lead'',''warehouse'',''manager'',''admin'',''buyer'',''purchasing_manager'',''goods_in'',''purchasing_desk'',''stock_controller'',''reviewer'',''accountant'',''auditor'',''people_manager'',''finance'',''delivery_bills'',''expenses'',''owner_view'')',
  'ALTER TABLE staff_role MODIFY COLUMN role ENUM(''viewer'',''mapper'',''mapping_lead'',''warehouse'',''manager'',''admin'',''buyer'',''purchasing_manager'',''goods_in'',''purchasing_desk'',''stock_controller'',''reviewer'',''accountant'',''auditor'',''people_manager'',''finance'',''delivery_bills'',''expenses'',''owner_view'',''bond_keeper'') NOT NULL, ALGORITHM = COPY, LOCK = SHARED',
  'DO 0');
PREPARE cw_0107 FROM @cw_0107_role;
EXECUTE cw_0107;
DEALLOCATE PREPARE cw_0107;
