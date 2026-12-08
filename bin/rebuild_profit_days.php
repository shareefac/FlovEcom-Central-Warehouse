<?php

declare(strict_types=1);

/**
 * The Profit screens' day summaries worked out again from the stored orders and lines (profit step 1; docs/decisions.md PR22;
 * CW\Profit\ProfitDays::rebuild): a safety net after a batch, and nightly for the last days. Each store and day in a transaction of its own.
 *
 *   php bin/rebuild_profit_days.php [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--days=N] [--channel=<store code>] [--check | --apply]
 *
 *   --days   the last N UK days up to today (default 3) when --from / --to are not given
 *   --check  (also without --apply) compare only: every figure of a day or an item whose kept summary differs from what its orders add up
 *            to, printed with both values; nothing written (the go-live check; the final review of 6d59eda, c-LOW4 / a-M8, PR104)
 *   --apply  write: each day's summaries replaced by what its orders add up to (cron, nightly)
 *   --part-refunded  (OV18, 0097) owner_day_fact.part_refunded ALONE (the release's backfill): see partRefunded() below
 *   --owner-facts  (CW-1198, 0088, docs/decisions.md OV17) the Dashboard's daily facts ALONE (Profit\OwnerDayFacts), each store-day under the
 *            facts' own lock (owner_day_lock) in a transaction of its own; the range from --days / --from / --to, by default from the first day
 *            the facts hold anything (a paid day, or a follow-up's label day) to today. Without --apply a dry run; --check prints what differs
 *            and fails when a day does. With --apply over the whole history (every store, none failed) it marks the facts whole (profit_job
 *            'owner_day_fact'): the go-live's backfill. --unmark [--wait=<s>]: no longer whole (the undo, the apply), under the job's own lock (a
 *            running backfill finishes first; never with --channel: the mark is one for every shop). profit_day is never touched here.
 *
 * The check takes no lock (it reads each store-day in one consistent snapshot), so it always compares; --apply takes the job's lock and, when
 * another run holds it, does nothing and says so (exit 4; the Codex check of c48683e).
 *
 * One store-day that cannot be read or rebuilt (its summary row held elsewhere longer than ProfitDays::REBUILD_LOCK_WAIT_SEC, any error) is
 * named and the next goes on; the run then ends with exit 1 (the second final review of 3c31d94; docs/decisions.md PR132).
 *
 * Exit codes: 0 done (the check: no day differs) · 1 the check found a day that differs, or a store-day failed (named) · 2 usage · 3 cannot
 * run · 4 --apply not run: another run holds the job's lock.
 */

use CW\Ops\Cli;
use CW\Profit\OwnerDayFacts;
use CW\Profit\ProfitDays;
use CW\Reports\ReportRefresh;

require dirname(__DIR__) . '/vendor/autoload.php';

