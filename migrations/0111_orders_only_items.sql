-- 0111_orders_only_items.sql — CW-1313: which CW items a shop's own link asks the stock of (the owner, CW chat 24 Dec 2026: "Yes, fix it";
-- docs/decisions.md OI1-OI6).
--
--  * orders_only_item: one row per orders_only shop (Elux Salt, Hayati Vapes) and CW item it asked for (POST /v1/items/stock), with the first and
--    the last time it was asked. The shop's link asks for every item on its site each minute, so this is what the shop sells by its CW number. The
--    last time is written at most once an hour per row (CW\OrdersOnlyItems::NOTE_EVERY_MIN).
--  * It is a note for the staff pages and nothing else: no stock, order, listing, price or money reads it. Filled by the calls themselves within a
--    minute of the switch; empty until then (the pages show a shop with no row here as before).
--  * No foreign key, on purpose: a child row's insert takes a share lock on its parent rows, so a stock question of a shop could wait for an item a count
--    holds. An item is never deleted, only joined into another (the ask names the kept one), and a shop is never deleted.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run): one CREATE TABLE IF NOT EXISTS; a run again changes nothing; no other table
--   is touched or locked.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the table, not read and not written by the code before. The code before refuses a schema with a migration it
--   has no file for: the way back is a rollback build (the release before + this file byte for byte + orders_only_item named in its
--   Schema\Grants::NO_DELETE), never the release before itself.

CREATE TABLE IF NOT EXISTS orders_only_item (
  channel_id     SMALLINT UNSIGNED NOT NULL COMMENT 'the orders_only shop (channel.kind)',
  sku_id         INT UNSIGNED NOT NULL COMMENT 'the CW item its link asked for (the kept one, when the code asked was joined into it)',
  first_asked_at DATETIME(6)  NOT NULL COMMENT 'UTC',
  last_asked_at  DATETIME(6)  NOT NULL COMMENT 'UTC; written again at most once an hour',
  PRIMARY KEY (channel_id, sku_id),
  KEY ix_orders_only_item_sku (sku_id, channel_id, last_asked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='CW-1313: the items an orders_only shop sells, as its own link asks for them';
