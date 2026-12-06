<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Clock;
use CW\Db;
use CW\Reports\ReportRefresh;

/**
 * Delivery not billed yet (estimated): CW-1197, docs/decisions.md DE1-DE15, design cw_work/cw1197_estimated_delivery/PLAN.md v3 (the owner's
 * answers of 30 Nov 2026: Q1, Q2, Q3 yes).
 *
 * NOTHING about the estimate is stored for a figure (DE1). evaluate() works it out in the caller's ONE consistent snapshot
 * (ProfitDays::snapshot: the same moment as the profit_day sums) from the live tables, once per snapshot (memo keyed by the connection and the
 * snapshot's serial, DE3), for every shop and the whole read scope; the pages only SELECT from its result. Three parts:
 *
 *  Part A  each DPD / Royal Mail parcel in the read scope (scope()) gets ONE status from the live evidence, the first rule that fits (DE5;
 *          statusOf()): real (its base charge is on it), covered (its charge is in a shop's profit though not on its order: a Parcel2Go price
 *          booked elsewhere, a DPD postage line not matched, a Royal Mail label priced elsewhere, a unit billed above the day's labels taken by
 *          count), outside (a party with no shop, before CW start), estimated (held for a check / its bill replaced or undone / plain), no price
 *          yet, or ended with its reason (the bills past it, the age cap). Only "estimated" counts, at its service's rate, on the order's paid day.
 *  Part B  Royal Mail charges still to come for labels already priced (partB()): per account x service day x flat product, (labels priced -
 *          units charged) x the first charging bill's price, split between the holders as PooledPlanner splits a day line; a shop's share counts
 *          on the service day in that shop. Credits and the planner's rounding are never part of it.
 *  Part C  the rates (rates()), per carrier account, from the newest bill in the same snapshot: DPD per service of the parcel on the newest
 *          bill with at least delivery.est_rate_min_parcels of them; Royal Mail flat products the price of the newest fully charged day;
 *          Special Delivery the average base label price of the fully charged manifests of the lookback. No fallback across services.
 *
 * The only write is the nightly note (note(): delivery_est_snapshot, one transaction), read by the "how close was it" panel and health().
 */
final class DeliveryEstimates
{
    public const MODES = ['off', 'preview', 'on'];
    /** The settings and the value each takes while its row is not there (a schema before 0087). */
    public const DEFAULTS = ['delivery.est_mode' => 'off', 'delivery.est_close_days_dpd' => 7, 'delivery.est_close_days_royal_mail' => 14, 'delivery.est_max_days' => 45,
        'delivery.est_bill_gap_days' => 10, 'delivery.est_rate_min_parcels' => 10, 'delivery.est_rate_lookback_days' => 35, 'delivery.est_unread' => '',
        'delivery.est_unread_max_days' => 120, 'delivery.est_alert_listed' => 25];
    /** The carriers estimated (carrier group => the parcels' carrier words in CW). */
    public const GROUPS = ['dpd' => DeliveryBills::DPD_PARCELS, 'royal_mail' => ['royal_mail']];
    /** The statuses (DE5); only the three estimated ones count. */
    public const ESTIMATED = ['estimated', 'estimated_held', 'estimated_replaced'];
    public const STATUSES = ['real', 'covered_p2g', 'covered_dpd', 'covered_elsewhere', 'covered_excess', 'outside', 'estimated_held', 'estimated_replaced',
        'estimated', 'no_rate', 'ended'];
    /** Why an estimate ended (rule 11, DE6). */
    public const ENDED = ['bills_past', 'never_charged', 'no_label', 'age_cap'];
    /** The booked excess's reach-back (rule 7, H6 of the Codex checks of d10a2030 and f84bc386) stops at most this many days before the age cap. */
    public const RECONCILE_FLOOR = 60;
    /** The held reasons of a label that found its CW parcel (LabelDestinations::HELD less those of a label on no CW parcel). */
    public const HELD_WITH_PARCEL = ['two_parcels', 'other_shop', 'carrier', 'ref_differs', 'ref_unusable', 'shop_differs'];
    /** The days a Royal Mail parcel with no label may have been manifested on: its label day to this many days after. */
    public const NO_LABEL_DAYS = 3;
    /** The panel scores a paid week once its estimate is below this share of its delivery cost (basis points: 1%). */
    public const SETTLED_BP = 100;

    /** @var (\Closure(): \DateTimeImmutable)|null the tests' clock (today), else now */
    public static ?\Closure $testClock = null;
    /** bin/delivery_estimates.php --time --backlog=N: the close days raised by N in that run only (bills N days late; nothing is written). */
    public static int $backlogDays = 0;
    /** The go-live gate G5 only (PLAN 6.4): these days read as covered by no report (the wider scope of a missing report; nothing is written). @var list<string> */
    public static array $assumeUncovered = [];
    /**
     * The go-live gate G5 only (DE18: the authenticated pages timed in preview as the switch would show them): the mode this process reads in place of
     * the setting (null: the setting). Nothing is written; every other process reads the setting.
     */
    public static ?string $gateMode = null;
    /** Where an error of the estimate's own tables is logged (null: PHP's error log; the tests catch it). @var (\Closure(string): void)|null */
    public static ?\Closure $log = null;
    /** How many evaluations were worked out (not memo hits, not the kept one served: DE17 6): at most one per page snapshot (DE3), none warm. */
    public static int $evaluations = 0;
    /** @var array<string, array<string, mixed>> "connection:serial" => its evaluation */
    private static array $memo = [];
    /** @var array<string, string> "Y-m-d H" (UTC) => its UK day */
    private static array $ukDays = [];
    /** The as_of of the last evaluation handed out (workedOut()). */
    private static ?string $asOf = null;
    /** This request draws no estimate: it could not be worked out in time (updating(), DE18). */
    private static bool $updating = false;
    /** Why the estimate's own tables failed in this process, if they did (unavailable()): the nightly note does not wait for that. */
    private static ?string $lastUnavailable = null;

    // ---- settings and mode ---------------------------------------------------------------------------------------------------------------

    /** @return array<string, int|string> the estimate's settings as stored (DEFAULTS for a row that is not there) */
    public static function settings(Db $db): array
    {
        $out = self::DEFAULTS;
        foreach ($db->all("SELECT setting_key, CAST(value_json AS CHAR) AS v FROM app_setting WHERE setting_key LIKE 'delivery.est\\_%'") as $r) {
            $k = (string) $r['setting_key'];
            if (!array_key_exists($k, $out)) {
                continue;
            }
            $v = json_decode((string) $r['v'], true);
            if (is_int(self::DEFAULTS[$k])) {
                $out[$k] = is_int($v) ? $v : (is_string($v) && preg_match('/^\d{1,9}$/D', $v) === 1 ? (int) $v : self::DEFAULTS[$k]);
            } else {
                $out[$k] = is_string($v) ? $v : self::DEFAULTS[$k];
            }
        }
        if (!in_array($out['delivery.est_mode'], self::MODES, true)) {
            $out['delivery.est_mode'] = 'off';
        }
        return $out;
    }

    /** off, preview or on (DE2): a value not understood is off. */
    public static function mode(Db $db): string
    {
        if (self::$gateMode !== null) {
            return self::$gateMode;
        }
        return (string) self::settings($db)['delivery.est_mode'];
    }

    /** Today's UK day (the tests' clock when set). */
    public static function today(): string
    {
        return ReportRefresh::ukDay(Clock::db(self::now()));
    }

    /** Now (the tests' clock when set): the evaluation's "as of" and the note's time. */
    public static function now(): \DateTimeImmutable
    {
        return self::$testClock !== null ? (self::$testClock)() : Clock::now();
    }

