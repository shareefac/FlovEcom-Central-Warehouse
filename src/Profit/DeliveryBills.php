<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Audit;
use CW\Auth\Permissions;
use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Reports\ReportRefresh;
use CW\Staff\StaffRoles;

/**
 * The carriers' bills in CW (delivery cost in profit, step 2 part 1; docs/decisions.md DL1-DL24): DPD's weekly CSV read
 * (DpdInvoiceFile), its lines put on CW's own parcels, and what they cost counted in the profit days. ONE service for the screen
 * (Profit > Delivery bills) and the nightly job (bin/match_delivery_bills.php).
 *
 *  upload()   a bill read from its file and stored whole with its lines (nothing when the file is refused). The same bytes as a live bill:
 *             "same", nothing changes. Another file of a bill already live: refused (already uploaded); a corrected file goes through
 *             replace(), never by accident.
 *  replace()  a corrected file of a live bill: the old bill is superseded (kept, counting nothing), the new one live, in one transaction.
 *  undo()     "Undo this upload": the bill undone (kept, counting nothing).
 *  rematch()  every line of a live bill still not matched or ambiguous tried again (its parcel may have reached CW since): after each
 *             upload and nightly. A line put on a parcel or an order is never moved to another one.
 *
 * Matching (DL7-DL10), per line, in this order:
 *  1. matched: the consignment (or the parcel number) is the tracking number of exactly ONE CW parcel of DPD (carrier dpd), not removed,
 *     whose label day (UK) is at most WINDOW_BEFORE days before the line's date and at most WINDOW_AFTER days after it (DPD uses a number
 *     again after months); two or more such parcels: ambiguous (a list to check).
 *  2. collection: no parcel, money in "Third Party Collection" and a Senders Ref (digits) that is the number of exactly one order of the
 *     shop the account bills: a return DPD collected, its cost on that order.
 *  3. before_start: the line's date is on or before the day of the first reservation in CW of the shop the account bills (taken from CW,
 *     OrderSnapshots::firstReservation): CW holds no orders before it; or its Senders Ref is an order number below the shop's first order in
 *     CW (the owner, 23 Nov 2026, DL30). Shown on the bill; not in the profit.
 *  4. not_matched: anything else. In the profit as "DPD charges not on an order" on the line's date.
 *
 * The profit (DL11-DL14): a matched or collection line of a live bill counts on the order it is on, on that order's paid day
 * (profit_day.delivery_cost; an order not paid counts nothing yet, as its goods); a not_matched or ambiguous line counts on its own date in
 * the shop the account bills (profit_day.delivery_other); a before_start line nowhere. Every write takes the day rows it changes
 * (ProfitDays::guard, THE lock of a store's day that every snapshot takes before its order) in key order first, checks that no order it
 * counts moved to another day meanwhile (an order not paid is held with a shared lock so it cannot be paid meanwhile), and then writes the
 * lines and the day figures in the same transaction: the days always equal what ProfitDays::compute() works out from scratch.
 */
