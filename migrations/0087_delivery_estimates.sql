-- 0087_delivery_estimates.sql — CW-1197: an estimated delivery cost for a parcel whose carrier bill is not in yet (docs/decisions.md DE1-;
-- design: cw_work/cw1197_estimated_delivery/PLAN.md v3; the owner's answers of 30 Nov 2026: Q1 yes, its own line "Delivery not billed yet
-- (estimated)" taken off Real profit; Q2 yes, an estimate ends when the bills are 7 days (DPD) / 14 days (Royal Mail) past it, 45 days at
-- most; Q3 yes, Vape Big's Royal Mail parcels estimated from 1 Dec at Vape and Go's prices until its own bills are in CW).
-- It only ADDS: no existing row or table changes.
--
--  * NOTHING about an estimate is stored for the figures (DE1): the pages work it out in their own snapshot from the live tables
--    (CW\Profit\DeliveryEstimates::evaluate). No profit_day column, no ALTER, no rebuild, no new role or permission.
--  * delivery_est_snapshot: the nightly NOTE of what was estimated (bin/delivery_estimates.php --snapshot, one transaction a night, by its
--    primary key at most once a night): per shop, paid day and carrier the real delivery figures and the estimate of that night, for the
--    "how close was it" panel and the health alert. No page reads it for a figure. Never updated, never deleted (Grants: SELECT, INSERT).
--    Shop, days, carrier, counts and pence only: nothing personal.
--  * delivery_est_cache (the lead's decisions of 30 Nov 2026, DE16 and DE17: PLAN 6.4's fallback): the LAST evaluation (row 1) and its
--    60-day ended list (row 2), each with the stamp of its MUST-MATCH inputs (the bills, the prices on the parcels, the reports, the settings,
--    the day: DeliveryEstimateCache::stamp, read in the page's own snapshot) and when it was worked out. A page uses a row only when its own
--    stamp is the same and the row is at most 15 minutes old (the order flow's writes wait for the 5-minute refresh, bin/delivery_estimates.php
--    --refresh); else it works the evaluation out and writes the row whole in ONE statement. A cache, never a figure of its own: emptying it
--    changes no page. Overwritten, never deleted (Grants: SELECT, INSERT, UPDATE). Counts and pence by shop, day and order ref (as the pages
--    show): nothing personal.
--  * delivery_est_revision (DE18, the lead's decision after the Codex review of 7ef6aadd): ONE row, the must-match revision: moved on by every
--    write that makes a bill, a price on a parcel, a DPD match, a report's days, a Parcel2Go import, an estimate setting or a carrier account
--    change effective, in that write's own transaction (CW\Profit\DeliveryEstimateRevision). Only its counter, time and writer change
--    (Grants: SELECT, UPDATE of those columns).
--  * The settings (each with its baseline, as 0084 / 0085): delivery.est_mode (off / preview / on; seeded OFF: installing this release
--    changes no page until the go-live kit's switch step), the time limits, the bill chain's gap, the rate's sample size and lookback, the
--    unread account (Q3, empty until the kit sets it), its age cap, the alert's listed-parcels limit.
--
-- HOW IT IS APPLIED: three CREATE TABLE IF NOT EXISTS (new; the revision's one row seeded ON DUPLICATE KEY); the settings ON DUPLICATE KEY (a row that is there is never changed) and
-- their baselines only when missing. Every statement can run again and changes nothing the second time. Rollback: the release before with
-- this file added byte for byte (RollbackReleaseTest); the tables and the settings stay, unused (the release before never reads them).

CREATE TABLE IF NOT EXISTS delivery_est_snapshot (
  taken_day       DATE              NOT NULL COMMENT 'the UK day the note was taken (one note a night)',
  channel_id      SMALLINT UNSIGNED NOT NULL COMMENT 'the shop',
  day             DATE              NOT NULL COMMENT 'the paid day (Part A) or the service day (Part B) the figures count on',
  carrier         VARCHAR(16)       NOT NULL COMMENT 'dpd or royal_mail',
  real_on_orders  BIGINT            NOT NULL DEFAULT 0 COMMENT 'pence ex VAT: the live bills of the carrier on the day''s paid orders at that moment',
  real_other      BIGINT            NOT NULL DEFAULT 0 COMMENT 'pence ex VAT: the live bills of the carrier on no order dated that day at that moment',
  est_parcels     INT UNSIGNED      NOT NULL DEFAULT 0 COMMENT 'parcels estimated',
  est_pence       BIGINT            NOT NULL DEFAULT 0 COMMENT 'pence ex VAT: their estimate (Part A)',
  part_b_pence    BIGINT            NOT NULL DEFAULT 0 COMMENT 'pence ex VAT: Royal Mail labels priced, units still to be charged (Part B)',
  buckets         JSON              NOT NULL COMMENT 'the counts of the listed buckets (covered, held, replaced, no price, ended ...): {"name": n}',
  taken_at        DATETIME(6)       NOT NULL,
  PRIMARY KEY (taken_day, channel_id, day, carrier),
  KEY ix_delivery_est_snapshot_day (channel_id, day),
  CONSTRAINT ck_delivery_est_snapshot CHECK (carrier IN ('dpd', 'royal_mail') AND JSON_TYPE(buckets) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='the nightly note of the delivery estimate (docs/decisions.md DE9): never a figure on a page; never changed or deleted';

CREATE TABLE IF NOT EXISTS delivery_est_cache (
  id              TINYINT UNSIGNED  NOT NULL COMMENT '1: the evaluation; 2: its 60-day ended list',
  stamp           CHAR(64)          NOT NULL COMMENT 'sha256 of the stamp of the data it was worked out from (DeliveryEstimateCache::stamp)',
  body            MEDIUMBLOB        NOT NULL COMMENT 'the result, compressed; it names its stamp again inside (a row whose two stamps differ is never used)',
  bytes           INT UNSIGNED      NOT NULL COMMENT 'the size of body',
  seconds         DECIMAL(9,3)      NOT NULL COMMENT 'how long the evaluation took',
  made_at         DATETIME(6)       NOT NULL COMMENT 'the moment its snapshot was opened (its data''s time): it serves at most 15 minutes after (DE17, DE18)',
  made_by         ENUM('page','refresh') NOT NULL COMMENT 'a page that found no row it may use, or the refresh',
  generation      CHAR(32)          NOT NULL COMMENT 'the evaluation and its ended list published together carry the same generation (DE18)',
  refreshed_at    DATETIME(6)       NULL COMMENT 'row 1: the refresh''s last run (it wrote or kept the rows): the health alert reads it',
  PRIMARY KEY (id),
  CONSTRAINT ck_delivery_est_cache CHECK (id IN (1, 2) AND REGEXP_LIKE(stamp, '^[0-9a-f]{64}$', 'c') AND REGEXP_LIKE(generation, '^[0-9a-f]{32}$', 'c')
    AND bytes = LENGTH(body))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='the last delivery estimate with the stamp of its bills, reports and settings (docs/decisions.md DE16, DE17): used only while the stamp is the same and for 15 minutes; overwritten, never deleted';

CREATE TABLE IF NOT EXISTS delivery_est_revision (
  id              TINYINT UNSIGNED  NOT NULL COMMENT 'always 1',
  rev             BIGINT UNSIGNED   NOT NULL COMMENT 'moved on by every write that makes a must-match change effective, in that write''s own transaction (DE18)',
  bumped_at       DATETIME(6)       NULL COMMENT 'when it last moved (UTC)',
  why             VARCHAR(48)       NOT NULL DEFAULT '' COMMENT 'the writer that last moved it',
  PRIMARY KEY (id),
  CONSTRAINT ck_delivery_est_revision CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='the delivery estimate''s must-match revision (docs/decisions.md DE18): one row, its counter only ever moved on';

INSERT INTO delivery_est_revision (id, rev, why) VALUES (1, 0, 'seeded') ON DUPLICATE KEY UPDATE id = id;

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('delivery.est_mode','string','"off"',0,'DE2','Delivery not billed yet (estimated): off (every page as before), preview (the pages as before; the estimate page for settings.manage only), on (the line on Real profit, the column on the other profit pages)'),
 ('delivery.est_close_days_dpd','int','7',0,'DE6','DPD: a parcel on no bill line ends its estimate once the account''s bills are this many days past its label day'),
 ('delivery.est_close_days_royal_mail','int','14',0,'DE6','Royal Mail: a parcel never charged ends its estimate once the account''s bills are this many days past its label day; a day''s charges still to come stay open as long'),
 ('delivery.est_max_days','int','45',0,'DE6','Any parcel: its estimate ends this many days after its label day'),
 ('delivery.est_bill_gap_days','int','10',0,'DE6','The bills of an account are a chain while each bill ends at most this many days after the one before; a bigger step is a missing week (its estimates stay, the alert names it)'),
 ('delivery.est_rate_min_parcels','int','10',0,'DE4','A price is worked out only from at least this many parcels (DPD per service on one bill; Royal Mail Special Delivery labels)'),
 ('delivery.est_rate_lookback_days','int','35',0,'DE4','How many days back the newest bill sample of a service is looked for'),
 ('delivery.est_unread','string','""',0,'DE7','A carrier account with no bills in CW whose parcels are estimated anyway: its carrier, its shop, the account whose prices are used and the first day, separated by colons (the go-live kit sets Vape Big''s Royal Mail from 1 Dec, the owner''s Q3); empty: none'),
 ('delivery.est_unread_max_days','int','120',0,'DE7','The unread account''s parcels: the estimate ends this many days after the label day'),
 ('delivery.est_alert_listed','int','25',0,'DE9','The health alert names the parcels "billed, not on its order" and "its bill was replaced or undone" above this many')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key IN ('delivery.est_mode', 'delivery.est_close_days_dpd', 'delivery.est_close_days_royal_mail', 'delivery.est_max_days',
    'delivery.est_bill_gap_days', 'delivery.est_rate_min_parcels', 'delivery.est_rate_lookback_days', 'delivery.est_unread', 'delivery.est_unread_max_days',
    'delivery.est_alert_listed')
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);