exit(Cli::main('rebuild_profit_days', ['from:', 'to:', 'days:', 'channel:', 'check', 'apply', 'owner-facts', 'unmark', 'wait:', 'part-refunded', 'restart', 'max-days:'],
    'usage: php bin/rebuild_profit_days.php [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--days=N] [--channel=<store code>] [--check | --apply] [--owner-facts [--unmark [--wait=<seconds>]]]'
        . ' | --part-refunded [--apply [--restart] | --check | --unmark [--wait=<seconds>]] [--max-days=N]',
    static function (Cli $cli, array $opts): int {
        $today = ReportRefresh::ukDay(\CW\Clock::db(\CW\Clock::now()));
        if (array_key_exists('part-refunded', $opts)) {
            if (array_key_exists('owner-facts', $opts)) {
                throw new InvalidArgumentException('--part-refunded and --owner-facts are two jobs: give one of them');
            }
            return partRefunded($cli, $opts, $today);
        }
        if (array_key_exists('restart', $opts) || isset($opts['max-days'])) {
            throw new InvalidArgumentException('--restart and --max-days are --part-refunded options');
        }
        if (array_key_exists('owner-facts', $opts)) {
            return ownerFacts($cli, $opts, $today);
        }
        if (array_key_exists('unmark', $opts) || isset($opts['wait'])) {
            throw new InvalidArgumentException('--unmark (and its --wait) is an --owner-facts option');
        }
        $n = Cli::intOpt($opts, 'days', 3, 1, 3660);
        $from = $opts['from'] ?? (new DateTimeImmutable($today))->modify('-' . ($n - 1) . ' days')->format('Y-m-d');
        $to = $opts['to'] ?? $today;
        foreach (['from' => $from, 'to' => $to] as $k => $v) {
            if (!is_string($v) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) !== 1) {
                throw new InvalidArgumentException("--{$k} must be a day, YYYY-MM-DD");
            }
        }
        if ($from > $to) {
            throw new InvalidArgumentException('--from must not be after --to');
        }
        $channels = is_string($opts['channel'] ?? null)
            ? $cli->db->column('SELECT id FROM channel WHERE code = ?', [$opts['channel']])
            : $cli->db->column('SELECT id FROM channel ORDER BY id');
        if ($channels === []) {
            throw new InvalidArgumentException('no such store');
        }
        $apply = array_key_exists('apply', $opts);
        if ($apply && array_key_exists('check', $opts)) {
            throw new InvalidArgumentException('--check compares only and --apply writes: give one of them');
        }
        if ($apply && !$cli->tryLock()) {
            $cli->error('not run: another run of this job holds its lock; nothing written');
            return Cli::BUSY;
        }
        if ($apply) {
            // A store-day's row held elsewhere is waited for a few seconds, then named and left (the next day goes on).
            $cli->db->exec('SET SESSION innodb_lock_wait_timeout = ' . ProfitDays::REBUILD_LOCK_WAIT_SEC);
        }
        $days = 0;
        $differ = 0;
        $failed = 0;
        for ($d = $from; $d <= $to; $d = ReportRefresh::nextDay($d)) {
            foreach ($channels as $ch) {
                try {
                    if ($apply) {
                        ProfitDays::rebuild($cli->db, (int) $ch, $d);
                        continue;
                    }
                    $diff = ProfitDays::differences($cli->db, (int) $ch, $d);
                } catch (Throwable $e) {
                    $failed++;
                    $cli->error("{$d} store {$ch} not " . ($apply ? 'rebuilt' : 'checked') . ': ' . Cli::describe($e) . ' (the next goes on; run it again for that day)');
                    continue;
                }
                if ($diff !== []) {
                    $differ++;
                    foreach (array_slice($diff, 0, 50) as $line) {
                        $cli->log("{$d} store {$ch} {$line}");
                    }
                    if (count($diff) > 50) {
                        $cli->log("{$d} store {$ch}: " . (count($diff) - 50) . ' more differences');
                    }
                }
            }
            $days++;
        }
        if ($apply) {
            $cli->log("rebuilt {$days} days for " . count($channels) . ' stores' . ($failed > 0 ? "; {$failed} store-days failed (named above)" : ''));
            return $failed > 0 ? Cli::PROBLEM : Cli::OK;
        }
        $cli->log("checked {$days} days for " . count($channels) . " stores: {$differ} store-days differ (nothing written" . ($differ > 0 ? '; --apply writes what the orders add up to)' : ')')
            . ($failed > 0 ? "; {$failed} store-days could not be read (named above)" : ''));
        return $differ > 0 || $failed > 0 ? Cli::PROBLEM : Cli::OK;
    }, false, true));

/**
 * --owner-facts (CW-1198, OV17): the Dashboard's daily facts rebuilt alone, store-day by store-day under the facts' own lock (D1); marked whole
 * after a complete run over the history. The same options as the rest (Codex 24): --days / --from / --to give the range (default: from the
 * first day the facts hold anything, OwnerDayFacts::firstDay(), to today); --check and --apply never together; --check (or none) writes
 * nothing and fails (exit 1) when a day differs; --unmark (the undo, the apply: D3) makes the facts no longer whole and does nothing else.
 *
 * @param array<string, mixed> $opts
 */
