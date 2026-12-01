<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Clock;
use CW\Db;
use CW\Reports\ReportRefresh;

/**
 * The kept delivery estimate (CW-1197, docs/decisions.md DE16, DE17, DE18): the evaluation is worked out exactly as before (DeliveryEstimates::work);
 * this keeps the LAST one, with its 60-day ended list, and hands it to the pages.
 *
 * The inputs are of two kinds (DE17; the classification in BUILDER_REPORT_R7):
 *  1. MUST-MATCH: the bill side and the staff's actions. Each write that makes one effective moves the revision on in its own transaction
 *     (DeliveryEstimateRevision, DE18). The stamp (stamp()) is that revision, the UK day, the knobs, the code and, as a belt, a few index
 *     reads (parts()); it is read in the page's OWN snapshot. A row of another stamp is NEVER used.
 *  2. LAG-ALLOWED: what the live order flow writes every minute (orders, payments, parcels, labels from the API, Parcel2Go's tracking from its
 *     API). Not in the stamp: a row serves them for at most VALID_SECONDS after its snapshot was opened (made_at). The refresh (every minute)
 *     works the rows out again when the stamp moved or the row is REFRESH_SECONDS old; a row older than VALID_SECONDS, or of a time still to
 *     come (a clock stepped back), is never used.
 *
 * One generation: the refresh publishes the evaluation and its ended list together under one generation id; the drill-down shows the ended list
 * only with the evaluation of its own generation (a page that works the evaluation out publishes it alone: its ended list comes with the next
 * refresh). Every write is ONE statement, made under the estimate's lock (one evaluation at a time), its data read in a snapshot opened AFTER the
 * lock was taken (DeliveryEstimates::fill, ::refresh).
 */
final class DeliveryEstimateCache
{
    /** The body's format: a change of what the result holds or how it is packed. */
    public const FORMAT = 3;
    /** The rows of delivery_est_cache. */
    public const EVALUATION = 1;
    public const EXITS = 2;
    /** A row serves the lag-allowed writes for at most this long after its snapshot was opened (DE17). */
    public const VALID_SECONDS = 900;
    /** The refresh works the rows out again once they are this old (DE18: every minute's run otherwise leaves them). */
    public const REFRESH_SECONDS = 300;

    /** Off: nothing kept, every evaluation worked out where it is asked (the evaluation's own tests turn it off: EstTestCase). */
    public static bool $enabled = true;
    /** Read only (bin/delivery_estimates.php --show): a kept row used when it may be, else worked out here; never a lock, never a write. */
    public static bool $readOnly = false;
    /** Seconds a page or the refresh waits for the evaluation another worker is working out. */
    public static int $lockWait = 15;
    /**
     * The production timing script's store in memory instead of the table (production has no 0087 while it is timed; nothing is written there):
     * row id => [stamp, body, made_at, refreshed_at, generation]. Null: the table.
     *
     * @var array<int, array{0: string, 1: string, 2: string, 3: ?string, 4: string}>|null
     */
    public static ?array $memory = null;
    /** The timing script's probe of the database's share of a row read or write (it sends or fetches a body of the same size). */
    public static ?\Closure $probe = null;
    /** The timing script's memory store keeps the revision in its process too (production is timed before 0087): moved on to simulate a change. */
    public static int $memoryRevision = 0;
    /** @var array<string, int> what happened (the tests and the timing script read it) */
    public static array $counts = ['hit' => 0, 'computed' => 0, 'stored' => 0, 'waited' => 0, 'unread' => 0, 'stale' => 0, 'future' => 0, 'refreshed' => 0, 'skipped' => 0,
        'missed' => 0];

    /** @var array<string, string> "connection:serial:context" => the must-match stamp of that snapshot and context */
    private static array $stamps = [];
    /** @var array<string, string> "connection:serial" => the stamp last read in that snapshot (known()) */
    private static array $known = [];
    /** @var array<string, Db> the second connection per database (the lock, the row as it is now, the write) */
    private static array $side = [];
    private static ?string $code = null;

