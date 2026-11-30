<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Clock;
use CW\Db;
use CW\Reports\ReportRefresh;

/**
 * The kept delivery estimate (CW-1197, docs/decisions.md DE16, DE17; the lead's decisions of 30 Nov 2026 after the production timings of a6ade73
 * and 5f2fd602): the evaluation is worked out exactly as before (DeliveryEstimates::work); this keeps the LAST one and hands it to the pages.
 *
 * The inputs are of two kinds (DE17; classified table by table in BUILDER_REPORT_R7):
 *  1. MUST-MATCH: the bill side and the staff's actions: the carrier bills stored, replaced or undone; the carrier allocations added, ended,
 *     re-planned (and so every price on a parcel); the DPD lines matched again; the label reports imported and the days they cover; the carrier
 *     accounts, their shops, the products, the estimate's settings; the UK day; the code. Their stamp (stamp(): index reads only, parts()) is
 *     read in the page's OWN snapshot; a row of another stamp is NEVER used: the page works the evaluation out (one at a time) and keeps it.
 *  2. LAG-ALLOWED: what the live order flow writes every minute (orders, payments, parcels, removed parcels, labels from the Click & Drop API,
 *     Parcel2Go's tracking numbers and parcel counts, reservations): not in the stamp. A row serves them for at most VALID_SECONDS after it was
 *     worked out (made_at): a parcel labelled a few minutes ago gets its estimate at the next refresh (bin/delivery_estimates.php --refresh,
 *     every 5 minutes); a row older than that is never used (the page works it out; DeliveryEstimates::health says the refresh is late).
 *
 * The protocol (get()): the row as the page's snapshot sees it, used when its stamp is the page's and it is fresh; else, one evaluation at a time
 * (a named lock on a second connection, shared with the refresh), the row as it is now (another worker or the refresh may have just written it),
 * else worked out in the page's snapshot and written whole in ONE statement. A row whose body names another stamp, or cannot be read, is never
 * used. No lock within $lockWait seconds: worked out anyway (the right figure), not written.
 */
final class DeliveryEstimateCache
{
    /** The body's format: a change of what the result holds or how it is packed. */
    public const FORMAT = 2;
    /** The rows of delivery_est_cache. */
    public const EVALUATION = 1;
    public const EXITS = 2;
    /** A row serves the lag-allowed writes for at most this long after it was worked out (DE17). */
    public const VALID_SECONDS = 900;
    /** The refresh leaves a row of the same stamp worked out less than this long ago (DE17: 4 minutes). */
    public const SKIP_SECONDS = 240;

    /** Off: every page works its evaluation out (the evaluation's own tests turn it off: EstTestCase). */
    public static bool $enabled = true;
    /** Seconds a page or the refresh waits for the evaluation another worker is working out. */
    public static int $lockWait = 15;
    /**
     * The production timing script's store in memory instead of the table (production has no 0087 while it is timed; nothing is written there):
     * row id => [stamp, body, made_at, refreshed_at]. Null: the table.
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: ?string}>|null
     */
    public static ?array $memory = null;
    /** The timing script's probe of the database's share of a row read or write (it sends or fetches a body of the same size). */
    public static ?\Closure $probe = null;
    /** @var array<string, int> what happened (the tests and the timing script read it) */
    public static array $counts = ['hit' => 0, 'computed' => 0, 'stored' => 0, 'waited' => 0, 'unread' => 0, 'stale' => 0, 'refreshed' => 0, 'skipped' => 0];

    /** @var array<string, string> "connection:serial" => the must-match stamp of that snapshot */
    private static array $stamps = [];
    /** @var array<string, Db> the second connection per database (the lock, the row as it is now, the write) */
    private static array $side = [];
    private static ?string $code = null;
    /** The table is not there (a schema before 0087): no cache in this process. */
    private static bool $absent = false;

