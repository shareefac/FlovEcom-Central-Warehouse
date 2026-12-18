<?php

declare(strict_types=1);

namespace CW\Auth;

use CW\CwException;

/**
 * THE single place that says what a role may do (docs/decisions.md I11). Pure: no database. A person holds
 * several roles (staff_role, 0007); what they may do is the union of the permissions of their roles, read
 * on every request (Sessions::resolve) and re-read by the services inside their write transactions.
 *
 * Routes are guarded by a permission (Ui\Router validates the name, Ui\Kernel::guarded checks it), never by
 * a role name, and the navigation (Ui\Sections) names each page with the same permission as its route, so a page a
 * person cannot open is neither shown nor served.
 *
 * Separation of duties (I12): `admin` manages people and roles and nothing else. It may be held together
 * with read-only roles only (ADMIN_COMPATIBLE); checkRoleSet() refuses anything else, so the person who
 * gives roles never posts, reviews or decides. A set that breaks the rule anyway (only possible through
 * admin SQL) is read fail-closed: the conflicting roles grant nothing while admin is held (effective()).
 *
 * The posting permissions (doc.<TYPE>.post) are proposals pending the owner's decisions 3 and 11 (I16); the Phase I-2
 * purchasing permissions (suppliers.*, purchasing.view, reorder.*) likewise (I40), the company details' (company.*, I90), the
 * item card's (catalogue.edit, I109), receiving's (receiving.view, incidents.*, I141) and the selling-mode switch's
 * (modes.set, I158). settings.manage (admin AND reviewer) is the owner's decision of 8 Oct 2026 (Y1): it overrides I12 for the
 * settings, rules and lists only.
 *
 * The People manager (0069; docs/decisions.md PM1-PM7; the owner, 16 Nov 2026: "i want you to build the option to create users, admin
 * roles etc for my cw account. so i can create users there"; 18 Nov 2026: "build it in so Fazil can create [staff] himself"): a job that
 * manages people (staff.view, staff.manage) and does nothing else, whatever the Roles and permissions page says (PEOPLE_MANAGER_TASKS,
 * but for one owner's act since CW-1277 (GV26): cancelling a draft delivery someone else keyed, only together with doc.GRN.post;
 * sanitise(), problems()). It is NOT Admin: it may go with any working job, so the owner keeps posting and reviewing, and every "never
 * admin" rule (Documents::mayPost, the read fail-closed of an admin set) is unchanged; Admin still goes only with the look-only jobs (I12).
 */
final class Permissions
{
    /**
     * Every role, in the order of the staff_role ENUM (0007's fourteen; 0069 added people_manager at the end, 0074 finance after it, 0077
     * delivery_bills after that, 0079 expenses after that, 0088 owner_view after that: CW-1198, docs/decisions.md OV1; 0107 bond_keeper after
     * that: CW-1279, docs/decisions.md BW6).
     */
    public const ROLES = ['viewer', 'mapper', 'mapping_lead', 'warehouse', 'manager', 'admin', 'buyer', 'purchasing_manager',
        'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant', 'auditor', 'people_manager', 'finance', 'delivery_bills', 'expenses',
        'owner_view', 'bond_keeper'];

    /** Shown on the People and roles screen. */
    public const DESCRIPTIONS = [
        'viewer' => 'reads the linking screens',
        'mapper' => 'links listings, new items, ignore, reject',
        'mapping_lead' => 'mapper + second approvals, Conflict band, bulk',
        'warehouse' => 'counts and the count gate (I-4)',
        'manager' => 'sell policies',
        'admin' => 'people and roles only; never posts, reviews or decides',
        'buyer' => 'suppliers, purchase orders, reorder list (I-2)',
        'purchasing_manager' => 'buyer + purchasing documents',
        'goods_in' => 'goods-in bench, receive deliveries (I-3)',
        'purchasing_desk' => 'receive + invoice, supplier invoices, returns, trade issues',
        'stock_controller' => 'counts, adjustments, write-offs (I-4)',
        'reviewer' => 'reviews documents posted by others, gives the blocking approvals',
        'accountant' => 'reads stock values, exports (I-5)',
        'auditor' => 'read-only everywhere, people and roles list',
        'people_manager' => 'adds people, sets their jobs, switches them on/off and resets their sign-in; may be combined with any job; with the '
            . 'right to receive goods, also cancels anyone\'s delivery not booked in yet (the owners, GV26)',
        'finance' => 'reads the profit on every order (0074): sale, buying cost, margin; changes nothing',
        'delivery_bills' => 'uploads the carriers\' delivery bills (DPD), replaces a bill with a corrected file, undoes an upload (0077)',
        'expenses' => 'adds, changes and deletes the expenses (invoices with their PDF) and the regular costs of each shop (0079)',
        'owner_view' => 'sees the Dashboard and the Profit section only; changes nothing; never with another job (0088)',
        'bond_keeper' => 'looks after the bonded warehouse: puts stock in, takes it out, moves and counts it there (0107)',
    ];

    /** The roles' groups on the People and roles form (every role in exactly one). */
    public const ROLE_GROUPS = [
        'Linking' => ['viewer', 'mapper', 'mapping_lead'],
        'Purchasing and receiving' => ['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk'],
        'Stock' => ['warehouse', 'manager', 'stock_controller', 'bond_keeper'],
        'Review and finance' => ['reviewer', 'accountant', 'auditor', 'finance', 'delivery_bills', 'expenses', 'owner_view'],
        'Admin' => ['admin', 'people_manager'],
    ];

    /** The only roles admin may be combined with: they read, they never act (I12). */
    public const ADMIN_COMPATIBLE = ['viewer', 'accountant', 'auditor'];

    /**
     * The jobs that only look, whatever the Roles and permissions page says: the read drops them from any task that changes something
     * (sanitise()) and the page refuses to give them one (problems(): `acting_job`). The look-only jobs admin may hold, and Finance (0074:
     * "reads the profit on every order; changes nothing"; the final review of 6d59eda, a-M7, PR111).
     */
    public const LOOK_ONLY = [...self::ADMIN_COMPATIBLE, 'finance', 'owner_view'];

