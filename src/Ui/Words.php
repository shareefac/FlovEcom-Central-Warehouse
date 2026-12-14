<?php

declare(strict_types=1);

namespace CW\Ui;

use CW\Auth\Permissions;

/**
 * THE wording of the staff screens (plan /root/cw_work/ui_clarity/plan.md §1, owner decision of 7 Oct 2026): one plain word
 * for each internal code, the menu, the page intros, the "?" help texts and the error texts. Templates and controllers take
 * their words from here and never type a glossary word inline, so a wording change edits one place (tests assert these
 * constants, not copied strings).
 *
 * Constants and pure functions only: no database. Every group is keyed by the internal code (role code, band, status ...);
 * of() falls back to the code made readable, and tests/Unit/WordsTest.php fails on any code of the system without a word.
 *
 * Kept on purpose (staff meet them elsewhere): CW-000123, PO-000123, barcode / EAN, the VAT letters, ERPNext, MOQ, "Key" in
 * the server tools and older notes, the role codes in the database and docs, import column names and URL values.
 * Service (CwException) messages are NOT rewritten here: they reach the API. The screens translate them by error code (ERROR).
 *
 * PROVISIONAL (recorded in docs/decisions.md, owner to confirm): the six band names, the core words (website product,
 * warehouse product, match, Matching lead, second OK, Reviewer) and the person to ask (ASK).
 */
final class Words
{
    /** The person staff are told to ask (provisional: a fixed name, not read from the staff list). */
    public const ASK = 'Fazil';
    public const ASK_ROLE = 'Fazil (the admin)';

    /** The groups of() accepts (the constant names below). */
    private const GROUPS = ['SITE', 'ROLE', 'ROLE_PLURAL', 'ROLE_HELP', 'ROLE_GROUP', 'SECTION', 'MENU', 'SEGMENT', 'NEW', 'MENU_HELP', 'NAV',
        'BADGE', 'COMING_LATER',
        'PAGE_TITLE', 'BAND', 'BAND_TITLE', 'BAND_HELP', 'BAND_HELP_RULES', 'LANE', 'AI', 'FLAG', 'VETO', 'BAND_REASON', 'FIELD_STATE', 'NEEDS_SECOND', 'ACTION',
        'DECISION_STATE', 'LISTING_STATUS', 'POLICY', 'STOCK', 'SAMPLE_STATE', 'SAMPLE_RESULT', 'PO_STATE', 'SEND_VIA', 'REASON', 'SUPPLIER_STATUS',
        'CHECK_REASON', 'CHECK_KIND', 'REVIEW_STATE', 'TASK_STATE', 'DOC_STATUS', 'REORDER_FLAG', 'SETTING', 'ERROR_TITLE', 'ERROR', 'UI', 'HOME',
        'SIGN_IN', 'REFUSAL', 'DOC_TYPE', 'DOC_TYPES', 'CHECK_STATE', 'CHECKS', 'RECORDS', 'RECORD', 'DRAFT', 'LIVE', 'LIVE_SAVE', 'RECORD_NOTICE', 'COMPANY', 'COMPANY_NOTICE',
        'SETTINGS_PAGE', 'REASON_USE', 'SETTING_TOPIC', 'SETTING_HELP', 'STAFF', 'STAFF_NOTICE', 'SPOT', 'FIELD', 'FORM_VALUE', 'NIC_TYPE', 'AI_FIELD',
        'AI_FIELD_STATE', 'ACTION_DONE', 'MOVEMENT', 'ORIGIN', 'QUEUE', 'LISTING', 'MATCH', 'PENDING', 'MATCH_NOTICE', 'MATCH_ERROR', 'SAMPLE', 'SAMPLE_FIT', 'DUPS',
        'DUP_NOTICE', 'DUP_ERROR', 'SEARCH', 'FIND', 'ITEM', 'PO', 'PO_FILTER', 'PO_SOURCE', 'ORDERS', 'ORDER', 'PO_STEP', 'PO_NOTICE', 'BUY_ERROR', 'PO_WARN', 'PO_ADD', 'PO_ONE', 'PI_ONE', 'DOC', 'DOC_LIST', 'DOC_GRID', 'KEYS', 'REORDER', 'WHY',
        'REORDER_ITEM', 'BRANDS', 'ANOMALIES', 'REORDER_NOTICE', 'SALES', 'SUPPLIERS', 'SUPPLIER', 'SUPPLIER_FIELD', 'SUPPLIER_FORM', 'SUPPLIER_NOTICE', 'SUPPLIER_ITEMS', 'SI_NOTICE',
        'CARD_FIELD', 'CARDS', 'ITEM_LINKS', 'CARD_STATE', 'CARD', 'CARD_ERROR', 'CARD_NOTICE', 'CARD_IMPORT', 'BARCODE', 'BARCODE_SOURCE', 'BARCODE_REASON', 'BARCODE_DECISION',
        'SELLING', 'SELLING_NOTICE', 'SITE_SYNC', 'SELLING_ERROR', 'MODE_MEANING', 'RECEIPT_STATE', 'BENCH_STATE', 'INCIDENT_WHERE',
        'INCIDENT_KIND', 'INCIDENT_STATE', 'RECEIPT_FILE', 'STAMP_TYPE', 'UNSTAMPED_ACTION', 'MODE_SOURCE', 'RECEIVING', 'RECEIPT', 'BENCH', 'INCIDENTS',
        'RECEIPT_NOTICE', 'RECEIPT_ADDED', 'RECEIPT_ERROR', 'RECEIPT_PLAN', 'GI', 'GI_STATE', 'GI_CHECK', 'GI_DUTY', 'CONFIG', 'CONFIG_ACTION', 'CONFIG_ERROR', 'SETTING_EDIT', 'SETTING_NOTICE',
        'APPROVALS', 'REASONS_EDIT', 'REASON_NOTICE', 'WAREHOUSES', 'WHY_NOT_EMPTY', 'WAREHOUSE_NOTICE', 'MODE', 'SITES', 'SITE_COMMAND', 'INTEGRITY', 'AUDIT',
        'AUDIT_RECORD', 'AUDIT_FAMILY', 'AUDIT_ACTION', 'PERMISSION', 'ACCESS', 'ENROL', 'SHEET', 'STAFF_REQUESTS', 'RULE', 'NEW_CODE', 'RESET_KIND',
        'COUNTS', 'COUNT_GROUP', 'COUNT_SHEET_GROUP', 'COUNT_KIND', 'COUNT_REVIEW', 'COUNT_REVIEW_HELP', 'COUNT_SHOW', 'COUNT_LINE', 'COUNT_CHECK', 'COUNT_BAD',
        'COUNT_NOTICE', 'COUNT_ERROR',
        // Doubtful stock (0066, docs/decisions.md DS1)
        'DOUBT', 'DOUBT_WHY', 'DOUBT_STATE', 'DOUBT_NOTICE', 'DOUBT_ERROR',
        // the swap release (docs/decisions.md SW7, SW18)
        'COUNT_TODAY', 'SWAP_REASON', 'SWAP_WHY',
        'WATCH', 'STOCK_VIEW', 'TILE', 'BULK', 'BULK_ACTION', 'BULK_DONE', 'BULK_SKIP', 'BULK_ERROR', 'BULK_CONFIRM', 'BULK_RESULT', 'BY_STORE',
        'STORE_PRODUCTS', 'STORE_STATE', 'BY_PRODUCT', 'PRODUCT_STORE', 'QUEUE_SHOW', 'ONE_AT_A_TIME', 'CHECK',
        'BY_ITEM_BULK', 'BY_ITEM_SKIP', 'STORE_NEW', 'SIMPLE_MATCH',
        'NEW_VARIANTS', 'NEW_VARIANT_ACTION', 'NEW_VARIANT_DONE', 'NEW_VARIANT_PENDING', 'NEW_VARIANT_STATE', 'NEW_VARIANT_FILTER', 'ARRIVAL_LEFT',
        'STOCK_OPS', 'ADJ_GRID', 'STOCK_FILE', 'STOCK_NOTICE', 'STOCK_ERROR', 'ACCOUNTS', 'ACCOUNT_ERROR', 'STOCK_PDF',
        // The Items and Inventory pages on the approved redesign (docs/decisions.md RD-A)
        'INV_LIST', 'ITEM_PAGE', 'ITEM_NAME',
        // CW-1153 (docs/decisions.md VB4): a shop's own items
        'OWN_ITEMS',
        // "Final uses what is on the screen" (docs/decisions.md OV)
        'OP_FINAL',
        // The item page, stock first (docs/decisions.md IV)
        'ITEM_SELLS', 'MOVE_KIND',
        // Lines to place as a board (docs/decisions.md LQ)
        'LQ',
        // The redesign, step 2 part C (docs/decisions.md RD-C): Product matching, the reports, Approvals, Settings, Home
        'RD_MATCH', 'RD_MATCH_FILTER', 'PROFIT', 'DELIVERY', 'AIREAD', 'EXPENSES', 'EXPENSES_ERROR', 'REGULAR', 'EXPENSE_TYPES', 'RD_REPORTS', 'RD_INBOX', 'RD_SETTINGS', 'RD_HOME',
        // "Confirm all ready" for ERPNext corrections (docs/decisions.md CA), and every night (NC)
        'CONFIRM_ALL', 'NIGHTLY',
        'RESV', 'RESV_STATE', 'RESV_GROUP', 'RESV_CHIP', 'RESV_UNIT', 'RESV_ORIGIN',
        // pack D (docs/decisions.md PD13)
        'SALE', 'SALE_STATE', 'SALE_GROUP', 'SALE_ORIGIN', 'SALE_ORDER', 'DISPATCH', 'DISPATCH_CHIP', 'SALE_RETURNS', 'SALE_RETURN_KIND', 'SALE_RESTOCK', 'SALE_RESTOCK_TEXT',
        // Pack B
        'ITEM_NEW', 'BY_HAND_STATE', 'ITEMS_NOTICE', 'ITEMS_ERROR', 'FAMILY', 'FAMILY_SKIP', 'FAMILY_PICK', 'PACKS', 'PACK_FLAG', 'PACK_LINK_FLAG', 'REPACK', 'REPACK_DIRECTION',
        // --- Pack C (IM7)
        'INVOICES', 'INVOICE_KIND', 'INVOICE_LINE', 'MATCH_STATE', 'MATCH_LINE', 'MATCH_WHY', 'VALUE_EVENT', 'VALUE_BASIS', 'CREDIT_STATE', 'INVOICE_FILE',
        'INVOICE_NOTICE', 'INVOICE_ERROR', 'RETURNS', 'RETURN_NOTICE', 'RETURN_ERROR',
        // CW-917 (0060): the copies of ERPNext purchase invoices (docs/decisions.md EC14)
        'ERP_COPY', 'ERP_COPY_WHY', 'ERP_COPY_STATE',
        // 0063: Settings › APIs, the keys of the APIs CW calls (docs/decisions.md AK9)
        'APIS', 'APIS_NOTICE', 'APIS_CHECK', 'APIS_ERROR',
        // Pack F (PF5-PF10)
        'QUEUE_STATE', 'QUEUES', 'RELAY_KIND', 'RELAY_REASON', 'SUSPENSE', 'CORRECTIONS', 'MODES', 'OVERSOLD', 'OVERSELL_KIND', 'OVERSELL_RESOLUTION',
        'QUEUE_NOTICE', 'QUEUE_ERROR', 'INBOX', 'ALERT',
        // 0050: landing pages (docs/decisions.md LP1-LP12)
        'LANDING', 'WEBSITE_BUG', 'LANDING_RESOLUTION',
        // CW-1145 (HY5): Store listings > Shop items not linked
        'SHOP_ITEMS', 'SHOP_ITEM_WHY',
        // 0058: a store's choice at Add product that waits for a person (docs/decisions.md SC9)
        'NEW_PRODUCTS', 'NEW_PRODUCT_WHY', 'NEW_PRODUCT_DONE',
        'ROLES_EDIT', 'ROLES_ERROR', 'REPORTS', // Pack E
        // --- Pack G (the reorder engine)
        'REORDER_ENGINE', 'REORDER_BUY_FOR', 'REORDER_ENGINE_ERROR', 'REORDER_ENGINE_NOTICE', 'REORDER_SUPPLIERS', 'REORDER_LOW', 'REORDER_LOW_SKIP',
        // --- end of Pack G
        // Pack H (0038): hand-overs, customers and their balances, the duty register.
        'HANDOVER', 'HANDOVER_NOTICE', 'HANDOVER_ERROR', 'HANDOVER_PDF', 'CUSTOMER', 'CUSTOMER_KIND', 'CUSTOMER_FIELD_ERROR', 'CUSTOMER_ERROR',
        'CUSTOMER_NOTICE', 'PRICE_SKIP', 'BALANCE', 'BALANCE_KIND', 'BALANCE_NOTICE', 'BALANCE_ERROR', 'DUTY', 'DUTY_STAMP',
        // CW-1259 (0101): take-backs, stock bought back from one of our shops (each group: its own words over the hand-over's)
        'TAKEBACK', 'TAKEBACK_NOTICE', 'TAKEBACK_ERROR', 'TAKEBACK_PDF',
        // --- Pack J (0041): goods on their way
        'ARRIVALS', 'ARRIVAL_STATE', 'RECEIVE_MODE', 'STAMP_ANSWER', 'ARRIVAL_ERROR',
        // --- Pack RB (0046): the rollback file
        'ROLLBACK_REASON', 'ROLLBACK_SET',
        // 0080 (docs/decisions.md PPF58): why a PayPal row needs a look, in staff words
        'PAYPAL_LOOK',
        // CW-1198 (0088): Profit > Dashboard
        'DASH'];

    // ------------------------------------------------------------------------------------------------------------------
    // 1.1 Products and websites

    /** channel.code => its name (a fallback only: the screens use channel.name). */
    public const SITE = ['vapeandgo' => 'Vape and Go', 'electrofag' => 'Electrofag', 'vapebig' => 'Vape Big'];

    /** The one name of each thing (plan §1.1, §1.2): what the screens call it. */
    public const THING = [
        'item' => 'warehouse product',
        'items' => 'warehouse products',
        'listing' => 'website product',
        'listings' => 'website products',
        'card' => 'product card',
        'identity' => 'product details',
        'cw_code' => 'CW number',
        'cw_code_explained' => 'CW-000123 is the product\'s number in this system.',
        'variant' => 'option number',
        'site' => 'website',
        'mint' => 'create',
        'proposal' => 'suggested match',
        'proposed_item' => 'suggested product',
        'run' => 'computer check',
        'no_proposal' => 'Not checked by the computer yet',
        'units' => '1 sale uses',
        'band' => 'How sure',
        'second' => 'second OK',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 1.8 Jobs (roles). The codes stay in the database, the server tools and the docs.

    public const ROLE = [
        'viewer' => 'Look only (matching)',
        'mapper' => 'Matcher',
        'mapping_lead' => 'Matching lead',
        'warehouse' => 'Warehouse',
        'manager' => 'Stock manager',
        'admin' => 'Admin',
        'buyer' => 'Buyer',
        'purchasing_manager' => 'Purchasing manager',
        'goods_in' => 'Goods in',
        'purchasing_desk' => 'Purchasing desk',
        'stock_controller' => 'Stock controller',
        'reviewer' => 'Reviewer',
        'accountant' => 'Accountant',
        'auditor' => 'Auditor (look only)',
        'people_manager' => 'People manager', // 0069, docs/decisions.md PM1-PM7
        'finance' => 'Finance', // 0074, docs/decisions.md PR23
        'delivery_bills' => 'Delivery bills', // 0077, docs/decisions.md DL15
        'expenses' => 'Expenses', // 0079, docs/decisions.md EX12
        'owner_view' => 'Business owner (view only)', // 0088, docs/decisions.md OV1
    ];

    /** The order jobs are named in a sentence: the jobs that check and decide first. */
    public const JOB_ORDER = ['reviewer', 'mapping_lead', 'mapper', 'buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller',
        'warehouse', 'manager', 'admin', 'people_manager', 'viewer', 'accountant', 'auditor', 'finance', 'delivery_bills', 'expenses', 'owner_view'];

    /** "This page is for <these>". */
    public const ROLE_PLURAL = [
        'viewer' => 'Look only (matching)',
        'mapper' => 'Matchers',
        'mapping_lead' => 'Matching leads',
        'warehouse' => 'Warehouse staff',
        'manager' => 'Stock managers',
        'admin' => 'Admins',
        'buyer' => 'Buyers',
        'purchasing_manager' => 'Purchasing managers',
        'goods_in' => 'Goods in staff',
        'purchasing_desk' => 'Purchasing desk staff',
        'stock_controller' => 'Stock controllers',
        'reviewer' => 'Reviewers',
        'accountant' => 'Accountants',
        'auditor' => 'Auditors',
        'people_manager' => 'People managers',
        'finance' => 'Finance staff',
        'delivery_bills' => 'Staff who upload delivery bills',
        'expenses' => 'Staff who add expenses',
        'owner_view' => 'The business owner (view only)',
    ];

    /** One line per job (People page, help). Permissions::DESCRIPTIONS keeps the short technical ones. */
    public const ROLE_HELP = [
        'viewer' => 'Can look at the matching screens. Cannot change anything.',
        'mapper' => 'Matches each website product to our warehouse product, or marks it to ignore.',
        'mapping_lead' => 'What a Matcher does, plus the second OK, the matches where clues disagree, and joining duplicates.',
        'warehouse' => 'Counts stock on the shelves (screen coming later).',
        'manager' => 'Decides if a product may keep selling when stock runs out.',
        'admin' => 'Gives staff access. Cannot do or approve any other work.',
        'buyer' => 'Suppliers, purchase orders and what to buy.',
        'purchasing_manager' => 'What a Buyer does, plus deliveries. Supplier invoices are coming later.',
        'goods_in' => 'Checks deliveries when they arrive and books them in.',
        'purchasing_desk' => 'Books in deliveries with their invoices, and hands stock to sister shops and trade customers. Supplier invoices and returns are coming later.',
        'stock_controller' => 'Product cards and barcodes now. Stock counts and corrections later.',
        'reviewer' => 'Checks and approves other people\'s work. Never their own.',
        'accountant' => 'Stock values and files for the accounts (coming later).',
        'auditor' => 'Can look at everything, including staff. Changes nothing.',
        'people_manager' => 'Adds staff, gives and takes their jobs, stops or lets them sign in and resets their sign-in. Goes with any other job, '
            . 'never with Admin. Never changes their own access.',
        'finance' => 'Sees the profit on every order: what it sold for, what it cost to buy and the margin. Changes nothing.',
        'delivery_bills' => 'Uploads the carriers\' delivery bills (DPD), loads a corrected file of a bill, and undoes an upload. Sees the bills.',
        'expenses' => 'Adds the expenses (invoices with their PDF, each for one shop) and the regular costs (rent, leases and the like), changes and '
            . 'deletes them. Sees them, not the profit.',
        'owner_view' => 'Sees the Dashboard and the Profit section only. Changes nothing. Goes alone, never with another job, and always signs in '
            . 'with the 6-digit code.',
    ];

    /** Permissions::ROLE_GROUPS label => the heading on the People form. */
    public const ROLE_GROUP = [
        'Linking' => 'Matching products',
        'Purchasing and receiving' => 'Buying and deliveries',
        'Stock' => 'Stock',
        'Review and finance' => 'Checks and accounts',
        'Admin' => 'Staff access',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 2. The navigation (Ui\Sections keeps the sections, their entries and Show choices, paths and permissions; their words are here):
    //    the standard inventory names of the approved redesign (Sidebar.dc.html, 30 Oct 2026; docs/decisions.md RD1, RD11).

    /**
     * Section key (Sections::MAP) => its name in the sidebar and the phone's top bar: the standard inventory names of the approved
     * redesign (Sidebar.dc.html, 30 Oct 2026; docs/decisions.md RD1).
     */
    public const SECTION = [
        'home' => 'Home',
        'approvals' => 'Approvals',
        'items' => 'Items',
        'inventory' => 'Inventory',
        'purchases' => 'Purchases',
        'sales' => 'Sales',
        'listings' => 'Store listings',
        'reports' => 'Reports',
        'profit' => 'Profit', // 0074 (docs/decisions.md PR23)
        'settings' => 'Settings',
    ];

    /** The phone's bottom bar (Sections::PHONE, Phone.dc.html): Home, Receive, Count, Approvals, and More (the whole sidebar). */
    public const NAV = [
        'home' => 'Home',
        'receive' => 'Receive',
        'count' => 'Count',
        'approvals' => 'Approvals',
        'more' => 'More',
    ];

    /** CW-1198 (OV9): the phone bar of a person with no Home (the business owner's job): its own entries, then NAV's More. */
    public const NAV_NO_HOME = [
        'dashboard' => 'Dashboard',
        'real' => 'Real profit',
        'products' => 'Products',
    ];

    /** Entry (and page) key => its name: the same word in the sidebar, the page title and the way back to it (RD1). */
    public const MENU = [
        'home' => 'Home',
        // Products
        'cards' => 'Items',
        'review' => 'Check a match',
        'store_products' => 'Store products',
        'by_product' => 'By item',
        'new_variants' => 'New variants',
        'pending' => 'Second approval',
        'samples' => 'Spot check',
        'duplicates' => 'Duplicates',
        'shop_items' => 'Shop items not linked', // CW-1145 (HY5)
        'barcodes' => 'Barcodes',
        // Stock
        'stock' => 'Stock on hand',
        'movements' => 'Stock history',
        'stock_in' => 'Stock in',
        'stock_out' => 'Stock out',
        'transfers' => 'Transfers',
        'adjustments' => 'Adjustments',
        'counts' => 'Stock counts',
        'doubtful' => 'Doubtful stock', // 0066 (docs/decisions.md DS1)
        'reservations' => 'Reserved stock',
        'releases' => 'Releases',
        'accounts' => 'Balance owed',
        // ---- Pack D (docs/decisions.md PD1): Sales and its three tabs (HV3: a section of its own) ----
        'sales_orders' => 'Sales orders',
        'sales_dispatch' => 'Shipments',
        'sales_returns' => 'Sales returns',
        // ---- end of pack D ----
        // Purchasing
        'reorder' => 'Reorder',
        'orders' => 'Purchase orders',
        'goods_in' => 'Goods received',
        'suppliers' => 'Suppliers',
        'sales_history' => 'Sales history',
        'receiving' => 'Goods received',
        'bench' => 'Checking',
        'incidents' => 'Issues',
        // Reports
        'stock_by_store' => 'Stock summary by store',
        'sales_by_store' => 'Sales by store',
        'low_stock' => 'Low stock',
        // ---- Pack E
        'stock_value' => 'Inventory valuation summary',
        'slow_stock' => 'Inventory aging',
        // ---- end Pack E
        'audit' => 'Audit log',
        // Approvals
        'inbox' => 'Waiting for you', // docs/decisions.md AV1
        'reviews' => 'Documents to review', // AV9: the name of its group on Waiting for you
        'documents' => 'History',
        'staff_requests' => 'Staff requests',
        // Settings
        'company' => 'Company',
        'warehouses' => 'Warehouses',
        'sites' => 'Stores',
        'people' => 'Users',
        'approvals' => 'Approval rules',
        'reasons' => 'Reasons',
        'settings' => 'Settings',
        'integrity' => 'System checks',
        // Pack B: Products and Stock
        'families' => 'Item groups',
        'multipacks' => 'Multipacks',
        'packs' => 'Pack items',
        'pack_links' => 'Pack links',
        'repack' => 'Repack',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices' => 'Purchase invoices',
        'returns' => 'Purchase returns',
        // Pack H (0038): Stock > Hand-overs.
        'handovers' => 'Trade sales',
        'customers' => 'Customers',
        // Profit (0074, docs/decisions.md PR23-PR28)
        'profit_dashboard' => 'Dashboard', // CW-1198 (0088, OV9)
        'profit_summary' => 'Profit summary',
        'profit_periods' => 'Profit by day',
        'profit_breakdown' => 'Profit by product',
        'profit_orders' => 'Profit by order',
        'profit_swaps' => 'Swap links to look at', // the swap release (docs/decisions.md SW7)
        'profit_no_cost' => 'No buying price',
        // 0077 (docs/decisions.md DL23): the carriers' bills
        'profit_delivery' => 'Delivery bills',
        // 0079 (docs/decisions.md EX13-EX15): the real profit, the expenses, the regular costs
        'profit_real' => 'Real profit',
        'profit_expenses' => 'Expenses',
        'profit_regular' => 'Regular costs',
        'profit_card_fees' => 'Card fees', // CW-1174 (0084, docs/decisions.md GPF12): Global Payments' card fees
        'profit_paypal' => 'PayPal to look at', // CW-1177 (0096, docs/decisions.md PPF82): the PayPal rows CW flags, closed by a person
    ];

    /** A Show choice: Sections::MAP `key` of a page in an entry of two or more pages => its name in the page's Show (RD2). */
    public const SEGMENT = [
        'expense_types' => 'Expense types', // 0079 (docs/decisions.md EX10)
        'own_items' => 'Own items', // CW-1153 (0083; docs/decisions.md VB4)
        'adjustments_all' => 'All kinds', // Adjustments' first Show choice (DG1)
        'review' => 'To review',
        'samples' => 'Spot check',
        'pending' => 'Second approval',
        'reorder' => 'Suggestions',
        'brands' => 'Brands',
        'anomalies' => 'Anomalies',
        'sales_history' => 'Sales history',
        'receiving' => 'To receive',
        'bench' => 'Checking',
        'incidents' => 'Issues',
        'settings' => 'Rules and numbers',
        'series' => 'Numbering',
        'integrity' => 'System checks',
        // Stock > Counts (pack A2a)
        'counts' => 'Items to count',
        'count_sheets' => 'Count sheets',
        'count_differences' => 'Differences',
        'count_today' => 'Count today', // the swap release (docs/decisions.md SW18)
        // Inventory › Doubtful stock (0066, docs/decisions.md DS1)
        'doubtful' => 'To check',
        'doubtful_checked' => 'Checked',
        'transfers' => 'Transfers',
        'releases' => 'Releases',
        'accounts' => 'Balance owed',
        // Pack B: Products › Multipacks
        'packs' => 'Pack items',
        'pack_links' => 'Pack links',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices' => 'Invoices',
        'to_match' => 'To match',
        'not_invoiced' => 'Delivered, no invoice yet',
        'credit_notes' => 'Credit notes',
        'timed' => 'Timed', // pack J (PJ10)
        'from_erpnext' => 'From ERPNext', // CW-917 (EC14)
        'arriving' => 'Arriving', // pack J (PJ14)
        // Approvals › From the stores (pack F, PF5)
        'queue_suspense' => 'Lines to place',
        'queue_corrections' => 'ERPNext corrections',
        'queue_modes' => 'Mode changes',
        'queue_oversold' => 'Oversold',
        'queue_landing' => 'Website bugs', // 0050 (LP8)
        'queue_new_products' => 'New products', // 0058 (SC9)
        // --- Pack G (Purchasing › Reorder) ---
        'reorder_suppliers' => 'Suppliers',
        'low_stock_levels' => 'Low-stock warnings',
        // --- end of Pack G
        // Pack H (0038): Stock > Hand-overs, and the duty register in Purchasing > Goods in.
        'handovers' => 'Trade sales',
        'takebacks' => 'Take back', // CW-1259 (0101, PH22): stock bought back from one of our shops
        'handover_customers' => 'Customers',
        'handover_balances' => 'Balances',
        'duty' => 'Duty register',
        // The redesign's entries (RD2): Items, Adjustments, Approvals and Settings as one Show each.
        'cards' => 'All items',
        'by_hand' => 'Made by hand',
        'adjustments' => 'Corrections',
        'stock_in' => 'Stock in',
        'stock_out' => 'Stock out',
        'returns' => 'Returns to suppliers',
        'inbox' => 'Waiting for you',
        'reviews' => 'Documents to review',
        'documents' => 'History',
        'staff_requests' => 'Staff requests',
        'company' => 'Company',
        'warehouses' => 'Warehouses',
        'sites' => 'Stores',
        'apis' => 'APIs', // 0063 (AK9)
        'people' => 'Users',
        'access' => 'Roles and permissions',
        'approvals' => 'Approval rules',
        'reasons' => 'Reasons',
        'audit' => 'Audit log',
    ];

    /** A page's create button (Sections::MAP `new`): a verb that names the result. */
    public const NEW = [
        // 0079 (docs/decisions.md EX13, EX14, EX10)
        'profit_expenses' => 'Add expense',
        'profit_regular' => 'Add regular cost',
        'expense_types' => 'New expense type',
        'own_items' => 'Add an own item', // CW-1153 (VB4)
        'orders' => 'New purchase order',
        'receiving' => 'New delivery',
        'suppliers' => 'New supplier',
        'people' => 'New user',
        'warehouses' => 'New warehouse',
        'reasons' => 'New reason',
        'stock_in' => 'New stock in',
        'stock_out' => 'New stock out',
        'transfers' => 'New transfer',
        'releases' => 'New release',
        'adjustments' => 'New adjustment',
        'counts' => 'New count sheet',
        // Pack B
        'add_item' => 'New item', // the Items page's "+ New item" (Items.dc.html; RD1)
        'families' => 'New family',
        'packs' => 'New pack item',
        'repack' => 'New repack',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices' => 'New supplier invoice',
        'credit_notes' => 'New credit note',
        'returns' => 'New return to a supplier',
        // Pack H (0038).
        'handovers' => 'New hand-over',
        'takebacks' => 'Take stock back', // CW-1259
        'handover_customers' => 'New customer',
    ];

    /** One line on what each entry is for: under a specialist page's name in the header's More (RD6). */
    public const MENU_HELP = [
        'home' => 'What is waiting for you today.',
        'cards' => 'Every item with its legal details and barcodes, and the items made by hand.',
        'store_products' => 'Every product of one store, and whether it is matched, suggested, not matched or ignored.',
        'by_product' => 'Every warehouse item, and the variant it is matched to on each store.',
        'new_variants' => 'The variants each store added lately, and creating them as new items.',
        'duplicates' => 'Vape and Go pages that may be the same product.',
        'shop_items' => 'Hayati Vapes items on paid orders that the warehouse system could not link, so no stock is held for them.',
        'barcodes' => 'Barcodes the computer could not place.',
        'stock' => 'What is in each warehouse now.',
        'movements' => 'Every change to the stock, newest first.',
        'stock_in' => 'Stock that comes in without a supplier delivery: opening stock, found stock, a trade customer\'s return.',
        'stock_out' => 'Stock that goes out without a website sale: samples, staff use, trade sales, repairs.',
        'transfers' => 'Stock moved between warehouses or places, and what we owe another account.',
        'adjustments' => 'Every change of the stock figure outside a sale or a delivery: corrections, stock in, stock out, releases.',
        'counts' => 'Count the shelves: what to count next, the count sheets, and the count differences to check.',
        'doubtful' => 'Items whose stock figure is in doubt: check each one on the shelf and clear it.',
        'reservations' => 'The stock kept for each store\'s orders: in a checkout, paid and waiting to ship, freed, or run out of time.',
        // Pack D (docs/decisions.md PD1): the three tabs of Sales (HV3)
        'sales_orders' => 'Every order of each store, newest first, with what became of it.',
        'sales_dispatch' => 'Paid orders that are not sent yet, and what was sent today and this week.',
        'sales_returns' => 'Units the customers sent back, and units cancelled before they were sent.',
        'reorder' => 'What to buy now, worked out from sales.',
        'orders' => 'The orders we send to suppliers.',
        'goods_in' => 'Book in each delivery against its supplier invoice, check it, and deal with what was wrong.',
        'review' => 'One store product at a time: is it the same item?',
        'pending' => 'Matches another lead made, waiting for your second OK.',
        'samples' => 'A sample of the matches to check by hand.',
        'suppliers' => 'The companies we buy from.',
        // ---- Pack E
        'stock_by_store' => 'What each store can sell now, product by product.',
        'sales_by_store' => 'Orders and units each store sold, day by day.',
        // Profit (0074, docs/decisions.md PR23-PR28)
        'profit_dashboard' => 'Sales, real profit and orders of a shop at a glance, against the days before.',
        'profit_summary' => 'What the goods sold for, what they cost to buy, and the margin: today, this week, this month.',
        'profit_periods' => 'The profit day by day, week by week or month by month.',
        'profit_breakdown' => 'The profit by shop, product, brand or supplier, the biggest first.',
        'profit_orders' => 'Every order with its profit and margin, the lowest margin first if you want.',
        'profit_swaps' => 'Swaps the shops sent that are not counted yet, and what is missing for each.', // SW7
        'profit_no_cost' => 'Products sold with no buying price: their profit is not known yet.',
        'profit_delivery' => 'The carriers\' bills (DPD): what each parcel cost, put on its order.',
        'profit_real' => 'Each shop\'s profit after delivery, expenses and regular costs, for the days you choose.',
        'profit_expenses' => 'The invoices you add for each shop, with their PDF, month by month.',
        'profit_regular' => 'Costs with no invoice that go out every week, month or year, shared out per day.',
        'profit_card_fees' => 'Global Payments\' card fees: estimated on every card order, replaced by each month\'s invoice.',
        'profit_paypal' => 'PayPal payments CW could not work out; those that went out with no fee can be closed here.', // CW-1177 (PPF82)
        'low_stock' => 'Products a store can sell only a few of, or none.',
        'stock_value' => 'What the stock is worth at its average cost, by product, brand and warehouse.',
        'slow_stock' => 'Products in stock that have not sold for a long time.',
        // ---- end Pack E
        'audit' => 'Everything that was changed, by whom and when.',
        'inbox' => 'Everything that waits for your answer, one record at a time.', // AV1
        'reviews' => 'Other people\'s work that needs your OK or your check.',
        'documents' => 'Every final record, by number.',
        'staff_requests' => 'Changes of staff access that wait for your OK.',
        'company' => 'Our name and addresses, printed on every purchase order.',
        'warehouses' => 'Where stock is kept, whose it is, and what the websites sell from.',
        'sites' => 'How each website\'s link with the warehouse is doing.',
        'people' => 'Who can use this system and what they may do.',
        'approvals' => 'Which work waits for a second person, and the limits.',
        'reasons' => 'The reasons people choose when stock goes up or down outside a sale.',
        // Pack B
        'families' => 'Group items into families: all the flavours or strengths of one product.',
        'multipacks' => 'Sealed multipacks kept in stock as packs, and the variants that sell several units a sale.',
        'repack' => 'Break sealed packs into singles, or make packs from singles.',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices' => 'Supplier invoices checked against the order and the delivery, the deliveries not invoiced yet, and credit notes.',
        'returns' => 'Goods sent back to a supplier, each one our claim for a credit, and the supplier\'s credit notes.',
        // Pack H (0038).
        'handovers' => 'Stock handed to sister shops, our shop units and trade customers, with prices and an invoice.',
        'customers' => 'The trade customers, their prices, and what each owes us.',
        'settings' => 'Company, warehouses, stores, APIs, users, rules, numbering, checks and the audit log.',
    ];


    /** Badge name (Context::badges) => the words a screen reader hears after the number ("3 waiting for your second OK"). */
    public const BADGE = [
        'linking_pending' => 'waiting for your second OK',
        'linking_duplicates' => 'waiting for you to decide',
        'reviews_open' => 'waiting for you',
        'approvals_inbox' => 'records waiting for your answer', // AV10
        'barcodes_open' => 'barcodes for you to check',
        'incidents_open' => 'issues still open',
        'stock_in_open' => 'stock in records waiting for your check or OK',
        'stock_out_open' => 'stock out records waiting for your check or OK',
        'transfers_open' => 'transfers waiting for your check or OK',
        'releases_open' => 'releases waiting for your check or OK',
        'adjustments_open' => 'adjustments waiting for your check or OK',
        'counts_open' => 'count differences waiting for your answer',
        'stock_doubt' => 'doubtful items to check on the shelf', // 0066 (DS1)
        'count_today' => 'items not found on the shelf, to count', // the swap release (SW18)
        // A sidebar section's count: everything in it that waits for this person.
        'section' => 'waiting for you',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices_to_match' => 'invoices that do not match, waiting for you',
        'arrivals_late' => 'deliveries late on their way', // pack J
        'invoices_timed_failed' => 'timed invoices that could not be made final', // pack J
        // Pack F (PF5): Approvals › From the stores, only for the people who may answer.
        'queue_suspense' => 'lines waiting for an item',
        'queue_corrections' => 'ERPNext corrections waiting for your answer',
        'queue_modes' => 'mode changes waiting for your answer',
        'queue_oversold' => 'oversold orders not handled yet',
        'queue_landing' => 'orders for landing pages not handled yet', // 0050 (LP8)
        'queue_new_products' => 'new products waiting for your answer', // 0058 (SC9)
    ];

    /** Permissions::COMING_LATER key => words for Home's "Coming later" line (no phase codes, no dates). */
    public const COMING_LATER = [
        'invoices' => 'supplier invoices',
        'returns' => 'returns to suppliers',
        'trade' => 'trade sales',
        'values' => 'stock values for the accounts',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 4. Page titles and intros: one sentence pair at the top of every page ([what it is, what to do])

    /** Page key => title, where it is not the menu name. */
    public const PAGE_TITLE = [
        'expense_types' => 'Expense types', // 0079 (docs/decisions.md EX10)
        'own_items' => 'Own items', // CW-1153 (0083; docs/decisions.md VB4)
        'count_differences' => 'Count differences to check',
        'count_today' => 'Count today', // the swap release (SW18)
        'count_before' => 'Before it is final',
        'login' => 'Sign in',
        'password' => 'Change password',
        'search' => 'Find a product',
        'reasons' => 'Reasons',
        'series' => 'Numbering',
        'reviews' => 'Documents to review',
        'pending' => 'Second approval',
        'samples' => 'Spot checks',
        'item' => 'Warehouse product',
        'card_import' => 'Change many product cards',
        'company_edit' => 'Change the company details',
        'supplier_new' => 'New supplier',
        'reorder_brands' => 'Brands',
        'reorder_anomalies' => 'Anomalies',
        // --- Pack G
        'reorder_suppliers' => 'Suppliers: spare days',
        'reorder_low_stock' => 'Low-stock warnings',
        // --- end of Pack G
        'access' => 'Roles and permissions',
        'apis' => 'APIs', // 0063 (AK9)
        'enrol' => 'Set up my sign-in',
        'staff_requests' => 'Staff requests',
        'new_code' => 'Your own sign-in code',
        // Pack B
        'item_new' => 'Add an item',
        'packs' => 'Pack items',
        'pack_links' => 'Pack links',
        // ---- Pack E
        'permission' => 'Who can do this',
        // ---- end Pack E
    ];

    /**
     * Page key => [what the page is, what to do]. For a person who can only look, intro() swaps the second half for
     * "You can look; <who> change this."
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const PAGE_INTRO = [
        'login' => ['Sign in to the Vape and Go stock system.', 'Use your e-mail, your password and the 6-digit code from the code app on your phone.'],
        // While 2-step verification is switched off for a while (auth.totp_off_until, TF4).
        'login_no_code' => ['Sign in to the Vape and Go stock system.', 'Use your e-mail and your password.'],
        'password' => ['Choose a new password of at least 12 characters.', 'You stay signed in here.'],
        'queue_Key' => ['Same barcode, or copied from the other website, and the AI agrees.', 'Check the names, then press Yes. A few seconds each.'],
        'mapping_overview' => ['How far each store is with matching, by how sure the computer is.', 'Choose a store, then press Review on a list.'],
        'store_products' => ['Every website product of one store, and its match.', 'Choose a store. Tick products to ignore them or send them back; open one to change it.'],
        'by_product' => ['Every warehouse item and the variant it is matched to on each store.',
            'Where a store is missing, press "Match…" and choose its variant. To answer many suggestions at once, tick the items and use the bar.'],
        'simple_match' => ['Find a warehouse product, choose its product on each website, then press Apply.', ''],
        'by_item_preview' => ['Nothing is saved yet: this is what will happen to each variant.',
            'Read the lines, then press the button at the bottom, or go back.'],
        'by_item_result' => ['What happened to each variant of this action.', 'Open a skipped one to decide it by hand.'],
        'store_new_preview' => ['Nothing is saved yet: this is the new warehouse product each ticked product would get.',
            'Read the lines, then press the button at the bottom, or go back.'],
        'by_product_map' => ['Which variant of this store is this warehouse item?',
            'Press Choose on it. The next page shows the two side by side, and you say yes there.'],
        'new_variants' => ['The variants one store added lately, newest first, and what each one is.',
            'Tick the ones marked New and press "Create as new items", or open one to decide it by hand.'],
        'bulk_confirm' => ['This changes many website products at once.', 'Check the list below. Nothing is saved until you press the red button.'],
        'bulk_result' => ['What happened to each website product you ticked.', 'Open a skipped one to decide it by hand.'],
        // (the computer, not "the AI": most of these were found by the check on arrival, by a barcode or a copied web address, and their
        // rows say no AI has looked at them; review of 21 Oct 2026, docs/decisions.md SX4)
        'queue_Check' => ['The computer found a likely product, but no barcode proves it, or a small detail differs.', 'Compare them before you say yes.'],
        'queue_New item' => ['Nothing in the warehouse list is this product.', 'Make sure it is not there under another name, then create a new product.'],
        'queue_Can\'t tell' => ['The AI could not choose, for example the name does not say 10mg or 20mg.', 'Pick the product yourself.'],
        'queue_Conflict' => ['The clues point to different products.', 'Only a matching lead decides these.'],
        'queue_Manual' => ['The websites use different names for the same range.', 'Open each one and pick the product with the same flavour.'],
        'pending' => ['Some matches need a second person: a matching lead who did not make them.', 'Check each one, then approve it (it goes live) or cancel it (take it back).'],
        'listing' => ['Is this website product the same as the suggested warehouse product?', 'Compare them, then choose.'],
        // The same page when there is nothing for this person to choose (R2 review, 7 Oct): matched already, or another lead's spot check.
        'listing_matched' => ['This website product is matched to a warehouse product.', 'Check the match. The box "Is this the same product?" says what you can do.'],
        'listing_spot' => ['This website product is in a spot check.', 'You can look; only the spot check\'s owner decides it.'],
        'samples' => ['Random strong matches that one matching lead checks.', 'If all of them are right, the rest are confirmed together.'],
        'sample' => ['One spot check of random strong matches.', 'Open each one and say yes only if it is right. The button below opens the next one.'],
        'duplicates' => ['Vape and Go pages that may be the same product.', 'A matching lead decides: same product (join them) or different (keep them apart).'],
        'duplicate_group' => ['Pages that may sell the same product.', 'Compare them. If they are the same product, join them so they share one stock figure. If not, keep them apart.'],
        'search' => ['Find a warehouse product or a website product.', 'Type a product name, scan a barcode, or type a CW number.'],
        'item' => ['Everything about one warehouse product: its details, the website products that sell it, its stock and recent stock changes.', ''],
        'cards' => ['Every warehouse product, the stock it holds and the websites it is connected to.', 'Its legal and buying details are on its own page.'],
        'card_import' => ['Change many product cards at once.', 'Download the list, edit it in Excel, then import it here. Nothing is saved until you choose "Save the changes".'],
        'card_form' => ['The legal and buying details of one product.', 'Fill them in, then press Confirm when they are right.'],
        'barcodes' => ['Barcodes the computer could not place.', 'Decide which product (single or pack) each one belongs to.'],
        'reviews' => ['Other people\'s work that needs your OK or your check.', 'Do the top list first: nothing happens until you say yes.'],
        'inbox' => ['Everything that waits for your answer.', 'Open one, answer it, and the next one opens.'], // AV1
        'documents' => ['Every final record (today: purchase orders and their cancellations), newest first.', ''],
        'document' => ['The permanent record of one document and its checks.', 'To change an order, open it under Purchasing.'],
        'reorder' => ['What to buy now, worked out from recent website sales (unusual days left out), delivery times, and the stock you have and have ordered.',
            'It is only a suggestion: tick what you want, change the packs if needed, press "Create draft orders", then check each draft.'],
        'reorder_item' => ['Why the list suggests this amount.', 'Buyers can change this product\'s settings below.'],
        'reorder_brands' => ['Make the list buy more or less of a whole brand.', ''],
        'reorder_anomalies' => ['Days with unusual sales (for example stockpiling before the duty) that should be left out when CW works out what to buy.', ''],
        // --- Pack G
        'reorder_suppliers' => ['Spare days of stock for the products each supplier is the main supplier of.',
            'Press "Change" next to a supplier to set its spare days.'],
        'reorder_low_stock' => ['The low-stock warning each website shows, kept by CW for each product.',
            'Tick products, then use their safety stock, or let each website keep its own figure.'],
        // --- end of Pack G
        'sales_history' => ['Daily website sales that Reorder uses: CW\'s own record of each shop\'s orders, added up every night, and the sales '
            . self::ASK . ' loaded from the websites for the days before.',
            'If a website product is not matched to a warehouse product, its sales are not used: the list below shows the biggest ones.'],
        'orders' => ['Every order to a supplier.', 'Press "New purchase order" to start one, or open one to see where it is.'],
        'order_new' => ['A new order to a supplier.', ''], // PO on one page (docs/decisions.md PX1)
        'invoice_new' => ['A new invoice from a supplier.', ''], // the supplier invoice on one page (docs/decisions.md PV)
        'order_draft' => ['A new order, not confirmed yet.', 'Over the approval limit, a reviewer OKs it first.'], // correction f
        // Pack PO (PO4): the step "Add a new item" of the order editor.
        'order' => ['One order: what was ordered, where it is now, and what to do next.', ''],
        'suppliers' => ['The companies we buy from.', 'A new supplier needs a reviewer\'s OK before you can order from it.'],
        'supplier_form' => ['A supplier\'s details.', 'Fill them in, save them as a draft, then ask a reviewer to approve the supplier.'],
        'supplier' => ['Can we order from this supplier, what waits for a reviewer, its products and its recent orders.', ''],
        'supplier_items' => ['What we buy from this supplier, in which pack and at what price.', ''],
        'supplier_item_form' => ['Add a product this supplier sells.', 'Find our product, then type the supplier\'s code, pack size and price.'],
        'supplier_item' => ['One product as this supplier sells it: pack, price history and whether this is its main supplier.', ''],
        // Only the legal name and the registered address are needed (the owner, 18 Nov 2026; docs/decisions.md CQ5).
        'company' => ['Our name, numbers and addresses as printed on every purchase order.',
            'A reviewer fills them in and confirms them. Only the legal name and the registered address are needed; the rest can be added later and then shows.'],
        'company_edit' => ['Type or correct our details, then save. Only the legal name and the registered address are needed.',
            'Then press "These details are correct" on the next page.'],
        'settings' => ['How the system is set up.', 'Open a setting to change it. Say why each time: every change is kept with who, when and why.'],
        'setting' => ['One setting: what it does, its value now, and every change.', 'Type the new value, say why, then save it.'],
        'approvals' => ['Which work waits for a second person, and which a reviewer checks afterwards.',
            'Switch a rule on or off, or change its limit. Say why each time.'],
        'reason' => ['One reason for a stock change, and every change to it.', 'Rename it, or switch it off or on again.'],
        'warehouses' => ['Where stock is kept, whose stock it is, and which warehouses the websites sell from.',
            'Open a warehouse to rename it, switch it off, or add the places inside it.'],
        'warehouse' => ['One warehouse: its stock, whose it is, and the places inside it.', 'Change it with the boxes below. Say why each time.'],
        'sites' => ['Each website and how its link with the warehouse is doing.', 'Changes are made on the server by ' . self::ASK . ', with the owner\'s OK.'],
        'apis' => ['The keys CW uses to read other systems, such as ERPNext.', 'Type the address, the key and the secret, then press Save.'], // 0063 (AK9)
        'integrity' => ['Every night the system checks that its stock figures and records agree with each other.',
            'If a check finds a problem, tell ' . self::ASK . ' the same day.'],
        'audit' => ['Everything that was changed in this system, by whom and when.', 'Search by person, day, record or what was done. Nothing here can be changed.'],
        'access' => ['What each job may do in this system.', 'Admins give people their jobs on the Users page.'],
        'enrol' => ['Set up your own sign-in.', 'Use your e-mail, the set-up code on your sheet and the 6-digit code from the code app on your phone.'],
        'new_code' => ['This code is for you only.', 'Scan it with the code app on your phone, then type its 6 numbers to finish.'],
        'staff_sheet' => ['Give this sheet to the person now. It is shown only once.', 'They use it once; then their own page gives them a code nobody else sees.'],
        'staff_requests' => ['Changes of staff access that wait for your OK.', 'Check each one, then say OK or Not OK.'],
        'reasons' => ['The reasons people choose when stock goes up or down outside a sale.', ''],
        'series' => ['Each kind of record has its own numbers (PO-000001, PO-000002 …), with no gaps.', ''],
        'people' => ['Everyone who can use this system and what they may do.', 'Tap a name to change their access.'],
        'person' => ['What this person may do, and their history.', 'Tick their jobs and press Save, or stop them signing in.'],
        'receiving' => ['Each delivery from a supplier, booked in against its supplier invoice.', 'Receive an order when it arrives, or open a delivery to check it.'],
        // Goods in on one page (GV12): one plain sentence each.
        'receipt_draft' => ['One delivery: check each line, attach the supplier\'s invoice, then book it in.', ''],
        'receipt_other' => ['A delivery not booked in yet: anyone who receives goods checks each line, then books it in.', ''],
        'receipt_new' => ['One delivery for each supplier invoice: choose its order, or only the supplier.', ''],
        'receipt' => ['One delivery: what arrived, where it went, and who checked it.', ''],
        'bench' => ['Every delivery not booked in yet, the earliest first, with how far its check got.', 'Open one and check each line.'],
        'receipt_bench' => ['Check this delivery against its paperwork, one product at a time.',
            'For each line: is the UK duty stamp on the pack, and did anything arrive short, extra, damaged, wrong or without a stamp? Then press "Save the check".'],
        'stock' => ['What is in each warehouse now, product by product.', 'Choose a warehouse or find a product. Open a product to see every change to its stock.'],
        'movements' => ['Every change to the stock, newest first: what changed, where, by whom and why.',
            'Choose a warehouse, a kind of change or a product to narrow the list.'],
        'stock_in' => ['Stock that comes in without a supplier delivery, one record each time.', 'Start a stock in, add the products, then make it final.'],
        'stock_out' => ['Stock that goes out without a website sale, one record each time.', 'Start a stock out, add the products, then make it final.'],
        'adjustments' => ['Corrections and write-offs of the stock figure, each line with its reason.', 'Start an adjustment, add the products, then make it final.'],
        'transfers' => ['Stock moved between our warehouses, or between two places of one warehouse.', 'Start a transfer, add the products, then make it final.'],
        'releases' => ['Another account\'s stock invoiced to us and moved into our warehouse.', 'Start a release from their invoice, add the products and prices, then make it final.'],
        'accounts' => ['What another account\'s room holds, what was released this month, and what we owe that account.',
            'Record each payment to the account here.'],
        'stock_op' => ['One stock record: its products, what it booked and its history.', ''],
        // Stock > Counts (pack A2a): "count" alone is not said here (ReceivingWordsTest: a shelf count, stock counts).
        'counts' => ['The plan of shelf counts at one warehouse, and what is due next.', 'Tick items, or take the next ones of the plan, and open a sheet for the shelf count.'],
        'count_sheets' => ['Every sheet of a shelf count: open, final, cancelled or stopped.', 'Open one to go on with it, or to see what it booked.'],
        'count_differences' => ['Shelf counts whose difference is above the limits, and stock counts the system asks someone to look at.',
            'Accept each one with a note, or reject it to put the old figure back.'],
        'count_sheet_open' => ['An open sheet of a shelf count: nothing is booked until you make it final.',
            'Scan or find each item, enter how many are on the shelf and press Enter, then "Save and review".'],
        'count_sheet' => ['One shelf count record: what was found on the shelf, what it booked, and what became of each difference.', ''],
        // Inventory › Counts › Count today (the swap release, docs/decisions.md SW18)
        'count_today' => ['Items a packer did not find on the shelf while CW had them, and items CW holds below zero now. They stay on sale.',
            'Make a shelf count of each item: its line goes from this list by itself. Or clear it with a note.'],
        // Inventory › Doubtful stock (0066, docs/decisions.md DS1)
        'doubtful' => ['Items whose stock figure is in doubt, one store at a time: the shop and CW differ, or CW holds them below zero.',
            'Look on the shelf, type how many are there and save: it is booked as a shelf count.'],
        'doubtful_checked' => ['The doubtful items already checked: who, when, what was on the shelf and what it changed.', ''],
        'count_before' => ['What making this sheet final would do, the biggest difference first.', 'Answer the marked lines, then make it final.'],
        'reservations' => ['The stock CW keeps for each order of a store until it is sent, freed or runs out of time, newest first.',
            'Choose a store or a state, or search for a store\'s order reference, a product name or a CW number. You can only look: the stores and CW change these.'],
        'reservation' => ['One order of a store: the stock CW keeps for it, and what happened to that stock.', ''],
        // ---- Pack D (docs/decisions.md PD1-PD8) ----
        'sales_orders' => ['Every order of each store, newest first, with what became of it.',
            'Choose a store, the days, a state or how it came in. You can only look: the stores change their orders.'],
        'sales_order' => ['One order of a store: each unit sold, its warehouse item, and every stock change CW booked for it.', ''],
        'sales_dispatch' => ['Paid orders that are not sent yet, oldest first, and what was sent today and this week.',
            'An order waiting longer than the hours set on the Settings page is late. You can only look: the stores send orders.'],
        'sales_returns' => ['Units the customers sent back, and units cancelled before they were sent, newest order first.',
            'The store\'s own return page puts them back in stock. A cancel that could not go back on sale waits in a check room for a recount.'],
        // ---- end of pack D ----
        'incidents' => ['Problems found when deliveries were checked, once they are booked in: short, extra, damaged, the wrong product, or no duty stamp.',
            'Close each one with what was done, for example a credit asked for or the goods sent back.'],
        // Pack B
        'item_new' => ['Make a warehouse item that no store sells yet: stock that arrives before its web page, or trade-only or sister-only stock.',
            'Type its name and what you know, then press "Add the item". The rest can be added on its page later.'],
        'items_by_hand' => ['The items made on Add Item, newest first.', ''],
        'families' => ['Families group items: all the flavours or strengths of one product.', 'Open a family to put items in it or take them out.'],
        'family' => ['One family and the items in it.', 'Paste CW numbers or barcodes to put items in it, or tick items to take them out.'],
        'packs' => ['Sealed multipacks kept in stock as packs, each with the single item it holds and how many.',
            'Define a pack item, then book repacks on Stock › Repack. Check the lines that say something.'],
        'pack_links' => ['Every variant matched with more than 1 unit a sale, and what the pack items say of it.', 'Open a variant to change its match.'],
        'repack' => ['Break sealed packs into singles, or make packs from singles, with one record each time.',
            'Choose the pack item, which way and how many packs, then book it.'],
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices' => ['The invoices of our suppliers, each checked against the order and the delivery.',
            'Press "New supplier invoice" to book one, or open one to see it.'],
        'credit_notes' => ['The credit notes our suppliers sent us.', 'Book one from the return it answers, or from the invoice it reduces.'],
        'to_match' => ['Final invoices that do not match their order or delivery, oldest first.',
            'Open one, see which line is off, then ask the supplier for a credit note or accept the difference with a reason.'],
        'not_invoiced' => ['Deliveries booked in that wait for their supplier invoice, newest first.', 'Press "Book its invoice", type the totals from the paper, and make it final.'],
        // pack J (PJ10, PJ14)
        'timed' => ['Draft invoices waiting for the time a person set: each becomes final by itself then.', 'Those that could not be made final come first: open one, put it right, set its time again.'],
        // CW-917 (EC14)
        'from_erpnext' => ['The purchase invoices CW copies from ERPNext. A copy keeps the supplier and the prices, and never adds stock.',
            'The ones that wait say why: put the cause right, and the next run copies them.'],
        'arriving' => ['The goods of final supplier invoices that have not arrived yet, oldest first.', 'When a delivery comes, press "Receive" on its invoice, check it, then book it in.'],
        'returns' => ['Goods sent back to suppliers. Each return takes the stock out and is our claim for a credit (a debit note).',
            'Start one from a delivery\'s damaged or unstamped goods, or by hand.'],
        'supplier_invoice' => ['A supplier\'s paper as it was booked: what it bills, and how it matches the order and the delivery.',
            'While it is a draft, check the lines against the paper, type the totals, then make it final.'],
        'supplier_invoice_final' => ['A supplier\'s paper as it was booked: what it bills, and how it matches the order and the delivery.',
            'It is final and is not changed any more: below, how it matches and what credits it.'],
        'supplier_credit_note' => ['A supplier\'s credit note as it was booked: what it takes off an invoice or answers of our claim.',
            'While it is a draft, check the lines against the paper, type the totals, then make it final.'],
        'supplier_credit_note_final' => ['A supplier\'s credit note as it was booked: what it takes off an invoice or answers of our claim.',
            'It is final and is not changed any more.'],
        'supplier_paper_reversal' => ['The cancellation of a supplier\'s invoice or credit note.', 'It undoes the record it cancels, and is not changed any more.'],
        'supplier_paper_reversal_pending' => ['The cancellation of a supplier\'s invoice or credit note.',
            'It changes nothing until it is final: until then the record it would cancel stands.'],
        'supplier_return' => ['Goods going back to a supplier, and what we claim for them.', 'While it is a draft, check the lines, then make it final: the stock goes out.'],
        // A claim without goods (what did not come, pack J): nothing leaves the stock.
        'supplier_return_claim' => ['What we claim from a supplier without sending goods back: goods that did not come, or an overcharge.',
            'While it is a draft, check the claim, then make it final: nothing leaves the stock, the claim is our debit note.'],
        'supplier_return_final' => ['Goods going back to a supplier, and what we claim for them.', 'It is final: the supplier answers it with a credit note.'],
        'supplier_return_claim_final' => ['What we claim from a supplier without sending goods back: goods that did not come, or an overcharge.',
            'It is final: the supplier answers it with a credit note.'],
        'supplier_return_reversal' => ['The cancellation of a return to a supplier.', 'It withdraws the return\'s claim; any goods the return took out are back in stock.'],
        'supplier_return_reversal_pending' => ['The cancellation of a return to a supplier.',
            'It changes nothing until it is final: until then the return, its claim and its stock stand.'],
        // Pack F (docs/decisions.md PF6-PF9): Approvals › From the stores.
        'queue_suspense' => ['Lines of ERPNext deliveries, supplier returns, sales and corrections that the warehouse system could not match to an item.',
            'Type the item\'s code and place the line, or close it with a note when there is nothing to book.'],
        'queue_corrections' => ['Stock figures someone set in ERPNext. Nothing is booked until a person confirms one.',
            'Read what confirming would book, then confirm it or close it, each with a note.'],
        'queue_modes' => ['Selling-mode changes made in ERPNext that differ from what the warehouse system has.',
            'Accept a change, or keep what the warehouse system has, each with a note.'],
        'queue_oversold' => ['Paid orders the warehouse did not have the stock for.',
            'Sort each one out with the customer, add notes as you go, then mark it handled.'],
        'queue_landing' => ['Orders a website took for a landing page. A landing page is not a product, so each one is a website bug. No stock moved for it.',
            'Fix each order by hand with the customer, then mark it handled with a note.'],
        // 0058 (docs/decisions.md SC9): a store's choice at Add product the warehouse did not follow alone.
        'queue_new_products' => ['A store added a product that may already be in the warehouse, or that the warehouse could not follow. Nothing was made for it yet.',
            'Say if it is the same product, a new item, or not stock. A pack is said on the variant\'s own page.'],
        // ---- Pack E
        'stock_by_store' => ['What each store can sell now, from the warehouse it sells from.', 'Choose a store. Open a product to see every change to its stock.'],
        'sales_by_store' => ['Orders and units each store sold, day by day.', 'Choose the days. The figures come from the orders the stores send to CW.'],
        // Profit (0074, docs/decisions.md PR23-PR28)
        'profit_dashboard' => ['Sales, real profit, margin and orders of the shop and days you pick, against the days before.', 'Every figure opens the Profit page behind it.'],
        'profit_summary' => ['What the goods sold for, what they cost to buy, and the margin.', ''],
        'profit_periods' => ['The profit day by day, week by week or month by month.', ''],
        'profit_breakdown' => ['The profit by shop, product, brand or supplier.', ''],
        'profit_orders' => ['Every paid order with its profit and margin.', ''],
        'profit_swaps' => ['Swaps a shop sent (an item sent in place of one not found on the shelf) that are not in the figures yet: no figure moves for them.',
            'Each says what is missing. Most settle by themselves when the shop sends the order again.'],
        'profit_order' => ['One order: every line with its sale, its buying cost and its margin.', ''],
        'profit_no_cost' => ['Products sold with no buying price.', ''],
        'profit_delivery' => ['The carriers\' bills CW has read, the newest first.', ''],
        'profit_delivery_bill' => ['One bill: where each of its lines went, and how they add up to its total.', ''],
        // 0079 (docs/decisions.md EX13-EX15)
        'profit_real' => ['Each shop\'s profit after delivery, payment fees, expenses and regular costs. All amounts without VAT.', ''],
        'profit_expenses' => ['The invoices added for each shop, by their invoice date.', ''],
        'profit_expense' => ['One expense: its invoice, its file and every change made to it.', ''],
        'profit_expense_new' => ['An invoice for one shop, with its PDF or a photo.', ''],
        'profit_expense_suppliers' => ['The companies expenses are paid to. Their own list: not the suppliers we buy stock from.', ''],
        'profit_regular' => ['Costs with no invoice that go out every week, month or year. Enter each one once with its amount, its VAT and how often; CW '
            . 'puts a share of its cost without VAT on every day until its end date.', ''],
        'profit_regular_one' => ['One regular cost: its share of each day, its history, and a new amount from a day.', ''],
        'profit_regular_new' => ['A cost with no invoice, for one shop, every week, month or year.', ''],
        // CW-1174 (0084, docs/decisions.md GPF12)
        'profit_card_fees' => ['Global Payments\' card fees, month by month: estimated on every card order, then the real invoice. All amounts without VAT.', ''],
        'profit_card_fee' => ['One Global Payments invoice: how it was shared over the month\'s card orders, and every change made to it.', ''],
        // CW-1177 (0096, docs/decisions.md PPF82)
        'profit_paypal' => ['CW could not work out what these PayPal payments are.',
            'A payment that went out with no fee can be closed here as a business cost or not business. The CW team looks at the others.'],
        'expense_types' => ['The types an expense is put under, and the groups of the regular costs.', ''],
        'own_items' => ['Items that are a shop\'s own goods: its own stock, bought with its own money, not ours.', ''], // CW-1153 (VB4)
        'low_stock' => ['Products the stores can sell only a few of, or none.',
            'Order more, or check the shelf. A product\'s own "least stock to keep" is set on its reorder page.'],
        'stock_value' => ['What the stock is worth at its average cost, in pounds.', 'Look by product, by brand or by warehouse.'],
        'slow_stock' => ['Products in stock that have not sold for a long time.', 'Think about a promotion, a return to the supplier, or no more orders.'],
        'permission' => ['Which jobs can do one thing in this system.', 'Tick the jobs, say why, then save. Every change is kept with who, when and why.'],
        // ---- end Pack E
        // Pack H (0038; docs/decisions.md PH13, PH15).
        'handovers' => ['Stock we hand to a sister shop, one of our shop units or a trade customer, with a price on every line.',
            'Start a hand-over, add the items and make it final: the stock leaves the warehouse and the customer owes the amount.'],
        'handover' => ['One hand-over: who gets the stock, the items, the prices and the invoice.',
            'Add the items, check the prices, then make it final.'],
        'handover_customers' => ['The sister shops, shop units and trade customers we hand stock to, and the prices they paid last.',
            'Add a customer before its first hand-over. Load old prices from a file once.'],
        'handover_customer' => ['One customer: its details, the prices it paid last and its hand-overs.', 'Change the details when they change.'],
        'handover_balances' => ['What each customer owes us for the stock handed to it, less the payments received.',
            'Record a payment when the money arrives.'],
        // CW-1259 (0101; docs/decisions.md PH22): take-backs.
        'takebacks' => ['Stock we take back from one of our shops: any item, at our buying price or the price you type.',
            'Start a take-back, add the items and make it final: the stock comes into the warehouse and the total comes off what the shop owes.'],
        'takeback' => ['One take-back: who the stock comes back from, the items, the prices and the credit note.',
            'Add the items, check the prices, then make it final.'],
        'duty' => ['The vaping duty register: every delivery line that needed the duty stamp check, from the deliveries booked in.',
            'Filter it and download it when someone asks for the records.'],
    ];

    /**
     * The read-only pages whose intro said who changes what they show (docs/decisions.md DC1): with the intro gone, the line is the "?" beside
     * the heading, as every other look-only line is.
     */
    public const INTRO_LOOK = [
        'listing_spot' => 'You can look; only the spot check\'s owner decides it.',
        'reservations' => 'You can only look: the stores and CW change these.',
        'sales_orders' => 'You can only look: the stores change their orders.',
        'sales_dispatch' => 'You can only look: the stores send orders.',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 1.3 How sure the computer is (the bands). The URL values (queue=Key ...) stay.

    public const BAND = [
        'Key' => 'Strong match',
        'Check' => 'Likely match – check it',
        'New item' => 'New product',
        "Can't tell" => 'Not sure – you choose',
        'Conflict' => 'Clues disagree',
        'Manual' => 'Renamed range',
    ];

    public const BAND_TITLE = [
        'Key' => 'Strong matches',
        'Check' => 'Likely matches – check them',
        'New item' => 'New products',
        "Can't tell" => 'Not sure – you choose',
        'Conflict' => 'Clues disagree',
        'Manual' => 'Renamed ranges',
    ];

    public const BAND_HELP = [
        'Key' => 'Same barcode, or copied from the other website, and the AI agrees. Usually one tap.',
        'Check' => 'The AI thinks it is the same, but no barcode proves it, or a detail differs.',
        'New item' => 'Nothing in the warehouse list fits. Create a new product.',
        "Can't tell" => 'Two or more products fit, for example the name does not say 10mg or 20mg.',
        'Conflict' => 'The barcode says one product and the AI another, one barcode is on two products, '
            . 'or the barcode points to a product a rule says cannot be right (for example a different strength).',
        'Manual' => 'The websites use different names for the same range (Crystal Pro Max = Hayati Pro Max).',
    ];

    /**
     * The same three strengths when the suggestion was found by the check on arrival (docs/decisions.md U144; the suggestion's flag
     * `rules_only`): a barcode or a copied web address and no AI, so BAND_HELP's "the AI thinks" would not be true. The check never
     * writes the other three strengths.
     */
    public const BAND_HELP_RULES = [
        'Check' => 'A barcode, or a web address copied from the main store, points to this item. No AI has looked at it: check the details, then confirm.',
        "Can't tell" => 'A barcode or a copied web address gives a clue, but not an answer. No AI has looked at it: check the details and choose the item yourself.',
        'Conflict' => 'The clues do not fit: the barcode and the web address point to different items, the barcode is on more than one item or '
            . 'on two variants of one store, or a rule says the item cannot be right. No AI has looked at it: decide it yourself.',
    ];

    /** How the computer found the suggestion (Queries::LANES). */
    public const LANE = [
        'barcode' => 'Same barcode',
        'transfer' => 'Copied between websites',
        'candidates' => 'AI search',
    ];

    /** What the AI said (Band::OUTCOMES, plus the short forms the screens printed). */
    public const AI = [
        'match' => 'Same product',
        'no_match_in_list' => 'No product fits',
        'no_match' => 'No product fits',
        'cannot_tell' => 'Not sure',
        'multiple_plausible' => 'Not sure – more than one fits',
        'not_a_product' => 'Not a real product',
    ];

    /** Warnings on a suggestion (Veto::SOFT_FLAGS, Band::CONFLICT_FLAGS and the queue's own). */
    public const FLAG = [
        'price_outlier' => 'Price very different',
        'target_not_published' => 'Warehouse product not on sale',
        'internal_conflict' => 'The product\'s own details disagree',
        'relabelled_line_unconfirmed' => 'Range has another name',
        'relabel_pending' => 'Range has another name',
        'line_alias_pending' => 'Range has another name',
        'strength_missing' => 'Strength not stated',
        'modifier_extra' => 'Extra word in the range name',
        'flavour_extra' => 'Extra flavour word',
        'line_number_extra' => 'Extra model number',
        'line_number_one_side' => 'Model number on one side only',
        'colour_extra' => 'Extra colour word',
        'volume_diff_attr' => 'Size written differently',
        'pack_one_side' => 'Pack size on one side only',
        'listing_multiplier' => 'Website sells a pack',
        'same_channel_target_shared' => 'Another page of this website uses this product',
        'gtin_also_on_inactive_item' => 'Barcode is also on an old product',
        'barcode_on_two_items' => 'Barcode is on 2 products',
        'multi_sku_gtin' => 'Barcode is on 2 products',
        'gtin_on_multiple_items' => 'Barcode is on 2 products',
        'gtin_dup_in_channel' => 'Barcode is on 2 pages of this website',
        'barcode_transfer_disagree' => 'Barcode and copy disagree',
        // The check on arrival (docs/decisions.md U144): on every suggestion it writes, and on each one that is not a clean match.
        'rules_only' => 'Found by the check on arrival: no AI has looked at it',
        'arrival_warned' => 'A detail needs a look: open it',
    ];

    /** A rule that says "cannot be this product" (Veto::CODES). */
    public const VETO = [
        'strength' => 'different strength',
        'nic_type' => 'different nicotine type',
        'form' => 'different kind of product',
        'line_number' => 'different model number',
        'line_modifier' => 'different range (extra word)',
        'line_word' => 'the range name is different',
        'flavour_superset' => 'one flavour has extra words',
        'flavour_diff' => 'different flavour',
        'liquid_ml' => 'different size (ml)',
        'puffs' => 'different number of puffs',
        'colour' => 'different colour',
        'ohm' => 'different coil (ohm)',
        'pack' => 'different pack size',
        'multipack' => 'one is a multipack',
        'placeholder' => 'not a real product',
        'sku_state' => 'the warehouse product cannot be used',
    ];

    /** "Why it is here" (the band reasons, by prefix). */
    public const BAND_REASON = [
        'barcode_key' => 'barcode and AI agree',
        'transfer_key' => 'copied between websites and the AI agrees',
        'ai_only' => 'AI only',
        'ai_only_max_check' => 'AI only',
        'soft' => 'small warnings',
        'soft_flags' => 'small warnings',
        'barcode_on_2_items' => 'barcode on 2 products',
        'ai_vs_barcode' => 'AI and barcode disagree',
        'veto_on_key' => 'a rule says the item the clue points to cannot be right',
        'alias_pending' => 'the range has another name',
        'no_candidates' => 'nothing similar in the warehouse list',
        'all_candidates_vetoed' => 'every similar product is ruled out',
        'placeholder' => 'not a real product',
        // The check on arrival's reasons (Matching\ArrivalRules::REASONS; docs/decisions.md M65, U144): what the barcode and the copied
        // web address of the variant say. Each key is exact.
        'arrival_barcode' => 'its barcode is on this item',
        'arrival_copy' => 'its web address was copied from this item\'s variant on the main store',
        'arrival_barcode_and_copy' => 'its barcode and its copied web address both point to this item',
        'arrival_not_compared' => 'the item has no variant to compare it with',
        'arrival_renamed_range' => 'the range has another name on the main store',
        'arrival_clues_differ' => 'its barcode points to one item and its web address to another',
        'arrival_barcode_two_items' => 'its barcode is on more than one item',
        'arrival_barcode_same_store' => 'another variant of the same store has the same barcode',
        'arrival_item_taken' => 'the item already has a variant of this store, or is suggested for one',
        'arrival_barcode_pack' => 'its barcode is recorded as a pack of more than one',
        'arrival_copy_pack' => 'its web address was copied from a main-store variant that sells more than one of this item at a time',
        'arrival_barcode_no_item' => 'its barcode is on another variant that has no item yet',
        'arrival_copy_no_item' => 'its web address was copied from a main-store variant that has no item',
        'arrival_copy_several' => 'its web address is used by more than one item',
        'arrival_no_longer' => 'the barcode or web address that pointed to an item is no longer on it',
    ];

    /** The field-by-field comparison. */
    public const FIELD_STATE = [
        'same' => 'Same',
        'differs' => 'Different',
        'conflict' => 'Different',
        'alike' => 'Written differently',
        'spelt' => 'Written differently',
        'unknown' => 'Not stated',
        'missing' => 'Not stated',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 1.2 / 1.4 Matching decisions and checks

    /** Why a match needs a second OK (match_decision.needs_second). */
    public const NEEDS_SECOND = [
        'protected_sku' => 'Website already sells warehouse stock',
        'units_per_item' => '1 sale is not 1 product',
        'previously_rejected' => 'Was marked wrong before',
        'counted_item' => 'Stock was counted in the warehouse',
        'merge' => 'Joins two products',
        'bulk' => 'Confirmed from a ticked list',
    ];

    /** match_decision.action (DecisionService::ACTIONS). */
    public const ACTION = [
        'link' => 'Match',
        'unlink' => 'Undo the match',
        'new_item' => 'Create a new product',
        'ignore' => 'Ignore: not a real product',
        'reject' => 'No, wrong product',
        'suggest' => 'Suggested by the computer',
        'merge_skus' => 'Join products',
        'split' => 'Undo the join',
        'unignore' => 'Take off the ignored list',
        'send_back' => 'Send back for matching',
        'landing' => 'Mark as a landing page (not a product)',
        'not_landing' => 'This is a real product',
    ];

    public const DECISION_STATE = [
        'pending_second' => 'Waiting for a second OK',
        'applied' => 'Done',
        'withdrawn' => 'Cancelled',
    ];

    public const LISTING_STATUS = [
        'unmapped' => 'Not matched yet',
        'suggested' => 'Waiting for a decision',
        'mapped' => 'Matched',
        'ignored' => 'Ignored',
        'quarantined' => 'On hold (shows as out of stock)',
        'landing' => 'Landing page (not a product)',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 1.5 Stock. "Count" is only for counting the shelves.

    /** The sell policy of a warehouse product (Stock::POLICIES), shown as its stock rule. */
    public const POLICY = [
        'legacy' => 'Website uses its own stock (not linked yet)',
        'strict' => 'Website sells warehouse stock only',
        'backorder' => 'Can sell when out (customer waits)',
        'stopped' => 'Not for sale',
        'protected' => 'Website already sells warehouse stock: changes need a second OK',
    ];

    /** The stock columns (Stock::BUCKETS) and their total. */
    public const STOCK = [
        'on_hand' => 'In the building',
        'allocated' => 'Sold, waiting to ship',
        'held' => 'Reserved (not paid)',
        'incoming' => 'On its way', // pack J (PJ1): units of final supplier invoices not arrived yet that the websites may sell
        'available' => 'Free to sell',
        'total' => 'Total we can sell from',
        'warehouse_MAIN' => 'Main warehouse',
    ];

    /** Stock › Overview and Stock › Movements (/ui/stock, /ui/stock/movements; StockController). */
    public const STOCK_VIEW = [
        'warehouse' => 'Warehouse',
        'all_warehouses' => 'All warehouses',
        'find' => 'Product',
        'find_hint' => 'Name, brand or CW number',
        'show' => 'Show',
        'show_stock' => 'Products with stock',
        'show_all' => 'Every product',
        'show_negative' => 'Below zero',
        'apply' => 'Show the list',
        'clear' => 'Clear the filters',
        'product' => 'Product',
        'brand' => 'Brand',
        'not_sellable' => 'not for sale',
        'totals' => 'Each warehouse',
        'products' => 'Products',
        'rows_one' => '1 line.',
        'rows_many' => '%s lines.',
        'page' => 'Page %s of %s.',
        'prev' => 'Previous page',
        'next' => 'Next page',
        'none' => 'No stock to show.',
        'none_text' => 'No warehouse product has stock here yet.',
        'none_filtered' => 'Nothing matches your filter.',
        'none_filtered_text' => 'Your filter hides every line. Clear it to see them all.',
        'later' => 'Another account\'s stock in our building, and what we owe that account: Transfers › Balance owed. Stock by store comes in a later update.',
        // The board (design v4)
        'figures' => 'Main figures',
        'tile_products' => 'Products',
        'tile_products_sub' => 'in the warehouse list',
        'tile_in_stock' => 'Products in stock',
        'tile_in_stock_sub' => 'at least 1 unit the websites can sell from',
        'tile_units' => 'Units',
        'tile_units_sub' => 'in all warehouses',
        'tile_none' => 'Products with no stock',
        'tile_none_sub' => 'nothing the websites can sell',
        'board' => 'Stock by product',
        'board_note' => 'One row per product, grouped by status.',
        'status' => 'Status',
        'reserved' => 'Reserved',
        'group_out' => 'Out of stock',
        'group_in' => 'In stock',
        'shown' => '%s shown · %s in all',
        'showing' => 'Showing %s of %s products.',
        'foot' => 'Reserved = in a customer\'s checkout, or paid and not shipped yet. Available = what the websites can sell: the warehouses they sell from, less reserved.',
        'moves_board' => 'Stock movements',
        'moves_note' => 'Every change to stock, newest first.',
        'moves_one' => '1 movement',
        'moves_many' => '%s movements',
        'moves_foot' => 'A movement is never changed or deleted. A mistake is put right with a new movement, so the history always adds up.',
        // Movements
        'type' => 'Kind of change',
        'all_types' => 'Every kind',
        'figure' => 'Figure',
        'figure_on_hand' => 'Stock in the building',
        'figure_all' => 'Every figure (also orders on the way)',
        'older' => 'Older changes',
        'newest' => 'Back to the newest',
        'moves_none' => 'No stock changes to show.',
        'moves_none_text' => 'Stock changes appear here once stock is booked.',
        'moves_shown' => 'Newest first, %s at a time.',
        // The movements report's figures strip (docs/decisions.md W8): what this page of changes holds.
        'fig_moves' => 'Changes shown',
        'fig_in' => 'Units added',
        'fig_out' => 'Units taken away',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Stock › Reservations (docs/decisions.md RS1-RS12): the stock kept for each store's orders. Read only.

    /** A reservation's state as the engine keeps it (reservation.status). */
    public const RESV_STATE = [
        'held' => 'Reserved (not paid)',
        'committed' => 'Sold (paid)',
        'released' => 'Freed by the store',
        'expired' => 'Ran out of time',
    ];

    /**
     * The board's groups (ReservationViews::GROUPS): the engine's states, with a paid order "waiting to ship" while one of its items
     * is, and "sent, cancelled or returned" once none is.
     */
    public const RESV_GROUP = [
        'held' => 'Reserved now (in a checkout, not paid)',
        'to_ship' => 'Sold, waiting to ship',
        'closed' => 'Sold: sent, cancelled or returned',
        'released' => 'Freed by the store (not paid)',
        'expired' => 'Ran out of time (not paid)',
    ];

    /** A row's status label, by its group. */
    public const RESV_CHIP = [
        'held' => 'Reserved',
        'to_ship' => 'To ship',
        'closed' => 'Dealt with',
        'released' => 'Freed',
        'expired' => 'Ran out',
    ];

    /** What became of one sold item (reservation_unit.state). */
    public const RESV_UNIT = [
        'held' => 'Reserved (not paid)',
        'allocated' => 'Sold, waiting to ship',
        'shipped' => 'Sent to the customer',
        'cancelled' => 'Cancelled',
        'released' => 'Freed (not paid)',
        'returned' => 'Returned by the customer',
    ];

    /** How a paid order reached CW (reservation.origin). */
    public const RESV_ORIGIN = [
        'reserved' => 'Reserved in the checkout first, then paid',
        'unreserved' => 'Paid without a reservation first (for example, CW could not be reached at the checkout)',
        'opening' => 'Already open when the store joined CW',
    ];

    /** Stock › Reservations and one reservation's page (/ui/stock/reservations; ReservationsController). */
    public const RESV = [
        'find' => 'Order reference, product name or CW number',
        'state' => 'State',
        'any_state' => 'Every state',
        'clear' => 'Clear the filters',
        'download' => 'Download this list as a spreadsheet (CSV)',
        'store_count' => 'reserved now',
        // The figures
        'figures' => 'Main figures',
        'tile_held' => 'Units reserved now',
        'tile_held_sub_one' => 'in 1 checkout, not paid yet',
        'tile_held_sub' => 'in %s checkouts, not paid yet',
        'tile_soon' => 'Run out within the hour',
        'tile_soon_sub' => 'reservations CW frees if nobody pays',
        'tile_to_ship' => 'Units sold, waiting to ship',
        'tile_to_ship_sub' => 'paid orders of every store',
        'to_ship_all' => 'Units sold and waiting to ship are added up for every store together: choose All stores to see them.',
        // The board
        'board' => 'Reservations',
        'board_note' => 'Newest first, %s at a time, grouped by state.',
        'group_one' => '1 on this page',
        'group_many' => '%s on this page',
        'order' => 'Order',
        'store' => 'Store',
        'status' => 'Status',
        'products' => 'Products',
        'units' => 'Units',
        'started' => 'Started',
        'expires' => 'Kept until',
        'outcome' => 'What became of it',
        'try' => 'try %s',
        'overdue' => 'time is up: CW frees it within minutes',
        'unlinked_one' => '1 sold item is not linked to a warehouse product: no stock is kept for it',
        'unlinked_many' => '%s sold items are not linked to a warehouse product: no stock is kept for them',
        // What became of it
        'out_held' => 'Waiting for payment',
        'out_all_allocated' => 'Waiting to ship',
        'out_all_shipped' => 'Sent to the customer',
        'out_all_cancelled' => 'Cancelled',
        'out_all_returned' => 'Returned by the customer',
        'out_part_held' => '%s reserved',
        'out_part_allocated' => '%s waiting to ship',
        'out_part_shipped' => '%s sent',
        'out_part_cancelled' => '%s cancelled',
        'out_part_released' => '%s freed',
        'out_part_returned' => '%s returned',
        'out_none' => 'No items',
        'out_released' => 'Freed by the store',
        'out_tombstone' => 'Freed by the store before CW had reserved anything',
        'out_expired' => 'Nobody paid in time: CW freed it',
        'paid_at' => 'Paid %s',
        'freed_at' => 'Freed %s',
        'ran_out_at' => 'Ran out %s',
        // Empty lists, notes, paging
        'none' => 'No reservations yet.',
        'none_store' => 'No reservations for this store yet.',
        'none_text' => 'When a customer starts a checkout on a store, the stock CW keeps for that order appears here. It stays here once it is paid, sent, freed or run out of time.',
        'none_filtered' => 'Nothing matches your filter.',
        'none_filtered_text' => 'No reservation fits the state and the search you chose. Clear them to see every reservation.',
        'product_search' => 'A product search shows the orders that hold the product now: reserved in a checkout, or sold and waiting to ship. A product\'s older orders are in Stock › Movements.',
        'capped' => 'More than %s orders hold these products now, so some are not shown. Search for one product or one order.',
        'older' => 'Older reservations',
        'newest' => 'Back to the newest',
        'foot' => 'Units are warehouse units. Nothing on this page changes a reservation: the stores make, pay, free and send them, and CW frees one that runs out of time.',
        // One reservation
        'title' => 'Order %s',
        'facts' => 'About this reservation',
        'f_store' => 'Store',
        'f_ref' => 'The store\'s order reference',
        'f_state' => 'State',
        'f_started' => 'Started',
        'f_expires' => 'Kept until',
        'f_was_due' => 'Was kept until',
        'f_paid' => 'Paid',
        'f_origin' => 'How it came in',
        'f_freed' => 'Freed',
        'f_ran_out' => 'Ran out',
        'f_tries' => 'Tries',
        'f_tries_text' => '%s (the checkout was started again)',
        'f_products' => 'Products',
        'f_units' => 'Warehouse units',
        'lines' => 'Products on this order',
        'no_lines' => 'No product is recorded for this order.',
        'l_product' => 'Product',
        'l_warehouse' => 'Warehouse',
        'l_status' => 'Status',
        'l_items' => 'Sold items',
        'l_units' => 'Units',
        'l_unlinked' => 'Not linked to a warehouse product: no stock is kept for it',
        'l_store_product' => 'The store\'s product %s',
        'l_per_item' => '1 sold item = %s warehouse units',
        'l_sent' => 'sent %s',
        'history' => 'What happened to the stock',
        'history_text' => 'Every stock change CW booked for this order, oldest first.',
        'no_history' => 'No stock was moved for this order.',
        'h_what' => 'What happened',
        'h_when' => 'When',
        'h_items' => 'Sold items',
        'h_figures' => 'Stock figures',
        'h_who' => 'By',
        'h_cw' => 'CW, by itself',
        'h_figure' => '%s %s',
        // The CSV
        'csv_more' => 'only the newest %s reservations: narrow the filter for the rest',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // ---- Pack D (docs/decisions.md PD1-PD14): Stock › Sales, each store's orders, dispatch and returns. Read only. ----

    /**
     * Store orders' state filter (Ui\SalesViews::STATES): the engine's order states (paid = every paid order), then the orders with at
     * least one sold unit sent, cancelled or returned.
     */
    public const SALE_STATE = [
        'held' => 'Reserved, not paid',
        'paid' => 'Paid (every sale)',
        'shipped' => 'With a unit sent',
        'cancelled' => 'With a unit cancelled',
        'returned' => 'With a unit returned',
        'released' => 'Freed by the store',
        'expired' => 'Ran out of time',
    ];

    /** How an order came in (reservation.origin), short, for the filter and the list (RESV_ORIGIN says it in full on the order). */
    public const SALE_ORIGIN = [
        'reserved' => 'Reserved first',
        'unreserved' => 'Paid without a reservation',
        'opening' => 'Open when the store joined',
    ];

    /** Stock › Sales › Orders (/ui/stock/sales; Ui\Controller\SalesController). */
    public const SALE = [
        'search' => 'Search order number or item', // the approved Sales.dc.html's search (SS2)
        'state' => 'State',
        'any_state' => 'Every state',
        'origin' => 'How it came in',
        'any_origin' => 'Any way',
        'from' => 'From',
        'to' => 'To',
        'clear' => 'Clear the filters',
        'download' => 'Download this list as a spreadsheet (CSV)',
        'download_short' => 'Download', // the head's one button (RD-B3, the approved Sales.dc.html)
        'store_count' => 'paid orders waiting to ship',
        'period_default' => 'Placed in the last %s days',
        'period_today' => 'Placed today',
        'period_range' => 'Placed from %s to %s',
        'period_from' => 'Placed from %s',
        'period_to' => 'Placed until %s',
        'period_all' => 'Placed any time',
        'show_all' => 'Any time',
        'show_default' => 'The last %s days',
        'bad_dates' => 'A day you typed is not a real day, or the first day is after the last one: the list shows the last %s days instead.',
        'order' => 'Order',
        'store' => 'Store',
        'status' => 'Status',
        'placed' => 'Placed',
        'paid' => 'Paid',
        'came_in' => 'How it came in',
        'units' => 'Units',
        'outcome' => 'What became of it',
        'older' => 'Older orders',
        'newest' => 'Back to the newest',
        'stopped' => 'This page read %s orders and stopped before it was full. Older orders may still match.',
        'read_on' => 'Read on',
        'none' => 'No orders yet.',
        'none_store' => 'No orders for this store yet.',
        'none_text' => 'When a customer starts a checkout on a store, the order appears here and stays here once it is paid, sent, cancelled, freed or run out of time.',
        'none_filtered' => 'No order matches your filter.',
        'none_filtered_text' => 'No order fits the search, the days, the state or the way in you chose. Clear them to see every order of this store choice.',
        'csv_more' => 'only the newest %s orders: narrow the filter for the rest',
        'csv_stopped' => 'the list stopped after reading %s orders: narrow the filter for the rest',
    ];

    /** The sales orders list's groups (RD-B3, the approved Sales.dc.html), in SalesController::GROUPS order. */
    public const SALE_GROUP = [
        'to_ship' => 'Waiting to ship',
        'shipped' => 'Shipped',
        'ended' => 'Returned or cancelled',
        'held' => 'Reserved now (in a checkout, not paid)',
        'released' => 'Freed by the store (not paid)',
        'expired' => 'Ran out of time (not paid)',
    ];

    /** One order's page (/ui/stock/sales/{id}): its facts, its sold units, and each unit's stock changes. */
    public const SALE_ORDER = [
        'title' => 'Order %s',
        'facts' => 'About this order',
        'f_store' => 'Store',
        'f_ref' => 'The store\'s order reference',
        'f_state' => 'State',
        'f_placed' => 'Placed',
        'f_paid' => 'Paid',
        'f_origin' => 'How it came in',
        'f_waiting' => 'Waiting to ship since payment',
        'f_products' => 'Store variants',
        'f_units' => 'Warehouse units',
        'kept_link' => 'See the reservation',
        'units' => 'Sold units',
        'no_units' => 'No sold unit is recorded for this order.',
        'u_unit' => 'Unit',
        'u_item' => 'Warehouse item',
        'u_variant' => 'Store variant',
        'u_warehouse' => 'Warehouse',
        'u_state' => 'Status',
        'u_sent' => 'Sent',
        'u_unlinked' => 'Not linked to a warehouse item at the sale: no stock is kept for it',
        'u_per_item' => '1 sold unit = %s warehouse units',
        'u_variant_text' => 'Variant %s',
        'more_units' => 'More units of this order',
        'first_units' => 'Back to the first units',
        'steps' => 'What happened to each unit',
        'steps_unit' => 'Unit %s',
        'steps_none' => 'No stock change was booked for this unit.',
        'steps_unlinked' => 'Not linked to a warehouse item at the sale, so no stock moved and CW keeps no steps for it. Its status now is shown above.',
        'steps_capped' => 'Only the first %s stock changes of these units are shown.',
        's_what' => 'What happened',
        's_when' => 'When',
        's_where' => 'Warehouse',
        's_figures' => 'Stock figures',
        's_who' => 'By',
        's_open' => 'In Movements',
        's_open_link' => 'Open',
        's_cw' => 'CW, by itself',
        // CW-1180 (NR7): a unit's steps that say more than their movement's name (%s: what the write-off was worth, like £2.04)
        'step_written_off' => 'Written off: not restockable (%s)',
        'step_written_off_nocost' => 'Written off: not restockable (no cost known)',
        'step_write_off_back' => 'Write-off taken back: the cancel was undone',
        'late' => 'late',
        // The record page (wave w10, docs/decisions.md W10): its strip
        'figures' => 'What became of its units',
    ];

    /** Stock › Sales › Dispatch (/ui/stock/sales/dispatch; Ui\Controller\DispatchController). */
    public const DISPATCH = [
        'store_count' => 'orders waiting to ship',
        'figures' => 'Main figures',
        'tile_waiting' => 'Waiting to ship',
        'tile_waiting_sub' => '%s units, paid and not sent',
        'tile_late' => 'Late',
        'tile_late_sub' => 'paid more than %s hours ago',
        'tile_late_more' => 'at least %s',
        'tile_today' => 'Sent today',
        'tile_today_sub' => '%s units',
        'tile_week' => 'Sent this week',
        'tile_week_sub' => '%s units since Monday',
        'tile_undone' => 'Sending undone this week',
        'tile_undone_sub' => 'units back with the orders to ship',
        'show' => 'Show',
        'show_waiting' => 'Waiting to ship',
        'show_today' => 'Sent today',
        'show_week' => 'Sent this week',
        'show_undone' => 'Sending undone',
        'order' => 'Order',
        'store' => 'Store',
        'paid' => 'Paid',
        'waiting' => 'Waiting',
        'status' => 'Status',
        'units' => 'Units',
        'note' => 'Note',
        'sent' => 'Sent',
        'now' => 'Now',
        'undone_at' => 'Undone',
        'unit' => 'Unit',
        'who' => 'By',
        'hours_one' => '1 hour',
        'hours_many' => '%s hours',
        'days_many' => '%s days',
        'under_hour' => 'under an hour',
        'was_undone' => 'Sending was undone before',
        'unlinked_one' => '1 unit not linked to a warehouse item',
        'unlinked_many' => '%s units not linked to a warehouse item',
        'later' => 'Later orders',
        'earlier' => 'Earlier orders',
        'back' => 'Back to the start',
        'none_waiting' => 'Nothing is waiting to ship.',
        'none_waiting_text' => 'Every paid order of this choice is sent, cancelled or returned.',
        'none_today' => 'Nothing was sent today yet.',
        'none_week' => 'Nothing was sent this week yet.',
        'none_sent_text' => 'When a store sends a paid order, it appears here with the time it was sent.',
        'none_undone' => 'No sending was undone.',
        'none_undone_text' => 'When a store resets a dispatch, the units go back to waiting to ship and appear here.',
        'undone_unlinked' => 'Units that are not linked to a warehouse item move no stock, so an undone sending of one is not listed here.',
        'late_capped' => 'The late figure looked at the oldest %s waiting orders only.',
        'csv_more' => 'only the oldest %s waiting orders: choose one store for the rest',
        // CW-1208 (the owner, 2 Dec 2026): a paid order the shop refunded while CW still keeps its items to send.
        'refund_full_one' => 'Refunded %s (1 item). This item will not be sent. Cancel it in the shop\'s admin to free the stock.',
        'refund_full_many' => 'Refunded %s (%s items). These items will not be sent. Cancel them in the shop\'s admin to free the stock.',
        'refund_check' => 'Part refunded %s - please check.',
        'refund_lost' => 'Cancelled on the shop but still held here - tell the office.',
        // R1 (the lead, 2 Dec 2026): each kind counted apart, only when it is not zero.
        'refund_cancel_count' => 'Refunded, to cancel: %s, %s.',
        'refund_check_count' => 'Part refunded, to check: %s.',
        'refund_lost_count' => 'Cancelled on the shop, still held: %s, %s.',
        'refund_orders_one' => '1 order',
        'refund_orders_many' => '%s orders',
        'refund_items_one' => '1 item',
        'refund_items_many' => '%s items',
        'refund_only' => 'Show only these orders',
        'refund_all' => 'Show every order waiting to ship',
        'refund_shown' => 'Only the orders with a mark are shown.',
        'none_refunded' => 'Nothing to cancel or check.',
        'none_refunded_text' => 'No paid order of this choice that waits to ship was refunded or cancelled on the shop.',
    ];

    /** A waiting order's status label on Dispatch: paid longer ago than the setting's hours, or not. */
    public const DISPATCH_CHIP = [
        'late' => 'Late',
        'on_time' => 'On time',
    ];

    /** Stock › Sales › Returns (/ui/stock/sales/returns; Ui\Controller\SalesReturnsController). */
    public const SALE_RETURNS = [
        'store_count' => 'units waiting for a recount',
        'kind' => 'What happened',
        'any_kind' => 'Returned and cancelled',
        'figures' => 'Main figures',
        'tile_verify' => 'Waiting for a recount',
        'tile_verify_sub' => 'cancelled units in %s',
        'order' => 'Order',
        'store' => 'Store',
        'unit' => 'Unit',
        'item' => 'Warehouse item',
        'what' => 'What happened',
        'when' => 'When',
        'back_on_sale' => 'Back on sale?',
        'stock_now' => 'Where the stock is',
        'older' => 'Older orders',
        'newest' => 'Back to the newest',
        'none' => 'Nothing was returned or cancelled yet.',
        'none_store' => 'Nothing of this store was returned or cancelled yet.',
        'none_text' => 'When a customer sends units back, or a store cancels paid units before sending them, they appear here.',
        'none_filtered' => 'Nothing matches your filter.',
        'none_filtered_text' => 'Choose Returned and cancelled to see both.',
        'clear' => 'Clear the filter',
        'download' => 'Download this list as a spreadsheet (CSV)',
        'csv_more' => 'only the newest %s units: choose one store or one kind for the rest',
    ];

    /** Returns' kind filter: what became of the unit (reservation_unit.state). */
    public const SALE_RETURN_KIND = [
        'returned' => 'Returned by the customer',
        'cancelled' => 'Cancelled before sending',
    ];

    /** Back on sale? A short answer per returned or cancelled unit (Ui\SalesViews::restock). */
    public const SALE_RESTOCK = [
        'yes' => 'Yes',
        'no' => 'No',
        'none' => 'No stock kept',
    ];

    /** Where the stock of a returned or cancelled unit is now, in words (%s: a warehouse's name). */
    public const SALE_RESTOCK_TEXT = [
        'returned' => 'Back in stock at %s',
        'cancelled' => 'Back on sale at %s',
        'cancelled_held' => 'Not paid yet: the reservation was freed at %s',
        'verify_open' => 'Not on sale: moved to %s, waiting for a recount',
        'verify_resolved' => 'Moved to %s for a recount: the recount is done',
        'verify_dismissed' => 'Moved to %s for a recount: the recount was closed',
        // CW-1180 (NR7): not restockable under the owner's rule: written off at once (%s: the warehouse; then what it was worth, like £2.04)
        'written_off' => 'Written off at %s: not restockable (%s)',
        'written_off_nocost' => 'Written off at %s: not restockable (no cost known)',
        'unlinked' => 'Not linked to a warehouse item at the sale: no stock was kept',
        'unknown' => 'No stock change was found for it',
        // the swap release (docs/decisions.md SW14): not on the shelf, stock on its way (or none on the shelf): only freed, nothing written off
        'on_its_way' => 'Back on sale at %s: not on the shelf, but stock is on its way, so nothing was written off',
    ];
    // ---- end of pack D ----

    // ------------------------------------------------------------------------------------------------------------------
    // Pack A1: Stock in, Stock out, Adjustments, Transfers, Releases from another account and the balance owed

    // ------------------------------------------------------------------------------------------------------------------
    // Stock > Counts (pack A2a; docs/decisions.md CT14-CT15). One name for one thing: a "count sheet"; "make it final" as every other
    // record; the "difference" between what was counted and what the system held; "put back" for a count that is rejected.

    /** The board's groups of "Next to count" (the state of an item in the plan), in the approved design's order (docs/decisions.md CV1). */
    public const COUNT_GROUP = [
        'overdue' => 'Overdue',
        'never' => 'Never counted',
        'inside' => 'Inside the plan',
    ];

    /** The board's groups of the list of count sheets. */
    public const COUNT_SHEET_GROUP = [
        'draft' => 'Open sheets',
        'posted' => 'Final',
        'reversed' => 'Cancelled',
        'put_back' => 'Records that put a count back',
        'cancelled' => 'Stopped before they were final',
    ];

    /** count_sheet.kind => what the record is. */
    public const COUNT_KIND = [
        'sheet' => 'Count sheet',
        'reversal' => 'Cancellation of a count sheet',
        'line_reversal' => 'A count put back',
    ];

    /** The groups of "Count differences to check": a sheet line above the limits, and the two reviews the count engine opens itself. */
    public const COUNT_REVIEW = [
        'line' => 'Above the limits',
        'count_after_movements' => 'Stock moved after the count',
        'count_near_ship' => 'A parcel left close to the count',
        'ship_near_count' => 'A parcel left close to a count time',
        'unship_near_count' => 'A parcel came back close to a count time',
        // CW-1145 (HY10): Hayati Vapes' parcels (an orders_only shop)
        'orders_only_return' => 'A cancelled Hayati parcel: count the item',
        'orders_only_late' => 'A Hayati parcel reported after a count',
    ];

    /** One line under each group's title: what it means and what the answers do. */
    public const COUNT_REVIEW_HELP = [
        'line' => 'The count changed the shelf figure by more than the limits allow without a look. Accept it if the count is right. Reject it and '
            . 'the old figure comes back.',
        'count_after_movements' => 'Stock came in, or was corrected, after the item was counted, and the count overwrote it. Accept it if the count '
            . 'already had that stock in it. Reject it and the count is put back.',
        'count_near_ship' => 'A parcel with this item left within ten minutes of the count, so the count may or may not have it. Accept it if the '
            . 'shelf figure is right. Reject it and the count is put back.',
        'ship_near_count' => 'A parcel with this item was reported sent within ten minutes of the item\'s count time, so the shelf figure may take it '
            . 'off once too often or too seldom. Look at the shelf. Accept it with a note if the figure is right; if not, count the item again.',
        'unship_near_count' => 'A parcel with this item was reported back on the shelf within ten minutes of the item\'s count time, so the shelf figure '
            . 'may have it twice. Look at the shelf. Accept it with a note if the figure is right; if not, count the item again.',
        'orders_only_return' => 'A Hayati label was cancelled, and the warehouse system cannot tell whether the goods were back on the shelf before or after '
            . 'the item\'s last count, so it changed nothing. Count the item: the parcel then goes back on hold by itself. Accept it with a note once counted.',
        'orders_only_late' => 'A Hayati parcel was reported sent with a time before the item\'s last count, so the count already had it off the shelf and '
            . 'only the hold was taken off. Look at the shelf. Accept it with a note if the figure is right; if not, count the item again.',
    ];

    /** The line filter of an open sheet. */
    public const COUNT_SHOW = [
        'all' => 'Every line',
        'todo' => 'Not counted yet',
        'done' => 'Counted',
    ];

    /** What became of a line when its sheet was made final. */
    public const COUNT_LINE = [
        'booked' => 'Booked',
        'stale' => 'Left out: the item was counted again later',
        'put_back' => 'Booked, then put back by',
    ];

    /** The check of a difference above the limits (count_sheet_line.review). */
    public const COUNT_CHECK = [
        'open' => 'Waiting on Differences',
        'accepted' => 'Difference accepted',
        'rejected' => 'Difference rejected',
    ];

    /** Why a row of an uploaded file cannot be read. */
    public const COUNT_BAD = [
        'no_code' => 'no CW number',
        'not_whole' => 'not a whole number',
        'negative' => 'below zero',
        'too_large' => 'too large to be a count',
        'twice' => 'the item is in the file twice',
    ];

    /** The pages' words. */
    public const COUNTS = [
        // An open sheet's one line under its lines (CT_Sheet's muted line under the board; the Codex review of f4d1126, DC29): what Saved means.
        'not_booked' => 'Each number is saved with the time you typed it; nothing is booked until you make the sheet final.',
        // The item page (docs/decisions.md IV2, IV3): its "Count it" (a count sheet of the item) and when its shelf was last counted.
        'item_count_it' => 'Count it',
        'item_counted' => 'counted %s',
        'item_never' => 'never counted',
        // Next to count
        'find' => 'A brand, a word of the name, or a CW number',
        'warehouse' => 'Warehouse',
        'show' => 'How many to show',
        'show_n' => 'The next %s',
        'show_n_link' => 'List the next %s', // under the toolbar's More (DC20)
        'clear' => 'Back to the plan',
        'plan' => 'The plan: every item is counted at least once every %s days.',
        'plan_link' => 'Change the days',
        'none' => 'Nothing to count here yet.',
        'none_text' => 'This warehouse has no stock figure for any item. Search for an item above, or open an empty sheet and scan what is on the shelf.',
        'none_found' => 'No item matches your search.',
        'none_found_text' => 'Try another word, a brand, or a CW number. Or go back to the plan.',
        'board_found' => 'Items found for "%s"',
        'board_found_note' => '%s found, by CW number.',
        'group_one' => '1 on this page',
        'group_many' => '%s on this page',
        // The board's group headings (CV1): the plan's figure for the warehouse; how many of them this list shows when it is fewer.
        'group_item' => '1 item',
        'group_items' => '%s items',
        'group_listed' => '%s on this list',
        'open_sheets' => 'Open sheets (%s)',
        'tick' => 'Put on the sheet',
        'tick_one' => 'Put %s on the sheet',
        'item' => 'Item',
        'status' => 'Status',
        'stock_now' => 'Stock now',
        'last_counted' => 'Last counted',
        'never' => 'never',
        'sells' => 'Sells a week', // CT_Board's column: the sales figure a week, whole units (docs/decisions.md DC36)
        'no_sales' => 'no sales figure',
        // The board's bar (CV2): "N ticked", the one Count menu, the shelf, the note, the one button.
        'ticked' => '%s ticked',
        'count_menu' => 'Count',
        'count_ticked' => 'The ticked items',
        'count_next' => 'The next %s due',
        'count_found' => 'Everything found (%s)',
        'count_empty' => 'An empty sheet: scan as you go',
        'shelf' => 'Shelf',
        'no_place' => 'The whole warehouse',
        'note' => 'Note (optional)',
        'open_button' => 'Open count sheet',
        // Count sheets (the list)
        'find_sheet' => 'A sheet number (CNT-000123), or an item on a sheet',
        'state' => 'Show',
        'any_state' => 'Every sheet',
        'any_warehouse' => 'Every warehouse',
        'clear_sheets' => 'Show every sheet',
        'download_list' => 'Download for Excel (CSV)',
        'by_item' => 'Your search was read as an item: these are the sheets that have it on a line.',
        'no_sheets' => 'No count sheets yet.',
        'no_sheets_text' => 'Open one from Next to count.',
        'no_sheet_found' => 'No count sheet matches.',
        'no_sheet_found_text' => 'Your search or filter hides every sheet. Clear it to see them all.',
        'sheets_board' => 'Count sheets by status',
        'sheets_note' => 'Newest first, %s a page.',
        'sheets_one' => '1 on this page',
        'sheets_many' => '%s on this page',
        'sheet' => 'Sheet',
        'where' => 'Where',
        'lines' => 'Lines',
        'counted_of' => '%s of %s counted',
        'changed' => 'Units changed',
        'waiting' => 'Differences waiting',
        'opened_by' => 'Opened by',
        'next' => 'What next',
        'next_enter' => 'Enter what you count.',
        'next_post' => 'Check the differences, then make it final.',
        'next_check' => '%s differences wait on Differences.',
        'next_done' => 'Nothing: it is done.',
        'next_stopped' => 'Nothing: it was stopped and booked nothing.',
        'next_put_back' => 'It put back the count of line %s of %s.',
        'next_cancels' => 'It cancelled %s and put every figure back.',
        'no_number' => 'No number yet',
        'opened_on' => 'opened %s',
        'posted_on' => 'final %s',
        'newest' => 'Back to the newest',
        'older' => 'Older sheets',
        // A sheet
        'title_open' => 'Count sheet (no number yet)',
        'title_sheet' => 'Count sheet %s',
        'title_put_back' => 'A count put back: %s',
        'facts' => 'About this sheet',
        'kind' => 'What it is',
        'opened' => 'Opened',
        'posted' => 'Made final',
        'stopped' => 'Stopped',
        'about' => 'What it is about',
        'puts_back' => 'It puts back the count of line %s of %s',
        'cancels' => 'It cancels %s',
        'cancelled_by' => 'Cancelled by',
        'cancel_waiting' => 'a cancellation that waits for a reviewer\'s OK',
        'open_one' => '1 difference of this sheet waits for an answer:',
        'open_many' => '%s differences of this sheet wait for an answer:',
        'counting' => 'Counting',
        'blind_tag' => 'Blind count',
        'meta_opened' => 'opened %s',
        'scan_title' => 'Scan an item',
        'scan_label' => 'Find a product',
        'scan_hint' => 'Name, barcode or CW number',
        'scan_button' => 'Find it',
        'scan_case' => 'That barcode is an outer case of %s units. Type how many units you counted, not how many cases.',
        'scan_not_on_sheet' => '%s (%s) is not on this sheet.',
        'scan_add' => 'Put it on the sheet',
        'scan_unknown' => 'No item has "%s". Nothing was changed. Check the barcode, or type the CW number with its letters (CW-000123).',
        'scan_ambiguous' => 'The barcode "%s" is on more than one item, so it is not used. Nothing was changed. Type the item\'s CW number instead.',
        // The product box (docs/decisions.md CP; the owner, 23 Nov 2026: "it should be like stock adjustment page").
        'scan_choices' => 'Items for "%s": put one on the sheet, or go to its line.',
        'scan_go_line' => 'Go to its line',
        'pick_list' => 'Products',
        'pick_loading' => 'Looking…',
        'pick_failed' => 'The list could not be loaded. Press Find it.',
        'pick_none' => 'No item has "%s".',
        'pick_line' => 'On the sheet: line %s',
        'pick_stock' => '%s in stock',
        'lines_title' => 'Items on this sheet',
        'lines_counted' => '%s of %s counted',
        'no_lines' => 'This sheet has no items yet. Scan the first one above.',
        'no_lines_shown' => 'No line to show here. Choose "Every line".',
        'line_no' => 'line %s',
        'barcodes' => 'Barcodes: %s',
        'reserved' => '%s of them reserved for orders',
        'blind' => 'not shown: a blind count',
        'counted' => 'Counted',
        'counted_of_item' => 'How many %s you counted',
        'counted_when' => 'counted %s',
        // The lines (CV6): the "Saved" mark of each line (its own count time), the phone's card of the line to count now.
        'saved' => 'Saved',
        'saved_at' => 'Saved %s',
        'not_yet' => 'Not yet',
        'how_many' => 'How many did you count?',
        'save_next' => 'Save and next item',
        'counted_by_when' => 'Counted by %s, %s',
        'unsaved' => 'not saved yet: press Enter',
        'unsaved_leave' => 'You typed quantities on this page that are not saved yet. They are lost if you go on: press Enter in a quantity box to save '
            . 'them, or press the same button again to go on without them.',
        // The sheet's bar (CV7): More, Save, and the one main button.
        'save' => 'Save',
        'save_review' => 'Save and review',
        'to_review' => 'Review the differences',
        'held' => 'System held',
        'difference' => 'Difference',
        'plus' => '+%s',
        'minus' => '−%s',
        'no_difference' => 'none',
        'not_counted' => 'not counted',
        'what_happened' => 'What happened',
        'page' => 'Page %s of %s',
        'prev' => 'Lines before',
        'next_page' => 'Next lines',
        'paper_title' => 'Count on paper: download and upload',
        'download' => 'Download this sheet (CSV)',
        'upload_file' => 'The filled-in file',
        'upload_hint' => 'A CSV with the columns of the download, up to %s MB.',
        'upload_when' => 'When was it counted?',
        'upload_when_hint' => 'Leave it empty for "just now". A count made earlier keeps its own time, up to %s days back.',
        'upload_check' => 'Check the file only (nothing is saved)',
        'upload_apply' => 'Fill in the sheet',
        'upload_button' => 'Send the file',
        'report_title' => 'Checked: %s. Nothing was saved.',
        'report_counts' => '%s rows read: %s would be filled in, %s already hold that quantity, %s are empty, %s are not on this sheet, %s cannot be read.',
        'report_fill' => 'Would be filled in:',
        'report_fill_new' => 'Row %s: %s %s: %s',
        'report_fill_change' => 'Row %s: %s %s: from %s to %s',
        'report_more' => 'and %s more.',
        'report_not_on_sheet' => 'Not on this sheet (nothing is added):',
        'report_row' => 'Row %s: %s',
        'report_bad' => 'Cannot be read (skipped):',
        'report_bad_row' => 'Row %s: %s: %s ("%s")',
        'report_next' => 'If this is right, choose the file again, choose "Fill in the sheet", and send it.',
        'stop_title' => 'Stop this sheet',
        'stop_button' => 'Stop this sheet',
        'cancel_title' => 'Cancel this whole sheet',
        'cancel_text' => 'A final sheet is never changed or deleted. Cancelling it makes a new record that puts every figure of the sheet back. To '
            . 'put back one line only, reject its difference on Differences.',
        'cancel_button' => 'Cancel this sheet',
        // Before you make it final
        'before_title' => 'Before you make it final: %s',
        'before_heading' => 'Before it is final', // CT_Final (DC3)
        'back_to_sheet' => 'Back to the sheet',
        // The strip (CV9), the two groups and the status of a line (CV10).
        'summary' => 'The count in figures',
        'step_counted' => 'Counted',
        'step_counted_sub' => 'of %s on the sheet',
        'step_same' => 'Same as the system',
        'step_different' => 'Different',
        'step_reviewer' => 'A reviewer checks',
        'group_differ' => 'Different from the system',
        'group_same' => 'Same as the system',
        'col_system' => 'System',
        'st_booked' => 'Booked as counted',
        'st_reviewer' => 'A reviewer checks it',
        'st_choose' => 'Stock moved: choose',
        'st_left_out' => 'Left out',
        'nothing_counted' => 'Nothing is counted on this sheet yet.',
        'nothing_counted_text' => 'Enter what you counted first.',
        'too_many_times' => 'This sheet needs more count times than one record holds (%1$s, each up to %2$s minutes), so it cannot be made final as '
            . 'it is. Nothing was booked. The %3$s lines marked "Count again" were counted earliest: count them again close together, one after the '
            . 'other, and they share one time.',
        'retime_chip' => 'Count again: too many count times',
        'retime_all' => 'Count the marked lines again',
        'what_happens' => 'What happens',
        'left_out' => 'left out',
        'over_units' => 'more than %s units',
        'over_percent' => 'more than %s%% of what the system held',
        'too_old_chip' => 'Counted too long ago',
        'too_old_text' => 'A count older than %s days is not booked. Count it again.',
        'moved_title' => 'Stock moved after you counted it:',
        'moved_row' => '%s: %s units, %s',
        'moved_more' => 'and %s more movements.',
        'does_stale' => 'This item was counted again on %s. Your older count is left out. Count it again if you want yours to stand.',
        'does_ships' => 'If you keep your count, the shelf figure becomes %1$s: your count less the %2$s that left after it.',
        'does_overwrite' => 'If you keep your count, the shelf figure becomes %1$s and the %3$s units that came in or were corrected after it are '
            . 'overwritten. Someone is then asked to look at it on Differences.',
        'as_counted_chip' => 'You chose to keep this count',
        'recount' => 'Count again',
        'as_counted' => 'Keep my count',
        'make_final_button' => 'Make the count final',
        'make_final_blocked' => 'Answer the marked lines first: count each again, or keep your count.',
        // Differences
        'rules_link' => 'Approval rules',
        'second_none' => 'Anyone who counts stock may answer, also for their own count. Whether a second person is needed is set on',
        'second_over' => 'A difference of more than %s units needs a second person: not the one who counted it. The rule is on',
        'second_all' => 'Every difference needs a second person: not the one who counted it. The rule is on',
        'no_differences' => 'No count difference is waiting.',
        'no_differences_text' => 'A difference above the limits shows here when its sheet is made final.',
        'differences_board' => 'Differences by kind',
        'differences_note' => '%s waiting, newest first.',
        'differences_more' => 'The newest %s of each kind are shown: answer them and the older ones move up.',
        'differences_foot' => 'Accept keeps the count. Reject makes a new record that puts that one count back; the sheet and its other lines stay.',
        'counted_by' => 'Counted by',
        'why' => 'Why it waits',
        'why_after' => 'The count overwrote %s units that were booked after it (%s movements).',
        'why_near' => '%s parcels left within ten minutes of the count.',
        'answer' => 'Your answer',
        'answer_note' => 'Why (3 words or more help the next person)',
        'accept' => 'Accept the count',
        'reject' => 'Reject: put it back',
        'no_sheet' => 'not counted on a sheet',
        'counted_again' => 'Counted again since: accept it. The newer count already set the shelf figure, so this one cannot be put back.',
        'why_ship_near' => 'Order %s: a parcel left %s, close to the item\'s count time %s. %s',
        'why_unship_near' => 'Order %s: a parcel came back %s, close to the item\'s count time %s. %s',
        // CW-1145 (HY10)
        'why_oo_return' => 'Order %s: its label was cancelled %s; the item was last counted %s. Count the item, then the parcel goes back on hold.',
        'why_oo_late' => 'Order %s: a parcel reported sent %s, before the item\'s count time %s: only its hold was taken off.',
        'near_taken_off' => 'It was taken off the shelf figure.',
        'near_not_taken_off' => 'It was not taken off: the count had already left it out.',
        'near_added' => 'It was added to the shelf figure.',
        'near_not_added' => 'It was not added: the count already had it.',
    ];

    /** After a click on the counting pages: what happened and what comes next. */
    public const COUNT_NOTICE = [
        'opened' => 'The sheet is open. Scan or find each item and enter what you count.',
        'lines' => 'Saved: %s lines changed.',
        'lines_same' => 'Nothing changed: every quantity was already saved.',
        'added' => 'Added to the sheet. Enter what you counted.',
        'uploaded' => 'Done: %s lines were filled in from the file. Nothing is booked yet: check the differences, then make it final.',
        'posted' => 'Done: %s is final and the shelf figures are booked.',
        'posted_check' => 'Done: %s is final and the shelf figures are booked. Some differences are above the limits and wait on Differences.',
        'stopped' => 'Stopped. The sheet is kept with its reason; nothing was booked.',
        'cancelled' => 'Done: %s cancels the sheet, and every figure is put back.',
        'cancel_waits' => 'The cancellation waits for a reviewer\'s OK: it puts back more than the limit. Nothing is put back until they say OK.',
        'accepted' => 'Accepted: the count stays.',
        'rejected' => 'Rejected: %s puts that count back. Count the item again on a new sheet.',
        'rejected_already' => 'Rejected. That count had been put back already, so nothing more was booked.',
        'recount' => 'The line is empty again. Go back to the sheet and enter the new count.',
        'as_counted' => 'Kept: this line will be booked as you counted it.',
        'recount_times' => 'The %s marked lines are empty again. Go back to the sheet and enter their new counts, one after the other.',
    ];

    /** The counting pages' refusals, by the service's code ("Nothing was saved." where nothing was). */
    public const COUNT_ERROR = [
        'nothing_counted' => 'No line of this sheet has a quantity yet. Nothing was booked. Enter what you counted first.',
        'moved_since' => 'Stock of line %s moved after it was counted. Nothing was booked. For each such line choose: count it again, or keep your count.',
        'moved_meanwhile' => 'Stock of line %s moved in the very moment you made the sheet final. Nothing was booked. Look at the differences again.',
        'count_too_old' => 'Line %s was counted more than %s days ago, which is too old to book. Nothing was booked. Count it again.',
        'bad_counted_at' => 'The time it was counted must be a date and time that is not after now and not more than %s days ago. Nothing was saved.',
        'too_many_lines' => 'A count sheet holds at most %s items. Nothing was saved. Open another sheet for the rest.',
        'bad_next' => 'How many is a whole number from 1 to %s. Nothing was opened.',
        'counted_again' => 'This item was counted again after this count, and the newer count already set the shelf figure. Nothing was put back. '
            . 'Accept this difference with a note instead.',
        'line_counted_again' => 'The item of line %s was counted again after this sheet, and the newer count already set its shelf figure. Nothing was '
            . 'changed. Answer the sheet\'s differences one by one instead.',
        'cancel_waiting' => 'A cancellation of this whole sheet waits for a reviewer\'s OK. Nothing was changed. Answer this difference once the reviewer '
            . 'has decided.',
        'accept_only' => 'This is about the time of a count, not a line of a count sheet, so there is nothing to put back. Nothing was changed. Accept '
            . 'it with a note; if the shelf figure is wrong, count the item again.',
        'bad_count_time' => 'The moment line %s was filled in is after now, or before the line was on the sheet. Nothing was saved, and what you '
            . 'typed is still in the boxes. Press Enter again: it is saved with the time now.',
        'too_many_times' => 'This sheet needs more count times than one record holds (more than %s). Nothing was booked. The lines to count again are '
            . 'marked below: count them again close together.',
        'bad_quantity' => 'The quantity of line %s must be a whole number of units, 0 or more. Nothing was saved, and what you typed is still '
            . 'in the boxes. Correct it and press Enter again.',
        'barcode_in_quantity' => 'A barcode went into the quantity box of line %s. Nothing was saved, and what you typed is still in the boxes. '
            . 'Clear that box, then scan into "Barcode or CW number" at the top.',
        'unknown_line' => 'This sheet has no line %s. Nothing was saved. Reload the page.',
        'line_put_back' => 'Line %s of this sheet was already put back on its own, so the sheet cannot be cancelled as a whole. Nothing was changed. '
            . 'Reject its other differences one by one instead.',
        'not_draft' => 'This sheet is not open any more, so it cannot be changed. Nothing was saved.',
        'version_conflict' => 'The sheet changed after this page was drawn (a quantity was entered, perhaps in another tab). Nothing was booked. '
            . 'Look at the differences again.',
        'sheet_changed' => 'The sheet changed after this page was drawn. Nothing was booked. Look at it again.',
        'nothing_ticked' => 'Tick the items to count first. Nothing was opened.',
        'bad_mode' => 'Choose one of the buttons to open a sheet. Nothing was opened.',
        'warehouse_required' => 'Choose the warehouse first. Nothing was opened.',
        'unknown_sku' => 'One of these items does not exist any more. Nothing was saved. Reload the page.',
        'merged_item' => 'One of these items was joined into another one. Nothing was saved. Count that other item.',
        'no_file' => 'Choose the file first. Nothing was saved.',
        'bad_file' => 'This file cannot be read as a count sheet. Nothing was saved. It needs the columns of the downloaded sheet: the CW number and '
            . '"counted".',
        'upload_failed' => 'The file did not arrive. Nothing was saved. Try again.',
        'too_many_rows' => 'The file has too many rows for one sheet. Nothing was saved.',
        'note_required' => 'Say why, in a few words (3 characters or more). Nothing was changed.',
        'not_open' => 'This difference is not waiting any more: someone answered it already. Nothing was changed.',
        'own_count' => 'You counted this line, or opened or finished its sheet. A second person must answer this one.',
        'role_not_allowed' => 'Only people who count stock can do this. Nothing was changed.',
        'admin_cannot_post' => 'An Admin never counts stock or answers count differences. Nothing was changed.',
        'not_from_sheet' => 'This count was not made on a count sheet, so it cannot be put back here. Nothing was changed. You can accept it with a note.',
        'nothing_to_put_back' => 'There is nothing to put back: the count changed nothing, it was put back already, or its sheet was cancelled. '
            . 'Nothing was changed.',
        'unknown_review' => 'We cannot find that difference. Nothing was changed.',
        'bad_answer' => 'Choose Accept or Reject. Nothing was changed.',
        'not_reversible' => 'This record cannot be cancelled. Nothing was changed.',
    ];

    /**
     * Each kind of stock record (StockOps::KINDS): its names, its list and its create form. Controllers hand the kind's array to the
     * views (no template types a word).
     */
    public const STOCK_KIND = [
        'in' => [
            'tab' => 'Stock in', 'one' => 'Stock in', 'many' => 'Stock in records', 'lower' => 'stock in',
            'start' => 'Start a stock in', 'start_button' => 'Start the stock in',
            'start_text' => 'Stock that comes in without a supplier delivery: opening stock, stock found, a trade customer\'s return. A delivery from a supplier is booked in Purchasing › Goods in.',
            'how' => ['Choose the warehouse and why the stock comes in.', 'Scan or find each product and say how many units. Add the cost of a unit when you know it.',
                'Make it final: the units are added to the warehouse at once.'],
            'none' => 'No stock in records yet.', 'none_text' => 'Start one above when stock comes in without a supplier delivery.',
            'goods_in' => 'A delivery from a supplier?', 'goods_in_link' => 'Book it in Goods in',
            'final_button' => 'Make it final: add the stock', 'final_does' => 'The units are added to the warehouse now. A mistake is put right by cancelling the record.',
        ],
        'out' => [
            'tab' => 'Stock out', 'one' => 'Stock out', 'many' => 'Stock out records', 'lower' => 'stock out',
            'start' => 'Start a stock out', 'start_button' => 'Start the stock out',
            'start_text' => 'Stock that leaves without a website sale: samples, staff use, a trade sale, goods sent for repair or return.',
            'how' => ['Choose the warehouse and why the stock goes out. A sample or staff use names the person it was given to.',
                'Scan or find each product and say how many units.', 'Make it final: the units are taken off the warehouse at once, at the average cost.'],
            'none' => 'No stock out records yet.', 'none_text' => 'Start one above when stock leaves without a website sale.',
            'final_button' => 'Make it final: take the stock off', 'final_does' => 'The units are taken off the warehouse now. A mistake is put right by cancelling the record.',
        ],
        'adjust' => [
            'tab' => 'Adjustments', 'one' => 'Adjustment', 'many' => 'Adjustments', 'lower' => 'adjustment',
            'start' => 'Start an adjustment', 'start_button' => 'Start the adjustment',
            'start_text' => 'Put the stock figure right: stock found, lost or damaged, a correction, or a write-off. Each line says why.',
            'how' => ['Choose the warehouse.', 'Scan or find each product, type + for units found or - for units gone, and choose why.',
                'Make it final. Units gone for good are booked as a write-off; a big adjustment may wait for a reviewer\'s OK first.'],
            'none' => 'No adjustments yet.', 'none_text' => 'Press New adjustment when the stock figure is wrong.',
            'final_button' => 'Make it final: change the stock', 'final_does' => 'The stock figure changes now, or after a reviewer\'s OK when a rule asks for one.',
        ],
        'transfer' => [
            'tab' => 'Transfers', 'one' => 'Transfer', 'many' => 'Transfers', 'lower' => 'transfer',
            'start' => 'Start a transfer', 'start_button' => 'Start the transfer',
            'start_text' => 'Move stock between two of our warehouses, or between two places of one warehouse (for example a shelf and the overflow room).',
            'how' => ['Choose where the stock leaves and where it goes. Places are optional, unless it stays in one warehouse.',
                'Scan or find each product and say how many units.',
                'Make it final: the units move at once. A move between two places of one warehouse changes no figure; the record says where they went.'],
            'none' => 'No transfers yet.', 'none_text' => 'Start one above when stock moves.',
            'final_button' => 'Make it final: move the stock', 'final_does' => 'The units move now. Whose stock it is never changes.',
            'pdf' => 'Download the transfer note (PDF)',
        ],
        'release' => [
            'tab' => 'Releases', 'one' => 'Release', 'many' => 'Releases', 'lower' => 'release',
            'start' => 'Start a release', 'start_button' => 'Start the release',
            'start_text' => 'Another account\'s stock kept in our building becomes ours when that account invoices it to us. The release moves it into our warehouse and adds the amount to what we owe that account.',
            'how' => ['Choose the other account\'s room and our warehouse it goes to. Type the number of their invoice.',
                'Scan or find each product, say how many units and the agreed price of one unit. The last supplier price, else the average cost, is filled in.',
                'Make it final: the stock moves into our warehouse and the amount is added to the balance owed.'],
            'none' => 'No releases yet.', 'none_text' => 'Start one above when the other account invoices stock to us.',
            'final_button' => 'Make it final: release the stock', 'final_does' => 'The stock moves into our warehouse at the agreed prices and the total is added to what we owe the account.',
            'pdf' => 'Download the release invoice (PDF)',
        ],
    ];

    /** The stock records' lists, pages and forms (StockOpsController). */
    public const STOCK_OPS = [
        // The item page's Move stock and More (docs/decisions.md IV2): the new record is for this item; its add box holds it.
        'for_item' => 'For %s %s: it is put in the add box after you start.',
        'search' => 'Number, reference, note or name',
        'state' => 'Show',
        'any_state' => 'Every record not stopped',
        'stopped' => 'Show stopped drafts too',
        'warehouse' => 'Warehouse',
        'any_warehouse' => 'Every warehouse',
        'clear' => 'Show every record',
        'download' => 'Download for Excel (CSV)',
        'how' => 'How it works',
        'board' => 'Records by status',
        'total_one' => '1 record, newest first.',
        'total_many' => '%s records, newest first.',
        'limit' => 'Only the newest %s are shown: use Search or Show to find older ones.',
        'group_one' => '1 record',
        'group_many' => '%s records',
        'group_total' => 'Total for %s',
        'add_row' => '+ Start a new one',
        'group_reversal' => 'Cancellation records',
        'none_filter' => 'No record matches these filters.',
        'none_filter_text' => 'Your filter hides every record. Clear it to see them all.',
        // columns
        'record' => 'Record',
        'where' => 'Where',
        'why' => 'Why',
        'status' => 'Status',
        'products' => 'Products',
        'units' => 'Units',
        'value' => 'Value',
        'made_by' => 'Made by',
        'next' => 'Next step',
        'no_number' => 'No number yet (draft)',
        'started' => 'Started %s',
        'dated' => 'Dated %s',
        'to' => '%s → %s',
        'in_place' => '%s, %s',
        'given' => 'Given to %s',
        'cancels' => 'Cancels %s',
        'reasons_many' => 'Several reasons',
        // next steps
        'next_draft' => 'Not final yet: add the products, then make it final.',
        'next_waiting' => 'Waits for a reviewer\'s OK. Nothing is booked until then.',
        'next_check' => 'Final. A reviewer checks it within the days the rule gives.',
        'next_done' => 'Final. Nothing to do.',
        'next_reversed' => 'Cancelled by %s.',
        'next_reversal' => 'Puts back everything %s did.',
        'next_stopped' => 'Stopped before it was final.',
        // the create form and the header
        'from' => 'From',
        'warehouse_to' => 'Goes to',
        'place' => 'Place (optional)',
        'place_to' => 'Place it goes to',
        'no_place' => 'No place',
        'reason' => 'Why',
        'choose' => 'Choose',
        'given_to' => 'Given to (name)',
        'given_hint' => 'Needed for: %s.',
        'ref' => 'Reference (optional)',
        'ref_short' => 'Reference',
        'ref_release' => 'Their invoice number',
        'date' => 'Date',
        'note' => 'Note (optional)',
        'note_short' => 'Note',
        'other_room' => '%s (another account\'s stock: %s)',
        'no_other' => 'No warehouse holds another account\'s stock yet. Add the room on the Warehouses page as "another account\'s stock" first.',
        'no_other_link' => 'Open Warehouses',
        // the record page
        'facts' => 'About this record',
        'kind' => 'Kind',
        'made' => 'Made',
        'asked' => 'Sent for an OK',
        'final' => 'Final',
        'stopped_at' => 'Stopped',
        'by' => '%s by %s',
        'cancelled_by' => 'Cancelled by',
        'cancel_waiting' => 'a cancellation waiting for an OK',
        'account' => 'Owed to',
        'details' => 'Change the details',
        'save_details' => 'Save the details',
        'add' => 'Add a product',
        'add_q' => 'Scan a barcode, or type a CW number or a name',
        'add_qty' => 'Units',
        'add_qty_adjust' => 'Units (+ found, - gone)',
        'add_cost' => 'Cost of one unit in £ (optional)',
        'add_price' => 'Agreed price of one unit in £',
        'add_price_hint' => 'Leave it empty to take the last supplier price, else the average cost so far.',
        'add_button' => 'Add',
        'choices' => 'Several products match "%s". Choose one:',
        'choose_this' => 'Add this one',
        'lines' => 'Products',
        'no_lines' => 'No products yet. Add the first one above.',
        'line_product' => 'Product',
        'line_units' => 'Units',
        'line_cost' => 'Cost of a unit',
        'line_price' => 'Price of a unit',
        'line_amount' => 'Amount',
        'line_reason' => 'Why',
        'line_stock' => 'Stock here now',
        'line_stock_text' => '%s in the building, %s free',
        'line_average' => 'Average cost so far: %s',
        'line_remove' => 'Remove',
        'save_lines' => 'Save the lines',
        'total' => 'Total',
        'total_units' => '%s units',
        'final_title' => 'Make it final',
        'final_waits' => 'A rule asks for a reviewer\'s OK first for this record: making it final sends it to a reviewer, and nothing is booked until they say OK.',
        'stop_title' => 'Stop this draft',
        'stop_text' => 'A stopped draft is kept, never deleted. It took no number and booked nothing.',
        'stop_why' => 'Why it is stopped',
        'stop_button' => 'Stop this draft',
        'cancel_title' => 'Cancel this record',
        'cancel_text' => 'A final record is never changed or deleted. Cancelling it makes a new record that puts everything back. You can then make a new, correct one.',
        'cancel_why' => 'Why',
        'cancel_note' => 'Note (optional)',
        'cancel_button' => 'Cancel this record',
        'withdraw_title' => 'Take it back to change it',
        'withdraw_text' => 'It is still waiting for a reviewer\'s OK. Taking it back makes it a draft again.',
        'withdraw_button' => 'Take it back',
        'files' => 'Files',
        'no_files' => 'No files yet.',
        'file' => 'File',
        'file_role' => 'What it is',
        'file_button' => 'Add the file',
        'file_hint' => 'A PDF or a photo, at most %s MB. Files are kept, never deleted.',
        'value_note' => 'Values at the average cost so far are an estimate: stock values for the accounts come later.',
        'booked_none' => 'A move between two places of one warehouse changes no figure.',
        'back' => 'Back to %s',
    ];

    /**
     * "Final uses what is on the screen" (docs/decisions.md OV1-OV8): a stock record's and a hand-over's lines and their final button are one
     * form. "Save" keeps a draft; the final button saves what is on the screen, then makes it final.
     */
    /** The quick adjustment screen (docs/decisions.md AG1-AG8; the owner's drawing of 2 Nov 2026). */
    public const ADJ_GRID = [
        'title' => 'New adjustment',
        'why_all' => 'Why, for every line',
        'optional' => 'Optional',
        'product_hint' => 'Type a name or a CW number',
        'col_no' => '#',
        'col_product' => 'Product',
        'col_units' => 'Units (+ / -)',
        'col_why' => 'Why',
        'col_now' => 'Stock now',
        'col_after' => 'After',
        'same' => 'Same as above',
        'product_line' => 'Product',
        'units_line' => 'Units',
        'why_line' => 'Why',
        'after_line' => 'After',
        'remove' => 'Remove this line',
        'list' => 'Matching products',
        'products' => '{n} products',
        'product_one' => '{n} product',
        'found' => '{n} found',
        'gone' => '{n} gone',
        'save' => 'Save for later',
        'free' => '%s free',
        'none' => 'No product found for "%s".',
        'loading' => 'Looking...',
        'failed' => 'The products could not be loaded. Try again.',
        'choose' => 'Line {n}: choose a product from the list, or clear the line.',
        'no_script' => 'This page needs JavaScript switched on in the browser.',
        'note_hint' => 'Needed for this reason',
        'note_needed' => 'Write a note first: this reason needs one. Nothing was saved.',
        'qty_nonzero' => 'Line %d: the units are a whole number, + for units found, - for units gone, never 0. Nothing was saved.',
        'reason_required' => 'Line %d: say why. Nothing was booked.',
    ];

    public const OP_FINAL = [
        'save' => 'Save',
        // A posting refused after its save (the draft keeps the saved lines). %s: the refusal in words, "Nothing was saved." left out.
        'not_final' => 'Saved as a draft, not made final: %s',
        // A record with more lines than one form can carry (max_input_vars): %s is the lines' save button. Its lines come in pages (OV10).
        'too_many' => 'This record has too many lines to save and make final in one go. Save the lines page by page with "%s", then make it final here.',
        'page' => 'Lines %s to %s of %s',
        'prev' => 'Lines before',
        'next' => 'Next lines',
        'unsaved' => 'You have changes on this page that are not saved. They are lost if you go on: save them first, or press the same button again to go on '
            . 'without them.',
    ];

    /** "Nothing was saved." as the refusals say it (left out of OP_FINAL not_final, where the lines were saved). */
    public const NOTHING_SAVED = 'Nothing was saved.';

    /** A stock record's attachment roles (StockOps::FILE_ROLES). */
    public const STOCK_FILE = [
        'delivery_note' => 'Delivery note',
        'supplier_invoice' => 'Invoice',
        'photo' => 'Photo',
        'evidence' => 'Other evidence',
        'generated_pdf' => 'Printed copy',
    ];

    /** Notices after a stock record changed. */
    public const STOCK_NOTICE = [
        'created' => 'Started. Add the products below, then make it final.',
        'header' => 'Saved: the details are changed.',
        'lines' => 'Saved: the lines are changed.',
        'added' => 'Added: %s, %s units (line %s).',
        'incremented' => 'Added %s units to line %s (%s).',
        'posted' => 'Done: %s is final and the stock is booked.',
        'posted_none' => 'Done: %s is final. It moved no figure: the record says where the stock went.',
        'submitted' => 'Sent for a reviewer\'s OK. Nothing is booked until they say OK.',
        'cancelled' => 'Stopped. The draft is kept with its reason; nothing was booked.',
        'reversed' => 'Done: %s cancels it, and everything is put back.',
        'reversal_submitted' => 'The cancellation waits for a reviewer\'s OK: it puts back more than the limit.',
        'withdrawn' => 'Taken back: it is a draft again. Change it, then make it final.',
        'file' => 'Added: the file is kept with the record.',
        'file_again' => 'This file was already kept with the record: nothing new was added.',
    ];

    /** A stock record's refusals, by the service's code ("Nothing was saved." where nothing was). */
    public const STOCK_ERROR = [
        'warehouse_required' => 'Choose the warehouse. Nothing was saved.',
        'warehouse_inactive' => 'That warehouse is switched off. Nothing was saved. Choose another one.',
        'unknown_warehouse' => 'We cannot find that warehouse. Nothing was saved.',
        'location_mismatch' => 'That place is not inside the warehouse you chose. Nothing was saved.',
        'location_inactive' => 'That place is switched off. Nothing was saved. Choose another one, or none.',
        'not_own_stock' => 'That room holds another account\'s stock: it is not ours to give. Nothing was saved. It becomes ours with a release.',
        'release_from_own' => 'A release comes from another account\'s room. Nothing was saved. Choose that room.',
        'release_to_other' => 'A release goes into one of our own warehouses. Nothing was saved.',
        'owner_differs' => 'These two warehouses hold different owners\' stock, and a transfer never changes whose stock it is. Nothing was saved. Stock from another account comes in with a release.',
        'to_warehouse_required' => 'Choose where the stock goes. Nothing was booked.',
        'same_place' => 'A move inside one warehouse goes from one place to another: choose both places, and two different ones. Nothing was booked.',
        'reason_required' => 'Say why: choose a reason for every line. Nothing was booked.',
        'reason_direction' => 'Line %s: that reason takes stock the other way. Nothing was booked. Choose another reason or change + and -.',
        'reason_not_applicable' => 'That reason is not offered here. Nothing was saved.',
        'reason_inactive' => 'That reason is switched off. Nothing was saved. Choose another one.',
        'given_to_required' => 'Say who it was given to: this reason needs a name. Nothing was booked.',
        'qty_positive' => 'The units are a whole number above 0. Nothing was saved.',
        'qty_nonzero' => 'The units are a whole number: + for units found, - for units gone, never 0. Nothing was saved.',
        'price_required' => 'Line %s has no price: type the agreed price of one unit. Nothing was booked.',
        'cost_not_allowed' => 'Stock that goes out is valued at the average cost: it takes no cost of its own. Nothing was saved.',
        'below_zero' => 'Line %s: %s would go below zero (%s free, %s going out). Nothing was booked. Count it first, or ask a Reviewer about the reason\'s rule.',
        'not_enough_held' => 'Line %s: the room holds only %s of %s. Nothing was booked.',
        'no_lines' => 'There are no products on it yet. Nothing was booked.',
        'bad_line' => 'Every line names a product and its units. Nothing was saved.',
        'too_many_lines' => 'A record has at most %s lines: make it final and start another one. Nothing was saved.',
        'unknown_sku' => 'We cannot find that product. Nothing was saved.',
        'merged_item' => 'That product was joined into another one: use that one. Nothing was saved.',
        'not_found' => 'Nothing matches "%s". Try the barcode, the CW number or other words.',
        'bad_cost' => 'A price is in pounds with at most 6 decimals, like 1.25. Nothing was saved.',
        'bad_field' => 'Something typed is not right: check the fields. Nothing was saved.',
        'not_draft' => 'This record is not a draft any more, so it cannot be changed. Nothing was saved.',
        'version_conflict' => 'Someone changed this record while you had the page open. Nothing was saved. Look at it again, then try again.',
        'not_reversible' => 'This record cannot be cancelled: it is not final, it is cancelled already, or it is itself a cancellation.',
        'reversal_pending' => 'A cancellation of this record already waits for a reviewer\'s OK.',
        'not_withdrawable' => 'Only a record waiting for a reviewer\'s OK can be taken back.',
        'not_requester' => 'Only the person who sent it for the OK can take it back.',
        'note_required' => 'This reason needs a note. Nothing was saved.',
        'bad_cancel_reason' => 'Say why in 3 to 500 characters. Nothing was saved.',
        'file_store_unconfigured' => 'Files cannot be kept on this server yet. Nothing was saved. Ask ' . self::ASK . '.',
        'document_cancelled' => 'A stopped draft takes no files.',
        'admin_cannot_post' => 'Admin cannot keep stock records.',
        'role_not_allowed' => 'Your jobs cannot keep this kind of record.',
    ];

    /** The balance owed to another account (/ui/stock/accounts; OtherAccounts). */
    public const ACCOUNTS = [
        'title' => 'Balance owed',
        'room' => '%s, %s',
        'switched_off' => 'Switched off',
        'ours_now' => 'Holds our own stock now',
        'holds' => 'Holds now',
        'holds_units' => '%s units of %s products',
        'holds_value' => 'About %s at the suggested prices',
        'holds_unpriced' => '%s products have no price yet.',
        'month' => 'Released this month',
        'month_units' => '%s units',
        'balance' => 'Balance owed',
        'credit' => 'They owe us %s',
        'last_paid' => 'Last payment: %s on %s (%s).',
        'release' => 'Release stock',
        'pay' => 'Record a payment to the account',
        'pay_text' => 'A payment lowers the balance owed. It is kept, never deleted: a mistake is reversed with a reason.',
        'amount' => 'Amount in £',
        'paid_on' => 'Paid on',
        'reference' => 'Reference (bank or remittance)',
        'note' => 'Note (optional)',
        'pay_button' => 'Record the payment',
        'history' => 'Releases and payments',
        'no_history' => 'Nothing released or paid yet.',
        'when' => 'When',
        'what' => 'What',
        'amount_col' => 'Amount',
        'ref_col' => 'Reference',
        'who' => 'Who',
        'entry_release' => 'Release %s',
        'entry_release_reversal' => 'Release cancelled: %s',
        'entry_payment' => 'Payment',
        'entry_payment_reversal' => 'Payment reversed',
        'reversed_mark' => 'reversed',
        'reverse' => 'Reverse this payment',
        'reverse_why' => 'Why',
        'reverse_button' => 'Reverse the payment',
        'none' => 'No warehouse holds another account\'s stock.',
        'none_text' => 'When a room in the building keeps another account\'s stock, add it on the Warehouses page as "another account\'s stock". It then shows here with what it holds and what we owe.',
        'none_link' => 'Open Warehouses',
        'paid' => 'Recorded: the payment of %s. The balance owed is now %s.',
        'reversed' => 'Reversed: the balance owed is now %s.',
        'tile_holds' => 'Holds now',
        'tile_month' => 'Released this month',
        'tile_balance' => 'Balance owed',
        'units_sub' => '%s products',
        'month_sub' => '%s units',
        'balance_sub' => 'releases less payments',
        // The report (docs/decisions.md W8): its figures strip and its board of every account.
        'figures' => 'Main figures',
        'units_word' => 'units',
        'account_col' => 'Account',
    ];

    /** The balance owed's refusals, by the service's code. */
    /**
     * Inventory › Doubtful stock (0066; docs/decisions.md DS1-): the page of the items of a store whose stock figure is in doubt, checked on
     * the shelf one at a time ("Save count" books it as a shelf count of that one item; "Not needed" books nothing).
     */
    public const DOUBT = [
        'store' => 'Store',
        'why' => 'Why',
        'all' => 'Every reason',
        'find' => 'Find an item: CW number or name',
        'col_item' => 'Item',
        'col_shop' => 'Shop figure',
        'col_cw' => 'CW now',
        'col_why' => 'Why',
        'col_sold' => 'Sold in 30 days',
        'col_answer' => 'Check',
        'on_shelf' => 'On the shelf',
        'save' => 'Save count',
        'not_needed' => 'Not needed',
        'note' => 'Why it is not needed',
        'list_note' => 'Note: %s',
        'none' => 'Nothing to check',
        'none_text' => 'Every doubtful item of this store has been checked.',
        'none_found' => 'No item to check matches this.',
        'none_found_text' => 'Clear the search or choose every reason.',
        'show_all' => 'Show every item to check',
        'checked_none' => 'Nothing checked yet',
        'checked_none_text' => 'Items appear here once they are checked on the shelf or marked not needed.',
        'col_answered' => 'Answer',
        'col_counted' => 'On the shelf',
        'col_booked' => 'Changed by',
        'col_who' => 'Who',
        'col_when' => 'When',
        'record' => 'Record %s',
        'shown' => 'Items %s to %s of %s',
        'next' => 'Next page',
        'prev' => 'Previous page',
    ];

    /** Why an item is on the Doubtful stock list (stock_doubt.reason). */
    public const DOUBT_WHY = [
        'differs' => 'CW and the shop differ',
        'below_zero' => 'CW below zero',
        'other' => 'Other',
    ];

    /** Where a doubtful item stands (stock_doubt.status). */
    public const DOUBT_STATE = [
        'open' => 'To check',
        'cleared' => 'Checked on the shelf',
        'dismissed' => 'Not needed',
    ];

    /** The line after an answer on Doubtful stock. */
    public const DOUBT_NOTICE = [
        'counted' => 'Counted %s of %s. CW had %s: booked %s.',
        'counted_same' => 'Counted %s of %s. CW had the same: nothing changed.',
        'dismissed' => '%s marked not needed. Nothing was booked.',
    ];

    /** Doubtful stock's refusals, by code: each says that nothing was booked or saved. */
    public const DOUBT_ERROR = [
        'bad_quantity' => 'Type the number of units on the shelf: a whole number, 0 or more. Nothing was booked.',
        'barcode_in_quantity' => 'That is a barcode, not a number of units. Nothing was booked. Type how many are on the shelf.',
        'note_required' => 'Say in 3 to 500 characters why it is not needed. Nothing was saved.',
        'doubt_settled' => 'Someone already checked this item. Nothing more was booked.',
        'counted_later' => 'This item was counted again a moment ago, with a later time. Nothing was booked. Look at the shelf again and save.',
        'unknown_doubt' => 'There is no such item to check. Nothing was booked. Reload the page.',
        'no_selling_warehouse' => 'This store sells from no warehouse, so the shelf figure has nowhere to go. Nothing was booked.',
        'merged_item' => 'This item was joined into another one. Nothing was booked. Mark it not needed and check the other item.',
        'unknown_sku' => 'This item does not exist any more. Nothing was booked. Mark it not needed.',
        'moved_since' => 'Stock of this item moved while you saved. Nothing was booked. Save again.',
        'moved_meanwhile' => 'Stock of this item moved while you saved. Nothing was booked. Save again.',
        'idempotency_key_busy' => 'This item is being saved in another window. Nothing more was booked. Look again in a moment.',
        'role_not_allowed' => 'Your jobs cannot check stock on the shelf. Nothing was booked.',
        'admin_cannot_post' => 'Admin cannot check stock on the shelf. Nothing was booked.',
        'staff_required' => 'Only a person can check stock on the shelf. Nothing was booked.',
    ];

    public const ACCOUNT_ERROR = [
        'bad_amount' => 'The amount is in pounds above 0, like 1250.00. Nothing was saved.',
        'bad_date' => 'The date it was paid is a day up to today. Nothing was saved.',
        'bad_reference' => 'Type the payment\'s reference (1 to 100 characters). Nothing was saved.',
        'bad_reason' => 'Say why in 3 to 500 characters. Nothing was saved.',
        'more_than_owed' => 'The payment is more than the %s owed. Nothing was saved. Check the amount.',
        'nothing_owed' => 'Nothing is owed to this account. Nothing was saved.',
        'unknown_account' => 'That warehouse holds no other account\'s stock. Nothing was saved.',
        'unknown_entry' => 'We cannot find that payment. Nothing was changed.',
        'not_a_payment' => 'Only a payment is reversed here: a release is cancelled on its own page. Nothing was changed.',
        'already_reversed' => 'This payment is reversed already. Nothing was changed.',
        'role_not_allowed' => 'Your jobs cannot record payments. Nothing was saved.',
        'admin_cannot_post' => 'Admin cannot record payments. Nothing was saved.',
    ];

    /** The transfer note and the release invoice (StockOpPdf): plain words, printed. */
    public const STOCK_PDF = [
        'transfer_title' => 'Transfer note %s',
        'release_title' => 'Release invoice %s',
        'draft' => '(draft, not final)',
        'from' => 'From',
        'to' => 'To',
        'date' => 'Date',
        'made_by' => 'Made by',
        'final_by' => 'Final by',
        'note' => 'Note',
        'seller' => 'Sold by',
        'buyer' => 'Bought by',
        'their_ref' => 'Their invoice number',
        'line' => '#',
        'code' => 'CW number',
        'product' => 'Product',
        'units' => 'Units',
        'price' => 'Price of a unit',
        'amount' => 'Amount',
        'total' => 'Total',
        'picked' => 'Picked by: ____________________',
        'received' => 'Received by: ____________________',
        'pounds' => 'Prices in pounds. The stock moved from %s to %s when this release was made final, and the total was added to what we owe %s.',
        'moves_none' => 'A move between two places of one warehouse: no stock figure changes.',
        'cancelled' => 'Cancelled by %s.',
    ];

    /**
     * The Items and Inventory pages on the approved redesign of 30 Oct 2026 (docs/decisions.md RD-A1+): the lists' titles, columns, groups,
     * status labels and Show choices as the artboards Items, Item, Inventory (Adjustments) and Counts (Stock counts) name them.
     */
    public const INV_LIST = [
        'show' => 'Show',
        'more' => 'More',
        'more_filters' => 'More filters',
        'filter_button' => 'Show these',
        'filtered' => 'Chosen filters',
        'clear' => 'Clear the filters',
        // Items (the artboard Items)
        'items' => 'Items',
        'new_item' => 'New item',
        'items_search' => 'Search name, brand, barcode or CW number',
        'all_items' => 'All items',
        'holding' => 'Holding stock',
        // Items is one list of every item since 17 Nov 2026 (docs/decisions.md IL1): no groups by card, no status column, and so no Show choices
        // for the card groups (Not confirmed, Blocked: RD-F3); those filters stay under More.
        'by_hand' => 'Made by hand',
        'col_item' => 'Item',
        'col_on_hand' => 'On hand',
        'state' => 'State',
        // Adjustments (the artboard Inventory: Adjustments) and Transfers
        'adjustments' => 'Adjustments',
        'kinds_all' => 'All kinds', // Adjustments' first Show choice (the Inventory artboard, DG1)
        'kinds_in' => 'Stock in',
        'kinds_out' => 'Stock out',
        'kinds_adjust' => 'Corrections',
        'kinds_release' => 'Releases',
        'kind_in' => 'Stock in',
        'kind_out' => 'Stock out',
        'kind_adjust' => 'Correction',
        'kind_release' => 'Release',
        'kind_transfer' => 'Transfer',
        'col_adjustment' => 'Adjustment',
        'col_transfer' => 'Transfer',
        'col_kind' => 'Kind',
        'col_reason' => 'Reason',
        'col_units' => 'Units',
        'col_from' => 'From',
        'col_to' => 'To',
        'reason_lines' => 'On each line',
        'g_waiting' => 'Waiting for an OK',
        'g_draft' => 'Draft',
        'g_week' => 'Done this week',
        'g_earlier' => 'Done before this week',
        'goods_in' => 'A delivery from a supplier: Goods received',
        // Stock counts (the artboard Inventory: Stock counts): the board, its Show and its bar
        'counts' => 'Stock counts',
        'view_items' => 'Items to count',
        'view_sheets' => 'Count sheets',
        'view_differences' => 'Differences',
        'list_size' => 'How many to list',
        'plan_days' => 'Change the plan (every item every %s days)',
        'count_ticked' => 'Count the ticked items',
        'col_sheet' => 'Sheet',
        'col_where' => 'Where',
        'col_lines' => 'Counted',
        'col_opened_by' => 'Opened by',
        'col_difference' => 'Difference',
        'col_counted_by' => 'Counted by',
        'col_why' => 'Why it waits',
        'col_answer' => 'Answer',
        'held_counted' => '%s on record, %s counted',
        'rules_link' => 'Approval rules',
        'changed_units' => '%s units changed',
        // The other Items pages (Item groups, Multipacks, Barcodes)
        'packs_on' => 'Pack items',
        'packs_all' => 'Pack items, switched off too',
        // The other Inventory pages (Reserved stock, Stock history, Stock on hand)
        'products_n' => '%s products',
        'kept_until' => 'Kept until %s',
    ];

    /** The item page on the approved redesign of 30 Oct 2026 (artboard Item; docs/decisions.md RD-A4): one page in sections, no tab row. */
    public const ITEM_PAGE = [
        'add_supplier' => 'Supplier', // the Suppliers card's "+ Add" (DG3): the supplier to add this item to
        'add_supplier_go' => 'Next',
        'more' => 'More',
        'stock' => 'Stock',
        'sells_week' => 'Sells about %s a week',
        'details' => 'Details',
        'change' => 'Change',
        'g_product' => 'PRODUCT',
        'g_buying' => 'BUYING',
        'g_legal' => 'LEGAL',
        'strength' => 'Strength',
        'mg' => '%s mg',
        'size' => 'Size',
        'ml' => '%s ml',
        'kind' => 'Kind',
        'added' => 'Added',
        'main_supplier' => 'Main supplier',
        'buys_in' => 'Buys in',
        'avg_cost' => 'Average cost',
        'none_yet' => 'None yet',
        'card' => 'Card',
        'not_known' => 'not known',
        'history' => 'Recent stock history',
        'all_history' => 'All history',
        'no_history' => 'No stock changes yet.',
        'listings' => 'Store listings',
        'matching' => 'Matching',
        'listing_line' => '%s · variant %s · %s',
        'listing_change' => 'Change',
        'match' => 'Match…',
        'barcodes' => 'Barcodes',
        'add' => '+ Add',
        'single' => 'single',
        'box_of' => 'box of %s',
        'barcode_change' => 'Change',
        'not_usable' => 'cannot be used',
        'suppliers' => 'Suppliers',
        'main' => 'Main',
        'last_price' => 'last price %s',
        'no_suppliers' => 'No supplier yet.',
        'not_used' => 'Not used any more',
        'f_each' => 'Stock in each warehouse',
        'f_selling' => 'Selling on the stores',
        'f_groups' => 'Item group and packs',
    ];

    /**
     * A product's own name in CW, on its page (docs/decisions.md IR1-IR6; the owner, 12 Nov 2026): the Name part of Details and its form, for
     * the people who may change product cards, and the line a rename leaves in the page's history.
     */
    public const ITEM_NAME = [
        'title' => 'NAME',
        'change' => 'Change the name',
        'new' => 'New name',
        'hint' => 'CW\'s own name only, at most %s characters. The websites keep their product names, and the stock, CW number, barcodes and matches stay '
            . 'as they are.',
        'save' => 'Save the name',
        'h_renamed' => 'name changed from "%s" to "%s"',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // The spot check (KeySample)

    /** A member of a spot check (SamplesController::STATE_LABELS keys). */
    public const SAMPLE_STATE = [
        'open' => 'Not checked yet',
        'confirmed' => 'Confirmed',
        'rejected' => 'Marked wrong',
        'waiting_second' => 'Waiting for a second OK',
        'needed_second' => 'Confirmed with a second OK',
        'superseded' => 'Replaced by a newer suggestion',
        'decided_otherwise' => 'Decided another way',
        'confirmed_by_other' => 'Checked by someone else',
        'confirmed_not_by_lead' => 'Confirmed, but not as a matching lead',
        'changed_since' => 'Changed since',
    ];

    /** A whole spot check. */
    public const SAMPLE_RESULT = [
        'waiting' => 'In progress',
        'passed' => 'All right: ready to confirm the rest',
        'failed' => 'Failed: check the rest one by one',
        'unusable' => 'All right, but cannot be used (ask ' . self::ASK . ')',
    ];

    /** The answers on a spot-check member (compare.md §2.1: "Not a match" has a second step before anything is saved). */
    public const SPOT = [
        'yes' => 'Yes, same product',
        // The page reloads with "Done" and the button to the next one (the redirect after a decision is unchanged).
        'yes_sub' => 'Matches it. One more yes for the spot check.',
        'no' => 'Not a match',
        'no_sub' => 'Stops the bulk link for good',
        'no_confirm_title' => 'This stops the bulk link for good.',
        'no_confirm_text' => 'One wrong answer fails the whole spot check. Then the other strong matches must be checked one at a time.',
        'no_confirm_what' => 'Then say what it is instead: wrong product, a new product, not a real product, or another warehouse product.',
        'no_confirm_button' => 'Yes, it is not a match: stop the bulk link',
        'unsure' => 'Not sure',
        'unsure_sub' => 'Leaves it for later. Nothing is saved.',
        // The answers written out (design B: "What each answer does")
        'does_yes' => 'The website product is matched to %s. When all %s are yes, the rest can be confirmed together.',
        'does_no' => 'Nothing is matched yet: next you say what it is instead. The spot check then fails for good: the other strong matches are not confirmed together, and are checked one at a time instead.',
        'does_unsure' => 'Nothing is saved. It stays in the spot check for later. All %s need a yes before the rest can be confirmed together.',
        // The spot-check box on a member's page
        'box' => 'Spot check %s: number %s of %s',
        'mine' => 'Say yes only if it is right. If you mark it wrong or change it, "confirm the rest together" is cancelled for this spot check.',
        'other' => '%s is checking this one in a spot check. Please do not decide it.',
        'other_text' => 'A decision by anyone else fails the spot check, so the answer forms are not shown here.',
        // A member answered "yes" already (its suggestion is closed): any change of its match fails the spot check as well.
        'other_done' => '%s checked this one in a spot check. Please do not change its match.',
        'other_done_text' => 'Any change to this match fails the spot check, so the forms to change it are not shown here.',
        'mine_done' => 'You said yes to this one. If you change its match now, "confirm the rest together" is cancelled for this spot check.',
        'change' => 'Change this match: stops the bulk link for good',
        'change_button' => 'Change it: stop the bulk link',
        // "Not a match" when another warehouse product is picked: matching it fails the spot check too (it is not the suggestion).
        'instead_link' => 'It is %s instead: match to it',
        'picked_other' => 'You are looking at %s. "Yes, same product" still matches the suggested product, %s. If it is %s instead, use "Not a match".',
        'to_answers' => 'Go to the answers',
        'next' => 'Check the next one (%s of %s)',
        'all_answered' => 'Every match of this spot check has an answer.',
        'back' => 'Back to the spot check',
        'progress' => '%s of %s checked',
        'legend_yes' => 'Yes: %s',
        'legend_wrong' => 'Wrong or changed: %s',
        'legend_now' => 'This one: number %s',
        'legend_todo' => 'Still to do: %s',
        'block_yes' => 'Number %s: yes',
        'block_wrong' => 'Number %s: wrong or changed',
        'block_now' => 'Number %s: this one',
        'block_todo' => 'Number %s: not checked yet',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 1.6 Buying

    /** A purchase order's state (Document status + PurchaseOrders::STATES). */
    public const PO_STATE = [
        // The words of the approved PO list, PO_View and GI_List (docs/decisions.md DC16).
        'draft' => 'Draft',
        'awaiting_approval' => 'Waiting for approval',
        'approved' => 'Confirmed, not sent',
        'sent' => 'Sent',
        'part_received' => 'Part received',
        'received' => 'Received',
        'closed' => 'Closed',
        'cancelled' => 'Cancelled',
    ];

    /** A saved order's progress steps (RD-B4, the approved PurchaseOrder.dc.html), in PurchaseOrdersController::steps() order. */
    public const PO_STEP = [
        'approved' => 'Approved',
        'sent' => 'Sent to supplier',
        'received' => 'Received',
        'invoiced' => 'Invoiced',
        'not_yet' => 'Not yet',
        'unit_one' => '%s unit',
        'units' => '%s units',
        'units_of' => '%s of %s units',
        'done' => 'done',
        'now' => 'now',
    ];

    /** Words on the purchase-order pages. */
    public const PO = [
        'confirm' => 'Confirm order',
        // Over the approval limit the order is not confirmed at once: it goes to a reviewer first (correction f, 7 Oct).
        'confirm_over_limit' => 'Ask a reviewer to OK this order',
        'confirm_over_limit_note' => 'This order is over the approval limit. A reviewer must OK it before it gets its PO number.',
        'sent' => 'I have sent it',
        'send_how' => 'How did you send it?',
        'send_again' => 'Record another sending',
        'no_email' => 'CW does not send e-mails.',
        'amend' => 'Correct',
        'close' => 'Close: stop waiting for the rest',
        'cancellation' => 'cancellation record',
        'draft_title' => 'Draft (no PO number yet)',
    ];

    /** How an order was sent (PurchaseOrders::SEND_VIA keys). */
    public const SEND_VIA = [
        'email' => 'By e-mail',
        'portal' => 'On the supplier\'s website',
        'phone' => 'By phone',
        'in_person' => 'In person',
        'imported' => 'Brought in from ERPNext',
        'other' => 'Another way',
    ];

    /**
     * Why an order was cancelled or corrected: only a FALLBACK. The order screens show each reason's own name from the Reasons page
     * (PurchaseOrdersController::reasonLabel; review finding I6), which the owner renames there; these words are used only for a
     * reason without a name to show.
     */
    public const REASON = [
        'not_needed' => 'Not needed any more',
        'supplier_cannot_supply' => 'Supplier cannot supply',
        'entered_in_error' => 'Made by mistake',
        'duplicate' => 'Ordered twice',
        'po_amended' => 'Replaced by a corrected order',
        'other' => 'Other (write why below)',
    ];

    /** Suppliers::STATUSES: can we order from it? */
    public const SUPPLIER_STATUS = [
        'draft' => 'Draft',
        'pending_approval' => 'Waiting for a reviewer\'s OK',
        'active' => 'Can order',
        'inactive' => 'Stopped',
    ];

    /** Why something waits for a reviewer (review_task.reason). */
    public const CHECK_REASON = [
        'new_supplier' => 'New supplier',
        'reactivation' => 'Supplier to be used again',
        'import_route' => 'Duty-stamp arrangement changed',
        'over_limit' => 'Over the approval limit',
        'over_value' => 'Over the approval limit',
        'positive_without_supplier_doc' => 'Stock added without a supplier document',
        'over_size' => 'Bigger than the size that needs an OK first',
        'supplier_changed' => 'Supplier details changed',
        'all_documents' => 'Every order is checked',
        'company_changed' => 'Company details changed',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'over_difference' => 'Invoice does not match by more than the limit',
    ];

    /** review_task.kind. */
    public const CHECK_KIND = [
        'approval' => 'Needs your OK before anything happens',
        'review' => 'Already done: please check it',
    ];

    /** document.review_state. */
    public const REVIEW_STATE = [
        'not_required' => 'No check needed',
        'pending' => 'Reviewer check: waiting',
        'approved' => 'Reviewer check: OK',
        'rejected' => 'Reviewer check: not OK',
    ];

    /** review_task.state. */
    public const TASK_STATE = [
        'open' => 'Waiting',
        'approved' => 'OK',
        'rejected' => 'Not OK',
        'withdrawn' => 'Cancelled by the person who asked',
    ];

    /** Document::STATUSES. */
    public const DOC_STATUS = [
        'draft' => 'Draft',
        'awaiting_approval' => 'Waiting for OK',
        'posted' => 'Final',
        'reversed' => 'Cancelled',
        'cancelled' => 'Stopped before it was final',
    ];

    /** ReorderController::FLAG_TEXT keys. */
    public const REORDER_FLAG = [
        'urgent' => 'Will run out',
        'no_supplier' => 'No main supplier – set one',
        'supplier_draft' => 'Supplier not approved yet',
        'supplier_pending_approval' => 'Supplier waiting for a reviewer\'s OK',
        'supplier_inactive' => 'Supplier stopped',
        'no_price' => 'No price yet',
        'merged' => 'Replaced by another product',
        'do_not_reorder' => 'Never suggested',
        'own_item' => 'A shop\'s own item: never ours to buy', // CW-1153 (VB16)
        'no_history' => 'No sales data',
        'site_stock_unreliable' => 'Website stock may be wrong',
        'in_draft' => 'On a draft order already',
        'discontinued' => 'Not sold any more (product card)',
        // Correction d (7 Oct): until IM6/IM10 enforce the block, the product is still on sale: say so.
        'card_blocked' => 'Blocked: a person must confirm its product card. It is still on sale on the website: take it off by hand.',
        'card_warning' => 'Product card has a warning',
    ];

    /** Plain names of the settings (app_setting keys); SETTING_HELP says what each does (the raw description is the fallback). */
    public const SETTING = [
        // "Claude reads the upload" (0082; docs/decisions.md AI7, AI8).
        'ai.read_uploads' => 'Claude reads uploaded PDFs and photos',
        'ai.anthropic_api_key' => 'Anthropic API key',
        'ai.model' => 'Claude model',
        'ai.effort' => 'How hard Claude thinks',
        'ai.monthly_limit_gbp' => 'Most Claude may cost in a month',
        'ai.price_input_gbp_per_mtok' => 'Model price: a million tokens sent',
        'ai.price_output_gbp_per_mtok' => 'Model price: a million tokens written',
        // Stock counting (pack A2a, 0029; docs/decisions.md CT4, CT6, CT10).
        'counts.plan_days' => 'Days between two counts of an item',
        'counts.sheet_shows_stock' => 'Count sheets show what the system holds',
        'counts.review_over_units' => 'Check a count difference above this many units',
        'counts.review_over_percent' => 'Check a count difference above this percent',
        'counts.time_window_max_minutes' => 'Share a count time within this many minutes',
        // The adjustment page (0065; docs/decisions.md AJ9).
        'stock.adjust_opens_on' => 'Reason a new adjustment opens on',
        // CW-1180 (0081; docs/decisions.md NR1).
        'stock.cancel_not_restockable' => 'A cancelled paid item the store marked "don\'t restock"',
        // the swap release (0093; docs/decisions.md SW13).
        'stock.cancel_reason_rule' => 'A cancelled item the store says is not on the shelf',
        // the swap release (0092; docs/decisions.md SW24).
        'profit.swap_rule' => 'Swaps in the profit',
        // CW-1153 (0083; docs/decisions.md VB3).
        'stock.own_items_shop' => 'The shop whose own items are listed',
        // Who is here on a draft order (0070; docs/decisions.md LV9).
        'live.mode' => 'Working together on a draft order',
        'live.poll_seconds' => 'Seconds between two checks while others have the draft open',
        'live.alone_seconds' => 'Seconds between two checks while nobody else has it open',
        'live.gone_seconds' => 'Seconds before a person who left is no longer shown',
        'company.legal_name' => 'Company name (legal)',
        'company.trading_name' => 'Trading name',
        'company.address' => 'Registered address',
        'company.company_number' => 'Company number',
        'company.vat_number' => 'VAT number',
        'company.phone' => 'Phone',
        'company.email' => 'E-mail',
        'company.delivery_address' => 'Delivery address',
        'company.confirmed' => 'Company details confirmed',
        'costs.site_writeback' => 'Copy CW costs to the websites',
        'suppliers.approval_due_days' => 'Days a reviewer has to approve a supplier',
        'suppliers.change_review' => 'A reviewer checks changed suppliers',
        'suppliers.need_address' => 'A supplier needs an address', // 0062 (SD1)
        'suppliers.need_contact' => 'A supplier needs an e-mail or phone',
        'suppliers.need_payment_terms' => 'A supplier needs payment terms',
        'suppliers.need_due_diligence' => 'A supplier needs a due-diligence check',
        'po.terms' => 'Terms printed on orders',
        'po.default_vat_code' => 'VAT code for new order lines',
        'po.over_delivery_tolerance_pct' => 'Extra delivered we still accept (%)',
        'reorder.default_lead_days' => 'Delivery days (when nothing else says)',
        'reorder.default_review_days' => 'Order every N days (when the supplier does not say)',
        'reorder.default_safety_days' => 'Spare days of stock',
        'reorder.short_window_days' => 'Recent sales period (days)',
        'reorder.long_window_days' => 'Longer sales period (days)',
        'reorder.short_weight' => 'Weight of the recent sales',
        'reorder.min_valid_days_short' => 'Fewest usable days (recent sales)',
        'reorder.min_valid_days_long' => 'Fewest usable days (longer period)',
        'reorder.spike_cap_multiple' => 'Very high day: times a normal day',
        'reorder.spike_cap_floor' => 'Very high day: never lowered below',
        'reorder.promo_price_drop' => 'Promotion check: price drop',
        'reorder.promo_units_uplift' => 'Promotion check: sold more',
        'reorder.promo_min_units' => 'Promotion check: at least this many sold',
        'reorder.stale_history_days' => 'Sales data is old after (days)',
        // --- Pack G
        'reorder.own_sales_stores' => 'Stores whose sales come from CW\'s own record',
        'reorder.refresh_minutes' => 'Work out the reorder list every N minutes',
        'reorder.refresh_chunk_items' => 'Products worked out together in one step',
        'reorder.refresh_inline_max_items' => 'Most products worked out at once after a click',
        'reorder.demand_hour' => 'Hour (UK) of the nightly sales work-out',
        'reorder.fold_refold_days' => 'Days of own sales read again each night',
        'reorder.fold_days_per_run' => 'Most days of own sales read in one run',
        'reorder.low_stock_bulk_max' => 'Most products in one low-stock click',
        'reorder.draft_skip_no_price' => 'Draft orders leave out products without a price',
        'reorder.own_store_silent_days' => 'A shop is silent after this many days without a sale', // CW-1211 (PG24)
        'reorder.own_stock_from' => 'First day CW\'s stock is used for sold-out days', // CW-1211 (PG25)
        // --- end of Pack G
        // Buy for N days (0061, BF5)
        'reorder.buy_for_presets' => 'Buy for: the choices offered (days)',
        'reorder.buy_for_min_days' => 'Buy for: fewest days',
        'reorder.buy_for_max_days' => 'Buy for: most days',
        'receiving.unstamped_refusal_from' => 'Unstamped goods refused from',
        'receiving.duty_pence_per_ml' => 'Vaping duty (pence per ml)',
        'receiving.backdate_max_days' => 'Days back a delivery may be dated',
        'receiving.mode_after_out_of_stock' => 'Selling mode after Out-Of-Stock',
        'receiving.price_gap_pct' => 'Price far from the order (%)', // 0099 (CW-1237, GIP4)
        'site_writer.receipt_mode_sites' => 'Websites where a delivery sets the selling mode',
        'approvals.supplier_activation' => 'New suppliers need a reviewer\'s OK',
        'approvals.match_multiple' => 'Matches where 1 sale is not 1 product need a second OK',
        'approvals.match_counted' => 'Joining counted products needs a second OK',
        'approvals.company_own_change' => 'Own change of the company details is checked',
        'approvals.staff_grant' => 'Giving Admin, Reviewer or People manager needs a reviewer\'s OK',
        'approvals.staff_reset' => 'Resetting the sign-in of an Admin, a Reviewer or a People manager needs a reviewer\'s OK',
        'staff.setup_max_fails' => 'Wrong tries before a sign-in set-up closes',
        'staff.sign_in_address' => 'Sign-in address',
        'approvals.spot_check_size' => 'Matches in a spot check',
        'approvals.mapping_bulk_second_ok' => 'Matches confirmed from a ticked list need a second OK',
        'mapping.bulk_confirm_bands' => 'Match strengths that may be confirmed together',
        'mapping.bulk_max_rows' => 'Most products in one bulk action',
        'mapping.by_item_page_size' => 'Items on a page of By item',
        'mapping.new_variants_days' => 'Days New variants looks back',
        'mapping.arrival_stores' => 'Stores whose new variants the computer checks',
        'mapping.arrival_main_store' => 'The main store',
        'mapping.arrival_bulk_confirm' => 'Matches from the check on arrival may be confirmed from a ticked list',
        'mapping.arrival_max_per_run' => 'Most variants one run of the check looks at',
        'mapping.arrival_max_seconds' => 'Longest one run of the check may take, in seconds',
        'mapping.arrival_queue_alarm' => 'Most waiting variants the timer takes by itself',
        'mapping.arrival_state_max_days' => 'How old the website\'s state may be',
        'mapping.landing_rule_on_arrival' => 'Find landing pages by the rule when they arrive', // 0050 (LP4)
        'mapping.hide_unsold_days' => 'Hide website products not sold in a year', // 0051 (HU1, hide-unsold)
        'po.board_recent_days' => 'Days a delivered or closed order stays on the open orders board', // 0053 (PV18)
        'po.draft_look' => 'How a draft order looks', // 0071 (LP2)
        // ---- Pack E
        'reports.low_stock_default' => 'Low stock: units left',
        'reports.slow_after_days' => 'Slow stock: days without a sale',
        'reports.dead_after_days' => 'Dead stock: days without a sale',
        'reports.sales_max_days' => 'Longest period of Sales by store',
        'reports.refresh_on' => 'Keep the reports up to date',
        'reports.refresh_max_rows' => 'Stock changes read in one report run',
        'reports.refresh_max_days' => 'Days of sales worked out in one report run',
        // ---- end Pack E
        'staff.setup_hours' => 'Hours to set up a sign-in',
        'staff.min_reviewers' => 'Reviewers needed',
        // How long a person stays signed in (0047, docs/decisions.md SL4).
        'session.idle_minutes' => 'Minutes away before a person is signed out',
        'session.absolute_hours' => 'Hours a sign-in lasts at most',
        // CW-1198 (0088, OV5, OV6, OV8)
        'staff.owner_view' => 'Business owner (view only) job',
        'session.owner_idle_minutes' => 'Business owner: minutes away before signed out',
        'session.owner_absolute_hours' => 'Business owner: hours a sign-in lasts at most',
        'profit.shop_choice_minutes' => 'Minutes a picked shop stays on the Profit pages',
        'auth.totp_off_until' => '2-step verification switched off until', // 0048, TF1
        // ---- Pack D (docs/decisions.md PD9) ----
        'sales.page_size' => 'Rows on a page of Sales',
        'sales.default_days' => 'Days Store orders looks back',
        'sales.late_hours' => 'Hours before a paid order is late',
        'sales.csv_max_rows' => 'Most rows in a Sales spreadsheet',
        'sales.scan_max_rows' => 'Most rows one Sales page reads',
        // ---- end of pack D ----
        // Pack B
        'items.pack_suggest_single_sold' => 'Suggest selling a pack as singles only when the single is sold on its own',
        'items.family_bulk_max_rows' => 'Most items one change of a family takes',
        'items.repack_carry_cost' => 'A repack carries the cost to what it makes',
        'approvals.item_by_hand_check' => 'Items made by hand are checked by a second person',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices.check_price' => 'Check invoice prices against the order', // PC19 (0040)
        // --- Pack J (0041): goods on a final supplier invoice that have not arrived yet.
        'arrivals.late_hours' => 'Late after (hours)',
        'arrivals.sell_before_default' => 'Sell before it arrives (suppliers without their own choice)',
        'arrivals.default_mode' => 'How invoices come in (suppliers without their own choice)',
        'arrivals.rest_late_days' => 'Waiting for the rest: late after (days)', // CW-1155 (0076)
        // --- Pack RB (0046): the rollback file.
        'rollback.cw_warehouses' => 'Warehouses ERPNext\'s stock stands for',
        'rollback.erp_warehouse' => 'ERPNext warehouse of the rollback file',
        'rollback.erp_company' => 'ERPNext company of the rollback file',
        'rollback.max_rows' => 'Most stock rows one rollback file reads',
        'invoices.price_tolerance_pct' => 'Invoice price may differ by (%)',
        'invoices.price_tolerance_gbp' => 'Invoice price may differ by (£ a line)',
        'invoices.qty_tolerance_pct' => 'Invoice may bill more units than received (%)',
        'invoices.total_tolerance_per_line' => 'Invoice lines may differ from its total (£ a line)',
        'invoices.freight_spread' => 'Freight spread over the goods by',
        'invoices.duty_spread' => 'Duty spread over the goods by',
        'approvals.invoice_accept_other' => 'Accepting an invoice\'s differences needs a second person',
        // Pack F (0036; docs/decisions.md PF3, PF7, PF10, PF11).
        'alerts.webhook_url' => 'Web address the alerts are sent to',
        'alerts.email_to' => 'E-mail address the alerts go to',
        'alerts.repeat_minutes' => 'Send the same alert again after this many minutes',
        'alerts.heartbeat_late_seconds' => 'A store is late after this many seconds without a report',
        'alerts.outbox_max_depth' => 'Most messages a store may have waiting',
        'alerts.outbox_max_age_seconds' => 'Oldest a store\'s waiting message may be, in seconds',
        'alerts.dead_letters_max' => 'Messages failed for good before an alert',
        'alerts.feed_lag_max_seconds' => 'A store is behind the stock changes after this many seconds',
        'alerts.answer_max_ms' => 'Slowest answer time of the warehouse system, in milliseconds',
        'alerts.answer_probes' => 'How many times the answer time is measured',
        'alerts.invariants_max_age_hours' => 'Hours without a nightly safety check before an alert',
        'alerts.send_timeout_seconds' => 'Seconds sending one alert may take',
        'housekeeping.idempotency_keep_days' => 'Days the stores\' stored answers are kept',
        'housekeeping.channel_health_keep_days' => 'Days the stores\' reports are kept',
        'housekeeping.audit_keep_years' => 'Years the audit log is kept',
        'housekeeping.chunk_rows' => 'Rows removed at a time by the clean-up',
        'housekeeping.max_seconds' => 'Longest one clean-up may take, in seconds',
        'housekeeping.draft_change_keep_days' => 'Days a draft order\'s line-by-line changes are kept', // 0072 (LS11)
        // The card "Messages from ERPNext" opens with the nightly Confirm all, in NightlyConfirm.dc.html's order (docs/decisions.md NC8).
        'relay.nightly_confirm' => 'Confirm ready ERPNext corrections every night',
        'relay.nightly_confirm_at' => 'Time it runs',
        'relay.correction_bulk_max_units' => 'Big change: leave for a person above',
        'relay.nightly_confirm_max' => 'At most per night',
        'relay.correction_is_for_sale' => 'An ERPNext correction is the figure for sale',
        'relay.mode_review' => 'Ask about ERPNext mode changes',
        'relay.mode_in_stock' => 'Stock rule an ERPNext change to In-Stock asks for',
        'relay.mode_from_warehouse' => 'Stock rule an ERPNext change to From-Warehouse asks for',
        'relay.mode_out_of_stock' => 'Stock rule an ERPNext change to Out-Of-Stock asks for',
        // CW-917 (0060; docs/decisions.md EC2): the copies of ERPNext purchase invoices.
        'erp_copy.on' => 'Copy ERPNext purchase invoices',
        'erp_copy.company' => 'ERPNext company copied',
        'erp_copy.from_date' => 'Copy invoices dated from',
        'erp_copy.create_suppliers' => 'Make suppliers CW does not know',
        'erp_copy.update_prices' => 'Copied prices become the last price',
        'erp_copy.per_run' => 'Most invoices one run reads',
        // ---- Pack I (0039, the ERPNext opening import; docs/decisions.md PI1-PI6) ----
        'erp_opening.warehouses' => 'ERPNext warehouses the opening stock comes from',
        'erp_opening.companies' => 'ERPNext companies the opening stock comes from',
        'erp_opening.blocked_names' => 'Names never read from ERPNext',
        'erp_opening.below_zero' => 'What an item below zero in ERPNext opens at',
        'erp_opening.placeholder_costs' => 'ERPNext costs that are only placeholders',
        'erp_opening.listing_store' => 'The store whose variant numbers ERPNext items carry',
        'erp_opening.cw_warehouse' => 'Warehouse the opening stock is put in',
        'erp_opening.require_pending_sales' => 'Opening stock waits for the list of sales not yet in ERPNext',
        // ---- end of pack I ----
        // Pack H (0038; docs/decisions.md PH6-PH17).
        'handovers.pdf_needs_confirmed_company' => 'Hand-over invoices wait for confirmed company details',
        'handovers.invoice_terms' => 'Words printed under hand-over invoices',
        'handovers.price_fallback' => 'Price of a new hand-over line without a remembered price',
        'handovers.allow_overpayment' => 'Accept a payment that is more than the customer owes',
        'handovers.price_import_max_rows' => 'Most rows in one file of old prices',
        'duty.register_lines' => 'Lines the duty register lists',
        'duty.unstamped_warehouses' => 'Warehouses that hold unstamped stock',
        'duty.unstamped_zero_from' => 'Unstamped stock must be gone from',
        'duty.page_rows' => 'Lines of the duty register on a page',
        'duty.export_max_rows' => 'Most lines in one download of the duty register',
        // 0080 (docs/decisions.md PPF13): PayPal's fees in the profit
        'profit.paypal_from_vapeandgo' => 'Vape and Go\'s PayPal fees count from',
        'profit.paypal_from_electrofag' => 'Electrofag\'s PayPal fees count from',
        'profit.paypal_from_vapebig' => 'Vape Big\'s PayPal fees count from',
        'profit.paypal_shops_vapeandgo' => 'Shops paid through the PayPal account (main shop first)',
        'profit.paypal_main_vapeandgo' => 'The PayPal account\'s main shop (pinned)',
        'profit.paypal_merchant_vapeandgo' => 'PayPal\'s account number of the merchant (the key must be of it)',
        'profit.paypal_live_vapeandgo' => 'The PayPal key must be for PayPal\'s live host',
        'profit.paypal_form_vapeandgo' => 'How a Vape and Go order number looks in a PayPal invoice',
        'profit.paypal_form_electrofag' => 'How an Electrofag order number looks in a PayPal invoice',
        'profit.paypal_form_hayati' => 'How a Hayati Vapes order number looks in a PayPal invoice',
        'profit.paypal_reread_days' => 'Days the nightly PayPal read goes back',
        'profit.paypal_not_on_order_alarm' => 'Alarm above this many pounds of PayPal money on no order in a day',
        // 0084 (docs/decisions.md GPF2, GPF3, GPF6, GPF9): Global Payments' card fees in the profit
        'profit.gp_from_vpg_online' => 'Vape and Go Online\'s card fees count from',
        'profit.gp_until_vpg_online' => 'Vape and Go Online\'s card fees count until',
        'profit.gp_shops_vpg_online' => 'Shops whose card payments go through Vape and Go Online (main shop first)',
        'profit.gp_rate_vpg_online' => 'Vape and Go Online\'s estimated card fee (percent of a card order)',
        'profit.gp_merchant_vpg_online' => 'Vape and Go Online\'s merchant number',
        'profit.gp_from_ef_online' => 'Electrofag Online\'s card fees count from',
        'profit.gp_until_ef_online' => 'Electrofag Online\'s card fees count until',
        'profit.gp_shops_ef_online' => 'Shops whose card payments go through Electrofag Online (main shop first)',
        'profit.gp_rate_ef_online' => 'Electrofag Online\'s estimated card fee (percent of a card order)',
        'profit.gp_merchant_ef_online' => 'Electrofag Online\'s merchant number',
        'profit.gp_expense_suppliers' => 'Expense suppliers that are Global Payments',
        'profit.gp_takings_gap_pct' => 'Ask for a tick when an invoice\'s sales are this far from CW\'s card takings (percent)',
        // 0094 (CW-1230, docs/decisions.md MC1, MC13, MC16): the two WooCommerce shops' money in the profit
        'profit.money_from_hayativapes' => 'Hayati Vapes\' orders count in the profit from',
        'profit.money_from_eluxsalt' => 'Elux Salt\'s orders count in the profit from',
        'profit.real_from_hayativapes' => 'Hayati Vapes\' real profit counts from',
        'profit.real_from_eluxsalt' => 'Elux Salt\'s real profit counts from',
        'profit.card_rate_eluxsalt' => 'Elux Salt\'s estimated card fee (percent of what the card was charged)',
        'profit.gp_invoice_late_days' => 'Days after a month\'s end before the alert says its card fees invoice is missing',
        'profit.gp_shop_from_vapeandgo' => 'Vape and Go\'s card orders get a card fee from',
        'profit.gp_shop_from_vapebig' => 'Vape Big\'s card orders get a card fee from',
        'profit.gp_shop_from_electrofag' => 'Electrofag\'s card orders get a card fee from',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Errors: by HTTP status (heading) and by error code (message). Service messages are never edited (they reach the API).

    public const ERROR_TITLE = [
        '400' => 'This did not work',
        '401' => 'Please sign in',
        '403' => 'You cannot open this page',
        // A refused button press (a POST): the page opened; what was refused is the action.
        '403_post' => 'You cannot do this',
        '404' => 'Page not found',
        '405' => 'Use the button on the page',
        '409' => 'This changed meanwhile',
        '413' => 'The file is too big',
        '422' => 'Please check what you typed',
        '429' => 'Too many tries',
        '500' => 'Something went wrong',
        '503' => 'The system is not reachable',
    ];

    /**
     * Error code => the message the screens show: the kernel's own codes, and a service code only where one text is right for
     * every service message of that code (a code like lead_required, whose messages differ, keeps the service's message).
     */
    public const ERROR = [
        'csrf' => 'This page was open too long, so the form expired. Nothing was saved. Go back, reload the page (on a phone: pull down), and send it again.',
        'cross_site' => 'This form could not be accepted. Nothing was saved. Open the page from the menu and try again.',
        'lead_only' => 'Only a Matching lead can do this. Nothing was changed.',
        'decide_required' => 'You can look at this, but only Matchers and Matching leads can match products. Nothing was changed.',
        'not_found' => 'This address does not exist. The link may be old or mistyped.',
        'method_not_allowed' => 'This address only works from a button on a page. Go back and use the button.',
        'too_large' => 'The file is too big (over %d MB). Nothing was saved. Use a smaller file, or take the photo at a lower size.',
        'form_truncated' => 'This form is too long to send in one go (more than %d fields). Nothing was saved. '
            . 'For a long purchase order, download its lines, change them in Excel and import the file.',
        'bad_form_key' => 'This form is out of date. Nothing was saved. Reload the page and fill it in again.',
        'idempotency_key_reused' => 'You already sent this form with different details. Only the first one was saved. Reload the page to start again.',
        'unavailable' => 'The system is not reachable right now. Wait a minute, then reload the page.',
        'unconfigured' => 'This system is not set up yet. Tell the developer.',
        'busy' => 'The system is busy. Wait a few seconds and try again.',
        'internal' => 'Something went wrong on our side. Your last change may not have been saved: check before you try again. '
            . 'If it keeps happening, send the number below to the developer.',
        'unknown_staff' => 'We cannot find this person. They may have been removed, or the link is wrong.',
        'unknown_queue' => 'We could not find this list. It may have been renamed.',
        'unknown_listing' => 'This website product does not exist (the link may be old). Search for it instead.',
        'unknown_item' => 'This warehouse product does not exist (the link may be old). Search for it instead.',
        'unknown_group' => 'We cannot find this group of possible duplicates. The link may be old.',
        'unknown_sample' => 'We cannot find this spot check. The link may be old.',
        'unknown_store' => 'We cannot find this store. The link may be old: open By item and choose again.',
        'unknown_variants_store' => 'We cannot find a store with variants by that name. The link may be old: open New variants and choose a store.',
        'item_joined' => 'This warehouse item was joined into another one, so nothing is matched to it any more. Open the item it was joined into.',
        'unknown_document' => 'We cannot find this record. The link may be old or wrong.',
        'unknown_task' => 'We cannot find this check. It may be closed already, or the link is wrong.',
        'task_closed' => 'This check is closed already: someone decided it meanwhile. Nothing was changed.',
        'note_required' => 'This needs a note. Nothing was saved. Write why, then send it again.',
        'bad_version' => 'This form is out of date. Nothing was saved. Reload the page and fill it in again.',
        'bad_form' => 'This form is incomplete. Nothing was saved. Reload the page and try again.',
        'unknown_file' => 'We cannot find this file. The link may be old or wrong.',
        'no_setting' => 'We cannot find this setting. The link may be old.',
        'no_reason' => 'We cannot find this reason. The link may be old.',
        'no_warehouse' => 'We cannot find this warehouse. The link may be old.',
        'no_request' => 'We cannot find this request. It may be decided already.',
        // A line of a record whose reason needs a note (Documents names the line in detail.line).
        'note_required_line' => 'Line %s needs a note: its reason needs one. Write it on the line, or as a note for the whole record. Nothing was saved.',
        // Downloads scoped like the pages that link them (FilesController).
        'file_suppliers' => 'This file is a supplier\'s proof. It is shown to %s only.',
        'file_orders' => 'This file belongs to a purchase order. It is shown to %s only.',
        'file_invoices' => 'This file is a supplier\'s invoice, with its prices. It is shown to %s only.',
        'file_expenses' => 'This file is an expense\'s invoice. It is shown to %s only.', // 0079 (docs/decisions.md EX9)
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 5. The "?" help texts (**bold** marks the word being explained)

    public const HELP = [
        'how_sure' => 'The computer compares each website product with our warehouse products, using the barcode and an AI that reads the names. '
            . '**Strong match:** same barcode, or copied from the other website, and the AI agrees, so usually one tap. '
            . '**Likely match:** the AI thinks it is the same, but no barcode proves it, or a detail differs. '
            . '**New product:** nothing fits, so create one. **Not sure:** two or more fit, so you choose. '
            . '**Clues disagree:** the barcode says one product and the AI another, one barcode is on two products, or a rule says the barcode\'s product cannot be right; only a matching lead decides. '
            . '**Renamed range:** the websites name the range differently. (Older notes call a strong match "Key".)',
        'set_aside' => 'Some strong matches look doubtful, for example "mango ice" against "mango". They are set aside: a matching lead checks each one by hand, '
            . 'and they are never confirmed together with the rest.',
        'stock' => '**In the building:** what is on the shelves. **Sold, waiting to ship:** paid, not sent yet. '
            . '**Reserved (not paid):** in a customer\'s checkout; it is freed if they do not pay. **Free to sell:** in the building, minus the two above.',
        'reservations' => 'A **reservation** is the stock CW keeps for one order of a store, so that no other customer can buy it. '
            . '**Reserved (not paid):** the customer is in the checkout; the stock is kept until the time shown, then freed if nobody pays. '
            . '**Sold, waiting to ship:** the order is paid; the stock stays off sale until the store sends it. '
            . '**Freed by the store:** the store let the stock go, for example because the customer left the checkout. '
            . '**Ran out of time:** nobody paid in time, so CW freed the stock.',
        // Wave w10 (docs/decisions.md W10): Sales by store's note under its boards, as its "?"
        'sales_by_store' => 'A **unit** is one warehouse product: a sale of a pack of 3 is 3 units. Each figure belongs to the day the store told CW about it.',
        // Profit (0074, docs/decisions.md PR4-PR11)
        'profit' => '**Goods sold** is what customers paid for the products, after coupons and points, less refunds, without VAT. **Buying cost** is what the '
            . 'units cost us to buy, fixed on the day each order was paid. **Profit** is goods sold less buying cost; **margin** is the profit as a share of goods '
            . 'sold. A cancelled line adds nothing; a free gift adds its cost; a re-sent order\'s cost belongs to the first order. Delivery is shown on its '
            . 'own, never in the margin: **delivery charged** (without VAT, less delivery refunded), **delivery cost** (what the carriers\' bills say the '
            . 'orders\' parcels cost), **charges not on an order** (bill lines CW could not put on an order) and **delivery after its cost**. A parcel '
            . 'whose bill is not uploaded yet costs nothing in these figures. Each order belongs to the UK day it was paid.',
        // 0077 (docs/decisions.md DL23): Profit > Delivery bills
        'delivery_bills' => 'CW reads each **bill** of the carrier (DPD\'s weekly invoice CSV) and puts each line on the parcel with its tracking number, '
            . 'labelled at most 10 days before the line (or 3 after it). A **collection** is a return DPD collected from the customer: it goes on the order '
            . 'whose number the line carries. Lines dated before the shop\'s first order in CW are **before CW start**: shown, not in the profit. Lines CW '
            . 'cannot put on an order (**not matched**, or **to check** when two parcels fit) are in the profit as charges not on an order, on the '
            . 'line\'s date. The lines always add up to the bill\'s net. CW never keeps the file or any address: only what it needs.',
        // 0079 (docs/decisions.md EX5, EX6, EX15): Profit > Expenses, Regular costs, Real profit
        'expenses' => 'An **expense** is an invoice you add, for ONE shop: its amount without VAT and its VAT as printed (type its total with VAT and the form '
            . 'suggests the split at the shops\' rate; check it against the invoice: CW saves the amounts the boxes show). '
            . 'It goes in the profit on its **invoice date**, without VAT. A **credit note** is ticked as one: typed as printed, it comes off that shop\'s '
            . 'expenses. A **regular cost** has no invoice: it goes out every week, month or year, includes VAT at the shops\' rate (now %s) unless it is marked **No VAT**, and its '
            . 'cost without VAT is shared out **per day**: a weekly cost over its 7 days, a monthly cost over the days of its month, a yearly cost over the days of its year. '
            . 'Each line is rounded to the penny once per period, so the days of a month add up to the month exactly. **Real profit** is sales less '
            . 'refunds, less what the goods cost, plus delivery charged, less the carriers\' bills, payment fees, expenses and regular costs.',
        'profit_cost' => 'Where a buying price came from. **At the sale (ERPNext)**: ERPNext\'s cost when the order was paid. **CW price**: CW\'s average, which '
            . 'follows the deliveries and the supplier invoices. **Estimate**: today\'s price, for a sale before any cost history. **None**: no price is known: '
            . 'the product is on the No buying price list.',
        // Pack D (docs/decisions.md PD3, PD5)
        'sales_orders' => '**Paid (every sale)** is every order that was paid, whatever happened next. **With a unit sent, cancelled or returned** '
            . 'shows the orders that have at least one such unit. **Placed** is when the store first told CW about the order, in UK days. '
            . 'An order that was already open when the store joined CW shows the day it joined.',
        'sales_dispatch' => '**Waiting to ship** is every paid unit the store has not sent yet. **Late** is the number of orders paid longer ago than the hours '
            . 'set on the Settings page. **Sent today** and **Sent this week** (from Monday) are the orders with a unit sent then, also when the customer '
            . 'sent it back later. **Sending undone** is a dispatch the store reset: the unit is back with the orders waiting to ship. '
            . '**Refunded, to cancel** is a paid order the shop refunded in full for items that still wait here: CW frees their stock only when '
            . 'staff cancel the items in the shop\'s admin ("Restock and cancel items"). **Part refunded, to check** is a part refund, or a refund '
            . 'CW cannot match to the items still waiting. **Cancelled on the shop, still held** is an item the shop cancelled whose cancel never '
            . 'reached CW: tell the office.',
        'join_undo' => 'Vape and Go sometimes sells one product on two pages. **Join** them when they are the same product: both pages then use one warehouse product, '
            . 'so stock and sales are kept together on one product. Nothing changes on the website. If you joined two that are different, **Undo the join**: the page gets its own product '
            . 'back (with its stock, less what sold since), or becomes a new product. Once the website sells warehouse stock, joining or undoing needs a second matching lead.',
        'second_ok' => 'Some work needs two people, so one mistake cannot change stock or money on its own. **OK first:** nothing happens until a second person says yes '
            . '(for example a new supplier, or an order over the approval limit). '
            . '**Check after:** it happens at once, and a reviewer checks it later (for example every confirmed order and every delivery booked in). '
            . '**Nobody approves or checks their own work.** If you made it, or checked the delivery when it arrived, someone '
            . 'else must. The Approval rules page lists every rule, its limit and its days.',
        // Correction a (7 Oct): never suggest a second account (the spot check owner-1 belongs to this account).
        'admin_off' => 'Admin gives people access. To keep that safe, the person who gives access must not also approve work. '
            . 'So while an account has Admin, its working jobs (Reviewer, Matching lead, Buyer …) are switched off. '
            . 'Only these jobs still work: Look only (matching), Accountant, Auditor. Ask ' . self::ASK . ' to take Admin off the account that does the work.',
        'spot_check' => 'Instead of checking every strong match one by one, one matching lead checks a number of them picked at random '
            . '(the Approval rules page says how many). If all are right, the rest are confirmed together in one step (' . self::ASK . ' runs it, and it can be undone). '
            . 'If even one is wrong, the rest must be checked one by one.',
        'sale_uses' => 'Most website products are single items: 1 sale uses 1 warehouse product. A 10-pack page uses 10. '
            . 'If this number is wrong, stock goes wrong, so anything other than 1 needs a second OK while that approval rule is on.',
        'stock_rule' => '**Website uses its own stock (not linked yet):** the website still uses its own stock figure. '
            . '**Website sells warehouse stock only:** the website can sell only what the warehouse has. '
            . '**Can sell when out:** customers can order and wait. **Not for sale.** '
            . 'Once a website sells warehouse stock, matching or joining its product needs a second OK.',
        // Deliveries (IM6): the stamp check, the unstamped rule, where the items go, what booking in does; the selling mode (IM10).
        'duty_stamp' => 'Every pack of vape liquid sold in the UK needs a UK duty stamp. **On the pack:** the stamp is on the outer retail pack and seals it, so '
            . 'the pack cannot be opened without breaking it. **Kind of stamp:** digital or transitional; the stamp itself shows which. **Stamp code:** the code on '
            . 'the stamp; scan it if you can (you may leave it empty). Coils, tanks and other products without liquid need no stamp.',
        'unstamped_rule' => 'From 1 Jan 2027 an unstamped duty item is never taken into stock: it is **refused at the door** (not taken in at all) or kept in the '
            . '**unstamped quarantine** to go back to the supplier. Until then, unstamped stock may be taken in only on the supplier\'s **proof that it was made '
            . 'or imported before 1 Oct 2026**, and it must be sold, sent back or destroyed by 31 Mar 2027. Anything made or imported later that arrives '
            . 'unstamped is always refused or kept apart. The rule goes by the day the goods arrived.',
        'where_units_go' => '**Into stock:** the items that arrived right, in the main warehouse and for sale. **Set aside to check:** damaged, wrong and extra '
            . 'items; they are not sold until stock control has looked at them. **Unstamped quarantine:** duty items without a valid stamp; never sold, they go '
            . 'back to the supplier. **Refused at the door:** not taken in. **Short:** on the paperwork, but not delivered. (Older notes and the stock records '
            . 'call the two places VERIFY and UNSTAMPED.)',
        'posting' => '**Booking in** adds the stock at once: the items that arrived right go into stock, the others where their check put them. It also '
            . 'marks what arrived on the purchase order, opens an incident for each problem found, and sets the selling mode on the websites '
            . 'deliveries reach. A reviewer checks every delivery within 3 days, and Not OK takes it back. Nobody checks a delivery they keyed, booked in, '
            . 'checked when it arrived, or set the supplier invoice of.',
        'stock_owner' => '**Ours:** the stock belongs to our company; it is sold once a website sells from the warehouse. **Another account\'s:** for example the '
            . 'VPG 2 room: the stock belongs to someone else, is never sold from, and moves into our stock only with a release invoice.',
        'places' => 'A **place** is a shelf or a room inside a warehouse, for example the overflow room. Places are optional: nothing asks for one, '
            . 'and stock is not split by place yet.',
        'sign_up' => 'A new person gets a **sign-up sheet**, shown once on your screen: a QR code and a set-up code. They scan the QR code with a code '
            . 'app on their phone (Google Authenticator, Microsoft Authenticator), open "Set up my sign-in" and type their e-mail, the set-up code and '
            . 'the 6 numbers from the app. That sheet then stops working: **their own page** shows a new code, which they scan, and they choose their own '
            . 'password. Nobody else ever sees that code or the password. A new sign-in code for a lost phone works the same way, but only together '
            . 'with their own password. You never hold both of anybody\'s keys, so you can never sign in as them.',
        'safety_check' => 'Every night the system adds up every stock figure and checks it against the movements behind it, and checks that records, '
            . 'checks, approvals and settings agree. A **problem** means two of them disagree somewhere. Nothing is fixed by itself.',
        'site_modes' => '**Off:** the website and the warehouse do not talk. **Watching only:** CW follows the website\'s sales without changing what it '
            . 'sells. **Live:** the website sells warehouse stock. **Live (orders only):** CW takes the shop\'s paid orders and their stock, but the shop\'s '
            . 'checkout does not ask CW first (Hayati Vapes, Elux Salt).',
        'selling_mode' => 'What a website shows for a product whose stock rule is still "Website uses its own stock". **In-Stock:** it sells whatever the stock figure says. '
            . '**From-Warehouse:** it sells while there is stock. **Out-Of-Stock:** it does not sell. **Let the website decide:** the warehouse stops '
            . 'setting the mode on that website, and staff set it on the website itself. A website takes the mode from here only once its stock '
            . 'link is on. A delivery booked in sets the mode too, on the websites deliveries reach. "Mode on the website now" is what each '
            . 'website says it has: you can only look at it here.',
        // All products (/ui/items/cards): the "?" beside its heading (it was a paragraph above the list).
        'card_rules' => 'A card that breaks a rule is a **warning** until a person confirms its details. After that it **blocks** the product until a '
            . 'person confirms the card again. A block stops Reorder, the confirming of orders and the booking in of deliveries. It does not stop '
            . 'website sales: take a blocked product off sale on the website by hand. A website whose stock link is on shows it as Out-Of-Stock by itself.',
    ];

    /** Sign-in and the password page (plan F062-F073). */
    public const SIGN_IN = [
        'failed' => 'Sign-in did not work. Check your e-mail and password. Each code works only once: wait for the next code on your phone and try again.',
        'locked' => 'Too many wrong tries. Wait 15 minutes, then try again. If you are still stuck, ask ' . self::ASK_ROLE . '.',
        'wrong_current' => 'Your old password is wrong.',
        'too_short' => 'The new password must have at least %d characters.',
        'too_long' => 'The new password must have at most %d characters.',
        'mismatch' => 'The two new passwords are not the same. Type the new one twice.',
        'unchanged' => 'The new password must be different from the old one.',
        'email' => 'Do not use your e-mail address as a password.',
        'changed' => 'Done: your password is changed.',
        // The sign-in page
        'email_label' => 'E-mail address',
        'password_label' => 'Password',
        'code_label' => '6-digit code from the code app on your phone',
        'code_hint' => 'For example Google Authenticator. It changes every 30 seconds.',
        // 2-step verification switched off for a while (auth.totp_off_until, docs/decisions.md TF4).
        'code_off' => '2-step verification is switched off until %s. Sign in with your e-mail and password.',
        'failed_no_code' => 'Sign-in did not work. Check your e-mail and password, and the 6-digit code if your account always needs it.',
        // CW-1198 (OV4): the business owner's job always needs the code (the box stays while it is switched off for everyone), and signs in again
        // after a password change.
        'code_optional' => '6-digit code from the code app on your phone (only if your account always needs it)',
        'code_optional_hint' => 'Most people can leave this empty for now.',
        'changed_sign_in' => 'Your password is changed. Sign in with the new password and a code.',
        'sign_in' => 'Sign in',
        // Behaviour item 3 (F059): the sign-in form was open longer than its cookie lives (1 hour).
        'expired' => 'This page was open too long. Please sign in again.',
        // The password page
        'welcome' => 'Welcome! First choose your own password. Then you can use the system.',
        'one_time' => 'The one-time password you were given',
        'current' => 'Your password now',
        'new' => 'New password (at least %s characters)',
        'again' => 'New password again',
        'change' => 'Change password',
        'after' => 'After the change you stay signed in here. On your other phones or computers you will need to sign in again.',
        // The "Show" button next to a password field (app.js reads these from the field's data- attributes).
        'reveal_show' => 'Show',
        'reveal_hide' => 'Hide',
        'reveal_show_label' => 'Show the password',
        'reveal_hide_label' => 'Hide the password',
        // The sign-in page's brand half and its form's foot (design v5)
        'brand_eyebrow' => 'Central Warehouse',
        'brand_headline' => 'One stock figure for every shop.',
        'brand_line' => 'Vape and Go, Electrofag and Vape Big sell from the same shelves. Their stock, orders and deliveries live here, in one place.',
        'brand_label' => 'About this system',
        'powered_by' => 'Powered by Floverfy',
        'or' => 'or',
        'set_up' => 'Set up my sign-in',
        'no_account' => 'No account? Ask ' . self::ASK_ROLE . '.',
    ];

    /** The frame's own words. */
    public const UI = [
        // CW-1198 (OV9): an open-to-all page that is not for the business owner's job
        'limited_refused' => 'This page is not for your job. You work as: %s. Your pages are in the Profit menu.',
        // CW-1198 (OV9): Home for a person whose jobs open no page at all
        'no_pages' => 'There is nothing here for your job yet. Ask ' . self::ASK_ROLE . ' if you need a page.',
        // Said at the bottom of the screen when a link would leave a page whose form holds typed values (docs/decisions.md CV14): the same link
        // pressed again goes on.
        'unsaved_link' => 'You have changes on this page that are not saved. They are lost if you leave: save them first, or press the same link again to go '
            . 'on without them.',
        'brand' => 'Central Warehouse',
        'skip' => 'Skip to the page',
        'menu' => 'Menu',
        'close_menu' => 'Close the menu',
        'search_label' => 'Find a product by name, barcode or CW number',
        'search_placeholder' => 'Product name, barcode or CW number (CW-000123)',
        'search_button' => 'Find',
        'account' => 'Your account',
        'you_work_as' => 'You work as:',
        'my_account' => 'Change password',
        'open_menu' => 'Open the menu',
        'find' => 'Find a product',
        'more' => 'More',
        'more_new' => 'More to create',
        // The toolbar under the tabs (design v4): the create button (and More), then Search, Filter, Sort, and Export at the end.
        'search' => 'Search',
        'filter' => 'Filter',
        'sort' => 'Sort',
        'export' => 'Export',
        'apply' => 'Apply',
        'fold' => 'Show or hide %s',
        'sign_out' => 'Sign out',
        'no_jobs' => 'no job yet',
        'off' => 'off',
        'help' => 'What does this mean?',
        'quote_rid' => 'If you report a problem, quote this number:',
        'back_home' => 'Back to Home',
        'back_sign_in' => 'Back to sign in',
        'coming_later' => 'Coming later:',
        'test_system' => 'TEST SYSTEM: nothing here is real',
        'look_only' => 'You can look; %s change this.',
        // The "?" beside a heading that holds the look-only line (docs/decisions.md DC1).
        'look_help' => 'Who can change this?',
        'what_happens' => 'What happens:',
        'safer' => 'Safer',
        'what_each_answer_does' => 'What each answer does',
        'login_first_time' => 'First time? Use the one-time password you were given. You will choose your own password next.',
        'login_stuck' => 'Lost your phone or forgot your password? Ask ' . self::ASK_ROLE . '.',
        // No number (SL4): how long a person may stay signed in is a setting (session.idle_minutes, session.absolute_hours).
        'signed_out' => 'You were signed out: you were away for too long, your sign-in reached its time limit, or your password changed. Sign in again to carry on.',
        // Behaviour item 1 (F057): a form sent while signed out is dropped.
        'lost' => 'What you sent was NOT saved, because you were not signed in any more. Sign in, then do it again.',
        // The person's initials on the phone's top bar (HM_Phone; docs/decisions.md DC7); the eyebrow of an error page.
        'signed_in_as' => 'Signed in as %s',
        // A recent time on a board (Html::near; GI_List: "Today 09:40").
        'today_at' => 'Today %s',
        'yesterday_at' => 'Yesterday %s',
        'error_eyebrow' => 'Error %s',
        // The redesign's shell (Sidebar.dc.html, Phone.dc.html; docs/decisions.md RD1-RD5): the sidebar's find box (/ui/search finds items and
        // store products, not orders: RD9), the Show choice of a page's group, the header's More when it also lists other pages.
        'side_find' => 'Find an item',
        'side_find_orders' => 'Find an item or an order', // the approved Sidebar.dc.html's, for who may look at sales (SS5)
        'show' => 'Show',
        'more_pages' => 'More pages and actions',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // 3. Home: the greeting, "Waiting for you", the small figures (the approved HM_Home and HM_Phone, 29 Oct 2026; HV1)

    /** Home's own words. */
    public const HOME = [
        'title' => 'Home',
        // The greeting by the time of day in London (before noon, before 6 pm, after), with the person's first name.
        'greet_morning' => 'Good morning, %s',
        'greet_afternoon' => 'Good afternoon, %s',
        'greet_evening' => 'Good evening, %s',
        'needs' => 'Waiting for you',
        'nothing' => 'Nothing is waiting for you right now.',
        'nothing_text' => 'When something needs you, it shows here.',
        'notes' => 'Good to know',
        // A task's state, said to a screen reader where its row has no number (Ui\HomeTasks `chip`).
        'needs_you' => 'Needs you',
        'waiting' => 'Waiting',
        'out_of_date' => 'Out of date',
        'to_look' => 'To look at',
        'figures' => 'Today in figures',
        // Matching › Mapping › To review: how much of what we sell is matched (the matching progress, HV5).
        'not_checked' => 'Not checked by the computer yet',
        'coverage' => 'How much of what we sell is matched',
        'coverage_text' => 'Of all units sold, the share sold on website products already matched to a warehouse product. '
            . '100% means everything is matched. Products marked "ignore" are treated as not matched.',
        'site' => 'Website',
        'listings' => 'Website products',
        'matched' => 'Matched',
        'sold_30' => 'Sold (30 days)',
        'share_30' => 'Matched share (30 days)',
        'sold_365' => 'Sold (1 year)',
        'share_365' => 'Matched share (1 year)',
        'ignored_30' => 'Sold but ignored (30 days)',
        'no_sales' => 'no sales yet',
    ];

    /** Home's small figures (Ui\DashboardTiles), by key: the words above the number. */
    public const TILE = [
        'orders' => 'Open purchase orders',
        'units' => 'Units in stock',
        'deliveries' => 'Deliveries to receive',
        'products' => 'Products',
        'matches' => 'Matches to review',
        'approvals' => 'Waiting for your approval',
    ];

    /**
     * Home's task cards (plan §3.2 C1-C20; the owner's checklist of 31 Oct 2026, docs/decisions.md RD-H3): card key (Ui\HomeTasks) =>
     * title, unit ([one, many] after the number, for a screen reader), line (a job's ONE short line under its title: plain words, at
     * most 60 characters), button (the action words at the right). A note (HomeTasks::NOTES) and "no job" keep their text instead of a
     * line. `%s` is filled in by HomeTasks.
     */
    public const TASK = [
        'company_confirm' => [
            'title' => 'Confirm our company details',
            'line' => 'Order PDFs say DO NOT SEND until then',
            'button' => 'Check and confirm',
            'button_missing' => 'Fill in and confirm',
        ],
        'company_wait' => [
            'title' => 'Order PDFs say DO NOT SEND',
            'text' => 'Our company details are not confirmed yet. Until a reviewer confirms them, every purchase order PDF says DO NOT SEND.',
            'button' => 'See the company details',
        ],
        'approvals' => [
            'title' => 'Things that need your OK',
            'unit' => ['waits for you', 'wait for you'],
            'line' => 'Nothing goes ahead until a reviewer says yes',
            'button' => 'Open the list',
        ],
        'checks' => [
            'title' => 'Done work to check',
            'unit' => ['waits for you', 'wait for you'],
            'line' => 'Already done: check each one by its check-by date',
            'button' => 'Check them',
        ],
        'spot_check' => [
            'title' => 'Spot check %s: are these %s matches right?',
            'unit' => 'of %s checked',
            'line' => 'If all %s are right, about %s more are confirmed',
            'line_no_rest' => 'If all %s are right, the rest are confirmed together',
            'button' => 'Check the next one (%s of %s)',
            'button_list' => 'Open the spot check',
        ],
        'duplicates' => [
            'title' => 'Possible duplicates to decide',
            'unit' => ['group', 'groups'],
            'line' => 'Same item on two pages? Biggest sellers first',
            'button' => 'Open the list',
        ],
        'set_aside' => [
            'title' => 'Strong matches set aside',
            'unit' => ['to check', 'to check'],
            'line' => 'Looked doubtful: check each by hand (spot check %s)',
            'button' => 'Open the list',
        ],
        'second_ok' => [
            'title' => 'Matches waiting for your second OK',
            'unit' => ['waits for you', 'wait for you'],
            'line' => 'Another person made these: no effect until your OK',
            'button' => 'Open the list',
        ],
        'clues' => [
            'title' => 'Matches where the clues disagree',
            'unit' => ['to decide', 'to decide'],
            'line' => 'The clues point to different items: you decide',
            'button' => 'Start',
        ],
        'strong' => [
            'title' => 'Strong matches to confirm',
            'unit' => ['to confirm', 'to confirm'],
            'line' => 'Same barcode or copied, and the AI agrees',
            'line_spot' => 'Do spot check %s first: it confirms about %s of them',
            'button' => 'Start',
        ],
        'other' => [
            'title' => 'Other website products to match',
            'unit' => ['to match', 'to match'],
            'line' => 'Pick the right item for each, or make a new one',
            'button' => 'Start',
        ],
        'bench' => [
            'title' => 'Deliveries waiting to be checked',
            'unit' => ['delivery', 'deliveries'],
            'line' => 'Check them against the paperwork before booking in',
            'button' => 'Open them',
        ],
        'bench_refused' => [
            'title' => 'Deliveries whose paperwork is not right',
            'unit' => ['delivery', 'deliveries'],
            'line' => 'They cannot be booked in: sort it out with the supplier',
            'button' => 'Open the list',
        ],
        'to_post' => [
            'title' => 'Checked deliveries to book in',
            'unit' => ['delivery', 'deliveries'],
            'line' => 'Their stock cannot be sold until they are booked in',
            'button' => 'Open the list',
        ],
        'deliveries_check' => [
            'title' => 'Deliveries booked in to check',
            'unit' => ['waits for you', 'wait for you'],
            'line' => 'Their stock is added already: say OK or Not OK',
            'button' => 'Check them',
        ],
        'website_bugs' => [ // 0050 (LP8)
            'title' => 'Website bugs: orders for a landing page',
            'unit' => ['order', 'orders'],
            'line' => 'Fix each one with the customer by hand: no stock moved',
            'button' => 'Open the website bugs',
        ],
        'incidents' => [
            'title' => 'Open incidents from deliveries',
            'unit' => ['incident', 'incidents'],
            'line' => 'Short, extra, damaged, wrong or no duty stamp',
            'button' => 'Open the incidents',
        ],
        'barcodes' => [
            'title' => 'Barcodes to check',
            'unit' => ['to check', 'to check'],
            'line' => 'The computer could not place them: you decide',
            'button' => 'Open the list',
        ],
        'count_today' => [ // the swap release (docs/decisions.md SW18)
            'title' => 'Count today',
            'unit' => ['to count', 'to count'],
            'line' => 'Packers did not find them on the shelf: count each one',
            'button' => 'Open the list',
        ],
        'doubt' => [ // 0066 (docs/decisions.md DS1)
            'title' => 'Doubtful stock',
            'unit' => ['to check', 'to check'],
            'line' => 'Check each item on the shelf and save what is there',
            'button' => 'Open the list',
        ],
        'stock_drafts' => [
            'title' => 'Stock records not final yet',
            'unit' => ['draft', 'drafts'],
            'line' => 'You started them: they book nothing until final',
            'button' => 'Open the drafts',
        ],
        'stock_waiting' => [
            'title' => 'Your stock records waiting for an OK',
            'unit' => ['waits for a reviewer', 'wait for a reviewer'],
            'text' => 'A rule asks a reviewer to say OK first. Nothing is booked until they do.',
            'button' => 'See them',
        ],
        'drafts' => [
            'title' => 'Draft orders not confirmed',
            'unit' => ['draft', 'drafts'],
            'line' => 'Your own drafts: the supplier does not have them',
            'button' => 'Open the drafts',
        ],
        'not_sent' => [
            'title' => 'Confirmed orders not sent yet',
            'unit' => ['order', 'orders'],
            'line' => 'Send each to its supplier: CW sends no e-mails',
            'button' => 'Open the list',
        ],
        'not_ok' => [
            'title' => 'Orders a reviewer said are not OK',
            'unit' => ['order', 'orders'],
            'line' => 'They still stand: read why, then cancel or correct',
            'button' => 'Open the list',
        ],
        'to_buy' => [
            'title' => 'See what to buy now',
            'line' => 'Worked out from recent sales, most urgent first',
            'button' => 'See what to buy',
        ],
        'old_sales' => [
            'title' => 'Sales data is %s days old',
            'text' => 'So Reorder may be too low. Ask ' . self::ASK . ' to load the new sales.',
            // CW-1211 (docs/decisions.md PG21): a store whose sales come from CW's own record: nothing to load; the nightly record stopped
            'text_own' => 'So Reorder may be too low. CW adds up every shop\'s sales from its own orders each night, and that has stopped. '
                . 'There is nothing to load. Tell the CW team.',
            // CW-1211 (PG24): a shop named for CW's own record has sent no order for too long (its link may be down)
            'title_silent' => 'No orders from %s since %s',
            'title_silent_long' => 'No orders from %s for more than %s days',
            'text_silent' => 'Check its link to CW. Until its orders arrive, Reorder leaves those days out, so it may buy a little less for this shop. '
                . 'If the link works, tell the CW team.',
            // CW-1211 (PG26): the nightly what-to-buy build failed: What to buy keeps the last good figures
            'title_failed' => 'The nightly what-to-buy build failed on %s',
            'text_failed' => 'So What to buy shows the figures of the last good build. Tell the CW team.',
            'button' => 'See the sales data',
        ],
        'supplier_drafts' => [
            'title' => 'Suppliers not ready yet',
            'unit' => ['draft', 'drafts'],
            'line' => 'Add the details and the background check',
            'button' => 'Open the drafts',
        ],
        'checks_due' => [
            'title' => 'Background checks due soon',
            'unit' => ['supplier', 'suppliers'],
            'line' => 'Due within 30 days, or already late',
            'button' => 'Open the list',
        ],
        'test_accounts' => [
            'title' => 'Test accounts that can still sign in',
            'unit' => ['account', 'accounts'],
            'line' => 'They get round "nobody approves their own work"',
            'button' => 'Open it',
            'button_many' => 'Open the staff list',
        ],
        'reviewers' => [
            'title' => 'Only 1 person can approve work',
            'title_none' => 'Nobody can approve work',
            'line' => 'At least %s are needed: give another person Reviewer',
            'button' => 'Open the staff list',
        ],
        'admin_clash' => [
            'title' => '%s: jobs switched off by Admin',
            'line' => 'With Admin, these do nothing: %s',
            'button' => 'Open %s',
        ],
        'own_clash' => [
            'title' => 'Your jobs are switched off',
            // The yellow strip at the top of every page says the whole sentence; the row points to it instead of repeating it.
            'line' => 'The yellow note at the top of the page says why',
            'button' => 'See your access',
        ],
        // 2-step verification switched off for a while (auth.totp_off_until, docs/decisions.md TF5): Admins and Reviewers. The whole warning
        // (anyone with a password signs in without the 6-digit code) is the setting's and Settings' (SETTINGS_PAGE code_off).
        'code_off' => [
            'title' => '2-step verification is OFF',
            'line' => 'It comes back on by itself on %s',
            'button' => 'Open the setting',
        ],
        'integrity' => [
            'title' => 'The nightly system check found %s problems',
            'title_one' => 'The nightly system check found 1 problem',
            'line' => 'Records do not agree somewhere: tell ' . self::ASK . ' the same day',
            'button' => 'See the system checks',
        ],
        'integrity_stale' => [
            'title' => 'The nightly system check has not run since %s',
            'line' => 'It should run every night: tell ' . self::ASK,
            'button' => 'See the system checks',
        ],
        'staff_requests' => [
            'title' => 'Staff access waiting for your OK',
            'unit' => ['waits for you', 'wait for you'],
            'line' => 'Admin, Reviewer or People manager jobs and sign-in resets',
            'button' => 'Open the list',
        ],
        // Review finding I1 (Y45): what an admin did to staff access and the approval rules lately, for the reviewers to look at.
        'watch' => [
            'title' => 'Staff and rule changes to look at',
            'unit' => ['change in the last %s days', 'changes in the last %s days'],
            'text' => 'People added, sign-ins reset and approval rules made looser. Check that each one was wanted.',
            'button' => 'Open the audit log',
        ],
        // Review finding I5 (Y42): a set-up window closed after too many wrong tries.
        'setup_closed' => [
            'title' => 'A sign-in set-up was closed after too many wrong tries',
            'unit' => ['person', 'people'],
            'line' => 'Ask the person: if it was not them, someone else tried',
            'button' => 'See who',
            'button_admin' => 'Open their page',
        ],
        'no_job' => [
            'title' => 'You cannot use anything yet',
            'text' => 'No job has been set for you. Ask ' . self::ASK_ROLE . ' to give you access. Tell him what your job is.',
        ],
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Start and settings pages: sign-in, password, To check, records, company details, settings and lists, staff
    // (plan §6.3-6.8, 6.13, 6.31-6.36). Service messages are never edited: these pages translate them by error code.

    /** Why this person cannot decide a check (Documents/Suppliers/CompanyDetails::refusal codes; their messages are the API's). */
    public const REFUSAL = [
        'own_document' => 'This is your own work, so another reviewer must check it.',
        'own_supplier' => 'You made or changed this supplier, so another reviewer must decide.',
        'own_change' => 'You made or confirmed this change, so another reviewer must check it.',
        'admin_cannot_review' => 'Admin cannot check or approve work.',
        'role_not_allowed' => 'Only Reviewers can decide this.',
    ];

    /** document_type.code => the screens' name of one record of that kind (document_type.name is the fallback). */
    public const DOC_TYPE = [
        'PO' => 'Purchase order',
        'GRN' => 'Delivery',
        'SINV' => 'Supplier invoice',
        'DN' => 'Return to a supplier',
        'CNT' => 'Stock count',
        'ADJ' => 'Adjustment',
        'WO' => 'Write-off',
        'TRD' => 'Hand-over',
        'TRB' => 'Take-back', // CW-1259 (0101)
        'SIN' => 'Stock in',
        'SOUT' => 'Stock out',
        'TRF' => 'Transfer',
        'REL' => 'Release',
        'RPK' => 'Repack', // Pack B
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'SCN' => 'Supplier credit note',
    ];

    /** document_type.code => many of that kind (lists, filters, sentences). */
    public const DOC_TYPES = [
        'PO' => 'Purchase orders',
        'GRN' => 'Deliveries',
        'SINV' => 'Supplier invoices',
        'DN' => 'Returns to suppliers',
        'CNT' => 'Stock counts',
        'ADJ' => 'Adjustments',
        'WO' => 'Write-offs',
        'TRD' => 'Hand-overs',
        'TRB' => 'Take-backs', // CW-1259 (0101)
        'SIN' => 'Stock in records',
        'SOUT' => 'Stock out records',
        'TRF' => 'Transfers',
        'REL' => 'Releases',
        'RPK' => 'Repacks', // Pack B
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'SCN' => 'Supplier credit notes',
    ];

    /** document.review_state, short (the "Reviewer check" filter and column). */
    public const CHECK_STATE = [
        'not_required' => 'Not needed',
        'pending' => 'Waiting',
        'approved' => 'OK',
        'rejected' => 'Not OK',
    ];

    /** Things to check (/ui/documents/reviews, plan §6.8). */
    public const CHECKS = [
        'how' => 'Top list: nothing happens until you say yes. Bottom list: already done – check it is right. You never check your own work: another reviewer does.',
        'kind' => 'Show',
        'everything' => 'Everything',
        'suppliers' => 'Suppliers',
        'company' => 'Company details',
        'show' => 'Show',
        'none' => 'Nothing is waiting for you to check.',
        'none_text' => 'When someone needs your OK or your check, it shows here.',
        'none_kind' => 'Nothing of this kind is waiting.',
        'none_kind_text' => 'Other kinds of work may be waiting.',
        'show_all' => 'Show everything',
        'empty_list' => 'Nothing here.',
        'what' => 'What',
        'why' => 'Why',
        'value' => 'Value (no VAT)',
        'items' => '%s items',
        'items_one' => '%s item',
        'asked_by' => 'Asked by',
        'asked_on' => 'Asked on',
        'check_by' => 'Check by',
        'next' => 'Next step',
        'late' => 'Late',
        'open' => 'Open',
        'order_no_number' => 'Order for %s (no number yet)',
        'record_no_number' => '%s (no number yet)',
        'cancellation' => 'Cancellation of %s',
        'supplier' => 'Supplier: %s',
        'company_changed' => 'Company details changed',
    ];

    /** All records (/ui/documents, plan §6.31). */
    public const RECORDS = [
        'today' => 'Today this list holds %s, and their cancellations.',
        'later' => '%s will appear here when those screens are added.',
        'none_live' => 'No kind of record is in use yet.',
        'po_hidden' => 'Purchase orders are only shown to buying staff.',
        'kind' => 'Kind',
        'all_kinds' => 'All kinds',
        'status' => 'Status',
        'any_status' => 'Any status',
        'check' => 'Reviewer check',
        'any_check' => 'Any',
        'search' => 'Number or supplier\'s reference',
        'show' => 'Show',
        'total_one' => '1 record, newest first.',
        'total_many' => '%s records, newest first.',
        'none' => 'No records yet.',
        'none_text' => 'A record appears here when it becomes final.',
        'none_po' => 'No records you can see yet.',
        'none_filter' => 'No record matches these filters.',
        'clear' => 'Show all records',
        'number' => 'Number',
        'what' => 'What',
        'date' => 'Date',
        'ref' => 'Supplier\'s reference',
        'made_by' => 'Made by',
        'final_on' => 'Final on',
        'no_number' => 'no number yet',
        'order_for' => 'Order for %s',
        'newer' => 'Newer',
        'older' => 'Older',
        'page' => 'Page %s of %s',
    ];

    /** One record (/ui/documents/{id}, plan §6.32). */
    /**
     * A draft anyone allowed may change (docs/decisions.md DA1-DA5; the owner, 18 Nov 2026: "anyone who have access should be able to edit it"):
     * the record's history of changes (who started it, who changed it, when: DraftChanges), and a save refused because someone saved the
     * draft after the page was drawn (409), naming who and when instead of "perhaps in another tab". %1$s a name, %2$s a time as
     * Html::clock says it ("14:32" today, else "17 Nov, 09:05").
     */
    public const DRAFT = [
        'changes' => 'History of changes',
        'started' => 'Started by %s, %s',
        'changed' => 'Changed by %s, %s',
        'earlier' => 'Earlier changes: %s more.',
        'conflict' => '%s changed this draft at %s while you were editing. Your changes were not saved: reload to see theirs.',
        'conflict_you' => 'You changed this draft at %s in another tab or window. The changes on this page were not saved: reload to see the newer version.',
        // The page drawn again with what was typed kept (a delivery's one page).
        'conflict_kept' => '%s changed this draft at %s while you were editing. Your changes were not saved: here it is as it is now, with what you typed. '
            . 'Check it and save again.',
        'conflict_kept_you' => 'You changed this draft at %s in another tab or window. The changes on this page were not saved: here it is as it is now, with '
            . 'what you typed. Check it and save again.',
        // "Make it final" pressed on a page drawn before someone else's save: nothing is made final.
        'conflict_final' => '%s changed this draft at %s while you had it open. It was not made final: look at their changes, then make it final.',
        'conflict_final_you' => 'You changed this draft at %s in another tab or window. It was not made final: look at it again, then make it final.',
        // The delivery's page after another person's change: drawn as it is now, only the line checks typed kept (DA3).
        'conflict_checks' => '%s changed this draft at %s while you were editing. Nothing was saved: here it is with their changes, and your line checks '
            . 'are kept. Make your other changes again, then save.',
        'conflict_checks_you' => 'You changed this draft at %s in another tab or window. Nothing was saved: here it is as it is now, with your line checks '
            . 'kept. Make your other changes again, then save.',
        // A form refused for another reason, drawn again without the lines removed meanwhile that it typed checks on (%s: "line 2").
        'lost_checks' => 'What you typed on %s is not shown again: that line was removed meanwhile.',
        // ... and when lines were added or removed meanwhile (then nothing typed on the lines is drawn back).
        'lines_changed' => 'Lines were added or removed meanwhile, so nothing you typed on the lines is shown again: check them again.',
        // The delivery's page drawn again with what was typed, except on the lines another person's save changed (%s: "line 3", "lines 2 and 5").
        'kept_except' => 'What you typed on %s is not shown again: the product or quantity changed there.',
        // A save went through, then "make it final" found the draft changed again by someone else in between: saved, not made final.
        'conflict_saved' => 'Your changes were saved, but %s changed this draft again at %s before it was made final. Look at their changes, then make it final.',
        'conflict_saved_you' => 'Your changes were saved, but this draft was changed again at %s in another tab or window before it was made final. Look at it '
            . 'again, then make it final.',
    ];

    /**
     * Who is here on a draft order (the live drafts plan, step 3b; docs/decisions.md LV18-LV25): what app.js shows under the title and on the
     * lines, read from the page (data-live-* of the order's form, or of its paper for a person who may only look: dev.md rule 17). %s: a
     * person's display name, a number, the clock ("14:02", UK time) or an order's number, in the order given.
     */
    public const LIVE = [
        'label' => 'Who else has this order open',
        'one' => '%s is here too',
        'two' => '%s and %s are here too',
        'many' => '%s others are here',
        'looking' => '%s is looking',
        'away' => '%s (away)',
        'looks' => '%s (looking)',
        'more' => '+%s',
        'joined' => '%s opened this order.',
        'left' => '%s left this order.',
        'paused' => 'Paused. Click to carry on.',
        'signed_out' => 'You were signed out. What you typed is still on this page, but it is not saved.',
        'sign_in' => 'Sign in again',
        'saved' => '%s saved a change at %s.',
        'saved_you' => 'You saved a change at %s in another tab or window.',
        'show' => 'Show it',
        // The order drawn again by "Show it" (what was typed on its saved lines is not kept, as on the page after a refused save).
        'shown' => 'Here is the order as it is now. The new lines you typed are kept; type any other change again.',
        'confirmed' => '%s confirmed this order. It is %s now.',
        'sent_ok' => '%s sent this order for its OK.',
        'cancelled' => '%s cancelled this draft.',
        'someone' => 'Someone',
        'open' => 'Open the order',
        // Each box saves by itself (live.mode on; the live drafts plan, step 4; docs/decisions.md LS12): the bar's status, the marks, Confirm.
        'saving' => 'Saving…',
        'all_saved' => 'All changes saved %s',
        'not_saved' => 'Not saved yet',
        'offline' => 'Not saved yet: no connection. Trying again.',
        'box_saved' => 'This box is saved.',
        'changed_by' => '%s changed this line while you were typing in it.',
        'removed_by' => '%s removed this line while you were typing in it.',
        'confirm_first' => 'Choose on the marked line first: someone changed it at the same moment as you.',
        'confirm_saving' => 'Saving your changes, then confirming the order.',
        'typing_line' => '%s is typing on line %s.',
        'typing_head' => '%s is typing in the order\'s details.',
        'confirm_anyway' => 'Confirm anyway',
        'wait' => 'Not now',
        'last_box' => 'Your last box was not saved: %s (%s).',
        'save_back' => 'Saving is back to the Save button: press Save to keep what you typed.',
    ];

    /**
     * The server's words of a draft order saved box by box (live.mode on; the live drafts plan, sections 4 and 5; docs/decisions.md LS12):
     * the choices of a clash on a line or a box, the changes said to the other open pages, the History card's lines and their fold, Confirm.
     */
    public const LIVE_SAVE = [
        'conflict_line' => '%s just changed this line (%s).',
        'theirs' => '%s\'s: %s.',
        'yours' => 'Yours: %s.',
        'keep' => 'Keep %s\'s',
        'use_mine' => 'Use mine',
        'gone' => '%s removed this line (%s).',
        'put_back' => 'Put it back with my change',
        'leave_removed' => 'Leave it removed',
        'remove_conflict' => '%s just changed this line: %s.',
        'remove_anyway' => 'Remove it anyway',
        'keep_it' => 'Keep it',
        'exists' => '%s just added this (%s). Add %s more?',
        'add_more' => 'Add %s more',
        'leave_it' => 'Leave it',
        'field_conflict' => '%s just changed this (%s).',
        'nothing_to_restore' => 'This line cannot be put back: only a line you removed yourself, and not put back yet, comes back.',
        'live_off' => 'Saving each box by itself was switched off. Press Save to keep what you typed.',
        'someone' => 'Someone',
        'empty' => 'empty',
        'packs' => '%s × %s',
        'at_price' => '%s at %s',
        'per_pack' => '%s items per pack',
        'confirm_changed_line' => '%s changed line %s a moment ago. Look, then confirm again.',
        'confirm_changed' => '%s changed this order a moment ago. Look, then confirm again.',
        // Said to the other open pages (one at a time, by the page's polite region).
        'ev_set' => '%s changed line %s (%s).',
        'ev_add' => '%s added line %s (%s).',
        'ev_remove' => '%s removed line %s (%s).',
        'ev_restore' => '%s put back line %s (%s).',
        'ev_head' => '%s changed %s.',
        'ev_supplier' => '%s changed the supplier to %s.',
        'ev_replace' => '%s changed the lines from a file.',
        // The History card: one line per person per minute, the changes in its fold.
        'ev_line' => '%s changed 1 line',
        'ev_lines' => '%s changed %s lines',
        'ev_details' => '%s changed the order\'s details',
        'ev_line_details' => '%s changed 1 line and the order\'s details',
        'ev_lines_details' => '%s changed %s lines and the order\'s details',
        'fold' => 'What changed',
        'fold_packs' => 'Packs %s → %s on %s',
        'fold_price' => 'Price %s → %s on %s',
        'fold_upp' => 'Items per pack %s → %s on %s',
        'fold_product' => '%s became %s',
        'fold_add' => 'Added %s (%s)',
        'fold_remove' => 'Removed %s',
        'fold_restore' => 'Put back %s',
        'fold_head' => '%s: %s → %s',
        'fold_supplier' => 'Supplier: %s → %s',
        'fold_replace' => 'Lines from a file (%s)',
    ];

    public const RECORD = [
        'later' => 'The screens for %s are coming later.',
        'open_order' => 'Open the order',
        'open_stock' => 'Open the stock record',
        'open_stock_note' => 'Its places, products, prices and files are on its own page in Stock.',
        'open_order_note' => 'Its own page under Purchasing: lines, sending, cancelling, and the PDF for the supplier.',
        'open_receipt' => 'Open the delivery',
        'open_receipt_note' => 'Its own page under Goods in: lines, their check, problems found, and the files.',
        'status' => 'Status',
        'check' => 'Reviewer check',
        'not_final' => 'Not final yet',
        'supplier' => 'Supplier',
        'value' => 'Value (no VAT)',
        'date' => 'Date',
        'warehouse' => 'Warehouse',
        'ref' => 'Supplier\'s reference',
        'reason' => 'Reason',
        'note' => 'Note',
        'made' => 'Made',
        'asked' => 'OK asked for',
        'final' => 'Final on',
        'cancelled' => 'Stopped',
        'by' => '%s by %s',
        'by_cw' => 'CW (set up)',
        'cancels' => 'Cancels',
        'cancelled_by' => 'Cancelled by',
        'cancel_asked' => 'Cancellation asked for',
        'cancel_waiting' => 'Cancellation waiting for a reviewer\'s OK',
        'download' => 'Download record (for the files – not for the supplier)',
        'tech' => 'Technical details',
        'fingerprint' => 'Fingerprint (shows the record was not changed)',
        // The decision
        'approval_title' => 'Needs your OK first',
        'review_title' => 'Reviewer check',
        'approval_text' => 'This %s (%s) is held back until a reviewer says OK. Check by %s.',
        'review_text' => 'This %s (%s) is final and waits for a reviewer\'s check. Check by %s.',
        'waiting' => 'Waiting for a reviewer.',
        'ok_approval' => 'OK, go ahead',
        'ok_review' => 'OK, it is right',
        'not_ok' => 'Not OK – say why',
        'note_optional' => 'Note (optional)',
        'why_not_ok' => 'Why it is not OK (required)',
        'does_ok_approval' => 'It becomes final now, as if the person who asked had done it.',
        'does_ok_cancel' => 'The cancellation becomes final now: the stock of the original record is put back.',
        'does_ok_review' => 'The check is closed. Nothing else changes.',
        'does_not_ok_approval' => 'The request is cancelled. Nothing is booked.',
        'does_not_ok_review' => 'A cancellation record is made now: the stock is put back.',
        'does_not_ok_cancel' => 'Your "not OK" is recorded and nothing is booked: a cancellation is never cancelled. '
            . 'If the original was right, the person who made it makes it again as a new record.',
        'does_not_ok_record' => 'Your "not OK" is recorded and the record stays (an order may already be with the supplier). The person who made it then cancels or corrects it.',
        // Cancelling a record (a cancellation record, the "reversal")
        'cancel_title' => 'Cancel this record',
        'cancel_text' => 'A final record is never changed. Cancelling it makes a cancellation record: a new record with every line the other way round. '
            . 'It puts the stock back exactly, and a reviewer checks it like any other. If it puts back more than the limit without a supplier document, a reviewer must OK it first.',
        'why' => 'Why',
        'choose' => 'Choose a reason',
        'cancel_button' => 'Make the cancellation record',
        'cancel_not_allowed' => 'You cannot cancel this kind of record. Nothing was changed.',
        'e_not_reversible' => 'This record cannot be cancelled: it is cancelled already, or it is a cancellation itself. Nothing was changed.',
        'e_reversal_pending' => 'A cancellation of this record already waits for a reviewer\'s OK. Nothing was changed.',
        'e_done' => 'There is nothing left to decide here: someone decided it meanwhile. Nothing was changed.',
        'reason_required' => 'Choose why the record is cancelled. Nothing was saved.',
        // Lines, files, history
        'lines' => 'Lines',
        'no_lines' => 'No lines.',
        'line' => 'Line',
        'product' => 'Product',
        'items' => 'Items',
        'per_item' => '£ per item',
        'total' => '£ total',
        'description' => 'Description',
        'files' => 'Files',
        'no_files' => 'No files.',
        'file_role' => 'What it is',
        'file' => 'File',
        'size' => 'Size',
        'added' => 'Added on',
        'history' => 'Checks',
        'no_history' => 'No check or OK was asked for.',
        'kind_approval' => 'OK asked for',
        'kind_review' => 'Reviewer check asked for',
        'asked_line' => '%s: %s by %s.',
        'why_line' => 'Why: %s.',
        'open_until' => 'Waiting. Check by %s.',
        'decided' => '%s by %s on %s.',
        'closed_cancelled' => 'Closed: the record was cancelled (%s).',
        'closed_withdrawn' => 'Closed: the person who asked cancelled the request.',
        'closed' => 'Closed on %s.',
        // --- Pack C: a supplier invoice, credit note or return opens on its own page in Purchasing.
        'open_paper' => 'Open it in Purchasing',
        'open_paper_note' => 'Its lines, how it matches, its credit notes and its files are there.',
    ];

    /** Notices after a click on a record page (DocumentsController::NOTICES). */
    public const RECORD_NOTICE = [
        'approved' => 'Done: you checked it and said OK.',
        'approved_posted' => 'Done: you said OK. It is final now, as if the person who asked had done it.',
        'rejected_review' => 'Done: you said not OK, so a cancellation record was made (linked below). The stock is put back.',
        'rejected_reversal' => 'Done: your "not OK" is recorded and nothing was booked, because a cancellation is never cancelled. '
            . 'If the original was right, the person who made it makes it again as a new record.',
        'rejected_approval' => 'Done: the request was cancelled. Nothing was booked.',
        'rejected_recorded' => 'Done: your "not OK" is recorded and the record stays (an order may already be with the supplier). The person who made it cancels or corrects it.',
        'reversed' => 'Done: the cancellation record is made. The stock of the original record is put back.',
        'reversal_submitted' => 'Cancellation asked for: it puts stock back without a supplier document above the limit, so a reviewer must OK it first. '
            . 'Nothing is numbered or booked until then.',
    ];

    /** Company details (/ui/reference/company and /edit, plan §6.13). */
    public const COMPANY = [
        'confirmed' => 'Confirmed',
        'not_confirmed' => 'Not confirmed',
        'confirmed_by' => 'Confirmed by %s on %s. Purchase orders print these details.',
        'banner' => 'Every purchase order PDF says "COMPANY DETAILS NOT CONFIRMED — DO NOT SEND" until a reviewer checks these details and confirms them.',
        'missing' => 'Still missing: %s.',
        'problems' => 'These details need correcting:',
        'problems_confirmed' => 'These details need correcting (they were confirmed before today\'s checks):',
        'check_first' => 'Check every detail below against the company\'s records (Companies House, the VAT registration certificate) and the warehouse address first.',
        'confirm_after' => 'After this, new purchase order PDFs no longer say DO NOT SEND.',
        'confirm' => 'These details are correct',
        'unsaved' => 'These details were copied from the old settings. Press "Change the details" and Save once (spaces and line breaks are tidied), then confirm them here.',
        'fill_in' => 'Press "%s", fill in what is missing or wrong, then confirm them here.',
        'add' => 'Add or change the details',
        'change' => 'Change the details',
        'vat_digits' => 'The check digits of the VAT number do not add up. Check it against the VAT registration certificate (it is kept as typed).',
        'rejected_one' => 'A reviewer said a change of these details is wrong. 1 confirmed order still prints it and says DO NOT SEND. Open it and press Cancel or Correct:',
        'rejected_many' => 'A reviewer said a change of these details is wrong. %s confirmed orders still print it and say DO NOT SEND. Open each one and press Cancel or Correct:',
        'stale_one' => '1 confirmed order still prints the old, unconfirmed details and says DO NOT SEND:',
        'stale_many' => '%s confirmed orders still print the old, unconfirmed details and say DO NOT SEND:',
        'stale_fix' => 'Open it and press Correct to make a copy with the right details.',
        'stale_fix_first' => 'Confirm the details first. Then open it and press Correct to make a copy with the confirmed details.',
        'sample' => 'See how a purchase order will look (PDF)',
        'look_reviewer' => 'Only a reviewer can change these. Tell them if something is wrong.',
        'look_admin' => 'You can only look here: Admin switches off your Reviewer job.',
        'details' => 'The details',
        'legal_name' => 'Legal name',
        'trading_name' => 'Trading name',
        'company_number' => 'Company number',
        'vat' => 'VAT',
        'address' => 'Registered address',
        'phone' => 'Purchasing phone',
        'email' => 'Purchasing e-mail',
        'delivery_address' => 'Delivery address',
        'not_given' => 'not given yet (needed before they can be confirmed; prints "[to be confirmed]")',
        // Only what is given shows (docs/decisions.md CQ2, CQ3): one sentence names what may be added later.
        'delivery_same' => 'Same as the registered address (no delivery address given)',
        'later' => 'Not given yet: %s. They are not needed: they can be added later with "Change the details", and they then show on the PDFs too.',
        'l_trading_name' => 'trading name',
        'l_company_number' => 'company number',
        'l_vat' => 'VAT',
        'l_phone' => 'purchasing phone',
        'l_email' => 'purchasing e-mail',
        'l_delivery_address' => 'delivery address',
        'l_vat_code' => 'VAT code of our invoices',
        'none' => 'none',
        'not_vat' => 'Not VAT registered',
        'last_saved' => 'Last saved',
        'by' => '%s by %s',
        'no_bank' => 'We never keep bank details here.',
        'checks' => 'Changes another reviewer must check',
        'checks_text' => 'Another reviewer must check this change (orders can still be sent meanwhile). If they say it is wrong, the PDFs say DO NOT SEND again until it is fixed.',
        'check_line' => '%s confirmed a change on %s.',
        'check_waiting' => 'Waiting for a check.',
        'check_by' => 'Check by %s.',
        'late' => 'Late',
        'check_decided' => '%s by %s on %s',
        'changed' => 'What changed since the details were last confirmed:',
        'was' => 'Was:',
        'now' => 'Now:',
        'empty' => '(empty)',
        'right' => 'Yes, the change is right',
        'right_does' => 'The check is closed. Nothing else changes.',
        'wrong' => 'Not OK – say why',
        'wrong_does' => 'If the details in use still carry this change, they are not confirmed any more: new purchase order PDFs say DO NOT SEND until someone corrects and confirms them.',
        'note_optional' => 'Note (optional)',
        'why_wrong' => 'What is wrong (required)',
        'alone' => 'Nobody else is a Reviewer yet, so this check stays open. It stops nothing. When a second person has the Reviewer job (Users), they can close it.',
        'history' => 'History',
        'no_history' => 'No details were saved yet.',
        'h_seed' => 'Copied from the old settings',
        'h_confirm' => '%s confirmed them',
        'h_unconfirm' => '%s made them not confirmed',
        'h_change' => '%s changed them',
        'h_check_open' => 'another reviewer still has to check this change',
        'h_check_ok' => 'another reviewer checked it: OK',
        'h_check_wrong' => 'another reviewer said it is wrong',
        'h_check_closed' => 'the check was closed',
        'why' => 'Why: %s',
        'broken' => 'This entry changed details, which this screen never does: tell the developer.',
        'set_up' => 'the set-up (copied from the old settings)',
        'old_settings' => 'the old settings',
        'set_up_short' => 'the set-up',
        // The form
        'back' => 'Back to the company details',
        'until_confirmed' => 'Until then the PDFs say DO NOT SEND.',
        'invalid' => 'Nothing was saved: some details need correcting (marked below).',
        'changed_meanwhile' => 'What changed meanwhile (your form still shows what you typed; saving it now replaces these):',
        'is_confirmed' => 'These details are confirmed. Saving a change makes them "not confirmed" until someone confirms them again. '
            . 'If you confirm your own change of the legal name, company number, VAT, purchasing e-mail or delivery address, another reviewer is asked to check it.',
        'the_company' => 'The company',
        'needed_line' => 'Only the legal name and the registered address are needed. Everything else is optional: add it now or later, and once it is given it shows on '
            . 'the purchase orders.',
        'legal_name_hint' => '(as registered at Companies House, for example Example Vapes Ltd)',
        'trading_name_hint' => '(optional: the name customers know, printed under the legal name)',
        'company_number_hint' => '(optional: 8 characters, for example 01234567 or SC123456)',
        'address_hint' => '(press Enter for each new line, up to %s lines)',
        'vat_registered' => 'VAT registered',
        'vat_not' => 'Not VAT registered',
        'vat_not_hint' => '(no VAT number is printed)',
        'vat_unknown' => 'Not known yet',
        'vat_optional' => 'Optional: with "Not known yet" no VAT number is printed. Choose the others whenever you want.',
        'vat_number' => 'VAT number',
        'vat_number_hint' => '(if VAT registered, for example GB 123 4567 89; spaces are fine)',
        'contact' => 'Purchasing contact',
        'phone_label' => 'Phone',
        'optional' => '(optional)',
        'email_label' => 'E-mail',
        'email_hint' => '(optional: where suppliers reply about orders)',
        'delivery' => 'Delivery',
        'delivery_hint' => '(optional: the warehouse goods are delivered to, printed in the "Deliver to" box; left empty, the registered address is printed there; '
            . 'up to %s lines)',
        'why_legend' => 'Why',
        'reason' => 'Reason for the change',
        'reason_hint' => '(optional, kept in the history)',
        'save' => 'Save',
        'cancel' => 'Cancel',
        'letters' => 'Letters such as é, ü, ß, £ and € print on the PDF; other alphabets and emoji do not, so they are refused. We never keep bank details here.',
        'saved_twice' => 'You already saved this form once. What you typed is kept below: check it and press Save again.',
        'now_details' => 'Here are the details as they are now: check them, then confirm again.',
        'changed_saved' => 'Someone changed the company details while you had them open (%s saved them on %s). Nothing was saved.',
        'changed_confirmed' => 'Someone changed the company details while you had them open (%s saved them on %s). Nothing was confirmed.',
        'changed_same_time' => 'Someone else saved the company details at the same moment. Nothing was saved.',
        'not_reviewer' => 'Only Reviewers change or check the company details. Nothing was changed.',
        // Pack H (0038; docs/decisions.md PH3): the VAT code of our own invoices and the currency.
        'vat_code' => 'VAT code of our invoices',
        'vat_code_hint' => '(optional: the VAT code a hand-over invoice charges, unless the customer has its own)',
        'vat_code_none' => 'Not said yet',
        'currency' => 'Currency',
        'currency_gbp' => 'Pounds (GBP)',
        'currency_line' => 'Every amount is in pounds (GBP): the only currency the warehouse uses.',
    ];

    /** Notices after a click on the company details (CompanyController::NOTICES). */
    public const COMPANY_NOTICE = [
        'saved' => 'Saved. The details are not confirmed yet: until someone confirms them, every purchase order PDF says DO NOT SEND.',
        'unchanged' => 'Nothing changed.',
        'confirmed' => 'Confirmed: purchase orders now print these details without DO NOT SEND.',
        'confirmed_review' => 'Confirmed: purchase orders now print these details without DO NOT SEND. You confirmed your own change of the legal name, '
            . 'company number, VAT, purchasing e-mail or delivery address, so another reviewer is asked to check it (orders can still be sent meanwhile).',
        'already' => 'These details were already confirmed.',
        'review_approved' => 'Done: you checked the change and said it is right.',
        'review_rejected' => 'Done: you said the change is wrong. The details in use carried it, so they are not confirmed any more: new purchase order PDFs '
            . 'say DO NOT SEND until someone corrects and confirms them.',
        'review_rejected_kept' => 'Done: you said the change is wrong. The details in use no longer carry it, so nothing else changed.',
    ];

    /** Settings and lists (/ui/reference/settings, reasons, series; plan §6.33, 6.34). */
    public const SETTINGS_PAGE = [
        'company_text' => 'Our name, numbers and addresses, printed on every purchase order',
        'not_confirmed_text' => 'Every purchase order PDF says DO NOT SEND until they are confirmed.',
        'see_company' => 'See the company details',
        'edit_company' => 'Add or change the company details',
        'settings' => 'Settings',
        'settings_text' => '"Not agreed yet" means the owner still has to say yes to this value. Open a setting to change it or to mark it agreed. '
            . 'Company details: use the box above. Approval rules have their own page.',
        'setting' => 'Setting',
        'value' => 'Value',
        'status' => 'Status',
        'what' => 'What it does',
        'changed' => 'Changed',
        // 2-step verification switched off for a while (auth.totp_off_until, docs/decisions.md TF5).
        'code_off' => '2-step verification is OFF until %s. Anyone who knows a person\'s password can sign in without the 6-digit code. '
            . 'It comes back on by itself at that time, or at once when its setting under Staff is emptied.',
        'code_off_open' => 'Open the setting',
        'agreed' => 'Agreed',
        'not_agreed' => 'Not agreed yet',
        'not_set' => 'not set',
        'yes' => 'Yes',
        'no' => 'No',
        'set_up' => 'When CW was set up (%s)',
        'on_server' => '%s (changed on the server)',
        'by' => '%s by %s',
        'open' => 'Open',
        'approval_rules' => 'Approval rules',
        'approval_rules_text' => 'Who checks what, the limits and the days are changed on the Approval rules page.',
        'access' => 'Who can do what',
        'rules' => 'Who checks what',
        'rules_text' => 'Only the kinds of record in use today. Nobody checks their own work.',
        'rule_all' => 'a reviewer checks every one within %s days.',
        'rule_over' => 'a reviewer checks those over %s items within %s days.',
        'rule_none' => 'no reviewer check.',
        'rule_value' => 'Over £%s needs a reviewer\'s OK first.',
        'rule_units' => 'Putting back more than %s items without a supplier document needs a reviewer\'s OK first.',
        'rule_record_po' => 'If the reviewer says not OK, the order stays and the buyer cancels or corrects it.',
        'rule_record' => 'If the reviewer says not OK, the record stays and the person who made it fixes it.',
        // A stock count's rule since CT8 (review M-4, 14 Oct 2026): the second person who answers a count difference.
        'rule_cnt_none' => 'no second person: whoever counted may answer their own count differences on Stock > Counts > Differences.',
        'rule_cnt_over' => 'a count difference of more than %s units is answered by a second person, not the one who counted it.',
        'rule_cnt_all' => 'every count difference is answered by a second person, not the one who counted it, and a reviewer also checks every count '
            . 'record within %s days.',
        'rule_record_cnt' => 'If the reviewer says not OK, the count stays: a count is put right by counting again.',
        'rule_reverse' => 'If the reviewer says not OK, a cancellation record is made.',
        'vat' => 'VAT codes',
        'code' => 'Code',
        'meaning' => 'Meaning',
        'rate' => 'Rate',
        'in_use' => 'In use',
        'footer' => 'A new supplier, or one used again, needs a reviewer\'s OK before anyone orders from it, and so does a change of a supplier\'s duty-stamp arrangement. '
            . 'We keep no supplier bank details. CW does not copy its costs to the websites.',
        // Reasons for stock changes
        'reasons_text' => 'For example a count, a write-off or a return. The list is not agreed yet. Reasons marked "set by CW" are never offered on a form. '
            . 'A free gift is reported apart; vaping and nicotine products may not be given away free to the public from 29 Oct 2026.',
        'download_reasons' => 'Download as a spreadsheet (CSV, opens in Excel)',
        'reason' => 'Reason',
        'used_for' => 'Used for',
        'direction' => 'Up or down',
        'needs_note' => 'Needs a note',
        'gift' => 'Free gift',
        'by_cw' => 'Set by CW',
        // How record numbers are made
        'series_text' => 'The numbers never restart each year. A record gets its number only when it becomes final; a draft or a cancelled request has none.',
        'kind' => 'Kind of record',
        'starts' => 'Starts with',
        'last' => 'Last number',
        'next' => 'Next number',
        'checks' => 'Reviewer checks',
        'ok_first' => 'OK needed first',
        'days' => 'Days to check',
        'screens' => 'Screens',
        'none_yet' => 'none yet',
        'live' => 'In use',
        'later' => 'Coming later',
        'every' => 'Every one',
        'over_items' => 'Over %s items',
        'none' => 'None',
        'over_value' => 'Over £%s (no VAT)',
        'over_units' => 'Putting back over %s items without a supplier document',
        // --- Pack C follow-up (PC19): a setting that is not used while the switch it depends on is off (greyed in the list).
        'unused_while_off' => 'Not used while "%s" is off.',
        // ---- Rules and numbers on the approved TP_Settings (wave w13, docs/decisions.md W13.9): a card per topic, a row per setting.
        'title' => 'Rules and numbers',
        'find' => 'Find a setting',
        'clear_find' => 'Clear the search',
        'new_value' => 'New value',
        'why' => 'Why',
        'why_label' => 'Why the change (kept in its history)',
        'save' => 'Save',
        'change' => 'Change',
        'last_changed' => 'Last changed %s',
        'foot' => 'Each change is saved on its own, with who changed it and when (History).',
        'none_found' => 'No setting has these words.',
        'none_found_text' => 'Clear the search to see every setting.',
        'unit_days' => 'days',
        'unit_minutes' => 'minutes',
        'unit_hours' => 'hours',
        'unit_percent' => '%',
        'unit_units' => 'units',
        'unit_rows' => 'rows',
        'unit_items' => 'items',
        'vat_off' => 'Not in use',
        // The other pages of Settings on the same shell (W13.10-W13.14): a list's row and its record's facts.
        'facts' => 'What it is',
        'changes' => 'Change it',
        'history_short' => 'History',
        'series_card' => 'Each kind of record',
        'series_line' => 'Starts with %s · last number %s',
        'series_none' => 'Starts with %s · none yet',
        'series_rules' => 'Reviewer checks: %s · OK needed first: %s · days to check: %s',
    ];

    /** reason_code.applies_to and direction words (Reasons for stock changes). */
    public const REASON_USE = [
        'adjustment' => 'stock corrections',
        'write_off' => 'write-offs',
        'count' => 'stock counts',
        'return' => 'customer returns',
        'supplier_return' => 'returns to suppliers',
        'reversal' => 'cancelling records (deliveries and others)',
        // The order screens (Y51).
        'po_cancel' => 'cancelling a confirmed order',
        'po_draft_cancel' => 'cancelling an order not confirmed yet',
        'po_amend' => 'correcting a confirmed order',
        // The stock records of pack A1.
        'stock_in' => 'stock in',
        'stock_out' => 'stock out',
        'increase' => 'Up',
        'decrease' => 'Down',
        'either' => 'Up or down',
    ];

    /** app_setting key prefix => the topic its settings are listed under. */
    public const SETTING_TOPIC = [
        'counts' => 'Stock counts',
        'stock' => 'Stock records',
        'po' => 'Purchase orders',
        'suppliers' => 'Suppliers',
        'reorder' => 'Reorder',
        'costs' => 'Costs',
        'company' => 'Company details',
        'receiving' => 'Deliveries',
        'site_writer' => 'Websites',
        'approvals' => 'Approval rules',
        'staff' => 'Staff',
        'session' => 'Staff', // how long a person stays signed in (0047, SL4)
        'auth' => 'Staff', // 2-step verification switched off for a while (0048, TF5)
        'mapping' => 'Matching products',
        'sales' => 'Sales and dispatch', // pack D (PD9)
        'items' => 'Items', // Pack B
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices' => 'Supplier invoices',
        'arrivals' => 'Goods on their way', // pack J (PJ5, PJ6, PJ12)
        // Pack F (PF10, PF11, PF3, PF7)
        'alerts' => 'Alerts',
        'housekeeping' => 'Clean-up',
        'relay' => 'Messages from ERPNext',
        // ---- Pack E
        'reports' => 'Reports',
        // ---- end Pack E
        // Pack I (0039).
        'erp_opening' => 'Opening stock from ERPNext',
        // Pack H (0038).
        'handovers' => 'Hand-overs',
        'duty' => 'Vaping duty',
        'rollback' => 'Way back to ERPNext', // Pack RB (0046)
        'erp_copy' => 'Invoices from ERPNext', // CW-917 (0060, EC2)
        'live' => 'Working together', // who is here on a draft order (0070, LV9)
        'ai' => 'Claude reads uploads', // 0082 (AI7)
    ];

    /** app_setting key => what the setting does, in words (the migration's description is the fallback). */
    public const SETTING_HELP = [
        // 0084 (docs/decisions.md GPF2, GPF3, GPF6, GPF9): Global Payments' card fees
        'profit.gp_from_vpg_online' => 'The first day card orders get a Global Payments fee in the profit (the 1st of a month). Empty: not counted.',
        'profit.gp_until_vpg_online' => 'The last day card orders get a fee from this account. Empty: no end.',
        'profit.gp_shops_vpg_online' => 'The shops whose card, Apple Pay and Google Pay payments go through this account. Each order\'s fee stays on its own shop.',
        'profit.gp_rate_vpg_online' => 'Each card order\'s fee is estimated at this percent of what the card was charged, until the month\'s invoice is entered. '
            . 'Each invoice entered can set it.',
        'profit.gp_merchant_vpg_online' => 'The merchant number printed on this account\'s invoices: an invoice with another number is refused.',
        'profit.gp_from_ef_online' => 'The first day card orders get a Global Payments fee in the profit (the 1st of a month). Empty: not counted.',
        'profit.gp_until_ef_online' => 'The last day card orders get a fee from this account (its contract ends). Empty: no end.',
        'profit.gp_shops_ef_online' => 'The shops whose card, Apple Pay and Google Pay payments go through this account. Each order\'s fee stays on its own shop.',
        'profit.gp_rate_ef_online' => 'Each card order\'s fee is estimated at this percent of what the card was charged, until the month\'s invoice is entered. '
            . 'Each invoice entered can set it.',
        'profit.gp_merchant_ef_online' => 'The merchant number printed on this account\'s invoices: an invoice with another number is refused.',
        'profit.gp_expense_suppliers' => 'An expense from one of these suppliers that is a card fees invoice already entered is refused, so it is never counted twice.',
        'profit.gp_takings_gap_pct' => 'When an invoice\'s sales are further than this from CW\'s card takings of the month, the page asks you to check and tick.',
        // 0094 (CW-1230, MC1, MC13, MC16)
        'profit.money_from_hayativapes' => 'The first UK day Hayati Vapes\' orders are taken into the profit (their money, buying cost, Royal Mail and fees). Empty: off. '
            . 'It cannot be emptied, or moved after an order CW holds, while CW holds the shop\'s orders.',
        'profit.money_from_eluxsalt' => 'The first UK day Elux Salt\'s orders are taken into the profit (their money, buying cost, Royal Mail and fees). Empty: off. '
            . 'It cannot be emptied, or moved after an order CW holds, while CW holds the shop\'s orders.',
        'profit.real_from_hayativapes' => 'The first day Hayati Vapes\' real profit counts (never before the first day CW holds its sales). Empty: not started.',
        'profit.real_from_eluxsalt' => 'The first day Elux Salt\'s real profit counts (never before the first day CW holds its sales). Empty: not started.',
        'profit.card_rate_eluxsalt' => 'Each Elux Salt order\'s card fee (Viva.com) is estimated at this percent of what the card was charged. Empty: no estimate '
            . '(the fee is not known). A change works the orders out again.',
        'profit.gp_invoice_late_days' => 'The health alert says a month\'s Global Payments invoice is not entered once this many days have passed after the month\'s end.',
        'profit.gp_shop_from_vapeandgo' => 'Before this day the shop\'s card orders get no card fee; their share of an invoice goes on the account\'s main shop (on no order).',
        'profit.gp_shop_from_vapebig' => 'Before this day the shop\'s card orders get no card fee; their share of an invoice goes on Vape and Go (on no order).',
        'profit.gp_shop_from_electrofag' => 'Before this day the shop\'s card orders get no card fee.',
        // "Claude reads the upload" (0082; docs/decisions.md AI7, AI8).
        'ai.read_uploads' => 'On: on Profit > Delivery bills (a Royal Mail bill) and Profit > Expenses (an invoice) staff may drop a PDF or a photo; CW sends it to '
            . 'Claude (Anthropic\'s API), fills the same check page or form, and a person still presses Store or Save. CW\'s own checks still decide. Off: '
            . 'nothing is sent; uploading works as before. Needs the API key below.',
        'ai.anthropic_api_key' => 'The key CW uses for Claude, from the Anthropic console (API keys). Paste it here once: it is never shown again and never '
            . 'logged (the history keeps only a fingerprint). Empty: Claude reads nothing.',
        'ai.model' => 'The Claude model that reads the documents (claude-opus-5-5). When you change it, change the two prices below to that model\'s.',
        'ai.effort' => 'How hard Claude thinks while it reads: low, medium, high, xhigh or max. Higher reads difficult documents better, costs more and takes longer.',
        'ai.monthly_limit_gbp' => 'The most Claude\'s reading may cost in a UK month, in pounds (each document\'s tokens at the two prices below). At the limit no new '
            . 'reading starts until the next month; uploading as before still works. 0: no reading.',
        'ai.price_input_gbp_per_mtok' => 'The price of the model above for a million tokens sent to it (the document and what CW asks), in pounds. Claude Opus 5.5: '
            . '$4, here at $1 = £0.80.',
        'ai.price_output_gbp_per_mtok' => 'The price of the model above for a million tokens it writes (its thinking included), in pounds. Claude Opus 5.5: $20, '
            . 'here at $1 = £0.80.',
        // Stock counting (pack A2a, 0029; docs/decisions.md CT4, CT6, CT10).
        'counts.plan_days' => 'The count plan: every item should be counted at least once in this many days (1 to 730). Stock > Counts says how many '
            . 'items are inside the plan and how many are overdue, and lists what to count next.',
        'counts.sheet_shows_stock' => 'On: a count sheet, and its download, show what the system holds beside each item. Off: the person counting does '
            . 'not see it until they have entered a quantity (a blind count).',
        'counts.review_over_units' => 'After a count is made final, a difference of more than this many units, up or down, waits on Stock > Counts > '
            . 'Differences for a person to accept or reject it. 0: every difference waits.',
        'counts.review_over_percent' => 'After a count is made final, a difference of more than this percent of what the system held waits on Stock > '
            . 'Counts > Differences for a person to accept or reject it. 0: the percent is not used. Where the system held nothing, any difference waits.',
        'counts.time_window_max_minutes' => 'When a count sheet is made final, a line may be booked under the count time of a line counted a little '
            . 'earlier, when nothing moved in between: one record holds at most 20 count times. This is the most minutes a line\'s time may move back '
            . '(0 to 60). Up to 10, a parcel sent or brought back in that gap and reported late is flagged on Stock > Counts > Differences; above 10 '
            . 'it may not be. A sheet that needs more count times is refused, and the lines to count again are marked.',
        'stock.cancel_not_restockable' => 'When a store cancels a paid item and ticks "don\'t restock" (opened or damaged). "Write it off at once": the '
            . 'item leaves stock straight away, as a write-off at its average cost, and nobody has to count it again. "Move it to Doubtful cancels": the '
            . 'way before: it waits in Doubtful cancels until someone counts it. Either way the shop\'s stock figure does not move. If the store takes '
            . 'the cancel back, CW puts the item back exactly as it took it out.',
        'profit.swap_rule' => 'When a packer sends another item on a sub order in place of one not on the shelf (a swap). "On": the original order keeps '
            . 'its sale, the item sent counts its cost against it, and the sub order is not counted as an order. "Off": the swaps are kept and listed, '
            . 'and every figure is worked out as before. After a change, the swapped orders must be worked out again (the operations notes say how).',
        'stock.cancel_reason_rule' => 'When a store cancels a paid item, does not restock it and says it was not on the shelf (a swap at packing). "On": '
            . 'if CW has stock of it on its way, or none on the shelf by its own figures, the item is only freed: nothing is written off and nothing is '
            . 'counted. Otherwise the rule above as before, and the item goes on Inventory > Counts > Count today for someone to count it. The item '
            . 'always stays on sale. "Off": CW only notes the reason on the movement, the way before.',
        'stock.own_items_shop' => 'The code of the shop whose own goods Settings > Own items lists (vapebig: Vape Big). Our profit, stock value, purchasing '
            . 'and reorder figures leave those items out, and the shop\'s profit page shows them on their own line. It can name another shop only while '
            . 'no item is the first shop\'s own.',
        'stock.adjust_opens_on' => 'A new adjustment (Stock > Adjustments) opens with this reason chosen for every line. The person can still choose another. '
            . 'Only a reason offered on stock corrections can be chosen here (Settings > Reasons). None: the person chooses each time. If the reason is '
            . 'switched off later, or is no longer offered on stock corrections, the page opens on Data correction again.',
        // Who is here on a draft order (0070; docs/decisions.md LV9).
        'live.mode' => '"off": nobody sees who else has a draft order open, and the pages do not check. "presence": a draft order shows who else has it '
            . 'open, and the line and box each person is in, in their own colour; a person who can only look is shown as looking; changes are saved with '
            . 'the Save button. "on": the same, and each box saves by itself when you leave it: the others see the change in about 3 seconds, and if two '
            . 'people change the same line at the same moment, the second one chooses which to keep. Back to "presence" brings the Save button back.',
        'live.poll_seconds' => 'While someone else has the same draft order open, each open page checks this often who is here. Fewer seconds: the marks '
            . 'move sooner. More seconds: less work for the server.',
        'live.alone_seconds' => 'While nobody else has the draft order open, the page checks this often instead, to save the server work. A person who '
            . 'opens the same draft is seen by the first one within this time.',
        'live.gone_seconds' => 'A person whose page stopped checking (closed without a word, or the network lost) is no longer shown after this many '
            . 'seconds, and never before their next check could have come. A person who is away (no key or mouse for a while) is shown as away for up '
            . 'to ten minutes.',
        'po.terms' => 'The text printed under every purchase order.',
        'po.default_vat_code' => 'Used on a new order line when the supplier has no VAT code.',
        'po.over_delivery_tolerance_pct' => 'How much more than ordered goods in may still accept on a delivery.',
        'receiving.unstamped_refusal_from' => 'From this date (the day the delivery arrived) an e-liquid that needs a duty stamp and has none is refused, or held '
            . 'back as unstamped. Before it, unstamped stock is taken only with the supplier\'s proof that it was made or brought in before 1 Oct 2026.',
        'receiving.duty_pence_per_ml' => 'Vaping Products Duty per ml (£2.20 per 10 ml from 1 Oct 2026). A delivery shows the duty to expect, for information only.',
        'receiving.backdate_max_days' => 'How many days back a delivery may say the goods arrived, when it is booked in later from a paper sheet because the '
            . 'system was down. A reason is always needed.',
        'receiving.mode_after_out_of_stock' => 'The selling mode a delivery gives a product that was Out-Of-Stock (or had no mode) when its earlier mode is not '
            . 'known: In-Stock or From-Warehouse.',
        'receiving.price_gap_pct' => 'A delivery line received against its order whose price an item is more than this far from the order\'s price (either way) '
            . 'is shown on its line, and booking in asks once whether the prices are right.',
        'site_writer.receipt_mode_sites' => 'The websites on which a booked-in delivery sets the product\'s selling mode (empty: none). Only for products whose '
            . 'stock is not counted yet: counted products follow their stock rule.',
        'costs.site_writeback' => 'Write the warehouse average cost into the websites\' cost field (not available yet).',
        'suppliers.approval_due_days' => 'A reviewer should decide a new supplier, or a change of its duty-stamp arrangement, within this many days.',
        'suppliers.change_review' => 'When the details of a supplier we order from change, a reviewer checks them afterwards. Orders are not stopped.',
        // 0062 (SD1): the owner, 5 Nov 2026: ERPNext never kept these, so none is needed unless switched on.
        'suppliers.need_address' => 'On: a supplier is usable only once its address line 1, postcode and country are filled in. Off: not needed.',
        'suppliers.need_contact' => 'On: a supplier is usable only once it has an e-mail or a phone number. Off: not needed.',
        'suppliers.need_payment_terms' => 'On: a supplier is usable only once its payment terms are filled in. Off: not needed.',
        'suppliers.need_due_diligence' => 'On: a supplier is usable only once someone has recorded its due-diligence check (when, who, next review). Off: not needed; a check recorded is still shown, and an overdue one still warns on orders.',
        'reorder.default_lead_days' => 'Days from order to delivery, when neither the product, the supplier\'s product nor the supplier says.',
        'reorder.default_review_days' => 'Days until the next order to the same supplier, when the supplier does not say.',
        'reorder.default_safety_days' => 'Extra days of stock to keep (5, the same as now).',
        'reorder.short_window_days' => 'Reorder looks at the sales of this many recent days (4 weeks).',
        'reorder.long_window_days' => 'Reorder also looks at the sales of this many days (3 months).',
        'reorder.short_weight' => 'How much the recent days weigh in the mix (0.5 = half).',
        'reorder.min_valid_days_short' => 'With fewer usable days than this, the recent days are not used.',
        'reorder.min_valid_days_long' => 'With fewer usable days than this, the longer period is not used.',
        'reorder.spike_cap_multiple' => 'A day that sold more than this many times a normal day is lowered to that.',
        'reorder.spike_cap_floor' => 'A very high day is never lowered below this many items.',
        'reorder.promo_price_drop' => 'A brand\'s day is treated as a promotion when all three promotion checks are met. First: its price per item is this much below normal (0.10 = 10% lower).',
        'reorder.promo_units_uplift' => 'Second promotion check: it sold at least this many times its normal amount (1.5 = one and a half times).',
        'reorder.promo_min_units' => 'Third promotion check: the brand sold at least this many items that day.',
        'reorder.stale_history_days' => 'Warn when a website\'s loaded sales end more than this many days ago.',
        // --- Pack G
        'reorder.own_sales_stores' => 'For these stores, sales from the day after they connected come from CW\'s own record. Before that day, and for other stores, the loaded sales are used. Empty: loaded sales only.',
        'reorder.refresh_minutes' => 'Stock, orders and suggestions on Reorder are worked out again this often.',
        'reorder.refresh_chunk_items' => 'The list is worked out in steps of this many products, so no step holds the database long.',
        'reorder.refresh_inline_max_items' => 'After a click or a settings change, up to this many products are worked out at once. More wait for the next time.',
        'reorder.demand_hour' => 'From this hour, UK time, sales are worked out again once a day.',
        'reorder.fold_refold_days' => 'The last days of CW\'s own sales are read again each night, so a late cancellation is counted.',
        'reorder.fold_days_per_run' => 'One run reads at most this many days of CW\'s own sales. The next run goes on.',
        'reorder.low_stock_bulk_max' => 'One click on Low-stock warnings changes at most this many products.',
        'reorder.draft_skip_no_price' => 'When on, "Create draft orders" leaves out a product with no price yet and lists it.',
        'reorder.own_store_silent_days' => 'When a shop whose sales come from CW\'s own record has no sale for more than this many days, its link may be down: '
            . 'its days since its last sale are left out (not counted as days without a sale), and Home names the shop.',
        'reorder.own_stock_from' => 'From this day, the days a product was sold out in CW at the end of the day are left out of the shops\' sales, as the '
            . 'loaded sales leave out sold-out days. Empty: CW\'s sold-out days are not used.',
        // --- end of Pack G
        // Buy for N days (0061, BF5)
        'reorder.buy_for_presets' => 'The choices under "Buy for" on Reorder, in days, with commas: 7 shows as 1 week, 14 as 2 weeks. People may also type a number. '
            . 'A number outside the fewest and most days below is not offered.',
        'reorder.buy_for_min_days' => 'The fewest days a person may buy for on Reorder.',
        'reorder.buy_for_max_days' => 'The most days a person may buy for on Reorder.',
        'company.confirmed' => 'Until the owner confirms the company details, every purchase order PDF says DO NOT SEND.',
        'approvals.supplier_activation' => 'A new supplier, a supplier used again, and an overseas supplier\'s duty-stamp arrangement wait for a reviewer\'s OK. '
            . 'Off: a buyer\'s request makes the supplier usable at once, marked "approved alone".',
        'approvals.match_multiple' => 'A match where 1 sale uses more or less than 1 warehouse product waits for a second matching lead.',
        'approvals.match_counted' => 'Joining (or undoing a join of) products whose stock was counted waits for a second matching lead.',
        'approvals.company_own_change' => 'A reviewer who confirms their own change of our name, numbers, purchasing e-mail or delivery address gets another '
            . 'reviewer\'s check afterwards.',
        'approvals.staff_grant' => 'Giving someone the Admin, Reviewer or People manager job, or a job given one of their powers on the Roles and '
            . 'permissions page, waits for a reviewer\'s OK. Off: the change of an Admin or People manager works at once.',
        'approvals.staff_reset' => 'A new sign-in code, password or sign-up sheet for someone with Admin, Reviewer or People manager, or with a job given '
            . 'one of their powers on the Roles and permissions page, waits for a reviewer\'s OK. Off: the Admin or People manager makes it at once.',
        'staff.setup_max_fails' => 'After this many wrong tries, a sign-in set-up closes: the person cannot try again until the admin makes a new sheet, and the Dashboard says so.',
        'staff.sign_in_address' => 'The address staff open to sign in, for example https://warehouse.example.com. The sign-up sheets print it. Leave it empty until you know it.',
        'approvals.spot_check_size' => 'How many strong matches a spot check holds. A smaller spot check never confirms the rest together.',
        'approvals.mapping_bulk_second_ok' => 'Matches confirmed, and new products created, from a ticked list wait for a second matching lead.',
        'mapping.bulk_confirm_bands' => 'On these lists people may tick website products and confirm the suggested matches together. '
            . 'The other lists are decided one at a time. Untick all to allow none.',
        'mapping.bulk_max_rows' => 'The most website products one bulk action takes. A page shows 50. On By item it is the most suggested variants '
            . 'of the ticked items.',
        'mapping.by_item_page_size' => 'How many items Products › By item shows on a page when it opens: 50, 100 or 200. On the page itself anyone '
            . 'can show another number for a while.',
        'mapping.new_variants_days' => 'The New variants page opens with the variants first seen in this many days (30: the last month). '
            . 'The page also offers 7, 30 and 90 days and any time.',
        'mapping.arrival_stores' => 'The check on arrival looks at the newly arrived variants of these stores (store codes, with commas between them). '
            . 'Empty: the check is switched off. It only suggests: a variant whose barcode, or whose web address copied from the main store, points to '
            . 'an item gets a suggestion for a person to confirm. No AI looks at it. It leaves every variant a person or another computer check has '
            . 'already dealt with.',
        'mapping.arrival_main_store' => 'The store the warehouse items were made from (one store code). A variant of another store whose web address '
            . 'was copied from one of its variants is suggested for that variant\'s item. Empty: no copied web address is used.',
        'mapping.arrival_bulk_confirm' => 'Off: a match found by the check on arrival has no tick box, and each is opened and decided on its own page. '
            . 'On: a match with nothing against it can be ticked and confirmed with others. One with a warning, a "not sure" and a "clues disagree" are '
            . 'always decided on their own page.',
        'mapping.arrival_max_per_run' => 'The most variants the check on arrival looks at in one run. The rest wait for the next run.',
        'mapping.arrival_max_seconds' => 'A run of the check on arrival stops after this many seconds and goes on at its next run.',
        'mapping.arrival_queue_alarm' => 'When more variants of one store than this wait for the check on arrival (a whole store was just loaded, '
            . 'say), the timer leaves that store alone until someone has run the check for it by hand (ask ' . self::ASK . ').',
        'mapping.arrival_state_max_days' => 'In days. The warehouse keeps what each website last said of a variant: whether it is on sale, and '
            . 'whether it is a page heading. "Create as new items" takes a variant only while that is known and not older than this. An older '
            . 'state reads as not known: such a variant is skipped until its store\'s list is loaded again, or a person opens it and decides.',
        'mapping.landing_rule_on_arrival' => 'On: a new website product is marked as a landing page when the rule is sure: it has no option of its own, '
            . 'and other options of the same page have one. Off: only when the website itself says it is a landing page. A matching lead can '
            . 'always put one back as a real product.',
        // 0051 (HU1, hide-unsold): on or off; the year is said because it cannot change (the stores send the units of a year).
        'mapping.hide_unsold_days' => '365 (on): a website product that is not matched yet and sold nothing in the last 365 days is left out of '
            . 'Store products, To review, New variants and Simple matching\'s choices when it was already on its store at the store\'s first load, '
            . 'or was first seen more than 365 days ago. A product added after that load is shown until it is a year old. Its exact ID or '
            . 'barcode still finds it, its first sale brings it back, and Store products says how many are hidden, with a link to show them. '
            . '0 (off): every product is listed. Only these two: the websites send the units of the last year, not of any number of days.',
        // 0053 (PV18): the open orders board's "Received or closed" group.
        'po.board_recent_days' => 'How many days a delivered or closed order still shows on the purchase orders board (its "Received or closed" '
            . 'group). Older ones are under "All orders" and "Closed and cancelled".',
        // 0071 (LP2): one look for a purchase order, the old form kept as the way back for one release.
        'po.draft_look' => '"paper": a draft or a new order looks like a saved order, and its figures are typed in place (a box shows when the mouse '
            . 'is on it or the cursor is in it). "form": the grey one-page form as before. Saving is the same either way.',
        'staff.setup_hours' => 'How long a new person, or one told to choose a new password, has to set up their sign-in (at most a week).',
        'staff.min_reviewers' => 'Users and the Dashboard warn when fewer people than this can approve work.',
        // How long a person stays signed in (0047, docs/decisions.md SL4): the words never repeat the value (rule 20).
        'session.idle_minutes' => 'A person who opens no page for this many minutes is signed out, and signs in again. '
            . '1,440 minutes is a day; 10,080 is a week. A change applies from each person\'s next page.',
        'session.absolute_hours' => 'However active a person is, they are signed out this many hours after signing in. Closing the browser does not '
            . 'sign them out, so on a shared computer they should sign out themselves. 24 hours is a day; 168 is a week. A shorter time applies at '
            . 'once; a longer one from each person\'s next sign-in.',
        // CW-1198 (0088; docs/decisions.md OV5, OV6, OV8)
        'staff.owner_view' => 'Off: nobody can be given the job "Business owner (view only)" and it opens nothing, for every holder at once (the quick '
            . 'stop). On: a People manager can give it, alone, and its holder sees the Dashboard and the Profit section.',
        'session.owner_idle_minutes' => 'The business owner\'s job is signed out after this many minutes without opening a page (the shorter of this and '
            . 'the minutes away for everyone). 1,440 minutes is a day.',
        'session.owner_absolute_hours' => 'The business owner\'s job is signed out this many hours after signing in, however active (the shorter of this '
            . 'and the hours for everyone). 168 hours is a week.',
        'profit.shop_choice_minutes' => 'For a person with a shop shown first: a shop picked on the shop switch stays on every Profit page for this many '
            . 'minutes of use, then the shop shown first again. 0: every page opens on the shop shown first.',
        // 2-step verification switched off for a while (0048, docs/decisions.md TF1, TF5): says plainly it is a risk and when it ends.
        'auth.totp_off_until' => 'A security risk: until this time, anyone who knows a person\'s password can sign in as them without the 6-digit code. '
            . 'Type a UK date and time, like 2026-10-27 18:00, at most 90 days ahead. At that time the code is asked for again by itself. '
            . 'Leave it empty to ask for the code always: that is the safe choice.',
        // ---- Pack D (docs/decisions.md PD9) ----
        'sales.page_size' => 'How many rows Stock › Sales shows on a page (Orders, Dispatch, Returns), and how many sold units of one order: 25, 50, 100 or 200.',
        'sales.default_days' => 'Store orders opens with the orders placed in this many days, today included (7: the last week). '
            . 'The page also offers any time and dates of your own.',
        'sales.late_hours' => 'A paid order that is not sent this many hours after payment is late on Dispatch (24: a day). At most 30 days.',
        'sales.csv_max_rows' => 'The most rows one spreadsheet of Stock › Sales holds. A spreadsheet that stops says so in its last row.',
        'sales.scan_max_rows' => 'Some lists of Stock › Sales cannot find their rows directly, for example orders with a unit returned that came in '
            . 'without a reservation. Such a page reads at most this many rows, then says it stopped and offers to read on.',
        // ---- end of pack D ----
        // Pack B
        'items.pack_suggest_single_sold' => 'On: Products › Multipacks suggests selling a pack item\'s variants as that many singles a sale only when the single item is '
            . 'sold on its own (a variant is matched to it with 1 unit a sale). Off: it suggests it for every pack item. A person always decides on the variant\'s page.',
        'items.family_bulk_max_rows' => 'The most items one change of a family takes: a pasted list, or the ticked items taken out.',
        'items.repack_carry_cost' => 'On: what a repack makes carries the average cost of what it took apart (a box of 10 at £12 gives singles at £1.20). '
            . 'Off: what it makes has no cost of its own and is valued at the average cost later.',
        'approvals.item_by_hand_check' => 'A second person checks each item made by hand, afterwards, on Products › Add item. The item can be used at once.',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        // --- Pack J (0041)
        'arrivals.late_hours' => 'An invoice\'s goods that have not arrived this many hours after it was made final show as late on Goods in › Arriving.',
        // CW-1155 (0076)
        'arrivals.rest_late_days' => 'An invoice still waiting for units that came short is marked late (in red) on Purchase invoices › To match, on the invoice and on its '
            . 'receipt this many days after its first receipt was booked in.',
        'arrivals.sell_before_default' => 'On: the goods on a final invoice of a supplier without its own choice are sold on the websites before they arrive '
            . '(customers can order overnight; the orders go out when the goods land). Off: they are sold once received. Each supplier can choose on its page.',
        'arrivals.default_mode' => 'count: the goods are counted on arrival by Goods in (they wait in Arriving). received: they are booked as received the moment '
            . 'the invoice is final, without a count. For a supplier without its own choice; each invoice can still choose.',
        // --- Pack RB (0046)
        'rollback.cw_warehouses' => 'The warehouses, by their short codes separated by commas, whose stock ERPNext\'s own figure stands for. The rollback '
            . 'file carries what CW booked there; a move between two of them adds up to nothing. VERIFY belongs here: a website\'s cancel moves units '
            . 'into it, and ERPNext never took them out.',
        'rollback.erp_warehouse' => 'The ERPNext warehouse the rollback file\'s entries take stock into and out of, written exactly as in ERPNext.',
        'rollback.erp_company' => 'The ERPNext company of the rollback file\'s entries, written exactly as in ERPNext.',
        'rollback.max_rows' => 'A rollback file that would read more stock rows than this stops before reading them and says so: raise it when the machine '
            . 'has the memory (each carried row takes a few kilobytes), or make the file from a later moment.',
        'invoices.check_price' => 'Off (as the owner chose on 15 Oct 2026): the price on the supplier\'s invoice is the right price. A line whose price differs from '
            . 'the order is still matched; the difference is shown on the invoice and recorded for the stock value. On: a price outside the two price tolerances '
            . 'below needs a person on "To match". The units are checked either way: billing more than arrived always needs a person.',
        'invoices.price_tolerance_pct' => 'A line whose price differs from the order (else the delivery) by at most this percentage still matches "within the tolerance". 0: this test is off.',
        'invoices.price_tolerance_gbp' => 'Or by at most this many pounds on the line. Either test is enough. With both at 0 the price must be exact.',
        'invoices.qty_tolerance_pct' => 'An invoice may bill this percentage more units than were received and not invoiced yet. 0: the units must be exact.',
        'invoices.total_tolerance_per_line' => 'How far, in pounds a line, the lines may be from the total the paper states (rounding). Beyond it the invoice cannot be made final.',
        'invoices.freight_spread' => 'value: in proportion to what each delivered line costs; ml: in proportion to its liquid. Recorded for the stock value.',
        'invoices.duty_spread' => 'ml: in proportion to the liquid of each delivered line; value: to what it costs. Recorded for the stock value.',
        'approvals.invoice_accept_other' => 'On: someone other than the person who made an invoice final accepts its differences. Off by default.',
        // Pack F (0036; docs/decisions.md PF3, PF7, PF10, PF11).
        'alerts.webhook_url' => 'An https address of a chat channel (its incoming address). Every alert is sent there. Empty: nothing is sent there. '
            . 'The screens show only its server; it must be a public server.',
        'alerts.email_to' => 'One e-mail address that gets every alert. Empty: nothing is e-mailed. The warehouse server must be able to send e-mail '
            . '(ask ' . self::ASK . ').',
        'alerts.repeat_minutes' => 'While a problem lasts, the same alert is sent again at most once in this many minutes. A problem that clears and '
            . 'comes back is sent at once.',
        'alerts.heartbeat_late_seconds' => 'Each store that is watching or live reports every minute. No report for this many seconds is an alert.',
        'alerts.outbox_max_depth' => 'More messages than this waiting on a store to reach the warehouse system is an alert.',
        'alerts.outbox_max_age_seconds' => 'A store\'s oldest waiting message older than this many seconds is an alert.',
        'alerts.dead_letters_max' => 'Messages a store gave up sending. More than this many is an alert (0: any is).',
        'alerts.feed_lag_max_seconds' => 'A store this many seconds or more behind the warehouse system\'s stock changes is an alert.',
        'alerts.answer_max_ms' => 'The warehouse system measures how long it takes to answer, on its own server. Above this many milliseconds is an '
            . 'alert. What a store sees at Place order is measured on the store.',
        'alerts.answer_probes' => 'How many times the answer time is measured in one run. The middle value counts.',
        'alerts.invariants_max_age_hours' => 'The nightly safety check: an alert when the last one found a problem, or when none finished for this '
            . 'many hours.',
        'alerts.send_timeout_seconds' => 'How long sending one alert to the web address may take before it counts as failed (it is tried again '
            . 'on the next run).',
        'housekeeping.idempotency_keep_days' => 'Each store call\'s answer is kept this many days, so a call sent again gets the same answer. 30 at '
            . 'the least: a store keeps its messages 14 days.',
        'housekeeping.channel_health_keep_days' => 'The stores\' reports are kept this many days. Each store\'s newest report is always kept.',
        'housekeeping.audit_keep_years' => 'The audit log is kept this many years, 7 at the least. Only a person removes older entries, never the '
            . 'nightly clean-up.',
        'housekeeping.chunk_rows' => 'The nightly clean-up removes old rows this many at a time, so the stores\' calls never wait long for it.',
        'housekeeping.max_seconds' => 'The nightly clean-up stops after this many seconds; the rest goes the next night.',
        'housekeeping.draft_change_keep_days' => 'Each change saved box by box on a draft order (who changed which line, from what to what) is kept this '
            . 'many days after the order is confirmed or cancelled, for its History. The audit log keeps one line per person per hour for ever.',
        'relay.correction_is_for_sale' => 'On: a figure set in ERPNext is what the website may sell, so the units kept for paid orders not sent '
            . 'yet are added to get the shelf figure. Off: the figure is the shelf figure.',
        'relay.mode_review' => 'On: each selling-mode change ERPNext makes waits in Approvals › Mode changes for a person. Off: CW notes it '
            . 'and asks no one (the owner, 4 Nov 2026: while CW only listens, ERPNext owns the selling modes).',
        'relay.mode_in_stock' => 'When ERPNext sets a counted, protected item to In-Stock, accepting the change gives it this stock rule.',
        'relay.mode_from_warehouse' => 'When ERPNext sets a counted, protected item to From-Warehouse, accepting the change gives it this stock rule.',
        'relay.mode_out_of_stock' => 'When ERPNext sets a counted, protected item to Out-Of-Stock, accepting the change gives it this stock rule.',
        'relay.correction_bulk_max_units' => 'A correction that moves an item by more than this waits for a person, at night and when pressed.',
        'relay.nightly_confirm' => 'On: CW confirms the ready ones by itself, the same way as Confirm all ready. The doubtful ones (Needs a look) stay in Approvals for a person.',
        'relay.nightly_confirm_at' => 'UK time. Before the 05:10 morning report, after the shop\'s night jobs.',
        'relay.nightly_confirm_max' => 'If more are ready, the rest wait for the next night or for Confirm all ready.',
        // CW-917 (0060; docs/decisions.md EC2).
        'erp_copy.on' => 'On: every half hour CW reads the purchase invoices submitted in ERPNext and keeps a copy of each under Supplier invoices. '
            . 'A copy never adds stock (the shop booked it already) and never changes the cost. The ones that cannot be copied wait under Supplier '
            . 'invoices › From ERPNext, not in Approvals.',
        'erp_copy.company' => 'Only this ERPNext company\'s purchase invoices are copied. Write it exactly as ERPNext writes it.',
        'erp_copy.from_date' => 'Purchase invoices dated on or after this date in ERPNext are copied. An earlier date copies the older ones on the next run.',
        'erp_copy.create_suppliers' => 'On: a supplier CW does not know is made as a draft with its ERPNext name. Someone completes it before ordering from it. '
            . 'Off: its invoices wait until the supplier is made by hand.',
        'erp_copy.update_prices' => 'On: when the product and the pack size are certain, the copied price becomes the supplier\'s last price of that product. '
            . 'Off: the prices stay on the copies only.',
        'erp_copy.per_run' => 'Each run reads at most this many ERPNext purchase invoices, oldest change first. The next run goes on from where it stopped, '
            . 'so a big back-fill takes several runs.',
        // ---- Pack E
        'reports.low_stock_default' => 'In units. Low stock lists a product when the stores can sell this many or fewer. A product with its own '
            . '"least stock to keep" on its reorder page uses that number instead.',
        'reports.slow_after_days' => 'Slow stock lists a product in stock that has had no sale for this many days.',
        'reports.dead_after_days' => 'Slow stock calls a product dead when it has had no sale for this many days. At least the slow-stock days.',
        'reports.sales_max_days' => 'The most days Sales by store shows at once.',
        'reports.refresh_on' => 'Yes: every 15 minutes the reports read the new stock changes and orders. No: the reports keep the figures of the last run.',
        'reports.refresh_max_rows' => 'The most stock changes one run of the reports reads. A big backlog is read over several runs.',
        'reports.refresh_max_days' => 'The most days of store sales one run of the reports works out. The first run catches up over several runs.',
        // ---- end Pack E
        // ---- Pack I (0039, the ERPNext opening import; docs/decisions.md PI1-PI6) ----
        'erp_opening.warehouses' => 'The opening stock is taken from ERPNext\'s stock report. Only the rows of these ERPNext warehouses are read, '
            . 'one name per line, written as ERPNext writes them. Rows of other warehouses are left out and counted in the summary.',
        'erp_opening.companies' => 'When ERPNext\'s stock report has a company column, only the rows of these companies are read, one name per '
            . 'line. Empty: the company is not checked and the warehouse list alone decides.',
        'erp_opening.blocked_names' => 'A company or warehouse whose name contains one of these words is never read, whatever the two lists above '
            . 'say: another account\'s stock never becomes ours by mistake. Spaces and capitals do not matter. One per line.',
        'erp_opening.below_zero' => 'ERPNext shows some items below zero. "zero": such an item opens at nothing in the warehouse. "carry": the '
            . 'minus is carried into the warehouse as it is, so it is put right by the next delivery or a count. Either way the summary lists them.',
        'erp_opening.placeholder_costs' => 'Costs in ERPNext that only fill the field and are not what the item cost, in pounds, separated by '
            . 'commas. They are never used. An item whose only cost is one of them, or blank, opens without a cost and is listed to be costed.',
        'erp_opening.listing_store' => 'ERPNext items carry the variant number of one store. An ERPNext item becomes a warehouse item through '
            . 'that store\'s match. Items matched in the warehouse to an ERPNext item directly do not need it.',
        'erp_opening.cw_warehouse' => 'The warehouse the opening stock from ERPNext is put in, by its short code.',
        'erp_opening.require_pending_sales' => 'Website sales reach ERPNext through a queue, so some are not in ERPNext yet. On: the opening stock '
            . 'is only put in together with the list of those sales, which are taken off; an empty list says there are none. Off: it is put in '
            . 'without, and the summary says that correction is still to do.',
        // ---- end of pack I ----
        // Pack H (0038; docs/decisions.md PH6-PH17).
        'handovers.pdf_needs_confirmed_company' => 'On: the invoice PDF of a hand-over is not printed until a reviewer has confirmed the company details printed on it. '
            . 'Off: it prints, with "do not send" on it, as a purchase order does.',
        'handovers.invoice_terms' => 'The words printed under every hand-over invoice, such as payment terms. Empty: nothing is printed. The system '
            . 'never writes legal words by itself: ask your accountant what an invoice must say.',
        'handovers.price_fallback' => 'A new line gets the price the customer paid last. When there is none: "none" leaves it empty for the person to '
            . 'type; "cost" fills in the last supplier price, else the average cost so far.',
        'handovers.allow_overpayment' => 'Off: a payment received that is more than the customer owes is refused, so a zero too many is caught. On: it is '
            . 'recorded and the customer has a credit.',
        'handovers.price_import_max_rows' => 'The most rows one file of old trade-invoice prices may have (1 to 100,000).',
        'duty.register_lines' => '"stamp": the duty register lists the delivery lines that needed the duty stamp check. "all": every delivery line.',
        'duty.unstamped_warehouses' => 'The warehouses that hold unstamped stock, by their codes, separated by commas. The duty register shows what they '
            . 'hold. Empty: none.',
        'duty.unstamped_zero_from' => 'From this day the duty register shows an alarm while those warehouses hold anything. Holding unstamped vaping '
            . 'liquid is an offence from 1 Apr 2027.',
        'duty.page_rows' => 'How many lines of the duty register one page shows.',
        'duty.export_max_rows' => 'The most lines one download of the duty register holds (100 to 100,000), newest first.',
    ];

    /** Staff and access (/ui/people, /ui/people/{id}; plan §6.35, 6.36). */
    public const STAFF = [
        'add' => 'To add a staff member, use "Add a staff member" below. You then show them a QR code to scan with the code app on their phone.',
        'look_only' => 'You can look; only an Admin or a People manager changes things.',
        'download' => 'Download as a spreadsheet (CSV, opens in Excel)',
        'name' => 'Name',
        'email' => 'E-mail',
        'jobs' => 'Jobs',
        'can_sign_in' => 'Can sign in',
        'last_signed_in' => 'Last signed in',
        'added_on' => 'Added on',
        'yes' => 'Yes',
        'no' => 'No',
        'never' => 'never',
        'you' => '(you)',
        'reviewers_one' => 'Only 1 person can approve work (Reviewer). You need at least %s, so approvals do not stop when someone is on holiday.',
        'reviewers_none' => 'Nobody can approve work (Reviewer). You need at least %s, so approvals do not stop when someone is on holiday.',
        'reviewers_admin' => 'A Reviewer who also has Admin cannot approve.',
        'no_admin' => 'Nobody is Admin or People manager, so nobody can change staff access here. Ask the developer to make someone People manager.',
        // PM5: someone must always be able to manage people.
        'last_manager' => 'Nobody else can add people or change their jobs. Nothing was changed. First give someone else the People manager job.',
        'test_account' => '%s is a test account and it can still sign in. Switch it off: open it and press "Stop this person signing in". '
            . 'A test account could be used to give a second OK to your own work.',
        'clash' => '%s has Admin, so these jobs do nothing: %s. Open their page, untick Admin and save.',
        'off_note' => '"(off)" after a job means Admin switches it off for that person.',
        'clash_person' => 'These jobs do not fit together: while Admin is ticked, %s do nothing. Untick Admin, then save. Their other jobs then work again.',
        'yours' => 'This is you. Nobody can change their own access. Ask another Admin or People manager (if there is none: ask the developer).',
        'auditor' => 'You can look but not change anything here (only an Admin or a People manager can).',
        'code' => 'code: %s',
        'rule' => 'Admin can only go with %s, so an Admin never also approves work. A People manager also gives access, and can go with any job '
            . 'but Admin, including Reviewer. A change works the next time the person opens a page. Every change is kept in the history below.',
        'save' => 'Save the jobs',
        'account' => 'Signing in',
        'stop' => 'Stop this person signing in',
        'stop_note' => 'They are signed out everywhere straight away. You can let them sign in again later.',
        // Behaviour item 4 (F441): a tick first, so one tap on a phone cannot sign a working person out.
        'stop_confirm' => 'Yes, sign them out now',
        'stop_unconfirmed' => 'Tick "Yes, sign them out now" first. Nothing was changed: the person can still sign in.',
        'allow' => 'Let this person sign in again',
        'allow_note' => 'They sign in again as usual, with their own password.', // no promise of the code: it may be switched off (TF15)
        'test_off' => 'This is a test account. It stays switched off for safety. For a real person, ask the developer to create a proper account.',
        'history' => 'History of their jobs',
        'no_history' => 'This person was never given a job.',
        'job' => 'Job',
        'given' => 'Given on',
        'given_by' => 'Given by',
        'taken' => 'Taken away on',
        'taken_by' => 'Taken away by',
        'held_now' => 'still has it',
        'server' => 'set up on the server',
        'server_taken' => 'on the server',
        // Refusals, translated by code (the service messages stay the API's)
        'role_conflict' => 'Admin cannot go with %s. Nothing was saved. Untick Admin or %s, then save. (The person who gives access must not also do the work.)',
        // CW-1198 (0088, OV3, OV5, OV8): the business owner's job, and the shop a person's Profit pages open on
        'owner_conflict' => 'Business owner (view only) goes alone: it cannot go with any other job. Nothing was saved. Tick it alone, or untick it.',
        'owner_view_off' => 'Business owner (view only) is switched off on the Settings page (Staff). Nothing was saved.',
        'owner_mixed' => 'This person holds Business owner (view only) together with another job: none of their jobs opens anything until the set is put right. Tick Business owner (view only) alone, or untick it.',
        'bad_shop' => 'Choose one of the shops, or none. Nothing was saved.',
        'shop_changed' => 'Someone else changed the shop shown first since this page was shown. Nothing was saved: look at it again and save once more.',
        'default_shop' => 'Shop shown first on the Profit pages',
        'default_shop_none' => 'None (all shops)',
        'default_shop_help' => 'The Dashboard and the Profit pages open on this shop. The person can still pick another shop each time.',
        'default_shop_save' => 'Save the shop',
        'no_roles' => 'Tick at least one job. Nothing was saved. To stop someone using the system, use "Stop this person signing in" below.',
        'roles_changed' => 'Someone else changed this person\'s jobs while you had the page open. Nothing was saved. Their jobs now: %s. '
            . 'Your ticks are kept below. Check them and press Save again.',
        'own_account' => 'Nobody can change their own access. Nothing was changed. Ask another Admin or People manager.',
        'placeholder' => 'A test account is never switched on or given a job here: it could be used to give a second OK to your own work. '
            . 'Nothing was changed. For a real person, ask the developer to create a proper account.',
        'not_admin' => 'Only an Admin or a People manager changes staff access. Nothing was changed.',
        // The set-it-yourself pack (G06): adding people, their sign-in, their devices, requests for Admin or Reviewer
        'add_title' => 'Add a staff member',
        'add_text' => 'Fill in their name, e-mail and jobs. The next page shows their sign-up sheet once: a QR code and a set-up code. They use it once, '
            . 'then their own page gives them a code nobody else sees, and they choose their own password. No password is shown to you.',
        'add_name' => 'Their name',
        'add_email' => 'Their e-mail address',
        'add_jobs' => 'Their jobs',
        'add_button' => 'Add them and show their sign-up sheet',
        'devices' => 'Signed in now',
        'devices_text' => 'Each line is a phone or computer where someone is signed in.',
        'devices_none' => 'Nobody is signed in right now.',
        'person_devices_none' => 'This person is not signed in anywhere right now.',
        'device_person' => 'Person',
        'device_since' => 'Signed in',
        'device_seen' => 'Last active',
        'device_from' => 'From address',
        'sign_out_device' => 'Sign out this device',
        'sign_out_all' => 'Sign them out everywhere',
        'sign_out_all_note' => 'They can sign in again straight away, as usual.', // no promise of the code (TF15)
        'setup_open' => 'Waiting to set up their sign-in until %s.',
        'setup_over' => 'Their time to set up the sign-in ran out on %s. Make a new sign-up sheet for them.',
        'new_code' => 'Make a new sign-in code',
        'new_code_text' => 'For a lost or new phone. Their old code stops at once and they are signed out everywhere. '
            . 'You then show them a new QR code. It works only together with their own password, once: then their own page gives them a code nobody else sees.',
        'new_code_confirm' => 'Yes, their old code stops now',
        'new_password' => 'Let them choose a new password',
        'new_password_text' => 'For a forgotten password. Their old password stops at once and they are signed out everywhere. '
            . 'You then show them a set-up code. On the "Set up my sign-in" page they use it with the code app on their own phone, and choose a new password.',
        'new_password_confirm' => 'Yes, their old password stops now',
        'reset_unconfirmed' => 'Tick the box first. Nothing was changed.',
        'request_waiting' => 'Waiting for a reviewer\'s OK: their jobs become %s. Asked by %s on %s.',
        'request_withdraw' => 'Withdraw this request',
        'requests_open' => 'Changes of staff access waiting for a reviewer\'s OK: %s.',
        'requests_link' => 'See them',
        'request_open' => 'A request about this person already waits for a reviewer. Nothing was saved. Withdraw it first.',
        'bad_name' => 'Type their name (2 to 128 characters). Nothing was saved.',
        'bad_email' => 'Type a real e-mail address. Nothing was saved.',
        'staff_exists' => 'Someone with this e-mail address is already set up. Nothing was saved. Open them in the list below.',
        'bad_session' => 'That device is not signed in any more. Nothing was changed.',
        // Who holds which sign-in factor (review finding B1, Y40-Y44): the person page's sign-in part.
        'set_up' => 'Set up their sign-in',
        'set_up_at' => '%s, from address %s',
        'set_up_not_yet' => 'not yet',
        'set_up_server' => 'on the server',
        'setup_not_done' => 'They have not set up their sign-in. Make a new sign-up sheet for them.',
        'setup_pending' => 'They are setting up their sign-in right now (a new code waits on their own page).',
        'setup_closed' => 'Their set-up closed on %s after too many wrong tries. If they did not make the tries, tell the owner. Make them a new sheet.',
        'password_open' => 'They can choose a new password with their set-up code until %s.',
        'code_waiting' => 'A new sign-in code waits: they sign in with it and their own password.',
        'new_sheet' => 'Make a new sign-up sheet',
        'new_sheet_text' => 'For someone who has not finished setting up: the sheet was lost, or their time ran out. The old sheet stops working.',
        'new_sheet_confirm' => 'Yes, the old sheet stops now',
        'code_blocked' => 'Not now: they can choose a new password with a set-up code until %s. You never hold both a set-up code and a sign-in code of anybody.',
        'password_blocked' => 'Not now: a new sign-in code waits for them. They sign in with it and their own password first.',
        'both_lost' => 'Lost both the phone and the password? That is done on the server: ask ' . self::ASK . '.',
        'reset_waiting' => 'Waiting for a reviewer\'s OK: %s. Asked by %s on %s.',
        'reset_ok' => 'A reviewer said OK to %s (%s, %s). Make it now: the OK works once.',
        // Refusals of the resets, by code (PeopleController::plain).
        'not_set_up' => 'They have not finished setting up yet. Nothing was changed. Make a new sign-up sheet instead.',
        'already_set_up' => 'They have set up their sign-in already. Nothing was changed. Make a new sign-in code, or let them choose a new password.',
        'code_refused_open' => 'Not done: they can still choose a new password with a set-up code. Nothing was changed. A new sign-in code waits until that time is over.',
        'code_reset_open' => 'Not done: a new sign-in code waits for them. Nothing was changed. They sign in with it and their own password first.',
        // The board of users (design v4): one group of people who can sign in, one of people switched off
        'board' => 'Staff accounts',
        'group_active' => 'Can sign in',
        'group_off' => 'Switched off',
        // The board's toolbar (wave w13, docs/decisions.md W13.16).
        'search' => 'Find a name or e-mail',
        'show' => 'Show',
        'show_all' => 'Everyone',
        'clear' => 'Clear the search',
        'none_filtered' => 'Nobody fits the search.',
        'none_filtered_text' => 'Clear the search to see every user.',
        'figures' => 'This user in figures',
        'count_one' => '1 user',
        'count_many' => '%s users',
        'add_row' => '+ New user',
    ];

    /** Notices after a click on a staff member's page (PeopleController::NOTICES). */
    public const STAFF_NOTICE = [
        'roles_saved' => 'Saved. The change works the next time the person opens or refreshes a page.',
        'shop_saved' => 'Saved: the Profit pages of this person open on this shop from their next page.', // CW-1198 (OV8)
        'shop_unchanged' => 'Nothing changed: this was already the shop shown first.',
        'roles_unchanged' => 'Nothing changed: the person already had exactly these jobs.',
        'deactivated' => 'Done: this person can no longer sign in. They were signed out everywhere.',
        'activated' => 'Done: this person can sign in again.',
        'requested' => 'Saved as a request: Admin, Reviewer and People manager need a reviewer\'s OK first. Nothing changes until a reviewer says OK.',
        'password_reset' => 'Done: their old password no longer works and they were signed out everywhere. Give them the set-up code: they choose a new password on the "Set up my sign-in" page.',
        'signed_out' => 'Done: they were signed out of that device.',
        'signed_out_all' => 'Done: they were signed out everywhere.',
        'not_signed_in' => 'Nothing changed: they were not signed in there any more.',
        'request_withdrawn' => 'Done: the request was withdrawn. Their jobs did not change.',
        'request_approved' => 'Done: you said OK. Their jobs changed.',
        'request_rejected' => 'Done: you said Not OK. Their jobs did not change.',
        'request_stale' => 'Nothing changed: their jobs had changed since the request was made, so the request was withdrawn.',
        'sheet_shown' => 'This form was sent already: its sheet was shown once and is not shown again. If it was lost, make a new one.',
        'reset_requested' => 'Saved as a request: a reviewer must say OK first. Nothing changed yet. Once they say OK, come back here and make it.',
        'reset_approved' => 'Done: you said OK. An Admin or People manager can now make the reset, once.',
        'reset_rejected' => 'Done: you said Not OK. Their sign-in was not reset.',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Matching pages (plan §6.9-6.12, 6.14-6.18): the lists, one website product, the second OK, the spot check, possible
    // duplicates, Find a product and the product page's matching and stock parts. Service messages are never edited: these
    // pages translate DecisionService's refusals by error code (MATCH_ERROR, DUP_ERROR).

    /** The identity fields of a product (DecisionService::CARD_FIELDS, Compare::LABELS). */
    public const FIELD = [
        'name' => 'Name',
        'brand' => 'Brand',
        'strength_mg' => 'Strength (mg)',
        'nic_type' => 'Nicotine type',
        'line' => 'Range',
        'form' => 'Kind of product',
        'flavour' => 'Flavour',
        'volume_ml' => 'Size (ml)',
        'puffs' => 'Puffs',
        'pack_units' => 'Pack size',
        'barcodes' => 'Barcodes',
    ];

    /** The kind of product (Matching\Form::ALL and the veto classes), as the matching reads it from a name. */
    public const FORM_VALUE = [
        'disposable' => 'Disposable',
        'prefilled_pod' => 'Prefilled pods',
        'pod_kit' => 'Pod kit',
        'refill_pod_cartridge' => 'Refill pods or cartridges',
        'e_liquid' => 'E-liquid',
        'nic_salt' => 'Nic salt e-liquid',
        'shortfill' => 'Shortfill',
        'nic_shot' => 'Nic shot',
        'coil' => 'Coil',
        'tank' => 'Tank',
        'kit' => 'Kit',
        'battery' => 'Battery',
        'accessory' => 'Accessory',
        'other' => 'Other',
        'pod_refill' => 'Refill pods',
        'device' => 'Device',
        'liquid' => 'E-liquid',
        'unknown' => 'not stated',
        'prefilled' => 'prefilled',
        'refillable' => 'refillable',
    ];

    /** The nicotine type (Matching\Normalizer). */
    public const NIC_TYPE = [
        'salt' => 'Nic salt',
        'nic_salt' => 'Nic salt',
        'freebase' => 'Freebase',
        'zero' => 'No nicotine',
        'shortfill' => 'Shortfill (no nicotine)',
        'nic_shot' => 'Nic shot',
    ];

    /** A field the AI compared (match_proposal evidence `fields_not_agree`), as a word in a sentence. */
    public const AI_FIELD = [
        'brand' => 'brand',
        'brand_line' => 'brand and range',
        'line' => 'range',
        'strength' => 'strength',
        'nic_type' => 'nicotine type',
        'flavour' => 'flavour',
        'form' => 'kind of product',
        'volume' => 'size (ml)',
        'pack' => 'pack size',
        'puffs' => 'number of puffs',
        'colour' => 'colour',
        'resistance' => 'coil (ohm)',
        'ohm' => 'coil (ohm)',
        'line_number' => 'model number',
        'model' => 'model number',
    ];

    /** How the AI's view of one field reads ("Watch out: the brand is written differently"). %s is AI_FIELD. */
    public const AI_FIELD_STATE = [
        'conflict' => 'the %s does not match',
        'alike' => 'the %s is written differently',
        'unknown' => 'the %s is not stated on both',
        'differs' => 'the %s does not match',
        'missing' => 'the %s is not stated on both',
        'none' => 'the %s needs a look',
    ];

    /** An action as something done ("matched by Aisha"), for histories (DecisionService::ACTIONS). */
    public const ACTION_DONE = [
        'link' => 'matched',
        'unlink' => 'match undone',
        'new_item' => 'created and matched',
        'ignore' => 'marked as ignored',
        'reject' => 'marked as the wrong product',
        'suggest' => 'suggested',
        'merge_skus' => 'joined from a duplicate',
        'split' => 'join undone',
        'unignore' => 'taken off the ignored list',
        'send_back' => 'sent back for matching',
        'landing' => 'marked as a landing page',
        'not_landing' => 'put back as a real product',
        'seed' => 'made from this website product',
    ];

    /** How a stock change came about (stock_ledger.movement_type). */
    public const MOVEMENT = [
        'reserve' => 'Reserved in a checkout',
        'release' => 'Reservation freed',
        'expire' => 'Reservation ran out',
        'commit' => 'Order paid',
        'commit_release' => 'Order paid (reservation freed)',
        'adopt' => 'Product linked later: the order now uses warehouse stock',
        'uncancel' => 'Order brought back',
        'cancel' => 'Order cancelled',
        'ship' => 'Sent to the customer',
        'unship' => 'Sending undone',
        'return' => 'Customer return',
        'goods_in' => 'Goods in',
        'supplier_return' => 'Return to a supplier',
        'erp_sale' => 'Sale booked in ERPNext',
        'adjustment' => 'Stock correction',
        'count' => 'Shelf count',
        'write_off' => 'Write-off',
        'transfer_out' => 'Moved to another warehouse',
        'transfer_in' => 'Moved from another warehouse',
        'trade_sale' => 'Trade sale',
        'trade_buyback' => 'Taken back from a shop', // CW-1259 (PH24): a take-back's stock coming in
        'stock_out' => 'Stock out',
        'opening' => 'Opening stock',
        'merge_in' => 'Joined from a duplicate',
        'merge_out' => 'Moved to the product it was joined into',
        'split_in' => 'Join undone: came back',
        'split_out' => 'Join undone: moved back',
        // pack J (PJ1): a supplier invoice's units on their way, and the receipt that takes them in.
        'incoming' => 'On its way (supplier invoice final)',
        'arrive' => 'Arrived (received against its invoice)',
    ];

    /** Pack RB (docs/decisions.md RB2-RB4): why a stock change is not carried into the rollback file (RollbackExport::REASONS). */
    public const ROLLBACK_REASON = [
        'from_website' => 'Booked by a website: its own sales, cancels and returns reach ERPNext from the website',
        'in_erpnext' => 'Came from ERPNext: ERPNext has it already',
        'opening' => 'Opening stock, taken from ERPNext',
        'cw_join' => 'A join of duplicate items in CW: ERPNext keeps both items, so both are in the list to set by hand',
        'other_warehouse' => 'A warehouse ERPNext\'s stock does not stand for',
        'unknown_type' => 'A kind of stock change this file does not know: book it in ERPNext by hand',
        'before_erp_correction' => 'Booked before ERPNext set this item to a number: ERPNext\'s figure took it in then',
        'count_before_cut' => 'A website dispatch a count before the cut-off took in: the item is in the list to set by hand',
        'netted_out' => 'Undone in the same document: it adds up to nothing',
        'no_erp_item' => 'No ERPNext item: make it in ERPNext (or link it in CW) and book it by hand',
        'ambiguous_erp_item' => 'More than one ERPNext item could be meant: book it by hand',
        'fractional_qty' => 'Not a whole number of ERPNext items: book it by hand',
        'unsafe_text' => 'The ERPNext item code starts like a spreadsheet formula: book it by hand',
    ];

    /** Pack RB (docs/decisions.md RB24): why an item is in to_set_by_hand.csv (ERPNext's figure of it cannot be made level by entries). */
    public const ROLLBACK_SET = [
        'cw_join' => 'Joined with a duplicate in CW: ERPNext keeps both items; set them so that together they hold CW\'s figures',
        'erp_correction_not_taken' => 'ERPNext set it to a number CW did not take: set it to CW\'s figure',
        'count_before_cut' => 'A count before the cut-off took in website events ERPNext has: set it to CW\'s figure',
    ];

    /** How a warehouse product was made (sku.origin). */
    public const ORIGIN = [
        'vpg_mint' => 'Made from a Vape and Go product',
        'new_item' => 'Made from a website product ("create a new product")',
        'manual' => 'Made by hand',
    ];

    /** The lists of website products to match (/ui/review?queue=…, plan §6.15). */
    public const QUEUE = [
        'lists' => 'Lists',
        'renamed_note' => 'The two websites use different names for the same range (Electrofag "Crystal Pro Max" = Vape and Go "Hayati Pro Max"). '
            . 'Open each one and press "Use this product" on the matching flavour, or create a new product, or ignore it.',
        'lead_only' => 'Only a matching lead can decide these. You can look.',
        'website' => 'Website',
        'any_website' => 'All websites',
        'found_by' => 'Found by',
        'any' => 'Any',
        'min' => 'Sold in the last 30 days, at least',
        'text' => 'Name, brand, barcode or option number',
        'show' => 'Show',
        'total_one' => '1 to decide, best sellers first.',
        'total_many' => '%s to decide, best sellers first.',
        // The progress line of a match-strength list and of a variant's page opened from one (docs/decisions.md SX6): the list's
        // own count in this store, and the person's own answers since midnight (UK time), on every list.
        'left_none' => 'Nothing left on this list.',
        'left_one' => '1 left on this list.',
        'left_many' => '%s left on this list.',
        'today_none' => 'You have answered none today.',
        'today_one' => 'You answered 1 today.',
        'today_many' => 'You answered %s today.',
        // The board (design v4)
        'board' => 'Matches to review',
        'board_note' => 'Grouped by how sure the match is · best sellers first',
        'strength' => 'Suggested matches by how sure: press one to open its list.',
        'in_all' => '%s in all · %s shown',
        'product' => 'Website product',
        'sold_365' => 'Sold (1 year)',
        'sold_30' => 'Sold (30 days)',
        'suggested' => 'Suggested product',
        'ai' => 'AI says',
        'watch' => 'Watch out',
        'open' => 'Open',
        'look' => 'Look',
        'new_product' => 'Create a new product',
        'none' => 'None',
        'option' => 'option %s',
        'sure' => '%s (%s%% sure)',
        'same_barcode' => 'Same barcode',
        'empty_filter' => 'No website product matches your filters.',
        'empty_filter_text' => 'Others may be waiting in this list.',
        'clear' => 'Clear filters',
        'empty' => 'This list is empty.',
        'empty_text' => 'Every website product in it has an answer.',
        'next_list' => 'Next: %s (%s)',
        'all_done' => 'Nothing is left to match in any list.',
        'previous' => 'Previous',
        'next' => 'Next',
        'page' => 'Page %s of %s',
        // The notice above a list whose page holds rows with no tick box (docs/decisions.md U141): "47 on this page are held back and 3
        // are in a spot check: they are decided one at a time and have no tick box. Show only the ones a bulk action can take (863)"
        'no_box_held_one' => '1 on this page is held back',
        'no_box_held_many' => '%s on this page are held back',
        'no_box_spot_one' => '1 on this page is in a spot check',
        'no_box_spot_many' => '%s on this page are in a spot check',
        'no_box_and_spot_one' => '1 is in a spot check',
        'no_box_and_spot_many' => '%s are in a spot check',
        // (U144) the rows found by the check on arrival that are decided one at a time: first in the sentence, or after another kind
        'no_box_arrival_one' => '1 on this page was found by the check on arrival',
        'no_box_arrival_many' => '%s on this page were found by the check on arrival',
        'no_box_and_arrival_one' => '1 was found by the check on arrival',
        'no_box_and_arrival_many' => '%s were found by the check on arrival',
        'no_box_both' => '%s and %s',
        'no_box_three' => '%s, %s and %s',
        'no_box_one' => '%s: it is decided on its own and has no tick box.',
        'no_box_many' => '%s: they are decided one at a time and have no tick box.',
        'show_ready' => 'Show only the ones a bulk action can take (%s)',
        'none_ready' => 'Nothing in this list is ready for a bulk action.',
    ];

    /**
     * What a match-strength list shows (Queries::SHOWS; docs/decisions.md U140, U144): the "Show" filter, each with how many it holds.
     * "Ready for a bulk action" is every row that is neither held back, nor in a spot check, nor one of the check on arrival's that
     * are decided one at a time ("Found on arrival").
     */
    public const QUEUE_SHOW = [
        'all' => 'All',
        'ready' => 'Ready for a bulk action',
        'held' => 'Held back',
        'spot' => 'In a spot check',
        'arrival' => 'Found on arrival',
    ];

    /**
     * A row no bulk action takes (CW\Mapping\OneAtATime; docs/decisions.md M63, U139), under its name on the lists whose rows are
     * variants (To review, Store products, New variants): what it is, and what to do. Held back: when and by whom it was set aside
     * (%s the day, %s the name), and that its own page says why and is where it is decided. The hold's note itself is NOT printed
     * here: the stored notes are long technical rule texts (a build decision of 12 Oct 2026, not yet put to the owner); the row's own page shows it in
     * full (LISTING `held`). A match of a spot check: the spot check's name. Found by the check on arrival (M64, U144): that no AI
     * has looked at it, and what to do. The same words on the three screens, so they name neither "product" nor "variant".
     */
    public const ONE_AT_A_TIME = [
        'held' => 'Held back on %s (set aside by %s). Open it to see why and to decide it.',
        'in_spot_check' => 'In spot check %s: it is answered in the spot check.',
        'on_arrival' => 'Found by the check on arrival: no AI has looked at it. Open it to check and decide.',
        'open_spot' => 'Open the spot check',
    ];

    /** One website product (/ui/review/listing/{id}, plan §6.16). */
    public const LISTING = [
        'back' => 'Back',
        'skip' => 'Skip to the next one',
        'no_title' => '(no name)',
        'on_website' => 'On the website',
        'website' => 'Website',
        'option' => 'Option no.',
        'brand' => 'Brand',
        'price' => 'Price',
        'sold' => 'Sold',
        'sold_line' => '%s in 30 days, %s in a year',
        'page' => 'Page',
        'open_page' => 'Open it on the website',
        'barcodes' => 'Barcodes',
        'none' => 'none',
        'matched_to' => 'Matched to',
        // The product on the right
        'suggested' => 'Suggested CW item',
        'picked' => 'CW item you picked',
        'pending_target' => 'CW item this decision matches',
        'new_by_decision' => 'New product this decision creates',
        'new_by_decision_text' => 'Approving creates this new product and matches the website product to it (%s).',
        'decision_does' => 'What this decision does',
        'stock_rule' => 'Stock rule',
        'protected' => 'a second OK is needed to match it',
        'pick_missing' => 'That warehouse product does not exist. The suggested one is shown again.',
        'pick_merged' => 'That warehouse product was joined into another one. Search for the one it was joined into.',
        'previously_rejected' => 'Someone said before that this website product is not this warehouse product (or one joined into it), so matching it needs a second OK.',
        'suggest_new' => 'Suggested: create a new product.',
        'suggest_new_text' => 'Its details come from the store product: check them under More, New item.',
        'no_suggestion' => 'No item suggested. Find it below, or make a new one under More, New item.',
        'pick_other' => 'Pick a different product',
        'elsewhere' => 'This website product\'s barcode is also on',
        'elsewhere_item' => 'Warehouse product',
        'elsewhere_listing' => '%s website product',
        'elsewhere_matched' => 'matched to %s',
        'elsewhere_site' => 'on the website: %s',
        'elsewhere_note' => 'A new product for this one may be a duplicate of one of these: check them before you create it.',
        'dup_link' => 'Possible duplicate: see',
        'group' => 'group %s',
        // Why the computer suggests this
        'why' => 'Why the computer suggests this',
        'how_sure' => 'How sure',
        'barcode' => 'Barcode',
        'barcode_same' => 'the same on both',
        'barcode_differs' => 'different on the two',
        'barcode_unknown' => 'not on both, so it cannot help',
        'ai' => 'AI',
        'ai_sure' => '%s, %s%% sure',
        'here' => 'Why it is here',
        'watch' => 'Watch out',
        'cannot' => 'Cannot be matched to %s: %s',
        'cannot_ai' => 'Cannot be the AI\'s pick: %s',
        'renamed' => 'Renamed range',
        'renamed_text' => 'Pick the product with the same flavour below.',
        'partners' => 'Possible matches',
        'ai_pick' => 'AI picked',
        'ai_pick_same' => '(the product shown above)',
        'closest' => 'Closest product',
        'use' => 'Use this product',
        'ai_reason' => 'What the AI says',
        'ai_refs' => 'C1, C2 … are the rows of "Other products the AI looked at" below.',
        'not_in_cw' => 'not in the warehouse list',
        // The answers
        'question' => 'Is this the same product?',
        'instead' => 'What is it instead?',
        'yes' => 'Yes, same product: match to %s',
        'yes_none' => 'Yes, same product (pick a product first)',
        'new_item' => 'Not in the warehouse list: create a new product',
        'ignore' => 'Ignore: not a real product (gift card, bundle, placeholder). Say why below.',
        'reject' => 'No, wrong product (it stays in the list for another choice)',
        'reject_none' => 'No, wrong product (nothing is suggested)',
        'units' => 'How many does 1 sale of this website product use?',
        'units_hint' => '1 for a single, 10 for a 10-pack. If it is not 1, a matching lead must also give a second OK.',
        'protected_note' => 'The website already sells warehouse stock for this product, so a matching lead must give a second OK to match it.',
        'note' => 'Note',
        'note_hint' => '(needed for Ignore)',
        'new_details' => 'Details of the new product',
        'new_details_hint' => 'Only used when you create a new product. Filled in from the website product: correct what is wrong.',
        'not_stated' => 'not stated',
        'save_next' => 'Save and open the next one',
        'save' => 'Save',
        'quick' => 'Yes, same product: match and open next',
        'quick_last' => 'Yes, same product: match it',
        'quick_note' => 'Not sure? Check the details below.',
        'skip_answer' => 'Not sure: skip it',
        'skip_back' => 'Leave it and go back to %s',
        'does_yes' => 'It is matched to %s, and its sales are added to that warehouse product.',
        'does_yes_none' => 'Pick a warehouse product first: search for it, or use one the AI looked at.',
        'does_new' => 'A new warehouse product is made from "Details of the new product", and the website product is matched to it.',
        'does_ignore' => 'It is marked as not a real product and leaves the lists. Nothing is matched.',
        'does_reject' => 'Nothing is matched. The suggestion is marked wrong, and the website product stays in the list for another choice.',
        'does_skip' => 'Nothing is saved. It stays in the list, and you can come back to it.',
        'does_second' => 'If an answer needs a second OK (1 sale is not 1 product, the website already sells warehouse stock, or it was marked wrong before), it waits until a matching lead says yes.',
        'go_to_field' => 'Go to it',
        // Who cannot decide here, and why
        'look_only' => 'You can look but not decide. Matchers and Matching leads decide.',
        'lead_only' => 'Only a matching lead can decide this one (the clues disagree).',
        'wait_own' => 'You saved this. It waits for a matching lead\'s second OK. You can cancel it.',
        'wait_lead' => 'Check the details above, then approve it (it goes live) or cancel it (take it back).',
        'wait_other' => 'It waits for a matching lead\'s second OK.',
        // Behaviour item 13 (F184): an already matched website product has nothing to decide.
        'matched_nothing' => 'Matched to %s (%s). Nothing to decide here.',
        'matched_ask' => 'Wrong match? Ask a matching lead to change it.',
        'matched_lead' => 'Wrong match? You are a matching lead: "Change this match" is under More.',
        'matched_heading' => 'CW item it is matched to',
        'change_match' => 'Change this match',
        'unlink' => 'Undo the match: it goes back to its list (stock stops following this match). Say why below.',
        'change_match_text' => 'Only if the match is wrong. Pick the right product above ("Pick a different product"), create a new product, or ignore it. '
            . 'Changing a match that already sells warehouse stock, or where 1 sale is not 1 product, needs a second OK.',
        // Held back (set aside) from the bulk step
        'held' => 'Check this one by hand: "%s" (set aside by %s on %s). It will not be confirmed together with the rest.',
        'held_decided' => 'It was decided since; the note stays on record.',
        'held_newer' => 'The note is on this website product, so it covers its newer suggestion too.',
        // The comparison
        'compare' => 'What is the same and what differs',
        'compare_what' => 'What',
        'compare_website' => 'Website product',
        'compare_result' => 'Result',
        'new_compare' => 'What the website product says',
        // Other products the AI looked at
        'candidates' => 'Other products the AI looked at',
        'no' => 'No.',
        'product' => 'Product',
        'score' => 'Score',
        'problems' => 'Problems',
        'tag_ai' => 'AI picked',
        'tag_suggested' => 'Suggested',
        'cannot_be' => 'Cannot be this: %s',
        // Technical details (codes kept for the team)
        'tech' => 'Technical details',
        'tech_band' => 'List',
        'tech_run_band' => 'The computer check said',
        'tech_lane' => 'Found by',
        'tech_reasons' => 'Why it is here',
        'tech_flags' => 'Flags',
        'tech_warnings' => 'AI warnings',
        'tech_fields' => 'Fields the AI compared',
        'tech_run' => 'Computer check',
        'tech_cwp' => 'Number in the matching files',
        'tech_ids' => 'Record numbers',
        'tech_ids_text' => 'website product %s, suggestion %s',
        'tech_role' => 'Found as',
        // History
        'history' => 'History',
        'h_computer' => 'Computer',
        'h_suggest' => 'The computer suggested %s.',
        'h_suggest_none' => 'The computer made a suggestion.',
        'h_note' => 'Note: %s',
        // The waiting box
        'waiting' => 'Waiting for a second OK',
        'decided_by' => 'Decided by %s on %s.',
        'why_second' => 'Why a second OK',
        'stale_version' => 'This website product changed since this was decided (it was matched again, or the website changed its name, brand or barcodes).',
        'stale_proposal' => 'This website product has a newer suggestion since this was decided.',
        'stale_fix' => 'Cancel it and decide again.',
        // ---- HU5 (hide-unsold, 26 Oct 2026): "Pick a different product" does not offer a warehouse product not sold any more or joined.
        'found_stopped' => 'Not sold any more (product card)',
        'found_joined' => 'Joined into %s',
        'pick_stopped' => 'That warehouse product is not sold any more (product card), so it is not offered for a match. The suggested one is shown again.',
        // ---- end of HU5
    ];

    /**
     * A store product's decision page on the approved design (TP_Match of 29 Oct 2026; docs/decisions.md W12.1-W12.4): the question, the
     * two cards (the store product, the item), the units and the note, the bar at the bottom (Skip, More, Not the same, Same item) and what
     * its More holds.
     */
    public const MATCH = [
        'question' => 'Is this the same item?',
        'to_match' => '%s left to check',
        'bar' => 'Answered today against what is left on this list',
        'on_store' => 'On the store',
        'variant' => 'Variant %s',
        'no_photo' => 'No photo',
        'others_one' => '1 other suggestion',
        'others_many' => '%s other suggestions',
        'in_stock' => '%s in stock',
        'agrees' => 'agrees',
        'differs' => 'differs',
        'protected' => 'Second OK needed',
        'refused_before' => 'Said not the same before',
        'find' => 'Not this one? Find another item',
        'find_hint' => 'Type a name, CW code or barcode',
        'units' => '1 sale on the store is',
        'units_of' => 'of our item',
        'note' => 'Note (when the line or pack differs)',
        'note_hint' => 'Why it is the same',
        'skip' => 'Skip',
        'more' => 'More',
        'more_label' => 'More answers',
        'not_same' => 'Not the same',
        'same' => 'Same item',
        'pick_first' => 'Find the item first',
        'new_item' => 'New item',
        'new_item_button' => 'Create the new item',
        'store_more' => 'More about the store product',
        'spot' => 'The spot check',
        // The approved Listings artboard of 30 Oct 2026 (docs/decisions.md RD-C1): the one comparison card, our item's column, the marks' words.
        'compare' => 'Compare',
        'our_item' => 'Our item',
        'mark_same' => 'Same',
        'mark_differs' => 'Differs',
    ];

    /** Waiting for a second OK (/ui/review?queue=pending, plan §6.14) and the waiting box of a website product. */
    public const PENDING = [
        'none' => 'Nothing needs a second OK right now.',
        'none_text' => 'When a match needs a second matching lead, it shows here.',
        'product' => 'Website product',
        'does' => 'What it does',
        'why' => 'Why a second OK',
        'by' => 'Decided by',
        'approve' => 'Approve: it goes live',
        'cancel' => 'Cancel this decision',
        'cancel_named' => 'Cancel %s\'s decision',
        'cancel_does' => 'Cancel takes the decision back; the website product returns to its list.',
        'note' => 'Note (optional)',
        'note_label' => 'Note for the approval',
        'wait' => 'Waiting for a matching lead\'s second OK.',
        // What the decision does
        'match' => 'Match to',
        'create' => 'Create a new product',
        'create_named' => 'Create a new product "%s"',
        'details' => 'Details:',
        'join' => 'Join products:',
        'joins' => 'joins',
        'from_dups' => '(from Duplicates)',
        'undo_join' => 'Undo the join:',
        'back_to' => 'back to',
        'with_stock' => 'with the stock that came with it',
        'own_new' => 'it gets its own new product',
        'unlink' => 'Undo the match',
        'ignore' => 'Mark it as ignored',
        'reject' => 'No, wrong product:',
        'note_line' => 'Note: %s',
        'on' => '%s, %s',
    ];

    /** Notices after a decision on a website product (ReviewController::NOTICES). %s is the product's name in quotes. */
    public const MATCH_NOTICE = [
        'decided_link' => 'Done: %s is matched to %s.',
        'decided_link_plain' => 'Done: %s is matched.',
        'decided_new_item' => 'Done: a new product was created for %s and matched to it.',
        'decided_ignore' => 'Done: %s is marked as ignored.',
        'decided_reject' => 'Marked "not this product": %s. It stays in the list for another choice.',
        'pending_second' => 'Saved, not live yet: %s needs a matching lead\'s second OK.',
        'approved' => 'Approved: the decision on %s now takes effect.',
        'withdrawn' => 'Cancelled: the decision on %s. It is back in its list.',
        'queue_done' => 'This list is done.',
        // After the last row of a list that is narrowed (what it shows, found by, units sold, a search): the list itself may hold more.
        'shown_done' => 'That was the last one of what this list is showing.',
        'decided_unlink' => 'Done: the match of %s is undone. It is back in its list.',
        'decided_landing' => 'Done: %s is marked as a landing page. It is in no matching list now.',
        'decided_not_landing' => 'Done: %s is a real product again. It is back in its list.',
        'next' => 'Here is the next one.',
        'the_product' => 'the website product',
    ];

    /**
     * A refusal on the matching pages, by error code (DecisionService's codes, whose messages are the API's, and the page's own).
     * `*_settle`: the same code when approving or cancelling a waiting decision.
     */
    public const MATCH_ERROR = [
        // landing pages (docs/decisions.md LP2, LP3)
        'real_why' => 'Write why it is a real product. Nothing was saved.',
        'landing_page' => 'Not saved: this is a landing page, not a product. A matching lead can say it is a real product first.',
        'not_landing' => 'Not saved: this website product is not a landing page.',
        'linked' => 'Not saved: this website product is matched. Undo the match on its page first.',
        'said_real' => 'Not saved: a matching lead said this is a real product.',
        'map_version_conflict' => 'Not saved: this website product changed while you were looking (renamed on the website, or someone else decided it). '
            . 'The page now shows it as it is. Check it and save again.',
        'map_version_conflict_settle' => 'Not approved: the website product changed since this decision was made. Cancel the decision and decide again.',
        'proposal_changed' => 'Not saved: a newer suggestion arrived while you were looking. The page now shows it. Check it and save again.',
        'proposal_changed_settle' => 'Not approved: the website product has a newer suggestion since this decision was made. Cancel the decision and decide again.',
        'proposal_closed' => 'Not saved: this suggestion was replaced or decided meanwhile. Check the page and decide again.',
        'proposal_mismatch' => 'Not saved: the form does not fit this website product. Reload the page and try again.',
        'lead_required' => 'Only a matching lead can decide when the clues disagree. Nothing was saved.',
        'lead_required_approve' => 'Only a matching lead can give the second OK. Nothing was changed.',
        'lead_required_withdraw' => 'Only the person who decided it, or a matching lead, can cancel this decision. Nothing was changed.',
        'same_person' => 'You made this decision, so another matching lead must give the second OK. Nothing was changed.',
        'not_pending' => 'This decision is not waiting any more: someone approved or cancelled it meanwhile. Nothing was changed.',
        'pending_second_exists' => 'Not saved: a decision on this website product already waits for a second OK. Approve or cancel that one first.',
        'already_linked' => 'Not saved: this website product is already matched. To change it, ask a matching lead.',
        'no_change' => 'Nothing to change: it is already like that.',
        'name_required' => 'Not saved: the new product needs a name. Type one in "Details of the new product".',
        'bad_card' => 'Not saved: "%s" in "Details of the new product" is not right.',
        'bad_card_number' => 'Not saved: "%s" must be a number, like %s.',
        'unknown_sku' => 'Not saved: that warehouse product does not exist. Pick another one.',
        'sku_merged' => 'Not saved: that warehouse product was joined into another one. Search for the one it was joined into.',
        'reject_current_link' => 'Not saved: it is matched to this product now. To undo a match, ask a matching lead.',
        'no_open_proposal' => 'Not saved: nothing is suggested for this website product now.',
        'bad_units' => 'Not saved: "How many does 1 sale use?" must be a whole number from 1 to %s.',
        'not_allowed' => 'You can look at this, but only Matchers and Matching leads can match products. Nothing was changed.',
        'unknown_decision' => 'We cannot find this decision. It may be closed already. Nothing was changed.',
        // A spot check's match, sent by someone else than its owner, and a variant decided one at a time sent without its page as it is
        // now (docs/decisions.md DG1, DG2).
        'spot_check_other' => 'Not saved: %s is checking this one in a spot check. A decision by anyone else would fail the spot check.',
        'spot_check_other_done' => 'Not saved: %s checked this one in a spot check. A change by anyone else would fail the spot check.',
        'one_at_a_time' => 'Not saved: this website product is decided one at a time, on its own page. The page now shows why. Read it, then answer again.',
        // An answer from a list's Check & match fold when the row is no longer a clean likely match (docs/decisions.md CM2).
        'check_changed' => 'Not saved: this match changed since the list showed it, so it is decided on its own page now. Read the page, then answer here.',
        'other' => '%s Nothing was saved.',
        // The page's own checks, before anything is sent
        'choose' => 'Choose an answer first. Nothing was saved.',
        'reason_long' => 'The note is at most %s characters. Nothing was saved.',
        'reason_text' => 'The note has characters this system cannot read. Type it again. Nothing was saved.',
        'pick_first' => 'Pick the warehouse product first: search for it, or use one the AI looked at. Nothing was saved.',
        'nothing_to_reject' => 'Nothing is suggested, so there is nothing to say no to. Nothing was saved.',
        'ignore_why' => 'Write a few words to say why you ignore it. Nothing was saved.',
        'unlink_why' => 'Write a few words to say why you undo this match. Nothing was saved.',
        'not_ignored' => 'Not saved: this website product is not on the ignored list.',
        'not_waiting' => 'Not saved: this website product is ignored. Take it off the ignored list first.',
        'units' => '"How many does 1 sale use?" must be a whole number from 1 to %s. Nothing was saved.',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Store-wise review and bulk action on the matching screens (docs/decisions.md M46-M53, U106-U112)

    /** The store selector, the action bar and the batch page. */
    public const BULK = [
        'stores' => 'Store',
        'all_stores' => 'All stores',
        'store_count_review' => 'to review',
        'store_count_pending' => 'waiting for a second OK',
        // The store choice of a Show row (docs/decisions.md DC33): what the number beside each store counts, as the choice's hover text.
        'store_count_title' => 'The number beside each store: %s',
        'store_count_samples' => 'spot check matches to answer',
        'store_count_products' => 'website products',
        'bar' => 'Ticked products',
        'select_all' => 'Select all on this page',
        'pick_row' => 'Tick %s',
        'selected_none' => 'Tick products, then choose what to do with them.',
        'selected_one' => '1 selected',
        'selected_many' => '%s selected',
        'too_many' => '%s selected: at most %s at a time.',
        'clear' => 'Clear the ticks',
        'title' => 'Bulk action %s',
        'summary' => 'Done: %s, %s sent to Second approval, %s skipped.',
        'pending_text' => 'They wait for a second matching lead. Nothing changes until one says yes.',
        'skipped_text' => 'Skipped products were not changed. Each one says why: open it to decide it by hand.',
        'missing' => '%s of the %s ticked have no result: the action stopped early. Check them in the list.',
        'what' => 'What',
        'who' => 'Who',
        'where' => 'Where',
        'note' => 'Note',
        'ticked' => 'Products ticked',
        'skipped_title' => 'Skipped',
        'count' => '%s',
        'why' => 'Why',
        'all_rows' => 'Every product of this action',
        'result' => 'Result',
        'now' => 'Now',
        'no_undo' => 'There is no undo for the whole action: stock may have moved since. To undo one match, open it: a matching lead uses "Change this match".',
        'back_to' => 'Back to %s',
        'from_batch' => 'From bulk action %s',
        'state_unknown' => 'unknown',
        'an_item' => 'an item you already have',
    ];

    /** The bulk actions, as their buttons say them (a "…" means a second step follows). */
    public const BULK_ACTION = [
        'link' => 'Confirm match',
        'reject' => 'Not a match…',
        'new_item' => 'Create as new product',
        'ignore' => 'Ignore…',
        'unignore' => 'Take off the ignored list',
        'send_back' => 'Send back for matching…',
    ];

    /** The "done" part of a batch's summary, by action (%s = how many). */
    public const BULK_DONE = [
        'link' => '%s matched',
        'reject' => '%s marked not a match',
        'new_item' => '%s new products created and matched',
        'ignore' => '%s ignored',
        'unignore' => '%s back in their lists',
        'send_back' => '%s sent back for matching',
    ];

    /** A ticked product's result on the batch page. */
    public const BULK_RESULT = [
        'done' => 'Done',
        'pending_second' => 'Sent to Second approval',
        'skipped' => 'Skipped',
    ];

    /** Why a ticked product was skipped (CW\Mapping\BulkDecisions::SKIPS; %s filled from the record). Nothing was changed on it. */
    public const BULK_SKIP = [
        'unknown_listing' => 'This website product no longer exists.',
        'other_store' => 'It belongs to another store than the list you were on.',
        'changed' => 'It changed after you opened the page (someone decided it, or the website renamed it). It is now: %s.',
        'suggestion_changed' => 'Its suggestion changed after you opened the page. Open it to see the new one.',
        'pending_second' => 'A decision on it already waits for a second OK.',
        'held' => 'Held back to be checked one at a time: %s',
        'held_meanwhile' => 'It was held back to be checked one at a time while this ran.',
        'in_spot_check' => 'It is one of the matches of spot check %s: only that spot check\'s owner answers it, one at a time.',
        'on_arrival' => 'Its suggestion was found by the check on arrival, and no AI has looked at it: open it to check and decide.',
        'spot_check_failed' => 'Spot check %s found a wrong match, so these strong matches are checked one at a time.',
        'bulk_undone' => 'A bulk match of it was undone before, so it is checked one at a time.',
        'band_not_allowed' => 'Its match strength (%s) is not one that may be confirmed together. Open it to decide it.',
        'vetoed' => 'A rule says it cannot be the suggested product: %s.',
        'flagged' => 'It needs a person\'s look: %s.',
        'no_product' => 'Nothing is suggested for it, so there is nothing to confirm or say no to.',
        'barcode_elsewhere' => 'Its barcode is already on another product. Open it to check before you create one.',
        'already_rejected' => 'It was already marked "not this product".',
        'not_ignored' => 'It is not on the ignored list (it is: %s).',
        'already_ignored' => 'It is already ignored.',
        'linked' => 'It is matched. Change it on its own page: that changes a stock link.',
        'not_waiting' => 'It is not waiting for a match (it is: %s).',
        'no_suggestion' => 'Nothing is suggested for it now.',
        'lead_only' => 'Only a matching lead decides it (the clues disagree).',
        'not_allowed' => 'Your jobs do not let you change it.',
        'product_joined' => 'The suggested product was joined into another one. Open it to pick the right one.',
        'no_name' => 'It has no name, so a new product cannot be made from it. Open it and type one.',
        'refused' => 'Not changed: %s',
        // By item's confirm only (M59; BY_ITEM_SKIP says them in items and variants)
        'rejected_before' => 'It was marked "not this product" for this warehouse product before: open it and decide.',
        'item_on_store' => '%s already has a website product on %s: open it and decide.',
        'several_suggested' => '%s has more than one suggested website product on %s: open them and decide which is right.',
        // Store products' "Create new warehouse products for these" (NF2): what it leaves to a person, each with why.
        'landing_page' => 'It is a landing page, not a product, so no warehouse product is made for it.',
        'match_instead' => 'A warehouse product is suggested for it (%s): open it and match it to that one instead.',
        'barcode_on_item' => 'Its barcode is already on a warehouse product (%s): open it and match it to that one instead.',
        'barcode_twice' => 'Another row you ticked has the same barcode, so the two may be one product: open each and decide.',
        'name_waiting' => 'A new product with the same name already waits for a second OK. Open it and decide.',
        'card_changed' => 'Its details changed after the preview, so nothing was made. Open it and decide.',
        'barcode_waiting' => 'A new product with the same barcode already waits for a second OK. Open it and decide.',
        // A bulk "create as new" (M61) takes only what the computer checked and found new, and of that not what is doubtful. The
        // others, each with why (the first three on New variants only; the rest on every list that offers it):
        'suggested_match' => 'The computer suggests it is %s: open it and decide.',
        'not_checked' => 'Nothing is suggested for this variant. Open it and decide.',
        'not_new' => 'The computer could not say what it is (%s): open it and decide.',
        'page_heading' => 'It is a page heading on the website, not something that is sold. Open it and decide.',
        'not_published' => 'It is not published on the website (%s). Open it and decide.',
        // (M66, U146) nothing says whether it is on sale, or the last word on it is too old: one sentence for both
        'state_not_known' => 'The warehouse does not know if it is on sale on the website now. Open it and decide.',
        'made_before' => 'An item was already made from this variant (%s): open it and decide.',
        'changed_since_check' => 'It changed on the website after the computer checked it: open it and decide.',
        'name_elsewhere' => 'An item with the same name is already in the warehouse (%s): open it and decide.',
        'name_twice' => 'Another row you ticked has the same name, so the two may be one item: open each and decide.',
        'match_no_item' => 'The computer matched it to a variant of the main store that has no item yet: open it and decide.',
    ];

    /** A bulk request refused as a whole (nothing was saved). */
    public const BULK_ERROR = [
        'nothing_ticked' => 'Tick at least one product first. Nothing was saved.',
        'too_many_rows' => 'You ticked %s products. At most %s can be changed at a time (the Settings page says how many). Nothing was saved.',
        'band_not_allowed' => '%s cannot be confirmed together: open each one to decide it. The Settings page lists the strengths that can. Nothing was saved.',
        'action_not_here' => 'This list does not offer that action. Nothing was saved.',
        'reason_required' => 'Write a few words to say why you ignore them. Nothing was saved.',
        'reason_text' => 'The note has characters this system cannot read. Type it again. Nothing was saved.',
        'lead_required' => 'Only a matching lead decides products where the clues disagree. Nothing was saved.',
        'role_not_allowed' => 'You can look at these, but only Matchers and Matching leads can change them. Nothing was saved.',
        'staff_required' => 'Only a person can do this. Nothing was saved.',
        'bad_action' => 'This list does not offer that action. Nothing was saved.',
        'bad_request' => 'This form is incomplete. Nothing was saved. Reload the page and try again.',
        'unknown_batch' => 'We cannot find this bulk action. The link may be old.',
    ];

    /** The second step of a bulk action that says no (stating the count). */
    public const BULK_CONFIRM = [
        'reject_title' => 'Mark %s products as "not a match"?',
        'reject_text' => 'Each suggestion is marked wrong. Nothing is matched, and each product stays in its list for another choice. '
            . 'Matching one to that product later needs a second OK.',
        'reject_button' => 'Yes, these %s are not a match',
        'ignore_title' => 'Ignore %s products?',
        'ignore_text' => 'Each one is marked as not a real product (a gift card, a bundle, a placeholder) and leaves the lists. Nothing is matched.',
        'ignore_button' => 'Yes, ignore these %s',
        'send_back_title' => 'Send %s products back for matching?',
        'send_back_text' => 'Each suggestion is closed. The products wait for a person or for the next full computer check (the check on arrival '
            . 'leaves a product that was sent back).',
        'send_back_button' => 'Yes, send these %s back',
        'skips' => 'Products held back, in a spot check, or changed since you opened the page are skipped and listed afterwards.',
        'reason' => 'Why (for all of them)',
        'reason_hint' => 'A few words, for example "placeholder pages of the bundles".',
        'cancel' => 'No, go back',
        'rows' => 'The %s products',
    ];

    /**
     * Store products' "Create new warehouse products for these" (docs/decisions.md NF1-NF8): the bar's button and its line,
     * the preview, its button, the refusals and the result page.
     */
    public const STORE_NEW = [
        'button' => 'Create new warehouse products for these',
        'hint' => 'No warehouse product yet? Tick the whole family, then press "Create new warehouse products for these". You see a preview first.',
        'title' => 'Preview: create new warehouse products',
        'summary' => '%s will be created · %s will wait for a second OK · %s will be skipped',
        'text' => 'Each product below gets its own new warehouse product and is matched to it: 1 sale = 1 product. The details are taken '
            . 'from the website, as "Create a new product" on its own page takes them. To change a detail, open the product and create it there.',
        'skips' => 'Skipped, each with why: landing pages; products held back, in a spot check or found on arrival; products with a '
            . 'suggested warehouse product or a decision waiting; matched or ignored ones; and any whose barcode or name the warehouse already '
            . 'has, or that another ticked row would make too.',
        'again' => 'Everything is checked again when you press the button. A product that changed since this preview is skipped, never '
            . 'changed. The next page says what was done.',
        'none_to_do' => 'Every product would be skipped, so there is nothing to create. Each line says why: open a product to decide it by hand.',
        'go' => 'Yes, create these %s new warehouse products',
        'back' => 'No, go back to Store products',
        'lines' => 'The ticked products',
        'col_product' => 'Website product',
        'col_outcome' => 'What will happen',
        'col_new' => 'The new warehouse product',
        'will_create' => 'Will create',
        'will_wait' => 'Will wait for a second OK',
        'will_skip' => 'Will skip',
        'sale' => 'Per sale',
        'no_card' => 'No new product: it has no name.',
        'lead_only' => 'Only a matching lead can create new warehouse products for ticked rows. Nothing was saved.',
        'result_what' => 'Create new warehouse products',
        'result_summary' => 'Created %s new warehouse products, %s wait for a second OK, %s skipped.',
        'made_title' => 'The new warehouse products',
    ];

    /** Mapping › To review: the "By store" overview. */
    public const BY_STORE = [
        'title' => 'By store',
        'note' => 'Each store\'s products by how sure the match is · the share already matched',
        'none' => 'No store has website products in this system yet.',
        'none_text' => 'They arrive with each store\'s first product list.',
        'waiting' => '%s to review',
        'all_products' => 'All its products',
        'strength' => 'How sure',
        'col_waiting' => 'Waiting for you',
        'col_linked' => 'Products matched',
        'col_units' => 'Units matched (30 days)',
        'of_products' => '%s of %s',
        'no_products' => 'no products',
        'review' => 'Review',
        'nothing' => 'Nothing waiting',
        'unchecked_help' => 'No suggestion yet; matched ones were matched by hand or when the store was loaded.',
        'computer_next' => 'Next computer check',
        'total' => 'All products of the store',
    ];

    /** Products › Store products. */
    public const STORE_PRODUCTS = [
        'no_stores' => 'No store has website products in this system yet.',
        'no_stores_text' => 'They arrive with each store\'s first product list.',
        'states' => 'Show',
        'sort_by' => 'Best sellers first, by',
        'sort_sold_30' => 'Sold in the last 30 days',
        'sort_sold_365' => 'Sold in the last year',
        'board' => '%s: website products',
        'shown' => '%s in all · %s shown',
        'state' => 'Match',
        'warehouse' => 'Warehouse product or suggestion',
        'no_suggestion' => 'Nothing suggested yet',
        'pending' => 'Waiting for a second OK: %s',
        'empty' => 'This store has no website products.',
        'empty_text' => 'They arrive with the store\'s product list.',
        'empty_filter' => 'No website product fits your search or filter.',
        'empty_filter_text' => 'Other products of this store are hidden by it.',
        'unlink_note' => 'To undo a match, open the product: a matching lead uses "Change this match" and says why. It is one at a time because it changes a stock link.',
        // ---- HU3 (hide-unsold, 26 Oct 2026): the one quiet line at the end of the list (the owner's words), and its way back.
        'unsold_one' => '1 product not sold in a year is hidden.',
        'unsold_many' => '%s products not sold in a year are hidden.',
        'unsold_show' => 'Show them',
        'unsold_show_one' => 'Show it',
        'unsold_shown' => 'Products not sold in a year are shown.',
        'unsold_hide' => 'Hide them',
        // ---- end of HU3
        // ---- HI2 (hide-ignored, 20 Nov 2026): All leaves out the ignored products; its one quiet line, and the way to them (the Ignored choice).
        'ignored_one' => '1 ignored product is not shown here.',
        'ignored_many' => '%s ignored products are not shown here.',
        'ignored_show' => 'Show them',
        'ignored_show_one' => 'Show it',
        // All lists nothing, but products are left out of it (ignored, or old and not sold in a year): not "this store has no products".
        'empty_hidden' => 'No website product to show here.',
        'empty_hidden_text' => 'The line below says which are not shown, and shows them.',
        // ---- end of HI2
    ];

    /**
     * The lists' Check & match fold (docs/decisions.md CM1-CM5; the owner's request of 20 Oct 2026): a website product found by the
     * check on arrival, checked against its suggested warehouse product and matched from the list. The reasons it is not offered
     * there are keyed by ReviewController::FOLD_BLOCKS.
     */
    public const CHECK = [
        'fold' => 'Check & match',
        'fold_named' => 'Check "%s" against its suggestion and match it here',
        'loading' => 'Loading the details…',
        'failed' => 'The details could not be shown here, and nothing was saved. Open the product instead.',
        'open_page' => 'Open the product to check and decide',
        // After an answer from the fold, the next row's fold opens by itself (app.js): said after the "Done" line (docs/decisions.md SX7).
        'next_open' => 'The next one is open below.',
        'what' => 'What',
        'website' => 'Website product',
        'warehouse' => 'Warehouse product',
        'name' => 'Name',
        'price' => 'Price',
        'not_stated' => 'not stated',
        'how_sure' => 'How sure',
        'here' => 'Why it is here',
        'watch' => 'Watch out',
        'clean' => 'Nothing here says they are different. Match them only if they are the same product.',
        'yes' => 'Yes, match to %s (%s)',
        'yes_named' => 'Match "%s" to %s',
        'no' => 'No, wrong product',
        'no_named' => '"%s" is not %s',
        'not_here' => 'Decide this one on its own page:',
        'open' => 'Open to decide',
        'no_item' => 'No warehouse product is suggested for it.',
        'not_waiting' => 'It is not waiting for a match.',
        'held' => 'It is held back for a look one at a time.',
        'spot' => 'It is in a spot check.',
        'not_arrival' => 'Only matches found by the check on arrival are matched from the list.',
        'conflict' => 'The clues disagree. A matching lead decides it.',
        'not_likely' => 'Its match strength is "%s", not a likely match.',
        'pending' => 'A decision on it waits for a second OK.',
        'merged' => 'The suggested warehouse product was joined into another one.',
        'rejected_before' => 'Someone said before that it is not this warehouse product.',
        'warning' => 'There is a warning to read.',
        // %s: the compared details shown as Different, by their names on the fold (Words::FIELD), "Strength (mg), Flavour" (CM5).
        'differs' => 'Some details are different: %s.',
        'barcode' => 'The barcodes are different.',
        'units' => 'The suggestion says %s.',
    ];

    /** A website product's state on Store products (Queries::STORE_STATES). */
    public const STORE_STATE = [
        'all' => 'All',
        'waiting' => 'Waiting for a second OK',
        'quarantined' => 'On hold',
        'ignored' => 'Ignored',
        'landing' => 'Landing pages',
        'linked' => 'Matched',
        'suggested' => 'Suggested',
        'not_matched' => 'Not matched',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Products › By item (docs/decisions.md U113-U122): every warehouse item with the variant it is matched to on each store.
    // The owner's words (10 Oct 2026, U122): a store's sellable option is a VARIANT, the warehouse record it is matched to is an
    // ITEM, and a PRODUCT is the parent page that has many variants. Only this screen and its picker say so yet; the other
    // screens keep "website product" and "warehouse product" until they are renamed together. The keys keep `by_product`.

    /**
     * The list and its picker ("Match…"). The %s of `missing`, `map_named`, `pick_title`, `pick_crumb`, `pick_now` and `pick_search`
     * is a store's name, read from the channel table: no store is named here. The `quick_` words are the quick match in a cell of
     * the list (the owner's request of 20 Oct 2026); `quick_loading` and `quick_failed` are shown by app.js (data- attributes).
     */
    /**
     * Product matching (the approved ByItem artboard of 30 Oct 2026; docs/decisions.md RD-C7-RD-C10): its two tabs, By item (the list of every
     * warehouse item and the stores it is matched on) and New on the stores (the stores' new products still to match), the store chips of a
     * row and the page's More. (Part C of the redesign's step 2.)
     */
    public const RD_MATCH = [
        'title' => 'Product matching',
        'sub' => 'Which store sells each item',
        'tabs' => 'Matching views',
        'tab_items' => 'By item',
        'tab_simple' => 'Simple matching',
        'tab_new' => 'New on the stores',
        'match_all' => 'Match all new',
        'search_items' => 'Search item, barcode or CW number',
        'match_status' => 'Match status',
        'clear' => 'Clear filters',
        'stores_n' => '%s of %s stores',
        'matched_on' => 'Matched on %s',
        'match_on' => 'Match on %s',
        'waiting_on' => 'Waiting for a second OK on %s',
        'suggested_on' => 'A suggestion waits on %s',
        'search_new' => 'Search new store products',
        'store' => 'Store',
        'store_n' => '%s (%s)',
        'all_stores' => 'All stores', // New on the stores' first choice (the approved ByItem artboard, SS4)
        'all_stores_in' => 'any store', // "Nothing new to match on any store."
        'added' => 'added %s',
        'match' => 'Match',
        'none_new' => 'Nothing new to match on %s.',
        'none_new_text' => 'The products a store added in the last %s days and not matched yet show here.',
        'export' => 'Export this list',
        'rows' => 'Rows a page: %s',
    ];

    public const BY_PRODUCT = [
        'no_stores' => 'No store is set up in this system yet.',
        'no_stores_text' => 'Each store becomes a column here as soon as it is set up.',
        'search' => 'Item name, CW number or barcode',
        'download' => 'Download this list, one column for each store',
        'filters' => 'Show',
        'all' => 'All',
        'every' => 'On every store',
        'missing' => 'Missing on %s',
        'suggested' => 'With a suggestion waiting',
        'board' => 'Warehouse items and their match on each store',
        'shown' => '%s in all · %s shown · by CW number',
        'item' => 'Item',
        'parent' => 'Product: %s',
        'stores_matched' => 'Stores matched',
        'summary' => '%s of %s',
        'more_one' => '+1 more variant',
        'more_many' => '+%s more variants',
        'on_hold' => 'On hold: shows as out of stock',
        'also_waiting' => 'Also waiting for a second OK: %s',
        'also_suggested' => 'Also suggested: %s',
        'review' => 'Review',
        'map' => 'Match…',
        'map_more' => 'Match another…',
        'map_other' => 'Choose another…',
        'map_named' => 'Choose the variant of %s for %s',
        'back_here' => 'You came back from this item.',
        'pinned' => 'It no longer fits the filter, so it is shown here once.',
        'empty' => 'There are no warehouse items yet.',
        'empty_text' => 'They are made when a store\'s list is loaded, or when a variant is created as a new item.',
        'empty_filter' => 'No warehouse item fits your search or filter.',
        'empty_filter_text' => 'Other items are hidden by it.',
        'note' => 'One at a time: "Match…" looks for the variant right in the cell, and its "Match to" button matches it at once. '
            . '"Review" and "Choose" open the variant\'s own page, where you compare the two and say yes. '
            . 'Many at once: tick the items and use the bar under the list. It shows a preview before anything is saved.',
        'note_look' => '"Matched", "Suggested" and the other words say what each store has for the item. Open a variant to see it.',
        'rows' => 'Rows',
        // The picker: one warehouse item on one store
        'pick_title' => 'Match %s on %s',
        'pick_crumb' => 'By item: %s',
        'pick_facts' => 'The warehouse item',
        'pick_none' => 'none',
        'pick_now' => 'On %s now',
        'pick_now_none' => 'Not on this store.',
        'pick_now_more' => 'You can still match one more variant to it: some stores list one item on two pages.',
        'pick_suggested' => 'Suggested for this item',
        'pick_suggested_none' => 'The computer suggests no variant of this store for it. Search below.',
        'pick_search' => 'Other variants of %s still waiting for a match',
        'pick_search_label' => 'Name, brand, option number or barcode',
        'pick_search_hint' => 'Filled in from the item\'s name: change the words if nothing fits. Best sellers first.',
        'pick_search_first' => 'The suggestions are above. Press Search to look for other variants with these words.',
        'pick_found_none' => 'No variant of this store that still waits for a match has all these words. Try fewer words.',
        'pick_found_no_more' => 'No other variant of this store that still waits for a match has all these words. Try fewer words.',
        'pick_variant' => 'Variant',
        'pick_price' => 'Price',
        'pick_state' => 'Match',
        'pick_barcode' => 'Barcode',
        'pick_barcode_same' => 'Same barcode',
        'pick_barcode_differs' => 'Different barcode',
        'pick_barcode_unknown' => 'No barcode to compare',
        'pick_choose' => 'Choose',
        'pick_choose_named' => 'Choose %s',
        'pick_page' => 'Page %s',
        'pick_next_step' => '"Choose" opens that variant next to this warehouse item. Nothing is matched until you say yes there.',
        // The quick match in a cell of the list: "Match…" opens a search, and the store's variants are shown right there
        'quick_label' => 'Look for the variant of %s for %s',
        'quick_page' => 'Open the matching page',
        'quick_loading' => 'Looking for variants…',
        'quick_failed' => 'The variants could not be shown here, and nothing was saved. Open the matching page instead.',
        'quick_suggested_none' => 'The computer suggests no variant of this store for it.',
        'quick_first' => 'Found with the item\'s own words: %s.',
        'quick_search_first' => 'To look for other variants of this store, type in the box above.',
        'quick_more' => 'More on the matching page',
        'quick_hint' => 'Every word must be in its name, brand, details, web address, numbers or barcodes.',
        'quick_units' => 'How many does 1 sale use?',
        'quick_match' => 'Match to %s',
        'quick_match_named' => 'Match %s to %s',
    ];

    /**
     * What a store has for a warehouse item: a cell of By item and of its CSV. `rejected` is a suggested cell whose every suggestion
     * was marked "not a match" for the item before (M59): the suggestion is still open, and a person decides it on its page.
     */
    public const PRODUCT_STORE = [
        'matched' => 'Matched',
        'waiting' => 'Waiting for a second OK',
        'suggested' => 'Suggested',
        'rejected' => 'Marked not a match',
        'none' => 'Not on this store',
    ];

    /**
     * By item's bulk action (docs/decisions.md M55-M59, U123-U130; the owner's "bulk preview and update option", 10 Oct 2026): the
     * bar under the ticked items, the preview of every variant it would change and its one button, the refusals in words, and the
     * result page's words for a batch started here. The owner's words (U122): items and variants. %s of `on_store`, `nothing_here_*`
     * and `too_many` is a store's name or "all stores", read from the channel table.
     */
    /**
     * Products › Simple matching (docs/decisions.md SM1-SM11; the owner's request of 25 Oct 2026: "easy and simple: click Apply and it
     * matches"): the table's head, a cell's lines, the one box of a cell (a plain dropdown), the line under it, and the refusals of
     * Apply (`said_*`), each said in the cell it was about. A match made is said by the matching pages' own notice (MATCH_NOTICE).
     * `option*` are the box's words for a choice (SM10: what Apply compares); the list shows a choice on two lines, its name and then
     * "ID … · <its status on the store> · …" (SM11: the status as the store says it, Published, Bin, Draft; `status_product` when its
     * product is not published, `status_unknown` when nothing is known or the state is too old), with the marks `own_page` and
     * `lead_decides`.
     */
    public const SIMPLE_MATCH = [
        'search' => 'Search the warehouse products',
        'search_hint' => 'CW number, name or barcode',
        'item' => 'Warehouse product',
        'id' => 'ID %s',
        'option' => 'ID %2$s · %1$s',
        'option_own_page' => 'ID %2$s · decided on its own page · %1$s',
        'option_lead' => 'ID %2$s · a matching lead decides it · %1$s',
        'status_unknown' => 'status not known',
        'status_product' => '%s · product %s',
        'own_page' => 'decided on its own page',
        'lead_decides' => 'a matching lead decides it',
        'waiting' => 'Waiting for a second OK',
        'pick' => 'Its name or ID on %s',
        'pick_hint' => 'Name or ID',
        'apply' => 'Apply',
        'apply_named' => 'Match the chosen %s product to %s',
        // The selected cell's picker (docs/decisions.md W12.12): an empty cell's fold.
        'open_pick' => 'Match',
        'add_more' => '+',
        'add_more_named' => 'Add one more %s product to %s',
        'loading' => 'Looking…',
        'failed' => 'The list did not load. Type the ID and press Apply.',
        'found_none' => 'No %s product waiting for a match has these words or this ID.',
        'type_more' => 'Type 2 letters or more of its name, or its ID.',
        'choose' => 'Choose one from the list first.',
        'confirm' => 'Is this the one? Press Apply to match it.',
        'said_choose' => 'Nothing was saved. Choose one from the list, or type its exact ID.',
        'said_other_store' => 'Nothing was saved: that product is not on %s. Choose one from the list.',
        'said_not_waiting' => 'Nothing was saved: that %s product is already matched, waiting or set aside. Choose another one.',
        'said_changed' => 'Nothing was saved: someone changed this product just now. Choose it again, then press Apply.',
        'said_own_page' => 'Nothing was saved: this product is decided on its own page.',
        'said_not_allowed' => 'Nothing was saved: you may not match this one. Its page says who decides it.',
        'said_gone' => 'Nothing was saved: this warehouse product was joined into another one. Search for that one.',
        'said_other' => 'Nothing was saved. Its page says why.',
        'open_page' => 'Open its page',
        'empty' => 'There are no warehouse products yet.',
        'empty_text' => 'They are made when a store\'s list is loaded, or when a product is created as new.',
        'empty_search' => 'No warehouse product has these words, this CW number or this barcode.',
        'clear' => 'Show every warehouse product',
        'no_stores' => 'No store is set up in this system yet.',
        // ---- HU5 (hide-unsold, 26 Oct 2026): a warehouse product found by its exact CW number that is not offered to match to.
        'stopped' => 'Not sold any more (product card): it is not matched here.',
        'joined' => 'Joined into %s: match that one instead.',
        'stopped_choices' => 'This warehouse product is not sold any more (product card), so nothing is matched to it here.',
        'said_stopped' => 'Nothing was saved: this warehouse product is not sold any more (product card), so it is not matched here.',
        // ---- end of HU5
    ];

    public const BY_ITEM_BULK = [
        // The bar (U124)
        'bar' => 'Ticked items',
        'selected_none' => 'Tick items, choose the store, then what to do. You see a preview first.',
        'selected_one' => '1 item ticked',
        'selected_many' => '%s items ticked',
        'too_many' => '%s items ticked: at most %s variants at a time.',
        'on' => 'On',
        'all_stores' => 'All stores',
        'all_stores_lower' => 'all stores',
        'link' => 'Confirm suggested matches',
        'reject' => 'Not a match…',
        'send_back' => 'Send back for matching…',
        'limit' => 'Each of these acts on the suggested variants of the ticked items, on the store you choose. You see a preview first: nothing is '
            . 'saved before you say yes there. At most %s variants at a time.',
        'undo_note' => 'Matched variants are not changed here. To undo a match, open the variant: a matching lead uses "Change this match" and says '
            . 'why, one at a time, because it changes a stock link.',
        'rows' => 'Items on a page',
        'select_all' => 'Tick every item with a suggestion on this page',
        'manual_note' => 'An item whose only suggestion was marked not a match before is not ticked by "Select all on this page": tick it yourself, '
            . 'for example to send that suggestion back for matching.',
        'row_too_many' => '%s suggested variants: more than one bulk action can take. Decide them one at a time.',
        // The preview (U125, U126)
        'title' => 'Preview: %s',
        'title_link' => 'confirm suggested matches',
        'title_reject' => 'not a match',
        'title_send_back' => 'send back for matching',
        'summary_link' => '%s will be matched',
        'summary_reject' => '%s will be marked not a match',
        'summary_send_back' => '%s will be sent back for matching',
        'summary_pending' => '%s will wait for a second OK',
        'summary_skipped' => '%s will be skipped',
        'scope' => 'On %s · %s · %s',
        'variants_one' => '1 suggested variant',
        'variants_many' => '%s suggested variants',
        'nothing_here_one' => '1 ticked item has no suggestion on %s: nothing happens to it.',
        'nothing_here_many' => '%s ticked items have no suggestion on %s: nothing happens to them.',
        'text_link' => 'Each variant is matched to the item it is suggested for, with the units per sale the computer suggests. The usual rules apply: '
            . 'a match that needs a second person waits for a matching lead. Left for you to decide one at a time: a variant marked not a match before, '
            . 'an item that already has a variant on that store, and an item with more than one suggested variant on a store.',
        'text_reject' => 'This is the second step of "Not a match": nothing is marked before you press the red button. Each suggestion is marked '
            . 'wrong; nothing is matched, and each variant stays in its list for another choice. Matching it to that item later needs a second OK.',
        'text_send_back' => 'Each suggestion is closed. The variants wait for a person or for the next full computer check (the check on arrival '
            . 'leaves a variant that was sent back). Nothing is matched.',
        'again' => 'Everything is checked again when you press the button. A variant that changed since you looked is skipped, never changed, and '
            . 'the skipped ones stay as they are. The next page says what was done.',
        'button_link' => 'Yes, do these %s',
        'button_reject' => 'Yes, these %s are not a match',
        'button_send_back' => 'Yes, send these %s back for matching',
        'back' => 'No, go back to By item',
        'none_to_do' => 'Every variant would be skipped, so there is nothing to do. Each line says why: open a variant to decide it by hand.',
        'col_item' => 'Item',
        'col_store' => 'Store',
        'col_variant' => 'Variant',
        'col_outcome' => 'What will happen',
        'will_link' => 'Will be matched',
        'will_reject' => 'Will be marked not a match',
        'will_send_back' => 'Will be sent back for matching',
        'will_wait' => 'Will wait for a second OK',
        'will_skip' => 'Will be skipped',
        'to_item' => 'To %s',
        'wait_why' => 'A second OK, because: %s.',
        'option' => 'option %s',
        'lines' => 'Every suggested variant of the ticked items',
        // Refused as a whole: nothing was saved
        'nothing_ticked' => 'Tick at least one item first. Nothing was saved.',
        'nothing_on' => 'None of the ticked items has a suggestion on %s, so there is nothing to do. Nothing was saved.',
        'too_many_rows' => 'The ticked items have %s suggested variants on %s. At most %s can be changed at a time (the Settings page says how many): '
            . 'tick fewer items, or choose one store. Nothing was saved.',
        // The result page of a batch started here
        'result_where' => 'By item',
        'result_ticked' => 'Variants in this action',
        'result_col' => 'Variant',
        'result_all_rows' => 'Every variant of this action',
        'result_skipped_text' => 'Skipped variants were not changed. Each one says why: open it to decide it by hand.',
    ];

    /** Why a variant of By item's bulk action is (or will be) skipped: CW\Mapping\BulkDecisions::SKIPS in the owner's words (U122). */
    public const BY_ITEM_SKIP = [
        'unknown_listing' => 'This variant no longer exists.',
        'other_store' => 'It is on another store than the one you chose.',
        'changed' => 'It is not as it was when you looked: someone decided it, the store renamed it, or a rule changed. It is now: %s.',
        'suggestion_changed' => 'Its suggestion changed since you looked: it may suggest another item now. Open it to see.',
        'pending_second' => 'A decision on it already waits for a second OK.',
        'held' => 'Held back to be checked one at a time: %s',
        'held_meanwhile' => 'It was held back to be checked one at a time while this ran.',
        'in_spot_check' => 'It is one of the matches of spot check %s: only that spot check\'s owner answers it, one at a time.',
        'on_arrival' => 'Its suggestion was found by the check on arrival, and no AI has looked at it: open it to check and decide.',
        'spot_check_failed' => 'Spot check %s found a wrong match, so these strong matches are checked one at a time.',
        'bulk_undone' => 'A bulk match of it was undone before, so it is checked one at a time.',
        'band_not_allowed' => 'Its match strength (%s) is not one that may be confirmed together. Open it to decide it.',
        'vetoed' => 'A rule says it cannot be the suggested item: %s.',
        'flagged' => 'It needs a person\'s look: %s.',
        'no_product' => 'No item is suggested for it, so there is nothing to confirm or say no to.',
        'barcode_elsewhere' => 'Its barcode is already on another item. Open it to check.',
        'already_rejected' => 'It was already marked "not this item".',
        'not_ignored' => 'It is not on the ignored list (it is: %s).',
        'already_ignored' => 'It is already ignored.',
        'linked' => 'It is matched. Change it on its own page: that changes a stock link.',
        'not_waiting' => 'It is not waiting for a match (it is: %s).',
        'no_suggestion' => 'Nothing is suggested for it now.',
        'lead_only' => 'Only a matching lead decides it (the clues disagree).',
        'not_allowed' => 'Your jobs do not let you change it.',
        'product_joined' => 'The suggested item was joined into another one. Open it to pick the right one.',
        'no_name' => 'It has no name, so a new item cannot be made from it. Open it and type one.',
        'refused' => 'Not changed: %s',
        // What a confirm from By item leaves to a person, one at a time (M59)
        'rejected_before' => 'It was marked not a match for this item before: open it and decide.',
        'item_on_store' => '%s already has a variant on %s: open it and decide.',
        'several_suggested' => '%s has more than one suggested variant on %s: open them and decide which is right.',
        'landing_page' => 'It is a landing page, not a variant that is sold, so no item is made for it.',
        'match_instead' => 'An item is suggested for this variant (%s): open it and match it to that one instead.',
        'barcode_on_item' => 'Its barcode is already on an item (%s): open it and match it to that one instead.',
        'barcode_twice' => 'Another variant you ticked has the same barcode, so the two may be one item: open each and decide.',
        'name_waiting' => 'A new item with the same name already waits for a second OK. Open it and decide.',
        'card_changed' => 'Its details changed after the preview, so nothing was made. Open it and decide.',
        'barcode_waiting' => 'A new item with the same barcode already waits for a second OK. Open it and decide.',
        // A bulk "create as new" is not offered on By item (ITEM_ACTIONS): the reasons it skips for are here so that every reason has its
        // words in both sets (the same sentences; "its store" where the lists' words say "the website").
        'suggested_match' => 'The computer suggests it is %s: open it and decide.',
        'not_checked' => 'Nothing is suggested for this variant. Open it and decide.',
        'not_new' => 'The computer could not say what it is (%s): open it and decide.',
        'page_heading' => 'It is a page heading on its store, not something that is sold. Open it and decide.',
        'not_published' => 'It is not published on its store (%s). Open it and decide.',
        'state_not_known' => 'The warehouse does not know if it is on sale on its store now. Open it and decide.',
        'made_before' => 'An item was already made from this variant (%s): open it and decide.',
        'changed_since_check' => 'It changed on its store after the computer checked it: open it and decide.',
        'name_elsewhere' => 'An item with the same name is already in the warehouse (%s): open it and decide.',
        'name_twice' => 'Another row you ticked has the same name, so the two may be one item: open each and decide.',
        'match_no_item' => 'The computer matched it to a variant of the main store that has no item yet: open it and decide.',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Products › New variants (docs/decisions.md M60-M62, U131-U138): one store's variants first seen in a period, and the "seed"
    // (create them as new items) on every store. The owner's words (U122, U137): a VARIANT is what a store sells, an ITEM the
    // warehouse record it is matched to. The %s of `store_off`, `store_on` and `board` is a store's name, read from the channel
    // table: no store is named here.

    /** The page. `where_from`, `store_off` and `store_on` say where new variants come from (U135): nothing is made up. */
    public const NEW_VARIANTS = [
        'no_stores' => 'No store has variants in this system yet.',
        'no_stores_text' => 'A store\'s variants show here once the store has sent them to the warehouse system.',
        'store_count' => 'variants first seen in this period',
        'where_from' => 'New variants come from the stores: each store\'s connector sends the variants the store adds or changes to the warehouse '
            . 'system, and a variant shows here from the moment it first arrives (the first load of a store\'s list counts too). Nothing here is '
            . 'made up: a variant the store has not sent is not here.',
        'store_off' => '%s is Off in the warehouse system (Settings › Stores), so its connector sends nothing yet: its new variants arrive only '
            . 'when its list of variants is loaded on the server (ask ' . self::ASK . ').',
        'store_on' => '%s is in contact with the warehouse system: its connector sends its new and changed variants.',
        'store_quiet' => '%s is switched on in the warehouse system, but its website is not sending now (Settings › Stores shows why): its new '
            . 'variants arrive only when its list of variants is loaded on the server (ask ' . self::ASK . ').',
        'newest' => 'Its newest variant was first seen on %s.',
        // A store where no computer check has ever marked a variant New (Queries::everFoundNew): the seed can only skip there.
        'never_new' => 'The computer check has not marked any variant of %s as New so far (it may not cover this store yet), so "Create as '
            . 'new items" will skip every row here. To make an item from one of its variants, open the variant and create the item on its '
            . 'own page.',
        'search' => 'Variant name, brand, option number or barcode',
        'download' => 'Download this list as a spreadsheet',
        'periods' => 'First seen',
        'period_days' => 'Last %s days',
        'period_day' => 'Last day',
        'period_all' => 'Any time',
        'states' => 'Show',
        'board' => '%s: new variants',
        'shown' => '%s in all · %s shown · newest first',
        'variant' => 'Variant',
        'option' => 'Option number',
        'barcode' => 'Barcode',
        'more_barcodes' => '+%s more',
        'price' => 'Price',
        'first_seen' => 'First seen',
        'state' => 'Match',
        'item' => 'What the computer found',
        'is_new' => 'When the computer checked it, it found nothing like it.',
        'made_before' => 'An item was already made from this variant (%s): open it to decide.',
        'changed' => 'It changed on the website after the computer checked it: open it to decide.',
        'suggested_item' => '%s: %s',
        // A suggestion of the check on arrival (U144): its strength, the item when it names one, and why (the reason's words).
        'arrival_item' => '%s: %s (%s)',
        'arrival_closest' => '%s, closest %s (%s)',
        'arrival_none' => '%s (%s)',
        // Above the list: whether the check on arrival is on for this store (%s the store), how many of its variants wait for it, and
        // what its last run did there (%s the day, then how many it looked at, suggested and left).
        'arrival_on' => 'The check on arrival is on for %s: a new variant whose barcode, or whose web address copied from the main store, '
            . 'points to an item gets a suggestion. No AI looks at it.',
        'arrival_off' => 'The check on arrival is switched off for %s, so its new variants get no suggestion by themselves (it is switched '
            . 'on for a store on the Settings page).',
        'arrival_waiting_one' => '1 variant is waiting for the check.',
        'arrival_waiting_many' => '%s variants are waiting for the check.',
        'arrival_last' => 'Its last run on %s looked at %s here: %s suggested as a match, %s where the clues disagree, %s not sure, %s left '
            . 'with no suggestion.',
        // A suggested match that names no item (%s: its strength): the matched main-store variant has no item (BulkDecisions::matchNoItem).
        'match_no_item' => '%s, to a variant of the main store that has no item yet: open it to decide.',
        'site_heading' => 'A page heading on the website, not something that is sold.',
        'site_status' => 'Not published on the website (%s).',
        // (M66, U146) under a row marked New whose state on the website is not known, or known only from a state that is too old:
        // "Create as new items" will skip it for that (SiteState::doubt(), the question the seed asks last)
        'site_unknown' => 'The warehouse does not know if it is on sale on the website now: open it to decide.',
        'matched_to' => 'Matched to %s',
        'on_hold' => 'On hold: shows as out of stock',
        'empty' => 'Nothing new to show here.',
        'empty_text' => 'The variants this store adds show here, newest first, as soon as the store sends them to the warehouse system. '
            . 'Try a longer period, or All.',
        'empty_search' => 'No variant fits your search.',
        'empty_search_text' => 'Other variants of this period are hidden by it.',
        'seed_note' => '"Create as new items" takes only the rows marked New: when the computer checked them, it found nothing like them. '
            . 'It makes a warehouse item from each, with the variant\'s own name and details, and matches the two. Every other ticked row is '
            . 'skipped and listed afterwards with the reason: no suggestion, a suggested match (also one to a variant of the main store '
            . 'that has no item yet), one the computer could not decide, a page '
            . 'heading, not published on the website, one the warehouse does not know to be on sale on the website now, changed on the '
            . 'website after the check, an item already made from it, a name that an '
            . 'item already has or that two ticked rows share, or a barcode that is already on an item or on another variant. Open a '
            . 'skipped one to decide it.',
        'csv_more' => 'Only the first %s variants are in this file.',
    ];

    /** What a variant of New variants is (Queries::NEW_KINDS): the chip on its row and the word in the CSV. */
    public const NEW_VARIANT_STATE = [
        'new' => 'New',
        'suggested' => 'Suggested match',
        'not_checked' => 'No suggestion',
        'linked' => 'Matched',
        'quarantined' => 'On hold',
        'waiting' => 'Waiting for a second OK',
        'ignored' => 'Ignored',
        'landing' => 'Landing page (not for sale)',
    ];

    /** New variants' filter (Queries::NEW_FILTERS and `all`). "New" is what "Create as new items" takes. */
    public const NEW_VARIANT_FILTER = [
        'unmatched' => 'All not matched',
        'new' => 'New: the computer found nothing like it',
        'suggested' => 'Suggested match',
        'not_checked' => 'No suggestion',
        'all' => 'All',
    ];

    /**
     * Why a variant of New variants has no suggestion (U144): the line under a "No suggestion" row, from what the check on arrival
     * left on its profile (listing_profile.arrival_state and arrival_outcome; NewVariantsController::left()). `off`: the check is
     * not switched on for the row's store and has never looked at it; `before`: it is on, and the variant was there before it;
     * `queued`: it is waiting; the others are the outcomes the check records when it suggests nothing (Matching\ArrivalRules:
     * NO_CLUE and REFUSALS); `other`: it suggested something once and that suggestion is closed.
     */
    public const ARRIVAL_LEFT = [
        'off' => 'The check on arrival is switched off for this store: open it to decide.',
        'before' => 'It was here before the check on arrival, which has not looked at it: open it to decide.',
        'queued' => 'Waiting for the check on arrival.',
        'no_clue' => 'The check on arrival found no barcode and no copied web address for it: open it to decide.',
        'has_history' => 'A person or an earlier computer check has dealt with it, so the check on arrival leaves it: open it to decide.',
        'not_open' => 'It was matched or ignored when the check on arrival looked, so the check left it: open it to decide.',
        'held' => 'It was held back when the check on arrival looked, so the check left it: open it to decide.',
        'in_spot_check' => 'It was in a spot check when the check on arrival looked, so the check left it: open it to decide.',
        'no_title' => 'It has no name, so the check on arrival could not look at it: open it to decide.',
        'other' => 'The check on arrival suggested something for it before, and that suggestion is closed: open it to decide.',
    ];

    /** New variants' action bar, in the owner's words (a "…" means a second step follows). */
    public const NEW_VARIANT_ACTION = [
        'new_item' => 'Create as new items',
        'link' => 'Confirm match',
        'ignore' => 'Ignore…',
    ];

    /** The "done" part of a New variants batch's summary, by action (%s = how many). */
    public const NEW_VARIANT_DONE = [
        'new_item' => '%s new items created and matched',
        'link' => '%s matched',
        'ignore' => '%s ignored',
    ];

    /** What waits for a second OK on a variant of New variants, by the decision's action (`other` for any other). */
    public const NEW_VARIANT_PENDING = [
        'link' => 'A match waits for a matching lead\'s yes.',
        'new_item' => 'A new item waits for a matching lead\'s yes.',
        'ignore' => 'Ignoring it waits for a matching lead\'s yes.',
        'other' => 'A decision waits for a matching lead\'s yes.',
    ];

    /** The spot-check pages (/ui/review/samples and /{id}, plan §6.9, 6.10). The answers on a member's page are SPOT. */
    public const SAMPLE = [
        'none' => 'No spot check yet.',
        'none_text' => 'Ask ' . self::ASK . ' to start one.',
        'name' => 'Spot check',
        'title' => 'Spot check %s',
        'checked' => 'Checked',
        'of' => '%s of %s',
        'result' => 'Result',
        'picked_from' => 'Picked from (strong matches)',
        'started_by' => 'Started by',
        'together' => 'Confirmed together',
        'undone' => '(%s undone)',
        'unusable' => 'This spot check cannot be used (it is smaller than the spot check size on the Approval rules page, or it changed after it was made). Ask ' . self::ASK . ' to start a new one.',
        'passed' => 'All %s are right. The other strong matches can now be confirmed together. Ask ' . self::ASK . ' to run it for you.',
        'failed_one' => 'This spot check failed: 1 of the %s was wrong or changed. The rest cannot be confirmed together. Check them one by one in Strong matches.',
        'failed_many' => 'This spot check failed: %s of the %s were wrong or changed. The rest cannot be confirmed together. Check them one by one in Strong matches.',
        'owner_note' => 'Only %s checks these. Open each one, then say yes if it is right. When all %s are yes, the rest can be confirmed together.',
        'no' => 'No.',
        'product' => 'Website product',
        'suggested' => 'Suggested product',
        'ai' => 'AI',
        'ai_sure' => '%s%% sure',
        'by_on' => '%s, %s',
        'held' => 'Set aside to check by hand',
        'held_one' => '1 still waiting. It is never confirmed with the rest.',
        'held_many' => '%s still waiting. These are never confirmed with the rest.',
        'held_decided_one' => '1 more was decided since.',
        'held_decided_many' => '%s more were decided since.',
        'held_none' => 'None set aside.',
        'why' => 'Why',
        'set_by' => 'Set aside by',
        'now' => 'Now',
        'held_waiting' => 'Waiting for a decision',
        'held_newer' => '(a newer suggestion: still set aside)',
        'held_done' => 'Decided since: %s',
        'held_bulk' => 'Confirmed with the rest by mistake: check it now. To undo, ask ' . self::ASK . '.',
        'held_batch' => 'Matched by a bulk step by mistake: check it now. To undo, ask ' . self::ASK . '.',
        'started' => 'Started by %s on %s, picked at random from %s strong matches.',
        'tech' => 'Technical details (for audit)',
        'seed' => 'Seed',
        'seed_text' => 'picked by the server when the spot check was stored',
        'method' => 'Method',
        'rules' => 'Rules version',
        'conf' => 'AI %s–%s%% sure',
        'override' => 'Override',
        'override_text' => 'may take website products of the failed spot check %s again (newer suggestions only): %s',
        'left_out' => 'Left out',
        'unfit' => 'Why it cannot be used',
        'bulk' => 'Confirmed together',
        'bulk_run' => '%s matched in step %s',
        'bulk_not' => 'not run yet',
    ];

    /** Why a spot check cannot unlock the bulk step (KeySample::fitness codes), for the technical details. */
    public const SAMPLE_FIT = [
        'sample_too_small' => 'fewer matches than the spot check size',
        'draw_not_reproducible' => 'its matches are not what its seed picks',
        'stratum_short' => 'too few matches from one level of how sure the AI was',
    ];

    /** Possible duplicates (/ui/review/duplicates and /{id}, plan §6.11, 6.12). */
    public const DUPS = [
        // The list
        'none' => 'No possible duplicates are waiting.',
        'none_text' => 'When the computer finds pages that may sell the same product, they show here.',
        'total_one' => '1 group to decide.',
        'total_many' => '%s groups to decide, the biggest sellers first.',
        'many_differ' => 'Many are really different products: "What the rules say" lists the reasons against joining them.',
        'start' => 'Start with the first group',
        'keeper' => 'Product (the one we keep)',
        'pages' => 'Pages',
        'sold_365' => 'Sold (1 year)',
        'sold_30' => 'Sold (30 days)',
        'rules' => 'What the rules say',
        'maybe' => 'Maybe different: %s',
        'no_reason' => 'No reason against found: check the live pages',
        'not_checked' => 'Not checked (a page has no details)',
        'waiting' => 'Waiting for a second OK',
        'partly' => 'Partly decided',
        'group' => 'Group %s',
        'recent' => 'Decided recently',
        'recent_text' => 'Open a group to see what was decided, or to undo a join that was wrong.',
        'recent_one' => '1 decided group.',
        'recent_many' => '%s decided groups.',
        'recent_page' => 'Page %s of %s.',
        'recent_line' => '%s pages, %s',
        'recent_items_one' => '1 warehouse product',
        'recent_items_many' => '%s warehouse products',
        'newer' => 'Newer',
        'older' => 'Older',
        'look' => 'You can look. Only a matching lead decides if two pages are the same product.',
        // The list as a board (docs/decisions.md W12.8): the status column, and the decided groups' state and date.
        'state' => 'Where it stands',
        'open_groups' => 'Groups to decide',
        'recent_state' => 'Decided',
        'decided_on' => 'Decided on',
        // One group
        'title' => 'Same product on %s pages?',
        'decided_same' => 'Decided: same product – the pages now share %s',
        'decided_apart' => 'Decided: different products',
        'decided_mixed' => 'Decided: some pages joined, some kept apart',
        'partly_decided' => 'Partly decided.',
        'kind_shared_gtin' => 'Suggested because the pages share a barcode.',
        'kind_sweep' => 'Suggested because the computer found no difference (same brand, kind of product, size, strength and flavour; the names may be worded differently).',
        'kind_names' => 'Suggested because the names match.',
        'joined_note' => 'Joined pages share one warehouse product. On the website they stay separate pages with their own price and reviews until Vape and Go switches to the warehouse system.',
        'skip' => 'Skip to the next group',
        // What the rules say
        'rules_ok' => 'The rules found nothing against joining these pages (same brand, kind of product, strength, size, flavour and words; no different barcodes). '
            . 'They cannot see the box: open the live pages before you join them.',
        'rules_doubt' => 'The rules found reasons these may be different products.',
        'rules_doubt_text' => 'Keep them apart unless the live pages show the same product.',
        'compared' => '"%s" compared with the one we keep, "%s":',
        'not_checked_page' => 'not checked (a page has no details)',
        // The page cards
        'state_keeper' => 'Kept: the others join this one\'s product',
        'state_same' => 'Same warehouse product as the kept one',
        'state_separate' => 'Kept apart',
        'state_waiting' => 'Waiting for a second OK',
        'state_elsewhere' => 'Has an open suggestion in another group or list: decide it there first',
        'state_not_linked' => 'Not matched to a warehouse product',
        'state_doubt' => 'To decide: the rules found differences',
        'state_open' => 'To decide',
        'suggested_keeper' => '(suggested to keep)',
        'page_on' => '%s page (option %s)',
        'open_page' => 'Open its page here',
        'brand' => 'Brand',
        'price' => 'Price',
        'not_known' => 'not known',
        'sold' => 'Sold',
        'sold_line' => '%s in 30 days, %s in a year',
        'from_history' => '(sales data to %s)',
        'from_profile' => '(from the website)',
        'site_stock' => 'Website stock',
        'not_for_sale' => 'not for sale',
        'on' => 'on %s',
        'live_page' => 'Live page',
        'live' => 'Open the live page',
        'no_link' => 'no link',
        'barcodes' => 'Barcodes',
        'none_value' => 'none',
        'product' => 'Warehouse product',
        'counted' => 'stock counted',
        'not_counted' => 'stock not counted yet',
        'free' => '%s free to sell in the warehouse',
        'protected' => 'Website sells warehouse stock only: cannot be joined here',
        'needs_second' => 'Joining needs a second matching lead',
        'also_on' => 'Also on this product (moves with it):',
        'all_attrs' => 'All %s options and details',
        'keep_instead' => 'Keep this one instead',
        // The comparison
        'compare' => 'What the titles and options say',
        'compare_text' => 'Rows in colour differ between the pages; underlined words are not on every page. Check them on the live pages before you join them.',
        'what' => 'What',
        'kept' => '(kept)',
        'differs' => 'Different',
        'partial' => 'Not on every page',
        // Why the computer suggested them
        'sweep' => 'Why the computer thinks they match',
        'sweep_text' => 'Every hard check passed (strength, nicotine type, size, puffs, pack, coil, model numbers, kind of product, colour, flavour, VG/PG), '
            . 'the brand is the same, the prices are close and every word of each name is on the other page. It cannot see the box: check the live pages.',
        'sweep_score' => 'Score %s of 100.',
        'and' => 'and',
        'sweep_score_pair' => 'score %s',
        'sweep_same' => 'the same %s',
        'sweep_unknown' => 'neither page states %s',
        'sweep_prices' => 'prices %s and %s',
        'sweep_close' => 'prices close',
        'sweep_one_page' => 'two options of one product page',
        'sweep_option' => 'option %s',
        // The answers
        'decide' => 'Your answer',
        'keep_line' => 'We keep %s, the warehouse product of "%s".',
        'keep_not_suggested' => '(not the one suggested: you picked it, or nothing was left to decide against it)',
        'each_page' => 'Each page against the one we keep',
        'c_same' => 'Same product',
        'c_apart' => 'Different product',
        'c_later' => 'Not sure yet',
        'confirm' => 'I opened the live pages: the pages I mark as the same product are the same product, whatever the rules say.',
        'join' => 'Same product – join them (both use %s)',
        'join_all' => 'All the same product (all use %s)',
        'apart' => 'Different products – keep apart',
        'apart_all' => 'All different',
        'save' => 'Save my choices',
        'does_join' => 'The other pages move to %s. What the warehouse holds for them (%s) moves there too, and their sales are added there. '
            . 'Nothing changes on the website. A wrong join can be undone.',
        'does_join_tick' => 'The rules found doubt, so tick "I opened the live pages" first.',
        'does_apart' => 'Nothing changes. Each page keeps its own warehouse product and stock. We never suggest them together again.',
        'does_save' => 'Each page gets the answer you chose for it. Pages left on "Not sure yet" stay on the list.',
        'does_later' => 'Nothing is saved. The group stays on the list.',
        'later' => 'Not sure yet: skip it',
        'free_short' => '%s free to sell',
        // Undo a join
        'undo' => 'Joined by mistake?',
        'undo_text' => 'Undo the join for one page: it gets back its own warehouse product, or becomes a new product. '
            . 'Once the product\'s stock has been counted, a second matching lead must give the OK.',
        'undo_back' => 'Undo: give it back its own product %s (%s in stock)',
        'undo_with' => 'with the other pages the join moved:',
        'undo_new' => 'Make it a new product instead',
        'undo_new_units' => 'Make it a new product instead (%s in stock)',
        'undo_new_none' => 'Make it a new product instead (no stock moves: it came with other pages, so its own stock cannot be told apart)',
        'undo_only_new' => 'It becomes a new product (%s in stock): %s was joined into another product since.',
        'undo_only_new_none' => 'It becomes a new product. No stock moves: it came onto %s with other pages, so its own stock cannot be told apart (the next shelf count settles it).',
        'undo_only_new_chain' => 'It becomes a new product. No stock moves: it came onto %s through two joins, so its own stock cannot be told apart (the next shelf count settles it).',
        'undo_button' => 'Undo the join',
    ];

    /** Notices after a decision on possible duplicates (DuplicatesController::NOTICES). %s is the group's name in quotes. */
    public const DUP_NOTICE = [
        'merged' => 'Done: %s is joined.',
        'separate' => 'Done: %s is kept apart. We will not suggest these pages together again.',
        'mixed' => 'Saved: in %s the pages you marked the same are joined, the others are kept apart.',
        'pending' => 'Saved, not live yet: joining %s needs a second matching lead\'s OK (see Second approval).',
        'split' => 'Done: the join is undone. The page is back on its own warehouse product, with the stock that came with it.',
        'split_pending' => 'Saved, not live yet: undoing the join needs a second matching lead\'s OK (see Second approval).',
        'done' => 'No possible duplicates are left to decide.',
        'next' => 'Here is the next group.',
        'the_group' => 'the group',
    ];

    /** A refusal on the duplicates pages, by error code (DecisionService's and the page's own). */
    public const DUP_ERROR = [
        'map_version_conflict' => 'One of these pages changed since you opened this page (someone matched or joined it, or the website renamed it). '
            . 'Nothing was saved: the page shows them as they are now. Check and decide again.',
        'proposal_changed' => 'The suggestions for this group changed since you opened this page. Nothing was saved: check the page and decide again.',
        'pending_second_exists' => 'A decision on one of these pages waits for a second OK. Nothing was saved: approve or cancel it first (Second approval).',
        'rejected_pair' => 'These pages cannot be joined: one of them was marked as a different product before. Nothing was saved.',
        'protected' => 'One of the products is protected (the website sells warehouse stock only): it cannot be joined or split here. Nothing was saved.',
        'counted_meanwhile' => 'One of the products had its stock counted a moment ago, so this needs a second matching lead now. Nothing was saved: decide again.',
        'not_merged' => 'This page was not moved here by a join (or was matched again since): change it on its own page instead. Nothing was saved.',
        'former_merged_elsewhere' => 'The product this page had before was joined into another product since: make it a new product instead. Nothing was saved.',
        'lead_required' => 'Only a matching lead can do this. Nothing was saved.',
        'spot_check_other' => 'One of these pages is in a spot check that %s is checking. A change by anyone else would fail it. Nothing was saved.',
        'idempotency_key_reused' => 'This form was already sent with other choices: reload the page and decide again.',
        'split_chain' => 'This page came onto its product through two joins, so the system cannot tell which join was wrong: make it a new product instead '
            . '(no stock moves; the next shelf count settles it). Nothing was saved.',
        'keeper_changed' => 'The page you chose to keep changed since you opened this page (someone matched or joined it). Nothing was saved: '
            . 'the page shows it as it is now. Check it and decide again.',
        'form_incomplete' => 'This form is incomplete. Nothing was saved. Reload the page and try again.',
        'nothing_chosen' => 'Choose "Same product" or "Different product" for at least one page. Nothing was saved.',
        'nothing_left' => 'Nothing is left to decide in this group.',
        'elsewhere' => '%s has an open suggestion in another group (or list) since you opened this page: decide that one first. Nothing was saved.',
        'confirm_needed' => 'The rules found reasons that %s may be a different product (see "What the rules say"). Nothing was saved: open the live pages, '
            . 'and if they are the same product tick "I opened the live pages" and join them again.',
        'choose' => 'Choose an answer first. Nothing was saved.',
        'reason_long' => 'The note is at most %s characters. Nothing was saved.',
        'other' => '%s Nothing was saved.',
    ];

    /** Find a product (/ui/search, plan §6.17). */
    public const SEARCH = [
        'label' => 'Product name, barcode, or number (CW-000123 or the website option number)',
        'button' => 'Find',
        'hint' => 'Type a product name, scan a barcode, or type a number like CW-000123.',
        'short' => 'Type at least two characters.',
        'items' => 'Warehouse products',
        'items_hint' => 'One per product. It holds the stock.',
        'listings' => 'Website products',
        'listings_hint' => 'Each website\'s own product pages.',
        'no_items' => 'No warehouse product matches. Try fewer words or the barcode.',
        'no_listings' => 'No website product matches.',
        'on_item_page' => 'The website products matched to a warehouse product are on its page.',
        'product' => 'Product',
        'brand' => 'Brand',
        'rule' => 'Stock rule',
        'barcodes' => 'Barcodes',
        'website' => 'Website',
        'matched' => 'Matched?',
        'sold_30' => 'Sold (30 days)',
        'yes_to' => 'Yes, to',
        'not_yet' => 'Not yet',
        'capped' => 'The first %s are shown. Add a word to see fewer.',
        'orders' => 'Orders',
        'orders_hint' => 'The store\'s order number.',
        'order' => 'Order',
        'store' => 'Store',
        'placed' => 'Placed',
        'state' => 'State',
        // A product found by a name it had before someone renamed it (docs/decisions.md IR5).
        'was_called' => 'Was called: %s',
    ];

    /**
     * The product search boxes of the matching pages (docs/decisions.md SX1-SX5; CW\Ui\SearchText): what to type (the
     * placeholders: By item and New variants say "item" and "variant", as the owner does there, U122, U137), what a search found and
     * a way to clear it alone, and what to try when it found nothing. The same words on every page.
     */
    public const FIND = [
        // (short: a placeholder must fit the box; the box's label says it in full)
        'listings' => 'Name, barcode, option or CW number',
        'variants' => 'Variant, barcode, option or CW number',
        'items' => 'Item, barcode or CW number',
        'quick' => 'Variant words, option or barcode',
        'found_one' => '1 found for %s.',
        'found_many' => '%s found for %s.',
        'found_none' => 'Nothing found for %s.',
        'clear' => 'Clear the search',
        'try' => 'Check the spelling, or use fewer words. You can also type a barcode, an option number or a CW number.',
        'try_items' => 'Check the spelling, or use fewer words. You can also type a barcode or a CW number.',
        'any_order' => 'Words can be in any order. "R&M", "R and M" and "RandM" are the same, and so are "20mg" and "20 mg".',
    ];

    /** The product page's matching and stock parts (/ui/items/{id}, plan §6.18; the product card is IM3's). */
    public const ITEM = [
        'merged_into' => 'This product was joined into',
        'merged_into_text' => 'Its website products and stock moved there. What its own orders on the way still need stays here until they ship.',
        'joined_here' => 'Duplicate pages share this warehouse product:',
        'joined_here_text' => 'joined into it. On the website they stay separate pages with their own price and reviews until Vape and Go switches to the warehouse system.',
        'dups' => 'This product was checked for duplicates: see',
        'group' => 'group %s',
        'matching' => 'What the matching knows (from the website)',
        'matching_hint' => 'Read from the website product names. The product card above is what matters for the law and for buying.',
        'rule' => 'Stock rule',
        'made_from' => 'Made from',
        'made_from_line' => '%s product "%s" (option %s)',
        'created' => 'Created',
        'last_counted' => 'Stock last counted',
        'never' => 'never',
        'listings' => 'Website products matched to it',
        'listings_none' => 'No website product is matched to it, and none ever was.',
        'coverage_link' => 'See where it is matched',
        'product' => 'Website product',
        'website' => 'Website',
        'status' => 'Status',
        'now_here' => 'Matched to it now',
        'now_elsewhere' => 'Matched to another product now',
        'now_none' => 'Not matched now',
        'uses' => '1 sale uses',
        'sold_30' => 'Sold (30 days)',
        'sold_365' => 'Sold (1 year)',
        'history' => 'History',
        'h_none' => 'none',
        'h_since' => 'Since %s: %s, %s by %s (%s)',
        'h_period' => '%s – %s: %s, %s by %s (%s)',
        'h_this' => 'this product',
        'stock' => 'Stock',
        'warehouse' => 'Warehouse',
        'not_sellable' => 'not for sale',
        'no_stock' => 'No stock has ever been recorded for this product.',
        'reserved_link' => 'See the orders that hold these units (Stock › Reservations)',
        'movements' => 'Recent movements',
        'no_movements' => 'No stock changes yet.',
        'when' => 'When',
        'which' => 'Stock',
        'change' => 'Change',
        'after' => 'After',
        'what' => 'What',
        'ref' => 'Reference',
        'who' => 'Who',
        'note' => 'Note',
        'by_cw' => 'set up by CW',
        'by_site' => 'the website',
        'minted_from' => 'the website product it was made from',
        // The item page, stock first (docs/decisions.md IV1-IV12; the owner's approved design IT_Item, IT_Phone of 29 Oct 2026).
        'st_selling' => 'Selling',
        'st_not_selling' => 'Not on sale yet',
        'st_merged' => 'Joined into another product',
        'pack_from' => '%s from %s',
        'move_stock' => 'Move stock',
        'order_more' => 'Order more',
        'more_in' => 'Book stock in',
        'more_out' => 'Take stock out',
        'more_adjust' => 'Correct the stock',
        'more_reorder' => 'Reorder settings',
        'on_shelf' => 'On the shelf',
        'held_orders' => 'Held for orders',
        'free' => 'Free to sell',
        'coming' => 'Coming in',
        'weekly' => 'Sells a week',
        'held_paid' => '%s sold, waiting to ship',
        'held_unpaid' => '%s reserved, not paid',
        'free_incoming' => 'includes %s on its way',
        'coming_due' => 'due %s',
        'weekly_less' => 'under 1',
        'lasts_less' => 'lasts under a week',
        'lasts_one' => 'lasts about 1 week',
        'lasts_many' => 'lasts about %s weeks',
        'lasts_year' => 'lasts over a year',
        'each_warehouse' => 'Each warehouse',
        'all_moves' => 'All movements',
        'm_when' => 'When',
        'm_what' => 'What',
        'm_doc' => 'Document',
        'm_units' => 'Units',
        'm_after' => 'After',
        'sells' => 'Where it sells',
        'sells_chip' => '%s · %s',
        'sells_none' => 'No store is set up yet.',
        'tabs' => 'About this product',
        'tab_details' => 'Details',
        'tab_barcodes' => 'Barcodes',
        'tab_packs' => 'Suppliers and packs',
        'tab_stores' => 'Store matching',
        'tab_history' => 'History',
        'edit_details' => 'Edit details',
        'history_none' => 'No change to the product card yet.',
    ];

    /** Where it sells (the item page, docs/decisions.md IV5): one store's state of the item, after the store's name. */
    public const ITEM_SELLS = [
        'on_sale' => 'on sale',
        'matched' => 'matched',
        'not_on_sale' => 'matched, %s',
        'on_hold' => 'on hold',
        'waiting' => 'waiting for a second OK',
        'suggested' => 'suggested',
        'not_linked' => 'not linked',
    ];

    /** A stock movement in the item page's solid cell (docs/decisions.md IV4): short words by kind; MOVEMENT says it in full. */
    public const MOVE_KIND = [
        'reserve' => 'Reserved',
        'release' => 'Freed',
        'expire' => 'Ran out',
        'commit' => 'Sold',
        'commit_release' => 'Sold',
        'adopt' => 'Sold',
        'uncancel' => 'Brought back',
        'cancel' => 'Cancelled',
        'ship' => 'Sent',
        'unship' => 'Sending undone',
        'return' => 'Returned',
        'goods_in' => 'Goods in',
        'supplier_return' => 'To supplier',
        'erp_sale' => 'Sold in ERPNext',
        'adjustment' => 'Correction',
        'count' => 'Count',
        'write_off' => 'Write-off',
        'transfer_out' => 'Moved out',
        'transfer_in' => 'Moved in',
        'trade_sale' => 'Trade sale',
        'trade_buyback' => 'Taken back', // CW-1259
        'stock_out' => 'Stock out',
        'opening' => 'Opening',
        'merge_in' => 'Joined in',
        'merge_out' => 'Joined away',
        'split_in' => 'Came back',
        'split_out' => 'Moved back',
        'incoming' => 'On its way',
        'arrive' => 'Arrived',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Buying: purchase orders, What to buy, suppliers, supplier's products, sales data (plan §6.19-6.30)

    /** The status filter of the purchase orders list (PurchaseOrdersController::STATE_FILTERS keys). */
    public const PO_FILTER = [
        'draft' => 'Drafts',
        'awaiting_approval' => 'Waiting for approval',
        'approved' => 'Confirmed, not sent',
        'sent' => 'Sent',
        'part_received' => 'Part received',
        'received' => 'Received',
        'closed' => 'Closed',
        'cancelled' => 'Cancelled',
    ];

    /** How an order was made (purchase_order.source). */
    public const PO_SOURCE = [
        'manual' => 'By hand',
        'reorder' => 'From Reorder',
        'copy' => 'Copied from another order',
        'amend' => 'A corrected copy of another order',
        'import_file' => 'From a lines file',
        'erp_seed' => 'Brought in from ERPNext',
    ];

    /** Purchase orders list (/ui/purchasing/orders, plan §6.21). */
    public const ORDERS = [
        'how' => 'How an order goes',
        'how_1' => 'A buyer makes a draft and confirms it: it gets its PO number.',
        'how_2' => 'The buyer sends the PDF to the supplier, then records it here.',
        'how_3' => 'A reviewer checks every confirmed order within 7 days.',
        'how_4' => 'Over %s (before VAT), a reviewer must OK the order before it gets a number.',
        'how_4_off' => 'No order needs a reviewer\'s OK before it gets a number: the owner switched that off on the Approval rules page.',
        'how_fix' => 'A confirmed order cannot be changed: cancel it, or press Correct to make a corrected copy.',
        'new' => 'Start a new order',
        'new_text' => 'Choose the supplier. Then add products by scanning or searching.',
        'supplier' => 'Supplier',
        'choose_supplier' => 'Choose a supplier',
        'not_ready' => '%s – %s (you can prepare an order, but not confirm it yet)',
        'not_approved' => 'not approved yet',
        'waiting_ok' => 'waiting for a reviewer\'s OK',
        'no_supplier' => 'There is no supplier yet.',
        'no_supplier_text' => 'Add one first. A reviewer approves it before an order to it can be confirmed.',
        'add_supplier' => 'Add a supplier',
        'show' => 'Show',
        'all_orders' => 'All orders',
        'any_supplier' => 'Any supplier',
        'search' => 'Number, reference or supplier',
        'rejected' => 'Reviewer said not OK',
        'all' => 'Also show cancellation records',
        // Behaviour item 8 (F305): goods-in and the purchasing desk see no drafts unless they ask.
        'drafts' => 'Show drafts too (not ordered yet)',
        'drafts_hidden' => 'Drafts are not shown: they are not ordered yet, so no delivery is coming for them.',
        'drafts_show' => 'Show drafts too',
        'drafts_off' => 'Hide the drafts again',
        'filter' => 'Show',
        'download' => 'Download for Excel (CSV)',
        'none' => 'No purchase orders yet.',
        'none_buyer' => 'Press "New purchase order" to start one.',
        'none_text' => 'When a buyer starts one, it shows here.',
        'none_filter' => 'No order matches these filters.',
        'none_filter_text' => 'Clear the filters to see every order.',
        'clear' => 'Show all orders',
        'total_one' => '1 order, newest first.',
        'total_many' => '%s orders, newest first.',
        'limit' => 'The newest %s are shown. Narrow the filters, or download the list for every order.',
        'order' => 'Order',
        'status' => 'Status and next step',
        'dates' => 'Dates',
        'size' => 'Size',
        'total' => 'Total before VAT',
        'check' => 'Reviewer check',
        'sent' => 'Sent',
        'open' => 'Open',
        'no_number' => 'No number yet (draft)',
        'no_number_yet' => 'No number yet',
        'cancellation' => 'Cancellation record',
        'cancels' => 'Cancels %s',
        'started' => 'Started %s',
        'dated' => 'Dated %s',
        'expected' => 'Delivery %s',
        'products_one' => '1 product',
        'products_many' => '%s products',
        'items' => '%s items',
        'sent_on' => 'Sent %s, %s',
        // The next step of each order (B's list cards)
        'next_draft' => 'Not confirmed yet. Add the products, then confirm it.',
        'next_draft_look' => 'Not ordered yet: do not expect a delivery.',
        'next_awaiting' => 'Over the approval limit: a reviewer must OK it before it gets its PO number.',
        'next_approved' => 'Send the PDF to the supplier, then press "I have sent it".',
        'next_approved_look' => 'Confirmed. The supplier does not have it yet.',
        'next_sent' => 'Waiting for the delivery.',
        'next_part' => 'Part of it came. Waiting for the rest.',
        'next_received' => 'Everything came.',
        'next_closed' => 'Closed: the rest is not expected.',
        'next_cancelled' => 'Cancelled on %s (cancellation record %s).',
        'next_cancelled_draft' => 'Cancelled before it was confirmed. Nothing was ordered.',
        'next_rejected' => 'A reviewer said it is not OK: cancel it or correct it.',
        'next_cancellation' => 'This record cancels %s.',
        // The board (design v4): one group per state, a total row per group
        'board' => 'Orders by status',
        'group_one' => '1 order',
        'group_many' => '%s orders',
        'group_total' => 'Total for %s',
        'col_status' => 'Status',
        'col_supplier' => 'Supplier',
        'col_value' => 'Value',
        'col_units' => 'Units',
        'col_expected' => 'Expected',
        'col_next' => 'Next step',
        'add_row' => '+ New purchase order',
        // The board (the owner's approved design, 29 Oct 2026; docs/decisions.md PV18): the groups, in their order, and the Show menu
        'group_waiting' => 'Waiting for approval',
        'group_on_way' => 'On the way',
        'group_draft' => 'Draft',
        'group_done' => 'Received or closed',
        'group_cancelled' => 'Cancelled',
        'show_open' => 'Open orders',
        'show_all' => 'All orders',
        'show_closed' => 'Closed and cancelled',
        'search_hint' => 'Number or supplier\'s reference',
        'part_of' => '%s of %s received', // the list's pill of a part delivery (RD-B1)
    ];

    /** One purchase order and the draft editor (/ui/purchasing/orders/{id}, plan §6.19, 6.20). */
    public const ORDER = [
        'paper_copy' => 'Print', // a saved order's head (the PurchaseOrder board, DG6); the Reports' too
        'title_draft' => 'New order for %s (draft, no PO number yet)',
        'title_awaiting' => 'Order for %s (no number yet)',
        'title' => '%s – %s',
        'some_supplier' => 'a supplier',
        // Facts
        'facts' => 'The order',
        'supplier' => 'Supplier',
        'status' => 'Status',
        'check' => 'Reviewer check',
        'not_confirmed' => 'Not confirmed yet',
        'order_date' => 'Order date',
        'expected' => 'Expected delivery',
        'ref' => 'Supplier\'s quote reference',
        'note' => 'Note to the supplier',
        'source' => 'How it was made',
        'corrects' => 'It corrects',
        'corrected_by' => 'Corrected by',
        'started' => 'Started',
        'asked' => 'OK asked for',
        'confirmed' => 'Confirmed',
        'sent' => 'Sent',
        'sent_line' => '%s by %s (%s)',
        'sent_to' => 'to %s',
        'closed' => 'Closed',
        'cancelled' => 'Cancelled',
        'by' => '%s by %s',
        'with_reason' => '%s: %s',
        'cancel_record' => 'Cancellation record %s',
        'cancel_waiting' => 'A cancellation waits for a reviewer\'s OK',
        'cancel_pdf' => 'Cancellation PDF',
        'cancel_pdf_items' => 'Cancellation PDF – items only, no prices',
        // The saved order's action bar (docs/decisions.md PV): the next papers' ways in
        'receive' => 'Receive the goods',
        'record_invoice' => 'Record its invoice',
        'a_draft' => 'a draft',
        // Totals and downloads
        'totals' => 'Totals',
        'products' => 'Products',
        'products_line' => '%s products, %s items',
        'products_line_one' => '%s product, %s items',
        'delivered_line' => '%s delivered',
        'net' => 'Total before VAT',
        'vat_line' => 'VAT %s (%s)',
        'gross' => 'Total with VAT',
        'pdf' => 'PDF to send',
        // A confirmed order whose company details are not confirmed yet: its PDF says DO NOT SEND (not one "to send").
        'pdf_hold' => 'Order PDF (says DO NOT SEND for now)',
        'pdf_draft' => 'Draft PDF (to check, not to send)',
        // The same PDF without prices, right after it under More (the owner, 18 Nov 2026: "no amount details, no VAT details, nothing"; PL4).
        'pdf_items' => 'PDF to send – items only, no prices',
        'pdf_items_hold' => 'Order PDF – items only, no prices (says DO NOT SEND for now)',
        'pdf_items_draft' => 'Draft PDF – items only, no prices (to check, not to send)',
        'xlsx' => 'Lines for Excel',
        'csv' => 'Lines (CSV)',
        'record' => 'Record and check history',
        // Notes at the top
        'draft_look' => 'This order is a draft that %s started: it is not ordered yet.',
        'rejected' => 'A reviewer said this order is not right: "%s" (%s, %s). The order is still live.',
        'rejected_next' => 'Next: cancel it, or correct it to make a new copy.',
        'company_not_confirmed' => 'Do not send this order yet: our company details are not confirmed, so the PDF says DO NOT SEND. A reviewer must confirm them first.',
        'company_before' => 'This order was confirmed before our company details were: its PDF still says DO NOT SEND. Press Correct to make a copy with the confirmed details.',
        'company_rejected' => 'This order was confirmed with company details a reviewer said are wrong: its PDF says DO NOT SEND. Cancel it or correct it.',
        'company_see' => 'See the company details',
        'company_fix' => 'Fill in and confirm the company details',
        // The reviewer's box
        'approval_title' => 'Needs your OK: over the approval limit',
        'approval_text' => 'This order is %s before VAT (the limit is %s). Nothing is ordered until you say yes. Decide by %s.',
        'review_title' => 'Reviewer check',
        'review_text' => 'The buyer confirmed this order. Is it right? Check by %s.',
        'review_cancel_text' => 'This cancellation record (%s) is final. Is it right? Check by %s.',
        'late' => 'Late',
        'ok_approval' => 'Yes, give it a PO number',
        'ok_review' => 'Yes, it is OK',
        'not_ok' => 'No – say why',
        'does_ok_approval' => 'It gets its PO number now, in the buyer\'s name. Then the buyer sends it.',
        'does_not_ok_approval' => 'The order is cancelled. Nothing is ordered.',
        'does_ok_review' => 'The check is closed. Nothing else changes.',
        'does_not_ok_review' => 'Your "not OK" is recorded. It does not cancel the order (it may already be with the supplier): the buyer cancels or corrects it.',
        'does_not_ok_cancel' => 'Your "not OK" is recorded. A cancellation is never undone: if the order was right, its buyer copies it into a new order.',
        'note_optional' => 'Note (optional)',
        'why_not_ok' => 'Why it is not OK (required)',
        'waiting_reviewer' => 'Waiting for a reviewer.',
        // What you can do
        'next' => 'What you can do',
        'confirm_draft' => 'Confirm order – gives it a PO number',
        'confirm_does' => 'It gets its PO number and is locked. Then send it to the supplier.',
        'confirm_over_does' => 'It goes to a reviewer first. It gets its PO number when the reviewer says yes.',
        'withdraw' => 'Cancel my request',
        'withdraw_does' => 'The order becomes a draft again, so you can change it.',
        'send' => 'I have sent it…',
        'send_again_open' => 'Record another sending…',
        'send_title' => 'Record that you sent it',
        'send_to' => 'Sent to',
        'send_stop' => 'Stop: this PDF says DO NOT SEND.',
        'send_anyway' => 'I sent it anyway – record it',
        'send_better' => 'Better: confirm the company details, then press Correct to get a right PDF.',
        'cancel' => 'Cancel…',
        'cancel_title' => 'Cancel this order',
        'cancel_why' => 'Why cancel it?',
        // Behaviour item 6 (F278): no reason is chosen for the person; the lists start empty and a choice is required.
        'choose_reason' => '— choose a reason —',
        'cancel_note' => 'Note (needed for "Other")',
        'cancel_button' => 'Cancel the order',
        'cancel_does' => 'The order is cancelled: tell the supplier. A cancellation record is saved, and a reviewer checks it like an order.',
        'cancel_draft_does' => 'The draft is cancelled. Nothing was ordered.',
        'cancel_request_does' => 'Your request is cancelled and so is the order. Nothing was ordered.',
        'correct' => 'Correct…',
        'correct_title' => 'Correct this order',
        'correct_why' => 'Why correct it?',
        'correct_button' => 'Correct: cancel it and make a corrected copy',
        'correct_does' => 'The order is cancelled and copied into a new draft. Change the draft, confirm it and send it instead (its PDF says which order it corrects).',
        'copy' => 'Copy: start a new order with the same products',
        'copy_does' => 'Makes a new draft with the same products. This order does not change.',
        'close' => 'Close…',
        'close_title' => 'Close: stop waiting for the rest',
        'close_why' => 'Why the rest is not coming (required)',
        'close_button' => 'Close the order',
        'close_does' => 'What came stays as it is. The rest is no longer expected.',
        'rules' => 'A confirmed order cannot be edited.',
        'rules_cancel' => 'Cancel: the order is cancelled (tell the supplier).',
        'rules_correct' => 'Correct: cancel it and make a corrected copy to send instead.',
        'rules_copy' => 'Copy: start a new order with the same products.',
        'rules_close' => 'After a part delivery, use Close instead of Cancel.',
        // The products
        'lines' => 'Products',
        'no_lines' => 'No products yet.',
        'line' => 'Line %s',
        'product' => 'Product',
        'their_code' => 'Their code',
        'pack' => 'Pack',
        'packs' => 'Packs',
        'items' => 'Items',
        'delivered' => 'Delivered',
        'per_pack' => '£ per pack',
        'vat' => 'VAT',
        'total' => '£ total',
        'line_note' => 'Note to the supplier',
        'charge' => 'Charge',
        'in_stock' => 'In stock',
        'ordered' => 'Already ordered',
        'last_price' => 'Last price',
        'last_order' => 'on the last order %s',
        'replaced' => 'Joined into another product: replace the line',
        'switched_off' => 'No longer bought from this supplier',
        // Files and history
        'files' => 'Files',
        'no_files' => 'No copy saved yet. A copy of the PDF is saved when you record that you sent it.',
        'no_files_draft' => 'No files.',
        'file_sent' => 'Sent copy',
        'file_other' => 'File',
        'file_line' => '%s, %s',
        'history' => 'Checks and OKs',
        'no_history' => 'Nothing was asked for yet.',
        'about_cancel' => 'About the cancellation record %s.',
        // The saved order as the approved PurchaseOrder.dc.html draws it (RD-B4): the line under the title, the paper, Related and History
        'fact_ordered' => '%s · ordered %s by %s',
        'fact_started' => '%s · started %s by %s',
        'deliver_to' => 'Deliver to',
        'deliver_tbc' => 'To be confirmed (Company details)',
        'expected_short' => 'Expected',
        'terms' => 'Payment terms',
        'their_ref' => 'Their reference',
        'note_title' => 'Note to supplier',
        'col_item' => 'Item',
        'col_ordered' => 'Ordered',
        'col_received' => 'Received',
        'col_cost' => 'Unit cost',
        'col_line_total' => 'Line total',
        'packs_of' => '%s × %s',
        'per' => 'per %s',
        // A draft's paper (one look, docs/decisions.md LP4): under the packs box, worked out again as typed (app.js fills the three in order).
        'packs_units' => '%s × %s = %s',
        'vat_code' => 'VAT %s', // the item's line on a draft's paper (LP4): the code app.js says again when the line's item changes
        'to_come_pill' => '%s to come',
        'related' => 'Related',
        'no_related' => 'Nothing yet.',
        'rel_received' => 'Goods received',
        'rel_invoices' => 'Purchase invoices',
        'rel_corrects' => 'It corrects %s',
        'rel_corrected_by' => 'Corrected by %s',
        'history_title' => 'History',
        'no_events' => 'Nothing happened to it yet.',
        'ev_started' => 'Started by %s',
        'ev_changed' => 'Changed by %s', // the order's one History (LP10): a person who changed it while it was a draft (DA2)
        'ev_asked' => 'OK asked for by %s',
        'ev_confirmed' => 'Confirmed by %s',
        'ev_sent' => 'Sent by %s (%s)',
        'ev_closed' => 'Closed by %s: %s',
        'ev_cancelled' => 'Cancelled by %s: %s',
        'ev_cancelled_record' => 'Cancelled: %s (cancellation record %s)',
        // The draft editor
        'order' => 'The order',
        'supplier_fixed' => 'The supplier can change only while the order has no products.',
        'note_label' => 'Note to the supplier (printed on the order)',
        'add' => 'Add a product',
        'scan' => 'Scan or type a product, then press Enter',
        'scan_hint' => 'A barcode, their product code, a CW number or words of the name. Enter also saves the table. Scanning the same product again adds one more pack.',
        'packs_label' => 'Packs',
        'add_button' => 'Add',
        'choose' => 'Which product is "%s"?',
        'choice_set_up' => 'Set up with this supplier: their code %s, %s',
        'choice_no_code' => 'no code',
        'choice_new' => 'Not set up with this supplier yet',
        'packs_zero' => 'Packs 0 removes a line.',
        'no_si' => 'For a product not set up with this supplier, type how many single items one pack holds. Tick "Remember" to keep that pack for next time.',
        'items_per_pack' => 'Items per pack',
        'remember' => 'Remember this pack for this supplier next time',
        'too_many' => 'This order is too long to edit on screen (about %s lines fit). To change its products, download the lines for Excel, change them, '
            . 'and import them with "Replace every line". The order details, a scan and a charge still work here.',
        'charge_open' => 'Add a charge (delivery …)',
        'charge_what' => 'What it is',
        'charge_amount' => 'Amount in £, before VAT',
        'charge_vat' => 'VAT',
        'charge_vat_default' => 'The supplier\'s usual VAT',
        'save' => 'Save draft',
        'confirm_note' => 'Confirming saves your changes, gives the order its PO number and locks it. Next: download the PDF and send it to the supplier.',
        'confirm_note_limit' => 'If your changes take it over %s before VAT, it goes to a reviewer first instead.',
        // The reverse (R2 review): the button is drawn for the SAVED total; typed changes can bring it under the limit.
        'confirm_note_under' => 'If your changes bring it to %s or less before VAT, it gets its PO number at once instead (no reviewer first).',
        'limit_note' => 'Over %s (before VAT): a reviewer must OK it before it gets a PO number. Up to %s: it gets a number at once, and a reviewer checks it within 7 days.',
        'file_title' => 'Change many products with Excel',
        'file_easy' => 'Easiest: press "%s", change the packs or prices in Excel, then import the same file.',
        'file_all_or_nothing' => 'If any row has a mistake, nothing is changed and the rows to fix are listed.',
        'file_columns' => 'Keep the column names as they are:',
        'file_label' => 'Lines file (CSV or Excel, up to %s MB and %s lines)',
        'mode' => 'What to do with the file',
        'mode_append' => 'Add to the products (packs add up for the same product)',
        'mode_replace' => 'Replace every line',
        'import' => 'Import',
        'import_failed' => 'The file was not imported',
        'download_xlsx' => 'Download the lines (Excel)',
        'cancel_draft' => 'Cancel the draft…',
        'cancel_draft_title' => 'Cancel this draft',
        'cancel_draft_button' => 'Cancel the draft',
        // --- Pack PO (docs/decisions.md PO7-PO11): the review fixes of the order screens.
        // The orders' "OK first" switched off on the Approval rules page (review finding 1).
        'limit_note_off' => 'No order needs a reviewer\'s OK before it gets its PO number: that is switched off on the Approval rules page.',
        // A delivery charge has its own remove box (review finding 8).
        'charge_remove' => 'Remove this charge',
        // "Reopen order" on a closed order (review finding 2).
        'reopen' => 'Reopen…',
        'reopen_title' => 'Reopen: the rest is coming after all',
        'reopen_does' => 'The order waits for the rest again. What came stays as it is. You can close it again later.',
        'reopen_why' => 'Why the rest is expected again (required)',
        'reopen_button' => 'Reopen the order',
        // --- end of pack PO
    ];

    /** Notices after a click on a purchase order (PurchaseOrdersController::NOTICES). %s: the PO number or the limit. */
    public const PO_NOTICE = [
        'created' => 'Draft order started. Scan or search to add products, then press "Confirm order".',
        'saved' => 'Saved: your changes to the draft.',
        'added' => 'Added, and every change in the table saved.',
        'incremented' => 'One more pack added to the line that was there, and every change in the table saved.',
        'imported' => 'Done: the products were imported from the file.',
        'approved' => 'Order confirmed: %s. Next: 1) download the PDF, 2) e-mail it to the supplier, 3) press "I have sent it". A reviewer checks the order within 7 days.',
        'submitted' => 'This order is over %s, so it waits for a reviewer\'s OK. Nothing is ordered until then.',
        'sent' => 'Recorded: you sent it.',
        'sent_archived' => 'Recorded: you sent it. A copy of the PDF as sent is kept below.',
        'sent_unarchived' => 'Recorded: you sent it. No copy of the PDF was kept: this server has no file store.',
        'cancelled' => 'Cancelled. Nothing was ordered.',
        'cancelled_posted' => 'Cancelled. Tell the supplier. The cancellation is saved as record %s, and a reviewer checks it like an order.',
        'amended' => 'The order was cancelled and copied into this new draft. Change it, confirm it and send it instead (its PDF says which order it corrects).',
        'copied' => 'Done: this new draft is copied from the order. Check it, then confirm it.',
        'closed' => 'Closed: the rest is no longer expected.',
        'withdrawn' => 'Request cancelled: the order is a draft again.',
        'reopened' => 'Reopened: the rest of the order is expected again.', // pack PO (PO8)
        // Pack PO (PO1-PO6): select or add new.
        'supplier_added' => 'New supplier added. Add the products now; the order can be confirmed once the supplier is approved.',
        'item_added' => 'The new item was made and added to the order.',
        'removed' => 'Removed from the order.', // PO on one page (PX4): a row's remove
        'supplier_changed' => 'Saved: the supplier is changed. The lines stayed; their prices are the new supplier\'s where it has them.', // KG30
        'approved_review' => 'Saved: you said OK.',
        'approved_posted' => 'Done: the order has its PO number now, in the buyer\'s name.',
        'rejected_recorded' => 'Saved: you said not OK. The buyer will cancel or correct the order.',
        'rejected_approval' => 'Done: the order is cancelled. Nothing was ordered.',
        'rejected_reversal' => 'Saved: your "not OK" is recorded. A cancellation is never undone: if the order was right, its buyer copies it into a new order.',
    ];

    /**
     * A refusal on the buying pages, by error code (the services' messages stay the API's). %s as each text says. A code
     * without words shows the service's message, then "Nothing was saved." (other).
     */
    /** What is wrong with one line of an order, by the field PurchaseOrders names (BUY_ERROR line_field). */
    public const LINE_FIELD = [
        'pack_price' => 'the price per pack must be an amount in £ like 12.50 (at most 4 decimals, and at most %s a pack).',
        'packs' => 'the number of packs must be a whole number, and not more items than one line may hold.',
        'units_per_pack' => 'the items per pack differ from how this supplier sells it. Check "Items per pack".',
        'vat_code' => 'choose a VAT code from the list.',
        'description' => 'say what the charge is for (delivery, for example), in fewer words if it is long.',
        'supplier_item_id' => 'this product is not set up with this supplier, or is switched off there. Remove the line, or set it up again.',
        'sku_id' => 'this product is not the one set up with this supplier. Remove the line and add it again.',
        'item' => 'this product is not in CW any more (it was joined into another). Remove the line and add it again.', // a grid's new line (KG4)
    ];

    public const BUY_ERROR = [
        'fold_behind' => 'CW\'s own record of the shops\' sales is still being worked out, so the sales cannot be worked out yet. Try again in a few minutes.', // CW-1211 (G3)
        'other' => '%s Nothing was saved.',
        'version_conflict' => 'Not saved: someone changed this while you had it open. Here it is as it is now: make your change again.',
        'version_conflict_settings' => 'Not saved: someone changed these settings while you had them open. Here they are now: make your change again.',
        'scan_pending' => 'The scan box still holds "%s": press Add, or clear it, then confirm again. Nothing was saved.',
        'not_found' => 'No product found for "%s". Try fewer words or the barcode. Your other changes are saved.',
        'import_refused_one' => 'Nothing was imported: the file has 1 problem. Correct it and import the whole file again.',
        'import_refused' => 'Nothing was imported: the file has %s problems. Correct them and import the whole file again.',
        'no_file' => 'Choose a file to import. Nothing was imported.',
        'no_file_upload' => 'Choose a file to upload. Nothing was saved.',
        'too_large' => 'The file is too big (over %s MB). Nothing was saved. Use a smaller file.',
        // An .xlsx file that is small but holds a sheet too big to open (XlsxReader's own too_large).
        'too_large_inside' => 'This spreadsheet holds too much to open, although the file is small. Nothing was saved. Copy only the order lines into a new file, '
            . 'or save it as CSV, and import that.',
        // A line of the order editor or its lines file refused, by field (PurchaseOrders: bad_line, detail.field).
        'line_field' => 'Line %s: %s Nothing was saved.',
        // What to buy: the form arrived with fewer lines than it sent (PHP drops fields past its limit).
        'reorder_truncated' => 'The list was too long to send in one go, so nothing was ordered. Narrow the list (choose a brand or a supplier) and try again.',
        'upload_failed' => 'The file did not arrive completely. Nothing was saved: try again.',
        'choose_supplier' => 'Choose the supplier first. Nothing was saved.',
        'choose_kind' => 'Choose what the file is proof of. Nothing was saved.',
        'supplier_not_active' => 'Not confirmed: the supplier is not approved yet. A reviewer must approve the supplier first. Your changes are not saved.',
        'import_route_not_approved' => 'Not confirmed: a reviewer must first approve how duty stamps are put on goods from this supplier. Your changes are not saved.',
        'supplier_inactive' => 'Not saved: we stopped ordering from this supplier. Choose another supplier, or ask a buyer to start ordering from it again.',
        'supplier_has_lines' => 'Not saved: the supplier can change only while the order has no products. Remove them first, or start a new order.',
        'item_blocked' => 'Not confirmed: a product on this order is blocked by its product card (see the warnings above). Remove it, or ask for its card to be corrected.',
        'merged_item' => 'Not saved: a product on this order was joined into another product. Replace the line with the product it was joined into.',
        'not_draft' => 'Nothing was changed: this order is not a draft any more (someone confirmed or cancelled it meanwhile).',
        'not_sendable' => 'Nothing was recorded: only a confirmed order is sent.',
        'send_warnings' => 'Nothing was recorded: this PDF says DO NOT SEND. Tick "I sent it anyway – record it" if you sent it all the same.',
        'bad_reason' => 'Choose why from the list. Nothing was changed.',
        'note_required' => 'Write why in the note. Nothing was changed.',
        'reason_required' => 'Write why the rest is not coming (3 to 500 characters). Nothing was changed.',
        'not_cancellable' => 'Nothing was changed: this order cannot be cancelled now (it is a cancellation itself, or it is cancelled already).',
        'not_amendable' => 'Nothing was changed: only a confirmed order is corrected. A draft is simply edited.',
        'not_closable' => 'Nothing was changed: only a partly delivered order is closed. Cancel one that has had nothing delivered.',
        'not_withdrawable' => 'Nothing was changed: this order does not wait for a reviewer\'s OK.',
        // Pack PO (PO8): "Reopen order".
        'not_reopenable' => 'Nothing was changed: only a closed order is reopened.',
        'reopen_reason_required' => 'Write why the rest is expected again (3 to 500 characters). Nothing was changed.',
        'awaiting_approval' => 'Nothing was changed: this order waits for a reviewer\'s OK. Only the person who asked can cancel the request.',
        'po_has_receipts' => 'Nothing was changed: some of this order was delivered already. Use Close instead.',
        'too_many_lines' => 'Not saved: an order has at most %s products. Split it into two orders.',
        'role_not_allowed' => 'Only Buyers and Purchasing managers can do this. Nothing was changed.',
        'admin_cannot_post' => 'Admin cannot make or change orders. Nothing was changed.',
        'nothing_picked' => 'Nothing was ordered: no line is ticked. Tick the products you want to buy (lines already on a draft are not ticked), then press "Create draft orders" again.',
        'nothing_ordered' => 'No draft order was made: %s.',
        'bad_pick' => 'Packs must be a whole number (0 leaves the line out). Nothing was ordered.',
        'rebuild_on_server' => 'Too many products to work this out here (%s matched products). It is worked out again each time new sales are loaded. If it looks old, ask '
            . self::ASK . '. The list uses the last result.',
        'build_running' => 'Sales are being worked out right now. Wait a minute, then reload the page.',
        'anomaly_ended' => 'Nothing was changed: these days are used again already.',
        'supplier_pending' => 'Nothing was changed: this supplier waits for a reviewer\'s OK. Cancel your request first to change it.',
        'supplier_incomplete' => 'Nothing was sent. Please fill in these first: %s. Press "Change the details" to add them.',
        'duplicate_code' => 'Not saved: another supplier has this short code. Choose another one, or leave it empty.',
        'duplicate_pack' => 'Not saved: this product is already set up with this supplier in that pack size. Change the one that is there instead.',
        'task_closed' => 'This was decided meanwhile. Nothing was changed.',
        'not_pending' => 'Nothing was changed: this supplier is not waiting for a reviewer\'s OK any more.',
        'not_requester' => 'Only the person who asked can cancel this request. Nothing was changed.',
        'file_store_unconfigured' => 'Files cannot be kept on this server yet. Nothing was saved. Tell ' . self::ASK . '.',
        'unknown_purchase_order' => 'We cannot find this purchase order. The link may be old or wrong.',
        'unknown_supplier' => 'We cannot find this supplier. The link may be old or wrong.',
        'unknown_supplier_item' => 'We cannot find this supplier\'s product. The link may be old or wrong.',
        'unknown_channel' => 'There is no sales data for that website.',
        'not_alone' => 'Nothing was changed: this supplier was not made usable by one person alone.',
        'alone_checked' => 'Nothing was changed: a reviewer checked this supplier already.',
        'own_supplier' => 'You made or changed this supplier, so another reviewer must decide. Nothing was changed.',
        'admin_cannot_review' => 'Admin cannot check or approve work. Nothing was changed.',
    ];

    /** The warnings on a draft and on the send box (PurchaseOrders::warnings / sendWarnings, translated by Ui\PoWarnings). */
    public const PO_WARN = [
        'supplier_not_approved' => 'You can prepare this order, but you cannot confirm it until a reviewer approves %s.',
        'supplier_stopped' => 'We stopped ordering from %s. This order cannot be confirmed.',
        'route' => 'You cannot confirm this order until a reviewer approves how duty stamps are put on goods from %s.',
        'route_change' => 'A change to how duty stamps are put on goods from %s waits for a reviewer. You cannot confirm this order until then.',
        'dd_due' => 'The background check of %s was due on %s. Check the supplier again (on its page).',
        'below_minimum' => 'The total before VAT, %s, is below the smallest order %s takes (%s).',
        'no_price' => 'Line %s (%s) has no price. Type the price per pack, or the PDF shows £0.00.',
        'merged' => 'Line %s (%s) was joined into %s. Replace the line: the order cannot be saved or confirmed with it.',
        'switched_off' => 'Line %s (%s): we no longer buy it from this supplier. Remove the line, or start buying it here again.',
        'blocked' => 'Line %s (%s) is blocked by its product card (%s). The order cannot be confirmed with it.',
        'card_warning' => 'Line %s (%s): its product card, not confirmed yet, says %s. Check it before you order (once confirmed, it blocks the product).',
        'card_warning_changed' => 'Line %s (%s): its product card, changed since it was confirmed, says %s. Check it before you order (once confirmed, it blocks the product).',
        'discontinued' => 'Line %s (%s) is marked "not sold any more" on its product card.',
        'send_rejected' => 'A reviewer said this order is not right: cancel it or correct it rather than send it.',
        'send_company' => 'Our company details were not confirmed when this order was confirmed, so its PDF says DO NOT SEND.',
        'send_company_rejected' => 'This order carries company details a reviewer said are wrong, so its PDF says DO NOT SEND: cancel it or correct it rather than send it.',
        // A row of a lines file (PoLinesFile): "Row 3 (packs): ..."
        'row' => 'Row %s (%s): %s',
        'row_no_product' => 'Row %s: no product given. Fill in the CW number (%s), their product code (%s) or the barcode (%s).',
        'row_plain' => 'Row %s: %s',
    ];

    /**
     * Pack PO (the owner, 15 Oct 2026: "In purchase order view: select or add new option"; docs/decisions.md PO1-PO6): wherever an order
     * chooses a supplier or a product, choose one that is there or add a new one without leaving the order.
     */
    public const PO_ADD = [
        // PO on one page (docs/decisions.md PX5): the last line of the supplier's dropdown, and its small form (pack PO, PO1-PO2)
        'new_supplier' => '+ Add new supplier',
        'supplier_name' => 'Supplier name',
        'supplier_email' => 'E-mail',
        'supplier_phone' => 'Phone',
        'supplier_button' => 'Add supplier',
        // The last line of the product's dropdown, and its small form (pack PO, PO4)
        'new_item' => '+ Add new item',
        'item_name' => 'Item name',
        'item_brand' => 'Brand',
        'item_barcode' => 'Barcode',
        'item_code' => 'Their product code',
        'item_upp' => 'Items in one pack',
        'item_price' => '£ per pack, before VAT',
        'item_packs' => 'Packs',
        'item_button' => 'Add item',
        // The one line a person who may not add one sees instead (Words::askToAdd: the first job that may)
        'ask' => 'Ask %s to add it.',
        // A new item refused by Pack B's rules: the item that is there is offered
        'same_title' => 'An item with this name is in the system already',
        'same_text' => 'Add the one that is there, or tick the box if yours is a different item.',
        'same_use' => 'Add this one',
        'same_anyway' => 'It is a different item: make a new one',
        'barcode_other' => 'This barcode belongs to %s.',
        'barcode_use' => 'Add that item instead',
        'bad_number' => 'Not saved: "%s" must be a whole number of at least 1. Nothing was saved.',
        'needs_link' => 'Open the supplier',
    ];

    /** The purchase order on one page (/ui/purchasing/orders/new and a draft's page; docs/decisions.md PX1-PX9). */
    public const PO_ONE = [
        'title' => 'New purchase order',
        'supplier_hint' => 'Type the supplier',
        'supplier_option' => '%s (%s)',
        'suppliers' => 'Suppliers',
        'product_box' => 'Scan or search a product',
        'products' => 'Products',
        'loading' => 'Looking…',
        'failed' => 'The list could not be loaded. Type the product, then press Add.',
        'none' => 'Nothing found for "%s".',
        'set_up' => 'their code %s, %s',
        'not_set_up' => 'not set up with this supplier yet',
        'need_supplier' => 'Choose the supplier first. Nothing was saved.',
        'need_product' => 'Scan or choose a product first. Nothing was saved.',
        'not_approved' => '%s is not approved yet: you can save this order, not confirm it.',
        'waiting' => '%s waits for a reviewer\'s OK: you can save this order, not confirm it.',
        // The board of products (monday.com's board: rows edited in place, a remove on each, "+ Add product" as its last row)
        'add_product' => '+ Add product',
        'remove_col' => 'Remove',
        'remove' => 'Remove line %s',
        // The summary
        'summary' => 'Order total',
        'delivery' => 'Delivery £',
        'delivery_line' => 'Delivery',
        'save' => 'Save',
        'confirm' => 'Confirm order',
        // "Cancel draft" (the owner, 26 Oct 2026, PX11): a saved draft's small plain button and its one step
        'cancel' => 'Cancel draft',
        'cancel_note' => 'Note',
    ];

    /**
     * The supplier invoice on ONE page (the owner, 29 Oct 2026: "keep always user experience much good" and "professional: refer Zoho
     * Inventory"; docs/decisions.md PV): the header in two columns, the lines with their headings, the totals, the bar at the bottom.
     */
    public const PI_ONE = [
        'title' => 'New supplier invoice',
        'supplier_hint' => 'Type the supplier',
        'suppliers' => 'Suppliers',
        'number' => 'Supplier\'s invoice number',
        'date' => 'Invoice date',
        'due' => 'Due date',
        'from' => 'From',
        'from_none' => 'Nothing: the lines by hand',
        'from_deliveries' => 'Deliveries not invoiced yet',
        'from_orders' => 'Open orders',
        'from_delivery' => '%s · %s · %s · %s items to invoice',
        'from_order' => '%s · %s · %s',
        'fill' => 'Fill the lines',
        'lines' => 'Lines',
        'item' => 'Item',
        'qty' => 'Qty',
        'price' => 'Price',
        'amount' => 'Amount',
        'add_line' => '+ Add line',
        'item_box' => 'Scan or search an item',
        'items' => 'Items',
        'loading' => 'Looking…',
        'failed' => 'The list could not be loaded. Type the item, then press Add.',
        'packs' => 'Qty',
        'pack_price' => 'Price £',
        'add' => 'Add',
        'add_charge' => '+ Add delivery, duty or other charge',
        'charge_kind' => 'Kind',
        'charge_amount' => 'Amount £',
        'charge_words' => 'What it is for',
        'charge_button' => 'Add the charge',
        'remove' => 'Remove line %s',
        'remove_col' => 'Remove',
        'line_n' => 'Line %s',
        'paper_net' => 'Total without VAT on the paper',
        'paper_vat' => 'VAT on the paper',
        // The VAT worked out from the lines at the supplier's VAT code (the owner, 19 Nov 2026: the invoice's VAT was not shown).
        'lines_vat' => 'VAT %s (%s%%)',
        'notes' => 'Notes',
        'file' => 'Invoice file',
        'file_kind' => 'What the file is',
        'files' => 'Files kept with it',
        'draft' => 'Save as draft',
        'final' => 'Save and make final',
        'choose' => 'Several items have "%s" in them. Choose one:',
        'choose_this' => 'Add this one',
        // The Codex review of 6418b15 (findings 1 and 3)
        'not_final' => 'Saved as a draft, not made final: %s',
        'form_again' => 'This form was sent before and the draft may have changed since. Check the draft below, then press "Save and make final" again.',
        'terms_hint' => 'From the supplier\'s terms: %s days.',
        'add_row' => '+ New supplier invoice',
        'too_many' => 'This invoice has too many lines to change them on this page: they are shown as they are. You can still add lines, type the totals and make it final.',
    ];

    /**
     * The shared pieces of a document's page (docs/decisions.md PV; reused by the purchase order, the supplier invoice and, later, the sales
     * invoice): the totals block, the bar at the bottom, the action bar at the top, the supplier's block.
     */
    public const DOC = [
        'leave' => 'Leave without saving',
        // Said before another form leaves an order's or an invoice's page while it holds typed values (docs/decisions.md CV14, GV11).
        'unsaved' => 'You have changes on this page that are not saved. They are lost if you go on: save them first, or press the same button again to go on '
            . 'without them.',
        'sub_total' => 'Sub total',
        'total' => 'Total',
        'actions' => 'What you can do',
        'totals' => 'Totals',
        'party' => 'Supplier',
        'facts' => 'Details',
        'credited' => 'Credited',
        'balance' => 'Balance',
        'more' => 'More',
        // The saved order's progress strip and the invoice's differences panel (the approved design, docs/decisions.md PV19)
        'ordered' => 'Ordered',
        'received' => 'Received',
        'invoiced' => 'Invoiced',
        'expected' => 'Expected',
        'of' => '%s of %s',
        'to_come' => '%s still to come',
        'all_in' => 'All in',
        'diff_one' => '1 line differs from what was ordered and received',
        'diff_many' => '%s lines differ from what was ordered and received',
        'diff_total' => 'Difference %s',
        'item' => 'Item',
        'price_order' => 'Order price',
        'price_invoice' => 'Invoice price',
        'difference' => 'Difference',
        'from_delivery' => 'from the delivery',
        'for' => 'For',
        'entered' => 'Entered by',
        'no_credits' => 'No credit notes',
        'progress' => 'Progress',
        // The differences panel says what the match counts (the Codex review of 9ce3515, M1; PV24)
        'credited_units' => '%s credited',
        'left_to_bill' => '%s left to bill',
        'arriving' => 'On its way',
        'delivery_cancelled' => 'Delivery cancelled',
        // The order's strip never says "X of Y" with X over Y (the Chrome check of 8f6fbb7, PV28)
        'more_than_ordered' => '%s (%s more than ordered)',
        'more_than_received' => '%s (%s more than received)',
    ];

    /**
     * The lines of a document as a standard grid (the owner, 6 Nov 2026: "need to standard feel, need also key shortcut: item new and delete,
     * field switching"; docs/decisions.md KG): the order's and the supplier invoice's page, later the sales invoice's. The number column, the
     * line removed and its Undo, the hint line of the keys (kbd_*: as printed on the keyboard; *_mac: a Mac's, which app.js shows there).
     */
    public const DOC_GRID = [
        'no' => 'No.',
        'removed' => 'Line %s removed.',
        'undo' => 'Undo',
        'keys' => 'Keys',
        // The hint line under the lines, as the demo the owner approved on 6 Nov draws it (KG31): Tab next, ↑↓ line, Ctrl+Enter new line,
        // Alt+R delete, Alt+U undo, Ctrl+D copy above, Ctrl+S save, then "All keys (?)".
        'k_tab' => 'next',
        'k_updown' => 'line',
        'k_new' => 'new line',
        'k_del' => 'delete',
        'k_undo' => 'undo',
        'k_copy' => 'copy above',
        'k_save' => 'save',
        'kbd_tab' => 'Tab',
        'kbd_updown' => '↑↓',
        'kbd_new' => 'Ctrl+Enter',
        'kbd_del' => 'Alt+R',
        'kbd_undo' => 'Alt+U',
        'kbd_copy' => 'Ctrl+D',
        'kbd_save' => 'Ctrl+S',
        'kbd_new_mac' => 'Cmd+Enter',
        'kbd_del_mac' => 'Option+R',
        'kbd_undo_mac' => 'Option+U',
        'kbd_copy_mac' => 'Cmd+D',
        'kbd_save_mac' => 'Cmd+S',
        // A delivery's lines (docs/decisions.md GW2): for someone who checks a delivery they did not key, Ctrl+Enter is the scan box (they add no lines).
        'k_scan' => 'scan box',
        'kbd_scan' => 'Ctrl+Enter',
        'kbd_scan_mac' => 'Cmd+Enter',
        // What app.js says when the page holds as many lines as a document may have (the service's limit; the server refuses more anyway).
        'too_many' => 'This page holds the most lines it can. Save it, then add the rest to another one.',
        'all_keys' => 'All keys (?)', // the hint line's button: the panel of every key (KEYS)
        // The buttons under the lines (KG23): a new row, several items at once ("Add Multiple" of ERPNext), "+ Add new item" (PO_ADD new_item)
        'add_row' => 'Add row',
        'add_several' => 'Add multiple',
        'new_item' => '+ New item', // the button under the lines (the dropdown's last line stays "+ Add new item")
        'keys_button' => 'Keys (?)', // the head's button: the panel of every key
        'several_title' => 'Add multiple',
        'several_search' => 'Search this supplier\'s items',
        'several_add' => 'Add %s lines',
        'several_add_one' => 'Add 1 line',
        'several_close' => 'Close',
        'open_item' => 'Open the item',
        // Saving without a page reload (KG24): what the page says
        'saving' => 'Saving…',
        'saved' => 'Saved.',
        'save_failed' => 'Not saved: the page could not reach CW, or you were signed out. Your lines are kept: press Save again.',
        'item_failed' => 'The new item was not saved: the page could not reach CW, or you were signed out. Try again.',
        // Checks in the page before a save (KG25): the server checks again and has the last word
        'look_one' => '1 thing needs a look',
        'look_many' => '%s things need a look',
        'look_line' => 'Line %s',
        'look_top' => 'The details',
        'v_item' => 'Choose an item from the list, or clear the box.',
        'v_qty' => 'A whole number from 1 to %s.',
        'v_qty0' => 'A whole number (0 takes the line out).',
        'v_price' => 'An amount in £ like 12.50, at most 4 decimals.',
        'v_money' => 'An amount in £ like 12.50.',
        'v_twice' => 'The same item is on line %s too.',
        'v_supplier' => 'Choose the supplier.',
        'v_number' => 'Type the supplier\'s invoice number: it is needed to make it final.',
        'v_date' => 'Type a real date.',
        'v_due' => 'The due date is before the invoice date.',
        'removed_many' => '%s lines removed.',
        'tick' => 'Tick line %s',
        'tick_all' => 'Tick every line',
        'delete_one' => 'Delete 1 line',
        'delete_many' => 'Delete %s lines',
        'item_label' => 'Item',
        // ERPNext's layout (KG26): the sections, the totals, the taxes, the details shown read-only
        'details' => 'Details',
        'not_saved' => 'Not saved',
        'more_info' => 'More info',
        'download' => 'Download',
        'upload' => 'Upload',
        'total_qty' => 'Total quantity',
        'total_net' => 'Total (net)',
        'taxes' => 'Taxes and charges',
        'tax_type' => 'Type',
        'tax_rate' => 'Rate',
        'tax_net' => 'Net',
        'tax_vat' => 'VAT',
        'tax_total' => 'Total',
        'tax_none' => 'No VAT yet.',
        'grand' => 'Grand total',
        'our_number' => 'Our number',
        'number_later' => 'Given when it is confirmed',
        'number_final' => 'Given when it is made final',
        'status' => 'Status',
        'made' => 'Made',
        // The supplier invoice's posting time (KG27): pack J's "make it final later", in the head
        'posting_date' => 'Posting date',
        'posting_time' => 'Posting time',
        'posting_pair' => 'Posting date and time (UK): stock reaches the websites then',
        'sched_line' => 'Stock goes to the websites: %s (UK). Until then it stays a draft.',
        'schedule' => 'Schedule',
        'goes_live' => 'Stock goes to the websites: %s',
        'take_off' => 'Take the time off',
        'final_now' => 'Make final now',
        // "Make final now" is always a second press (KG36): asked in the page when the main button has no posting time
        'final_ask' => 'Make it final now? The stock goes to the websites now.',
        'final_cancel' => 'Cancel',
        // The supplier changed on a draft (the owner, 6 Nov 2026: "also in draft and new easily supplier change option"; KG30)
        'change_ask' => 'Change supplier to %s? Lines stay; prices come from %s where it has them.',
        // Each line's item's current stock (the owner, 6 Nov 2026: "in purchase order and purchase invoice need to show current item stock"; KG34)
        'stock' => 'Stock',
        'coming' => '+%s coming',
        'in_stock' => 'In stock %s',
        'change_yes' => 'Change',
        'change_keep' => 'Keep %s',
        'unpriced_one' => '1 line has no price from %s yet.',
        'unpriced_many' => '%s lines have no price from %s yet.',
    ];

    /**
     * The site's keys (the owner, 6 Nov 2026: "i need add item multiple short key option in keyboard, i need standard short key option like
     * Tally, ERPNext"; docs/decisions.md KG13-KG20): the panel "Keyboard shortcuts" (? or Ctrl+/), in two groups, Lines and Page; each key's
     * words (what it does), and its keys as printed on a keyboard (KEYS_KBD: a computer's, then a Mac's; '' none on a Mac).
     */
    public const KEYS = [
        'title' => 'Keyboard shortcuts',
        'mac_note' => 'On a Mac use Cmd for Ctrl and Option for Alt. Esc closes this.',
        'lines' => 'Lines',
        'page' => 'Page',
        'close' => 'Close',
        'next' => 'Next box',
        'back' => 'Back a box',
        'updown' => 'The same box on the line above or below',
        'new_line' => 'New line',
        'delete_line' => 'Delete the line',
        'undo_line' => 'Undo the delete',
        'fill_down' => 'Copy the line above into this line',
        'add_new' => 'Make a new item or supplier from what is typed',
        'save' => 'Save (never makes it final)',
        'esc' => 'Shut the list; again: leave the box',
        'new_doc' => 'Start a new one',
        'search' => 'Search',
        'pdf' => 'Print (a saved order: its PDF)',
        'help' => 'This list of keys',
        'rows' => 'Move between the rows of the list',
        'open_row' => 'Open the row',
    ];

    /** The keys of each KEYS entry: [as on a computer, as on a Mac ('' when a Mac has none)]. */
    public const KEYS_KBD = [
        'next' => [['Tab', 'Tab'], ['Enter', 'Enter']],
        'back' => [['Shift+Tab', 'Shift+Tab']],
        'updown' => [['↑ ↓', '↑ ↓']],
        'new_line' => [['Ctrl+Enter', 'Cmd+Enter'], ['Alt+N', 'Option+N'], ['Insert', '']],
        'delete_line' => [['Ctrl+Del', 'Cmd+⌫'], ['Alt+R', 'Option+R']],
        'undo_line' => [['Alt+U', 'Option+U'], ['Ctrl+Z', 'Cmd+Z']],
        'fill_down' => [['Ctrl+D', 'Cmd+D']],
        'add_new' => [['Alt+C', 'Option+C']],
        'save' => [['Ctrl+S', 'Cmd+S']],
        'esc' => [['Esc', 'Esc']],
        'new_doc' => [['Ctrl+B', 'Cmd+B']],
        'search' => [['Ctrl+G', 'Cmd+G'], ['/', '/']],
        'pdf' => [['Ctrl+P', 'Cmd+P']],
        'help' => [['?', '?'], ['Ctrl+/', 'Cmd+/']],
        'rows' => [['↑ ↓', '↑ ↓']],
        'open_row' => [['Enter', 'Enter']],
    ];

    /** The columns and the filter of a list of documents (orders, supplier invoices; later sales invoices; docs/decisions.md PV). */
    public const DOC_LIST = [
        'date' => 'Date',
        'number' => 'Number',
        'supplier' => 'Supplier',
        'status' => 'Status',
        'total' => 'Total',
        'due' => 'Due', // PI_List (DC21)
        'balance' => 'Balance',
        'expected' => 'Expected',
        'order' => 'Order',
        'invoice' => 'Invoice',
        'received' => 'Received',
        'match' => 'Match',
        'received_of' => '%s / %s',
        'by' => 'By', // who made it: their initials (cwdesign/Main.dc.html; DC16)
        'none' => '—', // an empty value of a board (the mockups)
        'any_state' => 'Every status',
        'show' => 'Show',
        'state_label' => 'Status',
    ];

    /** What to buy (/ui/purchasing/reorder, plan §6.22). REORDER['demand'] is correction e. */
    public const REORDER = [
        // Correction e (7 Oct).
        'demand' => 'It is worked out again each time new sales are loaded. If it looks old, ask ' . self::ASK . '.',
        'sells_a_day' => 'Sells a day',
        'no_sales' => 'no sales',
        'look' => 'This is what the buyers are told to buy.',
        'data' => 'Sales data',
        'data_from' => 'Sales data from %s: %s – %s.',
        'data_old' => 'The last %s days are missing, so the list may be too low. Ask ' . self::ASK . ' to load the new sales.',
        // CW-1211 (PG21): the days of a store whose sales come from CW's own record, when the nightly record stopped
        'data_old_own' => 'The last %s days are missing: CW\'s nightly record of the shops\' sales has stopped, so the list may be too low. Tell the CW team.',
        // CW-1211 (PG24, PG26, D11)
        'own_silent' => 'No orders from this shop since %s: check its link.',
        'own_silent_long' => 'No orders from this shop for more than %s days: check its link.',
        'build_failed' => 'The nightly what-to-buy build failed on %s: tell the CW team. The list shows the last good figures.',
        'own_waiting' => 'Sales come from each shop\'s own orders in CW, added up every night from the day after its first order. Nothing is added up yet: '
            . 'if a shop has been selling for more than a day, tell the CW team.',
        'worked_out' => 'Worked out on %s.',
        'worked_out_old' => 'New sales were loaded since: press "Work out sales again".',
        'not_worked_out' => 'Not worked out yet.',
        'no_data' => 'No sales data yet, so nothing can be suggested.',
        'no_data_text' => 'Ask ' . self::ASK . ' to load the website sales.',
        'recalculate' => 'Work out sales again',
        'recalculate_hint' => 'Use this after new sales are loaded, or after you add days to leave out. It takes up to a minute.',
        'brands' => 'Brand settings',
        'anomalies' => 'Days to leave out of sales',
        'sales' => 'Sales data',
        // Filters
        'brand' => 'Brand',
        'any_brand' => 'Any brand',
        'supplier' => 'Main supplier',
        'any_supplier' => 'Any supplier',
        'product' => 'Product',
        'product_hint' => 'CW number or words of the name',
        'show' => 'Show',
        'show_need' => 'Products to buy',
        'show_all' => 'Every product',
        'stock' => 'Stock to use',
        'stock_cw' => 'Warehouse stock (normal)',
        'stock_site' => 'Vape and Go website stock – only until the warehouse goes live',
        'urgent' => 'Will run out only',
        'filter' => 'Show',
        'download' => 'Download for Excel (CSV, every line)',
        // The list
        'total_one' => '1 product to buy.',
        'total_many' => '%s products to buy.',
        'total_all_one' => '1 product.',
        'total_all_many' => '%s products.',
        'page' => 'Page %s of %s',
        'units' => 'Sales are in single items a day.',
        'none' => 'Nothing to buy right now.',
        'none_text' => 'Choose "Every product" to see them all.',
        'none_filter' => 'No product matches these filters.',
        'none_filter_text' => 'Clear the filters to see the whole list.',
        'clear' => 'Show the whole list',
        'buy' => 'Buy?',
        'buy_label' => 'Buy %s',
        'have' => 'Have + ordered',
        'have_line' => '%s + %s',
        'have_site' => 'Website stock + ordered',
        'days_left' => 'Days left: %s',
        'suggest' => 'Suggest (packs)',
        'packs_label' => 'Packs of %s',
        'pack_of' => 'packs of %s',
        'per_pack' => '%s a pack',
        'value' => '£',
        'value_label' => 'Cost',
        'no_supplier' => 'No main supplier',
        'why' => 'Why this amount?',
        'maths' => 'Show the maths',
        'open' => 'Open the details',
        'on_draft' => 'Already on a draft (%s)',
        'on_draft_covers' => 'The draft covers this.',
        'on_draft_more' => 'Buy %s more.',
        'open_draft' => 'Open the draft',
        'create' => 'Create draft orders',
        'create_text' => 'One draft per main supplier, at the last price. Lines already on a draft are not ticked: tick one only to buy more.',
        'previous' => 'Previous page',
        'next' => 'Next page',
        // After "Create draft orders" (F323)
        'made' => 'Draft orders made',
        'made_line' => '%s – %s, %s (open it to check and confirm it)',
        'made_none' => 'No draft order is shown (it may have been cancelled since).',
        'below_minimum' => 'Below the smallest order this supplier takes (%s)',
        'not_ordered' => 'Not ordered',
        'not_ordered_line' => '%s – %s',
        'and_more' => 'and %s more',
        'skip_no_supplier' => 'no main supplier (set one on its supplier\'s page)',
        'skip_supplier_stopped' => 'we stopped ordering from its main supplier, %s',
        'skip_blocked' => 'blocked by its product card (%s)',
        'skip_merged' => 'joined into another product',
        'skip_other' => 'left out',
        // Pack PO (PO11, review finding 4): what the list showed changed before "Create draft orders" was pressed.
        'skip_changed' => 'its main supplier or pack changed after the list was shown, so nothing was ordered for it: look at it again and tick it again',
        'board' => 'Suggested orders',
        // The suggestion list as a report (docs/decisions.md W9.11): its groups and counts, the figures strip, the status column, More's sales data.
        'group_urgent' => 'Will run out',
        'group_buy' => 'To buy',
        'group_enough' => 'Enough for now',
        'group_one' => '1 product',
        'group_many' => '%s products',
        'state' => 'State',
        'figures' => 'What to buy in figures',
        'fig_to_buy' => 'Products to buy',
        'fig_listed' => 'Products listed',
        'fig_urgent' => 'Will run out',
        'fig_value' => 'Cost',
        'fig_page' => 'on this page',
        'fig_worked' => 'Figures worked out',
        'fig_never' => 'Not yet',
        'sales_upkeep' => 'Sales data and settings',
        'fig_sales_to' => 'Sales up to %s',
        'fig_old' => 'Out of date',
    ];

    /** The plain "Why" of a line of What to buy (Ui\ReorderWhy, plan F308); the formula stays in "Show the maths" (Reorder\Explain). */
    public const WHY = [
        'sells' => 'Sells about %s a day.',
        'sells_none' => 'No sales found, so nothing is needed for sales.',
        'left_out' => 'Left out: %s.',
        'promo' => 'promotion days',
        'oos' => 'sold-out days',
        'factor' => 'Expected to sell %s (%s setting): about %s a day.',
        'factor_more' => '%s%% more',
        'factor_less' => '%s%% fewer',
        'factor_item' => 'this product\'s',
        'factor_brand' => 'the brand\'s',
        'cover' => 'Delivery takes %s days and you order every %s days, plus %s spare days = %s days.',
        'cover_buy_for' => 'Delivery takes %s days, bought for %s days (you chose), plus %s spare days = %s days.', // Buy for N days (BF7)
        'target' => '%s × %s = %s to have.',
        'target_min' => 'The smallest stock you set is %s, so aim for %s.',
        'target_max' => 'The largest stock you set is %s, so aim for %s.',
        'have' => 'You have %s and %s on order.',
        'have_site' => 'The website shows %s, and %s are on order.',
        'site_unsure' => 'The website stock may be wrong (some options sell whatever the figure says).',
        'buy' => 'So buy %s → %s.',
        'buy_none' => 'So nothing to buy.',
        'never' => 'Never suggested: %s.',
        'never_merged' => 'it was joined into %s',
        'never_marked' => 'it is marked "never suggest"',
        'never_discontinued' => 'it is not sold any more (product card)',
        'never_blocked' => 'its product card blocks it',
        'packs' => '%s packs of %s = %s',
        'single' => '%s single items',
        'rounded_zero' => 'Rounded to whole packs of %s, that is 0 packs.',
        'smallest' => 'smallest order %s packs',
        'steps' => 'in steps of %s packs',
        'nearest' => 'rounded to the nearest pack',
        'urgent' => 'Urgent: you will run out before the next delivery.',
        'drafts' => '%s are on draft orders already (not included above).',
        // --- Pack G
        'safety_stock' => 'Safety stock: %s spare days × %s = %s.',
        'safety_stock_min' => 'Safety stock: %s (the smallest stock you set).',
        'below_safety' => 'You have %s now: below the safety stock.',
        // --- end of Pack G
    ];

    /** Why this amount (/ui/purchasing/reorder/items/{id}, plan §6.23). */
    public const REORDER_ITEM = [
        'title' => 'Reorder: %s (%s)',
        'product_page' => 'Product page',
        'no_brand' => 'No brand',
        'merged' => 'Joined into %s: never suggested.',
        'suggest' => 'What the list suggests',
        'not_listed' => 'This product is not on Reorder: no website sales were found for it.',
        'not_listed_text' => 'If it does sell, ask the matching team to match its website product.',
        'main_supplier' => 'Main supplier',
        'no_main' => 'None yet. Make one of its suppliers the main supplier.',
        'supplier_line' => '%s (%s), %s',
        'their_code' => 'their code %s',
        'moq' => 'smallest order %s packs, in steps of %s',
        'delivery' => 'Delivery takes',
        'every' => 'You order every',
        'spare' => 'Spare days',
        'n_days' => '%s days',
        'aim' => 'Aim to have',
        'urgent_below' => 'Urgent below',
        'in_stock' => 'In stock',
        'in_stock_line' => '%s, on order: %s, on drafts: %s',
        'suggest_line' => 'Suggest',
        'suggest_value' => '%s (%s)',
        'demand' => 'Average sales',
        'no_demand' => 'No sales were found the last time sales were worked out.',
        'rate' => 'Sells',
        'rate_line' => 'about %s a day (last 4 weeks: %s; last 3 months: %s)',
        'plain' => 'Simple average of the last 30 days',
        'plain_line' => '%s a day (nothing left out; what ERPNext used)',
        'year' => 'Sold in the last year',
        'year_line' => '%s (first sale %s, last sale %s)',
        'computed' => 'Worked out',
        'by_month' => 'Sold by month',
        'days' => 'Sales day by day',
        'days_error' => 'Sales day by day cannot be shown right now: %s',
        'no_days' => 'No matched website product of this product sold in the loaded sales.',
        'days_summary' => '%s product %s (1 sale = %s): about %s a day. %s of the last %s days were used (%s left out).',
        'days_capped' => '%s very high days were lowered to %s.',
        // CW-1211 final review C7: a store named for CW's own record: its listings each have their own limit, so each day says what it was lowered to
        'days_capped_own' => '%s very high days were lowered: each says to what.',
        'day' => 'Day',
        'sold' => 'Sold',
        'used' => 'Used?',
        'yes' => 'Yes',
        'yes_lowered' => 'Yes, lowered to %s',
        'no' => 'No: %s',
        'left_out' => 'left out',
        'before_history' => 'before the sales data starts',
        'before_first' => 'before the first sale',
        'r_promo' => 'a promotion day',
        'r_oos' => 'sold out that day',
        'settings' => 'Settings of this product',
        'settings_note' => 'Leave a box empty to use the normal setting (spare days: %s; delivery days: from the supplier; packs: rounded up).',
        'settings_brand' => 'The brand\'s sales change is %s.',
        'factor' => 'Expect sales to change',
        'factor_hint' => '1 = no change, 0.85 = 15% fewer, 1.2 = 20% more (0 to 5)',
        'safety' => 'Spare days of stock',
        'safety_hint' => '0 to 90',
        'lead' => 'Delivery days for this product',
        'lead_hint' => 'Empty = the supplier\'s (0 to 120)',
        'min' => 'Smallest stock to keep',
        'max' => 'Largest stock to keep',
        'rounding' => 'Round packs',
        'rounding_default' => 'Normal (up)',
        'rounding_up' => 'Up to a whole pack',
        'rounding_nearest' => 'To the nearest pack',
        'never' => 'Never suggest this product',
        'note' => 'Note',
        'save' => 'Save the settings',
        'normal' => 'Normal settings are used for this product.',
        'set_factor' => 'Sales change: %s',
        'set_safety' => 'Spare days: %s',
        'set_lead' => 'Delivery days: %s',
        'set_min' => 'Smallest stock: %s',
        'set_max' => 'Largest stock: %s',
        'set_rounding' => 'Packs: rounded to the nearest',
        'set_never' => 'Never suggested',
        'set_note' => 'Note: %s',
        // --- Pack G
        'safety_stock' => 'Safety stock',
        'low' => 'Low-stock warning on the websites',
        'low_hint' => 'Single items. Empty = each website keeps its own figure.',
        'set_low' => 'Low-stock warning: %s',
        // --- end of Pack G
    ];

    /** Brand settings (/ui/purchasing/reorder/brands, plan §6.24). */
    public const BRANDS = [
        'intro' => 'Expect a brand to sell more or less? Set it here for all its products: 0.85 = 15%% fewer, 1.2 = 20%% more. Spare days replace the normal %s. '
            . 'A setting on a single product wins over the brand.',
        'how' => 'Press "Change" next to a brand to set it.',
        'title_brand' => 'Change %s',
        'factor' => 'Sales change',
        'factor_hint' => '1.00 = no change (0 to 5); empty = 1.00',
        'safety' => 'Spare days',
        'safety_hint' => '0 to 90; empty = the normal %s',
        'note' => 'Note',
        'save' => 'Save',
        'none' => 'No brand is on Reorder yet.',
        'none_text' => 'Brands show here once their products have sales.',
        'brand' => 'Brand',
        'products' => 'Products',
        'sells' => 'Sells a day',
        'change_col' => 'Sales change',
        'spare' => 'Spare days',
        'changed' => 'Changed',
        'changed_line' => '%s by %s',
        'normal' => 'normal',
        'change' => 'Change',
        // The report (docs/decisions.md W9.12): its figures strip and board.
        'figures' => 'Brands in figures',
        'fig_brands' => 'Brands',
        'fig_changed' => 'With a sales change',
        'fig_spare' => 'With their own spare days',
        'fig_normal' => 'Normal spare days',
        'group' => 'Brands',
        'group_one' => '1 brand',
        'group_many' => '%s brands',
    ];

    /** Days to leave out of sales (/ui/purchasing/reorder/anomalies, plan §6.25). */
    public const ANOMALIES = [
        'intro' => 'Add days when sales were unusual (stockpiling before the duty, a one-off promotion). Those days are ignored when CW works out what to buy. '
            . 'Up to %s days at a time. After adding or ending, press "Work out sales again" on Reorder.',
        'add' => 'Add days to leave out',
        'from' => 'First day',
        'to' => 'Last day',
        'website' => 'Website',
        'every_website' => 'Every website',
        'brand' => 'Brand',
        'brand_hint' => 'Empty = every brand',
        'label' => 'What happened',
        'label_hint' => 'Short, for example "Pre-duty stockpiling". It is shown next to the suggestions.',
        'save' => 'Leave these days out',
        'none' => 'No days are left out. All sales are used.',
        'days' => 'Days',
        'days_line' => '%s – %s',
        'which' => 'Website and brand',
        'what' => 'What happened',
        'state' => 'Now',
        'added' => 'Added',
        'active' => 'Left out',
        'ended' => 'Used again since %s',
        'ended_by' => 'Used again since %s (%s)',
        'by' => '%s by %s',
        'set_up' => 'set up by CW',
        'end' => 'Use these days again',
        'end_hint' => 'Their sales are used again after you press "Work out sales again".',
        'all_brands' => 'every brand',
        'all_websites' => 'every website',
        // The report (docs/decisions.md W9.12): its figures strip and groups.
        'figures' => 'Days left out in figures',
        'fig_active' => 'Left out now',
        'fig_ended' => 'Used again',
        'fig_all' => 'In all',
        'fig_max' => 'Days at a time, at most',
        'group_active' => 'Left out',
        'group_ended' => 'Used again',
        'group_one' => '1 period',
        'group_many' => '%s periods',
    ];

    /** Notices after a click on What to buy and its settings (ReorderController::NOTICES). */
    public const REORDER_NOTICE = [
        'recalculated' => 'Done: sales were worked out again from the loaded sales data.',
        'drafts' => 'Draft orders made from the ticked lines: open each one, check it and confirm it.',
        'item_saved' => 'Saved: Reorder uses these settings at once.',
        'brand_saved' => 'Saved: Reorder uses the brand\'s settings at once.',
        'anomaly_added' => 'Saved: these days are left out the next time sales are worked out ("Work out sales again" on Reorder).',
        'anomaly_ended' => 'Saved: these days are used again the next time sales are worked out.',
        // --- Pack G
        'recalculated_later' => 'Done: sales were worked out again. The list is long, so its figures follow within minutes.',
        'refreshed' => 'Done: the list was worked out again with the stock and orders of now.',
        'refreshed_page' => 'Done: the products of that page were worked out again. The rest follow within minutes.',
        // --- end of Pack G
    ];

    // --- Pack G: the reorder engine (docs/decisions.md PG1-PG16) --------------------------------------------------------------------

    /** Reorder's suggestions with the stored list (pack G): the figures' time, the safety-stock filter, the skipped lines. */
    public const REORDER_ENGINE = [
        'below' => 'Below safety stock only',
        'below_hint' => 'Every product whose stock now is below its safety stock, even when more is on order.',
        'below_chip' => 'Below safety stock (%s)',
        'safety_stock' => 'Safety stock %s',
        'figures_at' => 'Figures worked out on %s.',
        'figures_every' => 'They are worked out again every %s minutes, and at once after you make draft orders or change settings.',
        'figures_none' => 'The list has not been worked out yet.',
        'figures_failed' => 'The last time the list was worked out it went wrong. Ask ' . self::ASK . '.',
        'refresh' => 'Work out the list again now',
        'refresh_hint' => 'Use it after a delivery or an order, when you cannot wait. A long list: the products of this page.',
        'refresh_later' => 'The list has %s products: too many to work out now. It is worked out again within %s minutes.',
        'own_from' => '%s: sales from %s come from CW\'s own record of its orders.',
        'own_to' => '%s: sales from %s to %s come from CW\'s own record of its orders.',
        'skip_discontinued' => 'not sold any more (product card): add it to an order by hand if you mean it',
        'skip_never' => 'marked "never suggest": add it to an order by hand if you mean it',
        'skip_supplier_waiting' => 'its main supplier, %s, is not approved yet',
        'skip_no_price' => 'no price yet at its main supplier: record the price first',
    ];

    /**
     * "Buy for N days" on Suggestions (docs/decisions.md BF1-BF8): the choice, its days in words, the figure strip's line, the refusals.
     */
    public const REORDER_BUY_FOR = [
        'label' => 'Buy for',
        'usual' => 'Usual (each supplier\'s order cycle)',
        'day_one' => '1 day',
        'days' => '%s days',
        'week_one' => '1 week',
        'weeks' => '%s weeks',
        'typed' => 'Or type a number of days',
        'typed_hint' => 'or days (%s–%s)',
        'go' => 'Work out',
        'chosen' => 'Bought for %s (you chose)',
        'bad_typed' => 'Buy for: type a whole number of days from %s to %s.',
        'out_of_range' => 'Buy for: choose from %s to %s days. The list shows the usual order cycles.',
        'waiting' => 'Some products are still being worked out for a chosen number of days, so they are not in this list yet. They show within %s minutes.',
    ];

    /** The pack's refusals in the page's words (ReorderController::plain, by error code). */
    public const REORDER_ENGINE_ERROR = [
        'refresh_running' => 'The list is being worked out right now. Nothing was changed. Try again in a minute.',
        'build_running' => 'Sales are being worked out right now. Nothing was changed. Try again in a minute.',
        'too_many_lines' => 'Too many products are ticked for one click. Nothing was changed. Tick fewer and try again.',
        'bad_action' => 'Choose one of the two buttons. Nothing was changed.',
        'unknown_supplier' => 'That supplier was not found. Nothing was saved.',
        'bad_buy_for' => 'That number of days to buy for is not allowed. Nothing was ordered. Choose the days again.', // BF6
    ];

    /** Notices of the pack's pages (ReorderEngineController::NOTICES). */
    public const REORDER_ENGINE_NOTICE = [
        'supplier_saved' => 'Saved: Reorder uses the supplier\'s spare days at once.',
        'low_saved' => 'Done: the low-stock warnings of the ticked products were changed. Products left out are listed below.',
        'refreshed' => 'Done: the list was worked out again with the stock and orders of now.',
        'refreshed_page' => 'Done: the products of that page were worked out again. The rest follow within minutes.',
    ];

    /** Suppliers: spare days (/ui/purchasing/reorder/suppliers). */
    public const REORDER_SUPPLIERS = [
        'intro' => 'Spare days set here count for the products a supplier is the main supplier of. A product\'s or its brand\'s spare days win. '
            . 'Otherwise the normal %s days are used.',
        'lead_note' => 'Delivery days and how often you order are set on the supplier\'s own page.',
        'how' => 'Press "Change" next to a supplier to set its spare days.',
        'title_supplier' => 'Change %s',
        'spare' => 'Spare days',
        'spare_hint' => '0 to 90; empty = the normal %s',
        'note' => 'Note',
        'save' => 'Save',
        'none' => 'No supplier yet.',
        'none_text' => 'Suppliers show here once they are added on Purchasing › Suppliers.',
        'supplier' => 'Supplier',
        'status' => 'State',
        'products' => 'Main supplier of',
        'delivery' => 'Delivery days',
        'every' => 'Order every',
        'n_days' => '%s days',
        'normal_days' => 'normal (%s)',
        'changed' => 'Changed',
        'changed_line' => '%s by %s',
        'change' => 'Change',
        'open' => 'Supplier page',
        // The report (docs/decisions.md W9.12): its figures strip and board.
        'figures' => 'Suppliers in figures',
        'fig_suppliers' => 'Suppliers',
        'fig_spare' => 'With their own spare days',
        'fig_lead' => 'Normal delivery days',
        'fig_safety' => 'Normal spare days',
        'group' => 'Suppliers',
        'group_one' => '1 supplier',
        'group_many' => '%s suppliers',
    ];

    /** Low-stock warnings (/ui/purchasing/reorder/low-stock). */
    public const REORDER_LOW = [
        'intro' => 'Each website warns when a product\'s stock falls to its low-stock figure. ERPNext no longer sets it. CW keeps it here.',
        'how' => 'Empty means each website keeps the figure it has. A figure is in single items; a pack of 10 on a website gets a tenth of it.',
        'site_wins' => 'A figure set for one website on the product\'s page wins over this one.',
        'writers_none' => 'No website takes CW\'s figures yet. They are kept here and written when a website\'s stock link is switched on.',
        'writers_on' => 'Written on: %s.',
        'filter_low' => 'Low-stock warning',
        'low_any' => 'Any',
        'low_set' => 'Set by CW',
        'low_own' => 'Each website\'s own',
        'product' => 'Product',
        'sells' => 'Sells a day',
        'safety' => 'Safety stock',
        'safety_line' => '%s spare days × %s',
        'have' => 'In stock now',
        'figure' => 'Low-stock warning',
        'own' => 'website\'s own',
        'item_figure' => 'the product\'s figure',
        'tick' => 'Change?',
        'tick_label' => 'Change %s',
        'use_safety' => 'Use the safety stock as the warning',
        'keep_own' => 'Let each website keep its own figure',
        'buttons_hint' => 'At most %s products in one click. Products where it does not make sense are left out and listed.',
        'total_one' => '1 product.',
        'total_many' => '%s products.',
        'none' => 'No product is on Reorder yet.',
        'none_text' => 'Products show here once their sales are worked out.',
        'none_filter' => 'No product matches these filters.',
        'none_filter_text' => 'Clear the filters to see every product.',
        'clear' => 'Show every product',
        'done_changed' => 'Changed: %s products.',
        'left_out' => 'Left out',
        'and_more' => 'and %s more',
        // The report (docs/decisions.md W9.12): its figures strip, groups and bar.
        'figures' => 'Low-stock warnings in figures',
        'fig_products' => 'Products',
        'fig_below' => 'Below the safety stock',
        'fig_set' => 'Warning set by CW',
        'fig_worked' => 'Figures worked out',
        'fig_page' => 'on this page',
        'group_below' => 'Below the safety stock',
        'group_rest' => 'Every other product',
        'group_one' => '1 product',
        'group_many' => '%s products',
    ];

    /** Why a ticked product was left out of a low-stock click (LowStockLevels::SKIP). */
    public const REORDER_LOW_SKIP = [
        'not_listed' => 'not on Reorder',
        'merged' => 'joined into another product: change that one',
        'never' => 'never suggested, so no warning is set for it',
        'zero' => 'its safety stock is 0 (no sales, no smallest stock)',
        'too_big' => 'its safety stock is too high: set it by hand',
        'already' => 'it has that figure already',
    ];

    // --- end of Pack G -------------------------------------------------------------------------------------------------------------

    /** Sales data (/ui/purchasing/sales-history, plan §6.26). */
    public const SALES = [
        'own_title' => 'From CW\'s own record of each shop\'s orders (added up every night)', // CW-1211 (docs/decisions.md PG21)
        'none' => 'No sales loaded yet.',
        'none_text' => 'Ask ' . self::ASK . ' to load the website sales.',
        'loaded' => 'Sales loaded',
        'loaded_line' => '%s – %s',
        'stock_days' => 'Daily stock records',
        'stock_days_none' => 'none, so sold-out days cannot be left out (the suggestion may be a bit low)',
        'stock_days_line' => '%s days (%s – %s)',
        'latest' => 'Latest website stock',
        'latest_none' => 'none',
        'latest_line' => '%s products on %s',
        'last_load' => 'Last loaded',
        'last_load_line' => 'sales up to %s, loaded %s',
        'unmatched' => 'Selling on the website but not matched to a warehouse product (top %s, last %s days)',
        'unmatched_text' => 'Their sales do not help Reorder. Ask the matching team to match these.',
        'all_matched' => 'Every website product that sold is matched to a warehouse product.',
        'product' => 'Website product',
        'sold' => 'Sold',
        'last_sale' => 'Last sale',
        'problem' => 'Problem',
        'unknown' => 'Not known to CW',
        'not_matched' => 'Not matched yet',
        'on_hold' => 'Matched, but on hold',
        'ignored' => 'Marked to ignore',
        'option' => 'option %s',
        'download' => 'Download all of them for Excel (CSV)',
        'tech' => 'Technical details (for ' . self::ASK . ')',
        'batches' => 'Loads',
        'batch' => 'Load',
        'site' => 'Website',
        'days' => 'Days',
        'state' => 'State',
        'rows' => 'Rows',
        'units' => 'Units',
        'unknown_units' => 'Units not known to CW',
        'unlinked_units' => 'Units not matched',
        'stock_rows' => 'Stock days',
        'when' => 'Made / loaded',
        'by' => 'By',
        // The report (docs/decisions.md W9.12): its figures strip and boards.
        'figures' => 'Sales data in figures',
        'fig_sites' => 'Websites',
        'fig_unmatched' => 'Unmatched products shown',
        'fig_last' => 'Last loaded',
        'fig_loads' => 'Loads',
        'fig_never' => 'Not yet',
        'group_one' => '1 product',
        'group_many' => '%s products',
    ];

    /** Suppliers list (/ui/purchasing/suppliers, plan §6.27). */
    public const SUPPLIERS = [
        'no_bank' => 'We never keep supplier bank details here.',
        'status' => 'Can we order?',
        'any_status' => 'Any',
        'search' => 'Search by name, code or VAT number',
        'due' => 'Background check due in the next %s days',
        'filter' => 'Show',
        'new' => 'New supplier',
        'download' => 'Download for Excel (CSV)',
        'none' => 'No suppliers yet.',
        'none_text' => 'Press "New supplier" to add the first one.',
        'none_look' => 'When a buyer adds one, it shows here.',
        'none_filter' => 'No supplier matches this search.',
        'none_filter_text' => 'Clear the search to see them all.',
        'clear' => 'Show all suppliers',
        'total_one' => '1 supplier.',
        'total_many' => '%s suppliers.',
        'limit' => 'The first %s are shown. Narrow the search, or download the list for every supplier.',
        'supplier' => 'Supplier',
        'next_check' => 'Next background check',
        'products' => 'Products',
        'approved' => 'Approved',
        'approved_line' => '%s by %s',
        'abroad' => 'Abroad',
        'overdue' => 'Overdue',
        'open' => 'Open',
        'not_yet' => 'not yet',
        // Made usable by one person while the second person was switched off, and not checked by a reviewer since (M2, Y49).
        'alone_filter' => 'Approved by one person, not checked yet',
        'alone_chip' => 'Approved alone',
        // The board (docs/decisions.md W9.2): the Show menu's first choice, the groups' counts, the Draft group's last row.
        'show_all' => 'All suppliers',
        'group_one' => '1 supplier',
        'group_many' => '%s suppliers',
        'add_row' => '+ New supplier',
    ];

    /** One supplier (/ui/purchasing/suppliers/{id}, plan §6.28). */
    public const SUPPLIER = [
        'title' => '%s (%s)',
        'look_note' => 'A reviewer decides this. You do not need to do anything.',
        'dd_overdue' => 'The background check was due on %s. Check the supplier again and save the new dates. Purchase orders show this warning.',
        'route_unapproved' => 'No orders yet: a reviewer must first approve how duty stamps are put on goods from this supplier.',
        'last_note' => 'Reviewer\'s note: %s',
        'last_note_by' => 'Reviewer\'s note (%s, %s): %s',
        // Can we order from it?
        'can_order' => 'Can we order from this supplier?',
        'yes_since' => 'Yes, since %s (approved by %s).',
        'stop' => 'Stop ordering from this supplier…',
        'stop_why' => 'Why we stop (required)',
        'stop_button' => 'Stop ordering from this supplier',
        'stop_does' => 'It gets no new orders. Orders already confirmed are not affected. To order from it again, a reviewer must approve it again.',
        'waiting' => 'Not yet: it waits for a reviewer\'s OK.',
        'waiting_line' => '%s asked on %s (%s). Check by %s.',
        'waiting_locked' => 'It cannot be changed while it waits.',
        'draft' => 'This supplier is a draft. You cannot order from it until a reviewer approves it.',
        'draft_todo' => 'Fill in the missing details, then press "Ask a reviewer to approve".',
        'draft_todo_alone' => 'Fill in the missing details, then press "Make it usable".',
        'draft_alone' => 'This supplier is a draft. You cannot order from it until it is made usable.',
        'stopped_again_alone' => 'To order from it again, make it usable again.',
        'stop_does_alone' => 'It gets no new orders. Orders already confirmed are not affected. To order from it again, make it usable again.',
        'stopped' => 'No: we stopped ordering from it on %s (%s: %s).',
        'stopped_plain' => 'No: we stopped ordering from it.',
        'stopped_again' => 'To order from it again, a reviewer must approve it again.',
        'missing' => 'Before you ask, fill in: %s.',
        'ask' => 'Ask a reviewer to approve',
        'ask_again' => 'Ask a reviewer to approve it again',
        'ask_does' => 'A reviewer checks the details and the background check. Nothing can be ordered until they say yes.',
        // The second person switched off (Settings › Approval rules, approvals.supplier_activation): one person makes it usable.
        'ask_alone' => 'Make it usable',
        'ask_alone_does' => 'The second person is switched off: you can order from it at once. It is marked "approved alone" until another reviewer gives their OK.',
        'waiting_rule_off' => 'The second person is switched off now: cancel your request, then press "Make it usable" to order from it at once.',
        // The reviewer's boxes
        'task_activation' => 'New supplier – waiting for a reviewer\'s OK (no orders until then)',
        'task_reactivation' => 'Supplier to be used again – waiting for a reviewer\'s OK (no orders until then)',
        'task_route' => 'New duty-stamp arrangement – waiting for a reviewer\'s OK (no orders until then)',
        'task_review' => 'Details changed – a reviewer checks them (orders still allowed)',
        'route_not_abroad' => '%s marked this supplier as no longer bought from abroad on %s. Orders are refused until a reviewer confirms it needs no duty-stamp arrangement.',
        'route_changed' => '%s changed how duty stamps are put on the goods on %s. Orders are refused until a reviewer approves it.',
        'review_changed' => '%s changed details that matter for the approval on %s.',
        'asked_on' => '%s asked on %s.',
        'check_by' => 'Check by %s.',
        'late' => 'Late',
        'ok_activation' => 'Yes, we can order from it',
        'does_ok_activation' => 'The supplier can get orders from now on.',
        'ok_route' => 'Yes, the arrangement is right',
        'does_ok_route' => 'Orders to this supplier are allowed again.',
        'ok_review' => 'OK: the change is fine',
        'does_ok_review' => 'The check is closed. Nothing else changes.',
        'not_ok' => 'Not OK – say why',
        'does_not_ok_activation' => 'The request is turned down: the supplier goes back to draft, and nothing can be ordered from it.',
        'does_not_ok_reactivation' => 'The request is turned down: the supplier stays stopped.',
        'does_not_ok_route' => 'The arrangement stays not approved: no order to this supplier can be confirmed.',
        'does_not_ok' => 'The supplier is stopped (no new orders) until a buyer fixes it and asks again.',
        'note_optional' => 'Note (optional)',
        'why_not_ok' => 'Why it is not OK (required)',
        'withdraw' => 'Cancel my request',
        'withdraw_does' => 'The supplier goes back to draft, so you can change it.',
        'change' => 'Change the details',
        // Details
        'details' => 'Details',
        'not_filled' => 'Not filled in: %s.',
        'legal_name' => 'Legal name',
        'company_number' => 'Company number',
        'vat_number' => 'VAT number',
        'address' => 'Address',
        'contact' => 'Contact',
        'email' => 'E-mail (orders go here)',
        'phone' => 'Phone',
        'contacts_note' => 'Other contacts',
        'payment' => 'Payment terms',
        'payment_days' => '%s (%s days)',
        'lead' => 'Delivery days',
        'every' => 'Order every … days',
        'min_order' => 'Smallest order',
        'vat' => 'VAT code',
        'currency' => 'Currency',
        'erp' => 'ERPNext name',
        // CW-1152 (NI2): shown on the supplier's page when ticked.
        'without_invoice' => 'Goods in without the invoice',
        'without_invoice_yes' => 'Allowed: its deliveries can be booked in before the invoice comes',
        'notes' => 'Notes',
        'last_changed' => 'Last changed %s by %s',
        'created' => 'Added %s by %s',
        // Background check and duty stamps
        'dd' => 'Background check',
        'dd_on' => 'Date checked',
        'dd_by' => 'Checked by',
        'dd_what' => 'What was checked',
        'dd_file' => 'Proof document',
        'dd_next' => 'Check again on',
        'none_uploaded' => 'none uploaded',
        'route' => 'Duty stamps',
        'abroad' => 'Bought from abroad',
        'yes' => 'Yes',
        'no_uk' => 'No (a UK supplier)',
        'route_how' => 'How duty stamps are put on the goods',
        'route_file' => 'Proof',
        'route_ok' => 'Reviewer\'s OK',
        'route_ok_line' => '%s by %s',
        'not_yet' => 'not yet',
        'upload' => 'Add a proof document',
        'upload_of' => 'Proof of',
        'upload_dd' => 'Background check',
        'upload_route' => 'Duty-stamp arrangement',
        'upload_file' => 'File (PDF, photo, spreadsheet or text, up to %s MB)',
        'upload_button' => 'Upload',
        'file_line' => '%s (%s)',
        // Products and orders
        'products' => 'Products',
        'products_line' => '%s products from this supplier. For %s of them this is the main supplier (Reorder buys from here).',
        'products_no_price' => '%s have no price yet.',
        'products_open' => 'Open the products',
        'products_add' => 'Add a product',
        'orders' => 'Recent purchase orders',
        'no_orders' => 'No purchase order yet.',
        'all_orders' => 'All of this supplier\'s orders',
        'new_order' => 'Start a new order',
        'order' => 'Order',
        'dated' => 'Dated',
        'expected' => 'Expected',
        'status' => 'Status',
        'total' => 'Total before VAT',
        'check' => 'Reviewer check',
        // History
        'history' => 'Approvals and checks',
        'no_history' => 'Nothing was asked for yet.',
        'h_line' => '%s – %s asked for a reviewer\'s OK (%s).',
        'h_line_review' => '%s – %s changed the details (%s).',
        'h_decided' => '%s by %s on %s.',
        'h_decided_note' => '%s by %s on %s: "%s"',
        'h_open' => 'Waiting. Check by %s.',
        'h_withdrawn' => 'Cancelled by the person who asked.',
        // A supplier made usable by one person while the second person was switched off (M2, Y49).
        'alone_title' => 'Made usable by one person',
        'alone_text' => '%s made it usable alone on %s, while the second person was switched off.',
        'alone_route_text' => '%s approved alone how duty stamps are put on its goods, on %s, while the second person was switched off.',
        'alone_checked' => '%s checked it afterwards and gave the OK on %s.',
        'alone_done' => 'Checked',
        'alone_does' => 'Check the details and the proof documents, then give your OK: the "approved alone" mark goes. Nothing else changes.',
        'alone_ok' => 'OK: I checked this supplier',
        'alone_yours' => 'You made, changed or approved this supplier, so another reviewer gives this OK afterwards.',
        'alone_look' => 'A reviewer checks it and gives the OK.',
        // The record page (docs/decisions.md W9.3): its tabs, the figures strip, the Invoices tab.
        'tab_details' => 'Details',
        'tab_items' => 'Items and packs',
        'tab_orders' => 'Orders',
        'tab_invoices' => 'Invoices',
        'figures' => 'This supplier in figures',
        'fig_products' => 'Products',
        'fig_main' => 'Main supplier of',
        'fig_no_price' => 'No price yet',
        'party' => 'Supplier',
        'invoices' => 'Latest invoices',
        'invoices_latest' => 'The latest %s.',
        'no_invoices' => 'No invoice from this supplier yet.',
        'all_invoices' => 'All of this supplier\'s invoices',
        'terms' => 'Payment terms',
    ];

    /** A supplier's details by name (Suppliers::LABELS keys): what is missing, what a refusal is about. */
    public const SUPPLIER_FIELD = [
        'code' => 'short code',
        'name' => 'name',
        'legal_name' => 'legal name',
        'company_number' => 'company number',
        'vat_number' => 'VAT number',
        'address_line1' => 'address',
        'address_line2' => 'address line 2',
        'city' => 'town or city',
        'postcode' => 'postcode',
        'country' => 'country',
        'contact_name' => 'contact name',
        'email' => 'e-mail',
        'phone' => 'phone',
        'contacts_note' => 'other contacts',
        'payment_terms' => 'payment terms',
        'payment_terms_days' => 'payment days',
        'default_lead_days' => 'delivery days',
        'review_days' => 'how often you order',
        'min_order_value' => 'smallest order',
        'default_vat_code' => 'VAT code',
        'is_overseas' => 'bought from abroad',
        'goods_in_without_invoice' => 'goods in without the invoice',
        'import_route' => 'how duty stamps are put on the goods',
        'import_route_file_id' => 'duty-stamp proof',
        'dd_checked_on' => 'background check date',
        'dd_checked_by' => 'who did the background check',
        'dd_evidence' => 'what the background check found',
        'dd_evidence_file_id' => 'background check proof',
        'dd_next_review_on' => 'next background check date',
        'notes' => 'notes',
        'erp_name' => 'ERPNext name',
        'email_or_phone' => 'e-mail or phone',
    ];

    /**
     * The supplier form's country picker (docs/decisions.md W9.4): every ISO 3166-1 two-letter code (what CW keeps, Suppliers::FIELDS
     * `country`) with its country's name, by name. The United Kingdom is listed first too (most suppliers are in it).
     */
    public const COUNTRY = [
        'AF' => 'Afghanistan',
        'AX' => 'Åland Islands',
        'AL' => 'Albania',
        'DZ' => 'Algeria',
        'AS' => 'American Samoa',
        'AD' => 'Andorra',
        'AO' => 'Angola',
        'AI' => 'Anguilla',
        'AQ' => 'Antarctica',
        'AG' => 'Antigua and Barbuda',
        'AR' => 'Argentina',
        'AM' => 'Armenia',
        'AW' => 'Aruba',
        'AU' => 'Australia',
        'AT' => 'Austria',
        'AZ' => 'Azerbaijan',
        'BS' => 'Bahamas',
        'BH' => 'Bahrain',
        'BD' => 'Bangladesh',
        'BB' => 'Barbados',
        'BY' => 'Belarus',
        'BE' => 'Belgium',
        'BZ' => 'Belize',
        'BJ' => 'Benin',
        'BM' => 'Bermuda',
        'BT' => 'Bhutan',
        'BO' => 'Bolivia',
        'BQ' => 'Bonaire, Sint Eustatius and Saba',
        'BA' => 'Bosnia and Herzegovina',
        'BW' => 'Botswana',
        'BV' => 'Bouvet Island',
        'BR' => 'Brazil',
        'IO' => 'British Indian Ocean Territory',
        'BN' => 'Brunei',
        'BG' => 'Bulgaria',
        'BF' => 'Burkina Faso',
        'BI' => 'Burundi',
        'CV' => 'Cabo Verde',
        'KH' => 'Cambodia',
        'CM' => 'Cameroon',
        'CA' => 'Canada',
        'KY' => 'Cayman Islands',
        'CF' => 'Central African Republic',
        'TD' => 'Chad',
        'CL' => 'Chile',
        'CN' => 'China',
        'CX' => 'Christmas Island',
        'CC' => 'Cocos (Keeling) Islands',
        'CO' => 'Colombia',
        'KM' => 'Comoros',
        'CG' => 'Congo',
        'CD' => 'Congo (Democratic Republic)',
        'CK' => 'Cook Islands',
        'CR' => 'Costa Rica',
        'CI' => 'Côte d\'Ivoire',
        'HR' => 'Croatia',
        'CU' => 'Cuba',
        'CW' => 'Curaçao',
        'CY' => 'Cyprus',
        'CZ' => 'Czechia',
        'DK' => 'Denmark',
        'DJ' => 'Djibouti',
        'DM' => 'Dominica',
        'DO' => 'Dominican Republic',
        'EC' => 'Ecuador',
        'EG' => 'Egypt',
        'SV' => 'El Salvador',
        'GQ' => 'Equatorial Guinea',
        'ER' => 'Eritrea',
        'EE' => 'Estonia',
        'SZ' => 'Eswatini',
        'ET' => 'Ethiopia',
        'FK' => 'Falkland Islands',
        'FO' => 'Faroe Islands',
        'FJ' => 'Fiji',
        'FI' => 'Finland',
        'FR' => 'France',
        'GF' => 'French Guiana',
        'PF' => 'French Polynesia',
        'TF' => 'French Southern Territories',
        'GA' => 'Gabon',
        'GM' => 'Gambia',
        'GE' => 'Georgia',
        'DE' => 'Germany',
        'GH' => 'Ghana',
        'GI' => 'Gibraltar',
        'GR' => 'Greece',
        'GL' => 'Greenland',
        'GD' => 'Grenada',
        'GP' => 'Guadeloupe',
        'GU' => 'Guam',
        'GT' => 'Guatemala',
        'GG' => 'Guernsey',
        'GN' => 'Guinea',
        'GW' => 'Guinea-Bissau',
        'GY' => 'Guyana',
        'HT' => 'Haiti',
        'HM' => 'Heard Island and McDonald Islands',
        'VA' => 'Holy See',
        'HN' => 'Honduras',
        'HK' => 'Hong Kong',
        'HU' => 'Hungary',
        'IS' => 'Iceland',
        'IN' => 'India',
        'ID' => 'Indonesia',
        'IR' => 'Iran',
        'IQ' => 'Iraq',
        'IE' => 'Ireland',
        'IM' => 'Isle of Man',
        'IL' => 'Israel',
        'IT' => 'Italy',
        'JM' => 'Jamaica',
        'JP' => 'Japan',
        'JE' => 'Jersey',
        'JO' => 'Jordan',
        'KZ' => 'Kazakhstan',
        'KE' => 'Kenya',
        'KI' => 'Kiribati',
        'KP' => 'Korea (North)',
        'KR' => 'Korea (South)',
        'KW' => 'Kuwait',
        'KG' => 'Kyrgyzstan',
        'LA' => 'Laos',
        'LV' => 'Latvia',
        'LB' => 'Lebanon',
        'LS' => 'Lesotho',
        'LR' => 'Liberia',
        'LY' => 'Libya',
        'LI' => 'Liechtenstein',
        'LT' => 'Lithuania',
        'LU' => 'Luxembourg',
        'MO' => 'Macao',
        'MG' => 'Madagascar',
        'MW' => 'Malawi',
        'MY' => 'Malaysia',
        'MV' => 'Maldives',
        'ML' => 'Mali',
        'MT' => 'Malta',
        'MH' => 'Marshall Islands',
        'MQ' => 'Martinique',
        'MR' => 'Mauritania',
        'MU' => 'Mauritius',
        'YT' => 'Mayotte',
        'MX' => 'Mexico',
        'FM' => 'Micronesia',
        'MD' => 'Moldova',
        'MC' => 'Monaco',
        'MN' => 'Mongolia',
        'ME' => 'Montenegro',
        'MS' => 'Montserrat',
        'MA' => 'Morocco',
        'MZ' => 'Mozambique',
        'MM' => 'Myanmar',
        'NA' => 'Namibia',
        'NR' => 'Nauru',
        'NP' => 'Nepal',
        'NL' => 'Netherlands',
        'NC' => 'New Caledonia',
        'NZ' => 'New Zealand',
        'NI' => 'Nicaragua',
        'NE' => 'Niger',
        'NG' => 'Nigeria',
        'NU' => 'Niue',
        'NF' => 'Norfolk Island',
        'MK' => 'North Macedonia',
        'MP' => 'Northern Mariana Islands',
        'NO' => 'Norway',
        'OM' => 'Oman',
        'PK' => 'Pakistan',
        'PW' => 'Palau',
        'PS' => 'Palestine',
        'PA' => 'Panama',
        'PG' => 'Papua New Guinea',
        'PY' => 'Paraguay',
        'PE' => 'Peru',
        'PH' => 'Philippines',
        'PN' => 'Pitcairn',
        'PL' => 'Poland',
        'PT' => 'Portugal',
        'PR' => 'Puerto Rico',
        'QA' => 'Qatar',
        'RE' => 'Réunion',
        'RO' => 'Romania',
        'RU' => 'Russia',
        'RW' => 'Rwanda',
        'BL' => 'Saint Barthélemy',
        'SH' => 'Saint Helena, Ascension and Tristan da Cunha',
        'KN' => 'Saint Kitts and Nevis',
        'LC' => 'Saint Lucia',
        'MF' => 'Saint Martin',
        'PM' => 'Saint Pierre and Miquelon',
        'VC' => 'Saint Vincent and the Grenadines',
        'WS' => 'Samoa',
        'SM' => 'San Marino',
        'ST' => 'Sao Tome and Principe',
        'SA' => 'Saudi Arabia',
        'SN' => 'Senegal',
        'RS' => 'Serbia',
        'SC' => 'Seychelles',
        'SL' => 'Sierra Leone',
        'SG' => 'Singapore',
        'SX' => 'Sint Maarten',
        'SK' => 'Slovakia',
        'SI' => 'Slovenia',
        'SB' => 'Solomon Islands',
        'SO' => 'Somalia',
        'ZA' => 'South Africa',
        'GS' => 'South Georgia and the South Sandwich Islands',
        'SS' => 'South Sudan',
        'ES' => 'Spain',
        'LK' => 'Sri Lanka',
        'SD' => 'Sudan',
        'SR' => 'Suriname',
        'SJ' => 'Svalbard and Jan Mayen',
        'SE' => 'Sweden',
        'CH' => 'Switzerland',
        'SY' => 'Syria',
        'TW' => 'Taiwan',
        'TJ' => 'Tajikistan',
        'TZ' => 'Tanzania',
        'TH' => 'Thailand',
        'TL' => 'Timor-Leste',
        'TG' => 'Togo',
        'TK' => 'Tokelau',
        'TO' => 'Tonga',
        'TT' => 'Trinidad and Tobago',
        'TN' => 'Tunisia',
        'TR' => 'Türkiye',
        'TM' => 'Turkmenistan',
        'TC' => 'Turks and Caicos Islands',
        'TV' => 'Tuvalu',
        'UG' => 'Uganda',
        'UA' => 'Ukraine',
        'AE' => 'United Arab Emirates',
        'GB' => 'United Kingdom',
        'US' => 'United States',
        'UM' => 'United States Minor Outlying Islands',
        'UY' => 'Uruguay',
        'UZ' => 'Uzbekistan',
        'VU' => 'Vanuatu',
        'VE' => 'Venezuela',
        'VN' => 'Viet Nam',
        'VG' => 'Virgin Islands (British)',
        'VI' => 'Virgin Islands (U.S.)',
        'WF' => 'Wallis and Futuna',
        'EH' => 'Western Sahara',
        'YE' => 'Yemen',
        'ZM' => 'Zambia',
        'ZW' => 'Zimbabwe',
    ];

    /** The supplier form (/ui/purchasing/suppliers/new, /{id}/edit, plan §6.29). */
    public const SUPPLIER_FORM = [
        'title_new' => 'New supplier',
        'title_edit' => 'Change %s',
        'back' => 'Back to %s',
        'invalid' => 'Nothing was saved: some details need correcting (marked below).',
        'active_1' => 'If you change the name, address, e-mail, company details or background check, a reviewer checks it afterwards (you can still order).',
        'active_2' => 'If you change how duty stamps are put on goods from abroad, orders stop until a reviewer approves it.',
        'supplier' => 'Supplier',
        'name' => 'Name (required)',
        'code' => 'Short code (optional)',
        'code_hint' => 'For example ELUX. Leave it empty and CW makes one.',
        'legal_name' => 'Legal name',
        'company_number' => 'Company number',
        'vat_number' => 'VAT number',
        'address' => 'Address',
        'address_line1' => 'Address line 1',
        'address_line2' => 'Address line 2',
        'city' => 'Town or city',
        'postcode' => 'Postcode',
        'country' => 'Country',
        'country_hint' => 'Use the 2-letter code, for example GB for the United Kingdom or CN for China.',
        'contact' => 'Contact',
        'contact_name' => 'Contact name',
        'email' => 'E-mail (orders go here)',
        'phone' => 'Phone',
        'contacts_note' => 'Other contacts',
        'terms' => 'Terms',
        'payment_terms' => 'Payment terms',
        'payment_terms_hint' => 'For example "30 days end of month".',
        'payment_days' => 'Payment days',
        'lead' => 'Delivery time (days from order to delivery)',
        'every' => 'How often you order from them (every … days)',
        'min_order' => 'Smallest order in £',
        'vat' => 'VAT code for their products',
        'abroad' => 'Bought from abroad',
        'abroad_tick' => 'We buy from abroad (tick for any country outside the UK)',
        // CW-1152 (docs/decisions.md NI2): the supplier's deliveries may be booked in before its invoice comes.
        'without_invoice_tick' => 'Can book goods in without the invoice (deliveries are booked in before the invoice comes; book the invoice when it comes)',
        'route' => 'How are UK duty stamps put on the goods, and where? (needed for suppliers abroad)',
        'dd' => 'Background check',
        'dd_on' => 'Date checked',
        'dd_by' => 'Checked by',
        'dd_by_hint' => 'Buyers and reviewers only.',
        'dd_nobody' => 'Not checked yet',
        'you' => '%s (you)',
        'dd_what' => 'What you checked (Companies House, VAT number, duty-stamp registration, references)',
        'dd_next' => 'Check again on',
        'dd_files' => 'Proof documents are added on the supplier\'s page once it is saved.',
        'notes' => 'Notes',
        'save_new' => 'Save as draft',
        'save_new_hint' => 'You can ask a reviewer to approve it next.',
        'save' => 'Save',
        'no_bank' => 'We never keep supplier bank details here: payments stay outside this system.',
        'e_country' => 'Choose the supplier\'s country from the list.',
        'e_abroad' => 'A supplier outside the UK is bought from abroad: tick "We buy from abroad" and say how duty stamps are put on the goods.',
        'e_field' => '%s: %s.',
        // Behaviour item 9 (F382): someone else saved the supplier while this form was open. What was typed stays.
        'changed_meanwhile' => '%s changed this supplier on %s, while you were editing. Nothing was saved. '
            . 'Your changes are kept below, and what they changed is marked. Check it, then press Save again.',
        'theirs_list' => 'What they changed (saving your form now replaces it):',
        'theirs_kept' => 'Changed meanwhile by %s to: %s. Your value is kept here: check which is right.',
        'theirs_taken' => 'Changed meanwhile by %s: their value is filled in here.',
        'theirs_line' => '%s – saved now: %s (%s, %s)',
        'someone' => 'Someone else',
        'ticked' => 'ticked',
        'not_ticked' => 'not ticked',
        'empty' => 'empty',
        // The one-page form's three sections (docs/decisions.md W9.4).
        'sec_details' => 'Details',
        'sec_terms' => 'Terms',
        'sec_dd' => 'Background check',
    ];

    /** Notices after a click on a supplier (SuppliersController::NOTICES). */
    public const SUPPLIER_NOTICE = [
        'arrivals_saved' => 'Saved: what happens to the goods of its invoices on their way.', // pack J
        'arrivals_refused' => 'Not saved: choose how its invoices come in.', // pack J
        'created' => 'Supplier saved as a draft. Add the background check, then press "Ask a reviewer to approve".',
        'created_alone' => 'Supplier saved as a draft. Add the background check, then press "Make it usable".',
        'saved' => 'Saved.',
        'saved_review' => 'Saved. You can still order from it: a reviewer checks the change within 7 days.',
        'saved_route' => 'Saved. How duty stamps are put on the goods changed: no orders to this supplier until a reviewer approves it.',
        'unchanged' => 'Nothing changed.',
        'requested' => 'Sent: a reviewer must approve the supplier before you can order from it.',
        'made_usable' => 'Done: you can order from this supplier now. The second person is switched off, so it is marked "approved alone" until another reviewer gives their OK.',
        'withdrawn' => 'Request cancelled: the supplier is a draft again.',
        'approved' => 'Done: you said OK.',
        'rejected' => 'Done: you said not OK. Your note is kept on the supplier.',
        'deactivated' => 'Stopped: no new order can be confirmed for this supplier.',
        'evidence' => 'Done: the proof document is kept on the supplier.',
        'alone_checked' => 'Done: you gave your OK. The supplier is no longer marked "approved alone".',
    ];

    /** A supplier's products (/ui/purchasing/suppliers/{id}/items, supplier-items/{id}, plan §6.30). */
    public const SUPPLIER_ITEMS = [
        'title' => 'Products from %s',
        'intro' => 'Prices are per pack, in £, without VAT. "Box of 24" means one box holds 24 single items. "Main supplier" means Reorder buys this product from here.',
        'add' => 'Add a product',
        'download' => 'Download for Excel (CSV)',
        'back' => 'Back to %s',
        'none' => 'No products from this supplier yet.',
        'none_text' => 'Press "Add a product" to add the first one.',
        'none_look' => 'When a buyer adds one, it shows here.',
        'product' => 'Product',
        'their_code' => 'Their code',
        'pack' => 'Pack',
        'moq' => 'Smallest order (packs)',
        'steps' => 'Order in steps of',
        'lead' => 'Delivery days',
        'main' => 'Main supplier',
        'per_pack' => 'Price per pack',
        'per_item' => 'Price per item',
        'last_order' => 'Price on last order',
        'merged' => 'Joined into %s',
        'not_used' => 'No longer bought here',
        'yes' => 'Yes',
        'each' => 'each',
        'pack_of' => '%s of %s',
        'supplier_days' => 'the supplier\'s',
        // One supplier's product
        'one_title' => '%s from %s',
        'merged_note' => 'This product was joined into %s. Set the supplier up for that product instead.',
        'supplier_not_active' => 'The supplier is "%s": no order to it can be confirmed until a reviewer approves it.',
        'how' => 'How this supplier sells it',
        'supplier' => 'Supplier',
        'description' => 'Their description',
        'smallest' => 'Smallest order',
        'smallest_line' => '%s packs, in steps of %s',
        'main_yes' => 'Yes (Reorder buys from here)',
        'main_no' => 'No (a backup supplier)',
        'in_use' => 'Still bought here',
        'no' => 'No',
        'price_now' => 'Price now',
        'price_line' => '%s a pack (%s an item), %s on %s',
        'none_yet' => 'none yet',
        'po_price' => 'Price on the last order',
        'po_line' => '%s on %s',
        'make_main' => 'Make this the main supplier for this product',
        'make_main_does' => 'Reorder will buy this product from here. Any other supplier stops being its main supplier.',
        'stop_main' => 'Stop using as main supplier',
        'stop_main_does' => 'Reorder will not know where to order this product until you choose another main supplier.',
        'others' => 'Other suppliers of this product',
        'others_none' => 'None.',
        'price' => 'Record a new price',
        'price_label' => 'Price per pack in £, before VAT',
        'price_on' => 'From (empty = today)',
        'price_note' => 'Note',
        'price_button' => 'Record the price',
        'price_hint' => 'A price older than the price now goes into the history only.',
        'change' => 'Change how this supplier sells it…',
        'code' => 'Their product code',
        'unit' => 'Pack name (box, case, each)',
        'upp' => 'How many single items in one pack',
        'moq_label' => 'Smallest order (packs)',
        'steps_label' => 'Order in steps of (packs)',
        'lead_label' => 'Delivery days (empty = the supplier\'s)',
        'main_tick' => 'Main supplier for this product (Reorder buys from here)',
        'in_use_tick' => 'We still buy this from this supplier (untick to stop)',
        'save' => 'Save',
        'history' => 'Price history',
        'no_history' => 'No price recorded yet.',
        'from' => 'From',
        'items_in_pack' => 'Items in a pack',
        'source' => 'Where it came from',
        'source_po' => 'From order %s',
        'source_manual' => 'Typed in',
        'source_import' => 'From a price list',
        'source_invoice' => 'From a supplier invoice',
        'note' => 'Note',
        'recorded' => 'Recorded',
        'recorded_line' => '%s by %s',
        // Adding one
        'add_title' => 'Add a product to %s',
        'find' => 'Find our product: CW number, barcode or words of its name',
        'find_button' => 'Find',
        'find_first' => 'Find the product first: a CW number (CW-000123), a barcode, or words of its name.',
        'find_none' => 'No product matches "%s". Try fewer words or the barcode.',
        'which' => 'Which product?',
        'already' => 'Already set up with this supplier (%s). Add it again only for a different pack size.',
        'joined' => 'Joined into another product',
        'sells' => 'How the supplier sells it',
        'main_choice' => 'Is this the main supplier for this product?',
        'main_auto' => 'Yes, if it has none yet',
        'main_replace' => 'Yes, replace the current main supplier',
        'main_backup' => 'No, a backup supplier',
        'price_optional' => 'Price (optional)',
        'add_button' => 'Add the product',
        'choose_first' => 'Choose the product first (find it above). Nothing was saved.',
        // The board of a supplier's products (docs/decisions.md W9.3): its groups, their counts, the last row.
        'group_main' => 'Main supplier',
        'group_other' => 'A backup supplier',
        'group_off' => 'No longer bought here',
        'group_one' => '1 product',
        'group_many' => '%s products',
        'add_row' => '+ Add a product',
    ];

    /** Notices after a click on a supplier's product (SupplierItemsController::NOTICES). */
    public const SI_NOTICE = [
        'created' => 'Done: the product is set up with this supplier.',
        'saved' => 'Saved.',
        'unchanged' => 'Nothing changed.',
        'preferred' => 'Done: this is now the main supplier for this product. Reorder buys it from here.',
        'not_preferred' => 'Done: this is no longer the main supplier for this product.',
        'price' => 'Done: the price is recorded.',
        'pack_changed' => 'Saved. The pack size changed, so the price now is the newest one recorded for the new pack (none yet: record it below).',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Products: the product list, the product card, Barcodes to check, change many product cards (IM3)

    /** The product card's fields (ItemCards::FIELDS keys). */
    public const CARD_FIELD = [
        'product_type' => 'Kind of product',
        'liquid_ml' => 'Liquid (ml)',
        'nicotine_mg' => 'Nicotine (mg/ml)',
        'duty_liable' => 'Vaping duty applies',
        'single_use' => 'Single-use vape',
        'ecid' => 'ECID / GB-ID',
        'manufacturer' => 'Manufacturer',
        'brand' => 'Brand',
        'flavour' => 'Flavour',
        'discontinued' => 'Not sold any more',
    ];

    /** The product list (/ui/items/cards). */
    public const CARDS = [
        // The rules about warnings and blocks are the "?" beside the heading (HELP card_rules), named by this.
        'rules_label' => 'Warning and Blocked',
        'summary_products' => '%s products, %s holding stock',
        'summary_cards' => '%s with a product card, %s confirmed (%s of those holding stock)',
        'summary_states' => '%s with a warning, %s blocked, %s not sold any more',
        'search' => 'Find a product by its CW number, barcode, name, brand or flavour',
        'search_placeholder' => 'Name, brand, flavour, CW number',
        'clear_search' => 'Clear the search',
        'card' => 'Product card',
        'kind' => 'Kind of product',
        'any' => 'Any',
        'not_set' => 'Not set',
        'filter_unconfirmed' => 'Not confirmed (no card, or not confirmed yet)',
        // The filter's tick boxes say what they keep; the chips of the filters that are on use the short words above them.
        'only_stock' => 'Only products holding stock',
        'only_warnings' => 'Only products with a warning or a block',
        'only_blocked' => 'Only blocked products',
        'only_discontinued' => 'Only products not sold any more',
        'apply' => 'Show the products',
        'stock' => 'Holds stock',
        'warnings' => 'Warning or blocked',
        'blocked' => 'Blocked',
        'blocked_hint' => '(take these off sale on the website by hand)',
        'discontinued' => 'Not sold any more',
        'showing' => 'Showing only:',
        'chip_card' => 'Product card: %s',
        'chip_kind' => 'Kind of product: %s',
        'remove_filter' => 'Remove this filter',
        'filter' => 'Show',
        'filters_on' => 'filters on', // after the Show control's count (DC27)
        'download' => 'Download these for Excel (CSV)',
        'import' => 'Change many product cards',
        'none' => 'No product matches these filters.',
        'none_text' => 'Remove a filter above, or show every product.',
        'none_search' => 'No product matches "%s".',
        'none_search_text' => 'Check the spelling, or try fewer words. A CW number or a barcode also works.',
        'none_all' => 'No warehouse products yet.',
        'clear' => 'Show every product',
        // The list's own heading (the page's is "All products"), then how many and in what order.
        'list' => 'Products',
        'list_found' => 'Products found',
        'order' => 'Most stock first.',
        'total_one' => '1 product.',
        'total_many' => '%s products.',
        'page' => 'Page %s of %s',
        'product' => 'Product',
        'held' => 'Stock held',
        'ml' => 'ml',
        'mg' => 'mg/ml',
        'duty' => 'Duty',
        'single_use' => 'Single-use',
        'flavour' => 'Flavour',
        'from_file' => 'from a file, not confirmed',
        'state' => 'Card',
        'blocked_line' => 'Blocked: %s',
        'warning_line' => 'Warning: %s',
        'previous' => 'Previous',
        'next' => 'Next',
        // The board (wave w11, docs/decisions.md W11.1): the products grouped by their card, the filters plain inputs in the Show row, one Clear.
        'group_check' => 'Not confirmed yet',
        'group_one' => '1 product',
        'group_many' => '%s products',
        'any_card' => 'Every product',
        'any_kind' => 'Any kind of product',
        'clear_filters' => 'Clear',
        'fill_col' => 'Action',
        'fill_button' => 'Fill in the card',
    ];

    /**
     * Items' three store columns (the owner, 17 Nov 2026: "add 3 small extra column with alt, vpg, vbig should show icons just icons to know if
     * it is connected or not"; docs/decisions.md IL3): each column's heading by store code (CW\Catalogue\ItemCardList::STORES; the store's
     * full name, Words::SITE, is its hover title), and the words of a cell's icon, which are its label for a screen reader and its hover title:
     * the store's name and whether the item is linked there, with how many of the store's website products are linked to it.
     */
    public const ITEM_LINKS = [
        'col_electrofag' => 'Alt',
        'col_vapeandgo' => 'VPG',
        'col_vapebig' => 'VBig',
        'on' => '%s: connected (%s)',
        'on_hold' => '%s: connected, on hold (%s)',
        'off' => '%s: not connected',
        'one' => '1 website product',
        'many' => '%s website products',
    ];

    /** A product card's state (ItemCardList::STATES keys and the card section). */
    public const CARD_STATE = [
        'all' => 'Any',
        'none' => 'No card yet',
        'unconfirmed' => 'Not confirmed',
        'changed' => 'Changed since it was confirmed',
        'confirmed' => 'Confirmed',
        'warned' => 'Warning',
        'blocked' => 'Blocked',
    ];

    /** The product card section of a product page and its form (/ui/items/{id}, /ui/items/{id}/card). */
    public const CARD = [
        'title' => 'Product card',
        'hint' => 'The legal and buying details.',
        'none' => 'Nothing has been filled in for this product yet.',
        'confirmed' => 'Confirmed by %s on %s.',
        'changed' => 'Last changed by %s on %s: confirm it again. A rule the last confirmation blocked keeps blocking the product until then, whatever '
            . 'the details say now. A rule broken since is a warning until then.',
        'unconfirmed' => 'Last changed by %s on %s. Until a person confirms the details, a rule they break is a warning only.',
        'blocked' => 'Blocked: Reorder never suggests it, an order with it cannot be confirmed, and a delivery of it cannot be booked in. It is still on sale '
            . 'on the website: take it off by hand. A website whose stock link is on shows it as Out-Of-Stock by itself.',
        'still_blocked' => 'the details no longer say so, but the block stays until someone confirms the card again',
        'warning' => 'Warning: if these details are right, confirming them blocks the product.',
        'not_known' => 'not known',
        'from_file' => 'from a file, not confirmed',
        'fill_in' => 'Fill in the product card',
        'missing' => 'Before the card can be confirmed, fill in: %s.',
        'acknowledge' => 'I checked the packaging: these details are right, and the product breaks the rules above, so it will be blocked.',
        'confirm' => 'Confirm the card: these details are right',
        'file_flavour' => 'The flavour "%s" came from a file.',
        'confirm_flavour' => 'Confirm this flavour',
        'suggestions' => 'Suggestions',
        'no_suggestions' => 'Nothing to suggest: the matching and the matched website products say nothing the card does not already have.',
        'suggestions_text' => 'From what the matching knows and the matched website products. Nothing is used until you press "Use this".',
        'disagree' => 'The sources disagree on %s: check the box.',
        'field' => 'Detail',
        'suggestion' => 'Suggestion',
        'says_so' => 'Says so',
        'use' => 'Use this',
        'src_identity' => 'what the matching read from the website names',
        'src_listing' => 'website product "%s" (%s, option %s)',
        'src_listing_untitled' => 'website product (%s, option %s)',
        'disposable' => 'Called a "disposable" by: %s. Whether it is SINGLE-USE is for a person to answer from the box (many "disposable-style" devices sold since '
            . 'June 2025 are rechargeable and refillable): it is never filled in from this.',
        'history' => 'History of the card (%s)',
        'h_line' => '%s · %s: %s',
        'h_confirmed' => 'confirmed',
        'h_confirmed_blocked' => 'confirmed (blocked: %s)',
        'h_confirmed_lifted' => 'confirmed (block lifted: %s)',
        'h_used' => 'used a suggestion: %s',
        'h_imported' => 'imported from a file: %s',
        'h_empty' => '(empty)',
        'flavour_status' => 'flavour checked',
        // The form
        'form_title' => 'Product card of %s',
        'back' => 'Back to %s',
        'form_intro' => 'Fill in what the box or the supplier says. Leave a field empty when nobody knows yet. Nothing here is filled in by itself: '
            . 'suggestions are on the product page, each with its own button.',
        'invalid' => 'Nothing was saved: some details need correcting (marked below).',
        'changed_meanwhile' => 'What changed meanwhile (your form still shows what you typed; saving it now replaces these):',
        'changed_line' => '%s: %s',
        'is_confirmed' => 'This card is confirmed. Changing a legal detail makes it "not confirmed" until someone confirms it again. A rule the confirmation blocked '
            . 'keeps blocking the product until then, even when you correct the detail. A rule your change breaks is a warning until someone confirms the card.',
        'was_confirmed' => 'This card was confirmed before. A rule that confirmation blocked keeps blocking the product until someone confirms the card again.',
        'what' => 'What it is',
        'kind_unknown' => 'Not known',
        'ml_hint' => 'A bottle\'s contents, or what a tank, pod or device holds; to 0.1 ml, for example 10 or 2. For a device or kit sold without a tank or pod: 0.',
        'mg_hint' => '0 for nicotine-free. A percentage is fine: 2% = 20 mg/ml.',
        'duty' => 'Vaping duty applies',
        'duty_yes' => 'Yes',
        'duty_yes_hint' => 'All vaping liquids from 1 Oct 2026, nicotine-free included.',
        'no' => 'No',
        'unknown' => 'Not known yet',
        'single' => 'Single-use vape?',
        'single_text' => 'A person answers this from the box: it is never assumed from the word "disposable". Single-use vapes may not be sold in the UK, so "yes" '
            . 'blocks the product once the card is confirmed.',
        'single_yes' => 'Yes, single-use',
        'single_no' => 'No (rechargeable and refillable, or not a device)',
        'maker' => 'Who makes it',
        'ecid_hint' => 'The notification number on the box or on the MHRA list, for example 12345-16-12345.',
        'brand_hint' => 'As on the box.',
        'flavour_hint' => 'A flavour you type here is taken as checked.',
        'flavour_file' => 'From a file, not confirmed. Saving this form leaves it so: confirm it on the product page, or type the right one.',
        'buying' => 'Buying',
        'discontinued' => 'Not sold any more: never suggest it on Reorder',
        'discontinued_hint' => 'A buyer can still order it on purpose.',
        'save' => 'Save the product card',
        'cancel' => 'Cancel',
        'saved_twice' => 'You already saved this form once. What you typed is kept below: check it and press Save again.',
    ];

    /** A refusal on the product card, its import and the barcodes, by error code (the catalogue services' messages stay the API's). */
    public const CARD_ERROR = [
        'card_changed' => 'Not saved: someone changed this product card while you had it open. Your form still shows what you typed: check what changed below, then save again.',
        'card_changed_page' => 'Nothing was changed: someone changed this product card meanwhile. Look at it again.',
        'no_card' => 'Not confirmed: nothing is filled in for this product yet. Fill in the product card first.',
        'card_incomplete' => 'Not confirmed: fill in %s first.',
        'card_breaches' => 'Not confirmed: these details break the law (%s). Confirming them BLOCKS the product. Tick "I checked the packaging" to confirm all the same, '
            . 'or correct the details.',
        'admin_cannot_edit' => 'Admin cannot change product cards or barcodes. Nothing was changed.',
        'merged_item' => 'Nothing was changed: this product was joined into another one. Change that product instead.',
        'proposal_gone' => 'Nothing was changed: that suggestion is no longer offered (the card or its website products changed). Look again.',
        'review_closed' => 'Nothing was changed: this was decided already. Reload the page.',
        'form_already_saved' => 'You already saved this form once. What you typed is kept below: check it and press Save again.',
        'bad_units' => 'Items per scan is a whole number from 1 (one item) to %s (for example 10 for an outer case of 10). Nothing was saved.',
        // The barcode services' refusals, in the page's words (their messages stay the API's).
        'bad_decision' => 'Choose one of the answers listed for this barcode. Nothing was saved.',
        'barcode_exists' => 'This product has this barcode already. Nothing was changed.',
        'barcode_on_other_item' => 'This barcode belongs to %s already, and a barcode belongs to one product. If it belongs here, remove it from %s first. '
            . 'If both products\' website products carry it, decide it in Barcodes instead. Nothing was changed.',
        // A product's name (ItemNames; docs/decisions.md IR2).
        'name_empty' => 'Not saved: the name is empty. Type the new name.',
        'name_too_long' => 'Not saved: a name is at most %s characters, and this one has %s. Make it shorter.',
        'name_not_plain' => 'Not saved: the name must be plain text on one line, without tabs or hidden characters. Type it again.',
        'name_changed' => 'Not saved: someone changed this product\'s name while you had the page open. It is now "%s". What you typed is kept below: '
            . 'check it and save again.',
        // "Change many product cards": a file with columns the import does not know.
        'unknown_columns' => 'Nothing was imported: the file has columns the product cards do not have: %s. Use the columns of the downloaded product list.',
    ];

    /**
     * The selling mode on the websites, on a product page (IM10, SellingModeController): what each website shows for a product whose
     * stock is not counted yet. The mode names (In-Stock, From-Warehouse, Out-Of-Stock) are the websites' own labels, kept as they are.
     */
    public const SELLING = [
        'title' => 'Selling mode on the websites',
        'counted' => 'This product\'s stock is counted and protected (%s), so every website sells it by that rule.',
        'legacy' => 'Until this product\'s stock is counted, each website can have its own selling mode. A website takes it from here only once its stock '
            . 'link is on; until then this is what it will get.',
        'blocked' => 'Blocked by its product card: every website whose stock link is on shows it as Out-Of-Stock, whatever the mode below.',
        'website' => 'Website',
        'link' => 'Stock link',
        'listings' => 'Website products',
        'mode' => 'Selling mode it gets',
        'threshold' => 'Low-stock warning at',
        'set_by' => 'Set by',
        'receipts' => 'deliveries set it',
        'on' => 'on',
        'off' => 'off',
        'none_linked' => 'none matched',
        'unlinked' => 'nothing (no website product matched)',
        'own' => 'the website keeps its own',
        'backorders' => '+ back-orders',
        'before' => 'before: %s',
        'site_own' => 'the website\'s own',
        'never_set' => 'never set here',
        'by_receipt' => 'a delivery',
        'by_switch' => 'the switch',
        'change' => 'Change the selling mode',
        'on_sites' => 'On these websites',
        'all_sites' => 'All websites',
        'optional' => '(optional: leave it empty to keep it)',
        'why' => 'Why',
        'save' => 'Save the selling mode',
        // The plain-words pass of the section (U89).
        'help_label' => 'selling mode',
        'link_on' => 'Stock link on',
        'link_off' => 'Stock link off',
        'link_waiting' => 'Stock link switched on: starts when the website connection is live',
        'option' => 'option %s',
        'option_sale' => 'option %s (%s)',
        'mode_meaning' => '%s: %s',
        'why_hint' => '3 to 500 characters, for example: back in stock from the next delivery.',
        'save_does' => 'Each ticked website whose stock link is on takes it the next time it reads the warehouse stock.',
        'set_line' => '%s, %s, %s',
        // T-556 step 2, option A (the owner, 16 Nov 2026): give a website its own selling mode back; and each website product's own mode.
        'website_decides' => 'Let the website decide',
        'website_decides_meaning' => 'staff set the selling mode on the website itself',
        'by_website' => 'given back to the website',
        'site_now' => 'Mode on the website now',
        'site_not_known' => 'not known yet',
        'site_none' => 'no selling mode set',
        'site_threshold' => 'low-stock warning at %s',
        'site_as_of' => 'the website said so on %s',
    ];

    /** The selling-mode switch's refusals in words, by the service's error code (SiteModes::set; ItemCardsController::plain). */
    public const SELLING_ERROR = [
        'bad_mode' => 'Choose In-Stock, From-Warehouse, Out-Of-Stock or "Let the website decide". Nothing was changed.',
        'bad_reason' => 'Say why the selling mode changes, in 3 to 500 characters. Nothing was changed.',
        'bad_threshold' => 'The low-stock warning is a whole number from 0 to %s, or empty to keep it. Nothing was changed.',
        'no_sites' => 'Tick the websites the selling mode is for, or "All websites". Nothing was changed.',
        'unknown_site' => 'One of the ticked websites does not exist any more. Reload the page. Nothing was changed.',
        'protected_item' => 'Nothing was changed: this product\'s stock is counted and protected, so every website sells it by its stock rule. Change the stock rule instead.',
        'selling_mode_changed' => 'Nothing was changed: someone changed this product\'s selling mode a moment ago. Look at it again.',
    ];

    /** Notices after the selling-mode form (SellingModeController::NOTICES). */
    public const SELLING_NOTICE = [
        'selling_mode_set' => 'Selling mode saved. Each website whose stock link is on takes it the next time it reads the warehouse stock.',
        'selling_mode_unchanged' => 'Nothing changed: the ticked websites already had this selling mode.',
        'selling_mode_website' => 'Saved: the ticked websites now decide this product\'s selling mode themselves. Staff can change it on each website.',
    ];

    /**
     * channel.mode => how far a website's connection to the warehouse is (the selling-mode table). Not the stock link: that is CW's
     * site writer switch, and it writes only while the connection is live (SellingModeController::vars).
     */
    public const SITE_SYNC = [
        'off' => 'website connection not started',
        'shadow' => 'website connection on trial',
        'live' => 'website connection live',
    ];

    /** Notices after a click on a product page (ItemController::NOTICES). */
    public const CARD_NOTICE = [
        'card_saved' => 'Saved: the product card.',
        'card_saved_unconfirmed' => 'Saved. A legal detail changed, so the card is no longer confirmed: check it and confirm it again.',
        'card_unchanged' => 'Nothing changed.',
        'accepted' => 'Done: the product card now has this suggestion.',
        'confirmed' => 'Confirmed: the product card. If a person confirms details that break a rule, the product is blocked instead of warned about.',
        'confirmed_blocked' => 'Confirmed. The product breaks a rule, so it is now BLOCKED: Reorder never suggests it, an order with it cannot be confirmed, '
            . 'and a delivery of it cannot be booked in. It is still on sale on the website: take it off by hand. A website whose stock link is on shows it as '
            . 'Out-Of-Stock by itself. It stays blocked until someone corrects the card and confirms it again.',
        'confirmed_lifted' => 'Confirmed. The details no longer break the rules the last confirmation blocked, so the product is no longer blocked.',
        'already_confirmed' => 'The product card was already confirmed.',
        'barcode_added' => 'Done: the barcode is added.',
        'barcode_added_unusable' => 'Added, but it cannot be used yet: it waits in Barcodes.',
        'barcode_removed' => 'Done: the barcode is removed. The barcode sync will not add it back to this product.',
        'units_saved' => 'Saved: items per scan.',
        'units_unchanged' => 'Nothing changed.',
        'decided' => 'Done. The barcode sync will not ask about this barcode and product again unless something changes.',
        'name_saved' => 'Saved: the name. Only CW\'s name changed: the websites keep their own product names.',
        'name_unchanged' => 'Nothing changed: the product already has this name.',
    ];

    /** Change many product cards (/ui/items/cards/import). */
    public const CARD_IMPORT = [
        'back' => 'Back to the product list',
        'how' => 'Download the product list for Excel, fill in the columns, save it as CSV and import it here. Check it first: nothing is saved until you choose '
            . '"Save the changes", and a file with any problem changes nothing at all.',
        'checked' => 'Checked (nothing was saved): %s',
        'imported' => 'Imported: %s',
        'not_imported' => 'Nothing was imported: %s',
        'counts' => '%s rows: %s %s, %s unchanged, %s problems.',
        'would_change' => 'cards would change',
        'changed' => 'cards changed',
        'ignored' => 'Read past (the download\'s own columns, never imported): %s.',
        'run' => 'Import number %s.',
        'fix' => 'Correct these and import the whole file again:',
        'fix_first' => 'Correct these and import the whole file again (the first %s of %s are shown):',
        'row' => 'Row %s: %s',
        'row_code' => 'Row %s (%s): %s',
        'row_column' => 'Row %s (%s), %s: %s',
        'what_changed' => 'What changed (%s)',
        'what_would' => 'What would change (%s)',
        'change_line' => 'Row %s: %s · %s',
        'unconfirmed' => 'no longer confirmed',
        'file' => 'The file',
        'file_label' => 'CSV file',
        'file_hint' => 'Up to %s MB, and up to %s products changed in one import. Unchanged rows cost nothing, so a whole download is fine. For more changes, import it in parts.',
        'check' => 'Check only: show what would change, save nothing',
        'apply' => 'Save the changes',
        'button' => 'Import',
        'columns' => 'The columns',
        'col_code' => 'The CW number (CW-000123). Required.',
        'col_version' => 'From the download. When it is filled in, a row whose card someone changed since the download is refused, not overwritten.',
        'col_kind' => 'One of: %s.',
        'col_numbers' => 'Liquid to 0.1 ml; nicotine in mg/ml, or a percentage (2% = 20 mg/ml); yes or no for duty, single-use and not sold any more.',
        'col_rest' => 'An empty cell changes nothing (clear a value on the product page). A flavour from a file is "not confirmed" until someone confirms it '
            . 'on the product page. A file never confirms a card.',
        'no_file' => 'Choose the CSV file to import. Nothing was imported.',
        'too_large' => 'The file is too big (over %s MB). Nothing was imported. Import it in parts (filter the download by brand or by stock).',
        'upload_failed' => 'The file did not arrive completely. Nothing was imported: try again.',
    ];

    /** Barcodes on a product page and Barcodes to check (/ui/items/barcodes). */
    public const BARCODE = [
        'title' => 'Barcodes',
        'none' => 'No barcode is known for this product.',
        'barcode' => 'Barcode',
        'units' => 'Items per scan',
        'units_of' => 'Items per scan of %s',
        'source' => 'Where it came from',
        'usable' => 'Can be used',
        'yes' => 'Yes',
        'no' => 'No',
        'outer' => 'outer case',
        'save' => 'Save',
        'remove' => 'Remove…',
        'remove_text' => 'Removes %s from %s. The barcode sync will not add it back to this product (adding it by hand stays possible).',
        'remove_why' => 'Why (optional)',
        'remove_button' => 'Remove this barcode',
        'open_reviews' => 'Waiting in Barcodes:',
        'add' => 'Add a barcode',
        'add_hint' => 'Scan or type it',
        'add_units' => 'Items per scan',
        'add_button' => 'Add barcode',
        'add_text' => 'An outer case has its own barcode with the items it holds ("this barcode = 10 items"). A barcode belongs to one product.',
        'open_other' => 'Open %s',
        'that_product' => 'that product',
        // Barcodes to check
        'open' => 'Waiting (%s)',
        'decided' => 'Decided',
        'find' => 'Barcode',
        'find_button' => 'Find',
        'nothing' => 'Nothing to decide.',
        'nothing_text' => 'When the barcode sync cannot place a barcode, it shows here.',
        'nothing_decided' => 'Nothing decided yet.',
        'on_product' => 'On product',
        'in_stock' => '(%s in stock)',
        'joined' => 'joined into %s',
        'joined_note' => 'This product was joined into the website product\'s product, and the barcode came with it: moving it there is the usual answer (chosen below).',
        'removed_from' => 'Removed from',
        'carried_by' => 'On a website product of',
        'website_product' => 'Website product',
        'listing_line' => '%s, %s (1 sale = %s; now: %s)',
        'per_scan' => '%s per scan',
        'now' => 'Now',
        'now_none' => 'No product has it',
        'now_line' => 'On %s, %s per scan, %s',
        'can_use' => 'can be used',
        'cannot_use' => 'cannot be used',
        'found' => 'Found',
        'found_line' => '%s by %s',
        'found_cw' => 'Set up by CW on %s',
        'decision' => 'Decided',
        'decision_line' => '%s · %s · %s',
        'decide' => 'Decide',
        'units_label' => 'Items per scan',
        'units_hint_listing' => 'When it is added or moved. Empty = the website product\'s %s.',
        'units_hint_now' => 'When it is added or moved. Empty = as it is now.',
        'note' => 'Note (optional)',
        'save_decision' => 'Save the decision',
        'limit' => 'The first %s are shown.',
        'set_up' => 'set up by CW',
        // The inbox (wave w11, docs/decisions.md W11.8): the list on the left, one barcode open.
        'show' => 'Show',
        'clear' => 'Clear',
        'list' => 'Barcodes to decide',
        'state_open' => 'Waiting',
        'state_decided' => 'Decided',
        'place' => '%s of %s',
        'next_one' => 'Next: %s',
        'last_one' => 'The last one in this list.',
        'row_carried' => 'On a website product of %s',
        'row_removed' => 'Removed from %s',
    ];

    /** Where a barcode came from (sku_barcode.source). */
    public const BARCODE_SOURCE = [
        'manual' => 'Added by a person',
        'listing_sync' => 'From a website product',
        'origin_listing' => 'From the website product it was made from',
        'review' => 'From Barcodes',
        'reband' => 'From the computer check',
        'in_review' => 'waits in Barcodes',
    ];

    /** Why a barcode waits in Barcodes (BarcodeReviews::REASONS keys). */
    public const BARCODE_REASON = [
        'on_another_item' => 'On another product',
        'multipack_listing' => 'Pack or single item?',
        'removed' => 'Removed by a person',
    ];

    /** The answers in Barcodes (BarcodeReviews::DECISIONS and RECORDED keys). */
    public const BARCODE_DECISION = [
        'keep_holder' => 'It belongs to the product that has it (the website product carries a wrong barcode)',
        'move' => 'It belongs to the website product\'s product: move it there',
        'unusable' => 'Shared by both: keep it, but do not use it',
        'add' => 'Add it to the website product\'s product',
        'dismiss' => 'Do not add it',
        'removed' => 'Removed from the product',
        'moved_away' => 'Moved to another product in Barcodes',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Deliveries (IM6 Receive + invoice, the goods-in bench, incidents; docs/decisions.md I125-I179, U85-U90). A receipt is a
    // "delivery" (one supplier invoice), posting it is "booking it in", units are "items", MAIN is "into stock", VERIFY is
    // "set aside to check", UNSTAMPED is "the unstamped quarantine". The services' messages stay theirs (Ui\ReceiptWords says
    // the plan's problems and warnings again in these words; a sentence it does not know is shown as the service wrote it).

    /** A delivery's state (document.status of a GRN). */
    public const RECEIPT_STATE = [
        'draft' => 'Not booked in yet',
        'awaiting_approval' => 'Waiting for OK',
        'posted' => 'Booked in',
        'reversed' => 'Taken back',
        'cancelled' => 'Cancelled before booking in',
    ];

    /** How far the goods-in bench got with a delivery that is not booked in yet (bench list, editor, receipts list). */
    public const BENCH_STATE = [
        'todo' => 'Not checked yet',
        'part' => 'Being checked',
        'done' => 'Checked',
        'refused' => 'Paperwork not right',
    ];

    /** Where an incident's items went (Incidents::DISPOSITIONS keys). */
    public const INCIDENT_WHERE = [
        'verify' => 'Set aside to check',
        'quarantine' => 'In the unstamped quarantine',
        'refused' => 'Refused at the door',
        'not_received' => 'Not delivered',
    ];

    /** The kind of problem an incident is (Incidents::KINDS keys). */
    public const INCIDENT_KIND = [
        'unstamped' => 'No duty stamp',
        'damaged' => 'Damaged',
        'wrong_item' => 'Wrong product',
        'short' => 'Short (not delivered)',
        'over' => 'Extra (more than the paperwork)',
    ];

    /** incident.status. */
    public const INCIDENT_STATE = [
        'open' => 'Open',
        'resolved' => 'Dealt with',
        'dismissed' => 'Nothing needed',
    ];

    /** What a file attached to a delivery is (GoodsReceipts::FILE_ROLES keys). */
    public const RECEIPT_FILE = [
        'supplier_invoice' => 'Supplier invoice (PDF or photo)',
        'delivery_note' => 'Delivery note',
        'photo' => 'Photo',
        'evidence' => 'Duty proof (made or imported before 1 Oct 2026)',
    ];

    /** The kind of UK duty stamp (ReceiptPlan::STAMP_TYPES keys). */
    public const STAMP_TYPE = [
        'digital' => 'Digital stamp',
        'transitional' => 'Transitional stamp',
    ];

    /** What happens to the unstamped items of a line (GoodsReceipts::UNSTAMPED_ACTIONS). */
    public const UNSTAMPED_ACTION = [
        'quarantine' => 'Keep them apart in the unstamped quarantine (they go back to the supplier)',
        'refuse' => 'Refuse them at the door (not taken in)',
        'accept_pre_october' => 'Take them in on the supplier\'s proof they were made or imported before 1 Oct 2026 (sell, send back or destroy them by 31 Mar 2027)',
    ];

    /** Why a delivery gives a product its selling mode (the mode's source: SellingModes, ReceivingController). */
    public const MODE_SOURCE = [
        'last' => 'its last mode',
        'previous' => 'its mode before it went Out-Of-Stock',
        'fallback' => 'no earlier mode known',
        'chosen' => 'chosen on this delivery',
        'kept' => 'kept: none of it went into stock',
    ];

    /** The websites' three selling modes, what each means (their names are the websites' own labels and stay). */
    public const MODE_MEANING = [
        'In-Stock' => 'sells whatever the stock figure says',
        'From-Warehouse' => 'sells while there is stock',
        'Out-Of-Stock' => 'does not sell',
    ];

    /** Receive + invoice: the list of deliveries and "Start a new delivery" (receipts.php). */
    public const RECEIVING = [
        'how' => 'How a delivery goes',
        'how_1' => 'The purchasing desk starts a delivery for each supplier invoice: copy the purchase order, import the supplier\'s sheet, or scan the products.',
        'how_2' => 'Goods in checks the goods against the paperwork: the UK duty stamp, and anything short, extra, damaged or wrong.',
        'how_3' => 'The desk attaches the invoice (a PDF or a photo) and books the delivery in. The stock is added at once.',
        'how_4' => 'A reviewer checks it within 3 days. Each problem found becomes an incident to close.',
        'posting_label' => 'book in',
        'new' => 'Start a new delivery',
        'new_text' => 'One delivery for each supplier invoice. Choose the purchase order it is against, or only the supplier.',
        'no_supplier' => 'No supplier to receive from yet',
        'no_supplier_text' => 'A buyer adds the supplier, and a reviewer approves it, before anything can be received from it.',
        'po' => 'Against a purchase order (optional)',
        'no_po' => 'No purchase order',
        'po_option' => '%s · %s · %s items still to come (%s)',
        'supplier' => 'Supplier (not needed with a purchase order)',
        'po_supplier' => 'The order\'s supplier',
        'not_ready' => '%s (%s)',
        'invoice' => 'Supplier invoice number (you can add it later)',
        'copy' => 'Copy the order\'s lines still to come (then change what arrived differently)',
        'start' => 'Start the delivery',
        'show' => 'Show',
        'all' => 'All deliveries',
        'any_supplier' => 'Any supplier',
        'search' => 'Number, invoice or order',
        'filter' => 'Filter',
        'sample' => 'A sample supplier sheet (CSV)',
        'total_one' => '1 delivery, newest first.',
        'total_many' => '%s deliveries, newest first.',
        'state_checked' => 'Checked, not booked in yet',
        'state_refused' => 'Paperwork not right, not cancelled yet',
        'none' => 'No deliveries yet',
        'none_desk' => 'Start the first one above when goods arrive.',
        'none_text' => 'Deliveries appear here once the purchasing desk starts them.',
        'none_filter' => 'No delivery matches',
        'none_filter_text' => 'Change the filter, or clear it to see every delivery.',
        'clear' => 'Show all deliveries',
        'delivery' => 'Delivery',
        'status' => 'Status',
        'arrived' => 'Arrived',
        'size' => 'Size',
        'bench' => 'Checked',
        'check' => 'Reviewer check',
        'problems' => 'Problems',
        'open' => 'Open',
        'no_number' => 'No number yet (not booked in)',
        'invoice_no' => 'invoice %s',
        'no_invoice' => 'no invoice number yet',
        'order_no' => 'order %s',
        'paper' => 'Keyed from a paper sheet',
        'size_one' => '1 line, %s items',
        'size_many' => '%s lines, %s items',
        'open_incidents_one' => '1 incident open',
        'open_incidents' => '%s incidents open',
        'limit' => 'Only the newest %s are shown: narrow the filter.',
    ];

    /** One delivery: the read-only page (receipt.php), the editor (receipt_edit.php) and the files (receipt_files.php). */
    public const RECEIPT = [
        'title' => '%s – %s',
        'title_draft' => 'Delivery from %s (not booked in yet)',
        'draft_ref' => 'delivery #%s (not booked in yet)',
        'title_plain' => 'Delivery from %s',
        'to_bench' => 'Check it',
        'draft_look' => 'This delivery is not booked in yet. %s keyed it; anyone who receives goods can change it, check it and book it in.',
        'reversed_by' => 'Taken back by %s: its stock, what it received against the order and its incidents were taken back.',
        'open_reversal' => 'Open its record',
        'rejected' => 'A reviewer said this delivery is not OK.',
        // The reviewer's box (the review of a booked-in delivery, or of its reversal).
        'check_title' => 'Check this delivery',
        'check_reversal_title' => 'Check this reversal',
        'check_text' => 'Booked in on %s by %s. Check it by %s.',
        'check_text_reversal' => 'Taken back on %s by %s. Check it by %s.',
        'late' => 'Late',
        'ok' => 'OK: it is right',
        'ok_does' => 'The check is closed. Nothing else changes.',
        'not_ok' => 'Not OK: take the delivery back',
        'not_ok_does' => 'The delivery is taken back: its stock, what it received against the order and its incidents. The desk keys it again if the goods are here.',
        'not_ok_reversal' => 'Not OK (recorded only)',
        'not_ok_reversal_does' => 'Your answer is recorded. Nothing changes: a reversal is never undone. The desk keys the delivery again if needed.',
        'note_optional' => 'Note (optional)',
        'why_not_ok' => 'Why it is not OK (needed)',
        // Pack PO (PO8): a delivery of an order closed afterwards is taken back like any other.
        'po_closed' => '%s was closed after this delivery. "Not OK" takes the delivery back; the order stays closed while some of it is still delivered, '
            . 'and waits for the goods again when none is.',
        // Pack PO (PO10, review finding 6): one supplier invoice that covers more than one delivery of the same order.
        'split_title' => 'One invoice for more than one delivery?',
        'split_offer' => 'This invoice number is already on another delivery of %s. If the supplier sent one invoice for several deliveries of that order, '
            . 'say that this is a later delivery on it.',
        'split_button' => 'Yes: this is a later delivery on the same invoice',
        'split_hint' => 'If it is the same delivery keyed twice, do not press it: cancel one of the two deliveries instead.',
        'split_part' => '(delivery %s on this invoice)',
        // The facts.
        'about' => 'About this delivery',
        'invoice' => 'Supplier invoice',
        'invoice_dated' => '%s, dated %s',
        'no_invoice' => 'Not typed in yet',
        'invoice_to_come' => 'Invoice still to come', // CW-1152 (NI4): booked in without its supplier invoice, none bills it yet
        'delivery_note' => 'Delivery note',
        'po' => 'Purchase order',
        'no_po' => 'None',
        'arrived' => 'The goods arrived',
        'paper' => 'Keyed from a paper receiving sheet',
        'bench' => 'Checked when it arrived',
        'bench_not_yet' => 'Not done yet',
        'bench_ok' => 'Paperwork matches the boxes',
        'bench_not_ok' => 'Paperwork does NOT match the boxes',
        'bench_when' => '%s, %s',
        'keyed_by' => 'Keyed by',
        'booked' => 'Booked in',
        'booked_when' => '%s by %s',
        'check' => 'Reviewer check',
        'cancelled' => 'Cancelled',
        'cancelled_when' => '%s by %s: %s',
        'note' => 'Note',
        // Where the items went.
        'where' => 'Where the items went',
        'where_draft' => 'Where the items will go when it is booked in',
        'where_label' => 'where the items go',
        'into_stock' => 'Into stock',
        'set_aside' => 'Set aside to check',
        'quarantine' => 'Unstamped quarantine',
        'refused' => 'Refused at the door',
        'short' => 'Short (not delivered)',
        'value' => 'Value (no VAT)',
        'duty' => 'Expected duty',
        'duty_note' => '%s (for information only: 22p a ml, rounded down for each item)',
        'size' => 'On the paperwork',
        'size_one' => '1 line, %s items',
        'size_many' => '%s lines, %s items',
        // The lines.
        'lines' => 'Products on this delivery',
        'line' => 'Line %s',
        'product' => 'Product',
        'their_code' => 'their code %s',
        'pack' => 'Pack',
        'packs' => 'Packs',
        'items' => 'Items',
        'per_pack' => 'Price a pack',
        'per_pack_edit' => 'Price a pack (£, for now)',
        'line_value' => 'Value',
        'order_line' => 'Order line',
        'order_line_no' => 'line %s',
        'not_against' => 'not against the order',
        'went' => 'Where they went',
        'will_go' => 'Where they will go',
        'went_stock' => '%s into stock',
        'went_aside' => '%s set aside to check',
        'went_quarantine' => '%s to the unstamped quarantine',
        'went_refused' => '%s refused at the door',
        'went_short' => '%s short (not delivered)',
        'duty_stamp' => 'Duty stamp',
        'selling' => 'Selling mode',
        'selling_edit' => 'Selling mode when booked in',
        'reaches' => 'The selling mode chosen here reaches %s when the delivery is booked in.',
        'reaches_off' => '%s (once its stock link is on)',
        'reaches_none' => 'The selling mode chosen here reaches no website yet.',
        'stock_now' => 'In stock now',
        'stock_line' => '%s (%s free to sell)',
        'bench_col' => 'Check',
        'note_col' => 'Note',
        'stamp_needed' => 'Duty stamp needed',
        'stamp_not_needed' => 'No stamp needed',
        'duty_unknown' => 'Duty question not answered',
        'stamp_not_checked' => 'Stamp not checked yet',
        'stamp_on' => 'Stamp on the pack',
        'stamp_off' => 'No stamp on the pack',
        'duty_about' => 'duty about %s',
        'mode_kept' => 'unchanged',
        'mode_with' => '%s (%s)',
        'mode_now' => 'now: %s',
        'mode_none' => 'no mode known yet',
        'mode_default' => 'Same as now: %s (%s)',
        'mode_choice' => '%s (%s)',
        'waiting_bench' => 'Not checked yet',
        'checked' => 'Checked',
        'finding' => '%s %s',
        'finding_short' => 'short',
        'finding_over' => 'extra',
        'finding_damaged' => 'damaged',
        'finding_wrong' => 'wrong product',
        'finding_unstamped' => 'no stamp',
        // Incidents and the reviewer checks of this delivery.
        'incidents' => 'Problems found',
        'incident_line' => 'Line %s, %s: %s items %s',
        'incident_where' => '%s',
        'close_them' => 'Close them in Issues',
        'checks' => 'Reviewer checks',
        'check_line' => '%s: opened %s by %s, check by %s.',
        'check_decided' => '%s by %s.',
        'check_decided_note' => '%s by %s: %s',
        'of_delivery' => 'Check of the delivery',
        'of_reversal' => 'Check of its reversal',
        // Take it back.
        'reverse' => 'Take this delivery back (reverse it)…',
        'reverse_title' => 'Take this delivery back',
        'reverse_does' => 'A correction: the stock this delivery added, what it received against the order and its open incidents are taken back, and its '
            . 'invoice number can be keyed again. A reviewer checks the reversal.',
        'reverse_why' => 'Why',
        'choose_reason' => '— choose a reason —',
        'reverse_note' => 'Note',
        'reverse_button' => 'Take it back',
        // Before it can be booked in (the checklist), and booking in.
        'ready_title' => 'Before it can be booked in',
        'ready' => 'Ready to book in.',
        'ready_tag' => 'Ready to book in',
        'to_settle_one' => '1 thing to settle before booking in',
        'to_settle' => '%s things to settle before booking in',
        'refused_see' => 'What stops it is listed under "Before it can be booked in".',
        'book_in' => 'Book this delivery in',
        'book_in_does' => 'The stock is added at once. A reviewer checks it within 3 days.',
        'book_in_rule' => 'Anyone who receives goods can change a delivery not booked in yet, check it and book it in.',
        // The supplier invoice, set by someone who did not key the delivery.
        'set_invoice' => 'The supplier invoice',
        'invoice_number' => 'Supplier invoice number (needed before booking in)',
        'invoice_date' => 'Invoice date',
        'delivery_note_no' => 'Delivery note number',
        'set_invoice_button' => 'Save the supplier invoice',
        'set_invoice_hint' => 'Anyone who receives goods can set the supplier invoice of a delivery someone else started (from the delivery note). '
            . 'Attach the invoice copy under Files. Whoever sets the invoice of a delivery they did not key does not check it as a reviewer.',
        // The editor.
        'delivery' => 'The delivery',
        'supplier' => 'Supplier',
        'supplier_fixed' => 'It changes only while the delivery has no products.',
        'against' => 'Against the order',
        'po_fixed' => 'It changes only while no line is against the order.',
        'po_none' => 'None',
        'po_option' => '%s (%s items still to come)',
        'po_line_option' => 'line %s: %s, %s items still to come',
        'arrived_at' => 'The goods arrived (UK time)',
        'paper_sheet' => 'Keyed from a paper receiving sheet (CW was down)',
        'backdate' => 'Why it is keyed late (only when the goods arrived before the day this delivery was started)',
        'note_label' => 'Note',
        'add' => 'Add a product',
        'scan' => 'Scan a barcode, or type this supplier\'s code, a CW number or words of the name',
        'scan_packs' => 'Packs',
        'scan_price' => 'Price of one pack (£, optional)',
        'add_button' => 'Add',
        'scan_hint' => 'Enter adds the product and saves every change below. A barcode adds the items it stands for: a single item\'s barcode 1, a case barcode its '
            . 'case. Scanning the same product again adds to its line.',
        'choose' => 'Which product is "%s"?',
        'choice_set_up' => 'Set up with this supplier: their code %s, %s',
        'choice_set_up_no_code' => 'Set up with this supplier: %s',
        'choice_single' => 'Single items (packs of 1, not one of this supplier\'s packs)',
        'too_many' => 'This delivery has too many lines for one form (about %s fit), so they are shown here without boxes to type in. Change them with the sheet '
            . 'import ("replace every line"). The delivery details and a scan still work here.',
        'no_lines' => 'No products yet. Copy the order, import the supplier\'s sheet, or scan the first one.',
        'items_per_pack' => 'Items per pack',
        'lines_hint' => 'Packs 0 removes a line. Items = packs × items per pack. The price is for now: it is settled when the supplier invoice is matched. '
            . '"Same as now": the product keeps its last selling mode; one that is Out-Of-Stock goes back to the mode it had before.',
        'save' => 'Save',
        'save_book' => 'Save and book in',
        'save_book_does' => 'Saves this form, then books in exactly what it shows.',
        'copy_title' => 'Copy the order',
        'copy_button' => 'Copy the lines of %s still to come',
        'copy_hint' => 'The order\'s lines that still expect items and are not on this delivery yet. Then change what arrived differently.',
        'sheet' => 'Import the supplier\'s invoice or packing list (a spreadsheet)…',
        'sheet_title' => 'Import the supplier\'s sheet',
        'sheet_file' => 'Sheet (CSV or Excel XLSX, at most %s MB)',
        'sheet_mode' => 'What to do with it',
        'sheet_append' => 'Add to the lines (packs add up on the same product)',
        'sheet_replace' => 'Replace every line (their checks go with them)',
        'sheet_button' => 'Import',
        'sheet_hint' => 'The header row may sit below the supplier\'s letterhead. Columns read: a code (code, item code, SKU …), a barcode (EAN) or a CW number; the '
            . 'number of packs (qty, quantity); and if there, the pack size, the items, the price of a pack and a description. Rows without a code (totals, '
            . 'carriage) are skipped and listed; any other problem imports nothing.',
        'import_failed' => 'The sheet was not imported',
        'skipped' => 'Rows of the sheet without a product code (%s): skipped',
        'not_approved_supplier' => '%s is not approved yet. You can key the delivery, but it is booked in only once a reviewer has approved the supplier.',
        'cancel' => 'Cancel this delivery…',
        'cancel_title' => 'Cancel this delivery',
        'cancel_does' => 'Nothing is booked by a delivery that is not booked in. Cancelling it frees its invoice number. A delivery refused at the door is cancelled, '
            . 'not booked in.',
        'cancel_why' => 'Why',
        'cancel_button' => 'Cancel the delivery',
        // Files (receipt_files.php).
        'files' => 'Files',
        'files_none' => 'No file yet. The supplier\'s invoice (a PDF, or a photo of a paper invoice) must be attached before the delivery is booked in.',
        'files_none_posted' => 'No file attached.', // CW-1152 (L9): a booked-in delivery (it may have been booked in without the invoice)
        'file_line' => '%s, %s, %s',
        'file_what' => 'What it is',
        'file_label' => 'File (PDF, JPEG or PNG, at most %s MB: a camera photo is made smaller first)',
        'file_note' => 'Note (optional)',
        'attach' => 'Attach',
        'files_kept' => 'Files are kept for at least 7 years and never removed.',
        'kind_pdf' => 'PDF',
        'kind_jpeg' => 'Photo (JPEG)',
        'kind_png' => 'Picture (PNG)',
        'kind_other' => 'File',
        // The browser's own prompts (app.js, through data- attributes).
        'unsaved' => 'You have changes on this page that are not saved. They are lost if you go on: save them first, or press the same button again to go on '
            . 'without them.',
        'busy' => 'The photo is still being made smaller: wait a moment, then press the button again.',
        'too_big' => 'This file is too big: at most %s MB. Choose a smaller one.',
        // Refused by its creator's rule: who keyed it, booked it in.
        'refusal_posted' => 'You booked this delivery in, so another reviewer must check it.',
        'refusal_created' => 'You keyed this delivery, so another reviewer must check it.',
        'refusal_bench' => 'You checked this delivery when it arrived, so another reviewer must check it.',
        'refusal_invoice' => 'You saved this delivery\'s supplier invoice, so another reviewer must check it.',
    ];

    /** The goods-in bench: the list of deliveries to check (bench_list.php) and the check of one (receipt_bench.php). */
    public const BENCH = [
        'none' => 'Nothing to check',
        'none_text' => 'No delivery is waiting to be checked. A delivery shows here once someone starts it.',
        'delivery' => 'Delivery',
        'status' => 'Status',
        'arrived' => 'Arrived',
        'size' => 'Size',
        'progress' => 'Checked so far',
        'keyed_by' => 'Keyed by',
        'open' => 'Check this delivery',
        'invoice' => 'Invoice %s',
        'no_invoice' => 'No invoice number yet',
        'order' => 'order %s',
        'lines_checked' => '%s of %s lines checked',
        'paperwork_ok' => 'paperwork looks right (%s)',
        'paperwork_not_ok' => 'paperwork NOT right (%s)',
        // One delivery at the bench.
        'title' => 'Check: %s',
        'eyebrow_invoice' => 'Invoice %s',
        'eyebrow_no_invoice' => 'No invoice number yet',
        'eyebrow_lines_one' => '1 line',
        'eyebrow_lines' => '%s lines',
        'eyebrow_page' => 'shown %s at a time',
        'last_by' => 'Last checked by %s.',
        'open_delivery' => 'Open the delivery',
        'arrived_rule' => 'For the duty-stamp rule, this delivery arrived on %s.',
        'rule_label' => 'unstamped',
        'rule_date_unset' => 'the refusal date',
        'rule_now' => 'It arrived on or after %s, so every unstamped duty item is refused at the door or kept in the unstamped quarantine. It is never taken '
            . 'into stock.',
        'rule_before' => 'Until %s, unstamped duty items are taken in only on the supplier\'s proof that they were made or imported before 1 Oct 2026 (and they must '
            . 'be sold, sent back or destroyed by 31 Mar 2027). Anything made or imported later that arrives unstamped is refused or kept apart. From %s every '
            . 'unstamped duty item is refused or kept apart.',
        'delivery_box' => 'The delivery',
        'paperwork' => 'Do the supplier and the paperwork look right?',
        'paperwork_hint' => 'The invoice and the delivery note match the goods and the supplier.',
        'not_checked' => 'Not checked yet',
        'paperwork_yes' => 'Yes, they look right',
        'paperwork_no' => 'No: do not book it in (refuse the delivery)',
        'note' => 'Note (optional)',
        'arrived_now' => 'The goods arrived now, not on %s (the desk keyed this delivery before they came)',
        'find' => 'Find a line',
        'find_label' => 'Scan a barcode, or type this supplier\'s code or a CW number',
        'not_here' => 'Not on this page: %s',
        'fill_stamps' => 'Every duty line on this page: stamp on the pack, digital',
        'tick_all' => 'Tick every line on this page as checked',
        'tools_hint' => 'These two buttons only fill in the form. Nothing is saved until you press "Save the check". A line is checked once it is ticked or one '
            . 'of its answers changes.',
        'line' => 'Line %s: %s',
        'expect' => '%s = %s items',
        'on_paperwork' => 'on the paperwork',
        'their_code' => 'their code %s',
        'barcodes' => 'barcode %s',
        'barcode_case' => '%s (a case of %s)',
        'stamp_needed' => 'Duty stamp needed',
        'stamp_not_needed' => 'No duty stamp needed',
        'checked' => 'Checked',
        'not_yet' => 'Not checked yet',
        'counted' => 'Checked: %s items as on the paperwork, or the differences below',
        'stamp' => 'UK duty stamp',
        'stamp_label' => 'duty stamp',
        'stamp_on' => 'Is the stamp on the outer retail pack, sealing it?',
        'stamp_yes' => 'Yes (write any unstamped items below)',
        'stamp_no' => 'No: none of them has a stamp',
        'stamp_type' => 'Kind of stamp',
        'choose' => 'Choose',
        'stamp_code' => 'Stamp code (optional: scan it)',
        'differ' => 'What arrived differently (items)',
        'short' => 'Short (did not arrive)',
        'over' => 'Extra (more than the paperwork)',
        'over_ok' => 'The extra number is right (more than the whole paperwork)',
        'damaged' => 'Damaged',
        'wrong' => 'Wrong product',
        'wrong_hint' => 'Say what came instead in the note at the top, and take a photo.',
        'unstamped' => 'No duty stamp',
        'unstamped_what' => 'What happens to the unstamped items',
        'unstamped_choose' => 'Choose (when some have no stamp)',
        'evidence' => 'The supplier\'s proof they were made or imported before 1 Oct 2026 (needed to take unstamped items in)',
        'extras_hint' => 'If unstamped items are refused or kept apart (or the pack has no stamp), this line\'s damaged and extra items go with them: they are '
            . 'treated as unstamped too.',
        'save' => 'Save the check',
        'save_next' => 'Save and show the next %s lines',
        'earlier' => 'Earlier lines',
        'next' => 'Next lines',
        'photos' => 'Photos and proof',
        'photos_none' => 'None yet. Take a photo of damage, a missing or misplaced stamp, a wrong product, and the supplier\'s certificate for stock made '
            . 'before 1 Oct 2026. Save the check first: attaching a photo leaves this page.',
        'photo_what' => 'What it is',
        'photo_file' => 'Photo or file (JPEG, PNG or PDF, at most %s MB: a camera photo is made smaller first)',
        'photo_note' => 'Note (optional)',
        'attach' => 'Attach',
    ];

    /**
     * Goods in on ONE page (the owner's approved design of 29 Oct 2026; docs/decisions.md GV): the board of deliveries (receipts.php) and one
     * delivery with its check on one page (receipt_edit.php). Short words; a delivery's numbers are "items" (U85).
     */
    public const GI = [
        // The board.
        'search' => 'Scan a delivery note, or search supplier or order',
        'show' => 'Show',
        'show_open' => 'Today and open',
        'show_all' => 'All deliveries',
        'show_cancelled' => 'Cancelled',
        'show_button' => 'Show',
        'clear' => 'Clear',
        'group_arriving' => 'Arriving',
        'group_checking' => 'Being checked',
        'group_ready' => 'Ready to book in',
        'group_today' => 'Booked in today',
        'group_booked' => 'Booked in',
        'group_cancelled' => 'Cancelled',
        'orders_one' => '1 order expected',
        'orders_many' => '%s orders expected',
        'deliveries_one' => '1 delivery',
        'deliveries_many' => '%s deliveries',
        'col_order' => 'Order',
        'col_delivery' => 'Delivery',
        'col_status' => 'Status',
        'col_supplier' => 'Supplier',
        'col_expected' => 'Expected',
        'col_arrived' => 'Arrived',
        'col_checked' => 'Checked',
        'col_booked_by' => 'Booked in by',
        'col_items' => 'Units', // GI_List (DC17): the units of the delivery or still to come
        'col_action' => 'Action',
        'to_come' => '%s still to come',
        'no_order' => 'no order',
        'invoice_no' => 'invoice %s',
        'draft_name' => 'Delivery %s',
        'lines_of' => '%s / %s lines',
        'problems_one' => '1 problem',
        'problems_many' => '%s problems',
        // A checked delivery's status cell on the board (GI_List, DC17): its group says it is ready to book in.
        'checked' => 'Checked',
        'checked_one' => 'Checked, 1 problem',
        'checked_many' => 'Checked, %s problems',
        'receive' => 'Receive',
        'today' => 'today',
        'none' => 'Nothing arriving or being checked',
        'none_text' => 'Orders on their way show here, then each delivery while it is checked and booked in.',
        'none_filter' => 'No delivery matches',
        'none_filter_text' => 'Change the search or Show, or clear them.',
        'limit' => 'Only the newest %s are shown: search to narrow them.',
        // One delivery: the head and the progress strip.
        'from_po' => 'from %s',
        'strip' => 'How far it got',
        'strip_lines' => 'Lines',
        'strip_checked' => 'Checked',
        'strip_of' => 'of %s',
        'strip_problems' => 'Problems',
        'strip_in' => 'Items in',
        // The details.
        'details' => 'The delivery',
        'supplier' => 'Supplier',
        'from_order' => 'From order',
        'no_order_choice' => 'No order',
        'order_option' => '%s · %s still to come',
        'arrived' => 'Arrived',
        'delivery_note' => 'Delivery note number',
        'invoice' => 'Supplier\'s invoice number',
        'invoice_hint' => 'If it came in the box',
        'paperwork' => 'Paperwork',
        'paperwork_unchecked' => 'Not checked yet',
        'paperwork_yes' => 'Matches the boxes',
        'paperwork_no' => 'Does not match: do not book it in',
        'against_invoice' => 'Against the arriving invoice',
        'more_details' => 'More details',
        // The scan box.
        'scan' => 'Scan a barcode or type a name',
        'scan_find' => 'Scan a box',
        'scan_placeholder' => 'Scan here to add or find a line',
        'find_placeholder' => 'Scan the barcode to jump to its line',
        'packs' => 'Packs',
        'price' => 'Price a pack (£, optional)',
        'add' => 'Add',
        'found' => 'Line %s: %s',
        'not_here' => 'Not on this delivery: %s',
        // A line added in the page by the scan box (docs/decisions.md GW4): said under the box; a new line's x.
        'grid_added' => 'Line %s added: %s.',
        'grid_more' => 'Line %s: %s, now %s packs.',
        'remove_new' => 'Take this line out',
        'fine_wait' => 'Saving: press All fine again when it is saved.', // "All fine" pressed while a save is on its way (GW15)
        // The lines.
        'lines' => 'Products on this delivery',
        'col_item' => 'Item',
        'col_ordered' => 'Ordered',
        'col_packs' => 'Packs in',
        'col_check' => 'Check',
        'col_duty' => 'Duty stamp',
        // The approved GoodsReceived.dc.html's "Counted" (RD-B5): "count" is only for shelf counts (correction b), so it says Received: the
        // packs in, the items they make under them.
        'col_got' => 'Received',
        'fact_checked' => '%s of %s lines checked', // the line under the delivery's title (RD-B5)
        'line_n' => 'line %s',
        'ordered_items' => '%s items',
        'of_items' => 'of %s',
        'upp' => 'Items a pack',
        'all_fine' => 'All fine',
        'problem' => 'Problem',
        'open' => 'Open',
        'fine_label' => 'Line %s: all fine',
        'problem_label' => 'Line %s: a problem',
        'open_label' => 'Line %s: open',
        'needs_stamp' => 'Choose the duty stamp first.',
        'none_stamp' => 'No stamp: write below how many items have none.',
        // What stops booking in, each a short line to its field (GV14).
        'fix_invoice_number' => 'Type the supplier\'s invoice number',
        'fix_invoice_file' => 'Attach the supplier\'s invoice',
        'fix_delivery_ref' => 'Type the delivery note or page number', // CW-1152 (NI7)
        'fix_paperwork' => 'Set Paperwork (does the paperwork match the boxes?)',
        'fix_paperwork_no' => 'Paperwork says it does not match the boxes: do not book it in',
        'fix_lines' => 'Check %s',
        'fix_duty' => 'Line %s: choose its duty stamp',
        'fix_backdate' => 'Say why it is keyed late',
        // The problem panel.
        'checked_box' => 'Checked',
        'short' => 'Short',
        'over' => 'Over',
        'damaged' => 'Damaged',
        'wrong' => 'Wrong item',
        'unstamped' => 'No duty stamp',
        'what' => 'What to do with the items without a stamp',
        'what_choose' => 'Choose',
        'code' => 'Stamp code (scan it)',
        'note' => 'Note',
        'photo' => 'Take a photo',
        'photo_of' => 'Line %s',
        'files_too_big' => 'Too big together for one save (at most %s MB): attach them one or two at a time.',
        'files_too_many' => 'At most %s photos and papers in one save: attach the others after saving.',
        'evidence' => 'The supplier\'s proof they were made or imported before 1 Oct 2026',
        'over_ok' => 'The extra number is right (more than the whole line)',
        // Prices and selling (the buying desk only).
        'prices' => 'Prices and selling (buying desk)',
        'prices_value' => 'Value of this delivery: %s.',
        'col_price' => 'Price a pack (£)',
        // CW-1237 (docs/decisions.md GIP1, GIP2): the price an item beside the pack's price (it follows the items a pack as typed); a line's price
        // far from its order line's, said on its line (the figures only to the buying desk, GV6), and asked once before booking in.
        'each' => '= £%s each',
        'price_gap' => '£%s each here, the order says £%s each.',
        'price_gap_hidden' => 'Its price is more than %s%% away from the order\'s price: ask the buying desk.',
        'price_gap_line' => 'Line %s (%s): %s',
        'prices_ask_title' => 'Prices that differ from the order',
        'prices_ask' => 'These lines are more than %s%% away from the order\'s price an item. Check them against the supplier\'s paper: the paper can differ.',
        'prices_ok' => 'The prices are right: book it in with them',
        'col_value' => 'Value',
        'col_order_line' => 'Order line',
        'col_selling' => 'Selling mode when booked in',
        'col_stock' => 'In stock now',
        // Photos, papers and the note.
        'files' => 'Photos and papers',
        'files_none' => 'No photos or papers yet.',
        'file_add' => 'Add a photo or a paper (PDF, JPEG or PNG, at most %s MB)',
        'file_what' => 'What it is',
        'note_title' => 'Note',
        'note_hint' => 'Anything the team should know',
        // The bar.
        'left_one' => '1 line still to check',
        'left_many' => '%s lines still to check',
        'left_none' => 'Every line is checked',
        'save' => 'Save',
        'book' => 'Book in %s items',
        'book_one' => 'Book in 1 item',
        'next' => 'Save and show the next %s lines',
        'page_n' => 'Lines %s to %s of %s',
        // More.
        'more_copy' => 'Copy the order\'s lines still to come',
        'more_import' => 'Import the supplier\'s sheet',
        'more_cancel' => 'Cancel this delivery',
    ];

    /** Where a delivery is on the Goods in board (ReceivingController::BOARD_STATES). */
    public const GI_STATE = [
        'todo' => 'Not started',
        'checking' => 'Being checked',
        'refused' => 'Paperwork not right',
        'ready' => 'Ready to book in',
        'posted' => 'Booked in',
        'reversed' => 'Taken back',
        'cancelled' => 'Cancelled',
    ];

    /** A line's check on the delivery's page. */
    public const GI_CHECK = [
        'todo' => 'Not checked',
        'done' => 'Checked',
        'problem' => 'Problem',
    ];

    /** A line's duty stamp answer (ReceivingController::DUTY_ANSWERS), and the line that needs none. */
    public const GI_DUTY = [
        'unchecked' => 'Not checked',
        'digital' => 'Digital stamp',
        'transitional' => 'Transitional stamp',
        'yes' => 'On the pack (kind not said)',
        'none' => 'No stamp',
        'not_needed' => 'Not needed',
    ];

    /** The incident register (incidents.php). */
    public const INCIDENTS = [
        'show' => 'Show',
        'all' => 'All',
        'kind' => 'Kind of problem',
        'any_kind' => 'Any kind',
        'filter' => 'Filter',
        'none_open' => 'No open incidents',
        'none_open_text' => 'Every problem found when deliveries were checked is dealt with.',
        'none' => 'No incident matches',
        'none_text' => 'Change the filter to see others.',
        'show_open' => 'Show the open incidents',
        'total_one' => '1 incident.',
        'total_many' => '%s incidents.',
        'title' => '%s: %s items of %s',
        'from' => '%s line %s · invoice %s · %s',
        'from_no_invoice' => '%s line %s · no invoice number · %s',
        'where' => 'Where the items are: %s',
        'opened' => 'Found on %s by %s.',
        'closed' => '%s on %s by %s: %s',
        'close' => 'Close this incident',
        'close_how' => 'How it ended',
        'resolved' => 'Dealt with (say what was done)',
        'dismissed' => 'Nothing needed (say why)',
        'close_note' => 'What was done, or why nothing is needed',
        'close_button' => 'Close the incident',
        'close_hint' => 'Closing moves no stock. Items set aside or kept apart leave there with a stock correction (coming later).',
        'where_label' => 'set aside',
        // The board (docs/decisions.md W9.9): its counts, its columns.
        'group_one' => '1 incident',
        'group_many' => '%s incidents',
        'what' => 'Problem',
        'state' => 'State',
        'came_from' => 'From',
        'found' => 'Found',
    ];

    /** Notices after a click on a delivery (ReceivingController::NOTICES, IncidentsController::NOTICES). */
    public const RECEIPT_NOTICE = [
        'from_invoice' => 'Started from the supplier invoice: everything still on its way. Attach the invoice if it is not here, check the goods, then book them in.', // pack J
        'rest_from_invoice' => 'Started from the supplier invoice: only what it is still waiting for. Check the goods, then book them in.', // CW-1155
        'created' => 'Delivery started. Now add its products (copy the order, import the supplier\'s sheet or scan them), check each line and attach the invoice.',
        'saved' => 'Saved.',
        'added' => 'Added (and every change in the table saved).',
        'incremented' => 'One more pack on the line that was there already (and every change in the table saved).',
        'copied' => 'The order\'s lines still to come were copied. Change what arrived differently.',
        'imported' => 'Lines imported from the supplier\'s sheet.',
        'attached' => 'File attached.',
        'checked' => 'Check saved.',
        'invoice_set' => 'The supplier invoice is saved on this delivery.',
        'posted' => 'Booked in: the stock is added. A reviewer checks this delivery within 3 days.',
        'cancelled' => 'Delivery cancelled: nothing was booked in, and its invoice number can be used again.',
        'reversed' => 'Taken back: its stock, what it received against the order and its incidents were taken back.',
        'approved_review' => 'Saved: OK. The check is closed.',
        'approved_posted' => 'Saved: OK.',
        'rejected_review' => 'Saved: not OK. The delivery was taken back (its stock and what it received against the order). Key it again if the goods are here.',
        'rejected_reversal' => 'Saved: not OK. Nothing changed: a reversal is never undone. Key the delivery again if needed.',
        'rejected_recorded' => 'Saved: not OK. Your answer is recorded.',
        'rejected_approval' => 'Saved: not OK. The request was cancelled.',
        'resolved' => 'Incident closed.',
    ];

    /** The parts of a notice that names a line (ReceivingController::addedNotice, the bench checks a save cleared). */
    public const RECEIPT_ADDED = [
        'added' => 'Added line %s: %s, %s.',
        'incremented' => 'Line %s, %s: +%s items (now %s).',
        'packs_items' => '%s = %s items',
        'at_price' => '%s at %s a pack',
        'no_price' => '%s (no price yet)',
        'case' => 'A case barcode that is not this supplier\'s pack: the line is in packs of %s. Check its price.',
        'all_saved' => 'Every change in the table was saved too.',
        'cleared_one' => 'The check of %s was cleared (its quantity or product changed): check it again.',
        'cleared_many' => 'The checks of %s were cleared (their quantity or product changed): check them again.',
        'skipped_one' => '1 row without a product code was skipped (listed below).',
        'skipped_many' => '%s rows without a product code were skipped (listed below).',
        'unit_one' => '%s item',
        'unit_many' => '%s items',
        'pack_of' => '%s %s of %s',
    ];

    /** The deliveries' refusals in words, by the service's error code (ReceivingController::plain, IncidentsController). */
    public const RECEIPT_ERROR = [
        'scan_pending' => 'The scan box still holds "%s": press Add, or clear it, then book in again. Nothing was saved.',
        'not_found' => 'Nothing matches "%s" (a barcode, this supplier\'s code, a CW number or words of the name). Your other changes are saved.',
        // The lines added in the page (docs/decisions.md GW): an Add with them finds nothing, so nothing is saved; a line's packs are not a number.
        'not_found_kept' => 'Nothing matches "%s" (a barcode, this supplier\'s code, a CW number or words of the name). Nothing was saved: your lines and '
            . 'changes are still here.',
        'grid_packs' => 'Not saved: line %s, packs: a whole number (0 takes the line out). Every line you typed is still here.',
        'unknown_supplier_item' => 'Not saved: this supplier does not sell that pack (it is switched off, or another supplier\'s). Every line you typed is still '
            . 'here: take that line out, or choose it again from the scan box.',
        'import_refused_one' => 'Nothing was imported: the sheet has 1 problem. Correct it and import the whole sheet again.',
        'import_refused' => 'Nothing was imported: the sheet has %s problems. Correct them and import the whole sheet again.',
        'version_conflict' => 'Not saved: this delivery was changed since you opened it (perhaps by you in another tab). Here it is as it is now, with what you '
            . 'typed: check the lines and save again.',
        'version_conflict_choice' => 'Nothing was changed: this delivery was changed since you opened it. Here it is as it is now: make your choice again.',
        'version_conflict_bench' => 'Not saved: someone saved this delivery since you opened this page (another check, or a change of %s). What you '
            . 'typed is still here%s. Check it and save again.',
        'bench_the_delivery' => 'the delivery',
        'bench_except' => ', except on %s, whose product or quantity changed',
        'form_truncated' => 'The form arrived incomplete, so nothing was saved. Reload the page and try again.',
        'form_truncated_lines' => 'The form arrived incomplete (%s lines sent, %s arrived), so nothing was saved. Reload the page: it shows at most %s lines at a time.',
        'not_ready_one' => 'Not booked in: 1 thing must be settled first. It is listed under "Before it can be booked in".',
        // Goods in on one page (docs/decisions.md GV3, GV4): "Book in" is the save, then the booking; "All fine" needs the duty answer.
        'saved_not_booked_one' => 'Saved. Not booked in yet: 1 thing to settle first:',
        'saved_not_booked' => 'Saved. Not booked in yet: %s things to settle first:',
        'saved_not_booked_lead' => 'Saved. Not booked in yet:',
        'not_booked_lead' => 'Not booked in yet:',
        // CW-1237 (docs/decisions.md GIP2): booking in refused until "the prices are right" is ticked for the prices shown.
        'prices_unconfirmed' => 'Check the price against the supplier\'s paper, then tick "%s" and book it in again.',
        'saved_not_booked_changed' => 'Saved. Not booked in: someone changed this delivery a moment ago. Check it and book it in again.',
        'fine_needs_stamp' => 'Line %s: choose which duty stamp is on the pack, then press All fine. Nothing was saved.',
        'fine_no_stamp' => 'Line %s has no duty stamp, so it is not all fine: press Problem and write how many items have none. Nothing was saved.',
        'not_ready' => 'Not booked in: %s things must be settled first. They are listed under "Before it can be booked in".',
        'not_keyer_cancel' => 'Only the person who keyed this delivery cancels it (once they no longer receive goods, the purchasing manager can). Nothing was '
            . 'changed.',
        // The Codex review of 5c070f8 (GV19): one save's files too big together, or too many.
        'files_too_big' => 'Not saved: the photos and papers were too big together (at most %s MB in one save). Attach them one or two at a time.',
        'too_many_files' => 'Not saved: at most %s photos and papers go in one save. Attach the others after saving.',
        'not_draft' => 'Nothing was changed: this delivery is not being keyed any more (it was booked in or cancelled meanwhile).',
        'receipt_has_lines' => 'Not saved: the supplier changes only while the delivery has no products, and the purchase order only while no line is against it. '
            . 'Change the lines first, or start a new delivery.',
        'supplier_inactive' => 'Not saved: we stopped buying from this supplier, so nothing is received from it.',
        'no_purchase_order' => 'Nothing was copied: this delivery is not against a purchase order. Choose the order first.',
        'nothing_outstanding' => 'Nothing was copied: every line of the order still to come is on this delivery already.',
        'bad_file_role' => 'Choose what the file is. Nothing was saved.',
        'type_not_allowed' => 'The supplier invoice must be a PDF or a photo (JPEG or PNG). Nothing was saved.',
        'document_cancelled' => 'Nothing was saved: this delivery is cancelled.',
        'incident_closed' => 'Nothing was changed: someone closed this incident meanwhile.',
        'reason_required' => 'Choose why from the list. Nothing was changed.',
        'too_large' => 'The file is too big (over %s MB). Nothing was saved. Use a smaller file, or take the photo at a lower size.',
        'no_file' => 'Choose a file. Nothing was saved.',
        'upload_failed' => 'The file did not arrive completely. Nothing was saved: try again.',
        'choose_supplier' => 'Choose the supplier, or the purchase order the delivery is against. Nothing was saved.',
        'empty_file' => 'The file is empty. Nothing was imported.',
        'too_many_rows' => 'The sheet has more than %s rows. Nothing was imported: split it into smaller sheets.',
        'unknown_sku' => 'There is no such product. Nothing was saved.',
        'merged_item' => 'Not saved: a product on this delivery was joined into another product. Replace the line with the product it was joined into.',
        'duplicate_invoice' => 'Not saved: this supplier\'s invoice %s is already on %s. A supplier invoice is booked in once only: cancel the other delivery first if '
            . 'it was keyed by mistake.',
        'invoice_copy_elsewhere' => 'Not saved: this file is already the supplier invoice of %s. A supplier invoice is booked in once only: attach the right invoice, or '
            . 'cancel the other delivery if it was keyed by mistake.',
        // Pack PO (PO10).
        'invoice_shared' => 'Not saved: this delivery shares its supplier invoice with other deliveries of its order. Change its invoice number first, then its order.',
        'admin_cannot_post' => 'Admin cannot key or book in deliveries. Nothing was changed.',
        'role_not_allowed' => 'Your jobs do not allow this. Nothing was changed.',
        'bad_status' => 'Choose how the incident ended: dealt with, or nothing needed. Nothing was changed.',
        'note_length' => 'Say what was done, or why nothing is needed, in 3 to 500 characters. Nothing was changed.',
        'unknown_receipt' => 'We cannot find this delivery. The link may be old or wrong.',
        'unknown_incident' => 'We cannot find this incident. The link may be old or wrong.',
    ];

    /**
     * The goods-in plan's problems and warnings in the screens' words (Ui\ReceiptWords recognises the sentences of
     * Receiving\ReceiptPlan and says them again with these).
     */
    public const RECEIPT_PLAN = [
        'no_lines' => 'No products yet.',
        'invoice_number_required' => 'Type the supplier\'s invoice number. A supplier invoice is booked in once only.',
        'invoice_file_required' => 'Attach the supplier\'s invoice (a PDF, or a photo of a paper invoice).',
        // CW-1152 (docs/decisions.md NI3): a supplier ticked "Can book goods in without the invoice": a note, not something to settle.
        'invoice_to_come_both' => 'Invoice still to come: there is no supplier invoice number or copy yet. %s can book deliveries in without the invoice: '
            . 'book its invoice when it comes.',
        'invoice_to_come_number' => 'Invoice still to come: there is no supplier invoice number yet. %s can book deliveries in without the invoice: '
            . 'book its invoice when it comes.',
        'invoice_to_come_copy' => 'Invoice still to come: the supplier\'s invoice is not attached yet. %s can book deliveries in without the invoice: '
            . 'attach it when it comes.',
        'delivery_ref_required' => 'Type the delivery note or page number: without the invoice it is how CW books a delivery once.',
        'delivery_ref_taken' => 'The delivery note or page number %s is also on %s: without the invoice a delivery is booked in once by it. Correct the number, or cancel '
            . 'one of the two deliveries.',
        'invoice_billed_elsewhere' => 'This supplier invoice (%s) is booked already for %s, which was booked in without it. A supplier invoice is booked in once only: '
            . 'correct the number, or cancel this delivery.',
        'invoice_link_changed' => 'This delivery is the delivery of %s: its supplier and supplier invoice number are that invoice\'s (%s). Put them back, or cancel it and '
            . 'receive the delivery as its own.',
        'invoice_copy_elsewhere' => 'The invoice file %s is also the invoice of %s. A supplier invoice is booked in once only: attach the right invoice, or cancel '
            . 'one of the two deliveries.',
        // Pack PO (PO10): one invoice shared by deliveries of different orders.
        'invoice_shared' => 'This supplier invoice is also on a delivery of another order. One invoice is shared only by deliveries of the same order: correct '
            . 'the invoice number of one of them.',
        'supplier_not_active' => '%s is not approved yet (or we stopped buying from it). A delivery is booked in only from an approved supplier.',
        'import_route' => '%s is abroad, and how UK duty stamps are put on its goods is not approved yet. A reviewer approves it first.',
        'import_route_change' => 'A change of where %s\'s goods get their UK duty stamps waits for a reviewer\'s OK.',
        'po_other_supplier' => '%s is not an order of this supplier. Choose the right purchase order.',
        'po_not_receivable' => '%s is %s, so nothing can be received against it. Set the lines to "not against the order", or ask the buyer.',
        'po_reference' => '%s is %s: no line is received against it.',
        'received_in_future' => 'The arrival time is in the future. Correct "The goods arrived".',
        'received_too_early' => 'The goods arrived on %s, more than %s days before this delivery was started. A delivery goes back at most %s days. Ask the '
            . 'purchasing manager.',
        'backdate_reason_required' => 'The goods arrived on %s, before this delivery was started (%s). Say why it is keyed late (for example: it arrived yesterday, '
            . 'or a paper receiving sheet while CW was down).',
        // Goods in on one page (GV14): what to settle by the field's name, never "the bench" (it is a field of the page now).
        'bench_check_required' => 'Set Paperwork (does the paperwork match the boxes?).',
        'bench_check_required_lines' => 'Set Paperwork (does the paperwork match the boxes?), and check %s.',
        'paperwork_not_credible' => 'Paperwork says it does not match the boxes: do not book it in. Refuse the delivery and cancel it, or ask '
            . 'the purchasing manager.',
        'po_line_unknown' => 'Line %s: %s has no product line %s. Choose its order line again.',
        'po_line_item' => 'Line %s: line %s of %s is another product than %s. Choose its order line again.',
        'item_blocked' => 'Line %s: %s is blocked by its product card (%s), so it cannot be booked in. If the card is wrong, correct it and confirm it again. '
            . 'Otherwise refuse the goods.',
        'relay_route' => 'Line %s: %s gets its deliveries through ERPNext for %s. Book this delivery in ERPNext.',
        'stamp_check_required' => 'Line %s (%s): choose its duty stamp.',
        'stamp_not_on_pack' => 'Line %s (%s): the stamp is not on the outer pack, so all %s items that arrived are unstamped. Write them as unstamped.',
        'stamp_type_required' => 'Line %s (%s): say which kind of stamp it has (digital or transitional).',
        'unstamped_not_duty' => 'Line %s: %s needs no duty stamp. Write no unstamped items for it.',
        'unstamped_refused_now' => 'Line %s (%s): from %s unstamped duty items are refused at the door or kept in the unstamped quarantine. Choose one of those two.',
        'evidence_required' => 'Line %s (%s): taking unstamped items in needs the supplier\'s proof that they were made or imported before 1 Oct 2026. Say what it '
            . 'is, in at least %s characters.',
        'line_not_checked' => 'Check %s: All fine, or Problem (a line is checked again after its quantity or product changes).',
        'checked_before_arrival' => 'This delivery was checked on %s, before it arrived (%s). Correct "Arrived", or check it '
            . 'again.',
        'mode_conflict' => '%s: lines %s and %s give it different selling modes (%s and %s). Choose one.',
        'over_tolerance' => '%s: %s items of %s line %s would be received, but %s were ordered (%s received before). That is more than the %s%% extra allowed. '
            . 'Ask the buyer, or put the extra on a line not against the order.',
        // Warnings.
        'not_against' => 'Line %s (%s) is not against %s.',
        'card_warning' => 'Line %s (%s): its product card breaks a rule (%s). A warning until someone confirms the card.',
        'discontinued' => 'Line %s (%s): its product card says it is not sold any more.',
        'no_card' => 'Line %s (%s): it has no product card yet, so it is treated as needing a duty stamp (its stamp is checked).',
        'duty_unknown' => 'Line %s (%s): its product card does not say whether duty is paid on it, so it is treated as needing a duty stamp (its stamp is checked).',
        'pre_october' => 'Line %s (%s): %s unstamped items taken in on the supplier\'s proof they were made or imported before 1 Oct 2026. They must be sold, sent back or '
            . 'destroyed by 31 Mar 2027.',
        'extras_refused' => 'Line %s (%s): its %s arrived unstamped too, so they are refused at the door, not set aside to check.',
        'extras_quarantined' => 'Line %s (%s): its %s arrived unstamped too, so they go to the unstamped quarantine, not set aside to check.',
        'over_confirmed' => 'Line %s (%s): %s extra items on a line of %s (the extra number was confirmed). They are set aside to check, at the line\'s price, '
            . 'until the supplier invoices or collects them.',
        'findings' => 'Line %s (%s): %s. Each opens an incident when the delivery is booked in.',
        'free' => 'Line %s (%s) has no price (£0). A free product? The price is for now, until the supplier invoice is matched.',
        'mode_kept' => '%s: none of it goes into stock, so its selling mode stays %s (a delivery sets the selling mode only of what goes into stock).',
        'mode_kept_none' => '%s: none of it goes into stock, so its selling mode stays as it is (a delivery sets the selling mode only of what goes into stock).',
        'within_tolerance' => '%s line %s: %s items received against %s ordered (within the %s%% extra allowed).',
        'mode_change' => '%s: selling mode %s → %s (%s).',
        'one_unit' => 'That barcode is one single item of %s, but this supplier sells it in %s: add one of its packs, or single items?',
        'mode_unknown' => 'not known',
        'and' => 'and',
        'damaged_n' => '%s damaged',
        'over_n' => '%s extra',
        'short_n' => '%s short',
        'wrong_n' => '%s wrong product',
        'unstamped_n' => '%s without a duty stamp',
        'items_word' => 'items',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // The set-it-yourself pack (8 Oct 2026, the owner's rule: no hard-coding; docs/decisions.md Y1-Y40): settings, approval
    // rules, reasons, warehouses and places changed on the screens with a reason and a history; the websites' status; the safety
    // checks; the audit log; who can do what; staff set up by QR code. Service messages are never edited: the pages translate
    // them by error code (CONFIG_ERROR, STAFF).

    /** Words every change page shares: the reason, the history, look-only. */
    public const CONFIG = [
        'reason' => 'Why are you changing this?',
        'reason_hint' => 'At least 3 characters. It is kept with the change, for everyone to see.',
        'history' => 'Changes',
        'history_none' => 'No change since the system was set up.',
        'when' => 'When',
        'who' => 'Who',
        'what' => 'What changed',
        'why' => 'Why',
        'set_up' => 'set up by CW',
        'server' => 'on the server',
        'look_only' => 'Admins and Reviewers',
        'first' => 'As set up',
        'added' => 'Added',
        'yes' => 'Yes',
        'no' => 'No',
        'on' => 'On',
        'off' => 'Off',
        'not_set' => 'not set',
        'technical' => 'Technical details (for ' . self::ASK . ')',
        'change' => 'Change',
    ];

    /** What a change was (config_change.action) in the history lists. */
    public const CONFIG_ACTION = [
        'baseline' => 'As the system was set up',
        'add' => 'Added',
        'change' => 'Changed',
        'agree' => 'Marked as agreed',
        'unagree' => 'Marked as not agreed yet',
        'rename' => 'Renamed',
        'switch_off' => 'Switched off',
        'switch_on' => 'Switched on again',
        'uses' => 'Where it is used changed',
        'sellable' => 'Selling from it changed',
        'owner' => 'Whose stock changed',
        'rules' => 'Its stock-out rules changed',
    ];

    /** The change pages' refusals, by the service's error code (the service messages stay the API's). */
    public const CONFIG_ERROR = [
        'bad_reason' => 'Say why in 3 to 500 characters. Nothing was saved.',
        'changed_meanwhile' => 'Someone else changed this while you had the page open (%s, %s). Nothing was saved. What is in use now is shown: check it, then save again.',
        'role_not_allowed' => 'Only Admins and Reviewers change settings, rules and lists. Nothing was saved.',
        'staff_not_allowed' => 'Your account cannot change this any more. Nothing was saved.',
        'bad_value' => 'This is not a value this setting takes. Nothing was saved.',
        'bad_limit' => 'A limit is a whole number from 0 to 2,000,000,000. Nothing was saved.',
        'bad_days' => 'The days to check are a whole number from 1 to 120. Nothing was saved.',
        'bad_rule' => 'Choose how a reviewer checks from the list. Nothing was saved.',
        'limit_required' => 'This rule needs its limit. Nothing was saved. Type the limit, then save again.',
        'no_approval_rule' => 'This kind of record has no OK first. Nothing was saved.',
        'no_size_rule' => 'This kind of record has no OK first for a big record. Nothing was saved.',
        'size_required' => 'The OK first for a big record needs a number of units, a value in £, or both. Nothing was saved.',
        'bad_reject_action' => 'Choose what Not OK does from the list. Nothing was saved.',
        'nothing_to_change' => 'Nothing to save: change something first.',
        'bad_code_reason' => 'The code is 2 to 32 small letters, digits or _, starting with a letter. Nothing was saved.',
        'bad_code_warehouse' => 'The short code is 2 to 32 capital letters, digits or _, starting with a letter. Nothing was saved.',
        'bad_code_place' => 'The short code is 1 to 31 capital letters, digits, _ or -. Nothing was saved.',
        'bad_label' => 'The name is 2 to 100 characters. Nothing was saved.',
        'bad_name' => 'The name is 2 to 100 characters. Nothing was saved.',
        'bad_note' => 'A note is at most 255 characters. Nothing was saved.',
        'bad_owner' => 'Say whose stock it is, and for another account its name (2 to 64 characters). Nothing was saved.',
        'bad_uses' => 'Tick where the reason is used. Nothing was saved.',
        'bad_direction' => 'Choose which way stock goes. Nothing was saved.',
        'reason_exists' => 'There is a reason with this code already. Nothing was saved. Rename it or switch it on again instead.',
        'reason_locked' => 'CW sets this reason itself, so it is never changed. Nothing was saved.',
        'warehouse_exists' => 'There is a warehouse with this short code already. Nothing was saved.',
        'place_exists' => 'This warehouse has a place with this short code already. Nothing was saved.',
        'system_warehouse' => 'The system works with this warehouse, so this never changes. Nothing was saved.',
        'warehouse_off' => 'This warehouse is switched off: switch it on first. Nothing was saved.',
        'other_not_sellable' => 'Another account\'s stock is never sold from: it moves into our stock with a release invoice first. Nothing was saved.',
        'confirm_needed' => 'Tick the box to confirm first: this changes what the websites may sell. Nothing was saved.',
        'warehouse_in_use' => 'Websites use this warehouse (%s). Nothing was saved. Ask ' . self::ASK . ' to move them to another warehouse first.',
        'sellable_warehouse' => 'Websites may sell from this warehouse: stop that first. Nothing was saved.',
        'warehouse_not_empty' => 'This warehouse is not empty: %s. Nothing was saved. It is switched off only when it is empty.',
        'place_in_use' => 'A record that is not final yet names this place. Nothing was saved.',
        'unconfirmed' => 'Tick the box to confirm first. Nothing was saved.',
        'unknown_place' => 'We cannot find this place in this warehouse. Nothing was changed.',
        'unknown_reason' => 'We cannot find this reason. Nothing was changed.',
        'unknown_warehouse' => 'We cannot find this warehouse. Nothing was changed.',
        'unknown_type' => 'We cannot find this kind of record. Nothing was changed.',
        'unknown_setting' => 'We cannot find this setting. Nothing was changed.',
        'owner_not_empty' => 'This warehouse is not empty: %s. Nothing was saved. Whose stock it holds changes only while it is empty.',
        'loosen_needs_reviewer' => 'Only a Reviewer switches an approval rule off or makes it looser. Nothing was saved. Ask a Reviewer, or make the rule stricter instead.',
        'reject_record_only' => 'Not OK on a purchase order or a stock count only records it: an order with deliveries cannot be cancelled, and a count '
            . 'is put right by counting again. Nothing was saved.',
    ];

    /** The page of one setting (/ui/reference/settings/setting). */
    public const SETTING_EDIT = [
        'secret_whole' => 'Paste the key from the Anthropic console. It is never shown again: the box keeps "(set: hidden)" while a key is set; leave it to keep the key, empty it to stop Claude reading.',
        'now' => 'Value now',
        'what' => 'What it does',
        'status' => 'Agreed by the owner',
        'last' => 'Last changed',
        'value' => 'New value',
        'agreed' => 'The owner has agreed this value',
        'save' => 'Save the setting',
        'look_only' => 'You can look; Admins and Reviewers change settings.',
        'type_int' => 'A whole number.',
        'type_decimal' => 'A number like 0.50 (a point, no comma).',
        'type_date' => 'A date.',
        'type_string' => 'One line of text.',
        'type_text' => 'Several lines are fine.',
        'type_bool' => 'Yes or no.',
        'range' => 'From %s to %s.',
        'vat' => 'A VAT code in use: S, R, Z, E, RC or OS.',
        'one_of' => 'One of: %s.',
        'sites' => 'Website short codes, separated by commas, for example vapeandgo,electrofag. Leave it empty for none.',
        'empty' => 'Leave it empty for "not set".',
        'approvals' => 'This is an approval rule: change it on the Approval rules page.',
        'company' => 'The company details have their own page.',
        'address' => 'An address starting with https://, without anything after the name, for example https://warehouse.example.com.',
        'uk_time' => 'A UK date and time, like 2026-10-27 18:00, at most 90 days ahead, and not in the hour the clocks change.',
        'list' => 'Tick the ones that apply. None ticked is allowed.',
        'list_none' => 'None',
        // A setting that names a reason (Settings::RULES `reason_use`; docs/decisions.md AJ10): %s is the use in words (REASON_USE); the first
        // choice; a reason held that is not offered now (switched off, or no longer offered on that use), %s its name; in the History, a
        // reason's name with its code, where two reasons of one name have to be told apart.
        'reason_use' => 'One of the reasons offered on %s.',
        'reason_none' => 'None: choose each time',
        'reason_gone' => '%s (not offered now)',
        'reason_coded' => '%s (%s)',
        // A setting of a few fixed choices, each in words (SETTING_CHOICE; CW-1180, NR1)
        'choice' => 'Choose one of the ways below.',
    ];

    /**
     * CW-1180 (0081; docs/decisions.md NR1): a setting whose value is one of a few fixed choices (Settings::RULES `in`), each in words, as
     * its row, its page and its History show it (SettingsController::choices, ConfigWords::history).
     */
    public const SETTING_CHOICE = [
        'stock.cancel_not_restockable' => [
            'write_off' => 'Write it off at once (at its cost)',
            'verify' => 'Move it to Doubtful cancels for a recount (the way before)',
        ],
        // the swap release (0093; docs/decisions.md SW13)
        'stock.cancel_reason_rule' => [
            'on' => 'On: free it when stock is on its way, else put it on Count today',
            'off' => 'Off: only note the reason (the way before)',
        ],
        // the swap release (0092; docs/decisions.md SW24)
        'profit.swap_rule' => [
            'on' => 'On: the original keeps its sale, the swap is not an order',
            'off' => 'Off: swaps are kept and listed, every figure as before',
        ],
    ];

    /** Inventory › Counts › Count today (the swap release, docs/decisions.md SW18-SW20): the page's words. */
    public const COUNT_TODAY = [
        'marks' => 'Not found on the shelf',
        'marks_text' => 'A packer did not find these while CW had them on the shelf and nothing on its way. They stay on sale.',
        'none' => 'Nothing to count from the packing benches.',
        'none_text' => 'When a packer does not find an item CW has on the shelf, it comes here.',
        'below' => 'Below zero now',
        'below_text' => 'Items CW holds below zero at a selling warehouse: a count puts the figure right.',
        'below_none' => 'No item is below zero.',
        'col_item' => 'Item',
        'col_where' => 'Warehouse',
        'col_shelf' => 'CW shelf figure',
        'col_way' => 'On its way',
        'col_times' => 'Times reported',
        'col_first' => 'First report',
        'col_last' => 'Last report',
        'col_answer' => 'Answer',
        'report' => '%s, %s, order %s',
        'count_it' => 'Count it',
        'clear' => 'Clear',
        'note' => 'Why it needs no count',
        'shown' => 'The newest %s of %s are shown.',
        'below_shown' => 'The lowest %s of %s are shown.',
        'cleared' => 'Cleared: %s is off the count list.',
        'error_mark_closed' => 'This item is off the count list already: nothing changed.',
        'error_unknown_mark' => 'There is no such item on the count list.',
    ];

    /** The swap release (docs/decisions.md SW1, SW13): a swap's and a cancel's reason in words. */
    public const SWAP_REASON = [
        'not_on_shelf' => 'not on the shelf',
        'damaged' => 'damaged',
        'other' => 'another reason',
    ];

    /** The swap release (SW2, SW7): why a swap link is not counted (sale_swap.why), in words. */
    public const SWAP_WHY = [
        're_send' => 'the order it was sent on is a re-send of an earlier order: its cost goes to the first order of that re-send chain, as for any re-send',
        'not_sub_order' => 'the order it was sent on is not a sub order of another order',
        'not_on_original' => 'the line it replaces is not a line of the order it was added to (that order may not have reached CW yet)',
        'not_cancelled' => 'the line it replaces is not cancelled',
        'line_removed' => 'the line it replaces is no longer on its order',
        'replacement_cancelled' => 'the item sent was cancelled',
        'not_paid' => 'the sub order is not paid',
        'rule_off' => 'swaps are switched off in the profit (Settings: Swaps in the profit)',
    ];

    /** CW-1180 (NR7): the system notes of stock movements in words (Stock > Movements); another note is shown as it is. */
    public const LEDGER_NOTE = [
        'cancel_not_restockable' => 'Cancelled by the store, not restockable',
        'uncancel_from_write_off' => 'Cancel taken back: the write-off undone',
        'after_write_off' => 'Cancel taken back after a count: a person checks it',
        'uncancel_from_verify' => 'Cancel taken back: moved back from Doubtful cancels',
        'after_verify' => 'Cancel taken back after Doubtful cancels was dealt with: a person checks it',
        // the swap release (docs/decisions.md SW16): the reason a store sent with its cancel
        'not_on_shelf_on_its_way' => 'Cancelled by the store, not on the shelf: stock is on its way, so it was only freed',
        'not_on_shelf_count' => 'Cancelled by the store, not on the shelf: on the Count today list',
        'reason_not_on_shelf' => 'Cancelled by the store: not on the shelf',
        'reason_damaged' => 'Cancelled by the store: damaged',
        'reason_other' => 'Cancelled by the store: another reason',
    ];

    /** Notices after saving a setting (ReferenceController). */
    public const SETTING_NOTICE = [
        'saved' => 'Saved. The new value works from now on.',
        'agreed' => 'Saved: the value is marked as agreed by the owner.',
        'unagreed' => 'Saved: the value is marked as not agreed yet.',
        'unchanged' => 'Nothing changed: the setting already had this value.',
    ];

    /** The Approval rules page (/ui/reference/approvals). */
    public const APPROVALS = [
        'records' => 'Records: who checks, and what needs an OK first',
        'count_one' => '1 rule',
        'count_many' => '%s rules',
        'records_text' => 'One rule for each kind of record. Kinds not in use yet keep their rule for when they come.',
        'suppliers' => 'Suppliers',
        'matching' => 'Matching products',
        'company' => 'Company details',
        'staff' => 'Staff access',
        'in_use' => 'In use',
        'later' => 'Not in use yet',
        'review' => 'Reviewer check after it is final',
        'review_all' => 'Every one',
        'review_over' => 'Only those over a limit',
        'review_none' => 'No check',
        'review_limit' => 'The limit for "only those over a limit" (items)',
        'days' => 'Days a reviewer has to check it (1 to 120)',
        'ok_first' => 'A reviewer\'s OK first',
        'ok_limit_PO' => 'Above this net value in £, no VAT (whole pounds)',
        'ok_limit_ADJ' => 'Above this many items put back',
        'ok_limit_SIN' => 'Above this many items put back',
        // The OK first for a big record (pack A1).
        'size' => 'A reviewer\'s OK first for a big record',
        'size_units' => 'More than this many units (empty: units are not checked)',
        'size_value' => 'Or worth more than this in £, whole pounds (empty: not checked)',
        'size_on' => 'More than %s needs a reviewer\'s OK first.',
        'size_off' => 'No OK first for a big record.',
        'size_units_part' => '%s units',
        'size_value_part' => '£%s',
        'size_or' => 'or',
        'reject' => 'What "Not OK" does',
        'reject_reverse' => 'Cancel it with a cancellation record',
        'reject_record' => 'Only record it (the person who made it fixes it)',
        'change_rule' => 'Change this rule',
        'save_rule' => 'Save the rule',
        'save' => 'Save',
        'number' => 'New number',
        'history' => 'Changes to this rule',
        'no_ok' => 'No OK needed first.',
        'units_cancel' => 'Putting back more than %s items without a supplier document needs a reviewer\'s OK first, also when a record is cancelled.',
        'always' => 'These always need a second OK and are not switched here: changing a match once the website sells warehouse stock, matching to a product '
            . 'someone said is wrong, and a join a Matcher asks for.',
        'others' => 'Other things could wait for a second person too, for example settings changes or warehouse changes. '
            . 'They are not built yet. Tell ' . self::ASK . ' if you want one.',
        'requests' => 'Changes of staff access waiting for a reviewer\'s OK: %s.',
        'requests_link' => 'See them',
        'nobody_can' => 'Nobody else can say OK now: no other person has a Reviewer job that works. Changes would wait until there is one.',
        'saved' => 'Saved. The rule works like this from now on.',
        'unchanged' => 'Nothing changed: the rule was already like that.',
        'look_only' => 'You can look; Admins and Reviewers change the rules.',
        // Review findings I1, M5, M7 and the nit of 8 Oct 2026.
        'loosen_rule' => 'Switching a rule off, or making it looser, needs a Reviewer. Making it stricter needs an Admin or a Reviewer.',
        'not_release' => 'Switching a rule off does not let through work already waiting for an OK: that still waits for its OK.',
        'loosen_admin' => 'You can make a rule stricter here. To switch one off or make it looser, ask a Reviewer.',
        'reject_record_only' => 'Not OK on a purchase order only records it: the buyer then cancels or corrects the order. An order with deliveries cannot be cancelled.',
        'reject_record_only_cnt' => 'Not OK on a stock count only records it: a count is put right by counting the item again, or by answering its differences.',
        'agreed' => 'The owner has agreed this rule',
        'items' => 'Items', // Pack B
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoices' => 'Supplier invoices',
        'ok_limit_SINV' => 'Above this many pounds charged over the order and the delivery (whole pounds)',
        'rule_difference' => 'An invoice that does not match by more than £%s waits for a reviewer\'s OK before it is final.',
    ];

    /** One switchable or numbered approval rule (Admin\ApprovalRules): its title and what it does on, off, or with its number. */
    public const RULE = [
        'approvals.supplier_activation' => [
            'title' => 'New suppliers',
            'on' => 'A new supplier, a supplier used again, and an overseas supplier\'s duty-stamp arrangement wait for a reviewer\'s OK before anyone orders from them.',
            'off' => 'Off: a buyer\'s request makes the supplier usable at once. The supplier page says it was approved alone.',
        ],
        'suppliers.change_review' => [
            'title' => 'Changed supplier details',
            'on' => 'When the details of a supplier we order from change, a reviewer checks them afterwards. Orders are not stopped.',
            'off' => 'Off: changed supplier details are not checked by a reviewer.',
        ],
        'suppliers.approval_due_days' => [
            'title' => 'Days to decide a supplier',
            'now' => 'A reviewer should decide a supplier approval within %s days.',
            'label' => 'Days (1 to 120)',
        ],
        'approvals.match_multiple' => [
            'title' => 'Matches where 1 sale is not 1 product',
            'on' => 'A match where 1 sale uses more or less than 1 warehouse product waits for a second matching lead.',
            'off' => 'Off: one person makes such a match alone.',
        ],
        'approvals.match_counted' => [
            'title' => 'Joining products whose stock was counted',
            'on' => 'Joining products whose stock was counted in the warehouse, or undoing such a join, waits for a second matching lead.',
            'off' => 'Off: one matching lead does it alone. The stock is still counted again afterwards.',
        ],
        'approvals.spot_check_size' => [
            'title' => 'Spot check size',
            'now' => 'A spot check holds %s strong matches. A smaller one never confirms the rest together.',
            'label' => 'Matches (5 to 200)',
            'note' => 'A change works for new spot checks only. A spot check already drawn keeps the size it was drawn with.',
        ],
        'approvals.company_own_change' => [
            'title' => 'Your own change of the company details',
            'on' => 'A reviewer who changes and confirms our name, numbers, purchasing e-mail or delivery address themselves gets another reviewer\'s check afterwards.',
            'off' => 'Off: such a change is not checked by a second reviewer.',
        ],
        'approvals.mapping_bulk_second_ok' => [
            'title' => 'Matches confirmed from a ticked list',
            'on' => 'Matches confirmed, and new products created, from a ticked list wait for a second matching lead (Second approval).',
            'off' => 'Off: they work at once. Each ticked product is still checked on its own, and the other rules still apply.',
        ],
        'approvals.staff_grant' => [
            'title' => 'Giving someone Admin, Reviewer or People manager',
            'on' => 'Giving someone the Admin, Reviewer or People manager job waits for a reviewer\'s OK. Nothing changes until then. '
                . 'So does a job that was given one of their powers on the Roles and permissions page.',
            'off' => 'Off: the admin\'s change works at once.',
        ],
        'approvals.staff_reset' => [
            'title' => 'Resetting the sign-in of an Admin, a Reviewer or a People manager',
            'on' => 'A new sign-in code, a new password or a new sign-up sheet for someone with Admin, Reviewer or People manager waits for a reviewer\'s OK. '
                . 'So does one for someone whose job was given one of their powers on the Roles and permissions page. '
                . 'The admin then makes it, once. With only one Reviewer, a reset of that Reviewer is done on the server.',
            'off' => 'Off: the admin makes it at once. The admin still never holds both keys of anybody.',
        ],
        // Pack B
        'approvals.item_by_hand_check' => [
            'title' => 'Items made by hand',
            'on' => 'A second person checks each item made by hand, afterwards, on Products › Add item. The item can be used at once.',
            'off' => 'Off: nobody else checks an item made by hand.',
        ],
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'approvals.invoice_accept_other' => [
            'title' => 'Accepting the differences of an invoice',
            'on' => 'The differences of an invoice that does not match are accepted by someone other than the person who made it final.',
            'off' => 'Off: the person who made the invoice final may accept its differences, with a reason. Every acceptance is recorded.',
        ],
    ];

    /** Reasons for stock changes: adding, renaming, switching off (/ui/reference/reasons, /reason). */
    public const REASONS_EDIT = [
        'add_title' => 'Add a reason',
        'code' => 'Short code (for files and spreadsheets)',
        'code_hint' => 'Small letters and digits, for example seal or damp. It never changes.',
        'name' => 'Name people see',
        'uses' => 'Used for',
        'direction' => 'Stock goes',
        'needs_note' => 'Needs a note',
        'gift' => 'It is a free gift',
        'add_button' => 'Add the reason',
        'rename' => 'Rename it',
        'rename_button' => 'Save the name',
        'switch' => 'Switch it off or on',
        'switch_off_text' => 'A switched-off reason is no longer offered, and a new record using it cannot be made final. Records that used it keep it, '
            . 'and a record already waiting for a reviewer\'s OK can still get its OK.',
        'switch_off_button' => 'Switch this reason off',
        'switch_on_button' => 'Switch this reason on again',
        'locked' => 'CW sets this reason itself: it is never changed.',
        'status_on' => 'In use',
        'status_off' => 'Switched off',
        'status' => 'In use',
        'facts' => 'About this reason',
        'look_only' => 'You can look; Admins and Reviewers change reasons.',
        // Where a reason is offered, also on the order screens (review finding I6, Y51).
        'uses_title' => 'Where it is offered',
        'uses_text' => 'Tick the lists that offer this reason, also the order screens\' lists. Records that used it keep it.',
        'uses_button' => 'Save where it is offered',
        // The stock-out rules of a reason (pack A1; owner answer Q5).
        'given_to' => 'A stock out with it names who it was given to',
        'given_to_short' => 'Needs a name',
        'below_zero' => 'It may take a protected product below zero',
        'below_zero_short' => 'May go below zero',
        'rules_title' => 'Stock-out rules',
        'rules_text' => 'A sample or staff use names the person it was given to. A protected product (one the websites must not oversell) never goes below zero, unless its reason allows it. Records already final keep what they were made with.',
        'rules_button' => 'Save the rules',
    ];

    /** Notices after a change of a reason. */
    public const REASON_NOTICE = [
        'added' => 'Done: the reason was added. It is offered from now on.',
        'renamed' => 'Saved: the reason has its new name.',
        'off' => 'Done: the reason is switched off.',
        'on' => 'Done: the reason is switched on again.',
        'unchanged' => 'Nothing changed: the reason was already like that.',
        'uses_saved' => 'Saved: the reason is offered in the lists you ticked.',
        'rules_saved' => 'Saved: the reason\'s stock-out rules are changed.',
    ];

    /** Warehouses and the places inside them (/ui/reference/warehouses, /{id}). */
    public const WAREHOUSES = [
        'name' => 'Warehouse',
        'status' => 'In use',
        'sold_from' => 'Websites sell from it',
        'owner' => 'Whose stock',
        'stock' => 'In the building',
        'places' => 'Places inside',
        'ours' => 'Ours',
        'theirs' => '%s (another account)',
        'balance_link' => 'What it holds and what we owe',
        'stock_line' => '%s items, %s products',
        'none' => 'none',
        'status_on' => 'In use',
        'status_off' => 'Switched off',
        'yes_sites' => 'Yes: %s',
        'yes_no_site' => 'Yes (no website yet)',
        'no' => 'No',
        'built_in' => 'The system works with this warehouse: it is never switched off, and whether websites sell from it never changes.',
        'tip' => 'The VPG 2 room: add it with "Another account\'s stock" (it is never sold from). The overflow room: open the main warehouse and add it as a place inside it.',
        'add_title' => 'Add a warehouse',
        'code' => 'Short code',
        'code_hint' => 'Capital letters and digits, for example ROOM2. It never changes.',
        'wh_name' => 'Name',
        'owner_q' => 'Whose stock is kept here?',
        'owner_ours' => 'Ours',
        'owner_other' => 'Another account\'s, for example VPG 2 (never sold from)',
        'owner_name' => 'Name of that account',
        'sellable' => 'Websites may sell from it',
        'sellable_confirm' => 'Yes, websites may sell from this warehouse',
        'note' => 'Note (optional)',
        'add_button' => 'Add the warehouse',
        'code_label' => 'Short code',
        'stock_now' => 'Stock here now',
        'in_building' => 'In the building',
        'sold_waiting' => 'Sold, waiting to ship',
        'reserved' => 'Reserved (not paid)',
        'with_stock' => 'Products with stock',
        'websites' => 'Websites selling from it',
        'assigned' => 'Other websites using it',
        'rename' => 'Name and note',
        'rename_button' => 'Save the name and note',
        'owner_title' => 'Whose stock',
        'owner_button' => 'Save whose stock it is',
        'sellable_title' => 'Can websites sell from it?',
        'sellable_now_yes' => 'Websites may sell from it.',
        'sellable_now_no' => 'Websites may not sell from it.',
        'sellable_text' => 'This changes what the websites may sell. A website sells from it only once ' . self::ASK . ' points the website at it on the server.',
        'sellable_confirm_off' => 'Yes, websites may no longer sell from it',
        'sellable_on_button' => 'Let websites sell from it',
        'sellable_off_button' => 'Stop websites selling from it',
        'in_use' => 'Websites sell from it now (%s): ' . self::ASK . ' moves them to another warehouse first.',
        'switch_title' => 'Switch it off or on',
        'switch_off_text' => 'Only an empty warehouse is switched off: no stock, no website, no record waiting. It is never deleted.',
        'switch_off_confirm' => 'Yes, switch it off',
        'switch_off_button' => 'Switch this warehouse off',
        'switch_on_button' => 'Switch it on again',
        'not_empty' => 'It cannot be switched off yet: %s.',
        'places_title' => 'Places inside (optional)',
        'places_text' => 'Shelves or rooms inside this warehouse, for example the overflow room. Nothing asks for a place: stock is not split by place yet.',
        'places_none' => 'No places yet.',
        'place_code' => 'Short code',
        'place_code_hint' => 'Capital letters, digits and -, for example A-01 or OVERFLOW.',
        'place_name' => 'Name',
        'place_add' => 'Add a place',
        'place_add_button' => 'Add the place',
        'place_change' => 'Change this place',
        'place_rename_button' => 'Save the place',
        'place_off_button' => 'Switch this place off',
        'place_on_button' => 'Switch this place on again',
        'history' => 'Changes to this warehouse',
        'look_only' => 'You can look; Admins and Reviewers change warehouses.',
        // Whose stock changes only while the warehouse is empty, with a tick (review finding I4, Y48).
        'owner_text' => 'Whose stock it holds changes only while the warehouse is empty. Another account\'s stock becomes ours only with a release invoice.',
        'owner_confirm' => 'Yes, change whose stock this warehouse holds',
        'owner_not_empty' => 'Whose stock it holds cannot change now: %s. It changes only while the warehouse is empty. Another account\'s stock becomes ours only with a release invoice.',
    ];

    /** Why a warehouse cannot be switched off (Admin\Warehouses::notEmpty). */
    public const WHY_NOT_EMPTY = [
        'stock' => 'it holds stock',
        'website' => 'a website uses it',
        'records' => 'a record that is not final names it',
        'counts' => 'a recount is open there',
    ];

    /** Notices after a change of a warehouse or a place. */
    public const WAREHOUSE_NOTICE = [
        'added' => 'Done: the warehouse was added.',
        'saved' => 'Saved.',
        'unchanged' => 'Nothing changed: it was already like that.',
        'off' => 'Done: the warehouse is switched off.',
        'on' => 'Done: the warehouse is switched on again.',
        'place_added' => 'Done: the place was added.',
        'place_saved' => 'Saved: the place is changed.',
    ];

    /**
     * A website's mode (channel.mode, the site's own CW_MODE). CW-1266 (the owner, 14 Dec 2026: "Yes, rename it"): `orders` is no channel.mode
     * but the word of an orders_only shop in shadow (storeMode()), which CW-1145 / CW-1228 run so by design: CW takes every paid order and its stock.
     */
    public const MODE = [
        'off' => 'Off',
        'shadow' => 'Watching only',
        'live' => 'Live',
        'orders' => 'Live (orders only)',
    ];

    /** The Websites page (/ui/system/sites). */
    public const SITES = [
        'mode' => 'In CW',
        'site_mode' => 'The website says',
        'contact' => 'Last contact',
        'queue' => 'Waiting to send to CW',
        'dead' => 'Failed for good',
        'feed' => 'Stock changes not taken yet',
        'sells_from' => 'Sells from',
        'writer' => 'Stock writer',
        'mismatch' => 'The website runs in another mode than CW. The lower one applies.',
        'never' => 'never',
        'ago' => '%s (%s ago)',
        'no_contact' => 'No contact for %s.',
        'no_contact_ever' => 'It has not contacted CW yet.',
        'queue_line' => '%s changes, the oldest %s old',
        'nothing' => 'nothing',
        'not_reported' => 'not reported yet',
        'feed_line' => '%s (CW stock reached it up to %s)',
        // CW-1145 (HY8): a shop whose orders only hold and take stock (Hayati Vapes) reads no stock feed
        'feed_not_used' => 'not used: this shop only sends its paid orders',
        'writer_on' => 'On',
        'writer_waiting' => 'Switched on: starts when the website is live',
        'writer_off' => 'Off',
        'code' => 'Short code',
        'connector' => 'Connector version',
        'key' => 'Key set',
        'ips' => 'Allowed addresses',
        'commands' => 'What ' . self::ASK . ' runs on the CW server to change this website. Each one is a test run until he adds the apply option.',
        'none' => 'There is no website yet.',
        'seconds' => '%s seconds',
        'minutes' => '%s minutes',
        'hours' => '%s hours',
        'days' => '%s days',
        // Pack F (PF4): the store's ERPNext relay.
        'relay' => 'Messages from ERPNext',
        'relay_all' => 'All received',
        'relay_none' => 'None received',
        'relay_some' => 'Received: %s',
        'relay_returns' => '. Returns of older orders received too',
        'look' => 'Needs a look', // the board's tag on a store that never called or whose mode differs (wave w13, W13.18)
    ];

    /** What each server command of the Websites page does (Admin\Sites::commands). */
    public const SITE_COMMAND = [
        'mode' => 'Move to the next mode',
        'writer' => 'Switch the stock writer',
        'ips' => 'Change the allowed addresses',
        'warehouse' => 'Sell from another warehouse',
        'key' => 'Make a new key',
        'health' => 'List the problems of every website',
        // Pack F (PF4)
        'relay' => 'Give or end the messages from ERPNext',
    ];

    /** The System checks page (/ui/system/checks). */
    public const INTEGRITY = [
        'last' => 'Last check',
        'result_ok' => 'Everything agreed',
        'result_bad' => '%s problems found',
        'result_one' => '1 problem found',
        'took' => 'Finished %s, after %s seconds.',
        'details' => 'What was found (for ' . self::ASK . ')',
        'more' => 'Only the first %s are kept here. The server log has all of them.',
        'earlier' => 'Earlier checks',
        'when' => 'When',
        'result' => 'Result',
        'none' => 'No check has run yet. It runs every night.',
        'stale' => 'The last check finished %s. It should run every night: tell ' . self::ASK . '.',
        'tell' => 'Tell ' . self::ASK . ' the same day. Nothing is fixed by itself.',
    ];

    /** The audit log (/ui/system/audit). */
    public const AUDIT = [
        'from' => 'From',
        'to' => 'To',
        'who' => 'Who',
        'everyone' => 'Everyone',
        'system' => 'Set up by CW (jobs on the server)',
        'sites' => 'Websites',
        'record' => 'Kind of record',
        'any' => 'Any',
        'id' => 'Record number',
        'action' => 'What was done',
        'anything' => 'Anything',
        'search' => 'Search',
        'clear' => 'Clear the search',
        'download' => 'Download as a spreadsheet (CSV, opens in Excel)',
        'shown' => '%s entries, newest first.',
        'older' => 'Older entries',
        'none' => 'Nothing was recorded for this search.',
        'none_text' => 'Try more days, or clear the search.',
        'when' => 'When',
        'details' => 'Details',
        'ip' => 'From address',
        'cw' => 'set up by CW',
        'bad_filter' => 'This search cannot be done: %s. Nothing was searched.',
        'find' => 'Find a record number', // the toolbar's one search (wave w13, W13.8)
    ];

    /** audit_log.entity_type => the kind of record (the audit log's filter and rows; another type is made readable). */
    public const AUDIT_RECORD = [
        'app_setting' => 'Setting',
        'api_credential' => 'API key', // 0063 (AK3)
        'erp_pi' => 'ERPNext purchase invoice', // CW-917 (EC14)
        'barcode_review' => 'Barcode to check',
        'brand' => 'Brand',
        'channel' => 'Website',
        'company_profile' => 'Company details',
        'other_account_entry' => 'Balance owed to another account',
        'demand_anomaly' => 'Days left out of sales',
        'document' => 'Record',
        'document_type' => 'Rule of a kind of record',
        'import_run' => 'Import',
        'incident' => 'Incident',
        'item_card' => 'Product card',
        'key_sample' => 'Spot check',
        'listing' => 'Website product',
        'mapping_batch' => 'Bulk action on matches',
        'match_decision' => 'Match',
        'match_run' => 'Computer check',
        'reason_code' => 'Reason for a stock change',
        'reservation' => 'Website order',
        'sales_import_batch' => 'Sales data',
        'sku' => 'Warehouse product',
        'sku_barcode' => 'Barcode',
        'staff_user' => 'Staff member',
        'stored_file' => 'File',
        'supplier' => 'Supplier',
        'supplier_item' => 'Supplier\'s product',
        'warehouse' => 'Warehouse',
        'warehouse_location' => 'Place in a warehouse',
        // Pack B
        'item_family' => 'Family',
        'item_pack' => 'Pack item',
        // Pack F (PF5)
        'goods_in_suspense' => 'ERPNext line to place',
        'count_review' => 'Stock figure to check',
        'policy_review' => 'Selling-mode change to check',
        'oversell_event' => 'Oversold order',
        'relay' => 'Message from ERPNext',
        // Pack H (0038).
        'counterparty' => 'Customer',
        'counterparty_entry' => 'What a customer owes',
        'counterparty_price' => 'Price a customer paid',
    ];

    /** The first part of an audit action => what kind of thing was done (the audit log's filter and rows). */
    public const AUDIT_FAMILY = [
        'count' => 'Stock counts',
        'setting' => 'Settings',
        'document_type' => 'Rules of records',
        'reason' => 'Reasons for stock changes',
        'warehouse' => 'Warehouses',
        'location' => 'Places in warehouses',
        'staff' => 'Staff access',
        'login' => 'Signing in',
        'logout' => 'Signing out',
        'password' => 'Passwords',
        'supplier' => 'Suppliers',
        'supplier_item' => 'Suppliers\' products',
        'po' => 'Purchase orders',
        'document' => 'Records',
        'grn' => 'Deliveries',
        'incident' => 'Incidents',
        'company' => 'Company details',
        'item_card' => 'Product cards',
        'sku_barcode' => 'Barcodes',
        'barcode_review' => 'Barcodes to check',
        'mapping' => 'Matching',
        'listing' => 'Website products',
        'channel' => 'Websites',
        'reorder' => 'Reorder',
        'sales' => 'Sales data',
        'selling_mode' => 'Selling modes',
        'reservation' => 'Website orders',
        'file' => 'Files',
        'stockop' => 'Stock records',
        'account' => 'Balance owed to another account',
        // Pack B
        'item' => 'Items made by hand',
        'family' => 'Families',
        'pack' => 'Pack items',
        'repack' => 'Repacks',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoice' => 'Supplier invoices',
        'credit_note' => 'Supplier credit notes',
        'return' => 'Returns to suppliers',
        // Pack F (PF5)
        'goods_in_suspense' => 'ERPNext lines to place',
        'count_review' => 'Stock figures to check',
        'policy_review' => 'Selling-mode changes to check',
        'oversell_event' => 'Oversold orders',
        'queue' => 'The stores\' queues',
        'relay' => 'Messages from ERPNext',
        'sku' => 'Warehouse products',
        // ---- Pack E
        'permission' => 'Who can do what',
        // ---- end Pack E
        // Pack H (0038).
        'handover' => 'Hand-overs',
        'takeback' => 'Take-backs', // CW-1259 (0101)
        'counterparty' => 'Customers of hand-overs',
        'erp_copy' => 'Invoices from ERPNext', // CW-917 (EC14)
        'api' => 'API keys', // 0063 (AK3)
    ];

    /** audit_log.action => what was done, for the actions people look for most (the others: their kind, AUDIT_FAMILY). */
    public const AUDIT_ACTION = [
        'setting.change' => 'Setting changed',
        // 0063 (AK3): Settings › APIs (the key and the secret are never in the row)
        'api.save' => 'API key saved',
        'api.remove' => 'API key removed',
        'api.check' => 'API connection checked',
        'permission.change' => 'Changed which jobs can do a task', // Pack E
        'document_type.change' => 'Rule of a kind of record changed',
        'reason.add' => 'Reason added',
        'reason.rename' => 'Reason renamed',
        'reason.switch_off' => 'Reason switched off',
        'reason.switch_on' => 'Reason switched on again',
        'reason.rules' => 'Reason\'s stock-out rules changed',
        'stockop.create' => 'Stock record started',
        'stockop.header' => 'Stock record\'s details changed',
        'count.open' => 'Count sheet opened',
        'count.upload' => 'Count sheet filled in from a file',
        'count.accept' => 'Count difference accepted',
        'count.reject' => 'Count difference rejected and the count put back',
        'account.payment' => 'Payment to another account recorded',
        'account.payment_reverse' => 'Payment to another account reversed',
        'warehouse.add' => 'Warehouse added',
        'warehouse.rename' => 'Warehouse renamed',
        'warehouse.sellable' => 'Selling from a warehouse changed',
        'warehouse.owner' => 'Whose stock a warehouse holds changed',
        'warehouse.switch_off' => 'Warehouse switched off',
        'warehouse.switch_on' => 'Warehouse switched on again',
        'location.add' => 'Place added',
        'location.rename' => 'Place renamed',
        'location.switch_off' => 'Place switched off',
        'location.switch_on' => 'Place switched on again',
        'mapping.bulk' => 'Bulk action on matches',
        'mapping.bulk_start' => 'Bulk action started from a form',
        'mapping.arrival_check' => 'The check on arrival ran',
        'listing.website_state' => 'Website state of a store\'s variants loaded',
        'staff.create' => 'Staff member added',
        'staff.roles' => 'Jobs changed',
        'staff.activate' => 'Can sign in again',
        'staff.deactivate' => 'Stopped from signing in',
        'staff.reset' => 'Sign-in reset',
        'staff.sign_out' => 'Signed out by an admin',
        'staff.setup' => 'Set up their sign-in',
        'staff.setup_fail' => 'Sign-in set-up did not work',
        'staff.role_request' => 'Asked for Admin, Reviewer or People manager',
        'staff.role_request_reject' => 'Request for Admin, Reviewer or People manager refused',
        'staff.role_request_withdraw' => 'Request for Admin, Reviewer or People manager withdrawn',
        'login.ok' => 'Signed in',
        'login.fail' => 'Sign-in did not work',
        'logout' => 'Signed out',
        'password.change' => 'Password changed',
        'password.fail' => 'Wrong old password',
        'supplier.activate_alone' => 'Supplier switched on without a second person',
        'channel.mode' => 'Website mode changed',
        'channel.allowlist' => 'Website addresses changed',
        'channel.site_writer' => 'Stock writer switched',
        'channel.warehouse_move' => 'Website moved to another warehouse',
        'staff.setup_start' => 'Started setting up their sign-in',
        'staff.new_code' => 'Set up a new sign-in code',
        'staff.setup_closed' => 'Sign-in set-up closed after too many wrong tries',
        'staff.reset_request' => 'Asked for a reviewer\'s OK to reset a sign-in',
        'staff.reset_request_approve' => 'Reset of a sign-in OK\'d',
        'supplier.alone_checked' => 'Supplier made usable alone: checked afterwards',
        // Pack B
        'item.create' => 'Item made by hand',
        'item.check' => 'Item made by hand checked',
        'family.create' => 'Family added',
        'family.rename' => 'Family renamed',
        'family.switch' => 'Family switched off or on',
        'family.assign' => 'Item put in a family',
        'family.unassign' => 'Item taken out of its family',
        'family.bulk_assign' => 'Items put in a family together',
        'family.bulk_remove' => 'Items taken out of a family together',
        'pack.create' => 'Pack item defined',
        'pack.switch' => 'Pack item switched off or on',
        'repack.book' => 'Repack booked',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'invoice.create' => 'Supplier invoice started',
        'invoice.header' => 'Supplier invoice\'s details changed',
        'invoice.add_delivery' => 'Delivery added to a supplier invoice',
        'invoice.add_order' => 'Order added to a supplier invoice',
        'invoice.post' => 'Supplier invoice made final',
        'invoice.reverse' => 'Supplier invoice cancelled',
        'invoice.accept' => 'Differences of a supplier invoice accepted',
        'invoice.accept_dropped' => 'Acceptance of a supplier invoice\'s differences dropped: its match changed',
        'invoice.recheck' => 'Invoices checked again',
        'credit_note.create' => 'Supplier credit note started',
        'credit_note.header' => 'Supplier credit note\'s details changed',
        'credit_note.post' => 'Supplier credit note made final',
        'credit_note.reverse' => 'Supplier credit note cancelled',
        // CW-917 (EC14): the copies of ERPNext purchase invoices.
        'invoice.copy' => 'Copy of an ERPNext purchase invoice made',
        'credit_note.copy' => 'Copy of an ERPNext debit note made',
        'erp_copy.copy' => 'ERPNext purchase invoice copied',
        'erp_copy.reverse' => 'Copy of an ERPNext purchase invoice cancelled',
        'return.create' => 'Return to a supplier started',
        'return.header' => 'Return\'s details changed',
        'return.post' => 'Return to a supplier made final',
        'return.reverse' => 'Return to a supplier cancelled',
        // Pack F (PF4-PF9)
        'channel.relay' => 'Messages from ERPNext given or ended',
        'relay.reconciliation' => 'ERPNext corrections received',
        'relay.mode' => 'ERPNext selling-mode changes received',
        'goods_in_suspense.book' => 'ERPNext line booked on an item',
        'goods_in_suspense.correction' => 'ERPNext correction placed on an item',
        'goods_in_suspense.dismiss' => 'ERPNext line closed without booking',
        'count_review.confirm' => 'ERPNext correction confirmed',
        'count_review.confirm_all' => 'Confirm all ERPNext corrections',
        'count_review.confirm_all_end' => 'Confirm all ERPNext corrections: what it did',
        'count_review.dismiss' => 'ERPNext correction closed',
        'policy_review.accept' => 'ERPNext selling-mode change accepted',
        'policy_review.dismiss' => 'ERPNext selling-mode change closed',
        'oversell_event.handle' => 'Oversold order handled',
        'oversell_event.note' => 'Note added to an oversold order',
        // Doubtful stock (0066, docs/decisions.md DS1)
        'stock_doubt.load' => 'Doubtful stock list loaded',
        'stock_doubt.count' => 'Doubtful item saved from the shelf',
        'stock_doubt.clear' => 'Doubtful item checked and booked',
        'stock_doubt.dismiss' => 'Doubtful item marked not needed',
        'count_today.clear' => 'Count today item cleared', // the swap release (SW19)
        // Pack H (0038).
        'handover.create' => 'Hand-over started',
        'handover.header' => 'Hand-over\'s details changed',
        'handover.copy' => 'Hand-over copied',
        // CW-1259 (0101): take-backs.
        'takeback.create' => 'Take-back started',
        'takeback.header' => 'Take-back\'s details changed',
        'takeback.copy' => 'Take-back copied',
        'counterparty.add' => 'Customer added',
        'counterparty.change' => 'Customer changed',
        'counterparty.switch_off' => 'Customer switched off',
        'counterparty.switch_on' => 'Customer switched on again',
        'counterparty.price_import' => 'Old prices of customers loaded',
        'counterparty.payment' => 'Payment received from a customer recorded',
        'counterparty.payment_reverse' => 'Payment received from a customer reversed',
    ];

    /** What each permission lets a person do (the "Who can do what" page; Permissions::MAP). */
    public const PERMISSION = [
        'catalogue.view' => 'Look at products and find them',
        'linking.view' => 'Look at the matching pages',
        'mapping.decide' => 'Match website products to warehouse products',
        'mapping.approve' => 'Give the second OK of a match, decide when clues disagree, join duplicates',
        'staff.view' => 'Look at staff and their access',
        'staff.manage' => 'Add staff, give jobs, reset a sign-in, stop people signing in',
        'reference.view' => 'Look at the settings, rules and lists',
        'documents.view' => 'Look at records',
        'documents.review' => 'Check other people\'s records',
        'documents.approve' => 'Give the OK a record waits for',
        'accounts.view' => 'Look at stock values for the accounts (coming later)',
        'doc.PO.post' => 'Make, confirm, send, cancel and correct purchase orders',
        'doc.GRN.post' => 'Start, check and book in deliveries',
        'doc.SINV.post' => 'Book supplier invoices (Invoices)',
        'doc.DN.post' => 'Send goods back to suppliers (Returns)',
        'doc.CNT.post' => 'Count stock on the shelves and answer count differences',
        'doc.ADJ.post' => 'Correct stock and write it off (Adjustments)',
        'doc.WO.post' => 'Write stock off (coming later)',
        'doc.TRD.post' => 'Hand stock to sister shops, our shop units and trade customers (Hand-overs)',
        'doc.TRB.post' => 'Take stock back from our shops (Trade sales › Take back)', // CW-1259 (0101)
        'doc.SIN.post' => 'Book stock in without a supplier delivery (Stock in)',
        'doc.SOUT.post' => 'Book stock out without a website sale (Stock out)',
        'doc.TRF.post' => 'Move stock between warehouses and places (Transfers)',
        'doc.REL.post' => 'Release another account\'s stock into ours (Releases)',
        'accounts.pay' => 'Record payments to another account (Balance owed)',
        'suppliers.view' => 'Look at suppliers',
        'suppliers.manage' => 'Add and change suppliers',
        'suppliers.approve' => 'Approve suppliers',
        'purchasing.view' => 'Look at purchase orders',
        'reorder.view' => 'Look at what to buy and the sales data',
        'reorder.manage' => 'Change the what-to-buy settings and work sales out again',
        'company.edit' => 'Change the company details',
        'company.confirm' => 'Confirm the company details',
        'catalogue.edit' => 'Change product cards and barcodes',
        'receiving.view' => 'Look at deliveries',
        'incidents.view' => 'Look at incidents',
        'incidents.resolve' => 'Close incidents',
        'modes.set' => 'Set the selling mode on the websites',
        'settings.manage' => 'Change settings, approval rules, reasons and warehouses',
        'audit.view' => 'Read the audit log',
        'system.view' => 'Look at the websites\' link and the system checks',
        'staff.approve' => 'Give the OK when someone is given Admin, Reviewer or People manager',
        'sales.view' => 'Look at each store\'s orders, dispatch and returns (Sales)', // pack D (PD2)
        // Pack B
        'items.create' => 'Add items by hand (Add item)',
        'families.manage' => 'Make families and put items in them (Families)',
        'doc.RPK.post' => 'Break packs into singles and make packs (Repack)',
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'doc.SCN.post' => 'Book supplier credit notes (Invoices)',
        'invoices.view' => 'Look at supplier invoices, credit notes and the deliveries not invoiced yet',
        'invoices.accept' => 'Accept the differences of an invoice that does not match',
        'returns.view' => 'Look at returns to suppliers',
        // Pack F (PF5)
        'queues.view' => 'Look at what the stores sent that needs a person',
        'queues.suspense' => 'Place ERPNext lines the warehouse system could not match',
        'queues.corrections' => 'Confirm or close ERPNext stock corrections',
        'queues.modes' => 'Accept or close ERPNext selling-mode changes',
        'queues.oversell' => 'Handle oversold orders and add notes',
        // ---- Pack E
        'reports.view' => 'Look at the reports: stock and sales by store, low and slow stock',
        'values.view' => 'Look at what the stock is worth in pounds',
        // ---- end Pack E
        // Pack H (0038; docs/decisions.md PH13).
        'handovers.customers' => 'Add and change the customers of hand-overs and their prices',
        'handovers.pay' => 'Record payments received from customers (Hand-overs > Balances)',
        'duty.view' => 'Look at the duty register',
        'profit.view' => 'Look at the profit on every order', // 0074 (docs/decisions.md PR23)
        'delivery.view' => 'Look at the delivery bills', // 0077 (docs/decisions.md DL15)
        'delivery.upload' => 'Upload, replace and undo delivery bills', // 0077 (docs/decisions.md DL15)
        'expenses.view' => 'Look at the expenses and the regular costs', // 0079 (docs/decisions.md EX12)
        'expenses.edit' => 'Add, change and delete expenses and regular costs', // 0079 (docs/decisions.md EX12)
        'papers.view' => 'Open the scanned files of the expenses and see deleted records', // 0088 (docs/decisions.md OV7)
    ];

    /** CW-1198 (0088; docs/decisions.md OV11-OV14; PLAN 4, 6 and 13): Profit > Dashboard. */
    public const DASH = [
        'greeting' => 'Hello, %s',
        'shown' => '%1$s - %2$s to %3$s - amounts without VAT - as at %4$s',
        'refresh' => 'Refresh',
        'days' => 'Days',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'last_7' => 'Last 7 days',
        'this_week' => 'This week',
        'last_week' => 'Last week',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'last_30' => 'Last 30 days',
        'choose' => 'Choose the days',
        'compare' => 'Compare with the days before',
        'compare_line' => 'Against %1$s to %2$s.',
        'no_before' => 'No earlier figures: CW holds figures from %s.',
        'cut' => 'At most %d days are shown at once: the days were cut at the front.',
        'glance' => 'At a glance (a click sets the days)',
        'glance_real' => 'real profit %s',
        'glance_no_real' => 'real profit not started',
        'tiles' => 'Key figures',
        'sales' => 'Sales',
        'real' => 'Real profit',
        'margin' => 'Goods margin',
        'orders' => 'Orders',
        'avg' => 'Average order',
        'units' => 'Units sold',
        'real_pct' => '%s of its sales',
        'profit_goods' => 'profit on goods %s',
        'per_order' => '%s an order',
        'up' => 'up %s',
        'down' => 'down %s',
        'same' => 'the same',
        'was' => '(was %s)',
        'points_up' => 'up %s points',
        'points_down' => 'down %s points',
        'not_started' => 'starts %s',
        'no_start' => 'not started',
        'no_real' => 'Real profit needs the expenses: not shown to your job.',
        'real_line' => 'Real profit counts each shop from its own first day: its sales are %1$s of the %2$s above.',
        'estimated' => 'estimated',
        'incomplete' => 'not complete',
        'incomplete_tip' => '%s units wait for their buying price.',
        'gp_tip' => 'Card fees are estimated until the month\'s invoice is entered.',
        'est_tip' => 'Delivery not billed yet is estimated until the carrier\'s bill for it is in.',
        'open' => 'Open',
        'today_card' => 'Today so far',
        'today_line' => '%1$s sales - %2$s orders - margin %3$s',
        'same_time' => 'The same time last %1$s (to %2$s): %3$s - %4$s orders',
        'hours' => 'Orders per hour: today\'s bars, last week\'s line',
        'hour_tip' => '%1$s:00-%2$s:00|%3$s orders, %4$s|last week %5$s',
        'yesterday_card' => 'Yesterday',
        'day_chart' => 'Sales and profit day by day',
        'week_chart' => 'Sales and profit week by week',
        'month_chart' => 'Sales and profit month by month',
        'line_real' => 'Real profit',
        'line_profit' => 'Profit on goods',
        'line_orders' => 'Orders',
        'bars_sales' => 'Sales',
        'faint_before' => 'Sales, the days before',
        'days_checking' => 'Day figures are being checked: the real profit of each day is not shown now (line, day table, downloads). The Real profit page has the figures.',
        'glance_checking' => 'real profit being checked',
        'facts_preparing' => 'Being prepared: shown once the order figures are worked out.',
        'wf' => 'Where the money went',
        'wf_checking' => 'This picture is being checked. The Real profit tile and the Real profit page have the figures.',
        'wf_goods' => 'Sales (less refunds)',
        'wf_cost' => 'What the goods cost us',
        'wf_delivery' => 'Delivery charged',
        'wf_delivery_cost' => 'Delivery (the carriers\' bills)',
        'wf_delivery_est' => 'Delivery not billed yet (estimated)',
        'wf_fees' => 'PayPal fees',
        'wf_gp' => 'Card fees (Global Payments)',
        'wf_expenses' => 'Expenses (invoices added)',
        'wf_regular' => 'Regular costs',
        'wf_real' => 'Real profit',
        'wf_none' => 'Real profit has not started for this shop in these days.',
        'look' => 'Needs a look',
        'look_no_cost' => '%s units wait for their buying price',
        'look_gp' => 'Card fees are estimated: the month\'s invoice is not entered yet (all shops)',
        'look_bills' => 'Delivery bills loaded up to: %s (all shops)',
        'look_loss' => '%1$s orders were sold at a loss (%2$s of orders)',
        'look_products' => '%1$s products lost money: %2$s in all',
        'look_not_started' => '%1$s: real profit starts %2$s',
        'look_none' => 'Nothing needs a look.',
        'shops' => 'The shops side by side',
        'shop' => 'Shop',
        'all_shops' => 'All shops',
        'profit_goods_col' => 'Profit on goods',
        'own_line' => 'Vape Big\'s own goods are shown apart, not in our figures.',
        'products' => 'Best sellers and biggest losses',
        'by_product' => 'Product',
        'by_brand' => 'Brand',
        'by_supplier' => 'Supplier',
        'top' => 'Top 10 by profit',
        'losses' => 'Biggest losses',
        'gifts_out' => 'Leave out gifts (sold under 5p a unit)',
        'gifts_in' => 'Show gifts too',
        'products_over' => 'For more than %d days the lists are on Profit by product.',
        'all_products' => 'All products',
        'units_col' => 'Units',
        'profit_col' => 'Profit',
        'loss_col' => 'Loss',
        'no_rows' => 'Nothing in these days.',
        'delivery' => 'Delivery: charged against cost',
        'charged' => 'Charged',
        'bills' => 'Carriers\' bills',
        'not_billed' => 'Not billed yet (estimated)',
        'result' => 'Result',
        'per_order_line' => 'Per order: charged %1$s, cost %2$s',
        'bills_to' => 'Bills loaded up to: %s',
        'fees' => 'Payment fees',
        'paypal' => 'PayPal fees',
        'card' => 'Card fees',
        'card_pay' => 'Card and payment fees', // CW-1230 round 2: a WooCommerce shop's payment fees are on the same line
        'fees_pct' => '%s of the real profit\'s sales',
        'ways' => 'Orders by payment way',
        'refunds' => 'Refunds, discounts, re-sends',
        'paid_count' => 'Of %1$s paid orders (%2$s of them with nothing left)',
        'refunded' => 'Orders with a refund',
        'refund_goods' => 'Refunded goods (with VAT)',
        'refund_delivery' => 'Refunded delivery (with VAT)',
        'discounts' => 'Discounts given (with VAT)',
        'resends' => 'Re-sends',
        'resend_cost' => 'Their cost',
        'paid_day' => 'Counted on the day the order was paid.',
        'partial' => 'Sent in part and follow-ups',
        'part_orders' => 'Orders sent in part',
        // OV18 (0097; the owner, 8 Dec 2026: "i need those in seperate coloum"): the orders sent in part in two columns, once part_refunded's backfill
        // verified it (before that, the one column above); the note says how the split is worked out (the final review: an inference, not proof)
        'part_refunded' => 'Sent in part, rest refunded',
        'part_to_follow' => 'Sent in part, rest to follow',
        'part_split_note' => 'Sent in part, rest refunded: worked out from the order - an item on it was cancelled and it went in one parcel. It is not proof '
            . 'that nothing is still owed: check the order\'s dispatch record. Sent in part, rest to follow: the rest is still to be sent, or went in a later parcel.',
        'multi_orders' => 'Orders with 2+ parcels',
        'follow_parcels' => 'Follow-up parcels (by label day)',
        'resent_orders' => 'Re-sent orders',
        'partial_note' => 'Orders on the day they were paid; follow-up parcels on the day their label was made.',
        'discount_card' => 'Discounts given on orders',
        'discount_orders' => 'Orders with a discount',
        'discount_total' => 'Discounts (with VAT)',
        // CW-1204 (docs/decisions.md PC7): the card split into points and coupons, and the coupon codes used
        'discount_split' => 'Points and coupons as each order\'s shop sent them. Not split: the rest of the day\'s discounts (orders whose shop has not sent '
            . 'its points and coupons yet, a staff discount on an office order, pennies the shop leaves).',
        'disc_points' => 'Points (with VAT)',
        'disc_points_orders' => 'Orders with points',
        'disc_coupons' => 'Coupons (with VAT)',
        'disc_coupon_orders' => 'Orders with a coupon',
        'disc_other' => 'Not split',
        'disc_differs' => '%s orders: points and coupons differ from the order\'s discount by more than a few pence (each order\'s page says both).',
        'codes_title' => 'Coupon codes used',
        'code_col' => 'Code',
        'code_orders' => 'Orders',
        'code_total' => 'Taken off (with VAT)',
        'code_none' => 'No coupon code was used on these days.',
        'code_nocode' => '(a code the shop had in another shape: not kept)',
        'code_rest' => '%s other codes',
        'codes_note' => 'The largest first. An order with two codes is in each code\'s row; the other codes\' row and the total count each order once.',
        'disc_max_days' => 'Points and coupons apart and the coupon codes: choose %s days or fewer.',
        'day_col' => 'Day',
        'total' => 'Total',
        'download' => 'Download',
        'csv' => 'CSV',
        'xlsx' => 'Excel',
        'show_figures' => 'Show the figures',
        'all_shops_link' => '(all shops)',
        'carrier_dpd' => 'DPD',
        'carrier_royal_mail' => 'Royal Mail',
        'carrier_parcel2go' => 'Parcel2Go',
    ];

    /** The "Who can do what" page (/ui/reference/access). */
    public const ACCESS = [
        'rules' => 'Rules that always apply',
        'rule_own' => 'Nobody approves or checks their own work.',
        'rule_admin' => 'Admin can only go with %s. While an account has Admin, its other jobs are switched off.',
        'rule_people' => 'A People manager adds staff and looks after their jobs and sign-in, and does nothing else. It goes with any other job '
            . 'but Admin, and nobody changes their own access.',
        'rule_settings' => 'Admins and Reviewers change settings, approval rules, reasons and warehouses. Admin still never makes, checks or approves stock records or matches.',
        'rule_approvals' => 'Which work waits for a second person is on the Approval rules page.',
        'by_job' => 'What each job may do',
        'by_task' => 'Who may do each thing',
        'task' => 'What',
        'who' => 'Who',
        'can' => 'Can:',
        'people' => 'Users',
        // ---- Pack E: the map can be changed on this page
        'rule_give' => 'Only a Reviewer gives a job something new to do, and never to a job they have themselves. Admins and Reviewers can take things away.',
        'change' => 'Change',
        'change_who' => 'Change who can',
        'fixed' => 'Fixed',
        'fixed_why' => 'This never changes here: every job needs it, or it guards staff and settings.',
        // ---- end Pack E
    ];

    // ---- Pack E (docs/decisions.md PE1-PE14): changing who can do what, and the Reports tabs -----------------------------------------

    /** One permission's page (/ui/reference/access?perm=…): who can do it, and the form that changes it. */
    public const ROLES_EDIT = [
        'now' => 'Who can do this now',
        'jobs' => 'Jobs that can do this',
        'jobs_hint' => 'Tick every job that should be able to do this.',
        'admin_never' => 'Admin never does other work.',
        'people_manager_never' => 'A People manager only looks after staff access.',
        'owner_never' => 'Business owner (view only) only looks at the Profit section: it never gets this task.', // CW-1198 (OV2)
        'looks_only' => 'This job can only look.',
        'always' => 'This job always keeps it.',
        'yours' => 'You have this job.',
        'give_rule' => 'Giving a job this needs a Reviewer. Nobody gives it to a job they have themselves.',
        'take_rule' => 'Admins and Reviewers can take it away from a job.',
        'read_only' => 'This only lets people look.',
        'acts' => 'This lets people change things.',
        'from_code' => 'As the system was delivered: nobody has changed it yet.',
        'save' => 'Save who can do this',
        'look_only' => 'You can look; Admins and Reviewers change who can do what.',
        'back' => 'Back to Roles and permissions',
        'none' => 'Nobody',
        'saved' => 'Saved. The jobs you ticked can do this from their next page.',
        'unchanged' => 'Nothing changed: the same jobs were ticked.',
    ];

    /** The refusals of a change of who can do what, by the service's error code (the service messages stay the API's). */
    public const ROLES_ERROR = [
        'own_job' => 'You cannot give this to a job you have yourself (%s). Nothing was saved. Ask another Reviewer.',
        'loosen_needs_reviewer' => 'Only a Reviewer gives a job something new to do. Nothing was saved. You can take things away.',
        'permission_locked' => 'This never changes on this page. Nothing was saved.',
        'acting_job' => 'Admin and the look-only jobs can never do this. Nothing was saved.',
        'people_manager_job' => 'A People manager only looks after staff access: it can never do this. Nothing was saved.',
        // CW-1198 (0088, OV2): the business owner's job keeps its own three tasks and never gets another
        'owner_view_job' => 'Business owner (view only) only looks at the Profit section: it can never get another task. Nothing was saved.',
        'required_job' => '%s always keep this. Nothing was saved.',
        'no_holders' => 'At least one job must be able to do this. Nothing was saved.',
        'bad_role' => 'Choose jobs from the list. Nothing was saved.',
        'unknown_permission' => 'There is no such task. Nothing was saved.',
    ];

    /** The Reports tabs (Reports › Stock by store, Sales by store, Low stock, Stock value, Slow stock). */
    /**
     * The standard report layout (the approved Reports artboard of 30 Oct 2026; docs/decisions.md RD-C11): the reports' names as the
     * artboard's "All reports" list writes them, its groups, the head's Export, the options card and its Run report, the report's own head
     * and its totals. (Part C of the redesign's step 2.)
     */
    /** The Profit screens (0074; docs/decisions.md PR23-PR28). */
    public const PROFIT = [
        // CW-1198 (0088, OV8, OV9): the Dashboard's line that names what is shown, its shop switch, and the shared pages' line
        'dash_to' => 'to',
        'dash_ex_vat' => 'amounts without VAT',
        'dash_shop' => 'Shop shown',
        'keep_shop' => 'Keep this shop',
        'keep_shop_help' => 'Show this shop on every Profit page while you go on using them. Show alone changes this page only.',
        'shared_bills' => 'These are all shops\' bills: a carrier\'s account serves several shops.',
        'shared_fees' => 'These are all shops\' card accounts: an account serves several shops.',
        // 0079 (docs/decisions.md EX15): Profit > Real profit, the drawing ProfitMonth's lines
        'real_sales' => 'Sales (less refunds)',
        'real_cost' => '− What the goods cost us',
        'real_delivery_charged' => '+ Delivery charged',
        'real_delivery' => '− Delivery (the carriers\' bills)',
        'real_fees' => '− PayPal fees',
        'real_fees_other' => 'of which: PayPal money on no order',
        'real_fees_not_built' => 'PayPal fees are not built yet for the other shops: they show 0.',
        // CW-1174 (0084, docs/decisions.md GPF11, GPF12): Global Payments' card fees
        'real_gp' => '− Card fees (Global Payments)',
        'real_gp_estimated' => 'estimated',
        'real_gp_other' => '(%s on no order)',
        'real_gp_note' => '%s\'s card fees (Global Payments, from %s) are estimated on each card order at the account\'s rate until the month\'s invoice is '
            . 'entered on Profit > Card fees; then they are the invoice\'s real charge, shared over the month\'s card orders.',
        // CW-1230 (MC15): a WooCommerce shop's payment fees (Hayati Vapes: PayPal's own fee per order; Elux Salt: estimated at its rate), on the same line
        'real_pay_note' => '%s\'s payment fees (from %s) are each order\'s own: the fee the shop reports for it, or estimated at the shop\'s card fee rate '
            . '(Settings, Profit). An order with neither has no fee yet.',
        'real_gp_doubt' => 'Check: the Global Payments expense of %s dated %s may be the %s invoice already entered on Profit > Card fees. If it is the same '
            . 'invoice, delete the expense, so it is not counted twice.',
        'real_gp_doubt_open' => 'Open the expense',
        'gp_table' => 'Card fee (Global Payments)',
        // CW-1204 (docs/decisions.md PC6): the order's points and coupons as its shop sent them
        'disc_table' => 'Points and coupons',
        'disc_points' => 'Points spent: %s points',
        'disc_coupon' => 'Coupon %s',
        'disc_coupon_nocode' => 'Coupon (its code was in another shape: not kept)',
        'disc_refunded' => 'given back on a refund',
        'disc_total' => 'Discount total',
        'disc_none' => 'No points or coupon were used on this order.',
        'disc_not_sent' => 'Points and coupons: not sent by this shop yet.',
        'disc_older' => 'As the shop sent them with an earlier version of this order (its newest version came without points and coupons).',
        'disc_differs' => 'The discount on this order\'s lines is %1$s; its points and coupons add up to %2$s.',
        'gp_order_estimate' => 'estimated at %s%% of %s, what the card was charged',
        'gp_order_actual' => 'its share of the %s invoice from Global Payments (by the %s the card was charged)',
        // CW-1230 (MC12): a WooCommerce shop's own figure of the order's payment fee (Hayati Vapes: what PayPal kept)
        'pay_order_actual' => 'the payment fee the shop reports for this order (what the payment provider kept, less what its refunds gave back)',
        // CW-1230 round 2 (Codex 1, A-L11; the report's a and c): a WooCommerce shop's payment fee, said as one; a fee not known; a label by its reference
        'pay_table' => 'Payment fee',
        'pay_order_unknown' => 'Fee not known: the shop sent no fee for this order and no rate is set for it',
        'real_pay' => '− Card and payment fees',
        'real_fee_unknown' => 'fee not known on %s orders',
        'real_fee_all_unknown' => 'Fee not known', // round 3 (A3-L1): every order of the days: no amount
        'by_reference_line' => 'Royal Mail labels put on this order by their reference (no parcel of theirs in CW): %s, on %s',
        'gp_how' => 'Every card order (card, Apple Pay, Google Pay) gets an estimated fee: what the card was charged times the account\'s rate. When Global '
            . 'Payments\' invoice for a month comes (early the next month: My Account > Reporting > Statements), enter it here. Its total net charge then '
            . 'replaces that month\'s estimates, shared over the month\'s card orders by amount, and its rate is used for the next estimates.',
        'gp_period_note' => 'Global Payments\' invoice for a month covers its batches from about the 30th of the month before to the 29th. CW puts it on '
            . 'the calendar month all the same, so each month equals its invoice to the penny; the two or three days at each end even out the next month.',
        'gp_fixed_note' => 'A fixed monthly charge of an account that takes no card payments (the Vape and Go MOTO account) is a regular cost, not entered here.',
        'gp_regular_link' => 'Regular costs',
        'gp_account_vpg_online' => 'Vape and Go Online',
        'gp_account_ef_online' => 'Electrofag Online',
        'gp_off' => 'Not switched on: its card orders get no fee yet.',
        'gp_on' => 'Counted from %s for %s, estimated at %s%%.',
        'gp_until' => 'Until %s.',
        'gp_merchant_missing' => 'Its merchant number is not set yet (Settings > Profit): its invoices cannot be entered until it is.',
        'gp_month' => 'Month',
        'gp_cw_takings' => 'CW card takings',
        'gp_fees_counted' => 'Card fees counted',
        'gp_invoice_col' => 'Invoice',
        'gp_none' => 'not entered yet',
        'gp_invoice_figures' => '%s on sales of %s (%s%%)',
        'gp_state_due' => 'being applied',
        'gp_add' => 'Enter a month\'s invoice',
        'gp_f_account' => 'Which account',
        'gp_f_month' => 'Month',
        'gp_f_merchant' => 'Merchant number (as printed)',
        'gp_f_date' => 'Invoice date',
        'gp_f_sales' => 'Sales (as printed)',
        'gp_f_net' => 'Total net charge',
        'gp_f_vat' => 'VAT',
        'gp_f_total' => 'Charge applied to account',
        'gp_f_note' => 'Note',
        'gp_f_use_rate' => 'Use its rate for the next estimates',
        'gp_f_gap_ok' => 'I checked: the figures are right',
        'gp_current_month' => 'That month is still running: Global Payments sends a month\'s invoice early the month after it ends. Enter it then.',
        'gp_gap' => 'CW\'s card takings of that month are %s; the invoice says %s. Check the month and the account, then tick that the figures are right.',
        'gp_hint_net' => 'What counts in the profit (its VAT, if any, can be claimed back).',
        'gp_save' => 'Save the invoice',
        'gp_one_title' => '%s invoice, %s',
        'gp_back' => 'Card fees',
        'gp_due_note' => 'Being applied to the month\'s card orders: this takes a minute or two.',
        'gp_deleted_note' => 'Deleted (%s): its month is back to estimates.',
        'gp_spread_line' => 'Shared over %s card orders (CW card takings %s): %s on orders, %s on no order.',
        'gp_rate_col' => 'Its rate',
        'gp_change' => 'Change the figures',
        'gp_reason' => 'Why',
        'gp_delete' => 'Delete this invoice',
        'gp_delete_note' => 'Its month goes back to estimates.',
        'gp_sure' => 'Yes, delete it',
        'gp_not_sure' => 'Tick "Yes, delete it" to delete the invoice.',
        'gp_history' => 'History',
        'gp_h_when' => 'When',
        'gp_h_what' => 'What',
        'gp_h_who' => 'Who',
        'gp_h_add' => 'Entered',
        'gp_h_change' => 'Changed',
        'gp_h_delete' => 'Deleted',
        'gp_h_spread' => 'Shared over the month\'s orders',
        'gp_notice_added' => 'Saved. It is shared over the month\'s card orders now.',
        'gp_notice_changed' => 'Changed. The month is shared again.',
        'gp_notice_unchanged' => 'Nothing was different: nothing changed.',
        'gp_notice_deleted' => 'Deleted. Its month is back to estimates.',
        // CW-1177 (0096, docs/decisions.md PPF82): Profit > PayPal to look at
        'pp_to_look' => 'To look at',
        'pp_closed' => 'Closed by a person',
        'pp_none' => 'Nothing to look at',
        'pp_none_text' => 'CW lists a PayPal payment here when it cannot tell what the payment is.',
        'pp_closed_none' => 'No payment has been closed by a person.',
        'pp_older_one' => '1 older payment, from before CW read PayPal fees, is not listed.',
        'pp_older' => '%s older payments, from before CW read PayPal fees, are not listed.',
        'pp_more' => 'Only the first %s are listed: the payments you can close first, then the others, the newest first.',
        'pp_closed_more' => 'Only the newest %s closes are listed. To open an older one again, ask the CW team.',
        'pp_col_when' => 'When',
        'pp_col_type' => 'Type',
        'pp_col_money' => 'Money',
        'pp_col_fee' => 'Fee',
        'pp_col_why' => 'Why it is here',
        'pp_col_id' => 'PayPal transaction ID',
        'pp_col_do' => 'What to do',
        'pp_col_closed_as' => 'Closed as',
        'pp_col_note' => 'Note',
        'pp_col_who' => 'Who',
        'pp_col_closed_at' => 'Closed on',
        'pp_money_out' => 'Money out %s',
        'pp_money_in' => 'Money in %s',
        'pp_no_fee' => 'No fee',
        'pp_type_unknown' => 'A type CW does not know (PayPal code %s)',
        'pp_note' => 'Note (you can leave it empty)',
        'pp_business' => 'Business cost',
        'pp_not_business' => 'Not business',
        'pp_both_mean' => 'Both mean: not a sale. CW does not count it.',
        'pp_team' => 'The CW team looks at this one.',
        'pp_job_can' => 'A person with the Expenses job can close this one.',
        'pp_wait' => 'CW is still working this one out. Look again later.',
        'pp_reopen' => 'Open again',
        'pp_notice_closed_business' => 'Closed as a business cost. Remember to enter it under Expenses.',
        'pp_notice_closed_not_business' => 'Closed as not business. CW does not count it.',
        'pp_notice_reopened' => 'Opened again. It is back in the list to look at.',
        'pp_expenses_link' => 'Go to Expenses',
        'pp_err_busy' => 'CW is reading PayPal right now. Try again in a minute.',
        'pp_err_changed' => 'This payment was changed a moment ago, perhaps by a second press. Check the lists below: if it is under Closed by a person, it is done.',
        'pp_err_changed_reopen' => 'This payment was changed a moment ago, perhaps by a second press. Check the lists below: if it is under To look at, it is done.',
        'pp_err_already_closed' => 'This payment was already closed by someone before. Check it under Closed by a person.',
        'pp_err_not_closable' => 'This payment cannot be closed here. The CW team looks at it.',
        'pp_err_not_closed' => 'This payment is not closed. Nothing was changed.',
        'pp_err_choice' => 'Press Business cost or Not business.',
        'pp_err_note_long' => 'The note can be at most 200 characters.',
        'pp_err_note_text' => 'The note must be text.',
        'pp_err_note_bad' => 'The note has letters that cannot be read. Type it again.',
        'pp_err_due' => 'CW is still working this payment out. Nothing was saved. Try again later.',
        'pp_err_not_found' => 'There is no such PayPal payment.',
        'pp_err_other' => 'CW could not do this just now. Nothing was saved. Tell the CW team.',
        'pp_err_no_shops' => 'PayPal is not set up for a shop yet.',
        'pp_err_no_view' => 'Your jobs do not show the PayPal payments to look at. Nothing was done.',
        // 0080 (docs/decisions.md PPF17): a shop whose PayPal fees are read
        'real_fees_paypal' => '%s\'s payment fees are PayPal\'s, read from PayPal every night, from %s: each sale\'s fee on its order, a refund\'s fee back, a '
            . 'chargeback\'s money and fees, and what is on no order. Card fees (Global Payments) are on their own line.',
        // 0080 (docs/decisions.md PPF16): an order's PayPal money on its page
        'paypal_table' => 'PayPal',
        'paypal_table_note' => 'What PayPal took on this order (a fee, money taken back) or gave back (part of a fee on a refund), as PayPal reports it. '
            . 'A sale\'s fee counts on the order\'s paid day; the others on their own day.',
        'paypal_day' => 'Day',
        'paypal_what' => 'What',
        'paypal_counts_on' => 'Counts on',
        'paypal_cost' => 'Cost',
        'paypal_order_day' => 'the order\'s paid day',
        'paypal_total' => 'PayPal on this order',
        'paypal_kind_sale' => 'Fee on the payment',
        'paypal_kind_refund' => 'Fee given back on a refund',
        'paypal_kind_chargeback' => 'Money taken back (chargeback)',
        'paypal_kind_fee' => 'Chargeback or dispute fee',
        'real_expenses' => '− Expenses (invoices you added)',
        'real_regular' => '− Regular costs without VAT (rent, leases, Netcore, Novos, ...)',
        'real_profit' => '= Real profit',
        'real_title' => 'Real profit',
        'real_note' => 'All amounts without VAT. The line in grey is not built yet. Click a line to see what is in it.',
        'real_incomplete' => 'Some units sold have no buying price yet: the goods cost, and so the real profit, are not complete.',
        'real_incomplete_units' => 'Units without a buying price yet: %s.',
        // Each shop's first day (0079 settings profit.real_from_<shop>; the owner, 24 Nov 2026; docs/decisions.md EX39).
        'real_not_started' => 'not started (from %s)',
        'real_not_set' => 'not started (no first day set)',
        'real_counted_from' => '%s is counted from %s, its first day (Settings, Profit): the days before it are left out of its column.',
        'real_cell_from' => 'from %s',
        'real_cell_incomplete' => 'not complete',
        'real_not_a_shop' => '-',
        'real_line' => 'Line',
        // CW-1153 (docs/decisions.md VB11): a shop's own goods are never in the figures above; their own line is under the table
        'real_hayati' => 'A shop\'s own goods (Vape Big\'s own items, Settings > Own items) are not in these figures: they are on their own line above.',
        'own_goods_line' => '%s\'s own goods (not ours, not in the figures above): sales %s, buying cost %s, profit %s for the shop (%s units).',
        'own_goods_table' => 'The shop\'s own goods',
        'own_goods_note' => 'Vape Big\'s own items (Settings > Own items): sold by the shop from its own stock. Not in the figures above, never added to them.',
        'own_units' => 'Units',
        'own_order_line' => 'and %s\'s own goods: %s, cost %s',
        'own_line' => 'the shop\'s own',
        // CW-1153, the Codex review of bd9104d: one order's page shows ours above and the shop's own goods apart (M7, M8); the shop's own profit
        // is never shown while one of its units has no price (M20)
        'own_order_table' => '%s\'s own goods on this order',
        'own_order_note' => 'Sold from the shop\'s own stock (Settings > Own items): not in our goods, cost or profit above, never added to them.',
        'own_refund_share' => 'Its share of the refund not on a line',
        'own_goods_line_unknown' => '%s\'s own goods (not ours, not in the figures above): sales %s, buying cost %s so far (%s units); its profit is not known yet: %s of its units have no buying price (Profit > No buying price lists them).',
        'own_no_cost_table' => '%s\'s own items with no price',
        'own_no_cost_note' => 'Sold from the shop\'s own stock (Settings > Own items), so never in our figures. Give each a buying price and the shop\'s own profit is known.',
        'real_days' => 'From %s to %s.',
        'real_no_expenses' => 'The expenses, the regular costs and the real profit are shown to those who see the expenses (Finance and the Expenses job).',
        'col_expenses' => 'Expenses',
        'col_regular' => 'Regular costs',
        'col_real' => 'Real profit',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'last_7' => 'Last 7 days',
        'last_30' => 'Last 30 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'period' => 'Period',
        'orders' => 'Orders',
        'resends' => 'Re-sends',
        'units' => 'Units',
        'goods' => 'Goods sold',
        'cost' => 'Buying cost',
        'profit' => 'Profit',
        'margin' => 'Margin',
        'delivery' => 'Delivery charged',
        'no_cost' => 'Units with no buying price',
        'no_cost_short' => 'No price',
        'store' => 'Shop',
        'all_stores' => 'All shops',
        'show' => 'Show',
        'run' => 'Show',
        'days' => 'Days',
        'from' => 'From',
        'to' => 'To',
        'total' => 'Total',
        'options' => 'Choose what to show',
        'by' => 'By',
        'group_day' => 'Day',
        'group_week' => 'Week from',
        'group_month' => 'Month',
        'by_shop' => 'Shop',
        'by_product' => 'Product',
        'by_brand' => 'Brand',
        'by_supplier' => 'Main supplier',
        'sort' => 'Biggest first by',
        'sort_profit' => 'Profit',
        'sort_sale' => 'Goods sold',
        'sort_cost' => 'Buying cost',
        'sort_margin' => 'Margin, highest first',
        'sort_margin_low' => 'Margin, lowest first',
        'sort_units' => 'Units',
        'no_brand' => 'No brand',
        'no_supplier' => 'No main supplier',
        'no_item' => 'No CW item',
        'top_only' => 'Only the first %s are shown.',
        'nothing' => 'Nothing sold in these days.',
        'nothing_text' => 'Choose other days or another shop.',
        'search' => 'Order number',
        'find' => 'Find',
        'lowest_first' => 'Lowest margin first',
        'order' => 'Order',
        'paid' => 'Paid',
        'resend_of' => 'Re-send of %s',
        'resend_not_counted' => 'A re-send (a replacement): the price the shop has on it, goods %s and delivery %s with VAT, is not counted as money in. Its goods cost goes on its first order.',
        'sub_of' => 'Added to order %s',
        // the swap release (docs/decisions.md SW7): a swap on the order pages and lists
        'swaps' => 'Swaps',
        'swap_cost' => 'Cost of the items sent in their place',
        'with_swaps' => 'Profit with its swaps',
        'swap_table' => 'Swaps',
        'swapped_for' => 'Swapped for %s, sent on order',
        'sent_for' => 'Sent in place of %s, of order',
        'swap_line' => 'line %s',
        'swap_reason' => 'Why: %s',
        'swap_not_counted' => 'Not counted yet: %s',
        'swap_only_note' => 'A swap: this sub order only sends items in place of ones not found on the shelf. It is not counted as an order; its cost counts on its own day and on the order it replaces.',
        'swap_row' => 'Swap for order %s',
        'swap_original' => 'Swaps of this order: %s, cost %s',
        'swap_links' => 'Swap links to look at',
        'swap_links_none' => 'No swap link to look at.',
        'swap_links_none_text' => 'Every swap the shops sent is counted.',
        'swap_col_store' => 'Shop',
        'swap_col_sub' => 'Sub order',
        'swap_col_sent' => 'Item sent (line)',
        'swap_col_replaces' => 'In place of (line)',
        'swap_col_why' => 'What is missing',
        'swap_col_when' => 'Last change',
        'swap_more' => 'Only the newest %s are shown.',
        'page' => 'Page %s of %s.',
        'older' => 'Next page',
        'newer' => 'Previous page',
        'no_orders' => 'No order fits.',
        'no_orders_text' => 'Choose other days, another shop, or type the whole order number.',
        'order_title' => 'Order %s',
        'back' => 'Profit by order',
        'status' => 'Status',
        'gateway' => 'Paid by',
        'placed' => 'Placed',
        'lines' => 'Lines',
        'line' => 'Line',
        'item' => 'Product',
        'qty' => 'Qty',
        'price' => 'Price',
        'discount' => 'Discount',
        'refund' => 'Refunded',
        'unit_cost' => 'Cost of one unit',
        'cost_from' => 'Cost from',
        'cancelled' => 'Cancelled',
        'free' => 'Free',
        'restocked' => 'Back in stock',
        'refunded' => 'Refunded',
        'waiting_count' => '+%s waiting for their cost',
        'removed' => 'No longer on the order',
        'delivery_method' => 'Delivery',
        'delivery_refund' => 'Delivery refunded',
        'order_refund' => 'Refunded, not on a line',
        'grand' => 'Shop order total',
        'unpaid_profit' => 'not counted (not paid)',
        'resend_cost' => 'Re-sends\' cost',
        'resends_list' => 'Re-sends of this order',
        'parcels' => 'Parcels',
        'tracking' => 'Tracking number',
        'carrier' => 'Carrier',
        'service' => 'Service',
        'label_at' => 'Label made',
        'no_parcels' => 'No parcel yet.',
        'unpaid' => 'Not paid: this order counts nothing.',
        'with_resends' => 'Profit with its re-sends',
        'no_cost_none' => 'Every product sold in these days has a buying price.',
        'no_cost_none_text' => 'Choose other days or another shop.',
        'no_cost_waiting' => 'Some units sold in these days are still waiting for their buying price (the cost job fixes it within 10 minutes): they are not on this list until then.',
        'item_link' => 'Open the product',
        'variant' => 'Website product %s',
        'sale_of_these' => 'Goods sold (these units)',
        'source_erp_at_sale' => 'At the sale (ERPNext)',
        'source_cw_cost' => 'CW price',
        'source_estimate' => 'Estimate',
        'source_none' => 'None',
        'source_open' => 'Not fixed yet',
        'see_orders' => 'See the orders',
        'see_list' => 'See the list',
        'today_is' => 'UK days; today is %s.',
        // The Codex review of 92efa82 (c2, c6, c7, c8)
        'orders_found' => '%s orders.',
        'first_page' => 'First page',
        'next_page' => 'Next page',
        'incomplete' => 'incomplete',
        'incomplete_note' => 'Incomplete: some units have no buying price yet, so their cost is missing and the profit is too high by it.',
        'pending' => 'Units waiting for their cost',
        'pending_note' => 'Some units were sold in the last minutes: their cost comes with the next run of the cost job, within 10 minutes. Until then they have no cost in these figures.',
        'order_refunds_note' => 'Refunds kept on whole orders, not on a product, are left out of this list: %s. The summary and each order take them off.',
        'no_margin' => 'Orders with no sale have no margin: they are not in this order.',
        'gateway_globalpay' => 'Card (GlobalPay)',
        'gateway_pp' => 'PayPal',
        'gateway_pphf' => 'PayPal card fields',
        'gateway_viva' => 'Viva',
        'gateway_payroc' => 'Payroc',
        'gateway_office' => 'Office order',
        'gateway_none' => 'Not said',
        'store_variant' => '%s: website product %s',
        'lowest_max' => 'The lowest margin first looks at %s days at most: the days shown are the last of them.',
        'unknown' => 'not known',
        // 0077 (docs/decisions.md DL23): delivery on its own line, never in the goods margin
        'delivery_cost' => 'Delivery cost',
        'delivery_other' => 'Charges not on an order',
        'delivery_result' => 'Delivery after its cost',
        'delivery_table' => 'Delivery',
        'delivery_charged_ex' => 'Delivery charged (no VAT, less refunded)',
        'delivery_cost_own' => 'Delivery cost (carrier bills)',
        'delivery_cost_resends' => 'Its re-sends\' delivery cost',
        'delivery_after' => 'Delivery after its cost',
        'delivery_after_resends' => 'Delivery after its cost, with its re-sends',
        'delivery_resend_note' => 'A re-send: its delivery cost is in the profit on its own day, and shown again on its first order with that order\'s re-sends.',
        'not_billed' => 'not billed yet',
        'not_billed_note' => '%s parcels of this order are not on a carrier bill yet: their cost is not in these figures until their bill is uploaded.',
        // CW-1197 (0087, docs/decisions.md DE10, DE12): the delivery not billed yet (estimated)
        'real_delivery_est' => '− Delivery not billed yet (estimated)',
        'est_chip' => 'estimated',
        'est_column' => 'Not billed yet (est.)',
        'not_billed_note_est' => '%s parcels of this order are not on a carrier bill yet: Profit counts each at an estimated cost (the newest bill\'s price for its '
            . 'service) until its bill is uploaded.',
        'est_order' => 'not billed yet: estimated %s',
        'est_order_held' => 'held for a check on the carrier bill: estimated %s',
        'est_order_replaced' => 'its bill was replaced or undone: estimated %s',
        'est_order_covered_p2g' => 'billed by Parcel2Go, not on this order (no estimate)',
        'est_order_covered_dpd' => 'on a DPD line not matched to this order: in "charges not on an order" (no estimate)',
        'est_order_covered_elsewhere' => 'its Royal Mail label is priced on another order or on the shop\'s line (no estimate)',
        'est_order_covered_excess' => 'matched by count to a Royal Mail unit billed with no label (no estimate)',
        'est_order_outside' => 'its label belongs to no shop\'s profit (no estimate)',
        'est_order_no_rate' => 'not billed yet: no price yet for its service (no estimate)',
        'est_order_ended' => 'no bill came: its estimate ended',
        'est_title' => 'Delivery not billed yet',
        'est_intro' => 'Each DPD and Royal Mail parcel with a label and no carrier bill yet is counted at an estimated cost: the newest bill\'s price for the same '
            . 'service. When its bill is uploaded the real cost replaces it at once. Royal Mail labels already priced whose units are still to be charged '
            . 'are counted on their service day. All amounts without VAT.',
        'est_preview' => 'Preview: the estimate is worked out but no other profit page shows it yet.',
        'est_off' => 'The delivery estimate is switched off: every profit page is as before.',
        'est_as_of' => 'Delivery estimate worked out at %s. Bills and settings show within a minute; new orders, parcels and tracking within 5 minutes (15 if late).',
        'est_close_unavailable' => 'The comparison with the nightly notes is not available just now.',
        'est_updating' => 'Delivery estimate updating: refresh the page in a moment. The figures here are without it.',
        'est_ended_pending' => 'The parcels whose estimate ended in the last 60 days come with the next update (within a minute): refresh the page in a moment.',
        'est_total' => 'Total for these days: %s (%s parcels %s, labels priced still to be charged %s).',
        'est_real_line' => 'Real profit\'s line for the same days and shop, from the same moment: %s.',
        'est_days' => 'By day and carrier',
        'est_day' => 'Day',
        'est_carrier' => 'Carrier',
        'est_parcels' => 'Parcels',
        'est_amount' => 'Amount',
        'est_part_b' => 'Royal Mail labels priced, units still to be charged',
        'est_part_b_none' => 'None.',
        'est_labels' => 'Labels priced',
        'est_units' => 'Units charged',
        'est_price' => 'Price',
        'est_shops_share' => 'This page\'s share',
        'est_rates' => 'The prices in use',
        'est_rate_day' => '%s: %s, the price of %s (%s labels)',
        'est_rate_bill' => '%s: %s, the average of bill %s (%s parcels)',
        'est_rate_manifests' => '%s: %s, the average label of %s fully charged manifests (%s labels)',
        'est_accounts' => 'The bills loaded',
        'est_through' => '%s: bills loaded to %s.',
        'est_through_none' => '%s: no bill loaded.',
        'est_missing' => '%s: no bill between %s and %s (a week\'s bill is missing): the estimates of those days stay until it is loaded.',
        'est_unread' => '%s Royal Mail: no bills loaded, all estimated at the prices of %s from %s.',
        'est_buckets' => 'Parcels with no estimate, and why',
        'est_bucket_estimated' => 'Estimated',
        'est_bucket_estimated_held' => 'Estimated: held for a check on the carrier bill',
        'est_bucket_estimated_replaced' => 'Estimated: their bill was replaced or undone',
        'est_bucket_waiting_report' => 'of the estimated: bill in, waiting for the Click & Drop report',
        'est_bucket_covered_p2g' => 'Billed by Parcel2Go, not on their order',
        'est_bucket_covered_dpd' => 'On a DPD line not matched to their order',
        'est_bucket_covered_elsewhere' => 'Royal Mail label priced on another order or on the shop\'s line',
        'est_bucket_covered_excess' => 'Matched by count to Royal Mail units billed with no label',
        'est_bucket_outside' => 'Their label belongs to no shop\'s profit',
        'est_bucket_no_rate' => 'No price yet for their service',
        'est_bucket_ended_bills_past' => 'Ended: no bill line, the bills are past them',
        'est_bucket_ended_never_charged' => 'Ended: the label was never charged',
        'est_bucket_ended_no_label' => 'Ended: no label in the report and no unit billed for them',
        'est_bucket_ended_age_cap' => 'Ended: older than the most days an estimate lasts',
        'est_bucket_manual' => 'Made by hand with a Royal Mail number: not estimated',
        'est_bucket_unread_over_90' => 'Of an account with no bills: older than 90 days',
        'est_listed' => 'Parcels with no estimate or an estimate of their own (at most %s shown)',
        'est_order_col' => 'Order',
        'est_why' => 'Why',
        'est_label_day' => 'Label day',
        'est_close' => 'How close it was (from CW\'s nightly note)',
        'est_close_none' => 'No week to show yet: CW notes each night what it estimated, and shows a week here once its bills are in.',
        'est_close_row' => '%s, %s, week of %s: the night of %s expected %s in total (bills and estimate); the bills now say %s.',
        'est_moves' => 'The estimate moves every day as bills arrive and prices follow the newest bill; the real figures never move because of it.',
        'bill' => 'Carrier bill',
        'bill_line' => '%s (bill %s)',
        'collections' => 'Collections DPD made for this order (returns)',
        'collection_date' => 'Date',
        'collection_bill' => 'Bill',
        'collection_cost' => 'Cost',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // CW-1150 (0079; docs/decisions.md EX1-EX16): Profit > Expenses, Profit > Regular costs, Settings > Expense types (the approved drawings
    // Main, AddExpense and MonthlyCosts of 24 Nov 2026: their words where they have them).

    public const EXPENSES = [
        'month' => 'Month',
        'all_months' => 'Every month',
        'shop' => 'Shop',
        'all_shops' => 'All shops',
        'search_label' => 'Search',
        'search' => 'Supplier or invoice number',
        'show_deleted' => 'Show deleted ones too',
        'show' => 'Show',
        'suppliers' => 'Suppliers',
        'regular_link' => 'Regular costs',
        'types_link' => 'Expense types',
        'tiles' => 'Each shop\'s expenses this month',
        'tile' => '%s - %s',
        'tile_one' => '1 invoice, %s with VAT',
        'tile_many' => '%s invoices, %s with VAT',
        // Credit notes counted apart (the Fable review of 70ab3d2, L4).
        'tile_inv_one' => '1 invoice',
        'tile_inv_many' => '%s invoices',
        'tile_cn_one' => '1 credit note',
        'tile_cn_many' => '%s credit notes',
        'tile_parts' => '%s and %s, %s with VAT',
        'tile_alone' => '%s, %s with VAT',
        'tile_note' => 'Without VAT, as in the profit. Regular costs are on their own line.',
        'list_limit' => 'Only the first %s are shown: choose a shop or search.',
        'none' => 'No expenses here yet.',
        'none_text' => 'Add each invoice with its PDF: choose the shop it is for.',
        'col_date' => 'Date',
        'col_supplier' => 'Supplier',
        'col_type' => 'Type',
        'col_invoice_no' => 'Invoice no.',
        'col_shop' => 'Shop',
        'col_net' => 'Net',
        'col_total' => 'Total',
        'col_pdf' => 'PDF',
        'deleted_chip' => 'Deleted',
        'pdf' => 'PDF',
        'regular_row' => 'Regular costs (rent, leases, Netcore, ...)',
        'regular_type' => 'Regular cost',
        'regular_by' => 'added by CW',
        'list_note' => 'Each expense belongs to ONE shop, the one you pick. Click a row to open it, see its PDF, change or delete it.',
        // Add an expense (the drawing AddExpense)
        'new_title' => 'Add an expense',
        'back' => 'Expenses',
        'open_other' => 'Open the one in already',
        'which_shop' => 'Which shop is this expense for?',
        'same_ok' => 'It is another invoice: save it all the same',
        // Every record a "same one" question met, each linked (the fix round 2 of 8dbee81, Codex C1; the Fable re-check F-B; EX58).
        'same_list' => 'In already (open each to check it before you tick the box):',
        'same_row_number' => '%s, dated %s, %s: the same supplier, invoice number and shop',
        'same_row_day' => '%s, dated %s, %s: the same supplier, shop, date and total',
        'same_no_number' => 'No invoice number',
        'save' => 'Save expense',
        'save_another' => 'Save and add another',
        'file_title' => 'Invoice PDF',
        'file_label' => 'The PDF or a photo',
        'file_hint' => 'A PDF, JPEG or PNG, at most %s MB.',
        'file_kept' => 'Kept with the expense; open it any time from the list.',
        'file_drop' => 'Drop the PDF or photo here', // over the file box (the drawing AddExpense; docs/decisions.md EX64)
        'supplier' => 'Supplier',
        'supplier_hint' => 'Type to find one. Not on the list? Tick "Add it as a new supplier".',
        'new_supplier' => 'Add it as a new supplier',
        'type' => 'Type',
        'type_hint' => 'You can change this list in Settings.',
        'choose_type' => 'Choose the type',
        'invoice_date' => 'Invoice date',
        'invoice_no' => 'Invoice number',
        'invoice_no_hint' => 'As printed. Empty only when the bill has none.',
        'net' => 'Amount without VAT (£)',
        'vat' => 'VAT (£)',
        'vat_hint' => 'As printed on the invoice (0 if none).',
        // The total with VAT and the VAT choice (the owner, 25 Nov 2026; docs/decisions.md EX65): the page fills without VAT and VAT from the total.
        'total_with_vat' => 'Total with VAT (£)',
        'total_hint' => 'As printed on the invoice. The amount without VAT and the VAT fill in from it: check them against the invoice.',
        'vat_way' => 'VAT on the invoice',
        'vat_way_hint' => 'How the two boxes fill in from the total. A VAT or an amount you type yourself is kept.',
        'way_inc' => 'Includes %s VAT',
        'way_none' => 'No VAT',
        'way_other' => 'Different VAT (type it)',
        'adds_up' => 'The two boxes add up to %s, not the total with VAT (%s): check them against the invoice.',
        'total_not_amount' => 'The total with VAT is not an amount: type it as printed, for example 8.47.',
        'total' => 'Total',
        'dollar_hint' => 'Bill in dollars (Anthropic, OpenAI)? Type the £ amount your card was charged.',
        // A credit note (the owner, 24 Nov 2026: EX37)
        'credit' => 'This is a credit note',
        'credit_hint' => 'Money a supplier gives back. Type its amounts as printed, without a minus: CW keeps them as minus and takes them off this shop\'s '
            . 'expenses on its date.',
        'credit_chip' => 'Credit note',
        'credit_banner' => 'This is a credit note: its amounts come off %s\'s expenses on its date.',
        'note' => 'Note (optional)',
        'note_placeholder' => 'e.g. labels and tape',
        // One expense
        'one_title' => '%s - %s',
        'deleted_banner' => 'This expense was deleted: it is in no list and not in the profit.',
        'deleted_by' => 'Deleted by %s on %s: %s',
        'file' => 'Invoice file',
        'open_file' => 'Open the file',
        // CW-1198 (OV7): a scanned file this job does not open (papers.view: Finance and the Expenses job; or a supplier's invoice copy)
        'file_closed' => 'A file is kept with this expense. Ask Finance to see it.',
        'file_closed_short' => 'Kept',
        'no_file' => 'No file yet: add one with Change.',
        'added_by' => 'Added by',
        'change_title' => 'Change this expense',
        'change_file' => 'A new PDF or photo (only to replace the file)',
        'change_save' => 'Save the changes',
        'delete_title' => 'Delete',
        'delete_text' => 'It comes out of every list and of the profit. It is kept, with who deleted it, when and why.',
        'delete_reason' => 'Why (kept with it)',
        'delete_tick' => 'Yes, delete this expense',
        'delete_button' => 'Delete',
        'history' => 'History',
        'h_when' => 'When',
        'h_who' => 'Who',
        'h_what' => 'What was done',
        'h_add' => 'Added',
        'h_change' => 'Changed',
        'h_delete' => 'Deleted',
        'h_end' => 'Ended (a new amount follows)',
        'h_switch_off' => 'Switched off',
        'h_switch_on' => 'Switched on',
        'f_shop' => 'Shop',
        'f_supplier' => 'Supplier',
        'f_type' => 'Type',
        'f_invoice_date' => 'Invoice date',
        'f_invoice_no' => 'Invoice number',
        'f_net_pence' => 'Without VAT',
        'f_vat_pence' => 'VAT',
        'f_total_pence' => 'Total',
        'f_note' => 'Note',
        'f_file_id' => 'File',
        'f_name' => 'Name',
        'f_every' => 'How often',
        'f_amount_pence' => 'Amount',
        'f_vat_included' => 'VAT',
        'f_vat_rate_bp' => 'VAT rate',
        'f_from_day' => 'From',
        'f_until_day' => 'Until',
        'f_is_active' => 'In use',
        'new_file' => 'a new file',
        'a_file' => 'a file',
        'empty' => 'none',
        'no_end' => 'no end',
        'in_use' => 'In use',
        'off_chip' => 'Switched off',
        'every_week' => 'Every week',
        'every_month' => 'Every month',
        'every_year' => 'Every year',
        'every_week_total' => 'Every week in all',
        'range_note' => 'The expenses from %s to %s (the days of the profit line you opened).',
        'range_cut' => 'At most %s days at once: shown from %s.',
        'by_month' => 'Show by month',
        'file_again' => 'The file you chose was not kept, because the form was refused: choose it again.',
        'no_file_ok' => 'Save without a file',
        // The suppliers
        'suppliers_title' => 'Expense suppliers',
        'supplier_add' => 'Add a supplier',
        'supplier_name' => 'Name',
        'no_suppliers' => 'No supplier yet.',
        'no_suppliers_text' => 'A supplier is added here, or with its first expense.',
        'used' => 'Expenses',
        'status' => 'Status',
        'change' => 'Change',
        'rename' => 'Rename',
        'switch_off' => 'Switch off',
        'switch_on' => 'Switch on',
        'notice_added' => 'The expense is saved.',
        'notice_changed' => 'The changes are saved.',
        'notice_unchanged' => 'Nothing was different, so nothing changed.',
        'notice_deleted' => 'The expense is deleted.',
        'notice_supplier_added' => 'The supplier is added.',
        'notice_supplier_changed' => 'The supplier is changed.',
    ];

    /** The refusals of the expenses, regular costs and expense types, in words, by their code (Ui\Controller\ExpensesController::plain). */
    public const EXPENSES_ERROR = [
        'choose_shop' => 'Choose the shop it is for.',
        'bad_supplier' => 'Type the supplier\'s name (2 to 100 characters).',
        'unknown_supplier' => 'That supplier is not on the list. Tick "Add it as a new supplier", or choose one from the list.',
        'supplier_off' => 'That supplier is switched off. Switch it on under Suppliers, or choose another.',
        'supplier_exists' => 'That supplier is on the list already.',
        'choose_type' => 'Choose the type.',
        'type_off' => 'That type is switched off. Choose another.',
        'bad_date' => 'The invoice date is not a day.',
        'bad_invoice_no' => 'The invoice number is at most 64 characters.',
        'bad_net' => 'Type the amount without VAT in pounds and pence, above 0 (for example 64.20).',
        'bad_vat' => 'Type the VAT in pounds and pence as printed, or 0 when the invoice has none.',
        'bad_total' => 'Type the total with VAT in pounds and pence as printed (for example 8.47), or leave it empty.',
        'total_mismatch' => 'The amount without VAT and the VAT add up to %s, not the total with VAT you typed (%s). Nothing was saved: check them against the invoice.',
        'bad_note' => 'The note is at most 500 characters.',
        'same_invoice_lead' => 'This invoice is in already',
        'same_invoice' => 'This invoice is in already: the same supplier, invoice number and shop (dated %s). If it really is another invoice, tick the box below and save again.',
        'same_credit' => 'This credit note is in already: the same supplier, number and shop (dated %s). If it really is another credit note, tick the box below and '
            . 'save again.',
        'file_type' => 'The file is not a PDF, a JPEG or a PNG. Nothing was saved.',
        'file_too_large' => 'The file is larger than %s MB. Nothing was saved.',
        'empty_file' => 'The file is empty. Nothing was saved.',
        'no_file' => 'The file did not arrive. Choose it again.',
        'upload_failed' => 'The file did not arrive whole. Choose it again.',
        'file_store_unconfigured' => 'The place for the files is not set up on this server. Nothing was saved: tell ' . self::ASK . '.',
        'file_store_failed' => 'The file could not be kept. Nothing was saved: try again, then tell ' . self::ASK . '.',
        'bad_reason' => 'Say in 3 to 500 characters why.',
        'not_sure' => 'Tick the box to say you are sure.',
        'deleted' => 'This was deleted: it is not changed any more.',
        'changed_meanwhile' => '%s changed this since the page was shown. Nothing was saved: the page now shows what is saved; make your change again.',
        'bad_name' => 'Type a name of 2 to 100 characters.',
        'bad_every' => 'Choose how often: every week, every month or every year.',
        'bad_amount' => 'Type the amount in pounds and pence, above 0 (for example 207.69).',
        'bad_vat_choice' => 'Choose whether the amount includes VAT.',
        'bad_from' => 'The new amount starts on a day after the first day of this line. To change it from its first day, delete the line and add it again.',
        'bad_until' => 'The last day is a day on or after the first day.',
        'ended' => 'This line ended before that day: add a new line instead.',
        'overlaps' => 'A new amount follows this line: its last day must be before the new amount starts.',
        'same_cost_lead' => 'A regular cost of this name is in already',
        'same_cost' => 'A regular cost of this name is in already for this shop on some of these days (from %s). If it really is another cost, tick the box below and save again.',
        // A bill of no number met (the same supplier, shop, date and total), in its own words (the Fable re-check of 8dbee81, F-B; EX58).
        'same_invoice_bill' => 'This bill looks like one in already: the same supplier, shop, date and total (dated %s). If it really is another invoice, tick the box below and save again.',
        'same_credit_bill' => 'This credit note looks like one in already: the same supplier, shop, date and total (dated %s). If it really is another credit note, tick the box below '
            . 'and save again.',
        'file_again' => 'The file you chose before was not kept when the form was refused: choose it again, or tick "Save without a file".',
        'type_exists' => 'That name is on the list already.',
        'bad_kind' => 'Choose whether it is for expenses or for regular costs.',
        'no_such_file' => 'This expense has no file.',
        'no_such_expense' => 'There is no such expense.',
        'no_such_regular' => 'There is no such regular cost.',
    ];

    /** Profit > Regular costs (the drawing MonthlyCosts). */
    public const REGULAR = [
        'new_title' => 'Add a regular cost',
        'back' => 'Regular costs',
        'none' => 'No regular cost yet.',
        'none_text' => 'Add each cost with no invoice once, with its amount and how often.',
        'name' => 'Name',
        'shop' => 'Shop',
        'every' => 'How often',
        'amount' => 'Amount (with VAT)',
        'vat' => 'VAT',
        'cost' => 'Cost without VAT',
        'from' => 'From',
        'until' => 'Until',
        'group' => 'Group',
        // Its VAT (the owner, 24 Nov 2026: EX38)
        'vat_choice' => 'VAT',
        'vat_inc' => 'Includes %s VAT',
        'vat_none' => 'No VAT',
        'vat_hint' => 'Most costs include VAT. Only the cost without VAT comes off the profit.',
        // The change form (the Fable review of 70ab3d2, L1).
        'vat_included' => 'Includes VAT',
        'vat_change_hint' => 'Changing it changes every day of this line. If the VAT changed from a date, end this line and add a new one from that date.',
        'vat_amount' => '%s (%s)',
        'choose_group' => 'Choose the group',
        'which_shop' => 'Which shop is this cost for?',
        'amount_label' => 'Amount (£)',
        'amount_hint' => 'A week\'s, a month\'s or a year\'s amount as you pay it, with its VAT when it has VAT.',
        'until_hint' => 'Its last day. Empty: no end.',
        'save' => 'Save regular cost',
        'ended_chip' => 'Ended',
        'also_in_force' => 'Also in force today: every month %s (%s without VAT), every year %s (%s without VAT).',
        'how_counts' => 'How it is shared out: only the cost without VAT comes off the profit (a line that includes %1$s VAT holds amount x %1$s / (100%% + %1$s) of VAT). '
            . 'A weekly cost is shared over its 7 days, a monthly cost over the days of its month, a yearly cost over the days of its year (365, or 366). '
            . 'Example: Unit 1 £207.69 a week includes %2$s VAT, so its cost is %3$s a week = about %4$s a day, and November (30 days) shows %5$s.',
        'invoice_note' => 'A cost with an invoice (Starlink, the Global Payments invoice) goes in Expenses with its PDF. When an amount changes, open its '
            . 'line and use "The amount changes": past days keep the old amount.',
        'deleted_banner' => 'This regular cost was deleted: it is in the profit on no day.',
        // A line continuing another, deleted (the Fable review of 70ab3d2, M1).
        'delete_continues' => 'This line follows the line before, which ends on %s. Deleting this line does not make the line before go on: if it should, open it and change its last day.',
        'deleted_continues' => 'The line before still ends on %s: if it should go on, open it and change its last day.',
        'open_before' => 'Open the line before',
        'a_day' => 'A day',
        'about_a_day' => 'about %s',
        'this_month' => 'In %s',
        'continues' => 'Before this amount',
        'old_line' => 'The line with the old amount',
        'continued_by' => 'New amount',
        'new_line' => '%s from %s',
        'new_amount_title' => 'The amount changes',
        'new_amount_text' => 'This line ends on the day before, and a new line starts with the new amount. The days before keep the old amount.',
        'new_amount' => 'New amount (£)',
        'new_from' => 'From',
        'new_amount_button' => 'Save the new amount',
        'details_title' => 'Change its name, group, VAT, end or note',
        'delete_title' => 'Delete (put in by mistake)',
        'delete_text' => 'Only for a line put in by mistake: it comes out of the profit on every day. To stop a cost, give it a last day instead.',
        'delete_tick' => 'Yes, delete this regular cost',
        'notice_added' => 'The regular cost is saved.',
        'notice_changed' => 'The changes are saved.',
        'notice_unchanged' => 'Nothing was different, so nothing changed.',
        'notice_amount' => 'The new amount is saved: this is its line. The old line ends on the day before.',
        'period_total' => 'Regular costs of %s from %s to %s: %s without VAT (each line\'s share of those days).',
        'open_other' => 'Open the one in already',
        'same_ok' => 'It is another cost: save it all the same',
        'same_list' => 'In already for some of these days (open each to check it before you tick the box):',
        'same_row' => '%s, from %s',
        'same_row_until' => '%s, from %s until %s',
        'all_lines' => 'Show every line',
        'share' => 'Share of those days (without VAT)',
        'notice_deleted' => 'The regular cost is deleted.',
    ];

    /** Settings > Expense types. */
    public const EXPENSE_TYPES = [
        'help' => 'An expense is put under one type; a regular cost under one group. A type is renamed or switched off, never deleted: what names it '
            . 'keeps it. Every change is kept with who, when and why.',
        'look_only' => 'an admin or a reviewer',
        'add_title' => 'New expense type',
        'kind' => 'For',
        'kind_expense' => 'Expenses (an invoice\'s type)',
        'kind_regular' => 'Regular costs (a group)',
        'name' => 'Name',
        'add_button' => 'Add the type',
        'title_expense' => 'Expense types',
        'title_regular' => 'Regular cost groups',
        'used' => 'Used by',
        'status' => 'Status',
        'change' => 'Change',
        'why' => 'Why (kept)',
        'notice_added' => 'The type is added.',
        'notice_changed' => 'The type is changed.',
        'notice_unchanged' => 'Nothing was different, so nothing changed.',
    ];

    /** Profit > Delivery bills (0077, docs/decisions.md DL23). */
    /** "Claude reads the upload" (CW-1182; docs/decisions.md AI1-AI17): the waiting page, why a reading failed, the filled form's notes. */
    public const AIREAD = [
        'wait_title' => 'Claude is reading the document',
        'wait_text' => 'Claude is reading %s. A one-page invoice takes about half a minute; a bill of several pages 1 to 3 minutes. This page looks again by '
            . 'itself every few seconds; you may leave it and come back to it within an hour.',
        'wait_queue' => 'It waits for its turn: CW reads one document at a time.',
        'wait_since' => 'Sent %s seconds ago.',
        'wait_again' => 'Look again now',
        'wait_back' => 'Back without waiting',
        'what_royal_mail_bill' => 'the Royal Mail bill',
        'what_expense_invoice' => 'the invoice',
        'failed' => 'CW could not read this document: %s',
        'why_refusal' => 'Claude declined to read it.',
        'why_not_readable' => 'Claude could not read it whole.',
        'why_not_readable_not_a_royal_mail_bill' => 'it is not the page of a Royal Mail bill.',
        'why_not_readable_pages_missing' => 'a page of the bill is missing.',
        'why_not_readable_unreadable' => 'Claude could not read every line with certainty.',
        'why_not_readable_not_an_invoice' => 'it is not an invoice, a credit note or a receipt.',
        'why_bad_answer' => 'Claude\'s reading is not in the form CW needs (%s).',
        'why_count' => 'Claude\'s reading lost or doubled lines on the way.',
        'why_not_gbp' => 'the bill is not in pounds.',
        'why_max_tokens' => 'the document is too long to read in one go.',
        'why_auth' => 'the API key is wrong: a person who manages settings changes it in Settings > Rules and numbers (Claude reads uploads).',
        'why_forbidden' => 'the API key may not use this model: Settings > Rules and numbers (Claude reads uploads).',
        'why_billing' => 'the Anthropic account has no credit left: the owner tops it up in the Anthropic console.',
        'why_spend_limit' => 'the Anthropic account reached its spending limit: the owner raises it in the Anthropic console.',
        'why_busy' => 'Claude is busy or could not be reached: try again in a minute.',
        // H2 (Codex final of 86aebbd): the API answered with a redirect; CW never sends a document anywhere but Anthropic's API
        'why_redirect' => 'the Anthropic API sent CW elsewhere, so the document was not sent there: tell the CW team.',
        // AI20: the API's count of the document's size comes first; without it nothing is sent (and nothing is spent)
        'why_count_failed' => 'Anthropic could not say how large the document is, so it was not sent (nothing was spent): try again in a minute.',
        'why_refused_request' => 'Anthropic refused the request: send the document to the CW team.',
        'why_error' => 'something went wrong in CW while it was being read: try again, or send the document to the CW team.',
        'why_off' => 'reading was switched off meanwhile.',
        'why_limit' => 'this month\'s limit was reached meanwhile.',
        'why_not_allowed' => 'your jobs no longer allow it.',
        'why_late' => 'it was not finished in time: upload it again.',
        'next_royal_mail_bill' => 'Upload the bill\'s saved page or paste its text, or send the PDF to the CW team.',
        'next_expense_invoice' => 'Type the expense from the invoice as before.',
        'rm_not_tie' => 'CW\'s reading of the PDF does not add up to the bill\'s total: try the bill page\'s own text or send it to the CW team.',
        'taken' => 'This reading was shown already. If its check was not stored, upload the document again.',
        'try_again' => 'Claude\'s reading is kept: open the same page again in a minute (it is not read a second time).',
        'check_by_claude' => 'CW read this bill from the PDF or photo with Claude, then checked it as it checks a pasted bill: its lines add up to its totals to '
            . 'the penny. Compare a few lines with the PDF before you press Store.',
        'off_switch' => 'Claude reads a PDF or a photo only when "Claude reads uploads" is switched on (Settings > Rules and numbers).',
        'off_key' => '"Claude reads uploads" is switched on, but the Anthropic API key is not set (Settings > Rules and numbers).',
        'off_price' => '"Claude reads uploads" is switched on, but a model price is not set above 0 (Settings > Rules and numbers): CW counts each '
            . 'reading against the month\'s limit at those prices.',
        'limit' => 'Claude\'s reading has reached this month\'s limit (%s of %s): upload as before, or a person who manages settings raises the limit.',
        'heic' => 'This photo is in HEIC, an iPhone\'s own format, which Claude cannot read: send it as JPEG (on the iPhone: Settings > Camera > Formats > Most Compatible).',
        'type' => 'Claude reads a PDF or a photo (JPEG, PNG, WebP or GIF) only.',
        // AI15: the file Claude reads for an expense becomes the expense's own file, so it is one an expense keeps
        'type_expense' => 'An expense keeps a PDF, a JPEG or a PNG: save the photo as one of those (or as a PDF) and send it again.',
        'spool' => 'CW cannot keep the document to read it on this server: tell the CW team.',
        'too_large' => 'The file is larger than %s MB.',
        'rm_needs_page' => 'Upload the bill\'s saved page or paste its text.',
        'dpd_pdf' => 'DPD: upload the CSV file DPD sends with each bill. CW does not read DPD\'s PDF: it is pages of parcels with delivery addresses, and the CSV is the exact list.',
        'hint_bill' => 'Or a PDF of the bill\'s page (printed from the browser) or a photo of it: Claude reads it, then CW checks it as it checks a pasted bill.',
        'read_button' => 'Fill from the file with Claude',
        // H5 (Codex final of 86aebbd): the button sits after Save, so Enter always presses Save
        'read_hint' => 'Claude can fill the boxes from the invoice: choose its PDF or photo here, then press "Fill from the file with Claude" (after Save); '
            . 'you check the boxes and press Save.',
        'read_no_file' => 'Choose the invoice\'s PDF or photo first, then press "Fill from the file with Claude".',
        'filled' => 'Claude filled: %s. Check each one against the invoice, then press Save.',
        'filled_none' => 'Claude read the invoice but filled nothing: type the expense from it.',
        'field_supplier' => 'the supplier',
        'field_invoice_no' => 'the invoice number',
        'field_invoice_date' => 'the invoice date',
        'field_shop' => 'the shop',
        'field_credit' => 'credit note',
        'field_total' => 'the total with VAT',
        'field_net' => 'the amount without VAT',
        'field_vat' => 'the VAT',
        'fill_supplier_choose' => 'Claude read the supplier as "%s", which is not one of CW\'s: choose it from the list, or tick "Add it as a new supplier".',
        'fill_not_gbp' => 'The invoice is in %s: type the amounts in pounds yourself.',
        // H3 (Codex final of 86aebbd): the amounts are filled only when they are certainly the expense's
        'fill_currency_unknown' => 'Claude could not read the invoice\'s currency: type the amounts yourself (in pounds).',
        'fill_negative' => 'The invoice prints an amount below 0: type the amounts yourself (a credit note: its amounts without a minus, and tick Credit note).',
        'fill_credit_note' => 'This is a credit note: type its amounts yourself, without a minus (Credit note is ticked).',
        'fill_amounts_missing' => 'Claude could not read all of the amount without VAT, the VAT and the total: type them from the invoice.',
        'fill_amounts_disagree' => 'The invoice\'s amount without VAT and VAT add up to %s, not to its total %s: type the amounts from the invoice.',
        // AI15: the invoice Claude read is kept for this form's Save (an hour), attached as if it had been chosen
        'file_kept' => 'The invoice Claude read is kept for this expense: Save attaches it, as if you had chosen it (within an hour). To keep another file '
            . 'instead, choose it here.',
        'file_gone' => 'The invoice Claude read is no longer kept for this form (it is kept for an hour, for the person who sent it, and attached once): '
            . 'choose the file again, or tick "Save without a file". Nothing was saved.',
        'month' => 'This month: %s documents read, £%s of the £%s limit.',
    ];

    public const DELIVERY = [
        'bill_title' => '%s bill %s',
        'headline' => '%s bill %s (%s): %s - on orders %s (%s lines), not on an order %s (%s lines)',
        'headline_before' => '; before CW start %s (%s lines, not in the profit)',
        'carrier' => 'Carrier',
        'carrier_dpd' => 'DPD',
        'bill' => 'Bill',
        'account' => 'Account',
        'shop' => 'Shop',
        'days' => 'Days',
        'net' => 'Net (no VAT)',
        'vat' => 'VAT',
        'gross' => 'Total with VAT',
        'lines' => 'Lines',
        'on_orders' => 'On orders',
        'not_on_order' => 'Not on an order',
        'before_start' => 'Before CW start',
        'uploaded_by' => 'Uploaded by',
        'uploaded' => 'Uploaded',
        'status' => 'Status',
        'status_live' => 'In the profit',
        'status_superseded' => 'Replaced',
        'status_undone' => 'Undone',
        'upload_title' => 'Upload a bill',
        'file' => 'The bill\'s CSV file',
        'file_hint' => 'DPD\'s weekly invoice CSV, as DPD sends it, at most %s MB. CW reads it and keeps only what it needs: never an address, never the file.',
        'shop_choice' => 'Shop this account bills',
        'shop_hint' => 'Only for an account CW does not know yet and none of whose parcels are in CW.',
        'shop_auto' => 'Found from the file',
        'upload' => 'Upload the bill',
        'none' => 'No bill uploaded yet.',
        'none_text' => 'Upload DPD\'s weekly invoice CSV.',
        'list_limit' => 'The newest %s bills are shown.',
        'facts' => 'The bill',
        'tie_title' => 'Where its money went',
        'state_matched' => 'On a parcel of an order',
        'state_collection' => 'A collection on an order (a return)',
        'state_before_start' => 'Before CW start (not in the profit)',
        'state_not_matched' => 'Not matched (in the profit, not on an order)',
        'state_ambiguous' => 'To check: two or more parcels fit (in the profit, not on an order)',
        'tie_total' => 'The bill\'s net',
        'adds_up' => 'Adds up to the bill.',
        'not_adding_up' => 'Does NOT add up to the bill: tell the CW team.',
        'unpaid_note' => 'Of the lines on orders, %s (%s lines) are on orders not paid yet: they come into the profit when their order is paid.',
        'filter_other' => 'Not on an order',
        'filter_not_matched' => 'Not matched',
        'filter_ambiguous' => 'To check',
        'filter_matched' => 'On parcels',
        'filter_collection' => 'Collections',
        'filter_before_start' => 'Before CW start',
        'filter_all' => 'All lines',
        'line' => 'Line',
        'date' => 'Date',
        'consignment' => 'Consignment',
        'service' => 'Service',
        'weight' => 'Weight (kg)',
        'cost' => 'Cost (no VAT)',
        'state' => 'Where it went',
        'order' => 'Order',
        'fits' => 'Orders that fit: %s',
        'marks' => 'DPD mark %s',
        'no_lines' => 'No line of this kind.',
        'page' => 'Page %s of %s.',
        'next' => 'Next page',
        'prev' => 'Previous page',
        'replace_title' => 'Replace with a corrected file',
        'replace_hint' => 'Only DPD\'s corrected file of this same bill. This bill is then kept, marked replaced, and taken out of the profit.',
        'replace' => 'Replace with this file',
        'undo_title' => 'Undo this upload',
        'undo_hint' => 'The bill comes out of the profit. It is kept here, marked undone.',
        'undo_sure' => 'Yes, take this bill out of the profit',
        'undo' => 'Undo this upload',
        'undo_tick' => 'Tick the box to say you are sure. Nothing was changed.',
        'replaced' => 'This file replaced bill %s (uploaded %s).',
        'replaced_by' => 'Replaced by a corrected file: bill %s.',
        'ended' => '%s by %s, %s.',
        'notice_stored' => 'Bill stored: its lines are on their orders. See where its money went below.',
        'notice_same' => 'This very file is loaded already: nothing changed.',
        'notice_replaced' => 'The corrected file replaced the bill. The old one is kept, marked replaced.',
        'notice_stored_later' => 'Bill stored. The other bills\' lines not on an order could not be tried again just now: the nightly run does it.',
        'notice_replaced_later' => 'The corrected file replaced the bill. The other bills\' lines not on an order could not be tried again just now: the nightly run does it.',
        'notice_undone' => 'Upload undone: this bill is no longer in the profit.',
        'fingerprint' => 'File fingerprint',
        'back' => 'Delivery bills',
        // Royal Mail (0078; docs/decisions.md DL69)
        'carrier_royal_mail' => 'Royal Mail',
        'status_loading' => 'Being stored',
        'status_not_stored' => 'Not stored (the save did not finish)',
        'outside' => 'In no shop\'s profit',
        'rm_account' => 'Royal Mail account',
        'rm_account_hint' => 'Only for a Royal Mail bill: the account the bill is of (its number is printed at the top of the bill).',
        'rm_no_account' => 'Choose the Royal Mail account the bill is of. Nothing was saved.',
        'rm_file_hint' => 'DPD: its weekly invoice CSV. Royal Mail: the bill\'s page saved from the browser (Ctrl+S, "Webpage, complete"), or paste its text in the box below. At most %s MB. CW keeps only what it needs: never an address, never the file.',
        'rm_text' => 'Or paste the Royal Mail bill\'s text',
        'rm_text_hint' => 'On the bill\'s page: Ctrl+A, Ctrl+C, then paste here.',
        'rm_text_too_long' => 'The pasted text is too long for a bill. Nothing was saved.',
        'rm_headline' => 'Royal Mail bill %s (%s): %s - on orders %s, not on an order %s, in no shop\'s profit %s (Hayati Vapes, held), before CW start %s',
        'rm_where_title' => 'Where its money went',
        'rm_group_order' => 'On orders: %s',
        'rm_group_shop' => 'Not on an order: %s',
        'rm_group_day_line' => 'Labels not charged, or billed with no label: %s (the day\'s line)',
        'rm_group_party' => '%s (its own line, in no shop\'s profit)',
        'rm_group_before_start' => 'Before CW start: %s (not in the profit)',
        'rm_group_held' => 'Held: %s (in no shop\'s profit until settled)',
        'rm_allocations' => 'Parts',
        'rm_held_two_parcels' => 'its tracking number is on two CW parcels',
        'rm_held_ref_unusable' => 'its reference is not an order number CW can read: never matched by its tracking number alone',
        'rm_held_other_shop' => 'its CW parcel is of a shop this account does not serve',
        'rm_held_carrier' => 'its CW parcel is not a Royal Mail one',
        'rm_held_ref_differs' => 'its reference is not its CW parcel\'s order number',
        'rm_held_shop_differs' => 'its channel names another shop than its CW parcel\'s',
        'rm_held_shop_unknown' => 'shop not known',
        'rm_held_not_served' => 'its shop is not served by this account on that day',
        // the only waits (DL86 1): planned again when a report import covers the day or the account is switched on
        'rm_held_not_covered' => 'waiting: no Click & Drop "Manifested Orders" report covers this day yet. Upload the report run for it (From and To)',
        'rm_held_account_off' => 'waiting: this Royal Mail account is switched off',
        'rm_waiting_title' => 'Days whose money waits',
        'rm_waiting_hint' => 'This money is in no shop\'s profit yet. It moves by itself once the reason is settled (a report uploaded, or a later bill).',
        'rm_reason' => 'Why',
        'rm_days_title' => 'Labels and billed, day by day',
        'rm_day' => 'Day',
        'rm_product' => 'Product',
        'rm_labels' => 'Labels',
        'rm_billed' => 'Billed (every bill)',
        'rm_priced' => 'Labels priced',
        'rm_line' => 'The day\'s line',
        'rm_open' => 'Open: waiting for the next bill',
        'rm_closed' => 'Closed',
        'rm_look' => 'Needs a look',
        'rm_not_charged' => '%s labels not charged',
        'rm_no_label' => '%s billed, no label found',
        'rm_equal' => 'all billed',
        'rm_manifests_title' => 'Special Delivery by manifest',
        'rm_manifest' => 'Manifest',
        'rm_how' => 'Priced',
        'rm_how_band' => 'by weight',
        'rm_how_average' => 'average',
        'rm_how_no_label' => 'no label found: not on an order',
        'rm_how_extra' => 'billed above its labels: not on an order',
        'rm_how_credit' => 'a credit: not on an order',
        'rm_rows_title' => 'The bill\'s rows',
        'rm_row' => 'Row',
        'rm_qty' => 'Quantity',
        'rm_ref' => 'Reference',
        'rm_replace_hint' => 'Only Royal Mail\'s corrected bill of this same number (its page, or its text pasted below). This bill is then kept, marked replaced, and taken out of the profit.',
        'rm_labels_title' => 'Royal Mail labels',
        'rm_labels_intro' => 'Labels come from Click & Drop\'s "Manifested Orders" report only. Every week, run it in Click & Drop for Monday to Sunday and upload it here with the same From and To days: a day\'s delivery cost moves only when a report covers it.',
        'rm_covered_to' => 'Covered up to',
        'rm_last_import' => 'Last report',
        'rm_waiting_days' => 'Days waiting',
        'rm_report_from' => 'From (the report\'s first day)',
        'rm_report_to' => 'To (the report\'s last day: yesterday at the latest)',
        'rm_labels_held' => 'Labels in CW',
        'rm_state_active' => 'On',
        'rm_state_off' => 'Off until its first bill ties',
        'rm_report' => 'Click & Drop "Manifested Orders" report (.xls)',
        'rm_report_hint' => 'Click & Drop > Reports > Manifested Orders, for the From and To days you give below. CW reads only the label fields: never a name, an address or the file.',
        'rm_report_upload' => 'Read the labels',
        'rm_labels_read' => 'Labels read: %s (%s new, %s with empty fields filled, %s rows skipped). Days %s to %s are covered.',
        'rm_labels_differ' => '%s labels say something else than CW holds already: CW keeps what it read first.',
        'rm_labels_already' => 'This report was loaded already for %s to %s: its labels and days were not saved again.', // DL86 10
        // the same report again plans what its first load left waiting (F12): said apart, with what is still to be planned (the astra re-check of b581e70)
        'rm_labels_replanned' => 'The bills\' days it left to be planned were planned now: %s allocation(s) changed.',
        'rm_labels_still_due' => '%s day(s) of this report are still to be planned (an order was busy): upload the same report again in a minute, or the nightly run plans them.',
        // the upload's check, then Store (DL79)
        'rm_check_title' => 'Check Royal Mail bill %s before you store it',
        'rm_check_intro' => 'Nothing is stored yet. This is what CW read from the bill and where its money would go. If it looks right, press "Store this bill".',
        'rm_check_replaces' => 'It replaces bill %s, uploaded %s. That one is then kept, marked replaced, and taken out of the profit.',
        'rm_check_same' => 'This very bill is in the profit already: there is nothing to store.',
        'rm_check_where' => 'Where its money would go',
        'rm_check_ties' => 'Its lines add up to its totals',
        'rm_yes' => 'Yes',
        'rm_bill_date' => 'Bill date',
        'rm_check_store' => 'Store this bill',
        'rm_check_time' => 'Store it within %s minutes, or upload it again.',
        'rm_check_cancel' => 'Do not store it',
        'rm_check_gone' => 'This check is no longer open: it was stored already, it is more than %s minutes old, or someone else made it. Nothing was saved. Upload the bill again to check it.',
        'rm_check_others' => 'What moves on the bills already in the profit',
        'rm_check_others_hint' => 'Storing this bill plans its days again with the bills already stored: these amounts of theirs move (each bill still adds up to its total).',
        'rm_check_others_none' => 'Nothing changes on the bills already in the profit.',
        'rm_moves_in' => 'Moves in',
        'rm_moves_out' => 'Moves out',
        'rm_check_removed' => 'Removed by this correction.',
        'rm_check_gone_title' => 'What the bill it replaces takes out of the profit',
        'rm_credit' => '(a credit: charges and credits each on their own line)',
        'rm_check_waiting' => '%s of this bill\'s days wait (no Click & Drop report covers them yet): their money is held until one does. The reason is on each day.',
        'rm_check_waiting_day' => 'Waiting',
        'rm_check_retry' => 'Try "Store this bill" again',
        'rm_check_retry_hint' => 'Nothing was stored. Your check is still open: press the button to store the bill you checked.',
        'rm_check_retry_late' => 'Your check ran out of time while it waited: nothing was stored. Upload the bill again to check it.',
        'rm_billed_with' => 'Billed (every bill, with this one)',
        // "needs a look" (DL86 3-7): never money (every penny of the bill is in "where its money went"); red above the setting
        'rm_look_title' => 'Needs a look',
        'rm_look_hint' => 'Nothing here holds money: every penny is already on an order or a "not on an order" line. Red: billed more than the labels by more than %s%% (a setting).',
        'rm_look_none' => 'Nothing to look at on this bill\'s days.',
        'rm_look_parcel2go' => 'Parcel2Go parcels not listed: %s (sent through Parcel2Go; Parcel2Go\'s bill already has their price on their order).',
        'rm_look_red' => '%s red',
        'rm_look_what' => 'What',
        'rm_look_detail' => 'Detail',
        'rm_look_billed_more' => '%s: %s billed, %s labels (%s more than the labels, above the setting)',
        'rm_look_manifest' => 'Special Delivery manifest M%s: %s billed, %s labels',
        'rm_look_no_labels' => '%s %s: no label in any Click & Drop report (%s on the main shop\'s "not on an order")',
        'rm_look_parcel_missing' => 'CW parcel %s (%s, order %s) is not in a Click & Drop report: it has no cost; its unit is on the day\'s "billed, no label found" line',
        'rm_look_odd_no_service' => 'Label %s has no service in the Click & Drop report: it has no price',
        'rm_look_odd_unknown_service' => 'Label %s has service %s, which CW does not know: it has no price',
        'rm_look_odd_service_differs' => 'Label %s is %s in the Click & Drop report but %s on its CW parcel: it has no price',
        'rm_look_accounts' => 'Needs a look',
        'rm_look_count' => '%s (%s red)',
        // ---- Parcel2Go (CW-1160, 0085; docs/decisions.md PGL11) ----
        'p2g_link' => 'Parcel2Go labels',
        'p2g_title' => 'Parcel2Go labels',
        'p2g_card_refunds' => 'CW reads each Parcel2Go label\'s price from its invoice and puts it on the order with that tracking number. A refund Parcel2Go pays back to a card is not seen by CW.',
        'p2g_account' => 'Account',
        'p2g_read_at' => 'Read up to',
        'p2g_labels' => 'Labels',
        'p2g_labels_short' => 'labels',
        'p2g_money' => 'Where the money went',
        'p2g_on_from' => 'On from %s',
        'p2g_off' => 'Off',
        'p2g_newest' => 'The newest labels',
        'p2g_none' => 'No Parcel2Go label has been read yet.',
        'p2g_number' => 'P2G number',
        'p2g_paid' => 'Paid',
        'p2g_service' => 'Service',
        'p2g_tracking' => 'Tracking number',
        'p2g_net' => 'Price without VAT',
        'p2g_where' => 'Where it went',
        'p2g_state_unpaid' => 'not paid yet',
        'p2g_state_due' => 'price waiting',
        'p2g_state_priced' => 'priced',
        'p2g_state_refused' => 'price not read',
        'p2g_state_not_needed' => 'not counted (before the first day, or a top-up)',
        'p2g_key_title' => 'Parcel2Go keys',
        'p2g_key_hint' => 'On Parcel2Go: My Account > API Clients > Create API Client, Client Credentials. Paste its Client ID and the secret you chose. CW never shows them again.',
        'p2g_key_waiting' => 'A key was pasted: CW takes it within ten minutes.',
        'p2g_key_set' => 'A key was set %s (pasted by %s).',
        'p2g_key_none' => 'No key yet.',
        'p2g_key_not_taken' => 'The last key pasted was not taken: Parcel2Go did not accept it, or it was changed after it was pasted. Paste it again. A key set before still works.',
        'p2g_client_id' => 'Client ID',
        'p2g_client_secret' => 'Secret',
        'p2g_key_save' => 'Save the key',
        'p2g_key_no_account' => 'Choose the Parcel2Go account the key is for.',
        'p2g_key_bad' => 'That is not a Parcel2Go Client ID and secret (the secret is 8 to 200 characters without spaces). Nothing was kept.',
        'p2g_key_saved' => 'The key was kept for CW. It is taken within ten minutes; this page then says when.',
    ];

    public const RD_REPORTS = [
        'all' => 'All reports',
        'export' => 'Export',
        'export_title' => 'Download this report as a spreadsheet file (CSV, opens in Excel)',
        'export_xlsx' => 'Excel', // the Reports board's Export menu (DG7)
        'export_csv' => 'CSV',
        'export_pdf' => 'PDF', // the valuation's (AO5)
        'as_of_label' => 'As of', // the valuation's past day (AO1)
        'as_of_note' => 'A past day can change when a record dated on or before it is entered later.',
        'too_far' => 'Too much to read for that day. Choose a later day.',
        'before_records' => 'CW has no stock records before %s.',
        'warehouse' => 'Warehouse',
        'all_warehouses' => 'All warehouses',
        'options' => 'Report options',
        'run' => 'Run report',
        'paper' => 'The report',
        'company_line' => '%s · Central Warehouse',
        'cw' => 'Central Warehouse',
        'group_inventory' => 'Inventory',
        'group_sales' => 'Sales',
        'group_purchases' => 'Purchases',
        'stock_value' => 'Inventory valuation summary',
        'stock_by_store' => 'Stock summary by store',
        'slow_stock' => 'Inventory aging',
        'low_stock' => 'Low stock',
        'sales_by_store' => 'Sales by store',
        'duty' => 'Duty register',
        'reorder' => 'Reorder suggestions',
        'as_of' => 'As of %s',
        'grouped_by' => 'by %s',
        'at_cost' => 'at average cost',
        'total' => 'Total',
        'total_for' => 'Total for %s',
        'cw_number' => 'CW number',
        'on_hand' => 'Stock on hand',
        'value' => 'Inventory value',
        'items_n' => '%s items',
        'not_sold' => '%s not sold in %s days',
        'theirs' => 'Another account\'s %s units left out',
        // CW-1153 (docs/decisions.md VB14): a shop's own stock (Settings > Own items), never in our value
        'own_stock' => '%s\'s own stock (not ours, not in this value): %s units, worth %s at its buying price.',
        'own_unpriced' => '%s of its items have no buying price yet.',
        'no_cost' => '%s units have no cost yet',
        'find' => 'Find',
        'only_no_cost' => 'Only items without a cost',
        'clear' => 'Clear',
        'show' => 'Show',
        'low_line' => '%s low · %s none left · low at %s units unless an item has its own level',
        'slow_line' => '%s slow (no sale for %s days) · %s dead (no sale for %s days)',
        'store_line' => '%s matched · %s in stock · %s out of stock',
        'duty_line' => '%s delivery lines · %s units held unstamped · %s taken in on a declaration',
        'empty_by' => 'Held unstamped stock must be gone by %s',
        'period_line' => '%s to %s',
    ];

    /** Approvals' Show (the approved Approvals artboard of 30 Oct 2026; docs/decisions.md RD-C13): everything waiting, or one kind of it. */
    /** By item's filters (the ByItem board's five selects, docs/decisions.md DG4), with the board's words. */
    public const RD_MATCH_FILTER = [
        'match' => ['' => 'Any match status', 'missing' => 'Missing on a store', 'every' => 'On every store', 'none' => 'On no store',
            'suggested' => self::BY_PRODUCT['suggested']],
        'brand' => 'Brand',
        'all_brands' => 'All brands',
        'kind' => 'Kind',
        'all_kinds' => 'All kinds',
        'stock' => 'Stock',
        'stocks' => ['' => 'Any stock', '1' => 'Holding stock', '0' => 'No stock'],
        'total' => '%s items', // how many the filters hold, on the page (the Codex review, LOW 2)
    ];

    public const RD_INBOX = [
        'show' => 'Show',
        'show_label' => 'What the list shows',
        'everything' => 'Everything waiting (%s)',
        // A kind shown with nothing of it left (its last one answered; the fix round, docs/decisions.md RD-F6).
        'none_kind' => 'Nothing under "%s" is waiting for you.',
        'others_wait' => 'Waiting under the other kinds: %s',
        'see_all' => 'Everything waiting',
        // Answered today (the artboard's last Show choice, docs/decisions.md SS3).
        'answered' => 'Answered today',
        'none_answered' => 'Nothing was answered today yet.',
        'answered_meta' => '%s by %s · %s',
        'by_system' => 'the system',
        'by_someone' => 'someone',
        'outcome_resolved' => 'Done',
        'outcome_dismissed' => 'Dismissed',
        'outcome_approved' => 'OK',
        'outcome_rejected' => 'Not OK',
        // New products (0058, SC9): a person's answer to a store's choice
        'outcome_joined' => 'Joined',
        'outcome_made_by_person' => 'New item made',
        'outcome_not_stock_by_person' => 'Not stock',
    ];

    /** Settings > Own items (CW-1153; docs/decisions.md VB4): a shop's own goods, never "ours". */
    public const OWN_ITEMS = [
        'help' => 'These items are %s\'s own goods: its own stock, bought with its own money. They stay on our shelves and sell on %s as before, but '
            . 'our profit, stock value, purchasing and reorder figures leave them out. A sale counts as the shop\'s own when the item was on this list '
            . 'at the time the order was paid.',
        'no_shop' => 'No shop is named for own items (Settings > Rules and numbers).',
        'look_only' => 'an admin or a reviewer',
        'title' => '%s\'s own items',
        'totals' => '%s items, %s units on our shelves, worth £%s at their buying price.',
        'unpriced' => '%s have no buying price yet.',
        'none' => 'No item is on the list.',
        'item' => 'Item',
        'since' => 'On the list since',
        'on_hand' => 'On the shelf',
        'sold_waiting' => 'Sold or reserved, not sent',
        'price' => 'Buying price',
        'no_price' => 'none yet',
        'free' => 'free (£0)',
        'remove' => 'Take off the list',
        'remove_button' => 'Take off',
        'why' => 'Why?',
        'add_title' => 'Add one of %s\'s own items',
        'add_hint' => 'From now on: sales paid from this moment count as %s\'s own. An item sold on another shop\'s website cannot be added.',
        'add_button' => 'Add to the list',
        'code' => 'CW code of the item',
        'history' => 'History of the list',
        'no_history' => 'Nothing has been added yet.',
        'period' => '%s, %s\'s own from %s (added by %s: %s).',
        'period_end' => 'Taken off %s by %s: %s.',
        'notice_added' => 'Added to the list.',
        'notice_removed' => 'Taken off the list. Sales paid before now stay the shop\'s own.',
    ];

    /** Settings' own section list (the approved Settings artboard of 30 Oct 2026, one settings shell; docs/decisions.md RD-C14), in its order. */
    public const RD_SETTINGS = [
        'sections' => 'Settings sections',
        'company' => 'Company',
        'warehouses' => 'Warehouses',
        'sites' => 'Stores',
        'apis' => 'APIs', // 0063 (AK9)
        'people' => 'Users and roles',
        'approvals' => 'Approval rules',
        'reasons' => 'Reasons',
        'expense_types' => 'Expense types', // 0079 (docs/decisions.md EX10)
        'own_items' => 'Own items', // CW-1153 (0083; docs/decisions.md VB4)
        'settings' => 'Rules and numbers',
        'series' => 'Numbering',
        'integrity' => 'System checks',
        'audit' => 'Audit log',
    ];

    /**
     * Home (the approved Main artboard of 30 Oct 2026; docs/decisions.md RD-C15): the two buttons beside the greeting, the four figure tiles and
     * their lines, "Waiting for you" with its count and Open Approvals, the Stores card and the Today card (only figures CW already has).
     */
    public const RD_HOME = [
        'receive' => 'Receive a delivery',
        'new_order' => 'New purchase order',
        'jobs_one' => '1 job',
        'jobs_many' => '%s jobs',
        'open_approvals' => 'Open Approvals',
        'tile_value' => 'Stock value at cost', // the Main board's first tile (DG5)
        'sub_value' => '%s items with stock',
        'tile_units' => 'Units on the shelf',
        'sub_units' => 'In the warehouses that sell',
        'tile_inbox' => 'Waiting for your OK',
        'inbox_sub' => '%s %s',
        'tile_matches' => 'Listings to match',
        'sub_matches' => 'Likely matches first',
        'tile_orders' => 'Open purchase orders',
        'sub_orders' => 'Drafts, waiting for an OK and on the way',
        'tile_deliveries' => 'Deliveries to receive',
        'sub_deliveries' => 'Being checked now',
        'tile_products' => 'Items',
        'sub_products' => 'In the warehouse list',
        'stores' => 'Stores',
        'heard_min' => 'Last heard from %s minutes ago',
        'heard_hours' => 'Last heard from %s hours ago',
        'heard_days' => 'Last heard from %s days ago',
        'today' => 'Today',
        'orders_today' => 'Orders taken',
        'units_today' => 'Units in those orders',
        'deliveries_open' => 'Deliveries being checked',
        'deliveries_expected' => 'Deliveries expected', // the Main board's Today card (DG5): purchase orders due today
        'oversold' => 'Oversold',
        // "Waiting for you" as the owner's checklist in tabs (31 Oct 2026; docs/decisions.md RD-H1-RD-H5): the tab row's name, All, the list's
        // name, an urgent job's label, the fold.
        'kinds' => 'Kinds of job',
        'all' => 'All',
        'jobs_list' => 'Jobs',
        'urgent' => 'Urgent',
        'more' => 'Show %s more',
    ];

    public const REPORTS = [
        'csv' => 'Download as CSV',
        'find' => 'Find a product',
        'store' => 'Store',
        'all_stores' => 'All stores',
        'show' => 'Show',
        'clear' => 'Clear the filter',
        'product' => 'Product',
        'brand' => 'Brand',
        'status' => 'Status',
        'units' => 'Units',
        'page' => 'Page %s of %s.',
        'older' => 'Next page',
        'newer' => 'Previous page',
        'figures_at' => 'Sales and costs were last brought up to date %s.',
        'never_run' => 'The reports have not been brought up to date yet. That happens every 15 minutes.',
        'job_off' => 'Keeping the reports up to date is switched off in the settings, so these are the figures of its last run.',
        // Stock by store
        'sells_from' => 'Sells from %s',
        'no_warehouse' => 'This store sells from no warehouse yet.',
        'matched' => 'Products matched',
        'in_stock' => 'In stock',
        'out_of_stock' => 'Out of stock',
        'can_sell' => 'Units it can sell',
        'show_all' => 'All matched products',
        'show_in' => 'In stock',
        'show_out' => 'Out of stock',
        'warehouse_units' => 'Warehouse units',
        'store_units' => 'The store can sell',
        'pack' => '1 sale = %s units',
        'own_stock' => 'The website still uses its own stock figure for this product.',
        'stopped' => 'Stopped',
        'no_matched' => 'This store has no matched products yet.',
        'no_matched_text' => 'Products are matched under Products › Mapping.',
        'none_filtered' => 'Nothing fits the filter.',
        'none_filtered_text' => 'Clear the filter to see every product.',
        'no_stores' => 'There is no store yet.',
        // Sales by store
        'period' => 'Days',
        'last_7' => 'Last 7 days',
        'last_30' => 'Last 30 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'choose' => 'Choose the days',
        'from' => 'From',
        'to' => 'To',
        'apply' => 'Show',
        'period_says' => 'From %s to %s.',
        'too_long' => 'At most %s days at once: the last days of your choice are shown.',
        'bad_dates' => 'Those days are not real dates: the last 30 days are shown.',
        'orders' => 'Orders',
        'units_sold' => 'Units sold',
        'units_sent' => 'Units sent',
        'units_cancelled' => 'Units cancelled',
        'units_returned' => 'Units returned',
        'by_store' => 'By store',
        'by_day' => 'Day by day',
        'sales_figures' => 'The totals of these days',
        'day' => 'Day',
        'total' => 'All stores',
        'no_sales' => 'No store sent CW an order in these days.',
        'no_sales_text' => 'Stores send their orders to CW once they are switched on.',
        // Low stock
        'low' => 'Low',
        'out' => 'Out of stock',
        'show_low' => 'Low',
        'show_none' => 'None left',
        'low_at' => 'Low at',
        'own_level' => 'its own',
        'default_level' => 'A product is low at %s units or fewer, unless it has its own level.',
        'reorder' => 'Reorder page',
        'no_low' => 'No product is low.',
        'no_low_text' => 'Every product the stores sell has more than its low level.',
        'no_out' => 'No product has run out.',
        'no_out_text' => 'Every product that has had stock still has some to sell.',
        // Stock value
        'by_product' => 'By product',
        'by_brand' => 'By brand',
        'by_warehouse' => 'By warehouse',
        'value' => 'Value',
        'avg_cost' => 'Average cost',
        'products' => 'Products',
        'no_cost' => 'Units without a cost',
        'no_cost_list' => 'Products without a cost',
        'our_value' => 'Our stock value',
        'our_value_sub' => 'At average cost, our warehouses',
        'units_costed' => 'Units with a cost',
        'units_not_costed' => 'Units without a cost',
        'units_not_costed_sub' => 'Not in the value until a price is known',
        'theirs' => 'Another account\'s stock',
        'theirs_sub' => 'Not ours: left out of our value',
        'warehouse' => 'Warehouse',
        'whose' => 'Whose',
        'ours' => 'Ours',
        'not_ours' => 'Another account\'s',
        'no_brand' => 'No brand',
        'cost_note' => 'The average cost is worked out from every delivery and stock record that had a price.',
        'past_date' => 'The value on a past date is not available yet.',
        'below_zero' => 'Products below zero are left out of the value.',
        'no_value' => 'There is no stock to value.',
        'no_value_text' => 'Stock comes in through deliveries and stock records.',
        // Slow stock
        'slow' => 'Slow',
        'dead' => 'Dead',
        'show_slow' => 'Slow',
        'show_dead' => 'Dead',
        'slow_says' => 'Slow: no sale for %s days or more. Dead: no sale for %s days or more.',
        'last_sale' => 'Last sale',
        'never_sold' => 'No sale known',
        'days_since' => 'Days without a sale',
        'in_stock_since' => 'Stock since',
        'sale_means' => 'A sale is a paid store order, a sale booked through ERPNext, or a day of the sales history loaded from the websites.',
        'no_slow' => 'No slow product.',
        'no_slow_text' => 'Every product in stock has sold lately.',
        // ---- The reports on the approved TP_Report (wave w13, docs/decisions.md W13.2-W13.7): the head's file, the figures, the Show row.
        'download' => 'Download (Excel)',
        'download_title' => 'The list as a spreadsheet file (CSV, opens in Excel)',
        'at_cost' => 'At average cost.',
        'value_figures' => 'Our stock in figures',
        'fig_value' => 'Value at cost',
        'fig_theirs_sub' => 'Another account\'s %s units left out',
        'fig_units' => 'Units on the shelf',
        'fig_no_cost_sub' => '%s of them without a cost',
        'fig_items' => 'Items with stock',
        'fig_not_sold' => 'Not sold in %s days',
        'find_value' => 'Search a brand or item',
        'group_by' => 'Group by',
        'group_product' => 'Item',
        'group_brand' => 'Brand',
        'group_warehouse' => 'Warehouse',
        'item' => 'Item',
        'items' => 'Items',
        'value_at_cost' => 'Value at cost',
        'share' => 'Share',
        'all_total' => 'Total',
        'ours_total' => 'Ours in total',
        'low_figures' => 'Low stock in figures',
        'fig_level' => '%s units',
        'show_low_n' => 'Low (%s)',
        'show_none_n' => 'None left (%s)',
        'slow_figures' => 'Slow stock in figures',
        'fig_days_sub' => 'No sale for %s days or more',
        'show_slow_n' => 'Slow (%s)',
        'show_dead_n' => 'Dead (%s)',
    ];

    /** Setting up one's own sign-in (/ui/enrol, public). */
    public const ENROL = [
        'email' => 'E-mail address',
        'setup_code' => 'Set-up code from your sheet',
        'setup_code_hint' => 'Three groups of letters and digits, for example 7KQ2M-X9D4H-RT3WP. Small or capital letters both work.',
        'code' => '6-digit code from the code app on your phone',
        'code_hint' => 'It changes every 30 seconds.',
        'new' => 'Your new password (at least %s characters)',
        'again' => 'Your new password again',
        'next' => 'Next: my own sign-in code',
        'what_next' => 'Next, your own page shows a new code for your code app. You scan it, type its 6 numbers and choose your password.',
        'failed' => 'That did not work. Check your e-mail, the set-up code and the 6 numbers, and wait for the next code. Each set-up code works once. '
            . 'After a few wrong tries, or when your time runs out, ask ' . self::ASK . ' for a new sheet.',
        'back' => 'Back to sign in',
        'link' => 'First time, or told to choose a new password? Set up my sign-in',
    ];

    /**
     * The person's own page with a fresh sign-in code (/ui/new-code, public; review finding B1, docs/decisions.md Y40-Y43): after
     * "Set up my sign-in" or a sign-in with a new sign-in code, the person scans a code only they see and confirms it.
     */
    public const NEW_CODE = [
        'by' => 'Finish this now: this page works until %s, on this phone or computer only. Nobody else sees this code.',
        'step_scan' => 'In your code app, tap + and scan this QR code, or type the key below.',
        'step_old' => 'When you save, the code you used a moment ago stops working. You can then delete it from the app.',
        'step_type' => 'Type the 6 numbers the app shows for this NEW code.',
        'code' => '6-digit code of the new code in your app',
        'save_enrol' => 'Save my new code and password, and sign in',
        'save_login' => 'Save my new code and sign in',
        'failed' => 'That did not work: type the 6 numbers of the NEW code, and wait for the next one if it just changed. After a few wrong tries this page closes.',
        'gone' => 'This set-up has ended.',
        'gone_text' => 'It was finished, its time ran out, or there were too many wrong tries. If you finished it, just sign in. Otherwise ask '
            . self::ASK . ' for a new sheet.',
        'done' => 'Done: your new code works and you are signed in. Delete the old code from your app.',
    ];

    /** What a reset waiting for a reviewer's OK is (staff_role_request.kind; approvals.staff_reset, Y44). */
    public const RESET_KIND = [
        'roles' => 'a change of jobs',
        'reset_code' => 'a new sign-in code or sign-up sheet',
        'reset_password' => 'a new password',
    ];

    /**
     * Home's card for reviewers (review finding I1, Y45): every staff member added, every sign-in reset and every approval rule made
     * looser in the last days. One line each.
     */
    public const WATCH = [
        'staff.create' => '%s: %s added %s.',
        'staff.reset' => '%s: %s reset the sign-in of %s.',
        'loosened' => '%s: %s made a rule looser: %s.',
        'server' => 'the server',
        'more' => 'And %s more: see the audit log.',
        'rule_doc' => 'checks of %s',
    ];

    /** The sign-up sheet (the answer of "Add them" and "Make a new sign-in code"; shown once). */
    public const SHEET = [
        'title_signup' => 'Sign-up sheet for %s',
        'title_code' => 'New sign-in code for %s',
        'title_password' => 'New password for %s: the set-up code',
        'once' => 'Shown only now. When you leave this page, this sheet is gone.',
        'steps' => 'What %s does now',
        'step_app' => 'Install a code app on the phone, for example Google Authenticator or Microsoft Authenticator.',
        'step_scan' => 'In the app, tap + and choose "Scan a QR code". Scan the code below.',
        'step_open' => 'On the phone or a computer, open %s and choose "Set up my sign-in".',
        'step_type' => 'Type the e-mail, the set-up code below and the 6 numbers the app shows.',
        'step_password_type' => 'Type the e-mail, the set-up code below and the 6 numbers of the code app on their own phone.',
        'step_own' => 'The next page shows a new code for them only. They scan it, type its 6 numbers and choose a password of at least %s characters.',
        'step_signin' => 'Open %s and sign in as usual: the e-mail, their own password and the 6 numbers of this code.',
        'step_signin_own' => 'The next page shows a new code for them only. They scan it and type its 6 numbers. The code on this sheet then stops working.',
        'step_by' => 'Do it before %s. After that, ask %s for a new sheet.',
        'qr' => 'QR code for the code app',
        'key' => 'Cannot scan it? In the app choose "Enter a setup key" and type this key:',
        'setup_code' => 'Set-up code (it works once):',
        'code_note' => 'This code works only together with their own password, and only once.',
        'account' => 'Account name: %s',
        'done' => 'Done: back to %s',
        'requested' => 'Admin, Reviewer and People manager wait for a reviewer\'s OK. Until then they have these jobs: %s.',
        'no_address' => 'the sign-in page of CW (ask %s for its address)',
        'address_missing' => 'The sign-in address is not set, so sheets cannot print it. Set it on the Settings page: "Sign-in address".',
    ];

    /** The reviewers' list of staff access waiting for an OK (/ui/staff-requests). */
    public const STAFF_REQUESTS = [
        'none' => 'Nothing is waiting for your OK.',
        'person' => 'Person',
        'now' => 'Jobs now',
        'asked' => 'Jobs asked for',
        'by' => 'Asked by',
        'on' => 'Asked on',
        'ok' => 'OK: give these jobs',
        'note' => 'Why not? (at least 3 characters)',
        'not_ok' => 'Not OK: keep their jobs as they are',
        'yours' => 'You asked for this, or it is about you: another reviewer must decide.',
        'own_request' => 'You asked for this change, so another reviewer must decide it. Nothing was changed.',
        'own_account' => 'This is about your own access, so another reviewer must decide it. Nothing was changed.',
        'request_closed' => 'This request was decided or withdrawn already. Nothing was changed.',
        'note_required' => 'Say why not in 3 to 500 characters. Nothing was changed.',
        'role_not_allowed' => 'Only a Reviewer whose job works decides this. Nothing was changed.',
        'last_manager' => 'This would leave nobody who can add people or change their jobs. Nothing was changed. First give someone else the People manager job.',
        // Who the person is and how they set up their sign-in (review finding I1), and resets (Y44).
        'what' => 'What is asked',
        'email' => 'Their e-mail',
        'made' => 'Account made',
        'set_up' => 'Set up their sign-in',
        'set_up_at' => '%s, from address %s',
        'set_up_not_yet' => 'not yet',
        'set_up_server' => 'on the server',
        'not_set_up_note' => 'They have not set up their sign-in yet. Check with the person that this is really them before you say OK.',
        'ok_reset' => 'OK: an Admin or People manager may make it, once',
        'not_ok_reset' => 'Not OK: no reset',
        // The page as an inbox (docs/decisions.md W12.9): its groups and the list's name.
        'group_roles' => 'Changes of jobs',
        'group_reset' => 'Sign-in resets',
        'list' => 'Staff requests waiting',
    ];

    // ------------------------------------------------------------------------------------------------------------------
    // Status chip tones: needs (you act), done, waiting (someone else), blocked, info, off

    // ==================================================================================================================
    // ---- Pack B: Item Management (docs/decisions.md PB1-PB16): Products › Add item, Families, Multipacks; Stock › Repack.
    // The provisional words of these pages are listed in PB16. Every group below is new; the shared lists above carry this pack's keys
    // at their end, each marked "Pack B".

    /** Products › Add item (/ui/items/new): the form and the items made by hand. */
    public const ITEM_NEW = [
        'what' => 'What it is',
        'what_hint' => 'Only the name is needed. The rest helps the matching find this item\'s website variants later.',
        'name_hint' => 'As on the box, for example "Nic shot 10ml 18mg".',
        'not_known' => 'Not known',
        'pack_hint' => 'How many units one box holds. Leave it empty for a single unit.',
        'card' => 'Product card',
        'card_hint' => 'The legal and buying details. You can also fill them in later on the item\'s page.',
        'card_brand' => 'Brand on the box',
        'card_flavour' => 'Flavour on the box',
        'barcode' => 'Barcode',
        'barcode_hint' => 'Scan or type the barcode on the box. A barcode another item has already is refused.',
        'barcode_units' => 'Items per scan',
        'barcode_units_hint' => '1 for a single; 10 for an outer case of ten.',
        'family' => 'Family',
        'family_hint' => 'All the flavours or strengths of one product. Type the family\'s name, or leave it empty.',
        'add' => 'Add the item',
        'add_does' => 'It gets the next CW number and can be used at once: in a delivery, a stock record or a match.',
        'same_title' => 'An item of this name and with these details exists already:',
        'same_text' => 'Open it to check. If yours is a different item, tick the box below and press "Add the item" again.',
        'anyway' => 'It is a different item: add it anyway',
        'card_errors' => 'Nothing was saved: some details of the product card need correcting:',
        'made' => 'Made by hand',
        'made_text' => 'The items made on this page, newest first.',
        'made_none' => 'No item was made by hand yet.',
        'made_none_text' => 'Add one with "Add Item".',
        'waiting_none' => 'No item made by hand waits for a check.',
        'waiting_none_text' => 'Show them all to see the ones already checked.',
        'item' => 'Item',
        'who' => 'Made by',
        'when' => 'Made on',
        'check' => 'Second check',
        'check_button' => 'Checked: it is right',
        'check_note' => 'Note (optional)',
        'check_own' => 'Someone else checks it.',
        'checked_by' => 'Checked by %s on %s.',
        'show_waiting' => 'Only those waiting for a check',
        'show_all' => 'All of them',
        'check_on' => 'A second person checks each item made by hand afterwards. The item can be used at once.',
        'check_off' => 'Nobody else checks the items made by hand: the rule is off on the Approval rules page.',
        'page' => 'Page %s of %s',
        'prev' => 'Newer',
        'next' => 'Older',
        'on_item' => 'Made by hand by %s on %s.',
        'on_item_waiting' => 'A second person has not checked it yet.',
        // The one-page form and the list of its own (wave w11, docs/decisions.md W11.2, W11.3).
        'legal' => 'Legal details',
        'buying' => 'Buying details',
        'made_link' => 'Items made by hand',
        'list_title' => 'Items made by hand',
        'show' => 'Show',
        'group_one' => '1 item',
        'group_many' => '%s items',
        'add_row' => '+ Add an item',
        'clear' => 'Show them all',
    ];

    /** The states of an item made by hand (item_by_hand.check_state). */
    public const BY_HAND_STATE = [
        'not_asked' => 'No check asked',
        'waiting' => 'Waiting for a check',
        'checked' => 'Checked',
    ];

    /** What the pages of pack B say after a button (?notice=<key>; never text from the address). */
    public const ITEMS_NOTICE = [
        'item_made' => 'The item is added. Its CW number is at the top. Fill in the rest of its card when you know it.',
        'item_made_waiting' => 'The item is added and can be used now. A second person checks it on Products › Add item.',
        'checked' => 'Checked. The item no longer waits for a check.',
        'family_made' => 'The family is added. Put its items in it below.',
        'family_renamed' => 'The family is renamed.',
        'family_off' => 'The family is switched off. Its items keep it; it takes no new ones.',
        'family_on' => 'The family is switched on again.',
        'family_set' => 'The item is in that family now.',
        'family_out' => 'The item is taken out of its family.',
        'unchanged' => 'Nothing changed: it was already so.',
        'pack_made' => 'The pack item is saved. Stock › Repack can now break it into singles or make it from them.',
        'pack_off' => 'The pack item is switched off. Repacks can no longer use it; the records that used it stay.',
        'pack_on' => 'The pack item is switched on again.',
    ];

    /** A refusal on the pages of pack B, by error code (the services' messages stay the API's). */
    public const ITEMS_ERROR = [
        'bad_name' => 'Nothing was saved: a family\'s name is 2 to 255 letters on one line.',
        'bad_note' => 'Nothing was saved: the note is too long.',
        'family_exists' => 'Nothing was saved: a family of this name is in use already. Use that one, or choose another name.',
        'family_changed' => 'Nothing was saved: someone changed this family while you had it open. Reload the page and try again.',
        'family_moved' => 'Nothing was saved: this item changed family while you had the page open. Reload the page and check.',
        'family_off' => 'Nothing was saved: this family is switched off. Switch it on first, or choose another.',
        'unknown_family' => 'Nothing was saved: no family in use has that name. Check the spelling, or add the family first on Products › Families.',
        'empty_list' => 'Nothing was saved: type or paste at least one CW number or barcode.',
        'nothing_ticked' => 'Nothing was saved: tick at least one item first.',
        'too_many_rows' => 'Nothing was saved: one change takes at most %s items. Split the list.',
        'merged_item' => 'Nothing was saved: this item was joined into another one. Use that one.',
        'unknown_item' => 'Nothing was saved: no item has that CW number or barcode.',
        'same_item' => 'Nothing was saved: the pack item and its single are two different items.',
        'bad_units' => 'Nothing was saved: check the number of units.',
        'pack_exists' => 'Nothing was saved: this item is a pack item already. Switch that one off first.',
        'pack_nested' => 'Nothing was saved: a pack is made of single items, never of other packs.',
        'unknown_pack' => 'Nothing was saved: choose a pack item from the list.',
        'pack_off' => 'Nothing was saved: this pack item is switched off. Switch it on again on Products › Multipacks.',
        'bad_direction' => 'Nothing was saved: choose whether to break packs or to make packs.',
        'bad_packs' => 'Nothing was saved: say how many packs, a whole number of 1 or more.',
        'below_zero' => 'Nothing was saved: this would take a product the website sells from warehouse stock below zero. Check the shelf first, or repack fewer.',
        'repack_lines' => 'Nothing was saved: this repack does not match its pack item. Stop it and book a new one.',
        'warehouse_required' => 'Nothing was saved: choose the warehouse.',
        'warehouse_inactive' => 'Nothing was saved: that warehouse is switched off.',
        'barcode_on_other_item' => 'Nothing was saved: this barcode belongs to another item. Open it to check.',
        'name_required' => 'Nothing was saved: type the item\'s name.',
        'bad_card' => 'Nothing was saved: check what you typed in "What it is".',
        'own_item' => 'Someone else checks this item: not the person who made it.',
        'not_waiting' => 'This item does not wait for a check any more.',
        'not_draft' => 'Nothing was changed: this repack is not a draft any more. Reload the page.',
        'version_conflict' => 'Nothing was changed: this repack changed meanwhile. Reload the page.',
        'not_awaiting_approval' => 'Nothing was changed: this repack does not wait for an OK any more.',
        'bad_cancel_reason' => 'Nothing was changed: say in a few words why the repack is stopped.',
        'admin_cannot_post' => 'Admins never book stock: ask someone who moves stock.',
        'admin_cannot_edit' => 'Admins never change items: ask the catalogue team.',
        'role_not_allowed' => 'Your jobs do not allow this. Nothing was saved.',
    ];

    /** Products › Families (/ui/items/families, a family's page, the item page's family box). */
    public const FAMILY = [
        'search' => 'Family name',
        'show_off' => 'Show the switched-off ones too',
        'clear' => 'Clear the search',
        'name' => 'Family',
        'items' => 'Items',
        'state' => 'State',
        'on' => 'In use',
        'off' => 'Switched off',
        'none' => 'No family yet.',
        'none_text' => 'Add the first one with "New family".',
        'none_filter' => 'No family has this name.',
        'none_filter_text' => 'Clear the search to see them all.',
        'add' => 'New family',
        'add_name' => 'Name',
        'add_name_hint' => 'What people call the product, for example "Elux Legend 3500".',
        'note' => 'Note (optional)',
        'add_button' => 'Add the family',
        'count_one' => '1 family',
        'count_many' => '%s families',
        'page' => 'Page %s of %s',
        'prev' => 'Previous page',
        'next' => 'Next page',
        'back' => 'Families',
        'made' => 'Added by %s on %s.',
        'changed' => 'Last changed by %s on %s.',
        'rename' => 'Rename the family',
        'rename_label' => 'New name',
        'rename_button' => 'Save the new name',
        'switch_off' => 'Switch the family off',
        'switch_off_does' => 'Its items keep it. It takes no new items and is left out of the choices. Nothing is deleted.',
        'switch_on' => 'Switch the family on again',
        'is_off' => 'This family is switched off. Its items keep it; it takes no new ones.',
        'members' => 'Items in this family',
        'members_count' => '%s items',
        'members_none' => 'No item is in this family yet.',
        'members_none_text' => 'Add them with "Add items".',
        'code' => 'CW number',
        'item' => 'Item',
        'brand' => 'Brand',
        'flavour' => 'Flavour',
        'strength' => 'Strength',
        'on_hand' => 'In stock',
        'since' => 'In it since',
        'tick' => 'Tick %s',
        'remove_button' => 'Take the ticked items out of the family',
        'remove_does' => 'They stay items; they are only no longer in this family.',
        'bulk' => 'Add items',
        'bulk_label' => 'CW numbers or barcodes',
        'bulk_hint' => 'Paste or type them one per line, or with commas. An item in another family, joined into another or not found is left out and listed.',
        'bulk_button' => 'Put them in this family',
        'result_added' => 'Put in the family (%s):',
        'result_removed' => 'Taken out of the family (%s):',
        'result_skipped' => 'Left out (%s), with the reason:',
        'result_none' => 'No item was changed.',
        'item_box' => 'Family and packs',
        'item_box_short' => 'Family',
        'of_item' => 'Family: %s',
        'in_none' => 'In no family.',
        'in_off' => 'switched off',
        'open' => 'See every item of this family',
        'put_label' => 'Family name',
        'put_hint' => 'Type the name of a family in use. Empty: take the item out of its family.',
        'put_button' => 'Save the family',
        'look_only' => 'You can look; the catalogue team and the buyers change families.',
        // The board and the record page (wave w11, docs/decisions.md W11.4, W11.5).
        'show' => 'Show',
        'show_on' => 'In use',
        'show_all' => 'In use and switched off',
        'clear_list' => 'Clear',
        'group_one' => '1 family',
        'group_many' => '%s families',
        'add_row' => '+ New family',
        'figures' => 'The family in numbers',
        'fig_items' => 'Items',
        'fig_made' => 'Added',
        'fig_changed' => 'Last changed',
        'party' => 'Family',
        'fact_made' => 'Added',
        'fact_changed' => 'Last changed',
        'fact_state' => 'State',
        'not_changed' => 'Not changed since.',
    ];

    /** Why a line of a bulk change of a family was left out (Items\Families::SKIPS). */
    public const FAMILY_SKIP = [
        'not_found' => 'No item has this CW number or barcode.',
        'merged' => 'This item was joined into another one: use that one.',
        'repeated' => 'This item is on the list more than once: done once.',
        'already_here' => 'Already in this family.',
        'in_other_family' => 'In another family: %s. Move it on its own page if you mean to.',
        'not_in_family' => 'No longer in this family.',
    ];

    /**
     * A family's "Add items" picker (the owner, 5 Nov 2026: "i need a drop down with search and multicheck option"; docs/decisions.md FP1-FP11):
     * the search, its items each with a tick, the ticked items and the one button, the pasted list folded under it. `%s` in ticked, button and
     * untick_label is filled by app.js as the ticks change.
     */
    public const FAMILY_PICK = [
        'find' => 'Find items',
        'find_hint' => 'Name, brand, CW number or barcode',
        'short' => 'Type 2 letters or more.',
        'loading' => 'Looking…',
        'failed' => 'The search did not answer. Try again, or paste the CW numbers below.',
        'results' => 'Items found',
        'found_one' => '1 item found.',
        'found_many' => '%s items found.',
        'more' => 'Showing the first %s. Type more words to narrow it.',
        'none' => 'Nothing found for "%s". Check the spelling, or try fewer words.',
        'stock' => 'In stock: %s',
        'here' => 'In this family',
        'other' => 'In another family: %s',
        'other_off' => 'In another family: %s (switched off)',
        'not_sold' => 'Not sold any more',
        'tick_all' => 'Tick all shown',
        'untick_all' => 'Untick all',
        'ticked' => '%s ticked',
        'ticked_list' => 'Ticked items',
        'ticked_none' => 'Nothing ticked yet.',
        'untick' => 'Untick',
        'untick_label' => 'Untick %s',
        'button' => 'Put %s in this family',
        'too_many' => 'At most %s items at a time. Put the ticked ones in first, then tick more.',
        'too_many_sent' => 'Nothing was saved: one change takes at most %s items. Untick some and put those in, then tick the rest.',
        'paste' => 'Paste CW numbers or barcodes',
    ];

    /** Products › Multipacks: the pack items, the pack links, the item page's pack box. */
    public const PACKS = [
        'pack_item' => 'Pack item',
        'single' => 'Single item',
        'equals' => '1 pack = %s singles',
        'stock' => 'In stock',
        'stock_line' => '%s packs · %s singles',
        'state' => 'State',
        'on' => 'In use',
        'off' => 'Switched off',
        'checks' => 'What to check',
        'nothing' => 'Nothing to check.',
        'add' => 'Define a pack item',
        'add_text' => 'A pack item is a sealed multipack kept in stock as packs, for example a box of 10 nic shots. Say which item it is, which single it holds '
            . 'and how many. Nothing is matched or moved: Stock › Repack breaks packs into singles or makes packs from singles.',
        'pack_label' => 'Pack item (CW number or barcode)',
        'single_label' => 'Single item (CW number or barcode)',
        'units_label' => 'Singles in one pack',
        'note' => 'Note (optional)',
        'add_button' => 'Save the pack item',
        'switch_off' => 'Switch off',
        'switch_on' => 'Switch on again',
        'switch_does' => 'A pack item is never deleted. Switched off, repacks cannot use it; the records that used it stay.',
        'repack' => 'Repack it',
        'none' => 'No pack item is defined yet.',
        'none_text' => 'Define one when a multipack is kept in stock as packs.',
        'none_filter' => 'No pack item fits this search.',
        'clear' => 'Clear the search',
        'search' => 'CW number or name',
        'show_off' => 'Show the switched-off ones too',
        'count_one' => '1 pack item',
        'count_many' => '%s pack items',
        'suggest_title' => 'Could be sold as singles:',
        'suggest_text' => 'The single item is sold on its own, so each of these variants could take %s singles a sale instead of 1 pack. '
            . 'A person decides on the variant\'s page, and a second matching lead says OK. Nothing changes by itself.',
        'suggest_open' => 'Open the variant',
        'own_product' => 'Its variants sell it as its own product, 1 unit a sale: the single item is not sold on its own.',
        'rule_on' => 'A pack is suggested as singles only when its single is sold on its own.',
        'rule_off' => 'A pack is suggested as singles even when its single is not sold on its own (the rule is off on the Settings page).',
        'how' => 'Two ways of selling a pack',
        'how_link' => 'A variant matched with more than 1 unit a sale: one sale takes that many singles from the single item\'s stock. Set on the variant\'s page.',
        'how_item' => 'A pack item: the pack has its own stock, kept in packs. Stock › Repack breaks packs into singles or makes packs from them.',
        'links_none' => 'No variant is matched with more than 1 unit a sale.',
        'links_none_text' => 'A variant that sells a multipack of a single item (for example 10 x 10ml) gets its units on its own page.',
        'variant' => 'Variant',
        'store' => 'Store',
        'item' => 'Item',
        'per_sale' => 'Units a sale',
        'links_count_one' => '1 variant',
        'links_count_many' => '%s variants',
        'pack_is' => 'This is a pack item: 1 pack = %s singles of',
        'packs_of' => 'Pack items made of it:',
        'item_box' => 'Packs',
        'item_none' => 'Not a pack item, and no pack item is made of it.',
        'page' => 'Page %s of %s',
        'prev' => 'Previous page',
        'next' => 'Next page',
        'look_only' => 'You can look; the catalogue team defines pack items.',
        // The boards (wave w11, docs/decisions.md W11.6, W11.7).
        'show' => 'Show',
        'show_on' => 'In use',
        'show_all' => 'In use and switched off',
        'clear_list' => 'Clear',
        'group_one' => '1 pack item',
        'group_many' => '%s pack items',
        'add_row' => '+ Define a pack item',
        'actions' => 'Actions',
        'group_check' => 'To check',
        'group_fine' => 'Nothing to check',
        'links_group_one' => '1 variant',
        'links_group_many' => '%s variants',
    ];

    /** What the Multipacks page says of a pack item (Items\Packs::FLAGS). */
    public const PACK_FLAG = [
        'single_sold' => 'The single is sold on its own.',
        'sold_both_ways' => 'Sold two ways: a variant also takes this many singles a sale, while the pack item keeps stock of its own.',
        'pack_of_packs' => 'A variant sells more than one of this pack a sale.',
        'count_differs' => 'The two product cards disagree on how many are in the pack.',
        'suggest' => 'Could be sold as singles.',
    ];

    /** What the pack links list says of a variant matched with more than 1 unit a sale (Items\Packs::LINK_FLAGS). */
    public const PACK_LINK_FLAG = [
        'pack_item_exists' => 'A pack item of this many singles exists: %s. Its stock is kept apart from the singles.',
        'item_is_pack' => 'Its item is a pack item itself: this sells packs of packs.',
    ];

    /** Stock › Repack (/ui/stock/repack). */
    public const REPACK = [
        'add' => 'Book a repack',
        'add_text' => 'Break sealed packs into singles, or make packs from singles. Choose the pack item, which way, and how many packs.',
        'warehouse' => 'Warehouse',
        'pack' => 'Pack item',
        'pack_choice' => '%s %s = %s x %s %s',
        'direction' => 'Which way',
        'packs' => 'How many packs',
        'note' => 'Note (optional)',
        'book' => 'Book the repack',
        'book_does' => 'The stock changes at once on both items, by the same goods. A mistake is put right by cancelling the record.',
        'no_packs' => 'No pack item is defined yet.',
        'no_packs_link' => 'Define one on Products › Multipacks',
        'record' => 'Repack',
        'status' => 'State',
        'what' => 'What',
        'where' => 'Where',
        'made_by' => 'Made by',
        'line_break' => '%s packs of %s into %s singles of %s',
        'line_make' => '%s singles of %s into %s packs of %s',
        'none' => 'No repack yet.',
        'none_text' => 'Book one above when packs are broken or made.',
        'none_filter' => 'No repack fits this search.',
        'search' => 'Repack number or CW number',
        'state' => 'Show',
        'any_state' => 'Every state',
        'clear' => 'Clear the search',
        'done_posted' => '%s is booked.',
        'done_waiting' => 'The repack waits for a reviewer\'s OK: nothing is booked until then.',
        'done_other' => 'The repack is saved as a draft.',
        'open' => 'Open it',
        'final' => 'Make it final',
        'stop' => 'Stop it',
        'stop_reason' => 'Why (a few words)',
        'take_back' => 'Take the OK request back',
        // The board (docs/decisions.md W8): the column of a row's own steps, and the last row of the Draft group.
        'actions' => 'What you can do',
        'add_row' => '+ Book a repack',
        'cancel_how' => 'To cancel a final repack, open it and use the cancel box: a new record puts everything back.',
        'limit' => 'The newest %s are shown: search to find older ones.',
        'cancels' => 'Cancels %s',
        'look_only' => 'You can look; the stock controllers and the warehouse book repacks.',
    ];

    /** Which way a repack goes (repack.direction). */
    public const REPACK_DIRECTION = [
        'break' => 'Break packs into singles',
        'make' => 'Make packs from singles',
    ];

    // ---- end of pack B's groups
    // ==================================================================================================================
    // ------------------------------------------------------------------------------------------------------------------
    // --- Pack C (IM7, docs/decisions.md PC1-PC17): Purchasing › Invoices and Purchasing › Returns.

    /** The supplier invoice and credit note pages: shared words. */
    public const INVOICES = [
        // A due date passed with money owed (PI_List, DC21).
        'late_one' => '1 day late',
        'late_many' => '%s days late',
        'search' => 'Number, their number or supplier',
        'search_delivery' => 'Delivery number, their invoice number or supplier',
        'supplier' => 'Supplier',
        'any_supplier' => 'Every supplier',
        'match' => 'Match',
        'any_match' => 'Every match',
        'record' => 'Record',
        'credits' => 'Reduces the invoice',
        'on_account' => 'No invoice (a credit on account)',
        'debit_note' => 'Answers our return',
        'no_return' => 'No return',
        'reversal' => 'Cancellation record',
        'posted' => 'Final',
        'lines_off' => 'Lines off',
        'difference' => 'Charged over',
        'accepted_by' => 'Accepted by',
        'net' => 'Total without VAT',
        'net_hint' => 'Exactly as the paper says it.',
        'vat' => 'VAT',
        'vat_hint' => 'Exactly as the paper says it: the system never works VAT out.',
        'gross_hint' => 'Optional: when typed, it must be the two above added up.',
        'credited' => 'Credited by credit notes',
        'owed' => 'Owed now',
        'open_invoice' => 'The invoice it reduces',
        'open_return' => 'The return it answers',
        'rules_now' => 'Within the tolerance: a price up to %s%% or %s off a line, %s%% more units than received, the total up to %s a line off.',
        // --- Pack C follow-up (PC19, the owner's decision of 15 Oct 2026): the invoice's price is the right price.
        'rules_no_price' => 'Prices are not checked: the price on the invoice is used.',
        'rules_now_units' => 'Within the tolerance: %s%% more units than received, the total up to %s a line off.',
        'price_info_more' => 'Price differs from the order: %s more. The invoice price is used.',
        'price_info_less' => 'Price differs from the order: %s less. The invoice price is used.',
        'price_info_more_delivery' => 'Price differs from the delivery: %s more. The invoice price is used.',
        'price_info_less_delivery' => 'Price differs from the delivery: %s less. The invoice price is used.',
        'rules_link' => 'Change the tolerances',
        'show_to_check' => 'Show the invoices to check',
        'show_accepted' => 'Show the invoices whose differences were accepted',
        'recheck' => 'Check these again',
        'recheck_hint' => 'After a tolerance changed: works every listed invoice out again with the tolerances now.',
        'none_to_match' => 'Every final invoice matches.',
        'none_to_match_text' => 'An invoice that does not match its order or delivery shows here.',
        'none_accepted' => 'No invoice has accepted differences.',
        'none_waiting' => 'No delivery waits for its invoice.',
        'none_waiting_text' => 'Every delivery booked in is invoiced.',
        'waiting_total' => 'Waiting to be invoiced: %s at the deliveries\' prices.',
        'delivery' => 'Delivery',
        'arrived' => 'Arrived',
        'units_left' => 'Units to invoice',
        'value_left' => 'Worth',
        'book_invoice' => 'Book its invoice',
        'problems' => 'What stops it from being final',
        'match_title' => 'How it matches',
        'match_text' => 'Each goods line against its order and its delivery, as it is now.',
        'match_preview' => 'Each goods line against its order and its delivery, if it were made final now.',
        'match_off' => '%s lines are outside the tolerance: %s charged over what was ordered and received.',
        'total_rounding' => 'The lines differ from the stated total by %s (rounding, within the tolerance).',
        'accepted_line' => 'Differences accepted by %s on %s: %s',
        'accept_title' => 'Accept the differences',
        'accept_text' => 'Accept when the supplier is right (a price rise agreed, a delivery booked short by mistake). Otherwise ask the supplier for a credit note. If the invoice changes again, it needs a person again.',
        'accept_why' => 'Why they are accepted',
        'accept_button' => 'Accept the differences',
        'lines' => 'Lines',
        'no_lines' => 'No lines yet. Add a delivery, an item or a charge below.',
        'line' => 'Line',
        'line_kind' => 'Kind',
        'packs' => 'Packs',
        'pack_price' => 'Price of a pack in £',
        'unit_price' => 'Price of a unit in £ (optional)',
        'units' => 'Units',
        'amount' => 'Amount without VAT',
        'description' => 'What it is for',
        'for' => 'Bills',
        'for_delivery' => '%s line %s',
        'for_order' => 'Order %s line %s',
        'credits_line' => 'Credits line %s',
        'lines_add_up' => 'The lines add up to %s without VAT.',
        'add_title' => 'Add lines',
        'add_delivery' => 'A delivery of this supplier still to invoice',
        'add_delivery_button' => 'Add its lines',
        'no_deliveries' => 'This supplier has no delivery left to invoice.',
        'add_order' => 'An order (the goods have not come yet)',
        'add_order_button' => 'Add its lines',
        'add_order_hint' => 'Lines of an order without its delivery do not match until the goods are booked in: use the delivery when you can.',
        'credit_line' => 'Line of the invoice it credits',
        'credit_line_choice' => 'Line %s: %s (%s units left to credit)',
        'credit_needs_invoice' => 'Choose the invoice it reduces in the details below to credit its lines.',
        'delivery_choice' => '%s of %s: %s units to invoice',
        'stop_text' => 'A stopped draft is kept, never deleted. Its number is free again.',
        'credit_notes' => 'Credit notes',
        'no_credit_notes' => 'No credit note reduces this invoice.',
        'book_credit' => 'Book a credit note for this invoice',
        'events_title' => 'For the stock value',
        'events_text' => 'What this paper changes in the value of stock already booked in. It is kept for the stock value, which comes later: nothing is valued yet.',
        'event_item' => 'Product',
        'event_kind' => 'What',
        'event_basis' => 'How it was worked out',
        'billed' => '%s billed for %s',
        'there' => '%s there to invoice',
        'nothing_there' => 'no delivery',
        'no_ref' => 'no price to compare',
        'ref_order' => 'ordered at %s a unit',
        'ref_delivery' => 'delivered at %s a unit',
        'credited_units' => '%s units credited',
        // A delivery's page (Purchasing › Goods in).
        'receipt_invoices' => 'Its supplier invoice',
        'receipt_none' => 'No supplier invoice bills this delivery yet.',
        'receipt_arrival' => 'It was received against the supplier invoice', // + the invoice (Goods in › Arriving, or booked as received; pack J)
        // An invoice a final return (debit note) claims against: on To match and on its page.
        'claimed_on' => 'Claimed from the supplier on %s (%s): waiting for their credit note.',
        'claimed_part' => 'Claimed from the supplier on %s (%s): part of it credited so far.',
        'claimed_credited' => 'Claimed from the supplier on %s (%s): credited.',
        'receipt_left' => '%s items of it are still to invoice.',
        // The board (the owner's approved design, 29 Oct 2026; docs/decisions.md PV18): the groups, the status, the match as a soft tag, Show
        'group_look' => 'Needs a look',
        'group_draft' => 'Draft',
        'group_final' => 'Final',
        'group_cancelled' => 'Cancelled',
        // The invoices' groups as the approved PurchaseInvoices.dc.html names them (RD-B2): a draft is matched when it is made final.
        'group_draft_inv' => 'To match',
        'group_final_inv' => 'Matched',
        'owed_line' => '%s still owed', // under a total a credit note reduced (RD-B2)
        // CW-1153 (docs/decisions.md VB7): a bill whose goods are all a shop's own items
        'own_bill' => '%s\'s own bill: not ours to pay',
        'own_bill_label' => 'Whose bill',
        'needs_look' => 'Needs a look',
        'tag_matches' => 'Matches',
        'tag_diff_one' => '%s difference',
        'tag_diff_many' => '%s differences',
        'tag_accepted' => 'Accepted',
        'tag_unchecked' => 'Not checked yet',
        'show_open' => 'Open',
        'show_all' => 'All',
        'show_cancelled' => 'Cancelled',
        'no_number_yet' => 'No number yet',
        // The To match, Not invoiced yet and Timed boards (docs/decisions.md W9.8): the Show menu, their groups and status cells.
        'show_to_check_short' => 'To check',
        'show_accepted_short' => 'Differences accepted',
        'group_not_invoiced' => 'Waiting for an invoice',
        'not_invoiced_cell' => 'Not invoiced',
        // CW-1152 (NI8): an invoice whose goods would come in while deliveries of the same products wait for their invoice
        'separate_tick' => 'This is a separate delivery (not the deliveries named above)',
        'separate_reason' => 'Why (for example: a second delivery came on Friday)',
        'separate_save' => 'Confirm',
        'invoice_to_come' => 'Invoice still to come', // CW-1152 (NI4): a delivery booked in with no supplier invoice number
        'deliveries_one' => '1 delivery',
        'deliveries_many' => '%s deliveries',
    ];

    /** Words that differ between an invoice and a credit note (SupplierInvoices kinds). */
    public const INVOICE_KIND = [
        'invoice' => [
            'tab' => 'Purchase invoices', // the approved PurchaseInvoices.dc.html (RD-B2)
            'one' => 'Supplier invoice',
            'number' => 'Their invoice number',
            'date' => 'Date on the invoice',
            'gross' => 'Total to pay',
            'start' => 'Book an invoice by hand',
            'start_text' => 'For an invoice that came with a delivery, use "Not invoiced yet": it fills the lines for you.',
            'start_button' => 'Start the invoice',
            'none' => 'No supplier invoice yet.',
            'none_text' => 'Book the first from "Not invoiced yet".',
            'how' => ['Open "Not invoiced yet" and press "Book its invoice" on the delivery: its number, date, copy and lines come with it.',
                'Check the lines against the paper. Several deliveries on one invoice: add each. Freight, duty: add a line.',
                'Type the total without VAT and the VAT exactly as the paper says, then make it final.',
                'The invoice is checked against the order and the delivery. One that does not match goes to "To match".'],
            'details' => 'The invoice\'s number, date and totals',
            'post_title' => 'Make it final',
            'post_does' => 'It is checked against the order and the delivery: if it does not match, it shows on "To match". It moves no stock.',
            'post_button' => 'Make the invoice final',
            'cancel_text' => 'A final invoice is never changed or deleted. Cancelling it makes a cancellation record; its number is free again. An invoice with a credit note is cancelled after its credit note.',
            'group_one' => '1 invoice',
            'group_many' => '%s invoices',
            'col' => 'Invoice',
            // The board's Draft group ends with it (docs/decisions.md W9.7): the new invoice's page (PI_ONE's words).
            'add_row' => self::PI_ONE['add_row'],
        ],
        'credit_note' => [
            'tab' => 'Credit notes',
            'one' => 'Credit note',
            'number' => 'Their credit note number',
            'date' => 'Date on the credit note',
            'gross' => 'Total credited',
            'start' => 'Book a credit note by hand',
            'start_text' => 'For a credit note that answers one of our returns, open the return and press "Book the supplier\'s credit note".',
            'start_button' => 'Start the credit note',
            'none' => 'No credit note yet.',
            'none_text' => 'Book one from a return, or from the invoice it reduces.',
            'how' => ['Open the return it answers and press "Book the supplier\'s credit note", or open the invoice it reduces.',
                'Credit the units of each invoice line it covers; add duty or other lines for the rest.',
                'Type the total without VAT and the VAT exactly as the paper says, then make it final.',
                'It lowers what is owed on the invoice, and a line credited is billed less.'],
            'details' => 'The credit note\'s number, date and totals',
            'post_title' => 'Make it final',
            'post_does' => 'It lowers what is owed on the invoice it reduces, and the invoice is checked again.',
            'post_button' => 'Make the credit note final',
            'cancel_text' => 'A final credit note is never changed or deleted. Cancelling it makes a cancellation record; what it took off the invoice comes back.',
            'group_one' => '1 credit note',
            'group_many' => '%s credit notes',
            'col' => 'Credit note',
            // The board's Draft group ends with it (docs/decisions.md W9.7): it opens the "Book a credit note by hand" drawer.
            'add_row' => '+ New credit note',
        ],
    ];

    /** sinv_line.kind */
    public const INVOICE_LINE = [
        'goods' => 'Goods',
        'freight' => 'Freight',
        'duty' => 'Duty',
        'service' => 'Service',
        'other' => 'Other',
    ];

    /** supplier_invoice.match_state: how a posted invoice matches its orders and deliveries. */
    public const MATCH_STATE = [
        'matched' => 'Matched',
        'within_tolerance' => 'Within the tolerance',
        'needs_review' => 'Needs review',
        'accepted' => 'Differences accepted',
    ];

    /** One goods line's match. */
    public const MATCH_LINE = [
        'matched' => 'Matched',
        'within' => 'Within the tolerance',
        'off' => 'Off',
    ];

    /**
     * CW-917 (0060; docs/decisions.md EC14): the copies of ERPNext purchase invoices: the badge on a copy (the list and its page), Purchases ›
     * Supplier invoices › From ERPNext, and the job's last run.
     */
    public const ERP_COPY = [
        'badge' => 'From ERPNext: stock already booked',
        'badge_help' => 'A copy of an ERPNext purchase invoice. CW keeps it for the supplier and the prices. Its stock came through the shop already, '
            . 'so it adds no stock and does not change the cost. It is changed or cancelled in ERPNext, and CW follows.',
        'badge_credit' => 'From ERPNext: a copy of a debit note',
        'erp_name' => 'ERPNext number',
        'off' => 'Copying from ERPNext is off. Nothing is read from ERPNext until it is switched on in Settings.',
        'on' => 'Copying from ERPNext is on. CW reads ERPNext every half hour.',
        'last_run' => 'Last run %s: %s read, %s copied, %s waiting.',
        'last_failed' => 'The last run, %s, could not finish. The next run tries again from the same point.',
        'no_run' => 'No run yet.',
        'group_one' => '1 invoice',
        'group_many' => '%s invoices',
        'col_invoice' => 'ERPNext invoice',
        'col_supplier' => 'Supplier',
        'col_state' => 'State',
        'col_date' => 'Date',
        'col_total' => 'Total',
        'debit_note' => 'Debit note against %s',
        'copy' => 'Copy %s',
        'row' => 'Row %s',
        'none' => 'Nothing waits.',
        'none_text' => 'Every ERPNext invoice read so far was copied, or was not for CW.',
        'none_other' => 'None yet.',
        'none_other_text' => 'Nothing to show here yet.',
        'show_waiting' => 'Waiting',
        'show_copied' => 'Copied',
        'show_reversed' => 'Cancelled in ERPNext',
        'show_skipped' => 'Not copied',
    ];

    /** Why an ERPNext purchase invoice waits (tried again on every run) or was not copied (Invoices\ErpInvoiceCopy::PROBLEMS). */
    public const ERP_COPY_WHY = [
        'unknown_supplier' => 'CW does not know its supplier. Make the supplier in CW with its ERPNext name, or switch on making suppliers.',
        'no_item' => 'A row\'s product is not linked to a CW product. Match the website product, or link the ERPNext item.',
        'fractional_qty' => 'A row\'s quantity is not a whole number of CW units.',
        'units_differ' => 'A row\'s units differ from what the shop booked. Check the pack size in ERPNext.',
        'bad_price' => 'A row has a price below zero.',
        'taxes_unclear' => 'Its taxes are not clear: the VAT and the charges do not add up to its total.',
        'duplicate_number' => 'The supplier\'s invoice number is already on another invoice in CW.',
        'original_waiting' => 'It is a debit note, and the invoice it returns against is not copied yet.',
        'original_missing' => 'It is a debit note, and CW cannot find the invoice it returns against.',
        'return_unmatched' => 'It is a debit note, and a row does not match a row of the invoice it returns against.',
        'return_without_invoice' => 'It is a debit note that names no invoice.',
        'refused' => 'CW could not save the copy.',
        'before_start' => 'Dated before the date copying starts.',
        'other_company' => 'Another company\'s invoice.',
        'cancelled_before_copy' => 'Cancelled in ERPNext before it was copied.',
        'original_skipped' => 'It is a debit note against an invoice that is not copied.',
    ];

    /** erp_pi.state (CW-917, EC14). */
    public const ERP_COPY_STATE = ['waiting' => 'Waiting', 'copied' => 'Copied', 'reversed' => 'Cancelled in ERPNext', 'skipped' => 'Not copied'];

    // ---- 0063: Settings › APIs (docs/decisions.md AK1-AK12): the keys of the APIs CW calls. Never the key or the secret on a screen. ----

    /** The page and its ERPNext card. */
    public const APIS = [
        'title' => 'APIs',
        'erp_title' => 'ERPNext (read only)',
        'erp_what' => 'CW reads the purchase invoices in ERPNext with its own ERPNext user, which may only read. It keeps a copy of each under '
            . 'Supplier invoices (From ERPNext). Make that user in ERPNext, then type its address, API key and API secret here and press Save.',
        'in_use' => 'In use',
        'use_saved' => 'The key saved on this page',
        'use_env' => 'A key set on the server. No key is saved on this page.',
        'use_none' => 'None yet. Copying from ERPNext cannot run until a key is saved here.',
        'address' => 'ERPNext address',
        'address_hint' => 'https:// and the ERPNext name only, for example https://vpg-erp.floverfy.com',
        'key' => 'API key',
        'key_hint_new' => 'In ERPNext: the user\'s page, API Access, Generate Keys.',
        'key_hint_saved' => 'Leave it empty to keep the saved key.',
        'secret' => 'API secret',
        'secret_hint_new' => 'ERPNext shows it once, when the keys are made. CW never shows it.',
        'secret_hint_saved' => 'Leave it empty to keep the saved secret. CW never shows it.',
        'saved_by' => 'Saved by %s on %s',
        'removed_by' => 'Removed by %s on %s',
        'last_change' => 'Last change',
        'key_ends' => 'Key ends …%s',
        'secret_saved' => 'Secret: saved (hidden)',
        'key_label' => 'Key',
        'secret_label' => 'Secret',
        'save' => 'Save',
        'change_title' => 'Save a key',
        'check' => 'Check the connection',
        'check_text' => 'CW asks ERPNext for one purchase invoice with the key in use. Nothing is changed in ERPNext.',
        'remove' => 'Remove',
        'remove_title' => 'Remove the saved key',
        'remove_what' => 'This removes the saved address, key and secret from CW. Copying from ERPNext then uses a key set on the server if there '
            . 'is one; if not, it stops until a key is saved again. Nothing is changed in ERPNext.',
        'remove_confirm' => 'Yes, remove the saved key',
        'remove_button' => 'Remove the key',
        'copy_label' => 'Copying from ERPNext',
        'copy_on' => 'On: CW reads ERPNext every half hour.',
        'copy_off' => 'Off: nothing is read from ERPNext. Saving a key here does not switch it on.',
        'copy_setting' => 'Switch it on or off',
        'someone' => 'someone',
        'retype' => 'Type the API key and the API secret again: they are never kept on a page that was not saved.',
        'look_only' => 'You can look; Admins and Reviewers change API keys.',
    ];

    /** What a save or a removal says afterwards (only these: a notice never comes from the URL as text). */
    public const APIS_NOTICE = [
        'saved' => 'Saved. Press "Check the connection" to see that ERPNext answers.',
        'unchanged' => 'Nothing changed: the address is the same and no new key or secret was typed.',
        'removed' => 'Removed. The saved address, key and secret are gone.',
    ];

    /** How "Check the connection" ended (Admin\ApiCredentials::OUTCOMES, and `other` without its code); drawn done for ok, blocked otherwise. */
    public const APIS_CHECK = [
        'ok' => 'Connected. ERPNext answered, and this user can read purchase invoices.',
        'wrong_key' => 'ERPNext answered, but the API key or the API secret is wrong. Make new keys in ERPNext and save them here.',
        'not_allowed' => 'The key works, but this ERPNext user may not read purchase invoices. In ERPNext, let its role read Purchase Invoice.',
        'unreachable' => 'CW could not reach this address. Check the address, or try again in a few minutes.',
        'not_public' => 'CW did not call this address: it does not lead to a server on the internet. Type the ERPNext address the shop uses.',
        'other' => 'The address answered, but not as ERPNext does (code %s). Check the address.',
        'other_no_code' => 'The address answered, but not as ERPNext does. Check the address.',
        'nothing' => 'There is no key to check. Save the address, the key and the secret first.',
        'cannot_open' => 'The saved key cannot be opened on this server any more. Type the key and the secret again, and save.',
        'bad_setup' => 'The key set on the server is not written correctly. Save the key on this page instead.',
        'host_not_allowed' => 'CW did not call the saved address: it is not the ERPNext address CW trusts. Save the key again with the shop\'s ERPNext address.',
    ];

    /** Why a save or a removal was refused (Admin\ApiCredentials' codes); each says that nothing was saved. */
    public const APIS_ERROR = [
        'api_bad_url' => 'Nothing was saved: the address must be https:// and the ERPNext name only, for example https://vpg-erp.floverfy.com.',
        'api_bad_key' => 'Nothing was saved: the API key is 6 to 64 letters and digits. Copy it again from ERPNext.',
        'api_bad_secret' => 'Nothing was saved: the API secret is 6 to 64 letters and digits. Copy it again from ERPNext.',
        'api_need_key' => 'Nothing was saved: type the API key. No key is saved yet, so the key and the secret are both needed.',
        'api_need_secret' => 'Nothing was saved: type the API secret. No key is saved yet, so the key and the secret are both needed.',
        'api_cannot_open' => 'Nothing was saved: the saved key cannot be opened on this server any more. Type the key and the secret again.',
        'api_host_not_allowed' => 'Nothing was saved: CW only calls the shop\'s ERPNext address (https://vpg-erp.floverfy.com). Another address is added '
            . 'on the server by ' . self::ASK . '.',
        'api_new_address' => 'Nothing was saved: the address changed, so type the API key and the API secret again. A saved key is never sent to '
            . 'another address.',
        'api_changed' => 'Nothing was saved: %s saved or removed this key on %s, after this page was opened. Look at it now, then try again.',
        'api_confirm' => 'Nothing was removed: tick "Yes, remove the saved key" first.',
        'saved_twice' => 'This form was sent already. Type the key and the secret again and press Save if you still want to change them.',
        'bad_version' => 'Nothing was saved: this form is old. Open the page again and try again.',
    ];

    /** Why a line does not match (InvoiceMath::WHY). */
    public const MATCH_WHY = [
        'no_delivery' => 'No delivery: nothing booked in to bill.',
        'delivery_reversed' => 'Its delivery was cancelled.',
        'qty_over' => 'Bills more units than are there to invoice.',
        'price_over' => 'Dearer than ordered.',
        'price_under' => 'Cheaper than ordered.',
        // CW-917 (EC9): a row of a copy of an ERPNext invoice the shop has not booked in CW.
        'not_booked' => 'Not booked in CW yet: the shop has not sent this stock.',
    ];

    /** invoice_value_event.kind */
    public const VALUE_EVENT = [
        'price_difference' => 'Price differs from the delivery',
        'freight' => 'Freight',
        'duty' => 'Duty',
        'credit' => 'Credited',
    ];

    /** invoice_value_event.basis */
    public const VALUE_BASIS = [
        'delivery_cost' => 'Against the delivery\'s price',
        'value' => 'Shared by value',
        'ml' => 'Shared by liquid',
        'line' => 'The line itself',
    ];

    /** What the supplier's credit notes did to a return's claim. */
    public const CREDIT_STATE = [
        'open' => 'Not credited yet',
        'part' => 'Part credited',
        'credited' => 'Credited',
    ];

    /** The roles of a file kept with an invoice, a credit note or a return. */
    public const INVOICE_FILE = [
        'supplier_invoice' => 'The supplier\'s paper (PDF or photo)',
        'delivery_note' => 'Delivery note',
        'photo' => 'Photo',
        'evidence' => 'Other evidence',
    ];

    /** After a change of an invoice or a credit note. */
    public const INVOICE_NOTICE = [
        'created' => 'Started. Add its lines, type the totals, then make it final.',
        'from_receipt' => 'Started from the delivery: check the lines against the paper, type the total without VAT and the VAT, then make it final.',
        // Pack J (PJ6, PJ10)
        'receiving_saved' => 'Saved: how its goods come in.',
        'separate_saved' => 'Saved: its goods are a separate delivery.', // CW-1152 (NI8)
        'timed' => 'The time is set: it becomes final by itself then.',
        'untimed' => 'The time is taken off: it stays a draft.',
        'number_taken' => 'Started from the delivery. Its invoice number is already on %s: type this invoice\'s own number.',
        'from_return' => 'Started from the return: type the supplier\'s credit note number, date and totals, then make it final.',
        'header' => 'Saved.',
        'lines' => 'Lines saved.',
        'delivery_added' => 'The delivery\'s lines were added.',
        'order_added' => 'The order\'s lines were added.',
        'item_added' => 'Added.',
        'charge_added' => 'Added.',
        'credit_added' => 'Added.',
        'posted' => 'Done: %s is final.',
        'reversed' => 'Cancelled by %s.',
        'submitted' => 'Sent to a reviewer: it is final when they say OK.',
        'cancelled' => 'Stopped. It is kept, and its number is free again.',
        'withdrawn' => 'Taken back: it is a draft again.',
        'file' => 'File kept.',
        'file_again' => 'This file was already kept with it.',
        'accepted' => 'Accepted. The invoice leaves the "To match" list.',
        'rechecked' => 'Checked again: %s changed.',
        // The invoice on one page (docs/decisions.md PV)
        'saved' => 'Saved as a draft.',
        'removed' => 'Line removed.',
        'supplier_added' => 'Supplier added and chosen. It is a draft supplier until a reviewer approves it.',
        'supplier_changed' => 'Saved: the supplier is changed. The lines stayed; their prices are the new supplier\'s where it has them.', // KG30
    ];

    /** A refused change of an invoice or a credit note, by error code (a code without words keeps the service's sentence). */
    public const INVOICE_ERROR = [
        'separate_not_ticked' => 'Tick "This is a separate delivery" to confirm it, and say why.', // CW-1152 (NI8)
        'on_line' => 'Line %s: %s',
        // CW-917 (EC7, EC8): the copies of ERPNext purchase invoices.
        'erp_copy' => 'This is a copy of an ERPNext invoice. Change or cancel it in ERPNext, and CW follows. Nothing was saved.',
        'credits_copy' => 'That invoice is a copy of an ERPNext invoice. Its credits are made in ERPNext, and CW copies them. Nothing was saved.',
        'copy_moves_stock' => 'A copy of an ERPNext invoice never moves stock. Nothing was saved.',
        'system_job_only' => 'Only CW itself makes copies of ERPNext invoices. Nothing was saved.',
        'supplier_required' => 'Choose the supplier.',
        // The invoice on one page (docs/decisions.md PV)
        'need_supplier' => 'Choose the supplier first. Nothing was saved.',
        'need_product' => 'Scan or choose an item first. Nothing was saved.',
        'need_source' => 'Choose a delivery or an order first. Nothing was saved.',
        'due_before_date' => 'The due date is before the invoice date: check both on the paper.',
        'unknown_supplier_item' => 'That pack is not one of this supplier\'s: choose the item again.',
        'bad_qty' => 'The quantity is a whole number above 0. Nothing was saved.',
        'scan_pending' => 'The item box still holds "%s": press Add, or clear it, then save again. Nothing was saved.',
        'bad_date' => 'A date is not a real date: check it on the paper. Nothing was saved.',
        'delivery_not_posted' => 'That delivery is not booked in (or was cancelled).',
        'return_not_posted' => 'Only a final return gets a credit note.',
        'order_not_posted' => 'That order is not confirmed.',
        'bad_packs' => 'Packs are a whole number above 0.',
        'bad_units' => 'Units are a whole number above 0.',
        'credit_line_mismatch' => 'That line of the invoice cannot be credited here: it is another item or another delivery.',
        'credit_left' => 'Not that many: %s units are left to credit on that line.',
        'duplicate_invoice' => 'The supplier\'s number %s is already booked as %s. A supplier\'s paper is booked once: cancel the other one first if it was keyed by mistake.',
        'accept_note' => 'Say in a few words why the differences are accepted.',
        'invoice_number_required' => 'Type the supplier\'s number from the paper.',
        'invoice_date_required' => 'Type the date on the paper.',
        'invoice_date_future' => 'The date on the paper is after today: check it.',
        'totals_required' => 'Type the total without VAT and the VAT exactly as the paper says them.',
        'credited_invoice_not_posted' => 'The invoice it reduces must be a final invoice of the same supplier.',
        'debit_note_not_posted' => 'The return it answers must be a final return to the same supplier.',
        'credited_invoice_required' => 'Choose the invoice it reduces before crediting its lines.',
        'credit_line_required' => 'Goods on a credit note credit a line of the invoice it reduces: use an "other" line for anything else.',
        'bad_cost' => 'A price is in pounds, not below 0, with at most 6 decimals.',
        'invoice_line_missing' => 'A line lost its details: save the lines again.',
        'bad_invoice_line' => 'A line is not complete: goods need packs and a price, other lines an amount.',
        'delivery_other_supplier' => 'That delivery is another supplier\'s.',
        'delivery_line_mismatch' => 'That delivery line is another item.',
        'order_other_supplier' => 'That order is another supplier\'s.',
        'order_line_mismatch' => 'That order line is another item.',
        'has_credit_notes' => 'This invoice has a final credit note: cancel the credit note first, then the invoice.',
        'has_credit_lines' => 'Remove the lines that credit the invoice first, then choose another invoice.',
        'gross_mismatch' => 'The total to pay must be the total without VAT and the VAT added up: check the three figures on the paper.',
        'nothing_to_invoice' => 'Everything of it is invoiced already (or went back to the supplier).',
        'not_an_invoice' => 'This is not a supplier invoice or credit note.',
        'own_invoice' => 'You made this invoice final: another person accepts its differences.',
        'not_needs_review' => 'This invoice does not need review now: nothing to accept.',
        'match_changed' => 'The figures changed since this form was opened. Check the figures shown now before accepting the differences.',
        'bad_amount' => 'An amount is in pounds with at most 2 decimals.',
        'bad_price' => 'A price is in pounds with at most 4 decimals.',
        'bad_line' => 'A line is not complete: check its numbers.',
        'too_many_lines' => 'Too many lines for one paper.',
        'total_negative' => 'The lines add up to less than £0.',
        'reason_required' => 'Say why the goods go back.',
        'reason_direction' => 'That reason puts stock up: a return takes it down.',
        'bad_return_line' => 'A line is not complete: goods need units and a price, a claim an amount above £0 and what it is for.',
        'return_line_missing' => 'A line lost its details: save the lines again.',
        'warehouse_required' => 'Say which warehouse the goods leave.',
        'warehouse_not_ours' => 'A return leaves one of our own warehouses that is switched on.',
        'not_own_stock' => 'That warehouse holds another account\'s stock: only our own goes back to our supplier.',
        'price_required' => 'Say the price per unit claimed back.',
        'invoice_not_posted' => 'The invoice must be a final invoice of the same supplier.',
        'nothing_to_return' => 'That delivery put nothing aside that has not gone back already.',
        'not_a_return' => 'This is not a return to a supplier.',
    ];

    /** The returns pages. */
    public const RETURNS = [
        'how' => ['Damaged or unstamped goods of a delivery: use "Return what a delivery put aside". Other goods: start a return by hand.',
            'Check the units, where they leave from, the price claimed and the duty paid on them (a retailer cannot reclaim duty on damaged stock).',
            'Make it final: the goods leave the stock, and the return is our claim (a debit note).',
            'When the supplier\'s credit note comes, book it from the return: it lowers what is owed.'],
        // The eyebrow's tag of a claim without goods (its intro said so until DC1): nothing leaves the stock.
        'claim_tag' => 'A claim: no goods go back',
        'quick_title' => 'Return what a delivery put aside',
        'quick_text' => 'Its damaged, wrong and over units, and its unstamped ones, at the delivery\'s price.',
        'quick_button' => 'Start the return',
        'start' => 'Start a return by hand',
        'start_text' => 'Choose the supplier, where the goods leave from and why they go back.',
        'start_button' => 'Start the return',
        'delivery_choice' => '%s of %s: %s units put aside',
        'from' => 'Leaves from',
        'return_warehouse' => 'The return\'s warehouse',
        'reason' => 'Why it goes back',
        'reason_of_return' => 'The return\'s reason',
        'ref' => 'Their return or collection reference',
        'date' => 'Date it went back',
        'delivery' => 'The delivery it came with',
        'no_delivery' => 'No delivery',
        'invoice' => 'The invoice it is about',
        'no_invoice' => 'No invoice',
        'claim' => 'Claimed back',
        'credited' => 'Credited',
        'none' => 'No return yet.',
        'none_text' => 'A return takes goods out of the stock and claims a credit from the supplier.',
        'is_debit_note' => 'Once final, this return is our debit note: what it claims is its lines\' amounts without VAT.',
        'lines' => 'What goes back',
        'no_lines' => 'Nothing yet. Add an item or a claim below.',
        'price' => 'Price of a unit claimed in £',
        'duty' => 'Duty claimed in £',
        'price_hint' => 'Leave the price empty to take this supplier\'s last price, else the average cost so far.',
        'claim_total' => 'Claimed: %s without VAT.',
        'claim_amount' => 'Claim without goods, in £',
        'claim_for' => 'What it is for (short delivery, overcharge)',
        'claim_button' => 'Add the claim',
        'details' => 'The return\'s details',
        'post_title' => 'Make it final',
        'post_does' => 'The goods leave the stock now, from where each line says, and the claim is our debit note.',
        'post_does_claim' => 'Nothing leaves the stock: the claim is our debit note.',
        'post_button' => 'Make the return final',
        'no_credit_notes' => 'No credit note answers this return yet.',
        'book_credit' => 'Book the supplier\'s credit note',
        'cancel_text' => 'A final return is never changed or deleted. Cancelling it makes a cancellation record and the goods come back into stock.',
        // The board (docs/decisions.md W9.5): its groups, their counts, the Draft group's last row.
        'group_draft' => 'Draft',
        'group_waiting' => 'Waiting for an OK',
        'group_to_credit' => 'Final: credit to come',
        'group_credited' => 'Credited',
        'group_cancelled' => 'Cancelled',
        'group_one' => '1 return',
        'group_many' => '%s returns',
        'add_row' => '+ New return',
        // The record page and the draft's one-page form (docs/decisions.md W9.6).
        'figures' => 'This return in figures',
        'fig_units' => 'Units going back',
        'fig_lines' => 'Lines',
        'fig_claim' => 'Claimed back',
        'fig_credit' => 'Credit',
        'party' => 'Returned to',
        'credit_none' => 'Not yet',
    ];

    /** After a change of a return. */
    public const RETURN_NOTICE = [
        'claim_started' => 'The claim of what did not come is started: check it, then make it final (no stock moves).', // pack J
        'created' => 'Started. Add what goes back, then make it final.',
        'from_receipt' => 'Started from the delivery: check the units and the price claimed, choose why they go back, then make it final.',
        'header' => 'Saved.',
        'lines' => 'Lines saved.',
        'item_added' => 'Added.',
        'claim_added' => 'Added.',
        'posted' => 'Done: %s is final and the goods left the stock.',
        'posted_claim' => 'Done: %s is final: our claim (a debit note) is recorded. No stock moved.',
        'reversed' => 'Cancelled by %s: the goods are back in stock.',
        'reversed_claim' => 'Cancelled by %s: the claim is withdrawn.',
        'reversal_submitted' => 'The cancellation puts many goods back: it waits for a reviewer\'s OK.',
        'submitted' => 'Sent to a reviewer: it is final when they say OK.',
        'cancelled' => 'Stopped. It is kept, never deleted.',
        'withdrawn' => 'Taken back: it is a draft again.',
        'file' => 'File kept.',
        'file_again' => 'This file was already kept with it.',
    ];

    /** A refused change of a return (the rest: INVOICE_ERROR). */
    public const RETURN_ERROR = [
        'qty_positive' => 'Units are a whole number above 0.',
    ];

    // ==================================================================================================================
    // ---- Pack F: Approvals › From the stores, the relay and the alerts (docs/decisions.md PF1-PF14) -----------------

    /** A row of the stores' queues (QueueRules::STATUSES). */
    public const QUEUE_STATE = [
        'open' => 'Waiting',
        'resolved' => 'Done',
        'dismissed' => 'Closed',
    ];

    /** The words every queue page of Approvals › From the stores shares. */
    public const QUEUES = [
        'eyebrow' => 'from the stores', // LP_Queue's eyebrow after the section: "Approvals · from the stores" (DC18)
        'show' => 'Show',
        'all' => 'All',
        'filter' => 'Show these',
        'total_one' => 'One row.',
        'total_many' => '%s rows.',
        'more' => 'The first %s are shown. Answer these to see the rest.',
        'note' => 'Note: what you did, or why',
        'from' => 'From %s',
        'store_unknown' => 'a store',
        'someone' => 'someone',
        'received' => 'Arrived %s.',
        'closed' => '%s on %s by %s: %s',
        'closed_cw' => '%s on %s by the warehouse system.',
        'none_open' => 'Nothing is waiting here.',
        'none' => 'Nothing matches this filter.',
        'none_text' => 'Show what is waiting instead.',
        'show_open' => 'Show what is waiting',
    ];

    /** What a relayed ERPNext line is (relay_line kinds and goods-in suspense's movement types). */
    public const RELAY_KIND = [
        'goods_in' => 'Delivery',
        'supplier_return' => 'Return to a supplier',
        'erp_sale' => 'ERPNext sale',
        'erp_reconciliation' => 'ERPNext correction',
        'erp_mode' => 'ERPNext selling-mode change',
    ];

    /** Why a relayed line could not be placed (goods_in_suspense.reason). */
    public const RELAY_REASON = [
        'unknown_listing' => 'the store\'s variant is not known here yet',
        'unlinked_listing' => 'the store\'s variant is not matched to an item',
        'landing_page' => 'the store\'s variant is a landing page, not a product: book it on the item the customer got',
        'unknown_erp_item' => 'the ERPNext item is not known here',
        'unknown_sku' => 'the item is not known here',
    ];

    /** Approvals › From the stores › Lines to place. */
    public const SUSPENSE = [
        'title' => '%s: %s of "%s"',
        'no_description' => 'no description',
        'document' => 'ERPNext document %s, line %s.',
        'variant' => 'variant %s',
        'erp_item' => 'ERPNext item %s',
        'names' => 'The store named it: %s.',
        'why' => 'Why it waits: %s.',
        'none_open_text' => 'New lines arrive when a store sends an ERPNext document with a product the warehouse system cannot match.',
    ];

    /**
     * Approvals › From the stores › Lines to place as a board (docs/decisions.md LQ1-LQ8; the owner's OK of 29 Oct 2026): the groups, the
     * columns, the status cell, the item box (the order page's dropdown) and the row's menu. No help paragraphs.
     */
    public const LQ = [
        'goods_waiting' => 'Goods in waiting for an item',
        'corrections_waiting' => 'Corrections waiting for an item',
        'goods' => 'Goods in',
        'corrections' => 'Corrections',
        'count_one' => '1 line',
        'count_many' => '%s lines',
        'count_from' => '%s · %s',
        'col_what' => 'What came in',
        'col_status' => 'Status',
        'col_units' => 'Units',
        'col_set_to' => 'Set to',
        'col_item' => 'Item in CW',
        'col_each' => 'Units each',
        'col_note' => 'Note',
        'col_action' => 'Action',
        'where' => '%s · %s line %s · %s',
        'st_waiting' => 'Waiting',
        'st_correction' => 'Correction',
        'st_placed' => 'Placed',
        'st_sent' => 'Sent on',
        'st_closed' => 'Closed',
        'label' => '%s · %s',
        'item_code' => 'CW code, like CW-000123',
        'item_find' => 'Type a name or scan a barcode',
        'choices' => 'Matching items',
        'in_stock' => '%s in stock',
        'none' => 'No item has "%s" in it.',
        'loading' => 'Looking…',
        'failed' => 'The list could not be loaded. Type the CW code instead.',
        'choose' => 'Choose the item from the list, or type its CW code.',
        'change' => 'Change',
        'add_new' => '+ Add new item',
        'note_hint' => 'Why this item',
        'place' => 'Place',
        'to_corrections' => 'Send to corrections',
        'menu' => 'More for this line',
        'close_note' => 'Why it is closed',
        'close' => 'Close it, nothing to place',
    ];

    /** Approvals › From the stores › ERPNext corrections. */
    public const CORRECTIONS = [
        'title' => '"%s": ERPNext set %s',
        'set_at' => 'Set in ERPNext on %s, for %s.',
        'document' => 'ERPNext document %s.',
        'then' => 'At that moment the warehouse held %s on the shelf, %s of them for paid orders not sent yet.',
        'target_for_sale' => 'So the shelf figure ERPNext meant is %s: %s for sale and %s for paid orders.',
        'target_shelf' => 'So the shelf figure ERPNext meant is %s.',
        'will_add' => 'Confirming adds %s now.',
        'will_take' => 'Confirming takes %s off now.',
        'no_difference' => 'No difference: confirming books nothing.',
        'not_count' => 'This is not a count: the item keeps the date it was last counted.',
        'carried' => 'That counts %s from earlier ERPNext corrections of this item confirmed since.',
        'newer' => 'A newer ERPNext correction of this item was confirmed already, so this one is out of date. Close it.',
        'answer_legend' => 'Your answer',
        'confirm' => 'Confirm: set the stock to this figure',
        'dismiss' => 'Do not use it: close it',
        'none_open_text' => 'A correction arrives when someone sets a stock figure in ERPNext.',
    ];

    /**
     * "Confirm all ready" for ERPNext corrections (docs/decisions.md CA1-CA12; the approved boards ConfirmAll.dc.html, ConfirmAllCheck.dc.html,
     * ConfirmAllDone.dc.html of 31 Oct 2026): Approvals' two groups and each row's line, the header's button, the board's "The list is split in
     * two", the check page (it saves nothing) and the done page. A reason of Needs a look: `why_<code>` on a row, `rule_<code>` in the list.
     */
    public const CONFIRM_ALL = [
        // Approvals with Show = ERPNext corrections
        'ready' => 'Ready to confirm',
        'look' => 'Needs a look',
        'go' => 'Confirm all ready (%s)',
        'ready_adds' => 'ERPNext set %s · adds %s',
        'ready_takes' => 'ERPNext set %s · takes off %s',
        'ready_same' => 'ERPNext set %s · no difference',
        // Why one needs a look (a row's line), in the order they are checked (Corrections::NOT_READY)
        'why_counted' => 'Counted on the shelf after ERPNext set it',
        'why_newer' => 'A newer ERPNext correction of the item was confirmed already',
        'why_big' => 'Big change: %s (over %s units)',
        'why_below_zero' => 'The item would go below zero',
        'why_variants' => 'Sold as %s variants: ERPNext set only one',
        'why_fixed' => 'Made before the one-time stock fix of %s for an item the fix set',
        // ... and why one of the press was left (the done page)
        'why_changed' => 'Changed while Confirm all ran: answer it on its own',
        'why_not_reached' => 'Not reached: run it again',
        'why_not_reached_or_elsewhere' => 'Not reached, or answered elsewhere: open it to see',
        // The board's "The list is split in two" (the right of the list until a row is opened)
        'how' => 'How Confirm all decides',
        'split' => 'The list is split in two',
        'ready_is' => 'ERPNext\'s figure can be taken as it is. "Confirm all ready" confirms only these, the same way as one by one.',
        'look_is' => 'Confirm all leaves these for a person. Each says why:',
        'rule_counted' => 'Counted on the shelf after ERPNext set it (the count wins)',
        'rule_newer' => 'A newer ERPNext correction of the item was confirmed already',
        'rule_big' => 'Big change: over %s units up or down',
        'rule_below_zero' => 'The item would go below zero',
        'rule_variants' => 'Sold as 2 or more variants: ERPNext set only one of them',
        'rule_fixed' => 'Made before a one-time stock fix for an item the fix set',
        'one_by_one' => 'Open any row to answer it one by one, as today.',
        // The check page (GET: nothing is saved)
        'eyebrow' => 'Approvals · ERPNext corrections',
        'check_title' => 'Confirm %s ERPNext corrections?',
        'check_title_one' => 'Confirm 1 ERPNext correction?',
        'from' => 'From %s · %s · nothing is saved until you press Confirm',
        'line_confirmed' => 'Confirmed, the stock set to ERPNext\'s figure',
        'line_units' => 'Units added / taken off in %s',
        'line_left' => 'Left for you under Needs a look',
        'items' => '%s items',
        'items_one' => '1 item',
        'units' => '+%s / −%s',
        'again' => 'Each one is checked again just before it is booked. One that changed meanwhile is left and listed.',
        'own_line' => 'Each confirmation is its own stock line, exactly as if it was confirmed one by one.',
        'no_shop' => 'The shop and the website do not change.',
        'note' => 'Note (saved on each one)',
        'note_hint' => 'What you did, or why',
        'back' => 'Back',
        'confirm' => 'Confirm %s',
        'none_ready' => 'Nothing is ready to confirm now.',
        'summary' => 'What Confirm all would do',
        // The done page
        'done_title' => 'Confirm all: done',
        'done_status' => '%s confirmed. %s left for you.',
        'done_status_again' => 'Already confirmed before: %s. Nothing was booked again. %s left for you.',
        'left_title' => 'Left for you',
        'open' => 'Open ›',
        'open_named' => 'Open %s',
        'saved' => 'Saved as one run in the audit log: %s, %s, by %s.',
        'back_list' => 'Back to Approvals',
        'item_gone' => 'Correction %s',
        'stopped' => 'This press stopped before its end. What it confirmed is counted; the rest is left for you.',
        'running' => 'This night run is still going. What it confirmed so far is counted; open this page again in a few minutes.',
        // A nightly run's done page (docs/decisions.md NC9): who saved it.
        'by_night' => 'CW, every night',
    ];

    /**
     * The nightly Confirm all on Settings > Rules and numbers (NightlyConfirm.dc.html; docs/decisions.md NC8): the "Last night" line at the
     * top, its link to that run's done page, the next run; or that it is off. The switch reads On / Off (SETTING_BOOL).
     */
    public const NIGHTLY = [
        'label' => 'Last night',
        'last' => 'Last night, %s:',
        'last_run' => 'Last run, %s:',
        'counts' => '%s ERPNext corrections confirmed, %s left for you in Approvals.',
        'counts_one' => '1 ERPNext correction confirmed, %s left for you in Approvals.',
        'stopped' => 'It stopped before its end: what it confirmed is counted.',
        'running' => 'It is running now: what it confirmed so far is counted.',
        'open' => 'Open last night\'s run ›',
        'open_run' => 'Open the last run ›',
        'next' => 'Next run: tonight at %s. It confirms only the ready ones, exactly like pressing Confirm all ready; the doubtful ones wait for a person.',
        'none' => 'No night run yet.',
        'off' => 'Every night: off. ERPNext corrections wait for a person, or for Confirm all ready.',
    ];

    /** A switch's two words where they are not Yes / No (docs/decisions.md NC8: the board's On / Off). */
    public const SETTING_BOOL = [
        'ai.read_uploads' => ['On', 'Off'], // 0082 (AI7)
        'relay.nightly_confirm' => ['On', 'Off'],
        'relay.mode_review' => ['On', 'Off'],
        'erp_copy.on' => ['On', 'Off'], // CW-917 (EC2)
        'suppliers.need_address' => ['On', 'Off'], // 0062 (SD1)
        'suppliers.need_contact' => ['On', 'Off'],
        'suppliers.need_payment_terms' => ['On', 'Off'],
        'suppliers.need_due_diligence' => ['On', 'Off'],
    ];

    /** Approvals › From the stores › Mode changes. */
    public const MODES = [
        'title' => '"%s": ERPNext set %s',
        'variant' => 'variant %s',
        'low_stock' => 'Low-stock level sent: %s.',
        'cw_now' => 'The warehouse system has %s for this store now.',
        'cw_none' => 'The warehouse system has no selling mode for this store yet.',
        'will_mode' => 'Accepting sets %s on %s. The item is not counted yet, so its stock rule stays as it is.',
        'will_policy' => 'The item is counted and protected, so accepting changes its stock rule to: %s.',
        'answer_legend' => 'Your answer',
        'accept' => 'Accept the change',
        'dismiss' => 'Keep what the warehouse system has',
        'superseded' => 'Replaced by a newer change from the store.',
        'none_open_text' => 'A change arrives when someone changes a selling mode in ERPNext and it differs from what the warehouse system has.',
    ];

    /** Approvals › From the stores › Oversold. */
    public const OVERSOLD = [
        'title' => '%s short of "%s"',
        'order' => 'Order %s, from %s.',
        'no_order' => 'No order: a stock change left it below zero.',
        'kind' => 'What happened: %s.',
        'available' => 'Left for sale after it: %s.',
        'notes' => 'Notes',
        'note_by' => '%s, %s: %s',
        'closed' => 'Handled on %2$s by %3$s (%1$s): %4$s',
        'handle_legend' => 'Mark it handled',
        'how' => 'How it was sorted out',
        'handle' => 'Mark handled',
        'note_legend' => 'Add a note',
        'add_note' => 'Add the note',
        'none_open_text' => 'An order arrives here when a store sells a protected item the warehouse does not have.',
    ];

    /** CW-1145 (HY5): Store listings > Shop items not linked (CW\Ui\Controller\ShopItemsController). */
    public const SHOP_ITEMS = [
        'show_open' => 'Open',
        'show_closed' => 'Closed',
        'none_open' => 'Nothing to look at.',
        'none_closed' => 'None closed yet.',
        'none_text' => 'An item arrives here when a paid Hayati Vapes order names a warehouse item number that cannot be used: no stock is held for it.',
        'code' => 'Item number',
        'shop' => 'Shop',
        'order' => 'Order',
        'last_ref' => '(last sent as %s; seen %s times)', // A3: one open row per order and code, refreshed by every try
        'units' => 'Units',
        'why' => 'Why',
        'since' => 'Since',
        'reason' => 'Why it is closed',
        'close' => 'Close',
        'who_closes' => 'a matching lead or a manager',
        'notice_closed' => 'Closed. It will not open again by itself; a new problem shows as a new row.',
        // closed: when, by whom, the note
        'closed_linked' => 'Closed %1$s: the item linked (%3$s)',
        'closed_cancelled' => 'Closed %1$s: the order was cancelled (%3$s)',
        'closed_person' => 'Closed %1$s by %2$s: %3$s',
    ];

    /** CW-1145 (HY4): why a shop item could not be linked (orders_only_exception.reason). */
    public const SHOP_ITEM_WHY = [
        'unknown_item' => 'not a warehouse item number',
        'own_item' => 'another shop\'s own item',
    ];

    /** How an oversold order happened (oversell_event.kind; Reservations, Stock::flagShortfalls). */
    public const OVERSELL_KIND = [
        'commit_short' => 'paid when there was too little stock',
        'commit_after_expiry' => 'paid after its hold ran out',
        'outage_order' => 'ordered while the warehouse system could not be reached',
        'paid_import' => 'a paid Hayati order took more than was free', // CW-1145 (HY9)
        'opening_short' => 'an order from before the store was connected',
        'stopped_sale' => 'sold while the item was stopped',
        'quarantined_sale' => 'sold from a variant that was set aside',
        'uncancel_short' => 'a cancelled order put back',
        'count_short' => 'a count left too little',
        'reset_short' => 'a dispatch was undone',
        'adopt_short' => 'a variant was matched with orders on it',
        'movement_short' => 'a stock change left too little',
    ];

    /** How an oversold order was sorted out (Oversells::RESOLUTIONS). */
    public const OVERSELL_RESOLUTION = [
        'backordered' => 'Sent later, when the stock came',
        'refunded' => 'Refunded',
        'no_action' => 'Nothing needed',
    ];

    // ---- 0050: landing pages (docs/decisions.md LP1-LP12) ------------------------------------------------------------

    /** A landing page: the page where the customer picks an option (Store products, the variant's page, CW\Mapping\LandingRule::REASONS). */
    public const LANDING = [
        'why_website_flag' => 'Why: the website itself calls it a landing page.',
        'why_same_page' => 'Why: it has no option of its own, and other options of the same page have one.',
        'why_person' => 'Why: a person marked it.',
        'why_store_choice' => 'Why: the store\'s staff chose "Not stock" when they added it.',
        'why_unknown' => 'Why: not known.',
        'marked_cw' => 'Marked on %s by the warehouse system.',
        'marked_by' => 'Marked on %s by %s.',
        'is_landing' => 'This is a landing page of the website: the page where the customer picks an option. It is not sold itself, so it is in no '
            . 'matching list. An order for it is a website bug.',
        'no_form' => 'This is a landing page, not a product. There is nothing to match.',
        'real_text' => 'Only if customers really buy this option as it is. It goes back to its matching list, and the warehouse system will not '
            . 'mark it again.',
        'real_why' => 'Why is it a real product?',
        'real_button' => 'Yes, it is a real product: put it back in its list',
        'lead_only' => 'Only a matching lead can put a landing page back as a real product.',
        'mark_legend' => 'Is this a landing page?',
        'mark_text' => 'A landing page is the page where the customer picks an option, like 10mg or 20mg. It is not sold itself. Marked, it leaves '
            . 'every matching list. A matching lead can put it back.',
    ];

    /** Approvals › From the stores › Website bugs (LandingOrders). */
    public const WEBSITE_BUG = [
        'title' => 'Order %s: the landing page "%s"',
        'option' => 'Option number %s on the website.',
        'unit' => '%s unit ordered.',
        'units' => '%s units ordered.',
        'paid' => 'Paid.',
        'not_paid' => 'Not paid yet.',
        'no_stock' => 'No stock moved for it.',
        'not_landing_now' => 'Since then a matching lead said this is a real product.',
        'handle_legend' => 'Mark it handled',
        'how' => 'How it was sorted out',
        'handle' => 'Mark handled',
        'closed' => 'Handled on %2$s by %3$s (%1$s): %4$s',
        'none_open_text' => 'An order arrives here when a customer orders a landing page of a store. That should not happen: tell the website team.',
    ];

    /** How an order for a landing page was sorted out (LandingOrders::RESOLUTIONS). */
    public const LANDING_RESOLUTION = [
        'fixed_by_hand' => 'Fixed by hand: the right option was sent',
        'refunded' => 'Refunded',
        'no_action' => 'Nothing needed',
    ];

    // ---- 0058: a store's choice at Add product (docs/decisions.md SC9) --------------------------------------------------

    /**
     * Approvals › New products (CW\Mapping\StoreChoices; the owner's drawing "CW asks first", 3 Nov 2026): a store's choice at Add product
     * the warehouse did not follow alone, as a card: why it waits (NEW_PRODUCT_WHY), whose choice it was, the variant beside the item the
     * warehouse found, and the answers. A pack is said on the variant's own page.
     */
    public const NEW_PRODUCTS = [
        'heading' => 'New products to check',
        // The store is said once, in "From …" before it.
        'chosen' => 'Chosen by %s at Add product: %s.',
        'choice_new' => 'a new item',
        'choice_pack' => 'a pack of %s x %s',
        'choice_existing' => 'the existing item %s',
        'choice_none' => 'not stock',
        'new_on' => 'New on %s',
        'in_cw' => 'Already in CW',
        'barcode' => 'Barcode',
        'no_barcode' => 'None',
        'same_barcode' => '%s, the same',
        'on_hand' => 'On hand',
        'nothing_found' => 'The warehouse found no item to compare it with.',
        'other_store' => 'The same barcode is on a product of %s, option number %s.',
        'ask_same' => 'Is it the same product?',
        'ask_what' => 'What is it for the warehouse?',
        'same' => 'Yes, the same: use %s',
        'different' => 'No, different: make a new item',
        'make_new' => 'Make a new item',
        'none' => 'Not stock',
        'pack' => 'It is a pack: open the variant\'s page',
        'line_same' => 'The same: the variant sells the stock of %s, one for one.',
        'line_new' => 'A new item: made from the variant\'s own details. Its stock starts at 0.',
        'line_none' => 'Not stock: a page that holds no stock. It leaves every matching list.',
        'line_pack' => 'A pack of an item: say on the variant\'s own page which item, and how many one pack holds.',
        'held_line' => 'This variant is set aside: decide it on its own page.',
        'open_page' => 'Open the variant\'s page',
        'note' => 'Note (if you like)',
        'why_other' => 'The warehouse could not follow the choice (%s)',
        'closed' => '%s on %s by %s.',
        'closed_cw' => '%s by the warehouse system.',
        'item_line' => 'Item: %s.',
        'note_line' => 'Note: %s',
        'not_yours' => 'Your jobs neither look at the stores\' lists nor answer these. Nothing was changed.',
        'none_open_text' => 'A product waits here when a store adds one that may already be in the warehouse, or one the warehouse cannot follow.',
    ];

    /** Why a store's choice waits for a person (StoreChoices::OUTCOMES_CHECK, and its refusals): the card's chip. */
    public const NEW_PRODUCT_WHY = [
        'suggested_match' => 'The warehouse\'s check found a likely match',
        'conflict' => 'Two or more items look like it: a matching lead decides',
        'barcode_on_item' => 'Same barcode',
        'barcode_on_listing' => 'Same barcode as another store\'s product',
        'same_name' => 'Same name',
        'close_name' => 'Very close name',
        // SX6 (CW-1138): an item with the same brand family, flavour, strength, size and kind, whatever its name says.
        'same_features' => 'Same brand, flavour, strength and size',
        'said_real' => 'A person said it is a real product',
        'held' => 'Set aside by a person',
        'has_history' => 'Decided before by a person',
        'no_such_item' => 'The CW number the store gave is not an item',
        'no_name' => 'It has no name',
    ];

    /** How a store's choice ended (StoreChoices::OUTCOMES_DONE): the line of a done one. */
    public const NEW_PRODUCT_DONE = [
        'made' => 'A new item was made',
        'linked' => 'Linked as a pack',
        'linked_existing' => 'Linked to the existing item the store named',
        'waiting_second' => 'The link waits for a matching lead\'s second OK',
        'not_stock' => 'Marked not stock',
        'already_decided' => 'Someone had decided it already',
        'joined' => 'Joined to the item found',
        'made_by_person' => 'A new item was made',
        'not_stock_by_person' => 'Marked not stock',
        'decided_elsewhere' => 'Decided on the variant\'s own page',
    ];

    // ---- end of 0058 ----

    /** The notice after an answer on Approvals › From the stores (the item's code where one was picked). */
    public const QUEUE_NOTICE = [
        'booked' => 'Booked on %s. The line is done.',
        'booked_before' => 'This line was already booked on %s. Nothing more was booked.',
        'sent_to_corrections' => 'Placed on %s. The correction now waits under ERPNext corrections.',
        'closed' => 'Closed. Nothing was booked.',
        'confirmed' => 'Confirmed. The difference is booked.',
        'confirmed_nothing' => 'Confirmed. There was no difference, so nothing was booked.',
        'confirmed_before' => 'This correction was already confirmed. Nothing more was booked.',
        'accepted_mode' => 'Accepted. The store\'s selling mode is changed in the warehouse system.',
        'accepted_policy' => 'Accepted. The item\'s stock rule is changed.',
        'kept' => 'Closed. The warehouse system keeps what it had.',
        'handled' => 'Marked handled.',
        'noted' => 'The note is added.',
        // New products (0058, SC9)
        'joined' => 'Joined. The variant now uses %s and its stock.',
        'made_new' => 'Made %s for it. Its stock starts at 0.',
        'not_stock' => 'Marked not stock. It is in no matching list now.',
        'waits_second' => 'Saved, not live yet: a matching lead gives the second OK.',
    ];

    /** A refused answer on Approvals › From the stores, by error code (the service's message otherwise: `other`). */
    public const QUEUE_ERROR = [
        'note_required' => 'Write a note of 3 to 500 characters: what you did, or why. Nothing was saved.',
        'queue_settled' => 'Someone already answered this one. Nothing more was saved.',
        'queue_changed' => 'This order changed while you were looking (it was paid). Look at it again. Nothing was saved.',
        'not_ready' => 'This correction needs a look now: answer it on its own. Nothing was booked.',
        'check_page_changed' => 'This check page was changed, or it is more than 30 minutes old. It is shown again below: look at it, then press Confirm. '
            . 'Nothing was booked.',
        'unknown_queue_row' => 'This row is not in the list any more. Nothing was saved.',
        'unknown_item' => 'There is no item with that code. Check it under Products. Nothing was booked.',
        'merged_item' => 'That item was joined into another one. Use the other item\'s code. Nothing was booked.',
        'bad_item' => 'Type the item\'s code, like CW-000123. Nothing was booked.',
        'bad_units' => 'Type how many of the item\'s units one unit of the line is: a whole number from 1. Nothing was booked.',
        'role_not_allowed' => 'Your jobs do not allow this answer. Nothing was saved.',
        'staff_required' => 'Only a person can answer this. Nothing was saved.',
        'idempotency_key_reused' => 'This line was already booked on another item. Nothing more was booked.',
        'out_of_range' => 'The figure is too big to book. Nothing was booked.',
        'protected_item' => 'The item was counted meanwhile, so its stock rule decides now. Look at it again. Nothing was saved.',
        'not_matched' => 'This change names no item. Close it. Nothing was saved.',
        'newer_correction' => 'A newer ERPNext correction of this item was confirmed already. Close this one. Nothing was booked.',
        'newer_count' => 'A later shelf count already set this stock figure. Close this correction. Nothing was booked.',
        'bad_field' => 'Choose how it was sorted out. Nothing was saved.',
        // New products (0058, SC9): an answer is a matching decision (its other refusals: MATCH_ERROR's words)
        'map_version_conflict' => 'This variant changed since the page was drawn. Look again. Nothing was saved.',
        'proposal_changed' => 'The warehouse\'s suggestion for this variant changed since the page was drawn. Look again. Nothing was saved.',
        'proposal_closed' => 'The warehouse\'s suggestion for this variant changed since the page was drawn. Look again. Nothing was saved.',
        'already_settled' => 'Someone already answered this one, or decided the variant on its own page. Nothing more was saved.',
        'nothing_found' => 'The warehouse found no item for this one, so there is nothing to join it to. Nothing was saved.',
        'one_at_a_time' => 'This variant is set aside: decide it on its own page. Nothing was saved.',
        'not_found' => 'This row is not in the list any more. Nothing was saved.',
        'bad_answer' => 'Choose one of the answers on the page. Nothing was saved.',
        'other' => 'This did not work: %s. Nothing was saved.',
    ];

    /**
     * Approvals › Waiting for you (docs/decisions.md AV1-AV14; the approved mockups AP_Inbox, AP_Phone): the groups, the rows, the open
     * record's head and facts, the next record. Each answer keeps the words of its kind's own page (CORRECTIONS, LQ, COUNTS, OVERSOLD,
     * MODES, WEBSITE_BUG, NEW_PRODUCTS, STAFF_REQUESTS, RECORD, SUPPLIER, COMPANY), and so does its notice.
     */
    public const INBOX = [
        // The groups, in the page's order, and one record of each
        'kind_corrections' => 'ERPNext corrections',
        'kind_suspense' => 'Lines to place',
        'kind_counts' => 'Count differences',
        'kind_oversold' => 'Oversold',
        'kind_modes' => 'Mode changes',
        'kind_landing' => 'Website bugs',
        'kind_new_products' => 'New products',
        'kind_staff' => 'Staff requests',
        'kind_documents' => 'Documents to review',
        'one_corrections' => 'ERPNext correction',
        'one_suspense' => 'Line to place',
        'one_counts' => 'Count difference',
        'one_oversold' => 'Oversold order',
        'one_modes' => 'Mode change',
        'one_landing' => 'Website bug',
        'one_new_products' => 'New product',
        'one_staff' => 'Staff request',
        'one_documents' => 'To review',
        'task_approval' => 'Needs your OK',
        'task_review' => 'To check',
        // The list
        'list' => 'Waiting records',
        'all' => 'Open the list',
        'all_named' => 'Open the list of %s',
        'more_rows' => 'The first %s are shown. Answer these to see the rest.',
        'meta_correction' => 'Set to %s · %s',
        'meta_suspense' => '%s of %s · %s',
        'meta_count' => '%s · counted %s, system %s',
        'meta_oversold' => 'Short by %s · %s',
        'meta_mode' => 'ERPNext set %s · %s',
        'meta_landing' => 'Order %s · %s',
        'meta_new_products' => '%s · %s',
        'meta_staff' => 'Asks for %s · %s',
        'meta_document' => '%s · check by %s',
        'late' => 'Late: %s',
        'none' => 'Nothing is waiting for you.',
        'none_text' => 'When a record needs your answer, it shows here.',
        'not_yours' => 'Your jobs answer none of the records listed here. Nothing was changed.',
        // The open record
        'record' => 'The open record',
        'of' => '%s of %s',
        'waiting' => 'Waiting',
        'next' => 'Next: %s',
        'last' => 'This is the last one.',
        'more' => 'More answers',
        'note' => 'Note',
        'note_hint' => 'What you did, or why',
        'asked' => 'Asked %s',
        'set_up' => 'Set up their sign-in: %s.',
        'does' => '%s: %s',
        'none_yet' => 'None',
        'yes' => 'Yes',
        'no' => 'No',
        'open_sheet' => 'Open the count sheet',
        'open_supplier' => 'Open the supplier',
        // The facts (big figures)
        'f_set_to' => 'ERPNext set it to',
        'f_held' => 'CW held then',
        'f_paid' => 'Kept for paid orders',
        'f_change' => 'Difference',
        'f_came' => 'Came in as',
        'f_from' => 'From',
        'f_system' => 'System',
        'f_short' => 'Short by',
        'f_left' => 'Left for sale',
        'f_order' => 'Order',
        'f_mode' => 'ERPNext set',
        'f_cw' => 'CW has now',
        'f_low' => 'Low-stock level',
        'f_ordered' => 'Units ordered',
        'f_paid_q' => 'Paid',
        'f_option' => 'Option number',
        'f_items' => 'Items',
    ];

    /** The alerts to a person (bin/health_alert.php, Ops\AlertDispatch): the message's lines. */
    /**
     * 0080 (docs/decisions.md PPF58; CW\Profit\PaypalFees::LOOK_REASONS): why a PayPal row needs a look, as the health alert says it to staff
     * (never the code). The two chargebacks whose fee counts say so.
     */
    public const PAYPAL_LOOK = [
        'unknown_code' => 'a type of PayPal entry CW does not know yet',
        'status' => 'a PayPal status CW does not know',
        'pp_conflict' => 'PayPal gave two different versions of it',
        'fee_on_ignored' => 'a fee on an entry CW does not count',
        'currency' => 'not in pounds',
        'sign' => 'money went the opposite way to what this type of payment should do',
        'form_unread' => 'read before an order-number pattern was changed (it waits for PayPal to be read again)',
        'field_conflict' => 'its invoice and its custom field name two different shops',
        'ref_conflict' => 'it names another order than the payment it belongs to, or that payment names two orders',
        'form_overlap' => 'two shops\' order-number patterns fit it',
        'ref_unresolved' => 'the payment it belongs to needs a look first',
        'ref_missing' => 'the payment it belongs to was not read from PayPal',
        'form_lost' => 'its shop\'s order-number pattern no longer fits it',
        'refund_not_on_paypal' => 'a chargeback on an order with a refund in CW: CW cannot match that refund to PayPal (its fee is counted)',
        'order_ambiguous' => 'a chargeback whose order number two orders have (its fee is counted)',
    ];

    public const ALERT = [
        'subject' => 'Warehouse system: %s to look at (%s)',
        'subject_clear' => 'Warehouse system: back to normal (%2$s)',
        'intro' => 'The warehouse system (%s) found this:',
        'footer' => 'Sent by the warehouse system. The limits are on Settings, under Alerts.',
        'heartbeat_late' => '%s has not reported for %s (the limit is %s seconds).',
        'heartbeat_never' => '%s is switched on but has never reported.',
        'outbox_deep' => '%s has %s messages waiting to reach the warehouse system (the limit is %s).',
        'outbox_old' => '%s has a message that has waited %s (the limit is %s seconds).',
        'dead_letters' => '%s has %s messages that failed for good (the limit is %s).',
        'feed_lag' => '%s is %s behind the warehouse system\'s stock changes (the limit is %s seconds).',
        'mode_mismatch' => '%s runs as %s, but the warehouse system has it as %s. The lower one applies.',
        // CW-1145 (HY5): the store, how many codes, the units, how long the oldest has waited, the codes
        'hayati_item' => '%s: %s item numbers on paid orders are not linked in the warehouse system, so %s units are not held (the oldest for %s): %s. '
            . 'Check those items (a shop\'s own item, or a number that is not ours).',
        'hayati_flagged' => '%s: %s units of paid orders wait for a person on the shop\'s side (the oldest for %s). See its status page.',
        'answer_slow' => 'The warehouse system took %s milliseconds to answer (the middle of %s tries; the limit is %s).',
        'answer_failed' => 'The warehouse system could not reach its database for the answer-time check.',
        'invariants_failed' => 'The last nightly safety check found %s problems.',
        'invariants_stale' => 'No nightly safety check has finished for %s hours.',
        'invoice_submit_failed' => '%s timed supplier invoices could not be made final (%s): see Purchasing › Invoices › Timed.', // pack J (PJ11)
        // 0050 (LP9): the store, the landing page's title, its option number on the website, the order, how many are open
        'landing_order' => 'Website bug: an order on %s for the landing page %s (option %s, order %s). Fix it by hand: Approvals › From the stores › Website bugs.',
        'rm_report_missing' => 'Royal Mail %s: %s day(s) of %s to %s have no Click & Drop report yet, so their delivery cost waits. Run the "Manifested Orders" report for those days and upload it on Profit › Delivery bills.', // DL84
        'rm_days_waiting' => 'Royal Mail %s: %s day(s) of its bills have waited more than %s days for a Click & Drop report (the oldest %s). Upload the "Manifested Orders" report for those days on Profit › Delivery bills.', // DL84, DL86 1
        'rm_billed_more' => 'Royal Mail %s: %s day(s) or Special Delivery manifest(s) billed more than their labels by more than %s%% (the oldest %s). See "Needs a look" on the bill\'s page (Profit › Delivery bills).', // DL86 7
        'rm_check_failed' => 'Royal Mail %s: CW could not check its bills just now (%s). It checks again at the next run; tell the CW team if this stays.', // DL86 (the Codex check r10 #15)
        // 0080 (docs/decisions.md PPF14): PayPal's fees
        'paypal_never_read' => '%s: PayPal has never been read, so its payment fees are missing from its profit (they count from %s). Tell the CW team.',
        'paypal_not_read' => '%s: PayPal has not been read for %s hours, so its payment fees are not up to date. Tell the CW team.',
        'paypal_failed' => '%s: the last PayPal read failed (%s). The next night reads it again; tell the CW team if this stays.',
        'paypal_stale' => '%s: PayPal says its data is complete only up to %s, so the payment fees are not up to date. Tell the CW team if this stays.',
        'paypal_needs_look' => '%s: %s PayPal rows that need a look (%s; the newest %s). The money in doubt is not counted until the CW team looks at them. '
            . 'Open Profit › PayPal to look at: payments out with no fee can be closed there.',
        'paypal_not_on_order' => '%s: %s day(s) with more than %s of PayPal money on no order in CW (the newest %s: %s). Tell the CW team if this is not expected.',
        // CW-1174 (0084, docs/decisions.md GPF15): Global Payments' card fees
        'gp_never_run' => '%s: the card fees job has not run since the account was switched on, so its card fees are not up to date. Tell the CW team.',
        'gp_not_run' => '%s: the card fees job has not run for %s, so changed rates and entered invoices wait. Tell the CW team.',
        'gp_invoice_overdue' => '%s: the Global Payments invoice of %s is not entered yet (%s days after the month\'s end), so its card fees are still estimated. '
            . 'Enter it on Profit › Card fees (Global Payments My Account › Reporting › Statements).',
        'gp_double_count' => '%s: %s Global Payments expense(s) may be an invoice already entered on Profit › Card fees (the newest %s dated %s, the %s invoice). '
            . 'If it is the same invoice, delete the expense, so it is not counted twice.',
        // the final review of 7332729, H5: an invoice whose month is outside its account's days now (the account, the months, its first and last day)
        'gp_invoice_outside' => '%s: the Global Payments invoice of %s is outside the account\'s days (%s to %s), so it counts nowhere. Put the account\'s '
            . 'days right on Settings › Profit, or delete the invoice on Profit › Card fees.',
        // CW-1182 (AI17): Claude reads uploads - how many documents wait, the limit in minutes, how long the oldest has waited; how long ago the reader's last run failed, why
        'ai_waiting' => 'Claude reads uploads: %s document(s) have waited more than %s minutes to be read (the oldest %s). The reader runs every minute '
            . 'from cron: tell the CW team.',
        'ai_reader_failed' => 'Claude reads uploads: the reader\'s last run failed %s ago (%s). Documents sent to be read wait until a run ends well: tell the CW team.',
        'landing_orders' => 'Website bug: an order on %1$s for the landing page %2$s (option %3$s, order %4$s). %5$s such orders are open: '
            . 'Approvals › From the stores › Website bugs.',
        'cleared' => 'Back to normal: %s',
        'seconds' => '%s seconds',
        'minutes' => '%s minutes',
        'hours' => '%s hours',
    ];
    // ---- end of pack F --------------------------------------------------------------------------------------------
    // ------------------------------------------------------------------------------------------------------------------
    // ---- Pack H (0038; docs/decisions.md PH1-PH20): hand-overs, their customers and balances, the duty register. ----

    /** Stock > Hand-overs (HandoversController, views handovers / handover / handover_fields). */
    public const HANDOVER = [
        'how' => 'How a hand-over works',
        'search' => 'Find a hand-over by its number, the customer, their reference or a note',
        'state' => 'Status',
        'any_state' => 'Every hand-over not stopped',
        'customer' => 'Customer',
        'any_customer' => 'Any customer',
        'stopped' => 'Show stopped drafts too',
        'clear' => 'Clear the filter',
        'download' => 'Download this list as a spreadsheet file',
        'start' => 'Start a hand-over',
        'start_text' => 'Choose who gets the stock. You add the items on the next page.',
        'start_button' => 'Start the hand-over',
        'no_customers' => 'There are no customers yet',
        'no_customers_text' => 'A hand-over goes to a customer: a sister shop, one of our shop units or a trade customer. Add one first.',
        'no_customers_link' => 'Add a customer',
        'none' => 'No hand-overs yet',
        'none_text' => 'When stock goes to a sister shop, a shop unit or a trade customer, start a hand-over here.',
        'none_filter' => 'No hand-over fits your filter',
        'none_filter_text' => 'Your filter hides every hand-over.',
        'group_reversal' => 'Cancellation records',
        'group_count' => '%s records',
        'record' => 'Hand-over',
        'status' => 'Status',
        'products' => 'Items',
        'units' => 'Units',
        'value' => 'Amount',
        'before_vat' => 'before VAT, so far',
        'made_by' => 'Made by',
        'next' => 'What happens next',
        'next_draft' => 'Add the items, then make it final.',
        'next_waiting' => 'Waits for a reviewer\'s OK.',
        'next_check' => 'Final. A reviewer checks it.',
        'next_done' => 'Nothing: it is final.',
        'next_stopped' => 'Nothing: it was stopped.',
        'next_reversal' => 'Puts back %s.',
        'no_number' => 'Draft',
        'started' => 'Started %s',
        'dated' => 'Dated %s',
        'limit' => 'Only the newest %s are shown: use Search or Show to find older ones.',
        // The board's last row in the Draft group (docs/decisions.md W8): it opens the new form, as the head's create button does.
        'add_row' => '+ Start a hand-over',
        'f_customer' => 'Customer',
        'f_warehouse' => 'Stock leaves from',
        'f_vat_code' => 'VAT code',
        'f_vat_hint' => '(leave it to use the customer\'s, else the company\'s)',
        'f_vat_not_registered' => '(the company details say we are not VAT registered: no VAT is charged)',
        'f_vat_default' => 'The customer\'s, else the company\'s (%s)',
        'f_vat_default_none' => 'The customer\'s, else the company\'s (none set yet)',
        'f_their_ref' => 'Their reference',
        'f_date' => 'Date',
        'f_note' => 'Note',
        'optional' => '(optional)',
        'choose' => 'Choose…',
        'customer_link' => 'This customer',
        'balance_link' => 'What this customer owes',
        'pdf' => 'Invoice (PDF)',
        'company_link' => 'Open the company details',
        'facts' => 'About this hand-over',
        'warehouse' => 'Stock leaves from',
        'vat_code' => 'VAT code',
        'vat_default' => 'The customer\'s, else the company\'s',
        'no_vat' => 'No VAT (not VAT registered)',
        'their_ref' => 'Their reference',
        'date' => 'Date',
        'note' => 'Note',
        'made' => 'Started',
        'asked' => 'Sent for an OK',
        'final' => 'Made final',
        'stopped_at' => 'Stopped',
        'by' => '%s by %s',
        'cancelled_by' => 'Cancelled by',
        'cancel_waiting' => 'A cancellation waiting for an OK',
        'lines' => 'Items',
        'add_q' => 'Scan a barcode, or type a CW number or words of the name',
        'add_qty' => 'Units',
        'add_price' => 'Price of a unit before VAT (£)',
        'add_price_hint' => 'Leave the price empty to use what this customer paid last.',
        'add_button' => 'Add',
        'choices' => 'Several items match "%s". Choose one:',
        'choose_this' => 'Add this one',
        'no_lines' => 'No items yet.',
        'line_item' => 'Item',
        'line_units' => 'Units',
        'line_price' => 'Price of a unit (£)',
        'line_amount' => 'Amount',
        'line_stock' => 'Stock here now',
        'line_remove' => 'Remove',
        'line_remembered' => 'Paid last: %s',
        'line_no_price' => 'No price yet',
        'line_stock_text' => '%s on the shelf, %s free',
        'save_lines' => 'Save the items',
        'total_units' => '%s units',
        'net_so_far' => '%s before VAT',
        'net' => 'Before VAT',
        'vat_at' => 'VAT %s (%s%%)',
        'gross' => 'Total the customer owes',
        'net_draft' => 'Before VAT, so far',
        'missing_prices' => '%s lines have no price yet: type them before you make it final.',
        'details' => 'Change the customer, the warehouse, the VAT code or the note',
        'save_details' => 'Save the details',
        'final_title' => 'Make it final',
        'final_does' => 'The stock leaves the warehouse now, the prices are kept for this customer, and the total is added to what the customer owes.',
        'final_waits' => 'A rule on the Approval rules page may ask a reviewer\'s OK first.',
        'final_button' => 'Make it final: the stock goes out',
        'stop_title' => 'Stop this draft',
        'stop_text' => 'A stopped draft moves no stock and stays in the list.',
        'stop_why' => 'Why it is stopped',
        'stop_button' => 'Stop the draft',
        'cancel_title' => 'Cancel this hand-over',
        'cancel_text' => 'A new record puts the stock back and takes the amount off what the customer owes. This one stays, marked cancelled.',
        'cancel_why' => 'Why it is cancelled',
        'cancel_note' => 'Note',
        'cancel_button' => 'Cancel it: put the stock back',
        'copy_title' => 'Make it again',
        'copy_text' => 'A new draft with the same customer, items and prices. Use it for a stopped or cancelled one, or one made before the company details were confirmed.',
        'copy_button' => 'Copy into a new draft',
    ];

    /** How a hand-over works (the fold on the list). */
    public const HANDOVER_HOW = [
        'Start a hand-over and choose the customer: a sister shop, one of our shop units or a trade customer.',
        'Scan or type the items. Each line takes the price this customer paid last; change it if needed.',
        'Make it final. The stock leaves the warehouse, and the total is added to what the customer owes.',
        'Print the invoice once the company details are confirmed.',
        'A mistake is put right by cancelling it: a new record puts the stock back. Nothing is ever deleted.',
    ];

    /** The notices of a hand-over's page. */
    public const HANDOVER_NOTICE = [
        'created' => 'The hand-over is started. Add the items below.',
        'header' => 'The details are saved.',
        'lines' => 'The items are saved.',
        'added' => '%s units added on line %s.',
        'incremented' => '%s more units on line %s.',
        'posted' => 'Hand-over %s is final. The stock has left the warehouse.',
        'submitted' => 'The hand-over waits for a reviewer\'s OK. Nothing has moved yet.',
        'cancelled' => 'The draft is stopped. Nothing moved.',
        'reversed' => 'Cancellation %s is final: the stock is back and the amount is off what the customer owes.',
        'reversal_submitted' => 'The cancellation waits for a reviewer\'s OK. Nothing has moved yet.',
        'copied' => 'This is a new draft copied from the other hand-over. Check it, then make it final.',
    ];

    /** A hand-over's refusals, by code (the services' messages stay theirs). */
    public const HANDOVER_ERROR = [
        'customer_required' => 'Choose the customer. Nothing was saved.',
        'unknown_customer' => 'That customer does not exist. Nothing was saved.',
        'customer_off' => 'That customer is switched off. Switch it on again on the Customers page, or choose another. Nothing was saved.',
        'warehouse_required' => 'Choose the warehouse the stock leaves from. Nothing was saved.',
        'unknown_warehouse' => 'That warehouse does not exist. Nothing was saved.',
        'warehouse_inactive' => 'That warehouse is switched off. Choose another. Nothing was saved.',
        'not_own_stock' => 'That warehouse holds another account\'s stock. Only our own stock is handed over, and a hand-over is never cancelled into another account\'s warehouse. Nothing was saved or cancelled.',
        'bad_line' => 'Line %s needs an item and a number of units above zero. Nothing was saved.',
        'line_warehouse' => 'Line %s is in another warehouse. Nothing was saved.',
        'price_required' => 'Line %s has no price. Type the price of a unit, then make it final again. Nothing moved.',
        'vat_code_required' => 'No VAT code applies. Choose one on this hand-over, or give the customer or the company details one. Nothing moved.',
        'vat_code_off' => 'That VAT code is not in use. Choose another. Nothing was saved.',
        'below_zero' => 'Line %s: %s would go below zero (%s free, %s handed over). Nothing moved.',
        'qty_positive' => 'The units are a whole number above zero. Nothing was saved.',
        'too_many_lines' => 'A hand-over has at most %s lines. Start another one. Nothing was saved.',
        'not_handover' => 'This is not a hand-over.',
        'merged_item' => 'That item was joined into another one. Use that one. Nothing was saved.',
        'unknown_sku' => 'That item does not exist. Nothing was saved.',
        'company_not_confirmed' => 'The invoice is not printed: the company details are not confirmed yet. A reviewer confirms them on the Company page.',
        'company_not_confirmed_posted' => 'The invoice is not printed: the company details were not confirmed when this hand-over was made final. Copy it into a new draft once they are confirmed, and cancel this one.',
        'vat_code_missing' => 'The invoice is not printed: no VAT code applies. Give the company details a VAT code for our invoices.',
        'no_invoice' => 'A cancellation record has no invoice. Open the hand-over it cancels.',
        'bad_field' => 'Something on the form was not right. Check it and try again. Nothing was saved.',
        'version_conflict' => 'Someone changed this hand-over while you had it open. Look at it again. Nothing was saved.',
        'role_not_allowed' => 'Your job does not keep hand-overs. Nothing was saved.',
        'admin_cannot_post' => 'Admin does not keep hand-overs. Nothing was saved.',
        'no_lines' => 'Add at least one item before you make it final. Nothing moved.',
        'not_draft' => 'This hand-over is not a draft any more: it was made final or stopped already. Nothing was done twice.',
        // CW-1259 round 1 (E12): a total a record cannot hold (DECIMAL(14,2)).
        'total_too_big' => 'The total is more than one record can hold (£999,999,999,999.99). Split it into more records. Nothing moved.',
        // The final review (X1): a comma for pence is never read as a thousands separator.
        'price_comma' => 'Use a full stop for pence: 1.50, not 1,50. A comma goes only between thousands (1,250.50). Nothing was saved.',
    ];

    /** The words printed on a hand-over's invoice PDF (HandoverPdf). Legal wording is not written here (PH9): handovers.invoice_terms holds it. */
    public const HANDOVER_PDF = [
        'title' => 'Invoice %s',
        'draft_number' => 'DRAFT',
        'not_an_invoice' => 'DRAFT — NOT AN INVOICE',
        'do_not_send' => 'COMPANY DETAILS NOT CONFIRMED — DO NOT SEND',
        'cancelled' => 'cancelled by %s',
        'cancelled_banner' => 'CANCELLED — see %s',
        'seller' => 'From',
        'buyer' => 'To',
        'details' => 'Invoice',
        'name' => 'Name',
        'trading_as' => 'Trading as',
        'address' => 'Address',
        'company_number' => 'Company number',
        'vat_number' => 'VAT number',
        'tbc' => '[to be confirmed]',
        'number' => 'Number',
        'date' => 'Date',
        'their_ref' => 'Your reference',
        'currency' => 'Currency',
        'pounds' => 'Pounds (GBP)',
        'note' => 'Note',
        'line' => '#',
        'code' => 'CW number',
        'item' => 'Item',
        'units' => 'Units',
        'price' => 'Price',
        'vat_code' => 'VAT',
        'amount' => 'Amount',
        'total_units' => 'Units',
        'net' => 'Total before VAT',
        'vat_at' => 'VAT %s at %s%%',
        'no_vat' => 'No VAT',
        'gross' => 'Total',
    ];

    // ---- CW-1259 (0101; docs/decisions.md PH22-PH37): take-backs (stock bought back from one of our shops). Each group is its own words over
    // the hand-over's (array union: what is not said here is the hand-over's), so the shared views ask one group for every word. ----

    /** Sales › Trade sales › Take back (HandoversController for TRB, the hand-over's views). */
    public const TAKEBACK = [
        'how' => 'How a take-back works',
        'search' => 'Find a take-back by its number, the customer, their reference or a note',
        'any_state' => 'Every take-back not stopped',
        'start' => 'Take stock back from a shop',
        'start_text' => 'Choose who the stock comes back from. You add the items on the next page.',
        'start_button' => 'Start the take-back',
        'no_customers' => 'There are no shop units yet',
        'no_customers_text' => 'A take-back comes from one of our shop units: a customer of the kind "Our shop unit". Add one first.',
        'none' => 'No take-backs yet',
        'none_text' => 'When we take stock back from one of our shops, start a take-back here. Any item can come back.',
        'none_filter' => 'No take-back fits your filter',
        'none_filter_text' => 'Your filter hides every take-back.',
        'record' => 'Take-back',
        'next_reversal' => 'Undoes %s.',
        'add_row' => '+ Start a take-back',
        'f_customer' => 'Taken back from',
        'f_warehouse' => 'Stock comes into',
        'pdf' => 'Credit note (PDF)',
        'facts' => 'About this take-back',
        'warehouse' => 'Stock comes into',
        'add_price_hint' => 'Leave the price empty to use our buying price. You can change any price before you make it final.',
        'line_buying' => 'Our buying price: %s',
        'line_no_cost' => 'No buying price known: later sales of these units will show no cost.', // the final review (X6)
        'gross' => 'Total taken off what the customer owes',
        'final_does' => 'The stock comes into the warehouse now and the total comes off what the customer owes (below nothing, we owe them). No buying price, sale or profit changes.',
        'final_button' => 'Make it final: the stock comes in',
        'cancel_title' => 'Cancel this take-back',
        'cancel_text' => 'A new record takes the stock out again and puts the amount back on what the customer owes. This one stays, marked cancelled.',
        'cancel_button' => 'Cancel it: take the stock out again',
        'copy_text' => 'A new draft with the same customer, items and prices. Use it for a stopped or cancelled one, or one made before the company details were confirmed.',
    ] + self::HANDOVER;

    /** The notices of a take-back's page. */
    public const TAKEBACK_NOTICE = [
        'created' => 'The take-back is started. Add the items below.',
        'posted' => 'Take-back %s is final. The stock is in the warehouse and the total is off what the customer owes.',
        'submitted' => 'The take-back waits for a reviewer\'s OK. Nothing has moved yet.',
        'reversed' => 'Cancellation %s is final: the stock is out again and the amount is back on what the customer owes.',
        'copied' => 'This is a new draft copied from the other take-back. Check it, then make it final.',
    ] + self::HANDOVER_NOTICE;

    /** A take-back's refusals, by code. */
    public const TAKEBACK_ERROR = [
        'warehouse_required' => 'Choose the warehouse the stock comes into. Nothing was saved.',
        'vat_code_required' => 'No VAT code applies. Choose one on this take-back, or give the customer or the company details one. Nothing moved.',
        'below_zero' => 'Line %s: %s would go below zero (%s free, %s would leave again). Nothing moved.',
        'too_many_lines' => 'A take-back has at most %s lines. Start another one. Nothing was saved.',
        'not_handover' => 'This is not a take-back.',
        'company_not_confirmed' => 'The credit note is not printed: the company details are not confirmed yet. A reviewer confirms them on the Company page.',
        'company_not_confirmed_posted' => 'The credit note is not printed: the company details were not confirmed when this take-back was made final. Copy it into a new draft once they are confirmed, and cancel this one.',
        'vat_code_missing' => 'The credit note is not printed: no VAT code applies. Give the company details a VAT code for our invoices.',
        'no_invoice' => 'A cancellation record has no credit note. Open the take-back it cancels.',
        'version_conflict' => 'Someone changed this take-back while you had it open. Look at it again. Nothing was saved.',
        'role_not_allowed' => 'Your job does not keep take-backs. Nothing was saved.',
        'admin_cannot_post' => 'Admin does not keep take-backs. Nothing was saved.',
        'not_draft' => 'This take-back is not a draft any more: it was made final or stopped already. Nothing was done twice.',
        // CW-1259 round 1 (E4, E5).
        'not_a_shop' => 'That customer is not one of our shop units. A take-back comes from one of our shops: choose one, or make the customer an "Our shop unit" on the Customers page. Nothing was saved.',
        'not_own_stock' => 'That warehouse holds another account\'s stock. A take-back comes only into our own stock, and its cancellation never takes another account\'s units. Nothing was saved or cancelled.',
    ] + self::HANDOVER_ERROR;

    /** The words printed on a take-back's credit note (HandoverPdf): the invoice's layout, from our company to the shop. */
    public const TAKEBACK_PDF = [
        'title' => 'Credit note %s',
        'not_an_invoice' => 'DRAFT — NOT A CREDIT NOTE',
        'details' => 'Credit note',
    ] + self::HANDOVER_PDF;

    /** Stock > Hand-overs > Customers (views handover_customers / handover_customer / handover_customer_fields). */
    public const CUSTOMER = [
        'search' => 'Find a customer by name, company number, VAT number or e-mail',
        'kind' => 'Kind',
        'any_kind' => 'Any kind',
        'show_off' => 'Show switched-off customers too',
        'clear' => 'Clear the filter',
        'add' => 'Add a customer',
        'add_button' => 'Add the customer',
        'none' => 'No customers yet',
        'none_text' => 'Add the sister shops, shop units and trade customers you hand stock to.',
        'none_filter' => 'No customer fits your filter',
        'none_filter_text' => 'Your filter hides every customer.',
        'name' => 'Name',
        'vat_code' => 'VAT code',
        'vat_company' => 'The company\'s',
        'handovers' => 'Hand-overs',
        'balance' => 'Owes us',
        'last' => 'Last hand-over',
        'state' => 'Status',
        'on' => 'In use',
        'off' => 'Switched off',
        // The board (docs/decisions.md W8): its groups' counts and the last row of In use; the record page's figures strip.
        'group_one' => '1 customer',
        'group_many' => '%s customers',
        'add_row' => '+ Add a customer',
        'prices_kept' => 'Prices kept',
        'details' => 'Details',
        'not_given' => 'Not given',
        'changed' => 'Last changed',
        'by' => '%s by %s',
        'balance_link' => 'Balances',
        'its_handovers' => 'Its hand-overs',
        'change' => 'Change the details',
        'save' => 'Save the details',
        'switch_off' => 'Switch this customer off',
        'switch_off_text' => 'A switched-off customer gets no new hand-overs. Its hand-overs, prices and balance stay.',
        'switch_on' => 'Switch this customer on again',
        'f_kind' => 'Kind of customer',
        'f_name' => 'Name',
        'f_name_hint' => '(as printed on the invoice)',
        'f_address' => 'Address',
        'f_address_hint' => '(one line per line, at most 8 lines)',
        'f_company_number' => 'Company number',
        'f_vat_number' => 'VAT number',
        'f_vat_code' => 'VAT code of their invoices',
        'f_vat_code_hint' => '(only when it differs from the company\'s)',
        'f_vat_code_company' => 'The company\'s',
        'f_email' => 'E-mail',
        'f_phone' => 'Phone',
        'f_note' => 'Note',
        'optional' => '(optional)',
        'prices' => 'Prices this customer paid last',
        'prices_text' => 'A new hand-over line takes the price this customer paid last for the item. A later hand-over replaces it.',
        'no_prices' => 'No prices yet.',
        'price_item' => 'Item',
        'price' => 'Price of a unit before VAT',
        'price_day' => 'Day',
        'price_from' => 'From',
        'price_imported' => 'An old invoice %s',
        'recent' => 'Its latest hand-overs',
        'no_handovers' => 'No hand-overs yet.',
        // CW-1259 round 1 (E11): its take-backs (they lower what it owes).
        'recent_takebacks' => 'Its latest take-backs',
        'its_takebacks' => 'Its take-backs',
        'no_takebacks' => 'No take-backs yet.',
        'import' => 'Load the prices of old trade invoices',
        'import_text' => 'A spreadsheet file (CSV) with one row per old invoice line: customer, item (CW number, barcode or ERPNext item code), '
            . 'price of a unit before VAT, and if you have them, date and invoice. Rows that cannot be read for sure are skipped and listed.',
        'import_file' => 'The file',
        'import_hint' => 'A CSV file, at most %s MB.',
        'import_button' => 'Load the prices',
        'import_done' => 'The prices are loaded',
        'import_counts' => '%s rows read: %s prices loaded, %s kept because a newer price was there, %s rows skipped.',
        'import_skipped' => 'These rows were skipped. Correct them in the file and load it again, or type the price on the hand-over.',
        'import_row' => 'Row of the file',
        'import_row_no' => 'Row %s',
        'import_value' => 'What it said',
        'import_why' => 'Why it was skipped',
    ];

    /** The kinds of customer (counterparty.kind). */
    public const CUSTOMER_KIND = [
        'sister' => 'Sister shop',
        'unit' => 'Our shop unit',
        'trade' => 'Trade customer',
    ];

    /** A customer form's field problems, by the service's code (Counterparties::check). */
    public const CUSTOMER_FIELD_ERROR = [
        'kind' => 'Choose the kind of customer.',
        'name_short' => 'Type the name: at least 2 characters.',
        'name_long' => 'This is too long.',
        'not_text' => 'This is not valid text: type it again.',
        'control' => 'This contains a hidden control character: type it again.',
        'unprintable' => 'This has a letter or sign the invoice cannot print. Use Western European letters only, such as é, ü, ß, £ and €.',
        'lines_many' => 'An address has at most 8 lines.',
        'line_long' => 'A line of the address is longer than 100 characters: split it over two lines.',
        'company_number' => 'A company number has 8 characters: 8 digits (keep the leading zeros) or 2 letters and 6 digits.',
        'vat_number' => 'A UK VAT number is GB and 9 digits (or 12 for a branch); XI instead of GB in Northern Ireland.',
        'vat_code' => 'Choose a VAT code of the list.',
        'email' => 'This is not an e-mail address (for example orders@example.co.uk).',
        'phone' => 'A phone number is digits with spaces and + ( ) - . only, 7 to 15 digits.',
        'note_long' => 'The note is at most 500 characters.',
        'other' => 'Check this field.',
    ];

    /** The customer list's refusals, by code. */
    public const CUSTOMER_ERROR = [
        'customer_invalid' => 'Some details need correcting: see the fields below. Nothing was saved.',
        'customer_exists' => 'There is a customer with this name already. Nothing was saved.',
        'customer_changed' => 'Someone changed this customer while you had it open. What you typed is kept below: check it and save again. Nothing was saved.',
        'unknown_customer' => 'That customer does not exist.',
        'import_columns' => 'The file needs the columns customer, item and price (date and invoice may be there too). Nothing was loaded.',
        'bad_file' => 'The file could not be read as a spreadsheet file (CSV). Nothing was loaded.',
        'too_many_rows' => 'The file has more rows than the setting allows. Split it into smaller files. Nothing was loaded.',
        'role_not_allowed' => 'Your job does not keep the customer list. Nothing was saved.',
        'admin_cannot_post' => 'Admin does not keep the customer list. Nothing was saved.',
    ];

    /** The customer pages' notices. */
    public const CUSTOMER_NOTICE = [
        'added' => 'The customer is added. Hand-overs can name it now.',
        'saved' => 'The details are saved.',
        'unchanged' => 'Nothing changed, so nothing was saved.',
        'switched_off' => 'The customer is switched off. Its hand-overs and balance stay.',
        'switched_on' => 'The customer is in use again.',
    ];

    /** Why a row of a file of old prices was skipped (Counterparties::importPrices). */
    public const PRICE_SKIP = [
        'unknown_customer' => 'No customer has this exact name: add it first, or correct the name.',
        'unknown_item' => 'No item has this CW number, barcode or ERPNext item code.',
        'item_doubtful' => 'It could be more than one item, or a pack of several units: not loaded, to be safe.',
        'bad_price' => 'This is not a price in pounds (for example 2.45).',
        'bad_date' => 'This is not a date (2026-10-14 or 14/10/2026), or it is in the future.',
        'bad_reference' => 'The invoice number is longer than 100 characters.',
    ];

    /** Stock > Hand-overs > Balances (view handover_balances). */
    public const BALANCE = [
        'accountant' => 'The accountant keeps the real accounts. This page is the warehouse\'s own record of hand-overs and the payments you tell it about.',
        // The report (docs/decisions.md W8): its figures strip and its board of every customer.
        'figures' => 'Main figures',
        'fig_owed' => 'Owed to us in all',
        'fig_we_owe' => 'We owe in all', // CW-1259 round 1 (E9): the credits, added apart, never netted into what is owed to us
        'total_we_owe' => 'We owe in all',
        'fig_owing' => 'Customers who owe us',
        'customer' => 'Customer',
        'last_col' => 'Last payment',
        'total' => 'Total',
        'none' => 'No customers yet',
        'none_text' => 'A customer appears here once it is added.',
        'none_link' => 'Add a customer',
        'tile_balance' => 'Owes us now',
        'balance_sub' => 'hand-overs less payments received',
        'credit' => 'a credit: we owe the customer',
        'tile_month' => 'Handed over this month',
        'handovers_sub' => '%s hand-overs in all',
        'takebacks_sub' => '%s take-backs', // CW-1259: the take-backs that took their totals off
        'last_paid' => 'Last payment: %s on %s (reference %s).',
        'pay' => 'Record a payment received',
        'pay_text' => 'Type the amount that arrived, the day and the bank reference. A payment recorded by mistake is reversed, never deleted.',
        'amount' => 'Amount (£)',
        'paid_on' => 'Day it arrived',
        'reference' => 'Bank reference',
        'note' => 'Note',
        'pay_button' => 'Record the payment',
        'history' => 'Every entry',
        'no_history' => 'Nothing yet.',
        'what' => 'What',
        'when' => 'When',
        'amount_col' => 'Amount',
        'ref_col' => 'Reference',
        'who' => 'Who',
        'reversed_mark' => 'Reversed',
        'reverse' => 'Reverse this payment',
        'reverse_why' => 'Why it is reversed',
        'reverse_button' => 'Reverse the payment',
    ];

    /** An entry of what a customer owes (counterparty_entry.kind). */
    public const BALANCE_KIND = [
        'handover' => 'Hand-over %s',
        'handover_reversal' => 'Cancellation %s',
        'payment' => 'Payment received',
        'payment_reversal' => 'Payment reversed',
        // CW-1259 (0101): a take-back takes its total off; its cancellation puts it back.
        'takeback' => 'Take-back %s',
        'takeback_reversal' => 'Cancelled take-back: %s',
    ];

    /** The balances page's notices (%s: the balance now). */
    public const BALANCE_NOTICE = [
        'paid' => 'The payment is recorded. The customer now owes %s.',
        'payment_reversed' => 'The payment is reversed. The customer now owes %s.',
    ];

    /** The balances page's refusals, by code. */
    public const BALANCE_ERROR = [
        'more_than_owed' => 'The payment is more than the %s the customer owes. Check the amount. Nothing was saved.',
        'nothing_owed' => 'This customer owes nothing. Nothing was saved.',
        'bad_amount' => 'Type the amount in pounds, for example 1250.00. Nothing was saved.',
        'bad_date' => 'Type the day the money arrived, today or before. Nothing was saved.',
        'bad_reference' => 'Type the bank reference. Nothing was saved.',
        'bad_reason' => 'Say in a few words why the payment is reversed. Nothing was saved.',
        'already_reversed' => 'This payment is reversed already. Nothing was saved.',
        'not_a_payment' => 'Only a payment is reversed here. A hand-over is cancelled on its own page.',
        'unknown_entry' => 'That payment does not exist.',
        'unknown_customer' => 'That customer does not exist.',
        'role_not_allowed' => 'Your job does not record payments. Nothing was saved.',
        'admin_cannot_post' => 'Admin does not record payments. Nothing was saved.',
    ];

    /** Purchasing > Goods in > Duty register (DutyController, view duty_register). */
    public const DUTY = [
        'lines_stamp' => 'It lists the lines of the deliveries booked in that needed the duty stamp check.',
        'lines_all' => 'It lists every line of the deliveries booked in.',
        'search' => 'Find by item, CW number, delivery number, supplier invoice or delivery note',
        'from' => 'Arrived on or after',
        'to' => 'Arrived on or before',
        'supplier' => 'Supplier',
        'any_supplier' => 'Any supplier',
        'stamp' => 'Stamp',
        'any_stamp' => 'Any',
        'state' => 'Delivery',
        'any_state' => 'Any',
        'state_posted' => 'Booked in',
        'state_reversed' => 'Cancelled',
        'clear' => 'Clear the filter',
        'download' => 'Download as a spreadsheet file (at most %s lines)',
        'register' => 'Delivery lines',
        'count' => '%s lines',
        'none' => 'Nothing in the register yet',
        'none_text' => 'The register fills itself from the deliveries booked in.',
        'none_link' => 'Go to Goods in',
        'none_filter' => 'No line fits your filter',
        'none_filter_text' => 'Your filter hides every line.',
        'arrived' => 'Arrived',
        'item' => 'Item',
        'units' => 'Units',
        'check' => 'Stamp check',
        'unstamped' => 'Unstamped',
        'declaration' => 'Supplier\'s declaration',
        'expected' => 'Expected duty',
        'invoice' => 'Invoice %s',
        'delivery_note' => 'delivery note %s',
        'ml' => '%s ml',
        'went' => '%s in, %s held back, %s refused',
        'not_checked' => 'Not checked',
        'on_pack_yes' => 'On the outer pack and sealing it',
        'on_pack_no' => 'Not on the outer pack',
        'checked_by' => 'Checked by %s',
        'none_unstamped' => 'None',
        'incidents' => '%s incidents',
        'no_declaration' => 'None',
        'evidence_file' => 'A file of it is kept with the delivery.',
        'prev' => 'Newer',
        'next' => 'Older',
        'page' => 'Page %s of %s',
        'alarm' => '%s unstamped units are still held. From %s holding them is an offence: they must be sold, sent back, exported or destroyed.',
        'must_empty' => '%s unstamped units are held. The place must be empty by %s.',
        'held_title' => 'Unstamped stock and where it is',
        'held_text' => 'What the unstamped places hold now. The settings name these places.',
        'no_unstamped_place' => 'No place is named for unstamped stock in the settings.',
        'held_none' => 'Nothing unstamped is held',
        'where' => 'Where',
        'on_hand' => 'Units',
        'accepted_title' => 'Taken in unstamped on a supplier\'s declaration',
        'accepted_text' => 'These units arrived unstamped with the supplier\'s word that they were made or brought in before 1 Oct 2026. They '
            . 'went to the shelf with the rest. The system cannot tell how many are sold since: count them.',
        'accepted_none' => 'None.',
        'accepted_units' => 'Units taken in',
        'last_arrived' => 'Last arrived',
        'on_hand_now' => 'Units of the item there now',
        'list_more' => 'Only the first %s items are listed here. The totals count them all.',
        'held_total' => '%s units held unstamped in all.',
        'accepted_total' => '%s units taken in this way in all.',
        // The report (docs/decisions.md W9.10): its figures strip, the Show row, the boards' counts.
        'figures' => 'The register in figures',
        'fig_lines' => 'Delivery lines',
        'fig_held' => 'Held unstamped',
        'fig_accepted' => 'Taken in on a declaration',
        'fig_empty_by' => 'Must be empty by',
        'fig_none' => 'Nothing held',
        'dates' => 'Arrived',
        'items_one' => '1 item',
        'items_many' => '%s items',
    ];

    /** The stamp state of a line of the duty register (DutyRegister::STAMP_STATES). */
    public const DUTY_STAMP = [
        'stamped' => 'Stamped',
        'unstamped' => 'Unstamped',
        'declaration' => 'Unstamped, declared made before 1 Oct 2026',
        'not_checked' => 'Not checked',
        'not_needed' => 'No stamp needed',
    ];

    // ---- end of pack H ----

    // ==================================================================================================================
    // ---- Pack J (0041; docs/decisions.md PJ1-PJ16): goods on a final supplier invoice that have not arrived yet: how an invoice's goods
    // come in, when it becomes final, Goods in › Arriving, the claim of what did not come, a supplier's choices.

    /** How an invoice's goods not received yet come in when it is made final (supplier_invoice.receive_mode). */
    public const RECEIVE_MODE = [
        'count' => 'Count on arrival',
        'received' => 'Book as received (no count)',
    ];

    /** The duty stamp "book as received" asks on the invoice (sinv_line.stamp_answer). */
    public const STAMP_ANSWER = [
        'digital' => 'Digital stamp on the pack',
        'transitional' => 'Transitional stamp on the pack',
    ];

    /** A line of a final invoice on its way (invoice_arrival.state). */
    public const ARRIVAL_STATE = [
        'open' => 'On its way',
        'received' => 'Received',
        'cancelled' => 'Cancelled',
    ];

    /** The words of the arrival screens: the invoice's boxes, Goods in › Arriving, Purchasing › Invoices › Timed, a receipt's claim, a supplier's box. */
    public const ARRIVALS = [
        // The invoice: how its goods come in
        'how_title' => 'How its goods come in',
        'how_count' => 'Count on arrival: when the invoice is final, its goods are on their way (Goods in › Arriving). Goods in receives them against the invoice and counts them.',
        'how_received' => 'Book as received: when the invoice is final, its goods are booked into stock at once, without a count. Say the duty stamp of each duty-liable line.',
        'sells_before' => 'This supplier\'s goods are sold on the websites before they arrive: customers can order tonight, the orders go out when the goods land.',
        'sells_after' => 'This supplier\'s goods are sold on the websites once they are received.',
        'stamp' => 'Duty stamp',
        'stamp_choose' => 'Choose the stamp',
        'stamp_not_needed' => 'No stamp needed',
        'save_how' => 'Save how its goods come in',
        'lines_on_delivery' => 'Every goods line of this invoice came on a delivery already: nothing comes in with it.',
        // The invoice: when it becomes final
        'when_title' => 'Make it final later',
        'when_text' => 'Set the date and time this invoice becomes final by itself (UK time). Until then you can change it, set another time or stop it.',
        'at' => 'Becomes final at',
        'set_time' => 'Set the time',
        'take_off' => 'Take the time off',
        'clock_title' => 'Which %s?',
        'clock_bst' => '%s BST: the first one, before the clocks go back',
        'clock_gmt' => '%s GMT: the second one, an hour later, after the clocks go back',
        'timed' => 'It becomes final by itself on %s (set by %s).',
        'failed' => 'It could not be made final at its time: %s Put it right, then set the time again.',
        // The invoice once final
        'on_way_title' => 'Its goods',
        'on_way_none' => 'Nothing of it is on its way.',
        'line' => 'Line',
        'item' => 'Item',
        'units' => 'Units',
        'state' => 'Where it is',
        'sold_before' => 'Sold before it arrives',
        'yes' => 'Yes',
        'no' => 'No',
        'receipt' => 'Receipt',
        'booked_received' => 'Booked as received; its receipt:',
        // Goods in › Arriving
        'none' => 'Nothing is on its way.',
        'none_text' => 'Goods of final supplier invoices counted on arrival show here until Goods in receives them.',
        'invoice' => 'Invoice',
        'supplier' => 'Supplier',
        'since' => 'Final since',
        'units_on_way' => 'Units on their way',
        'units_sold' => 'Of them sold before they arrive',
        'sold_line' => '%s sold before they arrive', // under the units on their way (RD-B6)
        'late' => 'Late',
        'hours' => '%s hours',
        'receive' => 'Receive',
        'open_receipt' => 'Open its receipt',
        'more' => 'Only the first %s are shown.',
        // Purchasing › Invoices › Timed
        'timed_none' => 'No invoice waits for its time.',
        'timed_none_text' => 'An invoice whose time is set shows here until it becomes final.',
        'timed_at' => 'Becomes final at',
        'timed_by' => 'Set by',
        'timed_state' => 'State',
        'waiting' => 'Waiting for its time',
        'could_not' => 'Could not be made final',
        // A receipt made from an invoice
        'against' => 'Received against the supplier invoice:',
        'missing_title' => 'What did not come',
        'missing_text' => 'The invoice billed these, the delivery did not bring them. Claim them from the supplier: a debit note, no stock moves.',
        'missing_line' => '%s x %s %s (invoice line %s): %s',
        'missing_line_items' => '%s x %s %s (invoice line %s)', // the same without its money, for someone who does not read money (GV17)
        'claim' => 'Claim what did not come',
        'claim_open' => 'Open the claim',
        'nothing_missing' => 'Everything the invoice billed came.',
        // CW-1155 (docs/decisions.md RR13): what came short, waited for and received on the same invoice later.
        'rest_title' => 'Waiting for the rest',
        'rest_waiting' => 'Waiting for the rest: %s (%s)',
        'rest_waiting_items' => 'Waiting for the rest: %s', // without its money, for someone who does not read money (GV17)
        'rest_today' => 'Waiting since today',
        'rest_day' => '1 day waiting',
        'rest_days' => '%s days waiting',
        'rest_late' => 'Late · %s days waiting',
        'rest_text' => 'The first receipt did not bring these. The shops do not sell them until they come. When they come, receive them here: once booked in, the shops '
            . 'sell them again. If they will not come, claim them from the supplier.',
        'rest_receive' => 'Receive the rest',
        'rest_open' => 'Open the receipt of the rest',
        'rest_received_on' => 'Received on %s: %s',
        'rest_of' => 'This receipt takes in the rest of %s (first part: %s). Count what came: if fewer came, mark the others short and they keep waiting.',
        'rest_claim' => 'It will not come: claim the missing units on %s',
        'rest_nothing_waited' => 'Nothing of it is still waited for.',
        'rest_accept' => 'Accepting the differences stops waiting for the %s units still waited for (you cannot receive those on this invoice afterwards).',
        // A supplier
        'supplier_title' => 'Goods on their way',
        'supplier_text' => 'What happens to the goods of this supplier\'s invoices that have not arrived yet.',
        'sell_before' => 'Sell before it arrives',
        'sell_before_hint' => 'Yes: the goods of a final invoice are sold on the websites before they land.',
        'default_mode' => 'How its invoices come in',
        'own_none' => 'This supplier has no choice of its own yet: the settings decide.',
        'save' => 'Save',
        'saved' => 'Saved.',
        'not_saved' => 'Not saved: %s',
        // The Arriving and Timed boards (docs/decisions.md W9.8): their groups and counts.
        'group_late' => 'Late',
        'group_receiving' => 'Being received',
        'group_on_way' => 'On the way',
        'group_one' => '1 invoice',
        'group_many' => '%s invoices',
    ];

    /** A refused change around goods on their way. */
    public const ARRIVAL_ERROR = [
        'bad_submit_at' => 'Choose a date and time still to come, or make it final now.',
        'ambiguous_submit_at' => 'That time comes twice that night: the clocks go back an hour. Choose which one below.',
        'partial_submit_at' => 'Type both the posting date and the time (UK), or clear both to make it final now.', // KG33
        'bad_mode' => 'Choose how its goods come in.',
        'bad_stamp' => 'Choose the stamp from the list.',
        'stamp_answer_required' => 'Say which duty stamp is on the pack: booked as received, nobody checks it when it arrives.',
        'invoice_copy_required' => 'Attach the supplier\'s invoice (a PDF or a photo): booked as received, its receipt keeps the copy.',
        'receive_first' => 'Make it final with its own button: booked as received, its receipt is booked first.',
        'receipt_mismatch' => 'Its lines changed after its receipt was booked: put the lines back, or cancel that receipt.',
        'nothing_arriving' => 'Nothing of this invoice is on its way.',
        'arrived' => 'Its goods were received: cancel that receipt first, or book the supplier\'s credit note.',
        'not_from_invoice' => 'This receipt was not made from a supplier invoice.',
        'nothing_missing' => 'Everything the invoice billed came: there is nothing to claim.',
        'incoming_on_item' => 'Units of this product are on their way on a supplier invoice: receive them first.',
        'not_book_as_received' => 'Only a draft booked as received books its receipt this way.',
        'nothing_to_receive' => 'Every goods line of this invoice came on a delivery already.',
        'receipt_not_posted' => 'Its receipt is not final: open it.',
        // CW-1155 (RR13)
        'nothing_owed' => 'This invoice is not waiting for anything.',
        'claimed' => 'The missing units were claimed from the supplier. Cancel that claim first if the goods came after all.',
        'rest_being_received' => 'A receipt is taking in the rest of this invoice. Book it in or cancel it first.',
        'rest_received' => 'A later receipt took in the rest of this invoice. Cancel that receipt first.',
        'not_owed' => 'This receipt only takes in what its invoice is still waiting for: take the other lines off and receive them as their own delivery.',
        'rest_lines_fixed' => 'The lines of a receipt of the rest are what its invoice still waits for: count what came at the bench and mark the rest short. '
            . 'To change them, cancel it and start again.',
        'rest_lines_changed' => 'The lines of this receipt of the rest were changed: put them back as they were, or cancel it and start again.',
    ];

    // ---- end of pack J ----

    public const TONES = ['needs', 'done', 'waiting', 'blocked', 'info', 'off', 'review'];

    /** group => code => tone; a code not listed is `info`. */
    public const TONE = [
        'ARRIVAL_STATE' => ['open' => 'waiting', 'received' => 'done', 'cancelled' => 'off'], // pack J
        'LISTING_STATUS' => ['unmapped' => 'needs', 'suggested' => 'needs', 'mapped' => 'done', 'ignored' => 'off', 'quarantined' => 'blocked', 'landing' => 'off'],
        'DECISION_STATE' => ['pending_second' => 'review', 'applied' => 'done', 'withdrawn' => 'off'],
        'SAMPLE_STATE' => ['open' => 'needs', 'confirmed' => 'done', 'needed_second' => 'done', 'waiting_second' => 'review', 'rejected' => 'blocked',
            'superseded' => 'off', 'decided_otherwise' => 'blocked', 'confirmed_by_other' => 'blocked', 'confirmed_not_by_lead' => 'blocked', 'changed_since' => 'blocked'],
        'SAMPLE_RESULT' => ['waiting' => 'needs', 'passed' => 'done', 'failed' => 'blocked', 'unusable' => 'blocked'],
        // Design v4 (owner's approval, 8 Oct 2026): a draft is grey, waiting for someone's OK purple, sent blue, part delivered orange; closed
        // navy, as on the approved canvas and the parts board (docs/decisions.md DS3).
        'PO_STATE' => ['draft' => 'waiting', 'awaiting_approval' => 'review', 'approved' => 'needs', 'sent' => 'info', 'part_received' => 'needs',
            'received' => 'done', 'closed' => 'off', 'cancelled' => 'off'],
        'SUPPLIER_STATUS' => ['draft' => 'waiting', 'pending_approval' => 'review', 'active' => 'done', 'inactive' => 'off'],
        'REVIEW_STATE' => ['not_required' => 'off', 'pending' => 'review', 'approved' => 'done', 'rejected' => 'blocked'],
        'TASK_STATE' => ['open' => 'review', 'approved' => 'done', 'rejected' => 'blocked', 'withdrawn' => 'off'],
        'DOC_STATUS' => ['draft' => 'waiting', 'awaiting_approval' => 'review', 'posted' => 'done', 'reversed' => 'off', 'cancelled' => 'off'],
        'POLICY' => ['legacy' => 'off', 'strict' => 'done', 'backorder' => 'info', 'stopped' => 'blocked'],
        'FIELD_STATE' => ['same' => 'done', 'differs' => 'blocked', 'conflict' => 'blocked', 'alike' => 'info', 'spelt' => 'info', 'unknown' => 'off', 'missing' => 'off'],
        // No card yet is "not started" (grey), not "switched off" (navy).
        'CARD_STATE' => ['none' => 'waiting', 'unconfirmed' => 'needs', 'changed' => 'needs', 'confirmed' => 'done', 'warned' => 'needs', 'blocked' => 'blocked'],
        'RECEIPT_STATE' => ['draft' => 'needs', 'awaiting_approval' => 'review', 'posted' => 'done', 'reversed' => 'off', 'cancelled' => 'off'],
        'BENCH_STATE' => ['todo' => 'needs', 'part' => 'needs', 'done' => 'done', 'refused' => 'blocked'],
        // Goods in on one page (docs/decisions.md GV1): the board's colours of the approved canvas.
        'GI_STATE' => ['todo' => 'waiting', 'checking' => 'review', 'refused' => 'blocked', 'ready' => 'needs', 'posted' => 'done', 'reversed' => 'off', 'cancelled' => 'off'],
        'GI_CHECK' => ['todo' => 'waiting', 'done' => 'done', 'problem' => 'needs'],
        'GI_DUTY' => ['unchecked' => 'waiting', 'digital' => 'done', 'transitional' => 'done', 'yes' => 'done', 'none' => 'blocked', 'not_needed' => 'off'],
        'INCIDENT_STATE' => ['open' => 'needs', 'resolved' => 'done', 'dismissed' => 'off'],
        'MODE' => ['off' => 'off', 'shadow' => 'waiting', 'live' => 'done', 'orders' => 'done'],
        // The lists of matches as v4 colours them: strong green, likely orange, new product blue, not sure purple, clues disagree red.
        'BAND' => ['Key' => 'done', 'Check' => 'needs', 'New item' => 'info', 'Can\'t tell' => 'review', 'Conflict' => 'blocked', 'Manual' => 'off'],
        'STORE_STATE' => ['waiting' => 'review', 'quarantined' => 'blocked', 'ignored' => 'off', 'landing' => 'off', 'linked' => 'done', 'suggested' => 'needs',
            'not_matched' => 'waiting'],
        'NEW_VARIANT_STATE' => ['new' => 'info', 'suggested' => 'needs', 'not_checked' => 'waiting', 'linked' => 'done', 'quarantined' => 'blocked',
            'waiting' => 'review', 'ignored' => 'off', 'landing' => 'off'],
        'BULK_RESULT' => ['done' => 'done', 'pending_second' => 'review', 'skipped' => 'needs'],
        // Stock › Reservations: in a checkout blue, to ship orange, dealt with green, freed and run out grey.
        'RESV_GROUP' => ['held' => 'info', 'to_ship' => 'needs', 'closed' => 'done', 'released' => 'off', 'expired' => 'waiting'],
        // The approved Sales.dc.html's dots (RD-B3): waiting to ship blue, shipped green, returned or cancelled grey.
        'SALE_GROUP' => ['to_ship' => 'info', 'shipped' => 'done', 'ended' => 'waiting', 'held' => 'review', 'released' => 'off', 'expired' => 'waiting'],
        'RESV_UNIT' => ['held' => 'info', 'allocated' => 'needs', 'shipped' => 'done', 'cancelled' => 'off', 'released' => 'off', 'returned' => 'waiting'],
        // By item's cells, as Store products colours the same states.
        'PRODUCT_STORE' => ['matched' => 'done', 'waiting' => 'review', 'suggested' => 'needs', 'rejected' => 'blocked', 'none' => 'waiting'],
        // ---- Pack D (docs/decisions.md PD6, PD7): a waiting order late or on time; back on sale or not ----
        'DISPATCH_CHIP' => ['late' => 'blocked', 'on_time' => 'waiting'],
        'SALE_RESTOCK' => ['yes' => 'done', 'no' => 'blocked', 'none' => 'off'],
        // ---- end of pack D ----
        // Pack B: an item made by hand's check; a pack item's flags.
        'BY_HAND_STATE' => ['not_asked' => 'off', 'waiting' => 'review', 'checked' => 'done'],
        'PACK_FLAG' => ['single_sold' => 'done', 'sold_both_ways' => 'needs', 'pack_of_packs' => 'blocked', 'count_differs' => 'needs', 'suggest' => 'info'],
        'PACK_LINK_FLAG' => ['pack_item_exists' => 'needs', 'item_is_pack' => 'blocked'],
        // --- Pack C (IM7): supplier invoices, credit notes, returns to suppliers.
        'MATCH_STATE' => ['matched' => 'done', 'within_tolerance' => 'info', 'needs_review' => 'needs', 'accepted' => 'review'],
        'MATCH_LINE' => ['matched' => 'done', 'within' => 'info', 'off' => 'needs'],
        'CREDIT_STATE' => ['open' => 'needs', 'part' => 'waiting', 'credited' => 'done'],
        // Pack F (PF5): waiting orange, done green, closed grey.
        'QUEUE_STATE' => ['open' => 'needs', 'resolved' => 'done', 'dismissed' => 'off'],
        'DOUBT_STATE' => ['open' => 'needs', 'cleared' => 'done', 'dismissed' => 'off'], // 0066 (DS1)
        'DOUBT_WHY' => ['differs' => 'review', 'below_zero' => 'blocked', 'other' => 'info'],
        // Pack H (0038): a line of the duty register.
        // The item page (docs/decisions.md IV4, IV5): a movement's cell by kind (in green, a sale blue, a count or correction purple, out amber,
        // a loss red, a reservation's own steps grey, a join navy); a store's state of the item.
        'MOVE_KIND' => ['goods_in' => 'done', 'arrive' => 'done', 'return' => 'done', 'opening' => 'done', 'transfer_in' => 'done', 'merge_in' => 'done',
            'split_in' => 'done', 'unship' => 'done', 'trade_buyback' => 'done', 'commit' => 'info', 'commit_release' => 'info', 'adopt' => 'info', 'ship' => 'info', 'erp_sale' => 'info',
            'trade_sale' => 'info', 'incoming' => 'info', 'uncancel' => 'info', 'count' => 'review', 'adjustment' => 'review', 'stock_out' => 'needs',
            'supplier_return' => 'needs', 'transfer_out' => 'needs', 'write_off' => 'blocked', 'reserve' => 'waiting', 'release' => 'waiting',
            'expire' => 'waiting', 'cancel' => 'waiting', 'merge_out' => 'off', 'split_out' => 'off'],
        'ITEM_SELLS' => ['on_sale' => 'done', 'matched' => 'done', 'not_on_sale' => 'needs', 'on_hold' => 'blocked', 'waiting' => 'review', 'suggested' => 'needs',
            'not_linked' => 'waiting'],
        'DUTY_STAMP' => ['stamped' => 'done', 'unstamped' => 'blocked', 'declaration' => 'needs', 'not_checked' => 'review', 'not_needed' => 'off'],
    ];

    // ==================================================================================================================

    /**
     * CW-1266: the MODE code a store is shown with: `orders` ("Live (orders only)") for an orders_only shop in shadow (channel.kind orders_only,
     * channel.mode shadow by design since CW-1145 / CW-1228: CW takes its paid orders and their stock, only its checkout does not ask CW first),
     * else its mode as it is (a website in shadow is still "Watching only"). Words only: channel.mode, the alerts and the API are unchanged.
     */
    public static function storeMode(string $kind, string $mode): string
    {
        return $kind === \CW\ChannelKind::ORDERS_ONLY && $mode === 'shadow' ? 'orders' : $mode;
    }

    /** The word for $code in $group (a constant above); a code without one is made readable ("price_outlier" -> "Price outlier"). */
    public static function of(string $group, ?string $code): string
    {
        if ($code === null || $code === '') {
            return '';
        }
        $words = self::group($group);
        if (isset($words[$code]) && is_string($words[$code])) {
            return $words[$code];
        }
        return ucfirst(str_replace('_', ' ', $code));
    }

    /**
     * A word with its `%s` filled in ("2 records, newest first."); a whole number gets thousands separators. A text with no
     * `%s` is returned as it is.
     */
    public static function say(string $group, string $code, string|int|float ...$args): string
    {
        $text = self::of($group, $code);
        if ($args === []) {
            return $text;
        }
        return vsprintf($text, array_map(static fn (string|int|float $a): string => is_int($a) ? number_format($a) : (string) $a, $args));
    }

    /** Whether $group has its own word for $code. */
    public static function has(string $group, string $code): bool
    {
        return isset(self::group($group)[$code]);
    }

    /** @return array<string, mixed> */
    public static function group(string $group): array
    {
        if (!in_array($group, self::GROUPS, true)) {
            throw new \InvalidArgumentException("no word group {$group}");
        }
        /** @var array<string, mixed> */
        return constant(self::class . '::' . $group);
    }

    /** The chip tone of a status ('info' when the group or code has none). */
    public static function tone(string $group, ?string $code): string
    {
        return self::TONE[$group][$code ?? ''] ?? 'info';
    }

    /**
     * The jobs of a person: "Buyer · Matcher", with "(off)" after a job that Admin switches off
     * ("Admin · Matching lead (off) · Reviewer (off)"); "no job yet" for none.
     *
     * @param list<string> $roles
     */
    public static function roles(array $roles): string
    {
        if ($roles === []) {
            return self::UI['no_jobs'];
        }
        $off = Permissions::switchedOff($roles);
        $out = [];
        foreach ($roles as $r) {
            $out[] = self::of('ROLE', $r) . (in_array($r, $off, true) ? ' (' . self::UI['off'] . ')' : '');
        }
        return implode(' · ', $out);
    }

    /** How many warehouse products 1 sale of a website product uses (plan §1.2): "1 sale = 1 product", "1 sale = 10 products". */
    public static function saleUses(int|string|null $units): string
    {
        $n = max(1, (int) ($units ?? 1));
        return '1 sale = ' . number_format($n) . ($n === 1 ? ' product' : ' products');
    }

    /** A name the way a sentence quotes it ('"Elux Legend Blue Razz"'), or $otherwise when there is none. */
    public static function quoted(?string $name, string $otherwise): string
    {
        $name = $name === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $name));
        return $name === '' ? $otherwise : '"' . (mb_strlen($name) > 78 ? mb_substr($name, 0, 77) . '…' : $name) . '"';
    }

    /** "A, B and C". @param list<string> $words */
    public static function andList(array $words, string $and = 'and'): string
    {
        $words = array_values($words);
        if (count($words) <= 1) {
            return $words[0] ?? '';
        }
        $last = array_pop($words);
        return implode(', ', $words) . " {$and} " . $last;
    }

    /** Who holds $perm, as jobs ("Reviewers", "Buyers and Purchasing managers"; "everyone with a job" for all). */
    public static function whoCan(string $perm): string
    {
        // The map in force (pack E: it can be changed on the screen), the code's order first so an unchanged map reads as it always did.
        $holders = Permissions::inCodeOrder($perm, Permissions::holders($perm));
        // Every job but the limited ones (CW-1198, OV2: Home and the settings pages are not the business owner's) still reads as before.
        if (count($holders) === count(Permissions::ROLES) || ($holders !== [] && array_diff(Permissions::EVERYONE, $holders) === [])) {
            return 'everyone with a job';
        }
        return self::andList(array_map(static fn (string $r): string => self::of('ROLE_PLURAL', $r), $holders));
    }

    /**
     * "Ask a buyer to add it.": the one line a person sees instead of a dropdown's "+ Add new …" when they may not add one (PO on one page,
     * docs/decisions.md PX5): the first job that holds $perm in the map in force (the code's order first), else Words::ASK.
     */
    public static function askToAdd(string $perm): string
    {
        $holders = Permissions::inCodeOrder($perm, Permissions::holders($perm));
        if ($holders === []) {
            return self::say('PO_ADD', 'ask', self::ASK);
        }
        $job = mb_strtolower(self::of('ROLE', $holders[0]));
        return self::say('PO_ADD', 'ask', (preg_match('/^[aeiou]/', $job) === 1 ? 'an ' : 'a ') . $job);
    }

    /**
     * The yellow strip of an account that holds Admin with working jobs (correction a, 7 Oct): name the jobs that are off and
     * the one fix, never a second account. Null when nothing is switched off.
     *
     * @param list<string> $roles
     */
    public static function switchedOffNote(array $roles): ?string
    {
        $off = Permissions::switchedOff($roles);
        if ($off === []) {
            return null;
        }
        usort($off, static fn (string $a, string $b): int => array_search($a, self::JOB_ORDER, true) <=> array_search($b, self::JOB_ORDER, true));
        $jobs = self::andList(array_map(static fn (string $r): string => self::of('ROLE', $r), $off));
        return 'Your ' . $jobs . (count($off) === 1 ? ' job is' : ' jobs are') . ' switched off because this account also has Admin. '
            . 'Ask ' . self::ASK . ' to take Admin off this account.';
    }

    /** "receiving deliveries, supplier invoices": the screens not built yet that the roles will use ('' for none). @param list<string> $roles */
    public static function comingLater(array $roles): string
    {
        return implode(', ', array_map(static fn (string $k): string => self::of('COMING_LATER', $k), Permissions::comingLater($roles)));
    }

    /** The intro of a page: what it is, then what to do (or, for $lookOnly, "You can look; <who> change this."). */
    public static function intro(string $page, ?string $lookOnly = null): string
    {
        $intro = self::PAGE_INTRO[$page] ?? null;
        if ($intro === null) {
            return '';
        }
        $second = $lookOnly !== null ? sprintf(self::UI['look_only'], $lookOnly) : $intro[1];
        return trim($intro[0] . ' ' . $second);
    }

    /**
     * The intro of a page in its two parts, as the statement draws them (design v5): the one plain sentence (what the page is) and the
     * muted line under it (what to do, or for $lookOnly "You can look; <who> change this."). ['', ''] for a page without an intro.
     *
     * @return array{0: string, 1: string}
     */
    public static function introParts(string $page, ?string $lookOnly = null): array
    {
        $intro = self::PAGE_INTRO[$page] ?? null;
        if ($intro === null) {
            return ['', $lookOnly !== null ? sprintf(self::UI['look_only'], $lookOnly) : ''];
        }
        return [$intro[0], $lookOnly !== null ? sprintf(self::UI['look_only'], $lookOnly) : $intro[1]];
    }

    /** A page's title: PAGE_TITLE, else its menu name, else ''. */
    public static function title(string $page): string
    {
        return self::PAGE_TITLE[$page] ?? self::MENU[$page] ?? '';
    }

    /** The message of an error code (ERROR, with its numbers filled in), or $fallback (the service's own message). */
    public static function error(string $code, string $fallback = '', int|string ...$args): string
    {
        $text = self::ERROR[$code] ?? null;
        if ($text === null) {
            return $fallback;
        }
        if ($args === [] && str_contains($text, '%')) {
            return $fallback; // a text with numbers is filled in where it is made (Kernel), not again here
        }
        return $args === [] ? $text : vsprintf($text, $args);
    }

    /** "This needs a note", naming the line when the service names one (detail.line of note_required). @param array<string, mixed> $detail */
    public static function noteRequired(array $detail): string
    {
        return is_int($detail['line'] ?? null) ? sprintf(self::ERROR['note_required_line'], $detail['line']) : self::ERROR['note_required'];
    }

    /**
     * A posting refused after the lines were saved (docs/decisions.md OV3): "Saved as a draft, not made final: " and the refusal, its
     * "Nothing was saved." left out (the lines were saved; what it says of booking stays).
     */
    public static function notFinal(string $refusal): string
    {
        return self::say('OP_FINAL', 'not_final', trim((string) preg_replace('/ {2,}/', ' ', str_replace(self::NOTHING_SAVED, '', $refusal))));
    }

    /** The heading of an error page ($post: the refusal of a button press, not of a page). */
    public static function errorTitle(int $status, bool $post = false): string
    {
        if ($post && isset(self::ERROR_TITLE[$status . '_post'])) {
            return self::ERROR_TITLE[$status . '_post'];
        }
        return self::ERROR_TITLE[(string) $status] ?? ($status >= 500 ? self::ERROR_TITLE['500'] : self::ERROR_TITLE['400']);
    }

    /**
     * The review rule of a kind of record in a sentence (Approval rules, Settings): who checks what afterwards. A stock count's rule
     * means the second person who answers a count difference (docs/decisions.md CT8; review M-4 of 14 Oct 2026), not a reviewer's check.
     */
    public static function reviewRule(string $code, string $rule, int $limit, int $days): string
    {
        $cnt = $code === 'CNT';
        return match ($rule) {
            'all' => self::say('SETTINGS_PAGE', $cnt ? 'rule_cnt_all' : 'rule_all', $days),
            'over_limit' => $cnt ? self::say('SETTINGS_PAGE', 'rule_cnt_over', $limit) : self::say('SETTINGS_PAGE', 'rule_over', $limit, $days),
            default => self::SETTINGS_PAGE[$cnt ? 'rule_cnt_none' : 'rule_none'],
        };
    }

    /** What a reviewer's Not OK does to a kind of record, in a sentence. */
    public static function rejectRule(string $code, string $action): string
    {
        if ($action !== 'record') {
            return self::SETTINGS_PAGE['rule_reverse'];
        }
        return self::SETTINGS_PAGE[match ($code) {
            'PO' => 'rule_record_po',
            'CNT' => 'rule_record_cnt',
            default => 'rule_record',
        }];
    }

    /** One record of a kind ("Purchase order"), or many ("Purchase orders"); $fallback (document_type.name) for a kind without a word. */
    public static function docType(string $code, bool $many = false, ?string $fallback = null): string
    {
        return ($many ? self::DOC_TYPES : self::DOC_TYPE)[$code] ?? ($fallback ?? $code);
    }

    /**
     * A record as the screens name it (plan F099, F408): "PO-000001 – Elux Wholesale", "Order for Elux Wholesale (no number yet)",
     * "Cancellation of PO-000003 – Elux Wholesale", "Stock correction ADJ-000001", "Stock correction (no number yet)".
     * Document::label() stays: it names downloaded files and appears in service messages.
     *
     * @param string|null $cancels the number of the record this one cancels (a cancellation record), else null
     */
    public static function docTitle(string $type, ?string $number, ?string $supplier = null, ?string $cancels = null, ?string $typeName = null): string
    {
        $supplier = $supplier === null || trim($supplier) === '' ? null : $supplier;
        $who = $supplier === null ? '' : ' – ' . $supplier;
        if ($cancels !== null) {
            return sprintf(self::CHECKS['cancellation'], $cancels) . $who;
        }
        if ($type === 'PO' && $supplier !== null) {
            return $number === null ? sprintf(self::CHECKS['order_no_number'], $supplier) : $number . $who;
        }
        $name = self::docType($type, false, $typeName);
        return $number === null ? sprintf(self::CHECKS['record_no_number'], $name) : $name . ' ' . $number;
    }

    /** A setting's plain name (SETTING), else its key made readable ("reorder.new_thing" -> "New thing"). */
    /** A switch's value in words: its own (SETTING_BOOL), else Yes / No. */
    public static function settingBool(string $key, bool $on): string
    {
        return self::SETTING_BOOL[$key][$on ? 0 : 1] ?? self::SETTINGS_PAGE[$on ? 'yes' : 'no'];
    }

    public static function settingName(string $key): string
    {
        return self::SETTING[$key] ?? ucfirst(str_replace(['_', '.'], ' ', (string) substr($key, (int) strrpos('.' . $key, '.'))));
    }

    /** What a setting does (SETTING_HELP), else the migration's own description. */
    public static function settingHelp(string $key, string $fallback): string
    {
        return self::SETTING_HELP[$key] ?? $fallback;
    }

    /** The topic a setting is listed under (by its key's prefix; "Other" for none). */
    public static function settingTopic(string $key): string
    {
        $prefix = strstr($key, '.', true);
        return self::SETTING_TOPIC[$prefix === false ? $key : $prefix] ?? 'Other';
    }

    /**
     * Why this person cannot decide a check: the refusal code's words (REFUSAL), else the service's message (the API's,
     * shown as it is). @param array{code?: string, message?: string}|null $refusal
     */
    public static function refusal(?array $refusal): ?string
    {
        if ($refusal === null) {
            return null;
        }
        return self::REFUSAL[$refusal['code'] ?? ''] ?? ($refusal['message'] ?? null);
    }
}
