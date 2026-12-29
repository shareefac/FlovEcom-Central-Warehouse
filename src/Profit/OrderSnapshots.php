<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Caller;
use CW\Clock;
use CW\CwException;
use CW\Db;
use CW\Idempotency;
use CW\Reports\ReportRefresh;

/**
 * Stores a shop's order snapshot and works out the order's money and buying cost (profit step 1; docs/decisions.md PR1-PR11). ONE
 * service for the API (PUT /v1/orders/{ref}/snapshot), the bulk files (bin/import_order_snapshots.php), the ERPNext history import and
 * the deliberate re-cost, so the live feed, a backfill and a correction can never disagree. One transaction per order; nothing here
 * touches stock, reservations or documents (it only reads reservation_unit and channel_listing, without locks).
 *
 *  accept()     THE API's path (PUT /v1/orders/{ref}/snapshot; the final review of 6d59eda, a-HIGH2, PR95): the snapshot checked and
 *               stored whole in ONE short transaction as the order's row of order_snapshot_queue (the snapshot waiting), under the order's
 *               own intake lock only: no day summary, no cost read, no row of order_snapshot, sale_order, sale_line or profit_day is touched,
 *               so a store's checkout (the stock API in the same PHP workers) never waits behind the money work. Compared with the newest
 *               snapshot CW holds (the one waiting, else the one worked out): the same content (whatever its version): "same" (a newer
 *               version is remembered); an older version: "older_ignored"; else "stored".
 *  applyQueued() the money work of what accept() stored (bin/apply_order_snapshots.php, every minute; bounded by orders and seconds):
 *               each order worked out in a transaction of its own under its guards, its snapshot then written to order_snapshot (which
 *               holds the latest snapshot WORKED OUT, the one the order's rows say) and its queue row taken away only while that snapshot
 *               is still the newest (a newer one stays queued). A refused snapshot never reaches order_snapshot.
 *  store()      accept() and the order's apply at once (the bulk files, tests): the same result as the API, worked out now.
 *  apply()      the order (sale_order), its lines (sale_line) and parcels (sale_parcel), its points and coupon codes (sale_discount and
 *               sale_discount_entry, CW-1204), the re-send figures of the order it is a re-send
 *               of, and the day summaries (profit_day, profit_item_day: by the difference between what the order counted before and
 *               now, in key order; its delivery bill lines' cost goes with its day: docs/decisions.md DL12).
 *  recompute()  apply() again with the stored snapshot (the returns sweep; the ERPNext import and the re-cost with their costs).
 *
 * The cost of a line is fixed ONCE, the first time it is stored on a paid order: the item's buying price at the time it was paid
 * (ItemCosts::at), with where it came from. Later snapshots keep it; only the ERPNext history import and bin/recost_sales.php change
 * it, each writing its own costed_by. A line's item is fixed with its cost: the unit's own item at the sale (reservation_unit), else
 * the listing's link when the line is first stored.
 *
 * Lock order (the money work): the order's guards (named locks), the profit_day rows of its days, its sale_order and sale_line rows, its
 * sale_parcel rows, its sale_discount / sale_discount_entry rows (CW-1204: its own, nobody else's), the sale_order row of the order it is a re-send of, profit_item_day and profit_day rows in key order, and
 * last its order_snapshot row, then its order_snapshot_queue row (both at the very end). The API locks only the queue row.
 */
