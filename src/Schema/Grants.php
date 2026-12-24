<?php

declare(strict_types=1);

namespace CW\Schema;

use CW\Db;
use CW\DbSettings;

/**
 * Table- and column-level grants for the application login (cw_app), converged idempotently:
 *  - every table: SELECT, INSERT, UPDATE, DELETE
 *  - tables whose rows are never removed (NO_DELETE: listings, items, listing profiles, staff):
 *    SELECT, INSERT, UPDATE (design A.1 I1 "the app DB user has no DELETE" on the link table)
 *  - append-only tables (APPEND_ONLY): SELECT, INSERT only
 *  - append-only tables with a few mutable state columns (UPDATE_COLUMNS): SELECT, INSERT, plus
 *    UPDATE on exactly those columns (e.g. match_decision may only change state, applied_at and
 *    second_by; decisions are never rewritten or deleted)
 *  - schema_migrations and the seeded reference lists (READ_ONLY): SELECT only (migrations run as the admin login)
 *  - tables whose new rows may name only some columns (INSERT_COLUMNS: a warehouse is never added as a system one): SELECT,
 *    column-level INSERT on those columns (the rest take their defaults), and column-level UPDATE as UPDATE_COLUMNS says
 *  - no database-level (db.*) grant, so a table added later has no rights until apply() runs.
 * Grants are compared with mysql.tables_priv / mysql.columns_priv and only the difference is
 * granted/revoked, so there is never a window in which the app loses its rights (except once, when a table moves from a
 * table-level to a column-level privilege: a table-level REVOKE also drops that table's column-level grants, so the column-level
 * ones are granted right after it, in the same run).
 */