function ownerFacts(Cli $cli, array $opts, string $today): int
{
    $apply = array_key_exists('apply', $opts);
    if ($apply && array_key_exists('check', $opts)) {
        throw new InvalidArgumentException('--check compares only and --apply writes: give one of them');
    }
    if (array_key_exists('unmark', $opts)) {
        // the mark is ONE for every shop: a --channel cannot be honoured, so it is refused (the re-check of F1, 24)
        if ($apply || array_key_exists('check', $opts) || isset($opts['from']) || isset($opts['to']) || isset($opts['days']) || isset($opts['channel'])) {
            throw new InvalidArgumentException('--unmark takes no other option (the mark is one for every shop: no --channel)');
        }
        // changed only under the backfill's own job lock (E2): a backfill running now finishes first (waited for up to --wait seconds), so none can
        // mark the facts whole after this
        if (!$cli->tryLock(Cli::intOpt($opts, 'wait', 600, 0, 7200))) {
            $cli->error('not run: a run of this job (a backfill or the nightly) holds its lock past the wait; the mark is unchanged');
            return Cli::BUSY;
        }
        OwnerDayFacts::unmark($cli->db);
        if (OwnerDayFacts::ready($cli->db) !== null) {
            $cli->error('the mark still reads whole after it was emptied');
            return Cli::PROBLEM;
        }
        $cli->log('the daily facts are no longer marked whole, read back (the Dashboard says "being prepared" until a full --owner-facts --apply)');
        return Cli::OK;
    }
    if (isset($opts['wait'])) {
        throw new InvalidArgumentException('--wait is an --unmark option');
    }
    $first = OwnerDayFacts::firstDay($cli->db) ?? $today;
    if (isset($opts['days']) && isset($opts['from'])) {
        throw new InvalidArgumentException('--days and --from are two ways to give the first day: give one of them');
    }
    $from = is_string($opts['from'] ?? null) ? $opts['from']
        : (isset($opts['days']) ? (new DateTimeImmutable($today))->modify('-' . (Cli::intOpt($opts, 'days', 3, 1, 3660) - 1) . ' days')->format('Y-m-d') : $first);
    $to = is_string($opts['to'] ?? null) ? $opts['to'] : $today;
    foreach (['from' => $from, 'to' => $to] as $k => $v) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $v) !== 1) {
            throw new InvalidArgumentException("--{$k} must be a day, YYYY-MM-DD");
        }
    }
    if ($from > $to) {
        throw new InvalidArgumentException('--from must not be after --to');
    }
    $channels = is_string($opts['channel'] ?? null) ? $cli->db->column('SELECT id FROM channel WHERE code = ?', [$opts['channel']])
        : $cli->db->column('SELECT id FROM channel ORDER BY id');
    if ($channels === []) {
        throw new InvalidArgumentException('no such store');
    }
    if ($apply && !$cli->tryLock()) {
        $cli->error('not run: another run of this job holds its lock; nothing written');
        return Cli::BUSY;
    }
    if ($apply) {
        $cli->db->exec('SET SESSION innodb_lock_wait_timeout = ' . ProfitDays::REBUILD_LOCK_WAIT_SEC);
    }
    $t0 = microtime(true);
    $n = 0;
    $differ = 0;
    $failed = 0;
    for ($d = $from; $d <= $to; $d = ReportRefresh::nextDay($d)) {
        foreach ($channels as $ch) {
            $n++;
            try {
                if ($apply) {
                    OwnerDayFacts::backfillDay($cli->db, (int) $ch, $d);
                    continue;
                }
                $diff = OwnerDayFacts::differences($cli->db, (int) $ch, $d);
                if ($diff !== []) {
                    $differ++;
                    if (array_key_exists('check', $opts)) {
                        foreach (array_slice($diff, 0, 10) as $line) {
                            $cli->log($line);
                        }
                    }
                }
            } catch (Throwable $e) {
                $failed++;
                $cli->error("{$d} store {$ch} not " . ($apply ? 'rebuilt' : 'checked') . ': ' . Cli::describe($e) . ' (the next goes on; run it again)');
            }
        }
    }
    $took = microtime(true) - $t0;
    if (!$apply) {
        $cli->log(sprintf('%s: %d store-days from %s to %s (%d stores); %d differ now; %d could not be read; %.1f s', array_key_exists('check', $opts) ? 'CHECK' : 'DRY RUN',
            $n, $from, $to, count($channels), $differ, $failed, $took) . (array_key_exists('check', $opts) ? '' : '. --apply rebuilds them'));
        // a check that finds a day that differs fails (Codex 24); the dry run fails only when a day could not be read
        return $failed > 0 || (array_key_exists('check', $opts) && $differ > 0) ? Cli::PROBLEM : Cli::OK;
    }
    // whole only after the complete history of every store (from the first day the facts hold anything, to today), nothing failed
    $whole = $failed === 0 && $from <= $first && $to >= $today && !is_string($opts['channel'] ?? null);
    if ($whole) {
        OwnerDayFacts::markReady($cli->db, $from, $to, \CW\Clock::db(\CW\Clock::now()));
    }
    $cli->log(sprintf('rebuilt the daily facts of %d store-days from %s to %s in %.1f s%s%s', $n, $from, $to, $took, $failed > 0 ? "; {$failed} failed (named above)" : '',
        $whole ? '; MARKED WHOLE (the Dashboard shows its order cards)' : '; not marked whole (not the whole history of every store, or a day failed)'));
    return $failed > 0 ? Cli::PROBLEM : Cli::OK;
}

