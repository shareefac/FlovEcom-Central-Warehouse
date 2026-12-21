-- 0108_bond_place_names.sql — CW-1283 (docs/decisions.md BW3, BW68-BW72): the bond's places get the names of the real building, on top of 0107
-- (main 5d78d9d2). The owner, CW chat 20 Dec 2026: each BAY between two blue uprights gets letters, after Z "AA, Ab then ba, bb, bc. aa1 , aa2,etc.
-- aa1-1 like that"; "A1 will be the bottom A2 will be the upper , A3 will be the third if there is"; "A1-1, A1-2 for each lines"; bay A "start
-- from the door on the left"; and on 21 Dec 2026 "Yes change it". No shelf any more: the old row and shelf are the bay.
--
--  * bond_place.code      was ROW-SHELF-LEVEL[-SPOT] ("B3-02", "B3-02-01"); now BAY LEVEL [- LINE]: a level "A1" (bay A, level 1 = the floor),
--                         "AA3"; a line of a level "A1-3" (the third stack of boxes from the left). Bay: 1-2 capitals A .. Z, AA .. ZZ (stored
--                         in capitals); level: one digit 1-9; line: 1-99, no leading 0. ck_bond_place_code and ck_bond_place_level are replaced
--                         (a level has no '-' and no parent; a line has one '-' and its level as parent). Codes still never change.
--  * bond_place.sort_key  the walking order, STORED and generated from the code (never written: Bond\PlaceCode::sortKey is the same figure):
--                         bay number (A = 1 .. Z = 26, AA = 27 .. ZZ = 702) x 1000 + level x 100 + line, so Z comes before AA, A9 before AA1,
--                         A1-2 before A1-10 and a level just before its lines. Its index ix_bond_place_walk (warehouse_id, sort_key): every list
--                         of places reads in this order. Worked out from the characters' codes only (ASCII), so a code outside the rule never
--                         fails here first: the check refuses it (3819).
--  * the setting bond.rows_max (8: rows A to H) is replaced by bond.bays_max (52: bays A to AZ; 1 to 702 = up to ZZ) with its baseline. The
--    old row goes with its history ONLY when that history is its one version-1 baseline (or there is none): a history must not outlive its
--    row (Admin\ConfigInvariants K2), and a row changed on the Settings page keeps its history (round 2, the Codex final review H1: no stop
--    for it, the new code ignores the key).
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration), on MySQL 8.4. Every statement can run again and
-- changes nothing the second time, and a run stopped between any two statements runs again to the same end:
--   FIRST: a place of the old naming (or of no rule) STOPS the file (a select of a column that does not exist, 1054), nothing changed and 0108
--   NOT recorded. On live there is none: no bond warehouse exists (bond_place has 0 rows on 21 Dec 2026). The table's new check would refuse it
--   too (the ALTER below would fail whole), but this names why.
--   SECOND: a sort_key already there that is not 0108's whole table change STOPS the file the same way (round 2, Codex M1): it must be a
--   STORED GENERATED int NOT NULL worked out from the code (ASCII / LOCATE), with the index ix_bond_place_walk (warehouse_id, sort_key) and
--   both of 0108's rules (the code, the level).
--   bond_place: ONE ALTER (MySQL DDL is not transactional: one statement is all or nothing), ALGORITHM = COPY, LOCK = SHARED (a stored generated
--   column and a check are added by a copy; the table is empty on live), only while sort_key is missing. The setting: its row and its baseline
--   only when missing; the old setting and its lone baseline in ONE delete, only while that is all its history (else left as it is).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND (once 0108 is recorded): sort_key, the two new rules and bond.bays_max. The release before refuses a
-- schema with a migration it has no file for, so the way back is the ROLLBACK build (5d78d9d2's code + this file byte for byte; no grant change):
-- its pages read bond.rows_max with its default (8) when the row is gone, and its place set-up (B3-02 codes) is refused by the new rule, so a
-- rollback is only while the bond has no place. Once places exist: fix forward.

-- FIRST: no place of the old naming (nor of no rule). Anything else STOPS the file here, before anything is changed, and 0108 is NOT recorded.
SET @cw_0108_codes = (SELECT IF(COUNT(*) = 0, 'DO 0', 'SELECT cw_0108_stops_bond_place_has_codes_of_the_old_naming FROM bond_place LIMIT 0')
  FROM bond_place WHERE NOT REGEXP_LIKE(code, '^[A-Z]{1,2}[1-9](-[1-9][0-9]?)?$', 'c') OR (parent_id IS NULL) <> (LOCATE('-', code) = 0));
PREPARE cw_0108 FROM @cw_0108_codes;
EXECUTE cw_0108;
DEALLOCATE PREPARE cw_0108;

-- SECOND: a sort_key that is there already (a run again after the ALTER) must be 0108's whole change: stored, generated from the code (ASCII and
-- LOCATE), an int that is never NULL, its walking-order index on (warehouse_id, sort_key), 0108's code rule and level rule. Else STOP, nothing changed.
SET @cw_0108_key = (SELECT IF(COUNT(*) = 0 OR (MAX(c.EXTRA) = 'STORED GENERATED' AND MAX(c.COLUMN_TYPE) = 'int' AND MAX(c.IS_NULLABLE) = 'NO'
    AND LOWER(MAX(c.GENERATION_EXPRESSION)) LIKE '%ascii(%' AND LOWER(MAX(c.GENERATION_EXPRESSION)) LIKE '%locate(%'
    AND (SELECT GROUP_CONCAT(i.COLUMN_NAME ORDER BY i.SEQ_IN_INDEX SEPARATOR ',') FROM information_schema.STATISTICS i
         WHERE i.TABLE_SCHEMA = DATABASE() AND i.TABLE_NAME = 'bond_place' AND i.INDEX_NAME = 'ix_bond_place_walk') = 'warehouse_id,sort_key'
    AND (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS k
           ON k.CONSTRAINT_SCHEMA = t.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = t.CONSTRAINT_NAME
         WHERE t.CONSTRAINT_SCHEMA = DATABASE() AND t.TABLE_NAME = 'bond_place' AND t.CONSTRAINT_TYPE = 'CHECK' AND t.ENFORCED = 'YES'
           AND ((t.CONSTRAINT_NAME = 'ck_bond_place_code' AND k.CHECK_CLAUSE LIKE '%[A-Z]{1,2}[1-9](-[1-9][0-9]?)?$%')
             OR (t.CONSTRAINT_NAME = 'ck_bond_place_level' AND LOWER(k.CHECK_CLAUSE) LIKE '%parent_id%' AND LOWER(k.CHECK_CLAUSE) LIKE '%locate(%'
                 AND LOWER(k.CHECK_CLAUSE) NOT LIKE '%char_length%'))) = 2),
  'DO 0', 'SELECT cw_0108_stops_bond_place_sort_key_is_not_0108s FROM bond_place LIMIT 0')
  FROM information_schema.COLUMNS c WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = 'bond_place' AND c.COLUMN_NAME = 'sort_key');
