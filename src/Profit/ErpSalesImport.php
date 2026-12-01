<?php

declare(strict_types=1);

namespace CW\Profit;

use CW\Db;

/**
 * ERPNext's cost at each sale, for the orders the shop sent (bin/import_erp_sales_cost.php; docs/decisions.md PR18-PR21). The files are
 * ERPNext's Sales Invoice lines, one file a day (si_<YYYY-MM-DD>.tsv: a header row, tab-separated: name, posting_date, creation,
 * custom_order_id, is_return, return_against, docstatus, net_total, total_taxes_and_charges, grand_total, discount_amount, idx,
 * item_code, qty, rate, net_rate, net_amount, incoming_rate, warehouse; item_code "Shipping Charge" is the delivery), written by a
 * read-only export (a file appears whole: it is written aside and moved in), as written or gzip-compressed (si_<day>.tsv.gz): read line
 * by line.
 *
 * For an invoice of an order CW holds (custom_order_id = the order ref), paid before CW's own price starts (profit.cost_start), each line
 * of a variant ("P" + its id) gets ERPNext's incoming_rate as its cost (per CW unit: / units per item), cost_source erp_at_sale, through
 * the order's own service (OrderSnapshots::recompute, under the order's locks: its totals and the day summaries follow). An order's rows
 * are taken TOGETHER over every day file it is on (two passes: the first finds each order's last day, the second applies an order on it;
 * the Codex review of 92efa82, a9/b17). Several rows of one variant: their rates weighted by quantity; a variant with a row at a rate of 0
 * keeps what it had (its other rows do not price that unit: a10). A day file with a row that is not whole (its columns, its numbers) is
 * refused whole and named (b16). Returns (is_return = 1) are reported, not applied.
 *
 * Every day prints one reconciliation line: ERPNext's orders and goods net against CW's for the same orders.
 */
final class ErpSalesImport
{
    public const SHIPPING = 'Shipping Charge';
    private const COLUMNS = ['name', 'custom_order_id', 'is_return', 'docstatus', 'item_code', 'qty', 'net_amount', 'incoming_rate'];

    /** @param (\Closure(): \DateTimeImmutable)|null $clock */
    public function __construct(private readonly Db $db, private readonly ?\Closure $clock = null)
    {
    }

