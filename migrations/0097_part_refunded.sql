-- 0097_part_refunded.sql — the Dashboard's "Sent in part" in two columns (docs/decisions.md OV18; the owner, 8 Dec 2026, after the table counted
-- Vape and Go order 1406347 as sent in part - 11 of its 12 items went, the 12th was never packed and was cancelled and refunded: "then you have
-- to fix that tab. i need those in seperate coloum"). Structure only: no row of any table is written or changed.
--
--  * owner_day_fact.part_refunded: of the day's orders sent in part (part_orders), those whose REST WAS REFUNDED (a live cancelled line that is
--    no swap, and the part parcel the order's only live parcel that sends goods: Profit\OwnerDayFacts::restRefunded()); the page shows it and
--    part_orders - part_refunded ("rest to follow"). Kept by the same writers as every other figure of the row (the order snapshots, the swaps,
--    ProfitDays::rebuild, the nightly --days=3) and checked by the same invariant (OV17). 0 on every existing row until the backfill
--    (bin/rebuild_profit_days.php --owner-facts --apply) works the past days out again.
--
-- HOW IT IS APPLIED: the column only while missing (a prepared statement, as 0088, 0089 and 0091), INSTANT (a column with a default at the end:
-- no copy; owner_day_fact is small, one row per shop and day); a run stopped and run again ends the same. The migrator's short metadata-lock wait
-- applies (Migrator::LOCK_WAIT_SEC).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the column. The release before names its columns in every write of the table (OwnerDayFacts::FIELDS),
-- so it runs as before and never reads or moves part_refunded; a release that reads it again needs the backfill again first.

SET @cw_0097_part = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE owner_day_fact ADD COLUMN part_refunded INT NOT NULL DEFAULT 0 COMMENT ''of part_orders: the rest refunded, nothing left to send (0097, OV18)'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'owner_day_fact' AND COLUMN_NAME = 'part_refunded');
PREPARE cw_0097 FROM @cw_0097_part;
EXECUTE cw_0097;
DEALLOCATE PREPARE cw_0097;