final class OrderSnapshots
{
    public const RESULTS = ['stored', 'same', 'older_ignored'];
    /**
     * The API's answer (200) for an order placed before its store's first reservation in CW (the third final review, c-HIGH1 / a-M1, PR154):
     * taken and not counted, as the backfill leaves such an order out (bin/import_order_snapshots.php, PR148): nothing stored or queued. The
     * connector (0.4.17, cw_snapshot_on_answer) marks every 2xx answer but older_ignored as sent (state sent, last_result out_of_range), so it
     * never sends that content again; only a change of the order sends it again (out_of_range again). --allow-unreserved of the importer is
     * the only way such an order comes in.
     */
    public const OUT_OF_RANGE = 'out_of_range';
    public const SOURCES = ['api', 'bulk'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;
    private readonly ProfitSettings $settings;
    private readonly ItemCosts $costs;
    /**
     * @var list<array{0: int, 1: string}> the orders apply() queued for their PayPal chargebacks in its transaction (paypal_order_due), decided
     *   right after the outermost commit (paypalAfter(); 0080, PPF54, PPF59)
     */
    private array $paypalOrders = [];
    /** Global Payments' card fees (0084, GPF4): its settings read once per instance (a request, a batch run). */
    private ?GpFees $gp = null;

    /**
     * CW-1204 F1 #3 (kept in F2): the key a WAITING body holds when a newer snapshot without a discounts list replaced one with a list: the
     * version that list came with (CW's own key, never read from a shop: SnapshotBody::parse takes only the contract's fields).
     */
    public const LIST_FROM = '_discounts_from';

    /** How long a snapshot waits for another one of the same order (or of its first order) before it answers 503 busy. */
    public const LOCK_WAIT_SEC = 10;

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, ?\Closure $clock = null, ?ProfitSettings $settings = null,
        private readonly int $lockWaitSec = self::LOCK_WAIT_SEC)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => Clock::now();
        $this->settings = $settings ?? new ProfitSettings($db);
        $this->costs = new ItemCosts($db, $this->settings);
    }

    /** Whether the last recompute() left a batch tool's costs for later (a newer snapshot of the order waits for the money job). */
    public bool $deferred = false;

    /** How long accept() waits for another snapshot of the same order being stored (milliseconds of work): then 503 busy. */
    public const INTAKE_WAIT_SEC = 5;
    /**
     * The API's own waits (a web request in the PHP workers the stock calls share: the second final review of 3c31d94, a-M1, b-M10, PR134):
     * at most about a second for the intake lock and a couple of seconds for the order's queue row (that request's session only), each then
     * 503 busy (retryable); the bulk files keep the longer waits above.
     */
    public const API_INTAKE_WAIT_SEC = 1;
    public const API_ROW_WAIT_SEC = 2;
    /** A bulk file's order whose guards the minute job holds is tried again this many times, a second apart, before it is said busy (PR137). */
    public const STORE_TRIES = 3;
    /** The most orders and seconds one run of the money work takes (bin/apply_order_snapshots.php, every minute). */
    public const QUEUE_MAX_ORDERS = 2000;
    public const QUEUE_MAX_SECONDS = 45;
    /** The money job's lock waits (named guards and rows), in seconds: an order it cannot have soon is left for the next run. */
    public const QUEUE_LOCK_WAIT_SEC = 3;

    /**
     * The snapshot stored and its order worked out now (the bulk files, the tests): accept(), then the order's money work at once (and the
     * money work of a snapshot that waited); a refusal of the money work (a line another order stored meanwhile) is thrown as bad_snapshot and
     * its queue row says it.
     *
     * @param array<string, mixed> $raw the decoded JSON object (a bulk line's `ref` is ignored here)
     * @return array{result: string, version: int}
     */
    public function store(int $channelId, string $ref, array $raw, string $source): array
    {
        $r = $this->accept($channelId, $ref, $raw, $source);
        $ref = SnapshotBody::orderRef($ref, 'ref');
        $q = $this->db->one('SELECT failed, error FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
        if ($q !== null && (int) $q['failed'] === 0) {
            // The minute job working the order out right now holds its guards: waited for and tried again a few times before it is said busy
            // (the second final review of 3c31d94, Fable L3, PR137).
            for ($try = 1; ; $try++) {
                try {
                    $done = $this->applyOne($channelId, $ref, true);
                    break;
                } catch (\Throwable $e) {
                    if (!self::isBusy($e) || $try >= self::STORE_TRIES) {
                        throw $e; // still held: the bulk file says it on this order's line and goes on (SnapshotImport, PR152)
                    }
                    usleep(1_000_000);
                }
            }
            // Nothing waiting any more: worked out by the minute job meanwhile, or refused by it (its mark came after the read above): a
            // refusal is said, never "stored" (F8 PARTLY, PR152).
            if ($done === 'none') {
                $q = $this->db->one('SELECT failed, error FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
                if ($q !== null && (int) $q['failed'] === 1) {
                    throw new CwException('bad_snapshot', 'refused by the money job: ' . (string) $q['error'], 400);
                }
            }
        } elseif ($q !== null) {
            // What CW holds of the order was refused by the money job (this call stored it and the job ran in between: the Codex check of
            // 2b718e7; or the same snapshot sent again, "same": the second final review of 3c31d94, a-M7, PR137): a refusal, never counted
            // "stored" or "same" by the bulk file.
            throw new CwException('bad_snapshot', 'refused by the money job: ' . (string) $q['error'], 400);
        }
        unset($r['queued']);
        return $r;
    }

    /**
     * THE API's path: checked, compared with the newest snapshot CW holds of the order (the one waiting in order_snapshot_queue, else the one
     * worked out in order_snapshot) and stored in the queue in one short transaction under the order's intake lock. Nothing else is written or
     * locked (no day summary, no cost read, no row of order_snapshot or the money tables, no foreign key): the money work is applyQueued()'s
     * (the final review of 6d59eda, a-HIGH2, PR95).
     *
     * With $inRangeOnly (the API, always), an order placed before its store's first reservation in CW (beforeFirstReservation()) is
     * answered OUT_OF_RANGE: nothing stored, nothing queued, nothing locked (PR154). A backfill keeps the same boundary by refusing such a
     * day file whole before anything is stored (SnapshotImport, PR148; --allow-unreserved: the only way in).
     *
     * @param array<string, mixed> $raw the decoded JSON object
     * @return array{result: string, version: int, queued?: bool}
     */
    public function accept(int $channelId, string $ref, array $raw, string $source, bool $inRangeOnly = false): array
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException("unknown snapshot source {$source}");
        }
        // CW-1145 (HY7): an orders_only shop sends no money: no snapshot of its orders is taken (the API, the day files) ... CW-1230 (MC2): unless
        // its money switch is on (a money channel: its own body shapes, its own boundary)
        $money = self::moneyOrRefuse($this->db, $channelId);
        $ref = SnapshotBody::orderRef($ref, 'ref');
        $now = ($this->clock)();
        $body = SnapshotBody::parse($raw, $now, $money !== null);
        // its parent_ref and the order it replaces (CW-1147, RPL2) are other orders: the one check the bulk files' dry run makes too (the final review C5)
        SnapshotBody::notItself($body, $ref);
        // The backfill's boundary on the live feed too (PR154): an order CW never held (placed before the store's first reservation) is not
        // counted, its returns are booked through the historical path, which the profit does not match. CW-1230 (MC4): a money channel's boundary
        // is its money switch's day (an order placed before that UK day: out_of_range).
        if ($inRangeOnly && ($money !== null ? self::beforeMoneyFrom($money, $body['placed_at'])
            : self::beforeFirstReservation($this->db, $channelId, $body['placed_at']))) {
            // round 3 (A3-X; docs/decisions.md MC33, the contract with connector 0.4.25): a money channel's answer names its money day now, so the
            // sender sends such an order again only when CW's day moves (a website's answer: as before)
            return ['result' => self::OUT_OF_RANGE, 'version' => $body['version']] + ($money === null ? [] : ['money_from' => $money]);
        }
        // A line of another order (or a unit of another order in CW) is refused here, by reads that lock nothing; the money work checks
        // again under its locks (two orders storing the same line at once).
        self::foreignLines($this->db, $channelId, $ref, array_map(static fn (array $l): string => (string) $l['line_id'], $body['lines']));
        $hash = SnapshotBody::hash($body);
        // Round 1 (Codex 2; the seam with connector 0.4.22): how many lines of this body carry `replaces`: said in a `stored` or `same` answer as
        // links_kept (CW holds them for the order after the call), so the connector knows a link was KEPT (a CW before this release answers none)
        $kept = count(array_filter($body['lines'], static fn (array $l): bool => array_key_exists('replaces', $l)));
        $links = $kept > 0 ? ['links_kept' => $kept] : [];
        // CW-1147 (RPL2; lesson: say what was KEPT, as links_kept): a `stored` or `same` answer to a body with a `replacement` object says CW holds it
        // (a CW before this release answers without it: the connector knows its object was not kept)
        if (array_key_exists('replacement', $body)) {
            $links['replacement_kept'] = true;
        }
        $at = Clock::db($now);
        $lock = self::intakeLockName($channelId, $ref);
        $api = $source === 'api';
        // The intake lock and the session's own row wait read in one statement (the Codex check of the fix round, LOW 1: one statement fewer).
        $got = $this->db->one('SELECT GET_LOCK(?, ?) AS got, @@SESSION.innodb_lock_wait_timeout AS wait',
            [$lock, min($this->lockWaitSec, $api ? self::API_INTAKE_WAIT_SEC : self::INTAKE_WAIT_SEC)]);
        if ((int) ($got['got'] ?? 0) !== 1) {
            throw new CwException('busy', 'another snapshot of this order is being stored; retry shortly', 503);
        }
        $wait = null;
        try {
            if ($api && !$this->db->inTransaction()) {
                // The order's queue row waited for a couple of seconds at most, in this request's session only (put back after).
                $wait = (int) $got['wait'];
                $this->db->exec('SET SESSION innodb_lock_wait_timeout = ' . self::API_ROW_WAIT_SEC);
            }
            return $this->db->transaction(function (Db $db) use ($channelId, $ref, $body, $hash, $source, $at, $links, $money, $inRangeOnly): array {
                // Final review (A5-H1; docs/decisions.md MC38): a money channel's switch read again under a SHARED lock in THIS transaction, before
                // anything is stored: a change of it being saved (Settings::change holds its row) is waited for (the API's short row wait: then 503
                // busy, the shop sends again), and the change waits for this intake, whose queue row its rule then sees (never switched off while a
                // snapshot CW answered `stored` waits). Switched off meanwhile: refused as the kind (HY7); moved: the boundary as it is now.
                if ($money !== null) {
                    $day = $db->value('SELECT JSON_UNQUOTE(value_json) FROM app_setting WHERE setting_key = ? FOR SHARE',
                        [\CW\ChannelKind::MONEY_FROM . (string) $db->value('SELECT code FROM channel WHERE id = ?', [$channelId])]);
                    if (!is_string($day) || preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $day) !== 1) {
                        \CW\ChannelKind::refuse($db, $channelId, 'given an order snapshot');
                    }
                    if ($inRangeOnly && self::beforeMoneyFrom((string) $day, $body['placed_at'])) {
                        return ['result' => self::OUT_OF_RANGE, 'version' => $body['version'], 'money_from' => (string) $day];
                    }
                }
                // The newest CW holds: the one waiting (its row locked: the job takes it away only at the very end of its transaction), else
                // the one worked out (read as committed; only the job writes it, from a queue row this read would have found).
                $q = $db->one("SELECT version, body_hash, JSON_EXTRACT(body, '$.discounts') AS discounts, JSON_EXTRACT(body, '$." . self::LIST_FROM . "') AS list_from, "
                    . "JSON_EXTRACT(body, '$.discounts_as_of') AS list_as_of FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = ? FOR UPDATE", [$channelId, $ref]);
                $cur = $q ?? $db->one('SELECT version, body_hash FROM order_snapshot WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
                if ($cur !== null) {
                    $stored = (int) $cur['version'];
                    if ($body['version'] < $stored) {
                        return ['result' => 'older_ignored', 'version' => $stored];
                    }
                    if (hash_equals((string) $cur['body_hash'], $hash)) {
                        if ($body['version'] <= $stored) {
                            return ['result' => 'same', 'version' => $stored] + $links;
                        }
                        // A newer version of the same content: remembered (the order's row takes it on the next money work). Its seq moves on and
                        // its refusal is forgotten, as for any newer snapshot: a job working the older version out meanwhile never takes the
                        // row away with this version on it (the Codex check of 2b718e7: 1012 acknowledged, then lost, then a late 1011 taken).
                        if ($q !== null) {
                            $db->exec("UPDATE order_snapshot_queue SET seq = seq + 1, version = ?, body = JSON_SET(body, '$.version', ?), failed = 0, error = NULL "
                                . 'WHERE channel_id = ? AND order_ref = ?', [$body['version'], $body['version'], $channelId, $ref]);
                        } else {
                            self::enqueue($db, $channelId, $ref, $body, $hash, $source, $at, false);
                        }
                        return ['result' => 'same', 'version' => $body['version'], 'queued' => true] + $links;
                    }
                }
                // F1 #3 (Codex final; kept in F2): a snapshot WITHOUT a list replacing a waiting one WITH a list keeps that list, with the version it
                // came with (LIST_FROM), so a list CW acknowledged is never lost before the money job works it out
                if ($q !== null && !array_key_exists('discounts', $body) && $q['discounts'] !== null && strtolower((string) $q['discounts']) !== 'null') {
                    $kept = json_decode((string) $q['discounts'], true, 16, JSON_THROW_ON_ERROR);
                    if (is_array($kept)) {
                        $body['discounts'] = $kept;
                        $body[self::LIST_FROM] = (int) ($q['list_as_of'] ?? $q['list_from'] ?? $q['version']); // F3 #4: the kept list's own read time
                    }
                }
                self::enqueue($db, $channelId, $ref, $body, $hash, $source, $at, $q !== null);
                return ['result' => 'stored', 'version' => $body['version'], 'queued' => true] + $links;
            });
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === 1205) {
                throw new CwException('busy', 'another snapshot of this order is being worked out; retry shortly', 503);
            }
            throw $e;
        } finally {
            try {
                if ($wait !== null) {
                    $this->db->exec('SET SESSION innodb_lock_wait_timeout = ' . $wait);
                }
            } catch (\Throwable) {
                // the connection is gone: the session's settings went with it
            }
            try {
                $this->db->value('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (\Throwable) {
                // the connection is gone: MySQL released it with the session
            }
        }
    }

    /**
     * CW-1204 R1 #7: whether two normalised snapshots carry the same money content (every field but the version and the discounts list): then
     * only the list differs and the money work is not run again (applyOne). Pure.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function sameMoney(array $a, array $b): bool
    {
        unset($a['version'], $a['discounts'], $a['ref'], $a[self::LIST_FROM], $a['discounts_as_of'], $b['version'], $b['discounts'], $b['ref'], $b[self::LIST_FROM],
            $b['discounts_as_of']);
        return Idempotency::canonicalJson($a) === Idempotency::canonicalJson($b);
    }

    /**
     * F3 #4 (Codex final2): the version of a body's discounts list: when the shop READ it (discounts_as_of), else the version of a list kept
     * from an earlier snapshot (LIST_FROM), else the snapshot's own version. Pure.
     *
     * @param array<string, mixed> $body
     */
    public static function listVersion(array $body, int $version): int
    {
        return (int) ($body['discounts_as_of'] ?? $body[self::LIST_FROM] ?? $version);
    }

    /** The order's queue row made, or its snapshot replaced and its seq moved on (a newer snapshot to work out), its refusal forgotten. */
    private static function enqueue(Db $db, int $channelId, string $ref, array $body, string $hash, string $source, string $at, bool $exists): void
    {
        $json = Idempotency::canonicalJson($body);
        if ($exists) {
            $db->exec('UPDATE order_snapshot_queue SET seq = seq + 1, version = ?, body_hash = ?, body = ?, source = ?, queued_at = ?, failed = 0, error = NULL '
                . 'WHERE channel_id = ? AND order_ref = ?', [$body['version'], $hash, $json, $source, $at, $channelId, $ref]);
            return;
        }
        $db->exec('INSERT INTO order_snapshot_queue (channel_id, order_ref, seq, version, body_hash, body, source, first_at, queued_at) VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?)',
            [$channelId, $ref, $body['version'], $hash, $json, $source, $at, $at]);
    }

    /**
     * The store's first reservation in CW (UTC; null: none yet): the boundary of the backfill (bin/import_order_snapshots.php, PR148) and of
     * the live feed (PR154). A reservation row is never deleted on live and its created_at is its insert time, so it never moves once there.
     */
    public static function firstReservation(Db $db, int $channelId): ?string
    {
        $v = $db->value('SELECT MIN(created_at) FROM reservation WHERE channel_id = ?', [$channelId]);
        return $v === null ? null : (string) $v;
    }

    /**
     * Whether an order placed at $placed (UTC; null: not known) is before its store's first reservation in CW: exactly "$placed < the first
     * reservation" (firstReservation(); none yet: every order is before it; no placed_at: before it, as the backfill reads it), asked as "no
     * reservation of the store made at or before $placed": one indexed read of the store's rows (uq_reservation_order) that stops at the
     * first one found, so an order placed after the boundary (nearly every snapshot) costs a row or two; an order before it reads the store's
     * reservation rows once (README of build/A, known limit 31).
     */
    public static function beforeFirstReservation(Db $db, int $channelId, ?string $placed): bool
    {
        if ($placed === null) {
            return true;
        }
        // Bounded (the Codex check of the fix round, r13 a: a web worker shared with the stock calls): the read stops after BOUNDARY_READ_MS,
        // then 503 busy, which the connector retries; the store's rows read once take a few milliseconds (README known limit 31).
        try {
            return $db->value('SELECT /*+ MAX_EXECUTION_TIME(' . self::BOUNDARY_READ_MS . ') */ 1 FROM reservation WHERE channel_id = ? AND created_at <= ? LIMIT 1',
                [$channelId, $placed]) === null;
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === 3024) {
                throw new CwException('busy', 'the store\'s first reservation could not be read in time; retry shortly', 503);
            }
            throw $e;
        }
    }

    /** The most milliseconds the live feed's boundary read may take (beforeFirstReservation()). */
    public const BOUNDARY_READ_MS = 1000;

    /**
     * CW-1230 round 3 (Codex 2, A3-M1; docs/decisions.md MC31): the error code of a money channel's snapshot the money job could not work out because
     * it was placed before the shop's money day (the day moved after the API took it): its queue row is refused with it (failed 1, a state of
     * its own by this code: bin/apply_order_snapshots.php --status names it apart) and taken again by requeueDeferred() once the day allows it.
     */
    public const DEFERRED_CUTOFF = 'deferred_cutoff';

    /**
     * A3-M1: the money channels' snapshots refused DEFERRED_CUTOFF whose placing is no longer before the shop's money day made waiting again (the
     * money job, at the start of every run, before it reads the queue): one statement per money channel, none without one. A newer snapshot of
     * the order clears the mark as for any refusal.
     *
     * @return int the snapshots made waiting again
     */
    public static function requeueDeferred(Db $db): int
    {
        $n = 0;
        foreach (\CW\ChannelKind::moneyIds($db) as $ch) {
            $day = \CW\ChannelKind::moneyFrom($db, $ch);
            if ($day === null) {
                continue;
            }
            $n += $db->exec("UPDATE order_snapshot_queue SET failed = 0, error = NULL WHERE channel_id = ? AND failed = 1 AND error LIKE 'deferred\\_cutoff:%' "
                . "AND JSON_UNQUOTE(JSON_EXTRACT(body, '$.placed_at')) >= ?", [$ch, \CW\ChannelKind::dayStartUtc($day)]);
        }
        return $n;
    }

    /**
     * CW-1230 (MC4): whether an order placed at $placed (UTC; null: not known, before it as above) is before a money channel's first day $day
     * (its UK day is earlier). Pure.
     */
    public static function beforeMoneyFrom(string $day, ?string $placed): bool
    {
        return $placed === null || ReportRefresh::ukDay($placed) < $day;
    }

    /**
     * The boundary of a store's day files (bin/import_order_snapshots.php without --allow-unreserved), UTC: an order placed before it is refused,
     * the file whole (PR148). A website: its first reservation in CW (none yet: the far future, every order before it), exactly as before; a
     * money channel (MC4): the start of its money switch's UK day. Null: an orders_only shop switched off (the file is refused by its kind).
     *
     * @return array{0: ?string, 1: string} the boundary and how the tool says it
     */
    public static function fileBoundary(Db $db, int $channelId): array
    {
        $money = \CW\ChannelKind::moneyFrom($db, $channelId);
        if ($money !== null) {
            return [\CW\ChannelKind::dayStartUtc($money), "the shop's money switch (profit.money_from): from {$money} (UK), " . \CW\ChannelKind::dayStartUtc($money) . ' UTC'];
        }
        $first = self::firstReservation($db, $channelId);
        return [$first === null ? '9999-12-31 00:00:00.000000' : $first,
            'the store\'s first reservation in CW: ' . ($first === null ? 'none yet (every order is before it)' : $first . ' UTC')];
    }

    /**
     * CW-1230 (MC2): the money channel's first day for a snapshot of channel $id; null: a website (or no such channel: its own checks answer);
     * an orders_only channel whose money is off is refused, 422 orders_only_channel, as before (HY7). One read of the channel (a website: the
     * same one read as before); its setting for an orders_only channel.
     */
    public static function moneyOrRefuse(Db $db, int $channelId): ?string
    {
        return self::moneyChannel($db, $channelId)['day'] ?? null;
    }

    /** moneyOrRefuse() with the shop's code: null for a website. @return array{day: string, code: string}|null */
    private static function moneyChannel(Db $db, int $channelId): ?array
    {
        $row = $db->one('SELECT * FROM channel WHERE id = ?', [$channelId]);
        if ($row === null || \CW\ChannelKind::fromRow($row) !== \CW\ChannelKind::ORDERS_ONLY) {
            return null;
        }
        $day = \CW\ChannelKind::moneyFromRow($db, $row);
        if ($day === null) {
            \CW\ChannelKind::refuse($db, $channelId, 'given an order snapshot');
        }
        return ['day' => (string) $day, 'code' => (string) $row['code']];
    }

    /** The name of an order's intake lock (accept() only; never the money work's guard, so the API never waits for it). Case as the key's. */
    public static function intakeLockName(int $channelId, string $ref): string
    {
        $ref = strtolower($ref);
        $name = 'cw_profit_in:' . $channelId . ':' . $ref;
        return strlen($name) <= 64 ? $name : 'cw_profit_in:' . $channelId . ':' . sha1($ref);
    }

    /**
     * The money work of the snapshots accept() stored (bin/apply_order_snapshots.php): the oldest first, at most $maxOrders orders and about
     * $maxSeconds seconds, each order in a transaction of its own under its guards. A snapshot the work refuses (a line another order stored
     * at the same moment, or any error working it out) is marked on its queue row (failed, the reason) and left until a newer snapshot of the
     * order comes; the next orders go on. An order whose guards or rows another writer holds is left for the next run.
     *
     * @return array{applied: int, refused: int, busy: int, left: int}
     */
    public function applyQueued(int $maxOrders = self::QUEUE_MAX_ORDERS, float $maxSeconds = self::QUEUE_MAX_SECONDS): array
    {
        self::requeueDeferred($this->db);
        $started = microtime(true);
        $out = ['applied' => 0, 'refused' => 0, 'busy' => 0, 'left' => 0];
        $rows = $this->db->all('SELECT channel_id, order_ref FROM order_snapshot_queue WHERE failed = 0 ORDER BY queued_at, channel_id, order_ref LIMIT ' . max(1, $maxOrders));
        foreach ($rows as $q) {
            if (microtime(true) - $started > $maxSeconds) {
                break;
            }
            try {
                $r = $this->applyOne((int) $q['channel_id'], (string) $q['order_ref'], false);
                if ($r !== 'none') {
                    $out[$r]++;
                }
            } catch (\Throwable) {
                $out['refused']++;
            }
        }
        $out['left'] = (int) $this->db->value('SELECT COUNT(*) FROM order_snapshot_queue WHERE failed = 0');
        return $out;
    }

    /**
     * One order's money work from its waiting snapshot, under its guards (chosen with the parent that snapshot names), in a transaction of its
     * own: the snapshot is worked out, written to order_snapshot (the latest worked out) and its queue row taken away only while its seq is
     * still the one read with it (a newer one stored meanwhile keeps the row). A snapshot replaced between the choice of the guards and the
     * work is read again (at most three times). A refusal is written on the queue row of exactly that snapshot (failed) and thrown; another
     * writer holding the order's guards or rows: `busy` (thrown when $throw).
     *
     * @return string applied | none (nothing waiting) | busy
     */
    private function applyOne(int $channelId, string $ref, bool $throw): string
    {
        for ($try = 0; $try < 3; $try++) {
            // (round 1, Codex 9: with the body's hash, the row's generation besides its seq: a row taken away and made again starts at seq 1 again)
            $pre = $this->db->one("SELECT seq, body_hash, JSON_UNQUOTE(JSON_EXTRACT(body, '$.parent_ref')) AS parent FROM order_snapshot_queue WHERE channel_id = ? "
                . 'AND order_ref = ? AND failed = 0', [$channelId, $ref]);
            if ($pre === null) {
                return 'none';
            }
            $parent = $pre['parent'] === null || $pre['parent'] === 'null' ? null : (string) $pre['parent'];
            $seq = (int) $pre['seq'];
            $preHash = (string) $pre['body_hash'];
            $marked = false;
            $this->paypalOrders = [];
            try {
                $r = $this->guarded($channelId, $ref, $parent, function () use ($channelId, $ref, $seq, $preHash, &$marked): string {
                    try {
                        return $this->db->transaction(function (Db $db) use ($channelId, $ref, $seq, $preHash): string {
                            $q = $db->one('SELECT seq, version, body_hash, source, first_at, CAST(body AS CHAR) AS body FROM order_snapshot_queue '
                                . 'WHERE channel_id = ? AND order_ref = ? AND failed = 0', [$channelId, $ref]);
                            if ($q === null) {
                                return 'none';
                            }
                            if ((int) $q['seq'] !== $seq || !hash_equals($preHash, (string) $q['body_hash'])) {
                                return 'changed'; // replaced since its guards were chosen (another row of the same seq too): read again
                            }
                            $body = json_decode((string) $q['body'], true, 64, JSON_THROW_ON_ERROR);
                            // Round 1 (Codex 9): the guards THIS body needs (its re-send chain, its sub_of's and its swap partners' with theirs) all held
                            // by this session, else read again with them: never worked out under the guards an earlier body of the order needed
                            if (!self::holdsAll($db, self::guardsFor($db, $channelId, $ref, $body))) {
                                return 'changed';
                            }
                            $now = Clock::db(($this->clock)());
                            // CW-1204 R1 #7 (Codex round 1): a snapshot whose money content is the one CW worked out last (only its points and
                            // coupons list, or its version, differ: the discounts back-fill) changes the list ALONE: the money work is never run
                            // again for it (a unit marked returned since, a cost or fee setting moved: no figure of the order moves because its
                            // coupons were sent). Under the order's guards; its sale_order row held before its list rows (apply()'s own order).
                            $prev = $db->value('SELECT CAST(body AS CHAR) FROM order_snapshot WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
                            $listOnly = false;
                            $prevBody = $prev === null ? null : json_decode((string) $prev, true, 64, JSON_THROW_ON_ERROR);
                            // (the same content with only a newer version keeps the path it always had: the order's row takes the version)
                            if (is_array($prevBody) && self::sameMoney($prevBody, $body) && ($prevBody['discounts'] ?? null) !== ($body['discounts'] ?? null)) {
                                $order = $db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $ref]);
                                if ($order !== null) {
                                    SaleDiscounts::write($db, $channelId, (string) $order['order_ref'], $body['discounts'] ?? null,
                                        ['snapshot_version' => self::listVersion($body, (int) $q['version'])] + $order, $now);
                                    $listOnly = true;
                                }
                            }
                            if (!$listOnly) {
                                $this->apply($db, $channelId, $ref, $body, $now);
                            }
                            $db->exec('INSERT INTO order_snapshot (channel_id, order_ref, version, body_hash, body, source, first_at, stored_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) '
                                . 'AS n ON DUPLICATE KEY UPDATE version = n.version, body_hash = n.body_hash, body = n.body, source = n.source, stored_at = n.stored_at',
                                [$channelId, $ref, (int) $q['version'], (string) $q['body_hash'], (string) $q['body'], (string) $q['source'], (string) $q['first_at'], $now]);
                            $db->exec('DELETE FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = ? AND seq = ?', [$channelId, $ref, $seq]);
                            return 'applied';
                        });
                    } catch (\Throwable $e) {
                        // Marked while the order's guards are still held: no other money writer can work a newer snapshot out and take its row
                        // away (and the API then make a new row with seq 1 again) before the mark (the Codex check of 2b718e7). A lock wait of
                        // the mark itself is `busy` (the row stays waiting).
                        if (!self::isBusy($e)) {
                            $this->markRefused($channelId, $ref, $seq, $e);
                            $marked = true;
                        }
                        throw $e;
                    }
                });
            } catch (\Throwable $e) {
                if (self::isBusy($e)) {
                    if ($throw) {
                        throw $e;
                    }
                    return 'busy';
                }
                if (!$marked) {
                    $this->markRefused($channelId, $ref, $seq, $e); // an error before the work (the guards' reads)
                }
                throw $e;
            }
            if ($r !== 'changed') {
                if ($r === 'applied') {
                    $this->paypalAfter();
                }
                return $r;
            }
        }
        if ($throw) {
            throw new CwException('busy', 'the order\'s snapshot keeps changing; retry shortly', 503);
        }
        return 'busy';
    }

    /**
     * Refuses a snapshot whose line ids are lines of another order of the store (sale_line) or units of another order in CW
     * (reservation_unit), 400 bad_snapshot naming the line. Reads only.
     *
     * @param list<string> $ids
     */
    private static function foreignLines(Db $db, int $channelId, string $ref, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $other = $db->value('SELECT line_id FROM sale_line WHERE channel_id = ? AND line_id IN (' . self::marks($chunk) . ') AND order_ref <> ? LIMIT 1',
                [$channelId, ...$chunk, $ref]);
            if ($other !== null) {
                $i = self::indexOf($ids, (string) $other);
                throw new CwException('bad_snapshot', "line {$other} belongs to another order", 400, ['field' => "lines[{$i}].line_id"]);
            }
            $unit = $db->value('SELECT u.unit_id FROM reservation_unit u JOIN reservation r ON r.id = u.reservation_id WHERE u.channel_id = ? AND u.unit_id IN ('
                . self::marks($chunk) . ') AND r.order_ref <> ? LIMIT 1', [$channelId, ...$chunk, $ref]);
            if ($unit !== null) {
                $i = self::indexOf($ids, (string) $unit);
                throw new CwException('bad_snapshot', "line {$unit} is a unit of another order", 400, ['field' => "lines[{$i}].line_id"]);
            }
        }
    }

    /** @param list<string> $ids */
    private static function indexOf(array $ids, string $id): int
    {
        foreach ($ids as $i => $x) {
            if (strcasecmp($x, $id) === 0) {
                return $i;
            }
        }
        return 0;
    }

    /**
     * The name of an order's guard (a MySQL named lock, at most 64 characters): every write of an order's figures holds its own and the one
     * of the order it is (or was) a re-send of, so a re-send and its first order, and two first snapshots of one order, wait for each other
     * (the Codex review of 92efa82, a8, b8, b9; no row exists to lock before an order's first snapshot).
     */
    public static function lockName(int $channelId, string $ref): string
    {
        $ref = strtolower($ref); // the key compares without case: ORD1 and ord1 are one order, one guard (the Codex check of c48683e)
        $name = 'cw_profit:' . $channelId . ':' . $ref;
        return strlen($name) <= 64 ? $name : 'cw_profit:' . $channelId . ':' . sha1($ref);
    }

    /** A lock another writer holds (the order's guards, a row): left for the next run, never a refusal. */
    public static function isBusy(\Throwable $e): bool
    {
        return ($e instanceof CwException && $e->errorCode === 'busy') || in_array(Db::driverCode($e), [1205, 1213], true);
    }

    /** The refusal written on the queue row only while it is still the snapshot that was refused (seq): a newer one stored meanwhile is worked out next. */
    private function markRefused(int $channelId, string $ref, int $seq, \Throwable $e): void
    {
        $this->db->exec('UPDATE order_snapshot_queue SET failed = 1, tries = tries + 1, error = ? WHERE channel_id = ? AND order_ref = ? AND seq = ?',
            [mb_substr(($e instanceof CwException ? $e->errorCode : get_class($e)) . ': ' . $e->getMessage(), 0, 255), $channelId, $ref, $seq]);
    }

    /**
     * Runs $fn holding the guards of $ref, of $parent and of the parent the stored order names, taken in name order; 503 busy when one is not
     * free within lockWaitSec. Released whatever happens.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    private function guarded(int $channelId, string $ref, ?string $parent, \Closure $fn): mixed
    {
        // The parents to hold: the one asked for, the one the stored order names, and (recompute) the one its stored body names. Read
        // before the locks, so read again once they are held: a parent changed meanwhile means the locks are taken again with it
        // (the Codex review of 57d98ad, N9).
        $parentsNow = function () use ($channelId, $ref, $parent): array {
            // The swap release (docs/decisions.md SW8): the orders whose swap figures move with this one's are held too: the order its sub_of names
            // (as stored, as worked out last, as waiting: read with the parents, in the same three reads) and the sub orders whose links name it
            // and the orders its own links name (SaleSwaps::partners), in the same name order
            $o = $this->db->one('SELECT parent_ref, sub_of FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]) ?? [];
            $sn = $this->db->one("SELECT JSON_UNQUOTE(JSON_EXTRACT(body, '$.parent_ref')) AS parent_ref, JSON_UNQUOTE(JSON_EXTRACT(body, '$.sub_of')) AS sub_of "
                . 'FROM order_snapshot WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]) ?? [];
            $qu = $this->db->one("SELECT JSON_UNQUOTE(JSON_EXTRACT(body, '$.parent_ref')) AS parent_ref, JSON_UNQUOTE(JSON_EXTRACT(body, '$.sub_of')) AS sub_of "
                . 'FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]) ?? [];
            $out = [];
            foreach ([$o['sub_of'] ?? null, $sn['sub_of'] ?? null, $qu['sub_of'] ?? null, ...SaleSwaps::partners($this->db, $channelId, $ref)] as $p) {
                if ($p !== null && $p !== 'null' && strcasecmp((string) $p, $ref) !== 0) {
                    $out[] = (string) $p;
                    // round 1 (Codex 3): and the first order of a partner's re-send chain (apply() works it out again when the partner's swap
                    // figures move)
                    $root = self::rootOf($this->db, $channelId, (string) $p);
                    if (strcasecmp($root, (string) $p) !== 0 && strcasecmp($root, $ref) !== 0) {
                        $out[] = $root;
                    }
                }
            }
            foreach ([$parent, $o['parent_ref'] ?? null, $sn['parent_ref'] ?? null, $qu['parent_ref'] ?? null] as $p) {
                if ($p !== null && $p !== 'null' && strcasecmp((string) $p, $ref) !== 0) {
                    $out[] = (string) $p;
                    // ... and the first order of its chain, whose re-send figures this work changes (a reparent elsewhere in the chain holds
                    // it too: the Codex check of the fix round, F14 PARTLY, PR152).
                    $root = self::rootOf($this->db, $channelId, (string) $p);
                    if (strcasecmp($root, $ref) !== 0) {
                        $out[] = $root;
                    }
                }
            }
            return $out;
        };
        $refs = [$ref, ...$parentsNow()];
        for ($try = 0; ; $try++) {
            $names = array_values(array_unique(array_map(static fn (string $r): string => self::lockName($channelId, $r), $refs)));
            sort($names, SORT_STRING);
            $held = [];
            try {
                foreach ($names as $n) {
                    if ((int) $this->db->value('SELECT GET_LOCK(?, ?)', [$n, $this->lockWaitSec]) !== 1) {
                        throw new CwException('busy', 'another snapshot of this order (or of the order it is a re-send of) is being stored; retry shortly', 503);
                    }
                    $held[] = $n;
                }
                $missing = array_diff(array_map(static fn (string $r): string => self::lockName($channelId, $r), $parentsNow()), $names);
                if ($missing === []) {
                    return $fn();
                }
                if ($try >= 3) {
                    throw new CwException('busy', 'the order\'s first order keeps changing; retry shortly', 503);
                }
                $refs = array_values(array_unique([...$refs, ...$parentsNow()]));
            } finally {
                foreach (array_reverse($held) as $n) {
                    try {
                        $this->db->value('SELECT RELEASE_LOCK(?)', [$n]);
                    } catch (\Throwable) {
                        // the connection is gone: MySQL released it with the session
                    }
                }
            }
        }
    }

    /**
     * Round 1 (Codex 9): the guard names a money writer must hold to work $body out for $ref: its own, its parent's and the first order of that
     * chain, the order its sub_of names and the first order of THAT chain, and its swap partners (SaleSwaps::partners with the body) with theirs.
     * A subset of what guarded() takes (it reads the stored rows too).
     *
     * @param array<string, mixed> $body
     * @return list<string>
     */
    public static function guardsFor(Db $db, int $channelId, string $ref, array $body): array
    {
        $refs = [$ref];
        foreach ([$body['parent_ref'] ?? null, $body['sub_of'] ?? null, ...SaleSwaps::partners($db, $channelId, $ref, [$body])] as $p) {
            if ($p === null || strcasecmp((string) $p, $ref) === 0) {
                continue;
            }
            $refs[] = (string) $p;
            $root = self::rootOf($db, $channelId, (string) $p);
            if (strcasecmp($root, $ref) !== 0) {
                $refs[] = $root;
            }
        }
        return array_values(array_unique(array_map(static fn (string $r): string => self::lockName($channelId, $r), $refs)));
    }

    /** @param list<string> $names whether this session holds every one of these named locks (one read) */
    public static function holdsAll(Db $db, array $names): bool
    {
        if ($names === []) {
            return true;
        }
        return (int) $db->value('SELECT ' . implode(' AND ', array_fill(0, count($names), '(IS_USED_LOCK(?) <=> CONNECTION_ID())')), $names) === 1;
    }

    /**
     * An order's margin (PR11, PR54) from its row and lines: none while a unit it counts, one of its paid re-sends' or one of the replacements sent
     * for its lines (SW5: swap_open) has no buying price or waits for one; else (goods sold - cost - re-sends' cost - swaps' cost) / goods sold.
     * $rs: its re-sends' figures when the caller read them (else read here when it has any).
     *
     * Round 1 (Codex 5; the lead's ONE display rule, quality signals): a swap-only sub order has no margin; the cost of an order's own lines that
     * are resolved replacements sent for another order ($outB: their lower-case ids; swap_out_cost) is left out of its margin (the original's
     * carries it), and such a line waiting for its cost leaves this margin known.
     *
     * @param array<string, mixed> $order a sale_order row (or the row about to be written)
     * @param array<string, array<string, mixed>> $lines its sale_line rows
     * @param array<string, int|string>|null $rs
     * @param array<string, mixed> $outB lower-case line id => anything: its lines that are resolved replacements of another order's line
     */
    public static function marginOf(Db $db, int $channelId, array $order, array $lines, ?array $rs = null, array $outB = []): ?int
    {
        if ((int) ($order['swap_only'] ?? 0) === 1) {
            return null;
        }
        if ($rs === null) {
            // (round 2, A4; the final review, 14: any re-send at all, hasChain(): a swapped re-sent unit whose replacement has no known cost too)
            $rs = !self::hasChain($db, $channelId, $order) ? ['nc' => 0, 'open' => 0] : self::resendFigures($db, $channelId, (string) $order['order_ref']);
        }
        $noCost = 0;
        $open = false;
        foreach ($lines as $k => $r) {
            if (isset($outB[strtolower((string) $k)])) {
                continue;
            }
            $noCost += self::unitsNoCost($r);
            $open = $open || ($r['removed_at'] === null && $r['cost_source'] === null && $r['day'] !== null && (int) $r['units'] > 0 && (int) $r['restocked'] === 0);
        }
        if ($noCost > 0 || $open || (int) $rs['nc'] > 0 || (int) $rs['open'] > 0 || (int) ($order['swap_open'] ?? 0) > 0) {
            return null;
        }
        return ProfitMath::marginBp((int) $order['sale_ex'] - ((int) $order['cost'] - (int) ($order['swap_out_cost'] ?? 0)) - (int) ($order['resend_cost'] ?? 0)
            - (int) ($order['swap_cost'] ?? 0), (int) $order['sale_ex']);
    }

    /**
     * apply() again with the stored snapshot, in a transaction of its own (or the caller's), holding the order's guards. False when the order
     * has none, or when $override is a function that returns null (nothing to do). A batch tool's function ($override a Closure) is only
     * written while no newer snapshot of the order waits, checked again at its commit under the order's intake lock (else `deferred`, false);
     * the batch tools call it outside any transaction of their own, so that check is at the real commit.
     *
     * @param array<string, array{e4: ?int, source: string, by: string}>|\Closure(Db, array<string, mixed>): ?array<string, array<string, mixed>> $override
     *        line id => the cost to fix on it now; or a function that works it out under the locks from the stored body
     * @param bool $keepOthers CW-1153 (the Codex review of bd9104d, H4): every stored line NOT in the override keeps its stored row exactly (its
     *        cost, source, time, units, owner): a scoped re-cost changes the lines it names and nothing else (apply()).
     */
    public function recompute(int $channelId, string $ref, array|\Closure $override = [], bool $keepOthers = false): bool
    {
        // CW-1145 (HY7): the ERP sales import, the re-cost ... CW-1230 (MC2): a money channel's orders are worked out again like a website's
        self::moneyOrRefuse($this->db, $channelId);
        $this->deferred = false;
        $intake = null;
        $this->paypalOrders = [];
        $done = false;
        try {
            $done = $this->guarded($channelId, $ref, null, function () use ($channelId, $ref, $override, $keepOthers, &$intake): bool {
                return $this->db->transaction(function (Db $db) use ($channelId, $ref, $override, $keepOthers, &$intake): bool {
                    // The snapshot worked out last (the one the order's rows say): a batch tool checks and writes against the same version (a newer one
                    // waiting in the queue is worked out after it by the money job; the Codex check of c48683e). Only money writers, each holding the
                    // order's guards, write order_snapshot; the API never touches it.
                    $json = $db->value('SELECT CAST(body AS CHAR) FROM order_snapshot WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $ref]);
                    if ($json === null) {
                        return false;
                    }
                    // A batch tool's costs wait while a newer snapshot of the order waits for the money job: they are worked out against the version the
                    // order's rows say, and a newer one could move its payment out of what the tool checked (the Codex check of c48683e). The tool
                    // says so; run it again after the job.
                    if ($override instanceof \Closure && $db->value('SELECT 1 FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = ? AND failed = 0',
                        [$channelId, $ref]) !== null) {
                        $this->deferred = true;
                        return false;
                    }
                    $body = json_decode((string) $json, true, 64, JSON_THROW_ON_ERROR);
                    // A batch tool works its costs out here, under the order's locks, from what is stored now (the Codex review of 92efa82, a11/b11).
                    $o = $override instanceof \Closure ? $override($db, $body) : $override;
                    if ($o !== null) {
                        $this->apply($db, $channelId, $ref, $body, Clock::db(($this->clock)()), $o, $keepOthers);
                    }
                    // The commit boundary of a batch tool's costs (the Codex check of 2b718e7): the order's intake lock taken without a wait
                    // (the API storing a snapshot of it right now: left for later) and the queue read again under it, so a correction the API
                    // stored while the tool worked is seen, and one it stores from now waits for this commit only (never for the work).
                    // CW-1153 (the last fix round, H3): ALSO when the tool has nothing left to write: a correction stored while it worked the order
                    // out is said (`deferred`), so a re-cost never reports done while a correction that keeps the old fixed cost waits.
                    if ($override instanceof \Closure) {
                        if ($intake === null) {
                            $name = self::intakeLockName($channelId, $ref);
                            if ((int) $db->value('SELECT GET_LOCK(?, 0)', [$name]) !== 1) {
                                throw new CwException('deferred', 'the API is storing a snapshot of this order', 409);
                            }
                            $intake = $name;
                        }
                        if ($db->value('SELECT 1 FROM order_snapshot_queue WHERE channel_id = ? AND order_ref = ? AND failed = 0', [$channelId, $ref]) !== null) {
                            throw new CwException('deferred', 'a newer snapshot of this order waits for the money job', 409);
                        }
                    }
                    return $o !== null;
                });
            });
        } catch (CwException $e) {
            if ($e->errorCode !== 'deferred') {
                throw $e;
            }
            $this->deferred = true;
            return false;
        } finally {
            if ($intake !== null) {
                try {
                    $this->db->value('SELECT RELEASE_LOCK(?)', [$intake]);
                } catch (\Throwable) {
                    // the connection is gone: MySQL released it with the session
                }
            }
        }
        // the PayPal work of the orders it queued only once the order's intake lock is let go (round 6, the lead's decision 12, PPF76): the API
        // storing a snapshot of this order waits about a second for that lock, never for a chargeback's decision
        if ($done) {
            $this->paypalAfter();
        }
        return $done;
    }

    /**
     * CW-1153 (the Codex review of bd9104d, M6 and H1): the owners of an order's STORED lines read again from the periods at its paid time
     * (ownerPlan()), and only its lines' item_owner, its own_* figures and its day summaries (by the same difference, ProfitDays::change) written.
     * Nothing is replayed: no snapshot, cost, unit or reservation is read, so no cost, unit, sale or refund moves, only the split of the stored
     * figures between ours and the shop's own (a refund the release before stored without its own share is split again here too). Under the
     * order's guards, in a transaction of its own (or the caller's). A lock wait (another money writer on the order) is thrown, `busy`.
     *
     * @return bool true when something was written (false: nothing to do, or no such order)
     */
    public function reown(int $channelId, string $ref): bool
    {
        return $this->guarded($channelId, $ref, null, function () use ($channelId, $ref): bool {
            return $this->db->transaction(function (Db $db) use ($channelId, $ref): bool {
                $cur = $db->one('SELECT day, parent_ref FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
                $day = $cur['day'] ?? null;
                // CW-1198 (the tester's check of F2, M1): a RE-SEND's split moves its first order's "sold at a loss" (Profit by order deducts only
                // CW's share of a re-send): that first order's day is locked too, its row held and its re-send figures read BEFORE the change
                $root = ($cur['parent_ref'] ?? null) === null ? null : self::rootOf($db, $channelId, (string) $cur['parent_ref']);
                $rootDay = $root === null ? null : $db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, $root]);
                // The swap release, round 2 (A4, Codex r2 7): a replacement's owner corrected moves its original's swap figures (ours / the shop's own)
                // and "sold at a loss": its swap partners (their guards are held: guarded()), their days and their chains' first orders, as apply()
                $swapPartners = SaleSwaps::partners($db, $channelId, $ref);
                $swapDays = $swapPartners === [] ? ['paid' => [], 'facts' => []] : SaleSwaps::lockDays($db, $channelId, $swapPartners);
                $swapRoots = [];
                $swapRootDays = [];
                foreach ($swapPartners as $sp) {
                    $r0 = self::rootOf($db, $channelId, $sp);
                    if (strcasecmp($r0, $sp) !== 0 && strcasecmp($r0, $ref) !== 0) {
                        $swapRoots[strtolower($r0)] = $r0;
                        $swapRootDays[] = $db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, $r0]);
                    }
                }
                // CW-1198 (D1, E4: ONE lock order for every writer: the daily facts' locks first, then the day guards): the facts' locks of its day
                // (its "sold at a loss" is ours: it moves with the split) and its first order's, then the day guard, as apply() (before any row of
                // the order); only this order's writer, holding its guards, moves its day
                $factLocked = OwnerDayFacts::lock($db, $channelId, [$day === null ? null : (string) $day, $rootDay === null ? null : (string) $rootDay,
                    ...$swapDays['facts'], ...array_map(static fn (mixed $d): ?string => $d === null ? null : (string) $d, $swapRootDays)]);
                $paidLocked = array_values(array_unique(array_filter([$day === null ? null : (string) $day, ...$swapDays['paid']], static fn (?string $d): bool => $d !== null)));
                ProfitDays::guard($db, $channelId, $paidLocked);
                $p = self::ownerPlan($db, $channelId, $ref, true);
                if ($p === null || !$p['due']) {
                    return false;
                }
                $rsBefore = null;
                if ($root !== null) {
                    $db->value('SELECT order_ref FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $root]);
                    $rsBefore = self::resendFigures($db, $channelId, $root);
                }
                // (round 2, A4: the re-send figures the swap partners' and their roots' facts were last written with, before any write)
                $rsSeen = $root === null ? [] : [strtolower($root) => $rsBefore];
                foreach ($swapRoots as $k => $r0) {
                    $db->value('SELECT order_ref FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $r0]);
                    $rsSeen[$k] ??= self::resendFigures($db, $channelId, $r0);
                }
                foreach ($swapPartners as $sp) {
                    if (!isset($rsSeen[strtolower($sp)]) && $db->value('SELECT 1 FROM sale_order WHERE channel_id = ? AND order_ref = ? AND parent_ref IS NULL '
                        . 'AND (resends > 0 OR resend_cost <> 0)', [$channelId, $sp]) !== null) {
                        $rsSeen[strtolower($sp)] = self::resendFigures($db, $channelId, $sp);
                    }
                }
                $old = $p['order'];
                $ref = (string) $old['order_ref'];
                foreach ([0, $channelId] as $owner) {
                    $ids = array_keys(array_filter($p['moves'], static fn (?int $o): bool => ($o ?? 0) === $owner));
                    foreach (array_chunk($ids, 500) as $chunk) {
                        $db->exec('UPDATE sale_line SET item_owner = ? WHERE channel_id = ? AND order_ref = ? AND line_id IN (' . self::marks($chunk) . ')',
                            [$owner === 0 ? null : $owner, $channelId, $ref, ...array_map('strval', $chunk)]);
                    }
                }
                $sh = $p['share'];
                $db->exec('UPDATE sale_order SET own_units = ?, own_sale_ex = ?, own_refund_ex = ?, own_cost = ?, own_no_cost = ? WHERE channel_id = ? AND order_ref = ?',
                    [$sh['own_units'], $sh['own_sale_ex'], $sh['own_refund_ex'], $sh['own_cost'], $sh['own_no_cost'], $channelId, $ref]);
                $delivery = DeliveryBills::orderCost($db, $channelId, $ref);
                $fee = PaypalFees::orderFee($db, $channelId, $ref);
                // its card fee (0084, GPF4) stays the shop's and on its day: the same before and after (VB10); none read for an order that is no card
                // order (M8)
                $gp = ($old['gateway'] ?? '') === GpFees::GATEWAY ? GpFees::orderFee($db, $channelId, $ref) : ['fee' => 0, 'est' => 0];
                // (round 2, A4: its swap figures and its partners' worked out again from the lines as they are now: SaleSwaps::settle with the
                // snapshot worked out last, which re-syncs nothing new; nothing near a swap: returned as it is)
                $newO = array_merge($old, $sh);
                $newL = $p['new_lines'];
                $json = $swapPartners === [] && (int) ($old['swap_kept'] ?? 0) === 0 && (int) ($old['swap_only'] ?? 0) === 0 ? null
                    : $db->value('SELECT CAST(body AS CHAR) FROM order_snapshot WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
                if ($json !== null) {
                    $body = json_decode((string) $json, true, 64, JSON_THROW_ON_ERROR);
                    [$newO, $newL] = SaleSwaps::settle($db, $channelId, $ref, $body, Clock::db(($this->clock)()), $swapPartners, $paidLocked, $factLocked, $newO, $newL, $rsSeen);
                }
                ProfitDays::change($db, $channelId, ProfitDays::orderShare($old, $p['lines'], $delivery, $fee, $gp),
                    ProfitDays::orderShare($newO, $newL, $delivery, $fee, $gp));
                // (OV18, the final review of the release: the settle above can re-resolve a swap and move a line's swap_kept, so "sent in part, rest
                // refunded" moves too: its lines before and now with its parcels as stored - written only under the order's guards, held here - the
                // same on both sides, so only its paid day's figures can move, under that day's facts lock)
                $parcels = $db->all('SELECT parcel_ref, label_at, is_partial, removed_at FROM sale_parcel WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
                OwnerDayFacts::change($db, $channelId, OwnerDayFacts::ofOrder($old, $parcels, $p['lines'], OwnerDayFacts::atLoss($db, $channelId, $old, $p['lines'])),
                    OwnerDayFacts::ofOrder($newO, $parcels, $newL, OwnerDayFacts::atLoss($db, $channelId, $newO, $newL)));
                // ... and its first order's facts from the re-send figures before to those after (M1), and the swap partners' chains' (A4)
                if ($root !== null) {
                    self::refreshParent($db, $channelId, $root, $factLocked, $rsSeen[strtolower($root)] ?? $rsBefore);
                }
                foreach ($swapRoots as $k => $r0) {
                    if ($root === null || strcasecmp($r0, $root) !== 0) {
                        self::refreshParent($db, $channelId, $r0, $factLocked, $rsSeen[$k] ?? null);
                    }
                }
                return true;
            });
        });
    }

    /**
     * What the periods say an order's stored lines' owners are (at its paid time; none while it is not paid) and the own figures that follow from
     * its stored lines and its stored order-level refund (ownShare()); `due` when a line's owner or a stored own figure differs. With $lock: the
     * order's rows FOR UPDATE and its items' rows FOR SHARE (lockItems(), M11) first, as reown() writes them; without: a read only (a dry run).
     *
     * @return array{order: array<string, mixed>, lines: array<string, array<string, mixed>>, new_lines: array<string, array<string, mixed>>,
     *         moves: array<string, ?int>, share: array<string, int>, due: bool, waiting: bool}|null moves: line id => its owner now
     */
    public static function ownerPlan(Db $db, int $channelId, string $ref, bool $lock): ?array
    {
        $for = $lock ? ' FOR UPDATE' : '';
        $old = $db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ?' . $for, [$channelId, $ref]);
        if ($old === null) {
            return null;
        }
        $ref = (string) $old['order_ref'];
        $lines = [];
        foreach ($db->all('SELECT * FROM sale_line WHERE channel_id = ? AND order_ref = ?' . $for, [$channelId, $ref]) as $r) {
            $lines[strtolower((string) $r['line_id'])] = $r;
        }
        $paid = $old['paid_at'] === null ? null : (string) $old['paid_at'];
        $skus = array_values(array_unique(array_map('intval', array_filter(array_column($lines, 'sku_id'), static fn ($s): bool => $s !== null))));
        if ($lock && $paid !== null) {
            self::lockItems($db, $skus);
        }
        $periods = $paid === null ? [] : \CW\Items\ItemOwners::periods($db, $skus);
        $new = [];
        $moves = [];
        $waiting = false;
        foreach ($lines as $k => $r) {
            $o = \CW\Items\ItemOwners::ownerAt($periods, $r['sku_id'] === null ? null : (int) $r['sku_id'], $paid);
            $want = $o === $channelId ? $o : null;
            $has = $r['item_owner'] === null ? null : (int) $r['item_owner'];
            if ($want !== $has) {
                $moves[(string) $r['line_id']] = $want;
            }
            $new[$k] = array_merge($r, ['item_owner' => $want]);
            if ($paid !== null && $r['removed_at'] === null && $r['cost_source'] === null && (int) $r['units'] > 0 && (int) $r['restocked'] === 0) {
                $waiting = true;
            }
        }
        $share = self::ownShare($new, (int) $old['order_refund_ex']);
        $stale = false;
        foreach ($share as $f => $v) {
            $stale = $stale || (int) $old[$f] !== $v;
        }
        return ['order' => $old, 'lines' => $lines, 'new_lines' => $new, 'moves' => $moves, 'share' => $share, 'due' => $moves !== [] || $stale, 'waiting' => $waiting];
    }

    /**
     * CW-1153 (the Codex review of bd9104d, M11): the items' rows FOR SHARE in id order, before their periods are read for a sale: a mark or a
     * removal (ItemOwners, the row FOR UPDATE, its time read under it) being written is waited for. Shared with the reservations' own reads of
     * those rows (Reservations::lockSkus, FOR SHARE); no writer that holds an item's row FOR UPDATE waits for an order's rows.
     *
     * @param list<int> $skuIds
     */
    public static function lockItems(Db $db, array $skuIds): void
    {
        $skuIds = array_values(array_unique(array_map('intval', $skuIds)));
        sort($skuIds);
        foreach (array_chunk($skuIds, 500) as $chunk) {
            $db->all('SELECT id FROM sku WHERE id IN (' . self::marks($chunk) . ') ORDER BY id FOR SHARE', $chunk);
        }
    }

    /**
     * Works one order out from its (normalised) snapshot, inside the caller's transaction, with the order_snapshot row locked.
     *
     * @param array<string, mixed> $body SnapshotBody::parse()'s shape
     * @param array<string, array{e4: ?int, source: string, by: string, sku?: int, upi?: int}> $override line id => the cost to fix on it now
     *        (and, for a line that had no item, the item it is costed as)
     * @param bool $keepOthers a stored line not in $override keeps its stored row as it is (recompute(); H4): the order's totals and day
     *        summaries then follow from the lines as they end up
     */
    public function apply(Db $db, int $channelId, string $ref, array $body, string $now, array $override = [], bool $keepOthers = false): void
    {
        // CW-1230 (MC2, MC5, MC12): a money channel's order (its lines' items by their CW code, never a reservation unit or a listing; its
        // payment fee); an orders_only channel whose money was switched off since its snapshot was taken is refused here (HY7). A website: null.
        $money = self::moneyChannel($db, $channelId);
        if ($money !== null) {
            // round 2 (Codex 1, A-H3): the money cutoff again where the money is written: the switch's day read under a SHARED lock (a change of it
            // being saved, Settings::change holds its row, is waited for, and waits for this order: the two never cross, and the setting's rule then
            // sees this order), and an order placed before it is refused (the API answered out_of_range before; one queued before the day moved,
            // or a day file, never gets in)
            $day = $db->value('SELECT JSON_UNQUOTE(value_json) FROM app_setting WHERE setting_key = ? FOR SHARE', [\CW\ChannelKind::MONEY_FROM . $money['code']]);
            // (the locked read is the newest committed value: a plain read of this transaction could be an older snapshot)
            if (!is_string($day) || preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $day) !== 1) {
                \CW\ChannelKind::refuse($db, $channelId, 'given an order snapshot'); // switched off meanwhile (HY7)
            }
            $money['day'] = (string) $day;
            if (self::beforeMoneyFrom($money['day'], $body['placed_at'] === null ? null : (string) $body['placed_at'])) {
                // round 3 (Codex 2, A3-M1): kept apart as DEFERRED on its queue row (error DEFERRED_CUTOFF), never lost: the money job takes it again by
                // itself once the day moves back to it (requeueDeferred(); the shop was answered `stored` and will not send it again)
                throw new CwException(self::DEFERRED_CUTOFF, "the order was placed before the shop's money day {$money['day']}: kept waiting until the day is moved back", 409);
            }
        }
        // A batch tool's costs by line id without case (as the line's key compares).
        $override = array_change_key_case($override, CASE_LOWER);
        // The days it moves (E4: the daily facts' locks first, then the day guards, before any row of the order; the order a rebuild keeps too):
        // the day the order counted on (only this order's writer, holding its guard, changes it) and the day it counts on now.
        $cur = $db->one('SELECT day, gateway, parent_ref FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
        $oldDay = $cur['day'] ?? null;
        $newDay = $body['paid_at'] === null ? null : ReportRefresh::ukDay((string) $body['paid_at']);
        // CW-1198 (0088, docs/decisions.md OV17): the Dashboard's daily facts move on the label days of the order's parcels (before and now: its
        // follow-ups) and on the paid day of the first order of its chain (its re-send figures): those days' facts lock too, in day order, so a
        // rebuild or the backfill of one of them never misses this write
        $factDays = OwnerDayFacts::labelDays([...$db->all('SELECT label_at FROM sale_parcel WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]),
            ...array_map(static fn (array $p): array => ['label_at' => $p['label_at'] ?? null], $body['parcels'] ?? [])]);
        foreach ([$cur['parent_ref'] ?? null, $body['parent_ref'] ?? null] as $p) {
            if ($p !== null) {
                $rootDay = $db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, self::rootOf($db, $channelId, (string) $p)]);
                if ($rootDay !== null) {
                    $factDays[] = (string) $rootDay;
                }
            }
        }
        // The swap release (docs/decisions.md SW8): the orders whose swap figures move with this one's (their guards are held: guarded()), their paid
        // days and their parcels' label days locked with this order's, in the same calls (one day order), before any row
        $swapPartners = SaleSwaps::partners($db, $channelId, $ref, [$body]);
        $swapDays = $swapPartners === [] ? ['paid' => [], 'facts' => []] : SaleSwaps::lockDays($db, $channelId, $swapPartners);
        $factDays = [...$factDays, ...$swapDays['facts']];
        // round 1 (Codex 3): a partner that is a re-send has its chain's first order worked out again too (its re-send cost holds the partner's
        // swap figures): its guard is held (guarded()), its paid day's facts lock taken with the others
        $swapRoots = [];
        foreach ($swapPartners as $sp) {
            $root = self::rootOf($db, $channelId, $sp);
            if (strcasecmp($root, $sp) !== 0 && strcasecmp($root, $ref) !== 0) {
                $swapRoots[strtolower($root)] = $root;
                $rootDay = $db->value('SELECT day FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, $root]);
                if ($rootDay !== null) {
                    $factDays[] = (string) $rootDay;
                }
            }
        }
        // A card order (before or now): Global Payments' first days held before ANY lock of its days (0084; the check of 513fa3d, M4), so a snapshot
        // that waits for one being saved holds no lock of its day meanwhile (the other orders of the day go on); the card fee reads them under it.
        if (($body['gateway'] ?? null) === GpFees::GATEWAY || ($cur['gateway'] ?? null) === GpFees::GATEWAY) {
            GpFees::holdFirstDays($db);
        }
        // CW-1198 (D1, E4: ONE lock order for every writer: the card fees' first days, then the daily facts' locks, then the day guards): the facts'
        // own lock of every day they move on, in day order (a label day with no trading row gets no profit_day row), before any day guard: waiting
        // for an old label day a backfill holds, it holds no guard of today, so the other snapshots of today go on
        $factLocked = OwnerDayFacts::lock($db, $channelId, [$oldDay === null ? null : (string) $oldDay, $newDay, ...$factDays]);
        $paidLocked = array_values(array_unique(array_filter([$oldDay === null ? null : (string) $oldDay, $newDay, ...$swapDays['paid']],
            static fn (?string $d): bool => $d !== null)));
        ProfitDays::guard($db, $channelId, $paidLocked);
        $old = $db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $ref]);
        if ($old !== null) {
            // The order's own ref as stored (the key compares without case): a snapshot sent as ord1 of ORD1 writes its new lines under ORD1, so
            // the rebuild and every PHP comparison find them with their order (the second final review of 3c31d94, a-M8, c-M7, PR132).
            $ref = (string) $old['order_ref'];
        }
        $oldLines = [];
        // Keyed without case, as the table's key compares (L1 then l1 is the same line, never one removed and one new: the Codex check of
        // c48683e).
        foreach ($db->all('SELECT * FROM sale_line WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $ref]) as $r) {
            $oldLines[strtolower((string) $r['line_id'])] = $r;
        }
        // CW-1198 (Codex 9, its re-check): the first order(s) of the chain(s) this one is (or was) in, held from here (their rows, in ref order) and
        // their re-sends' figures BEFORE this order is written: "sold at a loss" splits a re-send by whose goods were re-sent, so their facts move
        // from what they counted (these figures) to what they count after (refreshParent); another re-send of the same chain waits here
        $rsBefore = [];
        foreach ([$old['parent_ref'] ?? null, $body['parent_ref'] ?? null] as $p) {
            if ($p !== null) {
                $root = self::rootOf($db, $channelId, (string) $p);
                $rsBefore[strtolower($root)] = $root;
            }
        }
        // round 1 (Codex 3): with them, the first orders of the swap partners' chains (refreshed after the swap work), and the partners themselves
        // and this order when they have re-sends: what each one's daily facts were last written with ($rsSeen, followed by every write below)
        foreach ($swapRoots as $k => $root) {
            $rsBefore[$k] = $root;
        }
        ksort($rsBefore, SORT_STRING);
        foreach ($rsBefore as $k => $root) {
            $db->value('SELECT order_ref FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $root]);
            $rsBefore[$k] = self::resendFigures($db, $channelId, $root);
        }
        $rsSeen = $rsBefore;
        if ($old !== null && $old['parent_ref'] === null && ((int) $old['resends'] > 0 || (int) $old['resend_cost'] !== 0) && !isset($rsSeen[strtolower($ref)])) {
            $rsSeen[strtolower($ref)] = self::resendFigures($db, $channelId, $ref);
        }
        foreach ($swapPartners as $sp) {
            // (the final review, F12: the same test as reown(): re-sends that count units OR cost something)
            if (!isset($rsSeen[strtolower($sp)]) && $db->value('SELECT 1 FROM sale_order WHERE channel_id = ? AND order_ref = ? AND parent_ref IS NULL '
                . 'AND (resends > 0 OR resend_cost <> 0)', [$channelId, $sp]) !== null) {
                $rsSeen[strtolower($sp)] = self::resendFigures($db, $channelId, $sp);
            }
        }
        // this order's own: what its facts were written with (null: none, or no re-sends: read when needed, as before)
        $rsSeenOwn = $rsSeen[strtolower($ref)] ?? null;
        $ids = array_map(static fn (array $l): string => (string) $l['line_id'], $body['lines']);
        self::foreignLines($db, $channelId, $ref, $ids);
        $vatBp = $old !== null ? (int) $old['vat_bp'] : $this->settings->vatBp();
        $paid = $body['paid_at'];
        $day = $paid === null ? null : ReportRefresh::ukDay((string) $paid);

        // The CW item of each line: the unit's own at the sale, else the listing's link now (an item fixed with its cost stays). CW-1230 (MC5): a
        // money channel's line names its CW item code; its unit ids (W<woo id>.<line>.<n>) are never its line ids: its units are read only for what
        // came back (CW-1327, RW2)
        $units = [];
        foreach ($money !== null ? [] : array_chunk($ids, 500) as $chunk) {
            foreach ($db->all('SELECT u.unit_id, u.listing_id, u.sku_id, u.units_per_item, u.state, r.order_ref FROM reservation_unit u JOIN reservation r ON r.id = u.reservation_id '
                . 'WHERE u.channel_id = ? AND u.unit_id IN (' . self::marks($chunk) . ')', [$channelId, ...$chunk]) as $r) {
                if (strcasecmp((string) $r['order_ref'], $ref) !== 0) {
                    // The unit id is a unit of another order of the store in CW (the Codex review of 92efa82, b6): refused whole. Compared without
                    // case, as the database does (a reservation of vpg42 is order VPG42's: the second final review of 3c31d94, a-HIGH4, PR132).
                    $i = self::indexOf($ids, (string) $r['unit_id']);
                    throw new CwException('bad_snapshot', "line {$r['unit_id']} is a unit of another order", 400, ['field' => "lines[{$i}].line_id"]);
                }
                $units[strtolower((string) $r['unit_id'])] = $r;
            }
        }
        $variants = array_values(array_unique(array_map(static fn (array $l): string => (string) $l['variant_id'], $body['lines'])));
        $listings = [];
        // CW-1230 (MC5): a money channel's line is the item whose code it names, read by its code (uq_sku_code); a code that is no CW item, or an
        // item merged into another (its code is not the item sold any more), leaves the line with no item, as a website's unlinked listing
        $byCode = $money === null ? [] : self::itemsByCode($db, $variants);
        foreach ($money !== null ? [] : array_chunk($variants, 500) as $chunk) {
            foreach ($db->all('SELECT id, external_variant_id, sku_id, units_per_item, status FROM channel_listing WHERE channel_id = ? AND external_variant_id IN ('
                . self::marks($chunk) . ')', [$channelId, ...$chunk]) as $r) {
                $listings[strtolower((string) $r['external_variant_id'])] = $r;
            }
        }
        $back = $money === null ? [] : MoneyReturns::lines($db, $channelId, $ref, $body['lines']);
        $lines = [];
        $toCost = [];
        foreach ($body['lines'] as $l) {
            $id = (string) $l['line_id'];
            $prev = $oldLines[strtolower($id)] ?? null;
            // round 2 (Codex 1, A-M4): a money channel's line that now names ANOTHER CW code (the history's code, then the shop's own at the sale)
            // is another item: it is resolved and costed again from its new code (never the old item's cost on the new code)
            $recode = $money !== null && $prev !== null && strcasecmp((string) $prev['variant_id'], (string) $l['variant_id']) !== 0;
            $fixed = !$recode && $prev !== null && $prev['cost_source'] !== null;
            // A line stored on a paid order keeps the item, listing and units it was resolved to then, also while its cost waits for the
            // cost job (the Codex review of 57d98ad, N7).
            $resolved = $fixed || (!$recode && $prev !== null && $prev['day'] !== null && $prev['removed_at'] === null);
            $u = $units[strtolower($id)] ?? null;
            $li = $listings[strtolower((string) $l['variant_id'])] ?? null;
            if (isset($override[strtolower($id)]['sku'])) {
                // A deliberate re-cost of a line that had no item: the item its listing is linked to now (RecostSales).
                $sku = (int) $override[strtolower($id)]['sku'];
                $upi = (int) ($override[strtolower($id)]['upi'] ?? 1);
                $listing = $li === null ? ($prev['listing_id'] ?? null) : (int) $li['id'];
            } elseif ($resolved) {
                $sku = $prev['sku_id'] === null ? null : (int) $prev['sku_id'];
                $upi = (int) $prev['units_per_item'];
                $listing = $prev['listing_id'] === null ? null : (int) $prev['listing_id'];
            } elseif ($u !== null) {
                $sku = $u['sku_id'] === null ? null : (int) $u['sku_id'];
                $upi = (int) $u['units_per_item'];
                $listing = (int) $u['listing_id'];
            } elseif ($money !== null) {
                $sku = $byCode[strtoupper((string) $l['variant_id'])] ?? null; // MC5: one CW unit a line (D3), no listing
                $upi = 1;
                $listing = null;
            } else {
                $linked = $li !== null && in_array((string) $li['status'], ['mapped', 'quarantined'], true) && $li['sku_id'] !== null;
                $sku = $linked ? (int) $li['sku_id'] : null;
                $upi = $li === null ? 1 : (int) $li['units_per_item'];
                $listing = $li === null ? null : (int) $li['id'];
            }
            $restocked = $u !== null ? (string) $u['state'] === 'returned' : isset($back[$id]);
            $lines[strtolower($id)] = ['l' => $l, 'prev' => $prev, 'fixed' => $fixed, 'sku' => $sku, 'upi' => max(1, $upi), 'listing' => $listing, 'restocked' => $restocked];
            if ($paid !== null && !$fixed && !isset($override[strtolower($id)]) && $sku !== null) {
                $toCost[] = $sku;
            }
        }
        $costs = $paid === null || $toCost === [] ? [] : $this->costs->at($toCost, (string) $paid);
        // CW-1153 (docs/decisions.md VB9): whose goods each line sold, fixed from the periods at the order's PAID time (never today's list): the
        // shop's own when its item was that shop's own then and the shop sold it; ours otherwise. Read again with every snapshot and re-cost, so
        // it always says what the periods say (they are never rewritten).
        // Read under the items' rows (the Codex review of bd9104d, M11): a mark or removal being written on one of them (ItemOwners, FOR UPDATE,
        // its time taken under that row) is waited for, so this sale is either before it or sees it.
        $ownerSkus = array_values(array_unique(array_filter([...array_column($lines, 'sku'),
            ...array_map(static fn (array $r): ?int => $r['sku_id'] === null ? null : (int) $r['sku_id'], $oldLines)], static fn ($s): bool => $s !== null)));
        if ($paid !== null) {
            self::lockItems($db, $ownerSkus);
        }
        $owners = $paid === null ? [] : \CW\Items\ItemOwners::periods($db, $ownerSkus);

        $newLines = [];
        foreach ($lines as $key => $x) {
            if ($keepOthers && $x['prev'] !== null && !isset($override[$key])) {
                $newLines[$key] = $x['prev']; // a scoped re-cost (H4): a line it does not name stays exactly as stored
                continue;
            }
            if ($keepOthers && $x['prev'] !== null && isset($override[$key]) && !isset($override[$key]['sku']) && $paid !== null) {
                // ... and a line it names gets its COST only (the final review of 2d13f32, H10): its stored units, sale and restock state stay
                // (a unit back in stock since is the returns path's to count, which moves the sale too); its owner as the periods say.
                $prev = $x['prev'];
                $e4 = $override[$key]['source'] === 'none' ? null : $override[$key]['e4'];
                $newLines[$key] = array_merge($prev, [
                    'unit_cost_e4' => $e4, 'cost_source' => $override[$key]['source'], 'costed_by' => $override[$key]['by'], 'cost_at' => $now,
                    'cost' => ProfitMath::lineCost((int) $prev['cancelled'] === 0, (int) $prev['units'], $e4, (int) $prev['restocked'] === 1),
                    'updated_at' => $now,
                    'item_owner' => ($o = \CW\Items\ItemOwners::ownerAt($owners, $prev['sku_id'] === null ? null : (int) $prev['sku_id'], (string) $paid)) === $channelId ? $o : null,
                ]);
                continue;
            }
            $l = $x['l'];
            $id = (string) $l['line_id'];
            // RW2: a money channel's row keeps its sale when its goods come back. The shop's refunds add up over the order (a row refunded above
            // what it was sold for takes its multibuy share off here), so PR145's "never below 0" would count money that was given back
            $m = ProfitMath::line($l, $x['upi'], $x['restocked'] && $money === null, $vatBp);
            if ($body['parent_ref'] !== null) {
                // A clone (a re-send, a replacement): the price staff left on it is never money in; its units and cost count as before (the
                // owner, 21 Nov 2026, PR129).
                $m['sale_inc'] = 0;
                $m['sale_ex'] = 0;
            }
            $prev = $x['prev'];
            $e4 = null;
            $source = null;
            $by = null;
            $costAt = null;
            if (isset($override[$key]) && $paid !== null) {
                $e4 = $override[$key]['e4'];
                $source = $override[$key]['source'];
                $by = $override[$key]['by'];
                $costAt = $now;
            } elseif ($x['fixed']) {
                $e4 = $prev['unit_cost_e4'] === null ? null : (int) $prev['unit_cost_e4'];
                $source = (string) $prev['cost_source'];
                $by = (string) $prev['costed_by'];
                $costAt = (string) $prev['cost_at'];
            } elseif ($paid !== null) {
                $c = $x['sku'] === null ? ['e4' => null, 'source' => 'none'] : ($costs[$x['sku']] ?? ['e4' => null, 'source' => 'none']);
                if ($c['source'] !== ItemCosts::PENDING) {
                    // Fixed now. Pending (the cost job has not reached the paid time): left open for PendingCosts.
                    $e4 = $c['e4'];
                    $source = $c['e4'] === null ? 'none' : $c['source'];
                    $by = 'sale';
                    $costAt = $now;
                }
            }
            if ($source === 'none') {
                $e4 = null;
            }
            $newLines[$key] = [
                'channel_id' => $channelId, 'line_id' => $id, 'order_ref' => $ref, 'variant_id' => (string) $l['variant_id'], 'listing_id' => $x['listing'],
                'sku_id' => $x['sku'], 'units_per_item' => $x['upi'], 'qty' => (int) $l['qty'], 'units' => $m['units'], 'price_inc' => (int) $l['price_inc'],
                'discount_inc' => (int) $l['discount_inc'], 'refund_inc' => (int) $l['refund_inc'], 'cancelled' => $l['cancelled'] ? 1 : 0, 'is_free' => $l['free'] ? 1 : 0,
                'restocked' => $x['restocked'] ? 1 : 0, 'sale_inc' => $m['sale_inc'], 'sale_ex' => $m['sale_ex'], 'unit_cost_e4' => $e4,
                'cost' => ProfitMath::lineCost($m['counts'], $m['units'], $e4, $x['restocked']), 'cost_source' => $source, 'costed_by' => $by,
                'cost_at' => $costAt, 'day' => $day, 'removed_at' => null, 'updated_at' => $now,
                'item_owner' => ($o = \CW\Items\ItemOwners::ownerAt($owners, $x['sku'], $paid === null ? null : (string) $paid)) === $channelId ? $o : null,
                // the swap release (SW3): a line worked out from its snapshot keeps no sale of a swap; SaleSwaps::settle gives it back while a resolved
                // link names it
                'swap_kept' => 0,
            ];
        }
        // A line gone from this snapshot: kept, counts nothing.
        foreach ($oldLines as $id => $r) {
            if (isset($newLines[$id])) {
                continue;
            }
            if ($keepOthers) {
                $newLines[$id] = $r; // H4: as stored
                continue;
            }
            $newLines[$id] = ['units' => 0, 'sale_inc' => 0, 'sale_ex' => 0, 'cost' => 0, 'day' => $day, 'updated_at' => $now,
                'removed_at' => $r['removed_at'] ?? $now,
                'item_owner' => ($o = \CW\Items\ItemOwners::ownerAt($owners, $r['sku_id'] === null ? null : (int) $r['sku_id'], $paid === null ? null : (string) $paid))
                    === $channelId ? $o : null] + $r;
        }

        $order = self::totals($body, $newLines, $vatBp) + [
            'channel_id' => $channelId, 'order_ref' => $ref, 'order_no' => (string) $body['order_no'], 'status' => (string) $body['status'],
            'placed_at' => $body['placed_at'], 'paid_at' => $paid, 'day' => $day, 'gateway' => (string) $body['gateway'], 'currency' => 'GBP',
            'parent_ref' => $body['parent_ref'], 'sub_of' => $body['sub_of'] ?? null, 'vat_bp' => $vatBp, 'snapshot_version' => (int) $body['version'],
            'first_at' => $old === null ? $now : (string) $old['first_at'], 'updated_at' => $now,
            // CW-1147 (0104, docs/decisions.md RPL2): what this snapshot's `replacement` object says (NULL without one: the newest worked-out snapshot
            // is what the order says). Never money: no figure, day summary or margin reads them.
            'repl_kind' => $body['replacement']['kind'] ?? null, 'repl_reason' => $body['replacement']['reason'] ?? null,
            'repl_of' => $body['replacement']['of'] ?? null,
        ];
        // CW-1230 (0094, MC12, MC13): a money channel's payment fee of the order, decided from this snapshot (the shop's own figure, else the
        // shop's rate setting now x what was charged); every other order 0 / 0 / NULL, as the columns' defaults (its figures never move)
        $order += MoneyFees::forOrder($db, $money['code'] ?? null, $body, (int) $order['grand_inc'], $day, $body['parent_ref'] !== null);
        // Its re-sends (the cost that belongs to it), as stored now: every replacement of its chain (a replacement of a replacement too) when it
        // is a first order; none when it is a replacement itself: theirs go on the first order of the chain (the owner's rule; the second final
        // review of 3c31d94, a-M9, c-M6, PR143).
        $rs = $body['parent_ref'] !== null ? ['n' => 0, 'c' => 0, 'nc' => 0, 'open' => 0] : self::resendFigures($db, $channelId, $ref);
        $order['resends'] = (int) $rs['n'];
        $order['resend_cost'] = (int) $rs['c'];
        // The swap release (SW3-SW6): its swap figures as stored (SaleSwaps::settle below works them out again when a swap is near this order)
        foreach (['swap_kept', 'swaps', 'swap_cost', 'swap_open', 'swap_only'] as $f) {
            $order[$f] = (int) ($old[$f] ?? 0);
        }
        // No margin while some units have no buying price or wait for it (a figure that is not known is never ranked: the Codex review of
        // 57d98ad, c6); the screens say it is incomplete.
        $order['margin_bp'] = self::marginOf($db, $channelId, $order, $newLines, $rs);

        self::upsert($db, 'sale_order', [$order], ['channel_id', 'order_ref', 'first_at']);
        foreach (array_chunk(array_values($newLines), 200) as $chunk) {
            self::upsert($db, 'sale_line', array_map(static fn (array $r): array => self::lineRow($r), $chunk), ['channel_id', 'line_id', 'order_ref']);
        }
        // A line id another order of the store stored at the same moment (its row was new to both checks above): never taken over (the
        // Codex review of 92efa82, b7): the upsert kept its order, and the whole snapshot is refused (rolled back).
        foreach (array_chunk($ids, 500) as $chunk) {
            $other = $db->value('SELECT line_id FROM sale_line WHERE channel_id = ? AND line_id IN (' . self::marks($chunk) . ') AND order_ref <> ? LIMIT 1',
                [$channelId, ...$chunk, $ref]);
            if ($other !== null) {
                $i = self::indexOf($ids, (string) $other);
                throw new CwException('bad_snapshot', "line {$other} belongs to another order", 400, ['field' => "lines[{$i}].line_id"]);
            }
        }
        // CW-1198 (OV17): the order's parcels as stored before and after (its daily facts: part, two or more, follow-ups by label day)
        $parcelCols = 'SELECT parcel_ref, label_at, is_partial, removed_at FROM sale_parcel WHERE channel_id = ? AND order_ref = ?';
        $oldParcels = $db->all($parcelCols, [$channelId, $ref]);
        $this->parcels($db, $channelId, $ref, $body['parcels'], $now);
        $newParcels = $db->all($parcelCols, [$channelId, $ref]);
        // CW-1204 (0090, docs/decisions.md PC4-PC5): the order's points and coupon codes as this snapshot's list says, replaced whole (none kept
        // when it has no list: an older connector); its own rows only, under its guards, after its sale_order row (their foreign key)
        // (F1 #3: a list kept from an earlier snapshot is recorded with the version it came with; F2: SaleDiscounts keeps a NEWER list it holds)
        SaleDiscounts::write($db, $channelId, $ref, $body['discounts'] ?? null, ['snapshot_version' => self::listVersion($body, (int) $body['version'])] + $order, $now);
        // The swap release (docs/decisions.md SW2-SW8): this order's links stored as its snapshot says, every link near it resolved again, and its
        // swap figures and its partners' worked out again (their day summaries moved here; this order's own with the change below)
        [$order, $newLines] = SaleSwaps::settle($db, $channelId, $ref, $body, $now, $swapPartners, $paidLocked, $factLocked, $order, $newLines, $rsSeen);
        // The re-send figures of the first order(s) of the chain(s) this one is (or was) in: its parent followed up to the order that is none's
        // re-send (PR143).
        $parents = [];
        foreach ([$old['parent_ref'] ?? null, $body['parent_ref']] as $p) {
            if ($p !== null) {
                $root = self::rootOf($db, $channelId, (string) $p);
                $parents[strtolower($root)] = $root;
            }
        }
        // (round 1, Codex 3: and the first orders of the swap partners' chains, under their guards: a partner re-send's swap figures moved)
        foreach ($swapRoots as $k => $p) {
            $parents[$k] = $p;
        }
        ksort($parents, SORT_STRING);
        foreach ($parents as $k => $p) {
            self::refreshParent($db, $channelId, $p, $factLocked, $rsSeen[$k] ?? null);
        }
        // The day summaries: what the order counts now less what it counted before. Its delivery bill lines (0077, docs/decisions.md DL12) go
        // with it: the same amount before and now, so an order paid, or moved to another day, takes them along (they never change here; a
        // bill's own write holds this order's day row, or its row when it is not paid, while it changes them).
        $delivery = $old === null ? 0 : DeliveryBills::orderCost($db, $channelId, $ref);
        // Its PayPal sale fees (0080, docs/decisions.md PPF7) go with it the same way (PaypalFees' write holds this order's guard while it changes them).
        $fee = $old === null ? 0 : PaypalFees::orderFee($db, $channelId, $ref);
        // Its Global Payments card fee (0084, docs/decisions.md GPF1-GPF4): decided again from the order as written now (gateway, paid day, what the
        // card was charged) and written with it, under the day guards taken above: what it counted before on its old day, what it counts now on
        // its day. A refund changes nothing of it.
        [$gpOld, $gpNew] = ($this->gp ??= new GpFees($this->db, $this->clock))->onSnapshot($db, $channelId, $ref, $old, $order, $now);
        ProfitDays::change($db, $channelId, ProfitDays::orderShare($old, $oldLines, $delivery, $fee, $gpOld),
            ProfitDays::orderShare($order, $newLines, $delivery, $fee, $gpNew));
        // CW-1198 (OV17): the Dashboard's daily facts the same way: what the order and its parcels count now less before
        // (round 1, Codex 3: before, with the re-send figures its facts were written with: a swap partner's work may have moved them since)
        // (OV18, 0097: with its lines before and now, for "sent in part, rest refunded")
        OwnerDayFacts::change($db, $channelId, OwnerDayFacts::ofOrder($old, $oldParcels, $oldLines, OwnerDayFacts::atLoss($db, $channelId, $old, $oldLines, $rsSeenOwn)),
            OwnerDayFacts::ofOrder($order, $newParcels, $newLines, OwnerDayFacts::atLoss($db, $channelId, $order, $newLines)));
        // Its PayPal chargebacks (0080, docs/decisions.md PPF54, PPF59): whether each counts rests on this order's refunds and payment, so when it
        // has any the order is queued in THIS transaction (paypal_order_due: durable with the snapshot; no PayPal row written or locked, so this
        // snapshot never waits for one a PayPal read holds while it holds the order's guard and its days) and they are decided again right after
        // the outermost commit (paypalAfter()), else by the next PayPal run first: never the refund counted beside the chargeback's money.
        if (PaypalFees::queueOrder($db, $channelId, $ref, array_values(array_filter([(string) $body['order_no'], $old === null ? null : (string) $old['order_no']],
            static fn (?string $n): bool => $n !== null)), $now)) {
            $this->paypalOrders[] = [$channelId, $ref];
        }
    }

    /**
     * The orders apply() queued for their PayPal chargebacks, decided once the OUTERMOST transaction commits (0080, PPF54, PPF59; the lead's
     * decision 7 of round 5): at once when the snapshot's own transaction was the outermost (it has committed and the order's guards are let
     * go), else right after the caller's transaction commits (Db::afterCommit), never before it and never dropped: PaypalFees::afterSnapshot
     * marks their chargebacks due (never waiting for a PayPal row held elsewhere) and decides them with no PayPal call, its guarded write
     * taking the orders' guards. Never fails the snapshot: what cannot be done now stays queued (or due), durable, for the next PayPal run, which
     * takes the queue first; a caller's transaction begun outside Db::transaction() leaves it to that run.
     */
    private function paypalAfter(): void
    {
        $orders = $this->paypalOrders;
        $this->paypalOrders = [];
        if ($orders === []) {
            return;
        }
        $this->db->afterCommit(function () use ($orders): void {
            try {
                (new PaypalFees($this->db, $this->clock))->afterSnapshot(Caller::system('paypal_fees'), $orders);
            } catch (\Throwable) {
                // queued or due, durable: the next PayPal run takes the queue first
            }
        });
    }

    /**
     * The order's totals from its lines (the ones that count) and its delivery.
     *
     * @param array<string, mixed> $body
     * @param array<string, array<string, mixed>> $lines
     * @return array<string, int|string|null>
     */
    public static function totals(array $body, array $lines, int $vatBp): array
    {
        $t = ['line_count' => 0, 'units' => 0, 'goods_inc' => 0, 'discount_inc' => 0, 'line_refund_inc' => 0, 'sale_inc' => 0, 'sale_ex' => 0, 'cost' => 0,
            'units_no_cost' => 0];
        foreach ($lines as $r) {
            if ($r['removed_at'] !== null) {
                continue;
            }
            $t['line_count']++;
            $t['goods_inc'] += (int) $r['price_inc'];
            $t['discount_inc'] += (int) $r['discount_inc'];
            $t['line_refund_inc'] += (int) $r['refund_inc'];
            $t['units'] += (int) $r['units'];
            $t['sale_inc'] += (int) $r['sale_inc'];
            $t['sale_ex'] += (int) $r['sale_ex'];
            $t['cost'] += (int) $r['cost'];
            $t['units_no_cost'] += self::unitsNoCost($r);
        }
        // An order-level refund comes off at the lines' own ex-VAT rate (each line rounded on its own): taken off the lines' sale in
        // proportion, so a refund of everything the lines sold takes their ex-VAT sale off exactly (ten 99p lines: 830p, not 825p; the final
        // review of 6d59eda, c-LOW1, PR105); what is beyond the lines' sale comes off at the order's rate.
        // A clone (parent_ref: a re-send) counts no money at all (the owner, 21 Nov 2026, PR129): its lines sell nothing (apply()), its refunds
        // take nothing off (never below 0) and its delivery charge is none; what the shop sent stays in the _inc fields as it sent it.
        $clone = ($body['parent_ref'] ?? null) !== null;
        $refund = (int) $body['order_refund_inc'];
        $within = $t['sale_inc'] > 0 ? min($refund, $t['sale_inc']) : 0;
        $refundEx = $clone ? 0 : ($within > 0 ? ProfitMath::mulDivRound($t['sale_ex'], $within, $t['sale_inc']) : 0) + ProfitMath::exVat($refund - $within, $vatBp);
        $t += self::ownShare($lines, $refundEx);
        $t['sale_inc'] -= $clone ? 0 : $refund;
        $t['sale_ex'] -= $refundEx;
        $d = $body['delivery'];
        return $t + [
            'order_refund_inc' => $refund,
            'order_refund_ex' => $refundEx,
            'delivery_method_id' => $d['method_id'],
            'delivery_method' => $d['method'],
            'delivery_charged_inc' => (int) $d['charged_inc'],
            'delivery_refund_inc' => (int) $d['refund_inc'],
            'delivery_ex' => $clone ? 0 : ProfitMath::exVat((int) $d['charged_inc'] - (int) $d['refund_inc'], $vatBp),
            'grand_inc' => (int) $body['grand_inc'],
        ];
    }

    /**
     * CW-1153 (docs/decisions.md VB10, the money table): the part of an order's figures that is the selling shop's OWN goods (its lines with
     * item_owner), beside the whole figures, which stay as they were: units, the lines' sale ex VAT (before the order-level refund), buying
     * cost and units with no price, each from its own lines; and its share of the order-level refund ex VAT, by the lines' sale inc VAT:
     * mulDivRound(refund, own lines' weight, all lines' weight), so ours (the rest: the whole refund less this share, the rounding remainder
     * included) and the shop's own add up to the refund to the penny.
     *
     * The weights (the Codex review of bd9104d, M13): a line's sale inc VAT, never below 0 (a negative line, a correction, takes no share and
     * gives none: no owner's share is ever below 0 or above the whole), of the lines that count (not removed, not cancelled). A refund on an
     * order whose counting lines are all one owner's is wholly that owner's (a cancelled line of the other is no owner); when no line weighs
     * anything (all free) it is the shop's own only if every counting line is.
     *
     * @param array<string, array<string, mixed>> $lines
     * @return array{own_units: int, own_sale_ex: int, own_refund_ex: int, own_cost: int, own_no_cost: int}
     */
    public static function ownShare(array $lines, int $refundEx): array
    {
        $o = ['own_units' => 0, 'own_sale_ex' => 0, 'own_refund_ex' => 0, 'own_cost' => 0, 'own_no_cost' => 0];
        $allW = 0;
        $ownW = 0;
        $counting = 0;
        $ownCounting = 0;
        foreach ($lines as $r) {
            if ($r['removed_at'] !== null) {
                continue;
            }
            $own = ($r['item_owner'] ?? null) !== null;
            if ($own) {
                $o['own_units'] += (int) $r['units'];
                $o['own_sale_ex'] += (int) $r['sale_ex'];
                $o['own_cost'] += (int) $r['cost'];
                $o['own_no_cost'] += self::unitsNoCost($r);
            }
            if ((int) ($r['cancelled'] ?? 0) !== 0 && (int) ($r['swap_kept'] ?? 0) === 0) {
                continue; // no owner of the refund (M13); a cancelled line that keeps its sale (a resolved swap) weighs like any line (round 1, Codex 7)
            }
            $w = max(0, (int) $r['sale_inc']);
            $counting++;
            $allW += $w;
            if ($own) {
                $ownCounting++;
                $ownW += $w;
            }
        }
        if ($refundEx !== 0 && $ownCounting > 0) {
            $o['own_refund_ex'] = match (true) {
                $ownCounting === $counting => $refundEx,
                $allW > 0 => ProfitMath::mulDivRound($refundEx, $ownW, $allW),
                default => 0,
            };
        }
        return $o;
    }

    /** Units of a line that count and have no buying price (a unit back in stock has none by rule: not missing). */
    public static function unitsNoCost(array $r): int
    {
        return $r['removed_at'] === null && (int) $r['units'] > 0 && (int) $r['restocked'] === 0 && ($r['cost_source'] ?? null) === 'none' ? (int) $r['units'] : 0;
    }

    /** How far a chain of replacements is followed (a replacement of a replacement ...), up and down: bad data never loops. */
    public const CHAIN_DEPTH = 10;

    /**
     * The first order of the chain $ref is in: its parent_ref followed up while the order is stored and names one, at most CHAIN_DEPTH steps,
     * never round a loop (PR143). An order not stored yet is its own first order for now (its replacements' cost goes on it when it comes).
     */
    public static function rootOf(Db $db, int $channelId, string $ref): string
    {
        $seen = [strtolower($ref) => true];
        for ($i = 0; $i < self::CHAIN_DEPTH; $i++) {
            $p = $db->value('SELECT parent_ref FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channelId, $ref]);
            if ($p === null || isset($seen[strtolower((string) $p)])) {
                return $ref;
            }
            $ref = (string) $p;
            $seen[strtolower($ref)] = true;
        }
        return $ref;
    }

    /**
     * Every replacement of $root's chain (stored): the orders naming it, the orders naming those, ... at most CHAIN_DEPTH levels, each once
     * (PR143).
     *
     * @return list<string>
     */
    public static function descendants(Db $db, int $channelId, string $root): array
    {
        $seen = [strtolower($root) => true];
        $out = [];
        $level = [$root];
        for ($depth = 0; $level !== [] && $depth < self::CHAIN_DEPTH; $depth++) {
            $next = [];
            foreach (array_chunk($level, 500) as $chunk) {
                foreach ($db->column('SELECT order_ref FROM sale_order WHERE channel_id = ? AND parent_ref IN (' . self::marks($chunk) . ') ORDER BY order_ref',
                    [$channelId, ...$chunk]) as $r) {
                    if (!isset($seen[strtolower((string) $r)])) {
                        $seen[strtolower((string) $r)] = true;
                        $out[] = (string) $r;
                        $next[] = (string) $r;
                    }
                }
            }
            $level = $next;
        }
        return $out;
    }

    /** The re-sends of $parent's chain (paid, stored) and their cost on its row, and its margin with them; a replacement holds none (PR143). */
    /**
     * Whether a first order's chain figures (resendFigures()) must be read for its margin, its loss facts and its views: it has re-sends that
     * count units or cost something, or (the final review, 14) ANY re-send: a re-sent unit swapped for a replacement whose cost is not known yet
     * counts no unit and costs nothing yet, and its unknown cost still leaves the margin unknown. One read by ix_sale_order_parent only when the
     * stored count and cost are both 0. Readers of many rows use the same rule in SQL (ProfitViews, OwnerDayFacts::compute).
     *
     * @param array<string, mixed> $order a sale_order row (order_ref, parent_ref, resends, resend_cost)
     */
    public static function hasChain(Db $db, int $channelId, array $order): bool
    {
        if (($order['parent_ref'] ?? null) !== null) {
            return false;
        }
        if ((int) ($order['resends'] ?? 0) > 0 || (int) ($order['resend_cost'] ?? 0) !== 0) {
            return true;
        }
        return $db->value('SELECT 1 FROM sale_order WHERE channel_id = ? AND parent_ref = ? LIMIT 1', [$channelId, (string) $order['order_ref']]) !== null;
    }

    /**
     * A chain's first order's re-send figures and margin as they follow from the rows now (refreshParent writes them; the swap release, round 2:
     * bin/swap_rework.php --verify-off compares them with the stored ones).
     *
     * @param array<string, mixed> $p its sale_order row
     * @return array{rs: array<string, int|string>, margin: ?int}
     */
    public static function chainFigures(Db $db, int $channelId, array $p): array
    {
        $parent = (string) $p['order_ref'];
        $rs = self::resendFigures($db, $channelId, $parent);
        // A line waits for a cost only when it has one to wait for: units that count and not back in stock (those cost 0, known: the Codex
        // check of 51417a3, L6).
        $ownOpen = (int) $db->value('SELECT COUNT(*) FROM sale_line WHERE channel_id = ? AND order_ref = ? AND cost_source IS NULL AND day IS NOT NULL AND removed_at IS NULL '
            . 'AND units > 0 AND restocked = 0',
            [$channelId, $parent]);
        // (the swap release, SW5: the replacements sent for its lines count in its margin too, as its re-sends; round 1: ONE margin rule, marginOf:
        // a swap-only order has none, its own replacement lines' cost is left out; round 2, A3: and so are their unknown costs)
        $complete = (int) $p['units_no_cost'] - (int) ($p['swap_out_nc'] ?? 0) === 0 && $ownOpen - (int) ($p['swap_out_wait'] ?? 0) === 0 && (int) $rs['nc'] === 0
            && (int) $rs['open'] === 0 && (int) ($p['swap_open'] ?? 0) === 0;
        $margin = !$complete || (int) ($p['swap_only'] ?? 0) === 1 ? null : ProfitMath::marginBp((int) $p['sale_ex'] - ((int) $p['cost'] - (int) ($p['swap_out_cost'] ?? 0))
            - (int) $rs['c'] - (int) ($p['swap_cost'] ?? 0), (int) $p['sale_ex']);
        return ['rs' => $rs, 'margin' => $margin];
    }

    /**
     * @param list<string> $factLocked the days whose facts' lock the caller holds (apply(): the chain's first order's day among them)
     * @param array<string, int|string>|null $rsBefore its re-sends' figures before the caller's write (apply(), under this row's lock): what its
     *        "sold at a loss" counted; null: as now
     */
    public static function refreshParent(Db $db, int $channelId, string $parent, array $factLocked, ?array $rsBefore = null): void
    {
        $p = $db->one('SELECT * FROM sale_order WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $parent]);
        if ($p === null || $p['parent_ref'] !== null) {
            return;
        }
        // CW-1198 (Fable L6): its day was read before the locks; moved meanwhile, its facts would be written without their lock: retried
        if ($p['day'] !== null && !in_array((string) $p['day'], $factLocked, true)) {
            throw new CwException('busy', 'the first order of this re-send moved to another day meanwhile; retry shortly', 503);
        }
        ['rs' => $rs, 'margin' => $margin] = self::chainFigures($db, $channelId, $p);
        $db->exec('UPDATE sale_order SET resends = ?, resend_cost = ?, margin_bp = ? WHERE channel_id = ? AND order_ref = ?',
            [(int) $rs['n'], (int) $rs['c'], $margin, $channelId, $parent]);
        // CW-1198 (OV17): its paid day's facts (re-sends, their cost, sold at a loss) moved with it; its parcels did not move (none counted here),
        // under its paid day's guard (apply() took it)
        $lines = $db->all('SELECT cost_source, removed_at, units, restocked, item_owner FROM sale_line WHERE channel_id = ? AND order_ref = ?', [$channelId, $parent]);
        $now = ['resends' => (int) $rs['n'], 'resend_cost' => (int) $rs['c'], 'margin_bp' => $margin] + $p;
        OwnerDayFacts::change($db, $channelId, OwnerDayFacts::ofOrder($p, [], [], OwnerDayFacts::atLoss($db, $channelId, $p, $lines, $rsBefore ?? $rs)),
            OwnerDayFacts::ofOrder($now, [], [], OwnerDayFacts::atLoss($db, $channelId, $now, $lines, $rs)));
    }

    /**
     * The paid re-sends of $parent's chain as stored now (descendants(): a replacement of a replacement too, PR143): how many, their cost,
     * their units with no price and their lines waiting for a cost.
     *
     * CW-1153 (the Codex review of bd9104d, M8): the part of each that is the selling shop's own goods re-sent (c_own, nc_own, open_own; from
     * the re-sends' own lines, sale_order.own_*), so the first order's "with re-sends" of ours never pays for them (ProfitViews::split()).
     *
     * @return array{n: int|string, c: int|string, nc: int|string, open: int|string, c_own: int, nc_own: int, open_own: int}
     */
    public static function resendFigures(Db $db, int $channelId, string $parent): array
    {
        $refs = self::descendants($db, $channelId, $parent);
        $r = ['n' => 0, 'c' => 0, 'nc' => 0, 'open' => 0, 'c_own' => 0, 'nc_own' => 0, 'open_own' => 0];
        foreach (array_chunk($refs, 500) as $chunk) {
            // Counted as the day counts a re-send (ProfitDays::orderShare): only with units that count (a re-send whose every line was cancelled is
            // none on its first order either: the third final review, c-L1, PR154); the chain is still followed through it (descendants()).
            // (the swap release, round 1 Codex 3, round 2 A1: the replacements sent for a re-send's lines are its chain root's (swap_cost); a re-send
            // is never a swap's sub order (SaleSwaps::why, re_send), so nothing of its own cost belongs elsewhere)
            $f = $db->one('SELECT COALESCE(SUM(o.units > 0), 0) AS n, COALESCE(SUM(o.cost + o.swap_cost), 0) AS c, '
                . 'COALESCE(SUM(o.units_no_cost), 0) AS nc, COALESCE(SUM(o.own_cost + o.swap_own_cost), 0) AS c_own, '
                . 'COALESCE(SUM(o.own_no_cost), 0) AS nc_own, COALESCE(SUM(o.swap_open), 0) AS so, COALESCE(SUM(o.swap_own_open), 0) AS so_own FROM sale_order o '
                . 'WHERE o.channel_id = ? AND o.order_ref IN (' . self::marks($chunk) . ') AND o.paid_at IS NOT NULL', [$channelId, ...$chunk]) ?? [];
            $r['n'] += (int) ($f['n'] ?? 0);
            $r['c'] += (int) ($f['c'] ?? 0);
            $r['nc'] += (int) ($f['nc'] ?? 0);
            $r['c_own'] += (int) ($f['c_own'] ?? 0);
            $r['nc_own'] += (int) ($f['nc_own'] ?? 0);
            $r['open'] += (int) ($f['so'] ?? 0);
            $r['open_own'] += (int) ($f['so_own'] ?? 0);
            $open = $db->one('SELECT COUNT(*) AS open, COALESCE(SUM(l.item_owner IS NOT NULL), 0) AS open_own FROM sale_line l JOIN sale_order o '
                . 'ON o.channel_id = l.channel_id AND o.order_ref = l.order_ref '
                . 'WHERE o.channel_id = ? AND o.order_ref IN (' . self::marks($chunk) . ') AND o.paid_at IS NOT NULL AND l.cost_source IS NULL AND l.removed_at IS NULL '
                . 'AND l.units > 0 AND l.restocked = 0', [$channelId, ...$chunk]) ?? [];
            $r['open'] += (int) ($open['open'] ?? 0);
            $r['open_own'] += (int) ($open['open_own'] ?? 0);
        }
        return $r;
    }

    /**
     * CW-1230 (MC5): the items whose code a money channel's lines name, by their code in upper case: the item itself, never one merged into
     * another (a code whose item was merged is not the item sold: the line has no item, as an unknown code). Read by the code's key, 500 a
     * statement, no lock (as a website's listings are read).
     *
     * @param list<string> $codes
     * @return array<string, int> upper-case code => item id
     */
    public static function itemsByCode(Db $db, array $codes): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('strtoupper', $codes))), 500) as $chunk) {
            foreach ($db->all('SELECT id, code FROM sku WHERE merged_into_sku_id IS NULL AND code IN (' . self::marks($chunk) . ')', $chunk) as $r) {
                $out[strtoupper((string) $r['code'])] = (int) $r['id'];
            }
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $parcels */
    private function parcels(Db $db, int $channelId, string $ref, array $parcels, string $now): void
    {
        $have = [];
        foreach ($db->all('SELECT parcel_ref, removed_at FROM sale_parcel WHERE channel_id = ? AND order_ref = ? FOR UPDATE', [$channelId, $ref]) as $r) {
            $have[strtolower((string) $r['parcel_ref'])] = (string) $r['parcel_ref'];
        }
        $rows = [];
        foreach ($parcels as $p) {
            $rows[] = ['channel_id' => $channelId, 'order_ref' => $ref, 'parcel_ref' => (string) $p['parcel_ref'], 'tracking_no' => $p['tracking_no'],
                'carrier' => (string) $p['carrier'], 'service_code' => (string) $p['service_code'], 'service' => (string) $p['service'], 'status' => (string) $p['status'],
                'label_at' => $p['label_at'], 'shipped_at' => $p['shipped_at'], 'is_manual' => $p['manual'] ? 1 : 0, 'is_partial' => $p['partial'] ? 1 : 0,
                'first_at' => $now, 'updated_at' => $now, 'removed_at' => null];
            unset($have[strtolower((string) $p['parcel_ref'])]);
        }
        if ($rows !== []) {
            self::upsert($db, 'sale_parcel', $rows, ['channel_id', 'order_ref', 'parcel_ref', 'first_at']);
        }
        foreach ($have as $pref) {
            // A parcel gone from the snapshot keeps its ref, carrier, tracking number and times, and no text and no service code at all (its
            // service name is cleared: the final review of 6d59eda, b-HIGH2, PR96; its service code too: the third final review, PR154).
            $db->exec("UPDATE sale_parcel SET removed_at = COALESCE(removed_at, ?), service = '', service_code = '', updated_at = ? WHERE channel_id = ? AND order_ref = ? "
                . "AND parcel_ref = ? AND (removed_at IS NULL OR service <> '' OR service_code <> '')", [$now, $now, $channelId, $ref, (string) $pref]);
        }
    }

    /** @param array<string, mixed> $r @return array<string, mixed> the sale_line columns */
    private static function lineRow(array $r): array
    {
        $cols = ['channel_id', 'line_id', 'order_ref', 'variant_id', 'listing_id', 'sku_id', 'units_per_item', 'qty', 'units', 'price_inc', 'discount_inc', 'refund_inc',
            'cancelled', 'is_free', 'restocked', 'sale_inc', 'sale_ex', 'unit_cost_e4', 'cost', 'cost_source', 'costed_by', 'cost_at', 'day', 'removed_at', 'updated_at',
            'item_owner', // CW-1153 (VB9)
            'swap_kept']; // the swap release (SW3)
        $out = [];
        foreach ($cols as $c) {
            $out[$c] = $r[$c] ?? null;
        }
        return $out;
    }

    /**
     * INSERT ... ON DUPLICATE KEY UPDATE of whole rows (the same columns each); $keep are never changed on an existing row.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $keep
     */
    private static function upsert(Db $db, string $table, array $rows, array $keep): void
    {
        $cols = array_keys($rows[0]);
        $params = [];
        foreach ($rows as $r) {
            foreach ($cols as $c) {
                $params[] = $r[$c];
            }
        }
        $set = implode(', ', array_map(static fn (string $c): string => "`{$c}` = n.`{$c}`", array_values(array_diff($cols, $keep))));
        $db->exec('INSERT INTO ' . $table . ' (' . implode(', ', array_map(static fn (string $c): string => "`{$c}`", $cols)) . ') VALUES '
            . implode(', ', array_fill(0, count($rows), '(' . self::marks($cols) . ')')) . ' AS n ON DUPLICATE KEY UPDATE ' . $set, $params);
    }

    /** @param list<mixed> $a */
    private static function marks(array $a): string
    {
        return implode(', ', array_fill(0, count($a), '?'));
    }
}
