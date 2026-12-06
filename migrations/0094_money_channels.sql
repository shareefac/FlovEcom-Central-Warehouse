-- 0094_money_channels.sql — CW-1230 (docs/decisions.md MC1-MC20; design cw_work/cw1230_woo_profit/DESIGN.md D1, D5): the two WooCommerce shops
-- whose orders only hold and take stock in CW (channel kind orders_only: Hayati Vapes `hayativapes`, Elux Salt `eluxsalt`) get their money into
-- CW's profit like the three PHP shops, each behind its own switch. Nothing is switched on here.
--
--  * app_setting `profit.money_from_hayativapes`, `profit.money_from_eluxsalt` (a UK day; "" = OFF): an orders_only channel whose day is set is a
--    "money channel" (CW\ChannelKind::moneyFrom): its order snapshots are taken (PUT /v1/orders/{ref}/snapshot, the day files) from that day on,
--    in place of the first reservation's boundary of the three shops. The channel kind stays orders_only: the stock routes do not change.
--  * app_setting `profit.real_from_hayativapes`, `profit.real_from_eluxsalt` (a UK day; "" = not started): the shop's first Real profit day, as
--    the three shops' (0079, EX39); the expense shops stay the three (ExpenseViews::SHOP_CODES, EX44).
--  * app_setting `profit.card_rate_eluxsalt` (a percent; "" = no estimate): Elux Salt's Viva.com card fee estimated at this percent of what the
--    card was charged (D5; the owner gives the rate at go-live).
--  * sale_order.pay_fee / pay_fee_est / pay_fee_rate_e4 / pay_fee_unknown: a money channel's payment fee of the order (the shop's own figure, or
--    the estimate and the rate it was worked out at; unknown = 1 when neither is there: "fee not known", never a 0 fee), counted in the day's
--    card fee figures (profit_day.gp_fee, gp_fee_est) on the order's paid day. 0 / 0 / NULL / 0 on every other order: the three shops' rows and
--    figures never move (each new column has its default; INSTANT: the table is not copied).
--
-- Every setting row has its version 1 (baseline) in config_change. The code reads "" while a row is not there, so a release may run a moment
-- before this file and changes nothing until it has run.
--
-- HOW IT IS APPLIED: one ALTER (only while its columns are not there; INSTANT), five setting rows and their baselines. Nothing deleted, no row
-- changed. A second run adds nothing.
-- WHAT A ROLLBACK OF THE RELEASE LEAVES BEHIND: the three columns (the release before never reads them; every row of the three shops holds 0 /
-- 0 / NULL) and the five rows (never read by it). Undo any money channel's rows first (the kit's way back): the release before would refuse its
-- snapshots and list its sale_order rows as invariant OO1.

SET @cw_0094_sale_order = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'sale_order'
  AND column_name = 'pay_fee') = 0,
  'ALTER TABLE sale_order ADD COLUMN pay_fee BIGINT NOT NULL DEFAULT 0 COMMENT ''pence: a money channel''''s payment fee of the order (CW-1230, MC12): counted in the day''''s gp_fee'', ADD COLUMN pay_fee_est BIGINT NOT NULL DEFAULT 0 COMMENT ''pence: of pay_fee, the part estimated (a rate setting)'', ADD COLUMN pay_fee_rate_e4 INT NULL COMMENT ''the rate in millionths an estimate was worked out at (NULL: none, or the shop''''s own figure)'', ADD COLUMN pay_fee_unknown TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1: a money channel''''s paid order whose fee is not known (no figure from the shop, no rate): never a 0 fee'', ALGORITHM = INSTANT',
  'DO 0');
PREPARE cw_0094_sale_order FROM @cw_0094_sale_order;
EXECUTE cw_0094_sale_order;
DEALLOCATE PREPARE cw_0094_sale_order;

INSERT INTO app_setting (setting_key, value_type, value_json, provisional, decision, description) VALUES
 ('profit.money_from_hayativapes','date','""',0,'MC1','The first day Hayati Vapes'' orders count in the profit (their order snapshots are taken from this UK day); not set: off'),
 ('profit.money_from_eluxsalt','date','""',0,'MC1','The first day Elux Salt''s orders count in the profit (their order snapshots are taken from this UK day); not set: off'),
 ('profit.real_from_hayativapes','date','""',0,'MC16','The first day Hayati Vapes'' real profit counts (Profit > Real profit, Profit by shop); not set: not started'),
 ('profit.real_from_eluxsalt','date','""',0,'MC16','The first day Elux Salt''s real profit counts (Profit > Real profit, Profit by shop); not set: not started'),
 ('profit.card_rate_eluxsalt','decimal','""',0,'MC13','The percent of what the card was charged Elux Salt''s card fee (Viva.com) is estimated at; not set: no estimate (fee not known)')
 ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO config_change (subject_type, subject_key, version, action, state, actor)
  SELECT 'setting', s.setting_key, 1, 'baseline', JSON_OBJECT('value', CAST(s.value_json AS CHAR), 'provisional', s.provisional), 'system:migrate'
  FROM app_setting s WHERE s.setting_key IN ('profit.money_from_hayativapes', 'profit.money_from_eluxsalt', 'profit.real_from_hayativapes', 'profit.real_from_eluxsalt',
    'profit.card_rate_eluxsalt')
    AND NOT EXISTS (SELECT 1 FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key);