final class Grants
{
    /**
     * stock_value_seq / stock_value_ledger: the value sequence and the value journal are history (C0, I3, I5).
     * stored_file / document_file: a stored file and its attachment to a document are added, never changed or removed
     * (the file store keeps every document at least 7 years, I23).
     * document_posting: the write-once record of each posting (posted_hash and the content it covers), which the app login
     * can add but never rewrite, so a posted document changed afterwards is found even when its own columns were (I33).
     * supplier_item_price: a supplier item's price history (I-2, I43): prices are added, never rewritten.
     * po_posting: the write-once anchor of an approved PO's module content (I-2, I50; invariant P2, like I33).
     * match_proposal_basis / key_sample / key_sample_member: what a proposal was made against, and a spot-check sample with
     * the population it was drawn from: the bulk confirm trusts them, so the app login can add them but never rewrite them (M27, M28).
     * company_profile: the company details printed on POs, one row per saved or confirmed version (0013, I91): a version is
     * added, never rewritten or removed, so who changed and who confirmed what stays readable.
     * key_bulk_hold: a listing held back from every Key bulk confirm, and the release of a hold (0014, M30): a release is a row
     * of its own, so the bulk confirm trusts the holds and who held or released what and why stays readable.
     * item_card_change: the history of every item card write (0016, I101): the app login may UPDATE item_card itself, so the
     * nightly invariants compare each card with its last history row, which the app login can add but never rewrite.
     * grn_posting: the write-once anchor of a posted goods receipt's module content (0017, I128; invariant G3, like po_posting).
     * item_selling_mode_log: every write of an item's selling mode (0017, I137): the app login may UPDATE item_selling_mode, so
     * the nightly invariants compare it with its last log row (G6).
     * item_channel_mode_log: every write of an item's selling mode on one site (0018, IM10, I151): the app login may UPDATE
     * item_channel_mode, so the nightly invariants compare it with its last log row (W1).
     * config_change: the history of every configuration row the screens change (0019, Y2): the app login may UPDATE some columns of
     * app_setting, document_type, reason_code and warehouse, so the nightly check compares each with its latest version (K1-K3).
     * integrity_run: one row per nightly check (0019, Y33): what the Safety checks page shows is never rewritten.
     * mapping_batch / mapping_batch_row: a bulk action of the matching screens and what became of each ticked row (0021, M47): the
     * result page and the batch page read them, so who asked for what, and why a row was skipped, is never rewritten.
     * other_account_entry: the running balance owed to another account (0022, pack A1): a release, a payment and their reversals are
     * rows of their own, never rewritten or removed, so the balance and how it came about stay readable.
     * count_sheet: the header of a stock count record (0029, pack A2a): written once with its record (its kind, its place, the line a
     * record puts back), never changed (review M-8, 14 Oct 2026: nothing updates it).
     */
    public const APPEND_ONLY = ['stock_ledger', 'audit_log', 'match_run', 'match_reject', 'stock_value_seq', 'stock_value_ledger',
        'stored_file', 'document_file', 'document_posting', 'supplier_item_price', 'po_posting', 'match_proposal_basis', 'key_sample',
        'key_sample_member', 'company_profile', 'key_bulk_hold', 'item_card_change', 'grn_posting', 'item_selling_mode_log', 'item_channel_mode_log',
        'config_change', 'integrity_run', 'mapping_batch', 'mapping_batch_row', 'other_account_entry', 'count_sheet',
        // ---- Pack B (0031): a Repack's header is written once, with its record (the cancellation's copy is a row of its own).
        'repack',
        // --- Pack C (0032): the posting anchor of a SINV, SCN or DN, and the value-only events of invoices waiting for IM8.
        'purchase_doc_posting', 'invoice_value_event',
        // Pack F (0036, docs/decisions.md PF9): a person's note on a row of the stores' queues is added, never changed or removed.
        'queue_note',
        // Pack H (0038): what each customer owes us (hand-overs, payments received and their reversals), never rewritten or removed.
        'counterparty_entry',
        // --- Pack J (0041): the receipt made from a supplier invoice (written once).
        'goods_receipt_invoice',
        // CW-1155 (0076, docs/decisions.md RR1): what became later of the units an invoice line did not bring (received, claimed, waived).
        'invoice_arrival_rest',
        // XA2, XA7: replacement ancestry is immutable; mode watermarks only advance their timestamp.
        'opening_replacement', 'relay_mode_seen',
        // 0074 (docs/decisions.md PR17): every move of an item's buying price is a row of its own, so the cost on a past day stays readable.
        'item_cost_event',
        // 0078 (docs/decisions.md DL50): a pooled carrier bill's rows as printed are never changed or removed; a Click & Drop report import and
        // the days it covers are a fact of their own (DL84: a day is covered only by an import, never uncovered by the app).
        'carrier_bill_row', 'carrier_report_import', 'carrier_day_cover',
        // 0079 (docs/decisions.md EX8): every add, change, end and delete of an expense, a regular cost, a supplier or a type of them; and every
        // file an expense named, by the version that named it, kept 7 years from then (EX40).
        'expense_history', 'expense_file',
        // Every file a supplier named as its evidence, the replaced ones too (0079, the fix round 2 of 8dbee81; EX61).
        'supplier_file',
        // 0080 (docs/decisions.md PPF8): every change of a PayPal row, before and after.
        'paypal_txn_history',
        // 0084 (docs/decisions.md GPF10): every add, change, delete and spread of a Global Payments invoice.
        'gp_invoice_history',
        // 0085 (docs/decisions.md PGL5, PGL8): a Parcel2Go bill row's label (written once with its row) and each export read.
        'p2g_charge', 'p2g_import',
        // 0087 (docs/decisions.md DE9): the nightly note of the delivery estimate: written once a night, never changed or deleted.
        'delivery_est_snapshot',
        // 0098 (docs/decisions.md RCF2): a receipt line's corrected unit price for the buying prices, and its undo, each a row of its own.
        'receipt_cost_fix',
        // CW-1279 (0107, docs/decisions.md BW5, R3-1, R3-11): the bond's records are never edited or cancelled (VPDS189000: a mistake is put
        // right by a new correcting record): a record's lines are written once at posting with their snapshot, every change of a place is a
        // journal row of its own, and an item's opening on a level is kept for ever.
        'bond_line', 'bond_journal', 'bond_opening'];
    /**
     * Append-only tables whose listed columns are the only ones the app may UPDATE (column-level
     * grant): a proposal's status, a decision's settlement, the end of a link period, an item's value
     * clock (Stock::assignValueSeq's INSERT ... ON DUPLICATE KEY UPDATE needs INSERT + UPDATE of
     * last_seq; the item id is never rewritten and a clock row is never deleted, I3), a role grant's revocation
     * (who held which role when stays readable: a grant is revoked, never rewritten or deleted, I10), a number series'
     * last number (I20), a review task's decision (I19), and a document's state columns: its identity (id, type,
     * creator, creation time, the document it reverses) is frozen and a document is never deleted (I17). A barcode review's
     * decision (0016, I107): what was found (the barcode, the items, the listing) is frozen, a row is never deleted. An incident's
     * resolution (0017, I131): what was found (the receipt line, the item, the units, where they went) is frozen, a row is never
     * deleted. A count sheet's line (0029, pack A2a; review M-8 of 14 Oct 2026): filled in, emptied again, booked and checked in place;
     * its sheet, its number, its item, what the system held when it was put on the sheet and when are frozen, a line is never deleted.
     */
    public const UPDATE_COLUMNS = [
        'match_proposal' => ['status'],
        'match_decision' => ['applied_at', 'second_by', 'state'],
        'listing_map_history' => ['closed_by_decision_id', 'valid_to'],
        'stock_value_clock' => ['last_seq'],
        'staff_role' => ['revoked_at', 'revoked_by'],
        'number_series' => ['last_no'],
        'review_task' => ['state', 'decided_by', 'decided_at', 'decision_note'],
        'document' => ['number', 'status', 'version', 'external_ref', 'doc_date', 'warehouse_id', 'reason_code', 'note', 'updated_at',
            'submitted_by', 'submitted_at', 'posted_by', 'posted_actor', 'posted_at', 'posted_hash', 'cancelled_by', 'cancelled_at',
            'cancel_reason', 'review_state', 'next_line_uid'],
        'barcode_review' => ['status', 'decision', 'decided_units', 'decided_by', 'decided_actor', 'decided_at', 'note'],
        'incident' => ['status', 'resolution', 'resolved_by', 'resolved_actor', 'resolved_at'],
        'reason_code' => ['label', 'applies_to', 'is_active', 'needs_given_to', 'below_zero'],
        'warehouse' => ['name', 'is_sellable', 'is_active', 'stock_owner', 'owner_entity', 'note', 'updated_at'],
        'warehouse_location' => ['name', 'is_active', 'note'],
        'staff_role_request' => ['state', 'decided_by', 'decided_at', 'decision_note', 'used_at'],
        'count_sheet_line' => ['counted_qty', 'counted_at', 'counted_by', 'entered_at', 'entered_how', 'ack_ledger_id', 'ack_at', 'doc_line_no', 'system_qty',
            'booked_delta', 'outcome', 'review', 'review_units', 'review_percent', 'reviewed_by', 'reviewed_at', 'review_note', 'reversal_document_id'],
        // ---- Pack B (0031): a pack item's definition is switched off or on, never rewritten (its items and units are frozen); an item
        // made by hand keeps who made it and when, only its check afterwards is written later.
        'item_pack' => ['is_active', 'switched_by', 'switched_actor', 'switched_at'],
        'item_by_hand' => ['check_state', 'checked_by', 'checked_actor', 'checked_at', 'check_note'],
        // Pack F (0036, docs/decisions.md PF1): a relayed document line is claimed once (its store, kind, document, line, content and key
        // are frozen); what became of it is written in the same transaction. A line is never removed: it is booked once, however late
        // it is sent again.
        'relay_line' => ['outcome', 'sku_id', 'units', 'queue_id', 'reason'],
        'relay_mode_seen' => ['changed_at'],
        // ---- Pack I (0039; docs/decisions.md PI12): a run of the ERPNext opening import is written once and finished once (its status,
        // its summary, when it finished); what it was run on (doc_ref, as-of, the files and their hashes, who) is frozen; never removed.
        'erp_opening_run' => ['status', 'summary', 'finished_at'],
        // ---- end of pack I ----
        // CW-917 (0060; docs/decisions.md EC12): a real run of the ERPNext invoice copy job is written once and finished once (its status,
        // the cursor it reached, its summary, when it finished); what it was run on (company, from date, the cursor it read from, who) is frozen.
        'erp_copy_run' => ['status', 'cursor_to', 'cursor_name', 'summary', 'finished_at'],
        // 0077 (docs/decisions.md DL1, DL2): a carrier bill is never deleted and what it says never changes: only whether it counts (live,
        // superseded by a corrected file, undone) and who ended it when; a bill line's content is frozen, only its match is written (a line
        // not matched yet is put on its parcel or order later, never moved off one).
        // 0078 round 12 (docs/decisions.md DL90 F10): a pooled bill's corrected file names the bill it replaces only in the write that makes it
        // live (written once, from NULL: a correction whose Store failed names nothing)
        'carrier_invoice' => ['status', 'ended_by', 'ended_actor', 'ended_at', 'supersedes_id'],
        'carrier_invoice_line' => ['match_state', 'channel_id', 'order_ref', 'parcel_ref', 'candidates', 'matched_at'],
        // 0078 (docs/decisions.md DL51): where a bill row's money went is never rewritten or removed: an allocation that no longer counts is
        // ended (its bill undone or replaced, its day planned again), and the new one is a row of its own.
        'carrier_allocation' => ['ended_at'],
        // 0100 (docs/decisions.md MC39): a label placed by hand on an order is added once and only ended later (the tool's undo: when, who); the
        // label, the order and the decision it carries out are frozen, and a placement is never removed.
        'carrier_label_placed' => ['ended_at', 'ended_actor'],
        // 0079 (docs/decisions.md EX8): an expense is changed in place (version + 1, its history keeps before and after) and deleted by a mark
        // with a reason, never removed; who added it and when are frozen. A regular cost's amount, shop, how often and first day never change
        // (a new amount is a new line); its name, group, VAT choice (EX38: a line marked wrongly is put right), note and last day do, and it is
        // deleted by a mark. A supplier and a type are renamed or switched off, never removed.
        'expense' => ['channel_id', 'supplier_id', 'type_id', 'invoice_date', 'invoice_no', 'net_pence', 'vat_pence', 'total_pence', 'note', 'file_id', 'version',
            'updated_by', 'updated_actor', 'updated_at', 'deleted_at', 'deleted_by', 'deleted_actor', 'deleted_reason'],
        'regular_cost' => ['name', 'type_id', 'vat_included', 'vat_rate_bp', 'until_day', 'note', 'version', 'updated_by', 'updated_actor', 'updated_at', 'deleted_at', 'deleted_by',
            'deleted_actor', 'deleted_reason'],
        'expense_supplier' => ['name', 'is_active', 'version'],
        'expense_type' => ['name', 'is_active', 'sort_order', 'version'],
        // 0082 (docs/decisions.md AI9, AI16): a call to the Claude API is logged, never removed; its row is written BEFORE the request (started,
        // at the most it may cost) and finished once after it (its outcome: the model that answered, the tokens, the cost, the result and why,
        // the request's id, seconds); who, where, when, the model asked, the file and that most are frozen. What CW's own checks made of the
        // reading is written later, when its person takes it.
        'ai_call' => ['served_model', 'input_tokens', 'output_tokens', 'cost_millipence', 'result', 'reason', 'refusal_category', 'request_id', 'fallback', 'seconds',
            'checked', 'check_code', 'checked_at'],
        // M10 (Codex final of 86aebbd, its re-check of ca8987b): a job's who, place, kind, file (type, size, sha256) and when it was made are
        // frozen once it is made, and the app login never removes one (so a job can never be replaced by another of the same id); only its
        // lifecycle is written, and a day after it finishes what its page typed (context) is emptied in place. (The app login may change any
        // expense itself, so writing a job's context gives it nothing new.) The reader's one row of runs: only what the runner writes, never
        // removed.
        'ai_read' => ['context', 'state', 'reason', 'detail', 'answer', 'started_at', 'finished_at', 'taken_at', 'spool_name', 'file_used_at'],
        'ai_reader' => ['started_at', 'ended_at', 'ok_at', 'failed_at', 'error'],
        // CW-1153 (0083, docs/decisions.md VB1): a period an item is a shop's own is added once and only ended later (when, who, why); its item,
        // shop, start and why it was added never change, and it is never removed: every past figure reads the period of its own time.
        'item_owner' => ['to_at', 'remove_reason', 'removed_by', 'removed_actor'],
        // CW-1174 (0084, docs/decisions.md GPF10): a Global Payments invoice's account and month and who added it when are frozen; its figures
        // are changed in place (version + 1, its history keeps before and after), its spread and its charge on no order written by the spread,
        // and it is deleted by a mark with a reason, never removed.
        'gp_invoice' => ['merchant_no', 'invoice_date', 'sales_pence', 'net_pence', 'vat_pence', 'total_pence', 'rate_e4', 'note', 'spread_state', 'spread_version',
            'spread_at', 'spread_orders', 'spread_pence', 'cw_takings_pence', 'other_channel', 'other_day', 'other_pence', 'version', 'updated_by', 'updated_actor',
            'updated_at', 'deleted_at', 'deleted_by', 'deleted_actor', 'deleted_reason'],
        // CW-1177 (0096, docs/decisions.md PPF82): a person's close of a PayPal row that needs a look is added once (the row, the choice, the note, the
        // reason and the money it was made on, who and when are frozen) and only made void later (why, by whom, when); it is never removed.
        'paypal_txn_choice' => ['state', 'void_reason', 'void_by', 'void_actor', 'void_at'],
        // CW-1279 (0107, docs/decisions.md BW4, BW7): a bond record's identity (number, kind, warehouse, place counted, line corrected, reason,
        // form, who made it and when) is frozen; only its state moves (opened, posted, abandoned, by whom, when) and it is never removed. A place's
        // code, level and warehouse are frozen: renamed, switched off or on, frozen by an open count (CW-1283, 0108: its sort_key is generated
        // from the code, never written). An item's admission is added once and only
        // ended later (withdrawn) or its opening closed with its reconcile. A series' last number (made on its first use).
        'bond_doc' => ['status', 'version', 'posted_by', 'posted_actor', 'posted_at', 'abandoned_by', 'abandoned_actor', 'abandoned_at', 'abandon_reason'],
        'bond_place' => ['name', 'is_active', 'open_count_doc_id'],
        'bond_item' => ['withdrawn_at', 'withdrawn_by', 'withdrawn_actor', 'withdraw_reason', 'opening_closed_at', 'opening_closed_by', 'opening_closed_actor',
            'opening_reconcile'],
        'bond_series' => ['last_no'],
    ];
    /**
     * Tables the app login may INSERT into naming only the listed columns (column-level INSERT instead of a table-level one; the
     * others take their defaults). A warehouse added on the screen is never one of the system's own (is_system stays 0, its
     * default: MAIN, VERIFY and UNSTAMPED come by migration; review nit of 8 Oct 2026), and its id and times are the server's.
     * Such a table's table-level grant is SELECT (+ UPDATE of UPDATE_COLUMNS, column-level as before).
     */
    public const INSERT_COLUMNS = [
        // CW-1279 (0107, R3-11): whether a warehouse is the bond is said when it is added and never changed (no UPDATE of kind).
        'warehouse' => ['code', 'name', 'is_sellable', 'is_active', 'stock_owner', 'owner_entity', 'note', 'sort_order', 'kind'],
    ];
    /**
     * Tables the app login reads and may only UPDATE in the listed columns: no INSERT and no DELETE (0019, Y3). A setting's value
     * and whether the owner agreed it (rows come by migration only); a document type's review and approval rules (the types come by
     * migration). Every change writes its config_change version in the same transaction (Admin\ConfigHistory); an API's key (0063) writes
     * its audit row instead (Admin\ApiCredentials: never the key or the secret).
     */
    public const UPDATE_ONLY_COLUMNS = [
        'app_setting' => ['value_json', 'provisional', 'updated_actor', 'updated_at'],
        // 0087 (docs/decisions.md DE18): the delivery estimate's must-match revision, one row seeded by the migration; only moved on
        'delivery_est_revision' => ['rev', 'bumped_at', 'why'],
        'document_type' => ['review_rule', 'review_limit_units', 'review_due_days', 'approval_rule', 'approval_limit_units', 'reject_action', 'size_approval',
            'size_units', 'size_value'],
        // 0063 (docs/decisions.md AK3): the keys of the APIs CW calls, one row per API made by the migration; Settings › APIs saves and
        // empties a row (Admin\ApiCredentials), never adds or deletes one, and never changes its name or who made it.
        'api_credential' => ['url', 'key_enc', 'key_last4', 'secret_enc', 'version', 'updated_by', 'updated_actor', 'updated_at'],
    ];
    /**
     * vat_code: changed by a migration (I-2). reason_code, document_type and app_setting were read-only until 0019: the screens
     * change them now (Y3: reason_code in UPDATE_COLUMNS, the other two in UPDATE_ONLY_COLUMNS).
     */
    public const READ_ONLY = ['schema_migrations', 'vat_code',
        // 0078 (docs/decisions.md DL43, DL47): the carriers, their products and weight bands come by migration.
        'carrier', 'carrier_product', 'carrier_band'];
    /**
     * Rows the app never deletes: a listing (reservation_unit.listing_id has no FK, so deleting a listing
     * that only ever sold while unlinked would orphan its holding-ledger units), an item (merged, never
     * deleted: M10), a listing's profile, a staff account (deactivated, never deleted: decisions name it), a supplier and a
     * supplier item (deactivated, never deleted: POs and the price history name them, I-2), an ERPNext seed import's run and
     * a PO's header (cancelled, never deleted: I-2, I50). po_line keeps FULL rights: a draft's lines are replaced (its rows go
     * with their document_line, ON DELETE CASCADE). A sales-history import batch (its row stays when a later batch replaces its
     * days: the history of what was loaded, I-2 I61) and an anomaly window (ended, never deleted: who excluded which days stays
     * readable, I66). The sales-history tables, the reorder settings and reorder_demand keep FULL rights: an import replaces
     * its days, the demand is rebuilt (DELETE + INSERT in one transaction). An item card (0016, I101): changed, never removed.
     * sku_barcode keeps FULL rights: a person removes a barcode from an item (the removal is recorded in barcode_review and
     * audit_log, and the barcode can then go to another item: it is the table's key). A goods receipt's header (cancelled or
     * reversed, never deleted: 0017, I127) and an item's selling mode (changed, never removed: its log keeps every write, I137), also
     * per site (item_channel_mode, 0018, I151).
     * grn_line keeps FULL rights: a draft's lines are replaced (its rows go with their document_line, ON DELETE CASCADE).
     * stock_op: the header of a stock record (0022, pack A1): changed while it is a draft, never removed (documents are never deleted).
     * count_sheet / count_sheet_line (0029, pack A2a) are never removed either: since review M-8 (14 Oct 2026) they are APPEND_ONLY
     * and UPDATE_COLUMNS (a sheet is the stocktake record; a line put on it by mistake stays, not counted).
     * role_permission: who holds each permission (0034, pack E, PE2): changed on the screen, and a permission the code added later gets
     * its row on its first change (INSERT); never removed (the nightly K2 would find a row with a history gone).
     */
    public const NO_DELETE = ['channel_listing', 'listing_profile', 'sku', 'staff_user', 'supplier', 'supplier_item', 'import_run', 'purchase_order',
        'sales_import_batch', 'demand_anomaly', 'item_card', 'goods_receipt', 'item_selling_mode', 'item_channel_mode', 'stock_op',
        // ---- Pack B (0031): a family is renamed or switched off, never deleted; an item is taken out of its family (NULL), the row stays.
        'item_family', 'item_family_member',
        // a name's guard row (making an item by hand: written, never removed)
        'item_name_guard',
        // --- Pack C (0032): the header of a supplier invoice or credit note, and of a return to the supplier (cancelled or reversed,
        // never deleted). sinv_line and dn_line keep FULL rights: a draft's lines are replaced (cascade with their document_line).
        // grn_invoice_left: what a delivery has left to invoice, rewritten by each posting (PC18).
        'supplier_invoice', 'supplier_return', 'grn_invoice_left',
        // Pack F (0036, docs/decisions.md PF5): the rows of the four queues are settled (resolved or dismissed, by whom, when, why), never
        // removed (D17: "rows are never deleted, and state changes go through status columns").
        'goods_in_suspense', 'count_review', 'policy_review', 'oversell_event',
        // 0050 (docs/decisions.md LP8): an order a website took for a landing page, settled by a person like an oversold order, never removed.
        'landing_order',
        // 0089 (CW-1145, docs/decisions.md HY5): an item code an orders_only shop's paid order named that CW could not link: closed, never removed.
        'orders_only_exception',
        // 0111 (docs/decisions.md OI1): an item an orders_only shop's own link asks for, its last time written again; never removed.
        'orders_only_item',
        // 0066 (docs/decisions.md DS1): an item whose stock figure is in doubt, answered once (cleared by a count, or not needed), never removed.
        'stock_doubt',
        // 0068 (T-556 option A): a website product's own selling mode as its website last sent it (replaced by the next push, never removed).
        'listing_selling',
        // ---- Pack E (0034, PE2)
        'role_permission',
        // --- Pack G (0037; docs/decisions.md PG1-PG7): CW's own sales record and its folded days (a day folded again sets its rows to 0 and
        // writes them again), the stored reorder list (an item that leaves it is unlisted), the jobs' last runs, the suppliers' spare days:
        // nothing of the reorder engine is ever deleted by the app login.
        'reorder_sales_day', 'reorder_fold_day', 'reorder_line', 'reorder_line_detail', 'reorder_job', 'reorder_supplier',
        // CW-1211 (0102; docs/decisions.md PG25): CW's own out-of-stock days and the days worked out (a day worked out again sets its rows' oos
        // to 0 and writes them again): never deleted.
        'reorder_stock_day', 'reorder_stock_fold',
        // CW-1303 (0110; docs/decisions.md RF5): a product hidden for some days because its supplier has none (pressed again: its row is written
        // again; shown again: its day is set back): never deleted.
        'reorder_later',
        // --- end of Pack G
        // Pack H (0038): a customer (switched off, never deleted), the price it last paid for an item (changed, never removed) and the
        // header of a hand-over (changed while it is a draft; documents are never deleted).
        'counterparty', 'counterparty_price', 'handover',
        // --- Pack J (0041; docs/decisions.md PJ2, PJ5): a final invoice's goods on their way (opened, received, cancelled: never removed),
        // and a supplier's own arrival choices (changed with audit).
        'invoice_arrival', 'supplier_arrival_pref',
        // 0058 (docs/decisions.md SC1): a store's choice at Add product, followed or answered (state, outcome, who, when), never removed.
        'store_choice',
        // CW-917 (0060; docs/decisions.md EC12): an ERPNext purchase invoice the copy job read (its state and copy change; never removed).
        // erp_pi_line keeps FULL rights: a re-read that brings other content replaces the lines of an invoice not copied (or whose copy
        // was cancelled in the same transaction).
        'erp_pi',
        // 0074 (docs/decisions.md PR2, PR17): a store order's latest snapshot, its money, lines and parcels (replaced or marked removed, never
        // deleted), each item's buying price now and the profit jobs' marks. profit_day and profit_item_day keep FULL rights: a batch tool
        // rebuilds a day (DELETE + INSERT in one transaction).
        'order_snapshot', 'sale_order', 'sale_line', 'sale_parcel', 'item_cost', 'profit_job', 'item_cost_document',
        // 0078 (docs/decisions.md DL44-DL49): the delivery parties and carrier accounts with their rules (set by bin/carrier_account.php, with
        // audit; never removed: bills and labels name them) and the labels (a second source fills empty fields; never removed).
        'delivery_party', 'carrier_account', 'carrier_account_party', 'carrier_channel', 'carrier_party_rule', 'carrier_label',
        // 0080 (docs/decisions.md PPF2, PPF9): a PayPal transaction read (changed in place with its history, never removed) and a run of the job.
        'paypal_txn', 'paypal_run',
        // 0084 (docs/decisions.md GPF4): a card order's Global Payments fee (decided again in place, switched off, never removed) and a run of
        // bin/gp_fees.php. gp_due keeps FULL rights: a month queued is taken away once its invoice is marked due again.
        'gp_fee_order', 'gp_run',
        // 0085 (docs/decisions.md PGL3, PGL4, PGL9): a Parcel2Go label (its fields filled, its price state moved, never removed), its parcels (their
        // tracking numbers and pins filled from NULL) and each run of bin/p2g_pull.php.
        'p2g_line', 'p2g_parcel', 'p2g_run',
        // 0087 (docs/decisions.md DE16): the last delivery estimate and its stamp (overwritten, never removed)
        'delivery_est_cache',
        // 0092 (the swap release, docs/decisions.md SW9): a swap link a sub order's snapshot sent (resolved again, marked removed, never deleted)
        'sale_swap',
        // CW-1279 (0107): what each bond place holds of each item: changed by every bond record, never removed (an empty place keeps its 0 row).
        'bond_stock'];
    public const FULL = ['Select', 'Insert', 'Update', 'Delete'];