    /**
     * @param \Closure(string): void $log
     * @return array{days: int, orders: int, lines: int, refused: int}
     */
    /**
     * @param ?string $series the naming series every invoice of the export must be of (its name starts with it; bin/import_erp_sales_cost.php
     *        asks for it with --apply: the Codex check of the fix round, F11 PARTLY, PR152): a row of another series refuses its day; null: not
     *        checked; $showSeries: say the series seen (the tool's dry run)
     */
    public function run(string $dir, string $channelCode, ?string $from, ?string $to, bool $apply, \Closure $log, ?string $series = null, bool $showSeries = false): array
    {
        \CW\ChannelKind::refuseCode($this->db, $channelCode, 'given ERP sales'); // CW-1145 (HY7): before any file is read
        $channel = $this->db->value('SELECT id FROM channel WHERE code = ?', [$channelCode]);
        if ($channel === null) {
            throw new \InvalidArgumentException("no store {$channelCode}");
        }
        // The export names no shop (no company or customer column: final2's look at its header); its item codes are "P" + a variant of the
        // store ERPNext's items are of (erp_opening.listing_store, the opening import's rule) and its order ids that store's: it is bound to that
        // store, any other refused before a file is read (the second final review of 3c31d94, b-HIGH2, PR140).
        $own = (string) json_decode((string) ($this->db->value("SELECT CAST(value_json AS CHAR) FROM app_setting WHERE setting_key = 'erp_opening.listing_store'")
            ?? '"vapeandgo"'));
        if ($channelCode !== $own) {
            throw new \InvalidArgumentException("ERPNext's sales export is of the store {$own} (its item codes are that store's variants): it never costs {$channelCode}'s orders");
        }
        // Every day file of the folder is read (an order's rows may be on a day outside --from / --to); --from / --to choose the orders to
        // apply: those whose LAST day is in it (the Codex review of 57d98ad, a9).
        $files = self::files($dir, null, null, $twice);
        // One file a day: a day there both as .tsv and .tsv.gz (an old file next to a corrected one) is refused, nothing read: never one of the
        // two taken silently (the third final review, b-M4, PR154).
        if ($twice !== []) {
            $log('nothing read: ' . count($twice) . ' day(s) are in ' . $dir . ' twice, as si_<day>.tsv and si_<day>.tsv.gz (' . implode(', ', $twice)
                . '): keep the one export of each day, then run this again');
            return ['days' => 0, 'orders' => 0, 'lines' => 0, 'refused' => count($twice), 'waiting' => 0];
        }
        // No day file in the days asked for: refused, never "0 days done" (PR139).
        if (self::files($dir, $from, $to) === []) {
            $log('no day file si_<day>.tsv(.gz) in ' . $dir . ($from !== null || $to !== null ? ' for ' . ($from ?? '...') . ' to ' . ($to ?? '...') : '') . ': nothing read');
            return ['days' => 0, 'orders' => 0, 'lines' => 0, 'refused' => 1, 'waiting' => 0];
        }
        $settings = new ProfitSettings($this->db);
        // ERPNext's cost at the sale belongs to the orders paid inside its history: from profit.erp_history_from to the moment CW's own price
        // started (the start's recorded floor; the setting while there is none), both bounds checked again under each order's locks (the
        // final review of 6d59eda, c-M7, PR110).
        $since = $settings->historyFromAt();
        $until = (string) ($this->db->value('SELECT floor_at FROM profit_job WHERE job = ?', [CostEngine::JOB]) ?? $settings->costStartAt());
        $service = new OrderSnapshots($this->db, $this->clock, $settings);
        // Pass 1: each day read whole; each order's last day. A broken day stops the whole run before anything is written: an order whose
        // rows are on it could never be costed whole (N8).
        // An order's ref compared without case (as CW's key: VPG42 and vpg42 are one order; the Codex check of the fix round, F3 PARTLY, PR152),
        // and every day it is invoiced on kept, read once for the reconciliation (F10 PARTLY).
        $last = [];
        $daysOf = [];
        $broken = [];
        $seen = [];
        foreach ($files as $day => $f) {
            $d = $this->read($f, $series);
            if (isset($d['error'])) {
                $broken[] = $day;
                $log("{$day} refused: {$d['error']}");
                continue;
            }
            foreach (array_keys($d['orders']) as $ref) {
                $last[(string) $ref] = $day;
                $daysOf[(string) $ref][$day] = true;
            }
            foreach ($d['series'] as $shape => $n) {
                $seen[$shape] = ($seen[$shape] ?? 0) + $n;
            }
        }
        if ($showSeries && $seen !== []) {
            arsort($seen);
            $log('invoice series seen (each name with its digits as #): ' . implode(', ', array_map(static fn (string $k, int $n): string => "{$k} ({$n} rows)",
                array_keys(array_slice($seen, 0, 10, true)), array_slice($seen, 0, 10, true))) . (count($seen) > 10 ? ', ...' : ''));
        }
        if ($broken !== []) {
            $log('nothing applied: ' . count($broken) . ' day file(s) cannot be read whole (' . implode(', ', $broken) . '); export those days again, then run this again');
            return ['days' => 0, 'orders' => 0, 'lines' => 0, 'refused' => count($broken), 'waiting' => 0];
        }
        $ok = $files;
        $refused = 0;
        // Pass 2: the orders, each on its last day, with its rows of every day before it held until then.
        $tot = ['days' => 0, 'orders' => 0, 'lines' => 0, 'refused' => $refused, 'waiting' => 0];
        $held = [];
        foreach ($ok as $day => $f) {
            if ($to !== null && $day > $to) {
                break; // an order whose last day is later is not asked for
            }
            $d = $this->read($f, $series);
            $r = $d['counts'] + ['cw_orders' => 0, 'cw_goods_e2' => 0, 'costed' => 0, 'no_line' => 0, 'not_in_cw' => 0, 'after_start' => 0, 'unpaid' => 0, 'rate_zero' => 0,
                'held' => 0, 'before_history' => 0, 'qty_mismatch' => 0, 'same' => 0, 'waiting' => 0];
            $due = [];
            foreach ($d['orders'] as $ref => $variants) {
                $ref = (string) $ref;
                foreach ($variants as $v => $x) {
                    $held[$ref][$v] ??= ['qty' => 0, 'value' => 0, 'rated_qty' => 0, 'zero' => 0];
                    foreach ($x as $k => $n) {
                        $held[$ref][$v][$k] += $n;
                    }
                }
                if (($last[$ref] ?? $day) === $day) {
                    $due[$ref] = $held[$ref];
                    unset($held[$ref]);
                } else {
                    $r['held']++;
                }
            }
            if (($from !== null && $day < $from) || ($to !== null && $day > $to)) {
                continue; // read for the orders it holds; its own orders are not asked for
            }
            $this->apply((int) $channel, $due, $since, $until, $apply, $service, $r);
            $this->missing((int) $channel, $day, $since, $until, $daysOf, $r);
            $tot['days']++;
            $tot['orders'] += $r['cw_orders'];
            $tot['lines'] += $r['costed'];
            $tot['waiting'] += $r['waiting'];
            $log(sprintf('%s erp orders %d goods %s cost %s | cw orders %d goods %s | lines costed %d (already so %d), erp lines with no cw line %d, units not matching %d, '
                . 'orders not in cw %d, paid before the history %d, paid on or after the cost start %d, not paid in cw %d, returns %d (%s), no order id %d, rate 0 %d, '
                . 'held for a later day %d, waiting for the money job %d (run again after it) | cw orders paid that day not in the export %d (%s), on another '
                . 'invoice day %d%s',
                $day, $r['erp_orders'], self::gbp($r['erp_goods_e2']), self::gbp($r['erp_cost_e2']), $r['cw_orders'], self::gbp($r['cw_goods_e2']), $r['costed'], $r['same'],
                $r['no_line'], $r['qty_mismatch'], $r['not_in_cw'], $r['before_history'], $r['after_start'], $r['unpaid'], $r['returns'], self::gbp($r['returns_e2']),
                $r['no_order_id'], $r['rate_zero'], $r['held'], $r['waiting'], $r['cw_missing'], self::gbp($r['cw_missing_e2']), $r['cw_elsewhere'],
                $apply ? '' : ' (dry run: nothing written)'));
        }
        // The days asked for (or the export's span) with CW orders paid inside the history and NO day file: their orders are missing from the
        // export too (PR139).
        $span = array_keys($files);
        $lo = $from ?? ($span[0] ?? null);
        $hi = $to ?? ($span[count($span) - 1] ?? null);
        if ($lo !== null && $hi !== null) {
            // Each such order is either in no day file (missing) or on an invoice of another day (a date difference).
            $gaps = [];
            $g = ['n' => 0, 'missing' => 0, 'missing_e2' => 0, 'elsewhere' => 0];
            foreach ($this->db->all('SELECT day, order_ref, sale_ex FROM sale_order WHERE channel_id = ? AND day BETWEEN ? AND ? AND paid_at >= ? AND paid_at < ? ORDER BY day',
                [(int) $channel, $lo, $hi, $since, $until]) as $o) {
                if (isset($files[(string) $o['day']])) {
                    continue;
                }
                $gaps[(string) $o['day']] = true;
                $g['n']++;
                if (isset($daysOf[strtolower((string) $o['order_ref'])])) {
                    $g['elsewhere']++;
                } else {
                    $g['missing']++;
                    $g['missing_e2'] += (int) $o['sale_ex'];
                }
            }
            if ($gaps !== []) {
                $log(sprintf('%d day(s) with cw orders paid inside the history and no day file: %d orders, of them not in the export %d (%s), on another invoice day %d (%s%s)',
                    count($gaps), $g['n'], $g['missing'], self::gbp($g['missing_e2']), $g['elsewhere'], implode(', ', array_slice(array_keys($gaps), 0, 20)),
                    count($gaps) > 20 ? ', ...' : ''));
            }
        }
        return $tot;
    }

