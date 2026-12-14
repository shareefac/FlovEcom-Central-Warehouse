<?php
// The check of one fix or undo run (builder G1, round 2 of 8 Dec 2026: the final review of 6739287c, H3 and the plan's M6; docs/decisions.md
// RCF7). READ ONLY: no lock, nothing written. Exit 0 only when ALL of it holds:
//   1. every receipt_cost_fix row of the run is still the row in force of its line (the newest of the line);
//   2. EVERY stock row the cost job reads of each line (goods in, into our stock: the run's expected rows, never only the events found) has
//      its event in its item's history in force (a LEFT JOIN by the item and the row's source key: a missing one is named, never dropped), a
//      receipt at exactly the run's price as the engine stores it (ProfitMath::e4 of the corrected price for a fix, of the posted one for an
//      undo: half-up to 4 decimals, so £0.333333 is 3333);
//   3. the re-cost of the run's own item ids (merged ones too) over --from..--to and --source is COMPLETE: RecostSales' dry run finds no line
//      to change and none left for the cost job;
//   4. with --forecast=<the run's forecast file>: every line it forecast (not pending, not deferred) holds what it said (else each is named:
//      a later delivery or invoice of the item can move a line on; the lead decides).
//
//   php check_grn_prices.php --run=<fix or undo run id> --from=YYYY-MM-DD --to=YYYY-MM-DD --source=<list> [--forecast=<file>] [--db] [--admin]
//
// Exit: 0 complete · 1 not complete (each problem named) · 2 usage · 3 cannot run.
declare(strict_types=1);

use CW\Ops\Cli;
use CW\Profit\ProfitMath;
use CW\Profit\RecostSales;

$cwRoot = getenv('GRNFIX_ROOT');
require (is_string($cwRoot) && $cwRoot !== '' ? $cwRoot : '/opt/cw-prod') . '/vendor/autoload.php';
require __DIR__ . '/grnfix_lib.php';

