-- 0099_receiving_price_gap.sql — Goods in: how far a line's price an item may be from its order line's before booking in asks first (CW-1237,
-- docs/decisions.md GIP2, GIP4; the owner, CW chat 8 Dec 2026 ~19:40 UK: "Yes, build it" for "If a line's price is more than 10% away from the
-- order's price, the screen shows a clear warning before booking"; the lead, 8 Dec: every number the owner named is settable in CW, with history).
--
--  * app_setting `receiving.price_gap_pct` (10; a whole number 0-100), set on the Settings page (under "Deliveries") with a reason, with its
--    version 1 (baseline) in config_change. A Goods in line received against an order line whose price an item is MORE than this percent away
--    from the order line's (either way) is said on its line and asked once before booking in (GoodsReceipts::priceGaps). The code reads 10
--    while the row is not there, so a release may run a moment before this file and behaves as the owner said.
--
-- HOW IT IS APPLIED (with the code, in one `install_cron.sh --migrate` run, as every migration): two rows; no table changes, no row changed,
--   nothing deleted. A second run adds nothing (the same key, the baseline once). It needs nothing of 0097 or 0098 (it touches nothing of them).
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the setting row and its history (the release before never reads them). The quick stop that
--   needs no rollback is this setting set to 100 on the Settings page (then only a price more than twice the order's asks).

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('receiving.price_gap_pct','int','10',1,'GIP2','Goods in: a line received against an order line whose price an item is more than this percent away from the order line''s (either way) is said on its line and booking in asks once')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key = 'receiving.price_gap_pct'
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);
