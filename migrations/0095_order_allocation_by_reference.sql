-- 0095_order_allocation_by_reference.sql — CW-1230 (docs/decisions.md MC10; DESIGN D4): a Royal Mail label of a MONEY channel (Hayati Vapes,
-- Elux Salt) that is on no CW parcel may go on the ORDER its reference names (Hayati `#<order number>`, Elux `8` + 7 digits): the November
-- history of those shops comes with no parcels (D3), so only the reference ties a label to its order. Until now an allocation on an order had to
-- name one of the order's parcels (0078's check ck_carrier_allocation_dest; its foreign key to sale_parcel). This file lets an order allocation
-- name NO parcel: everything else of the check is as it was (the shop and the order named; no party; no held reason). Only
-- Profit\LabelDestinations' reference rule writes one (a money channel's party only); every allocation of the three shops still names its parcel.
--
-- HOW IT IS APPLIED: one ALTER, only while the new check is not there: the old check dropped and the new one added in the SAME statement (atomic:
-- a run that stops leaves the table as it was, a run again does it). MySQL checks every existing row against a new CHECK, so the table is
-- COPIED (not INSTANT): measure its time at the live table's size before the go-live (the writers are paused while migrations run).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the wider check (the release before never writes an allocation without a parcel; it reads the
-- rows of a reference as an order's lines of no parcel). Undo the money channels' Royal Mail link first (the kit's way back): the nightly replan
-- then moves their labels back to the party line.

SET @cw_0095_alloc = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'carrier_allocation'
  AND CONSTRAINT_NAME = 'ck_carrier_allocation_dest_ref') = 0,
  'ALTER TABLE carrier_allocation DROP CHECK ck_carrier_allocation_dest, ADD CONSTRAINT ck_carrier_allocation_dest_ref CHECK ((dest = ''order'' AND channel_id IS NOT NULL AND order_ref IS NOT NULL AND party_id IS NULL AND held_reason IS NULL) OR (dest IN (''shop'', ''before_start'') AND channel_id IS NOT NULL AND order_ref IS NULL AND parcel_ref IS NULL AND party_id IS NULL AND held_reason IS NULL) OR (dest = ''party'' AND channel_id IS NULL AND order_ref IS NULL AND parcel_ref IS NULL AND party_id IS NOT NULL AND held_reason IS NULL) OR (dest = ''held'' AND channel_id IS NULL AND order_ref IS NULL AND parcel_ref IS NULL AND party_id IS NULL AND REGEXP_LIKE(held_reason, ''^[a-z_]{2,16}$'', ''c'')))',
  'DO 0');
PREPARE cw_0095_alloc FROM @cw_0095_alloc;
EXECUTE cw_0095_alloc;
DEALLOCATE PREPARE cw_0095_alloc;
