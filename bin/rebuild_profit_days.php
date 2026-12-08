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
 *   --part-refunded  (OV18, 0097) owner_day_fact.part_refunded ALONE (the release's backfill: --apply, --check [--save=<file>], --publish,
 *            --unmark): see partRefunded() below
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

exit(Cli::main('rebuild_profit_days', ['from:', 'to:', 'days:', 'channel:', 'check', 'apply', 'owner-facts', 'unmark', 'wait:', 'part-refunded', 'restart', 'max-days:',
    'publish', 'save:'],
    'usage: php bin/rebuild_profit_days.php [--from=YYYY-MM-DD] [--to=YYYY-MM-DD] [--days=N] [--channel=<store code>] [--check | --apply] [--owner-facts [--unmark [--wait=<seconds>]]]'
        . ' | --part-refunded [--apply [--restart] [--max-days=N] | --check [--save=<file>] [--max-days=N] | --publish | --unmark [--wait=<seconds>]]',
    static function (Cli $cli, array $opts): int {
        $today = ReportRefresh::ukDay(\CW\Clock::db(\CW\Clock::now()));
        if (array_key_exists('part-refunded', $opts)) {
            if (array_key_exists('owner-facts', $opts)) {
                throw new InvalidArgumentException('--part-refunded and --owner-facts are two jobs: give one of them');
            }
            return partRefunded($cli, $opts, $today);
        }
        if (array_key_exists('restart', $opts) || isset($opts['max-days']) || array_key_exists('publish', $opts) || isset($opts['save'])) {
            throw new InvalidArgumentException('--restart, --max-days, --publish and --save are --part-refunded options');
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
    }, false, true, 'partUnmarkWhileItsMigrationIsUnrecorded'));

/**
 * OV18 round 3 (the Codex re-check, High: undo can strand a paused install): 0097 added owner_day_fact.part_refunded but the install stopped
 * before the migration was recorded; the undo then runs --part-refunded --unmark with this release's code, which Cli refused while any migration
 * is pending. That ONE command (with --wait, --db, --admin, nothing else) runs when the ONLY pending migration is 0097 and its column is there as
 * 0097 makes it: it reads and writes profit_job alone (no part of 0097) under the job's lock. Every other command, and any other pending or
 * unknown migration, is refused as before.
 *
 * @param array<string, mixed> $opts
 * @param list<string> $pending
 */
function partUnmarkWhileItsMigrationIsUnrecorded(array $opts, array $pending, CW\Db $db): bool
{
    return array_key_exists('part-refunded', $opts) && array_key_exists('unmark', $opts)
        && array_diff(array_keys($opts), ['part-refunded', 'unmark', 'wait', 'db', 'admin']) === []
        && $pending === [OwnerDayFacts::PART_MIGRATION] && OwnerDayFacts::partColumn($db);
}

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
 *   --check [--max-days=N] [--save=<file>]: part_refunded compared with what the orders say, day by day from the first day (or where the last
 *            check stopped: checked_to) to today, nothing written but the progress; a day that differs stops it ("PART CHECK FAILED ...", exit 1,
 *            named; then --apply --restart). Once every day to today is checked with none differing the progress is VERIFIED to today and the
 *            last line is exactly "PART CHECK VERIFIED <today>"; it publishes NOTHING (round 3, the Codex re-check: the go-live's own gates run
 *            between the check and --publish). Else "PART CHECK MORE <next day>".
 *            --save=<file> (round 3, previous #19): for every store-day the check compares, one line {"ch":<channel id>,"day":"YYYY-MM-DD",
 *            "pr":<the kept part_refunded>} read in the same snapshot as its compare, written for a day once all its stores are right and
 *            before the progress records that day. A run that goes on appends to the same file, keeping only the lines of the days the
 *            progress has checked (a line a stopped run left after them is dropped; a check that starts from the first day starts the file
 *            again). Made 0600; a symlink, anything not a plain file, a file others can read or write, or a file holding a line that is not
 *            one of these is refused (exit 2, nothing written). No other data in it.
 *   --publish: the readiness mark set (mark_at: what the Dashboard and OV17 read), only when the progress is verified to today (UK) from the
 *            current first day: "PART PUBLISHED <mark_at>"; else "PART PUBLISH REFUSED: <why>" (exit 1, nothing written).
 *   --unmark [--wait=s]: not published, the progress (and its verification) forgotten (the undo, before its switch; every apply: the release
 *            before rebuilds the rows with the column 0, so a forward again must backfill again). It alone also runs while 0097 is the only
 *            pending migration and its column is there (partUnmarkWhileItsMigrationIsUnrecorded()).
 *   neither: a dry run (the range, the progress, the mark).
 * --apply, --check and --publish take this job's lock (the nightly's) FIRST and only then read the progress, the mark and the range (round 3: an
 * unmark, under the same lock, never runs between those reads and their writes); when another run holds it, nothing is done (exit 4). On a
 * published job they print "PART ALREADY PUBLISHED <mark_at>" and do nothing (exit 0).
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
    $publish = array_key_exists('publish', $opts);
    if ($publish && ($apply || $check)) {
        throw new InvalidArgumentException('--publish sets the readiness mark alone: no --apply or --check with it');
    }
    if (array_key_exists('restart', $opts) && !$apply) {
        throw new InvalidArgumentException('--restart is an --apply option');
    }
    $save = $opts['save'] ?? null;
    if ($save !== null && (!is_string($save) || !$check)) {
        throw new InvalidArgumentException('--save=<file> is a --check option');
    }
    if (array_key_exists('unmark', $opts)) {
        if ($apply || $check || $publish || isset($opts['max-days'])) {
            throw new InvalidArgumentException('--unmark takes no other option');
        }
        if (!$cli->tryLock(Cli::intOpt($opts, 'wait', 600, 0, 7200))) {
            $cli->error('not run: a run of this job (a backfill or the nightly) holds its lock past the wait; the mark is unchanged');
            return Cli::BUSY;
        }
        OwnerDayFacts::partUnmark($cli->db);
        if (OwnerDayFacts::partReady($cli->db) !== null || OwnerDayFacts::partProgress($cli->db)['verified_to'] !== null) {
            $cli->error('the part_refunded mark or its verification still reads set after it was emptied');
            return Cli::PROBLEM;
        }
        $cli->log('PART UNMARKED: part_refunded is no longer published, its progress and verification forgotten, read back (the Dashboard shows the one column "Orders sent in part" until --part-refunded --apply, --check, then --publish)');
        return Cli::OK;
    }
    if (isset($opts['wait'])) {
        throw new InvalidArgumentException('--wait is an --unmark option');
    }
    if ($publish && isset($opts['max-days'])) {
        throw new InvalidArgumentException('--max-days is an --apply / --check option');
    }
    $max = Cli::intOpt($opts, 'max-days', 31, 1, 3660);
    if (is_string($save)) {
        partSavePath($save);
    }
    if (!$apply && !$check && !$publish) {
        $first = OwnerDayFacts::firstDay($cli->db) ?? $today;
        $progress = OwnerDayFacts::partProgress($cli->db);
        $marked = OwnerDayFacts::partReady($cli->db);
        $cli->log(sprintf('DRY RUN: part_refunded from %s to %s, %d stores; written to %s, checked to %s, verified to %s; %s', $first, $today,
            count($cli->db->column('SELECT id FROM channel ORDER BY id')), $progress['applied_to'] ?? '-', $progress['checked_to'] ?? '-', $progress['verified_to'] ?? '-',
            $marked === null ? 'NOT published' : "published at {$marked}"));
        return Cli::OK;
    }
    // round 3 (the Codex re-check, Medium): the job's lock FIRST, then the progress, the mark and the range - an --unmark (under the same lock)
    // either ran before all of these reads or waits until this run has ended; never between a read and what this run writes from it
    if (!$cli->tryLock()) {
        $cli->error('not run: another run of this job holds its lock; nothing written');
        return Cli::BUSY;
    }
    $now = static fn (): string => \CW\Clock::db(\CW\Clock::now());
    $today = ReportRefresh::ukDay($now());
    $first = OwnerDayFacts::firstDay($cli->db) ?? $today;
    $progress = OwnerDayFacts::partProgress($cli->db);
    $channels = $cli->db->column('SELECT id FROM channel ORDER BY id');
    $marked = OwnerDayFacts::partReady($cli->db);
    if ($marked !== null) {
        $cli->log("PART ALREADY PUBLISHED {$marked}");
        return Cli::OK;
    }
    if ($publish) {
        $why = match (true) {
            $progress['verified_to'] === null => 'not verified (run --part-refunded --check until PART CHECK VERIFIED)',
            $progress['from'] !== $first => "verified from {$progress['from']}, but the first day is now {$first} (--part-refunded --apply --restart, then --check)",
            $progress['verified_to'] !== $today || $progress['checked_to'] !== $today => "verified to {$progress['verified_to']}, not today {$today} (run --part-refunded --check again)",
            default => null,
        };
        if ($why !== null) {
            $cli->error("PART PUBLISH REFUSED: {$why}; nothing written");
            return Cli::PROBLEM;
        }
        OwnerDayFacts::partPublish($cli->db, $now());
        $mark = OwnerDayFacts::partReady($cli->db);
        if ($mark === null) {
            $cli->error('the readiness mark does not read set after it was written');
            return Cli::PROBLEM;
        }
        $cli->log("PART PUBLISHED {$mark}");
        return Cli::OK;
    }
    // a progress made from another first day (an older order stored since) is no progress of this range: start again
    if ($progress['from'] !== $first || array_key_exists('restart', $opts)) {
        $progress = ['from' => $first, 'applied_to' => null, 'checked_to' => null, 'verified_to' => null];
    }
    $out = null;
    if (is_string($save)) {
        // round 4 (the second Codex re-check, new Medium): the file and the progress always agree - a file the check has to MAKE, or one holding
        // fewer store-days than the progress says were checked, starts the check again from the first day (checked_to and verified_to forgotten)
        [$out, $agree] = partSaveOpen($save, $progress['from'], $progress['checked_to'], array_map('intval', $channels));
        if (!$agree) {
            $cli->log("PART CHECK NOTE: the --save file does not hold every store-day checked to {$progress['checked_to']}: the check starts again from the first day {$first}");
            $progress['checked_to'] = null;
            $progress['verified_to'] = null;
            OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
        }
    }
    $cli->db->exec('SET SESSION innodb_lock_wait_timeout = ' . ProfitDays::REBUILD_LOCK_WAIT_SEC);
    $key = $apply ? 'applied_to' : 'checked_to';
    $start = $progress[$key] === null ? $first : ReportRefresh::nextDay($progress[$key]);
    $t0 = microtime(true);
    $days = 0;
    $changed = 0;
    for ($d = $start; $d <= $today && $days < $max; $d = ReportRefresh::nextDay($d)) {
        $lines = '';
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
                $kept = null;
                $diff = OwnerDayFacts::differences($cli->db, (int) $ch, $d, ['part_refunded'], $kept);
                if ($diff !== []) {
                    $cli->error('PART CHECK FAILED ' . $diff[0] . '; checked to ' . ($progress['checked_to'] ?? '-') . ': run --part-refunded --apply --restart, then --check');
                    OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
                    return Cli::PROBLEM;
                }
                // the kept value as compared, from the same snapshot (--save)
                $lines .= json_encode(['ch' => (int) $ch, 'day' => $d, 'pr' => (int) ($kept['part_refunded'] ?? 0)], JSON_THROW_ON_ERROR) . "\n";
            } catch (Throwable $e) {
                $cli->error("PART " . ($apply ? 'APPLY' : 'CHECK') . " STOPPED {$d} store {$ch}: " . Cli::describe($e) . '; run it again (it goes on from there)');
                OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
                return Cli::PROBLEM;
            }
        }
        // the day's lines are in the file before the progress says the day is checked
        if ($out !== null && !partSaveWrite($out, $lines)) {
            $cli->error("PART CHECK STOPPED {$d}: the --save file could not be written; checked to " . ($progress['checked_to'] ?? '-') . '; run it again (it goes on from there)');
            OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
            return Cli::PROBLEM;
        }
        $progress[$key] = $d;
        OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
        $days++;
    }
    if ($out !== null) {
        fclose($out);
    }
    $took = microtime(true) - $t0;
    $done = $progress[$key] !== null && $progress[$key] >= $today;
    if ($apply) {
        $cli->log(sprintf('%s: %d days x %d stores written in %.1f s (%d store-days changed); written %s to %s', $done ? 'PART APPLY DONE ' . $today
            : 'PART APPLY MORE ' . ($progress[$key] === null ? $first : ReportRefresh::nextDay($progress[$key])), $days, count($channels), $took, $changed, $first, $progress[$key] ?? '-')
            . ($done ? '. NEXT: --part-refunded --check' : '. Run it again'));
        return Cli::OK;
    }
    if (!$done) {
        $cli->log(sprintf('PART CHECK MORE %s: %d days x %d stores checked in %.1f s, none differs; checked %s to %s. Run it again',
            $progress[$key] === null ? $first : ReportRefresh::nextDay($progress[$key]), $days, count($channels), $took, $first, $progress[$key] ?? '-'));
        return Cli::OK;
    }
    $progress['verified_to'] = $today;
    OwnerDayFacts::partRecord($cli->db, $progress, null, $now());
    $cli->log(sprintf('%d days x %d stores checked in %.1f s, none differs; checked %s to %s: verified, NOT published (the go-live\'s gates, then --part-refunded --publish)',
        $days, count($channels), $took, $first, $today));
    $cli->log("PART CHECK VERIFIED {$today}");
    return Cli::OK;
}