/**
 * --part-refunded (OV18, 0097; the final review of the release): owner_day_fact.part_refunded ("sent in part, rest refunded") backfilled ALONE,
 * from the first day the facts hold anything (OwnerDayFacts::firstDay()) to today, every store, in bounded runs that go on where the last one
 * stopped (the progress is profit_job 'owner_day_fact_part''s summary). Nothing else of the facts is written, no row made or deleted.
 *   --apply [--restart] [--max-days=N]: at most N days a run (default 31), each store-day under its facts lock (OwnerDayFacts::backfillPart):
 *            part_refunded set to what its orders say once every OTHER figure of the row is found to be what they say; when one is not, nothing
 *            is written for it, it is named and the run stops there (exit 1: OV17's drift, repaired by --owner-facts with the owner's word).
 *            The progress (applied_to) moves day by day; --restart starts again from the first day. Prints "PART APPLY DONE <day>" when every
 *            day to today is written, else "PART APPLY MORE <next day>" (run it again).
 *   --check [--max-days=N]: part_refunded compared with what the orders say, day by day from the first day (or where the last check stopped:
 *            checked_to) to today, nothing written but the progress; a day that differs stops it (exit 1, named; then --apply --restart). Once
 *            every day to today is checked with none differing it MARKS part_refunded whole ("PART CHECK MARKED <day>"): only then does the
 *            Dashboard show the two columns and OV17 compare part_refunded. Else "PART CHECK MORE <next day>".
 *   --unmark [--wait=s]: not whole, the progress forgotten (the undo, before its switch; every apply: the release before rebuilds the rows with
 *            the column 0, so a forward again must backfill again).
 *   neither: a dry run (the range, the progress, the mark).
 * --apply and --check take this job's lock (the nightly's): when another run holds it, nothing is done (exit 4).
 *
 * @param array<string, mixed> $opts
 */