    /**
     * The must-match stamp's reads, each ONE index read (the PRIMARY key's end, a unique or covering index counted; the config tables, a few
     * rows each, read whole): DE17 1, the report shows each one's EXPLAIN.
     *
     * @return array<string, string> part => its SELECT (one value)
     */
    public static function parts(): array
    {
        $sum = static fn (string $cols): string => "CONCAT_WS(':', COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', {$cols}))))";
        $n = static fn (string $c): string => "IFNULL({$c}, '~')";
        return [
            // the bills: each new one (stored, a corrected file: a new id) and each that stops counting (undone, replaced: the live ones counted)
            'invoice_new' => 'SELECT MAX(id) FROM carrier_invoice',
            'invoice_live' => 'SELECT COUNT(live_key) FROM carrier_invoice FORCE INDEX (uq_carrier_invoice_live) WHERE live_key IS NOT NULL',
            // the prices on the parcels and lines (Royal Mail, Parcel2Go): each added (a new id) and each label price ended (the live ones counted);
            // a row's other allocations end only with their bill (counted above) or with new ones put in their place (a new id)
            'allocation_new' => 'SELECT MAX(id) FROM carrier_allocation',
            'allocation_live' => 'SELECT COUNT(live_label) FROM carrier_allocation FORCE INDEX (uq_carrier_allocation_label) WHERE live_label IS NOT NULL',
            // the DPD lines matched again: the lines of each state (a new line comes with a new bill)
            'dpd_lines' => "SELECT GROUP_CONCAT(CONCAT(s, '=', n) ORDER BY s) FROM (SELECT match_state AS s, COUNT(*) AS n FROM carrier_invoice_line "
                . 'FORCE INDEX (ix_carrier_invoice_line_state) GROUP BY match_state) t',
            // the label reports: each import (a new id) and the days they cover (counted, and summed, by the primary key)
            'report_new' => 'SELECT MAX(id) FROM carrier_report_import',
            'report_days' => "SELECT CONCAT_WS(':', COUNT(*), SUM(TO_DAYS(day) + account_id * 1000003)) FROM carrier_day_cover",
            // the configuration (staff actions; a few rows each)
            'accounts' => 'SELECT ' . $sum("id, carrier, account_no, name, state, {$n('main_party_id')}") . ' FROM carrier_account',
            'account_shops' => 'SELECT ' . $sum('account_id, party_id, from_day') . ' FROM carrier_account_party',
            'parties' => 'SELECT ' . $sum("id, {$n('channel_id')}, {$n('channel_from')}") . ' FROM delivery_party',
            'shops' => 'SELECT ' . $sum('id, code') . ' FROM channel',
            'products' => 'SELECT ' . $sum("carrier, product_code, kind, {$n('service_code')}, name") . ' FROM carrier_product',
            'settings' => 'SELECT ' . $sum('setting_key, CAST(value_json AS CHAR)') . " FROM app_setting WHERE setting_key LIKE 'delivery.est\\\\_%'",
        ];
    }

    /**
     * The must-match stamp of the caller's snapshot (once per snapshot): sha256 of every part, the context (today, the knobs), the code, the format.
     *
     * @param array<string, mixed> $context
     */
    public static function stamp(Db $db, array $context): string
    {
        $serial = ProfitDays::serial($db) ?? throw new \LogicException('DeliveryEstimateCache::stamp() runs only inside ProfitDays::snapshot');
        $key = spl_object_id($db) . ':' . $serial;
        if (isset(self::$stamps[$key])) {
            return self::$stamps[$key];
        }
        $parts = self::parts();
        $sql = 'SELECT ' . implode(', ', array_map(static fn (string $k, string $q): string => "({$q}) AS `{$k}`", array_keys($parts), $parts));
        $row = $db->pdo()->query($sql)->fetch(\PDO::FETCH_ASSOC) ?: [];
        $stamp = hash('sha256', json_encode(['format' => self::FORMAT, 'code' => self::code(), 'context' => $context, 'data' => $row], JSON_THROW_ON_ERROR));
        self::$stamps = array_slice(self::$stamps, -3, null, true) + [$key => $stamp];
        return $stamp;
    }