    /** @return list<string> privileges (mysql.tables_priv spelling) the app login should hold on $table */
    public static function desired(string $table): array
    {
        if (in_array($table, self::READ_ONLY, true) || isset(self::UPDATE_ONLY_COLUMNS[$table]) || isset(self::INSERT_COLUMNS[$table])) {
            return ['Select'];
        }
        if (in_array($table, self::APPEND_ONLY, true) || isset(self::UPDATE_COLUMNS[$table])) {
            return ['Select', 'Insert'];
        }
        if (in_array($table, self::NO_DELETE, true)) {
            return ['Select', 'Insert', 'Update'];
        }
        return self::FULL;
    }

    /** @return array<string, list<string>> column => column privileges (mysql.columns_priv spelling: Insert, Update) the app login should hold */
    public static function desiredColumns(string $table): array
    {
        $out = [];
        foreach (self::INSERT_COLUMNS[$table] ?? [] as $column) {
            $out[$column] = ['Insert'];
        }
        foreach (self::UPDATE_COLUMNS[$table] ?? self::UPDATE_ONLY_COLUMNS[$table] ?? [] as $column) {
            $out[$column] = [...($out[$column] ?? []), 'Update'];
        }
        return $out;
    }

    /**
     * @return list<string> human-readable list of the changes made (empty when already converged)
     */
    public static function apply(Db $admin, string $database, string $user, string $host = '%'): array
    {
        $account = self::account($user, $host);
        $schema = Db::ident($database);
        $changes = [];

        $dbLevel = $admin->value('SELECT 1 FROM mysql.db WHERE User = ? AND Host = ? AND Db = ?', [$user, $host, $database]);
        if ($dbLevel !== null) {
            $admin->pdo()->exec("REVOKE ALL PRIVILEGES ON {$schema}.* FROM {$account}");
            $changes[] = "revoked database-level grant on {$database}.*";
        }

        $tables = $admin->column(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
            [$database],
        );
        $current = [];
        foreach ($admin->all('SELECT Table_name, Table_priv FROM mysql.tables_priv WHERE User = ? AND Host = ? AND Db = ?', [$user, $host, $database]) as $r) {
            $privs = (string) $r['Table_priv'];
            $current[(string) $r['Table_name']] = $privs === '' ? [] : explode(',', $privs);
        }

        foreach ($tables as $table) {
            $table = (string) $table;
            $want = self::desired($table);
            $have = $current[$table] ?? [];
            $add = array_values(array_diff($want, $have));
            $remove = array_values(array_diff($have, $want));
            $target = $schema . '.' . Db::ident($table);
            if ($add !== []) {
                $admin->pdo()->exec('GRANT ' . self::privList($add) . " ON {$target} TO {$account}");
                $changes[] = 'granted ' . self::privList($add) . " on {$table}";
            }
            if ($remove !== []) {
                $admin->pdo()->exec('REVOKE ' . self::privList($remove) . " ON {$target} FROM {$account}");
                $changes[] = 'revoked ' . self::privList($remove) . " on {$table}";
            }
            unset($current[$table]);
        }
        // Column-level grants, read after the table-level changes (a table-level REVOKE UPDATE also
        // drops that table's column-level UPDATE grants).
        $currentColumns = [];
        foreach ($admin->all('SELECT Table_name, Column_name, Column_priv FROM mysql.columns_priv WHERE User = ? AND Host = ? AND Db = ?', [$user, $host, $database]) as $r) {
            $privs = (string) $r['Column_priv'];
            $currentColumns[(string) $r['Table_name']][(string) $r['Column_name']] = $privs === '' ? [] : explode(',', $privs);
        }
        foreach ($tables as $table) {
            $table = (string) $table;
            array_push($changes, ...self::applyColumns($admin, $schema . '.' . Db::ident($table), $account, $table, $currentColumns[$table] ?? []));
        }
        // Grants left on tables that no longer exist.
        foreach (array_keys($current) as $gone) {
            $admin->pdo()->exec("REVOKE ALL PRIVILEGES ON {$schema}." . Db::ident((string) $gone) . " FROM {$account}");
            $changes[] = "revoked stale grant on dropped table {$gone}";
        }
        return $changes;
    }