PREPARE cw_0108 FROM @cw_0108_key;
EXECUTE cw_0108;
DEALLOCATE PREPARE cw_0108;

-- bond_place: the two rules replaced, the walking order added, in ONE statement (only while sort_key is missing).
SET @cw_0108_alter = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE bond_place DROP CHECK ck_bond_place_code, DROP CHECK ck_bond_place_level, '
  'ADD COLUMN sort_key INT GENERATED ALWAYS AS ('
    'IF(ASCII(SUBSTRING(code, 2, 1)) >= 65, '
      '((ASCII(code) - 64) * 26 + ASCII(SUBSTRING(code, 2, 1)) - 64) * 1000 + (ASCII(SUBSTRING(code, 3, 1)) - 48) * 100, '
      '(ASCII(code) - 64) * 1000 + (ASCII(SUBSTRING(code, 2, 1)) - 48) * 100) '
    '+ IF(LOCATE(''-'', code) = 0, 0, IF(CHAR_LENGTH(code) - LOCATE(''-'', code) = 1, '
      'ASCII(SUBSTRING(code, LOCATE(''-'', code) + 1, 1)) - 48, '
      '(ASCII(SUBSTRING(code, LOCATE(''-'', code) + 1, 1)) - 48) * 10 + ASCII(SUBSTRING(code, LOCATE(''-'', code) + 2, 1)) - 48))'
  ') STORED NOT NULL COMMENT ''CW-1283: the walking order (0108): bay number x 1000 + level x 100 + line; generated from the code, never written'' AFTER code, '
  'ADD CONSTRAINT ck_bond_place_code CHECK (REGEXP_LIKE(code, ''^[A-Z]{1,2}[1-9](-[1-9][0-9]?)?$'', ''c'')), '
  'ADD CONSTRAINT ck_bond_place_level CHECK ((parent_id IS NULL) = (LOCATE(''-'', code) = 0)), '
  'ADD KEY ix_bond_place_walk (warehouse_id, sort_key), '
  'COMMENT = ''CW-1279, CW-1283: the bond''''s places, A1 (bay A, level 1) and its lines A1-1 .. (0107, 0108; BW3)'', '
  'ALGORITHM = COPY, LOCK = SHARED',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bond_place' AND COLUMN_NAME = 'sort_key');
PREPARE cw_0108 FROM @cw_0108_alter;
EXECUTE cw_0108;
DEALLOCATE PREPARE cw_0108;

-- The setting (Settings > Vaping duty, each change kept with its history). Run again: the row as it is then.
INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('bond.bays_max','int','52',0,'BW3','How many bays of places the bond may have, named by letters from the door on the left: A, B ... Z, then AA, AB ... (52: A to AZ; at most 702: ZZ)')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key = 'bond.bays_max'
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);

-- The old setting with its history in ONE statement, only while that history is its one version-1 baseline (or none): a setting changed on the
-- Settings page is left as it is, with its history (H1). Run again: nothing left to delete (or the same kept row: nothing done).
SET @cw_0108_rows = (SELECT IF(COUNT(*) = 0 OR (COUNT(*) = 1 AND MAX(version) = 1 AND MAX(action) = 'baseline'),
  'DELETE s, c FROM app_setting s LEFT JOIN config_change c ON c.subject_type = ''setting'' AND c.subject_key = s.setting_key '
  'WHERE s.setting_key = ''bond.rows_max''',
  'DO 0')
  FROM config_change WHERE subject_type = 'setting' AND subject_key = 'bond.rows_max');
PREPARE cw_0108 FROM @cw_0108_rows;
EXECUTE cw_0108;
DEALLOCATE PREPARE cw_0108;
