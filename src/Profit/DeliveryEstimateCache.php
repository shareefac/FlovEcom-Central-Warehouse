<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Clock;
use CW\Db;
use CW\Reports\ReportRefresh;

/**
 * The stamp-checked cache of the delivery estimate (CW-1197, docs/decisions.md DE16; PLAN 6.4's fallback, the lead's decision of 30 Nov 2026
 * after the production timing of a6ade73): the evaluation is still worked out exactly as before (DeliveryEstimates::work); this only keeps the
 * LAST one with the stamp of the data it was worked out from, and hands it to a page whose own stamp is the same.
 *
 * THE RULE: a page never shows an estimate worked out against another stamp. The stamp (stamp()) is read in the page's OWN snapshot, as one
 * statement, from every table the evaluation (and its 60-day ended list) reads, each by a figure that moves with every write that can change
 * what is read there (the writers checked 30 Nov 2026):
 *  - sale_parcel: the exact sum of updated_at, which its one writer OrderSnapshots sets to the moment of every write (the order's writes one
 *    after another under its guards): each write moves its row on, never back, so the sum grows with every write committed, in whatever order
 *    (DeliveryEstimatesCacheTest C6 keeps every writer so); sale_order: its paid days weighted by the order's key, on its day index;
 *  - rows that change in place: a checksum of the current rows (the DPD lines by key and match state, on their state index; the bills, the
 *    report cover, the Parcel2Go parcels, lines and shares, the accounts, their shops, the shops, the products, the estimate's settings);
 *  - rows only ever added, a column only ever set once: counts, which only grow, so two moments with the same counts saw the same rows
 *    (carrier_allocation: added, then ended once; carrier_label: added, its fields filled from NULL once; carrier_bill_row: added);
 *  - each main shop's CW start; and from PHP: today (the age cap, the close days, the lookback), the tests' and gate's knobs (backlog, a report
 *    day taken out), the code (a fingerprint of the files the evaluation runs) and this format.
 * Counts and checksums are compared whole (sha256 of them all), never "newer than": two writers that commit out of id or time order still
 * move the stamp.
 *
 * The protocol (get()): the row as the page's snapshot sees it, used when its stamp is the page's; else, one evaluation at a time (a named lock
 * on a second connection, so ten web workers never work it out at once), the row as it is NOW (another worker may have just written it for the
 * same stamp), else worked out in the page's snapshot and written whole in ONE statement (INSERT ... ON DUPLICATE KEY UPDATE). A row whose body
 * names another stamp, or cannot be read, is never used. No lock within LOCK_WAIT seconds: worked out anyway (the right figure), not written.
 */
final class DeliveryEstimateCache
{
    /** The body's format: a change of what the result holds or how it is packed. */
    public const FORMAT = 1;
    /** The rows of delivery_est_cache. */
    public const EVALUATION = 1;
    public const EXITS = 2;

    /** Off: every page works its evaluation out (the tests of the evaluation itself may turn it off). */
    public static bool $enabled = true;
    /** Seconds a page waits for the evaluation another worker is working out. */
    public static int $lockWait = 15;
    /**
     * The production timing script's store in memory instead of the table (production has no 0087 while it is timed; nothing is written there):
     * row id => [stamp, body]. Null: the table.
     *
     * @var array<int, array{0: string, 1: string}>|null
     */
    public static ?array $memory = null;
    /** The timing script's probe of the database's share of a row read or write (it sends or fetches a body of the same size). */
    public static ?\Closure $probe = null;
    /** @var array{hit: int, computed: int, stored: int, waited: int, unread: int} what happened (the tests and the timing script read it) */
    public static array $counts = ['hit' => 0, 'computed' => 0, 'stored' => 0, 'waited' => 0, 'unread' => 0];

    /** @var array<string, string> "connection:serial" => the stamp of that snapshot */
    private static array $stamps = [];
    /** @var array<string, Db> the second connection per database (the lock, the row as it is now, the write) */
    private static array $side = [];
    private static ?string $code = null;
    /** The table is not there (a schema before 0087): no cache in this process. */
    private static bool $absent = false;

