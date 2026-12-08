<?php
// The re-cost of the sales after fix_grn_prices.php or undo_grn_prices.php (builder G1, round 2 of 8 Dec 2026: the final review of 6739287c,
// H3; docs/decisions.md RCF7). bin/recost_sales.php exactly (CW\Profit\RecostSales::run, the same job lock 'recost_sales', the same report and
// exit codes), with the items taken from ONE run's own receipt_cost_fix rows (--run: a fix or an undo run), by their HISTORICAL item ids: an
// item merged into another since the run keeps its sales under its own id, so they are re-costed too (an items file of codes refuses a merged
// code, and the surviving code would miss them). Dry run unless --apply.
//
//   php recost_grn_prices.php --run=<fix or undo run id> --from=YYYY-MM-DD --to=YYYY-MM-DD --source=<list> [--apply] [--fail-deferred] [--db] [--admin]
//
// The fix and the undo print the command with the run's own range (from the first corrected delivery's UK day) and sources.
// Exit: 0 done · 1 (--fail-deferred) orders or lines left: run again after the money job / the cost job · 2 usage · 3 cannot run · 4 busy.
declare(strict_types=1);

use CW\Ops\Cli;
use CW\Profit\RecostSales;

$cwRoot = getenv('GRNFIX_ROOT');
require (is_string($cwRoot) && $cwRoot !== '' ? $cwRoot : '/opt/cw-prod') . '/vendor/autoload.php';
require __DIR__ . '/grnfix_lib.php';

exit(Cli::main('recost_sales', ['run:', 'from:', 'to:', 'source:', 'apply', 'fail-deferred'],
    'usage: php recost_grn_prices.php --run=<fix or undo run id> --from=YYYY-MM-DD --to=YYYY-MM-DD --source=<list> [--apply] [--fail-deferred]',
    static function (Cli $cli, array $opts): int {
        $run = GrnFix::runId($opts['run'] ?? null, 'run');
        $from = GrnFix::day($opts['from'] ?? null, 'from');
        $to = GrnFix::day($opts['to'] ?? null, 'to');
        if ($from > $to) {
            throw new \InvalidArgumentException('--from must not be after --to');
        }
        $sources = GrnFix::sources(is_string($opts['source'] ?? null) ? $opts['source'] : '');
        $apply = array_key_exists('apply', $opts);
        // One run at a time with bin/recost_sales.php (its job's lock): busy, nothing done, its own exit code.
        if (!$cli->tryLock()) {
            $cli->error('busy: another re-cost holds its lock: nothing done (run it again)');
            return Cli::BUSY;
        }
        $skuIds = array_map('intval', $cli->db->column('SELECT DISTINCT sku_id FROM receipt_cost_fix WHERE run_id = ? ORDER BY sku_id', [$run]));
        if ($skuIds === []) {
            $cli->error("no receipt_cost_fix row has the run id {$run}: nothing done");
            return Cli::USAGE;
        }
        $merged = (int) $cli->db->value('SELECT COUNT(*) FROM sku WHERE merged_into_sku_id IS NOT NULL AND id IN (' . implode(', ', array_fill(0, count($skuIds), '?')) . ')', $skuIds);
        $cli->log(sprintf('run %s: %d items by their own ids (%d merged into another since: their sales keep their own id); %s to %s; sources %s', $run, count($skuIds), $merged,
            $from, $to, implode(',', $sources)));
        $r = (new RecostSales($cli->db))->run($from, $to, $sources, null, $apply, $skuIds);
        foreach ($r['moves'] as $move => $n) {
            $cli->log("{$move}: {$n} lines");
        }
        $cli->log(sprintf('%d orders, %d lines %s', $r['orders'], $r['lines'], $apply ? 're-costed' : 'would be re-costed (dry run: add --apply)'));
        if ($r['deferred'] > 0) {
            $cli->log("{$r['deferred']} orders left: a newer snapshot of each waits for the money job (bin/apply_order_snapshots.php); run this again after it");
        }
        if ($r['pending'] > 0) {
            $cli->log("{$r['pending']} lines left: the cost job has not reached their paid time (bin/refresh_item_cost.php); run this again after it");
        }
        if (($r['deferred'] > 0 || $r['pending'] > 0) && array_key_exists('fail-deferred', $opts)) {
            $cli->error("deferred={$r['deferred']} pending={$r['pending']}");
            return Cli::PROBLEM;
        }
        return Cli::OK;
    }, false, true));
