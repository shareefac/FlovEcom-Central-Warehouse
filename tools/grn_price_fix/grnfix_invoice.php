<?php
// CW-1267 (14 Dec 2026; DESIGN.md "Invoice mode"; docs/decisions.md RCF8; migration 0103): fix_grn_prices.php --with-invoice. The owner, CW chat
// 14 Dec 2026 ~23:3x UK: "Fix them", then "Yes, build it". A receipt line made from a supplier invoice that was final before the goods, where
// the invoice line AND the receipt line were keyed wrong the same way (one item's price keyed as the price of a pack of N: 10 packs x 5 at £2.90
// = 50 units at 58p for 2 boxes of 5 = 10 pods at £2.90; the money right, the unit price 1/N): its unit price for CW's buying prices becomes the
// list's, over the invoice's ("invoice price wins" would otherwise take the invoice line's price back), through CW's own cost engine:
//   1. one receipt_cost_fix row per line, kind fix_invoice (the posted price, the new one, the invoice and its line, the run, the reason) and one
//      audit row per line (receipt_cost.invoice_fixed); the posted receipt, its stock rows, the invoice, its lines, its totals and what is
//      owed are never changed;
//   2. CostEngine::rebuild() of each item (CostEngine::receiptBasis takes the row's price for the units of the invoice line it names);
//   3. with --forecast: what the re-cost will then give every sale line of these items, as the old mode (one range from the first corrected
//      delivery's UK day to --to, --source), and the re-cost to run: recost_grn_prices.php --run=<this run>.
// Loaded by fix_grn_prices.php only with --with-invoice (its exception classes and grnfix_lib.php are loaded first); the old mode never reads it.
//
// The list (--file): "GRN number<TAB>receipt line<TAB>CW code<TAB>posted unit cost<TAB>new unit cost<TAB>SINV number<TAB>invoice line" and, only
// for a line whose new price is not the slip's, an 8th column "other" (refused unless --allow-other). Read strictly (GrnFixInvoice::parse).
// ONE transaction, the cost job's lock held for the whole run (busy: exit 4). The WHOLE list is refused, nothing written (exit 2), naming each
// problem, unless, under the invoices' and the receipts' document rows (FOR UPDATE, in that order: a reversal of either, and a credit note made against the
// invoice, wait for this run) and the items' item_cost rows (FOR UPDATE), EVERY line:
//   - the receipt is a POSTED goods receipt (not reversed) whose goods_receipt_invoice names EXACTLY the list's invoice (a receipt made from
//     it: "no invoice link" otherwise: an invoice made from a receipt after the goods is refused here);
//   - the invoice is a POSTED supplier invoice (not reversed, not cancelled, not a draft, not a copy of an ERPNext invoice) of goods lines
//     only (a carriage, duty, service or other line is spread into its landed price, which this row would replace);
//   - the receipt line is the list's line, of the list's item (not merged), the item on no other line of the receipt; its unit cost is
//     EXACTLY the list's posted one (stale guard), as are all its stock rows (goods in), some of them into our stock;
//   - the invoice line is the list's line: a goods line of the same item, naming no delivery (its goods were on their way: an arrival row), the
//     item on no other line of the invoice; its unit cost EXACTLY the receipt line's posted one, with the same units a pack, pack price and
//     units (both keyed wrong the same way), and its landed price (CostEngine::landed) that price too;
//   - no credit note that is not cancelled (a draft too) credits that invoice line; no receipt-of-the-rest row (invoice_arrival_rest) names
//     that invoice line or the receipt; no other invoice that is not cancelled bills the receipt line;
//   - the new price is the slip's: the receipt line's pack price, a pack of N > 1, and the posted unit cost x N within 0.0001; a line marked
//     "other" skips that only with --allow-other (and its new price must differ from the posted one);
//   - no correction of the line is in force (its newest receipt_cost_fix row is none or an undo);
//   - the cost job has read every stock row of the line, each a receipt priced from exactly that invoice line at the posted price;
//   - each rebuilt history holds EXACTLY the old one's sources, and each corrected line's receipt events are at the new price.
// Then the same as the old mode: the forecast, the item check, the budget immediately before the commit, the log before the commit, the dry
// run (no --apply) rolls everything back. The way back: undo_grn_prices.php --of-run (it undoes fix_invoice rows like fix rows).
declare(strict_types=1);

