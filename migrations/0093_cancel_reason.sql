-- 0093_cancel_reason.sql — the swap release, the stock side (tracker CW-1215, CW-1217 in part; docs/decisions.md SW13-SW20): a shop's cancel may
-- say why (`reason`: not_on_shelf | damaged | other). The owner, CW chat 3 Dec 2026 13:46 ("the item should not go to not sellable") and 14:01
-- "Yes, that way" to "never off sale by itself, and CW only puts the item on the count list when nothing is on its way".
--
--  * app_setting `stock.cancel_reason_rule` ("on"; one of on, off), set on the Settings page (under "Stock records") with a reason, with its
--    version 1 (baseline) in config_change. "on": a not-restockable cancel of a paid unit with the reason not_on_shelf is judged from CW's own
--    figures at the unit's warehouse before the cancel: stock on its way (incoming above 0) or none on the shelf (on hand 0 or below) = the unit
--    is only freed (no write-off, no count mark); else the stock.cancel_not_restockable rule as before PLUS one "Count today" mark
--    (count_review source not_on_shelf, one open per warehouse and item). "off": the reason is written on the cancel's movement note only and
--    everything else is as before. The code reads "off" while the row is not there, so a release may run a moment before this file and changes
--    nothing until it has run. The item always stays on sale (no rule or mode of it is ever changed).
--
-- HOW IT IS APPLIED: two rows; no table changes, no row changed, nothing deleted. A second run adds nothing (the same key, the baseline once).
-- It does not need 0092 (the money side): the two files touch nothing of each other.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the setting row (the release before never reads it), and the not_on_shelf marks in count_review
-- (the release before lists none of them: they stay open until this release, or a person in the database, closes them); the units freed as "on
-- their way" are ordinary restockable cancels to the release before (its uncancel allocates them back as one). The quick stop that needs no
-- rollback is this setting set to "off" on the Settings page.

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('stock.cancel_reason_rule','string','"on"',1,'SW13','A cancel the store sends with the reason not_on_shelf: on (freed when stock is on its way or none is on the shelf; else the cancel rule as before plus a Count today mark) or off (the reason is only noted)')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key = 'stock.cancel_reason_rule'
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);
