<?php
// The way back of fix_grn_prices.php (builder G1, 8 Dec 2026; DESIGN.md; docs/decisions.md RCF5). WRITES only with --apply; on the owner's
// word. Every correction one apply run wrote (receipt_cost_fix rows of kind fix, or fix_invoice of its invoice mode: CW-1267, RCF8, with that
// run id) gets an `undo` row (the posted price again: for a fix_invoice the invoice line's price, which the apply checked is the posted one;
// append-only: nothing is deleted or changed) and one audit row (receipt_cost.fix_undone), then CostEngine::rebuild() of each item: its whole
// history written again from its start at the receipts' POSTED prices, every later event kept. The sales are re-costed after it by the lead
// (bin/recost_sales.php, as after the apply).
//
// The WHOLE run is refused (exit 2, nothing written), naming each line, unless, under the cost job's lock (CostEngine::JOB; busy: exit 4) and
// the items' item_cost row locks: this run's own id was never used (a fix or undo run: round 2, H2); the run has EXACTLY --expect-n corrections (the lead's own record of the apply, never read from a log),
// each still the one in force on its line (not undone already, no later correction), and each rebuilt history holds exactly the old one's
// sources with the line's receipt events at its posted price again. The dry run does it all in ONE transaction and ROLLS IT BACK.
//
//   php undo_grn_prices.php --of-run=<the apply's run id> --expect-n=<lines> --reason=<text> --run-id=<this run's id> [--log=<new file>]
//       [--lock-wait=<0-600 s, 120>] [--apply] [--db=<schema>] [--admin]
//
// The re-cost after it is of THIS undo run's own item ids (recost_grn_prices.php --run=<this run's id>: merged items too; round 2, H3); the
// tool prints it with the range from the first corrected delivery's UK day. Round 2, H1: what it commits is in its log before the commit (a line
// that cannot be written rolls it back); a log line after the commit that cannot be written: exit 5 (committed, said).
// Exit: 0 done (or dry run done) · 2 usage / refused (nothing written) · 3 cannot run · 4 busy: the cost job holds its lock · 5 committed, but
// its log could not be written whole.
declare(strict_types=1);

use CW\Audit;
use CW\Caller;
use CW\Ops\Cli;
use CW\Profit\CostEngine;
use CW\Profit\ProfitMath;

$cwRoot = getenv('GRNFIX_ROOT');
require (is_string($cwRoot) && $cwRoot !== '' ? $cwRoot : '/opt/cw-prod') . '/vendor/autoload.php';
require __DIR__ . '/grnfix_lib.php';

final class GrnUndoDryRun extends \RuntimeException
{
}

final class GrnUndoRefused extends \RuntimeException
{
    /** @param list<string> $why */
    public function __construct(public readonly array $why)
    {
        parent::__construct('refused');
    }
}

