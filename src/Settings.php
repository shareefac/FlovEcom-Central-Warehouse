<?php

declare(strict_types=1);

namespace CW;

use CW\Company\CompanyDetails;

/**
 * CW's typed settings (app_setting, 0009; docs/decisions.md I38-I41): the supplier approval rules (decision 11), the cost
 * write-back switch (decision 12) and, from the later I-2 tasks, the PO and reorder defaults; since 0019 the approval switches
 * (approvals.*: Admin\ApprovalRules), the spot-check size and the staff set-up window. Since 0019 (the set-it-yourself pack, Y4)
 * the Settings page changes them (change(): an admin or a reviewer, settings.manage, with a reason; every change is a version in
 * config_change and an audit row); bin/settings.php --admin keeps working through the same code (set()). Rows are read once per
 * instance (a request or a job sees one consistent set).
 *
 * The company details of the PO letterhead (decision 9) were company.* settings until 0013; they are now versions in
 * company_profile, added and confirmed by staff on the Company details screen (CW\Company\CompanyDetails, I90-I99).
 * company() reads them from there, and set() refuses a company.* key with a pointer to the screen.
 *
 * value_json holds a JSON string, number or boolean; "" means "not set" (an empty placeholder: get() returns '' for the
 * text types and null for int, decimal and date). A decimal is kept as a JSON string (its digits exactly as given; a
 * seeded JSON number is read through its text), and get() returns it as a decimal string: never a float.
 */
final class Settings
{
    public const TYPES = ['string', 'text', 'int', 'decimal', 'bool', 'date'];
    /** Where the company details are changed since 0013 (I91). */
    public const COMPANY_SCREEN = '/ui/reference/company';
    public const STRING_MAX = 255;
    public const TEXT_MAX = 4000;