use CW\Audit;
use CW\Caller;
use CW\Ops\Cli;
use CW\Profit\CostEngine;
use CW\Profit\ProfitMath;
use CW\Reports\ReportRefresh;

final class GrnFixInvoice
{
    public const ACTION = 'receipt_cost.invoice_fixed';
    /** 0.0001 GBP in GBP x 1,000,000: the slip check (posted unit cost x units a pack = the new unit cost). */
    public const SLIP_E6 = 100;

    /**
     * The invoice-mode list read whole. Every line: seven columns split by one TAB (an eighth, exactly "other", marks a line whose new price is
     * not the slip's): a receipt number (GRN- and 6 to 9 digits), its line (1 to 999999, no leading zero), a CW code (CW- and 6 to 9 digits), the
     * unit cost the line was posted with and the new unit cost (GrnFix::e6 shapes), an invoice number (SINV- and 6 to 9 digits) and its line.
     * A slip line's new unit cost is above the posted one; an "other" line's differs from it. A receipt line or an invoice line once. Line ends
     * are LF; a CR anywhere, a byte order mark, a blank line (but one final LF), more than GrnFix::MAX_LINES lines: refused. Nothing is trimmed;
     * no header line. A refusal names the line and the column, never the cell.
     *
     * @return array{lines: list<array{line: int, grn: string, no: int, code: string, old: int, new: int, sinv: string, inv_line: int, other: bool}>, bad: list<string>}
     */
    public static function parse(string $text): array
    {
        $bad = [];
        if ($text === '' || $text === "\n") {
            return ['lines' => [], 'bad' => ['the file has no line']];
        }
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $bad[] = 'line 1: starts with a byte order mark';
        }
        $rows = explode("\n", $text);
        if (end($rows) === '') {
            array_pop($rows);
        }
        if (count($rows) > GrnFix::MAX_LINES) {
            return ['lines' => [], 'bad' => ['the file has more than ' . GrnFix::MAX_LINES . ' lines']];
        }
        $lines = [];
        $seenGrn = [];
        $seenInv = [];
        $lineNo = static fn (string $s): ?int => preg_match('/^[1-9][0-9]{0,5}$/D', $s) === 1 ? (int) $s : null;
        foreach ($rows as $i => $row) {
            $n = $i + 1;
            if (str_contains($row, "\r")) {
                $bad[] = "line {$n}: has a carriage return (the file must end its lines with LF only)";
                continue;
            }
            if ($row === '') {
                $bad[] = "line {$n}: is blank";
                continue;
            }
            $f = explode("\t", $row);
            if (count($f) !== 7 && count($f) !== 8) {
                $bad[] = "line {$n}: has " . count($f) . ' columns, not 7 (or 8 with "other")';
                continue;
            }
            $ok = true;
            if (preg_match('/^GRN-[0-9]{6,9}$/D', $f[0]) !== 1) {
                $bad[] = "line {$n} column 1: not a receipt number (GRN-000123)";
                $ok = false;
            }
            $no = $lineNo($f[1]);
            if ($no === null) {
                $bad[] = "line {$n} column 2: not a receipt line number";
                $ok = false;
            }
            if (preg_match('/^CW-[0-9]{6,9}$/D', $f[2]) !== 1) {
                $bad[] = "line {$n} column 3: not a CW code";
                $ok = false;
            }
            $old = GrnFix::e6($f[3]);
            if ($old === null) {
                $bad[] = "line {$n} column 4: not a unit cost (GBP, at most 6 decimals, no sign)";
                $ok = false;
            }
            $new = GrnFix::e6($f[4]);
            if ($new === null) {
                $bad[] = "line {$n} column 5: not a unit cost (GBP, at most 6 decimals, no sign)";
                $ok = false;
            }
            if (preg_match('/^SINV-[0-9]{6,9}$/D', $f[5]) !== 1) {
                $bad[] = "line {$n} column 6: not a supplier invoice number (SINV-000123)";
                $ok = false;
            }
            $invLine = $lineNo($f[6]);
            if ($invLine === null) {
                $bad[] = "line {$n} column 7: not an invoice line number";
                $ok = false;
            }
            $other = count($f) === 8;
            if ($other && $f[7] !== 'other') {
                $bad[] = "line {$n} column 8: only the word other may stand there";
                $ok = false;
            }
            if (!$ok) {
                continue;
            }
            if (!$other && $new <= $old) {
                $bad[] = "line {$n}: the new unit cost is not above the posted one (the slip: one item's price keyed as a pack's; mark another case other)";
                continue;
            }
            if ($other && $new === $old) {
                $bad[] = "line {$n}: the new unit cost is the posted one";
                continue;
            }
            $kg = $f[0] . "\t" . $no;
            $ki = $f[5] . "\t" . $invLine;
            if (isset($seenGrn[$kg])) {
                $bad[] = "line {$n}: its receipt and line are on line {$seenGrn[$kg]} too";
                continue;
            }
            if (isset($seenInv[$ki])) {
                $bad[] = "line {$n}: its invoice and line are on line {$seenInv[$ki]} too";
                continue;
            }
            $seenGrn[$kg] = $n;
            $seenInv[$ki] = $n;
            $lines[] = ['line' => $n, 'grn' => $f[0], 'no' => (int) $no, 'code' => $f[2], 'old' => (int) $old, 'new' => (int) $new, 'sinv' => $f[5], 'inv_line' => (int) $invLine,
                'other' => $other];
        }
        if ($bad === [] && $lines === []) {
            $bad[] = 'the file has no line';
        }
        return ['lines' => $lines, 'bad' => $bad];
    }

    /**
     * The invoice mode of fix_grn_prices.php (the whole run). $opts are Cli::main's (strict) options.
     *
     * @param array<string, mixed> $opts
     */
    public static function main(Cli $cli, array $opts): int
    {
        $db = $cli->db;
        $apply = array_key_exists('apply', $opts);
        $allowOther = array_key_exists('allow-other', $opts);
        $file = is_string($opts['file'] ?? null) ? $opts['file'] : throw new \InvalidArgumentException('give --file=<tsv>');
        $reason = GrnFix::reason($opts['reason'] ?? null);
        $run = GrnFix::runId($opts['run-id'] ?? null);
        $wait = Cli::intOpt($opts, 'lock-wait', 120, 0, 600);
        $budgetS = Cli::intOpt($opts, 'budget-seconds', 600, 0, 7200);
        $budgetMb = Cli::intOpt($opts, 'budget-mb', 1536, 1, 8192);
        if (isset($opts['from'])) {
            throw new \InvalidArgumentException('--from is not taken: the forecast and the re-cost it prints start at the first corrected delivery\'s UK day, worked out by '
                . 'the tool (give --to and --source)');
        }
        $logPath = is_string($opts['log'] ?? null) ? $opts['log'] : null;
        $forecastPath = is_string($opts['forecast'] ?? null) ? $opts['forecast'] : null;
        if (!is_file($file) || !is_readable($file) || filesize($file) > GrnFix::MAX_BYTES) {
            throw new \InvalidArgumentException('the list cannot be read (or is over 1 MB)');
        }
        GrnFix::distinctFiles($file, ['log' => $logPath, 'forecast' => $forecastPath]);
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
        $text = (string) file_get_contents($file);
        $sha = hash('sha256', $text);
        if ($apply && $sha !== $expectSha) {
            $cli->error('refused whole, nothing written: the list (sha256 ' . substr($sha, 0, 12) . '...) is not the list the dry run was approved on (--expect-sha '
                . substr((string) $expectSha, 0, 12) . '...)');
            return Cli::USAGE;
        }
        $p = self::parse($text);
        $say(GrnFix::header($run, $cli->schema, $sha, count($p['lines']), $apply ? 'apply' : 'dry', 'file=' . basename($file) . ' with-invoice' . ($allowOther ? ' allow-other' : '')));
        $others = count(array_filter($p['lines'], static fn (array $l): bool => $l['other']));
        if ($p['bad'] === [] && $others > 0 && !$allowOther) {
            $p['bad'][] = "{$others} line(s) say other (a new price that is not the slip's): give --allow-other if that is meant";
        }
        if ($p['bad'] === [] && $others === 0 && $allowOther) {
            $p['bad'][] = '--allow-other is given but no line says other';
        }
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
        $say(sprintf('lock held (waited %d ms); working on %d lines in one transaction (with their invoices)', intdiv($tLock - $t0, 1_000_000), count($p['lines'])));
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
                // 0. A run id is used once (a fix run or an undo run), read under the cost job's lock held now.
                if ($db->value('SELECT 1 FROM receipt_cost_fix WHERE run_id = ? LIMIT 1 FOR SHARE', [$run]) !== null) {
                    throw new GrnFixRefused(["the run id {$run} was used before (a committed fix or undo run): give a new one"]);
                }
                // 1. The invoices, then the receipts (the order an invoice's reversal takes them: Documents::reverse, then InvoiceMatch::lockReceipts),
                //    FOR UPDATE to the commit: a reversal of either, and a credit note made against an invoice (its foreign key takes the invoice's
                //    row), wait for this run.
                $sinvNos = array_values(array_unique(array_column($p['lines'], 'sinv')));
                $invs = [];
                foreach (array_chunk($sinvNos, 500) as $chunk) {
                    foreach ($db->all("SELECT d.id, d.number, d.status, si.kind, si.origin FROM document d JOIN supplier_invoice si ON si.document_id = d.id "
                        . "WHERE d.doc_type = 'SINV' AND d.number IN (" . $in($chunk) . ') ORDER BY d.id FOR UPDATE OF d', $chunk) as $r) {
                        $invs[(string) $r['number']] = $r;
                    }
                }
                $grnNos = array_values(array_unique(array_column($p['lines'], 'grn')));
                $grns = [];
                foreach (array_chunk($grnNos, 500) as $chunk) {
                    foreach ($db->all("SELECT d.id, d.number, d.status, gri.sinv_document_id, sd.number AS sinv_number FROM document d LEFT JOIN goods_receipt_invoice gri "
                        . "ON gri.grn_document_id = d.id LEFT JOIN document sd ON sd.id = gri.sinv_document_id WHERE d.doc_type = 'GRN' AND d.number IN (" . $in($chunk) . ') '
                        . 'ORDER BY d.id FOR UPDATE OF d', $chunk) as $r) {
                        $grns[(string) $r['number']] = $r;
                    }
                }
                $reversed = [];
                $ids = [...array_map(static fn (array $g): int => (int) $g['id'], array_values($grns)), ...array_map(static fn (array $v): int => (int) $v['id'], array_values($invs))];
                foreach (array_chunk($ids, 500) as $chunk) {
                    foreach ($db->column("SELECT reverses_id FROM document WHERE reverses_id IN (" . $in($chunk) . ") AND status <> 'cancelled' FOR SHARE", $chunk) as $r) {
                        $reversed[(int) $r] = true;
                    }
                }
                $charges = [];
                foreach (array_chunk(array_map(static fn (array $v): int => (int) $v['id'], array_values($invs)), 500) as $chunk) {
                    foreach ($db->all("SELECT document_id, COUNT(*) AS n FROM sinv_line WHERE document_id IN (" . $in($chunk) . ") AND kind <> 'goods' GROUP BY document_id", $chunk) as $r) {
                        $charges[(int) $r['document_id']] = (int) $r['n'];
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
                $engine = new CostEngine($db);
                $landedOf = [];
                // 3. Each line against its receipt, its stock rows and its invoice line.
                $lines = [];
                foreach ($p['lines'] as $l) {
                    $tag = "line {$l['line']} ({$l['grn']} line {$l['no']} {$l['code']}; {$l['sinv']} line {$l['inv_line']})";
                    $g = $grns[$l['grn']] ?? null;
                    $v = $invs[$l['sinv']] ?? null;
                    $s = $byCode[$l['code']] ?? null;
                    if ($g === null) {
                        $why[] = "{$tag}: no goods receipt has this number";
                        continue;
                    }
                    if ($v === null || $v['kind'] !== 'invoice') {
                        $why[] = "{$tag}: no supplier invoice has this number";
                        continue;
                    }
                    $inv = (int) $v['id'];
                    if ($v['status'] !== 'posted' || isset($reversed[$inv])) {
                        $why[] = "{$tag}: the invoice is " . (isset($reversed[$inv]) ? 'reversed (a reversal names it)' : str_replace('_', ' ', (string) $v['status'])) . ', not posted';
                        continue;
                    }
                    if ($v['origin'] === 'erpnext') {
                        $why[] = "{$tag}: the invoice is a copy of an ERPNext invoice (the cost engine never reads it)";
                        continue;
                    }
                    if ($g['status'] !== 'posted' || isset($reversed[(int) $g['id']])) {
                        $why[] = "{$tag}: the receipt is " . (isset($reversed[(int) $g['id']]) ? 'taken back (a reversal names it)' : $g['status']) . ', not posted';
                        continue;
                    }
                    if ($g['sinv_document_id'] === null) {
                        $why[] = "{$tag}: the receipt was not made from a supplier invoice (no invoice link, goods_receipt_invoice): not this mode";
                        continue;
                    }
                    if ((int) $g['sinv_document_id'] !== (int) $v['id']) {
                        $why[] = "{$tag}: the receipt was made from " . ($g['sinv_number'] ?? ('invoice #' . $g['sinv_document_id'])) . ", not {$l['sinv']}";
                        continue;
                    }
                    if (($charges[$inv] ?? 0) > 0) {
                        $why[] = "{$tag}: the invoice has {$charges[$inv]} carriage, duty, service or other line(s): their share is in its landed price, which this would replace";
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
                    $no = $l['no'];
                    $gl = $db->one('SELECT dl.sku_id, CAST(dl.unit_cost AS CHAR) AS unit_cost, dl.qty, gl.units_per_pack, gl.packs, CAST(gl.pack_price AS CHAR) AS pack_price '
                        . 'FROM document_line dl JOIN grn_line gl ON gl.document_id = dl.document_id AND gl.line_no = dl.line_no WHERE dl.document_id = ? AND dl.line_no = ?', [$grn, $no]);
                    if ($gl === null || (int) $gl['sku_id'] !== $sku) {
                        $why[] = "{$tag}: the receipt has no line {$no} of this item";
                        continue;
                    }
                    $onLines = (int) $db->value('SELECT COUNT(*) FROM document_line WHERE document_id = ? AND sku_id = ?', [$grn, $sku]);
                    if ($onLines !== 1) {
                        $why[] = "{$tag}: the item is on {$onLines} lines of the receipt, not exactly one";
                        continue;
                    }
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
                    $first = null;
                    foreach ($ledger as $r) {
                        if (GrnFix::dbE6($r['unit_cost']) !== $posted || $r['cost_source'] !== 'document' || (int) $r['qty_delta'] <= 0) {
                            $bad = true;
                        }
                        if ($r['stock_owner'] === 'own') {
                            $read[] = (int) $r['id'];
                            $day = ReportRefresh::ukDay((string) $r['seq_at']);
                            $first = $first === null || $day < $first ? $day : $first;
                        }
                    }
                    if ($ledger === [] || $bad || $read === []) {
                        $why[] = "{$tag}: its stock rows are not goods in at its unit cost (or it booked none into our stock)";
                        continue;
                    }
                    // The invoice line: a goods line of the same item that named no delivery (its goods were on their way: an arrival row).
                    $il = $db->one('SELECT dl.sku_id, CAST(dl.unit_cost AS CHAR) AS unit_cost, dl.qty, sl.kind, sl.units_per_pack, sl.packs, CAST(sl.pack_price AS CHAR) AS pack_price, '
                        . 'sl.grn_document_id, sl.credit_of_line_no FROM document_line dl JOIN sinv_line sl ON sl.document_id = dl.document_id AND sl.line_no = dl.line_no '
                        . 'WHERE dl.document_id = ? AND dl.line_no = ?', [$inv, $l['inv_line']]);
                    if ($il === null || $il['kind'] !== 'goods' || $il['credit_of_line_no'] !== null) {
                        $why[] = "{$tag}: the invoice has no goods line {$l['inv_line']}";
                        continue;
                    }
                    if ((int) $il['sku_id'] !== $sku) {
                        $why[] = "{$tag}: the invoice line is another item";
                        continue;
                    }
                    if ($il['grn_document_id'] !== null) {
                        $why[] = "{$tag}: the invoice line bills a named delivery (an invoice after the goods): not this mode";
                        continue;
                    }
                    $invLines = (int) $db->value('SELECT COUNT(*) FROM document_line WHERE document_id = ? AND sku_id = ?', [$inv, $sku]);
                    if ($invLines !== 1) {
                        $why[] = "{$tag}: the item is on {$invLines} lines of the invoice, not exactly one";
                        continue;
                    }
                    if ($db->value('SELECT 1 FROM invoice_arrival WHERE sinv_document_id = ? AND line_no = ? AND sku_id = ?', [$inv, $l['inv_line'], $sku]) === null) {
                        $why[] = "{$tag}: the invoice line has no arrival row (its goods were never on their way)";
                        continue;
                    }
                    // Nothing else touches that invoice line or the receipt line: no credit note (a draft too), no receipt of the rest, no other invoice.
                    $credits = array_map('strval', $db->column("SELECT COALESCE(d.number, CONCAT('draft #', d.id)) FROM supplier_invoice c JOIN document d ON d.id = c.document_id "
                        . "JOIN sinv_line cl ON cl.document_id = c.document_id WHERE c.credits_document_id = ? AND cl.credit_of_line_no = ? AND d.status <> 'cancelled' FOR SHARE",
                        [$inv, $l['inv_line']]));
                    if ($credits !== []) {
                        $why[] = "{$tag}: a credit note credits the invoice line (" . implode(', ', array_unique($credits)) . '): not this tool';
                        continue;
                    }
                    if ($db->value('SELECT 1 FROM invoice_arrival_rest WHERE (sinv_document_id = ? AND line_no = ?) OR document_id = ? LIMIT 1 FOR SHARE', [$inv, $l['inv_line'], $grn]) !== null) {
                        $why[] = "{$tag}: a receipt of the rest (invoice_arrival_rest) names the invoice line or the receipt: not this tool";
                        continue;
                    }
                    $billed = array_map('strval', $db->column("SELECT COALESCE(d.number, CONCAT('draft #', d.id)) FROM sinv_line s JOIN document d ON d.id = s.document_id "
                        . "WHERE s.grn_document_id = ? AND s.grn_line_no = ? AND d.status <> 'cancelled' FOR SHARE", [$grn, $no]));
                    if ($billed !== []) {
                        $why[] = "{$tag}: another invoice or credit note bills the receipt line (" . implode(', ', array_unique($billed)) . '): invoice price wins there';
                        continue;
                    }
                    // Both keyed wrong the same way: the same unit cost, units a pack, pack price and units.
                    $ilPack = GrnFix::dbE6($il['pack_price']); // DECIMAL(14,4): "2.9000"
                    $glPack = GrnFix::dbE6($gl['pack_price']);
                    if (GrnFix::dbE6($il['unit_cost']) !== $posted || (int) $il['units_per_pack'] !== (int) $gl['units_per_pack'] || $ilPack === null || $ilPack !== $glPack
                        || (int) $il['qty'] !== (int) $gl['qty']) {
                        $why[] = sprintf('%s: the invoice line (%d units, %d packs of %d at %s, %s a unit) is not the receipt line (%d units, %d packs of %d at %s, %s a unit): '
                            . 'not keyed the same way', $tag, (int) $il['qty'], (int) $il['packs'], (int) $il['units_per_pack'], (string) $il['pack_price'], (string) $il['unit_cost'],
                            (int) $gl['qty'], (int) $gl['packs'], (int) $gl['units_per_pack'], (string) $gl['pack_price'], (string) $gl['unit_cost']);
                        continue;
                    }
                    $landedOf[$inv] ??= $engine->landed($inv);
                    $landed = null;
                    foreach ($landedOf[$inv] as $x) {
                        $landed = $x['line_no'] === $l['inv_line'] ? $x['price_e4'] : $landed;
                    }
                    if ($landed !== ProfitMath::e4(GrnFix::gbp6($posted))) {
                        $why[] = "{$tag}: the invoice line's landed price is " . GrnFix::gbp($landed) . ', not its unit cost ' . GrnFix::gbp6($posted);
                        continue;
                    }
                    $upp = (int) $gl['units_per_pack'];
                    if (!$l['other'] && ($upp <= 1 || $glPack !== $l['new'] || abs($posted * $upp - $l['new']) > self::SLIP_E6)) {
                        $why[] = "{$tag}: not the slip this mode corrects (a pack of {$upp} at " . (string) $gl['pack_price'] . ': the new unit cost ' . GrnFix::gbp6($l['new'])
                            . ' must be the pack price and ' . GrnFix::gbp6($posted) . " x {$upp} within 0.0001; mark another case other)";
                        continue;
                    }
                    $fixNow = $db->one('SELECT id, kind FROM receipt_cost_fix WHERE document_id = ? AND document_line = ? AND sku_id = ? ORDER BY id DESC LIMIT 1 FOR SHARE',
                        [$grn, $no, $sku]);
                    if ($fixNow !== null && $fixNow['kind'] !== 'undo') {
                        $why[] = "{$tag}: a correction of it is in force already (receipt_cost_fix {$fixNow['id']}, {$fixNow['kind']})";
                        continue;
                    }
                    $fromDay = $fromDay === null || $first < $fromDay ? $first : $fromDay;
                    $lines[] = $l + ['grn_id' => $grn, 'sku' => $sku, 'upp' => $upp, 'packs' => (int) $gl['packs'], 'pack' => (string) $gl['pack_price'], 'qty' => (int) $gl['qty'],
                        'inv' => $inv, 'rows' => $read];
                }
                // 4. The items' price rows (only the cost job writes them, under the lock held now), and the cost job has read every line, each a
                //    receipt priced from exactly that invoice line at the posted price.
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
                    $ev = [];
                    foreach ($db->all("SELECT source_key, kind, price_e4, ref_document_id, ref_line FROM item_cost_event WHERE sku_id = ? AND timeline = ? AND source_key LIKE 'ledger:%'",
                        [$sku, (int) $ic[$sku]['timeline']]) as $e) {
                        $ev[(string) $e['source_key']] = $e;
                    }
                    foreach ($ls as $l) {
                        $want = ProfitMath::e4(GrnFix::gbp6($l['old']));
                        foreach ($l['rows'] as $row) {
                            $e = $ev['ledger:' . $row] ?? null;
                            if ($e === null) {
                                $why[] = "line {$l['line']} ({$l['grn']} line {$l['no']} {$l['code']}): the cost job has not read its stock row {$row} yet: run again after it";
                                break;
                            }
                            if ($e['kind'] !== 'receipt' || $e['ref_document_id'] === null || (int) $e['ref_document_id'] !== $l['inv'] || (int) $e['ref_line'] !== $l['inv_line']
                                || (int) $e['price_e4'] !== $want) {
                                $why[] = "line {$l['line']} ({$l['grn']} line {$l['no']} {$l['code']}): the cost job did not price its stock row {$row} from {$l['sinv']} line "
                                    . "{$l['inv_line']} at " . GrnFix::gbp($want) . ' (its event: ' . $e['kind'] . ' at ' . GrnFix::gbp($e['price_e4'] === null ? null : (int) $e['price_e4']) . ')';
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
                    $id = $db->insert('INSERT INTO receipt_cost_fix (document_id, document_line, sku_id, kind, booked_unit_cost, unit_cost, sinv_document_id, sinv_line_no, run_id, '
                        . "reason, actor) VALUES (?, ?, ?, 'fix_invoice', ?, ?, ?, ?, ?, ?, ?)", [$l['grn_id'], $l['no'], $l['sku'], GrnFix::gbp6($l['old']), GrnFix::gbp6($l['new']),
                            $l['inv'], $l['inv_line'], $run, $reason, $caller->actor]);
                    Audit::write($db, $caller, self::ACTION, 'document', (string) $l['grn_id'], null, ['run_id' => $run, 'fix_id' => (int) $id, 'kind' => 'fix_invoice',
                        'grn' => $l['grn'], 'line' => $l['no'], 'code' => $l['code'], 'sku' => $l['sku'], 'old_unit_cost' => GrnFix::gbp6($l['old']),
                        'new_unit_cost' => GrnFix::gbp6($l['new']), 'units' => $l['qty'], 'packs' => $l['packs'], 'units_per_pack' => $l['upp'], 'pack_price' => $l['pack'],
                        'invoice' => $l['sinv'], 'invoice_line' => $l['inv_line'], 'other' => $l['other'], 'why' => $reason]);
                    $lines[$i]['fix'] = (int) $id;
                    $fixIds[] = (int) $id;
                }
                $bySku = [];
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
                        if (count($got) !== count($l['rows']) || array_values(array_unique($got)) !== [$want]) {
                            $why[] = "line {$l['line']} ({$l['grn']} line {$l['no']} {$l['code']}): the rebuilt history does not take it at the new price";
                            continue;
                        }
                        $out[] = sprintf('FIXED %s line %d %s sku=%d: unit cost %s -> %s over invoice %s line %d (it says %s a unit too); %d units, %d packs of %d at %s%s; fix=%s',
                            $l['grn'], $l['no'], $l['code'], $sku, GrnFix::gbp6($l['old']), GrnFix::gbp6($l['new']), $l['sinv'], $l['inv_line'], GrnFix::gbp6($l['old']), $l['qty'],
                            $l['packs'], $l['upp'], $l['pack'], $l['other'] ? '; OTHER (not the slip: --allow-other)' : '', $apply ? (string) $l['fix'] : 'dry');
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
                        'items' => array_keys($skus), 'mode' => 'with-invoice']);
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
            $tEnd = hrtime(true);
        } catch (\Throwable $e) {
            if (!$committing) {
                $ff?->discard();
            }
            $err('stopped: ' . Cli::describe($e) . ($apply ? " (nothing written unless receipt_cost_fix rows of run {$run} are there)" : ' (nothing written)'));
            throw $e;
        }
        if ($apply) {
            $committed = true;
            try {
                $log->line('COMMITTED ' . count($fixIds) . ' lines, run ' . $run . ' at ' . gmdate('Y-m-d\TH:i:s\Z'));
            } catch (\Throwable $e) {
                $logFailed ??= $e->getMessage();
            }
        }
        foreach ($out as $o) {
            $cli->log($o);
        }
        $to = $fc['to'] ?? '<today UK>';
        $src = implode(',', $fc['sources'] ?? ['cw_cost']);
        $up = count(array_filter($skus, static fn (array $s): bool => ($s['after'] ?? -1) > ($s['before'] ?? -1)));
        $say(sprintf('items: %d, %d now dearer, %d the same or cheaper; the first corrected delivery\'s UK day: %s', count($skus), $up, count($skus) - $up, (string) $fromDay));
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
        $now = hrtime(true);
        $say(sprintf('timing: lock waited %d ms; transaction %d ms; the cost job\'s lock held %d ms; peak memory %d MB; budget %d s / %d MB', intdiv($tLock - $t0, 1_000_000),
            intdiv(($tEnd ?? $now) - $t, 1_000_000), intdiv($now - $tLock, 1_000_000), intdiv(memory_get_peak_usage(true), 1_048_576), $budgetS, $budgetMb));
        if ($apply) {
            $say('FIX_IDS ' . implode(',', $fixIds));
            $say('APPLIED: ' . count($fixIds) . ' lines, run ' . $run . ' (with-invoice)');
            if ($logFailed !== null) {
                $cli->error("COMMITTED, but the log could not be written whole ({$logFailed}): the receipt_cost_fix rows of run {$run} are the record (exit 5)");
                return 5;
            }
            return Cli::OK;
        }
        $say('DRY RUN: ' . count($p['lines']) . ' lines worked out (with-invoice), everything ROLLED BACK (nothing written)');
        return Cli::OK;
    }
}
