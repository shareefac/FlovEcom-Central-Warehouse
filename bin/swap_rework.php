<?php

declare(strict_types=1);

/**
 * The swap release (docs/decisions.md SW24; CW\Profit\SaleSwaps::reworkAll, verifyOff): every order that holds or is named by a swap link worked
 * out again from its stored snapshot, so its figures (and its partner's) follow the setting profit.swap_rule as it is now. Run it after changing
 * the setting: off -> every figure as before the release, row for row; on -> the swap figures. Only the money work of those orders is run again (the
 * same as the returns sweep's): nothing else is read or written.
 *
 *   php bin/swap_rework.php [--go] [--max=N] [--after=<channel id>:<order ref>]
 *   php bin/swap_rework.php --verify-off
 *
 * Without --go: how many orders it would work out (nothing written). --max: at most N orders this run (default and most SaleSwaps::REWORK_MAX);
 * when more are left it prints the --after to go on from. An order another money writer holds right now is left BUSY (round 1, Codex 12): it is
 * named, the --after printed stays just before the first busy order (so the next run works it out), and the exit code is 1 while any is left.
 * --verify-off (round 1, Codex 13; the way back before any code rollback): exit 0 only when profit.swap_rule is off, no order, line, day row or
 * link carries a swap figure any more, and (round 2, A1) the first order of every chain that held a swap and the days of those orders hold exactly
 * what their rows add up to; else what is left and exit 1. Reads only. The final review: every one of 0092's thirteen order columns (8), and no
 * stored body that sends links without a sale_swap row (6: a body this release stored that the release before worked out after a rollback; the
 * re-work finds those too).
 * --fail-busy is accepted for older kits (a busy order now always exits 1).
 * Exit codes: 0 done (or clean) · 1 orders left busy (or not clean) · 2 usage · 3 cannot run · 4 busy: another run holds the job's lock,
 * nothing was done or verified (the final review, F4: never 0).
 */

use CW\Ops\Cli;
use CW\Profit\OrderSnapshots;
use CW\Profit\SaleSwaps;

require dirname(__DIR__) . '/vendor/autoload.php';

exit(Cli::main('swap_rework', ['go', 'max:', 'after:', 'fail-busy', 'verify-off'],
    'usage: php bin/swap_rework.php [--go] [--max=N] [--after=<channel id>:<order ref>] | --verify-off',
    static function (Cli $cli, array $opts): int {
        if (array_key_exists('verify-off', $opts) && (array_key_exists('go', $opts) || array_key_exists('max', $opts) || array_key_exists('after', $opts))) {
            throw new InvalidArgumentException('--verify-off reads only: give it alone');
        }
        // (the final review, F4: its own lock, taken here: another run holding it is BUSY, exit 4, never 0 "skipped")
        if (!$cli->tryLock()) {
            $cli->error('not run: another run of bin/swap_rework.php holds its lock; nothing was worked out or verified (run it again when that one ended)');
            return Cli::BUSY;
        }
        if (array_key_exists('verify-off', $opts)) {
            $v = SaleSwaps::verifyOff($cli->db);
            $cli->log(sprintf('profit.swap_rule is %s; still carrying a swap figure: %d orders, %d lines, %d day rows; %d links resolved; '
                . '%d chain first orders and %d days whose stored figures differ from what their orders add up to; %d stored bodies with links not worked out',
                $v['rule_off'] ? 'off' : 'ON (set it off first)', $v['orders'], $v['lines'], $v['days'], $v['links'], $v['roots'], $v['facts'], $v['unlinked']));
            if (!$v['clean']) {
                $cli->error('not clean: ' . ($v['rule_off'] ? 'run bin/swap_rework.php --go until it says ok, then verify again' : 'set profit.swap_rule off, re-work, verify'));
                return Cli::PROBLEM;
            }
            $cli->log('clean: no swap figure is left; a code rollback leaves the figures exactly as the release before computes them');
            $cli->log('ok');
            return Cli::OK;
        }
        $max = SaleSwaps::REWORK_MAX;
        if (array_key_exists('max', $opts)) {
            if (!is_string($opts['max']) || preg_match('/^[1-9][0-9]{0,4}$/D', $opts['max']) !== 1) {
                throw new InvalidArgumentException('give --max=<1-' . SaleSwaps::REWORK_MAX . '>');
            }
            $max = min((int) $opts['max'], SaleSwaps::REWORK_MAX);
        }
        $after = null;
        if (array_key_exists('after', $opts)) {
            if (!is_string($opts['after']) || preg_match('/^([1-9][0-9]{0,5}):([\x21-\x7e]{1,64})$/D', $opts['after'], $m) !== 1) {
                throw new InvalidArgumentException('give --after=<channel id>:<order ref> (as the run before printed it)');
            }
            $after = [(int) $m[1], $m[2]];
        }
        $go = array_key_exists('go', $opts);
        $t = microtime(true);
        $r = SaleSwaps::reworkAll($cli->db, new OrderSnapshots($cli->db, null, null, OrderSnapshots::QUEUE_LOCK_WAIT_SEC), $after, $max, $go);
        $cli->log(sprintf('profit.swap_rule is %s; %d orders %s; %d not in CW (no snapshot); %d left busy; %.1f s',
            SaleSwaps::ruleOn($cli->db) ? 'on' : 'off', $go ? $r['reworked'] : $r['orders'], $go ? 'worked out again' : 'would be worked out again (dry run: add --go)',
            $r['not_stored'], $r['busy'], microtime(true) - $t));
        if ($r['busy'] > 0) {
            $cli->error('busy (another money writer held them; worked out by the next run): ' . implode(', ', array_slice($r['busy_refs'], 0, 50))
                . (count($r['busy_refs']) > 50 ? ', ...' : ''));
        }
        if ($r['more']) {
            $cli->log($r['next'] === null ? 'more orders are left: run it again without --after' : "more orders are left: go on with --after={$r['next'][0]}:{$r['next'][1]}");
        }
        if ($r['busy'] > 0) {
            return Cli::PROBLEM;
        }
        $cli->log('ok');
        return Cli::OK;
    }, false, true));