    /** The must-match stamp of this snapshot when it was read already (stamp()), else null. */
    public static function known(Db $db): ?string
    {
        $serial = ProfitDays::serial($db);
        return $serial === null ? null : (self::$stamps[spl_object_id($db) . ':' . $serial] ?? null);
    }

    /**
     * The page's path: row $id when its stamp is $stamp and it is fresh, else $compute() (in the caller's snapshot), written whole for the next page.
     *
     * @param \Closure(): array<mixed> $compute
     * @return array<mixed>
     */
    public static function get(Db $db, int $id, string $stamp, \Closure $compute): array
    {
        if (!self::$enabled || self::$absent) {
            self::$counts['computed']++;
            return $compute();
        }
        // the row as the page's snapshot sees it
        $row = self::read($db, $id);
        if (self::$absent) {
            self::$counts['computed']++;
            return $compute();
        }
        if (($v = self::usable($row, $stamp)) !== null) {
            self::$counts['hit']++;
            return $v;
        }
        // one evaluation at a time (with the refresh); the row as it is now (another worker or the refresh may have written it meanwhile)
        $side = self::$memory === null ? self::side($db) : null;
        $got = self::lock($side, $db);
        try {
            if (($v = self::usable(self::read($side ?? $db, $id), $stamp)) !== null) {
                self::$counts['hit']++;
                return $v;
            }
            $at = Clock::db(DeliveryEstimates::now());
            $t = microtime(true);
            $v = $compute();
            self::$counts['computed']++;
            if ($got) {
                self::write($side, [[$id, $stamp, self::encode($v, $stamp), microtime(true) - $t, $at]], 'page');
                self::$counts['stored']++;
            }
            return $v;
        } finally {
            self::unlock($side, $db, $got);
        }
    }

    /**
     * The refresh (bin/delivery_estimates.php --refresh, every 5 minutes; DE17 3), in the caller's ONE snapshot: the rows kept when they are of this
     * stamp and worked out less than SKIP_SECONDS ago (the run noted), else the evaluation and its 60-day ended list worked out here and written
     * together in ONE statement. One at a time with the pages (the same lock); the lock not had within $lockWait: nothing written ("busy").
     *
     * @param \Closure(): array{0: array<mixed>, 1: array<mixed>} $compute the evaluation and its ended list
     * @return array{done: string, seconds: float, bytes: int}
     */
    public static function refresh(Db $db, string $stamp, \Closure $compute): array
    {
        $t = microtime(true);
        $now = Clock::db(DeliveryEstimates::now());
        $side = self::$memory === null ? self::side($db) : null;
        $fresh = static function (?array $row) use ($stamp): bool {
            return $row !== null && $row[0] === $stamp && self::age($row[2]) < self::SKIP_SECONDS;
        };
        if ($fresh(self::read($side ?? $db, self::EVALUATION)) && self::read($side ?? $db, self::EXITS) !== null) {
            self::noted($side, $now);
            self::$counts['skipped']++;
            return ['done' => 'kept', 'seconds' => microtime(true) - $t, 'bytes' => 0];
        }
        if (!self::lock($side, $db)) {
            return ['done' => 'busy', 'seconds' => microtime(true) - $t, 'bytes' => 0];
        }
        try {
            if ($fresh(self::read($side ?? $db, self::EVALUATION)) && self::read($side ?? $db, self::EXITS) !== null) {
                self::noted($side, $now);
                self::$counts['skipped']++;
                return ['done' => 'kept', 'seconds' => microtime(true) - $t, 'bytes' => 0];
            }
            [$ev, $exits] = $compute();
            self::$counts['computed']++;
            $a = self::encode($ev, $stamp);
            $b = self::encode($exits, $stamp);
            self::write($side, [[self::EVALUATION, $stamp, $a, microtime(true) - $t, $now], [self::EXITS, $stamp, $b, microtime(true) - $t, $now]], 'refresh');
            self::$counts['refreshed']++;
            return ['done' => 'written', 'seconds' => microtime(true) - $t, 'bytes' => strlen($a) + strlen($b)];
        } finally {
            self::unlock($side, $db, true);
        }
    }

