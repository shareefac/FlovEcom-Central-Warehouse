<?php
// Under-priced Goods In lines -> their order price (builder G1, 8 Dec 2026; DESIGN.md; docs/decisions.md RCF1-RCF6; the owner, CW chat
// 8 Dec ~19:25 UK: "The order prices"). WRITES only with --apply. For each line of the list (--file: "GRN number<TAB>CW code<TAB>posted unit
// cost<TAB>order unit cost", GBP per CW unit, as CW stores them, at most 6 decimals) the receipt line's unit price for CW's buying prices
// becomes its order line's, through CW's own cost engine:
//   1. one receipt_cost_fix row per line (kind fix: the posted price and the order's, the order line, the run, the reason) and one audit row
//      per line (receipt_cost.fixed); the posted receipt, its lines and its stock rows are never changed; no supplier invoice, nothing owed;
//   2. CostEngine::rebuild() of each item: its whole history written again from its start, every later event kept, the corrected receipt
//      lines at the order price (CostEngine::receiptUnitCost reads the row): exactly what a receipt keyed right gives;
//   3. with --forecast: what the re-cost will then give every sale line of these items (a file, made whole before the commit), over ONE range
//      the tool works out (from the first corrected delivery's UK day to --to) and --source; the orders the re-cost would leave for now (a
//      newer snapshot waiting) counted apart; the tool prints that re-cost: recost_grn_prices.php --run=<this run> (the run's own item ids,
//      merged ones too) with the same range and sources (round 2 of 8 Dec, the final review of 6739287c: M2, M3, H3).
// ONE transaction for the whole list, the cost job's lock (CostEngine::JOB) held for the whole run (busy: exit 4, nothing done). The WHOLE
// list is refused, nothing written (exit 2), naming each problem, unless, all under the receipts' document rows (FOR UPDATE: a reversal of
// one, and any supplier invoice line or receipt link naming one, wait for this run) and the items' item_cost rows (FOR UPDATE):
//   - the run id was never used (by a fix or an undo run: H2, round 2); with --apply the list is the one the dry run was approved on
//     (--expect-sha = its sha256, checked on the bytes read: M1, round 2);
//   - every line is understood (GrnFix::parse); its receipt is a POSTED goods receipt (not reversed) made against a purchase order, with no
//     supplier invoice or credit note in CW that is not cancelled, a DRAFT too (goods_receipt_invoice, or a sinv_line naming it: M4, round 2):
//     invoice price wins there, not this tool;
//   - its CW code names an item that is not merged, on EXACTLY ONE line of the receipt, whose unit cost is EXACTLY the list's posted one (the
//     stale guard), as are all its stock rows (goods_in), and no correction of it is in force already;
//   - the order's unit cost is EXACTLY the order line's (grn_line.po_line_no's line of the same item; with none, the order's only line of the
//     item), and the slip is the one seen (the lead, 8 Dec 19:3x): the line's pack holds N > 1 units and the posted unit cost x N is the
//     order's unit cost within a penny (one item's price keyed as the pack's);
//   - the cost job has read every stock row of the line (its item's history in force holds it);
//   - each rebuilt history holds EXACTLY the old one's sources, and each corrected receipt line's events are at the order's price.
// The run is refused (exit 1, nothing written) when it passed its budget (--budget-seconds, --budget-mb), checked immediately before the
// commit. --apply needs --forecast and --expect-sha. The dry run (no --apply) does ALL of it and ROLLS IT BACK. H1 (round 2): no two of the
// run's files on one path (refused before anything); every FIXED / ITEM line (with its fix id: L1) is in the log BEFORE the commit, and a line
// that cannot be written rolls the run back (exit 3); a log line after the commit that cannot be written is said, exit 5. The timing line
// says the lock's wait, the transaction and how long the cost job's lock was held (L2). Left behind by design: the moved auto-increment
// counters, its log and its forecast file.
//
//   php fix_grn_prices.php --file=<tsv> --reason=<text> --run-id=<new id> [--log=<new file>] [--forecast=<new file> --to=YYYY-MM-DD --source=<list>]
//       [--lock-wait=<0-600 s, 120>] [--budget-seconds=<0-7200, 600>] [--budget-mb=<1-8192, 1536>] [--expect-sha=<sha256> --apply] [--db] [--admin]
//
// CW's code: $GRNFIX_ROOT (default /opt/cw-prod). Exit: 0 done (or dry run done) · 1 over budget (nothing written) · 2 usage / refused (nothing
// written) · 3 cannot run (nothing written unless "APPLIED" was printed or receipt_cost_fix rows of the run id are there) · 4 busy · 5 APPLIED
// (committed), but its log could not be written whole.
//
// CW-1267 (14 Dec 2026; docs/decisions.md RCF8; migration 0103): --with-invoice [--allow-other] is the INVOICE MODE (grnfix_invoice.php, loaded
// only then): a receipt line made from a supplier invoice final before the goods, the invoice line and the receipt line keyed wrong the same way;
// its list "GRN number<TAB>receipt line<TAB>CW code<TAB>posted unit cost<TAB>new unit cost<TAB>SINV number<TAB>invoice line[<TAB>other]";
// receipt_cost_fix rows of kind fix_invoice. Everything above stays as it was for a run without --with-invoice (--allow-other alone: refused).
declare(strict_types=1);