final class DeliveryBills
{
    public const PERM_VIEW = 'delivery.view';
    public const PERM_UPLOAD = 'delivery.upload';
    /** The carriers whose bills CW reads (Royal Mail later: DL24). */
    public const CARRIERS = ['dpd'];
    public const STATES = ['matched', 'collection', 'before_start', 'not_matched', 'ambiguous'];
    /** The states that put a line's cost on an order. */
    public const ON_ORDER = ['matched', 'collection'];
    /** The states counted as "charges not on an order" (in the profit). */
    public const OTHER = ['not_matched', 'ambiguous'];
    /**
     * The accounts whose shop the lead confirmed (decision 4, 23 Nov 2026): carrier => account => the shop's code. A bill of one of them is
     * that shop's whatever its lines match (a choice of another shop is refused), so the first bill of an account with no line on a CW parcel
     * (DPD 15-24 Oct 2026, all before CW start) cannot be put on the wrong shop (the Codex check r2, MEDIUM 1). A shop not in CW: as unknown.
     */
    public const ACCOUNTS = ['dpd' => ['3012002' => 'vapeandgo']];
    /** The parcels a DPD line may be matched to: their carrier word in CW (SnapshotBody::CARRIERS). */
    public const DPD_PARCELS = ['dpd', 'dpd_local'];
    /** A bill line is dated at most this many days after its parcel's label day ... */
    public const WINDOW_BEFORE = 10;
    /** ... and at most this many days before it. */
    public const WINDOW_AFTER = 3;
    /** How long a write waits for another one (the screen and the nightly job), in seconds: then 503 busy. */
    public const LOCK_WAIT_SEC = 10;
    /** The most a bill write spends trying for the order guards it needs, never waiting while it holds any (a snapshot holds one for milliseconds). */
    public const GUARD_BUDGET_SEC = 5;
    /** A row wait while a bill is written: at most this, in seconds (MySQL's least). */
    public const HOLD_WAIT_SEC = 1;
    /**
     * Once a bill write has taken its order guards, every row wait it makes ends within this many seconds of that moment (a statement with less
     * than HOLD_WAIT_SEC left is not started: every guard let go, tried again): within the 3 s a snapshot waits for its guard
     * (OrderSnapshots::QUEUE_LOCK_WAIT_SEC; the astra re-checks of a33d184 and ccd149d, item 8; DL41).
     */
    public const HOLD_SEC = OrderSnapshots::QUEUE_LOCK_WAIT_SEC - 0.5;
    // (DL92: ONE Royal Mail bill stored from the server may hold them longer, GuardHold::long(): bin/rm_bill.php --hold-sec. These defaults
    // are unchanged and every other write keeps them: GuardHold::standard().)
    /** Snapshot guards taken per statement. */
    public const GUARD_CHUNK = 200;
    /** How many times a write is tried again when an order it counts moved to another day while it read. */
    public const TRIES = 5;
    private const RETRY = 'delivery_retry';
    /** The profit_day figures a guarded write may count in (field()): the carriers' bills' and PayPal's (0080, PPF7). */
    private const FIELDS = ['delivery_cost', 'delivery_other', 'fee_cost', 'fee_other'];
    private const GUARD_BUSY = 'delivery_guard_busy';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;
    private readonly ProfitSettings $settings;
    /** How long the last guarded write that committed held its order guards (seconds; null: none yet): bin/rm_bill.php says it (DL92). */
    private ?float $lastHeldSec = null;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     * @param int $lockWaitSec how long a write waits for the bills' lock and for an order's snapshot guard (the tests: shorter)
     */
    public function __construct(private readonly Db $db, ?\Closure $clock = null, ?ProfitSettings $settings = null,
        private readonly int $lockWaitSec = self::LOCK_WAIT_SEC)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
        $this->settings = $settings ?? new ProfitSettings($db);
    }

    /**
     * A bill read from its file and stored (DL3-DL6, DL16).
     *
     * @param ?int $shop the shop the account bills, when CW does not know the account yet and none of its parcels are CW's
     * @return array{result: string, invoice_id: int, invoice_no: string, uploaded_at: string, rematched: ?int, rematch_error: ?string}
     */
    public function upload(Caller $caller, string $carrier, string $bytes, ?int $shop = null): array
    {
        $this->authorise($caller);
        $bill = self::read($carrier, $bytes, $this->settings->vatBp());
        return $this->locked(function () use ($caller, $bill, $shop): array {
            $live = $this->db->one('SELECT id, file_sha256, uploaded_at FROM carrier_invoice WHERE live_key = ?', [self::key($bill)]);
            if ($live !== null) {
                if ($live['file_sha256'] === $bill['sha256']) {
                    // The very file again changes nothing at all (the Codex check r2, MEDIUM 4): the nightly run re-matches.
                    return ['result' => 'same', 'invoice_id' => (int) $live['id'], 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => (string) $live['uploaded_at'],
                        'rematched' => 0, 'rematch_error' => null];
                }
                throw new CwException('already_uploaded', sprintf('DPD bill %s was uploaded on %s and is in the profit already. To load a corrected file of it, open the bill '
                    . 'and use "Replace with a corrected file". Nothing was saved.', $bill['invoice_no'], self::when((string) $live['uploaded_at'])), 409,
                    ['invoice_id' => (int) $live['id']]);
            }
            // the id and the time from the write itself: nothing read again after the commit (a lost connection there never says a stored bill
            // failed: the Codex check r5 of the Royal Mail round, MEDIUM 7; DL81)
            [$id, $at] = $this->store($caller, $bill, $shop, null);
            return ['result' => 'stored', 'invoice_id' => $id, 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => $at] + $this->rematchAfter($caller);
        });
    }

    /**
     * A corrected file of a live bill (DL17): the old one superseded (its lines kept, counting nothing), the new one live, one transaction.
     *
     * @return array{result: string, invoice_id: int, invoice_no: string, uploaded_at: string, rematched: ?int, rematch_error: ?string}
     */
    public function replace(Caller $caller, int $invoiceId, string $bytes): array
    {
        $this->authorise($caller);
        $old = $this->db->one('SELECT * FROM carrier_invoice WHERE id = ?', [$invoiceId]) ?? throw new CwException('not_found', 'there is no such bill', 404);
        $bill = self::read((string) $old['carrier'], $bytes, $this->settings->vatBp());
        return $this->locked(function () use ($caller, $invoiceId, $bill): array {
            $old = (array) $this->db->one('SELECT * FROM carrier_invoice WHERE id = ?', [$invoiceId]);
            if ($old['status'] !== 'live') {
                throw new CwException('not_live', 'this bill is no longer in the profit (' . ($old['status'] === 'undone' ? 'its upload was undone' : 'a corrected file replaced it')
                    . '): upload the file as a new bill instead. Nothing was saved.', 409);
            }
            if (self::key($bill) !== (string) $old['live_key']) {
                throw new CwException('other_bill', sprintf('this file is DPD bill %s of account %s, not bill %s of account %s: nothing was saved.', $bill['invoice_no'],
                    $bill['account'], (string) $old['invoice_no'], (string) $old['account']), 422);
            }
            if ($bill['sha256'] === $old['file_sha256']) {
                return ['result' => 'same', 'invoice_id' => $invoiceId, 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => (string) $old['uploaded_at'],
                    'rematched' => 0, 'rematch_error' => null];
            }
            [$id, $at] = $this->store($caller, $bill, (int) $old['channel_id'], $old);
            return ['result' => 'stored', 'invoice_id' => $id, 'invoice_no' => $bill['invoice_no'], 'uploaded_at' => $at] + $this->rematchAfter($caller);
        });
    }

    /** "Undo this upload" (DL18): the bill undone, its lines kept, counting nothing; the days it counted on follow. */
    public function undo(Caller $caller, int $invoiceId): void
    {
        $this->authorise($caller);
        $this->locked(function () use ($caller, $invoiceId): void {
            $this->guarded(function (Db $db) use ($caller, $invoiceId): array {
                $inv = $db->one('SELECT * FROM carrier_invoice WHERE id = ?', [$invoiceId]) ?? throw new CwException('not_found', 'there is no such bill', 404);
                if (!in_array((string) $inv['carrier'], self::CARRIERS, true)) {
                    // A pooled bill (Royal Mail) is undone with its allocations (RoyalMailBills::undo, DL65): never here.
                    throw new CwException('other_carrier', 'this bill is undone on its own page (RoyalMailBills): nothing was changed.', 409);
                }
                if ($inv['status'] !== 'live') {
                    throw new CwException('not_live', 'this bill is no longer in the profit: nothing to undo.', 409);
                }
                $before = self::facts($db, [$invoiceId], true);
                return ['before' => $before, 'after' => [], 'write' => function (Db $db) use ($caller, $inv): void {
                    // Again once everything is held: a job taken away while this waited counts (the Codex checks r1 LOW 1, r2 MEDIUM 4).
                    $this->authorise($caller);
                    $now = Clock::db(($this->clock)());
                    $db->exec("UPDATE carrier_invoice SET status = 'undone', ended_by = ?, ended_actor = ?, ended_at = ? WHERE id = ? AND status = 'live'",
                        [$caller->staffUserId, $caller->actor, $now, (int) $inv['id']]);
                    Audit::write($db, $caller, 'delivery_bill.undo', 'carrier_invoice', (string) $inv['id'], null, ['carrier' => (string) $inv['carrier'],
                        'account' => (string) $inv['account'], 'invoice' => (string) $inv['invoice_no'], 'net_pence' => (int) $inv['net_pence']]);
                    DeliveryEstimateRevision::bump($db, 'dpd_bill.undo'); // the estimate's must-match revision, in this write (DE18)
                }];
            });
        });
    }

    /**
     * Every line of a live bill not matched or ambiguous tried again (DL10): after each upload and nightly (bin/match_delivery_bills.php).
     *
     * @return int the lines whose state changed
     */
    public function rematch(Caller $caller): int
    {
        $this->authorise($caller); // a server job, or a person holding delivery.upload; never a store (Codex r1 LOW 1)
        return $this->locked(fn (): int => $this->rematchAll($caller));
    }

    /**
     * The delivery lock (one bill write at a time) for another bills service (RoyalMailBills, 0078: DL64): the same lock, the same wait.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    public function inLock(\Closure $fn): mixed
    {
        return $this->locked($fn);
    }

    /**
     * One guarded delivery write (DL13, DL37, DL41) for another bills service (RoyalMailBills, 0078: DL64): its plan's facts are counted on the
     * profit days exactly as DPD's lines (state matched: on an order; not_matched: a shop's "not on an order" on its date, in inv_ch). A fact
     * may name the figure it counts in (`field`: PayPal's fee_cost and fee_other, 0080: docs/decisions.md PPF7; the carriers' by default).
     *
     * $hold: how long its order guards may be held (GuardHold; DL92): the standard hold (DL41) unless the Royal Mail tool gives a long one
     * (GuardHold::long(), which only Caller::system(GuardHold::JOB) can make; RoyalMailBills checks it is that caller's).
     *
     * @template T
     * @param \Closure(Db): array{before: list<array<string, mixed>>, after: list<array<string, mixed>>, verify?: \Closure(Db): bool, versions?: array<string, string>,
     *   write: \Closure(Db): T} $plan versions: owner key => the snapshot the plan read the order at (orderVersions())
     * @return T
     */
    public function guardedWrite(\Closure $plan, ?GuardHold $hold = null): mixed
    {
        return $this->guarded($plan, $hold);
    }

    /**
     * How long the last guarded write of this service that committed held its order guards, from its first guard to its commit (they are let
     * go right after), in seconds; null before the first (DL92: bin/rm_bill.php prints it, so a long hold's real length is known).
     */
    public function lastHeldSec(): ?float
    {
        return $this->lastHeldSec;
    }

    /** Only a person holding delivery.upload (the Delivery bills job) or a server job, never admin (DL31): for RoyalMailBills (DL64). */
    public function authoriseWrite(Caller $caller): void
    {
        $this->authorise($caller);
    }

    /**
     * Whether a label of $shop on $day is before CW start (DL10, DL30): the day on or before the shop's start day (none yet: always), or its
     * reference an order number below the shop's first order in CW. For RoyalMailBills (DL58).
     *
     * @param array{0: ?int, 1: int, 2: int}|null $first the shop's first order, read once (pass the same variable for one shop)
     * @param array{0: ?string}|null $start the shop's start day, read once the same way (null: not read yet; a plan of thousands of labels never
     *   reads it per label: the lead's final review of round 11, M2)
     */
    public static function beforeStart(Db $db, int $shop, string $day, ?string $ref, ?array &$first, ?array &$start = null): bool
    {
        $start ??= [self::startDay($db, $shop)];
        return $start[0] === null || $day <= $start[0] || self::beforeFirstOrder($db, $shop, $ref, $first);
    }

    /**
     * The re-match after an upload or a replacement, in its own transaction: the bill is stored whatever happens to it (an order of another bill
     * held elsewhere: the nightly run does it), and the caller is told (Codex r1 MEDIUM 5).
     *
     * @return array{rematched: ?int, rematch_error: ?string}
     */
    private function rematchAfter(Caller $caller): array
    {
        try {
            return ['rematched' => $this->rematchAll($caller), 'rematch_error' => null];
        } catch (CwException | \PDOException $e) {
            // A refusal or a database error (the Codex checks r2 MEDIUM 4, r3 LOW): the bill is stored all the same; a wait that ran out is said
            // busy, any other database error by its code (never its text: it may quote a value).
            $code = $e instanceof \PDOException ? Db::driverCode($e) : null;
            return ['rematched' => null, 'rematch_error' => match (true) {
                $e instanceof CwException => $e->getMessage(),
                in_array($code, [1205, 1213, 3572], true) => 'the other bills\' lines could not be tried again just now (an order of theirs was busy): the nightly run does it',
                default => 'the other bills\' lines could not be tried again (database error ' . ($code ?? 'unknown') . '): tell the CW team',
            }];
        }
    }

    /**
     * What an upload of the file would store, nothing written (bin/delivery_bill.php without --upload; the tests): the bill's top, the shop
     * the account bills, the live bill of the same key if any, and per state its lines and pence. Never a line's content.
     *
     * @return array{carrier: string, account: string, invoice_no: string, period_from: string, period_to: string, net: int, vat: int, gross: int,
     *   lines: int, sha256: string, shop: int, live_id: ?int, same_file: bool, states: array<string, array{lines: int, pence: int}>}
     */
    public function preview(string $carrier, string $bytes, ?int $shop = null): array
    {
        $bill = self::read($carrier, $bytes, $this->settings->vatBp());
        $hits = self::parcels($this->db, $bill['lines']);
        $channel = self::accountShop($this->db, (string) $bill['carrier'], (string) $bill['account'], self::votes(self::onParcels($bill['lines'], $hits)), $shop);
        $match = self::decide($this->db, $bill['lines'], $hits, $channel, self::startDay($this->db, $channel));
        $states = array_fill_keys(self::STATES, ['lines' => 0, 'pence' => 0]);
        foreach ($bill['lines'] as $i => $l) {
            $states[$match[$i]['state']]['lines']++;
            $states[$match[$i]['state']]['pence'] += (int) $l['cost'];
        }
        $live = $this->db->one('SELECT id, file_sha256 FROM carrier_invoice WHERE live_key = ?', [self::key($bill)]);
        return ['carrier' => (string) $bill['carrier'], 'account' => (string) $bill['account'], 'invoice_no' => (string) $bill['invoice_no'],
            'period_from' => (string) $bill['period_from'], 'period_to' => (string) $bill['period_to'], 'net' => (int) $bill['net'], 'vat' => (int) $bill['vat'],
            'gross' => (int) $bill['gross'], 'lines' => count($bill['lines']), 'sha256' => (string) $bill['sha256'], 'shop' => $channel,
            'live_id' => $live === null ? null : (int) $live['id'], 'same_file' => $live !== null && $live['file_sha256'] === $bill['sha256'], 'states' => $states];
    }

    // ---- reading -------------------------------------------------------------------------------------------------------------------

    /**
     * The order's own delivery cost: its live matched and collection lines (pence ex VAT, credits included). OrderSnapshots::apply counts
     * it on the order's day; ProfitDays::compute() works it out the same way.
     */
    public static function orderCost(Db $db, int $channelId, string $ref): int
    {
        // DPD's lines on the order, and the pooled bills' (Royal Mail's) live allocations on it (0078, DL63: one source for the order's cost,
        // the day figures and the rebuild).
        return (int) $db->value("SELECT COALESCE(SUM(l.cost), 0) FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' "
            . "WHERE l.channel_id = ? AND l.order_ref = ? AND l.match_state IN ('matched', 'collection')", [$channelId, $ref])
            + (int) $db->value("SELECT COALESCE(SUM(a.pence), 0) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
            . "WHERE a.channel_id = ? AND a.order_ref = ? AND a.dest = 'order' AND a.ended_at IS NULL", [$channelId, $ref]);
    }

    /**
     * A store's day of delivery figures from scratch (ProfitDays::compute): delivery_cost by order (the live lines on the day's paid orders)
     * and delivery_other (the live lines on no order dated that day, of the bills of the accounts the store's shop is billed on).
     *
     * @return array{orders: array<string, int>, other: int, other_lines: int} orders: lower-case order ref => pence
     */
    public static function dayFigures(Db $db, int $channelId, string $day): array
    {
        $orders = [];
        foreach ($db->all("SELECT o.order_ref, SUM(l.cost) AS c FROM sale_order o JOIN carrier_invoice_line l ON l.channel_id = o.channel_id AND l.order_ref = o.order_ref "
            . "AND l.match_state IN ('matched', 'collection') JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' WHERE o.day = ? AND o.channel_id = ? "
            . 'GROUP BY o.order_ref', [$day, $channelId]) as $r) {
            $orders[strtolower((string) $r['order_ref'])] = (int) $r['c'];
        }
        $o = $db->one("SELECT COALESCE(SUM(l.cost), 0) AS c, COUNT(*) AS n FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' "
            . "AND i.channel_id = ? WHERE l.match_state IN ('not_matched', 'ambiguous') AND l.line_date = ?", [$channelId, $day]) ?? [];
        // The pooled bills' (Royal Mail's) live allocations (0078, DL63): on the day's paid orders, and a shop's "not on an order" in the
        // ALLOCATION's shop (an account serves several shops: its bill's shop is only its main one), on its service day.
        foreach ($db->all("SELECT o.order_ref, SUM(a.pence) AS c FROM sale_order o JOIN carrier_allocation a ON a.channel_id = o.channel_id AND a.order_ref = o.order_ref "
            . "AND a.dest = 'order' AND a.ended_at IS NULL JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' WHERE o.day = ? AND o.channel_id = ? "
            . 'GROUP BY o.order_ref', [$day, $channelId]) as $r) {
            $orders[strtolower((string) $r['order_ref'])] = ($orders[strtolower((string) $r['order_ref'])] ?? 0) + (int) $r['c'];
        }
        $a = $db->one("SELECT COALESCE(SUM(a.pence), 0) AS c, COUNT(*) AS n FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
            . "WHERE a.dest = 'shop' AND a.day = ? AND a.channel_id = ? AND a.ended_at IS NULL", [$day, $channelId]) ?? [];
        return ['orders' => $orders, 'other' => (int) ($o['c'] ?? 0) + (int) ($a['c'] ?? 0), 'other_lines' => (int) ($o['n'] ?? 0) + (int) ($a['n'] ?? 0)];
    }

    // ---- the work ------------------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> the bill read from its file */
    private static function read(string $carrier, string $bytes, int $vatBp): array
    {
        if (!in_array($carrier, self::CARRIERS, true)) {
            throw new CwException('bad_carrier', 'CW reads DPD bills only in this version', 422, ['field' => 'carrier']);
        }
        return DpdInvoiceFile::parse($bytes, $vatBp);
    }

    /** @param array<string, mixed> $bill */
    private static function key(array $bill): string
    {
        return $bill['carrier'] . ':' . $bill['account'] . ':' . $bill['invoice_no'];
    }

    /**
     * The new bill and its lines stored, matched, counted (and $old superseded): one guarded transaction.
     *
     * @param array<string, mixed> $bill
     * @param array<string, mixed>|null $old the live bill a corrected file replaces
     */
    /** @return array{0: int, 1: string} the bill's id and its upload time, as the write stored them */
    private function store(Caller $caller, array $bill, ?int $shop, ?array $old): array
    {
        return $this->guarded(function (Db $db) use ($caller, $bill, $shop, $old): array {
            $lines = $bill['lines'];
            $hits = self::parcels($db, $lines);
            $channel = $old !== null ? (int) $old['channel_id']
                : self::accountShop($db, (string) $bill['carrier'], (string) $bill['account'], self::votes(self::onParcels($lines, $hits)), $shop);
            $start = self::startDay($db, $channel);
            $match = self::decide($db, $lines, $hits, $channel, $start);
            $after = [];
            foreach ($lines as $i => $l) {
                $after[] = ['live' => true, 'state' => $match[$i]['state'], 'ch' => $match[$i]['channel_id'], 'ref' => $match[$i]['order_ref'], 'inv_ch' => $channel,
                    'date' => $l['line_date'], 'cost' => (int) $l['cost']];
            }
            $before = $old === null ? [] : self::facts($db, [(int) $old['id']], true);
            // The decisions taken again once the orders they are on are held (their day rows, or their snapshot guard when not paid): a parcel
            // removed, or another one of the number stored, while this waited means the plan is old (Codex r1 HIGH 3).
            $verify = static fn (Db $db): bool => self::decide($db, $lines, self::parcels($db, $lines), $channel, $start) === $match;
            return ['before' => $before, 'after' => $after, 'verify' => $verify, 'write' => function (Db $db) use ($caller, $bill, $channel, $match, $old): array {
                $this->authorise($caller); // again once everything is held (the Codex checks r1 LOW 1, r2 MEDIUM 4)
                $now = Clock::db(($this->clock)());
                if ($old !== null) {
                    // The old bill first: its key is free for the new one (one live bill per key, uq_carrier_invoice_live).
                    $db->exec("UPDATE carrier_invoice SET status = 'superseded', ended_by = ?, ended_actor = ?, ended_at = ? WHERE id = ? AND status = 'live'",
                        [$caller->staffUserId, $caller->actor, $now, (int) $old['id']]);
                }
                try {
                    $id = $db->insert('INSERT INTO carrier_invoice (carrier, account, invoice_no, invoice_date, period_from, period_to, channel_id, net_pence, vat_pence, '
                        . 'gross_pence, line_count, file_sha256, status, supersedes_id, uploaded_by, uploaded_actor, uploaded_at) '
                        . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'live', ?, ?, ?, ?)",
                        [$bill['carrier'], $bill['account'], $bill['invoice_no'], $bill['invoice_date'], $bill['period_from'], $bill['period_to'], $channel, $bill['net'],
                            $bill['vat'], $bill['gross'], count($bill['lines']), $bill['sha256'], $old === null ? null : (int) $old['id'], $caller->staffUserId,
                            $caller->actor, $now]);
                } catch (\PDOException $e) {
                    if (Db::driverCode($e) === 1062) {
                        throw new CwException('already_uploaded', "DPD bill {$bill['invoice_no']} was uploaded meanwhile: nothing was saved.", 409);
                    }
                    throw $e;
                }
                $cols = ['invoice_id', 'line_no', 'line_date', 'consignment', 'parcel_no', 'header_parcel', 'product_code', 'product', 'service_code', 'service', 'weight',
                    'items', 'senders_ref', 'vat_code', 'marks', 'money', 'cost', 'match_state', 'channel_id', 'order_ref', 'parcel_ref', 'candidates', 'matched_at'];
                foreach (array_chunk($bill['lines'], 200, true) as $chunk) {
                    $params = [];
                    foreach ($chunk as $i => $l) {
                        $m = $match[$i];
                        array_push($params, $id, $l['line_no'], $l['line_date'], $l['consignment'], $l['parcel_no'], $l['header_parcel'], $l['product_code'], $l['product'],
                            $l['service_code'], $l['service'], $l['weight'], $l['items'], $l['senders_ref'], $l['vat_code'], $l['marks'],
                            json_encode((object) $l['money'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), $l['cost'], $m['state'], $m['channel_id'], $m['order_ref'],
                            $m['parcel_ref'], $m['candidates'], in_array($m['state'], self::ON_ORDER, true) ? $now : null);
                    }
                    $db->exec('INSERT INTO carrier_invoice_line (' . implode(', ', $cols) . ') VALUES '
                        . implode(', ', array_fill(0, count($chunk), '(' . implode(', ', array_fill(0, count($cols), '?')) . ')')), $params);
                }
                $counts = array_count_values(array_column($match, 'state'));
                Audit::write($db, $caller, $old === null ? 'delivery_bill.upload' : 'delivery_bill.replace', 'carrier_invoice', (string) $id, null, [
                    'carrier' => $bill['carrier'], 'account' => $bill['account'], 'invoice' => $bill['invoice_no'], 'lines' => count($bill['lines']),
                    'net_pence' => $bill['net'], 'sha256' => $bill['sha256'], 'states' => $counts] + ($old === null ? [] : ['replaces' => (int) $old['id']]));
                DeliveryEstimateRevision::bump($db, $old === null ? 'dpd_bill.store' : 'dpd_bill.replace'); // DE18
                return [$id, $now];
            }];
        });
    }

    /** Every line of a live bill still not matched, ambiguous, or before CW start by its Senders Ref (DL32), tried again (inside the delivery lock). */
    private function rematchAll(Caller $caller): int
    {
        return $this->guarded(function (Db $db) use ($caller): array {
            // ... and every line before CW start only by its Senders Ref (dated after the shop's start: DL30): its order, its parcel or a lower first
            // order reaching CW later moves it (the final review, astra item 2, Fable L1; DL32).
            $starts = [];
            $rows = array_values(array_filter($db->all("SELECT l.invoice_id, l.line_no, l.line_date, l.consignment, l.parcel_no, l.senders_ref, l.money, l.cost, "
                . "l.match_state, l.candidates, i.channel_id AS inv_ch FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' "
                . "WHERE l.match_state IN ('not_matched', 'ambiguous') OR (l.match_state = 'before_start' AND l.senders_ref IS NOT NULL) ORDER BY l.invoice_id, l.line_no"),
                static function (array $r) use ($db, &$starts): bool {
                    if ($r['match_state'] !== 'before_start') {
                        return true;
                    }
                    $ch = (int) $r['inv_ch'];
                    $starts[$ch] ??= [self::startDay($db, $ch)];
                    return $starts[$ch][0] !== null && (string) $r['line_date'] > $starts[$ch][0];
                }));
            if ($rows === []) {
                return ['before' => [], 'after' => [], 'write' => static fn (): int => 0];
            }
            $lines = array_map(static fn (array $r): array => ['line_date' => (string) $r['line_date'], 'consignment' => $r['consignment'], 'parcel_no' => $r['parcel_no'],
                'senders_ref' => $r['senders_ref'], 'collection' => array_key_exists(DpdInvoiceFile::COLLECTION, (array) json_decode((string) $r['money'], true))], $rows);
            $hits = self::parcels($db, $lines);
            $byShop = [];
            foreach ($rows as $i => $r) {
                $byShop[(int) $r['inv_ch']][$i] = $lines[$i];
            }
            $decideAll = static function (Db $db, array $hits) use ($byShop): array {
                $match = [];
                foreach ($byShop as $ch => $set) {
                    $match += self::decide($db, $set, $hits, $ch, self::startDay($db, $ch));
                }
                ksort($match);
                return $match;
            };
            $match = $decideAll($db, $hits);
            $before = [];
            $after = [];
            $changed = [];
            foreach ($rows as $i => $r) {
                $m = $match[$i];
                if ($m['state'] === $r['match_state'] && (int) $m['candidates'] === (int) $r['candidates']) {
                    continue; // as it was
                }
                $was = ['live' => true, 'state' => (string) $r['match_state'], 'ch' => null, 'ref' => null, 'inv_ch' => (int) $r['inv_ch'], 'date' => (string) $r['line_date'],
                    'cost' => (int) $r['cost']];
                if ($m['state'] === 'ambiguous' && $r['match_state'] === 'ambiguous') {
                    $changed[] = [$r, $m]; // the count of parcels that fit changed: no figure moves
                    continue;
                }
                $before[] = $was;
                $after[] = ['live' => true, 'state' => $m['state'], 'ch' => $m['channel_id'], 'ref' => $m['order_ref'], 'inv_ch' => (int) $r['inv_ch'],
                    'date' => (string) $r['line_date'], 'cost' => (int) $r['cost']];
                $changed[] = [$r, $m];
            }
            $verify = static fn (Db $db): bool => $decideAll($db, self::parcels($db, $lines)) === $match;
            return ['before' => $before, 'after' => $after, 'verify' => $verify, 'write' => function (Db $db) use ($caller, $changed): int {
                $this->authorise($caller); // again once everything is held (the Codex check r2, MEDIUM 4)
                $now = Clock::db(($this->clock)());
                $n = 0;
                $states = [];
                foreach ($changed as [$r, $m]) {
                    // Only from the state it was read in (never a line already on a parcel or an order); one that changed meanwhile is a plan gone old.
                    $done = $db->exec('UPDATE carrier_invoice_line SET match_state = ?, channel_id = ?, order_ref = ?, parcel_ref = ?, candidates = ?, matched_at = ? '
                        . "WHERE invoice_id = ? AND line_no = ? AND match_state = ? AND match_state IN ('not_matched', 'ambiguous', 'before_start')", [$m['state'],
                            $m['channel_id'], $m['order_ref'], $m['parcel_ref'], $m['candidates'], in_array($m['state'], self::ON_ORDER, true) ? $now : null,
                            (int) $r['invoice_id'], (int) $r['line_no'], (string) $r['match_state']]);
                    if ($done !== 1) {
                        throw new CwException(self::RETRY, 'a line changed while it was tried again', 409);
                    }
                    $n += $done;
                    if ($m['state'] !== $r['match_state']) {
                        $states[$r['match_state'] . '>' . $m['state']] = ($states[$r['match_state'] . '>' . $m['state']] ?? 0) + 1;
                    }
                }
                if ($states !== []) {
                    Audit::write($db, $caller, 'delivery_bill.rematch', 'carrier_invoice', null, null, ['changed' => $states]);
                }
                if ($n > 0) {
                    DeliveryEstimateRevision::bump($db, 'dpd_bill.rematch'); // lines matched again, in this write (DE18)
                }
                return array_sum($states);
            }];
        });
    }

    /**
     * The CW parcels of DPD whose tracking number is a line's consignment (not removed, with a label time).
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, list<array{channel_id: int, order_ref: string, parcel_ref: string, label_day: string}>> tracking number => parcels
     */
    private static function parcels(Db $db, array $lines): array
    {
        $keys = [];
        foreach ($lines as $l) {
            // The consignment only, as the lead decided (decision 4; Codex r1 MEDIUM 3): DPD's parcel number is kept for the page.
            $k = $l['consignment'] ?? null;
            if ($k !== null && $k !== '') {
                $keys[(string) $k] = true;
            }
        }
        $out = [];
        foreach (array_chunk(array_map('strval', array_keys($keys)), 500) as $chunk) {
            foreach ($db->all('SELECT channel_id, order_ref, parcel_ref, tracking_no, carrier, label_at FROM sale_parcel WHERE tracking_no IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ') AND removed_at IS NULL AND label_at IS NOT NULL', $chunk) as $p) {
                if (!in_array(strtolower((string) $p['carrier']), self::DPD_PARCELS, true)) {
                    continue;
                }
                $out[(string) $p['tracking_no']][] = ['channel_id' => (int) $p['channel_id'], 'order_ref' => (string) $p['order_ref'],
                    'parcel_ref' => (string) $p['parcel_ref'], 'label_day' => ReportRefresh::ukDay((string) $p['label_at'])];
            }
        }
        return $out;
    }

    /**
     * Each line's state (DL7-DL10) in the order: one parcel in the window, a collection on one order of the account's shop, before the
     * shop's start, not matched.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, list<array<string, mixed>>> $hits parcels()
     * @return array<int, array{state: string, channel_id: ?int, order_ref: ?string, parcel_ref: ?string, candidates: int}> by the lines' keys
     */
    private static function decide(Db $db, array $lines, array $hits, int $shop, ?string $startDay): array
    {
        $out = self::onParcels($lines, $hits);
        $refs = [];
        foreach ($lines as $i => $l) {
            if (!isset($out[$i]) && ($l['collection'] ?? false) === true && ($l['senders_ref'] ?? null) !== null) {
                $refs[self::orderNumber((string) $l['senders_ref'])] = true;
            }
        }
        $orders = [];
        foreach (array_chunk(array_map('strval', array_keys($refs)), 500) as $chunk) {
            foreach ($db->all('SELECT order_ref, order_no FROM sale_order WHERE channel_id = ? AND order_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                [$shop, ...$chunk]) as $o) {
                $orders[(string) $o['order_no']][] = (string) $o['order_ref'];
            }
        }
        $first = null;
        foreach ($lines as $i => $l) {
            if (isset($out[$i])) {
                continue;
            }
            $found = ($l['collection'] ?? false) === true && ($l['senders_ref'] ?? null) !== null ? ($orders[self::orderNumber((string) $l['senders_ref'])] ?? []) : [];
            if (count($found) === 1) {
                $out[$i] = ['state' => 'collection', 'channel_id' => $shop, 'order_ref' => $found[0], 'parcel_ref' => null, 'candidates' => 0];
            } elseif (count($found) > 1) {
                $out[$i] = self::none('ambiguous', min(255, count($found)));
            } elseif ($startDay === null || (string) $l['line_date'] <= $startDay) {
                $out[$i] = self::none('before_start');
            } elseif (self::beforeFirstOrder($db, $shop, $l['senders_ref'] ?? null, $first)) {
                // The owner, 23 Nov 2026 ("Yes, before CW"; DL30): an order older than the shop's first one in CW, whatever the line's date.
                $out[$i] = self::none('before_start');
            } else {
                $out[$i] = self::none('not_matched');
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Whether a Senders Ref is an order number BELOW the shop's first order known to CW (the owner, 23 Nov 2026, DL30): digits only (a ref
     * that is not digits, or none, is never), compared as numbers with the lowest order number CW holds for the shop (sale_order.order_no,
     * read from CW once per decision and kept in $first; no order yet: never).
     *
     * @param array{0: ?int, 1: int, 2: int}|null $first the shop's first order number and its order numbers' shortest and longest length, read once
     */
    private static function beforeFirstOrder(Db $db, int $shop, mixed $ref, ?array &$first): bool
    {
        if (!is_string($ref) || preg_match('/^[0-9]{1,9}$/D', $ref) !== 1) {
            return false;
        }
        if ($first === null) {
            // The shop's order numbers that are digits only (anything else is never one: Fable L2): the lowest, and their shortest and longest.
            $r = $db->one("SELECT MIN(CAST(order_no AS UNSIGNED)) AS lo, MIN(CHAR_LENGTH(order_no)) AS short, MAX(CHAR_LENGTH(order_no)) AS long_ FROM sale_order "
                . "WHERE channel_id = ? AND REGEXP_LIKE(order_no, '^[1-9][0-9]{0,9}$', 'c')", [$shop]) ?? [];
            $first = [($r['lo'] ?? null) === null ? null : (int) $r['lo'], (int) ($r['short'] ?? 0), (int) ($r['long_'] ?? 0)];
        }
        // A reference of another length than the shop's own order numbers (a short code, another shop's number) is never one of its older
        // orders (the final review, Fable L1; DL32).
        $no = self::orderNumber($ref);
        return $first[0] !== null && strlen($no) >= $first[1] && strlen($no) <= $first[2] && (int) $no < $first[0];
    }

    /** A Senders Ref as the order number it is: digits with the zeros before them taken off ("001056" is order 1056; the final review, astra item 6). */
    public static function orderNumber(string $ref): string
    {
        $t = ltrim($ref, '0');
        return $t === '' ? '0' : $t;
    }

    /**
     * The lines whose consignment is the tracking number of a DPD parcel of CW in the window (DL7): matched to the one parcel, ambiguous with
     * two or more; the others are not in the result. Needs no shop.
     *
     * @param array<int, array<string, mixed>> $lines
     * @param array<string, list<array<string, mixed>>> $hits parcels()
     * @return array<int, array{state: string, channel_id: ?int, order_ref: ?string, parcel_ref: ?string, candidates: int}>
     */
    private static function onParcels(array $lines, array $hits): array
    {
        $out = [];
        foreach ($lines as $i => $l) {
            $fit = [];
            $k = $l['consignment'] ?? null;
            foreach ($k === null ? [] : ($hits[(string) $k] ?? []) as $p) {
                $gap = self::daysBetween((string) $p['label_day'], (string) $l['line_date']);
                if ($gap >= -self::WINDOW_AFTER && $gap <= self::WINDOW_BEFORE) {
                    $fit[strtolower($p['channel_id'] . '|' . $p['order_ref'] . '|' . $p['parcel_ref'])] = $p;
                }
            }
            if (count($fit) === 1) {
                $p = array_values($fit)[0];
                $out[$i] = ['state' => 'matched', 'channel_id' => (int) $p['channel_id'], 'order_ref' => (string) $p['order_ref'], 'parcel_ref' => (string) $p['parcel_ref'],
                    'candidates' => 0];
            } elseif (count($fit) > 1) {
                $out[$i] = self::none('ambiguous', min(255, count($fit)));
            }
        }
        return $out;
    }

    /**
     * The shops the lines matched to ONE parcel in the window are parcels of, with how many (the only evidence of an account's shop: a number
     * used again by another shop months ago is not in the window, Codex r1 HIGH 2).
     *
     * @param array<int, array<string, mixed>> $matched onParcels()
     * @return array<int, int> shop => lines
     */
    private static function votes(array $matched): array
    {
        $out = [];
        foreach ($matched as $m) {
            if ($m['state'] === 'matched') {
                $out[(int) $m['channel_id']] = ($out[(int) $m['channel_id']] ?? 0) + 1;
            }
        }
        return $out;
    }

    /** @return array{state: string, channel_id: null, order_ref: null, parcel_ref: null, candidates: int} */
    private static function none(string $state, int $candidates = 0): array
    {
        return ['state' => $state, 'channel_id' => null, 'order_ref' => null, 'parcel_ref' => null, 'candidates' => $candidates];
    }

    /** Whole days from $from to $to (Y-m-d; negative when $to is before $from). */
    public static function daysBetween(string $from, string $to): int
    {
        $a = new \DateTimeImmutable($from . ' 00:00:00', Clock::utc());
        $b = new \DateTimeImmutable($to . ' 00:00:00', Clock::utc());
        return (int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
    }

    /**
     * The shop an account bills (DL8): the one the lead confirmed (ACCOUNTS), else the one its earlier bills name (live or replaced: an undone
     * bill is no evidence); for an account new to
     * CW, the shop most of the file's lines matched to one parcel in the window are parcels of (a shop chosen on the form must agree; two shops
     * as many: the shop must be chosen); none: the shop chosen on the form; none chosen: refused.
     *
     * @param array<int, int> $votes votes()
     */
    private static function accountShop(Db $db, string $carrier, string $account, array $votes, ?int $choice): int
    {
        if ($choice !== null && $db->value('SELECT id FROM channel WHERE id = ?', [$choice]) === null) {
            throw new CwException('bad_shop', 'there is no such shop', 422, ['field' => 'shop']);
        }
        // CW-1145 (HY7): an orders_only shop (Hayati Vapes) has no orders in CW's profit: no carrier account bills it
        \CW\ChannelKind::refuse($db, $choice, 'the shop a delivery bill\'s account bills');
        $name = static fn (int $id): string => (string) ($db->value('SELECT name FROM channel WHERE id = ?', [$id]) ?? $id);
        $confirmed = isset(self::ACCOUNTS[$carrier][$account]) ? $db->value('SELECT id FROM channel WHERE code = ?', [self::ACCOUNTS[$carrier][$account]]) : null;
        $known = $confirmed ?? $db->value("SELECT channel_id FROM carrier_invoice WHERE carrier = ? AND account = ? AND status <> 'undone' ORDER BY id DESC LIMIT 1",
            [$carrier, $account]);
        if ($known !== null) {
            if ($choice !== null && $choice !== (int) $known) {
                throw new CwException('account_shop', sprintf('DPD account %s bills %s in CW: leave the shop empty, or choose %s. Nothing was saved.',
                    $account, $name((int) $known), $name((int) $known)), 422, ['field' => 'shop']);
            }
            return (int) $known;
        }
        if ($votes !== []) {
            arsort($votes);
            $top = (int) array_key_first($votes);
            if (count($votes) > 1 && array_values($votes)[0] === array_values($votes)[1] && $choice === null) {
                throw new CwException('account_shop_unknown', sprintf('DPD account %s is new to CW and the parcels on this bill are as many one shop\'s as another\'s: '
                    . 'choose the shop the account bills and upload the file again. Nothing was saved.', $account), 422, ['field' => 'shop']);
            }
            // A tie is broken by the person's choice only when the shop chosen is one of the tied (the final review, astra item 7; DL36).
            if (count($votes) > 1 && array_values($votes)[0] === array_values($votes)[1] && $choice !== null && ($votes[$choice] ?? 0) === array_values($votes)[0]) {
                return (int) $choice;
            }
            if ($choice !== null && $choice !== $top) {
                throw new CwException('account_shop', sprintf('the parcels on this bill are %s\'s in CW, not %s\'s: choose %s or leave the shop empty. Nothing was saved.',
                    $name($top), $name($choice), $name($top)), 422, ['field' => 'shop']);
            }
            return $top;
        }
        if ($choice !== null) {
            return $choice;
        }
        throw new CwException('account_shop_unknown', sprintf('DPD account %s is new to CW and none of the parcels on this bill are CW\'s: choose the shop the account '
            . 'bills and upload the file again. Nothing was saved.', $account), 422, ['field' => 'shop']);
    }

    /**
     * The UK day of the shop's first reservation in CW (OrderSnapshots::firstReservation); null: none yet (every line is before it). CW-1230 (MC4,
     * MC9): a money channel's start is its money switch's day (its orders are in CW from that day, whatever its first reservation).
     */
    public static function startDay(Db $db, int $channelId): ?string
    {
        $money = \CW\ChannelKind::moneyFrom($db, $channelId);
        if ($money !== null) {
            return $money;
        }
        $first = OrderSnapshots::firstReservation($db, $channelId);
        return $first === null ? null : ReportRefresh::ukDay($first);
    }

    /**
     * The lines of these bills as facts for the day figures: whether they count, their state, the order they are on, the shop of the bill
     * and their date and cost.
     *
     * @param list<int> $ids
     * @return list<array{live: bool, state: string, ch: ?int, ref: ?string, inv_ch: int, date: string, cost: int}>
     */
    private static function facts(Db $db, array $ids, bool $live): array
    {
        $out = [];
        foreach ($db->all('SELECT l.match_state, l.channel_id, l.order_ref, l.line_date, l.cost, i.channel_id AS inv_ch FROM carrier_invoice_line l '
            . 'JOIN carrier_invoice i ON i.id = l.invoice_id WHERE l.invoice_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
            $out[] = ['live' => $live, 'state' => (string) $r['match_state'], 'ch' => $r['channel_id'] === null ? null : (int) $r['channel_id'],
                'ref' => $r['order_ref'] === null ? null : (string) $r['order_ref'], 'inv_ch' => (int) $r['inv_ch'], 'date' => (string) $r['line_date'],
                'cost' => (int) $r['cost']];
        }
        return $out;
    }

    /**
     * One delivery write (DL13): $plan reads what it changes ({before, after, verify?, write}: the facts of the lines as they count now and as
     * they will count, a check of its decisions, and the writes). Then, in this order (the order every snapshot takes them: its guards, then its
     * day rows, then its rows): the snapshot guard (OrderSnapshots::lockName) of EVERY order a line is on, in name order, so none of them, and
     * no re-send whose first order it is, is stored meanwhile (the Codex checks r1 HIGH 3 / MEDIUM 4 and r2 MEDIUM 2: no snapshot can then hold
     * a row of these orders that this write's foreign keys need); the day rows both sets count on, in key order (ProfitDays::guard); the
     * orders' days read again, and the plan's decisions taken again ($verify): when one changed since the plan read it, or the database chose
     * this write in a deadlock, the transaction is rolled back, every guard let go, and it is tried again (TRIES times). Else the writes, the
     * day figures by the difference, and the day rows left with nothing to show removed. The caller holds the delivery lock.
     *
     * The hold (DL41) is GuardHold::standard() unless $hold is given (the Royal Mail tool's long hold, DL92: ONE deadline holdSec after the first
     * guard attempt for all its tries; no statement of it starts after that, and one running then is not cut short: the guards are let go when it
     * ends); nothing else changes.
     *
     * @template T
     * @param \Closure(Db): array{before: list<array<string, mixed>>, after: list<array<string, mixed>>, verify?: \Closure(Db): bool, write: \Closure(Db): T} $plan
     * @return T
     */
    private function guarded(\Closure $plan, ?GuardHold $hold = null): mixed
    {
        $hold ??= GuardHold::standard();
        $since = microtime(true);
        // One deadline for the whole write, row waits included (the astra re-check of a33d184, item 8; DL41): a row held elsewhere is waited for
        // HOLD_WAIT_SEC at most (then every guard let go, tried again within GUARD_BUDGET_SEC, then busy).
        $rowWait = $this->db->value('SELECT @@SESSION.innodb_lock_wait_timeout');
        $this->db->exec('SET SESSION innodb_lock_wait_timeout = ' . min((int) $rowWait, self::HOLD_WAIT_SEC));
        $reset = function () use ($rowWait): void {
            try {
                $this->db->exec('SET SESSION innodb_lock_wait_timeout = ' . (int) $rowWait);
            } catch (\Throwable) {
                // the session's wait put back is never the write's result: a write that committed stands, a refusal stays what it was (a lost
                // connection has no session to put back: the Codex check r4, r3 8 PARTLY; DL80)
            }
        };
        try {
            $r = $this->attempts($plan, $since, $hold);
        } catch (\Throwable $e) {
            $reset();
            throw $e;
        }
        $reset();
        return $r;
    }

    /**
     * guarded()'s tries.
     *
     * @template T
     * @param \Closure(Db): array<string, mixed> $plan
     * @return T
     */
    private function attempts(\Closure $plan, float $since, GuardHold $hold): mixed
    {
        // The plan is made fresh on the first try and after it was found old (RETRY); a try given up only because a guard or a row was busy
        // (or no time was left while they were held) passes $fresh = false, so a plan that keeps what it made (RoyalMailBills: a week's plan
        // takes seconds) is not made again: nothing it read can have changed under the bills' lock but the orders, and those are checked again
        // under the guards (their days, their snapshots, verify) whatever the plan. The budget counts from the first guard taken, so a long plan
        // never leaves a busy guard no second try (the final review, H1; DL90). A plan that takes one argument (DPD's) is made every try as before.
        $fresh = true;
        $guardsFrom = null;
        $holdSec = $hold->holdSec;
        // A long hold (DL92; the final Astra review, Medium): ONE absolute deadline, holdSec after the write's FIRST guard attempt, for every try
        // after it (a busy guard's, a row's, a plan made again: never a new window); each try's statements start only before it.
        $deadline = null;
        $long = $hold->isLong();
        for ($try = 1; ; $try++) {
            $held = [];
            $heldFrom = null;
            try {
                $r = $this->db->transaction(static function (Db $db) use ($plan, &$held, $fresh, &$guardsFrom, &$heldFrom, $holdSec, &$deadline, $long): mixed {
                    $p = $plan($db, $fresh);
                    $facts = [...$p['before'], ...$p['after']];
                    $owners = [];
                    foreach ($facts as $f) {
                        if ($f['live'] && in_array($f['state'], self::ON_ORDER, true)) {
                            $owners[$f['ch'] . '|' . strtolower((string) $f['ref'])] = [(int) $f['ch'], (string) $f['ref']];
                        }
                    }
                    // a pooled bill's plan names orders it moves no money on but whose CW parcels decided it (RoyalMailBills: the parcels whose
                    // service left a label out, the Codex check r11 H5): guarded and checked at their snapshot like the others
                    foreach ($p['watch'] ?? [] as [$ch, $ref]) {
                        $owners[$ch . '|' . strtolower((string) $ref)] = [(int) $ch, (string) $ref];
                    }
                    ksort($owners, SORT_STRING);
                    $days = self::orderDays($db, $owners);
                    $names = [];
                    foreach ($owners as [$ch, $ref]) {
                        $names[] = OrderSnapshots::lockName($ch, $ref);
                    }
                    $names = array_values(array_unique($names));
                    sort($names, SORT_STRING);
                    // Every statement while the guards are held waits for a row only within what is left of HOLD_SEC from the moment they are taken
                    // (Db::waitsUntil: a statement with less than 1 s left is not started): any wait for another session, all of them together, stays
                    // within the 3 s a snapshot waits for its guard (the astra re-check of ccd149d, item 8; DL41). A server tool's long hold (DL92)
                    // gives its own seconds here: a snapshot of one of these orders then waits its own 3 s and is left for the next run, never lost.
                    // (a long hold: the one deadline, set at the first guard attempt and kept: no try of it gets more than what is left)
                    $until = $long ? ($deadline ??= microtime(true) + $holdSec) : microtime(true) + $holdSec;
                    return $db->waitsUntil($until, static function () use ($db, $p, $days, $owners, $names, &$held, &$guardsFrom, &$heldFrom): mixed {
                        // the retry budget counts from the FIRST guard tried (an order's, or a day row's when no order is named): the plan, the
                        // owners and their days read before it never leave a busy first guard no second try (the astra re-check of b581e70, H1)
                        $guardsFrom ??= microtime(true);
                        $heldFrom = microtime(true); // this try's own first guard (lastHeldSec(), DL92)
                        // GUARD_CHUNK guards a statement, in name order (MySQL works a select list out left to right), none waited for: one held
                        // elsewhere (a snapshot working it out: milliseconds) means every guard is let go at once and the write tried again a moment
                        // later, so this write never waits while it holds any, and its whole wait is GUARD_BUDGET_SEC at most (the Codex check r3;
                        // the final review, astra item 8; DL37): a snapshot of one of them never waits long.
                        foreach (array_chunk($names, self::GUARD_CHUNK) as $chunk) {
                            try {
                                $got = array_values((array) $db->one('SELECT ' . implode(', ', array_map(static fn (int $i): string => "GET_LOCK(?, 0) AS g{$i}",
                                    array_keys($chunk))), $chunk));
                            } catch (\Throwable $e) {
                                // Which of them it got is not known (MySQL's named-lock deadlock, 3058): every one is let go (a name not held: nothing).
                                array_push($held, ...$chunk);
                                throw $e;
                            }
                            foreach ($chunk as $i => $n) {
                                if ((int) ($got[$i] ?? 0) === 1) {
                                    $held[] = $n;
                                }
                            }
                            if (count($got) !== count($chunk) || in_array(0, array_map('intval', $got), true) || in_array(null, $got, true)) {
                                throw new CwException(self::GUARD_BUSY, 'an order of these lines is being stored right now', 409);
                            }
                        }
                        $old = self::contributions($p['before'], $days);
                        $new = self::contributions($p['after'], $days);
                        $pairs = [];
                        foreach ([...array_keys($old), ...array_keys($new)] as $k) {
                            $pairs[substr($k, 0, strrpos($k, '|'))] = true;
                        }
                        $pairs = array_keys($pairs);
                        // profit_day's key order (day, channel_id), as every snapshot takes its own store's days (ProfitDays::guard)
                        usort($pairs, static function (string $a, string $b): int {
                            [$dayA, $chA] = explode('|', $a);
                            [$dayB, $chB] = explode('|', $b);
                            return [$dayA, (int) $chA] <=> [$dayB, (int) $chB];
                        });
                        // Each day row: the one there taken without waiting (NOWAIT: held elsewhere = 3572, every guard let go and tried again); a
                        // missing one put in (another session putting in the same day: a wait within the deadline above; the astra re-check of
                        // a33d184, item 8; DL41).
                        foreach ($pairs as $pair) {
                            [$day, $ch] = explode('|', $pair);
                            if ($db->value('SELECT 1 FROM profit_day WHERE day = ? AND channel_id = ? FOR UPDATE NOWAIT', [$day, (int) $ch]) === null) {
                                ProfitDays::guard($db, (int) $ch, [$day]);
                            }
                        }
                        // The orders, read again now that what keeps them still is held: one paid meanwhile, or moved, means the plan is old; and the
                        // plan's matching taken again: a parcel removed, or a second one of a number stored, means it is old too.
                        // A pooled bill's plan names the orders it put on new labels with the snapshot each was read at (RoyalMailBills, DL68): a
                        // snapshot of one stored since (its parcels may have changed) means the plan is old, read in the same pass as the days.
                        $versions = isset($p['versions']) ? [] : null;
                        $daysNow = self::orderDays($db, $owners, $versions);
                        if ($daysNow !== $days || ($versions !== null && array_intersect_key($versions, $p['versions']) != $p['versions'])) {
                            throw new CwException(self::RETRY, 'an order of these lines changed while they were saved: tried again', 409);
                        }
                        // the estimate's revision (DE18) moved at the very END of this transaction, after the days and the verify (astra Low)
                        return DeliveryEstimateRevision::heldUntilEnd($db, static function () use ($db, $p, $old, $new, $pairs): mixed {
                        $result = ($p['write'])($db);
                        $delta = [];
                        foreach ([[$old, -1], [$new, 1]] as [$set, $sign]) {
                            foreach ($set as $k => $v) {
                                $delta[$k] = ($delta[$k] ?? 0) + $sign * $v;
                            }
                        }
                        ksort($delta, SORT_STRING);
                        foreach ($delta as $k => $v) {
                            if ($v === 0) {
                                continue;
                            }
                            [$day, $ch, $field] = explode('|', $k);
                            $db->exec("UPDATE profit_day SET {$field} = {$field} + ? WHERE day = ? AND channel_id = ?", [$v, $day, (int) $ch]);
                        }
                        foreach ($pairs as $pair) {
                            [$day, $ch] = explode('|', $pair);
                            self::tidy($db, (int) $ch, $day);
                        }
                        // the plan's evidence read again LAST, right before the commit (a pooled bill's verify: the cover, every label's CW parcels,
                        // the first pins' counts): anything changed since the plan read it, the write is undone and made again (the astra re-check
                        // of b581e70, F7 and H1: the window to the commit is the commit itself; DL91)
                        if (isset($p['verify']) && !($p['verify'])($db)) {
                            throw new CwException(self::RETRY, 'what these lines were planned on changed while they were saved: tried again', 409);
                        }
                        return $result;
                        });
                    });
                }, 0); // no retry inside: a deadlock is retried below, once every guard is let go
                $this->lastHeldSec = $heldFrom === null ? null : microtime(true) - $heldFrom; // committed: the guards are let go just below (finally)
                return $r;
            } catch (\Throwable $e) {
                $this->release($held);
                $held = [];
                // Any wait for another session (the astra re-check of a33d184, item 8; DL41): an order's guard held elsewhere, a day row held
                // elsewhere (3572: NOWAIT; 1205: a row wait ran out), no time left to wait while the guards are held (out_of_time: HOLD_SEC), the
                // database's deadlock (1213) or MySQL's named-lock one (3058): every guard
                // let go at once (above) and the whole write tried again a moment later, within GUARD_BUDGET_SEC from its start, then said
                // "busy, try again" (the final review, Fable L3: never an error page). A long hold (DL92): tried again only while at least a
                // statement's least wait (HOLD_WAIT_SEC) is left before its one deadline.
                $code = Db::driverCode($e);
                $over = $long ? ($deadline ?? $since + $holdSec) - microtime(true) < self::HOLD_WAIT_SEC
                    : microtime(true) - ($guardsFrom ?? $since) >= $hold->budgetSec;
                if (($e instanceof CwException && in_array($e->errorCode, [self::GUARD_BUSY, 'out_of_time'], true)) || Db::isDeadlock($e)
                    || in_array($code, [1205, 3058, 3572], true)) {
                    if ($over) {
                        throw new CwException('busy', 'an order of this bill is being stored right now: nothing was saved; try again in a minute', 503);
                    }
                    usleep(random_int(150_000, 300_000));
                    $try--;
                    $fresh = false;
                    continue;
                }
                if (!($e instanceof CwException && $e->errorCode === self::RETRY)) {
                    throw $e;
                }
                $fresh = true;
                $guardsFrom = null; // a plan made again: its guards' budget counts from its own first guard (the Fable re-check of b581e70, L1)
                // (a long hold keeps its one deadline: a plan made again after it, or with less than a statement's least wait left, is busy)
                if ($try >= self::TRIES || ($long && $over)) {
                    throw new CwException('busy', 'the orders of these lines kept changing, or were busy, while they were saved: nothing was saved; try again in a minute',
                        503);
                }
            } finally {
                $this->release($held);
            }
        }
    }

    /** Lets the order guards go, GUARD_CHUNK a statement (the final review, astra item 8). @param list<string> $held */
    private function release(array $held): void
    {
        foreach (array_chunk($held, self::GUARD_CHUNK) as $chunk) {
            try {
                $this->db->one('SELECT ' . implode(', ', array_map(static fn (int $i): string => "RELEASE_LOCK(?) AS r{$i}", array_keys($chunk))), $chunk);
            } catch (\Throwable) {
                // the connection is gone: MySQL released them with the session
            }
        }
    }

    /**
     * CW-1247 (docs/decisions.md MC39): what a guarded write of these facts WOULD move on the profit days, nothing written: "day|channel|field" =>
     * pence (no zero), worked out exactly as guarded() does under its guards (contributions() of what stops and what starts counting, an order's
     * facts on its paid day: orderDays()), from plain reads. For a plan shown before its write (the CW-1247 tool's dry run).
     *
     * @param list<array<string, mixed>> $before facts that stop counting
     * @param list<array<string, mixed>> $after facts that start counting
     * @return array<string, int>
     */
    public static function moves(Db $db, array $before, array $after): array
    {
        $owners = [];
        foreach ([...$before, ...$after] as $f) {
            if ($f['live'] && in_array($f['state'], self::ON_ORDER, true)) {
                $owners[$f['ch'] . '|' . strtolower((string) $f['ref'])] = [(int) $f['ch'], (string) $f['ref']];
            }
        }
        ksort($owners, SORT_STRING);
        $days = self::orderDays($db, $owners);
        $delta = [];
        foreach ([[self::contributions($before, $days), -1], [self::contributions($after, $days), 1]] as [$set, $sign]) {
            foreach ($set as $k => $v) {
                $delta[$k] = ($delta[$k] ?? 0) + $sign * $v;
            }
        }
        $delta = array_filter($delta, static fn (int $v): bool => $v !== 0);
        ksort($delta, SORT_STRING);
        return $delta;
    }

    /**
     * What facts count, by "day|channel|field" (field delivery_cost or delivery_other).
     *
     * @param list<array<string, mixed>> $facts
     * @param array<string, ?string> $days owner key => its paid day
     * @return array<string, int>
     */
    private static function contributions(array $facts, array $days): array
    {
        $out = [];
        foreach ($facts as $f) {
            if (!$f['live']) {
                continue;
            }
            if (in_array($f['state'], self::ON_ORDER, true)) {
                $day = $days[$f['ch'] . '|' . strtolower((string) $f['ref'])] ?? null;
                if ($day === null) {
                    continue; // an order not paid counts nothing yet (as its goods)
                }
                $k = $day . '|' . (int) $f['ch'] . '|' . self::field($f, 'delivery_cost');
            } elseif (in_array($f['state'], self::OTHER, true)) {
                $k = $f['date'] . '|' . (int) $f['inv_ch'] . '|' . self::field($f, 'delivery_other');
            } else {
                continue; // before CW start: not in the profit
            }
            $out[$k] = ($out[$k] ?? 0) + (int) $f['cost'];
        }
        return $out;
    }

    /**
     * The profit_day figure a fact counts in: the carriers' own (delivery_cost on an order, delivery_other on none) unless the fact names
     * another of the guarded figures (PayPal's: fee_cost, fee_other; 0080, docs/decisions.md PPF7). Only these four: it is written into SQL.
     *
     * @param array<string, mixed> $f
     */
    private static function field(array $f, string $default): string
    {
        $field = $f['field'] ?? $default;
        if (!in_array($field, self::FIELDS, true)) {
            throw new \LogicException('a guarded write counts only ' . implode(', ', self::FIELDS));
        }
        return $field;
    }

    /**
     * The paid day of each order (null: not paid), in key order (plain reads: what keeps them still is held by guarded()).
     *
     * @param array<string, array{0: int, 1: string}> $owners key => [channel, ref]
     * @return array<string, ?string>
     */
    private static function orderDays(Db $db, array $owners, ?array &$versions = null): array
    {
        $out = [];
        $byShop = [];
        foreach ($owners as $k => [$ch, $ref]) {
            $out[$k] = null;
            $byShop[$ch][] = $ref;
        }
        ksort($byShop);
        foreach ($byShop as $ch => $refs) {
            foreach (array_chunk($refs, 500) as $chunk) {
                foreach ($db->all('SELECT order_ref, day' . ($versions === null ? '' : ', snapshot_version, updated_at') . ' FROM sale_order WHERE channel_id = ? AND order_ref IN ('
                    . implode(', ', array_fill(0, count($chunk), '?')) . ')', [$ch, ...$chunk]) as $r) {
                    $out[$ch . '|' . strtolower((string) $r['order_ref'])] = $r['day'] === null ? null : (string) $r['day'];
                    if ($versions !== null) {
                        $versions[$ch . '|' . strtolower((string) $r['order_ref'])] = $r['snapshot_version'] . '|' . $r['updated_at'];
                    }
                }
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * The snapshot each order was read at ("version|updated_at"), by owner key (channel|lower-case ref): what a pooled bill's plan names in
     * 'versions' (RoyalMailBills, DL68).
     *
     * @param array<string, array{0: int, 1: string}> $owners
     * @return array<string, string>
     */
    public static function orderVersions(Db $db, array $owners): array
    {
        $v = [];
        self::orderDays($db, $owners, $v);
        ksort($v, SORT_STRING);
        return $v;
    }

    /** A store's day row left with nothing to show (every figure 0, no paid order, no line on no order dated that day): removed. */
    public static function tidy(Db $db, int $channelId, string $day): void
    {
        $row = $db->one('SELECT ' . implode(', ', ProfitDays::DAY_FIELDS) . ' FROM profit_day WHERE day = ? AND channel_id = ?', [$day, $channelId]);
        if ($row === null || array_filter(array_map('intval', $row)) !== []) {
            return;
        }
        if ($db->value('SELECT 1 FROM sale_order WHERE day = ? AND channel_id = ? LIMIT 1', [$day, $channelId]) !== null
            || $db->value("SELECT 1 FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' AND i.channel_id = ? "
                . "WHERE l.match_state IN ('not_matched', 'ambiguous') AND l.line_date = ? LIMIT 1", [$channelId, $day]) !== null
            || $db->value("SELECT 1 FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' WHERE a.dest = 'shop' AND a.day = ? "
                . 'AND a.channel_id = ? AND a.ended_at IS NULL LIMIT 1', [$day, $channelId]) !== null
            // PayPal's money counted on the day itself (0080, PPF7): the day's row is kept, as a rebuild keeps it
            || PaypalFees::anyOnDay($db, $channelId, $day)
            // a Global Payments invoice's charge on no order on the day itself (0084, GPF7): kept, as a rebuild keeps it
            || GpFees::anyOnDay($db, $channelId, $day)) {
            return;
        }
        $db->exec('DELETE FROM profit_day WHERE day = ? AND channel_id = ?', [$day, $channelId]);
    }

    /**
     * $fn under the delivery lock (one write at a time: the screen and the nightly job), at most LOCK_WAIT_SEC, then 503 busy.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    private function locked(\Closure $fn): mixed
    {
        $name = 'cw_delivery_bills:' . (string) $this->db->value('SELECT DATABASE()');
        if ((int) $this->db->value('SELECT GET_LOCK(?, ?)', [$name, $this->lockWaitSec]) !== 1) {
            throw new CwException('busy', 'another delivery bill is being saved right now: try again in a minute. Nothing was saved.', 503);
        }
        try {
            return $fn();
        } finally {
            try {
                $this->db->value('SELECT RELEASE_LOCK(?)', [$name]);
            } catch (\Throwable) {
                // the connection is gone: MySQL released it with the session
            }
        }
    }

    /** Only a person holding delivery.upload (the Delivery bills job), never admin (I12), re-read now. */
    private function authorise(Caller $caller): void
    {
        if ($caller->staffUserId === null) {
            if (str_starts_with($caller->actor, 'system:')) {
                return; // a server tool (bin/match_delivery_bills.php, the tests)
            }
            throw new CwException('staff_required', 'only staff upload delivery bills', 403);
        }
        $roles = StaffRoles::active($this->db, $caller->staffUserId);
        if (in_array('admin', $roles, true)) {
            throw new CwException('admin_cannot_post', 'admin manages people and roles only', 403);
        }
        // The Delivery bills job itself (the owner's decision; the final review, astra item 1; DL31): the permission is locked to it as well.
        if (!in_array('delivery_bills', $roles, true) || !Permissions::can($roles, self::PERM_UPLOAD)) {
            throw new CwException('role_not_allowed', 'your jobs cannot upload, replace or undo delivery bills', 403);
        }
    }

    /** A stored UTC time as the UK sees it ("20 Nov 2026 15:40"). */
    private static function when(string $utc): string
    {
        return Clock::fromDb($utc)->setTimezone(new \DateTimeZone('Europe/London'))->format('j M Y H:i');
    }
}
