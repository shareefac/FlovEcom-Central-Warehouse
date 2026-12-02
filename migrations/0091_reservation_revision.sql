-- 0091_reservation_revision.sql — CW-1193: a CONDITIONAL release (docs/decisions.md RV1-RV6; the lead's design decision on the Codex R1
-- findings #1, #3, #5 of connector 0.4.20: an extension - a shopper's retry - can reach CW between the connector's last check and its release
-- call, so CW must be able to refuse a release decided on an older state of the hold).
-- Numbered 0091: 0090 is held by CW-1204 on its own branch; whichever goes live second renumbers.
-- Structure only: no row of any table is written or changed.
--
--  * reservation.revision: 1 for a new reservation (every existing one reads 1, the default), moved by one on EVERY change of the hold's
--    row: a fresh attempt, an extension (same lines, new expiry), a commit, a release, an expiry (Reservations: doReserve, commit, releaseHeld).
--    Every reserve and release answer says it; a release that names `expected_revision` changes nothing when it differs (409
--    reservation_changed). BIGINT UNSIGNED: never wraps.
--
-- HOW IT IS APPLIED: the column only while missing (a prepared statement, as 0088 and 0089), INSTANT (a column with a default at the end:
-- no copy, no lock on a large table); a run stopped and run again ends the same.

SET @cw_0091_revision = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE reservation ADD COLUMN revision BIGINT UNSIGNED NOT NULL DEFAULT 1 COMMENT ''moves by one on every change of the hold: attempt, extension, commit, release, expiry (0091, RV1)'', ALGORITHM = INSTANT',
  'DO 0')
  FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservation' AND COLUMN_NAME = 'revision');
PREPARE cw_0091 FROM @cw_0091_revision;
EXECUTE cw_0091;
DEALLOCATE PREPARE cw_0091;