    /**
     * The stamp of the data in the caller's snapshot (once per snapshot): sha256 of every figure above.
     *
     * @param array<string, mixed> $context today and the knobs the evaluation takes from PHP
     */
    public static function stamp(Db $db, array $context): string
    {
        $serial = ProfitDays::serial($db) ?? throw new \LogicException('DeliveryEstimateCache::stamp() runs only inside ProfitDays::snapshot');
        $key = spl_object_id($db) . ':' . $serial;
        if (isset(self::$stamps[$key])) {
            return self::$stamps[$key];
        }
        $sum = static fn (string $cols): string => "CONCAT_WS(':', COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', {$cols}))), SUM(CRC32(CONCAT_WS('|', {$cols}))))";
        $n = static fn (string $c): string => "IFNULL({$c}, '~')";
        $parts = [
            // rows that change in place: a checksum of the current rows
            // every write of a parcel moves its updated_at on (never back): the exact sum of them grows with each write committed, in any order
            'sale_parcel' => "SELECT CONCAT_WS(':', COUNT(*), SUM(UNIX_TIMESTAMP(updated_at))) FROM sale_parcel",
            // the paid day of each paid order, on the day index (the order's key weighted: a day moved moves the sum)
            'sale_order' => "SELECT CONCAT_WS(':', COUNT(*), SUM((CRC32(order_ref) + channel_id) * TO_DAYS(day)), SUM(TO_DAYS(day))) FROM sale_order "
                . 'FORCE INDEX (ix_sale_order_day) WHERE day IS NOT NULL',
            'invoice_line' => "SELECT CONCAT_WS(':', COUNT(*), BIT_XOR(CRC32(CONCAT(invoice_id, '|', line_no, '|', match_state)))) FROM carrier_invoice_line "
                . 'FORCE INDEX (ix_carrier_invoice_line_state)',
            'invoice' => 'SELECT ' . $sum("id, carrier, account, invoice_no, {$n('invoice_date')}, period_from, period_to, channel_id, status, {$n('ended_at')}, "
                . $n('ended_actor')) . ' FROM carrier_invoice',
            'day_cover' => 'SELECT ' . $sum('account_id, day, import_id') . ' FROM carrier_day_cover',
            'p2g_parcel' => 'SELECT ' . $sum("account_id, order_line_id, parcel_no, {$n('tracking_no')}, {$n('cw_channel_id')}, {$n('cw_order_ref')}, {$n('cw_parcel_ref')}")
                . ' FROM p2g_parcel',
            'p2g_line' => 'SELECT ' . $sum('account_id, order_line_id, parcels') . ' FROM p2g_line',
            'p2g_charge' => 'SELECT ' . $sum("invoice_id, row_no, account_id, order_line_id, kind") . ' FROM p2g_charge',
            'account' => 'SELECT ' . $sum("id, carrier, account_no, name, state, {$n('main_party_id')}") . ' FROM carrier_account',
            'account_party' => 'SELECT ' . $sum('account_id, party_id, from_day') . ' FROM carrier_account_party',
            'party' => 'SELECT ' . $sum("id, {$n('channel_id')}, {$n('channel_from')}") . ' FROM delivery_party',
            'channel' => 'SELECT ' . $sum('id, code') . ' FROM channel',
            'product' => 'SELECT ' . $sum("carrier, product_code, kind, {$n('service_code')}, name") . ' FROM carrier_product',
            'settings' => 'SELECT ' . $sum('setting_key, CAST(value_json AS CHAR)') . " FROM app_setting WHERE setting_key LIKE 'delivery.est\\\\_%'",
            // rows only added (and a column set once): counts
            'allocation' => "SELECT CONCAT_WS(':', COUNT(*), COUNT(ended_at), MAX(id)) FROM carrier_allocation",
            'label' => "SELECT CONCAT_WS(':', COUNT(*), COUNT(service_code), COUNT(manifest_day), MAX(id)) FROM carrier_label FORCE INDEX (ix_carrier_label_day)",
            'label_manifest' => 'SELECT COUNT(manifest_no) FROM carrier_label FORCE INDEX (ix_carrier_label_manifest)',
            'bill_row' => "SELECT CONCAT_WS(':', COUNT(*), SUM(qty), SUM(net_pence)) FROM carrier_bill_row",
            // each main shop's CW start (DeliveryBills::startDay)
            'cw_start' => "SELECT GROUP_CONCAT(x ORDER BY x) FROM (SELECT DISTINCT CONCAT(p.channel_id, '@', IFNULL((SELECT MIN(r.created_at) FROM reservation r "
                . "WHERE r.channel_id = p.channel_id), '-')) AS x FROM carrier_account a JOIN delivery_party p ON p.id = a.main_party_id WHERE a.carrier IN ('dpd', 'royal_mail') "
                . 'AND p.channel_id IS NOT NULL) t',
        ];
        $sql = 'SELECT ' . implode(', ', array_map(static fn (string $k, string $q): string => "({$q}) AS `{$k}`", array_keys($parts), $parts));
        $row = $db->pdo()->query($sql)->fetch(\PDO::FETCH_ASSOC) ?: [];
        $stamp = hash('sha256', json_encode(['format' => self::FORMAT, 'code' => self::code(), 'context' => $context, 'data' => $row], JSON_THROW_ON_ERROR));
        self::$stamps = array_slice(self::$stamps, -3, null, true) + [$key => $stamp];
        return $stamp;
    }

