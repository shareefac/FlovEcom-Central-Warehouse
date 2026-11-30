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
 *       every 5 minutes (cron, DE17): the evaluation and its 60-day ended list worked out in ONE read-only snapshot and kept in delivery_est_cache
 *       (one statement; one at a time with the pages), unless the kept ones are of the same bills, reports and settings and under 4 minutes old;
 *       nothing else is written; off: nothing. Prints what it did, the time and the peak memory.
 *
 * Exit codes: 0 done · 1 a problem (the note refused, health alerts) · 2 usage · 3 cannot run · 4 another run holds the job's lock.
 */

use CW\Ops\Cli;
use CW\Profit\DeliveryEstimates;
use CW\Profit\ProfitDays;

require dirname(__DIR__) . '/vendor/autoload.php';

exit(Cli::main('delivery_estimates', ['show', 'time', 'snapshot', 'refresh', 'from:', 'to:', 'store:', 'backlog:'],
    'usage: php bin/delivery_estimates.php --show [--from=YYYY-MM-DD --to=YYYY-MM-DD] [--store=<code>] | --time [--backlog=N] | --snapshot | --refresh',
    static function (Cli $cli, array $opts): int {
        $what = array_values(array_intersect(['show', 'time', 'snapshot', 'refresh'], array_keys($opts)));
        if (count($what) !== 1) {
            $cli->error('say one of --show, --time, --snapshot, --refresh');
            return Cli::USAGE;
        }
        if ($what[0] === 'refresh') {
            $r = DeliveryEstimates::refresh($cli->db);
            $cli->log(sprintf('refresh: %s, %.3f s, %d bytes kept, peak memory %.1f MB', $r['done'], $r['seconds'], $r['bytes'], memory_get_peak_usage(true) / 1048576));
            return Cli::OK;
        }
        $day = static fn (string $k, string $default): string => isset($opts[$k]) && is_string($opts[$k]) && preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $opts[$k]) === 1
            ? $opts[$k] : $default;
        if ($what[0] === 'snapshot') {
            try {
                $r = DeliveryEstimates::note($cli->db);
            } catch (\PDOException $e) {
                $cli->error('the note was not written (one a night; a second is refused): database error ' . (\CW\Db::driverCode($e) ?? 'unknown'));
                return Cli::PROBLEM;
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
        foreach ($ev['buckets'] as $ch => $b) {
            if ($store === null || $ch === $store) {
                $cli->log('  shop ' . $ch . ': ' . json_encode($b, JSON_THROW_ON_ERROR));
            }
        }
        $cli->log(sprintf('  %d candidates, %.3f s', $ev['candidates'], $ev['seconds']));
        return Cli::OK;
    }, true, true));