    /**
     * The limited jobs (CW-1198, 0088; docs/decisions.md OV1-OV6; CW-1279, 0107: BW21-BW26): a job that does NOT hold what every other job holds
     * (catalogue.view, reference.view: Home, the items, the stock and the settings pages). The rules every limited job shares: held by nobody
     * together with another job (checkRoleSet(); a mixed set read anyway opens nothing: effective()), signed in only with a checked 6-digit code
     * (Auth\Login, Auth\Sessions::resolve: the session's code_at), never made with a password (Staff\StaffAdmin::create) or through a request
     * (Staff\RoleRequests). The rules each job has of its OWN (never one job's rule applied to the other; the Codex review of the bond plan, #15,
     * #20, R3-12): its task ceiling on the grant AND on the read (LIMITED_TASKS: sanitise(), problems() `owner_view_job` / `bond_keeper_job`),
     * its switch (Auth\RoleMap::SWITCHES: off, missing or unreadable = that job holds nothing), its open-to-all routes (Ui\Kernel::LIMITED_ROUTES),
     * its session limits (Auth\Sessions::limitsOf), whether it is a chat person (Chat\ChatPolicy), the session's identity (each session records
     * WHICH limited jobs it was issued for, LIMITED_BITS; any change of them ends every session of the person), and the server tool of the
     * business owner's job (bin/owner_view.php) touches that job only.
     *   owner_view   the business owner who looks (the owner, 30 Nov 2026): the Profit section and the Dashboard.
     *   bond_keeper  one login that sees only the bond (the owner, 18 Dec 2026: "with the only things we wants to see"): the Bond pages.
     */
    public const LIMITED = ['owner_view', 'bond_keeper'];

    /** The business owner's view-only job (CW-1198, 0088): the limited job bin/owner_view.php and Staff\StaffAdmin's enrolment of it name. */
    public const OWNER_VIEW = 'owner_view';

    /**
     * The bond keeper's job (CW-1279, 0107; docs/decisions.md BW6, BW21): a limited job (LIMITED) with its own ceiling (BOND_KEEPER_TASKS), switch
     * (staff.bond_keeper), routes (Home, the password, sign-out and the Bond pages its two permissions open) and session limits (the global ones).
     */
    public const BOND_KEEPER = 'bond_keeper';

    /**
     * Each limited job's bit in staff_session.for_limited (0088's column: 1 was "a limited job", i.e. the business owner's, so every session
     * issued before keeps its meaning): a session records the bits of the limited jobs its person held when it was issued, and it lives only
     * while they are exactly the bits held now (Auth\Sessions::resolve; the Codex review of the bond plan, #15: keeper -> owner_view keeps
     * hasLimited() true on both sides and must still end the session).
     */
    public const LIMITED_BITS = ['owner_view' => 1, 'bond_keeper' => 2];

    /** Every job but the limited ones and the bond keeper: what catalogue.view and reference.view are held by (Home, the items, the stock, the settings pages). */
    public const EVERYONE = ['viewer', 'mapper', 'mapping_lead', 'warehouse', 'manager', 'admin', 'buyer', 'purchasing_manager',
        'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant', 'auditor', 'people_manager', 'finance', 'delivery_bills', 'expenses'];

    /**
     * Everything the business owner's job (owner_view) may ever do, whatever the Roles and permissions page or a stored row says (OV2): the
     * Profit pages and the Dashboard (profit.view), the expenses, regular costs and card fees (expenses.view) and the delivery bills
     * (delivery.view), all to look at. A fourth is a code change with its own review, never a tick (the Codex review of the plan, H1: a
     * ".view" permission is not always harmless).
     */
    public const OWNER_VIEW_TASKS = ['profit.view', 'expenses.view', 'delivery.view'];

    /**
     * Everything the bond keeper's job may ever do, whatever the Roles and permissions page or a stored row says (CW-1279, BW21; PLAN s4, R3-12):
     * look at the bond (bond.view) and put stock in, take it out, move and count it (bond.record). Never the set-up (places, admitted items, the
     * shops' switch) or a correction: those are the stock controller's.
     */
    public const BOND_KEEPER_TASKS = ['bond.view', 'bond.record'];

    /** Each limited job's ceiling (sanitise(), problems()): a task outside its own list is never held by it, whatever a row says. */
    public const LIMITED_TASKS = ['owner_view' => self::OWNER_VIEW_TASKS, 'bond_keeper' => self::BOND_KEEPER_TASKS];

    /**
     * Everything the People manager does (PM3): the people screens and what every job reads, and nothing else, whatever the Roles and
     * permissions page says: the read drops it from any other task (sanitise()), the page refuses to give it one (problems():
     * `people_manager_job`), and it keeps these (staff.view REQUIRED, the rest LOCKED). CW-1277 (GV26; the owner, CW chat 17 Dec 2026:
     * "fazil should have the option regardless who havee done it"): the People manager = the owners' logins, and the one owner's act it
     * adds, deliveries.cancel (cancel a draft delivery someone else keyed), works only beside doc.GRN.post, so a People manager who does
     * not receive goods still cancels nothing (GoodsReceipts::cancel / mayCancel ask for both).
     */
    public const PEOPLE_MANAGER_TASKS = ['catalogue.view', 'staff.view', 'staff.manage', 'reference.view', 'deliveries.cancel'];

    /**
     * The guarded jobs (Admin\ApprovalRules::GUARDED_ROLES): giving one, setting a person up with one and resetting the sign-in of a
     * person who holds one wait for a reviewer's OK while the owner has approvals.staff_grant / approvals.staff_reset on. Admin and
     * Reviewer, and the People manager (PM5: it gives access like Admin).
     */
    public const GUARDED = ['admin', 'reviewer', 'people_manager'];