function partRefunded(Cli $cli, array $opts, string $today): int
{
    foreach (['from', 'to', 'days', 'channel'] as $k) {
        if (isset($opts[$k])) {
            throw new InvalidArgumentException("--part-refunded takes no --{$k}: it covers every store from the first day the facts hold anything to today");
        }
    }
    $apply = array_key_exists('apply', $opts);
    $check = array_key_exists('check', $opts);
    if ($apply && $check) {
        throw new InvalidArgumentException('--check compares only and --apply writes: give one of them');
    }
    if (array_key_exists('restart', $opts) && !$apply) {
        throw new InvalidArgumentException('--restart is an --apply option');
    }
    if (array_key_exists('unmark', $opts)) {
        if ($apply || $check || isset($opts['max-days'])) {
            throw new InvalidArgumentException('--unmark takes no other option');
        }
        if (!$cli->tryLock(Cli::intOpt($opts, 'wait', 600, 0, 7200))) {
            $cli->error('not run: a run of this job (a backfill or the nightly) holds its lock past the wait; the mark is unchanged');
            return Cli::BUSY;
        }
        OwnerDayFacts::partUnmark($cli->db);
        if (OwnerDayFacts::partReady($cli->db) !== null) {
            $cli->error('the part_refunded mark still reads whole after it was emptied');
            return Cli::PROBLEM;
        }
        $cli->log('PART UNMARKED: part_refunded is no longer marked whole, its progress forgotten, read back (the Dashboard shows the one column "Orders sent in part" until --part-refunded --apply, then --check)');
        return Cli::OK;
    }
    if (isset($opts['wait'])) {
        throw new InvalidArgumentException('--wait is an --unmark option');
    }
    $max = Cli::intOpt($opts, 'max-days', 31, 1, 3660);
    $first = OwnerDayFacts::firstDay($cli->db) ?? $today;
    $progress = OwnerDayFacts::partProgress($cli->db);
    // a progress made from another first day (an older order stored since) is no progress of this range: start again
    if ($progress['from'] !== $first || array_key_exists('restart', $opts)) {
        $progress = ['from' => $first, 'applied_to' => null, 'checked_to' => null];
    }
    $channels = $cli->db->column('SELECT id FROM channel ORDER BY id');
    $marked = OwnerDayFacts::partReady($cli->db);
    if (!$apply && !$check) {
        $cli->log(sprintf('DRY RUN: part_refunded from %s to %s, %d stores; written to %s, checked to %s; %s', $first, $today, count($channels),
            $progress['applied_to'] ?? '-', $progress['checked_to'] ?? '-', $marked === null ? 'NOT marked whole' : "marked whole at {$marked}"));
        return Cli::OK;
    }
    if (!$cli->tryLock()) {
        $cli->error('not run: another run of this job holds its lock; nothing written');
        return Cli::BUSY;
    }
    if ($marked !== null) {
        $cli->log("PART ALREADY MARKED {$marked}: nothing to do (--unmark first to do it again)");
        return Cli::OK;
    }
    $cli->db->exec('SET SESSION innodb_lock_wait_timeout = ' . ProfitDays::REBUILD_LOCK_WAIT_SEC);
    $now = static fn (): string => \CW\Clock::db(\CW\Clock::now());
    $key = $apply ? 'applied_to' : 'checked_to';
    $start = $progress[$key] === null ? $first : ReportRefresh::nextDay($progress[$key]);
    $t0 = microtime(true);
    $days = 0;
    $changed = 0;
    for ($d = $start; $d <= $today && $days < $max; $d = ReportRefresh::nextDay($d)) {
        foreach ($channels as $ch) {
            try {
                if ($apply) {
                    $r = OwnerDayFacts::backfillPart($cli->db, (int) $ch, $d);
                    if ($r['other'] !== []) {
                        $cli->error("PART APPLY STOPPED {$d} store {$ch}: its other figures are not what its orders say (" . implode('; ', array_slice($r['other'], 0, 5))
                            . '): nothing written for it; written to ' . ($progress['applied_to'] ?? '-') . '. Repair the day first (--owner-facts --from=' . $d . ' --to=' . $d
                            . ' --apply, with the owner\'s word), then run this again');
                        OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
                        return Cli::PROBLEM;
                    }
                    $changed += $r['changed'] ? 1 : 0;
                    continue;
                }
                $diff = OwnerDayFacts::differences($cli->db, (int) $ch, $d, ['part_refunded']);
                if ($diff !== []) {
                    $cli->error('PART CHECK FAILED ' . $diff[0] . '; checked to ' . ($progress['checked_to'] ?? '-') . ': run --part-refunded --apply --restart, then --check');
                    OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
                    return Cli::PROBLEM;
                }
            } catch (Throwable $e) {
                $cli->error("PART " . ($apply ? 'APPLY' : 'CHECK') . " STOPPED {$d} store {$ch}: " . Cli::describe($e) . '; run it again (it goes on from there)');
                OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
                return Cli::PROBLEM;
            }
        }
        $progress[$key] = $d;
        OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
        $days++;
    }
    $took = microtime(true) - $t0;
    $done = $progress[$key] !== null && $progress[$key] >= $today;
    if ($apply) {
        $cli->log(sprintf('%s: %d days x %d stores written in %.1f s (%d store-days changed); written %s to %s', $done ? 'PART APPLY DONE ' . $today
            : 'PART APPLY MORE ' . ($progress[$key] === null ? $first : ReportRefresh::nextDay($progress[$key])), $days, count($channels), $took, $changed, $first, $progress[$key] ?? '-')
            . ($done ? '. NEXT: --part-refunded --check' : '. Run it again'));
        return Cli::OK;
    }
    if ($done) {
        OwnerDayFacts::partRecord($cli->db, $progress, $now(), $now());
    }
    $cli->log(sprintf('%s: %d days x %d stores checked in %.1f s, none differs; checked %s to %s', $done ? 'PART CHECK MARKED ' . $today
        : 'PART CHECK MORE ' . ($progress[$key] === null ? $first : ReportRefresh::nextDay($progress[$key])), $days, count($channels), $took, $first, $progress[$key] ?? '-')
        . ($done ? ' (part_refunded marked whole: the Dashboard shows "rest refunded" and "rest to follow", OV17 compares it)' : '. Run it again'));
    return Cli::OK;
}