    /**
     * CW's own orders of the store paid on $day inside ERPNext's history, against the export (the second final review of 3c31d94, a-M4, b-M4,
     * c-M3; PR139): those no day file holds (count and goods without VAT: their cost stays an estimate), apart from those on an invoice of
     * another day (an order invoiced on another day: a date difference, not a missing order).
     *
     * @param array<string, array<string, true>> $daysOf every order of the export (its ref in lower case) => the days it is invoiced on
     * @param array<string, int> $r the day's counts
     */
    private function missing(int $channel, string $day, string $since, string $until, array $daysOf, array &$r): void
    {
        $r['cw_missing'] = 0;
        $r['cw_missing_e2'] = 0;
        $r['cw_elsewhere'] = 0;
        foreach ($this->db->all('SELECT order_ref, sale_ex FROM sale_order WHERE channel_id = ? AND day = ? AND paid_at >= ? AND paid_at < ?', [$channel, $day, $since, $until]) as $o) {
            $days = $daysOf[strtolower((string) $o['order_ref'])] ?? null;
            if ($days === null) {
                $r['cw_missing']++;
                $r['cw_missing_e2'] += (int) $o['sale_ex'];
            } elseif (!isset($days[$day])) {
                $r['cw_elsewhere']++; // invoiced, on another day only
            }
        }
    }