exit(Cli::main(CostEngine::JOB, ['apply', 'of-run:', 'expect-n:', 'reason:', 'run-id:', 'log:', 'lock-wait:'],
    'usage: php undo_grn_prices.php --of-run=<apply run id> --expect-n=<lines> --reason=<text> --run-id=<id> [--log=<new file>] [--lock-wait=<s>] [--apply]',
    static function (Cli $cli, array $opts): int {
        $db = $cli->db;
        $apply = array_key_exists('apply', $opts);
        $of = GrnFix::runId($opts['of-run'] ?? null, 'of-run');
        $run = GrnFix::runId($opts['run-id'] ?? null);
        $reason = GrnFix::reason($opts['reason'] ?? null);
        if (!isset($opts['expect-n'])) {
            throw new \InvalidArgumentException('give --expect-n=<the number of lines the apply corrected>');
        }
        $expN = Cli::intOpt($opts, 'expect-n', 0, 1, GrnFix::MAX_LINES);
        $wait = Cli::intOpt($opts, 'lock-wait', 120, 0, 600);
        $log = new GrnFixLog(is_string($opts['log'] ?? null) ? $opts['log'] : null, GrnFixLog::testFailOn($cli->schema));
        $logFailed = null;
        $committed = false;
        $say = static function (string $m) use ($cli, $log, &$logFailed, &$committed): void {
            $cli->log($m);
            if ($committed) {
                try {
                    $log->line($m);
                } catch (\Throwable $e) {
                    $logFailed ??= $e->getMessage();
                }
                return;
            }
            $log->line($m);
        };
        $err = static function (string $m) use ($cli, $log, &$logFailed): void {
            $cli->error($m);
            try {
                $log->line('ERROR ' . $m);
            } catch (\Throwable $e) {
                $logFailed ??= $e->getMessage();
            }
        };
        $say(GrnFix::header($run, $cli->schema, str_repeat('0', 64), $expN, $apply ? 'undo-apply' : 'undo-dry', "undo_of={$of}"));
        if (!$cli->tryLock($wait)) {
            $err("busy: the cost job (or another run) holds its lock after {$wait} s; nothing done, run again");
            return Cli::BUSY;
        }
        $out = [];
        $undoIds = [];
        $fromDay = null;
        try {
            $db->transaction(function () use ($db, $of, $run, $reason, $expN, $apply, $log, &$out, &$undoIds, &$fromDay): void {
                $out = [];
                $undoIds = [];
                $fromDay = null;
                $why = [];
                // H2 (round 2): this undo's own run id never used before (a fix run or an undo run).
                if ($db->value('SELECT 1 FROM receipt_cost_fix WHERE run_id = ? LIMIT 1 FOR SHARE', [$run]) !== null) {
                    throw new GrnUndoRefused(["the run id {$run} was used before (a committed fix or undo run): give a new one"]);
                }
                $fixes = $db->all("SELECT f.id, f.document_id, f.document_line, f.sku_id, CAST(f.booked_unit_cost AS CHAR) AS booked, CAST(f.unit_cost AS CHAR) AS fixed, "
                    . "d.number AS grn, s.code FROM receipt_cost_fix f JOIN document d ON d.id = f.document_id JOIN sku s ON s.id = f.sku_id WHERE f.run_id = ? AND f.kind IN ('fix', 'fix_invoice') "
                    . 'ORDER BY f.id FOR SHARE OF f', [$of]);
                foreach ($fixes as $f) {
                    $first = $db->value("SELECT MIN(COALESCE(q.created_at, l.created_at)) FROM stock_ledger l JOIN warehouse w ON w.id = l.warehouse_id LEFT JOIN stock_value_seq q "
                        . "ON q.stock_ledger_id = l.id WHERE l.document_id = ? AND l.document_line = ? AND l.sku_id = ? AND l.movement_type = 'goods_in' AND l.bucket = 'on_hand' "
                        . "AND l.qty_delta > 0 AND w.stock_owner = 'own'", [(int) $f['document_id'], (int) $f['document_line'], (int) $f['sku_id']]);
                    if ($first !== null) {
                        $day = \CW\Reports\ReportRefresh::ukDay((string) $first);
                        $fromDay = $fromDay === null || $day < $fromDay ? $day : $fromDay;
                    }
                }
                if (count($fixes) !== $expN) {
                    throw new GrnUndoRefused(['run ' . $of . ' has ' . count($fixes) . " corrections, not the {$expN} the lead's record says"]);
                }
                $bySku = [];
                foreach ($fixes as $f) {
                    $bySku[(int) $f['sku_id']][] = $f;
                }
                ksort($bySku);
                $ic = [];
                foreach (array_chunk(array_keys($bySku), 500) as $chunk) {
                    foreach ($db->all('SELECT sku_id, timeline, unit_cost_e4 FROM item_cost WHERE sku_id IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ') '
                        . 'ORDER BY sku_id FOR UPDATE', $chunk) as $r) {
                        $ic[(int) $r['sku_id']] = $r;
                    }
                }
                foreach ($fixes as $f) {
                    $now = $db->one('SELECT id, kind FROM receipt_cost_fix WHERE document_id = ? AND document_line = ? AND sku_id = ? ORDER BY id DESC LIMIT 1',
                        [(int) $f['document_id'], (int) $f['document_line'], (int) $f['sku_id']]);
                    if ($now === null || (int) $now['id'] !== (int) $f['id']) {
                        $why[] = "fix {$f['id']} ({$f['grn']} line {$f['document_line']} {$f['code']}): not the row in force of its line any more (row " . ($now['id'] ?? '-') . ', ' . ($now['kind'] ?? '-') . '): '
                            . 'undone already or corrected again since';
                    }
                    if (!isset($ic[(int) $f['sku_id']])) {
                        $why[] = "fix {$f['id']} ({$f['code']}): the item has no buying price row (item_cost)";
                    }
                }
                if ($why !== []) {
                    throw new GrnUndoRefused($why);
                }
                $caller = Caller::system(GrnFix::JOB_NAME);
                foreach ($fixes as $f) {
                    $id = $db->insert('INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, undoes_id, run_id, reason, actor) '
                        . "VALUES (?, ?, ?, 'undo', ?, NULL, ?, ?, ?, ?)", [(int) $f['document_id'], (int) $f['document_line'], (int) $f['sku_id'], $f['booked'], (int) $f['id'], $run,
                        $reason, $caller->actor]);
                    Audit::write($db, $caller, GrnFix::UNDO_ACTION, 'document', (string) $f['document_id'], null, ['run_id' => $run, 'apply_run_id' => $of, 'fix_id' => (int) $f['id'],
                        'undo_id' => (int) $id, 'grn' => $f['grn'], 'line' => (int) $f['document_line'], 'code' => $f['code'], 'sku' => (int) $f['sku_id'],
                        'from_unit_cost' => $f['fixed'], 'to_unit_cost' => $f['booked'], 'why' => $reason]);
                    $undoIds[] = (int) $id;
                }
                $engine = new CostEngine($db);
                foreach ($bySku as $sku => $fs) {
                    $oldTl = (int) $ic[$sku]['timeline'];
                    $oldKeys = array_map('strval', $db->column("SELECT source_key FROM item_cost_event WHERE sku_id = ? AND timeline = ? AND kind <> 'start'", [$sku, $oldTl]));
                    $engine->rebuild($sku);
                    $nw = (array) $db->one('SELECT timeline, unit_cost_e4 FROM item_cost WHERE sku_id = ?', [$sku]);
                    $newTl = (int) $nw['timeline'];
                    $newKeys = array_map('strval', $db->column("SELECT source_key FROM item_cost_event WHERE sku_id = ? AND timeline = ? AND kind <> 'start'", [$sku, $newTl]));
                    sort($oldKeys);
                    sort($newKeys);
                    if ($newTl <= $oldTl || $newKeys !== $oldKeys) {
                        $why[] = "{$fs[0]['code']}: the rebuilt history does not hold the old one's sources exactly";
                        continue;
                    }
                    foreach ($fs as $f) {
                        $want = ProfitMath::e4((string) $f['booked']);
                        $got = array_map('intval', $db->column("SELECT price_e4 FROM item_cost_event WHERE sku_id = ? AND timeline = ? AND kind = 'receipt' AND document_id = ? "
                            . 'AND document_line = ?', [$sku, $newTl, (int) $f['document_id'], (int) $f['document_line']]));
                        if ($got === [] || array_values(array_unique($got)) !== [$want]) {
                            $why[] = "fix {$f['id']} ({$f['grn']} line {$f['document_line']} {$f['code']}): the rebuilt history does not take it at its posted price";
                            continue;
                        }
                        $out[] = sprintf('UNDONE fix %d: %s line %d %s: unit cost %s -> %s (posted)', (int) $f['id'], $f['grn'], (int) $f['document_line'], $f['code'], $f['fixed'],
                            $f['booked']);
                    }
                    $a = $ic[$sku]['unit_cost_e4'] === null ? null : (int) $ic[$sku]['unit_cost_e4'];
                    $b = $nw['unit_cost_e4'] === null ? null : (int) $nw['unit_cost_e4'];
                    $out[] = sprintf('ITEM %s sku=%d: price now %s -> %s; timeline %d -> %d', $fs[0]['code'], $sku, GrnFix::gbp($a), GrnFix::gbp($b), $oldTl, $newTl);
                }
                if ($why !== []) {
                    throw new GrnUndoRefused($why);
                }
                foreach ($out as $o) {
                    $log->line($o); // H1 (round 2): in the log before the commit
                }
                if (!$apply) {
                    throw new GrnUndoDryRun('dry run');
                }
                $log->line('COMMITTING ' . count($undoIds) . ' undo rows, run ' . $run);
            });
        } catch (GrnUndoRefused $e) {
            $err('undo refused whole, nothing written: ' . count($e->why) . ' problem(s)');
            foreach (array_slice($e->why, 0, 200) as $w) {
                $err("  {$w}");
            }
            return Cli::USAGE;
        } catch (GrnUndoDryRun) {
            foreach ($out as $o) {
                $cli->log($o);
            }
            $say('DRY RUN: ' . $expN . ' corrections would be undone, everything ROLLED BACK (nothing written)');
            return Cli::OK;
        }
        $committed = true;
        try {
            $log->line('COMMITTED ' . count($undoIds) . ' undo rows, run ' . $run);
        } catch (\Throwable $e) {
            $logFailed ??= $e->getMessage();
        }
        foreach ($out as $o) {
            $cli->log($o);
        }
        $say('UNDO_IDS ' . implode(',', $undoIds));
        $say(sprintf('RECOST: php %s/recost_grn_prices.php --run=%s --from=%s --to=<today UK> --source=cw_cost --apply --fail-deferred', __DIR__, $run, (string) $fromDay));
        $say('UNDONE: ' . count($undoIds) . " corrections of run {$of}: now re-cost the sales (RECOST above), then check_grn_prices.php --run={$run}");
        if ($logFailed !== null) {
            $cli->error("COMMITTED, but the log could not be written whole ({$logFailed}): the receipt_cost_fix rows of run {$run} are the record (exit 5)");
            return 5;
        }
        return Cli::OK;
    }, false, true));
