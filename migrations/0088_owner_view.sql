-- 0088_owner_view.sql — CW-1198: the business owner's view-only sign-in (the job "Business owner (view only)") and the shop each person's
-- Profit pages open on (docs/decisions.md OV1-; design: cw_work/cw1198_salman_dashboard/PLAN.md v3; the owner, 30 Nov 2026: "your design seems
-- fine. start build"; his answers Q1-Q5). Structure and settings only: NO permission row is changed (the job is added to profit.view on the
-- read, Auth\Permissions::REQUIRED, as the People manager on staff.view), and nobody is given the job here.
--
--  * staff_role.role gets `owner_view` at the END of its list (number 19: the stored number of every grant stays what it was, as 0069, 0074,
--    0077 and 0079 did). The job holds nothing while the setting staff.owner_view is `off` (seeded off; Auth\RoleMap) and cannot be given.
--  * staff_user.default_channel_id: the shop a person's Profit pages and Dashboard open on (NULL: none, everyone today); set on the People
--    page by a People manager (Staff\StaffAdmin::setDefaultShop, audited).
--  * staff_session.code_at: when a 6-digit code was really checked for this session (NULL: made without one, the password-only sign-in of
--    the 2-step switch, a password change, or before this release). A session of a limited job is live only with it (Auth\Sessions::resolve).
--  * staff_session.for_limited: whether the session was issued to a holder of a limited job (0 for every session before this release); a
--    session is live only while it matches the jobs held now, so a role restore either way ends it (the Codex review of stage A, M2).
--  * Four settings with their baselines: staff.owner_view (off / on: the job as a whole), session.owner_idle_minutes (1,440 = 24 hours) and
--    session.owner_absolute_hours (168 = 7 days): the job's own session limits (the stricter of these and the global ones), and
--    profit.shop_choice_minutes (30: how long a shop picked on the switch stays, 0 = never kept).
--
-- HOW IT IS APPLIED: every statement can run again and changes nothing the second time, and a run stopped between any two statements (the
-- migrator runs a file statement by statement, with no transaction around it) runs again to the same end: each column is added only while
-- it is missing (a prepared statement, as 0060 / 0061), its foreign key only while missing, the settings ON DUPLICATE KEY with their
-- baselines only when missing, and ONE ALTER of staff_role (tiny; ALGORITHM = COPY, LOCK = SHARED, as 0079). The two new columns are
-- INSTANT (NULL, no default); existing sessions keep code_at NULL (they never open an owner page).

SET @cw_0088_user = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE staff_user ADD COLUMN default_channel_id SMALLINT UNSIGNED NULL COMMENT ''the shop the Profit pages open on (0088, OV8); NULL: none'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_user' AND COLUMN_NAME = 'default_channel_id');
PREPARE cw_0088 FROM @cw_0088_user;
EXECUTE cw_0088;
DEALLOCATE PREPARE cw_0088;

SET @cw_0088_fk = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE staff_user ADD CONSTRAINT fk_staff_user_default_channel FOREIGN KEY (default_channel_id) REFERENCES channel (id)',
  'DO 0')
  FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_user'
    AND CONSTRAINT_NAME = 'fk_staff_user_default_channel' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
PREPARE cw_0088 FROM @cw_0088_fk;
EXECUTE cw_0088;
DEALLOCATE PREPARE cw_0088;

SET @cw_0088_session = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE staff_session ADD COLUMN code_at DATETIME(6) NULL COMMENT ''when a 6-digit code was checked for this session (0088, OV4); NULL: none'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_session' AND COLUMN_NAME = 'code_at');
PREPARE cw_0088 FROM @cw_0088_session;
EXECUTE cw_0088;
DEALLOCATE PREPARE cw_0088;

SET @cw_0088_limited = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE staff_session ADD COLUMN for_limited TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1: issued to a holder of a limited job (0088, OV4); must match the jobs held now'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_session' AND COLUMN_NAME = 'for_limited');
PREPARE cw_0088 FROM @cw_0088_limited;
EXECUTE cw_0088;
DEALLOCATE PREPARE cw_0088;

-- The four settings (Settings > Staff and Settings > Profit, each change kept with its history). Run again: the rows as they are then.
INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('staff.owner_view','string','"off"',0,'OV5','The business owner''s job (view only): off (nobody can be given it and it opens nothing) or on'),
 ('session.owner_idle_minutes','int','1440',0,'OV6','The business owner''s job: signed out after this many minutes without opening a page (the stricter of this and session.idle_minutes)'),
 ('session.owner_absolute_hours','int','168',0,'OV6','The business owner''s job: signed out this many hours after signing in, however active (the stricter of this and session.absolute_hours)'),
 ('profit.shop_choice_minutes','int','30',0,'OV8','A shop picked on the shop switch stays this many minutes of use for a person with a shop shown first (0: never kept)')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key IN ('staff.owner_view', 'session.owner_idle_minutes', 'session.owner_absolute_hours', 'profit.shop_choice_minutes')
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);

ALTER TABLE staff_role MODIFY COLUMN role ENUM('viewer','mapper','mapping_lead','warehouse','manager','admin','buyer','purchasing_manager',
    'goods_in','purchasing_desk','stock_controller','reviewer','accountant','auditor','people_manager','finance','delivery_bills','expenses','owner_view') NOT NULL,
  ALGORITHM = COPY, LOCK = SHARED;
