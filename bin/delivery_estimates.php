<?php

declare(strict_types=1);

/**
 * Delivery not billed yet (estimated): CW-1197, docs/decisions.md DE1-DE17. Read only unless --snapshot or --refresh.
 *
 *   php bin/delivery_estimates.php --show [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--store=<shop code>]
 *       what the profit pages show (or would show once on: any mode) for the days and shop: the estimate's total and its parts, per day and
 *       carrier, the prices in use, each account's bills loaded, the buckets. Aggregates only (no order, no tracking number).
 *   php bin/delivery_estimates.php --time [--backlog=N]
 *       ONE evaluation in one consistent snapshot, timed, with the peak memory (the go-live gate, PLAN 6.4); --backlog=N imitates bills N days
 *       late (the close days raised by N in this run only: no setting is written).
 *   php bin/delivery_estimates.php --snapshot
 *       the nightly note (delivery_est_snapshot: one transaction; a second the same night is refused), then health().
 *   php bin/delivery_estimates.php --refresh
 *       every minute (cron, DE17, DE18): off: nothing (the mode read before any lock). Kept at once (a few hundredths of a second) when the kept
 *       evaluation and its ended list are of ONE generation, of the same must-match revision and UK day, and under 5 minutes old; else, under the
 *       estimate's lock, both worked out in ONE read-only snapshot opened after the lock and kept in delivery_est_cache (one statement). Its own
 *       job lock (delivery_estimates_refresh): never in the way of the nightly note's (delivery_estimates). Prints what it did, the time and the
 *       peak memory.
 *
 * --show reads a kept evaluation when it may be used and never writes one (read only); --time always works one out here and keeps nothing.
 *
 * Exit codes: 0 done · 1 a problem (the note refused, health alerts) · 2 usage · 3 cannot run · 4 another run holds the job's lock.
 */

use CW\Ops\Cli;
use CW\Profit\DeliveryEstimateCache;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;

require dirname(__DIR__) . '/vendor/autoload.php';

// the refresh (every minute) and the nightly note keep DISTINCT job locks (DE18; the Codex review of 7ef6aadd: at 03:50 the refresh held the
// note's lock and the note was skipped); --show and --time are read only and take none
$refresh = in_array('--refresh', array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1), true);