exit(Cli::main('grn_price_check', ['run:', 'from:', 'to:', 'source:', 'forecast:'],
    'usage: php check_grn_prices.php --run=<fix or undo run id> --from=YYYY-MM-DD --to=YYYY-MM-DD --source=<list> [--forecast=<file>]',
    static function (Cli $cli, array $opts): int {
        $db = $cli->db;
        $run = GrnFix::runId($opts['run'] ?? null, 'run');
        $from = GrnFix::day($opts['from'] ?? null, 'from');
        $to = GrnFix::day($opts['to'] ?? null, 'to');
        if ($from > $to) {
            throw new \InvalidArgumentException('--from must not be after --to');
        }
        $sources = GrnFix::sources(is_string($opts['source'] ?? null) ? $opts['source'] : '');
        $bad = [];
        $note = static function (string $m) use (&$bad): void {
            $bad[] = $m;
        };
        $rows = $db->all('SELECT f.id, f.kind, f.document_id, f.document_line, f.sku_id, CAST(f.booked_unit_cost AS CHAR) AS booked, CAST(f.unit_cost AS CHAR) AS fixed, '
            . 'd.number AS grn FROM receipt_cost_fix f JOIN document d ON d.id = f.document_id WHERE f.run_id = ? ORDER BY f.id', [$run]);
        if ($rows === []) {
            $cli->error("no receipt_cost_fix row has the run id {$run}");
            return Cli::USAGE;
        }
        $kinds = array_values(array_unique(array_column($rows, 'kind')));
        $cli->log(sprintf('run %s: %d %s rows', $run, count($rows), implode('+', $kinds)));
        // 1. In force; 2. every expected stock row's event in the history in force, at the run's price.
        $stockRows = 0;
        foreach ($rows as $f) {
            $tag = "row {$f['id']} ({$f['grn']} line {$f['document_line']}, item {$f['sku_id']})";
            $now = $db->one('SELECT id, kind FROM receipt_cost_fix WHERE document_id = ? AND document_line = ? AND sku_id = ? ORDER BY id DESC LIMIT 1',
                [(int) $f['document_id'], (int) $f['document_line'], (int) $f['sku_id']]);
            if ($now === null || (int) $now['id'] !== (int) $f['id']) {
                $note("{$tag}: not in force (the line's newest row is " . ($now['id'] ?? '-') . ', ' . ($now['kind'] ?? '-') . ')');
            }
            // CW-1267 (RCF8): a fix_invoice row is checked like a fix (its stock rows' events at its price).
            $want = ProfitMath::e4($f['kind'] === 'fix' || $f['kind'] === 'fix_invoice' ? (string) $f['fixed'] : (string) $f['booked']);
            $ev = $db->all("SELECT l.id, e.id AS event, e.kind, e.price_e4 FROM stock_ledger l JOIN warehouse w ON w.id = l.warehouse_id "
                . 'LEFT JOIN item_cost c ON c.sku_id = l.sku_id LEFT JOIN item_cost_event e ON e.sku_id = l.sku_id AND e.timeline = c.timeline '
                . "AND e.source_key = CONCAT('ledger:', l.id) WHERE l.document_id = ? AND l.document_line = ? AND l.sku_id = ? AND l.movement_type = 'goods_in' "
                . "AND l.bucket = 'on_hand' AND l.qty_delta > 0 AND l.cost_source = 'document' AND l.unit_cost IS NOT NULL AND w.stock_owner = 'own' ORDER BY l.id",
                [(int) $f['document_id'], (int) $f['document_line'], (int) $f['sku_id']]);
            if ($ev === []) {
                $note("{$tag}: no stock row the cost job reads");
            }
            foreach ($ev as $e) {
                $stockRows++;
                if ($e['event'] === null) {
                    $note("{$tag}: stock row {$e['id']} has no event in the history in force");
                } elseif ($e['kind'] !== 'receipt' || $e['price_e4'] === null || (int) $e['price_e4'] !== $want) {
                    $note("{$tag}: stock row {$e['id']}'s event {$e['event']} is a {$e['kind']} at " . GrnFix::gbp($e['price_e4'] === null ? null : (int) $e['price_e4'])
                        . ', not a receipt at ' . GrnFix::gbp($want));
                }
            }
        }
        if ($bad === []) {
            $cli->log("EVENTS OK: {$stockRows} stock rows, each a receipt at the run's price in its item's history in force; every row in force");
        }
        // 3. The re-cost of the run's own item ids: nothing left to change, nothing left for the cost job.
        $skuIds = array_values(array_unique(array_map(static fn (array $f): int => (int) $f['sku_id'], $rows)));
        $r = (new RecostSales($db))->run($from, $to, $sources, null, false, $skuIds);
        if ($r['lines'] > 0 || $r['pending'] > 0) {
            $note(sprintf('RE-COST NOT DONE: %d lines of %d orders would still be re-costed, %d left for the cost job (%s to %s, %s)', $r['lines'], $r['orders'], $r['pending'],
                $from, $to, implode(',', $sources)));
        } else {
            $cli->log("RE-COST DONE: no line of the run's " . count($skuIds) . " items to change from {$from} to {$to}");
        }
        // 4. The forecast, line by line, against what the lines hold now.
        if (is_string($opts['forecast'] ?? null)) {
            $fh = @fopen($opts['forecast'], 'r');
            if ($fh === false) {
                throw new \InvalidArgumentException('--forecast cannot be read');
            }
            $same = 0;
            $differ = 0;
            while (($row = fgets($fh)) !== false) {
                $d = json_decode($row, true, 64, JSON_THROW_ON_ERROR);
                if (isset($d['head']) && ($d['head']['run_id'] ?? null) !== $run && ($d['head']['applied'] ?? false) === true) {
                    fclose($fh);
                    throw new \InvalidArgumentException('--forecast is of another run');
                }
                $l = $d['l'] ?? null;
                if (!is_array($l) || ($l['pending'] ?? false) || ($l['deferred'] ?? false)) {
                    continue;
                }
                $s = $db->one('SELECT unit_cost_e4, cost_source, cost FROM sale_line WHERE channel_id = ? AND order_ref = ? AND line_id = ? AND removed_at IS NULL',
                    [(int) $l['ch'], (string) $l['ref'], (string) $l['line']]);
                $now = $s === null ? null : [$s['unit_cost_e4'] === null ? null : (int) $s['unit_cost_e4'], (string) $s['cost_source'], (int) $s['cost']];
                if ($now === [$l['new_e4'] === null ? null : (int) $l['new_e4'], (string) $l['new_source'], (int) $l['new_cost']]) {
                    $same++;
                } else {
                    $differ++;
                    if ($differ <= 20) {
                        $note(sprintf('forecast line %d:%s:%s holds %s, the forecast said %s %s = %dp', (int) $l['ch'], (string) $l['ref'], (string) $l['line'],
                            $now === null ? 'nothing (removed)' : "{$now[1]} " . GrnFix::gbp($now[0]) . " = {$now[2]}p", (string) $l['new_source'],
                            GrnFix::gbp($l['new_e4'] === null ? null : (int) $l['new_e4']), (int) $l['new_cost']));
                    }
                }
            }
            fclose($fh);
            $cli->log("forecast: {$same} lines as forecast, {$differ} not");
        }
        if ($bad !== []) {
            foreach ($bad as $b) {
                $cli->error($b);
            }
            $cli->error('CHECK: NOT COMPLETE (' . count($bad) . ' problem(s))');
            return Cli::PROBLEM;
        }
        $cli->log('CHECK: COMPLETE');
        return Cli::OK;
    }, false, true));