use CW\Audit;
use CW\Caller;
use CW\Ops\Cli;
use CW\Profit\CostEngine;
use CW\Profit\ProfitMath;
use CW\Reports\ReportRefresh;

$cwRoot = getenv('GRNFIX_ROOT');
require (is_string($cwRoot) && $cwRoot !== '' ? $cwRoot : '/opt/cw-prod') . '/vendor/autoload.php';
require __DIR__ . '/grnfix_lib.php';

final class GrnFixDryRun extends \RuntimeException
{
}

final class GrnFixOverBudget extends \RuntimeException
{
}

final class GrnFixRefused extends \RuntimeException
{
    /** @param list<string> $why */
    public function __construct(public readonly array $why)
    {
        parent::__construct('refused');
    }
}

// $singleRun false: Cli::main's own lock would return 0 ("skipped") when the cost job holds it; this tool waits for it itself and says busy, 4.
exit(Cli::main(CostEngine::JOB, ['apply', 'file:', 'reason:', 'run-id:', 'log:', 'forecast:', 'from:', 'to:', 'source:', 'expect-sha:', 'lock-wait:', 'budget-seconds:',
    'budget-mb:', 'with-invoice', 'allow-other'],
    'usage: php fix_grn_prices.php --file=<tsv> --reason=<text> --run-id=<id> [--log=<new file>] [--forecast=<new file> --to=YYYY-MM-DD --source=<list>] '
    . '[--lock-wait=<s>] [--budget-seconds=<s>] [--budget-mb=<MB>] [--expect-sha=<the approved dry run\'s list sha256> --apply] [--with-invoice [--allow-other]]',
    static function (Cli $cli, array $opts): int {
        if (array_key_exists('with-invoice', $opts)) {
            // CW-1267 (RCF8): the invoice mode, its own run (grnfix_invoice.php); the old mode below is never entered.
            require_once __DIR__ . '/grnfix_invoice.php';
            return GrnFixInvoice::main($cli, $opts);
        }
        if (array_key_exists('allow-other', $opts)) {
            throw new \InvalidArgumentException('--allow-other goes with --with-invoice');
        }
        $db = $cli->db;
        $apply = array_key_exists('apply', $opts);
        $file = is_string($opts['file'] ?? null) ? $opts['file'] : throw new \InvalidArgumentException('give --file=<tsv>');
        $reason = GrnFix::reason($opts['reason'] ?? null);
        $run = GrnFix::runId($opts['run-id'] ?? null);
        $wait = Cli::intOpt($opts, 'lock-wait', 120, 0, 600);
        $budgetS = Cli::intOpt($opts, 'budget-seconds', 600, 0, 7200);
        $budgetMb = Cli::intOpt($opts, 'budget-mb', 1536, 1, 8192);
        if (isset($opts['from'])) {
            // M2 (round 2): ONE range for the forecast and the re-cost, from the first corrected delivery's UK day, worked out by the tool.
            throw new \InvalidArgumentException('--from is not taken: the forecast and the re-cost it prints start at the first corrected delivery\'s UK day, worked out by '
                . 'the tool (give --to and --source)');
        }
        $logPath = is_string($opts['log'] ?? null) ? $opts['log'] : null;
        $forecastPath = is_string($opts['forecast'] ?? null) ? $opts['forecast'] : null;
        if (!is_file($file) || !is_readable($file) || filesize($file) > GrnFix::MAX_BYTES) {
            throw new \InvalidArgumentException('the list cannot be read (or is over 1 MB)');
        }
        GrnFix::distinctFiles($file, ['log' => $logPath, 'forecast' => $forecastPath]); // H1 (round 2): no two files of the run on one path
        $fc = null;
        if ($forecastPath !== null) {
            $fc = ['to' => GrnFix::day($opts['to'] ?? null, 'to'), 'sources' => GrnFix::sources(is_string($opts['source'] ?? null) ? $opts['source'] : '')];
        } elseif (isset($opts['to']) || isset($opts['source'])) {
            throw new \InvalidArgumentException('--to and --source go with --forecast');
        }
        if ($apply && $fc === null) {
            throw new \InvalidArgumentException('--apply needs --forecast --to --source (what the re-cost of the sales will write, made before the commit)');
        }
        $expectSha = $opts['expect-sha'] ?? null;
        if ($apply && (!is_string($expectSha) || preg_match('/^[0-9a-f]{64}$/D', $expectSha) !== 1)) {
            throw new \InvalidArgumentException('--apply needs --expect-sha=<the sha256 of the list the dry run was approved on> (M1)');
        }
        if (!$apply && $expectSha !== null) {
            throw new \InvalidArgumentException('--expect-sha goes with --apply');
        }
        $log = new GrnFixLog($logPath, GrnFixLog::testFailOn($cli->schema));
        $logFailed = null; // after the commit: a log line that could not be written (the run says so, exit 5)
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
            $log->line($m); // before the commit: throws (nothing written, exit 3)
        };
        $err = static function (string $m) use ($cli, $log, &$logFailed): void {
            $cli->error($m);
            try {
                $log->line('ERROR ' . $m);
            } catch (\Throwable $e) {
                $logFailed ??= $e->getMessage();
            }
        };
        $text = (string) file_get_contents($file);
        $sha = hash('sha256', $text);
        if ($apply && $sha !== $expectSha) {
            $cli->error('refused whole, nothing written: the list (sha256 ' . substr($sha, 0, 12) . '...) is not the list the dry run was approved on (--expect-sha '
                . substr((string) $expectSha, 0, 12) . '...)');
            return Cli::USAGE;
        }
        $p = GrnFix::parse($text);
        $say(GrnFix::header($run, $cli->schema, $sha, count($p['lines']), $apply ? 'apply' : 'dry', 'file=' . basename($file)));
        if ($p['bad'] !== []) {
            $err('list refused whole, nothing written: ' . count($p['bad']) . ' problem(s)');
            foreach (array_slice($p['bad'], 0, 200) as $b) {
                $err("  {$b}");
            }
            return Cli::USAGE;
        }
        $say(GrnFix::settingsLine($db));
        $t0 = hrtime(true);
        if (!$cli->tryLock($wait)) {
            $err("busy: the cost job (or another run) holds its lock after {$wait} s; nothing done, run again");
            return Cli::BUSY;
        }
        $tLock = hrtime(true);
        $say(sprintf('lock held (waited %d ms); working on %d lines in one transaction', intdiv($tLock - $t0, 1_000_000), count($p['lines'])));
        $out = [];
        $fixIds = [];
        $skus = [];
        $fromDay = null;
        $fcSum = null;
        $ff = null;
        $committing = false;
        $t = hrtime(true);
        $tEnd = null;
        $deadline = $t + $budgetS * 1_000_000_000;
        $left = static fn (): int => max(1, intdiv($deadline - hrtime(true), 1_000_000_000));
        try {
            $db->transaction(function () use ($db, $p, $apply, $reason, $run, $fc, $forecastPath, $budgetS, $budgetMb, $log, $t, $deadline, $left,
                &$out, &$fixIds, &$skus, &$fromDay, &$fcSum, &$ff, &$committing): void {
                $db->exec('SET SESSION innodb_lock_wait_timeout = ' . $left());
                $out = [];
                $fixIds = [];
                $skus = [];
                $fromDay = null;
                $fcSum = null;
                $ff?->discard();
                $ff = null;
                $why = [];
                $in = static fn (array $ids): string => implode(', ', array_fill(0, count($ids), '?'));
                // 0. H2 (round 2): a run id is used once (a fix run or an undo run), read under the cost job's lock held now.
                if ($db->value('SELECT 1 FROM receipt_cost_fix WHERE run_id = ? LIMIT 1 FOR SHARE', [$run]) !== null) {
                    throw new GrnFixRefused(["the run id {$run} was used before (a committed fix or undo run): give a new one"]);
                }
                // 1. The receipts, FOR UPDATE to the commit: a reversal of one, and any supplier invoice line or receipt link naming one (their
                //    foreign key takes the receipt's row), wait for this run (M4, round 2); then their orders and invoices, read locking (the newest).
                $grnNos = array_values(array_unique(array_column($p['lines'], 'grn')));
                $grns = [];
                foreach (array_chunk($grnNos, 500) as $chunk) {
                    foreach ($db->all("SELECT d.id, d.number, d.status, g.po_document_id, po.doc_type AS po_type, po.number AS po_number FROM document d "
                        . 'LEFT JOIN goods_receipt g ON g.document_id = d.id LEFT JOIN document po ON po.id = g.po_document_id '
                        . "WHERE d.doc_type = 'GRN' AND d.number IN (" . $in($chunk) . ') ORDER BY d.id FOR UPDATE OF d', $chunk) as $r) {
                        $grns[(string) $r['number']] = $r;
                    }
                }
                $invoiced = [];
                $grnIds = array_map(static fn (array $g): int => (int) $g['id'], array_values($grns));
                foreach (array_chunk($grnIds, 500) as $chunk) {
                    foreach ($db->all('SELECT r.grn_document_id AS grn, d.id, d.number FROM goods_receipt_invoice r JOIN document d ON d.id = r.sinv_document_id '
                        . 'WHERE r.grn_document_id IN (' . $in($chunk) . ') FOR SHARE', $chunk) as $r) {
                        $invoiced[(int) $r['grn']][] = (string) ($r['number'] ?? ('draft #' . $r['id']));
                    }
                    // ANY supplier invoice or credit note naming the receipt that is not cancelled: a DRAFT too (M4, round 2: posted later at the
                    // price it copied, it would move the units still on hand back down).
                    foreach ($db->all("SELECT s.grn_document_id AS grn, d.id, d.number FROM sinv_line s JOIN document d ON d.id = s.document_id "
                        . "WHERE s.grn_document_id IN (" . $in($chunk) . ") AND d.status <> 'cancelled' FOR SHARE", $chunk) as $r) {
                        $invoiced[(int) $r['grn']][] = (string) ($r['number'] ?? ('draft #' . $r['id']));
                    }
                }
                // 2. The items.
                $codes = array_values(array_unique(array_column($p['lines'], 'code')));
                $byCode = [];
                foreach (array_chunk($codes, 500) as $chunk) {
                    foreach ($db->all('SELECT id, code, merged_into_sku_id FROM sku WHERE code IN (' . $in($chunk) . ')', $chunk) as $r) {
                        $byCode[(string) $r['code']] = $r;
                    }
                }
                // 3. Each line against the receipt, its stock rows and its order line.
                $lines = [];
                foreach ($p['lines'] as $l) {
                    $tag = "line {$l['line']} ({$l['grn']} {$l['code']})";
                    $g = $grns[$l['grn']] ?? null;
                    $s = $byCode[$l['code']] ?? null;
                    if ($g === null) {
                        $why[] = "{$tag}: no goods receipt has this number";
                        continue;
                    }
                    if ($g['status'] !== 'posted') {
                        $why[] = "{$tag}: the receipt is {$g['status']}, not posted";
                        continue;
                    }
                    if ($g['po_document_id'] === null || $g['po_type'] !== 'PO') {
                        $why[] = "{$tag}: the receipt was not made against a purchase order";
                        continue;
                    }
                    if (isset($invoiced[(int) $g['id']])) {
                        $why[] = "{$tag}: the receipt has a supplier invoice or credit note in CW (" . implode(', ', array_unique($invoiced[(int) $g['id']]))
                            . '): invoice price wins there, not this tool';
                        continue;
                    }
                    if ($s === null) {
                        $why[] = "{$tag}: no CW item has this code";
                        continue;
                    }
                    if ($s['merged_into_sku_id'] !== null) {
                        $why[] = "{$tag}: the item is merged into another";
                        continue;
                    }
                    $grn = (int) $g['id'];
                    $sku = (int) $s['id'];
                    $gl = $db->all('SELECT dl.line_no, CAST(dl.unit_cost AS CHAR) AS unit_cost, dl.qty, gl.units_per_pack, gl.packs, gl.po_line_no FROM document_line dl '
                        . 'JOIN grn_line gl ON gl.document_id = dl.document_id AND gl.line_no = dl.line_no WHERE dl.document_id = ? AND dl.sku_id = ? ORDER BY dl.line_no',
                        [$grn, $sku]);
                    if (count($gl) !== 1) {
                        $why[] = "{$tag}: the item is on " . count($gl) . ' lines of the receipt, not exactly one';
                        continue;
                    }
                    $gl = $gl[0];
                    $no = (int) $gl['line_no'];
                    $tag = "line {$l['line']} ({$l['grn']} line {$no} {$l['code']})";
                    $posted = GrnFix::dbE6($gl['unit_cost']);
                    if ($posted !== $l['old']) {
                        $why[] = "{$tag}: its unit cost is " . ($posted === null ? '-' : GrnFix::gbp6($posted)) . ', not the ' . GrnFix::gbp6($l['old'])
                            . ' the list says (changed since the list was made: stale)';
                        continue;
                    }
                    $ledger = $db->all("SELECT l.id, l.qty_delta, CAST(l.unit_cost AS CHAR) AS unit_cost, l.cost_source, w.stock_owner, COALESCE(q.created_at, l.created_at) AS seq_at "
                        . 'FROM stock_ledger l JOIN warehouse w ON w.id = l.warehouse_id LEFT JOIN stock_value_seq q ON q.stock_ledger_id = l.id '
                        . "WHERE l.document_id = ? AND l.document_line = ? AND l.sku_id = ? AND l.movement_type = 'goods_in' AND l.bucket = 'on_hand' ORDER BY l.id",
                        [$grn, $no, $sku]);
                    $read = [];
                    $bad = false;
                    foreach ($ledger as $r) {
                        if (GrnFix::dbE6($r['unit_cost']) !== $posted || $r['cost_source'] !== 'document' || (int) $r['qty_delta'] <= 0) {
                            $bad = true;
                        }
                        if ($r['stock_owner'] === 'own') {
                            $read[] = (int) $r['id'];
                            $day = ReportRefresh::ukDay((string) $r['seq_at']);
                            $fromDay = $fromDay === null || $day < $fromDay ? $day : $fromDay;
                        }
                    }
                    if ($ledger === [] || $bad || $read === []) {
                        $why[] = "{$tag}: its stock rows are not goods in at its unit cost (or it booked none into our stock)";
                        continue;
                    }
                    $upp = (int) $gl['units_per_pack'];
                    // The order line: the receipt line's own, else the order's only line of the item.
                    $po = (int) $g['po_document_id'];
                    $pl = $gl['po_line_no'] !== null
                        ? $db->all('SELECT line_no, sku_id, CAST(unit_cost AS CHAR) AS unit_cost FROM document_line WHERE document_id = ? AND line_no = ?', [$po, (int) $gl['po_line_no']])
                        : $db->all('SELECT line_no, sku_id, CAST(unit_cost AS CHAR) AS unit_cost FROM document_line WHERE document_id = ? AND sku_id = ? ORDER BY line_no', [$po, $sku]);
                    if (count($pl) !== 1 || (int) $pl[0]['sku_id'] !== $sku) {
                        $why[] = "{$tag}: its order {$g['po_number']} has " . count($pl) . ' lines of the item' . ($gl['po_line_no'] !== null ? ' at the receipt line\'s order line' : '')
                            . ', not exactly one';
                        continue;
                    }
                    $order = GrnFix::dbE6($pl[0]['unit_cost']);
                    if ($order !== $l['new']) {
                        $why[] = "{$tag}: the order {$g['po_number']} line {$pl[0]['line_no']} says " . ($order === null ? '-' : GrnFix::gbp6($order)) . ', not the '
                            . GrnFix::gbp6($l['new']) . ' the list says';
                        continue;
                    }
                    if ($upp <= 1 || abs($posted * $upp - $order) > GrnFix::PENNY_E6) {
                        $why[] = "{$tag}: not the slip this list corrects (a pack of {$upp}: " . GrnFix::gbp6($posted) . " x {$upp} is not the order's "
                            . GrnFix::gbp6($order) . ' within a penny)';
                        continue;
                    }
                    $fixNow = $db->one('SELECT id, kind FROM receipt_cost_fix WHERE document_id = ? AND document_line = ? AND sku_id = ? ORDER BY id DESC LIMIT 1 FOR SHARE',
                        [$grn, $no, $sku]);
                    if ($fixNow !== null && $fixNow['kind'] === 'fix') {
                        $why[] = "{$tag}: a correction of it is in force already (receipt_cost_fix {$fixNow['id']})";
                        continue;
                    }
                    $lines[] = $l + ['grn_id' => $grn, 'no' => $no, 'sku' => $sku, 'upp' => $upp, 'qty' => (int) $gl['qty'], 'po' => $po, 'po_number' => (string) $g['po_number'],
                        'po_line' => (int) $pl[0]['line_no'], 'rows' => $read];
                }
                // 4. The items' price rows (only the cost job writes them, under the lock held now), and the cost job has read every line.
                $bySku = [];
                foreach ($lines as $l) {
                    $bySku[$l['sku']][] = $l;
                }
                ksort($bySku);
                if ($fc !== null && $fromDay !== null && $fc['to'] < $fromDay) {
                    $why[] = "--to {$fc['to']} is before the first corrected delivery's UK day {$fromDay}";
                }
                $ic = [];
                foreach (array_chunk(array_keys($bySku), 500) as $chunk) {
                    foreach ($db->all('SELECT sku_id, timeline, last_event_id, unit_cost_e4 FROM item_cost WHERE sku_id IN (' . $in($chunk) . ') ORDER BY sku_id FOR UPDATE', $chunk) as $r) {
                        $ic[(int) $r['sku_id']] = $r;
                    }
                }
                foreach ($bySku as $sku => $ls) {
                    if (!isset($ic[$sku])) {
                        $why[] = "{$ls[0]['code']}: the item has no buying price row (item_cost): the cost job has not met it yet";
                        continue;
                    }
                    $keys = array_fill_keys(array_map('strval', $db->column('SELECT source_key FROM item_cost_event WHERE sku_id = ? AND timeline = ?', [$sku, (int) $ic[$sku]['timeline']])), true);
                    foreach ($ls as $l) {
                        foreach ($l['rows'] as $row) {
                            if (!isset($keys['ledger:' . $row])) {
                                $why[] = "line {$l['line']} ({$l['grn']} line {$l['no']} {$l['code']}): the cost job has not read its stock row {$row} yet: run again after it";
                                break;
                            }
                        }
                    }
                }
                if ($why !== []) {
                    throw new GrnFixRefused($why);
                }
                // 5. The corrections and their audit rows, then each item's history written again (a fresh engine: it reads the rows just written).
                $caller = Caller::system(GrnFix::JOB_NAME);
                foreach ($lines as $i => $l) {
                    $id = $db->insert('INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, po_document_id, po_line_no, run_id, reason, actor) '
                        . "VALUES (?, ?, ?, 'fix', ?, ?, ?, ?, ?, ?, ?)", [$l['grn_id'], $l['no'], $l['sku'], GrnFix::gbp6($l['old']), GrnFix::gbp6($l['new']), $l['po'], $l['po_line'],
                        $run, $reason, $caller->actor]);
                    Audit::write($db, $caller, GrnFix::ACTION, 'document', (string) $l['grn_id'], null, ['run_id' => $run, 'fix_id' => (int) $id, 'grn' => $l['grn'], 'line' => $l['no'],
                        'code' => $l['code'], 'sku' => $l['sku'], 'old_unit_cost' => GrnFix::gbp6($l['old']), 'new_unit_cost' => GrnFix::gbp6($l['new']), 'units' => $l['qty'],
                        'units_per_pack' => $l['upp'], 'po' => $l['po_number'], 'po_line' => $l['po_line'], 'why' => $reason]);
                    $lines[$i]['fix'] = (int) $id;
                    $fixIds[] = (int) $id;
                }
                $bySku = []; // L1 (round 2): from the lines WITH their fix ids
                foreach ($lines as $l) {
                    $bySku[$l['sku']][] = $l;
                }
                ksort($bySku);
                $engine = new CostEngine($db);
                foreach ($bySku as $sku => $ls) {
                    $old = $ic[$sku];
                    $oldTl = (int) $old['timeline'];
                    $oldKeys = array_map('strval', $db->column("SELECT source_key FROM item_cost_event WHERE sku_id = ? AND timeline = ? AND kind <> 'start'", [$sku, $oldTl]));
                    try {
                        $engine->rebuild($sku);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException("{$ls[0]['code']}: the cost engine's rebuild failed, nothing written: " . $e->getMessage(), 0, $e);
                    }
                    $nw = (array) $db->one('SELECT timeline, last_event_id, unit_cost_e4 FROM item_cost WHERE sku_id = ?', [$sku]);
                    $newTl = (int) $nw['timeline'];
                    $newKeys = array_map('strval', $db->column("SELECT source_key FROM item_cost_event WHERE sku_id = ? AND timeline = ? AND kind <> 'start'", [$sku, $newTl]));
                    sort($oldKeys);
                    sort($newKeys);
                    if ($newTl <= $oldTl || $newKeys !== $oldKeys) {
                        $why[] = "{$ls[0]['code']}: the rebuilt history does not hold the old one's sources exactly (" . count($oldKeys) . ' before, ' . count($newKeys) . ' after)';
                        continue;
                    }
                    foreach ($ls as $l) {
                        $want = ProfitMath::e4(GrnFix::gbp6($l['new']));
                        $got = array_map('intval', $db->column("SELECT price_e4 FROM item_cost_event WHERE sku_id = ? AND timeline = ? AND kind = 'receipt' AND document_id = ? "
                            . 'AND document_line = ?', [$sku, $newTl, $l['grn_id'], $l['no']]));
                        if (count($got) !== count($l['rows']) || array_unique($got) !== [$want]) {
                            $why[] = "line {$l['line']} ({$l['grn']} line {$l['no']} {$l['code']}): the rebuilt history does not take it at the order's price";
                            continue;
                        }
                        $out[] = sprintf('FIXED %s line %d %s sku=%d: unit cost %s -> %s (order %s line %d); %d units, a pack of %d; fix=%s', $l['grn'], $l['no'], $l['code'],
                            $sku, GrnFix::gbp6($l['old']), GrnFix::gbp6($l['new']), $l['po_number'], $l['po_line'], $l['qty'], $l['upp'], $apply ? (string) $l['fix'] : 'dry');
                    }
                    $a = $old['unit_cost_e4'] === null ? null : (int) $old['unit_cost_e4'];
                    $b = $nw['unit_cost_e4'] === null ? null : (int) $nw['unit_cost_e4'];
                    $skus[$sku] = ['code' => $ls[0]['code'], 'before' => $a, 'after' => $b];
                    $out[] = sprintf('ITEM %s sku=%d: price now %s -> %s; timeline %d -> %d; %d later events', $ls[0]['code'], $sku, GrnFix::gbp($a), GrnFix::gbp($b), $oldTl, $newTl,
                        count($newKeys));
                }
                if ($why !== []) {
                    throw new GrnFixRefused($why);
                }
                // 6. The forecast, streamed to its file and made whole inside this transaction.
                if ($fc !== null) {
                    $ff = new GrnFixForecastFile((string) $forecastPath);
                    $ff->put('head', ['made' => gmdate('Y-m-d\TH:i:s\Z'), 'run_id' => $run, 'applied' => $apply, 'from' => $fromDay, 'to' => $fc['to'], 'sources' => $fc['sources'],
                        'items' => array_keys($skus)]);
                    $fcSum = GrnFix::forecast($db, array_keys($skus), (string) $fromDay, $fc['to'], $fc['sources'], static function (array $row) use ($ff): void {
                        $ff->put('l', $row);
                    });
                    $ff->finish($fcSum);
                }
                // 7. Each item still the item of its code and not merged, FOR SHARE to the commit.
                $db->exec('SET SESSION innodb_lock_wait_timeout = ' . $left());
                foreach (array_chunk(array_keys($skus), 500) as $chunk) {
                    foreach ($db->all('SELECT id, code, merged_into_sku_id FROM sku WHERE id IN (' . $in($chunk) . ') ORDER BY id FOR SHARE', $chunk) as $r) {
                        if ((string) $r['code'] !== $skus[(int) $r['id']]['code'] || $r['merged_into_sku_id'] !== null) {
                            $why[] = "{$skus[(int) $r['id']]['code']}: the item changed during the run (merged, or its code changed): nothing written, make the list again";
                        }
                    }
                }
                if ($why !== []) {
                    throw new GrnFixRefused($why);
                }
                // 8. The budget, immediately before the commit.
                $ms = intdiv(hrtime(true) - $t, 1_000_000);
                $mb = intdiv(memory_get_peak_usage(true), 1_048_576);
                if (hrtime(true) > $deadline || $mb > $budgetMb) {
                    throw new GrnFixOverBudget(sprintf('over budget: the transaction took %d ms (budget %d s) and %d MB (budget %d MB): nothing written', $ms, $budgetS, $mb, $budgetMb));
                }
                // H1 (round 2): what this run commits is in its log BEFORE the commit; a line that cannot be written rolls the run back.
                foreach ($out as $o) {
                    $log->line($o);
                }
                if (!$apply) {
                    throw new GrnFixDryRun('dry run');
                }
                $log->line('COMMITTING ' . count($fixIds) . ' lines, run ' . $run);
                $committing = true;
            });
            $tEnd = hrtime(true);
        } catch (GrnFixRefused $e) {
            $ff?->discard();
            $err('refused whole, nothing written: ' . count($e->why) . ' problem(s)');
            foreach (array_slice($e->why, 0, 200) as $w) {
                $err("  {$w}");
            }
            if (count($e->why) > 200) {
                $err('  ... ' . (count($e->why) - 200) . ' more');
            }
            return Cli::USAGE;
        } catch (GrnFixOverBudget $e) {
            $ff?->discard();
            $err($e->getMessage());
            return Cli::PROBLEM;
        } catch (GrnFixDryRun) {
            // rolled back: nothing written (the forecast file stays: it is the dry run's figures)
            $tEnd = hrtime(true);
        } catch (\Throwable $e) {
            if (!$committing) {
                $ff?->discard();
            }
            $err('stopped: ' . Cli::describe($e) . ($apply ? " (nothing written unless receipt_cost_fix rows of run {$run} are there)" : ' (nothing written)'));
            throw $e;
        }
        if ($apply) {
            $committed = true; // from here a log line that cannot be written is said, never thrown (the run IS committed)
            try {
                $log->line('COMMITTED ' . count($fixIds) . ' lines, run ' . $run . ' at ' . gmdate('Y-m-d\TH:i:s\Z'));
            } catch (\Throwable $e) {
                $logFailed ??= $e->getMessage();
            }
        }
        foreach ($out as $o) {
            $cli->log($o); // in the log already, before the commit
        }
        $to = $fc['to'] ?? '<today UK>';
        $src = implode(',', $fc['sources'] ?? ['cw_cost']);
        $up = count(array_filter($skus, static fn (array $s): bool => ($s['after'] ?? -1) > ($s['before'] ?? -1)));
        $say(sprintf('items: %d, %d now dearer, %d the same or cheaper; the first corrected delivery\'s UK day: %s', count($skus), $up, count($skus) - $up, (string) $fromDay));
        // M2, H3 (round 2): the re-cost is of THIS run's own item ids (merged ones too), over the forecast's own range and sources.
        $say(sprintf('RECOST: php %s/recost_grn_prices.php --run=%s --from=%s --to=%s --source=%s --apply --fail-deferred', __DIR__, $run, (string) $fromDay, $to, $src));
        if ($fcSum !== null) {
            foreach ($fcSum['moves'] as $k => $v) {
                $say("forecast {$k}: {$v} lines");
            }
            $say(sprintf('forecast: %d orders, %d lines would be re-costed (cost %s -> %s GBP), %d lines pending (left for the cost job); %d orders deferred (a newer '
                . 'snapshot waits for the money job, or none to work from: %d lines; re-cost again after it); from %s to %s; written to %s', $fcSum['orders'], $fcSum['lines'],
                number_format($fcSum['cost_before'] / 100, 2, '.', ''), number_format($fcSum['cost_after'] / 100, 2, '.', ''), $fcSum['pending'], $fcSum['deferred'],
                $fcSum['deferred_lines'], (string) $fromDay, $to, basename((string) $forecastPath)));
        }
        // L2 (round 2): how long the cost job was held off, not only the wait for its lock.
        $now = hrtime(true);
        $say(sprintf('timing: lock waited %d ms; transaction %d ms; the cost job\'s lock held %d ms; peak memory %d MB; budget %d s / %d MB', intdiv($tLock - $t0, 1_000_000),
            intdiv(($tEnd ?? $now) - $t, 1_000_000), intdiv($now - $tLock, 1_000_000), intdiv(memory_get_peak_usage(true), 1_048_576), $budgetS, $budgetMb));
        if ($apply) {
            $say('FIX_IDS ' . implode(',', $fixIds));
            $say('APPLIED: ' . count($fixIds) . ' lines, run ' . $run);
            if ($logFailed !== null) {
                $cli->error("COMMITTED, but the log could not be written whole ({$logFailed}): the receipt_cost_fix rows of run {$run} are the record (exit 5)");
                return 5;
            }
            return Cli::OK;
        }
        $say('DRY RUN: ' . count($p['lines']) . ' lines worked out, everything ROLLED BACK (nothing written)');
        return Cli::OK;
    }, false, true));