    /**
     * Key-specific checks on top of the type (parse()): `min`/`max` (an int or a decimal string), `vat_code` (the code
     * must exist in vat_code and be active), `email` (a valid address or empty), `in` (one of the listed values, exactly),
     * `pattern` (a regular expression the text must match; `pattern_says` words it for the refusal), `list_in` (a list of the listed
     * values separated by commas, each once, in any order, or empty; `words` names the Ui\Words group the screens show them in),
     * `reason_use` (the code of a reason in use that is offered on that use, reason_code.applies_to, and is not one CW sets itself, or
     * empty; the screens show it as a choice of those reasons, by name: reasonChoices()), `sales_from` (a date setting: a day from the first
     * day CW holds the sales of the shop of that code, profit_day, to 2099-12-31; EX63), `required` (never empty: "not set" is refused; NR1).
     * Every key ending in `_days` is a day count from 0 to 120 unless listed here.
     */
    public const RULES = [
        'suppliers.approval_due_days' => ['min' => 1, 'max' => 120],
        'po.default_vat_code' => ['vat_code' => true],
        'po.over_delivery_tolerance_pct' => ['min' => 0, 'max' => 200],
        'po.board_recent_days' => ['min' => 1, 'max' => 365], // 0053 (PV18): the board's "Received or closed" group
        'po.draft_look' => ['in' => ['paper', 'form']], // 0071 (LP2): a draft and a new order on the paper, or on the old form (the way back)
        // 0074 (profit step 1, PR4): the VAT in the shops' prices, a percent with at most two decimals that matter; kept without trailing zeros
        // ("5.0000" is saved as "5"), so the profit code reads exactly what was saved (the final review of 6d59eda, c-M5, PR109).
        'profit.vat_rate_pct' => ['min' => '0', 'max' => '100', 'percent' => true],
        // 0078 (DL86 7, the owner's 1%): a Royal Mail day or Special Delivery manifest billed more units than its labels by more than this percent
        // of them is red on "needs a look" and in the health alert (RoyalMailLook)
        'delivery.rm_billed_more_pct' => ['min' => '0', 'max' => '100', 'percent' => true],
        // 0078 (DL90 K2): the go-live kit's undo holds every Royal Mail write while this names its run (empty: not held)
        'delivery.rm_writes_held' => ['pattern' => '/^([a-z0-9][a-z0-9_.:-]{7,63})?$/D',
            'pattern_says' => 'empty (Royal Mail bills may be written), or the run id of the go-live kit\'s undo that holds them'],
        // 0085 (CW-1160, docs/decisions.md PGL2): each Parcel2Go account's first day (empty: switched off; the go-live kit's switch step sets it with
        // the account's state), and how many hours a paid label may wait for its price before the health alert says so
        'delivery.p2g_from_vapeandgo' => ['pattern' => '/^(20[0-9]{2}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01]))?$/D', 'pattern_says' => 'a day like 2026-11-01 (empty: switched off)'],
        'delivery.p2g_from_vapebig' => ['pattern' => '/^(20[0-9]{2}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01]))?$/D', 'pattern_says' => 'a day like 2026-11-01 (empty: switched off)'],
        'delivery.p2g_tracking_wait_days' => ['min' => 0, 'max' => 30],
        'delivery.p2g_price_wait_hours' => ['min' => 1, 'max' => 168],
        // 0087 (CW-1197, docs/decisions.md DE2, DE4, DE6, DE7, DE11): the delivery estimate. Its mode is three words (a string: "0", "1" and "true" are
        // refused, never read as a switch); the time limits, the bill chain's gap, the rate's sample and lookback, the unread account (Q3), the alert
        'delivery.est_mode' => ['in' => ['off', 'preview', 'on'], 'required' => true],
        'delivery.est_close_days_dpd' => ['min' => 1, 'max' => 30, 'required' => true],
        'delivery.est_close_days_royal_mail' => ['min' => 1, 'max' => 30, 'required' => true],
        'delivery.est_max_days' => ['min' => 7, 'max' => 120, 'required' => true],
        'delivery.est_bill_gap_days' => ['min' => 7, 'max' => 21, 'required' => true],
        'delivery.est_rate_min_parcels' => ['min' => 1, 'max' => 1000, 'required' => true],
        'delivery.est_rate_lookback_days' => ['min' => 7, 'max' => 90, 'required' => true],
        'delivery.est_unread' => ['pattern' => '/^((royal_mail|dpd):[a-z][a-z0-9_]{0,31}:[A-Za-z0-9-]{1,32}:20[0-9]{2}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01]))?$/D',
            'pattern_says' => 'empty, or four parts separated by colons: the carrier, the shop\'s code, the account number whose prices are used, the first day'],
        'delivery.est_unread_max_days' => ['min' => 1, 'max' => 120, 'required' => true],
        'delivery.est_alert_listed' => ['min' => 0, 'max' => 100000, 'required' => true],
        // Each shop's first real profit day (0079, EX39) is never before the first day CW holds that shop's sales: the floor is read from the
        // data (the shop's first day in profit_day), so it is always the real one (the Fable re-check of 8dbee81, F-A; docs/decisions.md EX63).
        'profit.real_from_vapeandgo' => ['sales_from' => 'vapeandgo'],
        'profit.real_from_electrofag' => ['sales_from' => 'electrofag'],
        'profit.real_from_vapebig' => ['sales_from' => 'vapebig'],
        // CW-1230 (0094, docs/decisions.md MC1, MC13, MC16): the two WooCommerce shops whose orders only hold and take stock: each one's money
        // switch (the first UK day its order snapshots are taken; empty: off), its first real profit day (as the three shops': never before the
        // first day CW holds its sales), and Elux Salt's card fee rate (a percent with history, as a card account's: empty, no estimate)
        'profit.money_from_hayativapes' => ['money_from' => 'hayativapes'],
        'profit.money_from_eluxsalt' => ['money_from' => 'eluxsalt'],
        'profit.real_from_hayativapes' => ['sales_from' => 'hayativapes'],
        'profit.real_from_eluxsalt' => ['sales_from' => 'eluxsalt'],
        'profit.card_rate_eluxsalt' => ['min' => '0', 'max' => '10', 'fee_rate' => true],
        // 0080 (docs/decisions.md PPF13): how many days back the nightly PayPal read goes (PayPal's window is 31 days at most), and the "not on an
        // order" alarm in pounds a day (the first fee days are plain dates: empty = not switched on)
        'profit.paypal_reread_days' => ['min' => 1, 'max' => 31],
        'profit.paypal_not_on_order_alarm' => ['min' => '0', 'max' => '100000', 'pence' => true],
        // 0080 (PPF21): the shops the PayPal account takes payments for (the main shop first), and how each shop's order number looks in a PayPal
        // invoice (a pattern with ONE (part): the number; PaypalFees checks it compiles, else the run is refused and the alert says so)
        'profit.paypal_shops_vapeandgo' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}(,[a-z][a-z0-9_]{0,31})*$/D',
            'pattern_says' => 'shop codes separated by commas, the main shop first, like vapeandgo,electrofag,hayati'],
        'profit.paypal_main_vapeandgo' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}$/D', 'pattern_says' => 'one shop code, the main shop of the account, like vapeandgo'],
        'profit.paypal_merchant_vapeandgo' => ['pattern' => '/^([A-Z0-9]{8,20})?$/D', 'pattern_says' => 'PayPal\'s account number of the merchant (8 to 20 capital letters and digits)'],
        'profit.paypal_form_vapeandgo' => ['pattern' => '/^\^[^()]*\([^()]+\)[^()]*\$$/D', 'pattern_says' => 'a pattern from ^ to $ with one (part): the order number'],
        'profit.paypal_form_electrofag' => ['pattern' => '/^\^[^()]*\([^()]+\)[^()]*\$$/D', 'pattern_says' => 'a pattern from ^ to $ with one (part): the order number'],
        'profit.paypal_form_hayati' => ['pattern' => '/^\^[^()]*\([^()]+\)[^()]*\$$/D', 'pattern_says' => 'a pattern from ^ to $ with one (part): the order number'],
        // 0084 (CW-1174, docs/decisions.md GPF2, GPF3): Global Payments' card fees. Each account's first day is the 1st of a month (an invoice is
        // never spread over part of its month; empty: not switched on); its shops (the main shop first); its estimate rate, a percent with at
        // most four decimals from 0 to 10 (kept without trailing zeros); its merchant number (an invoice entered for it must print it); the
        // expense supplier names that are Global Payments (the double-count guard, GPF9); the takings gap that asks for a tick (GPF6).
        'profit.gp_from_vpg_online' => ['pattern' => '/^(20[0-9]{2}-(0[1-9]|1[0-2])-01)?$/D', 'pattern_says' => 'the 1st of a month, like 2026-11-01 (empty: not switched on)'],
        'profit.gp_from_ef_online' => ['pattern' => '/^(20[0-9]{2}-(0[1-9]|1[0-2])-01)?$/D', 'pattern_says' => 'the 1st of a month, like 2026-12-01 (empty: not switched on)'],
        'profit.gp_shops_vpg_online' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}(,[a-z][a-z0-9_]{0,31})*$/D',
            'pattern_says' => 'shop codes separated by commas, the main shop first, like vapeandgo,vapebig'],
        'profit.gp_shops_ef_online' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}(,[a-z][a-z0-9_]{0,31})*$/D',
            'pattern_says' => 'shop codes separated by commas, the main shop first, like electrofag'],
        'profit.gp_rate_vpg_online' => ['min' => '0', 'max' => '10', 'fee_rate' => true],
        'profit.gp_rate_ef_online' => ['min' => '0', 'max' => '10', 'fee_rate' => true],
        'profit.gp_merchant_vpg_online' => ['pattern' => '/^([0-9]{6,16})?$/D', 'pattern_says' => 'the merchant number as the invoice prints it (6 to 16 digits)'],
        'profit.gp_merchant_ef_online' => ['pattern' => '/^([0-9]{6,16})?$/D', 'pattern_says' => 'the merchant number as the invoice prints it (6 to 16 digits)'],
        'profit.gp_expense_suppliers' => ['pattern' => '/^[^,\x00-\x1F]{2,100}(,[^,\x00-\x1F]{2,100})*$/D',
            'pattern_says' => 'expense supplier names separated by commas, like Global Payments,GlobalPay'],
        'profit.gp_takings_gap_pct' => ['min' => '0', 'max' => '100', 'percent' => true],
        // CW-1211 final review C8: every reorder number setting ReorderSettings reads (params(), engine(), buyFor()) is `required`: a blank one
        // made every list, build, refresh or Suggestions stop with 500 bad_setting. The days kept on DAYS_RULE are named here for that.
        'reorder.short_weight' => ['min' => '0', 'max' => '1', 'required' => true],
        'reorder.promo_price_drop' => ['min' => '0', 'max' => '1', 'required' => true],
        'reorder.promo_units_uplift' => ['min' => '1', 'max' => '100', 'required' => true],
        'reorder.promo_min_units' => ['min' => 0, 'max' => 1_000_000, 'required' => true],
        'reorder.spike_cap_multiple' => ['min' => 1, 'max' => 100, 'required' => true],
        'reorder.spike_cap_floor' => ['min' => 0, 'max' => 1_000_000, 'required' => true],
        'reorder.default_lead_days' => self::DAYS_RULE + ['required' => true],
        'reorder.default_review_days' => self::DAYS_RULE + ['required' => true],
        'reorder.default_safety_days' => self::DAYS_RULE + ['required' => true],
        'reorder.stale_history_days' => self::DAYS_RULE + ['required' => true],
        // The windows and their fewest valid days (review nit, I82): bounded as ReorderSettings::params() reads them, so a
        // value the tool accepts never makes every reorder list and build fail with 500 bad_setting.
        'reorder.short_window_days' => ['min' => 1, 'max' => 120, 'at_least' => ['reorder.min_valid_days_short'], 'at_most' => ['reorder.long_window_days'],
            'required' => true],
        'reorder.long_window_days' => ['min' => 1, 'max' => 120, 'at_least' => ['reorder.short_window_days', 'reorder.min_valid_days_long'], 'required' => true],
        'reorder.min_valid_days_short' => ['min' => 1, 'max' => 120, 'at_most' => ['reorder.short_window_days'], 'required' => true],
        'reorder.min_valid_days_long' => ['min' => 1, 'max' => 120, 'at_most' => ['reorder.long_window_days'], 'required' => true],
        // Receiving (IM6, 0017; I125-I147): the duty rate behind the expected duty shown, how far back a paper sheet may be dated,
        // the mode an Out-Of-Stock item gets when its previous mode is not known (never Out-Of-Stock: the delivery is for sale).
        'receiving.duty_pence_per_ml' => ['min' => 1, 'max' => 1000],
        'receiving.backdate_max_days' => ['min' => 0, 'max' => 120],
        'receiving.mode_after_out_of_stock' => ['in' => ['In-Stock', 'From-Warehouse']],
        // 0099 (CW-1237, GIP4): how far a Goods in line's price an item may be from its order line's before booking in asks first (the owner's 10%)
        'receiving.price_gap_pct' => ['min' => 0, 'max' => 100, 'required' => true],
        // The site stock writer (IM10, 0018; I148-I166): the sites a receipt's selling mode lands on, as channel codes.
        'site_writer.receipt_mode_sites' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}(,[a-z][a-z0-9_]{0,31})*$/D',
            'pattern_says' => 'channel codes separated by commas, like vapeandgo,electrofag (empty: none)'],
        // The set-it-yourself pack (0019, Y5-Y8): the spot-check size (KeySample), the staff set-up window, the reviewers asked for.
        'approvals.spot_check_size' => ['min' => 5, 'max' => 200],
        // At most a week (review finding I5): a set-up window open longer is a longer chance to guess.
        'staff.setup_hours' => ['min' => 1, 'max' => 168],
        'staff.setup_max_fails' => ['min' => 1, 'max' => 20],
        'staff.min_reviewers' => ['min' => 1, 'max' => 10],
        // The address printed on the sign-up sheets (review nit: never the Host header a request happened to carry).
        'staff.sign_in_address' => ['pattern' => '#^https?://[A-Za-z0-9.-]{1,200}(:[0-9]{1,5})?$#D',
            'pattern_says' => 'the address of the sign-in page without a path, like https://warehouse.example.com'],
        // Bulk action on the matching screens (0021, M46): the match strengths whose ticked rows may be confirmed together (the
        // others stay one at a time; empty: none), and the most rows one bulk action takes (a page holds 50).
        'mapping.bulk_confirm_bands' => ['list_in' => \CW\Mapping\Proposals::BANDS, 'words' => 'BAND'],
        'mapping.bulk_max_rows' => ['min' => 1, 'max' => 500],
        // Products › By Item (0025, U123): how many items a page shows unless the person picks another number there.
        'mapping.by_item_page_size' => ['in' => [50, 100, 200]],
        // Products › New Variants (0026, U132): the days back the page looks when it opens (up to a year; "Any time" is on the page).
        'mapping.new_variants_days' => ['min' => 1, 'max' => 365],
        // The check on arrival (0027, U145): the stores it looks at, as channel codes (empty: the check is switched off); the one main
        // store; how many variants and how many seconds one run takes at most; and above how many waiting variants of a store the
        // timer leaves the store to a hand run.
        'mapping.arrival_stores' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}(,[a-z][a-z0-9_]{0,31})*$/D',
            'pattern_says' => 'channel codes separated by commas, like vapebig,electrofag (empty: the check is switched off)'],
        'mapping.arrival_main_store' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}$/D', 'pattern_says' => 'one channel code, like vapeandgo (empty: no main store)'],
        'mapping.arrival_max_per_run' => ['min' => 1, 'max' => 5000],
        'mapping.arrival_max_seconds' => ['min' => 5, 'max' => 600],
        'mapping.arrival_queue_alarm' => ['min' => 1, 'max' => 100000],
        // The website state (0028, M66): how many days old a variant's stored state may be before it reads as not known (a day
        // at the least, a year at the most: not the 0 to 120 of the other day counts).
        'mapping.arrival_state_max_days' => ['min' => 1, 'max' => 365],
        // Stock counting (pack A2a, 0029; docs/decisions.md CT6, CT10): the count plan's days have a range of their own (a day count
        // stops at 120 otherwise, and the plan may run to two years); the two limits above which a count difference is checked by a
        // person (units: 0 = every difference; percent of what the system held: 0 = not used).
        'counts.plan_days' => ['min' => 1, 'max' => 730],
        'counts.review_over_units' => ['min' => 0, 'max' => 1_000_000],
        'counts.review_over_percent' => ['min' => 0, 'max' => 1000],
        // How far before its own time a sheet line may be booked under a shared count time (review I-1, 14 Oct 2026; CT3): minutes,
        // 0 to 60. Up to 10 (the default, the engine's "near a count" time) a dispatch or a reset reported late in the gap is flagged on
        // Differences; above it, it may not be.
        'counts.time_window_max_minutes' => ['min' => 0, 'max' => 60],
        // ---- Pack D (0033; docs/decisions.md PD9): Stock › Sales, its orders, dispatch and returns per store. ----
        // Rows a page shows (also the sold units on one order's page); the days Orders looks back when it opens; the hours after
        // which a paid order not sent is late on Dispatch (up to 30 days); the most rows a CSV holds; and the most rows one page
        // reads to fill itself where a filter is not in an index (the page then says it stopped, and offers to read on).
        'sales.page_size' => ['in' => [25, 50, 100, 200]],
        'sales.default_days' => ['min' => 1, 'max' => 365],
        'sales.late_hours' => ['min' => 1, 'max' => 720],
        'sales.csv_max_rows' => ['min' => 100, 'max' => 50_000],
        'sales.scan_max_rows' => ['min' => 500, 'max' => 50_000],
        // ---- end of pack D ----
        // ---- Pack B (0031, docs/decisions.md PB5): the most items one bulk change of a family takes (a list of CW numbers, or the ticks).
        'items.family_bulk_max_rows' => ['min' => 1, 'max' => 1000],
        // ---- end of pack B
        // --- Pack C (0032; docs/decisions.md PC3, PC9): supplier invoices. The 3-way match's tolerances (the plan's IM7 numbers; it
        // gives none for the quantity: exact) and how an invoice's freight and duty are spread over its goods for the stock value.
        'invoices.price_tolerance_pct' => ['min' => '0', 'max' => '100'],
        'invoices.price_tolerance_gbp' => ['min' => '0', 'max' => '100000'],
        'invoices.qty_tolerance_pct' => ['min' => '0', 'max' => '100'],
        'invoices.total_tolerance_per_line' => ['min' => '0', 'max' => '100'],
        'invoices.freight_spread' => ['in' => ['value', 'ml']],
        'invoices.duty_spread' => ['in' => ['ml', 'value']],
        // --- end of pack C
        // ---- Pack F (go-live, 0036; docs/decisions.md PF3, PF7, PF10, PF11) -----------------------------------------------------
        // Where alerts go (an https address and an e-mail address; empty: nothing is sent), how often the same alert is sent again, one
        // limit per check, the answer-time probe; how long the pruned tables keep their rows (idempotency at least the plan's 30 days,
        // D14; the audit log at least 7 years, the plan's "year end + 6 years"), the chunk and the time a pruning run takes; the relay's
        // map of an ERPNext selling mode to the stock rule it proposes for a protected item (plan §9).
        'alerts.webhook_url' => ['pattern' => '#^https://[A-Za-z0-9.-]{1,200}(:[0-9]{1,5})?(/[\x21-\x7e]{0,200})?$#D',
            'pattern_says' => 'an https address, like https://hooks.example.com/services/abc (empty: no alert is posted)'],
        'alerts.email_to' => ['email' => true],
        'alerts.repeat_minutes' => ['min' => 5, 'max' => 1440],
        'alerts.heartbeat_late_seconds' => ['min' => 60, 'max' => 86400],
        'alerts.outbox_max_depth' => ['min' => 1, 'max' => 1_000_000],
        'alerts.outbox_max_age_seconds' => ['min' => 30, 'max' => 86400],
        'alerts.dead_letters_max' => ['min' => 0, 'max' => 100_000],
        'alerts.feed_lag_max_seconds' => ['min' => 5, 'max' => 86400],
        'alerts.answer_max_ms' => ['min' => 50, 'max' => 60000],
        'alerts.answer_probes' => ['min' => 1, 'max' => 10],
        'alerts.invariants_max_age_hours' => ['min' => 25, 'max' => 168],
        'alerts.send_timeout_seconds' => ['min' => 1, 'max' => 30],
        'housekeeping.idempotency_keep_days' => ['min' => 30, 'max' => 3650],
        'housekeeping.channel_health_keep_days' => ['min' => 7, 'max' => 3650],
        'housekeeping.audit_keep_years' => ['min' => 7, 'max' => 50],
        'housekeeping.chunk_rows' => ['min' => 100, 'max' => 10000],
        'housekeeping.max_seconds' => ['min' => 10, 'max' => 3600],
        'housekeeping.draft_change_keep_days' => ['min' => 7, 'max' => 3650], // 0072 (LS11): a draft's line-by-line changes, after it is final
        'relay.mode_in_stock' => ['in' => ['strict', 'backorder', 'stopped']],
        'relay.mode_from_warehouse' => ['in' => ['strict', 'backorder', 'stopped']],
        'relay.mode_out_of_stock' => ['in' => ['strict', 'backorder', 'stopped']],
        // "Confirm all ready" (0054; docs/decisions.md CA3): above how many units added or taken off Confirm all leaves an ERPNext correction
        // for a person (0: only the ones with no difference are confirmed together; one by one, a person still confirms any of them).
        'relay.correction_bulk_max_units' => ['min' => 0, 'max' => 100_000],
        // The nightly Confirm all (0055; docs/decisions.md NC2): the UK time it runs (HH:MM) and the most it confirms in one night.
        'relay.nightly_confirm_at' => ['pattern' => '/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', 'pattern_says' => 'a UK time from 00:00 to 23:59, like 04:30'],
        'relay.nightly_confirm_max' => ['min' => 1, 'max' => 5000],
        // ---- end of pack F ------------------------------------------------------------------------------------------------------
        // ---- Pack E (0034; docs/decisions.md PE8-PE12): the Reports tabs and the job that keeps them up to date. The slow and dead days
        // hold each other (dead at least slow); the job's two bounds keep one run small on the staging cluster.
        'reports.low_stock_default' => ['min' => 0, 'max' => 100_000],
        'reports.slow_after_days' => ['min' => 7, 'max' => 730, 'at_most' => ['reports.dead_after_days']],
        'reports.dead_after_days' => ['min' => 7, 'max' => 1095, 'at_least' => ['reports.slow_after_days']],
        'reports.sales_max_days' => ['min' => 7, 'max' => 1830],
        'reports.refresh_max_rows' => ['min' => 1000, 'max' => 1_000_000],
        'reports.refresh_max_days' => ['min' => 1, 'max' => 366],
        // ---- end Pack E
        // ---- Pack I (0039, the ERPNext opening import; docs/decisions.md PI1-PI6) ----
        // What an item below zero opens at; the valuation rates that are only placeholders (pounds, comma-separated); the store whose
        // variant numbers ERPNext's items carry; the CW warehouse the opening is booked at. The warehouse, company and blocked-name lists
        // are texts, one name per line (ErpOpeningRules refuses a list that names a blocked name).
        'erp_opening.below_zero' => ['in' => ['zero', 'carry']],
        'erp_opening.placeholder_costs' => ['pattern' => '/^(0|[1-9][0-9]{0,7})(\.[0-9]{1,6})?(,(0|[1-9][0-9]{0,7})(\.[0-9]{1,6})?)*$/D',
            'pattern_says' => 'amounts in pounds separated by commas, like 0,1 (empty: no placeholder amount; a blank rate always is one)'],
        'erp_opening.listing_store' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}$/D', 'pattern_says' => 'one channel code, like vapeandgo (empty: none)'],
        'erp_opening.cw_warehouse' => ['pattern' => '/^[A-Z][A-Z0-9_]{0,31}$/D', 'pattern_says' => 'a CW warehouse code in capitals, like MAIN'],
        // ---- end of pack I ----
        // --- Pack G: the reorder engine (0037; docs/decisions.md PG1-PG16) ------------------------------------------------------------
        // The stores whose sales come from CW's own record (empty: none, the imported history only); how often the list is worked out
        // again, in what steps, and up to how many items at once after a click; the UK hour of the nightly sales work-out; how many
        // days of the own record are folded again and at most per run; the most products one low-stock click changes (a page's 200).
        'reorder.own_sales_stores' => ['pattern' => '/^[a-z][a-z0-9_]{0,31}(,[a-z][a-z0-9_]{0,31})*$/D',
            'pattern_says' => 'channel codes separated by commas, like vapeandgo,electrofag (empty: the imported sales only)'],
        // (final review C8: each required, as the others ReorderSettings reads)
        'reorder.refresh_minutes' => ['min' => 1, 'max' => 1440, 'required' => true],
        'reorder.refresh_chunk_items' => ['min' => 50, 'max' => 5000, 'required' => true],
        'reorder.refresh_inline_max_items' => ['min' => 0, 'max' => 50000, 'required' => true],
        'reorder.demand_hour' => ['min' => 0, 'max' => 23, 'required' => true],
        'reorder.fold_refold_days' => ['min' => 1, 'max' => 31, 'required' => true],
        'reorder.fold_days_per_run' => ['min' => 1, 'max' => 400, 'required' => true],
        'reorder.low_stock_bulk_max' => ['min' => 1, 'max' => 200, 'required' => true],
        // CW-1211 (0102; docs/decisions.md PG24): a named store with no sale for more than this many days is silent (the read looks 14 days back);
        // never blank (final review C2: ReorderSettings::engine would refuse every refresh). reorder.own_stock_from has no rule: blank is its off-switch.
        'reorder.own_store_silent_days' => ['min' => 1, 'max' => 13, 'required' => true],
        // --- end of Pack G ---------------------------------------------------------------------------------------------------------------
        // ---- Pack H (0038; docs/decisions.md PH1-PH20): hand-overs, the company's VAT code, the duty register. ----
        // A new hand-over line's price when the customer has none remembered: typed by the person, or the cost hint (PH6); the most rows
        // of one file of past prices (PH7); the warehouses whose stock is unstamped, as warehouse codes (PH16); the duty register's page
        // and download sizes (PH17).
        'handovers.price_fallback' => ['in' => ['none', 'cost']],
        'handovers.price_import_max_rows' => ['min' => 1, 'max' => 100000],
        'duty.register_lines' => ['in' => ['stamp', 'all']],
        'duty.unstamped_warehouses' => ['pattern' => '/^[A-Z][A-Z0-9_]{0,15}(,[A-Z][A-Z0-9_]{0,15})*$/D',
            'pattern_says' => 'warehouse codes separated by commas, like UNSTAMPED (empty: none)'],
        'duty.page_rows' => ['in' => [50, 100, 200, 500]],
        'duty.export_max_rows' => ['min' => 100, 'max' => 100000],
        // ---- end of pack H ----
        // ---- Pack J (0041; docs/decisions.md PJ5, PJ6, PJ12): goods on a final supplier invoice that have not arrived yet. ----
        'arrivals.late_hours' => ['min' => 1, 'max' => 720],
        'arrivals.default_mode' => ['in' => ['count', 'received']],
        // ---- end of pack J ----
        // CW-1155 (0076; docs/decisions.md RR16): an invoice still waiting for the rest of its goods is late after this many days.
        'arrivals.rest_late_days' => ['min' => 1, 'max' => 365],
        // ---- Pack RB (0046; docs/decisions.md RB2, RB4): the rollback file. The ERPNext names are typed as ERPNext writes them; one that
        // starts like a spreadsheet formula is refused (the files are read by ERPNext and opened by people). Empty: the file is not made.
        'rollback.cw_warehouses' => ['pattern' => '/^[A-Z][A-Z0-9_]{0,31}(,[A-Z][A-Z0-9_]{0,31})*$/D',
            'pattern_says' => 'warehouse codes separated by commas, like MAIN,VERIFY'],
        'rollback.erp_warehouse' => ['pattern' => '/^[^\x00-\x20\x7F=+\-@][^\x00-\x1F\x7F]{0,139}$/Du',
            'pattern_says' => 'an ERPNext warehouse name, like Stores - VPG'],
        'rollback.erp_company' => ['pattern' => '/^[^\x00-\x20\x7F=+\-@][^\x00-\x1F\x7F]{0,139}$/Du',
            'pattern_says' => 'an ERPNext company name, like VAPE AND GO'],
        'rollback.max_rows' => ['min' => 1, 'max' => 10_000_000],
        // ---- end of pack RB ----
        // ---- How long a person stays signed in (0047; docs/decisions.md SL1-SL5; Auth\Sessions::limits): minutes without opening a page,
        // and hours after signing in (also the session cookie's lifetime). Never shorter than the fixed limits of before (30 minutes, 12
        // hours: the defaults); at most 30 days away and 90 days in all.
        'session.idle_minutes' => ['min' => 30, 'max' => 43_200],
        'session.absolute_hours' => ['min' => 12, 'max' => 2_160],
        // ---- CW-1198 (0088; docs/decisions.md OV5, OV6, OV8): the business owner's job as a whole (off: nobody can be given it and it opens
        // nothing), its own session limits (the stricter of these and the two above; the owner's Q4: a day away, a week at most) and how long a
        // shop picked on the shop switch stays for a person with a shop shown first (the owner's Q2: 30 minutes of use; 0 = never kept).
        'staff.owner_view' => ['in' => ['off', 'on'], 'required' => true],
        'session.owner_idle_minutes' => ['min' => 15, 'max' => 43_200],
        'session.owner_absolute_hours' => ['min' => 1, 'max' => 2_160],
        'profit.shop_choice_minutes' => ['min' => 0, 'max' => 240],
        // ---- CW-1279 (0107; docs/decisions.md BW1): the bonded warehouse. The shops' view of the bond (one switch for every website selling from
        // MAIN), the last day of putting stock in from here and the first day a take-out owes duty (UK days, never empty), the bays of places
        // (CW-1283, 0108: A .. ZZ at most, 702; replaces 0107's rows A to H) and the hours a paid order may wait for a take-out before the alert;
        // the bond keeper's job as a whole.
        'bond.shown_on_shops' => ['in' => ['off', 'on'], 'required' => true],
        'bond.put_in_from_main_until' => ['required' => true],
        'bond.duty_from' => ['required' => true],
        'bond.bays_max' => ['min' => 1, 'max' => \CW\Bond\PlaceCode::BAYS_ALLOWED, 'required' => true],
        'bond.release_alert_hours' => ['min' => 1, 'max' => 168, 'required' => true],
        'staff.bond_keeper' => ['in' => ['off', 'on'], 'required' => true],
        // ---- 2-step verification switched off for a while (0048; docs/decisions.md TF1-TF6; Auth\SecondStep): a UK time as typed, at most
        // 90 days ahead, one that happens once that day in the UK (`uk_time`; checked against the clock when it is saved). Empty: the code.
        'auth.totp_off_until' => ['pattern' => \CW\Auth\SecondStep::FORM, 'pattern_says' => 'a UK date and time like 2026-10-27 18:00 (empty: the code is asked for)',
            'uk_time' => true, 'ahead_max_days' => \CW\Auth\SecondStep::MAX_DAYS],
        // ---- HU (hide-unsold, 0051; docs/decisions.md HU1): the matching lists leave out a website product not matched yet that sold nothing in
        // the last year and was first seen more than a year ago. On (365 days) or off (0): the stores send the units of a year and of 30 days
        // only, so no other number of days can be known (a day count would otherwise be 0 to 120).
        'mapping.hide_unsold_days' => ['in' => [0, 365]],
        // ---- end of HU
        // ---- CW-917 (0060; docs/decisions.md EC2): the copies of ERPNext purchase invoices. The company is typed as ERPNext writes it (one
        // that starts like a spreadsheet formula is refused, as the rollback file's); the first posting date copied is any real date.
        'erp_copy.company' => ['pattern' => '/^[^\x00-\x20\x7F=+\-@][^\x00-\x1F\x7F]{0,139}$/Du', 'pattern_says' => 'an ERPNext company name, like VAPE AND GO'],
        // The most invoices one run reads from ERPNext (a big back-fill goes on run after run; the Codex review of d8af941, MEDIUM 2).
        'erp_copy.per_run' => ['min' => 2, 'max' => 5000], // at least one fresh change and one read again a run (ErpInvoiceCopy::run)
        // ---- Reorder › Suggestions "Buy for N days" (0061; docs/decisions.md BF5): the numbers of days offered (up to 12, each 1-999; one
        // outside the smallest and largest below is not offered), and the smallest and largest number a person may choose (1-365 each).
        'reorder.buy_for_presets' => ['pattern' => '/^[1-9][0-9]{0,2}(,[1-9][0-9]{0,2}){0,11}$/D',
            'pattern_says' => 'numbers of days separated by commas, like 7,14,28 (empty: only a typed number)'],
        'reorder.buy_for_min_days' => ['min' => 1, 'max' => 365, 'at_most' => ['reorder.buy_for_max_days'], 'required' => true], // (C8)
        'reorder.buy_for_max_days' => ['min' => 1, 'max' => 365, 'at_least' => ['reorder.buy_for_min_days'], 'required' => true],
        // CW-1303 (0110; docs/decisions.md RF2): the step single items are suggested in; 1 = exact amounts.
        'reorder.round_to' => ['min' => 1, 'max' => 100, 'required' => true],
        // ---- The reason a new adjustment opens on (0065; docs/decisions.md AJ9-AJ11): one of the reasons offered on stock corrections
        // (Settings > Reasons), or empty: the person chooses each time.
        'stock.adjust_opens_on' => ['reason_use' => 'adjustment'],
        // ---- CW-1180 (0081; docs/decisions.md NR1): a cancelled paid unit the store marked "don't restock": written off at once (the owner's rule)
        // or moved to VERIFY for a recount (the way before, D37); the screens show the two choices in words (Ui\Words::SETTING_CHOICE).
        'stock.cancel_not_restockable' => ['in' => Reservations::NOT_RESTOCKABLE_MODES, 'required' => true],
        // ---- the swap release (0093; docs/decisions.md SW13): a not-restockable cancel the store says is not on the shelf: judged from CW's figures
        // (on) or only noted (off, the way before); the screens show the two choices in words (Ui\Words::SETTING_CHOICE).
        'stock.cancel_reason_rule' => ['in' => Reservations::REASON_RULE_MODES, 'required' => true],
        // ---- the swap release (0092; docs/decisions.md SW24): the money rule of a swap, on or off (the links kept and listed, every figure as before);
        // after a change bin/swap_rework.php --go works the swapped orders out again.
        'profit.swap_rule' => ['in' => \CW\Profit\SaleSwaps::RULE_MODES, 'required' => true],
        // ---- CW-1153 (0083; docs/decisions.md VB3): the shop whose own items Settings > Own items adds (a shop's code); another shop only while
        // no item is the first one's own (ItemOwners).
        'stock.own_items_shop' => ['own_items_shop' => true, 'required' => true],
        // ---- Who is here on a draft order (0070; docs/decisions.md LV9; Live\Presence): off, presence or on (on = presence until saving each box by
        // itself is built); the seconds between two polls while someone else is here and while alone; the seconds after which a person whose page
        // stopped polling is no longer shown (never fewer than the default: an active person is never called gone before their next poll).
        'live.mode' => ['in' => ['off', 'presence', 'on']],
        'live.poll_seconds' => ['min' => 2, 'max' => 10],
        'live.alone_seconds' => ['min' => 5, 'max' => 60],
        'live.gone_seconds' => ['min' => 25, 'max' => 300],
        // ---- The staff chat (0105; CW-1271, docs/decisions.md CH3; Chat\ChatPolicy): off or on; the longest message; the paces while shut, open and
        // away; the chat folder's cap. The owner's 12 months and 10 minutes are constants (ChatPolicy), never settings.
        'chat.mode' => ['in' => ['off', 'on']],
        'chat.max_chars' => ['min' => 200, 'max' => 4000],
        'chat.poll_seconds' => ['min' => 5, 'max' => 60],
        'chat.open_seconds' => ['min' => 2, 'max' => 15],
        'chat.hidden_seconds' => ['min' => 15, 'max' => 300],
        'chat.files_max_mb' => ['min' => 100, 'max' => 50_000],
        // ---- "Claude reads the upload" (0082; docs/decisions.md AI7, AI8): the API key in its own form (pasted from the Anthropic console; empty: off),
        // the model by its id, the effort as the API names it, the month's limit and the model's two prices in pounds.
        'ai.anthropic_api_key' => ['pattern' => '/^(sk-ant-[A-Za-z0-9_-]{20,200})?$/D',
            'pattern_says' => 'an Anthropic API key as the Anthropic console gives it, starting sk-ant- (empty: Claude reads nothing)'],
        'ai.model' => ['pattern' => '/^claude-[a-z0-9-]{3,60}$/D', 'pattern_says' => 'a Claude model id, like claude-opus-5-5'],
        'ai.effort' => ['in' => ['low', 'medium', 'high', 'xhigh', 'max']],
        'ai.monthly_limit_gbp' => ['min' => '0', 'max' => '10000'],
        // M3 (Codex final of 86aebbd): a price is never 0 or empty (paid readings would count as nothing against the limit)
        'ai.price_input_gbp_per_mtok' => ['min' => '0.01', 'max' => '1000', 'required' => true],
        'ai.price_output_gbp_per_mtok' => ['min' => '0.01', 'max' => '1000', 'required' => true],
    ];

    /**
     * --- Pack C follow-up (0040; docs/decisions.md PC19): a setting that is not used while a switch is off => that switch. The Settings
     * list greys it and says so; its value is kept for when the switch is on again.
     */
    public const UNUSED_WHEN_OFF = ['invoices.price_tolerance_pct' => 'invoices.check_price', 'invoices.price_tolerance_gbp' => 'invoices.check_price'];

    /**
     * Settings whose value is a secret (review finding 6 of 14 Oct 2026: a chat channel's incoming address carries its token). get()
     * gives the value whole, to the code that uses it; all() (the Settings pages, bin/settings.php) shows only its scheme and host
     * (masked()); the setting's history (config_change) and the audit log keep a fingerprint, never the value (fingerprint(), applied by
     * Admin\ConfigHistory to the live row and every version alike, so the nightly K checks still compare). A form sent back with the
     * masked value as it was drawn keeps the value (change()).
     */
    public const SECRET = ['alerts.webhook_url', 'ai.anthropic_api_key'];
    /** Secrets of which nothing at all is shown (0082, AI7: the Anthropic API key): "(set: hidden)" while set. */
    public const SECRET_WHOLE = ['ai.anthropic_api_key'];
    /** What a SECRET_WHOLE setting shows while it is set. */
    public const HIDDEN = '(set: hidden)';

    public static function isSecret(string $key): bool
    {
        return in_array($key, self::SECRET, true);
    }

    /**
     * What a secret setting shows: "https://hooks.example.com/…" ('' when not set); a SECRET_WHOLE one (the API key) shows HIDDEN, never a
     * character of it.
     */
    public static function masked(mixed $value, string $key = ''): string
    {
        $v = (string) ($value ?? '');
        if ($v === '') {
            return '';
        }
        if (in_array($key, self::SECRET_WHOLE, true)) {
            return self::HIDDEN;
        }
        $parts = parse_url($v);
        $host = is_array($parts) && isset($parts['host']) ? (string) $parts['host'] : '';
        return ($host === '' ? '' : ($parts['scheme'] ?? 'https') . '://' . $host) . '/…';
    }

    /** A secret setting's stored JSON text as the history keeps it: "" stays "", any other value its sha256 fingerprint. */
    public static function fingerprint(string $json): string
    {
        return trim($json) === '""' ? $json : Idempotency::json('hidden:sha256:' . substr(hash('sha256', $json), 0, 16));
    }

    /** The default rule of a day count (a key ending in `_days`). */
    public const DAYS_RULE = ['min' => 0, 'max' => 120];

    /** @var array<string, array<string, mixed>>|null setting_key => row */
    private ?array $rows = null;

    public function __construct(private readonly Db $db)
    {
    }

    /**
     * The typed value of a setting: string|int|decimal string|bool|'Y-m-d' (null for an unset int, decimal or date; ''
     * for an unset string or text). An unknown key is a programming error (\LogicException).
     */
    public function get(string $key): mixed
    {
        $row = $this->rows()[$key] ?? throw new \LogicException("unknown setting {$key}");
        return self::decode((string) $row['value_type'], (string) $row['value_json']);
    }

    /** The stored JSON of a setting as it is (CAST(value_json AS CHAR)); null when there is no such setting (CW-1198: PaypalFees::feesFromJson). */
    public function raw(string $key): ?string
    {
        $row = $this->rows()[$key] ?? null;
        return $row === null ? null : (string) $row['value_json'];
    }

    /** Whether the setting exists (a later task's key on an older schema does not). */
    public function has(string $key): bool
    {
        return isset($this->rows()[$key]);
    }

    /**
     * The company that buys and owns the warehouse stock (decision 9, provisional): what a PO letterhead prints, from the
     * version of company_profile in use (CW\Company\CompanyDetails::company(), read on every call, never cached). Empty
     * strings until someone provides them; confirmed false until someone confirms them; vat_registered null until someone
     * says; version 0 when there is no version at all.
     *
     * @return array{legal_name: string, trading_name: string, address: string, company_number: string, vat_number: string, phone: string, email: string, delivery_address: string, confirmed: bool, vat_registered: ?bool, version: int}
     */
    public function company(): array
    {
        return (new CompanyDetails($this->db))->company();
    }

    /**
     * Every setting for the screen and the CLI, key order: key, type, value (typed), display (text), provisional,
     * decision, description, updated_actor, updated_at.
     *
     * @return list<array{key: string, type: string, value: mixed, display: string, provisional: bool, decision: ?string, description: string, updated_actor: string, updated_at: string}>
     */
    public function all(): array
    {
        $out = [];
        foreach ($this->rows() as $key => $r) {
            $out[] = self::shown((string) $key, $r);
        }
        return $out;
    }

    /**
     * Every setting as all() gives it, with the version of its history that value is (`version`: what a form drawn with it sends as
     * `seen`; 0 when it has none), the value and its version read in ONE statement, so another person's change between two reads never
     * pairs the new value with the old version (docs/decisions.md W13.21: the row's valid save was refused as changed meanwhile). Read
     * now, never from the rows read before.
     *
     * @return list<array{key: string, type: string, value: mixed, display: string, provisional: bool, decision: ?string, description: string, updated_actor: string, updated_at: string, version: int}>
     */
    public function allWithVersions(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT s.setting_key, s.value_type, CAST(s.value_json AS CHAR) AS value_json, s.provisional, s.decision, s.description, '
            . "s.updated_actor, s.updated_at, (SELECT MAX(c.version) FROM config_change c WHERE c.subject_type = 'setting' AND c.subject_key = s.setting_key) AS version "
            . 'FROM app_setting s ORDER BY s.setting_key') as $r) {
            $out[] = self::shown((string) $r['setting_key'], $r) + ['version' => (int) ($r['version'] ?? 0)];
        }
        return $out;
    }

    /**
     * A setting's row as the screen and the CLI get it (all()).
     *
     * @param array<string, mixed> $r an app_setting row
     * @return array{key: string, type: string, value: mixed, display: string, provisional: bool, decision: ?string, description: string, updated_actor: string, updated_at: string}
     */
    private static function shown(string $key, array $r): array
    {
        $value = self::decode((string) $r['value_type'], (string) $r['value_json']);
        return [
            'key' => $key,
            'type' => (string) $r['value_type'],
            'value' => self::isSecret($key) && $value !== '' ? self::masked($value, $key) : $value,
            'display' => self::isSecret($key) && $value !== '' ? self::masked($value, $key) : self::display($value),
            'provisional' => (int) $r['provisional'] === 1,
            'decision' => $r['decision'] === null ? null : (string) $r['decision'],
            'description' => (string) $r['description'],
            'updated_actor' => (string) $r['updated_actor'],
            'updated_at' => (string) $r['updated_at'],
        ];
    }

    /** A typed value as people read it: true/false, '' as "(not set)". */
    public static function display(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null, $value === '' => '(not set)',
            default => (string) $value,
        };
    }

    /**
     * Parses what a person typed for a setting of $type (bin/settings.php), or throws CwException 400 bad_value:
     *   int      ^-?\d{1,9}$
     *   decimal  ^\d{1,8}(\.\d{1,6})?$ (returned as the string given)
     *   bool     true | false
     *   string   at most 255 characters, one line
     *   text     at most 4000 characters, line breaks allowed (CRLF read as LF)
     *   date     a valid Y-m-d
     * An empty value is "not set" for string, text, int, decimal and date ('' / null); a bool is always true or false.
     */
    public static function parse(string $type, string $raw): mixed
    {
        $bad = static fn (string $why): CwException => new CwException('bad_value', $why, 400, ['type' => $type]);
        if (!mb_check_encoding($raw, 'UTF-8')) {
            throw $bad('the value is not valid UTF-8 text');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $raw) === 1) {
            throw $bad('the value contains control characters');
        }
        switch ($type) {
            case 'string':
                if (preg_match('/[\r\n]/', $raw) === 1) {
                    throw $bad('a string setting is one line (use a text setting for several)');
                }
                $v = trim($raw);
                if (mb_strlen($v) > self::STRING_MAX) {
                    throw $bad('a string setting is at most ' . self::STRING_MAX . ' characters');
                }
                return $v;
            case 'text':
                $v = trim(str_replace("\r\n", "\n", $raw));
                if (str_contains($v, "\r")) {
                    throw $bad('a text setting uses line feeds, not bare carriage returns');
                }
                if (mb_strlen($v) > self::TEXT_MAX) {
                    throw $bad('a text setting is at most ' . self::TEXT_MAX . ' characters');
                }
                return $v;
            case 'int':
                $v = trim($raw);
                if ($v === '') {
                    return null;
                }
                if (preg_match('/^-?\d{1,9}$/D', $v) !== 1) {
                    throw $bad('an int setting is a whole number of at most 9 digits');
                }
                return (int) $v;
            case 'decimal':
                $v = trim($raw);
                if ($v === '') {
                    return null;
                }
                if (preg_match('/^\d{1,8}(\.\d{1,6})?$/D', $v) !== 1) {
                    throw $bad('a decimal setting is a number like 0.50 (at most 8 digits before the point and 6 after, no sign)');
                }
                return $v;
            case 'bool':
                $v = strtolower(trim($raw));
                if ($v !== 'true' && $v !== 'false') {
                    throw $bad('a bool setting is true or false');
                }
                return $v === 'true';
            case 'date':
                $v = trim($raw);
                if ($v === '') {
                    return null;
                }
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) !== 1
                    || \DateTimeImmutable::createFromFormat('!Y-m-d', $v, Clock::utc())?->format('Y-m-d') !== $v) {
                    throw $bad('a date setting is a real date, YYYY-MM-DD');
                }
                return $v;
            default:
                throw new \InvalidArgumentException("unknown setting type {$type}");
        }
    }

    /**
     * The key-specific rule of a setting (RULES; `_days` keys 0..120), checked on a parsed value: 400 bad_value.
     * Needs the database for `vat_code` and `reason_use`.
     */
    public function checkRule(string $key, mixed $value): void
    {
        $rule = self::RULES[$key] ?? (str_ends_with($key, '_days') ? self::DAYS_RULE : []);
        if (($rule['required'] ?? false) === true && ($value === null || $value === '')) {
            // a setting that is never "not set" (CW-1180, NR1: one of its choices, always)
            throw new CwException('bad_value', "{$key}: must be set", 400, ['key' => $key]);
        }
        // CW-1145 (HY7): a setting that names websites by code (the receipt's selling-mode sites, a PayPal account's or a card account's shops,
        // the shop of own items) never names an orders_only shop (Hayati Vapes): refused before it is saved
        if (is_string($value) && $value !== '' && ($key === 'site_writer.receipt_mode_sites' || $key === \CW\Items\ItemOwners::SETTING
            || str_starts_with($key, 'profit.paypal_shops_') || str_starts_with($key, 'profit.gp_shops_'))) {
            foreach (explode(',', $value) as $code) {
                ChannelKind::refuseCode($this->db, trim($code), "named in {$key}");
            }
        }
        if (isset($rule['money_from'])) {
            // CW-1230 (MC1): checked whatever the value (an empty one switches the money off): before the general early return
            $this->checkMoneyFrom($key, (string) $rule['money_from'], $value);
        }
        if ($rule === [] || $value === null || $value === '') {
            return;
        }
        $bad = static fn (string $why): CwException => new CwException('bad_value', "{$key}: {$why}", 400, ['key' => $key]);
        if (isset($rule['min']) || isset($rule['max'])) {
            if (is_int($value)) {
                if (isset($rule['min']) && $value < (int) $rule['min'] || isset($rule['max']) && $value > (int) $rule['max']) {
                    throw $bad("must be from {$rule['min']} to {$rule['max']}");
                }
            } elseif (is_string($value) && preg_match('/^\d+(\.\d+)?$/D', $value) === 1) {
                if (isset($rule['min']) && self::cmpDecimal($value, (string) $rule['min']) < 0
                    || isset($rule['max']) && self::cmpDecimal($value, (string) $rule['max']) > 0) {
                    throw $bad("must be from {$rule['min']} to {$rule['max']}");
                }
            }
        }
        if (($rule['vat_code'] ?? false) === true) {
            if ($this->db->value('SELECT 1 FROM vat_code WHERE code = ? AND is_active = 1', [(string) $value]) === null) {
                throw $bad('there is no active VAT code ' . mb_substr((string) $value, 0, 8));
            }
        }
        if (isset($rule['reason_use']) && !isset($this->reasonChoices((string) $rule['reason_use'])[(string) $value])) {
            throw $bad('must be a reason in use that is offered on ' . $rule['reason_use']);
        }
        if (($rule['email'] ?? false) === true && filter_var((string) $value, FILTER_VALIDATE_EMAIL) === false) {
            throw $bad('must be an e-mail address');
        }
        if (isset($rule['in']) && !in_array($value, $rule['in'], true)) {
            throw $bad('must be one of ' . implode(', ', $rule['in']));
        }
        if (($rule['percent'] ?? false) === true && \CW\Profit\ProfitMath::vatBp((string) $value) === null) {
            throw $bad('must be a percent from 0 to 100 with at most two decimals, like 20 or 17.5');
        }
        if (($rule['fee_rate'] ?? false) === true && \CW\Profit\ProfitMath::rateE4((string) $value) === null) {
            throw $bad('must be a percent from 0 to 10 with at most four decimals, like 1.01 or 0.9823'); // 0084, GPF3
        }
        if (($rule['pence'] ?? false) === true && preg_match('/^[0-9]{1,9}(\.[0-9]{1,2})?$/D', (string) $value) !== 1) {
            throw $bad('must be pounds with at most two decimals, like 50 or 12.50'); // 0080, fix round 1: never a value the reader would not take
        }
        if (isset($rule['sales_from'])) {
            // A day from the first one CW holds that shop's sales of (profit_day, by its index (channel_id, day)) to 2099-12-31; no sales yet: none.
            $first = $this->db->value('SELECT MIN(day) FROM profit_day WHERE channel_id = (SELECT id FROM channel WHERE code = ?)', [(string) $rule['sales_from']]);
            if ($first === null) {
                throw $bad('CW holds no sales of this shop yet, so its real profit cannot start');
            }
            if (!is_string($value) || $value < (string) $first || $value > '2099-12-31') {
                throw $bad('must be on or after ' . $first . ', the first day CW holds this shop\'s sales (and at most 2099-12-31)');
            }
        }
        if (($rule['own_items_shop'] ?? false) === true) {
            // CW-1153 (VB3): a shop's code; never while items are another shop's own now (their periods name that shop).
            $shop = $this->db->value('SELECT id FROM channel WHERE code = ?', [(string) $value]) ?? throw $bad('must be the code of a shop, like vapebig');
            $other = (int) $this->db->value('SELECT COUNT(*) FROM item_owner WHERE to_at IS NULL AND channel_id <> ?', [(int) $shop]);
            if ($other > 0) {
                throw $bad("{$other} items are another shop's own items now: remove them on Settings > Own items first");
            }
        }
        if (isset($rule['pattern']) && preg_match($rule['pattern'], (string) $value) !== 1) {
            throw $bad('must be ' . ($rule['pattern_says'] ?? 'in the expected form'));
        }
        if (($rule['uk_time'] ?? false) === true) {
            // A UK time that happens once that day (UkTime: not in the hour the clocks go back or forward), and not too far ahead (TF2).
            $at = \CW\Auth\SecondStep::moment((string) $value)
                ?? throw $bad('must be a UK date and time that happens once that day, like 2026-10-27 18:00 (not in the hour the clocks change)');
            if (isset($rule['ahead_max_days']) && $at > Clock::now()->modify('+' . (int) $rule['ahead_max_days'] . ' days')) {
                throw $bad("must be at most {$rule['ahead_max_days']} days ahead");
            }
        }
        if (isset($rule['list_in'])) {
            $items = explode(',', (string) $value);
            if (array_diff($items, $rule['list_in']) !== [] || count(array_unique($items)) !== count($items)) {
                throw $bad('must be some of ' . implode(', ', $rule['list_in']) . ', separated by commas, each once');
            }
        }
        // Against other settings (whole numbers): at least / at most their current values.
        foreach (['at_least' => 1, 'at_most' => -1] as $kind => $sign) {
            foreach ($rule[$kind] ?? [] as $other) {
                $o = $this->has($other) ? $this->get($other) : null;
                if (is_int($o) && is_int($value) && ($value <=> $o) === -$sign) {
                    throw $bad('must be ' . ($sign === 1 ? 'at least' : 'at most') . " {$other} ({$o})");
                }
            }
        }
    }

    /**
     * CW-1230 (0094, docs/decisions.md MC1, MC19, MC38): a money switch (profit.money_from_<code>). A day (Y-m-d) or empty. Never for a website (its
     * money comes as the three shops'); and never so that orders CW holds of the shop fall before it: switched off (empty) only while CW holds no
     * sale and no waiting snapshot of the shop (after the first money row the way back is the sender off and fixing forward, K-D4), moved later only
     * while no order CW holds was placed before the new day. Locking reads of the shop's rows by its key (channel_id).
     */
    private function checkMoneyFrom(string $key, string $code, mixed $value): void
    {
        $bad = static fn (string $why): CwException => new CwException('bad_value', "{$key}: {$why}", 400, ['key' => $key]);
        if ($value !== null && $value !== '' && (!is_string($value) || preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/D', $value) !== 1)) {
            throw $bad('must be a day like 2026-11-01 (empty: off)');
        }
        $ch = $this->db->one('SELECT * FROM channel WHERE code = ?', [$code]);
        if ($ch === null) {
            return; // no such shop yet: the switch names nothing
        }
        if (ChannelKind::fromRow($ch) !== ChannelKind::ORDERS_ONLY) {
            throw $bad("{$code} is a website: its money comes as the three shops' do, not by this switch");
        }
        // (final review, A5-H1: LOCKING reads, the newest committed rows whatever this transaction read before: an intake or a money job that held the
        // switch's row under a shared lock until its commit is seen here once this change has the row)
        $first = $this->db->value('SELECT MIN(placed_at) FROM sale_order WHERE channel_id = ? FOR SHARE', [(int) $ch['id']]);
        $any = $first !== null || $this->db->value('SELECT 1 FROM sale_order WHERE channel_id = ? LIMIT 1 FOR SHARE', [(int) $ch['id']]) !== null;
        if (($value === null || $value === '') && $any) {
            throw $bad('CW holds orders of this shop: it cannot be switched off (MC19, K-D4: after the first money row the way back is the sender off and fixing forward)');
        }
        // A5-H1: never switched off while CW holds a snapshot of the shop it answered `stored` and has not worked out (a queue row, waiting, deferred or
        // refused): the shop will not send it again; it is worked out (or put right) first
        if (($value === null || $value === '') && $this->db->value('SELECT 1 FROM order_snapshot_queue WHERE channel_id = ? LIMIT 1 FOR SHARE', [(int) $ch['id']]) !== null) {
            throw $bad('CW holds snapshots of this shop not worked out yet (bin/apply_order_snapshots.php --status): it cannot be switched off while they wait');
        }
        if (is_string($value) && $value !== '' && $first !== null && \CW\Reports\ReportRefresh::ukDay((string) $first) < $value) {
            throw $bad('CW holds orders of this shop placed before ' . $value . ' (the first on ' . \CW\Reports\ReportRefresh::ukDay((string) $first) . '): the day cannot be after them');
        }
        // round 2 (Codex 1, A-M10): its Royal Mail party (linked by bin/link_delivery_party.php from a day) stays inside the money: never switched off
        // while a party is linked to the shop, never moved after the day a party is linked from (invariant OO6, MC17). The tool reads this setting
        // under a shared lock while it links, and this change holds the row: the two never cross.
        $party = $this->db->one('SELECT code, channel_from FROM delivery_party WHERE channel_id = ? ORDER BY channel_from IS NULL DESC, channel_from LIMIT 1 FOR SHARE', [(int) $ch['id']]);
        if ($party !== null && ($value === null || $value === '' || $party['channel_from'] === null || (string) $party['channel_from'] < $value)) {
            throw $bad("the Royal Mail party {$party['code']} is linked to this shop from " . ($party['channel_from'] ?? 'no day') . ': '
                . ($value === null || $value === '' ? 'take the link off first (bin/link_delivery_party.php --unlink)' : 'the day cannot be after it'));
        }
    }

    /**
     * Changes one setting the way bin/settings.php does (a system caller): $confirm also marks it as agreed by the owner
     * (provisional = 0); otherwise the agreed mark stays as it is. See change().
     *
     * @return array{changed: bool, before: mixed, after: mixed, version: int}
     */
    public function set(Caller $caller, string $key, string $raw, string $reason, bool $confirm = false): array
    {
        return $this->change($caller, $key, $raw, $reason, $confirm ? true : null, null);
    }

    /**
     * Changes one setting (the Settings page and bin/settings.php; Y4). $raw is parsed for the key's type and checked against its
     * rule; $agreed true marks the value agreed by the owner (provisional = 0), false marks it not agreed yet, null keeps the mark.
     * $seen: the setting's history version the form was drawn with (409 changed_meanwhile when someone changed it since; null:
     * no check, the CLI). A staff caller needs settings.manage (an admin or a reviewer, re-read inside the transaction); a CLI tool
     * (system caller) may. Writes value_json, provisional, updated_actor (the caller) and updated_at, the next config_change
     * version (`change`, or `agree` / `unagree` when only the mark moved) and audit setting.change {key, before, after, reason,
     * version, loosened when an approval rule became looser}. Nothing is written when neither the value nor the mark changes. A
     * company.* key is refused (400 company_details): the company details have their own screen and history since 0013 (I91). A key
     * is the key as it is stored, letter for letter: the same letters in another case are no setting (400 unknown_setting).
     * Loosening an approval rule (Admin\ApprovalRules::loosens: a switch off, a smaller spot check) needs a Reviewer (403
     * loosen_needs_reviewer, review finding I1); tightening it, or only marking it agreed, needs settings.manage as any change.
     *
     * @return array{changed: bool, before: mixed, after: mixed, version: int}
     */
    public function change(Caller $caller, string $key, string $raw, string $reason, ?bool $agreed = null, ?int $seen = null): array
    {
        if (str_starts_with($key, 'company.')) {
            throw new CwException('company_details', 'the company details are no longer settings: a reviewer adds, changes and confirms them on the '
                . 'Company details screen (Reference > Company details, ' . self::COMPANY_SCREEN . '), which keeps every version', 400);
        }
        if ($key === 'delivery.rm_writes_held') {
            // the go-live kit's hold: set and cleared only by the kit under the bills' lock from the run it names (RoyalMailBills::setHold; the
            // astra re-check of b581e70, K2; DL91), never by the settings screen or bin/settings.php
            throw new CwException('reserved_setting', 'delivery.rm_writes_held is set and cleared by the Royal Mail go-live kit only (under the bills\' lock)', 400);
        }
        if ($key === \CW\Bond\BondSwitch::SETTING) {
            // CW-1279 (R3-3; docs/decisions.md BWS4): the shops' view of the bond is switched by its own switch only (Bond > the switch,
            // Bond\BondSwitch::set), which changes every channel's row and tells the shops in the same transaction under the same lock
            throw new CwException('reserved_setting', \CW\Bond\BondSwitch::SETTING . ' is changed only by the switch "Show bond stock on the shops" (the Bond pages)', 400);
        }
        $reason = \CW\Admin\ConfigHistory::reason($reason);
        return $this->db->transaction(function (Db $db) use ($caller, $key, $raw, $reason, $agreed, $seen): array {
            \CW\Admin\ConfigHistory::authorise($db, $caller);
            $row = $db->one('SELECT setting_key, value_type, CAST(value_json AS CHAR) AS value_json, provisional FROM app_setting WHERE setting_key = ? FOR UPDATE', [$key]);
            // MySQL finds the row whatever the case of the key's letters; the rules (RULES), the secrets and the "changed elsewhere" guards go by
            // the exact key, so "STOCK.adjust_opens_on" was saved with no rule checked. Only the key as it is stored is a setting (Codex on
            // ca9de9e, MEDIUM, old).
            if ($row === null || (string) $row['setting_key'] !== $key) {
                throw new CwException('unknown_setting', 'there is no setting ' . mb_substr($key, 0, 64), 400);
            }
            \CW\Admin\ConfigHistory::checkSeen($db, 'setting', $key, $seen);
            $type = (string) $row['value_type'];
            $before = self::decode($type, (string) $row['value_json']);
            if (self::isSecret($key) && $before !== '' && trim($raw) === self::masked($before, $key)) {
                $raw = (string) $before; // the form as it was drawn (the masked value): the secret stays as it is
            }
            $after = self::parse($type, $raw);
            $this->checkRule($key, $after);
            if (((self::RULES[$key]['percent'] ?? false) === true || (self::RULES[$key]['fee_rate'] ?? false) === true) && is_string($after) && str_contains($after, '.')) {
                $after = rtrim(rtrim($after, '0'), '.'); // "5.0000" is "5", "17.50" is "17.5"
            }
            $json = self::encode($type, $after);
            $was = (int) $row['provisional'];
            $provisional = $agreed === null ? $was : ($agreed ? 0 : 1);
            $version = \CW\Admin\ConfigHistory::version($db, 'setting', $key);
            if ($before === $after && $provisional === $was) {
                return ['changed' => false, 'before' => $before, 'after' => $after, 'version' => $version];
            }
            $loosened = \CW\Admin\ApprovalRules::loosens($key, $before, $after);
            if ($loosened) {
                \CW\Admin\ApprovalRules::authoriseLoosening($db, $caller);
            }
            $old = \CW\Admin\ConfigHistory::state($db, 'setting', $key);
            $db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON), provisional = ?, updated_actor = ?, updated_at = NOW(6) WHERE setting_key = ?',
                [$json, $provisional, $caller->actor, $key]);
            $new = \CW\Admin\ConfigHistory::state($db, 'setting', $key) ?? throw new \LogicException("setting {$key} vanished");
            $action = $before !== $after ? 'change' : ($provisional === 0 ? 'agree' : 'unagree');
            $v = \CW\Admin\ConfigHistory::record($db, $caller, 'setting', $key, $action, $old ?? $new, $new, $reason);
            $shown = static fn (mixed $x): mixed => self::isSecret($key) ? json_decode(self::fingerprint(self::encode($type, $x)), true) : $x;
            Audit::write($db, $caller, 'setting.change', 'app_setting', $key, null, ['key' => $key, 'before' => $shown($before), 'after' => $shown($after), 'reason' => $reason,
                'version' => $v['version']] + ($provisional !== $was ? ($provisional === 0 ? ['confirmed' => true] : ['agreed' => false]) : [])
                + ($loosened ? ['loosened' => true] : []));
            $this->rows = null;
            if (str_starts_with($key, 'delivery.est_')) {
                \CW\Profit\DeliveryEstimateRevision::bump($db, 'setting'); // an estimate setting: the estimate's must-match revision, in this write (DE18)
            }
            return ['changed' => true, 'before' => $before, 'after' => $after, 'version' => $v['version']];
        });
    }

    /**
     * A bool setting read straight from the database (the approval switches, Admin\ApprovalRules): $default when the row does not
     * exist (a schema before 0019) or is not a bool. Read on every call: a switch changed on the screen applies to the next action.
     */
    public static function flag(Db $db, string $key, bool $default): bool
    {
        $v = $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? AND value_type = 'bool'", [$key]);
        return $v === null ? $default : trim((string) $v) === 'true';
    }

    /**
     * A list setting (a `list_in` rule) read straight from the database: its values, in the rule's order; $default when the row
     * does not exist (a schema before its migration). An empty value is an empty list. A stored value the rule no longer allows is
     * left out (fail closed: a list of what is allowed).
     *
     * @param list<string> $default
     * @return list<string>
     */
    public static function listOf(Db $db, string $key, array $default): array
    {
        $allowed = self::RULES[$key]['list_in'] ?? throw new \LogicException("{$key} is not a list setting");
        $v = $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? AND value_type = 'string'", [$key]);
        if ($v === null) {
            return $default;
        }
        $text = json_decode((string) $v, false, 4);
        $items = is_string($text) && $text !== '' ? explode(',', $text) : [];
        return array_values(array_filter($allowed, static fn (string $a): bool => in_array($a, $items, true)));
    }

    /**
     * The reasons a `reason_use` setting may name (0065; docs/decisions.md AJ10): in use, offered on that use (reason_code.applies_to) and
     * not one CW sets itself, in the order the screens list reasons. Read on every call: a reason changed on the Reasons page counts at once.
     *
     * @return array<string, string> code => label
     */
    public function reasonChoices(string $use): array
    {
        $out = [];
        foreach ($this->db->all('SELECT code, label FROM reason_code WHERE FIND_IN_SET(?, applies_to) > 0 AND is_active = 1 AND system_only = 0 '
            . 'ORDER BY sort_order, code', [$use]) as $r) {
            $out[(string) $r['code']] = (string) $r['label'];
        }
        return $out;
    }

    /** An int setting read straight from the database: $default when the row does not exist, is not an int or is not set. */
    public static function number(Db $db, string $key, int $default): int
    {
        $v = $db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = ? AND value_type = 'int'", [$key]);
        return $v === null || preg_match('/^-?\d{1,9}$/D', trim((string) $v)) !== 1 ? $default : (int) trim((string) $v);
    }

    /** The JSON a typed value is stored as ("" for not set; a decimal as a JSON string). */
    public static function encode(string $type, mixed $value): string
    {
        return match ($type) {
            'bool' => $value ? 'true' : 'false',
            'int' => $value === null ? '""' : (string) (int) $value,
            default => Idempotency::json($value === null ? '' : (string) $value),
        };
    }

    /** The typed value of a stored JSON text (decode of encode(), plus seeded JSON numbers for decimals). */
    public static function decode(string $type, string $json): mixed
    {
        $v = json_decode($json, false, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        return match ($type) {
            'bool' => $v === true,
            'int' => $v === '' || $v === null ? null : (int) $v,
            'decimal' => $v === '' || $v === null ? null : (is_string($v) ? $v : trim($json)),
            'date' => $v === '' || $v === null ? null : (string) $v,
            default => $v === null ? '' : (string) $v,
        };
    }

    /** <0, 0, >0 for two non-negative decimal strings (no floats). */
    public static function cmpDecimal(string $a, string $b): int
    {
        [$ai, $af] = array_pad(explode('.', $a, 2), 2, '');
        [$bi, $bf] = array_pad(explode('.', $b, 2), 2, '');
        $ai = ltrim($ai, '0');
        $bi = ltrim($bi, '0');
        if (strlen($ai) !== strlen($bi)) {
            return strlen($ai) <=> strlen($bi);
        }
        $w = max(strlen($af), strlen($bf));
        return strcmp($ai . str_pad($af, $w, '0'), $bi . str_pad($bf, $w, '0')) <=> 0;
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        if ($this->rows === null) {
            $this->rows = [];
            foreach ($this->db->all('SELECT setting_key, value_type, CAST(value_json AS CHAR) AS value_json, provisional, decision, description, updated_actor, updated_at '
                . 'FROM app_setting ORDER BY setting_key') as $r) {
                $this->rows[(string) $r['setting_key']] = $r;
            }
        }
        return $this->rows;
    }
}