    /**
     * When the refresh last ran (wrote or kept the rows) and when the evaluation row was worked out, as the database has them now (health()).
     *
     * @return array{refreshed_at: ?string, made_at: ?string}|null null: no table
     */
    public static function state(Db $db): ?array
    {
        if (self::$memory !== null) {
            $r = self::$memory[self::EVALUATION] ?? null;
            return ['refreshed_at' => $r[3] ?? null, 'made_at' => $r[2] ?? null];
        }
        try {
            $r = $db->one('SELECT made_at, refreshed_at FROM delivery_est_cache WHERE id = ?', [self::EVALUATION]);
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === 1146) {
                return null;
            }
            throw $e;
        }
        return ['refreshed_at' => $r === null || $r['refreshed_at'] === null ? null : (string) $r['refreshed_at'], 'made_at' => $r === null ? null : (string) $r['made_at']];
    }

    /** The body: the result and its stamp, packed. */
    public static function encode(array $v, string $stamp): string
    {
        return (string) gzcompress(serialize([self::FORMAT, $stamp, $v]), 1);
    }

    /** @return ?array<mixed> the result when the body is whole and names this stamp, else null */
    public static function decode(string $body, string $stamp): ?array
    {
        $raw = @gzuncompress($body);
        if ($raw === false) {
            self::$counts['unread']++;
            return null;
        }
        $x = @unserialize($raw, ['allowed_classes' => false]);
        if (!is_array($x) || ($x[0] ?? null) !== self::FORMAT || ($x[1] ?? null) !== $stamp || !is_array($x[2] ?? null)) {
            self::$counts['unread']++;
            return null;
        }
        return $x[2];
    }

    /** Seconds since a database time (the tests' clock when set). */
    public static function age(string $at): float
    {
        return (float) DeliveryEstimates::now()->format('U.u') - (float) Clock::fromDb($at)->format('U.u');
    }

    /** @param ?array{0: string, 1: string, 2: string, 3: ?string} $row @return ?array<mixed> its result when it is of this stamp and fresh */
    private static function usable(?array $row, string $stamp): ?array
    {
        if ($row === null || $row[0] !== $stamp) {
            return null;
        }
        if (self::age($row[2]) > self::VALID_SECONDS) {
            self::$counts['stale']++;
            return null; // the refresh stopped: never served (health() says so)
        }
        return self::decode($row[1], $stamp);
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string} [stamp, body, made_at, refreshed_at] of row $id as $db sees it */
    private static function read(Db $db, int $id): ?array
    {
        if (self::$memory !== null) {
            $row = self::$memory[$id] ?? null;
            if ($row !== null && self::$probe !== null) {
                (self::$probe)('read', $row[1]);
            }
            return $row;
        }
        try {
            $r = $db->pdo()->prepare('SELECT stamp, body, made_at, refreshed_at FROM delivery_est_cache WHERE id = ?');
            $r->execute([$id]);
            $row = $r->fetch(\PDO::FETCH_NUM);
            $r->closeCursor();
        } catch (\PDOException $e) {
            if (Db::driverCode($e) === 1146) {
                self::$absent = true; // a schema before 0087: no cache (the evaluation is worked out each time, as before)
                return null;
            }
            throw $e;
        }
        return $row === false ? null : [(string) $row[0], (string) $row[1], (string) $row[2], $row[3] === null ? null : (string) $row[3]];
    }

    /**
     * The rows written whole in ONE statement; the refresh notes its run on the evaluation row (refreshed_at), a page leaves the note as it was.
     *
     * @param list<array{0: int, 1: string, 2: string, 3: float, 4: string}> $rows [id, stamp, body, seconds, made_at]
     */
    private static function write(?Db $side, array $rows, string $by): void
    {
        $now = Clock::db(DeliveryEstimates::now());
        if (self::$memory !== null) {
            foreach ($rows as [$id, $stamp, $body, , $at]) {
                if (self::$probe !== null) {
                    (self::$probe)('write', $body);
                }
                self::$memory[$id] = [$stamp, $body, $at, $by === 'refresh' ? $now : (self::$memory[$id][3] ?? null)];
            }
            return;
        }
        $params = [];
        foreach ($rows as [$id, $stamp, $body, $seconds, $at]) {
            array_push($params, $id, $stamp, $body, strlen($body), round(min($seconds, 999999.0), 3), $at, $by, $by === 'refresh' ? $now : null);
        }
        $side?->exec('INSERT INTO delivery_est_cache (id, stamp, body, bytes, seconds, made_at, made_by, refreshed_at) VALUES '
            . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?)')) . ' AS n ON DUPLICATE KEY UPDATE stamp = n.stamp, body = n.body, bytes = n.bytes, '
            . 'seconds = n.seconds, made_at = n.made_at, made_by = n.made_by, refreshed_at = ' . ($by === 'refresh' ? 'n.refreshed_at' : 'delivery_est_cache.refreshed_at'), $params);
    }

    /** The refresh ran and kept the rows: noted on the evaluation row (health()). */
    private static function noted(?Db $side, string $now): void
    {
        if (self::$memory !== null) {
            if (isset(self::$memory[self::EVALUATION])) {
                self::$memory[self::EVALUATION][3] = $now;
            }
            return;
        }
        $side?->exec('UPDATE delivery_est_cache SET refreshed_at = ? WHERE id = ?', [$now, self::EVALUATION]);
    }

    private static function lock(?Db $side, Db $db): bool
    {
        if ($side === null) {
            return true;
        }
        $got = (int) ($side->value('SELECT GET_LOCK(?, ?)', [self::lockName($db), self::$lockWait]) ?? 0) === 1;
        if (!$got) {
            self::$counts['waited']++;
        }
        return $got;
    }

    private static function unlock(?Db $side, Db $db, bool $got): void
    {
        if ($side !== null && $got) {
            $side->value('SELECT RELEASE_LOCK(?)', [self::lockName($db)]);
        }
    }

    /** The lock the pages and the refresh share (one evaluation at a time per database). */
    public static function lockName(Db $db): string
    {
        return 'cw_delivery_est.' . ($db->settings->database ?? '');
    }

    /** The second connection to the same database (never in a transaction: the lock, the row as it is now, the write). */
    private static function side(Db $db): Db
    {
        $s = $db->settings;
        $key = $s->host . ':' . $s->port . '/' . ($s->database ?? '') . '@' . $s->user;
        $side = self::$side[$key] ?? null;
        if ($side !== null) {
            try {
                $side->value('SELECT 1');
            } catch (\PDOException) {
                $side = null; // gone: a new one
            }
        }
        return self::$side[$key] = $side ?? Db::connect($s);
    }

    /** A fingerprint of the code the evaluation runs (a release that changes it never reads an older release's row). */
    private static function code(): string
    {
        if (self::$code === null) {
            $h = hash_init('sha256');
            foreach ([DeliveryEstimates::class, self::class, DeliveryBills::class, Parcel2Go::class, PooledPlanner::class, LabelDestinations::class, CarrierSettings::class,
                RoyalMailBills::class, ProfitDays::class, OrderSnapshots::class, ReportRefresh::class, Clock::class] as $class) {
                $file = (string) (new \ReflectionClass($class))->getFileName();
                hash_update($h, $class . ':' . (is_file($file) ? (string) file_get_contents($file) : '') . "\n");
            }
            self::$code = hash_final($h);
        }
        return self::$code;
    }
}
