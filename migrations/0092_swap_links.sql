-- 0092_swap_links.sql — the swap release (tracker CW-1215; docs/decisions.md SW1-SW12): a packer cannot find item A, the shop cancels A's unit
-- without a refund and sends item B on an office sub order (sub_of the original) at GBP 0. Connector 0.4.22 says which cancelled line(s) each
-- B line was sent in place of (`replaces`, the order snapshot's optional field; with `reason`). The owner, CW chat 3 Dec 2026: built once for all
-- three shops, Vape and Go first; 22:27 "yes" to building it on the test copies.
--
--  * sale_swap: one row per link the newest worked-out snapshot of a sub order sends (B line, A line); kept when a newer snapshot no longer sends
--    it (removed_at), never deleted. `resolved` says whether it counts now (SW2: the sub order is a paid sub order of the order that holds A, A is
--    cancelled and not removed, B is neither); `why` says what is missing when it does not (the list "Swap links to look at"). Written ONLY by
--    Profit\OrderSnapshots::apply (Profit\SaleSwaps), under the guards of both orders, in the snapshot's own transaction.
--  * sale_line.swap_kept: 1 = this cancelled line keeps its sale because a resolved link names it (SW3: units 0, cost 0).
--  * sale_order.swap_kept (its lines kept so), swaps, swap_cost and swap_open (the resolved replacement lines sent for its lines, their cost and
--    how many of them have no known cost yet: its margin is worked out with them, as resend_cost), swap_own_cost / swap_own_open (the part of
--    those that is the selling shop's own goods), swap_out_cost / swap_out_own_cost (the cost of its OWN lines that are resolved replacements
--    sent for another order: inside its cost, left out of its margin), swap_only (1 = a sub order whose every counting line is a resolved
--    replacement: no order, a swap).
--  * profit_day.swaps: the swap-only sub orders of the day with units (as `resends`); `orders` leaves them out.
--    Every new figure is 0 while no link resolves: a shop whose connector sends no `replaces` (0.4.21 and before) keeps every figure as before.
--  * app_setting `profit.swap_rule` ("on"; one of on, off; SW24), with its version 1 (baseline) in config_change: "off" = the links are still
--    taken, stored and listed, but none resolves (every order worked out by the rules before this release); the code reads "off" while the row
--    is not there. A change applies to each order the next time it is worked out: bin/swap_rework.php --go works every order that holds or is
--    named by a link out again (the way back that needs no rollback: the setting off, then the re-work).
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, writers stopped, as every migration): statement by statement, on
-- MySQL 8.4 —
--   1. CREATE TABLE IF NOT EXISTS sale_swap: a new, empty table (no existing table touched).
--   2. ALTER TABLE sale_line (~1 million rows live) ADD COLUMN swap_kept, ALGORITHM = INSTANT.
--   3. ALTER TABLE sale_order (one row per order: fewer than sale_line) ADD 13 columns in ONE statement, ALGORITHM = INSTANT (one row version, not 13).
--   4. ALTER TABLE profit_day (one row per store and day: small) ADD COLUMN swaps, ALGORITHM = INSTANT.
--   5. INSERT of the setting and its baseline (one row each, only when not there).
--   Each ALTER runs only while its column is not there (a prepared statement) and names ALGORITHM = INSTANT explicitly: it changes the table's
--   metadata only, never copies or rebuilds the table, and if the server cannot do it instantly (a table at InnoDB's 64 instant row versions,
--   for one) the statement FAILS instead of silently copying a big table under a lock. Earlier migrations altered these tables only a few
--   times (sale_order and sale_line 3 statements each in 0083, profit_day 6 in 0077-0084), far from that limit. The stock tables are not touched (0093 adds two setting rows only). No row is changed, nothing is deleted.
--   A second run does nothing.
--   This file was changed in place during the release's review (round 1: the swap_out_* columns; never applied anywhere that persists, so it
--   is not split). A TEST schema that applied an earlier version of it must be rebuilt (dropped and migrated again): the migrator refuses a
--   schema whose recorded checksum of an applied file differs from the file.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the table and the columns stay (the release before never reads them). A swap that resolved under
-- this release keeps its figures until its orders are worked out again; the release before then works them out its old way, but leaves its day
-- rows' `orders` / `swaps` as they were: after a code undo, rebuild the days of the orders in sale_swap (bin/rebuild_profit_days.php --apply on
-- those store-days) and the figures are the release before's exactly. The way back that needs no rollback is profit.swap_rule = off and
-- bin/swap_rework.php --go (every figure then as before this release, row for row); for the stock side, the setting of 0093.

