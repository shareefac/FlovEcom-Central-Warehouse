-- 0100_carrier_label_placed.sql — CW-1247 (docs/decisions.md MC39; the owner, CW chat 11 Dec 2026: "fix them", then "Build the update"): a
-- Royal Mail label PLACED BY HAND on one order of a money channel (Hayati Vapes, Elux Salt). Hand-made Click & Drop labels (channel `manual`)
-- carry a bare order number ("2975", "446"), which no party rule and no reference form of CW reads (the account's rule 1 names nobody for a
-- manual label; MC11), so their postage is held `shop_unknown`. The owner decided per label where each belongs; a one-off server tool
-- (system caller only, no screen, no staff permission) writes one row here per label, and RoyalMailBills plans the label onto that order
-- through its own guarded write: LabelDestinations::resolve() puts a label with a live row here on its order (no parcel, as MC10), after a
-- pin and before the parcels and the party rules; a row whose order is no longer in CW, or whose shop is no money channel, is not followed
-- (the label goes by the rules again: held).
--
--  * carrier_label_placed: one row per placement; at most ONE live row per label (live_label, a stored generated column, unique); a placement
--    is ended (ended_at, ended_actor: the tool's undo), never deleted or rewritten (Grants: SELECT, INSERT, and UPDATE of the two end columns
--    only). It names the label (a foreign key: labels are never removed) and the shop (a foreign key to channel), and the order by its CW ref
--    (no foreign key to sale_order: a placement whose order is gone falls back to the rules instead of blocking anything that removes an order).
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): one CREATE TABLE IF NOT EXISTS; no other
--   table, column, key or row changes. A second run does nothing.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the table and its rows (the release before never reads them: its plan holds the labels
--   `shop_unknown` again at the next replan; run the tool's --undo FIRST so the profit days move back through the guarded write, then roll back).

CREATE TABLE IF NOT EXISTS carrier_label_placed (
  id             BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  label_id       BIGINT UNSIGNED   NOT NULL COMMENT 'the Royal Mail label placed',
  channel_id     SMALLINT UNSIGNED NOT NULL COMMENT 'the money channel of the order',
  order_ref      VARCHAR(64)       NOT NULL COMMENT 'the order it is placed on (sale_order.order_ref of that shop)',
  ticket         VARCHAR(16)       NOT NULL COMMENT 'the decision it carries out (CW-1247)',
  placed_actor   VARCHAR(64)       NOT NULL,
  placed_at      DATETIME(6)       NOT NULL,
  ended_actor    VARCHAR(64)       NULL,
  ended_at       DATETIME(6)       NULL COMMENT 'set by the undo: the label goes by the rules again (the row is kept)',
  live_label     BIGINT UNSIGNED   AS (IF(ended_at IS NULL, label_id, NULL)) STORED COMMENT 'at most one live placement a label',
  PRIMARY KEY (id),
  UNIQUE KEY uq_carrier_label_placed_live (live_label),
  KEY ix_carrier_label_placed_label (label_id),
  KEY ix_carrier_label_placed_order (channel_id, order_ref),
  CONSTRAINT fk_carrier_label_placed_label FOREIGN KEY (label_id) REFERENCES carrier_label (id),
  CONSTRAINT fk_carrier_label_placed_channel FOREIGN KEY (channel_id) REFERENCES channel (id),
  CONSTRAINT ck_carrier_label_placed CHECK (REGEXP_LIKE(ticket, '^CW-[0-9]{1,6}$', 'c') AND order_ref <> ''
    AND ((ended_at IS NULL AND ended_actor IS NULL) OR (ended_at IS NOT NULL AND ended_actor IS NOT NULL AND ended_at >= placed_at)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='a Royal Mail label placed by hand on one order of a money channel (docs/decisions.md MC39): followed by LabelDestinations after a pin';
