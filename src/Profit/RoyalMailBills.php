<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Audit;
use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Reports\ReportRefresh;

/**
 * Royal Mail's bills and labels in CW (delivery cost, phase 1 of the shipping plan v3; docs/decisions.md DL43-DL88): ONE service for every
 * pooled carrier account (0706703000 and Vape Big's: only the settings differ; the owner, 23 Nov 2026, Q5).
 *
 *  check()         the upload screen's first step (DL79): a bill read and refused as upload() / replace() would refuse it, where its money would
 *                  go, and the bill AS READ kept for its Store (never the file), bound to who checked it and the file's sha256, once, CHECK_MINUTES.
 *  storeChecked()  the screen's Store: the bill its check read, stored as upload() / replace() store it.
 *  upload()        a bill read from its saved page or pasted text (RoyalMailBillPage) and stored whole: its rows, and every penny of every row
 *                  as allocations (PooledPlanner): the days it touches planned again across every live bill of the account.
 *  replace()       a corrected file of a live bill: the old one superseded, its allocations ended, the days planned again; one write.
 *  undo()          "Undo this upload": the bill undone, its allocations ended, the days it touched planned again on the bills left.
 *  importReport()  Click & Drop's "Manifested Orders" report (ClickAndDropReport) with the From and To it was run for: its labels added or
 *                  their empty fields filled, and its days covered, in one transaction (phase 1 is report-only: DL84, DL85; the Click & Drop API
 *                  pull is phase 2). The only way labels and cover come in (the writers behind it are private).
 *  health()        the Royal Mail alerts: a week with no report by Tuesday 12:00, days covered by no report waiting more than 14 days (DL84 8),
 *                  days or manifests billed more than their labels by more than the setting (DL86 7), an account that could not be checked.
 *  replan()        the nightly: every key (day x product, manifest, sales order) of the live rows of the last REPLAN_DAYS planned again (a label or
 *                  a CW parcel that came since takes its price; a held amount settled).
 *  drift()         the live allocations against a plan from scratch: [] when they are what the rows and labels say.
 *
 * Every write is under the delivery bills' lock and through DeliveryBills::guardedWrite (DL13, DL37, DL41): the plan drafted first, then the
 * snapshot guards of every order an allocation is on, the day rows, the plan's label destinations read again (verify), and the allocations
 * that change ended / added with the profit days moved by the difference. A row's live allocations always add up to its net; an allocation
 * is never changed or deleted (ended, and a new row). upload(), replace() and undo() from a server tool may give that write a longer hold of
 * its order guards (GuardHold::long(): bin/rm_bill.php --hold-sec, DL92), for a bill too big for the standard 2.5 s; never the screen.
 */
final class RoyalMailBills
{
    /** The nightly plans again the keys of the live rows of this many days back. */
    public const REPLAN_DAYS = 120;
    /** Keys planned in one guarded write (a day x product key alone holds a day's labels: FLAT_PER_WRITE of them a write). */
    public const KEYS_PER_WRITE = 50;
    public const FLAT_PER_WRITE = 1;
    /** A service code's shape: letters then a digit (TPL48HV, TPM24HV, TRN24, SD1): a word there is never one (the Codex check r2, new MEDIUM 4). */
    public const SERVICE_CODE = '/^[A-Z]{1,6}[0-9][A-Z0-9]{0,9}$/D';
    /** A label's tracking number in its carrier's shape (a pooled carrier's: Royal Mail's two letters, nine digits, GB). */
    public const TRACKING = ['royal_mail' => '/^[A-Z]{2}[0-9]{9}GB$/D'];
    /**
     * A CW parcel of Royal Mail as check d sees it (DL57; LabelDestinations): carrier royal_mail, or made by hand (carrier manual, or none with the
     * manual flag); its Royal Mail number is the label's it is joined by. One predicate for the service check and the list (the Codex check r11 H4).
     */
    public const RM_PARCEL = "(p.carrier = 'royal_mail' OR p.carrier = 'manual' OR (p.carrier = '' AND p.is_manual = 1))";
    /** The nightly makes the days of its first EDGE_DAYS days due before it plans them (they leave its window soon: the Codex check r11 H6). */
    public const EDGE_DAYS = 7;
    /**
     * The setting that holds every Royal Mail write while it names a run (the go-live kit's undo, DL90 K2): web check / Store / replace / undo,
     * the report import, the CLI tools and the nightly are refused; only that run's undo and its clean-up go through. Empty: not held.
     */
    public const HOLD_SETTING = 'delivery.rm_writes_held';
    /** The health alert says the days of a bill waiting longer than this (DL84 8). */
    public const WAIT_ALERT_DAYS = 14;
    /** Tries of a chunk of a loading bill's allocations whose row wait ran out. */
    public const LOAD_TRIES = 5;
    /** Who "ended" a bill whose write never finished (it never counted). */
    public const NOT_STORED = 'system:not_stored';
    /** A bill checked on the upload screen can be stored for this many minutes, by who checked it, once (DL79). */
    public const CHECK_MINUTES = 20;
    /** The label fields a second source may fill (when empty): the first source's value stays. */
    public const FILL = ['source_id', 'reference', 'channel_code', 'service_code', 'package', 'weight_g', 'created_on', 'manifested_at', 'manifest_no', 'manifest_day',
        'sales_order'];
    private const RETRY = 'delivery_retry';