CREATE TABLE IF NOT EXISTS sale_swap (
  channel_id   SMALLINT UNSIGNED NOT NULL,
  b_line_id    VARCHAR(64) NOT NULL COMMENT 'the replacement line (a line of the sub order)',
  a_line_id    VARCHAR(64) NOT NULL COMMENT 'the cancelled line B was sent in place of (a line of the original)',
  sub_ref      VARCHAR(64) NOT NULL COMMENT 'the order of the B line (the sub order)',
  orig_ref     VARCHAR(64) NULL COMMENT 'the order the sub order names (its sub_of) as its newest worked-out snapshot says; NULL: none',
  reason       ENUM('not_on_shelf','damaged','other') NULL COMMENT 'as the shop sent it (any other word = other); NULL: none sent',
  resolved     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: the link counts now (SW2)',
  why          VARCHAR(24) NULL COMMENT 'not resolved: what is missing (SaleSwaps::WHY); NULL when resolved',
  first_at     DATETIME(6) NOT NULL,
  updated_at   DATETIME(6) NOT NULL,
  removed_at   DATETIME(6) NULL COMMENT 'a newer snapshot of the sub order no longer sends this link (kept, counts nothing)',
  PRIMARY KEY (channel_id, b_line_id, a_line_id),
  KEY ix_sale_swap_sub (channel_id, sub_ref),
  KEY ix_sale_swap_orig (channel_id, orig_ref),
  KEY ix_sale_swap_a (channel_id, a_line_id),
  KEY ix_sale_swap_look (resolved, removed_at, updated_at) COMMENT 'Swap links to look at: the links not resolved, newest first',
  CONSTRAINT ck_sale_swap_flags CHECK (resolved IN (0, 1) AND (resolved = 0 OR why IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='per replacement line of a sub order: the cancelled line(s) of the original it was sent in place of (0092, the swap release)';

SET @cw_0092_sale_line = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sale_line'
  AND column_name = 'swap_kept') = 0,
  'ALTER TABLE sale_line ADD COLUMN swap_kept TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1: a cancelled line that keeps its sale (a resolved swap names it: units 0, cost 0)'', ALGORITHM = INSTANT',
  'DO 0');
PREPARE cw_0092_sale_line FROM @cw_0092_sale_line;
EXECUTE cw_0092_sale_line;
DEALLOCATE PREPARE cw_0092_sale_line;

SET @cw_0092_sale_order = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sale_order'
  AND column_name = 'swap_only') = 0,
  'ALTER TABLE sale_order ADD COLUMN swap_kept INT NOT NULL DEFAULT 0 COMMENT ''its cancelled lines that keep their sale (resolved swaps)'', ADD COLUMN swaps INT NOT NULL DEFAULT 0 COMMENT ''the resolved replacement lines sent for its lines'', ADD COLUMN swap_cost BIGINT NOT NULL DEFAULT 0 COMMENT ''pence: their buying cost (counted on the sub order''''s own day; its margin is worked out with it)'', ADD COLUMN swap_open INT NOT NULL DEFAULT 0 COMMENT ''of those, the lines whose cost is not known (none, or waiting): no margin meanwhile'', ADD COLUMN swap_own_cost BIGINT NOT NULL DEFAULT 0 COMMENT ''pence: of swap_cost, the replacements that are the selling shop''''s own goods'', ADD COLUMN swap_own_open INT NOT NULL DEFAULT 0 COMMENT ''of swap_open, the shop''''s own goods'', ADD COLUMN swap_out_cost BIGINT NOT NULL DEFAULT 0 COMMENT ''pence: the cost of ITS OWN lines that are resolved replacements sent for another order (inside cost; left out of its margin)'', ADD COLUMN swap_out_own_cost BIGINT NOT NULL DEFAULT 0 COMMENT ''of swap_out_cost, the shop''''s own goods'', ADD COLUMN swap_out_nc INT NOT NULL DEFAULT 0 COMMENT ''units of those lines with no buying price (left out of its margin''''s checks)'', ADD COLUMN swap_out_own_nc INT NOT NULL DEFAULT 0 COMMENT ''of swap_out_nc, the shop''''s own goods'', ADD COLUMN swap_out_wait INT NOT NULL DEFAULT 0 COMMENT ''those lines waiting for their cost (left out of its margin''''s checks)'', ADD COLUMN swap_out_own_wait INT NOT NULL DEFAULT 0 COMMENT ''of swap_out_wait, the shop''''s own goods'', ADD COLUMN swap_only TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1: a sub order whose every counting line is a resolved replacement (a swap, no order)'', ALGORITHM = INSTANT',
  'DO 0');
PREPARE cw_0092_sale_order FROM @cw_0092_sale_order;
EXECUTE cw_0092_sale_order;
DEALLOCATE PREPARE cw_0092_sale_order;

SET @cw_0092_profit_day = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'profit_day'
  AND column_name = 'swaps') = 0,
  'ALTER TABLE profit_day ADD COLUMN swaps INT NOT NULL DEFAULT 0 COMMENT ''the swap-only sub orders of the day with units (not orders)'', ALGORITHM = INSTANT',
  'DO 0');
PREPARE cw_0092_profit_day FROM @cw_0092_profit_day;
EXECUTE cw_0092_profit_day;
DEALLOCATE PREPARE cw_0092_profit_day;

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('profit.swap_rule','string','"on"',1,'SW24','A swap a shop sends (an item sent on a sub order in place of one not on the shelf): on (the original keeps its sale, the swap is not an order) or off (links kept and listed, figures as before)')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key = 'profit.swap_rule'
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);
