<?php

declare(strict_types=1);

/**
 * The swap release (docs/decisions.md SW24; CW\Profit\SaleSwaps::reworkAll): every order that holds or is named by a swap link worked out again
 * from its stored snapshot, so its figures (and its partner's) follow the setting profit.swap_rule as it is now. Run it after changing the
 * setting: off -> every figure as before the release, row for row; on -> the swap figures. Only the money work of those orders is run again (the
 * same as the returns sweep's): nothing else is read or written. An order another money writer holds right now is left (counted busy: run again).
 *
 *   php bin/swap_rework.php [--go] [--max=N] [--after=<channel id>:<order ref>] [--fail-busy]
 *
 * Without --go: how many orders it would work out (nothing written). --max: at most N orders this run (default and most SaleSwaps::REWORK_MAX);
 * when more are left it prints the --after to go on from (resumable: a run started again from the beginning only works the same orders out again).
 * --fail-busy (a go-live kit): exit 1 when an order was left busy.
 * Exit codes: 0 done · 1 (--fail-busy) orders left · 2 usage · 3 cannot run · 4 busy (another run holds the lock).
 */

use CW\Ops\Cli;
use CW\Profit\OrderSnapshots;
use CW\Profit\SaleSwaps;

require dirname(__DIR__) . '/vendor/autoload.php';

exit(Cli::main('swap_rework', ['go', 'max:', 'after:', 'fail-busy'],
    'usage: php bin/swap_rework.php [--go] [--max=N] [--after=<channel id>:<order ref>] [--fail-busy]',
    static function (Cli $cli, array $opts): int {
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
        $cli->log(sprintf('profit.swap_rule is %s; %d orders %s; %d not in CW (no snapshot); %d left busy (another money writer held them: run again); %.1f s',
            SaleSwaps::ruleOn($cli->db) ? 'on' : 'off', $go ? $r['reworked'] : $r['orders'], $go ? 'worked out again' : 'would be worked out again (dry run: add --go)',
            $r['not_stored'], $r['busy'], microtime(true) - $t));
        if ($r['next'] !== null) {
            $cli->log("more orders are left: go on with --after={$r['next'][0]}:{$r['next'][1]}");
        }
        if ($r['busy'] > 0 && array_key_exists('fail-busy', $opts)) {
            $cli->error("busy={$r['busy']}");
            return Cli::PROBLEM;
        }
        $cli->log('ok');
        return Cli::OK;
    }, true, true));
