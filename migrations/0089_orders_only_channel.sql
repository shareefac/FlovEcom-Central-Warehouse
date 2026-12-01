-- 0089_orders_only_channel.sql — CW-1145: Hayati Vapes' orders hold and take stock in CW (docs/decisions.md HY1-HY20; design:
-- cw_work/cw1145_hayati/PLAN.md v3 section 4; the owner, 1 Dec 2026: "yes" to the build; his answers Q1-Q3, OWNER_ANSWERS.md).
-- Structure only: NO channel is made here (the go-live kit makes `hayativapes` with bin/create_channel.php --kind=orders_only and reads its id
-- back), no setting, no permission, no row of any existing table is written.
--
--  * channel.kind: `site` (every channel there is: a website that holds at checkout, reads the feed and has its own pages) or `orders_only`
--    (a shop whose paid orders only hold, take off and give back stock: Hayati Vapes, a WooCommerce shop VPG's App imports). The kind is
--    enforced on the SERVER (HY2-HY8): the API routes such a channel may call, the services that refuse it, the pages that leave it out and
--    the invariants (HY12). Every existing channel reads `site` (the default), so nothing a site does changes.
--  * orders_only_exception: the staff exceptions of an orders_only channel (HY5): a CW item code a paid order of the shop names that CW
--    cannot link (no such item; a shop's own item): the units, why, since when. At most one OPEN row per (channel, code, ORDER) - the ref up
--    to its last dot, W<woo id> - so the connector's retry under a new ref refreshes it (A3, the lead 1 Dec 2026); it closes by
--    itself when the code links on a later commit (`linked`) or every unit of its order is cancelled (`cancelled`), or by a mapping lead or
--    a manager with a reason (`person`, audited). A closed row never reopens: a new problem opens a new row. The health check and the page
--    Store listings > Shop items not linked list the open ones with their age (ChannelHealth problem `hayati_item`, Alerts).
--  * oversell_event.kind is a VARCHAR(32) with no list in the schema (0001): the new value `paid_import` (HY9) needs no change here (PLAN 4.1
--    left it to the builder, "ENUM or CHECK, as the column is defined": it is neither).
--
-- HOW IT IS APPLIED: every statement can run again and changes nothing the second time, and a run stopped between any two statements (the
-- migrator runs a file statement by statement) runs again to the same end: the column only while missing (a prepared statement, as 0088),
-- INSTANT (a column with a default at the end of a small table: no copy, no lock); the table CREATE TABLE IF NOT EXISTS.

SET @cw_0089_kind = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE channel ADD COLUMN kind ENUM(''site'',''orders_only'') NOT NULL DEFAULT ''site'' COMMENT ''site: a website (holds at checkout, reads the feed); orders_only: paid orders only hold, take off and give back stock (0089, HY1)'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'channel' AND COLUMN_NAME = 'kind');
PREPARE cw_0089 FROM @cw_0089_kind;
EXECUTE cw_0089;
DEALLOCATE PREPARE cw_0089;

CREATE TABLE IF NOT EXISTS orders_only_exception (
  id             BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  channel_id     SMALLINT UNSIGNED NOT NULL COMMENT 'an orders_only channel (0089, HY5)',
  order_key      VARCHAR(64)       NOT NULL COMMENT 'the ORDER: the commit''s ref up to its last dot (W<woo id>), the ref itself when it has none',
  order_ref      VARCHAR(64)       NOT NULL COMMENT 'the ref of the latest commit that named the code (a retry under a new ref refreshes it)',
  item_code      VARCHAR(64)       NOT NULL COMMENT 'the CW item code the order line named, as CW normalised it (upper case)',
  reason         VARCHAR(32)       NOT NULL COMMENT 'unknown_item (no such CW item) | own_item (a shop''s own item, CW-1153)',
  units          INT UNSIGNED      NOT NULL COMMENT 'the units of that code the latest commit could not record',
  seen           INT UNSIGNED      NOT NULL DEFAULT 1 COMMENT 'how many commits named it while it was open (a retry refreshes the open row)',
  status         ENUM('open','closed') NOT NULL DEFAULT 'open',
  first_seen_at  DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  last_seen_at   DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  closed_at      DATETIME(6)       NULL,
  closed_how     ENUM('linked','cancelled','person') NULL COMMENT 'linked: the code linked on a later commit; cancelled: every unit of its order cancelled; person: closed by hand',
  closed_by      INT UNSIGNED      NULL COMMENT 'person: who closed it (a mapping lead or a manager)',
  closed_note    VARCHAR(191)      NULL COMMENT 'linked by <ref> | order cancelled (<ref>) | the person''s reason (10 characters or more)',
  open_order_key VARCHAR(64)       GENERATED ALWAYS AS (IF(status = 'open', order_key, NULL)) STORED
                 COMMENT 'one OPEN exception per (channel, code, ORDER): a retry under any ref refreshes it; a closed one never reopens, a new problem opens a new row',
  PRIMARY KEY (id),
  UNIQUE KEY uq_orders_only_exception_open (channel_id, item_code, open_order_key),
  KEY ix_orders_only_exception_open (status, channel_id, first_seen_at),
  KEY ix_orders_only_exception_order (channel_id, order_key),
  KEY ix_orders_only_exception_by (closed_by),
  CONSTRAINT fk_orders_only_exception_channel FOREIGN KEY (channel_id) REFERENCES channel (id),
  CONSTRAINT fk_orders_only_exception_by FOREIGN KEY (closed_by) REFERENCES staff_user (id),
  CONSTRAINT ck_orders_only_exception_units CHECK (units > 0 AND seen > 0),
  CONSTRAINT ck_orders_only_exception_closed CHECK ((status = 'open') = (closed_at IS NULL) AND (status = 'open') = (closed_how IS NULL)
    AND (closed_how <=> 'person') = (closed_by IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
  COMMENT='CW-1145 (HY5): item codes a paid order of an orders_only shop named that CW could not link: a person looks (app: SELECT, INSERT, UPDATE)';