    /**
     * The must-match stamp's reads (DE17, DE18): the revision (one row by its primary key) and, as a belt, each ONE index read (the PRIMARY key's end,
     * a unique or covering index counted; the config tables, a few rows each, read whole). The memory store (the timing script) reads no revision
     * table: its revision is kept in the process, and one row read by its primary key stands in for the read's cost.
     *
     * @return array<string, string> part => its SELECT (one value)
     */
    public static function parts(): array
    {
        $sum = static fn (string $cols): string => "CONCAT_WS(':', COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', {$cols}))))";
        $n = static fn (string $c): string => "IFNULL({$c}, '~')";
        // no part moves with a bill's "loading" step (its rows and allocations, 500 a transaction, counting nowhere): the promotion's revision is
        // what moves the stamp (the final review of 7bbd8bd1, astra Medium: a weekly Royal Mail upload made pages cold chunk after chunk)
        return ['revision' => self::$memory !== null ? 'SELECT ' . self::$memoryRevision . ' + 0 * COUNT(*) FROM channel FORCE INDEX (PRIMARY) WHERE id = 1'
            : 'SELECT rev FROM delivery_est_revision WHERE id = 1'] + [
            'invoice_live' => 'SELECT COUNT(live_key) FROM carrier_invoice FORCE INDEX (uq_carrier_invoice_live) WHERE live_key IS NOT NULL',
            'dpd_lines' => "SELECT GROUP_CONCAT(CONCAT(s, '=', n) ORDER BY s) FROM (SELECT match_state AS s, COUNT(*) AS n FROM carrier_invoice_line "
                . 'FORCE INDEX (ix_carrier_invoice_line_state) GROUP BY match_state) t',
            'report_new' => 'SELECT MAX(id) FROM carrier_report_import',
            'report_days' => "SELECT CONCAT_WS(':', COUNT(*), SUM(TO_DAYS(day) + account_id * 1000003)) FROM carrier_day_cover",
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
        // kept per snapshot AND context (a run that straddles UK midnight never publishes day D+1's evaluation under day D's stamp: Fable L1)
        $key = spl_object_id($db) . ':' . $serial . ':' . hash('crc32b', json_encode($context, JSON_THROW_ON_ERROR));
        if (isset(self::$stamps[$key])) {
            self::$known[spl_object_id($db) . ':' . $serial] = self::$stamps[$key];
            return self::$stamps[$key];
        }
        $read = static function () use ($db): array {
            $parts = self::parts();
            return $db->pdo()->query('SELECT ' . implode(', ', array_map(static fn (string $k, string $q): string => "({$q}) AS `{$k}`", array_keys($parts), $parts)))
                ->fetch(\PDO::FETCH_ASSOC) ?: [];
        };
        try {
            $row = $read();
        } catch (\PDOException $e) {
            throw self::unavailable('the must-match stamp', $e); // its revision's table missing or refused: never a weaker stamp
        }
        if (self::$memory === null && ($row['revision'] ?? null) === null) {
            // the revision's one row missing: a must-match change could not move the stamp, so no kept row may be served or published (the final
            // review of 7bbd8bd1, astra High 6); health says est_cache_missing
            throw new DeliveryEstimateUnavailable('the must-match revision\'s row (delivery_est_revision id 1) is missing');
        }
        $stamp = hash('sha256', json_encode(['format' => self::FORMAT, 'code' => self::code(), 'context' => $context, 'data' => $row], JSON_THROW_ON_ERROR));
        self::$stamps = array_slice(self::$stamps, -3, null, true) + [$key => $stamp];
        self::$known = array_slice(self::$known, -3, null, true) + [spl_object_id($db) . ':' . $serial => $stamp];
        return $stamp;
    }

    /** The must-match stamp of this snapshot when it was read already (stamp()), else null. */
    public static function known(Db $db): ?string
    {
        $serial = ProfitDays::serial($db);
        return $serial === null ? null : (self::$known[spl_object_id($db) . ':' . $serial] ?? null);
    }

    /**
     * The page's evaluation: the kept row of this stamp when it may be used (as the page's snapshot sees it, or as it is now: a worker published it
     * meanwhile); else, off or read only, $compute() here (nothing written); else a MISS: ProfitDays::snapshot works it out under the lock in a
     * snapshot of its own and runs the page's reads again (DeliveryEstimates::fill).
     *
     * @param \Closure(): array<mixed> $compute
     * @return array<mixed>
     */
    public static function evaluation(Db $db, string $stamp, \Closure $compute): array
    {
        if (!self::$enabled) {
            self::$counts['computed']++;
            return $compute();
        }
        try {
            $v = self::usable(self::read($db, self::EVALUATION), $stamp);
            if ($v === null) {
                $v = self::usable(self::read(self::$memory === null && !self::$readOnly ? self::side($db) : $db, self::EVALUATION), $stamp);
            }
        } catch (DeliveryEstimateUnavailable $e) {
            if (!self::$readOnly) {
                throw $e;
            }
            $v = null; // read only (bin/delivery_estimates.php --show): worked out here
        }
        if ($v !== null) {
            self::$counts['hit']++;
            return $v;
        }
        if (self::$readOnly) {
            self::$counts['computed']++;
            return $compute();
        }
        self::$counts['missed']++;
        throw new DeliveryEstimateMiss('no kept delivery estimate of this stamp');
    }

    /**
     * The 60-day ended list of the evaluation's generation, kept with it (the refresh publishes both together). Null: not published for that
     * generation yet (the drill-down says it comes with the next refresh). Off or read only: $compute() here.
     *
     * @param \Closure(): array<mixed> $compute
     * @return ?array<mixed>
     */
    public static function endedList(Db $db, string $stamp, string $generation, \Closure $compute): ?array
    {
        if (!self::$enabled || self::$readOnly) {
            self::$counts['computed']++;
            return $compute();
        }
        foreach ([$db, self::$memory === null ? self::side($db) : $db] as $c) {
            $row = self::read($c, self::EXITS);
            if ($row !== null && $row[4] === $generation && ($v = self::usable($row, $stamp)) !== null) {
                self::$counts['hit']++;
                return $v;
            }
        }
        return null;
    }

    /**
     * Whether the kept rows of $stamp are whole and of ONE generation (the evaluation and its ended list), fresh and younger than $age seconds.
     *
     * @param Db $db as it sees them (a snapshot, or the second connection: as they are now)
     */
    public static function current(Db $db, string $stamp, float $age): bool
    {
        $a = self::read($db, self::EVALUATION, false);
        $b = self::read($db, self::EXITS, false);
        return $a !== null && $b !== null && $a[0] === $stamp && $b[0] === $stamp && $a[4] === $b[4] && self::fresh($a[2], self::VALID_SECONDS) && self::age($a[2]) < $age
            && self::fresh($b[2], self::VALID_SECONDS);
    }

    /** The row as it is NOW (the second connection, or the memory store): the evaluation of $stamp when it may be used, else null. */
    public static function latest(Db $db, string $stamp): ?array
    {
        return self::usable(self::read(self::$memory === null ? self::side($db) : $db, self::EVALUATION), $stamp);
    }

    /**
     * The rows written whole in ONE statement, under the lock (fill(), refresh()): each [id, stamp, result, seconds, made_at]; one generation for
     * all of them. The refresh notes its run on the evaluation row (refreshed_at); a page leaves the note as it was.
     *
     * @param list<array{0: int, 1: string, 2: array<mixed>, 3: float, 4: string}> $rows
     */
    public static function publish(Db $db, array $rows, string $generation, string $by): int
    {
        $now = Clock::db(DeliveryEstimates::now());
        $bytes = 0;
        $vals = [];
        foreach ($rows as [$id, $stamp, $v, $seconds, $at]) {
            $body = self::encode($v, $stamp);
            $bytes += strlen($body);
            $vals[] = [$id, $stamp, $body, $seconds, $at];
        }
        if (self::$memory !== null) {
            foreach ($vals as [$id, $stamp, $body, , $at]) {
                if (self::$probe !== null) {
                    (self::$probe)('write', $body);
                }
                self::$memory[$id] = [$stamp, $body, $at, $by === 'refresh' ? $now : (self::$memory[$id][3] ?? null), $generation];
            }
            self::$counts['stored']++;
            return $bytes;
        }
        $params = [];
        $lock = self::lockName($db);
        foreach ($vals as [$id, $stamp, $body, $seconds, $at]) {
            array_push($params, $lock, $id, $stamp, $body, strlen($body), round(min($seconds, 999999.0), 3), $at, $by, $generation, $by === 'refresh' ? $now : null);
        }
        // ONE statement on the connection that took the lock, as it is (never side(), which would open a new one if it had died: the re-check of
        // e9ab77bd, astra Medium 10): each row's id is NULL unless that connection holds the estimate's lock AS THE ROW IS WRITTEN, so a lost lock
        // writes nothing (MySQL refuses the NULL id: 1048) and a dead connection fails; never an older evaluation over the one another worker made
        $held = self::$side[self::sideKey($db)] ?? throw new DeliveryEstimateUnavailable('the estimate\'s lock is held by no connection of this process: nothing published');
        try {
            $held->exec('INSERT INTO delivery_est_cache (id, stamp, body, bytes, seconds, made_at, made_by, generation, refreshed_at) VALUES '
                . implode(', ', array_fill(0, count($vals), '(IF(IS_USED_LOCK(?) <=> CONNECTION_ID(), ?, NULL), ?, ?, ?, ?, ?, ?, ?, ?)'))
                . ' AS n ON DUPLICATE KEY UPDATE stamp = n.stamp, body = n.body, bytes = n.bytes, '
                . 'seconds = n.seconds, made_at = n.made_at, made_by = n.made_by, generation = n.generation, refreshed_at = '
                . ($by === 'refresh' ? 'n.refreshed_at' : 'delivery_est_cache.refreshed_at'), $params);
        } catch (\PDOException $e) {
            if (in_array(Db::driverCode($e), [1048, 3819], true)) { // the NULL id refused (or its CHECK, ids 1 and 2 only)
                throw new DeliveryEstimateUnavailable('the estimate\'s lock was lost with its connection: nothing published');
            }
            throw self::unavailable('the kept rows\' write', $e);
        }
        self::$counts['stored']++;
        return $bytes;
    }

    /** Whether the must-match revision's one row is there (health(): a schema the release does not expect). */
    public static function hasRevision(Db $db): bool
    {
        try {
            return $db->value('SELECT rev FROM delivery_est_revision WHERE id = 1') !== null;
        } catch (\PDOException $e) {
            if (in_array(Db::driverCode($e), [1142, 1143, 1146], true)) {
                return false; // missing, or the app login may not read it
            }
            throw $e;
        }
    }

    /** The refresh ran and found the rows current: noted on the evaluation row (health()). */
    public static function noted(Db $db): void
    {
        $now = Clock::db(DeliveryEstimates::now());
        if (self::$memory !== null) {
            if (isset(self::$memory[self::EVALUATION])) {
                self::$memory[self::EVALUATION][3] = $now;
            }
            return;
        }
        try {
            self::side($db)->exec('UPDATE delivery_est_cache SET refreshed_at = ? WHERE id = ?', [$now, self::EVALUATION]);
        } catch (\PDOException $e) {
            throw self::unavailable('the refresh\'s note', $e);
        }
    }

    /** The estimate's lock (one evaluation at a time, the pages and the refresh): had within $wait seconds? */
    public static function lock(Db $db, ?int $wait = null): bool
    {
        if (self::$memory !== null) {
            return true;
        }
        try {
            $got = (int) (self::side($db)->value('SELECT GET_LOCK(?, ?)', [self::lockName($db), $wait ?? self::$lockWait]) ?? 0) === 1;
        } catch (\PDOException $e) {
            throw self::unavailable('the estimate\'s lock', $e);
        }
        if (!$got) {
            self::$counts['waited']++;
        }
        return $got;
    }

    public static function unlock(Db $db): void
    {
        if (self::$memory === null) {
            try {
                self::side($db)->value('SELECT RELEASE_LOCK(?)', [self::lockName($db)]);
            } catch (\PDOException) {
                // the side connection gone: MySQL released the lock with it
            }
        }
    }

    /**
     * When the refresh last ran (wrote or kept the rows) and when the evaluation row's snapshot was opened, as the database has them now (health()).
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
            if (in_array(Db::driverCode($e), [1142, 1143, 1146], true)) {
                return null; // missing, or the app login may not read it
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

    /** Seconds since a database time, by the ONE clock the estimate keeps (DeliveryEstimates::now(): UTC; the tests' clock when set). */
    public static function age(string $at): float
    {
        return (float) DeliveryEstimates::now()->format('U.u') - (float) Clock::fromDb($at)->format('U.u');
    }

    /** A row's time is fresh: not older than $max seconds and not still to come (a clock stepped back: never used, DE18). */
    public static function fresh(string $at, float $max): bool
    {
        $age = self::age($at);
        if ($age < 0) {
            self::$counts['future']++;
            return false;
        }
        return $age <= $max;
    }

    /** The lock the pages and the refresh share (one evaluation at a time per database). */
    public static function lockName(Db $db): string
    {
        return 'cw_delivery_est.' . ($db->settings->database ?? '');
    }

    /** @param ?array{0: string, 1: string, 2: string, 3: ?string, 4: string} $row @return ?array<mixed> its result when it is of this stamp and fresh */
    private static function usable(?array $row, string $stamp): ?array
    {
        if ($row === null || $row[0] !== $stamp) {
            return null;
        }
        if (!self::fresh($row[2], self::VALID_SECONDS)) {
            self::$counts['stale']++;
            return null; // too old (the refresh stopped) or of a time still to come: never served (health() says so)
        }
        return self::decode($row[1], $stamp);
    }

    /** @return ?array{0: string, 1: string, 2: string, 3: ?string, 4: string} [stamp, body, made_at, refreshed_at, generation] of row $id as $db sees it */
    private static function read(Db $db, int $id, bool $body = true): ?array
    {
        if (self::$memory !== null) {
            $row = self::$memory[$id] ?? null;
            if ($row !== null && $body && self::$probe !== null) {
                (self::$probe)('read', $row[1]);
            }
            return $row;
        }
        try {
            $r = $db->pdo()->prepare('SELECT stamp, ' . ($body ? 'body' : "''") . ', made_at, refreshed_at, generation FROM delivery_est_cache WHERE id = ?');
            $r->execute([$id]);
            $row = $r->fetch(\PDO::FETCH_NUM);
            $r->closeCursor();
        } catch (\PDOException $e) {
            throw self::unavailable('the kept rows', $e); // missing or refused: the page is drawn without the estimate, never worked out unlocked
        }
        return $row === false ? null : [(string) $row[0], (string) $row[1], (string) $row[2], $row[3] === null ? null : (string) $row[3], (string) $row[4]];
    }

    /** Why the estimate cannot be had on this request (DeliveryEstimateUnavailable): what could not be read or written and the database's code. */
    public static function unavailable(string $what, \PDOException $e): DeliveryEstimateUnavailable
    {
        return new DeliveryEstimateUnavailable(sprintf('%s could not be read or written: database error %s', $what, Db::driverCode($e) ?? 'unknown'), 0, $e);
    }

    /** The second connection to the same database (never in a transaction: the lock, the row as it is now, the write). */
    /** The key of a database's second connection (side()). */
    private static function sideKey(Db $db): string
    {
        $s = $db->settings;
        return $s->host . ':' . $s->port . '/' . ($s->database ?? '') . '@' . $s->user;
    }

    public static function side(Db $db): Db
    {
        $s = $db->settings;
        $key = self::sideKey($db);
        $side = self::$side[$key] ?? null;
        if ($side !== null) {
            try {
                $side->value('SELECT 1');
            } catch (\PDOException) {
                $side = null; // gone: a new one
            }
        }
        try {
            return self::$side[$key] = $side ?? Db::connect($s);
        } catch (\PDOException $e) {
            throw self::unavailable('the second connection', $e);
        }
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
