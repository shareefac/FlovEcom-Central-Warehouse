-- 0110_reorder_five.sql — CW-1303: the five Reorder changes (the owner, CW chat 23 Dec 2026 12:25 UK: "Yes, all five"; docs/decisions.md RF1-RF9).
--
--  * reorder_line gets two columns at its end: round_to (RF2), the step single items are suggested in, as it was set when the line was worked out (the
--    SETTING, not whether it applies: that follows from the pack, the smallest order, the steps and the smallest and largest stock in use, so a line
--    worked out again for another pack or another number of days uses the same number; NULL: not stored yet, read as 1 = exact), and last_supplier_id
--    (RF3), the supplier of the newest standing delivery of the product (NULL: none known). The refresh writes both with every line.
--  * reorder_later (RF5): "Supplier has none": a product hidden from what to buy for 3, 7 or 14 days, for ONE supplier (the main one when it was
--    pressed). One row for a product and a supplier, written again when it is pressed again, never deleted (Schema\Grants). Whether it still
--    hides is worked out at every read (Reorder\ReorderLater): the UK day, the main supplier now, a delivery or goods on an invoice since.
--  * app_setting `reorder.round_to`, 5, agreed ("amounts in 5s" is point 3 of the five he said yes to), 1 to 100; 1 = exact amounts, as before; with its
--    baseline.
--  * Nothing else: no index is added or dropped (the list's order is sorted when it is read, as it was for "Buy for N days"), no row is filled in.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): the two columns, ALGORITHM = INSTANT (no table copy,
--   no row changed), each prepared only while it is missing; the table, only while it is not there; the setting and its baseline, only while each
--   is missing (a setting somebody made or changed is left as it is, and no version is written over a history). A run stopped anywhere runs
--   again cleanly; a run again changes nothing.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the columns, the table and the setting. The code before names the columns it writes, so it runs on this
--   schema, leaves the two as they were and never reads the table: every hidden product is on its list again. Its refresh writes every line again (its
--   sha1 differs), in exact amounts. The code before refuses a schema with a migration it has no file for: the way back is a rollback build (the
--   release before + this file byte for byte + reorder_later named in its Schema\Grants::NO_DELETE), never the release before itself.

SET @cw_0110 = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE reorder_line ADD COLUMN round_to SMALLINT UNSIGNED NULL COMMENT ''single items are suggested in steps of this (the setting when the line was worked out); NULL: 1'', ALGORITHM = INSTANT',
    'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reorder_line' AND COLUMN_NAME = 'round_to');
PREPARE cw_0110 FROM @cw_0110;
EXECUTE cw_0110;
DEALLOCATE PREPARE cw_0110;

SET @cw_0110 = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE reorder_line ADD COLUMN last_supplier_id INT UNSIGNED NULL COMMENT ''the supplier of the newest standing delivery (NULL: none known)'', ALGORITHM = INSTANT',
    'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reorder_line' AND COLUMN_NAME = 'last_supplier_id');
PREPARE cw_0110 FROM @cw_0110;
EXECUTE cw_0110;
DEALLOCATE PREPARE cw_0110;

CREATE TABLE IF NOT EXISTS reorder_later (
  sku_id        INT UNSIGNED     NOT NULL,
  supplier_id   INT UNSIGNED     NOT NULL COMMENT 'the main supplier when it was pressed: it has none',
  days          TINYINT UNSIGNED NOT NULL COMMENT '3, 7 or 14',
  until_on      DATE             NOT NULL COMMENT 'the UK day the product is back on the list by itself (the day it was shown again, when a person did that)',
  seen_at       DATETIME(6)      NOT NULL COMMENT 'UTC: when the figures the person saw were read; a delivery or goods on an invoice since then bring it back',
  hidden_at     DATETIME(6)      NOT NULL COMMENT 'UTC: when it was pressed',
  hidden_by     INT UNSIGNED     NULL,
  hidden_actor  VARCHAR(64)      NOT NULL,
  PRIMARY KEY (sku_id, supplier_id),
  KEY ix_reorder_later_until (until_on),
  KEY ix_reorder_later_supplier (supplier_id),
  KEY ix_reorder_later_by (hidden_by),
  CONSTRAINT fk_reorder_later_sku FOREIGN KEY (sku_id) REFERENCES sku (id),
  CONSTRAINT fk_reorder_later_supplier FOREIGN KEY (supplier_id) REFERENCES supplier (id),
  CONSTRAINT fk_reorder_later_by FOREIGN KEY (hidden_by) REFERENCES staff_user (id),
  CONSTRAINT ck_reorder_later_days CHECK (days IN (3, 7, 14))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='"Supplier has none": products left off what to buy for some days (Reorder\\ReorderLater)';

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description)
  SELECT 'reorder.round_to', 'int', '5', 0, 'RF2',
    'Reorder suggests single items in steps of this number: the nearest one, and never below one step; 1 = exact amounts'
  FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM app_setting s WHERE s.setting_key = 'reorder.round_to');

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key = 'reorder.round_to'
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);