/**
 * --save=<file> checked before anything is read or written: a symlink, anything not a plain file, and a file others can read or write are
 * refused (exit 2). A file not there yet is made by partSaveOpen(), 0600.
 */
function partSavePath(string $path): void
{
    clearstatcache();
    if ($path === '' || str_contains($path, "\0")) {
        throw new InvalidArgumentException('--save needs a file');
    }
    if (is_link($path)) {
        throw new InvalidArgumentException('--save refuses a symlink');
    }
    if (file_exists($path) && !is_file($path)) {
        throw new InvalidArgumentException('--save refuses what is not a plain file');
    }
    if (file_exists($path) && (fileperms($path) & 0077) !== 0) {
        throw new InvalidArgumentException('--save refuses a file others can read or write (it must be 0600)');
    }
}

/**
 * The --save file opened under the job's lock: made 0600 when not there; else the same checks again on what was opened (no symlink swapped in),
 * every whole line checked to be one of the check's own (else refused whole: exit 2, the file untouched), and the file cut back to the lines of
 * the days the progress has checked (none when the check starts from the first day).
 * Round 4 (the second Codex re-check, new Medium: a lost file made every retry fail the coverage gate): the file must then hold EXACTLY one line
 * for each store of $channels on each day from $from to $checkedTo (and no other day): a file it had to make, or one holding fewer (or other)
 * store-days, does not agree - it is cut to nothing and the caller checks again from the first day.
 *
 * @param list<int> $channels
 * @return array{0: resource, 1: bool} the file positioned at its end; whether it agrees with the progress
 */