    /**
     * The unread accounts (Q3, DE7): "carrier:shop:account whose prices are used:first day", several separated by commas; a part not understood
     * is left out (the Settings rule refuses it on the way in).
     *
     * @return list<array{carrier: string, shop: string, account: string, from: string}>
     */
    public static function unread(string $raw): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $part) {
            if (preg_match('/^(royal_mail|dpd):([a-z][a-z0-9_]{0,31}):([A-Za-z0-9-]{1,32}):(20[0-9]{2}-[01][0-9]-[0-3][0-9])$/D', $part, $m) === 1) {
                $out[] = ['carrier' => $m[1], 'shop' => $m[2], 'account' => $m[3], 'from' => $m[4]];
            }
        }
        return $out;
    }

    // ---- the evaluation -------------------------------------------------------------------------------------------------------------------

    /**
     * THE evaluation (DE1, DE3), for every shop, in the caller's snapshot; once per snapshot (memo). Refuses to run outside ProfitDays::snapshot.
     *
     * @return array<string, mixed>
     */
    public static function evaluate(Db $db): array
    {
        $serial = ProfitDays::serial($db) ?? throw new \LogicException('DeliveryEstimates::evaluate() runs only inside ProfitDays::snapshot (one consistent moment)');
        $key = spl_object_id($db) . ':' . $serial;
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        // an earlier snapshot of this connection is over (a snapshot asked for inside one joins it): its evaluation is let go before the next
        // one is built (the production timing of 94d9e0b: never two evaluations held at once)
        foreach (array_keys(self::$memo) as $k) {
            if (str_starts_with($k, spl_object_id($db) . ':')) {
                unset(self::$memo[$k]);
            }
        }
        if (self::$updating) {
            // the page's last run after the estimate could not be worked out in time (its lock busy past the wait): the pages draw none
            throw new \RuntimeException('the delivery estimate is updating: ask updating() before evaluate()');
        }
        // the must-match stamp of this snapshot, then the kept evaluation of the same stamp, fresh (DE16, DE17, DE18); else, off or read only, worked
        // out here; else a miss: ProfitDays::snapshot works it out under the lock in a snapshot of its own (fill()) and runs this page again.
        // $evaluations counts the evaluations worked out (a page served the kept one works out none)
        $today = self::today();
        $stamp = DeliveryEstimateCache::stamp($db, self::context($today));
        $out = DeliveryEstimateCache::evaluation($db, $stamp, static function () use ($db, $serial, $today): array {
            self::$evaluations++;
            return self::work($db, $serial, $today) + ['generation' => str_repeat('0', 32)];
        });
        $out['serial'] = $serial;
        $out['stamp'] = $stamp;
        self::$asOf = (string) $out['as_of'];
        self::$memo = array_slice(self::$memo, -1, null, true) + [$key => $out];
        return $out;
    }

    /**
     * A page found no kept evaluation of its stamp (DeliveryEstimateMiss): called by ProfitDays::snapshot OUTSIDE the page's snapshot. The estimate's
     * lock first (one evaluation at a time: the pages and the refresh), THEN a snapshot of its own: its stamp, the row as it is now (another worker
     * may have published it while this waited: used as it is), else the evaluation worked out there and published (one statement). False: the lock
     * not had within the wait: the page is drawn without the estimate ("updating", DE18), never worked out outside the lock.
     */
    public static function fill(Db $db): bool
    {
        try {
            return self::fillLocked($db);
        } catch (DeliveryEstimateUnavailable $e) {
            self::unavailable($e);
            return false;
        }
    }

    private static function fillLocked(Db $db): bool
    {
        if (!DeliveryEstimateCache::lock($db)) {
            return false;
        }
        try {
            ProfitDays::snapshot($db, static function (Db $db): void {
                $at = Clock::db(self::now()); // the snapshot's own time: its data are as old as this (DE18)
                $serial = (int) ProfitDays::serial($db);
                $today = self::today();
                $stamp = DeliveryEstimateCache::stamp($db, self::context($today));
                if (DeliveryEstimateCache::latest($db, $stamp) !== null) {
                    return; // published meanwhile
                }
                $t = microtime(true);
                self::$evaluations++;
                $gen = bin2hex(random_bytes(16));
                $ev = array_replace(self::work($db, $serial, $today), ['as_of' => $at, 'generation' => $gen]);
                DeliveryEstimateCache::$counts['computed']++;
                DeliveryEstimateCache::publish($db, [[DeliveryEstimateCache::EVALUATION, $stamp, $ev, microtime(true) - $t, $at]], $gen, 'page');
            }, false);
        } finally {
            DeliveryEstimateCache::unlock($db);
        }
        return true;
    }

    /**
     * The refresh (DE17, DE18; bin/delivery_estimates.php --refresh, every minute under its own job lock): off: nothing (before any lock). The kept
     * evaluation and its ended list of ONE generation, of this snapshot's stamp and under REFRESH_SECONDS old: kept at once (the run noted). Else
     * the estimate's lock, then ONE snapshot of its own (read only): the evaluation and its ended list worked out and published together (one
     * statement, one generation). The lock not had within the wait: "busy" (another worker is working it out; nothing written). $mode: the mode it
     * runs in (null: the setting; the kit's gate and the timing script pass it, as the pages' $estMode).
     *
     * @return array{done: string, seconds: float, bytes: int}
     */
    public static function refresh(Db $db, ?string $mode = null): array
    {
        $t = microtime(true);
        if (($mode ?? self::mode($db)) === 'off') {
            return ['done' => 'off', 'seconds' => 0.0, 'bytes' => 0];
        }
        try {
            return self::refreshOn($db, $t);
        } catch (DeliveryEstimateUnavailable $e) {
            // its tables missing or refused: the run fails (bin/delivery_estimates.php exits non-zero) and health says so (est_cache_missing, late)
            self::unavailable($e);
            return ['done' => 'failed', 'seconds' => microtime(true) - $t, 'bytes' => 0, 'error' => $e->getMessage()];
        }
    }

    /** @return array{done: string, seconds: float, bytes: int} refresh() with the mode on or preview */
    private static function refreshOn(Db $db, float $t): array
    {
        // each snapshot reads the UK day ONCE and the stamp and the evaluation use that day (Fable L1); ONE attempt each (no page replay)
        $current = static fn (Db $snap, Db $rows, string $today): bool => DeliveryEstimateCache::current($rows, DeliveryEstimateCache::stamp($snap, self::context($today)),
            DeliveryEstimateCache::REFRESH_SECONDS);
        if (ProfitDays::snapshot($db, static fn (Db $db): bool => $current($db, $db, self::today()), false)) {
            DeliveryEstimateCache::noted($db);
            DeliveryEstimateCache::$counts['skipped']++;
            return ['done' => 'kept', 'seconds' => microtime(true) - $t, 'bytes' => 0];
        }
        if (!DeliveryEstimateCache::lock($db)) {
            return ['done' => 'busy', 'seconds' => microtime(true) - $t, 'bytes' => 0];
        }
        try {
            $bytes = ProfitDays::snapshot($db, static function (Db $db) use ($current): int {
                $at = Clock::db(self::now()); // the snapshot's own time (DE18)
                $today = self::today();
                if ($current($db, DeliveryEstimateCache::$memory === null ? DeliveryEstimateCache::side($db) : $db, $today)) {
                    return -1; // published while this waited for the lock
                }
                $serial = (int) ProfitDays::serial($db);
                $stamp = DeliveryEstimateCache::stamp($db, self::context($today));
                $t = microtime(true);
                self::$evaluations++;
                $gen = bin2hex(random_bytes(16));
                $ev = array_replace(self::work($db, $serial, $today), ['as_of' => $at, 'generation' => $gen, 'serial' => $serial, 'stamp' => $stamp]);
                $exits = self::exitsRead($db, $ev, null, 100);
                DeliveryEstimateCache::$counts['computed']++;
                $s = microtime(true) - $t;
                return DeliveryEstimateCache::publish($db, [[DeliveryEstimateCache::EVALUATION, $stamp, $ev, $s, $at], [DeliveryEstimateCache::EXITS, $stamp, $exits, $s, $at]],
                    $gen, 'refresh');
            }, false);
        } finally {
            DeliveryEstimateCache::unlock($db);
        }
        if ($bytes < 0) {
            DeliveryEstimateCache::noted($db);
            DeliveryEstimateCache::$counts['skipped']++;
            return ['done' => 'kept', 'seconds' => microtime(true) - $t, 'bytes' => 0];
        }
        DeliveryEstimateCache::$counts['refreshed']++;
        return ['done' => 'written', 'seconds' => microtime(true) - $t, 'bytes' => $bytes];
    }

    /**
     * The estimate's own tables failed on this request (DeliveryEstimateUnavailable: a missing table, a grant refused, a lock or connection error):
     * logged, and this request draws the pages without the estimate ("updating"), never a failed page (the lead, after the timing of d5c5c848).
     */
    public static function unavailable(\Throwable $e): void
    {
        self::$lastUnavailable = $e->getMessage();
        self::logError('delivery estimate unavailable: ' . $e->getMessage());
        self::$updating = true;
    }

    /** An error of the estimate logged (DeliveryEstimates::$log when set: the tests; else PHP's error log). */
    public static function logError(string $msg): void
    {
        if (self::$log !== null) {
            (self::$log)($msg);
        } else {
            error_log('[cw] ' . $msg);
        }
    }

    /** The page's last run after the estimate could not be worked out in time: the pages draw Real profit without it (ProfitDays::snapshot, DE18). */
    public static function markUpdating(bool $on): void
    {
        self::$updating = $on;
    }

    /** Why the estimate's own tables failed in this process (missing, refused, a lock or connection error), or null: they did not. */
    public static function lastUnavailable(): ?string
    {
        return self::$lastUnavailable;
    }

    /** Whether this request draws no estimate because it is being worked out (its lock busy past the wait): the pages say "updating" (DE18). */
    public static function updating(): bool
    {
        return self::$updating;
    }

    /**
     * The drill-down's 60-day ended list (exits()) of the evaluation's own generation, as the refresh published it with the evaluation (DE18); null:
     * not there for this generation yet (it comes with the next refresh: the page says so). Off or read only: read here.
     *
     * @param array<string, mixed> $ev
     * @return ?list<array<string, mixed>>
     */
    public static function endedList(Db $db, array $ev, ?int $store): ?array
    {
        $all = DeliveryEstimateCache::endedList($db, (string) ($ev['stamp'] ?? ''), (string) ($ev['generation'] ?? ''), static fn (): array => self::exitsRead($db, $ev, null, 100));
        return $all === null ? null : ($store === null ? $all : array_values(array_filter($all, static fn (array $x): bool => $x['ch'] === $store)));
    }

    /** When the last evaluation handed out in this process was worked out (DB time, UTC): the pages' "worked out at" (DE17 5). */
    public static function workedOut(): ?string
    {
        return self::$asOf;
    }

    /** @return array<string, mixed> what the must-match stamp takes from PHP: the UK day and the tests' and gate's knobs */
    private static function context(string $today): array
    {
        return ['today' => $today, 'backlog' => self::$backlogDays, 'uncovered' => self::$assumeUncovered];
    }

    /** @return array<string, mixed> */
    private static function work(Db $db, int $serial, string $today): array
    {
        $started = microtime(true);
        $set = self::settings($db);
        $close = ['dpd' => (int) $set['delivery.est_close_days_dpd'] + self::$backlogDays, 'royal_mail' => (int) $set['delivery.est_close_days_royal_mail'] + self::$backlogDays];
        $ageCap = self::addDays($today, -(int) $set['delivery.est_max_days']);
        $minParcels = max(1, (int) $set['delivery.est_rate_min_parcels']);
        $lookback = self::addDays($today, -(int) $set['delivery.est_rate_lookback_days']);
        $products = CarrierSettings::products($db, 'royal_mail');
        $svcProduct = [];
        $flat = [];
        $bandSvc = [];
        $bandProducts = [];
        foreach ($products as $code => $p) {
            if ($p['service_code'] !== null) {
                $svcProduct[(string) $p['service_code']] = (string) $code;
            }
            if ($p['kind'] === 'flat') {
                $flat[] = (string) $code;
            }
            if ($p['kind'] === 'band' && $p['service_code'] !== null) {
                $bandSvc[] = (string) $p['service_code'];
                $bandProducts[] = (string) $code;
            }
        }

        // 1. the accounts, the shops they serve from which day, each account's bill chain (DE6)
        $acc = [];
        foreach ($db->all("SELECT a.id, a.carrier, a.account_no, a.name, a.state, p.channel_id AS main_ch FROM carrier_account a JOIN delivery_party p ON p.id = a.main_party_id "
            . "WHERE a.carrier IN ('dpd', 'royal_mail') ORDER BY a.id") as $r) {
            $acc[(int) $r['id']] = ['id' => (int) $r['id'], 'carrier' => (string) $r['carrier'], 'no' => (string) $r['account_no'], 'name' => (string) $r['name'],
                'state' => (string) $r['state'], 'main' => $r['main_ch'] === null ? null : (int) $r['main_ch'], 'through' => null, 'gap_after' => null, 'gap_next' => null,
                'newest' => null, 'start' => null];
        }
        $byNo = [];
        foreach ($acc as $id => $a) {
            $byNo[$a['carrier'] . '|' . $a['no']] = $id;
        }
        $serve = []; // carrier => channel => list of [account id, from_day, channel_from]
        foreach ($db->all('SELECT ap.account_id, ap.from_day, p.channel_id, p.channel_from FROM carrier_account_party ap JOIN delivery_party p ON p.id = ap.party_id '
            . 'WHERE p.channel_id IS NOT NULL ORDER BY ap.account_id, ap.from_day') as $r) {
            $a = $acc[(int) $r['account_id']] ?? null;
            if ($a === null || $a['state'] !== 'active') {
                continue;
            }
            $serve[$a['carrier']][(int) $r['channel_id']][] = [$a['id'], (string) $r['from_day'], $r['channel_from'] === null ? null : (string) $r['channel_from']];
        }
        $periods = [];
        foreach ($db->all("SELECT carrier, account, period_to FROM carrier_invoice WHERE status = 'live' AND carrier IN ('dpd', 'royal_mail') AND period_to >= ? "
            . 'ORDER BY carrier, account, period_to, id', [self::addDays($today, -((int) $set['delivery.est_max_days'] + 30))]) as $r) {
            $id = $byNo[$r['carrier'] . '|' . $r['account']] ?? null;
            if ($id !== null) {
                $periods[$id][] = (string) $r['period_to'];
            }
        }
        foreach ($acc as $id => $a) {
            $c = self::chain($periods[$id] ?? [], (int) $set['delivery.est_bill_gap_days']);
            $acc[$id]['through'] = $c['through'];
            $acc[$id]['gap_after'] = $c['gap_after'];
            $acc[$id]['gap_next'] = $c['gap_next'];
            $acc[$id]['newest'] = $c['newest'];
        }
        $mainStart = [];
        foreach ($acc as $id => $a) {
            $mainStart[$id] = $a['main'] === null ? null : DeliveryBills::startDay($db, $a['main']);
        }
        $rmActive = array_values(array_map(static fn (array $a): int => $a['id'], array_filter($acc, static fn (array $a): bool => $a['carrier'] === 'royal_mail'
            && $a['state'] === 'active')));
        // the report cover of the Royal Mail accounts (DE6: a parcel with no label ends by the bills only once its four possible days are covered)
        $cover = [];
        // the first day each account can miss a report (DE6, the production timing of 94d9e0b): its first report's first day, and after its main
        // shop's CW start (RoyalMailBills::waits holds no day at or before it). A day before either was never in a report: it widens nothing and
        // keeps no estimate; an account with no report yet misses none (its bills' rows wait, and the waiting rows widen the read below)
        $repFrom = [];
        if ($rmActive !== []) {
            foreach ($db->all('SELECT DISTINCT account_id, day FROM carrier_day_cover WHERE account_id IN (' . self::marks($rmActive) . ') AND day >= ?',
                [...$rmActive, $ageCap]) as $r) {
                if (!in_array((string) $r['day'], self::$assumeUncovered, true)) {
                    $cover[(int) $r['account_id'] . '|' . $r['day']] = true;
                }
            }
            $ex = self::$assumeUncovered;
            foreach ($db->all('SELECT account_id, MIN(day) AS d FROM carrier_day_cover WHERE account_id IN (' . self::marks($rmActive) . ')'
                . ($ex === [] ? '' : ' AND day NOT IN (' . self::marks($ex) . ')') . ' GROUP BY account_id', [...$rmActive, ...$ex]) as $r) {
                $id = (int) $r['account_id'];
                if (($mainStart[$id] ?? null) !== null) {
                    $repFrom[$id] = max((string) $r['d'], self::addDays((string) $mainStart[$id], 1));
                }
            }
        }
        // the earliest day of a Royal Mail row waiting for a report, or of a label price held for a check that HAS a CW parcel (LabelDestinations'
        // reasons of a label that found its parcel; a label on no CW parcel, held "shop not known" every day, has no parcel to estimate): both can
        // stay estimated past the bills (DE6), so the read must reach them
        $heldFrom = null;
        if ($rmActive !== []) {
            $v = $db->value("SELECT MIN(a.day) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' AND i.carrier = 'royal_mail' "
                . "WHERE a.dest = 'held' AND a.day >= ? AND a.ended_at IS NULL AND (a.how = 'waiting' OR (a.kind = 'label' AND a.held_reason IN ("
                . self::marks(self::HELD_WITH_PARCEL) . ')))', [$ageCap, ...self::HELD_WITH_PARCEL]);
            $heldFrom = $v === null ? null : (string) $v;
        }

        // 2. the read scope per carrier and shop (DE6): never narrower than what the rules can leave estimated; why each starts where it does
        $scope = [];
        $why = [];
        foreach ($serve as $carrier => $shops) {
            foreach ($shops as $ch => $list) {
                $ids = array_values(array_unique(array_map(static fn (array $x): int => $x[0], $list)));
                $through = self::minThrough($acc, $ids);
                $s = $through === null ? $ageCap : self::addDays($through, -$close[$carrier] + 1);
                $why[$carrier . '|' . $ch] = ['bills' => $s, 'report' => null, 'held' => null];
                if ($carrier === 'royal_mail') {
                    // the first day missing a report: every parcel whose four possible days include it can never be ended by the bills
                    for ($d = $ageCap; $d <= $today && $d < self::addDays($s, self::NO_LABEL_DAYS); $d = self::addDays($d, 1)) {
                        if (self::missing($cover, $repFrom, $ids, $d)) {
                            $s = min($s, self::addDays($d, -self::NO_LABEL_DAYS));
                            $why[$carrier . '|' . $ch]['report'] = $d;
                            break;
                        }
                    }
                    if ($heldFrom !== null) {
                        $s = min($s, self::addDays($heldFrom, -DeliveryBills::WINDOW_BEFORE));
                        $why[$carrier . '|' . $ch]['held'] = $heldFrom;
                    }
                }
                $scope[$carrier . '|' . $ch] = max($ageCap, $s);
            }
        }
        $unread = [];
        foreach (self::unread((string) $set['delivery.est_unread']) as $u) {
            $ch = $db->value('SELECT id FROM channel WHERE code = ?', [$u['shop']]);
            $rateAcct = $byNo[$u['carrier'] . '|' . $u['account']] ?? null;
            if ($ch === null || $rateAcct === null || $u['from'] > $today) {
                continue;
            }
            $unread[$u['carrier'] . '|' . (int) $ch] = ['ch' => (int) $ch, 'carrier' => $u['carrier'], 'rate_acct' => $rateAcct, 'from' => $u['from'],
                'start' => max($u['from'], self::addDays($today, -(int) $set['delivery.est_unread_max_days'])), 'shop' => $u['shop']];
        }

        // 3. the parcels whose bill was replaced or undone and that are on no live bill (rule 8), whatever their label day inside the age cap,
        // and their own rows (few, by key)
        // (a Parcel2Go price is read back over the OLDEST age limit that applies, the unread account's when one is set, less Parcel2Go's own window:
        // its price day may be up to 14 days before its parcel's label day; the re-check of e9ab77bd, astra H3)
        $reopened = self::reopened($db, $ageCap, $unread === [] ? $ageCap : min($ageCap, self::addDays($today, -(int) $set['delivery.est_unread_max_days'])));
        $minStart = $scope === [] ? null : min($scope);
        $rmStart = self::minOf($scope, 'royal_mail');
        $candFrom = $minStart;
        $sel = 'SELECT p.channel_id, p.order_ref, p.parcel_ref, p.carrier, p.service_code, p.service, p.tracking_no, p.label_at, p.is_manual, o.day FROM sale_parcel p '
            . 'JOIN sale_order o ON o.channel_id = p.channel_id AND o.order_ref = p.order_ref ';
        $where = "p.removed_at IS NULL AND o.day IS NOT NULL AND p.parcel_ref LIKE 'odl:%' AND p.label_at IS NOT NULL "
            . "AND (p.carrier IN ('dpd', 'dpd_local', 'royal_mail', 'manual') OR (p.carrier = '' AND p.is_manual = 1))";
        $keyOf = static fn (array $r): string => (int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2]);
        $reRows = [];
        if ($reopened !== []) {
            foreach (array_chunk(array_keys($reopened), 200) as $chunk) {
                $cond = [];
                $params = [];
                foreach ($chunk as $k) {
                    [$ch] = explode('|', $k, 2);
                    $cond[] = '(p.channel_id = ? AND p.order_ref = ? AND p.parcel_ref = ?)';
                    array_push($params, (int) $ch, $reopened[$k]['order_ref'], $reopened[$k]['parcel_ref']);
                }
                foreach (self::rows($db, $sel . 'WHERE (' . implode(' OR ', $cond) . ') AND ' . $where, $params) as $r) {
                    $reRows[$keyOf($r)] ??= $r;
                }
            }
        }

        // 4. the live evidence (set reads by index, from the scope), read BEFORE the candidates so that each candidate is classified as it is
        // read (step 6): what the evaluation keeps is only what its result needs (the production timing of 94d9e0b)
        $dpdStart = self::minOf($scope, 'dpd');
        $dpdBase = [];
        $dpdOther = [];
        $dpdTake = static function (array $r) use (&$dpdBase, &$dpdOther): void {
            if ($r[0] === 'matched') {
                if ((int) $r[7] === 1) {
                    $dpdBase[(int) $r[1] . '|' . strtolower((string) $r[2]) . '|' . strtolower((string) $r[3])] = true;
                }
            } elseif ((int) $r[6] === 1 && $r[4] !== null && $r[4] !== '') {
                $dpdOther[(string) $r[4]][] = (string) $r[5];
            }
        };
        $dpdSel = "SELECT l.match_state, l.channel_id, l.order_ref, l.parcel_ref, l.consignment, l.line_date, (COALESCE(JSON_EXTRACT(l.money, '$.Revenue'), 0) > 0) AS rev, "
            . self::dpdBaseSql('l', true) . " AS base FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' AND i.carrier = 'dpd' "
            . "WHERE l.match_state IN ('matched', 'not_matched', 'ambiguous') AND ";
        if ($dpdStart !== null) {
            foreach (self::each($db, $dpdSel . 'l.line_date >= ?', [self::addDays($dpdStart, -DeliveryBills::WINDOW_AFTER)]) as $r) {
                $dpdTake($r);
            }
        }
        // the Royal Mail evidence from the earliest day a parcel of the read can have been manifested on (a label at most 3 days before its parcel)
        $rowsFrom = $rmStart === null ? null : self::addDays($rmStart, -DeliveryBills::WINDOW_AFTER);
        // Parcel2Go's price shares (rules 1, 2), each share on its own parcel, from the earliest candidate less Parcel2Go's own window (H1); the
        // earliest candidate includes an unread shop's (read back up to delivery.est_unread_max_days, before the active accounts' scope): its parcel
        // priced by Parcel2Go long ago keeps its real charge and never regains an estimate as it ages (the final review of 7bbd8bd1, astra High 2)
        $evFrom = $candFrom;
        foreach ($unread as $u) {
            $evFrom = $evFrom === null ? $u['start'] : min($evFrom, $u['start']);
        }
        $p2g = $evFrom === null ? ['on' => [], 'covered' => []] : self::p2gShares($db, self::addDays($evFrom, -Parcel2Go::WINDOW_AFTER), []);
        $p2gOn = $p2g['on'];
        $p2gCovered = $p2g['covered'];
        unset($p2g);
        // Royal Mail: the live rows of the flat products, the label prices and the waiting rows, the labels by tracking number (kept small: a
        // label is [account, service, day] by id; a tracking number holds its label id, or the list of them)
        $rows = [];
        $alloc = [];
        $labelsOf = [];
        $labelById = [];
        $words = [];
        $addLabel = static function (array $r) use (&$labelsOf, &$labelById, &$words): void {
            $id = (int) $r[0];
            if (isset($labelById[$id])) {
                return;
            }
            $svc = $r[3] === null ? null : (string) $r[3];
            $labelById[$id] = [(int) $r[1], $svc === null ? null : ($words[$svc] ??= $svc), $words[(string) $r[4]] ??= (string) $r[4]];
            $t = strtoupper((string) $r[2]);
            $now = $labelsOf[$t] ?? null;
            $labelsOf[$t] = $now === null ? $id : (is_int($now) ? [$now, $id] : [...$now, $id]);
        };
        if ($rowsFrom !== null && $rmActive !== []) {
            $rows = self::rmRows($db, $flat, $rowsFrom, null);
            $alloc = self::rmAllocations($db, $rowsFrom, null);
            foreach (self::each($db, 'SELECT l.id, l.account_id, l.tracking_no, l.service_code, l.manifest_day FROM carrier_label l WHERE l.account_id IN ('
                . self::marks($rmActive) . ') AND l.manifest_day >= ?', [...$rmActive, $rowsFrom]) as $r) {
                $addLabel($r);
            }
        }
        $groups = self::groups($rows, $alloc['flat'] ?? [], $alloc['waiting'] ?? []);
        unset($rows);
        // live waiting BASE rows of every flat and band product, by account, product and service day (the Codex checks of d10a2030 and f84bc386, H5)
        $waitDays = [];
        if ($rmActive !== []) {
            foreach (self::rows($db, "SELECT DISTINCT i.account, r.product_code, r.service_date FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
                . "AND i.status = 'live' AND i.carrier = 'royal_mail' JOIN carrier_bill_row r ON r.invoice_id = a.invoice_id AND r.row_no = a.row_no "
                . "WHERE a.dest = 'held' AND a.day >= ? AND a.ended_at IS NULL AND a.how = 'waiting' AND r.qty > 0 AND r.net_pence > 0 AND r.product_code IN ("
                . self::marks([...$flat, ...$bandProducts]) . ')', [self::addDays($ageCap, -DeliveryBills::WINDOW_AFTER), ...$flat, ...$bandProducts]) as $r) {
                $waitDays[(string) $r[0] . '|' . (string) $r[1] . '|' . (string) $r[2]] = true;
            }
        }
        $rmOnParcel = $alloc['on_parcel'] ?? [];
        $labelPrice = $alloc['label'] ?? [];
        unset($alloc);

        // 5. the Special Delivery manifests (band): every live price of their labels and every live row of each, whatever its date (the Codex check
        // r2, H1), read once from the earlier of the lookback and the scope's rows: the base prices on the parcels (rule 1, 4-6), the rate, Part B
        $band = ($rmActive === [] || $bandSvc === [] || $rowsFrom === null) ? ['m' => [], 'label' => [], 'on_parcel' => []]
            : self::bandManifests($db, $rmActive, $bandSvc, $bandProducts, min($lookback, $rowsFrom));
        $rmOnParcel += $band['on_parcel'];
        $labelPrice += $band['label'];
        // the re-opened parcels (rule 8) read whatever their label day: their own live evidence by tracking number and parcel, whatever its date (H2)
        $reTrack = [];
        $reOrders = [];
        foreach ($reRows as $r) {
            $t = strtoupper((string) ($r[6] ?? ''));
            if ($t !== '') {
                $reTrack[$t] = true;
            }
            $reOrders[(int) $r[0] . '|' . $r[1]] = [(int) $r[0], (string) $r[1]];
        }
        // ... and a DPD base charge still pinned to the parcel itself, read by its key: its tracking number may have been corrected after DPD
        // matched it (the re-check of e9ab77bd, astra High: an estimate beside a surviving DPD charge)
        foreach (array_chunk(array_keys($reRows), 200) as $chunk) {
            $cond = [];
            $params = [];
            foreach ($chunk as $k) {
                $r = $reRows[$k];
                $cond[] = '(l.channel_id = ? AND l.order_ref = ? AND l.parcel_ref = ?)';
                array_push($params, (int) $r[0], (string) $r[1], (string) $r[2]);
            }
            foreach (self::rows($db, $dpdSel . "l.match_state = 'matched' AND (" . implode(' OR ', $cond) . ')', $params) as $r) {
                $dpdTake($r);
            }
            // (a Parcel2Go price share booked to the parcel the same way: its own base charge, whatever tracking number Parcel2Go has)
            foreach (self::rows($db, "SELECT a.channel_id, a.order_ref, a.parcel_ref FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
                . "AND i.carrier = 'parcel2go' JOIN p2g_charge c ON c.invoice_id = a.invoice_id AND c.row_no = a.row_no AND c.kind = 'price' WHERE a.dest = 'order' AND a.ended_at IS NULL AND ("
                . str_replace('l.', 'a.', implode(' OR ', $cond)) . ')', $params) as $r) {
                $p2gOn[(int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2])] = true;
            }
        }
        if ($reTrack !== []) {
            foreach (array_chunk(array_map('strval', array_keys($reTrack)), 300) as $chunk) {
                foreach (self::rows($db, $dpdSel . 'l.consignment IN (' . self::marks($chunk) . ')', $chunk) as $r) {
                    $dpdTake($r);
                }
            }
            $more = self::p2gShares($db, null, array_keys($reTrack));
            $p2gOn += $more['on'];
            foreach ($more['covered'] as $t => $list) {
                $p2gCovered[$t] = [...($p2gCovered[$t] ?? []), ...$list];
            }
            if ($rmActive !== []) {
                $ids = [];
                foreach (array_chunk(array_map('strval', array_keys($reTrack)), 300) as $chunk) {
                    foreach (self::rows($db, 'SELECT l.id, l.account_id, l.tracking_no, l.service_code, l.manifest_day FROM carrier_label l WHERE l.tracking_no IN ('
                        . self::marks($chunk) . ') AND l.account_id IN (' . self::marks($rmActive) . ')', [...$chunk, ...$rmActive]) as $r) {
                        $addLabel($r);
                        $ids[] = (int) $r[0];
                    }
                }
                foreach (array_chunk($ids, 300) as $chunk) {
                    foreach (self::rows($db, "SELECT a.label_id, a.dest FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
                        . "AND i.status = 'live' AND i.carrier = 'royal_mail' WHERE a.ended_at IS NULL AND a.kind = 'label' AND (a.dest <> 'order' OR EXISTS (SELECT 1 FROM sale_order so WHERE so.channel_id = a.channel_id AND so.order_ref = a.order_ref AND so.day IS NOT NULL)) AND a.label_id IN ("
                        . self::marks($chunk) . ')', $chunk) as $r) {
                        $labelPrice[(int) $r[0]] ??= self::dest((string) $r[1]);
                    }
                }
                foreach (array_chunk(array_values($reOrders), 200) as $chunk) {
                    foreach (self::rows($db, "SELECT a.channel_id, a.order_ref, a.parcel_ref FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
                        . "AND i.carrier = 'royal_mail' WHERE a.ended_at IS NULL AND a.kind = 'label' AND a.dest = 'order' AND ("
                        . implode(' OR ', array_fill(0, count($chunk), '(a.channel_id = ? AND a.order_ref = ?)')) . ')', array_merge(...$chunk)) as $r) {
                        $rmOnParcel[(int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2])] = true;
                    }
                }
            }
        }

        // 6. the candidates, read by label time from the read scope and given ONE status each as they come (DE5): a real parcel leaves its key
        // only, a parcel read before its shop's scope only what the booked excess needs, the others their entry; the unread shops apart (only the
        // days the first read did not reach); the re-opened ones by key when no read reached them
        $parcels = [];
        $unatt = [];
        $real = [];
        $realN = [];
        $manual = [];
        $need = [];
        $seen = [];
        $count = 0;
        $served = []; // "carrier|shop|day" => the accounts serving it (servedBy, once per day)
        $classify = static function (array $r, string $k) use (&$parcels, &$unatt, &$real, &$realN, &$manual, &$need, &$count, &$served, $serve, $scope, $unread,
            $reopened, $rmStart, $svcProduct, $dpdBase, $p2gOn, $p2gCovered, $dpdOther, $rmOnParcel, $labelsOf, $labelById, $labelPrice): void {
            $count++;
            [$ch, $ref, $pref, $carrierWord, $svc, $svcName, $tracking, $labelAt, , $paid] = $r;
            $ch = (int) $ch;
            $word = strtolower((string) $carrierWord);
            $isDpd = in_array($word, self::GROUPS['dpd'], true);
            if ($isDpd && trim((string) $svcName) !== '') {
                $need[(string) $svc . '|' . (string) $svcName] = true; // the DPD services of the read: their rates (Part C)
            }
            $L = self::ukDayFast((string) $labelAt);
            $T = strtoupper((string) ($tracking ?? ''));
            if ($word === 'manual' || $word === '') {
                // made by hand with a Royal Mail number: never estimated (Parcel2Go's labels mostly), counted (DE5)
                if (isset($serve['royal_mail'][$ch]) && preg_match(LabelDestinations::RM_TRACKING, $T) === 1 && $L >= ($scope['royal_mail|' . $ch] ?? '9999')) {
                    $manual[$ch] = ($manual[$ch] ?? 0) + 1;
                }
                return;
            }
            $c = $isDpd ? 'dpd' : 'royal_mail';
            $u = $unread[$c . '|' . $ch] ?? null;
            $ids = $served[$c . '|' . $ch . '|' . $L] ??= self::servedBy($serve, $c, $ch, $L);
            $isUnread = $ids === [] && $u !== null && $L >= $u['from'];
            if ($ids === [] && !$isUnread) {
                return; // the shop not served on the label's day by an active account of that carrier: never (DE5)
            }
            $re = isset($reopened[$k]);
            $extra = false;
            if (!$re && !($isUnread ? $L >= $u['start'] : $L >= ($scope[$c . '|' . $ch] ?? '9999'))) {
                // a Royal Mail parcel read before its shop's scope (from the earliest Royal Mail scope) takes part in the booked excess's
                // reconciliation only (H6); the earlier ones are reached back to (step 7)
                if ($c !== 'royal_mail' || $isUnread || $rmStart === null || $L < $rmStart) {
                    return;
                }
                $extra = true;
            }
            // (CW-1230 round 2: a Royal Mail label a money channel's order took by its REFERENCE is on the order with no parcel, key "ch|order|": the
            // order's base charge is there, so none of its Royal Mail parcels is estimated as well; a website's order never has such a key)
            if ($c === 'dpd' ? (isset($dpdBase[$k]) || isset($p2gOn[$k])) : (isset($rmOnParcel[$k]) || isset($rmOnParcel[$ch . '|' . strtolower((string) $ref) . '|'])
                || isset($p2gOn[$k]))) {
                // its base charge is on it: real whatever else (statusOf's rule 1), only its key kept
                if (!$extra) {
                    $real[$k] = true;
                    $realN[$ch] = ($realN[$ch] ?? 0) + 1;
                }
                return;
            }
            $facts = ['real' => false, 'p2g' => $T !== '' && isset($p2gCovered[$T]) && self::p2gElsewhere($p2gCovered[$T], $k, $L), 'dpd_other' => false, 'label' => null,
                'reopened' => $re];
            if ($c === 'dpd' && $T !== '') {
                foreach ($dpdOther[$T] ?? [] as $date) {
                    $gap = DeliveryBills::daysBetween($L, $date);
                    if ($gap >= -DeliveryBills::WINDOW_AFTER && $gap <= DeliveryBills::WINDOW_BEFORE) {
                        $facts['dpd_other'] = true;
                        break;
                    }
                }
            }
            if ($c === 'royal_mail' && !$isUnread && $T !== '' && isset($labelsOf[$T])) {
                $first = null;
                foreach ((array) $labelsOf[$T] as $lid) {
                    if (!in_array($labelById[$lid][0], $ids, true)) {
                        continue; // a label of an account not serving the shop that day
                    }
                    if (isset($labelPrice[$lid])) {
                        $facts['label'] = ['priced' => true, 'dest' => $labelPrice[$lid], 'id' => $lid];
                        break;
                    }
                    $first ??= $lid;
                }
                if ($facts['label'] === null && $first !== null) {
                    $facts['label'] = ['priced' => false, 'dest' => null, 'id' => $first];
                }
            }
            $st = self::statusOf($facts);
            $product = $c === 'royal_mail' ? ($svcProduct[(string) $svc] ?? null) : null;
            $lid = $facts['label'] === null ? null : $facts['label']['id'];
            $labelProduct = null;
            if ($st === null && $c === 'royal_mail' && !$isUnread) {
                // no evidence yet: rule 7 may still cover it (a Royal Mail parcel with no priced label), then rules 8-11
                $l = $lid === null ? null : ($labelById[$lid] ?? null);
                $labelProduct = $l !== null && $l[1] !== null && isset($svcProduct[$l[1]]) ? $svcProduct[$l[1]] : $product;
                if ($labelProduct !== null) {
                    $unatt[] = [(string) $labelAt, $k, $labelProduct, $l !== null ? [$l[2]] : array_map(static fn (int $i): string => self::addDays($L, $i),
                        range(0, self::NO_LABEL_DAYS)), $l !== null ? [$l[0]] : $ids];
                }
            }
            if ($extra) {
                return; // its unit is reconciled (above), its estimate is ended by the bills (DE6): no entry of its own
            }
            $p = ['ch' => $ch, 'order_ref' => (string) $ref, 'parcel_ref' => (string) $pref, 'carrier' => $c, 'service_code' => (string) $svc, 'service' => (string) $svcName,
                'tracking' => $T, 'label_day' => $L, 'label_at' => (string) $labelAt, 'day' => (string) $paid, 'accounts' => $ids, 'unread' => $isUnread,
                'status' => $st, 'reason' => null, 'rate' => null, 'label' => $lid, 'product' => $product, 'covered_by' => null];
            if ($st === null) {
                if ($c === 'royal_mail' && !$isUnread) {
                    $p['label_product'] = $labelProduct;
                }
            }
            $parcels[$k] = $p;
        };
        if ($candFrom !== null) {
            foreach (self::each($db, $sel . 'WHERE p.label_at >= ? AND ' . $where, [Clock::db(ReportRefresh::bounds($candFrom)[0])]) as $r) {
                $k = (int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2]);
                if (isset($reopened[$k])) {
                    $seen[$k] = true;
                }
                $classify($r, $k);
            }
        }
        $unreadFrom = [];
        foreach ($unread as $u) {
            $unreadFrom[$u['ch']] = min($unreadFrom[$u['ch']] ?? '9999', $u['start']);
        }
        foreach ($unreadFrom as $ch => $from) {
            if ($candFrom !== null && $from >= $candFrom) {
                continue; // the first read took all of it
            }
            $params = [Clock::db(ReportRefresh::bounds($from)[0]), $ch];
            if ($candFrom !== null) {
                $params[] = Clock::db(ReportRefresh::bounds($candFrom)[0]);
            }
            foreach (self::each($db, $sel . 'WHERE p.label_at >= ? AND p.channel_id = ? AND ' . ($candFrom !== null ? 'p.label_at < ? AND ' : '') . $where, $params) as $r) {
                $k = $keyOf($r);
                if (isset($reopened[$k])) {
                    $seen[$k] = true;
                }
                $classify($r, $k);
            }
        }
        foreach ($reRows as $k => $r) {
            if (!isset($seen[$k])) {
                $classify($r, $k);
            }
        }
        unset($classify, $addLabel, $served, $reRows, $seen, $labelsOf, $dpdBase, $dpdOther, $p2gOn, $p2gCovered, $rmOnParcel, $labelPrice, $words);

        // the groups of the days before the scope's rows, counted by the database (groupsLite) and read once, as far back as the rates' lookback
        // and the booked excess reached back to need them (both share them)
        $oldGroups = [];
        $oldLo = $rowsFrom; // read: $oldLo .. the day before $rowsFrom
        $loadOld = static function (string $day) use (&$oldGroups, &$oldLo, $db, $flat): void {
            if ($oldLo !== null && $day < $oldLo) {
                $oldGroups += self::groupsLite($db, $flat, $day, self::addDays($oldLo, -1));
                $oldLo = $day;
            }
        };
        // the rates (Part C), in the same snapshot
        $rates = self::rates($db, $acc, $groups, $flat, $band['m'], $lookback, $rowsFrom, $minParcels, $need,
            static function (array $products) use (&$oldGroups, &$oldLo, $db, $lookback, $rowsFrom): array {
                // read already (every flat product): those; else only the products still with no price
                return $oldLo !== null && $oldLo <= $lookback ? $oldGroups : self::groupsLite($db, $products, $lookback, self::addDays((string) $rowsFrom, -1));
            });
        $bandB = [];
        foreach ($band['m'] as $id => $ms) {
            foreach ($ms as $m) {
                if ($rmStart !== null && $m['day'] >= self::addDays($rmStart, -DeliveryBills::WINDOW_AFTER) && $m['units'] > 0 && $m['units'] < $m['labels']) {
                    $bandB[] = ['acct' => $id, 'manifest' => $m['manifest'], 'day' => $m['day'], 'product' => $m['product'], 'labels' => $m['labels'], 'units' => $m['units'],
                        'price' => PooledPlanner::roundDiv($m['net'], $m['units']), 'list' => $m['list']];
                }
            }
        }
        unset($band);

        // 7. rule 7: the units billed above the day's labels (that money IS in the main shop's line) take the parcels with no priced label, by count
        $excess = [];
        foreach ($groups as $gk => $g) {
            if ($g['q'] > $g['n'] && $g['first'] !== null && $g['wait'] === 0) {
                $excess[$gk] = $g['q'] - $g['n'];
            }
        }
        // the booked excess reached back (rule 7; the Codex checks of d10a2030 and f84bc386, H6): a unit a day earlier parcel can take changes
        // which later parcel takes the next one. From the earliest day a parcel of the read can claim (T), the parcels with no priced label labelled
        // before the read that can reach T (no label: their day + 3; an unpriced label: its manifest day, at most 10 days after) join, T moves to
        // the earliest day they can claim, until no earlier parcel reaches T (then nothing before T changes a unit from T on); their days' groups
        // are read too. Only a parcel that CAN take a unit (one of its possible days holds a unit above its labels at one of its accounts) joins:
        // one that cannot never changes another's (the production timing of 94d9e0b: before the reports began every parcel has no label, and
        // the reach went to its floor). Bounded by RECONCILE_FLOOR days before the age cap.
        $reached = 0;
        // a parcel labelled before the scope reaches at most 10 days on (the reach's own bound): with no unit of the scope's own days within
        // reach of one, nothing before the scope changes which parcel of the scope takes a unit (an earlier parcel's unit of an earlier day
        // changes a scope parcel's only through one that could take a scope unit): the reach is not needed
        $scopeUnitInReach = false;
        foreach ($excess as $gk => $e) {
            if ($rmStart !== null && explode('|', (string) $gk)[1] <= self::addDays($rmStart, DeliveryBills::WINDOW_BEFORE - 1)) {
                $scopeUnitInReach = true;
                break;
            }
        }
        if ($rmStart !== null && $scopeUnitInReach) {
            $floor = self::addDays($ageCap, -self::RECONCILE_FLOOR);
            $exOf = static function (string $gk) use (&$oldGroups, $excess): int {
                $g = $oldGroups[$gk] ?? null;
                return $excess[$gk] ?? ($g !== null && $g['q'] > $g['n'] && $g['first'] !== null && $g['wait'] === 0 ? $g['q'] - $g['n'] : 0);
            };
            $canTake = static function (array $o) use ($exOf, $acc): bool {
                foreach ($o[3] as $d) {
                    foreach ($o[4] as $id) {
                        if ($exOf(($acc[$id]['no'] ?? '') . '|' . $d . '|' . $o[2]) > 0) {
                            return true;
                        }
                    }
                }
                return false;
            };
            // whether a parcel labelled in [$a, $b) can reach a unit at all: its possible days lie from 3 days before its label day (a label
            // made at most 3 days before its parcel) to 10 days after (the reach's own bound, WINDOW_BEFORE); none: the read is not needed
            $inReach = static function (string $a, string $b) use (&$oldGroups, $excess, $exOf): bool {
                $from = self::addDays($a, -DeliveryBills::WINDOW_AFTER);
                $to = self::addDays($b, DeliveryBills::WINDOW_BEFORE - 1);
                foreach ([$excess, $oldGroups] as $set) {
                    foreach ($set as $gk => $x) {
                        $d = explode('|', (string) $gk)[1];
                        if ($d >= $from && $d <= $to && $exOf((string) $gk) > 0) {
                            return true;
                        }
                    }
                }
                return false;
            };
            $T = self::addDays($rmStart, -DeliveryBills::WINDOW_AFTER);
            $fetchedLo = $rmStart;
            $older = [];
            for ($guard = 0; $guard < 40; $guard++) {
                $lo = self::addDays($T, -DeliveryBills::WINDOW_BEFORE);
                if ($lo < $floor) {
                    break;
                }
                if ($lo < $fetchedLo) {
                    $loadOld(self::addDays($lo, -DeliveryBills::WINDOW_AFTER));
                    $got = $inReach($lo, $fetchedLo) ? self::olderUnattributed($db, $lo, $fetchedLo, $serve['royal_mail'] ?? [], $rmActive, $svcProduct) : [];
                    if ($got !== []) {
                        $loadOld(min(array_map(static fn (array $o): string => min($o[3]), $got)));
                        foreach ($got as $o) {
                            if ($canTake($o)) {
                                $older[] = $o;
                            }
                        }
                    }
                    unset($got);
                    $fetchedLo = $lo;
                }
                $next = $T;
                foreach ($older as $o) {
                    if (max($o[3]) >= $T && min($o[3]) < $next) {
                        $next = min($o[3]);
                    }
                }
                if ($next === $T) {
                    break;
                }
                $T = $next;
            }
            if ($older !== []) {
                // their days' units (a day of the scope's rows is in $excess already)
                foreach ($oldGroups as $gk => $g) {
                    if ($g['q'] > $g['n'] && $g['first'] !== null && $g['wait'] === 0) {
                        $excess[$gk] ??= $g['q'] - $g['n'];
                    }
                }
                array_push($unatt, ...$older);
            }
            $reached = count($older);
        }
        // a parcel none of whose possible days holds a unit at one of its accounts never takes one (nor changes which another takes): left out
        $unatt = $excess === [] ? [] : array_values(array_filter($unatt, static function (array $o) use ($excess, $acc): bool {
            foreach ($o[3] as $d) {
                foreach ($o[4] as $id) {
                    if (isset($excess[($acc[$id]['no'] ?? '') . '|' . $d . '|' . $o[2]])) {
                        return true;
                    }
                }
            }
            return false;
        }));
        foreach (self::reconcile($excess, $unatt, $acc) as $k => $gk) {
            if (!isset($parcels[$k])) {
                continue; // a parcel read before the scope or reached back to: its unit taken, nothing more of it
            }
            $parcels[$k]['status'] = 'covered_excess';
            $parcels[$k]['covered_by'] = $gk;
        }
        unset($unatt);
        // rules 8-11 for the parcels still open, and the held ones (rule 6: estimated at the rate, ended only by the age cap)
        $days = [];
        foreach ($parcels as $k => $p) {
            if ($p['status'] !== null && $p['status'] !== 'estimated_held') {
                continue;
            }
            $held = $p['status'] === 'estimated_held';
            if (!$held && $p['status'] === null && isset($reopened[$k])) {
                // never ended by the bills; ITS age cap still ends it (the Codex review of d10a2030, H3): an unread shop's parcel by the unread
                // account's (the re-check of e9ab77bd, astra High: a 46-day-old Vape Big parcel lost both its charge and its estimate)
                if ($p['label_day'] < ($p['unread'] ? self::addDays($today, -(int) $set['delivery.est_unread_max_days']) : $ageCap)) {
                    $p['status'] = 'ended';
                    $p['reason'] = 'age_cap';
                    $parcels[$k] = $p;
                    continue;
                }
                $p['status'] = 'estimated_replaced';
            } else {
                $why2 = self::ended($p, $held, $acc, $ageCap, $today, $close, $cover, $repFrom, $waitDays, $labelById, (int) $set['delivery.est_unread_max_days']);
                if ($why2 !== null) {
                    $p['status'] = 'ended';
                    $p['reason'] = $why2;
                    $parcels[$k] = $p;
                    continue;
                }
                $p['status'] = $held ? 'estimated_held' : 'estimated';
            }
            $rate = self::rateOf($p, $rates, $unread, $svcProduct, $products);
            if ($rate === null) {
                $p['status'] = 'no_rate';
            } else {
                $p['rate'] = $rate['pence'];
                $days[$p['ch']][$p['day']][$p['carrier']][0] = ($days[$p['ch']][$p['day']][$p['carrier']][0] ?? 0) + 1;
                $days[$p['ch']][$p['day']][$p['carrier']][1] = ($days[$p['ch']][$p['day']][$p['carrier']][1] ?? 0) + $rate['pence'];
            }
            $parcels[$k] = $p;
        }
        // 8. Part B (flat groups; band manifests)
        $partB = [];
        foreach ($groups as $gk => $g) {
            [$acctNo, $D, $product] = explode('|', $gk);
            $id = $byNo['royal_mail|' . $acctNo] ?? null;
            if ($id === null || $acc[$id]['state'] !== 'active' || !self::open($acc[$id]['through'], $D, $close['royal_mail']) || $D < $ageCap) {
                continue;
            }
            $b = self::partB($g, $acc[$id]['main'], $mainStart[$id], $D);
            if ($b === null) {
                continue;
            }
            $partB[] = ['account' => $acctNo, 'day' => $D, 'product' => $product, 'labels' => $g['n'], 'units' => $g['q'], 'price' => $g['price'],
                'outstanding' => $b['outstanding'], 'shops' => $b['shops'], 'kind' => 'flat', 'by' => array_map(static fn (int $p): array => [$D => $p], $b['shops'])];
            foreach ($b['shops'] as $ch => $pence) {
                $days[$ch][$D]['part_b'] = ($days[$ch][$D]['part_b'] ?? 0) + $pence;
            }
        }
        // a Special Delivery manifest averaged over more labels than units: when the rest is charged every label's price rises to the average charged
        // unit, on each label's own destination (the band planner's: an order's paid day, a shop's line on the manifest day; a party, held or before
        // CW start nowhere): each label's rise is its estimate there (the Codex review of d10a2030, M1)
        $paidDay = self::paidDays($db, $bandB);
        foreach ($bandB as $m) {
            $id = $m['acct'];
            if (!self::open($acc[$id]['through'], $m['day'], $close['royal_mail']) || $m['day'] < $ageCap) {
                continue;
            }
            $shops = [];
            $by = [];
            $outstanding = 0;
            foreach ($m['list'] as $l) {
                $rise = max(0, $m['price'] - $l['pence']);
                $outstanding += $rise;
                $at = match ($l['dest']) {
                    'order' => isset($paidDay[$l['ch'] . '|' . strtolower((string) $l['order_ref'])]) ? [$l['ch'], $paidDay[$l['ch'] . '|' . strtolower((string) $l['order_ref'])]] : null,
                    'shop' => [$l['ch'], $m['day']],
                    default => null,
                };
                if ($at !== null && $rise > 0) {
                    $shops[$at[0]] = ($shops[$at[0]] ?? 0) + $rise;
                    $by[$at[0]][$at[1]] = ($by[$at[0]][$at[1]] ?? 0) + $rise;
                    $days[$at[0]][$at[1]]['part_b'] = ($days[$at[0]][$at[1]]['part_b'] ?? 0) + $rise;
                }
            }
            ksort($shops);
            $partB[] = ['account' => $acc[$id]['no'], 'day' => $m['day'], 'product' => $m['product'], 'labels' => $m['labels'], 'units' => $m['units'], 'price' => $m['price'],
                'outstanding' => $outstanding, 'shops' => $shops, 'kind' => 'band', 'manifest' => $m['manifest'], 'by' => $by];
        }
        // 9. the result: the days, the listed parcels (every one that is not real), the buckets, the rates, the accounts
        $tally = [];
        foreach ($realN as $ch => $n) {
            $tally[$ch]['real'] = $n;
        }
        foreach ($parcels as $k => $p) {
            $b = $p['status'] === 'ended' ? 'ended_' . $p['reason'] : (string) $p['status'];
            $tally[$p['ch']][$b] = ($tally[$p['ch']][$b] ?? 0) + 1;
            if ($p['status'] === 'estimated' && $p['carrier'] === 'royal_mail' && !$p['unread']) {
                $parcels[$k]['waiting_report'] = self::waitingFor($p, $waitDays, $labelById, $acc);
                if ($parcels[$k]['waiting_report']) {
                    $tally[$p['ch']]['waiting_report'] = ($tally[$p['ch']]['waiting_report'] ?? 0) + 1;
                }
            }
            if ($p['unread'] && in_array($p['status'], self::ESTIMATED, true) && $p['label_day'] < self::addDays($today, -90)) {
                $tally[$p['ch']]['unread_over_90'] = ($tally[$p['ch']]['unread_over_90'] ?? 0) + 1;
            }
        }
        foreach ($manual as $ch => $n) {
            $tally[$ch]['manual'] = $n;
        }
        foreach ($days as $ch => $ds) {
            ksort($days[$ch]);
        }
        ksort($days);
        ksort($parcels, SORT_STRING);
        ksort($tally);
        foreach ($tally as $ch => $b) {
            ksort($tally[$ch], SORT_STRING);
        }
        usort($partB, static fn (array $a, array $b): int => [$a['day'], $a['account'], $a['product']] <=> [$b['day'], $b['account'], $b['product']]);
        foreach ($acc as $id => $a) {
            $acc[$id]['scope'] = array_filter($scope, static fn (string $s, string $k): bool => str_starts_with($k, $a['carrier'] . '|'), ARRAY_FILTER_USE_BOTH);
        }
        return ['serial' => $serial, 'today' => $today, 'as_of' => Clock::db(self::now()), 'days' => $days, 'parcels' => $parcels, 'real' => $real, 'buckets' => $tally,
            'part_b' => $partB, 'rates' => $rates, 'accounts' => $acc, 'scope' => $scope, 'scope_why' => $why, 'unread' => $unread, 'age_cap' => $ageCap,
            'candidates' => $count, 'reached_back' => $reached, 'seconds' => round(microtime(true) - $started, 3)];
    }

    // ---- the pure rules ------------------------------------------------------------------------------------------------------------------

    /**
     * The bill chain of an account (DE6): its live bills' last days, oldest first; the chain runs while each ends at most $gap days after the
     * one before; billed through = the last day of the chain's unbroken start. A later bill after a bigger step (a missing week) does not move
     * it; the gap is named.
     *
     * @param list<string> $periodTos
     * @return array{through: ?string, gap_after: ?string, gap_next: ?string, newest: ?string}
     */
    public static function chain(array $periodTos, int $gap): array
    {
        $days = array_values(array_unique($periodTos));
        sort($days, SORT_STRING);
        if ($days === []) {
            return ['through' => null, 'gap_after' => null, 'gap_next' => null, 'newest' => null];
        }
        $through = $days[0];
        $gapAfter = null;
        $gapNext = null;
        for ($i = 1; $i < count($days); $i++) {
            if (DeliveryBills::daysBetween($through, $days[$i]) > $gap) {
                $gapAfter = $through;
                $gapNext = $days[$i];
                break;
            }
            $through = $days[$i];
        }
        return ['through' => $through, 'gap_after' => $gapAfter, 'gap_next' => $gapNext, 'newest' => end($days)];
    }

    /**
     * Rules 1-6 of DE5 on one parcel's evidence (the first that fits); null: none of them (rules 7-11 decide).
     *
     * @param array{real: bool, p2g: bool, dpd_other: bool, label: ?array{priced: bool, dest: ?string}, reopened?: bool} $f
     */
    public static function statusOf(array $f): ?string
    {
        if ($f['real']) {
            return 'real';
        }
        if ($f['p2g']) {
            return 'covered_p2g';
        }
        if ($f['dpd_other']) {
            return 'covered_dpd';
        }
        $l = $f['label'];
        if ($l !== null && $l['priced']) {
            return match ($l['dest']) {
                'order', 'shop' => 'covered_elsewhere',
                'held' => 'estimated_held',
                default => 'outside',
            };
        }
        return null;
    }

    /**
     * Rule 11 (DE6): why an open parcel's estimate ends, null while it does not. Never for a parcel of rule 8 (the caller asks only the others).
     *
     * @param array<string, mixed> $p
     * @param array<string, true> $cover "account id|day" covered by a report
     * @param array<int, string> $repFrom account id => the first day it can miss a report (missing())
     * @param array<int, array{0: int, 1: ?string, 2: string}> $labelById label id => [account id, service code, manifest day]
     */
    private static function ended(array $p, bool $held, array $acc, string $ageCap, string $today, array $close, array $cover, array $repFrom, array $waitDays,
        array $labelById, int $unreadMax): ?string
    {
        $L = (string) $p['label_day'];
        if ($p['unread']) {
            return $L < self::addDays($today, -$unreadMax) ? 'age_cap' : null;
        }
        if ($L < $ageCap) {
            return 'age_cap';
        }
        if ($held) {
            return null;
        }
        $through = self::minThrough($acc, $p['accounts']);
        if ($through === null) {
            return null;
        }
        if ($p['carrier'] === 'dpd') {
            return $through >= self::addDays($L, $close['dpd']) ? 'bills_past' : null;
        }
        if ($through < self::addDays($L, $close['royal_mail'])) {
            return null;
        }
        $l = $p['label'] === null ? null : ($labelById[$p['label']] ?? null);
        if ($l !== null) {
            // a label in the report, no price, no unit taken for it: never charged (unless its day still waits for a report)
            $product = $p['label_product'] ?? ($p['product'] ?? '');
            if (isset($waitDays[($acc[$l[0]]['no'] ?? '') . '|' . $product . '|' . $l[2]])) {
                return null;
            }
            return 'never_charged';
        }
        for ($i = 0; $i <= self::NO_LABEL_DAYS; $i++) {
            if (self::missing($cover, $repFrom, $p['accounts'], self::addDays($L, $i))) {
                return null; // a report missing for one of its possible days: never by the bills (its bill may be in and waiting)
            }
            // a base row of its product on one of its days still waiting at an account serving it (a report's cover committed before its re-plan):
            // its money is in no profit yet (H5)
            foreach ($p['accounts'] as $id) {
                if (isset($waitDays[($acc[$id]['no'] ?? '') . '|' . ($p['product'] ?? '') . '|' . self::addDays($L, $i)])) {
                    return null;
                }
            }
        }
        return 'no_label';
    }

    /**
     * Rule 7 (DE5): the units billed above a day's labels (account x day x product, E = Q - N) take the parcels with no priced label BY COUNT,
     * deterministically: the parcels by label time, then key; each tries its possible days in day order (and its accounts in id order); each
     * unit takes one parcel, each parcel one unit.
     *
     * @param array<string, int> $excess "account no|day|product" => units not taken
     * @param list<array{0: string, 1: string, 2: string, 3: list<string>, 4: list<int>}> $parcels [label time, key, product, possible days, accounts]
     * @param array<int, array<string, mixed>> $acc
     * @return array<string, string> key => the group whose unit it took
     */
    public static function reconcile(array $excess, array $parcels, array $acc): array
    {
        usort($parcels, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $out = [];
        $seen = [];
        foreach ($parcels as [, $k, $product, $daysOf, $ids]) {
            // a parcel read twice (a re-opened one before the scope also found by the reach-back) takes ONE unit at most (the final review of
            // 7bbd8bd1, astra Medium 1)
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            sort($daysOf, SORT_STRING);
            sort($ids);
            foreach ($daysOf as $d) {
                foreach ($ids as $id) {
                    $gk = ($acc[$id]['no'] ?? '') . '|' . $d . '|' . $product;
                    if (($excess[$gk] ?? 0) > 0) {
                        $excess[$gk]--;
                        $out[$k] = $gk;
                        continue 3;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Part B of one group (DE8): (labels priced - units charged) x the day's price, split between the holders of its priced labels exactly as
     * PooledPlanner splits a day line (each holder but the main shop its share truncated, the main shop the rest); only a SHOP's share is an
     * estimate (a party's, a held and a before-start share never). Null: nothing outstanding (no charge yet, billed as many or more, a day waiting).
     *
     * @param array{n: int, q: int, price: int, first: mixed, wait: int, h: array<string, int>} $g
     * @return array{outstanding: int, shops: array<int, int>}|null
     */
    public static function partB(array $g, ?int $main, ?string $mainStart, string $day): ?array
    {
        if ($g['first'] === null || $g['wait'] > 0 || $g['q'] <= 0 || $g['n'] <= $g['q'] || $main === null) {
            return null;
        }
        $outstanding = ($g['n'] - $g['q']) * $g['price'];
        if ($outstanding <= 0) {
            return null;
        }
        // the main shop's own key (PooledPlanner::mainDest): before CW start on or before its first day
        $mainKey = ($mainStart === null || $day <= $mainStart) ? 'before|' . $main : 'shop|' . $main;
        $holders = $g['h'];
        ksort($holders, SORT_STRING);
        $total = array_sum($holders);
        $given = 0;
        $shops = [];
        foreach ($total === 0 ? [] : $holders as $hk => $n) {
            if ($hk === $mainKey) {
                continue;
            }
            $share = intdiv($outstanding * $n, $total);
            $given += $share;
            if (str_starts_with($hk, 'shop|') && $share !== 0) {
                $ch = (int) substr($hk, 5);
                $shops[$ch] = ($shops[$ch] ?? 0) + $share;
            }
        }
        if (str_starts_with($mainKey, 'shop|') && $outstanding - $given !== 0) {
            $shops[$main] = ($shops[$main] ?? 0) + $outstanding - $given;
        }
        ksort($shops);
        return ['outstanding' => $outstanding, 'shops' => $shops];
    }

    /**
     * The flat groups (account no x service day x product) of the rows read: labels priced (n: the distinct labels with a live flat price on the
     * group's rows), units charged (q: rows with quantity > 0 and net > 0 on every live bill: a credit is no unit), the first charging bill's
     * price (as PooledPlanner::flat: its charges' net / their quantity, half up), the holders of the priced labels, the rows waiting. With $counts
     * (groupsLite(): the labels counted by the database), n is taken from it and the holders are not known.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, array<int, string>> $flat "invoice:row" => its live flat label allocations: label id => its holder (holderKey())
     * @param array<string, true> $waiting "invoice:row" => a waiting allocation
     * @param ?array<string, int> $counts "account no|day|product" => its labels priced
     * @return array<string, array<string, mixed>>
     */
    public static function groups(array $rows, array $flat, array $waiting, ?array $counts = null): array
    {
        $g = [];
        $charges = [];
        foreach ($rows as $r) {
            $gk = $r['account'] . '|' . $r['day'] . '|' . $r['product'];
            $g[$gk] ??= ['n' => 0, 'q' => 0, 'price' => 0, 'first' => null, 'wait' => 0, 'h' => [], 'labels' => [], 'credit' => 0];
            $id = $r['invoice_id'] . ':' . $r['row_no'];
            if (isset($waiting[$id])) {
                $g[$gk]['wait']++;
                continue;
            }
            if ($r['qty'] > 0 && $r['net'] > 0) {
                $g[$gk]['q'] += $r['qty'];
                $charges[$gk][$r['rank']][] = $r;
            } else {
                $g[$gk]['credit'] += $r['net'];
            }
            foreach ($flat[$id] ?? [] as $lid => $hk) {
                if (isset($g[$gk]['labels'][$lid])) {
                    continue;
                }
                $g[$gk]['labels'][$lid] = true;
                $g[$gk]['n']++;
                $g[$gk]['h'][$hk] = ($g[$gk]['h'][$hk] ?? 0) + 1;
            }
        }
        foreach ($charges as $gk => $byRank) {
            ksort($byRank, SORT_STRING);
            $first = reset($byRank);
            $qty = array_sum(array_map(static fn (array $r): int => $r['qty'], $first));
            $net = array_sum(array_map(static fn (array $r): int => $r['net'], $first));
            $g[$gk]['first'] = (string) array_key_first($byRank);
            $g[$gk]['price'] = $qty > 0 ? PooledPlanner::roundDiv($net, $qty) : 0;
        }
        foreach ($g as $gk => $x) {
            unset($g[$gk]['labels']);
            if ($counts !== null) {
                $g[$gk]['n'] = $counts[$gk] ?? 0;
            }
        }
        ksort($g, SORT_STRING);
        return $g;
    }

    /**
     * The flat groups of the days $from..$to as groups() works them out from rmRows() and rmAllocations(), with the labels COUNTED by the
     * database instead of read one by one (the production timing of 94d9e0b): the units, the first charging bill's price, the rows waiting and
     * the labels priced, never the holders. For the days before the scope's rows: the rates' lookback and the booked excess reached back to.
     *
     * @param list<string> $flat
     * @return array<string, array<string, mixed>>
     */
    private static function groupsLite(Db $db, array $flat, string $from, string $to): array
    {
        if ($flat === [] || $from > $to) {
            return [];
        }
        $rows = self::rmRows($db, $flat, $from, $to);
        if ($rows === []) {
            return [];
        }
        $dests = "('order', 'shop', 'party', 'before_start', 'held')";
        $waiting = [];
        foreach (self::rows($db, "SELECT DISTINCT a.invoice_id, a.row_no FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
            . "AND i.carrier = 'royal_mail' WHERE a.dest IN {$dests} AND a.day >= ? AND a.day <= ? AND a.ended_at IS NULL AND a.how = 'waiting'", [$from, $to]) as $r) {
            $waiting[(int) $r[0] . ':' . (int) $r[1]] = true;
        }
        $counts = [];
        // the rows waiting as ONE derived set (a NOT EXISTS per allocation would read every allocation of its row again: the production-size
        // timing, 20 s)
        foreach (self::rows($db, 'SELECT i.account, r.service_date, r.product_code, COUNT(DISTINCT a.label_id) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id '
            . "AND i.status = 'live' AND i.carrier = 'royal_mail' JOIN carrier_bill_row r ON r.invoice_id = a.invoice_id AND r.row_no = a.row_no "
            . "LEFT JOIN (SELECT DISTINCT w.invoice_id, w.row_no FROM carrier_allocation w WHERE w.dest IN {$dests} AND w.day >= ? AND w.day <= ? AND w.ended_at IS NULL "
            . "AND w.how = 'waiting') wr ON wr.invoice_id = a.invoice_id AND wr.row_no = a.row_no "
            . "WHERE a.dest IN {$dests} AND a.day >= ? AND a.day <= ? AND a.ended_at IS NULL AND a.kind = 'label' AND a.how = 'flat' AND r.product_code IN ("
            . self::marks($flat) . ') AND r.service_date >= ? AND r.service_date <= ? AND wr.invoice_id IS NULL '
            . 'GROUP BY i.account, r.service_date, r.product_code', [$from, $to, $from, $to, ...$flat, $from, $to]) as $r) {
            $counts[(string) $r[0] . '|' . (string) $r[1] . '|' . (string) $r[2]] = (int) $r[3];
        }
        return self::groups($rows, [], $waiting, $counts);
    }

    /** The holder of a label's price (PooledPlanner::holders): a shop (on its orders or not), before CW start in a shop, a party, held by reason. */
    public static function holderKey(string $dest, mixed $channelId, mixed $partyId, mixed $heldReason): string
    {
        return match ($dest) {
            'order', 'shop' => 'shop|' . (int) $channelId,
            'before_start' => 'before|' . (int) $channelId,
            'party' => 'party|' . (int) $partyId,
            default => 'held|' . (string) $heldReason,
        };
    }

    /** A label price's destination as one shared string (the big reads keep no copy per row). */
    private static function dest(string $d): string
    {
        return match ($d) {
            'order' => 'order',
            'shop' => 'shop',
            'party' => 'party',
            'before_start' => 'before_start',
            'held' => 'held',
            default => $d,
        };
    }

    /**
     * A parcel's rate (DE4): its own carrier account and service (Royal Mail: its service code's product; DPD: its service code and name); the
     * unread shop at the named account's rates. No fallback across services: null.
     *
     * @param array<string, mixed> $p
     * @return array{pence: int, basis: string}|null
     */
    private static function rateOf(array $p, array $rates, array $unread, array $svcProduct, array $products): ?array
    {
        $ids = $p['unread'] ? [$unread[$p['carrier'] . '|' . $p['ch']]['rate_acct']] : $p['accounts'];
        sort($ids);
        if ($p['carrier'] === 'royal_mail') {
            $product = $p['product'];
            if ($product === null) {
                return null;
            }
            foreach ($ids as $id) {
                if (isset($rates['royal_mail|' . $id . '|' . $product])) {
                    return $rates['royal_mail|' . $id . '|' . $product];
                }
            }
            return null;
        }
        if (trim((string) $p['service']) === '') {
            return null;
        }
        foreach ($ids as $id) {
            if (isset($rates['dpd|' . $id . '|' . $p['service_code'] . '|' . $p['service']])) {
                return $rates['dpd|' . $id . '|' . $p['service_code'] . '|' . $p['service']];
            }
        }
        return null;
    }

    // ---- the reads -----------------------------------------------------------------------------------------------------------------------

    /**
     * The rates (Part C, DE4), per account: Royal Mail flat products the price of the newest fully charged day in the lookback (the scope's
     * groups first, one aggregate over the lookback when the scope holds none); Special Delivery the average base label price of the lookback's
     * fully charged manifests (at least the minimum); DPD per service of the parcel on the newest live bill holding at least the minimum of them.
     *
     * @param array<string, true> $need "service code|service" of the DPD parcels read
     * @param \Closure(list<string>): array<string, array<string, mixed>> $older the groups of these products on the days before the scope's rows back
     *        to the lookback (groupsLite)
     * @return array<string, array<string, mixed>>
     */
    private static function rates(Db $db, array $acc, array $groups, array $flat, array $band, string $lookback, ?string $rowsFrom, int $min, array $need,
        \Closure $older): array
    {
        $out = [];
        $byNo = [];
        foreach ($acc as $id => $a) {
            $byNo[$a['carrier'] . '|' . $a['no']] = $id;
        }
        $put = static function (array $gs) use (&$out, $byNo, $lookback): void {
            foreach ($gs as $gk => $g) {
                [$no, $day, $product] = explode('|', $gk);
                $id = $byNo['royal_mail|' . $no] ?? null;
                if ($id === null || $day < $lookback || $g['first'] === null || $g['n'] <= 0 || $g['q'] < $g['n'] || $g['wait'] > 0) {
                    continue;
                }
                $k = 'royal_mail|' . $id . '|' . $product;
                if (!isset($out[$k]) || $out[$k]['day'] < $day) {
                    $out[$k] = ['pence' => $g['price'], 'basis' => 'day', 'day' => $day, 'parcels' => $g['n'], 'product' => $product];
                }
            }
        };
        $put($groups);
        // a flat product of an active Royal Mail account with no fully charged day in the scope: the lookback (one aggregate)
        $rm = array_values(array_filter($acc, static fn (array $a): bool => $a['carrier'] === 'royal_mail' && $a['state'] === 'active'));
        $missing = [];
        foreach ($rm as $a) {
            foreach ($flat as $product) {
                if (!isset($out['royal_mail|' . $a['id'] . '|' . $product])) {
                    $missing[$product] = true;
                }
            }
        }
        if ($missing !== [] && $rm !== [] && $rowsFrom !== null && $lookback < $rowsFrom) {
            // the days before the scope's rows, back to the lookback: a product keeps the price of its newest fully charged day although a newer bill
            // waits for its report (the Codex check r2, H3); a day of the scope is always newer, so it is never replaced
            $put($older(array_map('strval', array_keys($missing))));
        }
        // Special Delivery (band): the fully charged manifests of the lookback
        if ($rm !== []) {
            foreach ($band as $id => $ms) {
                $n = 0;
                $pence = 0;
                $count = 0;
                $product = null;
                foreach ($ms as $m) {
                    if ($m['day'] >= $lookback && $m['labels'] > 0 && $m['units'] >= $m['labels']) {
                        $n += $m['labels'];
                        $pence += $m['label_pence'];
                        $count++;
                        $product = $m['product'];
                    }
                }
                if ($product !== null && $n >= $min) {
                    $out['royal_mail|' . $id . '|' . $product] = ['pence' => PooledPlanner::roundDiv($pence, $n), 'basis' => 'manifests', 'manifests' => $count,
                        'parcels' => $n, 'product' => $product];
                }
            }
        }
        // DPD: per account, its live bills of the lookback newest first, until every service of its parcels has a sample of at least $min
        foreach ($acc as $id => $a) {
            if ($a['carrier'] !== 'dpd' || $a['state'] !== 'active' || $need === []) {
                continue;
            }
            $left = $need;
            foreach ($db->all("SELECT id, invoice_no, period_from, period_to FROM carrier_invoice WHERE carrier = 'dpd' AND account = ? AND status = 'live' AND period_to >= ? "
                . 'ORDER BY period_to DESC, id DESC', [$a['no'], $lookback]) as $bill) {
                if ($left === []) {
                    break;
                }
                $sum = [];
                foreach (self::each($db, 'SELECT p.service_code, p.service, SUM(l.cost) AS c FROM carrier_invoice_line l JOIN sale_parcel p ON p.channel_id = l.channel_id '
                    . "AND p.order_ref = l.order_ref AND p.parcel_ref = l.parcel_ref WHERE l.invoice_id = ? AND l.match_state = 'matched' "
                    . "AND COALESCE(JSON_EXTRACT(l.money, '$.Revenue'), 0) > 0 GROUP BY l.channel_id, l.order_ref, l.parcel_ref, p.service_code, p.service", [(int) $bill['id']]) as $r) {
                    $s = (string) $r[0] . '|' . (string) $r[1];
                    if ((int) $r[2] <= 0 || trim((string) $r[1]) === '') {
                        continue; // a credit or a parcel of no cost never sets a price (lesson 1)
                    }
                    $sum[$s][0] = ($sum[$s][0] ?? 0) + 1;
                    $sum[$s][1] = ($sum[$s][1] ?? 0) + (int) $r[2];
                }
                foreach ($sum as $s => [$n, $p]) {
                    if ($n >= $min && !isset($out['dpd|' . $id . '|' . $s])) {
                        $out['dpd|' . $id . '|' . $s] = ['pence' => PooledPlanner::roundDiv($p, $n), 'basis' => 'bill', 'invoice_no' => (string) $bill['invoice_no'],
                            'period_to' => (string) $bill['period_to'], 'parcels' => $n, 'service' => $s];
                        unset($left[$s]);
                    }
                }
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * The Special Delivery manifests of the active accounts whose labels were manifested on or after $from: per account and manifest its usable
     * labels (with a live base price: band or average) and each label's price and destination, and the units charged by EVERY live row of the
     * manifest whatever its service date, by the planner's rules (PooledPlanner::key): a row of a BAND product naming the manifest, or whose sales
     * order is on the labels of that one manifest only, or a row the labels' prices came from; a row whose money still waits (held for a report)
     * is not charged yet (the Codex review of d10a2030, H4); a credit is no unit.
     *
     * @param list<int> $ids
     * @param list<string> $bandSvc
     * @param list<string> $bandProducts
     * @return array{m: array<int, array<string, array<string, mixed>>>, label: array<int, string>, on_parcel: array<string, true>}
     */
    private static function bandManifests(Db $db, array $ids, array $bandSvc, array $bandProducts, string $from): array
    {
        $labels = [];
        foreach (self::rows($db, 'SELECT l.id, l.account_id, l.manifest_no, l.manifest_day, l.service_code FROM carrier_label l FORCE INDEX (ix_carrier_label_day) WHERE l.account_id IN (' . self::marks($ids)
            . ') AND l.manifest_day >= ? AND l.service_code IN (' . self::marks($bandSvc) . ') AND l.manifest_no IS NOT NULL', [...$ids, $from, ...$bandSvc]) as $r) {
            $labels[(int) $r[0]] = ['acct' => (int) $r[1], 'manifest' => (int) $r[2], 'day' => (string) $r[3], 'svc' => (string) $r[4]];
        }
        if ($labels === [] || $bandProducts === []) {
            return ['m' => [], 'label' => [], 'on_parcel' => []];
        }
        $out = [];
        $labelPrice = [];
        $onParcel = [];
        $rowOf = []; // "invoice:row" => [account id, manifest]
        foreach (array_chunk(array_keys($labels), 500) as $chunk) {
            foreach (self::rows($db, "SELECT a.label_id, a.invoice_id, a.row_no, a.dest, a.channel_id, a.party_id, a.held_reason, a.pence, r.product_code, "
                . "a.order_ref, a.parcel_ref, a.how, (a.dest <> 'order' OR EXISTS (SELECT 1 FROM sale_order so WHERE so.channel_id = a.channel_id AND so.order_ref = a.order_ref AND so.day IS NOT NULL)) AS counts FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id "
                . "AND i.status = 'live' AND i.carrier = 'royal_mail' "
                . 'JOIN carrier_bill_row r ON r.invoice_id = a.invoice_id AND r.row_no = a.row_no '
                . "WHERE a.ended_at IS NULL AND a.kind = 'label' AND a.how IN ('band', 'average') AND a.label_id IN (" . self::marks($chunk) . ')', $chunk) as $r) {
                $lid = (int) $r[0];
                $l = $labels[$lid];
                if ((int) $r[12] === 1) {
                    $labelPrice[$lid] ??= self::dest((string) $r[3]); // a price on an order not paid counts nowhere yet (High 4)
                }
                if ($r[3] === 'order') {
                    $onParcel[(int) $r[4] . '|' . strtolower((string) $r[9]) . '|' . strtolower((string) $r[10])] = true;
                }
                $mk = (string) $l['manifest'];
                $out[$l['acct']][$mk] ??= ['manifest' => $l['manifest'], 'day' => $l['day'], 'labels' => 0, 'label_pence' => 0, 'units' => 0, 'net' => 0,
                    'product' => (string) $r[8], 'list' => []];
                $m = &$out[$l['acct']][$mk];
                $m['list'][$lid] ??= ['pence' => 0, 'dest' => (string) $r[3], 'ch' => $r[4] === null ? null : (int) $r[4], 'order_ref' => $r[9] === null ? null : (string) $r[9]];
                $m['list'][$lid]['pence'] += (int) $r[7];
                $m['label_pence'] += (int) $r[7];
                $m['labels'] = count($m['list']);
                unset($m);
                $rowOf[(int) $r[1] . ':' . (int) $r[2]] = [$l['acct'], $mk];
            }
        }
        // a manifest's rows are the rows the planner put on its labels (its live label allocations, whatever their date: the Codex check r2, H1);
        // a row the planner could not put on one manifest (no_batch: a sales order of two manifests), a waiting row, a credit are none of its units
        // (the Codex checks of d10a2030 and f84bc386, H4)
        $cand = $rowOf;
        // their quantity and money, and whether their money still waits
        $rows = [];
        $waiting = [];
        foreach (array_chunk(array_keys($cand), 300) as $chunk) {
            $pairs = array_merge(...array_map(static fn (string $k): array => array_map('intval', explode(':', $k)), $chunk));
            $cond = implode(' OR ', array_fill(0, count($chunk), '(invoice_id = ? AND row_no = ?)'));
            foreach (self::rows($db, "SELECT invoice_id, row_no, qty, net_pence FROM carrier_bill_row WHERE {$cond}", $pairs) as $r) {
                $rows[(int) $r[0] . ':' . (int) $r[1]] = [(int) $r[2], (int) $r[3]];
            }
            foreach (self::rows($db, "SELECT DISTINCT invoice_id, row_no FROM carrier_allocation WHERE ended_at IS NULL AND how = 'waiting' AND ({$cond})", $pairs) as $r) {
                $waiting[(int) $r[0] . ':' . (int) $r[1]] = true;
            }
        }
        foreach ($cand as $rid => [$id, $mk]) {
            [$q, $n] = $rows[$rid] ?? [0, 0];
            if ($q > 0 && $n > 0 && !isset($waiting[$rid])) {
                $out[$id][$mk]['units'] += $q;
                $out[$id][$mk]['net'] += $n;
            }
        }
        return ['m' => $out, 'label' => $labelPrice, 'on_parcel' => $onParcel];
    }

    /**
     * The paid day of the orders the Special Delivery labels of these manifests are on (the band Part B's dates: M1).
     *
     * @param list<array<string, mixed>> $bandB
     * @return array<string, string> "channel|lower-case ref" => its paid day
     */
    private static function paidDays(Db $db, array $bandB): array
    {
        $keys = [];
        foreach ($bandB as $m) {
            foreach ($m['list'] as $l) {
                if ($l['dest'] === 'order' && $l['ch'] !== null && $l['order_ref'] !== null) {
                    $keys[$l['ch'] . '|' . strtolower((string) $l['order_ref'])] = [(int) $l['ch'], (string) $l['order_ref']];
                }
            }
        }
        $out = [];
        foreach (array_chunk(array_values($keys), 200) as $chunk) {
            foreach (self::rows($db, 'SELECT channel_id, order_ref, day FROM sale_order WHERE day IS NOT NULL AND ('
                . implode(' OR ', array_fill(0, count($chunk), '(channel_id = ? AND order_ref = ?)')) . ')', array_merge(...$chunk)) as $r) {
                $out[(int) $r[0] . '|' . strtolower((string) $r[1])] = (string) $r[2];
            }
        }
        return $out;
    }

    /**
     * Parcel2Go's price shares (rules 1, 2), each share on its own Parcel2Go parcel (the Codex review of d10a2030, H1): a price row's live allocations
     * are its shares in parcel order (Parcel2Go::planBill: PooledPlanner::shares over the line's parcels, a share of 0 not written; replanned whole);
     * a share booked to an order is on that CW parcel (rule 1: real) and covers another CW parcel of its tracking number; a share on a shop's line
     * covers its own parcel's tracking number; a held, party or before-start share covers nothing. A row whose allocations do not fit its shares
     * (changed since) covers every tracking number of its label when any share is booked (no estimate rather than a wrong one).
     *
     * @param ?string $from the live allocations from this day; null: those of the labels of $tracking
     * @param list<string> $tracking
     * @return array{on: array<string, true>, covered: array<string, list<array{0: ?string, 1: string}>>} covered: each share's key (null: a shop's) and
     *         its price's day (the line's paid day: what Parcel2Go matched the tracking number from)
     */
    private static function p2gShares(Db $db, ?string $from, array $tracking): array
    {
        $out = ['on' => [], 'covered' => []];
        // (column 11: an order destination whose order is paid: only then is its share money the profit counts; an unpaid order's counts nothing
        // yet, so it never covers another parcel: the final review of 7bbd8bd1, astra High 4)
        $sel = 'SELECT a.invoice_id, a.row_no, a.id, a.dest, a.channel_id, a.order_ref, a.parcel_ref, a.pence, c.account_id, c.order_line_id, r.net_pence, '
            . "(a.dest <> 'order' OR EXISTS (SELECT 1 FROM sale_order so WHERE so.channel_id = a.channel_id AND so.order_ref = a.order_ref AND so.day IS NOT NULL)) AS counts, a.day "
            . 'FROM carrier_allocation a '
            . "JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' AND i.carrier = 'parcel2go' "
            . "JOIN p2g_charge c ON c.invoice_id = a.invoice_id AND c.row_no = a.row_no AND c.kind = 'price' JOIN carrier_bill_row r ON r.invoice_id = a.invoice_id AND r.row_no = a.row_no "
            . "WHERE a.ended_at IS NULL AND a.dest IN ('order', 'shop', 'party', 'before_start', 'held') AND ";
        $allocs = [];
        if ($from !== null) {
            $allocs = self::rows($db, $sel . 'a.day >= ? ORDER BY a.invoice_id, a.row_no, a.id', [$from]);
        } else {
            $lines = [];
            foreach (array_chunk(array_map('strval', $tracking), 300) as $chunk) {
                foreach (self::rows($db, 'SELECT DISTINCT account_id, order_line_id FROM p2g_parcel WHERE tracking_no IN (' . self::marks($chunk) . ')', $chunk) as $r) {
                    $lines[(int) $r[0] . ':' . (int) $r[1]] = [(int) $r[0], (int) $r[1]];
                }
            }
            foreach (array_chunk(array_values($lines), 200) as $chunk) {
                array_push($allocs, ...self::rows($db, $sel . '(' . implode(' OR ', array_fill(0, count($chunk), '(c.account_id = ? AND c.order_line_id = ?)'))
                    . ') ORDER BY a.invoice_id, a.row_no, a.id', array_merge(...$chunk)));
            }
        }
        if ($allocs === []) {
            return $out;
        }
        $byRow = [];
        $lines = [];
        foreach ($allocs as $a) {
            $byRow[(int) $a[0] . ':' . (int) $a[1]][] = $a;
            $lines[(int) $a[8] . ':' . (int) $a[9]] = [(int) $a[8], (int) $a[9]];
        }
        $parcels = [];
        $pinned = [];
        $count = [];
        foreach (array_chunk(array_values($lines), 200) as $chunk) {
            $cond = implode(' OR ', array_fill(0, count($chunk), '(account_id = ? AND order_line_id = ?)'));
            foreach (self::rows($db, "SELECT account_id, order_line_id, parcels FROM p2g_line WHERE {$cond}", array_merge(...$chunk)) as $r) {
                $count[(int) $r[0] . ':' . (int) $r[1]] = (int) $r[2];
            }
            foreach (self::rows($db, "SELECT account_id, order_line_id, parcel_no, tracking_no, cw_channel_id, cw_order_ref, cw_parcel_ref FROM p2g_parcel WHERE {$cond} "
                . 'ORDER BY account_id, order_line_id, parcel_no', array_merge(...$chunk)) as $r) {
                $parcels[(int) $r[0] . ':' . (int) $r[1]][] = $r[3] === null ? null : strtoupper((string) $r[3]);
                if ($r[6] !== null && $r[3] !== null) {
                    $pinned[(int) $r[0] . ':' . (int) $r[1]][(int) $r[4] . '|' . strtolower((string) $r[5]) . '|' . strtolower((string) $r[6])] = strtoupper((string) $r[3]);
                }
            }
        }
        foreach ($byRow as $set) {
            $line = (int) $set[0][8] . ':' . (int) $set[0][9];
            $ps = $parcels[$line] ?? [];
            $n = max(count($ps), max(1, $count[$line] ?? 1));
            $shares = PooledPlanner::shares((int) $set[0][10], $n);
            $nz = array_keys(array_filter($shares, static fn (int $p): bool => $p !== 0));
            $fits = count($nz) === count($set);
            foreach ($fits ? $set : [] as $j => $a) {
                $fits = $fits && (int) $a[7] === $shares[$nz[$j]];
            }
            foreach ($set as $j => $a) {
                $key = $a[3] === 'order' ? (int) $a[4] . '|' . strtolower((string) $a[5]) . '|' . strtolower((string) $a[6]) : null;
                if ($key !== null) {
                    $out['on'][$key] = true;
                }
                if (!in_array($a[3], ['order', 'shop'], true) || (int) $a[11] !== 1) {
                    continue; // a party's, a held, a before-start share, or one on an order not paid: no money the profit counts elsewhere
                }
                // the share's own parcel: by its place when the row's shares fit; else only the exact key of a share on an order (the parcel pinned
                // to that CW parcel: Parcel2Go's DB16); a shop share that cannot be placed covers nothing (no whole-row fallback: the Codex check of
                // f84bc386, H1); the replan of Parcel2Go places it again
                $t = $fits ? ($ps[$nz[$j]] ?? null) : ($key !== null ? ($pinned[$line][$key] ?? null) : null);
                if ($t !== null) {
                    $out['covered'][$t][] = [$key, (string) $a[12]];
                }
            }
        }
        return $out;
    }

    /**
     * The Royal Mail parcels labelled in [$lo, $hi) with no priced label and no base charge of their own (rule 7's candidates reached back to,
     * H6): of a shop an active Royal Mail account serves on the label's day, paid, not removed, an outbound label; a Parcel2Go share covering
     * it leaves it out. Each as reconcile() takes it: [label time, key, product, possible days, accounts].
     *
     * @param array<int, list<array{0: int, 1: string, 2: ?string}>> $serveRm channel => [account id, from day, channel from]
     * @param list<int> $rmActive
     * @return list<array{0: string, 1: string, 2: string, 3: list<string>, 4: list<int>}>
     */
    private static function olderUnattributed(Db $db, string $lo, string $hi, array $serveRm, array $rmActive, array $svcProduct): array
    {
        if ($serveRm === [] || $rmActive === []) {
            return [];
        }
        $chs = array_map('intval', array_keys($serveRm));
        $found = [];
        foreach (self::each($db, 'SELECT p.channel_id, p.order_ref, p.parcel_ref, p.service_code, p.tracking_no, p.label_at, l.id, l.account_id, l.service_code, l.manifest_day, '
            . "EXISTS (SELECT 1 FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' WHERE a.label_id = l.id AND a.kind = 'label' "
            . "AND a.ended_at IS NULL AND (a.dest <> 'order' OR EXISTS (SELECT 1 FROM sale_order so WHERE so.channel_id = a.channel_id AND so.order_ref = a.order_ref AND so.day IS NOT NULL))) AS priced "
            . 'FROM sale_parcel p FORCE INDEX (ix_sale_parcel_label) JOIN sale_order o ON o.channel_id = p.channel_id AND o.order_ref = p.order_ref '
            . 'LEFT JOIN carrier_label l ON l.tracking_no = p.tracking_no AND l.account_id IN (' . self::marks($rmActive) . ') '
            . "WHERE p.label_at >= ? AND p.label_at < ? AND p.carrier = 'royal_mail' AND p.removed_at IS NULL AND o.day IS NOT NULL AND p.parcel_ref LIKE 'odl:%' "
            . 'AND p.channel_id IN (' . self::marks($chs) . ') AND NOT EXISTS (SELECT 1 FROM carrier_allocation b JOIN carrier_invoice bi ON bi.id = b.invoice_id '
            . "AND bi.status = 'live' WHERE b.channel_id = p.channel_id AND b.order_ref = p.order_ref AND b.parcel_ref = p.parcel_ref AND b.dest = 'order' AND b.ended_at IS NULL "
            // a Parcel2Go PRICE share only (as the classification's rule 1): an Extra Payment alone is no base charge, so it never keeps the parcel
            // from taking its unit (the final review of 7bbd8bd1, astra Medium 2)
            . "AND (b.kind = 'label' OR (bi.carrier = 'parcel2go' AND EXISTS (SELECT 1 FROM p2g_charge bc WHERE bc.invoice_id = b.invoice_id AND bc.row_no = b.row_no "
            . "AND bc.kind = 'price'))))",
            [...$rmActive, Clock::db(ReportRefresh::bounds($lo)[0]), Clock::db(ReportRefresh::bounds($hi)[0]), ...$chs]) as $r) {
            $k = (int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2]);
            $L = self::ukDayFast((string) $r[5]);
            $ids = self::servedBy(['royal_mail' => $serveRm], 'royal_mail', (int) $r[0], $L);
            if ($ids === []) {
                continue;
            }
            $found[$k] ??= ['at' => (string) $r[5], 'L' => $L, 'svc' => (string) $r[3], 'tracking' => strtoupper((string) ($r[4] ?? '')), 'ids' => $ids, 'priced' => false, 'label' => null];
            if ($r[6] !== null && in_array((int) $r[7], $ids, true)) {
                if ((int) $r[10] === 1) {
                    $found[$k]['priced'] = true;
                } elseif ($found[$k]['label'] === null) {
                    $found[$k]['label'] = ['acct' => (int) $r[7], 'svc' => $r[8] === null ? null : (string) $r[8], 'day' => (string) $r[9]];
                }
            }
        }
        $found = array_filter($found, static fn (array $f): bool => !$f['priced']);
        $tracking = array_values(array_filter(array_unique(array_column($found, 'tracking'))));
        $p2g = $tracking === [] ? ['on' => [], 'covered' => []] : self::p2gShares($db, null, $tracking);
        $out = [];
        foreach ($found as $k => $f) {
            if (isset($p2g['on'][$k]) || ($f['tracking'] !== '' && self::p2gElsewhere($p2g['covered'][$f['tracking']] ?? [], $k, $f['L']))) {
                continue;
            }
            $l = $f['label'];
            $product = $l !== null && $l['svc'] !== null && isset($svcProduct[$l['svc']]) ? $svcProduct[$l['svc']] : ($svcProduct[$f['svc']] ?? null);
            if ($product === null) {
                continue;
            }
            $out[] = [$f['at'], $k, $product, $l !== null ? [$l['day']] : array_map(static fn (int $i): string => self::addDays($f['L'], $i), range(0, self::NO_LABEL_DAYS)),
                $l !== null ? [$l['acct']] : $f['ids']];
        }
        return $out;
    }

    /**
     * The live Royal Mail rows of the flat products from $from (to $to), with their bill's rank (its date, then its number: the planner's order).
     *
     * @param list<string> $flat
     * @return list<array{invoice_id: int, row_no: int, account: string, day: string, product: string, qty: int, net: int, rank: string}>
     */
    private static function rmRows(Db $db, array $flat, string $from, ?string $to): array
    {
        if ($flat === []) {
            return [];
        }
        $out = [];
        foreach (self::rows($db, 'SELECT r.invoice_id, r.row_no, i.account, r.service_date, r.product_code, r.qty, r.net_pence, i.invoice_date, i.invoice_no FROM carrier_bill_row r '
            . "JOIN carrier_invoice i ON i.id = r.invoice_id AND i.status = 'live' AND i.carrier = 'royal_mail' WHERE r.product_code IN (" . self::marks($flat)
            . ') AND r.service_date >= ?' . ($to === null ? '' : ' AND r.service_date <= ?'), [...$flat, $from, ...($to === null ? [] : [$to])]) as $r) {
            $out[] = ['invoice_id' => (int) $r[0], 'row_no' => (int) $r[1], 'account' => (string) $r[2], 'day' => (string) $r[3], 'product' => (string) $r[4],
                'qty' => (int) $r[5], 'net' => (int) $r[6], 'rank' => (string) $r[7] . '|' . str_pad((string) $r[8], 20, '0', STR_PAD_LEFT)];
        }
        return $out;
    }

    /**
     * The live Royal Mail allocations from $from (to $to): the labels' base prices (kind label: flat, band, average) by label, the flat ones by
     * row, those on an order's parcel, and the rows waiting. Read row by row and kept small (the production timing of 94d9e0b): a label's price
     * as its destination only, a flat one as its holder only (holderKey()), each text shared.
     *
     * @return array{label: array<int, string>, flat: array<string, array<int, string>>, on_parcel: array<string, true>, waiting: array<string, true>}
     */
    private static function rmAllocations(Db $db, string $from, ?string $to): array
    {
        $out = ['label' => [], 'flat' => [], 'on_parcel' => [], 'waiting' => []];
        $holders = [];
        // (column 11: an order destination whose order is paid: a label priced on an order not paid counts nowhere yet, so it never covers
        // another parcel: the final review of 7bbd8bd1, astra High 4)
        foreach (self::each($db, 'SELECT a.invoice_id, a.row_no, a.kind, a.how, a.label_id, a.dest, a.channel_id, a.order_ref, a.parcel_ref, a.party_id, a.held_reason, '
            . "(a.dest <> 'order' OR EXISTS (SELECT 1 FROM sale_order so WHERE so.channel_id = a.channel_id AND so.order_ref = a.order_ref AND so.day IS NOT NULL)) AS counts FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' AND i.carrier = 'royal_mail' "
            . "WHERE a.dest IN ('order', 'shop', 'party', 'before_start', 'held') AND a.day >= ?" . ($to === null ? '' : ' AND a.day <= ?')
            . " AND a.ended_at IS NULL AND (a.kind = 'label' OR a.how = 'waiting')", [$from, ...($to === null ? [] : [$to])]) as $r) {
            $id = (int) $r[0] . ':' . (int) $r[1];
            if ($r[3] === 'waiting') {
                $out['waiting'][$id] = true;
                continue;
            }
            $dest = self::dest((string) $r[5]);
            if ((int) $r[11] === 1) {
                $out['label'][(int) $r[4]] ??= $dest;
            }
            if ($r[3] === 'flat') {
                $h = self::holderKey($dest, $r[6], $r[9], $r[10]);
                $out['flat'][$id][(int) $r[4]] ??= ($holders[$h] ??= $h);
            }
            if ($r[5] === 'order') {
                $out['on_parcel'][(int) $r[6] . '|' . strtolower((string) $r[7]) . '|' . strtolower((string) $r[8])] = true;
            }
        }
        return $out;
    }

    /**
     * SQL: a DPD line (alias $a) is a BASE charge (DE5 rule 1; the Codex checks of d10a2030 and f84bc386, H7): its outbound postage (Revenue above 0),
     * or a later parcel of a consignment with no money whose charged header row is of the SAME shipment (the same consignment, its parcel number
     * the header, matched to the same CW parcel, Revenue above 0) and counts in the profit (its order paid), live ($live) or on the same bill as
     * the line when that bill stopped counting ($live false: the history of a replaced or undone bill). One predicate both ways.
     */
    public static function dpdBaseSql(string $a, bool $live): string
    {
        $h = 'h' . $a;
        return "(COALESCE(JSON_EXTRACT({$a}.money, '$.Revenue'), 0) > 0 OR (JSON_LENGTH({$a}.money) = 0 AND {$a}.header_parcel IS NOT NULL "
            . "AND {$a}.header_parcel <> COALESCE({$a}.parcel_no, '') AND EXISTS (SELECT 1 FROM carrier_invoice_line {$h} "
            . ($live ? "JOIN carrier_invoice {$h}i ON {$h}i.id = {$h}.invoice_id AND {$h}i.status = 'live' " : '')
            . "WHERE {$h}.consignment = {$a}.consignment AND {$h}.parcel_no = {$a}.header_parcel AND {$h}.match_state = 'matched' "
            . "AND {$h}.channel_id = {$a}.channel_id AND {$h}.order_ref = {$a}.order_ref AND {$h}.parcel_ref = {$a}.parcel_ref "
            . "AND COALESCE(JSON_EXTRACT({$h}.money, '$.Revenue'), 0) > 0" . ($live ? '' : " AND {$h}.invoice_id = {$a}.invoice_id")
            . " AND EXISTS (SELECT 1 FROM sale_order {$h}o WHERE {$h}o.channel_id = {$h}.channel_id AND {$h}o.order_ref = {$h}.order_ref AND {$h}o.day IS NOT NULL))))";
    }

    /**
     * The parcels whose base charge was on a bill that COUNTED and was then replaced or undone, and that are on no live bill (rule 8), by key,
     * whatever their label day inside the age cap. A bill never stored (RoyalMailBills::NOT_STORED: a load that failed) counted nowhere, and a
     * Royal Mail price ended by a re-plan before its bill stopped counting was not taken away by it (the Codex review of d10a2030, H3): neither
     * re-opens. One read of the ended bills first: none, nothing more is read.
     *
     * @return array<string, array{order_ref: string, parcel_ref: string}>
     */
    private static function reopened(Db $db, string $ageCap, string $p2gCap): array
    {
        $ended = [];
        foreach ($db->all("SELECT id, carrier FROM carrier_invoice WHERE status IN ('superseded', 'undone') AND ((carrier IN ('dpd', 'royal_mail') AND period_to >= ?) "
            . "OR (carrier = 'parcel2go' AND period_to >= ?)) AND ended_actor <> ?", [self::addDays($ageCap, -DeliveryBills::WINDOW_AFTER),
                self::addDays($p2gCap, -Parcel2Go::WINDOW_AFTER), RoyalMailBills::NOT_STORED]) as $r) {
            $ended[(string) $r['carrier']][] = (int) $r['id'];
        }
        $out = [];
        foreach (array_chunk($ended['dpd'] ?? [], 100) as $chunk) {
            foreach (self::rows($db, 'SELECT DISTINCT l.channel_id, l.order_ref, l.parcel_ref FROM carrier_invoice_line l WHERE l.invoice_id IN (' . self::marks($chunk) . ') '
                . "AND l.match_state = 'matched' AND " . self::dpdBaseSql('l', false) . ' AND NOT EXISTS (SELECT 1 FROM carrier_invoice_line l2 JOIN carrier_invoice i2 '
                . "ON i2.id = l2.invoice_id AND i2.status = 'live' WHERE l2.channel_id = l.channel_id AND l2.order_ref = l.order_ref AND l2.parcel_ref = l.parcel_ref "
                . "AND l2.match_state = 'matched' AND " . self::dpdBaseSql('l2', true) . ')', $chunk) as $r) {
                $out[(int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2])] = ['order_ref' => (string) $r[1], 'parcel_ref' => (string) $r[2]];
            }
        }
        foreach (array_chunk($ended['royal_mail'] ?? [], 100) as $chunk) {
            foreach (self::rows($db, 'SELECT DISTINCT a.channel_id, a.order_ref, a.parcel_ref FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id '
                . 'WHERE a.invoice_id IN (' . self::marks($chunk) . ") AND a.kind = 'label' AND a.dest = 'order' AND (a.ended_at IS NULL OR a.ended_at >= i.ended_at) "
                . 'AND NOT EXISTS (SELECT 1 FROM carrier_allocation a2 JOIN carrier_invoice i2 ON i2.id = a2.invoice_id '
                . "AND i2.status = 'live' WHERE a2.channel_id = a.channel_id AND a2.order_ref = a.order_ref AND a2.parcel_ref = a.parcel_ref AND a2.kind = 'label' "
                . "AND a2.dest = 'order' AND a2.ended_at IS NULL)", $chunk) as $r) {
                $out[(int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2])] = ['order_ref' => (string) $r[1], 'parcel_ref' => (string) $r[2]];
            }
        }
        // a Parcel2Go price share on an order's parcel, live when its bill stopped counting, and no live price share on that parcel since (the final
        // review of 7bbd8bd1, astra High 3: its undo took the parcel's real charge away; it is read again whatever its label day)
        foreach (array_chunk($ended['parcel2go'] ?? [], 100) as $chunk) {
            foreach (self::rows($db, 'SELECT DISTINCT a.channel_id, a.order_ref, a.parcel_ref FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id '
                . 'JOIN p2g_charge c ON c.invoice_id = a.invoice_id AND c.row_no = a.row_no AND c.kind = \'price\' WHERE a.invoice_id IN (' . self::marks($chunk) . ') '
                . "AND a.dest = 'order' AND a.parcel_ref IS NOT NULL AND (a.ended_at IS NULL OR a.ended_at >= i.ended_at) AND NOT EXISTS (SELECT 1 FROM carrier_allocation a2 "
                . "JOIN carrier_invoice i2 ON i2.id = a2.invoice_id AND i2.status = 'live' AND i2.carrier = 'parcel2go' JOIN p2g_charge c2 ON c2.invoice_id = a2.invoice_id "
                . "AND c2.row_no = a2.row_no AND c2.kind = 'price' WHERE a2.channel_id = a.channel_id AND a2.order_ref = a.order_ref AND a2.parcel_ref = a.parcel_ref "
                . "AND a2.dest = 'order' AND a2.ended_at IS NULL)", $chunk) as $r) {
                $out[(int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2])] = ['order_ref' => (string) $r[1], 'parcel_ref' => (string) $r[2]];
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    // ---- what the pages read -------------------------------------------------------------------------------------------------------------

    /**
     * The estimate of the days $from..$to (one shop, or all): parcels and pence of Part A, Part B, and both (pence).
     *
     * @param array<string, mixed> $ev evaluate()
     * @return array{parcels: int, pence: int, part_b: int, total: int}
     */
    public static function sum(array $ev, string $from, string $to, ?int $store): array
    {
        $out = ['parcels' => 0, 'pence' => 0, 'part_b' => 0, 'total' => 0];
        foreach ($ev['days'] as $ch => $ds) {
            if ($store !== null && $ch !== $store) {
                continue;
            }
            foreach ($ds as $d => $f) {
                if ($d < $from || $d > $to) {
                    continue;
                }
                foreach (['dpd', 'royal_mail'] as $c) {
                    $out['parcels'] += $f[$c][0] ?? 0;
                    $out['pence'] += $f[$c][1] ?? 0;
                }
                $out['part_b'] += $f['part_b'] ?? 0;
            }
        }
        $out['total'] = $out['pence'] + $out['part_b'];
        return $out;
    }

    /**
     * The estimate by day (one shop, or all), pence (Part A + Part B).
     *
     * @return array<string, int> day => pence
     */
    public static function byDay(array $ev, string $from, string $to, ?int $store): array
    {
        $out = [];
        foreach ($ev['days'] as $ch => $ds) {
            if ($store !== null && $ch !== $store) {
                continue;
            }
            foreach ($ds as $d => $f) {
                if ($d >= $from && $d <= $to) {
                    $out[$d] = ($out[$d] ?? 0) + ($f['dpd'][1] ?? 0) + ($f['royal_mail'][1] ?? 0) + ($f['part_b'] ?? 0);
                }
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * The status and rate of an order's parcels as evaluate() has them (DE10: one source; the order's page). Real parcels are not listed: their
     * bill is on the page.
     *
     * @return array<string, array<string, mixed>> lower-case parcel ref => its entry
     */
    public static function ofOrder(Db $db, int $channelId, string $ref): array
    {
        return ProfitDays::snapshot($db, static function (Db $db) use ($channelId, $ref): array {
            if (self::updating()) {
                return []; // the estimate unavailable on this request: none shown, never a failed page
            }
            $ev = self::evaluate($db);
            $prefix = $channelId . '|' . strtolower($ref) . '|';
            $out = [];
            foreach ($ev['parcels'] as $k => $p) {
                if (str_starts_with($k, $prefix)) {
                    $out[strtolower((string) $p['parcel_ref'])] = $p;
                }
            }
            return $out;
        });
    }

    /**
     * The cheap test of an order's page (DE10, M3): whether a parcel holds its BASE charge (two index reads): a live DPD line that is one
     * (dpdBaseSql), a live Royal Mail label price on it, or a Parcel2Go price share on it.
     */
    public static function hasBase(Db $db, int $channelId, string $ref, string $parcelRef, string $carrier): bool
    {
        if (in_array($carrier, self::GROUPS['dpd'], true) && $db->value("SELECT 1 FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' "
            . "WHERE l.channel_id = ? AND l.order_ref = ? AND l.parcel_ref = ? AND l.match_state = 'matched' AND " . self::dpdBaseSql('l', true) . ' LIMIT 1',
            [$channelId, $ref, $parcelRef]) !== null) {
            return true;
        }
        // (CW-1230 round 2: or, for a Royal Mail parcel, a label its order took by its reference: no parcel, the order's base charge; a website's order
        // never has one, so its answer is the one of before)
        return $db->value("SELECT 1 FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' LEFT JOIN p2g_charge c ON c.invoice_id = a.invoice_id "
            . "AND c.row_no = a.row_no WHERE a.channel_id = ? AND a.order_ref = ? AND (a.parcel_ref = ? OR (a.parcel_ref IS NULL AND ? = 'royal_mail')) AND a.dest = 'order' "
            . "AND a.ended_at IS NULL AND ((i.carrier = 'royal_mail' AND a.kind = 'label') OR (i.carrier = 'parcel2go' AND c.kind = 'price')) LIMIT 1",
            [$channelId, $ref, $parcelRef, $carrier]) !== null;
    }

    /**
     * The parcels whose estimate the bills ended before today's read scope (DE6; the Codex review of d10a2030, M8): Profit > Delivery not billed yet
     * lists them for 60 days with their reason, never in a sum. A bounded read (at most $limit per carrier, the newest first) of the candidates
     * labelled from 60 days back to the scope with no base charge on them; the reason: older than the age cap, or the bills past them (DPD;
     * Royal Mail: its label never charged, or no label in the report), or covered by a DPD line not on an order.
     *
     * @param array<string, mixed> $ev evaluate() of the page's snapshot
     * @return list<array<string, mixed>>
     */
    public static function exits(Db $db, array $ev, ?int $store, int $limit = 100): array
    {
        // the list the refresh published with this evaluation (one generation, DE18) when it is there; else read here (a shop's list is its part
        // of every shop's: the same reads per shop)
        if ($limit === 100 && is_string($ev['stamp'] ?? null) && DeliveryEstimateCache::known($db) === $ev['stamp']) {
            $kept = self::endedList($db, $ev, $store);
            if ($kept !== null) {
                return $kept;
            }
        }
        return self::exitsRead($db, $ev, $store, $limit);
    }

    /** @return list<array<string, mixed>> exits() read (the bounded reads, per carrier and shop of the scope) */
    private static function exitsRead(Db $db, array $ev, ?int $store, int $limit): array
    {
        $out = [];
        $from = self::addDays((string) $ev['today'], -60);
        foreach ($ev['scope'] as $k => $start) {
            [$c, $ch] = explode('|', $k);
            if (($store !== null && (int) $ch !== $store) || $start <= $from) {
                continue;
            }
            $words = $c === 'dpd' ? "('dpd', 'dpd_local')" : "('royal_mail')";
            $noBase = $c === 'dpd'
                ? "NOT EXISTS (SELECT 1 FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' WHERE l.channel_id = p.channel_id "
                    . "AND l.order_ref = p.order_ref AND l.parcel_ref = p.parcel_ref AND l.match_state = 'matched' AND " . self::dpdBaseSql('l', true) . ')'
                : "NOT EXISTS (SELECT 1 FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' WHERE a.channel_id = p.channel_id "
                    . "AND a.order_ref = p.order_ref AND a.parcel_ref = p.parcel_ref AND a.dest = 'order' AND a.ended_at IS NULL AND a.kind = 'label')";
            // a parcel paid through a live Parcel2Go price share is billed too: never listed as ended (the final review of 7bbd8bd1, astra Low 1)
            $noBase .= " AND NOT EXISTS (SELECT 1 FROM carrier_allocation g JOIN carrier_invoice gi ON gi.id = g.invoice_id AND gi.status = 'live' AND gi.carrier = 'parcel2go' "
                . "JOIN p2g_charge gc ON gc.invoice_id = g.invoice_id AND gc.row_no = g.row_no AND gc.kind = 'price' WHERE g.channel_id = p.channel_id "
                . "AND g.order_ref = p.order_ref AND g.parcel_ref = p.parcel_ref AND g.dest = 'order' AND g.ended_at IS NULL)";
            // newest first by the label time's index (by the shop's key it would read every parcel the shop ever had: the production-size timing)
            $found = [];
            foreach (self::rows($db, 'SELECT p.channel_id, p.order_ref, p.parcel_ref, p.tracking_no, p.label_at, o.day FROM sale_parcel p FORCE INDEX (ix_sale_parcel_label) '
                . "JOIN sale_order o ON o.channel_id = p.channel_id AND o.order_ref = p.order_ref WHERE p.label_at >= ? AND p.label_at < ? AND p.channel_id = ? "
                . "AND p.carrier IN {$words} AND p.removed_at IS NULL AND o.day IS NOT NULL AND p.parcel_ref LIKE 'odl:%' AND {$noBase} ORDER BY p.label_at DESC LIMIT " . max(1, $limit),
                [Clock::db(ReportRefresh::bounds($from)[0]), Clock::db(ReportRefresh::bounds($start)[0]), (int) $ch]) as $r) {
                $key = (int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2]);
                if (!isset($ev['parcels'][$key]) && !isset($ev['real'][$key])) {
                    $found[] = $r; // else classified by the evaluation (a re-opened parcel, a parcel of the reconciliation): its own status stands
                }
            }
            // a parcel whose tracking number holds a live Parcel2Go price booked to the shop (or to another paid order) within Parcel2Go's window: it is
            // billed by Parcel2Go, as the evaluation's covered_p2g, never "ended" (the re-check of e9ab77bd, astra Low 1)
            $tracking = array_values(array_unique(array_filter(array_map(static fn (array $r): string => strtoupper((string) ($r[3] ?? '')), $found), static fn (string $t): bool => $t !== '')));
            if ($tracking !== []) {
                $p2g = self::p2gShares($db, null, $tracking);
                $found = array_values(array_filter($found, static function (array $r) use ($p2g): bool {
                    $key = (int) $r[0] . '|' . strtolower((string) $r[1]) . '|' . strtolower((string) $r[2]);
                    $t = strtoupper((string) ($r[3] ?? ''));
                    return !isset($p2g['on'][$key]) && ($t === '' || !self::p2gElsewhere($p2g['covered'][$t] ?? [], $key, self::ukDayFast((string) $r[4])));
                }));
            }
            // their reasons' facts read at once (a label in a report; a charged DPD line on no order), as each was asked one by one
            $known = [];
            $tracking = array_values(array_unique(array_filter(array_map(static fn (array $r): string => (string) ($r[3] ?? ''), $found), static fn (string $t): bool => $t !== '')));
            foreach (array_chunk($tracking, 300) as $chunk) {
                foreach (self::rows($db, $c === 'royal_mail' ? 'SELECT DISTINCT tracking_no FROM carrier_label WHERE tracking_no IN (' . self::marks($chunk) . ')'
                    : "SELECT DISTINCT l.consignment FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' WHERE l.consignment IN ("
                    . self::marks($chunk) . ") AND l.match_state IN ('not_matched', 'ambiguous') AND COALESCE(JSON_EXTRACT(l.money, '$.Revenue'), 0) > 0", $chunk) as $x) {
                    $known[strtoupper((string) $x[0])] = true;
                }
            }
            foreach ($found as $r) {
                $L = self::ukDayFast((string) $r[4]);
                $reason = $L < (string) $ev['age_cap'] ? 'age_cap' : 'bills_past';
                $has = isset($known[strtoupper((string) ($r[3] ?? ''))]);
                if ($c === 'royal_mail' && $reason === 'bills_past') {
                    $reason = $has ? 'never_charged' : 'no_label';
                } elseif ($c === 'dpd' && $r[3] !== null && $has) {
                    $reason = 'covered_dpd';
                }
                $out[] = ['ch' => (int) $r[0], 'order_ref' => (string) $r[1], 'parcel_ref' => (string) $r[2], 'carrier' => $c, 'label_day' => $L, 'day' => (string) $r[5],
                    'status' => $reason === 'covered_dpd' ? 'covered_dpd' : 'ended', 'reason' => $reason === 'covered_dpd' ? null : $reason, 'rate' => null];
            }
        }
        usort($out, static fn (array $a, array $b): int => [$b['label_day'], $a['order_ref']] <=> [$a['label_day'], $b['order_ref']]);
        return $out;
    }

    // ---- the nightly note, the panel, the health alert --------------------------------------------------------------------------------------

    /**
     * The nightly note (DE9): one evaluate() and the real delivery figures per shop, day and carrier of the scope's days, in ONE snapshot,
     * written in ONE transaction (all rows of the night or none; a second note the same night is refused by its key). $beforeWrite: the tests'
     * hook (a note killed mid-write).
     *
     * @return array{rows: int, taken_day: string}
     */
    public static function note(Db $db, ?\Closure $beforeWrite = null): array
    {
        [$ev, $real] = ProfitDays::snapshot($db, static function (Db $db): array {
            $ev = self::evaluate($db);
            // the real figures of every paid week the note holds an estimate for (a parcel paid on the 1st and labelled on the 20th counts on the
            // 1st, as profit_day counts it): from the Monday of the earliest such day, never only from the label scope (the final review of
            // 7bbd8bd1, astra Medium)
            $from = $ev['scope'] === [] ? $ev['today'] : min($ev['scope']);
            foreach ($ev['days'] as $ds) {
                foreach (array_keys($ds) as $d) {
                    $from = min($from, (string) $d);
                }
            }
            $from = (new \DateTimeImmutable($from))->modify('monday this week')->format('Y-m-d');
            return [$ev, self::realFigures($db, $from)];
        });
        $taken = $ev['today'];
        $rows = [];
        foreach ($ev['days'] as $ch => $ds) {
            foreach ($ds as $d => $f) {
                foreach (['dpd', 'royal_mail'] as $c) {
                    $k = $ch . '|' . $d . '|' . $c;
                    $rows[$k] ??= ['real_on_orders' => 0, 'real_other' => 0, 'est_parcels' => 0, 'est_pence' => 0, 'part_b_pence' => 0];
                    $rows[$k]['est_parcels'] += $f[$c][0] ?? 0;
                    $rows[$k]['est_pence'] += $f[$c][1] ?? 0;
                    if ($c === 'royal_mail') {
                        $rows[$k]['part_b_pence'] += $f['part_b'] ?? 0;
                    }
                }
            }
        }
        foreach ($real as $k => $f) {
            $rows[$k] ??= ['real_on_orders' => 0, 'real_other' => 0, 'est_parcels' => 0, 'est_pence' => 0, 'part_b_pence' => 0];
            $rows[$k]['real_on_orders'] = $f['on_orders'];
            $rows[$k]['real_other'] = $f['other'];
        }
        $rows = array_filter($rows, static fn (array $r): bool => array_filter($r) !== []);
        ksort($rows, SORT_STRING);
        $now = Clock::db(self::now());
        $db->transaction(static function (Db $db) use ($rows, $ev, $taken, $now, $beforeWrite): void {
            $params = [];
            $n = 0;
            foreach ($rows as $k => $r) {
                [$ch, $d, $c] = explode('|', $k);
                $buckets = json_encode((object) ($ev['buckets'][(int) $ch] ?? []), JSON_THROW_ON_ERROR);
                array_push($params, $taken, (int) $ch, $d, $c, $r['real_on_orders'], $r['real_other'], $r['est_parcels'], $r['est_pence'], $r['part_b_pence'], $buckets, $now);
                $n++;
                if ($n === 200) {
                    self::insertNote($db, $params, $n);
                    if ($beforeWrite !== null) {
                        $beforeWrite();
                    }
                    $params = [];
                    $n = 0;
                }
            }
            if ($n > 0) {
                self::insertNote($db, $params, $n);
            }
            if ($beforeWrite !== null) {
                $beforeWrite();
            }
            // a night with nothing estimated and nothing billed still leaves its mark (health: "no note for 26 hours")
            $db->exec("INSERT INTO delivery_est_snapshot (taken_day, channel_id, day, carrier, buckets, taken_at) VALUES (?, 0, ?, 'dpd', '{}', ?)", [$taken, $taken, $now]);
        });
        return ['rows' => count($rows), 'taken_day' => $taken];
    }

    /** @param list<mixed> $params */
    private static function insertNote(Db $db, array $params, int $n): void
    {
        $db->exec('INSERT INTO delivery_est_snapshot (taken_day, channel_id, day, carrier, real_on_orders, real_other, est_parcels, est_pence, part_b_pence, buckets, taken_at) VALUES '
            . implode(', ', array_fill(0, $n, '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')), $params);
    }

    /**
     * The real delivery figures from $from per shop, day and carrier, as the profit days count them (DeliveryBills::dayFigures): the live bills
     * on the paid orders by the paid day, and on no order by their own day in their shop.
     *
     * @return array<string, array{on_orders: int, other: int}> "channel|day|carrier"
     */
    public static function realFigures(Db $db, string $from): array
    {
        $out = [];
        $add = static function (array $r, string $c, string $f) use (&$out): void {
            $k = (int) $r[0] . '|' . (string) $r[1] . '|' . $c;
            $out[$k] ??= ['on_orders' => 0, 'other' => 0];
            $out[$k][$f] += (int) $r[2];
        };
        // on the orders: read FROM the orders paid on the days (by their day's index), whatever their lines' or rows' own dates (a DPD collection dated
        // the Thursday before the first Monday, on an order paid that Monday, counts on that Monday: profit_day's own rule, DeliveryBills::dayFigures;
        // the re-check of e9ab77bd, astra Medium 13)
        foreach (self::rows($db, "SELECT o.channel_id, o.day, SUM(l.cost) FROM sale_order o FORCE INDEX (ix_sale_order_day) JOIN carrier_invoice_line l ON l.channel_id = o.channel_id "
            . "AND l.order_ref = o.order_ref AND l.match_state IN ('matched', 'collection') JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' AND i.carrier = 'dpd' "
            . 'WHERE o.day >= ? GROUP BY o.channel_id, o.day', [$from]) as $r) {
            $add($r, 'dpd', 'on_orders');
        }
        foreach (self::rows($db, "SELECT i.channel_id, l.line_date, SUM(l.cost) FROM carrier_invoice_line l JOIN carrier_invoice i ON i.id = l.invoice_id AND i.status = 'live' "
            . "AND i.carrier = 'dpd' WHERE l.match_state IN ('not_matched', 'ambiguous') AND l.line_date >= ? GROUP BY i.channel_id, l.line_date", [$from]) as $r) {
            $add($r, 'dpd', 'other');
        }
        foreach (self::rows($db, "SELECT o.channel_id, o.day, SUM(a.pence) FROM sale_order o FORCE INDEX (ix_sale_order_day) JOIN carrier_allocation a ON a.channel_id = o.channel_id "
            . "AND a.order_ref = o.order_ref AND a.dest = 'order' AND a.ended_at IS NULL JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' AND i.carrier = 'royal_mail' "
            . 'WHERE o.day >= ? GROUP BY o.channel_id, o.day', [$from]) as $r) {
            $add($r, 'royal_mail', 'on_orders');
        }
        foreach (self::rows($db, "SELECT a.channel_id, a.day, SUM(a.pence) FROM carrier_allocation a JOIN carrier_invoice i ON i.id = a.invoice_id AND i.status = 'live' "
            . "AND i.carrier = 'royal_mail' WHERE a.dest = 'shop' AND a.day >= ? AND a.ended_at IS NULL GROUP BY a.channel_id, a.day", [$from]) as $r) {
            $add($r, 'royal_mail', 'other');
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * "How close was it" (DE9), from CW's nightly notes: for each paid week (Monday to Sunday) whose estimate now is under SETTLED_BP of its
     * delivery cost, per shop and carrier, what the first night after the week expected in total (bills + estimate) and what the bills say now.
     *
     * @param array<string, mixed> $ev evaluate() of the page's snapshot
     * @return ?list<array{shop: int, carrier: string, week: string, night: string, expected: int, billed: int}> null: the notes' table missing or
     *   refused (the drill-down shows its figures and says the comparison is unavailable; health says so: the final review of 7bbd8bd1, astra Medium)
     */
    public static function panel(Db $db, array $ev, ?int $store, int $weeks = 8): ?array
    {
        $from = self::addDays($ev['today'], -7 * ($weeks + 1));
        $notes = [];
        try {
            $noteRows = self::rows($db, 'SELECT taken_day, channel_id, day, carrier, real_on_orders + real_other + est_pence + part_b_pence FROM delivery_est_snapshot '
                . 'WHERE channel_id > 0 AND day >= ?' . ($store === null ? '' : ' AND channel_id = ?') . ' ORDER BY taken_day', [$from, ...($store === null ? [] : [$store])]);
        } catch (\PDOException $e) {
            if (!in_array(Db::driverCode($e), [1142, 1146], true)) {
                throw $e;
            }
            self::logError('delivery estimate: the nightly notes could not be read (database error ' . Db::driverCode($e) . '): the comparison panel is unavailable');
            return null;
        }
        foreach ($noteRows as $r) {
            $week = (new \DateTimeImmutable((string) $r[2]))->modify('monday this week')->format('Y-m-d');
            $sunday = self::addDays($week, 6);
            if ((string) $r[0] <= $sunday) {
                continue; // a night inside the week: not the week's whole expectation yet
            }
            $k = (int) $r[1] . '|' . (string) $r[3] . '|' . $week;
            if (isset($notes[$k]) && $notes[$k]['night'] !== (string) $r[0]) {
                continue; // the first night after the week only
            }
            $notes[$k] ??= ['night' => (string) $r[0], 'expected' => 0];
            $notes[$k]['expected'] += (int) $r[4];
        }
        if ($notes === []) {
            return [];
        }
        $real = self::realFigures($db, $from);
        $billed = [];
        foreach ($real as $k => $f) {
            [$ch, $d, $c] = explode('|', $k);
            $week = (new \DateTimeImmutable($d))->modify('monday this week')->format('Y-m-d');
            $billed[$ch . '|' . $c . '|' . $week] = ($billed[$ch . '|' . $c . '|' . $week] ?? 0) + $f['on_orders'] + $f['other'];
        }
        $est = [];
        foreach ($ev['days'] as $ch => $ds) {
            foreach ($ds as $d => $f) {
                $week = (new \DateTimeImmutable((string) $d))->modify('monday this week')->format('Y-m-d');
                foreach (['dpd', 'royal_mail'] as $c) {
                    $est[$ch . '|' . $c . '|' . $week] = ($est[$ch . '|' . $c . '|' . $week] ?? 0) + ($f[$c][1] ?? 0) + ($c === 'royal_mail' ? ($f['part_b'] ?? 0) : 0);
                }
            }
        }
        $out = [];
        foreach ($notes as $k => $n) {
            $b = $billed[$k] ?? 0;
            if ($b <= 0 || ($est[$k] ?? 0) * 10000 >= $b * self::SETTLED_BP) {
                continue;
            }
            [$ch, $c, $week] = explode('|', $k);
            $out[] = ['shop' => (int) $ch, 'carrier' => $c, 'week' => $week, 'night' => $n['night'], 'expected' => $n['expected'], 'billed' => $b];
        }
        usort($out, static fn (array $a, array $b): int => [$b['week'], $a['shop'], $a['carrier']] <=> [$a['week'], $b['shop'], $b['carrier']]);
        return $out;
    }

    /**
     * The health alert (DE11), cheap (no evaluation): while the estimate is on (or in preview), a missing bill week per account (from
     * carrier_invoice alone), no nightly note for 26 hours, the last note's listed parcels (billed not on its order, its bill replaced or undone)
     * above delivery.est_alert_listed, the unread account's parcels older than 90 days.
     *
     * @return list<array{key: string, kind: string, detail: string, data: array<string, int|string|null>}>
     */
    public static function health(Db $db, \DateTimeImmutable $now): array
    {
        // the mode first: off, nothing to say; on or preview with the notes' table missing: said (the final review of 7bbd8bd1, astra Medium: it
        // was silence), the other checks as ever
        $set = self::settings($db);
        if ($set['delivery.est_mode'] === 'off') {
            return [];
        }
        $out = [];
        $hasNotes = $db->value("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'delivery_est_snapshot'") !== null;
        if (!$hasNotes) {
            $out[] = ['key' => 'est_note_missing', 'kind' => 'est_note_missing', 'detail' => 'Delivery not billed yet: the nightly notes\' table (delivery_est_snapshot, migration '
                . '0087) is missing while the estimate is on: no note is written and the drill-down\'s comparison is unavailable', 'data' => ['last' => null]];
        }
        $today = ReportRefresh::ukDay(Clock::db($now));
        foreach ($db->all("SELECT a.id, a.carrier, a.account_no FROM carrier_account a WHERE a.carrier IN ('dpd', 'royal_mail') AND a.state = 'active' ORDER BY a.id") as $a) {
            $c = self::chain(array_map('strval', $db->column("SELECT period_to FROM carrier_invoice WHERE carrier = ? AND account = ? AND status = 'live' AND period_to >= ? "
                . 'ORDER BY period_to', [$a['carrier'], $a['account_no'], self::addDays($today, -((int) $set['delivery.est_max_days'] + 30))])), (int) $set['delivery.est_bill_gap_days']);
            if ($c['gap_after'] !== null) {
                $out[] = ['key' => 'est_bill_missing:' . $a['carrier'] . ':' . $a['account_no'], 'kind' => 'est_bill_missing',
                    'detail' => sprintf('%s %s: no bill between %s and %s (a week\'s bill is missing): the estimates of those days stay until it is loaded',
                        $a['carrier'] === 'dpd' ? 'DPD' : 'Royal Mail', $a['account_no'], $c['gap_after'], $c['gap_next']),
                    'data' => ['account' => (string) $a['account_no'], 'after' => $c['gap_after'], 'next' => $c['gap_next']]];
            }
        }
        // the refresh (DE17 4, DE18): its last run (rows written or kept) more than 15 minutes ago, never, or at a time still to come (a clock
        // stepped back: the ONE clock is UTC): late (the pages then work the estimate out themselves, a page at a time). The kept rows' table
        // missing while the estimate is on: said (a schema the release does not expect: the pages work it out every time, nothing kept)
        $kept = DeliveryEstimateCache::state($db);
        if ($kept === null || !DeliveryEstimateCache::hasRevision($db)) {
            $out[] = ['key' => 'est_cache_missing', 'kind' => 'est_cache_missing', 'detail' => 'Delivery estimate: its kept rows\' table (delivery_est_cache) or its revision\'s '
                . 'row (delivery_est_revision, migration 0087) is missing or not readable by the app login while the estimate is on: the pages are drawn without '
                . 'the estimate ("updating") and the refresh fails',
                'data' => ['cache' => $kept === null ? 'missing' : 'there']];
        }
        if ($kept !== null) {
            $age = $kept['refreshed_at'] === null ? null : $now->getTimestamp() - Clock::fromDb($kept['refreshed_at'])->getTimestamp();
            if ($age === null || $age < 0 || $age > DeliveryEstimateCache::VALID_SECONDS) {
                $out[] = ['key' => 'est_refresh_late', 'kind' => 'est_refresh_late', 'detail' => sprintf('Delivery estimate refresh late: its last run %s (bin/delivery_estimates.php '
                    . '--refresh, every minute); the pages work the estimate out themselves meanwhile', $kept['refreshed_at'] === null ? 'never'
                    : 'at ' . Clock::fromDb($kept['refreshed_at'])->setTimezone(new \DateTimeZone('Europe/London'))->format('j M H:i') . ' (UK)'
                    . ($age < 0 ? ', a time still to come (the clock stepped back)' : '')),
                    'data' => ['last' => $kept['refreshed_at']]];
            }
        }
        $last = $hasNotes ? $db->one('SELECT MAX(taken_at) AS at, MAX(taken_day) AS d FROM delivery_est_snapshot') : ['at' => 'skip', 'd' => null];
        if ($last !== null && $last['at'] === 'skip') {
            // said above
        } elseif ($last === null || $last['at'] === null || $now->getTimestamp() - Clock::fromDb((string) $last['at'])->getTimestamp() > 26 * 3600) {
            $out[] = ['key' => 'est_note_missing', 'kind' => 'est_note_missing', 'detail' => 'Delivery not billed yet: no nightly note for 26 hours (bin/delivery_estimates.php --snapshot)',
                'data' => ['last' => $last['at'] ?? null]];
        } else {
            // the night's buckets are the same on every row of a shop: one per shop, summed over the shops (the Codex review of d10a2030, M9)
            $perShop = [];
            foreach ($db->all('SELECT channel_id, CAST(buckets AS CHAR) AS buckets FROM delivery_est_snapshot WHERE taken_day = ? AND channel_id > 0', [(string) $last['d']]) as $r) {
                $perShop[(int) $r['channel_id']] = json_decode((string) $r['buckets'], true);
            }
            $listed = 0;
            $old = 0;
            foreach ($perShop as $b) {
                $listed += (int) (($b['covered_p2g'] ?? 0) + ($b['covered_dpd'] ?? 0) + ($b['covered_elsewhere'] ?? 0) + ($b['covered_excess'] ?? 0)
                    + ($b['estimated_replaced'] ?? 0));
                $old += (int) ($b['unread_over_90'] ?? 0);
            }
            if ($listed > (int) $set['delivery.est_alert_listed']) {
                $out[] = ['key' => 'est_listed', 'kind' => 'est_listed', 'detail' => sprintf('Delivery not billed yet: %d parcels billed not on their order or with their bill '
                    . 'replaced or undone (more than %d): look at Profit > Delivery not billed yet', $listed, (int) $set['delivery.est_alert_listed']),
                    'data' => ['parcels' => $listed, 'limit' => (int) $set['delivery.est_alert_listed']]];
            }
            if ($old > 0) {
                $out[] = ['key' => 'est_unread_old', 'kind' => 'est_unread_old', 'detail' => sprintf('Delivery not billed yet: %d parcels of an account with no bills in CW are '
                    . 'more than 90 days old (load its bills)', $old), 'data' => ['parcels' => $old]];
            }
        }
        return $out;
    }

    // ---- small helpers -------------------------------------------------------------------------------------------------------------------

    /** Whether a Royal Mail parcel estimated has its bill in but waits for the report (its possible days' rows waiting). */
    private static function waitingFor(array $p, array $waitDays, array $labelById, array $acc): bool
    {
        $l = $p['label'] === null ? null : ($labelById[$p['label']] ?? null);
        $daysOf = $l !== null ? [$l[2]] : array_map(static fn (int $i): string => self::addDays((string) $p['label_day'], $i), range(0, self::NO_LABEL_DAYS));
        foreach ($daysOf as $d) {
            foreach ($l !== null ? [$l[0]] : $p['accounts'] as $id) {
                if (isset($waitDays[($acc[$id]['no'] ?? '') . '|' . ($p['product'] ?? '') . '|' . $d])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a Parcel2Go price for this tracking number is booked somewhere else than this parcel (labelled on $labelDay), within Parcel2Go's own
     * matching window from that price's day (Parcel2Go::WINDOW_BEFORE / WINDOW_AFTER): a tracking number used again months later covers no new
     * parcel (the re-check of e9ab77bd, astra High: Vape Big's 120-day read).
     *
     * @param list<array{0: ?string, 1: string}> $targets
     */
    private static function p2gElsewhere(array $targets, string $key, string $labelDay): bool
    {
        foreach ($targets as [$t, $day]) {
            $gap = DeliveryBills::daysBetween($day, $labelDay);
            if ($t !== $key && $gap >= -Parcel2Go::WINDOW_BEFORE && $gap <= Parcel2Go::WINDOW_AFTER) {
                return true;
            }
        }
        return false;
    }

    /** @return list<int> the active accounts of the carrier serving the shop on the day (DE5: carrier_account_party.from_day, the shop in CW then) */
    private static function servedBy(array $serve, string $carrier, int $ch, string $day): array
    {
        $out = [];
        foreach ($serve[$carrier][$ch] ?? [] as [$id, $from, $chFrom]) {
            if ($from <= $day && ($chFrom === null || $day >= $chFrom)) {
                $out[$id] = $id;
            }
        }
        ksort($out);
        return array_values($out);
    }

    /** The earliest billed-through day of these accounts; null when any of them has no bill in its chain. */
    private static function minThrough(array $acc, array $ids): ?string
    {
        $out = null;
        foreach ($ids as $id) {
            $t = $acc[$id]['through'] ?? null;
            if ($t === null) {
                return null;
            }
            $out = $out === null ? $t : min($out, $t);
        }
        return $out;
    }

    /**
     * Whether a day misses a report at one of these accounts (DE6): a day from the account's first report on and after its main shop's CW start
     * ($repFrom, step 1 of work()) that no report covers. A day before either was never in a report (the production timing of 94d9e0b).
     *
     * @param array<string, true> $cover
     * @param array<int, string> $repFrom
     * @param list<int> $ids
     */
    private static function missing(array $cover, array $repFrom, array $ids, string $day): bool
    {
        foreach ($ids as $id) {
            if (isset($repFrom[$id]) && $day >= $repFrom[$id] && !isset($cover[$id . '|' . $day])) {
                return true;
            }
        }
        return $ids === [];
    }

    /** Whether a Royal Mail service day still has charges to come: the account's bills have not reached it + the close days (DE8). */
    private static function open(?string $through, string $day, int $closeDays): bool
    {
        return $through === null || $through < self::addDays($day, $closeDays);
    }

    /** @param array<string, string> $scope @return ?string the earliest scope day of a carrier */
    private static function minOf(array $scope, string $carrier): ?string
    {
        $days = array_values(array_filter($scope, static fn (string $s, string $k): bool => str_starts_with($k, $carrier . '|'), ARRAY_FILTER_USE_BOTH));
        return $days === [] ? null : min($days);
    }

    public static function addDays(string $day, int $n): string
    {
        return gmdate('Y-m-d', (int) strtotime($day . ' 00:00:00 UTC') + $n * 86400);
    }

    /** The UK day of a UTC time (ReportRefresh::ukDay, kept per hour: the read holds thousands). */
    public static function ukDayFast(string $utc): string
    {
        $h = substr($utc, 0, 13);
        return self::$ukDays[$h] ??= ReportRefresh::ukDay($h . ':00:00');
    }

    /** @param list<mixed> $a */
    private static function marks(array $a): string
    {
        return implode(', ', array_fill(0, max(1, count($a)), '?'));
    }

    /**
     * A read as plain numbered rows (the big reads: no column names kept per row).
     *
     * @param list<mixed> $params
     * @return list<list<mixed>>
     */
    private static function rows(Db $db, string $sql, array $params): array
    {
        $st = $db->pdo()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(\PDO::FETCH_NUM);
    }

    /**
     * A big read row by row (the production timing of 94d9e0b): the rows are never all PHP arrays at once; the caller keeps what it needs of
     * each. Buffered as every read (another statement may run while it is read); the statement closed when the loop ends or is left.
     *
     * @param list<mixed> $params
     * @return \Generator<int, list<mixed>>
     */
    private static function each(Db $db, string $sql, array $params): \Generator
    {
        $st = $db->pdo()->prepare($sql);
        $st->execute($params);
        try {
            while (($r = $st->fetch(\PDO::FETCH_NUM)) !== false) {
                yield $r;
            }
        } finally {
            $st->closeCursor();
        }
    }
}