    /**
     * Converges the column-level privileges of one table: grants what is missing, revokes the rest.
     *
     * @param array<string, list<string>> $have column => privileges held now
     * @return list<string>
     */
    private static function applyColumns(Db $admin, string $target, string $account, string $table, array $have): array
    {
        $want = self::desiredColumns($table);
        $grant = [];
        $revoke = [];
        foreach (array_unique([...array_keys($want), ...array_keys($have)]) as $column) {
            $column = (string) $column;
            foreach (array_diff($want[$column] ?? [], $have[$column] ?? []) as $priv) {
                $grant[$priv][] = $column;
            }
            foreach (array_diff($have[$column] ?? [], $want[$column] ?? []) as $priv) {
                $revoke[$priv][] = $column;
            }
        }
        $changes = [];
        foreach (['GRANT' => $grant, 'REVOKE' => $revoke] as $verb => $byPriv) {
            ksort($byPriv);
            foreach ($byPriv as $priv => $columns) {
                sort($columns);
                $list = implode(', ', array_map(static fn (string $c): string => Db::ident($c), $columns));
                $admin->pdo()->exec($verb . ' ' . strtoupper($priv) . " ({$list}) ON {$target} " . ($verb === 'GRANT' ? 'TO' : 'FROM') . " {$account}");
                $changes[] = ($verb === 'GRANT' ? 'granted ' : 'revoked ') . strtoupper($priv) . ' (' . implode(', ', $columns) . ") on {$table}";
            }
        }
        return $changes;
    }

    public static function account(string $user, string $host = '%'): string
    {
        if (!DbSettings::isValidIdentifier($user) || preg_match('/^[A-Za-z0-9.%:_-]{1,255}$/', $host) !== 1) {
            throw new \InvalidArgumentException('invalid account name');
        }
        return "'{$user}'@'{$host}'";
    }

    /** @param list<string> $privs */
    private static function privList(array $privs): string
    {
        return implode(', ', array_map('strtoupper', $privs));
    }
}