exit(Cli::main($refresh ? 'delivery_estimates_refresh' : 'delivery_estimates', ['show', 'time', 'snapshot', 'refresh', 'from:', 'to:', 'store:', 'backlog:'],
    'usage: php bin/delivery_estimates.php --show [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--store=<code>] | --time [--backlog=N] | --snapshot | --refresh',
    static function (Cli $cli, array $opts): int {
        $what = array_values(array_intersect(['show', 'time', 'snapshot', 'refresh'], array_keys($opts)));
        if (count($what) !== 1) {
            $cli->error('say one of --show, --time, --snapshot, --refresh');
            return Cli::USAGE;
        }
        if ($what[0] === 'refresh') {
            // the mode first, before any lock (off: nothing at all)
            $mode = DeliveryEstimates::mode($cli->db);
            if ($mode === 'off') {
                $cli->log('refresh: off');
                return Cli::OK;
            }
            if (!$cli->tryLock()) {
                $cli->log('skipped: another run of this job holds its lock');
                return Cli::OK;
            }
            $r = DeliveryEstimates::refresh($cli->db, $mode);
            if ($r['done'] === 'failed') {
                // its tables missing or refused: a non-zero exit (cron mails it) and health says so (est_cache_missing / est_refresh_late)
                $cli->error('refresh: FAILED (' . ($r['error'] ?? 'unknown') . ')');
                return Cli::PROBLEM;
            }
            $cli->log(sprintf('refresh: %s, %.3f s, %d bytes kept, peak memory %.1f MB', $r['done'], $r['seconds'], $r['bytes'], memory_get_peak_usage(true) / 1048576));
            return Cli::OK;
        }
        $day = static fn (string $k, string $default): string => isset($opts[$k]) && is_string($opts[$k]) && preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $opts[$k]) === 1
            ? $opts[$k] : $default;
        if ($what[0] === 'snapshot') {
            if (!$cli->tryLock()) {
                $cli->log('skipped: another run of this job holds its lock');
                return Cli::OK;
            }
            // the note waits for the estimate another run is working out (the refresh holds the lock 2-3 s): 60 s a try, tried again for up to 10
            // minutes (the tester's check of R8, point 2); only then, or when the estimate's tables are missing or refused, it fails loudly
            DeliveryEstimateCache::$lockWait = 60;
            $until = microtime(true) + 600;
            for ($try = 1; ; $try++) {
                DeliveryEstimates::markUpdating(false);
                try {
                    $r = DeliveryEstimates::note($cli->db);
                    break;
                } catch (\PDOException $e) {
                    $cli->error('the note was not written (one a night; a second is refused): database error ' . (\CW\Db::driverCode($e) ?? 'unknown'));
                    return Cli::PROBLEM;
                } catch (\RuntimeException $e) {
                    if (!DeliveryEstimates::updating() || DeliveryEstimates::lastUnavailable() !== null || microtime(true) >= $until) {
                        $cli->error('the note was not written: ' . (DeliveryEstimates::lastUnavailable() ?? (DeliveryEstimates::updating()
                            ? "the delivery estimate could not be worked out in 10 minutes ({$try} tries: its lock busy)" : $e->getMessage())));
                        foreach (DeliveryEstimates::health($cli->db, \CW\Clock::now()) as $p) {
                            $cli->log(strtoupper($p['kind']) . ': ' . $p['detail']);
                        }
                        return Cli::CANNOT_RUN;
                    }
                    $cli->log("note: the delivery estimate is being worked out by another run (try {$try}): trying again");
                    sleep(5);
                }
            }
            $cli->log("note of {$r['taken_day']}: {$r['rows']} rows (shop, day, carrier)");
            $problems = DeliveryEstimates::health($cli->db, \CW\Clock::now());
            foreach ($problems as $p) {
                $cli->log(strtoupper($p['kind']) . ': ' . $p['detail']);
            }
            return $problems === [] ? Cli::OK : Cli::PROBLEM;
        }
        if ($what[0] === 'time') {
            $backlog = Cli::intOpt($opts, 'backlog', 0, 0, 60);
            // always worked out here, in its own snapshot, and kept nowhere (a simulated backlog never reaches the shared rows: the Codex review
            // of 7ef6aadd, Low)
            DeliveryEstimateCache::$enabled = false;
            $t = microtime(true);
            $before = DeliveryEstimates::$evaluations;
            $ev = ProfitDays::snapshot($cli->db, static function () use ($cli, $backlog): array {
                if ($backlog > 0) {
                    // the close days raised in THIS read only (the transaction is read only: nothing is written): bills $backlog days late
                    DeliveryEstimates::$backlogDays = $backlog;
                }
                try {
                    return DeliveryEstimates::evaluate($cli->db);
                } finally {
                    DeliveryEstimates::$backlogDays = 0;
                }
            });
            $cli->log(sprintf('evaluations %d, candidates %d, %.3f s (evaluate %.3f s), peak memory %.1f MB, backlog %d days', DeliveryEstimates::$evaluations - $before,
                $ev['candidates'], microtime(true) - $t, $ev['seconds'], memory_get_peak_usage(true) / 1048576, $backlog));
            return Cli::OK;
        }
        $today = DeliveryEstimates::today();
        $from = $day('from', substr($today, 0, 8) . '01');
        $to = $day('to', $today);
        $store = null;
        if (isset($opts['store']) && is_string($opts['store'])) {
            $store = $cli->db->value('SELECT id FROM channel WHERE code = ?', [$opts['store']]);
            if ($store === null) {
                $cli->error('no such shop');
                return Cli::USAGE;
            }
            $store = (int) $store;
        }
        // read only: a kept evaluation when it may be used, else worked out here; never a lock, never a write (the Codex review of 7ef6aadd, Low)
        DeliveryEstimateCache::$readOnly = true;
        $ev = ProfitDays::snapshot($cli->db, static fn (): array => DeliveryEstimates::evaluate($cli->db));
        $sum = DeliveryEstimates::sum($ev, $from, $to, $store);
        $cli->log(sprintf('mode %s; %s to %s%s: estimate %d pence = %d parcels %d pence + labels priced still to be charged %d pence', DeliveryEstimates::mode($cli->db), $from, $to,
            $store === null ? '' : ' shop ' . $store, $sum['total'], $sum['parcels'], $sum['pence'], $sum['part_b']));
        foreach ($ev['days'] as $ch => $ds) {
            foreach ($ds as $d => $f) {
                if (($store === null || $ch === $store) && $d >= $from && $d <= $to) {
                    $cli->log(sprintf('  shop %d %s: dpd %d / %d p, royal mail %d / %d p, part B %d p', $ch, $d, $f['dpd'][0] ?? 0, $f['dpd'][1] ?? 0, $f['royal_mail'][0] ?? 0,
                        $f['royal_mail'][1] ?? 0, $f['part_b'] ?? 0));
                }
            }
        }
        foreach ($ev['rates'] as $k => $r) {
            $cli->log(sprintf('  rate %s: %d p (%s, %d parcels)', $k, $r['pence'], $r['basis'], $r['parcels']));
        }
        foreach ($ev['accounts'] as $a) {
            if ($a['state'] === 'active') {
                $cli->log(sprintf('  %s %s: billed through %s%s', $a['carrier'], $a['no'], $a['through'] ?? 'none', $a['gap_after'] === null ? '' : " (gap after {$a['gap_after']}, next {$a['gap_next']})"));
            }
        }
        // the unread accounts (Q3) as set, and whether each is USED (its shop and its rate account found; Fable M4: a setting silently ignored)
        $used = [];
        foreach ($ev['unread'] as $u) {
            $used[$u['carrier'] . ':' . $u['shop']] = $u;
        }
        foreach (DeliveryEstimates::unread((string) DeliveryEstimates::settings($cli->db)['delivery.est_unread']) as $u) {
            $x = $used[$u['carrier'] . ':' . $u['shop']] ?? null;
            $cli->log($x === null ? sprintf('  unread %s:%s:%s from %s: NOT USED (no such shop, no active %s account %s, or its first day still to come)', $u['carrier'], $u['shop'],
                $u['account'], $u['from'], $u['carrier'], $u['account'])
                : sprintf('  unread %s:%s:%s from %s: used (shop %d, rate account %d, read from %s)', $u['carrier'], $u['shop'], $u['account'], $u['from'], $x['ch'], $x['rate_acct'], $x['start']));
        }
        foreach ($ev['buckets'] as $ch => $b) {
            if ($store === null || $ch === $store) {
                $cli->log('  shop ' . $ch . ': ' . json_encode($b, JSON_THROW_ON_ERROR));
            }
        }
        $cli->log(sprintf('  %d candidates, %.3f s', $ev['candidates'], $ev['seconds']));
        return Cli::OK;
    }, false, true));
