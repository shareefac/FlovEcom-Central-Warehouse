-- 0090_discount_split.sql — CW-1204: each shop order's points spent and coupon codes (the owner, 1 Dec 2026, on order 1360050's page:
-- "doesnt this page shows how much was in terms of points and coupons used and which coupon was used. a break?"; then "i just need points
-- and coupon codes. those breakdown"; docs/decisions.md PC1-PC8). Connector 0.4.21 sends them in the order snapshot's optional `discounts`
-- list (the shop's orders_additional_charges rows of type Coupon / points). Two new tables, nothing else read or changed. Kept ONLY by
-- Profit\OrderSnapshots::apply (Profit\SaleDiscounts::write), under the order's guards, in the snapshot's own transaction: replaced whole with
-- each newer snapshot of the order that carries a list; a snapshot without one (an older connector) keeps what was sent (its day and mark follow
-- the order). An order whose shop never sent a list has no row (the order page: "not sent by this shop yet").
--
-- F1 (the final review, Codex #2 #3 #4): two columns on order_snapshot_queue (the money job's queue): `history` (1: a shop's discounts back-fill
-- snapshot, PUT ...?history=1: worked out after the live ones; with the money CW worked out last it changes its list alone) and
-- `discounts_from` (the version a kept list came with, when a newer snapshot without a list replaced the waiting one: that list is never lost).
-- ALGORITHM = INSTANT (no table copy, a metadata change); defaults = every waiting row as before; an older release ignores both.
--
-- HOW IT IS APPLIED: CREATE TABLE IF NOT EXISTS, and each ADD COLUMN only while its column is missing (the 0089 way): every statement can run
-- again and changes nothing the second time; a run stopped between them runs again to the same end. Both tables start empty; the connector's
-- back-fill fills them (0.4.21's bin/snapshot_sweep.php --discounts). The undo drops sale_discount_entry first, then sale_discount (the foreign
-- keys), revokes the app login's rights on them, then the two queue columns (the kit's way back keeps all of it: the release before + 0090).

CREATE TABLE IF NOT EXISTS sale_discount (
  channel_id          SMALLINT UNSIGNED NOT NULL,
  order_ref           VARCHAR(64) NOT NULL,
  day                 DATE NULL COMMENT 'the UK day the order counts on in the Dashboard''s discounts card: its paid day when paid and not a re-send (as owner_day_fact); NULL: it counts on none',
  points              BIGINT NOT NULL DEFAULT 0 COMMENT 'points spent (its points entries added up)',
  points_inc          BIGINT NOT NULL DEFAULT 0 COMMENT 'their value taken off, pence inc VAT',
  points_n            SMALLINT NOT NULL DEFAULT 0 COMMENT 'its points entries',
  coupons_inc         BIGINT NOT NULL DEFAULT 0 COMMENT 'taken off by its coupons, pence inc VAT',
  coupons_n           SMALLINT NOT NULL DEFAULT 0 COMMENT 'its coupon entries',
  refunded_inc        BIGINT NOT NULL DEFAULT 0 COMMENT 'of points_inc + coupons_inc: the entries the shop marks given back on a refund',
  order_discount_inc  BIGINT NOT NULL DEFAULT 0 COMMENT 'the order''s discount on its lines when stored (sale_order.discount_inc)',
  differs             TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: points + coupons differ from the order''s discount by more than SaleDiscounts::DIFF_PENCE (kept as sent, marked)',
  snapshot_version    BIGINT UNSIGNED NOT NULL COMMENT 'the snapshot this list came with',
  updated_at          DATETIME(6) NOT NULL,
  PRIMARY KEY (channel_id, order_ref),
  KEY ix_sale_discount_day (channel_id, day) COMMENT 'the invariant: the last days of each shop',
  KEY ix_sale_discount_differs (channel_id, differs, day) COMMENT 'the Dashboard: the marked orders of the days, from this index alone',
  CONSTRAINT fk_sale_discount_order FOREIGN KEY (channel_id, order_ref) REFERENCES sale_order (channel_id, order_ref),
  CONSTRAINT ck_sale_discount_figures CHECK (points >= 0 AND points_inc >= 0 AND coupons_inc >= 0 AND refunded_inc >= 0 AND points_n >= 0 AND coupons_n >= 0
    AND differs IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='per shop order: its points spent and coupons added up, as its newest snapshot''s discounts list says (0090, CW-1204)';

CREATE TABLE IF NOT EXISTS sale_discount_entry (
  channel_id   SMALLINT UNSIGNED NOT NULL,
  order_ref    VARCHAR(64) NOT NULL,
  pos          SMALLINT UNSIGNED NOT NULL COMMENT 'its place in the list as sent (0, 1, ...)',
  kind         ENUM('coupon','points') NOT NULL,
  code         VARCHAR(64) NULL COMMENT 'a coupon''s code (A-Z 0-9 - _ only); NULL: a points entry, or a code the shop had in another shape (never kept)',
  points       INT UNSIGNED NULL COMMENT 'a points entry''s points; NULL for a coupon',
  amount_inc   BIGINT NOT NULL COMMENT 'taken off the order, pence inc VAT',
  refunded     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: the shop marks it given back on a refund',
  day          DATE NULL COMMENT 'its order''s day (sale_discount.day): the Dashboard''s coupon codes read by shop and day',
  PRIMARY KEY (channel_id, order_ref, pos),
  -- the Dashboard's points and coupons per day and its coupon codes are answered from this index alone (with the primary key's order_ref it
  -- holds; the coupon codes read only the coupons' part of it; measured on a November-size month: tests/perf/discount_split_bench.php)
  KEY ix_sale_discount_entry_day (channel_id, kind, day, code, amount_inc),
  CONSTRAINT fk_sale_discount_entry_order FOREIGN KEY (channel_id, order_ref) REFERENCES sale_discount (channel_id, order_ref),
  CONSTRAINT ck_sale_discount_entry_shape CHECK (amount_inc >= 0 AND refunded IN (0, 1)
    AND ((kind = 'coupon' AND points IS NULL) OR (kind = 'points' AND points IS NOT NULL AND code IS NULL)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='per shop order: each points / coupon entry of its newest snapshot''s discounts list (0090, CW-1204)';

SET @cw_0090_history = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE order_snapshot_queue ADD COLUMN history TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1: a shop back-fill snapshot (PUT with history=1): worked out after the live ones; the same money: its list alone (0090, CW-1204 F1)'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_snapshot_queue' AND COLUMN_NAME = 'history');
PREPARE cw_0090 FROM @cw_0090_history;
EXECUTE cw_0090;
DEALLOCATE PREPARE cw_0090;

SET @cw_0090_from = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE order_snapshot_queue ADD COLUMN discounts_from BIGINT UNSIGNED NULL COMMENT ''the version the waiting list came with when a newer snapshot without a list replaced it (kept); NULL: its own (0090, CW-1204 F1)'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'order_snapshot_queue' AND COLUMN_NAME = 'discounts_from');
PREPARE cw_0090 FROM @cw_0090_from;
EXECUTE cw_0090;
DEALLOCATE PREPARE cw_0090;