    /** permission => the roles that hold it. */
    public const MAP = [
        // Every job but the limited ones (CW-1198, OV2): the business owner's job has no Home, items, stock or settings pages.
        'catalogue.view' => self::EVERYONE,
        'linking.view' => ['viewer', 'mapper', 'mapping_lead', 'warehouse', 'manager', 'admin', 'auditor'],
        'mapping.decide' => ['mapper', 'mapping_lead'],
        'mapping.approve' => ['mapping_lead'],
        // The people screens (IM1, I13): the Admin, and the People manager (PM1-PM7) who adds and manages people beside their other jobs.
        'staff.view' => ['admin', 'auditor', 'people_manager'],
        'staff.manage' => ['admin', 'people_manager'],
        'reference.view' => self::EVERYONE,
        'documents.view' => ['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant',
            'auditor', 'manager', 'warehouse'],
        'documents.review' => ['reviewer'],
        'documents.approve' => ['reviewer'],
        'accounts.view' => ['accountant', 'auditor'],
        'doc.PO.post' => ['buyer', 'purchasing_manager'],
        'doc.GRN.post' => ['goods_in', 'purchasing_desk', 'purchasing_manager'],
        // CW-1277 (GV26; the owner, CW chat 17 Dec 2026: "fazil should have the option regardless who havee done it"): cancelling a draft
        // delivery someone else keyed, while they still receive goods. The People manager = the owners' logins (PEOPLE_MANAGER_TASKS, LOCKED);
        // it adds to doc.GRN.post (GoodsReceipts::cancel and ::mayCancel check both), never on its own.
        'deliveries.cancel' => ['people_manager'],
        'doc.SINV.post' => ['purchasing_desk', 'purchasing_manager'],
        'doc.DN.post' => ['purchasing_desk', 'purchasing_manager'],
        'doc.CNT.post' => ['stock_controller', 'warehouse'],
        'doc.ADJ.post' => ['stock_controller'],
        'doc.WO.post' => ['stock_controller'],
        'doc.TRD.post' => ['purchasing_desk', 'purchasing_manager'],
        // Pack A1 (docs/decisions.md SO9; provisional, owner to confirm): a stock in (opening stock, found stock, a trade customer's
        // return) and a stock out (samples, staff use, trade sales, goods sent for repair) are the stock controller's and the purchasing
        // desk's (the desk keys trade sales and returns today); an adjustment stays the stock controller's (doc.ADJ.post, I16); a
        // transfer between warehouses or places is the stock controller's and the warehouse's (who moves the stock); a release from
        // another account's warehouse is a purchase from that account: the purchasing desk and manager, and the stock controller.
        // accounts.pay records (and reverses) a payment to that account: the purchasing desk and manager. Never admin (I12).
        'doc.SIN.post' => ['stock_controller', 'purchasing_desk'],
        'doc.SOUT.post' => ['stock_controller', 'purchasing_desk'],
        'doc.TRF.post' => ['stock_controller', 'warehouse'],
        'doc.REL.post' => ['purchasing_desk', 'purchasing_manager', 'stock_controller'],
        'accounts.pay' => ['purchasing_desk', 'purchasing_manager'],
        // Phase I-2 (docs/decisions.md I40): suppliers (IM4), purchase orders (IM5), the reorder list and its sales history (IM9).
        // doc.PO.post (buyer, purchasing_manager) covers drafting, approving (posting), sending, cancelling, amending, closing
        // and importing PO lines. A supplier is approved by a reviewer who did not create, ask for or last change it.
        'suppliers.view' => ['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant', 'auditor',
            'manager'],
        'suppliers.manage' => ['buyer', 'purchasing_manager'],
        'suppliers.approve' => ['reviewer'],
        'purchasing.view' => ['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'reviewer', 'accountant', 'auditor', 'manager'],
        'reorder.view' => ['buyer', 'purchasing_manager', 'reviewer', 'auditor', 'manager'],
        'reorder.manage' => ['buyer', 'purchasing_manager'],
        // The company details printed on every PO (I90, provisional: owner to confirm): everyone reads them (reference.view); a
        // reviewer (the owner's role) adds, changes and confirms them and reviews another reviewer's change; never admin (I12).
        'company.edit' => ['reviewer'],
        'company.confirm' => ['reviewer'],
        // The item card (IM3, I100-I112; provisional, owner to confirm): everyone reads cards and barcodes (catalogue.view); the
        // catalogue work (the legal fields, accepting proposals, confirming a card, the barcodes, the barcode review, the CSV
        // import) is mapping_lead, stock_controller and purchasing_manager; never admin (I12).
        'catalogue.edit' => ['mapping_lead', 'stock_controller', 'purchasing_manager'],
        // Receiving (IM6, I-3; docs/decisions.md I141; provisional, owner to confirm). doc.GRN.post (goods_in, purchasing_desk,
        // purchasing_manager: I16) keys a receipt (its creator), does the goods-in bench check (anyone holding it) and posts;
        // receiving.view reads the receipts; incidents.view reads the incident register, incidents.resolve closes an incident
        // with a note (the units themselves leave VERIFY / UNSTAMPED through IM2's documents). Never admin (I12).
        'receiving.view' => ['goods_in', 'purchasing_desk', 'purchasing_manager', 'stock_controller', 'reviewer', 'accountant', 'auditor', 'manager'],
        'incidents.view' => ['goods_in', 'purchasing_desk', 'purchasing_manager', 'stock_controller', 'reviewer', 'auditor', 'manager'],
        'incidents.resolve' => ['purchasing_desk', 'purchasing_manager', 'stock_controller'],
        // The selling-mode switch (IM10, I-3; docs/decisions.md I158; provisional, owner to confirm): the mode CW writes on each
        // website for a legacy item (a receipt's line sets it too, doc.GRN.post). The people who set modes on ERPNext invoice lines
        // and item saves today (the purchasing desk and managers), the stock controller, and the manager (sell policies). Never admin.
        'modes.set' => ['purchasing_desk', 'purchasing_manager', 'stock_controller', 'manager'],
        // The set-it-yourself pack (0019; docs/decisions.md Y1, the owner's decision of 8 Oct 2026): settings, approval rules, reason
        // codes, warehouses and their places are changed on the screens by an admin AND a reviewer (the owner and Fazil). This
        // overrides I12 for settings only: Admin still never posts, reviews or decides stock or matching. Everyone reads them
        // (reference.view).
        'settings.manage' => ['admin', 'reviewer'],
        // The audit log (G07): read only, for the people who check and the admin.
        'audit.view' => ['admin', 'reviewer', 'auditor', 'accountant'],
        // The websites' status and the nightly safety checks (G05, G36): read only.
        'system.view' => ['admin', 'reviewer', 'auditor', 'manager'],
        // A reviewer's OK of a grant of Admin or Reviewer, while the owner has that rule on (approvals.staff_grant, Y25).
        'staff.approve' => ['reviewer'],
        // ---- Pack D (docs/decisions.md PD2; provisional, owner to confirm): Stock › Sales, read only. Each store's orders, what
        // waits to be sent and what came back or was cancelled: the warehouse and stock jobs, buying and the desk (returns), the
        // reviewer, the accountant and the auditor, and the viewer (a read-only job). Not the matching jobs (their work is the
        // links) and not admin (people and roles only, I12). Its own permission, so that the roles screen can change it alone. ----
        'sales.view' => ['viewer', 'warehouse', 'manager', 'buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer',
            'accountant', 'auditor'],
        // ---- end of pack D ----
        // ---- Pack B, Item Management (docs/decisions.md PB2, PB4, PB9; provisional, owner to confirm). Never admin (I12).
        // items.create: an item made by hand (Q10), by the catalogue team (the holders of catalogue.edit), who also fill in its card
        // and barcodes. families.manage: product families (Q4), by the catalogue team and the buyers (buyers think in products).
        // doc.RPK.post: a Repack (Q3) is a stock move in the warehouse, by the people who move stock (as a transfer, doc.TRF.post).
        // A pack item's definition (Products > Multipacks) is catalogue.edit's, like a barcode's units per scan.
        'items.create' => ['mapping_lead', 'stock_controller', 'purchasing_manager'],
        'families.manage' => ['mapping_lead', 'stock_controller', 'purchasing_manager', 'buyer'],
        'doc.RPK.post' => ['stock_controller', 'warehouse'],
        // ---- end of pack B
        // --- Pack C (IM7; docs/decisions.md PC7; provisional, owner to confirm). Supplier invoices and credit notes are the purchasing
        // desk's and manager's (doc.SINV.post since I16; doc.SCN.post the same people); invoices.view reads them, the "To match" list and
        // the deliveries not invoiced yet (buyers, the desk, managers, reviewers, the accountant, the auditor; not goods in: money);
        // invoices.accept accepts the differences of an invoice that does not match (the desk, the purchasing manager, a reviewer; a
        // second person only while approvals.invoice_accept_other is on). Returns to the supplier stay doc.DN.post (the desk and the
        // purchasing manager, I16); returns.view reads them, goods in and the stock controller too (they pack the goods). Never admin.
        'doc.SCN.post' => ['purchasing_desk', 'purchasing_manager'],
        'invoices.view' => ['buyer', 'purchasing_manager', 'purchasing_desk', 'reviewer', 'accountant', 'auditor', 'manager'],
        'invoices.accept' => ['purchasing_desk', 'purchasing_manager', 'reviewer'],
        'returns.view' => ['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'accountant', 'auditor', 'manager'],
        // --- end of pack C
        // ---- Pack F (go-live; docs/decisions.md PF5; provisional, owner to confirm) -------------------------------------------------
        // The stores' queues on Approvals › From the stores: what the ERPNext relay could not place, ERPNext's corrections and mode
        // changes, and the oversold orders. Everyone who reads records looks (queues.view); the go-live plan names the purchasing desk
        // with a stand-in, the stock controller and the reviewer for them (part 9, list A16). Each action is re-checked by its service
        // (CW\Queues\*) inside its transaction; never admin (I12).
        'queues.view' => ['buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer', 'auditor', 'manager', 'accountant'],
        // A line to place: book it on the item a person picks (the people who book deliveries and stock today).
        'queues.suspense' => ['purchasing_desk', 'purchasing_manager', 'stock_controller'],
        // An ERPNext correction changes the stock figure without a count: the stock controller's.
        'queues.corrections' => ['stock_controller'],
        // A selling-mode change: the people who set modes (modes.set, I158).
        'queues.modes' => ['purchasing_desk', 'purchasing_manager', 'stock_controller', 'manager'],
        // An oversold order: the people who sort it out with the customer and the stock.
        'queues.oversell' => ['purchasing_desk', 'purchasing_manager', 'stock_controller', 'manager'],
        // ---- end of pack F -----------------------------------------------------------------------------------------------------------
        // ---- Pack E (docs/decisions.md PE1; provisional, owner to confirm): the Reports tabs. reports.view reads Stock by Store, Sales by
        // Store, Low Stock and Slow stock (figures of stock and sales, no money); values.view reads Stock Value (pounds). Both read only.
        'reports.view' => ['warehouse', 'manager', 'buyer', 'purchasing_manager', 'goods_in', 'purchasing_desk', 'stock_controller', 'reviewer',
            'accountant', 'auditor'],
        'values.view' => ['purchasing_manager', 'reviewer', 'accountant', 'auditor'],
        // ---- end Pack E
        // ---- Pack H (0038; docs/decisions.md PH13, provisional, owner to confirm). Hand-overs (TRD, IM11): doc.TRD.post above (the
        // purchasing desk and manager key trade sales today) makes, finishes and cancels them; documents.view reads them. The customer
        // list and its remembered prices (handovers.customers) and the payments received from a customer (handovers.pay): the same two
        // jobs. The duty register (IM13, duty.view): who reads receipts and incidents, and the accountant. Never admin (I12). ----
        'handovers.customers' => ['purchasing_desk', 'purchasing_manager'],
        'handovers.pay' => ['purchasing_desk', 'purchasing_manager'],
        'duty.view' => ['goods_in', 'purchasing_desk', 'purchasing_manager', 'stock_controller', 'reviewer', 'accountant', 'auditor', 'manager'],
        // ---- end of pack H ----
        // CW-1259 (0101; docs/decisions.md PH29): take-backs (TRB, stock bought back from one of our shops): the jobs that keep hand-overs
        // (0101 seeds the stored row from doc.TRD.post's); documents.view reads them. Never admin (I12).
        'doc.TRB.post' => ['purchasing_desk', 'purchasing_manager'],
        // ---- Profit step 1 (0074; docs/decisions.md PR23): the Profit section, read only: what each order was sold for, what it cost to buy
        // and the margin. Only the Finance job holds it, and nobody has that job until the owner says who (he names them).
        // CW-1198 (0088, OV2): the business owner's job too; production's stored row names finance only, so the job is added on the read
        // (REQUIRED), as the People manager on staff.view (PM3): no stored row is changed.
        'profit.view' => ['finance', 'owner_view'],
        // ---- Delivery cost in profit, step 2 part 1 (0077; docs/decisions.md DL15): the carriers' bills. Finance and the new job look at them
        // (Profit > Delivery bills); only the new job uploads a bill, replaces it with a corrected file or undoes an upload. Admin gives the
        // job and never holds the upload itself (I12: admin acts on people and roles only). Nobody has the job until the owner says who.
        'delivery.view' => ['finance', 'delivery_bills', 'owner_view'],
        'delivery.upload' => ['delivery_bills'],
        // ---- CW-1150 (0079; docs/decisions.md EX12): the expenses and the regular costs. Finance and the new job look at them (Profit > Expenses,
        // Profit > Regular costs); only the new job adds, changes and deletes them (as the delivery bills: a job of its own, Finance only looks).
        // Admin gives the job and never holds the edit itself (I12). Nobody has the job until the owner says who (staff 1 and 2 at go-live).
        'expenses.view' => ['finance', 'expenses', 'owner_view'],
        'expenses.edit' => ['expenses'],
        // CW-1198 (0088; docs/decisions.md OV7; the owner's Q1, 30 Nov 2026): the scanned file of an expense (its PDF or photo) and the deleted
        // records of the expenses, regular costs and card fees: the people who open them today (Finance and the Expenses job), not the business
        // owner's job. Look only, LOCKED.
        'papers.view' => ['finance', 'expenses'],
        // ---- CW-1279 (0107; docs/decisions.md BW6; PLAN s4): the bonded warehouse. bond.view reads its pages; bond.record puts stock in, takes it
        // out, moves and counts it; bond.setup adds places, admits items and switches the shops' view of the bond; bond.correct puts a recording
        // mistake right and puts an item in a second time. The stock controller (the owners' logins, staff 1 and 2) holds all four, the bond
        // keeper view and record only. Never admin or the People manager (sanitise()). Stored rows (0107), so the Roles page may move them.
        'bond.view' => ['stock_controller', 'bond_keeper'],
        'bond.record' => ['stock_controller', 'bond_keeper'],
        'bond.setup' => ['stock_controller'],
        'bond.correct' => ['stock_controller'],
    ];

    /** The screens not built yet (Phase I-4 to I-6; receiving is built, IM6; stock counts since pack A2a; supplier invoices and returns since pack C): Home names the ones the person's jobs will use (Ui\Words::COMING_LATER). */
    public const COMING_LATER = [
        // Pack H: 'trade' (doc.TRD.post) is built: Stock > Hand-overs.
        ['key' => 'values', 'perm' => 'accounts.view'],
    ];

    /**
     * Whether the roles hold $perm. An unknown permission is a programming error (a typo must fail loudly,
     * never read as "no").
     *
     * @param list<string> $roles
     */
    public static function can(array $roles, string $perm): bool
    {
        $holders = self::map()[$perm] ?? throw new \InvalidArgumentException("unknown permission {$perm}");
        return array_intersect(self::effective($roles), $holders) !== [];
    }

    /** @param list<string> $roles @return list<string> every permission the roles hold, in MAP order */
    public static function permissionsOf(array $roles): array
    {
        $have = self::effective($roles);
        $out = [];
        foreach (self::map() as $perm => $holders) {
            if (array_intersect($have, $holders) !== []) {
                $out[] = $perm;
            }
        }
        return $out;
    }

    /**
     * Validates a role set someone is about to give a person, and returns it sorted and without duplicates.
     * 400 bad_role (unknown), 422 no_roles (empty: deactivate the person instead), 422 role_conflict (admin
     * with a role outside ADMIN_COMPATIBLE, I12).
     *
     * @param array<mixed> $roles
     * @return list<string>
     */
    public static function checkRoleSet(array $roles): array
    {
        $set = [];
        foreach ($roles as $r) {
            if (!is_string($r) || !in_array($r, self::ROLES, true)) {
                throw new CwException('bad_role', 'a role must be one of ' . implode(', ', self::ROLES), 400,
                    ['role' => is_scalar($r) ? mb_substr((string) $r, 0, 40) : gettype($r)]);
            }
            $set[$r] = true;
        }
        $set = array_keys($set);
        sort($set);
        if ($set === []) {
            throw new CwException('no_roles', 'a person needs at least one role (to take every role away, deactivate the person instead)', 422);
        }
        if (in_array('admin', $set, true)) {
            $conflict = array_values(array_diff($set, ['admin'], self::ADMIN_COMPATIBLE));
            if ($conflict !== []) {
                throw new CwException('role_conflict', 'admin cannot be combined with ' . implode(', ', $conflict)
                    . ': the person who manages people and roles never posts, reviews or decides', 422, ['conflict' => $conflict]);
            }
        }
        // A limited job is held alone (OV3; BW21): with another job it would either give the other job's pages to the business owner (or the bond
        // keeper) or take Home and the settings from the other job; two limited jobs together likewise (each its own ceiling and routes).
        $limited = array_values(array_intersect($set, self::LIMITED));
        if ($limited !== [] && count($set) > 1) {
            $conflict = array_values(array_diff($set, [$limited[0]]));
            throw new CwException('role_conflict', $limited[0] . ' cannot be combined with ' . implode(', ', $conflict)
                . ($limited[0] === self::BOND_KEEPER ? ': the bond keeper\'s job is held alone' : ': the business owner\'s job is held alone'), 422,
                ['conflict' => $conflict, 'limited' => $limited[0]]);
        }
        return $set;
    }

    /** @param list<string> $roles @return list<string> the COMING_LATER keys the roles will use */
    public static function comingLater(array $roles): array
    {
        $out = [];
        foreach (self::COMING_LATER as $i) {
            if (self::can($roles, $i['perm'])) {
                $out[] = $i['key'];
            }
        }
        return $out;
    }

    /**
     * The roles Admin switches off (I12): a set holding admin with a role outside ADMIN_COMPATIBLE reads fail-closed, so those
     * roles grant nothing (effective()). Pure; the screens say so in words (Ui\Words::switchedOffNote, the "(off)" marks).
     *
     * @param list<string> $roles
     * @return list<string> in the order given
     */
    public static function switchedOff(array $roles): array
    {
        return array_values(array_diff($roles, self::adminEffective($roles)));
    }

    /**
     * Whether the roles are a limited job held with another job (never written by CW: a restore or SQL only), which opens nothing at all
     * (effective(); OV3): the People page says so and bin/invariants.php reports it.
     *
     * @param list<string> $roles
     */
    public static function mixedLimited(array $roles): bool
    {
        return array_intersect($roles, self::LIMITED) !== [] && count(array_unique($roles)) > 1;
    }

    /**
     * Whether the roles would hold $perm without the Admin rule: true when it is Admin alone that keeps it from them (the
     * 403 then names the fix instead of the jobs that hold it).
     *
     * @param list<string> $roles
     */
    public static function blockedByAdmin(array $roles, string $perm): bool
    {
        $off = self::switchedOff($roles);
        return $off !== [] && !self::can($roles, $perm) && self::can($off, $perm);
    }

    // ---- Pack E: the map in the database (role_permission, 0034; docs/decisions.md PE2-PE8) ---------------------------------------------
    //
    // Who holds what is kept in role_permission (one row per permission), changed on Settings › Users › Roles and permissions
    // (Admin\RolePermissions) and read on every request (Auth\RoleMap::load, from Ui\Kernel and Staff\StaffRoles::active). MAP above is
    // what 0034 seeded, and the DEFAULT of a permission that has no row yet: a permission another change adds to MAP later works at once
    // with the holders written there, and gets its row the first time someone changes it on the screen (PE3). A permission's row, once
    // there, wins over MAP. The rules below hold whatever the table says (sanitise(): read fail-closed) and are what the screen refuses
    // (problems()). A permission is read-only when its key ends in ".view" (isReadOnly(): a key that changes anything never does).

    /**
     * Never changed on the screen (MAP wins over any row): what every job needs (Home, the settings pages), the security core (who
     * manages people, settings and the reviewer's OK), and the permissions other code reads by job name (the matching leads of
     * DecisionService and KeySample; the company checks of CompanyDetails and CompanyInvariants).
     */
    public const LOCKED = ['catalogue.view', 'reference.view', 'staff.manage', 'settings.manage', 'staff.approve', 'mapping.decide', 'mapping.approve',
        'company.edit', 'company.confirm',
        // 0077: the delivery bills, held as MAP says whatever the Roles page or a stored row says (the owner's decision; the final review, astra
        // item 1; docs/decisions.md DL31).
        'delivery.view', 'delivery.upload',
        // 0079: the expenses, held as MAP says whatever the Roles page or a stored row says, as the delivery bills' (docs/decisions.md EX12).
        'expenses.view', 'expenses.edit',
        // 0088: the scans and deleted records (OV7).
        'papers.view',
        // CW-1277 (GV26): the owners' cancel of anyone's draft delivery, held by the People manager only; no row (as papers.view: read as MAP).
        'deliveries.cancel'];
    /**
     * The guarded jobs keep these whatever the screen says: an admin and a People manager see the people (production's row of 0034 for
     * staff.view names admin and auditor only: the People manager is added on the read, PM3); a reviewer can give the checks and the OKs.
     */
    public const REQUIRED = ['staff.view' => ['admin', 'people_manager'], 'documents.review' => ['reviewer'], 'documents.approve' => ['reviewer'],
        'suppliers.approve' => ['reviewer'], 'profit.view' => ['owner_view'],
        // CW-1279 (BW21): the bond keeper always looks at the bond (its job's first page); the Roles page cannot take it away (the switch can).
        'bond.view' => ['bond_keeper']];

    /** @var array<string, list<string>>|null the map read from the database (null: MAP) */
    private static ?array $live = null;
    /** @var array<string, list<string>>|null MAP, each permission's holders in ROLES order */
    private static ?array $defaults = null;
    /**
     * Which limited jobs (LIMITED) hold anything now: each job's own switch (Auth\RoleMap::SWITCHES: staff.owner_view, staff.bond_keeper) read
     * with the stored map (Auth\RoleMap::load, on every request and inside every service's re-read). A job is off until something reads its
     * switch `on` (fail-closed: a tool that never read it gives the job nothing; OV5, BW22).
     *
     * @var array<string, bool> job => on
     */
    private static array $limitedOn = [];
    /** @var array<string, list<string>>|null the map in force with the switched-off limited jobs taken out, built once per map and switches */
    private static ?array $limitedOffMap = null;

    /** Whether a permission only lets a person look (its key ends in ".view"). */
    public static function isReadOnly(string $perm): bool
    {
        return str_ends_with($perm, '.view');
    }

    /**
     * The map in force: permission => its holders in ROLES order, in MAP's order. While the switch staff.owner_view is not `on` (useLimited())
     * the limited jobs hold nothing (OV5).
     *
     * @return array<string, list<string>>
     */
    public static function map(): array
    {
        $map = self::$live ?? self::defaults();
        $off = array_values(array_filter(self::LIMITED, static fn (string $job): bool => (self::$limitedOn[$job] ?? false) !== true));
        if ($off === []) {
            return $map;
        }
        return self::$limitedOffMap ??= array_map(static fn (array $holders): array => array_values(array_diff($holders, $off)), $map);
    }

    /**
     * Puts the switches of EVERY limited job in force for this process at once (tests; a schema before 0088 reads all off). Off: the limited
     * jobs hold no permission at all, whatever the map says (OV5).
     */
    public static function useLimited(bool $on): void
    {
        self::useLimitedSwitches(array_fill_keys(self::LIMITED, $on));
    }

    /**
     * Puts each limited job's own switch in force for this process (Auth\RoleMap::load reads them: `on` and nothing else is on). A job not named
     * is off. BW22: the business owner's switch never switches the bond keeper's job, nor the other way round.
     *
     * @param array<string, bool> $on job => on
     */
    public static function useLimitedSwitches(array $on): void
    {
        $set = [];
        foreach (self::LIMITED as $job) {
            $set[$job] = ($on[$job] ?? false) === true;
        }
        self::$limitedOn = $set;
        self::$limitedOffMap = null;
    }

    /** Whether a limited job ($job; the business owner's by default, as before 0107) holds its permissions now (useLimitedSwitches()). */
    public static function limitedOn(string $job = self::OWNER_VIEW): bool
    {
        if (!in_array($job, self::LIMITED, true)) {
            throw new \InvalidArgumentException("{$job} is not a limited job");
        }
        return (self::$limitedOn[$job] ?? false) === true;
    }

    /** @param list<string> $roles Whether the roles hold a limited job (LIMITED: owner_view, bond_keeper), whatever the switches say. */
    public static function hasLimited(array $roles): bool
    {
        return array_intersect($roles, self::LIMITED) !== [];
    }

    /** @param list<string> $roles @return list<string> the limited jobs among the roles, in LIMITED's order ([] none; two only in a set SQL wrote) */
    public static function limitedJobs(array $roles): array
    {
        return array_values(array_intersect(self::LIMITED, $roles));
    }

    /**
     * The bits of the limited jobs the roles hold (LIMITED_BITS; 0: none): what a session records when it is issued and must still match
     * (Auth\Sessions::resolve, Staff\StaffAdmin::endSessionsOnLimitedChange).
     *
     * @param list<string> $roles
     */
    public static function limitedMask(array $roles): int
    {
        $mask = 0;
        foreach (self::LIMITED_BITS as $job => $bit) {
            if (in_array($job, $roles, true)) {
                $mask |= $bit;
            }
        }
        return $mask;
    }

    /** @return array<string, list<string>> MAP (what 0034 seeded, and the default of a permission with no row), holders in ROLES order */
    public static function defaults(): array
    {
        if (self::$defaults === null) {
            self::$defaults = [];
            foreach (self::MAP as $perm => $holders) {
                self::$defaults[$perm] = self::ordered($holders);
            }
        }
        return self::$defaults;
    }

    /** @return list<string> the jobs that hold $perm now, in ROLES order; an unknown permission throws */
    public static function holders(string $perm): array
    {
        return self::map()[$perm] ?? throw new \InvalidArgumentException("unknown permission {$perm}");
    }

    /**
     * Puts the map read from role_permission in force for this process (Auth\RoleMap::load); null puts MAP back (tests). Every
     * permission of MAP is kept, in MAP's order: one without a row reads as MAP says, a row for a permission MAP does not have is
     * ignored, and every permission's holders are sanitised.
     *
     * @param array<string, list<string>>|null $stored permission => the jobs its row names
     */
    public static function useStored(?array $stored): void
    {
        self::$limitedOffMap = null;
        if ($stored === null) {
            self::$live = null;
            return;
        }
        $map = [];
        foreach (self::MAP as $perm => $default) {
            $map[$perm] = self::sanitise($perm, $stored[$perm] ?? $default);
        }
        self::$live = $map;
    }

    /**
     * Nothing allowed: every permission of MAP held by no job (Auth\RoleMap after a failed read, review finding 2, PE17). Even a caller
     * that went on after the failure gets no permission from the code's defaults.
     */
    public static function denyAll(): void
    {
        self::$live = array_fill_keys(array_keys(self::MAP), []);
        self::$limitedOffMap = null;
    }

    /**
     * The powers the code keeps for the guarded jobs (Admin, Reviewer and People manager: GUARDED, Admin\ApprovalRules::GUARDED_ROLES):
     * every permission whose holders in MAP are among them only (managing people and settings, the reviewer's OKs and checks). A job
     * given one of these on the screen is guarded like them (ApprovalRules::guardedRoles, review finding 1, PE16).
     *
     * @return list<string>
     */
    public static function guardedPowers(): array
    {
        return array_keys(array_filter(self::MAP, static fn (array $holders): bool => array_diff($holders, self::GUARDED) === []));
    }

    /**
     * The holders a permission may have, fail-closed (what the table says is never more than the screen allows): unknown jobs are
     * dropped; a LOCKED permission is held as MAP says; a permission that acts is never held by admin or by the look-only jobs admin
     * may be combined with (I12); the People manager holds nothing outside PEOPLE_MANAGER_TASKS (PM3); the REQUIRED holders are always
     * there.
     *
     * @param list<mixed> $holders
     * @return list<string> in ROLES order
     */
    public static function sanitise(string $perm, array $holders): array
    {
        if (in_array($perm, self::LOCKED, true)) {
            return self::ordered(self::MAP[$perm] ?? []);
        }
        $set = array_values(array_filter($holders, static fn (mixed $r): bool => is_string($r) && in_array($r, self::ROLES, true)));
        if (!self::isReadOnly($perm)) {
            $set = array_values(array_diff($set, ['admin'], self::LOOK_ONLY));
        }
        if (!in_array($perm, self::PEOPLE_MANAGER_TASKS, true)) {
            $set = array_values(array_diff($set, ['people_manager']));
        }
        // Each limited job holds nothing outside its own ceiling, whatever a stored row says (OV2; the Codex review of the plan, H1; BW21: the
        // business owner's three, the bond keeper's two, each job its own).
        foreach (self::LIMITED_TASKS as $job => $tasks) {
            if (!in_array($perm, $tasks, true)) {
                $set = array_values(array_diff($set, [$job]));
            }
        }
        $out = self::ordered([...$set, ...(self::REQUIRED[$perm] ?? [])]);
        // A stored row that leaves the task to the limited jobs alone (a restore of old rows: "profit.view = owner_view") is never read as it
        // is: the task is held as the code's map says, so Finance keeps it and the switch turned off still leaves a holder (problems()'s
        // no_holders rule, on the read too; the final review of f2b4b0c3, astra 15). The screen refuses to save such a row.
        if (array_intersect($out, self::LIMITED) !== [] && array_diff($out, self::LIMITED) === []) {
            return self::ordered([...(self::MAP[$perm] ?? []), ...(self::REQUIRED[$perm] ?? [])]);
        }
        return $out;
    }

    /**
     * What is wrong with giving $perm to exactly $holders (the screen's refusals, Admin\RolePermissions), as codes in this order:
     * `unknown_permission`, `locked` (never changed on the screen), `bad_role` (not a job), `no_holders` (every task needs a job that
     * does it), `acting_job` (admin or a look-only job given a permission that changes something: I12), `people_manager_job` (the
     * People manager given a task outside PEOPLE_MANAGER_TASKS: PM3), `required` (a guarded job's own permission taken away). [] when
     * it is allowed.
     *
     * @param list<mixed> $holders
     * @return list<string>
     */
    public static function problems(string $perm, array $holders): array
    {
        if (!isset(self::MAP[$perm])) {
            return ['unknown_permission'];
        }
        if (in_array($perm, self::LOCKED, true)) {
            return ['locked'];
        }
        $out = [];
        foreach ($holders as $r) {
            if (!is_string($r) || !in_array($r, self::ROLES, true)) {
                return ['bad_role'];
            }
        }
        if ($holders === []) {
            $out[] = 'no_holders';
        }
        if (!self::isReadOnly($perm) && array_intersect($holders, ['admin', ...self::LOOK_ONLY]) !== []) {
            $out[] = 'acting_job';
        }
        if (in_array('people_manager', $holders, true) && !in_array($perm, self::PEOPLE_MANAGER_TASKS, true)) {
            $out[] = 'people_manager_job';
        }
        // The business owner's job never gets a fourth task, a ".view" one included (OV2), nor the bond keeper's a third (BW21), and every task
        // keeps a holder outside the limited jobs: a limited job's switch turned off would otherwise leave nobody with it (the Codex review of the
        // plan, round 2, M2).
        foreach (self::LIMITED_TASKS as $job => $tasks) {
            if (in_array($job, $holders, true) && !in_array($perm, $tasks, true)) {
                $out[] = $job . '_job';
            }
        }
        if ($holders !== [] && array_diff($holders, self::LIMITED) === [] && !in_array('no_holders', $out, true)) {
            $out[] = 'no_holders';
        }
        if (array_diff(self::REQUIRED[$perm] ?? [], $holders) !== []) {
            $out[] = 'required';
        }
        return $out;
    }

    /**
     * $holders of $perm in the order the code lists them (MAP), then any other job in ROLES order: the sentences that name the jobs
     * (Ui\Words::whoCan) read as they always did while the map is unchanged.
     *
     * @param list<string> $holders
     * @return list<string>
     */
    public static function inCodeOrder(string $perm, array $holders): array
    {
        $code = self::MAP[$perm] ?? [];
        $rank = static fn (string $r): int => ($i = array_search($r, $code, true)) !== false ? (int) $i : 100 + (int) array_search($r, self::ROLES, true);
        $out = self::ordered($holders);
        usort($out, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));
        return $out;
    }

    /** @param list<mixed> $roles @return list<string> the known jobs among $roles, once each, in ROLES order */
    public static function ordered(array $roles): array
    {
        return array_values(array_filter(self::ROLES, static fn (string $r): bool => in_array($r, $roles, true)));
    }
    // ---- end Pack E

    /**
     * The roles that count: all of them, except that a set holding admin together with a role outside
     * ADMIN_COMPATIBLE (never written by CW: checkRoleSet refuses it) counts only admin and the compatible ones.
     *
     * @param list<string> $roles
     * @return list<string>
     */
    private static function effective(array $roles): array
    {
        // A limited job with any other job (never written by CW: checkRoleSet refuses it; a restore or SQL only) counts as NO job at all,
        // fail-closed both ways (OV3; the Codex review of the plan, round 2, H2): neither the Profit pages nor the other job's pages open until
        // a People manager repairs the set (bin/invariants.php reports it).
        if (self::mixedLimited($roles)) {
            return [];
        }
        return self::adminEffective($roles);
    }

    /**
     * The Admin rule alone (I12): a set holding admin with a role outside ADMIN_COMPATIBLE counts only admin and the compatible ones.
     *
     * @param list<string> $roles
     * @return list<string>
     */
    private static function adminEffective(array $roles): array
    {
        if (!in_array('admin', $roles, true)) {
            return $roles;
        }
        return array_values(array_intersect($roles, ['admin', ...self::ADMIN_COMPATIBLE]));
    }
}