    /**
     * The day files of $dir (si_<day>.tsv or .tsv.gz, one a day; the folder read as it is named, never as a pattern: b19). $twice: the days
     * there as both (PR154; run() refuses them).
     *
     * @param list<string> $twice
     * @return array<string, string> day => path, in day order
     */
    public static function files(string $dir, ?string $from, ?string $to, ?array &$twice = null): array
    {
        $twice = [];
        $out = [];
        $names = @scandir($dir);
        if ($names === false) {
            throw new \InvalidArgumentException("cannot read the folder {$dir}");
        }
        sort($names, SORT_STRING);
        foreach ($names as $n) {
            if (preg_match('/^si_(\d{4}-\d{2}-\d{2})\.tsv(\.gz)?$/D', $n, $m) !== 1 || ($from !== null && $m[1] < $from) || ($to !== null && $m[1] > $to)) {
                continue;
            }
            if (isset($out[$m[1]])) {
                $twice[] = $m[1];
                continue;
            }
            $out[$m[1]] = rtrim($dir, '/') . '/' . $n;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * One day file read whole and checked: every row has every column, its numbers are numbers (a whole quantity), else the day is refused.
     *
     * @return array{orders: array<string, array<string, array{qty: int, value: int, rated_qty: int, zero: int}>>, counts: array<string, int>}|array{error: string}
     */
    private function read(string $file, ?string $series = null): array
    {
        $fh = @gzopen($file, 'rb');
        if ($fh === false) {
            return ['error' => 'the file cannot be read'];
        }
        try {
            $head = array_map('trim', explode("\t", rtrim((string) gzgets($fh), "\r\n")));
            $col = array_flip($head);
            foreach (self::COLUMNS as $c) {
                if (!isset($col[$c])) {
                    return ['error' => "no column {$c}"];
                }
            }
            $counts = ['erp_orders' => 0, 'erp_goods_e2' => 0, 'erp_cost_e2' => 0, 'returns' => 0, 'returns_e2' => 0, 'no_order_id' => 0];
            $shapes = [];
            $orders = [];
            $returns = [];
            $noId = [];
            $row = 0;
            $num = static fn (string $v): ?int => ProfitMath::e4(trim($v));
            while (($line = gzgets($fh)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($line === '') {
                    continue;
                }
                $row++;
                $f = explode("\t", $line);
                if (count($f) !== count($head)) {
                    return ['error' => "row {$row} has " . count($f) . ' columns, not ' . count($head)];
                }
                // Its status and return flag are read before anything is left out: a blank or strange one is a broken day, never a row
                // skipped without a word (the final review of 6d59eda, b-M; PR110).
                // Every row of the store's naming series when one is given (the export names no shop of its own: PR140, PR152), counted by its
                // shape for the dry run (its digits as #, no name printed).
                $name = (string) $f[$col['name']];
                $shape = (string) preg_replace('/[0-9]/', '#', mb_substr(trim($name), 0, 40));
                $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;
                if ($series !== null && !str_starts_with(trim($name), $series)) {
                    return ['error' => "row {$row}: its invoice is not of the series {$series} (--series): another store's export, or another export"];
                }
                $status = trim($f[$col['docstatus']]);
                $isReturn = trim($f[$col['is_return']]);
                if (!in_array($status, ['0', '1', '2'], true) || !in_array($isReturn, ['0', '1'], true)) {
                    return ['error' => "row {$row}: its docstatus or is_return is not 0, 1 (or 2)"];
                }
                if ($status !== '1') {
                    continue;
                }
                $qty = $num($f[$col['qty']]);
                $net = $num($f[$col['net_amount']]);
                $rate = $num($f[$col['incoming_rate']]);
                if ($qty === null || $qty % 10000 !== 0 || $net === null || $rate === null || $rate < 0) {
                    return ['error' => "row {$row}: its quantity, net amount or incoming rate is not a number (or not a whole quantity)"];
                }
                $qty = intdiv($qty, 10000);
                $item = trim((string) $f[$col['item_code']]);
                $netE2 = ProfitMath::divRound($net, 100);
                if ($isReturn === '1') {
                    $returns[$name] = true;
                    $counts['returns_e2'] += $item === self::SHIPPING ? 0 : $netE2;
                    continue;
                }
                $oid = trim((string) $f[$col['custom_order_id']]);
                if ($oid === '' || strtoupper($oid) === 'NULL' || preg_match('/^[\x21-\x7e]{1,64}$/D', $oid) !== 1) {
                    $noId[$name] = true;
                    continue;
                }
                if ($item === self::SHIPPING || preg_match('/^P([0-9]{1,18})$/D', $item, $mm) !== 1) {
                    continue;
                }
                $x = &$orders[strtolower($oid)][$mm[1]]; // without case: one order (PR152)
                $x ??= ['qty' => 0, 'value' => 0, 'rated_qty' => 0, 'zero' => 0];
                $x['qty'] += $qty;
                if ($rate > 0 && $qty > 0) {
                    $x['value'] += $rate * $qty;
                    $x['rated_qty'] += $qty;
                } elseif ($qty > 0) {
                    $x['zero'] += $qty;
                }
                unset($x);
                $counts['erp_goods_e2'] += $netE2;
                $counts['erp_cost_e2'] += ProfitMath::divRound($rate * $qty, 100);
            }
            if (!gzeof($fh)) {
                return ['error' => 'the file could not be read to its end'];
            }
            $counts['erp_orders'] = count($orders);
            $counts['returns'] = count($returns);
            $counts['no_order_id'] = count($noId);
            return ['orders' => $orders, 'counts' => $counts, 'series' => $shapes];
        } finally {
            gzclose($fh);
        }
    }

    /**
     * The orders due on this day: their costs, each worked out under the order's locks from what is stored then.
     *
     * @param array<string, array<string, array{qty: int, value: int, rated_qty: int, zero: int}>> $due
     * @param array<string, int> $r the day's counts
     */
    private function apply(int $channel, array $due, string $since, string $until, bool $apply, OrderSnapshots $service, array &$r): void
    {
        $refs = array_map('strval', array_keys($due));
        $known = [];
        foreach (array_chunk($refs, 500) as $chunk) {
            foreach ($this->db->all('SELECT order_ref, paid_at, sale_ex FROM sale_order WHERE channel_id = ? AND order_ref IN ('
                . implode(', ', array_fill(0, count($chunk), '?')) . ')', [$channel, ...$chunk]) as $o) {
                $known[strtolower((string) $o['order_ref'])] = $o; // the key compares without case (PR132)
            }
        }
        foreach ($due as $ref => $variants) {
            $ref = (string) $ref;
            $o = $known[strtolower($ref)] ?? null;
            if ($o === null) {
                $r['not_in_cw']++;
                continue;
            }
            if ($o['paid_at'] === null) {
                $r['unpaid']++;
                continue;
            }
            if ((string) $o['paid_at'] >= $until) {
                $r['after_start']++;
                continue;
            }
            if ((string) $o['paid_at'] < $since) {
                $r['before_history']++;
                continue;
            }
            $r['cw_orders']++;
            $r['cw_goods_e2'] += (int) $o['sale_ex'];
            $plan = self::override($this->lines($this->db, $channel, $ref), $variants);
            if (!$apply) {
                $r['costed'] += count($plan['override']); // a dry run: what it would write
            }
            $r['no_line'] += $plan['no_line'];
            $r['rate_zero'] += $plan['rate_zero'];
            $r['qty_mismatch'] += $plan['qty_mismatch'];
            $r['same'] += $plan['same'];
            if ($apply && $plan['override'] !== []) {
                $done = 0;
                $wrote = $service->recompute($channel, $ref, function (Db $db, array $body) use ($channel, $ref, $variants, $since, $until, &$done): ?array {
                    // Again under the order's locks: still paid inside ERPNext's history (both bounds), and its lines as they are now.
                    $done = 0;
                    $paid = $db->value('SELECT paid_at FROM sale_order WHERE channel_id = ? AND order_ref = ?', [$channel, $ref]);
                    if ($paid === null || (string) $paid >= $until || (string) $paid < $since) {
                        return null;
                    }
                    $o = self::override($this->lines($db, $channel, $ref), $variants)['override'];
                    $done = count($o);
                    return $o === [] ? null : $o;
                });
                if ($service->deferred) {
                    $r['waiting']++;
                } elseif ($wrote) {
                    // What was written, never the plan read before the order's locks (the Codex check of 2b718e7).
                    $r['costed'] += $done;
                }
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function lines(Db $db, int $channel, string $ref): array
    {
        return $db->all('SELECT line_id, variant_id, units_per_item, qty, cancelled, unit_cost_e4, cost_source, costed_by FROM sale_line WHERE channel_id = ? AND order_ref = ? '
            . 'AND removed_at IS NULL', [$channel, $ref]);
    }

    /**
     * The cost each line of the order takes from ERPNext. A variant is taken only when CW's lines of it that count (not cancelled) hold
     * exactly the units ERPNext priced (the final review of 6d59eda, c-M6, PR110): two CW lines of a variant ERPNext priced one unit of are
     * reported (`qty_mismatch`) and keep what they had. A line that already has that cost from this import is left as it is (`same`: its
     * time fixed is not moved; a-LOW).
     *
     * @param list<array<string, mixed>> $lines
     * @param array<string, array{qty: int, value: int, rated_qty: int, zero: int}> $variants
     * @return array{override: array<string, array{e4: int, source: string, by: string}>, no_line: int, rate_zero: int, qty_mismatch: int, same: int}
     */
    private static function override(array $lines, array $variants): array
    {
        $byVariant = [];
        foreach ($lines as $l) {
            $byVariant[strtolower((string) $l['variant_id'])][] = $l;
        }
        $out = ['override' => [], 'no_line' => 0, 'rate_zero' => 0, 'qty_mismatch' => 0, 'same' => 0];
        foreach ($variants as $variant => $x) {
            $mine = $byVariant[strtolower((string) $variant)] ?? [];
            if ($mine === []) {
                $out['no_line']++;
                continue;
            }
            if ($x['rated_qty'] <= 0 || $x['zero'] > 0) {
                $out['rate_zero']++;
                continue;
            }
            $cwQty = array_sum(array_map(static fn (array $l): int => (int) $l['cancelled'] === 1 ? 0 : (int) ($l['qty'] ?? 1), $mine));
            if ($cwQty !== (int) $x['qty']) {
                $out['qty_mismatch']++;
                continue;
            }
            $rate = ProfitMath::divRound($x['value'], $x['rated_qty']);
            foreach ($mine as $l) {
                if ((int) $l['cancelled'] === 1) {
                    continue; // not one of the units ERPNext priced: never stamped with its cost (the Codex check of c48683e)
                }
                $e4 = ProfitMath::divRound($rate, max(1, (int) $l['units_per_item']));
                if (($l['cost_source'] ?? null) === 'erp_at_sale' && ($l['costed_by'] ?? null) === 'erp_import' && $l['unit_cost_e4'] !== null && (int) $l['unit_cost_e4'] === $e4) {
                    $out['same']++;
                    continue;
                }
                $out['override'][(string) $l['line_id']] = ['e4' => $e4, 'source' => 'erp_at_sale', 'by' => 'erp_import'];
            }
        }
        return $out;
    }

    private static function gbp(int $e2): string
    {
        return ($e2 < 0 ? '-' : '') . 'GBP ' . number_format(intdiv(abs($e2), 100)) . '.' . str_pad((string) (abs($e2) % 100), 2, '0', STR_PAD_LEFT);
    }
}