    /**
     * The cached row $id when its stamp is $stamp, else $compute() (in the caller's snapshot), written whole for the next page.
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
        if ($row !== null && $row[0] === $stamp && ($v = self::decode($row[1], $stamp)) !== null) {
            self::$counts['hit']++;
            return $v;
        }
        // one evaluation at a time; the row as it is now (another worker may have written it for this stamp while we waited)
        $side = self::$memory === null ? self::side($db) : null;
        $lock = 'cw_delivery_est.' . ($db->settings->database ?? '');
        $got = $side === null ? 1 : (int) ($side->value('SELECT GET_LOCK(?, ?)', [$lock, self::$lockWait]) ?? 0);
        if ($got !== 1) {
            self::$counts['waited']++;
        }
        try {
            $row = self::read($side ?? $db, $id);
            if ($row !== null && $row[0] === $stamp && ($v = self::decode($row[1], $stamp)) !== null) {
                self::$counts['hit']++;
                return $v;
            }
            $t = microtime(true);
            $v = $compute();
            self::$counts['computed']++;
            if ($got === 1) {
                self::write($side, $id, $stamp, self::encode($v, $stamp), microtime(true) - $t);
                self::$counts['stored']++;
            }
            return $v;
        } finally {
            if ($side !== null && $got === 1) {
                $side->value('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }

    /** The stamp of this snapshot when it was read already (stamp()), else null. */
    public static function known(Db $db): ?string
    {
        $serial = ProfitDays::serial($db);
        return $serial === null ? null : (self::$stamps[spl_object_id($db) . ':' . $serial] ?? null);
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

    /** @return ?array{0: string, 1: string} [stamp, body] of row $id as $db sees it (the memory store: as it is) */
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
            $r = $db->pdo()->prepare('SELECT stamp, body FROM delivery_est_cache WHERE id = ?');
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
        return $row === false ? null : [(string) $row[0], (string) $row[1]];
    }

    private static function write(?Db $side, int $id, string $stamp, string $body, float $seconds): void
    {
        if (self::$memory !== null) {
            if (self::$probe !== null) {
                (self::$probe)('write', $body);
            }
            self::$memory[$id] = [$stamp, $body];
            return;
        }
        // ONE statement: the row is whole or not written
        $side?->exec('INSERT INTO delivery_est_cache (id, stamp, body, bytes, seconds, made_at) VALUES (?, ?, ?, ?, ?, ?) AS n ON DUPLICATE KEY UPDATE '
            . 'stamp = n.stamp, body = n.body, bytes = n.bytes, seconds = n.seconds, made_at = n.made_at',
            [$id, $stamp, $body, strlen($body), round(min($seconds, 999999.0), 3), Clock::db(Clock::now())]);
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