function partSaveOpen(string $path, ?string $from, ?string $checkedTo, array $channels): array
{
    $old = umask(0077);
    try {
        $fh = @fopen($path, 'x+b');
        $made = $fh !== false;
        if ($fh === false) {
            $fh = @fopen($path, 'r+b');
        }
    } finally {
        umask($old);
    }
    if ($fh === false) {
        throw new RuntimeException('--save: the file could not be opened or made');
    }
    $st = fstat($fh);
    $ln = @lstat($path);
    if ($st === false || $ln === false || ($ln['mode'] & 0170000) !== 0100000 || $st['ino'] !== $ln['ino'] || $st['dev'] !== $ln['dev'] || ($st['mode'] & 0077) !== 0
        || $st['size'] > 64 << 20) {
        fclose($fh);
        throw new InvalidArgumentException('--save refuses it: not a plain 0600 file of at most 64 MB (or it changed while it was opened)');
    }
    $keep = 0;
    $held = []; // "day" => the stores of its lines kept, in file order
    if (!$made) {
        $data = stream_get_contents($fh, -1, 0);
        if (!is_string($data)) {
            fclose($fh);
            throw new RuntimeException('--save: the file could not be read');
        }
        $at = 0;
        $going = $checkedTo !== null;
        $n = 0;
        while (($nl = strpos($data, "\n", $at)) !== false) {
            $n++;
            if (preg_match('/^\{"ch":([1-9][0-9]{0,9}),"day":"(\d{4}-\d{2}-\d{2})","pr":[0-9]{1,10}\}$/D', substr($data, $at, $nl - $at), $m) !== 1) {
                fclose($fh);
                throw new InvalidArgumentException("--save refuses it: its line {$n} is not one of the check's own (nothing written)");
            }
            $going = $going && $m[2] <= $checkedTo;
            $at = $nl + 1;
            if ($going) {
                $keep = $at;
                $held[$m[2]][] = (int) $m[1];
            }
        }
        // what follows the last whole line may only be the start of one of ours (a write a stopped run left half done): dropped
        $rest = substr($data, $at);
        if ($rest !== '' && !str_starts_with($rest, '{"ch":')) {
            fclose($fh);
            throw new InvalidArgumentException('--save refuses it: it ends with something that is not one of the check\'s lines (nothing written)');
        }
    }
    // the lines kept must be every store-day the progress says was checked, each once, and nothing else
    $agree = $checkedTo === null;
    if (!$agree && $from !== null && $from <= $checkedTo) {
        $agree = true;
        $stores = $channels;
        sort($stores);
        $days = 0;
        for ($d = $from; $d <= $checkedTo && $agree; $d = ReportRefresh::nextDay($d)) {
            $got = $held[$d] ?? [];
            sort($got);
            $agree = $got === $stores;
            $days++;
        }
        $agree = $agree && count($held) === $days;
    }
    if (!$agree) {
        $keep = 0;
    }
    if (!ftruncate($fh, $keep) || fseek($fh, $keep) !== 0) {
        fclose($fh);
        throw new RuntimeException('--save: the file could not be cut back to the days checked');
    }
    return [$fh, $agree];
}

/** One day's lines appended and flushed to the disk. @param resource $fh */
function partSaveWrite($fh, string $lines): bool
{
    return fwrite($fh, $lines) === strlen($lines) && fflush($fh) && (!function_exists('fsync') || fsync($fh));
}