    private readonly DeliveryBills $bills;
    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;
    /** @var list<string> the keys of this run that could not be planned (busy, a database error): left due, said at the end (DL84 7) */
    private array $failed = [];
    /** How long the last bill write of this instance (a store, a replace, an undo) held its order guards, in seconds (DL92; lastHeldSec()). */
    private ?float $heldSec = null;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?\Closure $clock = null, int $lockWaitSec = DeliveryBills::LOCK_WAIT_SEC)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
        $this->bills = new DeliveryBills($db, $this->clock, null, $lockWaitSec);
    }

    // ---- bills -----------------------------------------------------------------------------------------------------------------------

    /**
     * A bill read and stored (DL52-DL55, DL64). The same bytes as the live bill: "same", nothing changes; another file of a live bill: refused.
     * $hold: a server tool's long hold of the store's order guards (GuardHold::long(), bin/rm_bill.php --hold-sec; DL92), checked to be this
     * caller's before anything is read; none: the standard hold.
     *
     * @return array{result: string, invoice_id: int, invoice_no: string, uploaded_at: string, rematched: int, rematch_error: ?string}
     */
    public function upload(Caller $caller, int $accountId, string $bytes, ?GuardHold $hold = null): array
    {
        $this->bills->authoriseWrite($caller);
        $hold?->check($caller);
        $account = self::active($this->db, $accountId);
        return $this->uploadBill($caller, $accountId, self::read($this->db, $account, $bytes), ['file_sha256' => hash('sha256', $bytes)] + self::holdAudit($hold), $hold);
    }

    /**
     * How long the last bill write of this instance (upload, replace, undo) held its order guards, from its first guard to its commit, in
     * seconds; null when none committed (DL92: bin/rm_bill.php prints it beside the hold it allowed).
     */
    public function lastHeldSec(): ?float
    {
        return $this->heldSec;
    }

    /** @return array<string, int> what a long hold adds to the write's audit row (DL92): the seconds it allowed; the standard hold: nothing */
    private static function holdAudit(?GuardHold $hold): array
    {
        return $hold !== null && $hold->isLong() ? ['guard_hold_sec' => (int) $hold->holdSec] : [];
    }

    /**
     * The upload screen's check (DL79; the plan, section 6 step 3; the coordinator, 24 Nov 2026, D3): the bill read and refused as upload() (or,
     * with $replaceId, replace()) would refuse it; where its money would go (preview()); and, unless it is the very bill in the profit already
     * ("same"), the bill AS READ kept in carrier_bill_check for its Store: bound to who checked it and the sha256 of the file or text, single
     * use, CHECK_MINUTES long. Never the file (the page may hold names; the bill as read holds what CW stores of it anyway). A person only.
     *
     * $readBy: who read the bytes when it was not the page's own text (CW-1182, AI4: ['read_by' => 'claude', 'ai_read' => the job]): written on the
     * check's audit row, so a bill stored from Claude's reading of a PDF says so.
     *
     * @param array<string, int|string> $readBy
     * @return array{token: ?string, same: bool, file_sha256: string, bill_sha256: string, replace: ?array{id: int, invoice_no: string, uploaded_at: string},
     *   preview: array<string, mixed>}
     */
    public function check(Caller $caller, ?int $accountId, string $bytes, ?int $replaceId = null, array $readBy = []): array
    {
        $this->bills->authoriseWrite($caller);
        $this->notHeld();
        if ($caller->staffUserId === null) {
            throw new CwException('forbidden', 'a bill is checked on the screen by a person (bin/rm_bill.php checks and stores in two runs)', 403);
        }
        $old = null;
        if ($replaceId !== null) {
            $old = $this->db->one('SELECT * FROM carrier_invoice WHERE id = ?', [$replaceId]) ?? throw new CwException('not_found', 'there is no such bill', 404);
            $accountId = self::accountOf($this->db, $old);
        }
        $account = self::active($this->db, (int) $accountId);
        $bill = self::read($this->db, $account, $bytes);
        $live = null;
        if ($old !== null) {
            self::replaceable($old, $bill);
            $same = $bill['sha256'] === $old['file_sha256'];
        } else {
            $live = $this->db->one('SELECT id, file_sha256, uploaded_at FROM carrier_invoice WHERE live_key = ?', [self::key($bill)]);
            if ($live !== null && $live['file_sha256'] !== $bill['sha256']) {
                throw self::alreadyUploaded($bill, $live);
            }
            $same = $live !== null;
        }
        // planned as the store would plan it: a corrected file with the bill it replaces gone; the very bill live with itself gone, so its split
        // is its own (never a tail of itself: the Codex check r4, D3 LOW 3)
        $out = ['token' => null, 'same' => $same, 'file_sha256' => hash('sha256', $bytes), 'bill_sha256' => (string) $bill['sha256'],
            'replace' => $old === null ? null : ['id' => (int) $old['id'], 'invoice_no' => (string) $old['invoice_no'], 'uploaded_at' => (string) $old['uploaded_at']],
            'preview' => $this->previewOf($account, $bill, $old !== null ? (int) $old['id'] : ($live === null ? null : (int) $live['id']))];
        if ($same) {
            // the very bill in the profit: the split it HAS (its live allocations), whatever came since (the Codex check r5, LOW 9)
            $out['preview']['where'] = self::liveSplit($this->db, $old !== null ? (int) $old['id'] : (int) $live['id']);
            $out['preview']['others'] = [];
            return $out;
        }
        $token = bin2hex(random_bytes(32));
        $now = ($this->clock)();
        // the check and its audit written under the bills' lock with the hold read again: a check that started before the kit's hold writes
        // nothing after it (the astra re-check of b581e70, K2 MEDIUM)
        $this->bills->inLock(function () use ($caller, $account, $bill, $old, $token, $now, $out, $readBy): void {
            $this->notHeld();
            $this->db->transaction(function (Db $db) use ($caller, $account, $bill, $old, $token, $now, $out, $readBy): void {
                // the checks of more than a day ago gone (none was ever the file; a stored one's bill is in carrier_bill_row)
                $db->exec('DELETE FROM carrier_bill_check WHERE expires_at < ?', [Clock::db($now->modify('-1 day'))]);
                $id = $db->insert('INSERT INTO carrier_bill_check (token_sha256, staff_user_id, account_id, replace_id, file_sha256, bill_sha256, plan_sha256, bill, created_at, '
                    . 'expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [hash('sha256', $token), $caller->staffUserId, $account['id'], $old === null ? null : (int) $old['id'],
                        $out['file_sha256'], $out['bill_sha256'], (string) $out['preview']['plan_sha256'], json_encode($bill, JSON_THROW_ON_ERROR), Clock::db($now),
                        Clock::db($now->modify('+' . self::CHECK_MINUTES . ' minutes'))]);
                Audit::write($db, $caller, 'delivery_bill.check', 'carrier_account', (string) $account['id'], null, ['check' => $id, 'carrier' => $account['carrier'],
                    'account' => $bill['account'], 'invoice' => $bill['invoice_no'], 'rows' => count($bill['rows']), 'net_pence' => $bill['net'],
                    'file_sha256' => $out['file_sha256'], 'sha256' => $bill['sha256']] + ($old === null ? [] : ['replaces' => (int) $old['id']])
                    + array_intersect_key($readBy, ['read_by' => 1, 'ai_read' => 1]));
            });
        });
        return ['token' => $token] + $out;
    }

    /**
     * The screen's Store (DL79): the bill its check READ, by who checked it, once, while the check is open; stored as upload() / replace() store
     * it (its audit names the check and the file's sha256). A check that is not open (stored already, out of time, another person's, another
     * reading) stores nothing; a store refused as busy leaves the check open to press again.
     *
     * @return array{result: string, invoice_id: int, invoice_no: string, uploaded_at: string, rematched: int, rematch_error: ?string}
     */
    public function storeChecked(Caller $caller, string $token, string $billSha256): array
    {
        $this->bills->authoriseWrite($caller);
        $gone = new CwException('check_gone', sprintf('This check is no longer open: it was stored already, it is more than %d minutes old, or someone else made it. '
            . 'Nothing was saved. Upload the bill again to check it.', self::CHECK_MINUTES), 409);
        if ($caller->staffUserId === null || preg_match('/^[0-9a-f]{64}$/D', $token) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $billSha256) !== 1) {
            throw $gone;
        }
        // held: refused before the check is taken (it stays open); the store's own write reads the hold again under the bills' lock (K2)
        $this->notHeld();
        $now = Clock::db(($this->clock)());
        $row = $this->db->transaction(function (Db $db) use ($caller, $token, $billSha256, $now, $gone): array {
            $r = $db->one('SELECT * FROM carrier_bill_check WHERE token_sha256 = ? AND staff_user_id = ? AND bill_sha256 = ? AND used_at IS NULL AND expires_at > ? FOR UPDATE',
                [hash('sha256', $token), $caller->staffUserId, $billSha256, $now]) ?? throw $gone;
            $db->exec('UPDATE carrier_bill_check SET used_at = ? WHERE id = ? AND used_at IS NULL', [$now, (int) $r['id']]);
            return $r;
        });
        $bill = json_decode((string) $row['bill'], true, 64, JSON_THROW_ON_ERROR);
        $kept = is_array($bill) ? (string) ($bill['sha256'] ?? '') : '';
        unset($bill['sha256']);
        if ($kept !== (string) $row['bill_sha256'] || hash('sha256', json_encode($bill, JSON_THROW_ON_ERROR)) !== $kept) {
            throw new CwException('bad_check', 'the checked bill CW kept is not the one it read: nothing was saved. Tell the CW team.', 500);
        }
        $bill['sha256'] = $kept;
        // the store compares its own plan with the split the check showed (plan_sha256: the Codex check r4, D3 MEDIUM 1; DL80)
        $audit = ['check' => (int) $row['id'], 'file_sha256' => (string) $row['file_sha256'], 'plan_sha256' => (string) $row['plan_sha256']];
        try {
            // the mode said with the result: the screen never reads the bill again to tell (the Codex check r4, r3 8 PARTLY)
            return $row['replace_id'] === null ? $this->uploadBill($caller, (int) $row['account_id'], $bill, $audit) + ['mode' => 'upload']
                : $this->replaceBill($caller, (int) $row['replace_id'], $bill, $audit) + ['mode' => 'replace'];
        } catch (CwException $e) {
            // busy, or the kit's hold set meanwhile: the check stays open to press again (the astra re-check of b581e70, K2 MEDIUM)
            if (in_array($e->errorCode, ['busy', 'writes_held'], true)) {
                $this->db->exec('UPDATE carrier_bill_check SET used_at = NULL WHERE id = ?', [(int) $row['id']]);
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $bill RoyalMailBillPage::parse()
     * @param array<string, mixed> $audit what the audit adds (the file's sha256, the check)
     * @return array{result: string, invoice_id: int, invoice_no: string, uploaded_at: string, rematched: int, rematch_error: ?string}
     */
    private function uploadBill(Caller $caller, int $accountId, array $bill, array $audit, ?GuardHold $hold = null): array
    {
        $this->bills->authoriseWrite($caller);
        return $this->bills->inLock(function () use ($caller, $accountId, $bill, $audit, $hold): array {
            $this->notHeld();
            // the account read again now the lock is held: its number changed meanwhile, the bill is not its (the Codex check r2, r1 HIGH 4)
            $account = self::active($this->db, $accountId);
            if ($bill['account'] !== $account['account_no']) {
                throw new CwException('other_account', sprintf('this is a bill of account %s, not of account %s: choose its account and upload it again. Nothing was saved.',
                    $bill['account'], $account['account_no']), 422, ['field' => 'account']);
            }
            $live = $this->db->one('SELECT id, file_sha256, uploaded_at FROM carrier_invoice WHERE live_key = ?', [self::key($bill)]);
            if ($live !== null) {
                if ($live['file_sha256'] === $bill['sha256']) {
                    return ['result' => 'same', 'invoice_id' => (int) $live['id'], 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => (string) $live['uploaded_at'],
                        'rematched' => 0, 'rematch_error' => null];
                }
                throw self::alreadyUploaded($bill, $live);
            }
            [$id, $at] = $this->store($caller, $account, $bill, null, $audit, $hold);
            return ['result' => 'stored', 'invoice_id' => $id, 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => $at, 'rematched' => 0, 'rematch_error' => null];
        });
    }

    /**
     * A corrected file of a live bill (DL65): the old one superseded, its allocations ended, the new one live; the days planned again. $hold: as
     * upload()'s (DL92).
     *
     * @return array{result: string, invoice_id: int, invoice_no: string, uploaded_at: string, rematched: int, rematch_error: ?string}
     */
    public function replace(Caller $caller, int $invoiceId, string $bytes, ?GuardHold $hold = null): array
    {
        $this->bills->authoriseWrite($caller);
        $hold?->check($caller);
        $old = $this->db->one('SELECT * FROM carrier_invoice WHERE id = ?', [$invoiceId]) ?? throw new CwException('not_found', 'there is no such bill', 404);
        $account = self::active($this->db, self::accountOf($this->db, $old));
        return $this->replaceBill($caller, $invoiceId, self::read($this->db, $account, $bytes), ['file_sha256' => hash('sha256', $bytes)] + self::holdAudit($hold),
            $hold);
    }

    /**
     * @param array<string, mixed> $bill RoyalMailBillPage::parse()
     * @param array<string, mixed> $audit
     * @return array{result: string, invoice_id: int, invoice_no: string, uploaded_at: string, rematched: int, rematch_error: ?string}
     */
    private function replaceBill(Caller $caller, int $invoiceId, array $bill, array $audit, ?GuardHold $hold = null): array
    {
        $this->bills->authoriseWrite($caller);
        return $this->bills->inLock(function () use ($caller, $invoiceId, $bill, $audit, $hold): array {
            $this->notHeld();
            $old = $this->db->one('SELECT * FROM carrier_invoice WHERE id = ?', [$invoiceId]) ?? throw new CwException('not_found', 'there is no such bill', 404);
            // the account read again now the lock is held (the Codex check r2, r1 HIGH 4)
            $account = self::active($this->db, self::accountOf($this->db, $old));
            self::replaceable($old, $bill);
            if ($bill['sha256'] === $old['file_sha256']) {
                return ['result' => 'same', 'invoice_id' => $invoiceId, 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => (string) $old['uploaded_at'],
                    'rematched' => 0, 'rematch_error' => null];
            }
            [$id, $at] = $this->store($caller, $account, $bill, $old, $audit, $hold);
            return ['result' => 'stored', 'invoice_id' => $id, 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => $at, 'rematched' => 0, 'rematch_error' => null];
        });
    }

    /**
     * "Undo this upload" (DL65): the bill undone (kept with its rows) in one guarded write with the days it touched planned again on the bills
     * left; its allocations, which count nowhere once it is undone, ended right after (sweep()). Its guarded write is as big as the bill's store
     * (every order of the bill is guarded): $hold, as upload()'s (DL92), for a bill too big for the standard hold.
     */
    public function undo(Caller $caller, int $invoiceId, ?string $holdRun = null, ?GuardHold $hold = null): void
    {
        $this->bills->authoriseWrite($caller);
        $hold?->check($caller);
        $this->bills->inLock(function () use ($caller, $invoiceId, $holdRun, $hold): void {
            // while the kit's undo holds the writes, only its own run undoes (DL90 K2)
            $this->notHeld($holdRun);
            // the bill itself checked first, under the lock, before anything is written (the pins drained): a bill that is not a Royal Mail bill
            // of an account CW knows, or no longer live, changes nothing at all (DL92; the final Astra review, Low); the write checks again
            $inv = $this->db->one('SELECT i.*, c.family FROM carrier_invoice i JOIN carrier c ON c.code = i.carrier WHERE i.id = ?', [$invoiceId])
                ?? throw new CwException('not_found', 'there is no such bill', 404);
            if ((string) $inv['family'] !== 'pooled') {
                throw new CwException('other_carrier', 'this bill is not a Royal Mail bill of an account CW knows: nothing was changed.', 409);
            }
            self::accountOf($this->db, $inv);
            if ($inv['status'] !== 'live') {
                throw new CwException('not_live', 'this bill is no longer in the profit: nothing to undo.', 409);
            }
            $this->drainPins(); // before the days are planned again (the Codex check r5, MEDIUM 6)
            $this->bills->guardedWrite(self::drafted(function (Db $db) use ($caller, $invoiceId, $hold): array {
                $inv = $db->one('SELECT * FROM carrier_invoice WHERE id = ?', [$invoiceId]) ?? throw new CwException('not_found', 'there is no such bill', 404);
                if ($inv['status'] !== 'live') {
                    throw new CwException('not_live', 'this bill is no longer in the profit: nothing to undo.', 409);
                }
                $account = CarrierSettings::account($db, self::accountOf($db, $inv));
                $ctx = self::ctx($db, $account) + ['hold_all' => $account['state'] !== 'active'];
                $s = self::scope($db, $account, $ctx, self::keysOf($db, $account, $ctx, self::billRows($db, [(int) $inv['id']])), [], [(int) $inv['id']], null);
                return self::guardedPlan($s, function (Db $db) use ($caller, $inv, $s, $hold): void {
                    $this->bills->authoriseWrite($caller);
                    $now = Clock::db(($this->clock)());
                    $db->exec("UPDATE carrier_invoice SET status = 'undone', ended_by = ?, ended_actor = ?, ended_at = ? WHERE id = ? AND status = 'live'",
                        [$caller->staffUserId, $caller->actor, $now, (int) $inv['id']]);
                    self::apply($db, $s, $now);
                    Audit::write($db, $caller, 'delivery_bill.undo', 'carrier_invoice', (string) $inv['id'], null, ['carrier' => (string) $inv['carrier'],
                        'account' => (string) $inv['account'], 'invoice' => (string) $inv['invoice_no'], 'net_pence' => (int) $inv['net_pence'],
                        'allocations_ended' => count($s['end']), 'allocations_added' => count($s['add'])] + self::holdAudit($hold));
                    DeliveryEstimateRevision::bump($db, 'rm_bill.undo'); // the estimate's must-match revision, in this write (DE18)
                });
            }), $hold);
            $this->heldSec = $this->bills->lastHeldSec(); // this write's own (pinAfter may make small writes after it)
            $this->pinAfter($caller, null);
            $this->sweepLater();
        });
    }

    /**
     * What an upload of the file would store, nothing written (bin/rm_bill.php without --upload; the tests): the bill's top, the live bill of
     * the same key, and where its money would go (per destination and shop / party / reason).
     *
     * @return array<string, mixed>
     */
    public function preview(int $accountId, string $bytes): array
    {
        $account = CarrierSettings::account($this->db, $accountId);
        $bill = self::read($this->db, $account, $bytes);
        // another file of a live bill: planned as its replace would plan it (the live one gone), as the screen's check of a replacement (DL79)
        $live = $this->db->one('SELECT id, file_sha256 FROM carrier_invoice WHERE live_key = ?', [self::key($bill)]);
        $p = $this->previewOf($account, $bill, $live !== null ? (int) $live['id'] : null);
        if ($live !== null && $live['file_sha256'] === $bill['sha256']) {
            // the very bill live: the split it has (the Codex check r5, LOW 9)
            $p['where'] = self::liveSplit($this->db, (int) $live['id']);
            $p['others'] = [];
        }
        return $p;
    }

    /** @return array<string, int> a stored bill's live allocations in the split's form ("dest|shop|party|reason|day_line" => pence) */
    private static function liveSplit(Db $db, int $invoiceId): array
    {
        $out = [];
        foreach ($db->all("SELECT CONCAT(dest, '|', COALESCE(channel_id, ''), '|', COALESCE(party_id, ''), '|', COALESCE(held_reason, ''), '|', "
            . "IF(kind = 'day_line', 'day_line', '')) AS k, SUM(pence) AS p FROM carrier_allocation WHERE invoice_id = ? AND ended_at IS NULL GROUP BY k", [$invoiceId]) as $r) {
            $out[(string) $r['k']] = (int) $r['p'];
        }
        ksort($out);
        return $out;
    }

    /** How many seconds a check of this person is still open for its Store (0: no longer; a busy Store's retry offers only an open one). */
    public function checkSecondsLeft(Caller $caller, string $token): int
    {
        if ($caller->staffUserId === null || preg_match('/^[0-9a-f]{64}$/D', $token) !== 1) {
            return 0;
        }
        $at = $this->db->value('SELECT expires_at FROM carrier_bill_check WHERE token_sha256 = ? AND staff_user_id = ? AND used_at IS NULL', [hash('sha256', $token),
            $caller->staffUserId]);
        return $at === null ? 0 : max(0, Clock::fromDb((string) $at)->getTimestamp() - ($this->clock)()->getTimestamp());
    }

    /**
     * @param array<string, mixed> $account
     * @param array<string, mixed> $bill
     * @return array<string, mixed>
     */
    private function previewOf(array $account, array $bill, ?int $replaces = null): array
    {
        $ctx = self::ctx($this->db, $account);
        $rows = self::newRows($bill);
        // a corrected file is planned as its replace() would plan it: the bill it replaces gone, the keys of both planned (DL79)
        $gone = $replaces === null ? [] : [$replaces];
        $keys = array_values(array_unique([...self::keysOf($this->db, $account, $ctx, $rows), ...($gone === [] ? [] : self::keysOf($this->db, $account, $ctx,
            self::billRows($this->db, $gone)))]));
        sort($keys, SORT_STRING);
        $s = self::scope($this->db, $account, $ctx, $keys, $rows, $gone, null);
        $split = self::split($s, 0, $replaces);
        // the bill's flat days as the plan sees them (the Codex check r4, D3 MEDIUM 2): its labels, the units billed by every live bill with this
        // one (the bill it replaces left out), its labels priced, its day's line, and whether the day waits for its labels
        $byRow = [];
        foreach ($s['rows'] as $r) {
            $byRow[(int) $r['invoice_id'] . '|' . (int) $r['row_no']] = $r;
        }
        $days = [];
        // the bill's flat days, and those of the bill it replaces that the correction no longer has (kept, marked removed: the Codex check r6, F8)
        $here = [];
        foreach ($rows as $r) {
            $here[$r['service_date'] . '|' . $r['product_code']] = true;
        }
        foreach ([...$rows, ...($replaces === null ? [] : self::billRows($this->db, [$replaces]))] as $r) {
            $p = $ctx['products'][(string) $r['product_code']] ?? null;
            if (($p['kind'] ?? null) !== 'flat') {
                continue;
            }
            $k = $r['service_date'] . '|' . $r['product_code'];
            $days[$k] ??= ['day' => (string) $r['service_date'], 'product' => (string) $r['product_code'], 'labels' => (int) $this->db->value('SELECT COUNT(*) FROM carrier_label '
                . 'WHERE account_id = ? AND manifest_day = ? AND service_code = ?', [$account['id'], $r['service_date'], (string) $p['service_code']]),
                // a charge's units only (quantity > 0, net > 0), the planner's rule: a credit is no billed unit (the astra re-check of b581e70, F1/F11)
                'billed' => array_sum(array_map(static fn (array $x): int => (int) $x['qty'] > 0 && (int) $x['net'] > 0 ? (int) $x['qty'] : 0, array_filter($s['rows'],
                    static fn (array $x): bool => (string) $x['service_date'] === (string) $r['service_date'] && (string) $x['product_code'] === (string) $r['product_code']))),
                'priced' => 0, 'line' => 0, 'waiting' => false, 'reason' => null, 'status' => 'open', 'removed' => !isset($here[$k])];
        }
        // across the whole plan (every bill of the day with this one: the Codex check r5, MEDIUM 5): labels priced, the day's line, waiting
        foreach ($s['desired'] as $a) {
            $r = $byRow[(int) $a['invoice_id'] . '|' . (int) $a['row_no']] ?? null;
            $k = $r === null ? null : $r['service_date'] . '|' . $r['product_code'];
            if ($k === null || !isset($days[$k])) {
                continue;
            }
            $days[$k]['priced'] += $a['kind'] === 'label' ? 1 : 0;
            $days[$k]['line'] += $a['kind'] === 'day_line' ? (int) $a['pence'] : 0;
            if ($a['how'] === 'waiting') {
                $days[$k]['waiting'] = true;
                $days[$k]['reason'] ??= (string) $a['held_reason'];
            }
        }
        // closed as the bill's page says it (RoyalMailViews::days): a bill of the account after the day's first one, or the day older than OPEN_DAYS;
        // "needs a look" when closed and its labels and units billed far apart
        $today = ($this->clock)()->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d');
        foreach ($days as $k => $d) {
            $ranks = array_map(static fn (array $x): string => (string) $x['rank'], array_filter($s['rows'], static fn (array $x): bool
                => (string) $x['service_date'] === $d['day'] && (string) $x['product_code'] === $d['product']));
            $first = $ranks === [] ? '' : substr(min($ranks), 0, 10);
            $later = $first !== '' && ((string) $bill['invoice_date'] > $first || $this->db->value("SELECT 1 FROM carrier_invoice WHERE status = 'live' AND carrier = ? "
                . 'AND account = ? AND invoice_date > ?' . ($replaces === null ? '' : ' AND id <> ' . (int) $replaces) . ' LIMIT 1', [$account['carrier'],
                    $account['account_no'], $first]) !== null);
            $closed = $later || DeliveryBills::daysBetween($d['day'], $today) > RoyalMailViews::OPEN_DAYS;
            $diff = abs($d['labels'] - $d['billed']);
            $days[$k]['status'] = !$closed ? 'open' : ($diff > RoyalMailViews::LOOK_LABELS && $diff * 100 > RoyalMailViews::LOOK_PCT * max($d['labels'], $d['billed'])
                ? 'look' : 'closed');
        }
        ksort($days);
        // the "needs a look" list of the bill's days with it (DL86 7): red when a day or a manifest is billed more than its labels by more than
        // the setting; the parcels in no report, the odd services, the money of no label (never money: every penny is in the split above)
        $lookP2g = 0;
        $look = RoyalMailLook::forDays($this->db, (int) $account['id'], array_values(array_unique(array_map(static fn (array $r): string => (string) $r['service_date'],
            [...$rows, ...($replaces === null ? [] : self::billRows($this->db, [$replaces]))]))), $rows, $gone, false, $lookP2g);
        $red = [];
        foreach ($look as $i) {
            if ($i['kind'] === 'billed_more') {
                $red[$i['day'] . '|' . $i['product']] = true;
            }
        }
        foreach ($days as $k => $d) {
            $days[$k]['red'] = isset($red[$k]);
        }
        $live = $this->db->one('SELECT id, file_sha256 FROM carrier_invoice WHERE live_key = ?', [self::key($bill)]);
        return ['carrier' => $bill['carrier'], 'account' => $bill['account'], 'invoice_no' => $bill['invoice_no'], 'invoice_date' => $bill['invoice_date'],
            'period_from' => $bill['period_from'], 'period_to' => $bill['period_to'], 'net' => $bill['net'], 'vat' => $bill['vat'], 'gross' => $bill['gross'],
            'rows' => count($bill['rows']), 'sha256' => $bill['sha256'], 'live_id' => $live === null ? null : (int) $live['id'],
            'same_file' => $live !== null && $live['file_sha256'] === $bill['sha256'], 'where' => $split['where'], 'others' => $split['others'], 'gone' => $split['gone'],
            'plan_sha256' => self::planSha($split), 'days' => array_values($days), 'waiting' => self::waitingOf($s['desired'], 0), 'state' => $account['state'], 'look' => $look,
            'look_p2g' => $lookP2g,
            'bill_rows' => array_map(static fn (array $r): array => ['row_no' => (int) $r['row_no'], 'service_date' => (string) $r['service_date'],
                'product_code' => (string) $r['product_code'], 'qty' => (int) $r['qty'], 'net' => (int) $r['net'], 'ref_kind' => (string) $r['ref_kind'],
                'ref_no' => $r['ref_no'] === null ? null : (string) $r['ref_no'], 'sales_order' => $r['sales_order'] === null ? null : (string) $r['sales_order']], $rows)];
    }

    /**
     * A plan's split (DL79, DL80): where the bill's money goes (its allocations by destination, shop, party, reason and the day's line) and what
     * moves on the bills already live (their allocations ended and added, by the same groups; the bill it replaces left out: it goes whole).
     *
     * @param array<string, mixed> $s scope()
     * @return array{where: array<string, int>, others: array<string, array{in: int, out: int}>, exact: list<list<string>>}
     */
    private static function split(array $s, int $invoiceId, ?int $replaces): array
    {
        $key = static fn (array $a): string => $a['dest'] . '|' . ($a['channel_id'] ?? '') . '|' . ($a['party_id'] ?? '') . '|' . ($a['held_reason'] ?? '') . '|'
            . ($a['kind'] === 'day_line' ? 'day_line' : '');
        $where = [];
        foreach ($s['desired'] as $a) {
            if ((int) $a['invoice_id'] === $invoiceId) {
                $where[$key($a)] = ($where[$key($a)] ?? 0) + (int) $a['pence'];
            }
        }
        // what moves on the other live bills, by bill and service day (two bills' moves never cancel out: the Codex check r5, MEDIUM 4), IN and
        // OUT apart (gross: two equal moves of one group never hide each other; the Codex check r6, F7; DL82)
        $others = [];
        $exact = [];
        foreach ([[$s['add'], 'in'], [$s['end'], 'out']] as [$set, $way]) {
            foreach ($set as $a) {
                $inv = (int) $a['invoice_id'];
                if ($inv !== $invoiceId && $inv !== $replaces) {
                    // charges and credits apart too (a charge and a credit of one group never cancel in a column: the Codex check r7, M2)
                    $k = $inv . '|' . $a['day'] . '|' . $key($a) . '|' . ((int) $a['pence'] < 0 ? '-' : '+');
                    $others[$k] ??= ['in' => 0, 'out' => 0];
                    $others[$k][$way] += (int) $a['pence'];
                    $exact[] = ($way === 'in' ? '+' : '-') . PooledPlanner::identity($a);
                }
            }
        }
        $others = array_filter($others, static fn (array $m): bool => $m['in'] !== 0 || $m['out'] !== 0);
        // the bill a correction replaces: its live allocations as they are now (Store refuses when they moved since the check: the Codex check r6,
        // F6), and what it takes out of the profit by day and destination (shown: the Codex check r7, M1)
        $gone = [];
        $takesOut = [];
        foreach ($replaces === null ? [] : ($s['existing'] ?? []) as $a) {
            if ((int) $a['invoice_id'] === $replaces) {
                $gone[] = PooledPlanner::identity($a);
                // charges and credits apart (the Codex check r8: a charge and a credit of one day and destination never cancel in the table)
                $k = $a['day'] . '|' . $key($a) . '|' . ((int) $a['pence'] < 0 ? '-' : '+');
                $takesOut[$k] = ($takesOut[$k] ?? 0) + (int) $a['pence'];
            }
        }
        sort($gone, SORT_STRING);
        ksort($takesOut);
        // the fingerprint of the plan itself: every allocation of the bill (its own number left out: 0 when checked, its id when stored) and
        // every allocation of another bill that ends or is added (DL81)
        $mine = [];
        foreach ($s['desired'] as $a) {
            if ((int) $a['invoice_id'] === $invoiceId) {
                $mine[] = PooledPlanner::identity(['invoice_id' => 0] + $a);
            }
        }
        sort($mine, SORT_STRING);
        sort($exact, SORT_STRING);
        ksort($where);
        ksort($others);
        return ['where' => $where, 'others' => $others, 'exact' => [$mine, $exact, $gone], 'gone' => $takesOut];
    }

    /**
     * The days of a bill whose money waits in a plan, each with its reason and pence (every product: the Codex check r9 M18).
     *
     * @param list<array<string, mixed>> $desired
     * @return list<array{day: string, reason: string, pence: int}>
     */
    private static function waitingOf(array $desired, int $invoiceId): array
    {
        $out = [];
        foreach ($desired as $a) {
            if ((int) $a['invoice_id'] === $invoiceId && $a['how'] === 'waiting') {
                $k = $a['day'] . '|' . $a['held_reason'];
                $out[$k] ??= ['day' => (string) $a['day'], 'reason' => (string) $a['held_reason'], 'pence' => 0];
                $out[$k]['pence'] += (int) $a['pence'];
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** @param array{where: array<string, int>, others: array<string, array{in: int, out: int}>, exact: list<list<string>>} $split */
    private static function planSha(array $split): string
    {
        return hash('sha256', json_encode($split['exact'], JSON_THROW_ON_ERROR));
    }

    /**
     * The go-live kit's undo, once every live bill of the run is undone (DL90 K8): under the bills' lock and only while the writes are held by
     * this run, a bill left "loading" by a write that never finished is undone as "not stored" and every allocation of a bill that no longer
     * counts is ended (sweep()); then what is left is counted there: the undo may switch only at 0 loading, 0 live and 0 unended allocations.
     *
     * @return array{loading: int, live: int, unended: int}
     */
    public function cleanupForUndo(Caller $caller, string $holdRun): array
    {
        $this->bills->authoriseWrite($caller);
        return $this->bills->inLock(function () use ($holdRun): array {
            if (self::heldBy($this->db) !== $holdRun) {
                throw new CwException('not_held', 'the Royal Mail writes are not held by this run: nothing was done', 409);
            }
            $this->sweep();
            $pooled = "SELECT code FROM carrier WHERE family = 'pooled'";
            return ['loading' => (int) $this->db->value("SELECT COUNT(*) FROM carrier_invoice WHERE status = 'loading' AND carrier IN ({$pooled})"),
                'live' => (int) $this->db->value("SELECT COUNT(*) FROM carrier_invoice WHERE status = 'live' AND carrier IN ({$pooled})"),
                // Royal Mail's own (pooled) allocations only: another carrier family's (Parcel2Go's per-charge money, CW-1160) is not Royal Mail's to undo
                'unended' => (int) $this->db->value("SELECT COUNT(*) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.carrier IN ({$pooled}) "
                    . 'WHERE a.ended_at IS NULL')];
        });
    }

    /**
     * The go-live kit's hold (HOLD_SETTING) set or cleared, under the bills' lock, only from the run it names now ($expected: null = not held):
     * set from "not held" to a run (U1), cleared by that run only (U4, or the lead's unhold). The kit only (a system caller): the settings screen
     * and bin/settings.php never move it (Settings::change refuses the key: the astra re-check of b581e70, K2; DL91). History and audit as a setting.
     */
    public function setHold(Caller $caller, ?string $expected, ?string $run, string $reason = 'the Royal Mail go-live kit'): void
    {
        if ($caller->staffUserId !== null) {
            throw new CwException('forbidden', 'the Royal Mail hold is set and cleared by the go-live kit only', 403);
        }
        if ($run !== null && preg_match('/^[a-z0-9][a-z0-9_.:-]{7,63}$/D', $run) !== 1) {
            throw new CwException('bad_run', 'a run id is 8-64 of a-z, 0-9, _ . : -', 422);
        }
        $reason = \CW\Admin\ConfigHistory::reason($reason);
        $this->bills->inLock(function () use ($caller, $expected, $run, $reason): void {
            $this->db->transaction(function (Db $db) use ($caller, $expected, $run, $reason): void {
                $row = $db->one('SELECT JSON_UNQUOTE(value_json) AS v FROM app_setting WHERE setting_key = ? FOR UPDATE', [self::HOLD_SETTING])
                    ?? throw new CwException('no_hold_setting', 'this schema has no setting ' . self::HOLD_SETTING, 409);
                $now = $row['v'] === null || (string) $row['v'] === '' ? null : (string) $row['v'];
                if ($now !== $expected) {
                    throw new CwException('not_held', sprintf('the Royal Mail hold is %s, not %s: nothing was changed', $now ?? 'not set', $expected ?? 'not set'), 409);
                }
                if ($now === $run) {
                    return;
                }
                $old = \CW\Admin\ConfigHistory::state($db, 'setting', self::HOLD_SETTING);
                $db->exec('UPDATE app_setting SET value_json = CAST(? AS JSON), updated_actor = ?, updated_at = NOW(6) WHERE setting_key = ?',
                    [json_encode($run ?? '', JSON_THROW_ON_ERROR), $caller->actor, self::HOLD_SETTING]);
                $new = \CW\Admin\ConfigHistory::state($db, 'setting', self::HOLD_SETTING) ?? throw new \LogicException('the hold setting vanished');
                $v = \CW\Admin\ConfigHistory::record($db, $caller, 'setting', self::HOLD_SETTING, 'change', $old ?? $new, $new, $reason);
                Audit::write($db, $caller, 'setting.change', 'app_setting', self::HOLD_SETTING, null, ['key' => self::HOLD_SETTING, 'before' => $now ?? '',
                    'after' => $run ?? '', 'reason' => $reason, 'version' => $v['version']]);
            });
        });
    }

    /**
     * CW-1230 (MC10, MC22; round 3, A3-M2): the extra condition of the pin statements (a: the allocation, l: its label), for the MONEY channels' labels
     * only: an allocation with no parcel (a reference's) is never pinned, nor one whose shop is no party of the label's account any more (its party
     * unlinked: its labels are planned again by the party's rules, never pinned back before that). Every other shop's allocation: no condition at
     * all; with no money channel switched on the statements are the base release's byte for byte.
     */
    private function pinScope(): string
    {
        return self::pinScopeOf($this->db);
    }

    /** pinScope() of a plan's own connection. */
    private static function pinScopeOf(Db $db): string
    {
        return self::pinScopeFor(\CW\ChannelKind::moneyIds($db));
    }

    /** pinScope() of these money channels (CW-1247, R8: a plan reads them once). @param list<int> $ids */
    private static function pinScopeFor(array $ids): string
    {
        return $ids === [] ? '' : ' AND (a.channel_id NOT IN (' . implode(', ', $ids) . ') OR (a.parcel_ref IS NOT NULL AND EXISTS (SELECT 1 FROM carrier_account_party ap '
            . 'JOIN delivery_party dp ON dp.id = ap.party_id WHERE ap.account_id = l.account_id AND dp.channel_id = a.channel_id)))';
    }

    /** The run that holds every Royal Mail write (HOLD_SETTING), null when none does. */
    public static function heldBy(Db $db): ?string
    {
        $v = $db->value('SELECT JSON_UNQUOTE(value_json) FROM app_setting WHERE setting_key = ?', [self::HOLD_SETTING]);
        return $v === null || (string) $v === '' ? null : (string) $v;
    }

    /**
     * Refuses a Royal Mail write while the writes are held (DL90 K2); with $run (the kit's undo), refuses unless the hold names EXACTLY that run:
     * a run the lead gave up (its hold cleared) undoes nothing more (the astra re-check of b581e70, K2; DL91).
     */
    private function notHeld(?string $run = null): void
    {
        $held = self::heldBy($this->db);
        if ($run !== null) {
            if ($held !== $run) {
                throw new CwException('not_held', 'the Royal Mail writes are not held by this run' . ($held === null ? ' (not held at all)' : '') . ': nothing was done', 409);
            }
            return;
        }
        if ($held !== null) {
            throw new CwException('writes_held', 'Royal Mail bills are on hold just now (CW is being rolled back): nothing was saved. Try again later, or ask the CW '
                . 'team.', 423);
        }
    }

    // ---- labels ----------------------------------------------------------------------------------------------------------------------

    /**
     * Click & Drop's "Manifested Orders" report (DL48): its labels added or their empty fields filled, the file never kept (its sha256 in the
     * audit), then the keys they touch planned again.
     *
     * @return array<string, mixed>
     */
    public function importReport(Caller $caller, int $accountId, string $bytes, string $from, string $to): array
    {
        $this->bills->authoriseWrite($caller);
        $account = CarrierSettings::account($this->db, $accountId);
        self::reportDays($from, $to, ($this->clock)());
        $r = ClickAndDropReport::read($bytes, CarrierSettings::channels($this->db, $accountId));
        if ($r['kind'] !== 'manifested') {
            // only the Manifested Orders report covers days (the Codex check r9 H1; DL84): its Despatched Orders report is refused whole
            throw new CwException('not_manifested', 'this is not Click & Drop\'s "Manifested Orders" report (it has no Company and Department columns: a Despatched Orders '
                . 'report?). Run Reports > Manifested Orders for the days and upload that. Nothing was saved.', 422, ['field' => 'file']);
        }
        // the report is the account's: every label of it in one of the account's own Click & Drop channels (another account's report would put
        // its labels on this account's bills: the Codex check r1, HIGH 2). A channel CW does not know is never named (it is free text).
        // EVERY substantive row counted, before rows are skipped for their tracking numbers (the final review, F4)
        $others = (int) $r['foreign'];
        if ($others > 0) {
            throw new CwException('other_account', sprintf('this report has %d rows of no Click & Drop channel or of one account %s does not have: is it this account\'s report? '
                . 'Nothing was saved.', $others, $account['account_no']), 422, ['field' => 'file']);
        }
        if ($r['labels'] === []) {
            // no row with a usable tracking number: no label, so no day covered (the final review, F4)
            throw new CwException('no_labels', 'this report has no label CW can read (no row with a Royal Mail tracking number): is it the right report? Nothing was saved.',
                422, ['field' => 'file']);
        }
        return ['rows' => $r['rows'], 'skipped' => $r['skipped'], 'sha256' => $r['sha256']] + $this->importReportLabels($caller, $account['id'], $r['labels'], $from, $to,
            $r['sha256'], (int) $r['rows'], $r['row_days']);
    }

    /**
     * A report's labels AND the days it covers (DL84): its From..To as it was run in Click & Drop, every label's manifest day inside them, its
     * To before today (a day not over is never covered); the labels, the import and its days covered written in ONE transaction, then every
     * group touching those days planned again (kept due until a plan takes them).
     *
     * Private (the Codex check r9 H2): labels and cover come only from a report read whole (importReport()).
     *
     * @param list<array<string, mixed>> $labels
     * @param list<?string> $rowDays the manifest day of EVERY row of the report with a tracking number or a manifest date (a row skipped too:
     *   the Codex check r9 H3); null: no manifest date
     * @return array<string, mixed> importLabels()'s, with the import's id and its days
     */
    private function importReportLabels(Caller $caller, int $accountId, array $labels, string $from, string $to, string $sha256, int $rows, array $rowDays): array
    {
        $this->bills->authoriseWrite($caller);
        $days = self::reportDays($from, $to, ($this->clock)());
        foreach ($rowDays as $i => $d) {
            if ($d === null || $d < $from || $d > $to) {
                throw new CwException('bad_report_days', sprintf('a row of the report (%d) is %s, outside the days it was run for (%s to %s): run the report for the days '
                    . 'it holds, then upload it again. Nothing was saved.', $i + 1, $d === null ? 'not manifested' : 'of ' . $d, $from, $to), 422, ['field' => 'file']);
            }
        }
        foreach ($labels as $i => $l) {
            $d = $l['manifest_day'] ?? null;
            if (!is_string($d) || $d < $from || $d > $to) {
                throw new CwException('bad_report_days', sprintf('row %d of the report is %s, outside the days it was run for (%s to %s): run the report for the days it '
                    . 'holds, then upload it again. Nothing was saved.', $i + 1, is_string($d) ? 'of ' . $d : 'not manifested', $from, $to), 422, ['field' => 'file']);
            }
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1) {
            throw new CwException('bad_report', 'the report\'s fingerprint is not one', 500);
        }
        return $this->importLabels($caller, $accountId, $labels, 'report', ['sha256' => $sha256, 'from' => $from, 'to' => $to], ['from' => $from, 'to' => $to,
            'days' => $days, 'sha256' => $sha256, 'rows' => $rows]);
    }

    /**
     * The days a report covers: its From..To, From not after To, To before today (UK), at most 93 days.
     *
     * @return list<string>
     */
    private static function reportDays(string $from, string $to, \DateTimeImmutable $now): array
    {
        $today = $now->setTimezone(new \DateTimeZone('Europe/London'))->format('Y-m-d');
        $ok = static fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d) === 1 && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
        if (!$ok($from) || !$ok($to) || $from > $to) {
            throw new CwException('bad_report_days', 'give the From and To days the report was run for in Click & Drop (From not after To). Nothing was saved.', 422,
                ['field' => 'from']);
        }
        if ($to >= $today) {
            throw new CwException('bad_report_days', "the report's To day ({$to}) is not over yet: run it up to yesterday at the latest. Nothing was saved.", 422, ['field' => 'to']);
        }
        $days = [];
        for ($d = $from; $d <= $to; $d = (new \DateTimeImmutable($d))->modify('+1 day')->format('Y-m-d')) {
            $days[] = $d;
            if (count($days) > 93) {
                throw new CwException('bad_report_days', 'a report of more than 93 days: run it for a shorter time. Nothing was saved.', 422, ['field' => 'from']);
            }
        }
        return $days;
    }

    /**
     * Labels from a source stored (one row per account and tracking number: a new one added; one there already only has its EMPTY fields
     * filled, the first source's value stays), then the keys they touch planned again (a failure there leaves the labels stored: the nightly
     * plans them; said in replan_error).
     *
     * @param list<array<string, mixed>> $labels ClickAndDropReport shapes
     * @param array<string, mixed> $audit more for the audit row (never a label)
     * @param array{from: string, to: string, days: list<string>, sha256: string, rows: int}|null $read a report import's From..To and days covered (DL84),
     *   stored with its labels
     * @return array{labels: int, added: int, filled: int, differs: int, replanned: ?int, replan_error: ?string}
     */
    private function importLabels(Caller $caller, int $accountId, array $labels, string $source, array $audit = [], ?array $read = null): array
    {
        if ($source !== 'report') {
            // phase 1 is report-only: the Click & Drop API pull is phase 2, nothing of it moves money (DL84)
            throw new CwException('phase_2', 'labels come from Click & Drop\'s "Manifested Orders" report only (the API pull is phase 2). Nothing was saved.', 422);
        }
        $this->bills->authoriseWrite($caller);
        $account = CarrierSettings::account($this->db, $accountId);
        return $this->bills->inLock(function () use ($caller, $account, $labels, $source, $audit, $read): array {
            $this->bills->authoriseWrite($caller); // again once the lock is held (the Codex check r3, new MEDIUM 2)
            $this->notHeld();
            // the account read again now the lock is held: switched off, its labels are still read (a new account is filled so) but its bills are
            // not planned (no money moves while it is off: the Codex check r4, MEDIUM; DL80)
            $account = CarrierSettings::account($this->db, $account['id']);
            if ($read !== null) {
                // the same report again (DL86 10, the Codex check r10 #1): its file covers only the days it was first loaded for; the same days
                // again: "already loaded", nothing written
                $was = $this->db->one('SELECT id, from_day, to_day, imported_at FROM carrier_report_import WHERE account_id = ? AND file_sha256 = ? ORDER BY id LIMIT 1',
                    [$account['id'], $read['sha256']]);
                if ($was !== null) {
                    if ((string) $was['from_day'] !== $read['from'] || (string) $was['to_day'] !== $read['to']) {
                        throw new CwException('already_loaded', sprintf('This report was already loaded for %s to %s (on %s): the same file cannot cover other days. '
                            . 'Run the "Manifested Orders" report for the days you want and upload that. Nothing was saved.', (string) $was['from_day'], (string) $was['to_day'],
                            self::when((string) $was['imported_at'])), 409, ['field' => 'file']);
                    }
                    // ... but what its first import left due (an order busy then) is planned now, and what is still due said (the final review, F12)
                    $out = ['labels' => count($labels), 'added' => 0, 'filled' => 0, 'differs' => 0, 'replanned' => 0, 'replan_error' => null,
                        'import_id' => (int) $was['id'], 'days' => [], 'already' => true];
                    $due = array_map('strval', $this->db->column('SELECT day FROM carrier_replan_due WHERE account_id = ? AND day BETWEEN ? AND ? ORDER BY day',
                        [$account['id'], $read['from'], $read['to']]));
                    if ($due !== [] && $account['state'] === 'active') {
                        // the pins earlier writes left due done first, as for any import (the Fable re-check of b581e70, L2; DL81)
                        $this->drainPins();
                        $this->replanNow($caller, $account, $due, $out);
                    }
                    $out['still_due'] = (int) $this->db->value('SELECT COUNT(*) FROM carrier_replan_due WHERE account_id = ? AND day BETWEEN ? AND ?',
                        [$account['id'], $read['from'], $read['to']]);
                    return $out;
                }
            }
            // the pins earlier writes left due done first: no plan here moves a label off the parcel its first price was on (the Codex check r5,
            // MEDIUM 6; DL81)
            $this->drainPins();
            // the labels, the import and the days it covers in ONE transaction (a day is never covered without its labels: DL84), and the days
            // made due with them
            $u = $this->db->transaction(function (Db $db) use ($caller, $account, $labels, $source, $audit, $read): array {
                $u = $this->upsert($caller, $account, $labels, $source, $audit);
                $at = Clock::db(($this->clock)());
                // the days whose groups this changes: its labels' manifest days (in chunks: a long catch-up has many labels) and a report's days,
                // kept due with the labels until a plan takes them, however old the day (DL83, DL84)
                $due = [];
                foreach (array_chunk($u['all'], 500) as $chunk) {
                    foreach ($db->column('SELECT DISTINCT manifest_day FROM carrier_label WHERE manifest_day IS NOT NULL AND id IN (' . implode(', ', array_fill(0, count($chunk), '?'))
                        . ')', $chunk) as $d) {
                        $due[(string) $d] = true;
                    }
                }
                foreach ($read['days'] ?? [] as $d) {
                    $due[$d] = true;
                }
                ksort($due);
                $due = array_keys($due);
                foreach (array_chunk($due, 200) as $chunk) {
                    $db->exec('INSERT INTO carrier_replan_due (account_id, day, since) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)'))
                        . ' AS n ON DUPLICATE KEY UPDATE since = carrier_replan_due.since', array_merge(...array_map(static fn (string $d): array => [$account['id'], $d, $at], $chunk)));
                }
                $u['due'] = $due;
                $u['import_id'] = null;
                if ($read !== null) {
                    // the report import and the days it covers, with its labels (a day is never covered without them: DL84)
                    $u['import_id'] = $db->insert('INSERT INTO carrier_report_import (account_id, from_day, to_day, file_sha256, rows_read, labels, staff_user_id, actor, '
                        . 'imported_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$account['id'], $read['from'], $read['to'], $read['sha256'], $read['rows'], count($labels),
                            $caller->staffUserId, $caller->actor, $at]);
                    foreach (array_chunk($read['days'], 200) as $chunk) {
                        $db->exec('INSERT INTO carrier_day_cover (account_id, day, import_id) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')),
                            array_merge(...array_map(static fn (string $d): array => [$account['id'], $d, $u['import_id']], $chunk)));
                    }
                    DeliveryEstimateRevision::bump($db, 'rm_report.import'); // a report's days and labels in, in this write (DE18)
                }
                return $u;
            });
            $out = ['labels' => count($labels), 'added' => $u['added'], 'filled' => $u['filled'], 'differs' => $u['differs'], 'replanned' => null, 'replan_error' => null,
                'import_id' => $u['import_id'], 'days' => $read['days'] ?? [], 'already' => false];
            if ($u['due'] === [] || $account['state'] !== 'active') {
                return ['replanned' => 0, 'still_due' => $read === null ? 0 : (int) $this->db->value('SELECT COUNT(*) FROM carrier_replan_due WHERE account_id = ? '
                    . 'AND day BETWEEN ? AND ?', [$account['id'], $read['from'], $read['to']])] + $out;
            }
            // every group touching a day whose labels or reading changed: its rows of that date, and the groups (day, manifest, sales order) of every
            // label of the account manifested that day, billed under another date or not (the Codex checks r1 MEDIUM 5, r5 MEDIUM 3, r6 F5, r7 H5;
            // DL82, DL83); then those days are due no more
            $this->replanNow($caller, $account, $u['due'], $out);
            $out['still_due'] = $read === null ? 0 : (int) $this->db->value('SELECT COUNT(*) FROM carrier_replan_due WHERE account_id = ? AND day BETWEEN ? AND ?',
                [$account['id'], $read['from'], $read['to']]);
            return $out;
        });
    }

    /**
     * An import's due days planned now (under the bills' lock), what failed said in $out['replan_error'] (its days stay due: the nightly, or the
     * same report again, plans them).
     *
     * @param list<string> $due
     * @param array<string, mixed> $out
     */
    private function replanNow(Caller $caller, array $account, array $due, array &$out): void
    {
        try {
            $this->failed = [];
            $out['replanned'] = $this->replanDays($caller, $account, $due);
            if ($this->failed !== []) {
                $out['replan_error'] = count(array_unique($this->failed)) . ' group(s) of the bills could not be planned just now (an order busy): their days stay due and '
                    . 'the nightly run plans them (or upload the same report again)';
                $this->failed = [];
            }
        } catch (CwException | \PDOException $e) {
            $code = $e instanceof \PDOException ? Db::driverCode($e) : null;
            $out['replan_error'] = $e instanceof CwException ? $e->getMessage() : 'the bills could not be planned again just now (database error ' . ($code ?? 'unknown')
                . '): the nightly run does it';
        }
    }

    /**
     * The nightly (DL66): every key of the live rows of the last $days days, of every active pooled account (or one), planned again.
     *
     * @return int the allocations ended or added
     */
    public function replan(Caller $caller, ?int $accountId = null, int $days = self::REPLAN_DAYS, ?string $holdRun = null): int
    {
        // CW-1230 round 2 (Codex 1, A-H2; docs/decisions.md MC8): the go-live kit's CUTOVER replan, while its own run holds every Royal Mail write: the
        // hold is checked again under the bills' lock at every step (notHeld($holdRun): exactly that run, else refused, nothing done), so the kit's
        // link, this replan, its drift and its penny compare all happen before any other writer can run (the hold is let go only after them).
        // Without $holdRun: the nightly, refused while held, as before.
        if ($holdRun !== null && $caller->staffUserId !== null) {
            throw new CwException('forbidden', 'the cutover replan is the go-live kit\'s (a server tool) only', 403);
        }
        $this->replanRun = $holdRun;
        try {
            return $this->replanAll($caller, $accountId, $days);
        } finally {
            $this->replanRun = null;
        }
    }

    /** The hold's run a cutover replan runs under (replan(); null: none). */
    private ?string $replanRun = null;

    /** replan()'s work. */
    private function replanAll(Caller $caller, ?int $accountId, int $days): int
    {
        $this->bills->authoriseWrite($caller);
        $at = Clock::db(($this->clock)());
        $edge = self::edgeDays(($this->clock)(), $days);
        // the allocations of bills that no longer count ended, whatever the accounts' state (the Codex check r1, MEDIUM 8), and every label whose
        // committed price is on an order pinned (a pin a write left undone: DL75)
        $this->bills->inLock(function () use ($at, $edge, $accountId): void {
            $this->notHeld($this->replanRun);
            // FIRST, before the sweep or anything is read: the days about to leave the window made due for every pooled account, in one
            // statement (a run that dies anywhere after never leaves one to age out: the astra re-check of b581e70, F8; DL91); this run's own
            // rows (its `since`) are taken away by replanAccount once every key of the account was planned
            $ids = array_values(array_filter(array_map('intval', $this->db->column("SELECT a.id FROM carrier_account a JOIN carrier c ON c.code = a.carrier "
                . "AND c.family = 'pooled' WHERE a.state = 'active' ORDER BY a.id")), static fn (int $id): bool => $accountId === null || $id === $accountId));
            if ($ids !== []) {
                $this->db->exec('INSERT IGNORE INTO carrier_replan_due (account_id, day, since) VALUES ' . implode(', ', array_fill(0, count($ids) * count($edge), '(?, ?, ?)')),
                    array_merge(...array_map(static fn (array $x): array => [$x[0], $x[1], $at], array_merge(...array_map(static fn (int $id): array
                        => array_map(static fn (string $d): array => [$id, $d], $edge), $ids)))));
            }
            $this->sweep();
            $this->pinCommitted();
            // the checks of the upload screen a day past their time gone (the Codex check r4, D3 LOW 6)
            $this->db->exec('DELETE FROM carrier_bill_check WHERE expires_at < ?', [Clock::db(($this->clock)()->modify('-1 day'))]);
        });
        // the days whose labels changed and whose groups no plan took yet, however old (DL83)
        $this->failed = [];
        $n = $this->drainReplans($caller, $at, $edge);
        foreach (CarrierSettings::pooledAccountIds($this->db) as $id) {
            if ($accountId !== null && $id !== $accountId) {
                continue;
            }
            try {
                // each account read on its own: one that cannot be read never stops the others (the Codex check r9 M16)
                $account = CarrierSettings::account($this->db, $id);
                if ($account['state'] !== 'active') {
                    continue;
                }
                $n += $this->replanAccount($caller, $account, $days, $at);
            } catch (CwException | \PDOException) {
                // one account's error never stops the others (DL84 7): said at the end
                $this->failed[] = 'account:' . $id;
            }
        }
        if ($this->failed !== []) {
            // said once every other group was planned (DL84 7): the days of these stay due, the next run tries them again
            $k = count(array_unique($this->failed));
            $this->failed = [];
            throw new CwException('partial', "{$k} group(s) of the bills could not be planned just now (an order busy, or a database error): their days stay due "
                . "and the next run plans them. Every other group was planned ({$n} allocations changed).", 409);
        }
        return $n;
    }

    /**
     * The first EDGE_DAYS calendar days of the nightly's window of $days days ending today (UK): the days about to leave it.
     *
     * @return list<string>
     */
    private static function edgeDays(\DateTimeImmutable $now, int $days): array
    {
        $since = $now->setTimezone(new \DateTimeZone('Europe/London'))->modify("-{$days} days")->format('Y-m-d');
        $out = [];
        for ($i = 0; $i < self::EDGE_DAYS; $i++) {
            $out[] = (new \DateTimeImmutable($since))->modify("+{$i} days")->format('Y-m-d');
        }
        return $out;
    }

    /** replan()'s one account, under the lock ($at: the run's time, its edge rows' `since`). @param array<string, mixed> $account */
    private function replanAccount(Caller $caller, array $account, int $days, string $at): int
    {
        return $this->bills->inLock(function () use ($caller, $account, $days, $at): int {
            // read again once the lock is held: switched off meanwhile, not planned (the Codex check r3, new MEDIUM 3); held: nothing (DL90 K2), but
            // the hold's own cutover run (A-H2)
            $this->notHeld($this->replanRun);
            $account = CarrierSettings::account($this->db, $account['id']);
            if ($account['state'] !== 'active') {
                return 0;
            }
            $since = ($this->clock)()->setTimezone(new \DateTimeZone('Europe/London'))->modify("-{$days} days")->format('Y-m-d');
            // the days about to leave the window (its first EDGE_DAYS calendar days) made due FIRST, before anything is read, in their own
            // statement (the final review, F8: a run that died reading never leaves one to age out; the Codex check r11 H6); a day already due keeps
            // its row (INSERT IGNORE), so only the rows of THIS run (its own `since`) are taken away again when every key of the run was planned
            $mine = self::edgeDays(($this->clock)(), $days);
            $this->db->exec('INSERT IGNORE INTO carrier_replan_due (account_id, day, since) VALUES ' . implode(', ', array_fill(0, count($mine), '(?, ?, ?)')),
                array_merge(...array_map(static fn (string $d): array => [$account['id'], $d, $at], $mine)));
            $ctx = self::ctx($this->db, $account);
            $rows = self::rowsWhere($this->db, $account, 'r.service_date >= ?', [$since]);
            $failed = count($this->failed);
            $n = $this->replanKeys($caller, $account, self::keysOf($this->db, $account, $ctx, $rows));
            // a group that could not be planned now is kept DUE (its days), so the next run plans it whatever its age: a withdrawal never ages
            // out of the nightly's days (the Codex check r9 H15)
            $this->keepDue($account, array_slice($this->failed, $failed));
            if (count($this->failed) === $failed) {
                $this->db->exec('DELETE FROM carrier_replan_due WHERE account_id = ? AND since = ? AND day IN (' . implode(', ', array_fill(0, count($mine), '?')) . ')',
                    [$account['id'], $at, ...$mine]);
            }
            return $n;
        });
    }

    /**
     * The Royal Mail health alert (DL84 8, DL86), for every active pooled account, each inside its own failure boundary (the Codex check r10
     * #15): rm_report_missing when a day of the last whole week (Monday to Sunday) is covered by no report import by the Tuesday after it, 12:00
     * UK; rm_days_waiting when a day of a live bill covered by no report has waited more than WAIT_ALERT_DAYS days (counted from the day; DL86 1:
     * only that wait); rm_billed_more when a day x Tracked product or a Special Delivery manifest of the live bills of the nightly's days is billed
     * more than its labels by more than the setting (DL86 7); rm_check_failed when an account could not be checked. A schema before 0078 has none.
     *
     * @return list<array{key: string, kind: string, detail: string, data: array<string, int|string|null>}>
     */
    public static function health(Db $db, \DateTimeImmutable $now): array
    {
        if ($db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'carrier_day_cover'") === null) {
            return [];
        }
        $uk = $now->setTimezone(new \DateTimeZone('Europe/London'));
        // the newest Tuesday 12:00 at or before now: the week before it (its Monday to Sunday) is due
        $tue = $uk->modify('tuesday this week')->setTime(12, 0);
        if ($tue > $uk) {
            $tue = $tue->modify('-7 days');
        }
        $sunday = $tue->modify('-2 days')->format('Y-m-d');
        $monday = $tue->modify('-8 days')->format('Y-m-d');
        $old = $uk->modify('-' . self::WAIT_ALERT_DAYS . ' days')->format('Y-m-d');
        $out = [];
        // the accounts with their numbers read first, in one statement: an account whose check fails is named by its number, so its open alerts
        // are kept (the Codex check r12 F5)
        $numbers = [];
        foreach ($db->all("SELECT a.id, a.account_no FROM carrier_account a JOIN carrier c ON c.code = a.carrier WHERE c.family = 'pooled' ORDER BY a.id") as $r) {
            $numbers[(int) $r['id']] = (string) $r['account_no'];
        }
        foreach ($numbers as $id => $no) {
            try {
                array_push($out, ...self::accountHealth($db, $id, $now, $monday, $sunday, $old));
            } catch (CwException | \PDOException $e) {
                // one account that cannot be checked never hides the others' alerts; it is said itself (the Codex check r10 #15)
                $name = $no;
                $code = $e instanceof CwException ? $e->errorCode : 'database error ' . (Db::driverCode($e) ?? 'unknown');
                $out[] = ['key' => 'rm_check_failed:' . $name, 'kind' => 'rm_check_failed', 'detail' => sprintf('Royal Mail %s: its bills could not be checked just now (%s)',
                    $name, $code), 'data' => ['account' => $name, 'error' => $code]];
            }
        }
        return $out;
    }

    /** health() of one account. @return list<array{key: string, kind: string, detail: string, data: array<string, int|string|null>}> */
    private static function accountHealth(Db $db, int $id, \DateTimeImmutable $now, string $monday, string $sunday, string $old): array
    {
        $out = [];
        $a = CarrierSettings::account($db, $id);
        if ($a['state'] !== 'active') {
            return [];
        }
        $covered = (int) $db->value('SELECT COUNT(DISTINCT day) FROM carrier_day_cover WHERE account_id = ? AND day BETWEEN ? AND ?', [$a['id'], $monday, $sunday]);
        if ($covered < 7) {
            $out[] = ['key' => 'rm_report_missing:' . $a['account_no'], 'kind' => 'rm_report_missing', 'detail' => sprintf('Royal Mail %s: %d day(s) of %s to %s covered by '
                . 'no Click & Drop report yet', $a['account_no'], 7 - $covered, $monday, $sunday), 'data' => ['account' => $a['account_no'], 'from' => $monday,
                'to' => $sunday, 'days' => 7 - $covered]];
        }
        // only the days covered by no report (DL86 1: nothing else waits; an account switched off is not checked here)
        $long = array_filter(self::waitingDays($db, $a['id']), static fn (array $w): bool => $w['day'] < $old && in_array('not_covered', $w['reasons'], true));
        if ($long !== []) {
            $out[] = ['key' => 'rm_days_waiting:' . $a['account_no'], 'kind' => 'rm_days_waiting', 'detail' => sprintf('Royal Mail %s: %d day(s) of its bills waiting more '
                . 'than %d days (the oldest %s)', $a['account_no'], count($long), self::WAIT_ALERT_DAYS, min(array_column($long, 'day'))),
                'data' => ['account' => $a['account_no'], 'days' => count($long), 'oldest' => min(array_column($long, 'day')), 'limit' => self::WAIT_ALERT_DAYS]];
        }
        // a red Special Delivery row of no single manifest (no_labels) too (the final review, F11)
        $red = array_values(array_filter(RoyalMailLook::recent($db, $a['id'], $now, self::REPLAN_DAYS, true), static fn (array $i): bool => $i['red']
            && in_array($i['kind'], ['billed_more', 'manifest', 'no_labels'], true)));
        if ($red !== []) {
            $pct = RoyalMailLook::pctText(RoyalMailLook::alarmBp($db));
            $out[] = ['key' => 'rm_billed_more:' . $a['account_no'], 'kind' => 'rm_billed_more', 'detail' => sprintf('Royal Mail %s: %d day(s) or manifest(s) billed more '
                . 'than their labels by more than %s%% (a Tracked day: units with no label within 3 days either side) (the oldest %s)', $a['account_no'], count($red), $pct, min(array_column($red, 'day'))),
                'data' => ['account' => $a['account_no'], 'count' => count($red), 'oldest' => min(array_column($red, 'day')), 'pct' => $pct]];
        }
        return $out;
    }

    /**
     * The days of an account's live bills whose money waits (DL84: held whole until its day or group is covered and checked), each with its
     * reasons and pence, oldest first.
     *
     * @return list<array{day: string, reasons: list<string>, pence: int}>
     */
    public static function waitingDays(Db $db, int $accountId): array
    {
        $account = CarrierSettings::account($db, $accountId);
        $out = [];
        foreach ($db->all("SELECT a.day, a.held_reason, SUM(a.pence) AS p FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
            . "AND i.carrier = ? AND i.account = ? WHERE a.ended_at IS NULL AND a.how = 'waiting' GROUP BY a.day, a.held_reason ORDER BY a.day, a.held_reason",
            [$account['carrier'], $account['account_no']]) as $r) {
            $d = (string) $r['day'];
            $out[$d] ??= ['day' => $d, 'reasons' => [], 'pence' => 0];
            $out[$d]['reasons'][] = (string) $r['held_reason'];
            $out[$d]['pence'] += (int) $r['p'];
        }
        return array_values($out);
    }

    /**
     * The live allocations of an account against a plan from scratch of every key of its live rows (the rebuild check of the allocations, DL63):
     * each allocation identity stored and not planned ("- ..."), planned and not stored ("+ ..."). [] when they agree.
     *
     * @return list<string>
     */
    public static function drift(Db $db, int $accountId): array
    {
        $account = CarrierSettings::account($db, $accountId);
        $ctx = self::ctx($db, $account);
        $s = self::scope($db, $account, $ctx, self::keysOf($db, $account, $ctx, self::rowsWhere($db, $account, '1 = 1', [])), [], [], null);
        $out = [];
        foreach ($s['end'] as $a) {
            $out[] = '- ' . PooledPlanner::identity($a);
        }
        foreach ($s['add'] as $a) {
            $out[] = '+ ' . PooledPlanner::identity($a);
        }
        // a live allocation of a live bill's row that no key reached
        $rows = (int) $db->value("SELECT COUNT(*) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' AND i.carrier = ? AND i.account = ? "
            . 'WHERE a.ended_at IS NULL', [$account['carrier'], $account['account_no']]);
        $seen = count($s['existing']);
        if ($rows !== $seen) {
            $out[] = "live allocations of the account: {$rows}, reached by its keys: {$seen}";
        }
        return $out;
    }

    // ---- labels placed by hand (CW-1247) -------------------------------------------------------------------------------------------------

    /** The decision a placement carries out (carrier_label_placed.ticket's shape, 0100). */
    public const PLACE_TICKET = '/^CW-[0-9]{1,6}$/D';
    /** At most this many labels in one placement list (the owner's decision was 19). */
    public const PLACE_MAX = 100;

    /** Whether this instance's last placeLabels() apply committed (R11: an error after it is "written", never "nothing done"). */
    private bool $placeCommitted = false;

    /**
     * TESTS ONLY (D7): a fault the tests make at a stage of the apply ('before_commit': inside its transaction, the end of its write; 'after_commit':
     * right after the guarded write returned, as a commit the server made whose answer was lost). Never set by CW's code: null in production.
     *
     * @var (\Closure(string): void)|null
     */
    public static ?\Closure $placeFault = null;

    public function placeCommitted(): bool
    {
        return $this->placeCommitted;
    }

    /**
     * CW-1247 (docs/decisions.md MC39; the owner, 11 Dec 2026: "fix them", "Build the update"): Royal Mail labels PLACED BY HAND on one order each of
     * a money channel, or ($undo) taken off again. A server tool only (a system caller: no screen, no staff permission); a write names the plan its
     * dry run printed (D2) and never runs inside a caller's transaction (R5). Everything under the bills' lock, refused while the Royal Mail writes
     * are held (DL90 K2):
     *
     *  1. Each label proved again. Placing: its allocation live, of a live bill of this account, a label price held `shop_unknown`, exactly as
     *     listed (one changed row: nothing is done); no pin and no placement; its shop a money channel; exactly ONE order of the shop with that
     *     number, paid, the label's day within [paid UK day - 1, + 21] (MC10's window); a flat product. Taking off (R3): from the placement row
     *     alone (live, this ticket, the listed shop) and the label's price as it is NOW (on the placement's order, or elsewhere when the placement
     *     is no longer followed: then only the placement ends); no order number, paid, window or money check.
     *  2. The plan of the labels' own day x product keys: as things are it must change nothing (no drift); with the placements written (or
     *     ended) it may move only the listed labels' prices (onto their orders; off them, where the rules now put them) and split again the
     *     day lines of those keys, every row's pence the same, every touched bill still its net (the gate); placing, each order proved again (D1);
     *     summed (profit days: the guarded write's own sums, DeliveryBills::moves(); shops, label part and day line apart; orders; held; bills;
     *     where each label ends up) and its sha256, bound to the account, the ticket, the placements written or ended and the final state (D2).
     *     A dry run makes it inside a transaction that is ROLLED BACK (a savepoint inside a caller's one, lesson 62).
     *  3. $apply: ONE guarded write (R1): the placements written (or ended), the plan made in the same transaction (kept for a busy guard's next
     *     try, the placements written again), the orders proved again and the deltas worked out again under the guards (D1, R1) and its sha256
     *     compared with the approved one: anything else is refused 'plan_changed' and the whole attempt rolled back, placements and audit too;
     *     then the allocations ended / added (no pin queued: D3), the profit days moved, the audit row (delivery_label.place / .unplace) holding
     *     this attempt's id (D7), the approved plan's sha256 and its final state (R2), the plan's evidence and the orders verified last. Then the
     *     check: each label as recorded, the keys' current rows as the plan left them, every bill its net, the plan changes nothing.
     *
     * Results: dry | applied | undone (written and checked) | unsettled (written; the check after it differs: D6) | same (done before; the live state
     * is the recorded final state) | differs (done before, nothing written now; the live state is not the recorded one). Refused (nothing written):
     * a CwException. Written but the check could not run: CwException 'written'. The write's end not confirmed (an error that is no refusal, the
     * commit's own): CwException 'uncertain' with this attempt's id, which its audit row carries if it committed (D7).
     *
     * @param list<array<string, mixed>> $list each: alloc_id, invoice_id, label_id, day, pence, channel_id, order_no
     * @return array<string, mixed> result, labels, final (where each label ends up), plan, plan_sha256, moves, shops, orders, held, bills, settled,
     *   attempt, held_sec, seconds
     */
    public function placeLabels(Caller $caller, int $accountId, array $list, string $ticket, bool $undo = false, bool $apply = false, ?string $planSha = null): array
    {
        $this->placeCommitted = false;
        if ($caller->staffUserId !== null || !str_starts_with($caller->actor, 'system:')) {
            throw new CwException('forbidden', 'labels are placed by hand only by the server tool (CW-1247): never from a screen', 403);
        }
        $this->bills->authoriseWrite($caller);
        if (preg_match(self::PLACE_TICKET, $ticket) !== 1) {
            throw new CwException('bad_list', 'the ticket is not of the shape CW-<number>', 422);
        }
        if ($apply && $this->db->pdo()->inTransaction()) {
            // R5: the guards and the bills' lock would be let go before a caller's commit, and a failed attempt could not be rolled back alone
            throw new CwException('in_transaction', 'labels are placed (or taken off) in a write of their own, never inside an open transaction: nothing was done', 409);
        }
        if ($apply && ($planSha === null || preg_match('/^[0-9a-f]{64}$/D', $planSha) !== 1)) {
            // D2: a write carries out exactly the plan its dry run showed
            throw new CwException('plan_needed', 'a write names the plan its dry run printed (its sha256): nothing was done', 422);
        }
        $want = self::placeList($list);
        $since = microtime(true);
        $attempt = bin2hex(random_bytes(8));
        return $this->bills->inLock(function () use ($caller, $accountId, $want, $ticket, $undo, $apply, $since, $planSha, $attempt): array {
            $this->notHeld();
            $account = CarrierSettings::account($this->db, $accountId);
            if (!$undo && $account['state'] !== 'active') {
                // FC4: placing needs an active account; taking off does not (proved from the placements: the way back works on an account switched off)
                throw new CwException('account_off', 'the Royal Mail account is not active: nothing was done', 409);
            }
            $proof = $undo ? $this->unplaceProof($account, $want, $ticket, $caller->actor) : $this->placeProof($account, $want, $ticket);
            $bad = array_filter($proof['labels'], static fn (array $l): bool => $l['verdict'] !== 'ok');
            if ($bad !== []) {
                throw new CwException('not_proven', count($bad) . ' of ' . count($want) . ' labels did not prove: nothing was done ('
                    . implode('; ', array_map(static fn (int $id, array $l): string => "label {$id}: {$l['verdict']}", array_keys($bad), $bad)) . ')', 409,
                    ['labels' => $proof['labels']]);
            }
            $keys = [];
            foreach ($proof['labels'] as $l) {
                $keys['F|' . $l['day'] . '|' . $l['product']] = true;
            }
            $keys = array_keys($keys);
            sort($keys, SORT_STRING);
            $out = ['result' => null, 'mode' => $undo ? 'undo' : 'place', 'state' => $proof['state'], 'labels' => $proof['labels'], 'keys' => $keys, 'final' => [],
                'plan' => null, 'plan_sha256' => null, 'moves' => [], 'shops' => [], 'orders' => [], 'held' => null, 'bills' => [], 'settled' => null, 'attempt' => null,
                'pinned' => 0, 'held_sec' => null, 'checked_at' => null, 'seconds' => null];
            if ($proof['state'] === 'done') {
                // done before: nothing is written now (D6: 'differs' says so)
                $out['settled'] = $this->placeRecorded($account, $proof['labels'], $ticket, $undo, $planSha);
                $out['result'] = $out['settled']['ok'] ? 'same' : 'differs';
                if ($undo && $out['settled']['ok']) {
                    // FC8: the pins the undo's own write left to make (its check after it failed before them): its labels on a CW parcel, not pinned yet
                    $out['pinned'] = $this->placePinsLive(array_keys($proof['labels']));
                }
                $out['seconds'] = round(microtime(true) - $since, 2);
                return $out;
            }
            $ctx = self::ctx($this->db, $account);
            // (a) as things are, the plan of these keys changes nothing: what moves is the placements' doing only
            $s0 = self::scope($this->db, $account, $ctx, $keys, [], [], null);
            if ($s0['end'] !== [] || $s0['add'] !== []) {
                // D4 + FC2: no reconcile of its own, and never the match by hand (it replans every account and DPD too): the scheduled nightly match
                // plans these days again (a placement no longer followed: its label held by it), then this run goes through
                throw new CwException('drift', 'the plan of these labels\' days does not agree with their allocations yet (' . count($s0['end']) . ' to end, '
                    . count($s0['add']) . ' to add' . ($undo ? '; a shop\'s money switched off since the apply leaves its labels on their orders until then' : '')
                    . '): nothing was done. WAIT for the scheduled nightly match (03:35 UK), then run this ' . ($undo ? 'undo' : 'run') . ' again (its dry run '
                    . 'first). Never run bin/match_delivery_bills.php by hand for this: it replans every account, DPD too', 409);
            }
            if (!$apply) {
                $plan = $this->rolledBack(function (Db $db) use ($account, $ctx, $keys, $proof, $ticket, $undo, $caller): array {
                    $this->placeRows($db, $proof['labels'], $ticket, $undo, $caller);
                    return $this->placePlan($db, $account, $ctx, $keys, $proof['labels'], $ticket, $undo);
                });
                self::placeGate($plan, null);
                $out = self::placeOut($out, $plan);
                $out['result'] = 'dry';
                $out['seconds'] = round(microtime(true) - $since, 2);
                return $out;
            }
            // (b) ONE guarded write: the placements and the allocations they move commit together, or nothing does (R1)
            $plan = null;
            try {
                $this->bills->guardedWrite(function (Db $db, bool $fresh = true) use (&$plan, $account, $ctx, $keys, $proof, $ticket, $undo, $caller, $planSha, $attempt): array {
                    $this->placeRows($db, $proof['labels'], $ticket, $undo, $caller);
                    if ($fresh || $plan === null) {
                        $plan = $this->placePlan($db, $account, $ctx, $keys, $proof['labels'], $ticket, $undo);
                        self::placeGate($plan, $planSha);
                    }
                    $s = $plan['s'];
                    return self::guardedPlan($s, function (Db $db) use ($plan, $s, $account, $proof, $ticket, $undo, $caller, $planSha, $attempt): int {
                        // R1 + D1: under the guards, the orders proved again and the plan's profit deltas worked out again (the orders' paid days as
                        // they are now): the approved plan or nothing (a CwException that is not a retry rolls the whole attempt back: the placements,
                        // the allocations, the days, the audit)
                        $moves = DeliveryBills::moves($db, array_values(array_filter(array_map([self::class, 'fact'], $s['end']))),
                            array_values(array_filter(array_map([self::class, 'fact'], $s['add']))));
                        $held = self::heldNow($db, $account);
                        $held = ['before' => $held, 'after' => $held + ((int) $plan['held']['after'] - (int) $plan['held']['before'])];
                        if ((!$undo && self::ordersMoved($db, $proof['labels']) !== []) || $moves !== $plan['moves'] || $held !== $plan['held']
                            || !hash_equals(self::placeSha((int) $account['id'], $ticket, $undo, $plan['targets'], $plan['plan'], $moves, $plan['final'], $held), (string) $planSha)) {
                            throw new CwException('plan_changed', 'what the plan rests on changed while it was written (an order\'s number, ref or paid day): nothing was '
                                . 'written; run the dry run again', 409);
                        }
                        $this->bills->authoriseWrite($caller); // again once everything is held (DL13)
                        self::apply($db, $s, Clock::db(($this->clock)()), false); // D3: no pin queued (its own parcel pins: placePins())
                        $byShop = [];
                        foreach ($proof['labels'] as $l) {
                            $byShop[$l['channel_id']] = ($byShop[$l['channel_id']] ?? 0) + (int) $l['pence'];
                        }
                        ksort($byShop);
                        Audit::write($db, $caller, $undo ? 'delivery_label.unplace' : 'delivery_label.place', 'carrier_account', (string) $account['id'], null, [
                            'ticket' => $ticket, 'attempt' => $attempt, 'labels' => count($proof['labels']), 'label_ids' => array_keys($proof['labels']),
                            'orders' => array_map(static fn (array $l): string => $l['channel_id'] . '|' . $l['order_ref'], $proof['labels']),
                            'label_pence' => array_sum(array_map(static fn (array $l): int => (int) $l['pence'], $proof['labels'])), 'label_pence_by_shop' => $byShop,
                            'keys' => $plan['plan']['keys'], 'targets' => $plan['targets'], 'allocations_ended' => count($s['end']), 'allocations_added' => count($s['add']),
                            'plan_sha256' => $plan['sha256'], 'moves' => $plan['moves'], 'final_labels' => $plan['final']['labels'], 'final_rows' => $plan['final']['rows'],
                            'final_rows_sha256' => $plan['final']['rows_sha256']]);
                        DeliveryEstimateRevision::bump($db, 'rm_bill.place'); // DE18
                        if (self::$placeFault !== null) {
                            (self::$placeFault)('before_commit');
                        }
                        return count($s['end']) + count($s['add']);
                    });
                });
                if (self::$placeFault !== null) {
                    (self::$placeFault)('after_commit');
                }
            } catch (CwException $e) {
                throw $e; // a refusal: the attempt was rolled back, nothing written
            } catch (\Throwable $e) {
                // D7: an error that is no refusal (the commit's own, a lost connection): whether it committed is not known here; this attempt's audit row
                // (written in the same transaction) says so, read on a fresh connection by the caller
                throw new CwException('uncertain', 'the write did not confirm its end (' . (Db::driverCode($e) ?? get_class($e)) . '): whether it committed is not known '
                    . 'here; its record says (attempt ' . $attempt . ')', 500, ['attempt' => $attempt]);
            }
            $this->placeCommitted = true;
            try {
                $out = self::placeOut($out, $plan);
                $out['attempt'] = $attempt;
                $out['held_sec'] = $this->bills->lastHeldSec() === null ? null : round((float) $this->bills->lastHeldSec(), 3);
                $out['checked_at'] = Clock::db(($this->clock)());
                // D3: only this write's own parcel pins (a label an undo leaves on a CW parcel that came since); no other write's queue is drained
                $out['pinned'] = $this->placePins($plan['s']);
                $out['settled'] = $this->placeSettled($account, $proof['labels'], $keys, $plan['final']);
            } catch (\Throwable $e) {
                // R11: the placements and the allocations ARE committed; only the check after them failed
                throw new CwException('written', 'WRITTEN: the placements and the allocations they move are committed, but the check after them could not run ('
                    . ($e instanceof CwException ? $e->errorCode : 'database error ' . (Db::driverCode($e) ?? get_class($e))) . '): run the same command again (it checks '
                    . 'and says same)', 500, ['attempt' => $attempt]);
            }
            // D6: written and checked; written but the check differs (unsettled: the write stands, a later change came)
            $out['result'] = !$out['settled']['ok'] ? 'unsettled' : ($undo ? 'undone' : 'applied');
            $out['seconds'] = round(microtime(true) - $since, 2);
            return $out;
        });
    }

    /**
     * D3: the pins of THIS write's own allocations on a CW parcel (an undo that leaves a label on its order through a parcel that came since; a
     * placement's never: it names no parcel), each counted again as every first pin is (pinChecked: exactly that one parcel in the window); a label
     * refused one has its keys made due (as pinDue does). No other write's pin is touched.
     *
     * @param array<string, mixed> $s the plan written
     * @return int the labels pinned
     */
    private function placePins(array $s): int
    {
        $cands = [];
        foreach ($s['add'] as $a) {
            if ($a['dest'] === 'order' && $a['label_id'] !== null && $a['parcel_ref'] !== null) {
                $cands[] = ['label_id' => (int) $a['label_id'], 'ch' => (int) $a['channel_id'], 'oref' => (string) $a['order_ref'], 'pref' => (string) $a['parcel_ref']];
            }
        }
        if ($cands === []) {
            return 0;
        }
        $refused = $this->pinChecked($cands);
        if ($refused !== []) {
            $this->refusedDue($refused);
        }
        return count($cands) - count($refused);
    }

    /**
     * FC8: an undo run again once done: its labels left on their order through a CW parcel and not pinned yet (its check after the write failed
     * before its pins) pinned now, each counted again (placePins' rule). No other label is looked at.
     *
     * @param list<int> $labelIds
     * @return int the labels pinned
     */
    private function placePinsLive(array $labelIds): int
    {
        $cands = [];
        foreach ($this->db->all("SELECT a.label_id, a.channel_id, a.order_ref, a.parcel_ref FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
            . "AND i.status = 'live' JOIN carrier_label l ON l.id = a.label_id AND l.cw_parcel_ref IS NULL WHERE a.ended_at IS NULL AND a.kind = 'label' AND a.dest = 'order' "
            . 'AND a.parcel_ref IS NOT NULL AND a.label_id IN (' . implode(', ', array_fill(0, count($labelIds), '?')) . ') ORDER BY a.label_id', $labelIds) as $a) {
            $cands[] = ['label_id' => (int) $a['label_id'], 'ch' => (int) $a['channel_id'], 'oref' => (string) $a['order_ref'], 'pref' => (string) $a['parcel_ref']];
        }
        if ($cands === []) {
            return 0;
        }
        $refused = $this->pinChecked($cands);
        if ($refused !== []) {
            $this->refusedDue($refused);
        }
        return count($cands) - count($refused);
    }

    /**
     * D1: the placed orders proved again (exactly ONE order of each label's shop with its number, the order the placement names, paid on the day the
     * proof read; FC1: its ref IS its number, as every order of these WooCommerce shops has it, so a second order of the number can never be stored
     * past sale_order's key): the labels whose proof no longer holds, empty when all do.
     *
     * @param array<int, array<string, mixed>> $labels placeProof() labels
     * @return list<int>
     */
    private static function ordersMoved(Db $db, array $labels): array
    {
        $moved = [];
        foreach ($labels as $id => $l) {
            $orders = array_map(static fn (array $o): string => $o['order_ref'] . '|' . ($o['day'] ?? ''), $db->all('SELECT order_ref, day FROM sale_order WHERE channel_id = ? '
                . 'AND order_no = ? ORDER BY order_ref', [(int) $l['channel_id'], (string) $l['order_no']]));
            $placed = $db->one('SELECT order_no, day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [(int) $l['channel_id'], (string) $l['order_ref']]);
            if ($orders !== [$l['order_ref'] . '|' . $l['paid_day']] || $placed === null || (string) $placed['day'] !== (string) $l['paid_day']
                || (string) $l['order_ref'] !== (string) $l['order_no'] || (string) $placed['order_no'] !== (string) $l['order_ref']) {
                $moved[] = (int) $id;
            }
        }
        return $moved;
    }

    /**
     * The plan's gate: given the approved plan's sha256 (an apply), another plan is 'plan_changed' first; then anything the list is not for is
     * 'gate'. Either refusal rolls back whatever its attempt wrote.
     *
     * @param array<string, mixed> $plan placePlan()
     */
    private static function placeGate(array $plan, ?string $planSha): void
    {
        if ($plan['orders_moved'] !== []) {
            // D1: a label's order is no longer the one proved (renumbered, a second order of its number, its paid day moved)
            throw new CwException('plan_changed', 'the order of label(s) ' . implode(', ', $plan['orders_moved']) . ' is no longer the one proved (its number, ref or paid '
                . 'day changed): nothing was written; run the dry run again', 409);
        }
        if ($planSha !== null && !hash_equals($plan['sha256'], $planSha)) {
            throw new CwException('plan_changed', 'the plan is not the one shown (its sha256 is now ' . $plan['sha256'] . '): nothing was written; run the dry run again '
                . 'and show its figures', 409);
        }
        if ($plan['why'] !== []) {
            throw new CwException('gate', 'the plan would change more than the listed labels (' . implode('; ', array_slice($plan['why'], 0, 10)) . '): nothing was done', 409);
        }
    }

    /** @param array<string, mixed> $out @param array<string, mixed> $plan placePlan() @return array<string, mixed> */
    private static function placeOut(array $out, array $plan): array
    {
        return array_replace($out, ['final' => $plan['final_dest'], 'plan' => $plan['plan'], 'plan_sha256' => $plan['sha256'], 'moves' => $plan['moves'],
            'shops' => $plan['shops'], 'orders' => $plan['orders'], 'held' => $plan['held'], 'bills' => $plan['bills']]);
    }

    /**
     * The plan's sha256 (D2): the account, the ticket, which way, the placements it writes or ends (label => "channel|ref" placing, label =>
     * placement id taking off), what it ends and adds (identities), the profit days it moves, and its final state (each label's allocation, the
     * keys' rows): two runs that would leave anything different never share one.
     *
     * @param array<int, string> $targets
     * @param array<string, mixed> $plan
     * @param array<string, int> $moves
     * @param array<string, mixed> $final
     */
    private static function placeSha(int $accountId, string $ticket, bool $undo, array $targets, array $plan, array $moves, array $final, array $held): string
    {
        // (FC6: and the account's held shop_unknown balance before / after, as the owner is shown it: another held charge since = another plan)
        return hash('sha256', json_encode(['account' => $accountId, 'ticket' => $ticket, 'way' => $undo ? 'undo' : 'place', 'targets' => $targets, 'end' => $plan['end'],
            'add' => $plan['add'], 'moves' => $moves, 'final_labels' => $final['labels'], 'final_rows' => $final['rows'], 'final_rows_sha256' => $final['rows_sha256'],
            'held' => [(int) $held['before'], (int) $held['after']]], JSON_THROW_ON_ERROR));
    }

    /** The account's live allocations held shop_unknown (the balance the owner is shown before and after a run), in pence. */
    private static function heldNow(Db $db, array $account): int
    {
        return (int) $db->value("SELECT COALESCE(SUM(a.pence), 0) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
            . "AND i.carrier = ? AND i.account = ? WHERE a.ended_at IS NULL AND a.dest = 'held' AND a.held_reason = 'shop_unknown'", [$account['carrier'], $account['account_no']]);
    }

    /**
     * The placement list read strictly (lesson 6): every entry whole and of its shape, no label or allocation twice, a price above 0 (a credit is
     * never placed: lesson 1), a real calendar day, at most PLACE_MAX; keyed by label id (an int key, lesson 44).
     *
     * @param list<array<string, mixed>> $list
     * @return array<int, array{alloc_id: int, invoice_id: int, label_id: int, day: string, pence: int, channel_id: int, order_no: string}>
     */
    private static function placeList(array $list): array
    {
        if ($list === [] || count($list) > self::PLACE_MAX || !array_is_list($list)) {
            throw new CwException('bad_list', 'the list must hold 1 to ' . self::PLACE_MAX . ' labels', 422);
        }
        $out = [];
        $allocs = [];
        $keys = ['alloc_id', 'invoice_id', 'label_id', 'day', 'pence', 'channel_id', 'order_no'];
        foreach ($list as $i => $e) {
            $n = $i + 1;
            if (!is_array($e) || array_diff($keys, array_keys($e)) !== [] || array_diff(array_keys($e), $keys) !== []) {
                throw new CwException('bad_list', "entry {$n}: not the fields alloc_id, invoice_id, label_id, day, pence, channel_id, order_no", 422);
            }
            foreach (['alloc_id', 'invoice_id', 'label_id', 'pence', 'channel_id'] as $k) {
                if (!is_int($e[$k]) || $e[$k] <= 0) {
                    throw new CwException('bad_list', "entry {$n}: {$k} is not a whole number above 0", 422);
                }
            }
            if (!is_string($e['day']) || preg_match('/^(20[0-9]{2})-([01][0-9])-([0-3][0-9])$/D', $e['day'], $d) !== 1 || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
                throw new CwException('bad_list', "entry {$n}: day is not a real day", 422);
            }
            if (!is_string($e['order_no']) || preg_match('/^[1-9][0-9]{0,9}$/D', $e['order_no']) !== 1) {
                throw new CwException('bad_list', "entry {$n}: order_no is not an order number", 422);
            }
            if (isset($out[$e['label_id']]) || isset($allocs[$e['alloc_id']])) {
                throw new CwException('bad_list', "entry {$n}: its label or allocation is in the list twice", 422);
            }
            $allocs[$e['alloc_id']] = true;
            $out[$e['label_id']] = ['alloc_id' => $e['alloc_id'], 'invoice_id' => $e['invoice_id'], 'label_id' => $e['label_id'], 'day' => $e['day'], 'pence' => $e['pence'],
                'channel_id' => $e['channel_id'], 'order_no' => $e['order_no']];
        }
        ksort($out);
        return $out;
    }

    /** The flat products by their service code (a placed label's key is its day x product). @return array<string, string> */
    private function flatProducts(array $account): array
    {
        $flat = [];
        foreach (CarrierSettings::products($this->db, (string) $account['carrier']) as $code => $p) {
            if ($p['kind'] === 'flat' && $p['service_code'] !== null) {
                $flat[(string) $p['service_code']] = (string) $code;
            }
        }
        return $flat;
    }

    /**
     * The labels' live label prices now (a label price of a live bill: at most one, DB11): label id => its rows.
     *
     * @param list<int> $ids
     * @return array<int, list<array<string, mixed>>>
     */
    private function livePrices(array $ids): array
    {
        $out = [];
        foreach ($this->db->all("SELECT a.* FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' WHERE a.ended_at IS NULL "
            . "AND a.kind = 'label' AND a.label_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY a.id', $ids) as $a) {
            $out[(int) $a['label_id']][] = self::stored($a);
        }
        return $out;
    }

    /**
     * Step 1 of a placing: each label proved again (verdict 'ok' or why not), and the state of the whole list: 'start' (nothing placed yet) or
     * 'done' (each placed by this ticket and on its order); anything else is refused (nothing is guessed).
     *
     * @param array<int, array<string, mixed>> $want placeList()
     * @return array{state: string, labels: array<int, array<string, mixed>>}
     */
    private function placeProof(array $account, array $want, string $ticket): array
    {
        $db = $this->db;
        $ids = array_keys($want);
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $money = array_flip(\CW\ChannelKind::moneyIds($db));
        $flat = $this->flatProducts($account);
        $labels = [];
        foreach ($db->all("SELECT id, account_id, manifest_day, service_code, cw_parcel_ref FROM carrier_label WHERE id IN ({$marks})", $ids) as $l) {
            $labels[(int) $l['id']] = $l;
        }
        $allocs = [];
        foreach ($db->all('SELECT a.id, a.invoice_id, a.label_id, a.kind, a.dest, a.held_reason, a.day, a.pence, a.ended_at, i.status, i.carrier, i.account FROM carrier_allocation a '
            . 'JOIN carrier_invoice i ON i.id = a.invoice_id WHERE a.id IN (' . $marks . ')', array_values(array_map(static fn (array $w): int => $w['alloc_id'], $want))) as $a) {
            $allocs[(int) $a['id']] = $a;
        }
        $live = $this->livePrices($ids);
        $placedNow = [];
        foreach ($db->all("SELECT label_id, channel_id, order_ref, ticket FROM carrier_label_placed WHERE ended_at IS NULL AND label_id IN ({$marks})", $ids) as $h) {
            $placedNow[(int) $h['label_id']] = $h;
        }
        $out = [];
        $states = [];
        foreach ($want as $id => $w) {
            $l = $labels[$id] ?? null;
            $a = $allocs[$w['alloc_id']] ?? null;
            $r = $w + ['order_ref' => null, 'paid_day' => null, 'product' => null, 'verdict' => 'ok', 'state' => null, 'now' => null];
            $orders = $db->all('SELECT order_ref, day FROM sale_order WHERE channel_id = ? AND order_no = ? ORDER BY order_ref', [$w['channel_id'], $w['order_no']]);
            if (count($orders) === 1) {
                $r['order_ref'] = (string) $orders[0]['order_ref'];
                $r['paid_day'] = $orders[0]['day'] === null ? null : (string) $orders[0]['day'];
            }
            $r['product'] = $l === null ? null : ($flat[(string) $l['service_code']] ?? null);
            $now = $live[$id] ?? [];
            $r['now'] = count($now) === 1 ? $now[0] : null;
            $mine = isset($placedNow[$id]) && (string) $placedNow[$id]['ticket'] === $ticket && $r['order_ref'] !== null
                && (int) $placedNow[$id]['channel_id'] === $w['channel_id'] && (string) $placedNow[$id]['order_ref'] === $r['order_ref'];
            $r['verdict'] = match (true) {
                $l === null || (int) $l['account_id'] !== (int) $account['id'] => 'not_this_accounts_label',
                $a === null || (int) $a['label_id'] !== $id || (int) $a['invoice_id'] !== $w['invoice_id'] || (int) $a['pence'] !== $w['pence'] || (string) $a['day'] !== $w['day']
                    || $a['kind'] !== 'label' || (string) $a['carrier'] !== (string) $account['carrier'] || (string) $a['account'] !== (string) $account['account_no'] => 'row_differs',
                (string) $l['manifest_day'] !== $w['day'] => 'day_differs',
                $r['product'] === null => 'not_a_flat_service',
                $l['cw_parcel_ref'] !== null => 'pinned_to_a_parcel',
                !isset($money[$w['channel_id']]) => 'not_a_money_channel',
                $orders === [] => 'no_such_order',
                count($orders) > 1 => 'two_orders_of_the_number',
                $r['order_ref'] !== $w['order_no'] => 'ref_is_not_its_number',
                $r['paid_day'] === null => 'not_paid',
                DeliveryBills::daysBetween($r['paid_day'], $w['day']) < -LabelDestinations::REF_DAYS_BEFORE
                    || DeliveryBills::daysBetween($r['paid_day'], $w['day']) > LabelDestinations::REF_DAYS_AFTER => 'out_of_window',
                isset($placedNow[$id]) && !$mine => 'placed_otherwise',
                default => 'ok',
            };
            if ($r['verdict'] === 'ok') {
                $held = count($now) === 1 && (int) $now[0]['id'] === $w['alloc_id'] && $now[0]['dest'] === 'held' && $now[0]['held_reason'] === 'shop_unknown';
                $onOrder = count($now) === 1 && $now[0]['dest'] === 'order' && (int) $now[0]['channel_id'] === $w['channel_id'] && (string) $now[0]['order_ref'] === $r['order_ref']
                    && $now[0]['parcel_ref'] === null;
                $r['state'] = match (true) {
                    !isset($placedNow[$id]) && $a['ended_at'] === null && (string) $a['status'] === 'live' && $held => 'start',
                    $mine && $onOrder => 'done',
                    default => null,
                };
                if ($r['state'] === null) {
                    $r['verdict'] = $mine ? 'placed_but_not_on_its_order' : 'not_held_as_listed';
                }
            }
            if ($r['verdict'] === 'ok') {
                $states[$r['state']] = true;
            }
            $out[$id] = $r;
        }
        return self::placeState($out, $states);
    }

    /**
     * Step 1 of a taking off (R3): each label proved from its placement row alone (live, this ticket, the listed shop) and its live price as it is
     * now, whatever bill or allocation holds it (on the placement's order, or elsewhere / none when the placement is followed no more: then only
     * the placement ends); no order number, paid, window or money check. 'start': every one placed by this ticket; 'done': none live, each one's
     * last placement this ticket's, ended by this tool.
     *
     * @param array<int, array<string, mixed>> $want placeList()
     * @return array{state: string, labels: array<int, array<string, mixed>>}
     */
    private function unplaceProof(array $account, array $want, string $ticket, string $actor): array
    {
        $db = $this->db;
        $ids = array_keys($want);
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $flat = $this->flatProducts($account);
        $labels = [];
        foreach ($db->all("SELECT id, account_id, manifest_day, service_code FROM carrier_label WHERE id IN ({$marks})", $ids) as $l) {
            $labels[(int) $l['id']] = $l;
        }
        $live = $this->livePrices($ids);
        $placedNow = [];
        $last = [];
        foreach ($db->all("SELECT id, label_id, channel_id, order_ref, ticket, ended_at, ended_actor FROM carrier_label_placed WHERE label_id IN ({$marks}) ORDER BY id", $ids) as $h) {
            if ($h['ended_at'] === null) {
                $placedNow[(int) $h['label_id']] = $h;
            }
            $last[(int) $h['label_id']] = $h;
        }
        $out = [];
        $states = [];
        foreach ($want as $id => $w) {
            $l = $labels[$id] ?? null;
            $h = $placedNow[$id] ?? $last[$id] ?? null;
            $now = $live[$id] ?? [];
            $r = ['alloc_id' => $w['alloc_id'], 'invoice_id' => count($now) === 1 ? (int) $now[0]['invoice_id'] : $w['invoice_id'], 'label_id' => $id,
                'day' => $l === null ? $w['day'] : (string) $l['manifest_day'], 'pence' => count($now) === 1 ? (int) $now[0]['pence'] : $w['pence'], 'channel_id' => $w['channel_id'],
                'order_no' => $w['order_no'], 'order_ref' => $h === null ? null : (string) $h['order_ref'], 'paid_day' => null,
                'product' => $l === null ? null : ($flat[(string) $l['service_code']] ?? null), 'verdict' => 'ok', 'state' => null, 'now' => count($now) === 1 ? $now[0] : null,
                'placement_id' => $h === null ? null : (int) $h['id']];
            $r['verdict'] = match (true) {
                $l === null || (int) $l['account_id'] !== (int) $account['id'] => 'not_this_accounts_label',
                $r['product'] === null => 'not_a_flat_service',
                count($now) > 1 => 'two_live_prices',
                isset($placedNow[$id]) && ((string) $placedNow[$id]['ticket'] !== $ticket || (int) $placedNow[$id]['channel_id'] !== $w['channel_id']) => 'placed_otherwise',
                isset($placedNow[$id]) => 'ok',
                $h !== null && (string) $h['ticket'] === $ticket && (string) $h['ended_actor'] === $actor && (int) $h['channel_id'] === $w['channel_id'] => 'ok',
                default => 'not_placed_by_this_ticket',
            };
            if ($r['verdict'] === 'ok') {
                $r['state'] = isset($placedNow[$id]) ? 'start' : 'done';
                $states[$r['state']] = true;
            }
            $out[$id] = $r;
        }
        return self::placeState($out, $states);
    }

    /**
     * One step for the whole list (all to start, or all done); a list in two states is refused whole.
     *
     * @param array<int, array<string, mixed>> $out
     * @param array<string, true> $states
     * @return array{state: string, labels: array<int, array<string, mixed>>}
     */
    private static function placeState(array $out, array $states): array
    {
        $state = count($states) === 1 ? (string) array_key_first($states) : null;
        if ($state === null && array_filter($out, static fn (array $r): bool => $r['verdict'] !== 'ok') === []) {
            foreach ($out as $id => $r) {
                $out[$id]['verdict'] = 'list_in_two_states:' . $r['state'];
            }
        }
        return ['state' => $state ?? 'mixed', 'labels' => $out];
    }

    /**
     * Step 2: the plan of the labels' keys with the placements written (or ended) on $db's open transaction (the caller rolls it back for a dry run,
     * or it is the guarded write's own), checked against what the list is for (the gate) and summed.
     *
     * @param list<string> $keys
     * @param array<int, array<string, mixed>> $labels the proof's labels
     * @return array<string, mixed> s (the scope; its verify proves the orders again too: D1), why (the gate), orders_moved, targets, plan, sha256,
     *   moves, shops, orders, held, bills, final, final_dest
     */
    private function placePlan(Db $db, array $account, array $ctx, array $keys, array $labels, string $ticket, bool $undo): array
    {
        $s1 = self::scope($db, $account, $ctx, $keys, [], [], null);
        // D1: placing, each order proved again in the plan, and again by the write's last check (its verify, under the guards, right before the commit)
        $ordersMoved = $undo ? [] : self::ordersMoved($db, $labels);
        if (!$undo) {
            $verify = $s1['verify'];
            $s1['verify'] = static fn (Db $db): bool => $verify($db) && self::ordersMoved($db, $labels) === [];
        }
        // D2: what the run writes or ends, label by label (placing: the order each placement names; taking off: the placement row each ends)
        $targets = [];
        foreach ($labels as $id => $l) {
            $targets[(int) $id] = $undo ? 'placement ' . (int) $l['placement_id'] : $l['channel_id'] . '|' . $l['order_ref'];
        }
        ksort($targets);
        $labelKeys = array_flip($keys);
        $rows = [];
        foreach ($s1['rows'] as $r) {
            if (($ctx['products'][(string) $r['product_code']]['kind'] ?? null) === 'flat' && isset($labelKeys['F|' . $r['service_date'] . '|' . $r['product_code']])) {
                $rows[$r['invoice_id'] . '|' . $r['row_no']] = $r;
            }
        }
        $why = [];
        $perRow = [];
        foreach ([[$s1['end'], -1], [$s1['add'], 1]] as [$set, $sign]) {
            foreach ($set as $a) {
                $rk = $a['invoice_id'] . '|' . $a['row_no'];
                if (!isset($rows[$rk])) {
                    $why[] = "bill {$a['invoice_id']} row {$a['row_no']} is of no listed label's day and product";
                }
                if ($a['kind'] === 'label' && !isset($labels[(int) $a['label_id']])) {
                    $why[] = "label {$a['label_id']} is not in the list";
                }
                $perRow[$rk] = ($perRow[$rk] ?? 0) + $sign * (int) $a['pence'];
            }
        }
        foreach ($perRow as $rk => $p) {
            if ($p !== 0) {
                $why[] = "row {$rk} changes by {$p}p";
            }
        }
        $final = [];
        $finalDest = [];
        foreach ($labels as $id => $l) {
            $ended = array_values(array_filter($s1['end'], static fn (array $a): bool => $a['kind'] === 'label' && (int) $a['label_id'] === $id));
            $added = array_values(array_filter($s1['add'], static fn (array $a): bool => $a['kind'] === 'label' && (int) $a['label_id'] === $id));
            $now = $l['now'];
            $onOrder = $now !== null && $now['dest'] === 'order' && (int) $now['channel_id'] === (int) $l['channel_id'] && (string) $now['order_ref'] === (string) $l['order_ref']
                && $now['parcel_ref'] === null;
            $same = static fn (array $a, array $b): bool => (int) $a['invoice_id'] === (int) $b['invoice_id'] && (int) $a['row_no'] === (int) $b['row_no']
                && (string) $a['day'] === (string) $b['day'] && (int) $a['pence'] === (int) $b['pence'];
            $isOrder = static fn (array $a): bool => $a['dest'] === 'order' && (int) $a['channel_id'] === (int) $l['channel_id'] && (string) $a['order_ref'] === (string) $l['order_ref']
                && $a['parcel_ref'] === null && $a['party_id'] === null && $a['held_reason'] === null;
            if (!$undo) {
                // placing: its listed held price ends, the same price goes on its order
                $ok = count($ended) === 1 && count($added) === 1 && (int) $ended[0]['id'] === (int) $l['alloc_id'] && $ended[0]['dest'] === 'held'
                    && $ended[0]['held_reason'] === 'shop_unknown' && $isOrder($added[0]) && $same($ended[0], $added[0]);
            } elseif ($onOrder) {
                // taking off: its price on the order ends, the same price goes where the rules put it now (never that order again)
                $ok = count($ended) === 1 && count($added) === 1 && (int) $ended[0]['id'] === (int) $now['id'] && !$isOrder($added[0]) && $same($ended[0], $added[0]);
            } else {
                // a placement followed no more (its order gone, its shop's money off): only the placement ends, no price moves
                $ok = $ended === [] && $added === [];
            }
            if (!$ok) {
                $why[] = "label {$id}: the plan does not move exactly its price " . ($undo ? 'off its order' : 'onto its order');
                continue;
            }
            $final[$id] = isset($added[0]) ? PooledPlanner::identity($added[0]) : ($now === null ? self::noPrice($id) : PooledPlanner::identity($now));
            // D8: where the label ends up, as the plan puts it (held shop_unknown; on an order, through a parcel that came since; none: no live price)
            $to = $added[0] ?? $now;
            $finalDest[(int) $id] = $to === null ? ['dest' => 'none'] : ['dest' => $to['dest'], 'channel_id' => $to['channel_id'], 'order_ref' => $to['order_ref'],
                'parcel_ref' => $to['parcel_ref'], 'party_id' => $to['party_id'], 'held_reason' => $to['held_reason']];
        }
        ksort($finalDest);
        ksort($final);
        $moves = DeliveryBills::moves($db, array_values(array_filter(array_map([self::class, 'fact'], $s1['end']))),
            array_values(array_filter(array_map([self::class, 'fact'], $s1['add']))));
        $shops = [];
        $orders = [];
        $heldDelta = 0;
        $byBill = [];
        foreach ([[$s1['end'], -1], [$s1['add'], 1]] as [$set, $sign]) {
            foreach ($set as $a) {
                $p = $sign * (int) $a['pence'];
                $who = match ($a['dest']) {
                    'order', 'shop', 'before_start' => $a['dest'] . ':' . $a['channel_id'],
                    'party' => 'party:' . $a['party_id'],
                    default => 'held:' . $a['held_reason'],
                };
                $part = $a['kind'] === 'label' ? 'label' : 'day_line';
                $shops[$who][$part] = ($shops[$who][$part] ?? 0) + $p;
                if ($a['dest'] === 'order') {
                    $orders[$a['channel_id'] . '|' . $a['order_ref']] = ($orders[$a['channel_id'] . '|' . $a['order_ref']] ?? 0) + $p;
                }
                if ($a['dest'] === 'held' && $a['held_reason'] === 'shop_unknown') {
                    $heldDelta += $p;
                }
                $byBill[(int) $a['invoice_id']] = ($byBill[(int) $a['invoice_id']] ?? 0) + $p;
            }
        }
        foreach ($shops as $who => $parts) {
            ksort($shops[$who]);
        }
        ksort($shops);
        ksort($orders, SORT_STRING);
        ksort($byBill);
        $orders = array_filter($orders, static fn (int $p): bool => $p !== 0);
        $heldBefore = self::heldNow($db, $account);
        $bills = [];
        foreach (array_keys($byBill) as $inv) {
            $net = (int) $db->value('SELECT net_pence FROM carrier_invoice WHERE id = ?', [$inv]);
            $before = (int) $db->value('SELECT COALESCE(SUM(pence), 0) FROM carrier_allocation WHERE invoice_id = ? AND ended_at IS NULL', [$inv]);
            $bills[$inv] = ['net' => $net, 'before' => $before, 'after' => $before + $byBill[$inv]];
            if ($before !== $net || $before + $byBill[$inv] !== $net) {
                $why[] = "bill {$inv}: its allocations would not add up to its net ({$before}p now, " . ($before + $byBill[$inv]) . "p after, net {$net}p)";
            }
        }
        // the final state of the keys' rows once written (recorded with the write: R2; the check after it and a run again compare with it)
        $after = [];
        foreach ($s1['existing'] as $a) {
            if (isset($rows[$a['invoice_id'] . '|' . $a['row_no']])) {
                $after[] = PooledPlanner::identity($a);
            }
        }
        foreach ($s1['end'] as $a) {
            $i = array_search(PooledPlanner::identity($a), $after, true);
            if ($i !== false) {
                array_splice($after, (int) $i, 1);
            }
        }
        foreach ($s1['add'] as $a) {
            $after[] = PooledPlanner::identity($a);
        }
        sort($after, SORT_STRING);
        $rowList = array_keys($rows);
        sort($rowList, SORT_STRING);
        $plan = ['end' => array_map([PooledPlanner::class, 'identity'], $s1['end']), 'add' => array_map([PooledPlanner::class, 'identity'], $s1['add']), 'keys' => $keys,
            'rows' => count($rows)];
        $finalState = ['labels' => $final, 'rows' => $rowList, 'rows_sha256' => hash('sha256', implode("\n", $after))];
        return ['s' => $s1, 'why' => array_values(array_unique($why)), 'orders_moved' => $ordersMoved, 'targets' => $targets, 'plan' => $plan,
            'sha256' => self::placeSha((int) $account['id'], $ticket, $undo, $targets, $plan, $moves, $finalState, ['before' => $heldBefore, 'after' => $heldBefore + $heldDelta]),
            'moves' => $moves, 'shops' => $shops,
            'orders' => $orders, 'held' => ['before' => $heldBefore, 'after' => $heldBefore + $heldDelta], 'bills' => $bills, 'final' => $finalState,
            'final_dest' => $finalDest];
    }

    /** What a label with no live price is recorded as (its bill undone, say): the same in the plan's final state and the live one. */
    private static function noPrice(int $labelId): string
    {
        return 'none#' . $labelId;
    }

    /**
     * The placements of these labels written (a row each: the label, its shop and order, the ticket, who and when) or, $undo, ended (this ticket's
     * live ones, each exactly once), on $db's open transaction.
     *
     * @param array<int, array<string, mixed>> $labels
     */
    private function placeRows(Db $db, array $labels, string $ticket, bool $undo, Caller $caller): void
    {
        $now = Clock::db(($this->clock)());
        if ($undo) {
            // FC3: exactly the placement rows the proof read (each its id, label, shop and order, this ticket, still live): one gone or replaced since =
            // the whole attempt rolled back
            $rows = [];
            foreach ($labels as $id => $l) {
                array_push($rows, (int) $l['placement_id'], (int) $id, (int) $l['channel_id'], (string) $l['order_ref']);
            }
            $done = $db->exec('UPDATE carrier_label_placed SET ended_at = ?, ended_actor = ? WHERE ended_at IS NULL AND ticket = ? AND (id, label_id, channel_id, order_ref) IN ('
                . implode(', ', array_fill(0, count($labels), '(?, ?, ?, ?)')) . ')', [$now, $caller->actor, $ticket, ...$rows]);
            if ($done !== count($labels)) {
                throw new CwException('plan_changed', 'a placement was ended or replaced since it was proved: nothing was written; run the dry run again', 409);
            }
            return;
        }
        foreach ($labels as $id => $l) {
            $db->exec('INSERT INTO carrier_label_placed (label_id, channel_id, order_ref, ticket, placed_actor, placed_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $l['channel_id'], $l['order_ref'], $ticket, $caller->actor, $now]);
        }
    }

    /**
     * The live state of the labels and their keys: label id => its live price's identity ('none#<id>' when it has none), the keys' CURRENT rows
     * of the live bills (D5: every one, a row a later bill added too) and the identities of all their allocations (sha256, sorted), and the
     * touched bills against their nets.
     *
     * @param array<int, mixed> $labels by id
     * @param list<string> $keys "F|day|product"
     * @return array{labels: array<int, string>, rows: list<string>, rows_sha256: string, bills: list<string>}
     */
    private function placeLive(array $account, array $labels, array $keys): array
    {
        $ids = array_keys($labels);
        $out = [];
        foreach ($this->db->all("SELECT a.* FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' WHERE a.ended_at IS NULL "
            . "AND a.kind = 'label' AND a.label_id IN (" . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY a.id', $ids) as $a) {
            $out[(int) $a['label_id']] = isset($out[(int) $a['label_id']]) ? 'two live prices' : PooledPlanner::identity(self::stored($a));
        }
        foreach ($ids as $id) {
            $out[$id] ??= self::noPrice((int) $id);
        }
        ksort($out);
        $pairs = [];
        foreach ($keys as $k) {
            $p = explode('|', $k);
            array_push($pairs, (string) ($p[2] ?? ''), (string) ($p[1] ?? ''));
        }
        $rows = [];
        foreach ($keys === [] ? [] : self::rowsWhere($this->db, $account, '(r.product_code, r.service_date) IN (' . implode(', ', array_fill(0, count($keys), '(?, ?)')) . ')',
            $pairs) as $r) {
            $rows[] = [(int) $r['invoice_id'], (int) $r['row_no']];
        }
        $have = [];
        foreach (array_chunk($rows, 200) as $chunk) {
            foreach ($this->db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL AND (invoice_id, row_no) IN (' . implode(', ', array_fill(0, count($chunk), '(?, ?)'))
                . ')', array_merge(...$chunk)) as $a) {
                $have[] = PooledPlanner::identity(self::stored($a));
            }
        }
        sort($have, SORT_STRING);
        $rowList = array_map(static fn (array $p): string => $p[0] . '|' . $p[1], $rows);
        sort($rowList, SORT_STRING);
        $bills = [];
        $inv = array_values(array_unique(array_map(static fn (array $p): int => $p[0], $rows)));
        foreach ($inv === [] ? [] : $this->db->all("SELECT i.id, i.net_pence, COALESCE(SUM(a.pence), 0) AS p FROM carrier_invoice i LEFT JOIN carrier_allocation a "
            . 'ON a.invoice_id = i.id AND a.ended_at IS NULL WHERE i.id IN (' . implode(', ', array_fill(0, count($inv), '?')) . ") AND i.status = 'live' GROUP BY i.id, i.net_pence",
            $inv) as $b) {
            if ((int) $b['p'] !== (int) $b['net_pence']) {
                $bills[] = "bill {$b['id']}: its allocations add up to {$b['p']}p, its net is {$b['net_pence']}p";
            }
        }
        return ['labels' => $out, 'rows' => $rowList, 'rows_sha256' => hash('sha256', implode("\n", $have)), 'bills' => $bills];
    }

    /**
     * The live state against a final state (the plan's, or the one its write recorded): each label where it was put, the keys' current rows those
     * of the final state (none more, none fewer: D5) with the same allocations, every bill its net.
     *
     * @param array{labels: array<int|string, string>, rows: list<string>, rows_sha256: string} $final
     * @param list<string> $keys
     * @return list<string> what differs
     */
    private function placeAgainst(array $account, array $labels, array $keys, array $final): array
    {
        $live = $this->placeLive($account, $labels, $keys);
        $why = $live['bills'];
        foreach ($final['labels'] as $id => $identity) {
            if (($live['labels'][(int) $id] ?? null) !== $identity) {
                $why[] = "label {$id} is not where its run put it";
            }
        }
        $rows = array_map('strval', $final['rows']);
        sort($rows, SORT_STRING);
        if ($live['rows'] !== $rows) {
            $why[] = 'the labels\' keys have other rows now (' . count(array_diff($live['rows'], $rows)) . ' more, ' . count(array_diff($rows, $live['rows'])) . ' fewer)';
        } elseif ($live['rows_sha256'] !== (string) $final['rows_sha256']) {
            $why[] = 'the allocations of the labels\' keys are not those its run left';
        }
        return $why;
    }

    /**
     * The check once written: the live state is the plan's final state (placeAgainst) and the plan of the keys changes nothing (no drift).
     *
     * @param array<int, array<string, mixed>> $labels
     * @param list<string> $keys
     * @param array{labels: array<int, string>, rows: list<string>, rows_sha256: string} $final placePlan() final
     * @return array{ok: bool, why: list<string>}
     */
    private function placeSettled(array $account, array $labels, array $keys, array $final): array
    {
        $why = $this->placeAgainst($account, $labels, $keys, $final);
        $s = self::scope($this->db, $account, self::ctx($this->db, $account), $keys, [], [], null);
        if ($s['end'] !== [] || $s['add'] !== []) {
            $why[] = 'the plan of the labels\' days still changes ' . (count($s['end']) + count($s['add'])) . ' allocations';
        }
        return ['ok' => $why === [], 'why' => $why];
    }

    /**
     * R2 + D5: a run again once done: the write's own audit row (the latest delivery_label.place / .unplace of this ticket on the account) is the
     * approved plan and its final state; 'same' only when the list is its list, $planSha (given) its sha256, and the live state its final state
     * (the recorded keys' CURRENT rows read whole). Nothing is written.
     *
     * @param array<int, array<string, mixed>> $labels
     * @return array{ok: bool, why: list<string>}
     */
    private function placeRecorded(array $account, array $labels, string $ticket, bool $undo, ?string $planSha): array
    {
        $row = $this->db->value("SELECT detail FROM audit_log WHERE action = ? AND entity_type = 'carrier_account' AND entity_id = ? "
            . "AND JSON_UNQUOTE(JSON_EXTRACT(detail, '$.ticket')) = ? ORDER BY id DESC LIMIT 1", [$undo ? 'delivery_label.unplace' : 'delivery_label.place', (string) $account['id'], $ticket]);
        $rec = $row === null ? null : json_decode((string) $row, true);
        if (!is_array($rec) || !isset($rec['plan_sha256'], $rec['final_labels'], $rec['final_rows'], $rec['final_rows_sha256'], $rec['label_ids'], $rec['keys'])) {
            throw new CwException('no_record', 'these labels are ' . ($undo ? 'off' : 'on') . ' their orders but no write of this tool says so: nothing was done; tell the lead', 409);
        }
        $ids = array_map('intval', (array) $rec['label_ids']);
        sort($ids);
        if ($ids !== array_keys($labels)) {
            return ['ok' => false, 'why' => ['the recorded write was for another list of labels']];
        }
        if ($planSha !== null && !hash_equals((string) $rec['plan_sha256'], $planSha)) {
            throw new CwException('plan_changed', 'the recorded write carried another plan (' . $rec['plan_sha256'] . ') than the one named: nothing was done', 409);
        }
        $why = $this->placeAgainst($account, $labels, array_map('strval', (array) $rec['keys']), ['labels' => (array) $rec['final_labels'],
            'rows' => array_map('strval', (array) $rec['final_rows']), 'rows_sha256' => (string) $rec['final_rows_sha256']]);
        return ['ok' => $why === [], 'why' => $why];
    }

    /**
     * $fn on this service's connection inside a transaction that is always ROLLED BACK (a plan shown, nothing kept): its own transaction, or a
     * savepoint inside a caller's open one (never committing or ending the caller's: lesson 62).
     *
     * @template T
     * @param \Closure(Db): T $fn
     * @return T
     */
    private function rolledBack(\Closure $fn): mixed
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $this->db->exec('SAVEPOINT cw_place_plan');
            try {
                return $fn($this->db);
            } finally {
                $this->db->exec('ROLLBACK TO SAVEPOINT cw_place_plan');
                $this->db->exec('RELEASE SAVEPOINT cw_place_plan');
            }
        }
        $pdo->beginTransaction();
        try {
            return $fn($this->db);
        } finally {
            $pdo->rollBack();
        }
    }

    // ---- the work ----------------------------------------------------------------------------------------------------------------------

    /**
     * A bill stored in three steps (DL68), all under the delivery lock: (A) the bill as "loading" (counting nowhere), its rows and its allocations
     * as planned now, in short transactions of their own (no order guard: nothing of it counts yet); (B) ONE guarded write: the plan taken again
     * with the loading bill's rows, the differences written (normally none for it; other bills' days planned again), the bill made live and the
     * bill it replaces superseded, the profit days moved by what starts and stops counting; (C) the replaced bill's allocations ended (they count
     * nowhere once it is superseded). When (B) fails, the loading bill is undone as "not stored" (its allocations ended): nothing counted.
     *
     * @param array<string, mixed> $bill
     * @return array{0: int, 1: string} the bill and when it was uploaded
     */
    private function store(Caller $caller, array $account, array $bill, ?array $old, array $audit = [], ?GuardHold $hold = null): array
    {
        $this->sweep();
        [$id, $at] = $this->load($caller, $account, $bill, $old);
        try {
            $this->bills->guardedWrite(self::drafted(function (Db $db) use ($caller, $account, $bill, $old, $id, $audit): array {
                $ctx = self::ctx($db, $account);
                $gone = $old === null ? [] : [(int) $old['id']];
                $keys = self::keysOf($db, $account, $ctx, self::billRows($db, [$id, ...$gone]));
                $s = self::scope($db, $account, $ctx, $keys, [], $gone, $id);
                if (isset($audit['plan_sha256']) && self::planSha(self::split($s, $id, $old === null ? null : (int) $old['id'])) !== $audit['plan_sha256']) {
                    // the screen's Store stores only the split its check showed: a parcel or a label that came meanwhile changed it (the Codex check
                    // r4, D3 MEDIUM 1; DL80)
                    throw new CwException('check_changed', 'Where the bill\'s money would go changed since you checked it (a parcel or a label came in meanwhile). '
                        . 'Nothing was saved. Upload the bill again to check it and see the new split.', 409);
                }
                return self::guardedPlan($s, function (Db $db) use ($caller, $account, $bill, $old, $id, $s, $audit): int {
                    $this->bills->authoriseWrite($caller); // again once everything is held (DL13)
                    $now = Clock::db(($this->clock)());
                    if ($old !== null) {
                        $db->exec("UPDATE carrier_invoice SET status = 'superseded', ended_by = ?, ended_actor = ?, ended_at = ? WHERE id = ? AND status = 'live'",
                            [$caller->staffUserId, $caller->actor, $now, (int) $old['id']]);
                    }
                    try {
                        $live = $db->exec("UPDATE carrier_invoice SET status = 'live', supersedes_id = ? WHERE id = ? AND status = 'loading'",
                            [$old === null ? null : (int) $old['id'], $id]);
                    } catch (\PDOException $e) {
                        if (Db::driverCode($e) === 1062) {
                            throw new CwException('already_uploaded', "Royal Mail bill {$bill['invoice_no']} was uploaded meanwhile: nothing was saved.", 409);
                        }
                        throw $e;
                    }
                    if ($live !== 1) {
                        throw new CwException(self::RETRY, 'the bill being stored changed meanwhile', 409);
                    }
                    self::apply($db, $s, $now);
                    // its labels' pins are due from what this write makes live: done right after it, or by the next write or the nightly (DL80)
                    $db->exec('INSERT INTO carrier_pin_due (invoice_id, live_at) VALUES (?, ?) AS n ON DUPLICATE KEY UPDATE live_at = GREATEST(carrier_pin_due.live_at, '
                        . 'n.live_at)', [$id, $now]);
                    Audit::write($db, $caller, $old === null ? 'delivery_bill.upload' : 'delivery_bill.replace', 'carrier_invoice', (string) $id, null, [
                        'carrier' => $account['carrier'], 'account' => $bill['account'], 'invoice' => $bill['invoice_no'], 'rows' => count($bill['rows']),
                        'net_pence' => $bill['net'], 'sha256' => $bill['sha256'], 'allocations' => count(array_filter($s['desired'],
                            static fn (array $a): bool => $a['invoice_id'] === $id)), 'allocations_ended' => count($s['end']), 'allocations_added' => count($s['add'])]
                        + ($old === null ? [] : ['replaces' => (int) $old['id']]) + array_diff_key($audit, ['plan_sha256' => true]));
                    DeliveryEstimateRevision::bump($db, $old === null ? 'rm_bill.store' : 'rm_bill.replace'); // made live in this write (DE18)
                    return $id;
                });
            }), $hold);
        } catch (\Throwable $e) {
            $this->abandon($id);
            throw $e;
        }
        $this->heldSec = $this->bills->lastHeldSec(); // this write's own (pinAfter may make small writes after it)
        $this->pinAfter($caller, $account);
        $this->sweepLater();
        return [$id, $at]; // read before (the connection may be gone after the write: the Codex check r2, r1 MEDIUM 8)
    }

    /**
     * The labels whose live allocation is on an order pinned to that CW parcel (carrier_label.cw_*), from what was COMMITTED (never from a
     * plan not yet checked: the Codex check r3, new HIGH 1; DL75): by every nightly (a missed pin is caught up). No money moves here (the
     * allocation is on that order already), so no order guard. Each pin only after its count is taken again (pinChecked: DL91).
     */
    private function pinCommitted(): void
    {
        $this->drainPins();
        // (CW-1230, MC10, MC22: a money channel's label is pinned only on its parcel and while its shop is a party of the account: pinScope(); the
        // three shops' statement is the base release's)
        $cands = $this->db->all('SELECT a.label_id, MIN(a.channel_id) AS ch, MIN(a.order_ref) AS oref, MIN(a.parcel_ref) AS pref FROM carrier_allocation a '
            . "JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' JOIN carrier_label l ON l.id = a.label_id AND l.cw_parcel_ref IS NULL "
            . "WHERE a.ended_at IS NULL AND a.dest = 'order' AND a.label_id IS NOT NULL" . $this->pinScope() . ' GROUP BY a.label_id');
        $this->refusedDue($this->pinChecked($cands));
    }

    /**
     * The pins a write left due (carrier_pin_due, written IN that write): every label whose allocation on an order was live when the write
     * committed is pinned to that CW parcel (unless pinned already), then the row goes. Done right after the write; a crash in between leaves
     * it for the next write or the nightly (drainPins()), even when the bill was undone meanwhile (the Codex check r4, MEDIUM; DL80). No money
     * moves. A label whose tracking number has not exactly that ONE CW parcel in its window NOW (a second one stored on another order since its
     * plan's last check, even in the instant of the commit) is not pinned: its keys are made due and, its pin gone, it is no longer held to that
     * order (scope()): planned again it is held (two parcels) (the astra re-check of b581e70, F7; the Fable re-check, L3; DL91).
     *
     * @return list<int> the labels refused a pin
     */
    private function pinDue(int $invoiceId): array
    {
        $at = $this->db->value('SELECT live_at FROM carrier_pin_due WHERE invoice_id = ?', [$invoiceId]);
        if ($at === null) {
            return [];
        }
        $cands = $this->db->all('SELECT a.label_id, MIN(a.channel_id) AS ch, MIN(a.order_ref) AS oref, MIN(a.parcel_ref) AS pref FROM carrier_allocation a '
            . "JOIN carrier_label l ON l.id = a.label_id AND l.cw_parcel_ref IS NULL WHERE a.invoice_id = ? AND a.dest = 'order' AND a.label_id IS NOT NULL" . $this->pinScope() . ' '
            . 'AND a.made_at <= ? AND (a.ended_at IS NULL OR a.ended_at > ?) GROUP BY a.label_id', [$invoiceId, $at, $at]);
        $refused = $this->pinChecked($cands);
        // the refused labels' keys made due BEFORE the row goes: a crash after it never leaves one on its order unplanned
        $this->refusedDue($refused);
        $this->db->exec('DELETE FROM carrier_pin_due WHERE invoice_id = ?', [$invoiceId]);
        return $refused;
    }

    /**
     * Pins each candidate (label_id, ch, oref, pref: its live allocation's CW parcel) whose tracking number has EXACTLY that one CW parcel in
     * the label's matching window now (not removed, with a label time: as LabelDestinations reads them); returns the others (DL91).
     *
     * @param list<array<string, mixed>> $cands
     * @return list<int>
     */
    private function pinChecked(array $cands): array
    {
        if ($cands === []) {
            return [];
        }
        $byId = [];
        foreach ($cands as $c) {
            $byId[(int) $c['label_id']] = strtolower($c['ch'] . '|' . $c['oref'] . '|' . $c['pref']);
        }
        $labels = [];
        foreach (array_chunk(array_keys($byId), 500) as $chunk) {
            foreach ($this->db->all('SELECT id, tracking_no, manifest_day FROM carrier_label WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $l) {
                $labels[(int) $l['id']] = $l;
            }
        }
        $byTracking = [];
        foreach ($labels as $id => $l) {
            $byTracking[strtoupper((string) $l['tracking_no'])][] = $id;
        }
        $fits = [];
        foreach (array_chunk(array_map('strval', array_keys($byTracking)), 500) as $chunk) {
            foreach ($this->db->all('SELECT channel_id, order_ref, parcel_ref, tracking_no, label_at FROM sale_parcel WHERE tracking_no IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ') AND removed_at IS NULL AND label_at IS NOT NULL', $chunk) as $p) {
                foreach ($byTracking[strtoupper((string) $p['tracking_no'])] ?? [] as $id) {
                    if (self::inWindow((string) $p['label_at'], $labels[$id]['manifest_day'] === null ? null : (string) $labels[$id]['manifest_day'])) {
                        $fits[$id][] = strtolower($p['channel_id'] . '|' . $p['order_ref'] . '|' . $p['parcel_ref']);
                    }
                }
            }
        }
        $ok = [];
        $refused = [];
        foreach ($byId as $id => $key) {
            if (isset($labels[$id]) && ($fits[$id] ?? []) === [$key]) {
                $ok[] = $id;
            } else {
                $refused[] = $id;
            }
        }
        $rows = [];
        $okSet = array_flip($ok);
        foreach ($cands as $c) {
            if (isset($okSet[(int) $c['label_id']])) {
                $rows[] = [(int) $c['label_id'], (int) $c['ch'], (string) $c['oref'], (string) $c['pref']];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db->exec('UPDATE carrier_label l JOIN (' . implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT ? AS id, ? AS ch, ? AS oref, ? AS pref'))
                . ') v ON v.id = l.id SET l.cw_channel_id = v.ch, l.cw_order_ref = v.oref, l.cw_parcel_ref = v.pref WHERE l.cw_parcel_ref IS NULL', array_merge(...$chunk));
        }
        sort($refused);
        return $refused;
    }

    /**
     * CW-1230 round 2 (Codex 1, A-M5; docs/decisions.md MC8): the labels pinned to a shop's parcels (carrier_label.cw_*) unpinned and their keys made
     * due, when the shop's delivery party is unlinked (PartyLink, inside its transaction, under the party's row lock and the kit's hold): a pin
     * keeps a label on its order whatever the party rules say (sticky, DL74), so without this a money channel's labels would stay on its orders
     * after the way back. The kit's cutover replan then plans them by the party's rules again. One read of the labels, a write per 500.
     *
     * @return int the labels unpinned
     */
    public function unpinShop(int $channelId): int
    {
        $ids = array_map('intval', $this->db->column('SELECT id FROM carrier_label WHERE cw_channel_id = ? AND cw_parcel_ref IS NOT NULL ORDER BY id', [$channelId]));
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->db->exec('UPDATE carrier_label SET cw_channel_id = NULL, cw_order_ref = NULL, cw_parcel_ref = NULL WHERE cw_channel_id = ? AND id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')', [$channelId, ...$chunk]);
        }
        if ($ids !== []) {
            $this->refusedDue($ids);
        }
        return count($ids);
    }

    /**
     * CW-1230 round 3 (Codex 2, A3-M3; docs/decisions.md MC22): every service day of the live allocations of a shop ($channelId: on its orders, its
     * "not on an order", before its start) or of a party ($partyId: on its own line) made due for its account, whatever its age, inside the
     * caller's transaction (PartyLink's link or unlink, under the bills' lock and the kit's hold): the cutover replan plans every due day, so
     * no allocation of the party or the shop is left as it was (a reference's has no pin; an old one is outside the replan's window).
     *
     * @return int the account days made due
     */
    public function dueFromAllocations(?int $channelId, ?int $partyId): int
    {
        if ($channelId === null && $partyId === null) {
            return 0;
        }
        $at = Clock::db(($this->clock)());
        return $this->db->exec('INSERT INTO carrier_replan_due (account_id, day, since) SELECT DISTINCT ca.id, a.day, ? FROM carrier_allocation a '
            . "JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' JOIN carrier_account ca ON ca.carrier = i.carrier AND ca.account_no = i.account "
            . 'WHERE a.ended_at IS NULL AND (' . ($channelId === null ? '' : 'a.channel_id = ?') . ($channelId !== null && $partyId !== null ? ' OR ' : '')
            . ($partyId === null ? '' : 'a.party_id = ?') . ') ON DUPLICATE KEY UPDATE since = carrier_replan_due.since',
            [$at, ...($channelId === null ? [] : [$channelId]), ...($partyId === null ? [] : [$partyId])]);
    }

    /**
     * CW-1230 round 4 (A4-L1; docs/decisions.md MC35): on a LINK, also every service day of the live HELD label allocations that are the shop's
     * own, whatever their age: a label on one of the shop's parcels (by its tracking number: held other_shop while no party had the shop) or one
     * whose reference has the shop's own form ($refRegex, LabelDestinations::REF_FORMS); written due for its account in the caller's transaction
     * (PartyLink, under the bills' lock and the kit's hold), so the cutover replan plans them by the link too.
     *
     * @return int the account days made due
     */
    public function dueHeldOfShop(int $channelId, ?string $refRegex): int
    {
        $at = Clock::db(($this->clock)());
        $n = $this->db->exec('INSERT INTO carrier_replan_due (account_id, day, since) SELECT DISTINCT ca.id, a.day, ? FROM carrier_allocation a '
            . "JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' JOIN carrier_account ca ON ca.carrier = i.carrier AND ca.account_no = i.account "
            . 'JOIN carrier_label l ON l.id = a.label_id JOIN sale_parcel p ON p.tracking_no = l.tracking_no AND p.channel_id = ? '
            . "WHERE a.ended_at IS NULL AND a.dest = 'held' ON DUPLICATE KEY UPDATE since = carrier_replan_due.since", [$at, $channelId]);
        if ($refRegex !== null) {
            $n += $this->db->exec('INSERT INTO carrier_replan_due (account_id, day, since) SELECT DISTINCT ca.id, a.day, ? FROM carrier_allocation a '
                . "JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' JOIN carrier_account ca ON ca.carrier = i.carrier AND ca.account_no = i.account "
                . "JOIN carrier_label l ON l.id = a.label_id WHERE a.ended_at IS NULL AND a.dest = 'held' AND REGEXP_LIKE(l.reference, ?, 'c') "
                . 'ON DUPLICATE KEY UPDATE since = carrier_replan_due.since', [$at, $refRegex]);
        }
        return $n;
    }

    /** The keys of labels refused a pin made due, per account (a plan of them holds them: two parcels). @param list<int> $ids */
    private function refusedDue(array $ids): void
    {
        $by = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($this->db->all('SELECT id, account_id FROM carrier_label WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $l) {
                $by[(int) $l['account_id']][] = (int) $l['id'];
            }
        }
        foreach ($by as $accountId => $labelIds) {
            $account = CarrierSettings::account($this->db, $accountId);
            $this->keepDue($account, self::keysOfLabels($this->db, $account, $labelIds));
        }
    }

    /**
     * Right after a write (store, undo, a re-plan batch): the pins it left due made (drainPins); the labels refused one (F7) planned again at once
     * for $account (an order busy: their keys stay due for the nightly).
     *
     * @param array<string, mixed>|null $account
     */
    private function pinAfter(Caller $caller, ?array $account): void
    {
        try {
            $refused = $this->drainPins();
        } catch (\Throwable) {
            return; // left due: the next write or the nightly pins them
        }
        if ($account === null || $refused === []) {
            return;
        }
        try {
            $mine = array_map('intval', $this->db->column('SELECT id FROM carrier_label WHERE account_id = ? AND id IN (' . implode(', ', array_fill(0, count($refused), '?'))
                . ')', [$account['id'], ...$refused]));
            if ($mine !== []) {
                $this->replanKeys($caller, $account, self::keysOfLabels($this->db, $account, $mine));
                $this->drainPins();
            }
        } catch (CwException | \PDOException) {
            // their keys are due: the nightly plans them
        }
    }

    /**
     * Step A of store(): the bill as "loading" with its rows (one transaction), then its allocations as planned now, 500 a transaction. Nothing
     * of it counts until step B makes it live.
     *
     * @param array<string, mixed> $bill
     * @param array<string, mixed>|null $old
     * @return array{0: int, 1: string} the bill and when it was uploaded
     */
    private function load(Caller $caller, array $account, array $bill, ?array $old): array
    {
        $ctx = self::ctx($this->db, $account);
        $rows = self::newRows($bill);
        $gone = $old === null ? [] : [(int) $old['id']];
        $s = self::scope($this->db, $account, $ctx, self::keysOf($this->db, $account, $ctx, [...$rows, ...self::billRows($this->db, $gone)]), $rows, $gone, null);
        $at = Clock::db(($this->clock)());
        $id = $this->db->transaction(function (Db $db) use ($caller, $account, $bill, $old, $at): int {
            $id = $db->insert('INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, '
                . 'gross_pence, line_count, file_sha256, status, supersedes_id, uploaded_by, uploaded_actor, uploaded_at) '
                . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'loading', ?, ?, ?, ?)",
                [$account['carrier'], $bill['account'], $bill['invoice_no'], $bill['invoice_date'], $bill['period_from'], $bill['period_to'], $account['main_channel'],
                    // no link to the bill it replaces yet: written only by the write that makes it live (the final review, F10: a correction whose
                    // Store fails links nothing)
                    $bill['net'], $bill['vat'], $bill['gross'], count($bill['rows']), $bill['sha256'], null, $caller->staffUserId,
                    $caller->actor, $at]);
            $cols = ['invoice_id', 'row_no', 'service_date', 'product_code', 'qty', 'net_pence', 'gross_pence', 'vat_code', 'ref_kind', 'ref_no', 'sales_order'];
            foreach (array_chunk($bill['rows'], 500) as $chunk) {
                $params = [];
                foreach ($chunk as $r) {
                    array_push($params, $id, $r['row_no'], $r['service_date'], $r['product_code'], $r['qty'], $r['net'], $r['gross'], $r['vat_code'], $r['ref_kind'],
                        $r['ref_no'], $r['sales_order']);
                }
                $db->exec('INSERT INTO carrier_bill_row (' . implode(', ', $cols) . ') VALUES '
                    . implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($cols), '?')) . ')')), $params);
            }
            return $id;
        });
        $mine = array_values(array_filter($s['desired'], static fn (array $a): bool => $a['invoice_id'] === 0));
        $now = Clock::db(($this->clock)());
        // Each chunk's row waits bounded (an order row a snapshot holds is waited for HOLD_WAIT_SEC at most, then the chunk tried again a moment
        // later, LOAD_TRIES times, then busy): a snapshot that waits for this chunk's foreign-key read of its order waits that long at most (the
        // Codex check r1, MEDIUM 7).
        $rowWait = $this->db->value('SELECT @@SESSION.innodb_lock_wait_timeout');
        $this->db->exec('SET SESSION innodb_lock_wait_timeout = ' . DeliveryBills::HOLD_WAIT_SEC);
        try {
            foreach (array_chunk($mine, 500) as $chunk) {
                for ($try = 1; ; $try++) {
                    try {
                        $this->db->transaction(static function (Db $db) use ($chunk, $id, $now): void {
                            self::insert($db, array_map(static fn (array $a): array => ['invoice_id' => $id] + $a, $chunk), $now);
                        }, 0);
                        break;
                    } catch (\PDOException $e) {
                        if (!in_array(Db::driverCode($e), [1205, 1213], true) || $try >= self::LOAD_TRIES) {
                            throw in_array(Db::driverCode($e), [1205, 1213], true)
                                ? new CwException('busy', 'an order of this bill is being stored right now: nothing was saved; try again in a minute', 503) : $e;
                        }
                        usleep(random_int(150_000, 300_000));
                    }
                }
            }
        } catch (\Throwable $e) {
            $this->abandon($id);
            throw $e;
        } finally {
            $this->db->exec('SET SESSION innodb_lock_wait_timeout = ' . (int) $rowWait);
        }
        return [$id, $at];
    }

    /** A bill left "loading" (its write failed): undone as "not stored" (it never counted), its allocations ended. */
    private function abandon(int $id): void
    {
        try {
            DeliveryEstimateRevision::ifChanged($this->db, 'rm_bill.abandon', fn (Db $db): int => $db->exec("UPDATE carrier_invoice SET status = 'undone', ended_actor = ?, "
                . "ended_at = ? WHERE id = ? AND status = 'loading'", [self::NOT_STORED, Clock::db(($this->clock)()), $id]));
            $this->sweep();
        } catch (\Throwable) {
            // the connection is gone: the next write or the nightly (sweep) does it
        }
    }

    /**
     * sweep() after a write that is done: a failure there never says the write failed (it is committed; the allocations it leaves count nowhere
     * and the next write or the nightly ends them: the Codex check r1, MEDIUM 8).
     */
    private function sweepLater(): void
    {
        try {
            $this->sweep();
        } catch (\Throwable) {
            // the nightly (replan) sweeps
        }
    }

    /**
     * Bills left "loading" by a write that did not end (a crash) undone as "not stored", and the live allocations of every bill that is not
     * live ended, 1,000 a transaction (they count nowhere: no profit figure moves, no order guard needed). Under the delivery lock.
     */
    /**
     * Every group touching these manifest days planned again (DL83): the rows of those dates and the groups of every label of the account
     * manifested on them; then the days are due no more (carrier_replan_due). A plan that fails leaves them due for the next.
     *
     * @param list<string> $days
     */
    private function replanDays(Caller $caller, array $account, array $days): int
    {
        if ($days === []) {
            return 0;
        }
        sort($days, SORT_STRING);
        $ctx = self::ctx($this->db, $account);
        $n = 0;
        // day by day (DL84 7): a group that cannot be planned now (an order busy) leaves its day due and never stops the others
        foreach ($days as $day) {
            $failed = count($this->failed);
            try {
                $onDay = array_map('intval', $this->db->column('SELECT id FROM carrier_label WHERE account_id = ? AND manifest_day = ?', [$account['id'], $day]));
                $keys = array_values(array_unique([...($onDay === [] ? [] : self::keysOfLabels($this->db, $account, $onDay)),
                    ...self::keysOf($this->db, $account, $ctx, self::rowsWhere($this->db, $account, 'r.service_date = ?', [$day]))]));
            } catch (CwException | \PDOException) {
                // a day whose groups cannot be found now stays due; the next days are planned all the same (the Codex check r9 M16)
                $this->failed[] = 'day:' . $day;
                continue;
            }
            sort($keys, SORT_STRING);
            $n += $this->replanKeys($caller, $account, $keys);
            if (count($this->failed) === $failed) {
                try {
                    $this->db->exec('DELETE FROM carrier_replan_due WHERE account_id = ? AND day = ?', [$account['id'], $day]);
                } catch (\PDOException) {
                    // its "done" not written: the day stays due (planned again by the next run, no harm), the later days are planned all the same
                    // (the Codex check r10 #14)
                    $this->failed[] = 'done:' . $day;
                }
            }
        }
        return $n;
    }

    /**
     * The days of these keys written due (carrier_replan_due): a day x product's day, a manifest's or a sales order's rows' and labels' days, a
     * row's own day.
     *
     * @param array<string, mixed> $account
     * @param list<string> $keys
     */
    private function keepDue(array $account, array $keys): void
    {
        $days = [];
        foreach (array_unique($keys) as $k) {
            $p = explode('|', $k);
            $found = match ($p[0]) {
                'F' => [$p[1]],
                'M' => [...$this->db->column("SELECT DISTINCT service_date FROM carrier_bill_row WHERE ref_kind = 'manifest' AND ref_no = ?", [$p[1]]),
                    ...$this->db->column('SELECT DISTINCT manifest_day FROM carrier_label WHERE account_id = ? AND manifest_no = ? AND manifest_day IS NOT NULL',
                        [$account['id'], (int) $p[1]])],
                'S' => [...$this->db->column("SELECT DISTINCT service_date FROM carrier_bill_row WHERE (ref_kind = 'sales_order' AND ref_no = ?) OR sales_order = ?", [$p[1], $p[1]]),
                    ...$this->db->column('SELECT DISTINCT manifest_day FROM carrier_label WHERE account_id = ? AND sales_order = ? AND manifest_day IS NOT NULL',
                        [$account['id'], $p[1]])],
                'R' => $this->db->column('SELECT service_date FROM carrier_bill_row WHERE invoice_id = ? AND row_no = ?', [(int) ($p[1] ?? 0), (int) ($p[2] ?? 0)]),
                default => [],
            };
            foreach ($found as $d) {
                $days[(string) $d] = true;
            }
        }
        $at = Clock::db(($this->clock)());
        foreach (array_chunk(array_keys($days), 200) as $chunk) {
            $this->db->exec('INSERT INTO carrier_replan_due (account_id, day, since) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)'))
                . ' AS n ON DUPLICATE KEY UPDATE since = carrier_replan_due.since', array_merge(...array_map(static fn (string $d): array => [$account['id'], $d, $at], $chunk)));
        }
    }

    /** The days still due of every active account planned (the nightly, DL83). */
    /** @param list<string> $edge this run's edge days (their rows of this run, `since` = $at, are replanAccount's) */
    private function drainReplans(Caller $caller, ?string $at = null, array $edge = []): int
    {
        $n = 0;
        foreach (CarrierSettings::pooledAccountIds($this->db) as $id) {
            try {
                $account = CarrierSettings::account($this->db, $id);
                if ($account['state'] !== 'active') {
                    continue;
                }
                // not this run's own edge rows (replanAccount plans the whole window, them with it: F8)
                $days = [];
                foreach ($this->db->all('SELECT day, since FROM carrier_replan_due WHERE account_id = ? ORDER BY day', [$account['id']]) as $d) {
                    if (!((string) $d['since'] === $at && in_array((string) $d['day'], $edge, true))) {
                        $days[] = (string) $d['day'];
                    }
                }
                foreach (array_chunk($days, 31) as $chunk) {
                    // read again once the lock is held: switched off meanwhile, its days stay due (DL84 7)
                    $n += $this->bills->inLock(function () use ($caller, $account, $chunk): int {
                        $this->notHeld($this->replanRun);
                        $now = CarrierSettings::account($this->db, $account['id']);
                        return $now['state'] === 'active' ? $this->replanDays($caller, $now, $chunk) : 0;
                    });
                }
            } catch (CwException | \PDOException) {
                // one account's error never stops the others (DL84 7): said at the end, its days stay due
                $this->failed[] = 'account:' . $id;
            }
        }
        return $n;
    }

    /**
     * The pins every earlier write left due (a crash right after it), from what each made live, whatever happened to its bill since (DL80).
     *
     * @return list<int> the labels refused a pin (DL91)
     */
    private function drainPins(): array
    {
        $refused = [];
        foreach (array_map('intval', $this->db->column('SELECT invoice_id FROM carrier_pin_due ORDER BY invoice_id')) as $due) {
            array_push($refused, ...$this->pinDue($due));
        }
        return $refused;
    }

    private function sweep(): void
    {
        $this->drainPins();
        $now = Clock::db(($this->clock)());
        // each statement in its own transaction, the estimate's must-match revision moved on with it when it changed a row (DE18)
        DeliveryEstimateRevision::ifChanged($this->db, 'rm_bill.sweep', static fn (Db $db): int => $db->exec("UPDATE carrier_invoice SET status = 'undone', ended_actor = ?, "
            . "ended_at = ? WHERE status = 'loading'", [self::NOT_STORED, $now]));
        do {
            $ids = array_map('intval', $this->db->column("SELECT a.id FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
                . "AND i.status IN ('superseded', 'undone') WHERE a.ended_at IS NULL ORDER BY a.id LIMIT 1000"));
            if ($ids !== []) {
                DeliveryEstimateRevision::ifChanged($this->db, 'rm_bill.sweep', static fn (Db $db): int => $db->exec('UPDATE carrier_allocation SET ended_at = ? WHERE ended_at IS NULL '
                    . 'AND id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', [$now, ...$ids]));
            }
        } while (count($ids) === 1000);
    }

    /**
     * The keys planned again, a few a guarded write (KEYS_PER_WRITE; FLAT_PER_WRITE day x product keys), each written only when it changes
     * something.
     *
     * @param list<string> $keys
     * @return int the allocations ended or added
     */
    private function replanKeys(Caller $caller, array $account, array $keys): int
    {
        $flat = array_values(array_filter($keys, static fn (string $k): bool => str_starts_with($k, 'F|')));
        $other = array_values(array_filter($keys, static fn (string $k): bool => !str_starts_with($k, 'F|')));
        $n = 0;
        foreach ([...array_chunk($flat, self::FLAT_PER_WRITE), ...array_chunk($other, self::KEYS_PER_WRITE)] as $batch) {
            try {
                $n += $this->replanBatch($caller, $account, $batch);
            } catch (CwException | \PDOException $e) {
                // one group that cannot be planned now never blocks the others (DL84 7): its batch key by key, a key that fails left for the next
                // run (its day stays due) and said at the end
                foreach (count($batch) > 1 ? $batch : [] as $one) {
                    try {
                        $n += $this->replanBatch($caller, $account, [$one]);
                    } catch (CwException | \PDOException) {
                        $this->failed[] = $one;
                    }
                }
                if (count($batch) === 1) {
                    $this->failed[] = $batch[0];
                }
            }
        }
        return $n;
    }

    /** @param list<string> $batch keys planned in one guarded write @return int the allocations ended or added */
    private function replanBatch(Caller $caller, array $account, array $batch): int
    {
        $n = $this->bills->guardedWrite(self::drafted(function (Db $db) use ($caller, $account, $batch): array {
            $ctx = self::ctx($db, $account);
            $s = self::scope($db, $account, $ctx, $batch, [], [], null);
            return self::guardedPlan($s, function (Db $db) use ($caller, $account, $s): int {
                if ($s['end'] === [] && $s['add'] === []) {
                    return 0;
                }
                $this->bills->authoriseWrite($caller);
                self::apply($db, $s, Clock::db(($this->clock)()));
                Audit::write($db, $caller, 'delivery_bill.replan', 'carrier_account', (string) $account['id'], null, ['keys' => count($s['keys']),
                    'allocations_ended' => count($s['end']), 'allocations_added' => count($s['add'])]);
                DeliveryEstimateRevision::bump($db, 'rm_bill.replan'); // DE18
                return count($s['end']) + count($s['add']);
            });
        }));
        try {
            $this->drainPins(); // its first pins, each counted again (DL91); a label refused one: its keys due
        } catch (\Throwable) {
            // left due: the next write or the nightly pins them
        }
        return $n;
    }

    /**
     * A plan for DeliveryBills::guardedWrite made once and kept for the tries after a busy guard or row (DeliveryBills passes $fresh = false
     * then; true on the first try and when the plan was found old): a week's plan takes seconds, made again on every busy try it left a long
     * write no second try within the guard budget (the final review, H1; DL90). Under the bills' lock nothing it read changes but the orders,
     * checked again under the guards whatever the plan (their days and snapshots, verify).
     *
     * @param \Closure(Db): array<string, mixed> $make
     * @return \Closure(Db, bool=): array<string, mixed>
     */
    private static function drafted(\Closure $make): \Closure
    {
        $draft = null;
        return static function (Db $db, bool $fresh = true) use ($make, &$draft): array {
            if ($fresh || $draft === null) {
                $draft = $make($db);
            }
            return $draft;
        };
    }

    /**
     * A scope's write as DeliveryBills::guardedWrite takes it (DL68): the facts of what stops counting (the allocations ended of live bills, and
     * every allocation of the bills that stop counting) and of what starts (the allocations added to live bills, and every allocation of the bill
     * made live), and the orders the plan put new labels on with the snapshot each was read at (a snapshot of one since: the plan is old).
     *
     * @param array<string, mixed> $s scope()
     * @param \Closure(Db): mixed $write
     * @return array<string, mixed>
     */
    private static function guardedPlan(array $s, \Closure $write): array
    {
        $gone = array_flip($s['gone']);
        $loading = $s['loading'];
        $before = [];
        foreach ($s['end'] as $a) {
            if (!isset($gone[$a['invoice_id']]) && $a['invoice_id'] !== $loading) {
                $before[] = $a;
            }
        }
        foreach ($s['existing'] as $a) {
            if (isset($gone[$a['invoice_id']])) {
                $before[] = $a;
            }
        }
        $after = array_values(array_filter($s['add'], static fn (array $a): bool => $a['invoice_id'] !== $loading));
        foreach ($s['desired'] as $a) {
            if ($loading !== null && $a['invoice_id'] === $loading) {
                $after[] = $a;
            }
        }
        $owners = [];
        foreach ($after as $a) {
            if ($a['dest'] === 'order') {
                $owners[$a['channel_id'] . '|' . strtolower((string) $a['order_ref'])] = true;
            }
        }
        // the orders of the CW parcels that left labels out are guarded too, at the snapshot the plan read (the Codex check r11 H5)
        foreach ($s['watch'] ?? [] as [$ch, $ref]) {
            $owners[$ch . '|' . strtolower((string) $ref)] = true;
        }
        return ['before' => array_values(array_filter(array_map([self::class, 'fact'], $before))), 'after' => array_values(array_filter(array_map([self::class, 'fact'],
            $after))), 'versions' => array_intersect_key($s['versions'], $owners), 'write' => $write, 'verify' => $s['verify'], 'watch' => $s['watch'] ?? []];
    }

    /**
     * An allocation as a fact of the profit days (DeliveryBills::contributions): on an order (matched), a shop's "not on an order" on its day
     * (not_matched, the allocation's own shop); anything else counts in no profit (null).
     *
     * @param array<string, mixed> $a
     * @return array<string, mixed>|null
     */
    public static function fact(array $a): ?array
    {
        return match ($a['dest']) {
            'order' => ['live' => true, 'state' => 'matched', 'ch' => (int) $a['channel_id'], 'ref' => (string) $a['order_ref'], 'inv_ch' => (int) $a['channel_id'],
                'date' => (string) $a['day'], 'cost' => (int) $a['pence']],
            'shop' => ['live' => true, 'state' => 'not_matched', 'ch' => null, 'ref' => null, 'inv_ch' => (int) $a['channel_id'], 'date' => (string) $a['day'],
                'cost' => (int) $a['pence']],
            default => null,
        };
    }

    /**
     * The allocations that stop counting ended (each exactly once: one ended meanwhile means the plan is old) and the new ones added. The
     * allocations of the bills going (undone, replaced) are left to sweep(): they count nowhere once their bill's status says so.
     *
     * @param array<string, mixed> $s
     */
    private static function apply(Db $db, array $s, string $now, bool $queuePins = true): void
    {
        $gone = array_flip($s['gone']);
        $end = array_values(array_filter($s['end'], static fn (array $a): bool => !isset($gone[$a['invoice_id']])));
        foreach (array_chunk(array_map(static fn (array $a): int => (int) $a['id'], $end), 500) as $chunk) {
            $done = $db->exec('UPDATE carrier_allocation SET ended_at = ? WHERE ended_at IS NULL AND id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                [$now, ...$chunk]);
            if ($done !== count($chunk)) {
                throw new CwException(self::RETRY, 'an allocation changed while the bill was saved', 409);
            }
        }
        self::insert($db, $s['add'], $now);
        // the labels it puts on an order are pinned right after its commit from what it committed, each counted again (pinDue: F7, DL91), never
        // inside it
        $due = [];
        foreach ($s['add'] as $a) {
            // (CW-1247, D3: the hand placement's write queues no pin at all: a queued pin of a bill makes the next drain look at every other label of
            // that bill; it pins its own parcel allocations itself, right after its commit: placePins())
            if ($queuePins && $a['dest'] === 'order' && $a['label_id'] !== null) {
                $due[(int) $a['invoice_id']] = true;
            }
        }
        foreach (array_chunk(array_keys($due), 200) as $chunk) {
            $db->exec('INSERT INTO carrier_pin_due (invoice_id, live_at) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?)')) . ' AS n ON DUPLICATE KEY UPDATE '
                . 'live_at = GREATEST(carrier_pin_due.live_at, n.live_at)', array_merge(...array_map(static fn (int $i): array => [$i, $now], $chunk)));
        }
    }

    /** @param list<array<string, mixed>> $allocations */
    private static function insert(Db $db, array $allocations, string $now): void
    {
        $cols = ['invoice_id', 'row_no', 'kind', 'how', 'label_id', 'dest', 'channel_id', 'order_ref', 'parcel_ref', 'party_id', 'held_reason', 'day', 'pence', 'made_at'];
        foreach (array_chunk($allocations, 500) as $chunk) {
            $params = [];
            foreach ($chunk as $a) {
                array_push($params, (int) $a['invoice_id'], $a['row_no'], $a['kind'], $a['how'], $a['label_id'], $a['dest'], $a['channel_id'], $a['order_ref'],
                    $a['parcel_ref'], $a['party_id'], $a['held_reason'], $a['day'], $a['pence'], $now);
            }
            $db->exec('INSERT INTO carrier_allocation (' . implode(', ', $cols) . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($cols), '?')) . ')')), $params);
        }
    }

    /**
     * Everything one plan needs, read: the keys' live rows (with $newRows, without the bills in $gone), their labels and where each belongs
     * (and which are of an odd service: DL86 4), the days that wait (DL86 1), the plan, the live allocations it replaces (the rows' and every one
     * of $gone's), and the difference: what ends, what is added (an allocation the same in both stays as it is: no churn).
     *
     * @param list<string> $keys
     * @param list<array<string, mixed>> $newRows rows of the bill being stored (invoice_id 0)
     * @param list<int> $gone bills that stop counting in this write
     * @return array{keys: list<string>, rows: list<array<string, mixed>>, labels: array<int, array<string, mixed>>, sticky: array<int, array<string, mixed>>,
     *   dests: array<int, array<string, mixed>>, desired: list<array<string, mixed>>, existing: list<array<string, mixed>>, end: list<array<string, mixed>>,
     *   add: list<array<string, mixed>>}
     */
    private static function scope(Db $db, array $account, array $ctx, array $keys, array $newRows, array $gone, ?int $loading): array
    {
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        $bandServices = PooledPlanner::bandServices($ctx);
        $kinds = static fn (string $kind): array => array_keys(array_filter($ctx['products'], static fn (array $p): bool => $p['kind'] === $kind));
        $marks = static fn (int $n): string => implode(', ', array_fill(0, $n, '?'));
        $cols = 'id, tracking_no, reference, ref_unusable, channel_code, service_code, manifest_day, manifest_no, weight_g, sales_order';
        $kindOf = static fn (array $r): string => $ctx['products'][(string) $r['product_code']]['kind'] ?? 'unknown';
        $not = $gone === [] ? '' : ' AND i.id NOT IN (' . $marks(count($gone)) . ')';
        $oddSeen = [];
        $oddNow = [];
        // The keys' labels and rows, then closed over (DL86 8: no group any more, each key is priced on its own): the key each row has now (a
        // Special Delivery row naming only its sales order finds its manifest through that sales order's labels), the manifests its live
        // allocations' labels are on (the manifest a row leaves is planned with it: the Codex check r1, MEDIUM 6) and those of the bills going,
        // until nothing new comes (it always ends: the keys only grow, and there are as many as the rows and labels; no cap, the Codex check r10 #13).
        for ($round = 0; ; $round++) {
            $flat = [];
            $manifests = [];
            $sales = [];
            $own = [];
            foreach ($keys as $k) {
                $p = explode('|', $k);
                match ($p[0]) {
                    'F' => $flat[] = [$p[1], $p[2]],
                    'M' => $manifests[] = (int) $p[1],
                    'S' => $sales[] = $p[1],
                    default => $own[] = [(int) $p[1], (int) $p[2]],
                };
            }
            $labels = [];
            $take = static function (array $rows) use (&$labels): void {
                foreach ($rows as $l) {
                    $labels[(int) $l['id']] = self::label($l);
                }
            };
            foreach (array_chunk($flat, 200) as $chunk) {
                $pairs = [];
                foreach ($chunk as [$day, $product]) {
                    array_push($pairs, $day, (string) ($ctx['products'][$product]['service_code'] ?? ''));
                }
                $take($db->all("SELECT {$cols} FROM carrier_label WHERE account_id = ? AND (manifest_day, service_code) IN ("
                    . implode(', ', array_fill(0, count($chunk), '(?, ?)')) . ')', [$account['id'], ...$pairs]));
            }
            // a manifest's and a sales order's labels: its Special Delivery ones
            $bySales = static function (array $so) use ($db, $account, $bandServices, $cols, $marks, $take): void {
                foreach (array_chunk(array_values(array_unique($so)), 500) as $chunk) {
                    $take($db->all("SELECT {$cols} FROM carrier_label WHERE account_id = ? AND sales_order IN (" . $marks(count($chunk)) . ') AND service_code IN ('
                        . $marks(count($bandServices)) . ')', [$account['id'], ...$chunk, ...$bandServices]));
                }
            };
            if ($bandServices !== []) {
                foreach (array_chunk($manifests, 500) as $chunk) {
                    $take($db->all("SELECT {$cols} FROM carrier_label WHERE account_id = ? AND manifest_no IN (" . $marks(count($chunk)) . ') AND service_code IN ('
                        . $marks(count($bandServices)) . ')', [$account['id'], ...$chunk, ...$bandServices]));
                }
                $bySales($sales);
            }
            $soOfManifests = array_values(array_unique(array_filter(array_map(static fn (array $l): ?string => $l['manifest_no'] !== null
                && in_array((int) $l['manifest_no'], $manifests, true) ? $l['sales_order'] : null, $labels))));
            // the keys' rows, each part its own query in chunks (no placeholder limit on a big catch-up or the drift check: the Codex check r9 M17)
            $parts = [];
            foreach (array_chunk($flat, 200) as $chunk) {
                $pp = [];
                foreach ($chunk as [$day, $product]) {
                    array_push($pp, $product, $day);
                }
                $parts[] = ['(r.product_code, r.service_date) IN (' . implode(', ', array_fill(0, count($chunk), '(?, ?)')) . ')', $pp];
            }
            $band = $kinds('band');
            if ($band !== []) {
                // the band rows of the keys' manifests by their number, and the band rows naming ONLY a sales order of the manifests' labels (their
                // manifest is found through them: PooledPlanner::key); a row of another manifest printing the same sales order is that manifest's
                foreach (array_chunk($manifests, 500) as $chunk) {
                    $parts[] = ['(r.product_code IN (' . $marks(count($band)) . ") AND r.ref_kind = 'manifest' AND r.ref_no IN (" . $marks(count($chunk)) . '))',
                        [...$band, ...array_map('strval', $chunk)]];
                }
                foreach (array_chunk($soOfManifests, 500) as $chunk) {
                    $parts[] = ['(r.product_code IN (' . $marks(count($band)) . ") AND r.ref_kind <> 'manifest' AND r.sales_order IN (" . $marks(count($chunk)) . '))',
                        [...$band, ...$chunk]];
                }
            }
            $ww = $kinds('wrong_weight');
            if ($ww !== []) {
                foreach (array_chunk($sales, 500) as $chunk) {
                    $m = $marks(count($chunk));
                    $parts[] = ['(r.product_code IN (' . $marks(count($ww)) . ") AND ((r.ref_kind = 'sales_order' AND r.ref_no IN ({$m})) OR r.sales_order IN ({$m})))",
                        [...$ww, ...$chunk, ...$chunk]];
                }
            }
            foreach (array_chunk($own, 200) as $chunk) {
                $pp = [];
                foreach ($chunk as [$inv, $no]) {
                    array_push($pp, $inv, $no);
                }
                $parts[] = ['(r.invoice_id, r.row_no) IN (' . implode(', ', array_fill(0, count($chunk), '(?, ?)')) . ')', $pp];
            }
            $byRow = [];
            foreach ($parts as [$sql, $pp]) {
                foreach (self::rowsWhere($db, $account, $sql . $not, [...$pp, ...$gone], $loading) as $r) {
                    $byRow[$r['invoice_id'] . '|' . $r['row_no']] = $r;
                }
            }
            uasort($byRow, static fn (array $x, array $y): int => [$x['invoice_id'], $x['row_no']] <=> [$y['invoice_id'], $y['row_no']]);
            $rows = array_values($byRow);
            $cand = [...$rows, ...$newRows];
            // every label of the sales orders the band rows name (a row naming only its sales order finds its manifest through them)
            $rowSales = [];
            foreach ($cand as $r) {
                if ($kindOf($r) === 'band' && $r['sales_order'] !== null && $r['ref_kind'] !== 'manifest') {
                    $rowSales[] = (string) $r['sales_order'];
                }
            }
            if ($bandServices !== []) {
                $bySales($rowSales);
            }
            ksort($labels);
            // the labels of an odd service known before any key is worked out: one never names a sales order's manifest (the Codex check r11 H1)
            $fresh = array_diff_key($labels, $oddSeen);
            $oddSeen += array_fill_keys(array_keys($fresh), true);
            $oddNow += self::odd($db, $ctx, $fresh);
            foreach ($labels as $id => $l) {
                $labels[$id]['odd'] = $oddNow[$id] ?? null;
            }
            $more = [];
            $stored = [];
            foreach ($cand as $r) {
                if ($kindOf($r) === 'band' || $kindOf($r) === 'wrong_weight') {
                    $more[PooledPlanner::key($r, $kindOf($r), $labels, $ctx)] = true;
                    if ($kindOf($r) === 'band' && (int) $r['invoice_id'] !== 0) {
                        $stored[] = $r;
                    }
                    // a row naming only its sales order: every manifest that sales order's labels are on is planned with it (the one it leaves when
                    // its sales order's labels change, whatever its allocations were: the Codex check r11 H2)
                    if ($kindOf($r) === 'band' && $r['ref_kind'] !== 'manifest' && $r['sales_order'] !== null) {
                        foreach ($labels as $l) {
                            if ($l['sales_order'] === $r['sales_order'] && $l['manifest_no'] !== null) {
                                $more['M|' . (int) $l['manifest_no']] = true;
                            }
                        }
                    }
                }
            }
            $bandLabel = $bandServices === [] ? '' : ' AND l.service_code IN (' . $marks(count($bandServices)) . ')';
            foreach (array_chunk($stored, 300) as $chunk) {
                $pairs = [];
                foreach ($chunk as $r) {
                    array_push($pairs, (int) $r['invoice_id'], (int) $r['row_no']);
                }
                foreach ($db->column("SELECT DISTINCT l.manifest_no FROM carrier_allocation a JOIN carrier_label l ON l.id = a.label_id WHERE a.ended_at IS NULL AND a.kind = 'label' "
                    . "AND l.manifest_no IS NOT NULL{$bandLabel} AND (a.invoice_id, a.row_no) IN (" . implode(', ', array_fill(0, count($chunk), '(?, ?)')) . ')',
                    [...$bandServices, ...$pairs]) as $m) {
                    $more['M|' . (int) $m] = true;
                }
            }
            // ... and the manifests of the bills going (an undone bill's Special Delivery rows leave their manifests: the Codex check r2, r1 MEDIUM 6)
            if ($gone !== [] && $round === 0) {
                foreach ($db->column("SELECT DISTINCT l.manifest_no FROM carrier_allocation a JOIN carrier_label l ON l.id = a.label_id WHERE a.ended_at IS NULL AND a.kind = 'label' "
                    . "AND l.manifest_no IS NOT NULL{$bandLabel} AND a.invoice_id IN (" . $marks(count($gone)) . ')', [...$bandServices, ...$gone]) as $m) {
                    $more['M|' . (int) $m] = true;
                }
            }
            $new = array_values(array_diff(array_map('strval', array_keys($more)), $keys));
            if ($new === []) {
                break;
            }
            $keys = array_values(array_unique([...$keys, ...$new]));
            sort($keys, SORT_STRING);
        }
        $rows = array_values(array_filter($cand, static fn (array $r): bool => in_array(PooledPlanner::key($r, $kindOf($r), $labels, $ctx), $keys, true)));
        // the days that wait (DL86 1: covered by no report after the main shop's CW start, or the account off): the rows' days and their labels'
        // manifest days (a manifest or a sales order waits on its labels' day too)
        $days = array_values(array_unique([...array_map(static fn (array $r): string => (string) $r['service_date'], $rows),
            ...array_values(array_filter(array_map(static fn (array $l): string => (string) ($l['manifest_day'] ?? ''), $labels), static fn (string $d): bool => $d !== ''))]));
        $ctx['waiting'] = self::waits($db, $account, $ctx, $days);
        // the labels of an odd service get no price (DL86 4); the orders of the CW parcels that left them out are guarded by the write (H5)
        $odd = array_intersect_key($oddNow, $labels);
        ksort($odd);
        foreach ($labels as $id => $l) {
            $labels[$id]['odd'] = $odd[$id] ?? null;
        }
        // ... those of the labels a key of this plan with rows uses: its day x product, its manifest, its sales order, or the sales order a row
        // naming only it is put on a manifest by (a manifest with no row moves no money: its parcels are never needed: the Codex check r12 F2)
        $rowKeys = [];
        $soRows = [];
        foreach ($rows as $r) {
            $rowKeys[PooledPlanner::key($r, $kindOf($r), $labels, $ctx)] = true;
            if ($kindOf($r) === 'band' && $r['ref_kind'] !== 'manifest' && $r['sales_order'] !== null) {
                $soRows[(string) $r['sales_order']] = true;
            }
        }
        $flatOf = [];
        foreach ($ctx['products'] as $code => $p) {
            if ($p['kind'] === 'flat' && $p['service_code'] !== null) {
                $flatOf[(string) $p['service_code']] = (string) $code;
            }
        }
        $used = array_filter($odd, static function (string $why, int $id) use ($labels, $rowKeys, $soRows, $flatOf): bool {
            $l = $labels[$id];
            return $why === 'service_differs' && (isset($rowKeys['F|' . $l['manifest_day'] . '|' . ($flatOf[(string) $l['service_code']] ?? '')])
                || ($l['manifest_no'] !== null && isset($rowKeys['M|' . (int) $l['manifest_no']]))
                || ($l['sales_order'] !== null && (isset($rowKeys['S|' . $l['sales_order']]) || isset($soRows[$l['sales_order']]))));
        }, ARRAY_FILTER_USE_BOTH);
        $watch = self::oddOrders($db, $labels, $used);
        // labels' destinations; a label whose price is on an order now stays on it (sticky)
        // the label's own CW parcel, pinned when a plan first put it on an order (DL74); else a live allocation on an order (labels of before)
        $sticky = [];
        // (CW-1230, MC22: a money channel's allocation with no parcel, or of a shop no party of the account any more, holds no label; none of the
        // three shops': their statement is the base release's)
        // the money channels read ONCE for the plan (the pins' scope and the placements by hand: CW-1247, R8)
        $money = \CW\ChannelKind::moneyIds($db);
        $pinScope = self::pinScopeFor($money);
        foreach (array_chunk(array_keys($labels), 500) as $chunk) {
            foreach ($db->all('SELECT id, cw_channel_id, cw_order_ref, cw_parcel_ref FROM carrier_label WHERE cw_parcel_ref IS NOT NULL AND id IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')', $chunk) as $l) {
                $sticky[(int) $l['id']] = ['dest' => 'order', 'channel_id' => (int) $l['cw_channel_id'], 'order_ref' => (string) $l['cw_order_ref'],
                    'parcel_ref' => (string) $l['cw_parcel_ref'], 'party_id' => null, 'held_reason' => null];
            }
            // ... while its pin is still due (its write committed, its pin not made yet: DL80); a label whose pin was refused (a second parcel of
            // its number: F7) is held to no order (DL91)
            foreach ($db->all("SELECT a.label_id, a.channel_id, a.order_ref, a.parcel_ref FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
                . "AND i.status = 'live' JOIN carrier_pin_due d ON d.invoice_id = a.invoice_id " . ($pinScope === '' ? '' : 'JOIN carrier_label l ON l.id = a.label_id ')
                . "WHERE a.ended_at IS NULL AND a.dest = 'order'" . $pinScope . ' '
                . "AND a.kind IN ('label', 'wrong_weight') AND a.label_id IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ') ORDER BY a.id', $chunk) as $a) {
                $sticky[(int) $a['label_id']] ??= ['dest' => 'order', 'channel_id' => (int) $a['channel_id'], 'order_ref' => (string) $a['order_ref'],
                    'parcel_ref' => (string) $a['parcel_ref'], 'party_id' => null, 'held_reason' => null];
            }
        }
        ksort($sticky);
        // the CW parcels every label could go to (its tracking number's parcels in its window), read BEFORE its destination is worked out: the
        // write's guarded check reads them again and a change for ANY label (a parcel come for a label planned to a shop, a party or held) means
        // the plan is old, made again (the astra re-check of b581e70, H1; DL91)
        $seen = self::evidence($db, $ctx, $labels, [])['seen'];
        // CW-1230 (MC10): the orders the labels' money-channel references name, read BEFORE the destinations too (the write reads them again)
        $refSeen = LabelDestinations::refEvidence($db, $account, $labels);
        // CW-1247 (MC39): the labels placed by hand on an order, read before the destinations too (the write reads them again: lesson 11)
        $placed = LabelDestinations::placed($db, (int) $account['id'], $labels, $money);
        $placedSeen = LabelDestinations::placedEvidence($placed);
        $versions = [];
        $dests = LabelDestinations::resolve($db, $account, $labels, $sticky, $versions, $placed);
        foreach ($watch as $k => $w) {
            $versions[$k] = isset($versions[$k]) && $versions[$k] !== $w['seen'] ? LabelDestinations::CONFLICT : $w['seen'];
        }
        ksort($versions, SORT_STRING);
        $withDest = [];
        foreach ($labels as $id => $l) {
            $withDest[$id] = $l + ['dest' => $dests[$id]];
        }
        $desired = PooledPlanner::plan($rows, $withDest, $ctx);
        // the live allocations this plan replaces: those of its rows, and every one of the bills going
        $existing = [];
        $stored = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['invoice_id'] !== 0));
        foreach (array_chunk($stored, 300) as $chunk) {
            $pairs = [];
            foreach ($chunk as $r) {
                array_push($pairs, (int) $r['invoice_id'], (int) $r['row_no']);
            }
            array_push($existing, ...$db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL AND (invoice_id, row_no) IN ('
                . implode(', ', array_fill(0, count($chunk), '(?, ?)')) . ') ORDER BY id', $pairs));
        }
        if ($gone !== []) {
            array_push($existing, ...$db->all('SELECT * FROM carrier_allocation WHERE ended_at IS NULL AND invoice_id IN (' . implode(', ', array_fill(0, count($gone), '?'))
                . ') ORDER BY id', $gone));
        }
        $existing = array_map([self::class, 'stored'], $existing);
        $byIdentity = [];
        foreach ($existing as $a) {
            $byIdentity[PooledPlanner::identity($a)][] = $a;
        }
        $add = [];
        foreach ($desired as $a) {
            $k = PooledPlanner::identity($a);
            if (($byIdentity[$k] ?? []) !== []) {
                array_shift($byIdentity[$k]);
                continue;
            }
            $add[] = $a;
        }
        $end = [];
        foreach ($byIdentity as $set) {
            array_push($end, ...$set);
        }
        usort($end, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
        // the plan's evidence read again once the write's guards are held (the Codex check r9 H12): a cover, or a CW parcel's service of one of its
        // labels, that changed since this plan read it means the plan is old: made again (DeliveryBills' verify)
        $waiting = $ctx['waiting'];
        // ... and every first pin of the plan: still exactly ONE CW parcel of its number in its window, the one it is put on (the final review,
        // F7), read with the services in one statement (the guards' time: H1)
        $pins = [];
        foreach ($dests as $id => $d) {
            // (CW-1230, MC10: an order its reference named has no parcel: never pinned; its orders are read again below)
            if ($d['dest'] === 'order' && !isset($sticky[$id]) && $d['parcel_ref'] !== null) {
                $pins[(int) $id] = strtolower($d['channel_id'] . '|' . $d['order_ref'] . '|' . $d['parcel_ref']);
            }
        }
        $verify = static function (Db $db) use ($account, $ctx, $days, $waiting, $labels, $odd, $pins, $seen, $refSeen, $placedSeen): bool {
            if (self::waits($db, $account, $ctx, $days) !== $waiting) {
                return false;
            }
            $e = self::evidence($db, $ctx, $labels, $pins);
            return $e['odd'] === $odd && $e['pins'] && $e['seen'] === $seen && LabelDestinations::refEvidence($db, $account, $labels) === $refSeen
                && LabelDestinations::placedEvidence(LabelDestinations::placed($db, (int) $account['id'], $labels, \CW\ChannelKind::moneyIds($db))) === $placedSeen;
        };
        return ['keys' => $keys, 'rows' => $rows, 'labels' => $labels, 'sticky' => $sticky, 'dests' => $dests, 'versions' => $versions, 'desired' => $desired,
            'existing' => $existing, 'end' => $end, 'add' => $add, 'gone' => array_map('intval', $gone), 'loading' => $loading, 'verify' => $verify,
            'watch' => array_values(array_map(static fn (array $w): array => [$w['ch'], $w['ref']], $watch))];
    }

    /**
     * Which days of a plan wait (DL86 1): a day after the main shop's CW start covered by no report import (`not_covered`: it clears itself when
     * staff upload the report run for it), and every day of a plan an account switched off makes (`account_off`, DL80, DL83). Nothing else waits.
     *
     * @param list<string> $days
     * @return array<string, string> day => reason
     */
    private static function waits(Db $db, array $account, array $ctx, array $days): array
    {
        $out = [];
        $days = array_values(array_unique(array_map('strval', $days)));
        sort($days, SORT_STRING);
        if ($days === []) {
            return $out;
        }
        if (!empty($ctx['hold_all'])) {
            return array_fill_keys($days, 'account_off');
        }
        $start = $ctx['main_start'] ?? null;
        $covered = [];
        foreach (array_chunk($days, 300) as $chunk) {
            foreach ($db->column('SELECT DISTINCT day FROM carrier_day_cover WHERE account_id = ? AND day IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                [$account['id'], ...$chunk]) as $d) {
                $covered[(string) $d] = true;
            }
        }
        foreach ($days as $d) {
            if (!isset($covered[$d]) && $start !== null && $d > $start) {
                $out[$d] = 'not_covered';
            }
        }
        return $out;
    }

    /**
     * The labels of an odd service (DL86 4): none (`no_service`), one the carrier's products do not map (`unknown_service`), or another than a
     * CW Royal Mail parcel's of the same tracking number (`service_differs`, the case not minding). They get no price and are on the "needs a
     * look" list.
     *
     * @param array<int, array<string, mixed>> $labels by id
     * @return array<int, string> label id => why
     */
    public static function odd(Db $db, array $ctx, array $labels): array
    {
        return self::evidence($db, $ctx, $labels, [])['odd'];
    }

    /**
     * The CW parcels' evidence of a plan's labels in ONE read (the guarded part of a write reads it again: verify): the odd labels (odd()), and
     * whether each FIRST pin of the plan (a label it puts on an order for the first time: label id => "channel|order|parcel") still has exactly
     * that ONE CW parcel of its tracking number within its matching window (a count, not only the order's snapshot: a second parcel of the
     * number stored on another order since makes the plan old, so it is made again and the label held two_parcels: the final review, F7).
     *
     * @param array<int, array<string, mixed>> $labels by id
     * @param array<int, string> $pins label id => the parcel's key (lower case)
     * seen: every checked label's CW parcels in its window ("channel|order|parcel|carrier|manual", sorted), whatever its destination (H1, DL91).
     *
     * @return array{odd: array<int, string>, pins: bool, seen: array<int, list<string>>}
     */
    private static function evidence(Db $db, array $ctx, array $labels, array $pins): array
    {
        $mapped = [];
        foreach ($ctx['products'] as $p) {
            if (in_array($p['kind'], ['flat', 'band'], true) && $p['service_code'] !== null) {
                $mapped[] = (string) $p['service_code'];
            }
        }
        $out = [];
        $check = [];
        foreach ($labels as $id => $l) {
            if ($l['service_code'] === null) {
                $out[(int) $id] = 'no_service';
            } elseif (!in_array((string) $l['service_code'], $mapped, true)) {
                $out[(int) $id] = 'unknown_service';
            } else {
                $check[strtoupper((string) $l['tracking_no'])][] = (int) $id;
            }
        }
        foreach ($pins as $id => $_) {
            if (isset($labels[$id]) && !in_array((int) $id, $check[strtoupper((string) $labels[$id]['tracking_no'])] ?? [], true)) {
                $check[strtoupper((string) $labels[$id]['tracking_no'])][] = (int) $id;
            }
        }
        $fits = [];
        $seen = [];
        foreach (array_chunk(array_map('strval', array_keys($check)), 500) as $chunk) {
            foreach ($db->all('SELECT p.channel_id, p.order_ref, p.parcel_ref, p.tracking_no, p.carrier, p.is_manual, p.service_code, p.label_at FROM sale_parcel p '
                . 'WHERE p.tracking_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') AND p.removed_at IS NULL AND p.label_at IS NOT NULL', $chunk) as $p) {
                $carrier = strtolower((string) $p['carrier']);
                // RM_PARCEL, and a service given
                $rm = ($carrier === 'royal_mail' || $carrier === 'manual' || ($carrier === '' && (int) $p['is_manual'] === 1)) && (string) $p['service_code'] !== '';
                foreach ($check[strtoupper((string) $p['tracking_no'])] ?? [] as $id) {
                    // only a CW parcel the label's destination would see: labelled within the matching window of its day (the Codex check r12 F3)
                    if (!self::inWindow((string) $p['label_at'], $labels[$id]['manifest_day'] ?? null)) {
                        continue;
                    }
                    if (isset($pins[$id])) {
                        $fits[$id][] = strtolower($p['channel_id'] . '|' . $p['order_ref'] . '|' . $p['parcel_ref']);
                    }
                    $seen[$id][] = strtolower($p['channel_id'] . '|' . $p['order_ref'] . '|' . $p['parcel_ref'] . '|' . $p['carrier'] . '|' . (int) $p['is_manual']);
                    if ($rm && !isset($out[$id]) && strcasecmp((string) $p['service_code'], (string) $labels[$id]['service_code']) !== 0) {
                        $out[$id] = 'service_differs';
                    }
                }
            }
        }
        $ok = true;
        foreach ($pins as $id => $key) {
            if (($fits[$id] ?? []) !== [$key]) {
                $ok = false;
                break;
            }
        }
        ksort($out);
        foreach ($seen as $id => $keys) {
            sort($seen[$id], SORT_STRING);
        }
        ksort($seen);
        return ['odd' => $out, 'pins' => $ok, 'seen' => $seen];
    }

    /**
     * Whether a CW parcel labelled at $labelAt (UTC) is within the matching window of a label of $day (DL57 b, LabelDestinations: at most
     * WINDOW_BEFORE days before it, WINDOW_AFTER after; a label of no day: any).
     */
    public static function inWindow(string $labelAt, ?string $day): bool
    {
        if ($day === null || $day === '') {
            return true;
        }
        $gap = DeliveryBills::daysBetween(ReportRefresh::ukDay($labelAt), $day);
        return $gap >= -DeliveryBills::WINDOW_AFTER && $gap <= DeliveryBills::WINDOW_BEFORE;
    }

    /**
     * The orders of the CW parcels that left labels out of a plan (service_differs), each with the snapshot it was read at ("version|updated_at"),
     * by "channel|lower-case ref": the write holds their guards too, so a correction of their service never commits between the plan's last
     * check and its commit (the Codex check r11 H5).
     *
     * @param array<int, array<string, mixed>> $labels by id
     * @param array<int, string> $odd odd()
     * @return array<string, array{ch: int, ref: string, seen: string}>
     */
    private static function oddOrders(Db $db, array $labels, array $odd): array
    {
        $tracking = [];
        foreach ($odd as $id => $why) {
            if ($why === 'service_differs') {
                $tracking[strtoupper((string) $labels[$id]['tracking_no'])][] = $labels[$id]['manifest_day'] ?? null;
            }
        }
        $out = [];
        foreach (array_chunk(array_map('strval', array_keys($tracking)), 500) as $chunk) {
            foreach ($db->all('SELECT p.tracking_no, p.label_at, p.channel_id, p.order_ref, o.snapshot_version, o.updated_at FROM sale_parcel p JOIN sale_order o '
                . 'ON o.channel_id = p.channel_id AND o.order_ref = p.order_ref WHERE p.tracking_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') '
                . 'AND p.removed_at IS NULL AND p.label_at IS NOT NULL AND ' . self::RM_PARCEL, $chunk) as $p) {
                $near = array_filter($tracking[strtoupper((string) $p['tracking_no'])] ?? [], static fn (?string $d): bool => self::inWindow((string) $p['label_at'], $d));
                if ($near !== []) {
                    $out[(int) $p['channel_id'] . '|' . strtolower((string) $p['order_ref'])] = ['ch' => (int) $p['channel_id'], 'ref' => (string) $p['order_ref'],
                        'seen' => $p['snapshot_version'] . '|' . $p['updated_at']];
                }
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * The keys of rows (PooledPlanner::key), reading the labels of their sales orders (a Special Delivery row naming only its sales order).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private static function keysOf(Db $db, array $account, array $ctx, array $rows): array
    {
        $sales = [];
        foreach ($rows as $r) {
            if ($r['sales_order'] !== null) {
                $sales[(string) $r['sales_order']] = true;
            }
        }
        $labels = [];
        foreach (array_chunk(array_keys($sales), 500) as $chunk) {
            foreach ($db->all('SELECT id, tracking_no, reference, channel_code, service_code, manifest_day, manifest_no, weight_g, sales_order FROM carrier_label '
                . 'WHERE account_id = ? AND sales_order IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', [$account['id'], ...array_map('strval', $chunk)]) as $l) {
                $labels[(int) $l['id']] = self::label($l);
            }
        }
        $keys = [];
        foreach ($rows as $r) {
            $keys[PooledPlanner::key($r, $ctx['products'][(string) $r['product_code']]['kind'] ?? 'unknown', $labels, $ctx)] = true;
        }
        $keys = array_keys($keys);
        sort($keys, SORT_STRING);
        return array_map('strval', $keys);
    }

    /**
     * The keys labels touch: their day x product (a flat service), their manifest and their sales order (a band service).
     *
     * @param list<int> $ids
     * @return list<string>
     */
    private static function keysOfLabels(Db $db, array $account, array $ids): array
    {
        $ctx = self::ctx($db, $account);
        $flat = [];
        foreach ($ctx['products'] as $code => $p) {
            if ($p['kind'] === 'flat' && $p['service_code'] !== null) {
                $flat[$p['service_code']] = $code;
            }
        }
        $band = PooledPlanner::bandServices($ctx);
        $keys = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($db->all('SELECT service_code, manifest_day, manifest_no, sales_order FROM carrier_label WHERE id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                $chunk) as $l) {
                if ($l['manifest_day'] !== null && isset($flat[(string) $l['service_code']])) {
                    $keys['F|' . $l['manifest_day'] . '|' . $flat[(string) $l['service_code']]] = true;
                }
                // a Special Delivery label, or one of no service (a group's member all the same: the Codex check r9 H8)
                if ($l['service_code'] === null || in_array((string) $l['service_code'], $band, true)) {
                    if ($l['manifest_no'] !== null) {
                        $keys['M|' . (int) $l['manifest_no']] = true;
                    }
                    if ($l['sales_order'] !== null) {
                        $keys['S|' . $l['sales_order']] = true;
                    }
                }
            }
        }
        // the rows of the labels' manifest days and the day after (a manifest closed after midnight is billed on the next day): a day that waited
        // for its labels, a Special Delivery row of no batch (DL71)
        $days = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($db->column('SELECT DISTINCT manifest_day FROM carrier_label WHERE manifest_day IS NOT NULL AND id IN (' . implode(', ', array_fill(0, count($chunk), '?'))
                . ')', $chunk) as $d) {
                $days[(string) $d] = true;
                $days[(new \DateTimeImmutable((string) $d))->modify('+1 day')->format('Y-m-d')] = true;
            }
        }
        foreach (array_chunk(array_keys($days), 200) as $chunk) {
            foreach (self::keysOf($db, $account, $ctx, self::rowsWhere($db, $account, 'r.service_date IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                array_map('strval', $chunk))) as $k) {
                $keys[$k] = true;
            }
        }
        $keys = array_keys($keys);
        sort($keys, SORT_STRING);
        return array_map('strval', $keys);
    }

    /**
     * Labels stored: new ones added, empty fields filled (the first source's value stays), in one transaction (no money moves here).
     *
     * @param list<array<string, mixed>> $labels
     * @return array{added: int, filled: int, differs: int, changed: list<int>, all: list<int>}
     */
    private function upsert(Caller $caller, array $account, array $labels, string $source, array $audit): array
    {
        if (!in_array($source, ['api', 'report'], true)) {
            throw new CwException('bad_source', 'a label comes from the API or the report', 500);
        }
        return $this->db->transaction(function (Db $db) use ($caller, $account, $labels, $source, $audit): array {
            $now = Clock::db(($this->clock)());
            $byTracking = [];
            foreach ($labels as $l) {
                $t = strtoupper((string) ($l['tracking_no'] ?? ''));
                // a tracking number only in its carrier's shape (a phone number there is never kept: the Codex check r1, MEDIUM 11)
                if (preg_match(self::TRACKING[$account['carrier']] ?? '/^(?!)$/', $t) !== 1 || isset($byTracking[$t])) {
                    continue;
                }
                $byTracking[$t] = self::clean($l);
            }
            $added = 0;
            $filled = 0;
            $differs = 0;
            $write = [];
            foreach (array_chunk(array_keys($byTracking), 500, false) as $chunk) {
                $have = [];
                foreach ($db->all('SELECT * FROM carrier_label WHERE account_id = ? AND tracking_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') FOR UPDATE',
                    [$account['id'], ...array_map('strval', $chunk)]) as $r) {
                    $have[strtoupper((string) $r['tracking_no'])] = $r;
                }
                foreach ($chunk as $t) {
                    $t = (string) $t;
                    $l = $byTracking[$t];
                    if (!isset($have[$t])) {
                        $added++;
                        $write[$t] = $l;
                        continue;
                    }
                    $row = $have[$t];
                    $fill = false;
                    foreach (self::FILL as $f) {
                        if ($l[$f] === null) {
                            continue;
                        }
                        if ($row[$f] === null) {
                            // a manifest number only with its day (the table's CHECK): both from the same source
                            if ($f === 'manifest_no' && $row['manifest_day'] === null && $l['manifest_day'] === null) {
                                continue;
                            }
                            $fill = true;
                        } elseif ((string) $row[$f] !== (string) $l[$f] && !($f === 'manifested_at' || $f === 'created_on')) {
                            $differs++;
                        }
                    }
                    if ($row['reference'] === null && $l['ref_unusable'] === 1 && (int) $row['ref_unusable'] === 0) {
                        $fill = true; // the flag of an unusable reference filled like an empty field (F6)
                    }
                    if ($fill) {
                        $filled++;
                        $write[$t] = $l;
                    }
                }
            }
            $cols = ['account_id', 'tracking_no', 'source', ...self::FILL, 'ref_unusable', 'first_at', 'updated_at'];
            foreach (array_chunk($write, 500, true) as $chunk) {
                $params = [];
                foreach ($chunk as $t => $l) {
                    array_push($params, $account['id'], (string) $t, $source, ...[...array_map(static fn (string $f): mixed => $l[$f], self::FILL), $l['ref_unusable'], $now, $now]);
                }
                $db->exec('INSERT INTO carrier_label (' . implode(', ', $cols) . ') VALUES ' . implode(', ', array_fill(0, count($chunk), '(' . implode(', ',
                    array_fill(0, count($cols), '?')) . ')')) . ' AS n ON DUPLICATE KEY UPDATE '
                    // the manifest's day first (the CHECK reads the row as it is being written, left to right)
                    . 'manifest_day = COALESCE(carrier_label.manifest_day, n.manifest_day), '
                    . implode(', ', array_map(static fn (string $f): string => "{$f} = COALESCE(carrier_label.{$f}, n.{$f})", array_diff(self::FILL, ['manifest_day'])))
                    // the unusable reference's flag, only while no usable reference is there (the reference is set just before, left to right)
                    . ', ref_unusable = IF(carrier_label.reference IS NULL, GREATEST(carrier_label.ref_unusable, n.ref_unusable), 0)'
                    . ', updated_at = n.updated_at', $params);
            }
            $all = [];
            foreach (array_chunk(array_keys($byTracking), 500) as $chunk) {
                foreach ($db->column('SELECT id FROM carrier_label WHERE account_id = ? AND tracking_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                    [$account['id'], ...array_map('strval', $chunk)]) as $id) {
                    $all[] = (int) $id;
                }
            }
            sort($all);
            $changed = [];
            foreach (array_chunk(array_keys($write), 500) as $chunk) {
                foreach ($db->column('SELECT id FROM carrier_label WHERE account_id = ? AND tracking_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                    [$account['id'], ...array_map('strval', $chunk)]) as $id) {
                    $changed[] = (int) $id;
                }
            }
            sort($changed);
            Audit::write($db, $caller, 'carrier_label.import', 'carrier_account', (string) $account['id'], null, ['source' => $source, 'labels' => count($byTracking),
                'added' => $added, 'filled' => $filled, 'differs' => $differs] + $audit);
            return ['added' => $added, 'filled' => $filled, 'differs' => $differs, 'changed' => $changed, 'all' => $all];
        });
    }

    /**
     * A label's fields as stored: each only in its shape (anything else: empty).
     *
     * @param array<string, mixed> $l
     * @return array<string, mixed>
     */
    private static function clean(array $l): array
    {
        $s = static fn (string $f, string $re): ?string => is_string($l[$f] ?? null) && preg_match($re, $l[$f]) === 1 ? $l[$f] : null;
        $day = $s('manifest_day', '/^\d{4}-\d{2}-\d{2}$/D');
        $manifest = is_int($l['manifest_no'] ?? null) && $l['manifest_no'] > 0 && $day !== null ? $l['manifest_no'] : null;
        $time = static fn (string $f): ?string => is_string($l[$f] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/D', $l[$f]) === 1 ? $l[$f] : null;
        return ['source_id' => is_int($l['source_id'] ?? null) && $l['source_id'] > 0 ? $l['source_id'] : null, 'reference' => $s('reference', '/^#?[0-9]{1,9}$/D'),
            'channel_code' => $s('channel_code', '/^[a-z][a-z0-9_]{1,15}$/D'), 'service_code' => $s('service_code', self::SERVICE_CODE),
            'package' => in_array($l['package'] ?? null, ['letter', 'large_letter', 'parcel', 'other'], true) ? $l['package'] : null,
            'weight_g' => is_int($l['weight_g'] ?? null) && $l['weight_g'] >= 0 ? $l['weight_g'] : null, 'created_on' => $time('created_on'),
            'manifested_at' => $time('manifested_at'), 'manifest_no' => $manifest, 'manifest_day' => $day, 'sales_order' => $s('sales_order', '/^[0-9]{10}$/D'),
            // a reference given but unusable: the flag only (the final review, F6), never with a usable reference
            'ref_unusable' => ($l['ref_unusable'] ?? false) === true && $s('reference', '/^#?[0-9]{1,9}$/D') === null ? 1 : 0];
    }

    // ---- reading -------------------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> an active pooled account */
    private static function active(Db $db, int $accountId): array
    {
        $a = CarrierSettings::account($db, $accountId);
        if ($a['family'] !== 'pooled') {
            throw new CwException('bad_carrier', 'that account\'s bills are not read here', 422, ['field' => 'account']);
        }
        if ($a['state'] !== 'active') {
            throw new CwException('account_off', sprintf('carrier account %s is not switched on in CW yet (it is switched on once its first bill ties by the day rule: '
                . 'tell the CW team). Nothing was saved.', $a['account_no']), 422, ['field' => 'account']);
        }
        return $a;
    }

    /**
     * A corrected file of this bill can replace it: the bill is live, and the file is the same bill (number and account).
     *
     * @param array<string, mixed> $old
     * @param array<string, mixed> $bill
     */
    private static function replaceable(array $old, array $bill): void
    {
        if ($old['status'] !== 'live') {
            throw new CwException('not_live', 'this bill is no longer in the profit (' . ($old['status'] === 'undone' ? 'its upload was undone' : 'a corrected file replaced it')
                . '): upload the file as a new bill instead. Nothing was saved.', 409);
        }
        if (self::key($bill) !== (string) $old['live_key']) {
            throw new CwException('other_bill', sprintf('this file is Royal Mail bill %s of account %s, not bill %s of account %s: nothing was saved.', $bill['invoice_no'],
                $bill['account'], (string) $old['invoice_no'], (string) $old['account']), 422);
        }
    }

    /**
     * @param array<string, mixed> $bill
     * @param array<string, mixed> $live
     */
    private static function alreadyUploaded(array $bill, array $live): CwException
    {
        return new CwException('already_uploaded', sprintf('Royal Mail bill %s was uploaded on %s and is in the profit already. To load a corrected file of it, open '
            . 'the bill and use "Replace with a corrected file". Nothing was saved.', $bill['invoice_no'], self::when((string) $live['uploaded_at'])), 409,
            ['invoice_id' => (int) $live['id']]);
    }

    /** @return array<string, mixed> the bill read; its printed account must be the account chosen */
    private static function read(Db $db, array $account, string $bytes): array
    {
        $bill = RoyalMailBillPage::parse($bytes, array_keys(CarrierSettings::products($db, $account['carrier'])));
        if ($bill['account'] !== $account['account_no']) {
            throw new CwException('other_account', sprintf('this is a bill of account %s, not of account %s: choose its account and upload it again. Nothing was saved.',
                preg_match('/^[0-9]{6,12}$/D', $bill['account']) === 1 ? $bill['account'] : 'another', $account['account_no']), 422, ['field' => 'account']);
        }
        return $bill;
    }

    /** The account of a stored bill. @param array<string, mixed> $inv */
    private static function accountOf(Db $db, array $inv): int
    {
        $id = $db->value('SELECT id FROM carrier_account WHERE carrier = ? AND account_no = ?', [(string) $inv['carrier'], (string) $inv['account']]);
        if ($id === null || (string) $inv['carrier'] === 'dpd') {
            throw new CwException('other_carrier', 'this bill is not a Royal Mail bill of an account CW knows: nothing was changed.', 409);
        }
        return (int) $id;
    }

    /** @param array<string, mixed> $bill */
    private static function key(array $bill): string
    {
        return $bill['carrier'] . ':' . $bill['account'] . ':' . $bill['invoice_no'];
    }

    /** A bill's order among the account's bills (the first bill of a day is the one earliest in it): its date, then its number. */
    private static function rank(string $date, string $no): string
    {
        return $date . '|' . str_pad($no, 20, '0', STR_PAD_LEFT);
    }

    /** @return list<array<string, mixed>> the rows of a bill being stored (invoice_id 0) */
    private static function newRows(array $bill): array
    {
        return array_map(static fn (array $r): array => ['invoice_id' => 0, 'row_no' => (int) $r['row_no'], 'rank' => self::rank($bill['invoice_date'], $bill['invoice_no']),
            'service_date' => (string) $r['service_date'], 'product_code' => (string) $r['product_code'], 'qty' => (int) $r['qty'], 'net' => (int) $r['net'],
            'ref_kind' => (string) $r['ref_kind'], 'ref_no' => $r['ref_no'], 'sales_order' => $r['sales_order']], $bill['rows']);
    }

    /**
     * The live rows of the account's bills that match a condition.
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private static function rowsWhere(Db $db, array $account, string $where, array $params, ?int $loading = null): array
    {
        return array_map(static fn (array $r): array => ['invoice_id' => (int) $r['invoice_id'], 'row_no' => (int) $r['row_no'],
            'rank' => self::rank((string) $r['invoice_date'], (string) $r['invoice_no']), 'service_date' => (string) $r['service_date'],
            'product_code' => (string) $r['product_code'], 'qty' => (int) $r['qty'], 'net' => (int) $r['net_pence'], 'ref_kind' => (string) $r['ref_kind'],
            'ref_no' => $r['ref_no'] === null ? null : (string) $r['ref_no'], 'sales_order' => $r['sales_order'] === null ? null : (string) $r['sales_order']],
            $db->all('SELECT r.*, i.invoice_date, i.invoice_no FROM carrier_bill_row r JOIN carrier_invoice i ON i.id = r.invoice_id AND (i.status = \'live\''
                . ($loading === null ? '' : ' OR i.id = ' . $loading) . ") AND i.carrier = ? AND i.account = ? WHERE {$where} ORDER BY r.invoice_id, r.row_no",
                [$account['carrier'], $account['account_no'], ...$params]));
    }

    /** @param list<int> $ids @return list<array<string, mixed>> the rows of these bills (whatever their status) */
    private static function billRows(Db $db, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return array_map(static fn (array $r): array => ['invoice_id' => (int) $r['invoice_id'], 'row_no' => (int) $r['row_no'], 'rank' => '', 'service_date' => (string) $r['service_date'],
            'product_code' => (string) $r['product_code'], 'qty' => (int) $r['qty'], 'net' => (int) $r['net_pence'], 'ref_kind' => (string) $r['ref_kind'],
            'ref_no' => $r['ref_no'] === null ? null : (string) $r['ref_no'], 'sales_order' => $r['sales_order'] === null ? null : (string) $r['sales_order']],
            $db->all('SELECT * FROM carrier_bill_row WHERE invoice_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY invoice_id, row_no', $ids));
    }

    /** @return array{main: int, products: array<string, array<string, mixed>>, bands: array<string, list<int>>} */
    private static function ctx(Db $db, array $account): array
    {
        return ['main' => (int) $account['main_channel'], 'main_start' => DeliveryBills::startDay($db, (int) $account['main_channel']),
            'products' => CarrierSettings::products($db, $account['carrier']), 'bands' => CarrierSettings::bands($db, $account['carrier'])];
    }

    /** @param array<string, mixed> $l @return array<string, mixed> */
    private static function label(array $l): array
    {
        return ['id' => (int) $l['id'], 'tracking_no' => strtoupper((string) $l['tracking_no']), 'reference' => $l['reference'] === null ? null : (string) $l['reference'],
            'channel_code' => $l['channel_code'] === null ? null : (string) $l['channel_code'], 'service_code' => $l['service_code'] === null ? null : (string) $l['service_code'],
            'manifest_day' => $l['manifest_day'] === null ? null : (string) $l['manifest_day'], 'manifest_no' => $l['manifest_no'] === null ? null : (int) $l['manifest_no'],
            'weight_g' => $l['weight_g'] === null ? null : (int) $l['weight_g'], 'sales_order' => $l['sales_order'] === null ? null : (string) $l['sales_order'],
            'ref_unusable' => (int) ($l['ref_unusable'] ?? 0) === 1, 'odd' => null];
    }

    /** A stored allocation in the planner's shape (with its id). @param array<string, mixed> $a @return array<string, mixed> */
    private static function stored(array $a): array
    {
        return ['id' => (int) $a['id'], 'invoice_id' => (int) $a['invoice_id'], 'row_no' => (int) $a['row_no'], 'kind' => (string) $a['kind'], 'how' => (string) $a['how'],
            'label_id' => $a['label_id'] === null ? null : (int) $a['label_id'], 'dest' => (string) $a['dest'], 'channel_id' => $a['channel_id'] === null ? null : (int) $a['channel_id'],
            'order_ref' => $a['order_ref'] === null ? null : (string) $a['order_ref'], 'parcel_ref' => $a['parcel_ref'] === null ? null : (string) $a['parcel_ref'],
            'party_id' => $a['party_id'] === null ? null : (int) $a['party_id'], 'held_reason' => $a['held_reason'] === null ? null : (string) $a['held_reason'],
            'day' => (string) $a['day'], 'pence' => (int) $a['pence']];
    }

    /** A stored UTC time as the UK sees it. */
    private static function when(string $utc): string
    {
        return Clock::fromDb($utc)->setTimezone(new \DateTimeZone('Europe/London'))->format('j M Y H:i');
    }

    /** The UK day of a stored UTC time. */
    public static function ukDay(string $utc): string
    {
        return ReportRefresh::ukDay($utc);
    }
}
